<?php
/**
 * The Restore screen's stepped run, driven through the same controller functions the browser calls, as a real administrator.
 *   wp eval-file tools/test-backup-restore-steps-ui.php
 * Adds test schools and accounts and removes them again at the end.
 */
global $wpdb; $GLOBALS['pass'] = 0; $GLOBALS['fail'] = 0;
function ok( $n, $c, $x = '' ) { if ( $c ) { $GLOBALS['pass']++; echo "PASS  $n\n"; } else { $GLOBALS['fail']++; echo "FAIL  $n $x\n"; } }
use EduCBTPro\Admin\SchoolRestoreController as C; use EduCBTPro\Backup\{ Exporter, Registry, FormatError };
$pre = $wpdb->prefix . 'educbt_'; $T = Registry::tables(); $tmp = sys_get_temp_dir() . '/educbt-ui-' . getmypid() . '.gz';
$SRC = (int) $wpdb->get_var( "SELECT id FROM {$pre}schools ORDER BY id LIMIT 1" ); $schools0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ); $users0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
( new Exporter( $wpdb ) )->export( $SRC, $tmp, true ); $bytes = file_get_contents( $tmp );
$admins = get_users( [ 'role' => 'administrator', 'number' => 2 ] ); $admin = (int) $admins[0]->ID; $other = (int) ( $admins[1]->ID ?? 0 );
if ( ! $other ) { $other = wp_insert_user( [ 'user_login' => 'ui_other_admin', 'user_pass' => wp_generate_password(), 'user_email' => 'uio@x.invalid', 'role' => 'administrator' ] ); }
$counts = fn() => [ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) ];
$upload = function () use ( $bytes ) { $id = C::start( strlen( $bytes ) ); $size = 262144; foreach ( str_split( $bytes, $size ) as $i => $piece ) { C::piece( $id, $i, $piece ); } C::check( $id ); return $id; };
$fails = function ( callable $f ) { try { $f(); return ''; } catch ( FormatError $e ) { return $e->getMessage(); } };
wp_set_current_user( $admin );
add_filter( 'educbt_restore_max_records_per_step', fn() => 40 );   // many steps, so a restore can be inspected while it is still running

// ── the whole journey, step by step, as the browser does it
$id = $upload(); $p = C::begin( $id, 'Screen school' );
ok( 'begin returns progress for the bar', isset( $p['phase'], $p['label'], $p['total'] ) && $p['phase'] === 'people' && $p['total'] > 900, json_encode( $p ) );
ok( 'begin changed nothing visible yet: no school', $counts()[0] === $schools0 );
$seen = []; $n = 0; $last = [];
do { $last = C::step( $id ); $seen[ $last['phase'] ] = true; $n++; } while ( $last['phase'] !== 'done' && $n < 400 );
ok( 'stepping reaches done, in many steps', $last['phase'] === 'done' && ! empty( $last['school_id'] ) && $n > 20, "after $n steps " . json_encode( array_diff_key( $last, [ 'report' => 1 ] ) ) );
ok( 'the screen sees every phase on the way', isset( $seen['people'] ) && isset( $seen['rows'] ) && isset( $seen['done'] ), json_encode( array_keys( $seen ) ) );
$new = (int) $last['school_id'];
ok( 'exactly one school and the same accounts were added', $counts() === [ $schools0 + 1, $users0 + (int) $last['report']['users']['created'] ] );
ok( 'its name is the one typed on the screen', $wpdb->get_var( "SELECT school_name FROM {$pre}schools WHERE id = $new" ) === 'Screen school' );
ok( 'the report carries a school code, as the screen needs', ! empty( $last['report']['school_code'] ) );
ok( 'the upload and the saved state are gone once it is done', ! get_transient( 'educbt_rs_' . $id ) && ! glob( sys_get_temp_dir() . '/*' . $id . '*' ) );
ok( 'the restore was written to the audit log', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}audit_logs WHERE school_id = $new AND action = 'school_restored_from_backup'" ) === 1 );
ok( 'stepping a finished restore is refused', $fails( fn() => C::step( $id ) ) !== '' );

// ── another administrator cannot step, stop or begin someone else's restore
$id2 = $upload(); C::begin( $id2, 'Mine only' ); C::step( $id2 );
wp_set_current_user( $other );
ok( "another administrator cannot step someone else's restore", $fails( fn() => C::step( $id2 ) ) !== '' );
ok( "another administrator cannot begin someone else's upload", $fails( fn() => C::begin( $id2, 'Stolen' ) ) !== '' );
C::cancel( $id2 );
ok( "another administrator cannot stop someone else's restore (it is still running)", is_array( get_transient( 'educbt_rs_' . $id2 ) ) );
wp_set_current_user( $admin );

// ── each layer alone: the upload's owner is checked even if the saved state wrongly names someone else
$stx = get_transient( 'educbt_rs_' . $id2 ); $stx['user'] = $other; set_transient( 'educbt_rs_' . $id2, $stx, 600 ); wp_set_current_user( $other ); C::cancel( $id2 );
ok( "stopping is refused for a person who does not own the upload, even if the saved state names them", is_array( get_transient( 'educbt_rs_' . $id2 ) ) );
$stx['user'] = $admin; set_transient( 'educbt_rs_' . $id2, $stx, 600 ); wp_set_current_user( $admin );
ok( 'beginning twice on one upload is refused with the right reason', stripos( $fails( fn() => C::begin( $id2, 'Again' ) ), 'already started' ) !== false );

// ── the saved state cannot be made up from outside
$forged = get_transient( 'educbt_rs_' . $id2 ); $forged['school'] = $SRC; $forged['user'] = $other; set_transient( 'educbt_rs_' . $id2, $forged, 600 );
ok( 'a state saved for a different person is refused', $fails( fn() => C::step( $id2 ) ) !== '' );
$forged['user'] = $admin; set_transient( 'educbt_rs_' . $id2, $forged, 600 );
$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}students WHERE school_id = $SRC" );
$fails( function () use ( $id2 ) { for ( $i = 0; $i < 50; $i++ ) { if ( C::step( $id2 )['phase'] === 'done' ) break; } } );
ok( 'a state pointing at an EXISTING school can never add to or change it', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}students WHERE school_id = $SRC" ) === $before );
C::cancel( $id2 ); delete_transient( 'educbt_rs_' . $id2 );

// ── stop part-way: everything made is removed
$cp = $counts(); $id3 = $upload(); C::begin( $id3, 'To be stopped' ); for ( $i = 0; $i < 200; $i++ ) { $r = C::step( $id3 ); if ( $r['phase'] === 'rows' || $r['phase'] === 'done' ) break; } C::step( $id3 ); C::step( $id3 );
$mid = $counts(); C::cancel( $id3 );
ok( 'part-way through, the half-made school and its accounts really exist', $mid[0] === $cp[0] + 1 && $mid[1] > $cp[1], json_encode( [ $cp, $mid ] ) );
ok( 'stopping removes the half-made school and its accounts', $counts() === $cp, json_encode( [ $cp, $mid, $counts() ] ) );
ok( 'and the saved state and upload', ! get_transient( 'educbt_rs_' . $id3 ) && ! glob( sys_get_temp_dir() . '/*' . $id3 . '*' ) );
ok( 'stopping twice is harmless', $fails( fn() => C::cancel( $id3 ) ) === '' );

// ── a step that FAILS part-way: the screen gets plain words, and nothing is left behind (not the school, accounts, upload or state)
$cp3 = $counts(); $id5 = $upload(); C::begin( $id5, 'Will fail' ); for ( $i = 0; $i < 200; $i++ ) { if ( C::step( $id5 )['phase'] === 'rows' ) break; }
$k = 0; $boom = function ( $q ) use ( &$k, $pre ) { if ( stripos( $q, 'INSERT INTO' ) === 0 && strpos( $q, $pre ) !== false && ++$k === 5 ) { throw new \RuntimeException( 'simulated failure' ); } return $q; }; add_filter( 'query', $boom );
$msg = $fails( function () use ( $id5 ) { for ( $i = 0; $i < 50; $i++ ) { C::step( $id5 ); } } ); remove_filter( 'query', $boom );
ok( 'a step that fails answers in plain words, with no stack trace or class name', $msg !== '' && stripos( $msg, 'nothing was changed' ) !== false && stripos( $msg, 'RuntimeException' ) === false && stripos( $msg, '.php' ) === false && stripos( $msg, 'Stack trace' ) === false, $msg );
ok( 'and removes everything it had added', $counts() === $cp3, json_encode( [ $cp3, $counts() ] ) );
ok( 'and the upload and the saved state', ! get_transient( 'educbt_rs_' . $id5 ) && ! glob( sys_get_temp_dir() . '/*' . $id5 . '*' ) );

// ── the upload's owner is checked on its own, apart from the saved state
$id6 = $upload(); C::begin( $id6, 'Owner only' ); $st = get_transient( 'educbt_rs_' . $id6 ); $st['user'] = $other; set_transient( 'educbt_rs_' . $id6, $st, 600 ); wp_set_current_user( $other );
ok( 'a different administrator is refused even when the saved state names them', $fails( fn() => C::step( $id6 ) ) !== '' );
wp_set_current_user( $admin ); $st['user'] = $admin; set_transient( 'educbt_rs_' . $id6, $st, 600 ); C::cancel( $id6 );

// ── a second step arriving while one is running is turned away, not run twice
$id4 = $upload(); C::begin( $id4, 'Busy school' ); set_transient( 'educbt_rs_lock_' . $id4, 1, 60 );
ok( 'a step that arrives while another is running is told to wait', $fails( fn() => C::step( $id4 ) ) === 'busy' );
delete_transient( 'educbt_rs_lock_' . $id4 ); C::cancel( $id4 );

// ── a broken file stops at the check and never begins
$cp2 = $counts(); $bad = C::start( 100 ); C::piece( $bad, 0, str_repeat( 'x', 100 ) );
ok( 'a damaged file is refused before anything is added', $fails( fn() => C::check( $bad ) ) !== '' && $counts() === $cp2 && ! glob( sys_get_temp_dir() . '/*' . $bad . '*' ) );

// ── a person who is not the site owner is refused by the gate that guards every one of these
wp_set_current_user( 0 ); ok( 'a signed-out visitor fails the permission gate', ! \EduCBTPro\Admin\SchoolBackupController::can_download() );
wp_set_current_user( $admin );

foreach ( $wpdb->get_col( "SELECT id FROM {$pre}schools WHERE id <> $SRC" ) as $sid ) { $sid = (int) $sid;
    foreach ( [ 'users', 'staff', 'students', 'guardians' ] as $t ) { foreach ( (array) $wpdb->get_col( "SELECT wp_user_id FROM {$pre}{$t} WHERE school_id = $sid AND wp_user_id > 0" ) as $u ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( (int) $u ); } }
    foreach ( array_reverse( array_keys( $T ) ) as $t ) { if ( isset( $T[ $t ]['via'] ) ) { $wpdb->query( "DELETE c FROM {$pre}{$t} c JOIN {$pre}{$T[$t]['via']['table']} p ON p.id = c.{$T[$t]['via']['column']} WHERE p.school_id = $sid" ); } else { $wpdb->query( "DELETE FROM {$pre}{$t} WHERE school_id = $sid" ); } }
    $wpdb->delete( $pre . 'schools', [ 'id' => $sid ] ); }
if ( $other && get_userdata( $other ) && get_userdata( $other )->user_login === 'ui_other_admin' ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $other ); }
@unlink( $tmp );
ok( 'cleanup leaves the site as it was found', $counts() === [ $schools0, $users0 ], json_encode( $counts() ) );
echo "\n" . ( $GLOBALS['fail'] ? 'FAILED' : 'OK' ) . ": {$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
