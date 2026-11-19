<?php
/**
 * Abandoned restores are cleaned up by the sweeper. Real separate PHP process, killed with SIGKILL.
 *   WPCLI_PATH=/path/to/wp-cli.phar wp eval-file tools/test-backup-sweeper.php
 */
global $wpdb; $GLOBALS['pass'] = 0; $GLOBALS['fail'] = 0;
function ok( $n, $c, $x = '' ) { if ( $c ) { $GLOBALS['pass']++; echo "PASS  $n\n"; } else { $GLOBALS['fail']++; echo "FAIL  $n $x\n"; } }
use EduCBTPro\Admin\SchoolRestoreController as C; use EduCBTPro\Backup\{ Exporter, RestoreSweeper, Restorer, FormatError };
$pre = $wpdb->prefix . 'educbt_'; $tmp = sys_get_temp_dir() . '/educbt-sw-' . getmypid() . '.gz';
$SRC = (int) $wpdb->get_var( "SELECT id FROM {$pre}schools ORDER BY id LIMIT 1" ); ( new Exporter( $wpdb ) )->export( $SRC, $tmp, true ); $bytes = file_get_contents( $tmp );
$admin = (int) get_users( [ 'role' => 'administrator', 'number' => 1 ] )[0]->ID; wp_set_current_user( $admin );
$counts = fn() => [ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) ];
$upload = function () use ( $bytes ) { $id = C::start( strlen( $bytes ) ); foreach ( str_split( $bytes, 262144 ) as $i => $p ) { C::piece( $id, $i, $p ); } C::check( $id ); return $id; };
$jobs   = fn() => (array) get_option( RestoreSweeper::OPTION, [] );
$age    = function ( string $job, int $secs ) { $j = (array) get_option( RestoreSweeper::OPTION, [] ); $j[ $job ]['at'] = time() - $secs; update_option( RestoreSweeper::OPTION, $j, false ); };
$base = $counts(); delete_option( RestoreSweeper::OPTION );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'educbt\\_restore\\_job\\_%'" );   // debris from OTHER suites that deliberately abandon a restore; this suite measures only its own

// a restore begun and stepped, then the request that was running is KILLED in a child process
$id = $upload(); $p = C::begin( $id, 'Abandoned' ); $job = array_key_first( $jobs() );
ok( 'beginning lists the job BEFORE anything is made', $job !== null && $counts() === $base, json_encode( $jobs() ) );
$code = '<?php $n=0; add_filter( "query", function ( $q ) use ( &$n ) { if ( stripos( $q, "INSERT INTO" ) === 0 && stripos( $q, "usermeta" ) !== false && ++$n === 2 ) { posix_kill( getmypid(), 9 ); } return $q; } );
 wp_set_current_user( ' . $admin . ' ); \EduCBTPro\Admin\SchoolRestoreController::step( "' . $id . '" );';
file_put_contents( "$tmp.kill.php", $code ); exec( 'php -d memory_limit=512M ' . escapeshellarg( getenv( 'WPCLI_PATH' ) ) . ' --path=' . escapeshellarg( ABSPATH ) . ' --allow-root eval-file ' . escapeshellarg( "$tmp.kill.php" ) . ' >/dev/null 2>&1' );
$after_kill = $counts();
ok( 'the killed request really left accounts behind', $after_kill[1] > $base[1], json_encode( [ $base, $after_kill ] ) );
ok( 'the dead job is still listed (nothing removed it)', isset( $jobs()[ $job ] ) );

// still recent: the sweep must NOT touch a restore that could still be running
$r = C::sweep_abandoned();
ok( 'a restore that was active a moment ago is left alone', $r === [] && $counts() === $after_kill && isset( $jobs()[ $job ] ) );

// quiet for too long: swept, completely
$age( $job, RestoreSweeper::STALE_SECONDS + 60 ); $r = C::sweep_abandoned();
ok( 'a restore quiet for over an hour is undone', isset( $r[ $job ] ) && $counts() === $base, json_encode( [ $base, $counts(), $r ] ) );
ok( 'its entry, its upload and its saved state are gone', ! isset( $jobs()[ $job ] ) && ! get_transient( 'educbt_rs_' . $id ) && ! glob( sys_get_temp_dir() . '/*' . $id . '*' ) && ! get_option( 'educbt_restore_job_' . $job ) );
ok( 'sweeping again changes nothing', C::sweep_abandoned() === [] && $counts() === $base );

// a restore that finishes leaves no entry to sweep
$id2 = $upload(); C::begin( $id2, 'Finishes' ); $j2 = array_key_last( $jobs() ); do { $x = C::step( $id2 ); } while ( $x['phase'] !== 'done' );
ok( 'a finished restore leaves nothing listed', ! isset( $jobs()[ $j2 ] ) );
$new = (int) $x['school_id'];
ok( 'a finished restore leaves no job note in the database', get_option( 'educbt_restore_job_' . $j2 ) === false );
( new Restorer( $wpdb ) )->recover( $j2 ); $age( $j2, 99999 ); C::sweep_abandoned();
ok( 'so even a stale entry for a finished restore can never remove the school it made', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools WHERE id = $new" ) === 1 );

// a stopped restore leaves no entry either
$id3 = $upload(); C::begin( $id3, 'Stopped' ); $j3 = array_key_last( $jobs() ); C::cancel( $id3 );
ok( 'a stopped restore leaves nothing listed', ! isset( $jobs()[ $j3 ] ) );

// a step refreshes the clock, so a slow but alive restore is never swept
$id4 = $upload(); C::begin( $id4, 'Slow but alive' ); $j4 = array_key_last( $jobs() ); $age( $j4, RestoreSweeper::STALE_SECONDS + 600 );
add_filter( 'educbt_restore_max_records_per_step', fn() => 30 ); C::step( $id4 ); remove_all_filters( 'educbt_restore_max_records_per_step' );
$sw = C::sweep_abandoned();
ok( 'a step refreshes the clock: an old but still working restore is not swept', ! isset( $sw[ $j4 ] ) && isset( $jobs()[ $j4 ] ) && is_array( get_transient( 'educbt_rs_' . $id4 ) ) );
ok( 'the job being started right now is never swept, however old its entry looks', RestoreSweeper::sweep( $wpdb, null, $j4, time() + 99999 ) === [] );
C::cancel( $id4 );

// the sweep needs a real job id: garbage in the list is ignored and nothing outside a restore is touched
update_option( RestoreSweeper::OPTION, [ '../../etc' => [ 'at' => 1, 'upload' => '' ], 'zz' => [ 'at' => 1, 'upload' => '' ] ], false );
$before = $counts(); $sw = C::sweep_abandoned();
ok( 'a malformed job entry removes nothing', $counts() === $before ); delete_option( RestoreSweeper::OPTION );

// a person who may not use backups cannot make the screen sweep
$id5 = $upload(); C::begin( $id5, 'Visitor test' ); $j5 = array_key_last( $jobs() ); $age( $j5, 99999 );
$sub = wp_insert_user( [ 'user_login' => 'sw_subscriber', 'user_pass' => 'x', 'user_email' => 'sw@x.invalid', 'role' => 'subscriber' ] ); wp_set_current_user( $sub );
$died = false; add_filter( 'wp_die_handler', fn() => function () use ( &$died ) { $died = true; throw new \RuntimeException( 'died' ); } );
ob_start(); try { ( new \EduCBTPro\Admin\SchoolRestoreController() )->render_page(); } catch ( \Throwable $e ) {} ob_end_clean(); remove_all_filters( 'wp_die_handler' );
ok( 'the permission gate itself says no to this person', ! \EduCBTPro\Admin\SchoolBackupController::can_download() );
ok( 'a person without access opening the screen sweeps nothing', isset( $jobs()[ $j5 ] ) );
wp_set_current_user( $admin ); ob_start(); ( new \EduCBTPro\Admin\SchoolRestoreController() )->render_page(); ob_end_clean();
ok( 'an administrator opening the screen DOES sweep the abandoned restore', ! isset( $jobs()[ $j5 ] ) );
require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $sub );

// cleanup
foreach ( $wpdb->get_col( "SELECT id FROM {$pre}schools WHERE id <> $SRC" ) as $sid ) { $sid = (int) $sid; ( new Restorer( $wpdb ) )->abort( [ 'school' => $sid, 'job' => '' ] ); }
$T = \EduCBTPro\Backup\Registry::tables();
foreach ( $wpdb->get_col( "SELECT id FROM {$pre}schools WHERE id <> $SRC" ) as $sid ) { $sid = (int) $sid; foreach ( [ 'users', 'staff', 'students', 'guardians' ] as $t ) { foreach ( (array) $wpdb->get_col( "SELECT wp_user_id FROM {$pre}{$t} WHERE school_id=$sid AND wp_user_id>0" ) as $u ) wp_delete_user( (int) $u ); }
  foreach ( array_reverse( array_keys( $T ) ) as $t ) { if ( isset( $T[ $t ]['via'] ) ) { $wpdb->query( "DELETE c FROM {$pre}{$t} c JOIN {$pre}{$T[$t]['via']['table']} p ON p.id=c.{$T[$t]['via']['column']} WHERE p.school_id=$sid" ); } else { $wpdb->query( "DELETE FROM {$pre}{$t} WHERE school_id=$sid" ); } } $wpdb->delete( $pre . 'schools', [ 'id' => $sid ] ); }
delete_option( RestoreSweeper::OPTION ); @unlink( $tmp ); @unlink( "$tmp.kill.php" );
ok( 'no job notes are left in the database by any path', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'educbt\\_restore\\_job\\_%'" ) === 0 );
ok( 'cleanup leaves the site as it was found', $counts() === $base, json_encode( [ $base, $counts() ] ) );
echo "\n" . ( $GLOBALS['fail'] ? 'FAILED' : 'OK' ) . ": {$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
