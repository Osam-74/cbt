<?php
/** Default school-day status and term dates. Run: wp eval-file tools/test-calendar-defaults.php  (no fixtures; uses a private session it removes) */
use EduCBTPro\Services\CalendarService as C;
global $pass, $fail, $wpdb; $pass = 0; $fail = 0;
function ok( $n, $c, $d = '' ) { global $pass, $fail; if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } }
$P = $wpdb->prefix . 'educbt_'; $S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );

// default_status: pure rule, any weekday/weekend, inclusive edges, nothing outside, bad input safe
$t = [ [ 'starts_on' => '2090-09-04', 'ends_on' => '2090-12-15' ] ];
$want = 0; $got = 0;
for ( $d = strtotime( '2090-09-04 UTC' ); $d <= strtotime( '2090-12-15 UTC' ); $d += 86400 ) {
    $dow = (int) gmdate( 'N', $d ); $exp = $dow >= 6 ? 'weekend' : 'school_day'; $want++;
    if ( C::default_status( gmdate( 'Y-m-d', $d ), $t ) === $exp ) { $got++; }
}
ok( "all $want dates of the term get the right default", $got === $want, "$got of $want" );
ok( 'the day before resumption has none', C::default_status( '2090-09-03', $t ) === '' );
ok( 'the day after closing has none', C::default_status( '2090-12-16', $t ) === '' );
ok( 'a one-day term works', C::default_status( '2090-09-05', [ [ 'starts_on' => '2090-09-05', 'ends_on' => '2090-09-05' ] ] ) === 'school_day' );
ok( 'terms with no dates give none', C::default_status( '2090-09-05', [ [ 'starts_on' => null, 'ends_on' => null ] ] ) === '' );
ok( 'no terms give none', C::default_status( '2090-09-05', [] ) === '' );
ok( 'a bad date gives none', C::default_status( 'nonsense', $t ) === '' && C::default_status( '2090-02-31', $t ) === '' );
ok( 'two terms: a date in the second is read from the second', C::default_status( '2091-01-09', [ $t[0], [ 'starts_on' => '2091-01-08', 'ends_on' => '2091-04-06' ] ] ) === 'school_day' );
ok( 'the gap between two terms has none', C::default_status( '2090-12-20', [ $t[0], [ 'starts_on' => '2091-01-08', 'ends_on' => '2091-04-06' ] ] ) === '' );
ok( 'the new categories are real categories', isset( C::CATEGORIES['mid_term_break'], C::CATEGORIES['non_instructional'] ) );
ok( 'special event is an override that does not close the day', in_array( 'school_event', C::OVERRIDES, true ) && ! in_array( 'school_event', C::NON_INSTRUCTIONAL, true ) );
ok( 'the existing categories are all still there', count( array_diff( [ 'academic', 'examination', 'school_event', 'public_holiday', 'school_holiday', 'administrative', 'deadline', 'ceremonial' ], array_keys( C::CATEGORIES ) ) ) === 0 );

// save_term_dates: needs a manager; uses a private session
$uid = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->users} WHERE user_login='DSS001.STF.007'" ); wp_set_current_user( $uid );
$wpdb->insert( $P . 'academic_sessions', [ 'school_id' => $S, 'title' => 'ZCDT 2095', 'starts_on' => '2095-09-01', 'ends_on' => '2096-07-31', 'is_current' => 0 ] ); $sess = (int) $wpdb->insert_id;
$mk = static function ( $title, $o, $a, $b ) use ( $wpdb, $P, $S, $sess ) { $wpdb->insert( $P . 'terms', [ 'school_id' => $S, 'session_id' => $sess, 'title' => $title, 'term_order' => $o, 'starts_on' => $a, 'ends_on' => $b, 'is_current' => 0 ] ); return (int) $wpdb->insert_id; };
$t1 = $mk( 'First', 1, '2095-09-04', '2095-12-15' ); $t2 = $mk( 'Second', 2, '2096-01-08', '2096-04-06' );
$svc = new C();
$r = $svc->save_term_dates( $S, $sess, $t1, '2095-09-11', '2095-12-18' );
$row = $wpdb->get_row( "SELECT starts_on, ends_on FROM {$P}terms WHERE id=$t1", ARRAY_A );
ok( 'a manager can move the dates', ! empty( $r['success'] ) && $row['starts_on'] === '2095-09-11' && $row['ends_on'] === '2095-12-18', json_encode( [ $r, $row ] ) );
$r = $svc->save_term_dates( $S, $sess, $t1, '2095-12-18', '2095-09-11' ); ok( 'closing before resumption is refused', empty( $r['success'] ) );
$r = $svc->save_term_dates( $S, $sess, $t1, '', '2095-12-18' ); ok( 'a blank date is refused', empty( $r['success'] ) );
$r = $svc->save_term_dates( $S, $sess, $t1, '2095-09-11', '2096-01-10' ); ok( 'overlapping the next term is refused', empty( $r['success'] ) && stripos( (string) $r['error'], 'overlap' ) !== false );
$r = $svc->save_term_dates( $S, $sess, $t1, '2095-09-11', '2096-01-07' ); ok( 'touching but not overlapping is allowed (closes the day before the next resumes)', ! empty( $r['success'] ) );
$r = $svc->save_term_dates( $S, $sess, $t2, '2095-12-31', '2096-04-06' ); ok( 'the second term cannot start inside the first', empty( $r['success'] ) );
$r = $svc->save_term_dates( $S, $sess, 999999999, '2095-09-11', '2095-12-18' ); ok( 'an unknown term is refused', empty( $r['success'] ) );
$r = $svc->save_term_dates( $S, $sess + 1, $t1, '2095-09-11', '2095-12-18' ); ok( 'a term cannot be edited through another session', empty( $r['success'] ) );
$r = $svc->save_term_dates( $S + 999, $sess, $t1, '2095-09-11', '2095-12-18' ); ok( 'a term cannot be edited through another school', empty( $r['success'] ) );
$before = $wpdb->get_row( "SELECT starts_on, ends_on FROM {$P}terms WHERE id=$t1", ARRAY_A );
wp_set_current_user( (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->users} WHERE user_login='DSS001.STF.008'" ) );
$r = $svc->save_term_dates( $S, $sess, $t1, '2095-09-12', '2095-12-12' );
ok( 'a teacher cannot change term dates', empty( $r['success'] ) && $before == $wpdb->get_row( "SELECT starts_on, ends_on FROM {$P}terms WHERE id=$t1", ARRAY_A ) );
$wpdb->delete( $P . 'terms', [ 'session_id' => $sess ] ); $wpdb->delete( $P . 'academic_sessions', [ 'id' => $sess ] );
echo "\n", ( $fail ? 'FAILED: ' : 'OK: ' ), "$pass passed, $fail failed\n";
