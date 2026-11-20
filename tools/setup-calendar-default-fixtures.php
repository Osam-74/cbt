<?php
/**
 * Fixtures for tools/test-calendar-defaults-browser.mjs. Run: wp eval-file tools/setup-calendar-default-fixtures.php [teardown]
 * Makes three throwaway logins (zcd_principal, zcd_teacher, zcd_student), all with the fixed password ZcdTest#2026x, plus a
 * private session with three terms so the test never edits the school's real term dates. Everything is tagged ZCD and removed
 * by "teardown". Local test sites only.
 */
use EduCBTPro\Core\Schema;
global $wpdb;
$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
$PW = 'ZcdTest#2026x';

$teardown = static function () use ( $wpdb, $P, $S ) {
    $ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE 'zcd\\_%'" ) );
    foreach ( $ids as $id ) { wp_delete_user( $id ); }
    $sess = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$P}academic_sessions WHERE school_id=%d AND title='ZCD 2090/2091'", $S ) ) );
    foreach ( $sess as $sid ) {
        foreach ( [ 'calendar_events', 'academic_calendars', 'terms' ] as $t ) { $wpdb->delete( $P . $t, [ 'session_id' => $sid ] ); }
        $wpdb->delete( $P . 'academic_sessions', [ 'id' => $sid ] );
    }
    $wpdb->query( "DELETE FROM {$P}staff WHERE last_name='ZCD'" );
    $wpdb->query( "DELETE FROM {$P}students WHERE last_name='ZCD'" );
};
$teardown();
if ( ( $argv[1] ?? ( $args[0] ?? '' ) ) === 'teardown' || in_array( 'teardown', (array) ( $GLOBALS['argv'] ?? [] ), true ) ) { echo json_encode( [ 'removed' => true ] ); return; }

// a session of its own, in the far future, so it can never collide with real dates
$wpdb->insert( $P . 'academic_sessions', [ 'school_id' => $S, 'title' => 'ZCD 2090/2091', 'starts_on' => '2090-09-01', 'ends_on' => '2091-07-31', 'is_current' => 0 ] );
$sess = (int) $wpdb->insert_id;
$terms = [];
foreach ( [ [ 'First Term', 1, '2090-09-04', '2090-12-15' ], [ 'Second Term', 2, '2091-01-08', '2091-04-06' ], [ 'Third Term', 3, '2091-04-22', '2091-07-26' ] ] as $t ) {
    $wpdb->insert( $P . 'terms', [ 'school_id' => $S, 'session_id' => $sess, 'title' => $t[0], 'term_order' => $t[1], 'starts_on' => $t[2], 'ends_on' => $t[3], 'is_current' => 0 ] );
    $terms[] = (int) $wpdb->insert_id;
}

// logins: copy the capabilities of a real principal, teacher and student so the access rules are the real ones
$mk = static function ( string $login, string $role, array $meta ) use ( $PW, $S ) {
    $uid = wp_insert_user( [ 'user_login' => $login, 'user_pass' => $PW, 'user_email' => $login . '@example.invalid', 'role' => $role ] );
    foreach ( $meta as $k => $v ) { update_user_meta( $uid, $k, $v ); }
    update_user_meta( $uid, '_educbt_school_id', $S );
    return (int) $uid;
};
$pu = $mk( 'zcd_principal', 'educbt_principal', [] );
$tu = $mk( 'zcd_teacher', 'educbt_teacher', [] );
$su = $mk( 'zcd_student', 'educbt_student', [] );
foreach ( [ [ $pu, 'principal' ], [ $tu, 'teacher' ] ] as [ $uid, $kind ] ) {
    $wpdb->insert( $P . 'staff', [ 'school_id' => $S, 'staff_number' => 'ZCD/' . $kind, 'wp_user_id' => $uid, 'first_name' => 'Zed', 'last_name' => 'ZCD', 'role_slug' => 'educbt_' . $kind, 'status' => 'active' ] );
}
$wpdb->insert( $P . 'students', [ 'school_id' => $S, 'wp_user_id' => $su, 'first_name' => 'Zed', 'last_name' => 'ZCD', 'admission_number' => 'ZCD/001', 'status' => 'active' ] );
echo json_encode( [ 'session' => $sess, 'terms' => $terms, 'school' => $S ] );
