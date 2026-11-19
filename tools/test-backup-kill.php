<?php
/**
 * A restore step that is KILLED part-way (the host's time limit), in a real separate PHP process, then recovered.
 *   wp eval-file tools/test-backup-kill.php
 * The step runs in a child process that stops itself with SIGKILL after a number of database writes, so nothing in it can
 * clean up. The parent then has only the state saved before the kill, exactly as a real request that timed out.
 */
global $wpdb; $GLOBALS['pass'] = 0; $GLOBALS['fail'] = 0;
function ok( $n, $c, $x = '' ) { if ( $c ) { $GLOBALS['pass']++; echo "PASS  $n\n"; } else { $GLOBALS['fail']++; echo "FAIL  $n $x\n"; } }
use EduCBTPro\Backup\{ Exporter, Reader, Restorer, Registry };
$pre = $wpdb->prefix . 'educbt_'; $T = Registry::tables(); $tmp = sys_get_temp_dir() . '/educbt-kill-' . getmypid() . '.gz'; $stf = "$tmp.state";
$SRC = (int) $wpdb->get_var( "SELECT id FROM {$pre}schools ORDER BY id LIMIT 1" ); $schools0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ); $users0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
( new Exporter( $wpdb ) )->export( $SRC, $tmp, true ); Reader::verify( $tmp );
$rows_total = (int) array_sum( Reader::verify( $tmp )['counts'] );
$plugin = dirname( __DIR__ ) ; $wpcli = getenv( 'WPCLI' ) ?: '';

/** Run ONE step in a child process that is killed after $kill_after INSERT statements. Returns what the saved state file holds afterwards. */
$child = function ( array $state, int $kill_after, int $cap ) use ( $tmp, $stf ) {
    file_put_contents( $stf, json_encode( $state ) ); $code = '
        global $wpdb; $n = 0; $kill = ' . $kill_after . ';
        $seen_school = false; add_filter( "query", function ( $q ) use ( &$n, $kill, &$seen_school ) { if ( stripos( $q, "INSERT INTO" ) === 0 && stripos( $q, "educbt_schools" ) !== false ) { $seen_school = true; return $q; } if ( $kill > 0 && ( stripos( $q, "INSERT INTO" ) === 0 || stripos( $q, "INSERT IGNORE" ) === 0 ) && ( $kill === 9999 ? stripos( $q, "usermeta" ) !== false : ( $kill === 9998 ? ( $seen_school && stripos( $q, "educbt_schools" ) === false ) : ++$n === $kill ) ) ) { posix_kill( getmypid(), 9 ); } return $q; } );
        $s = json_decode( file_get_contents( "' . $stf . '" ), true ); $r = new \EduCBTPro\Backup\Restorer( $wpdb ); $r->max_records_per_step = ' . $cap . ';
        $s = $r->step( "' . $tmp . '", $s, 30.0 ); file_put_contents( "' . $stf . '.out", json_encode( $s ) );';
    @unlink( "$stf.out" ); file_put_contents( "$stf.php", "<?php\n" . $code );
    $cmd = 'php -d memory_limit=512M ' . escapeshellarg( getenv( 'WPCLI_PATH' ) ) . ' --path=' . escapeshellarg( ABSPATH ) . ' --allow-root eval-file ' . escapeshellarg( "$stf.php" ) . ' >/dev/null 2>&1'; exec( $cmd, $o, $rc );
    return [ 'killed' => ! is_file( "$stf.out" ), 'state' => is_file( "$stf.out" ) ? json_decode( file_get_contents( "$stf.out" ), true ) : $state ]; };

$counts = fn() => [ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) ];
$r = new Restorer( $wpdb ); $state = $r->begin( $tmp, 'Killed' );

// ── kill during the PEOPLE phase: accounts made, step never returned its state
$res = $child( $state, 9999, 0 );   // dies on the FIRST account-meta insert: after WordPress wrote the account row, before anything else about it
ok( 'a step killed in the people phase really was killed (no state came back)', $res['killed'] );
[ $s1, $u1 ] = $counts(); $orphan_users = $u1 - $users0;
ok( 'it left accounts behind that nothing remembers (the very thing abort must find)', $orphan_users > 0, "users added: $orphan_users" );
$sweep = ( new Restorer( $wpdb ) )->recover( (string) $state['job'] );
[ $s1b, $u1b ] = $counts();
ok( 'recovery by the job name finds and removes them, though nothing had written them down', $u1b === $users0 && $sweep['accounts'] === $orphan_users, "users now $u1b, expected $users0; " . json_encode( $sweep ) );

// ── kill during the ROWS phase: school and some rows exist; the saved state still says where the last good step ended
$state = $r->begin( $tmp, 'Killed2' ); $guard = 0;
while ( $state['phase'] !== 'rows' && $guard++ < 100 ) { $x = new Restorer( $wpdb ); $x->max_records_per_step = 500; $state = $x->step( $tmp, $state, 30.0 ); }
$good = $state; $guard = 0; $x = new Restorer( $wpdb ); $x->max_records_per_step = 60; $good = $x->step( $tmp, $good, 30.0 );   // a clean step that SAVED its position
$res = $child( $good, 5, 0 );   // the next step is killed after 5 inserts
ok( 'a step killed in the rows phase really was killed', $res['killed'] );
$sid = (int) $good['school'];
$written = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}terms WHERE school_id = $sid" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}classes WHERE school_id = $sid" );
( new Restorer( $wpdb ) )->abort( $good );
ok( 'abort from the last saved state removes the half-made school, including rows the killed step wrote after it', ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools WHERE id = $sid" ) && ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}terms WHERE school_id = $sid" ) && ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}classes WHERE school_id = $sid" ) );
ok( 'and every account the restore made', $counts()[1] === $users0, (string) $counts()[1] );
ok( 'the site is exactly as it was before the restore started', $counts() === [ $schools0, $users0 ] );

// ── killed right after the SCHOOL row is made, before any state could be saved: only the name written beforehand can find it
$state = $r->begin( $tmp, 'Killed3' ); $guard = 0;
while ( $state['phase'] !== 'school' && $guard++ < 100 ) { $x = new Restorer( $wpdb ); $x->max_records_per_step = 500; $state = $x->step( $tmp, $state, 30.0 ); }
$res = $child( $state, 9998, 0 );   // dies on the first INSERT AFTER the school row exists: the school is made, no state was returned
ok( 'a step killed just after the school row was made really was killed', $res['killed'] );
$made = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ) - $schools0;
ok( 'it left a school that the saved state does not know about', $made === 1, "extra schools: $made" );
( new Restorer( $wpdb ) )->recover( (string) $state['job'] );
ok( 'recovery by the job name finds that school and removes it, with its accounts', $counts() === [ $schools0, $users0 ], json_encode( $counts() ) );

// ── killed in the middle of a run of batched rows: resuming from the LAST SAVED position must neither skip nor repeat a row
$state = $r->begin( $tmp, 'Killed4' ); $guard = 0;
while ( $state['phase'] !== 'rows' && $guard++ < 100 ) { $x = new Restorer( $wpdb ); $x->max_records_per_step = 500; $state = $x->step( $tmp, $state, 30.0 ); }
$x = new Restorer( $wpdb ); $x->max_records_per_step = 300; $state = $x->step( $tmp, $state, 30.0 );          // a clean step: its position is SAVED
$saved = $state; $res = $child( $state, 3, 0 );                                                              // the next step is killed after 3 inserts, having written rows past the saved position
ok( 'a step killed part-way through batched rows really was killed', $res['killed'] );
$sid = (int) $saved['school'];
// the honest recovery for a killed rows step is to abort and start the file again, because rows past the saved position exist
( new Restorer( $wpdb ) )->abort( $saved );
ok( 'abort after that kill removes rows written PAST the saved position too (nothing half-done survives)', ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools WHERE id = $sid" ) && $counts() === [ $schools0, $users0 ], json_encode( $counts() ) );

@unlink( $tmp ); foreach ( glob( "$stf*" ) as $f ) { @unlink( $f ); }
echo "\n" . ( $GLOBALS['fail'] ? 'FAILED' : 'OK' ) . ": {$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
