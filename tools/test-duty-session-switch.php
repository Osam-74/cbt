<?php
/**
 * Starting a new session through the real screen and action: a different session goes via the duties review, a new term does not,
 * only a principal may do either, and the session is never switched with duties half-copied.
 *   wp eval-file tools/test-duty-session-switch.php
 * Adds one test school and accounts, and REMOVES them again. Talks to the site over HTTP, so the site must be reachable at SITE_URL.
 */
global $wpdb, $pass, $fail; $pass = 0; $fail = 0;
function ok( $n, $c, $x = '' ) { global $pass, $fail; if ( $c ) { $pass++; echo "PASS  $n\n"; } else { $fail++; echo "FAIL  $n $x\n"; } }
$pre = $wpdb->prefix . 'educbt_'; $A = $pre . 'staff_assignments'; $site = rtrim( getenv( 'SITE_URL' ) ?: home_url(), '/' );
$mk = function ( string $t, array $r ) use ( $wpdb, $pre ) { $wpdb->insert( $pre . $t, $r ); return (int) $wpdb->insert_id; };
$S = $mk( 'schools', [ 'school_name' => 'Switch Test School', 'school_code' => 'SW' . strtoupper( substr( md5( microtime() ), 0, 6 ) ) ] );
$old = $mk( 'academic_sessions', [ 'school_id' => $S, 'title' => '2025/2026', 'is_current' => 1 ] ); $mid = $mk( 'academic_sessions', [ 'school_id' => $S, 'title' => '2025/2026b' ] ); $new = $mk( 'academic_sessions', [ 'school_id' => $S, 'title' => '2026/2027' ] );
$t1 = $mk( 'terms', [ 'school_id' => $S, 'session_id' => $old, 'title' => 'First Term', 'term_order' => 1, 'is_current' => 1 ] ); $t2 = $mk( 'terms', [ 'school_id' => $S, 'session_id' => $old, 'title' => 'Second Term', 'term_order' => 2 ] );
$n1 = $mk( 'terms', [ 'school_id' => $S, 'session_id' => $new, 'title' => 'First Term', 'term_order' => 1 ] );
$n2 = $mk( 'terms', [ 'school_id' => $S, 'session_id' => $new, 'title' => 'Second Term', 'term_order' => 2 ] );
$lv = $mk( 'class_levels', [ 'school_id' => $S, 'name' => 'L1', 'code' => 'L1', 'stage' => 'junior', 'level_order' => 1 ] ); $c1 = $mk( 'classes', [ 'school_id' => $S, 'level_id' => $lv, 'class_name' => 'A', 'display_name' => 'Class A' ] );
$sb = $mk( 'subjects_v2', [ 'school_id' => $S, 'name' => 'Maths', 'code' => 'MTH' ] );
$users = []; $person = function ( string $role, string $login ) use ( $wpdb, $pre, $S, &$users ) { $u = wp_insert_user( [ 'user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => "$login@x.invalid", 'role' => $role ] ); update_user_meta( $u, '_educbt_school_id', $S ); $users[] = $u; $wpdb->insert( $pre . 'staff', [ 'school_id' => $S, 'wp_user_id' => $u, 'staff_number' => $login, 'first_name' => ucfirst( $login ), 'last_name' => 'T', 'role_slug' => $role, 'status' => 'active' ] ); return [ $u, (int) $wpdb->insert_id ]; };
[ $uP, $sP ] = $person( 'educbt_principal', 'swprincipal' ); [ $uT, $sT ] = $person( 'educbt_teacher', 'swteacher' ); [ $uV, $sV ] = $person( 'educbt_vice_principal', 'swvice' );
$d1 = $mk( 'staff_assignments', [ 'school_id' => $S, 'staff_id' => $sT, 'assignment_type' => 'subject_teacher', 'class_id' => $c1, 'subject_id' => $sb, 'session_id' => $old, 'status' => 'active' ] );
$d2 = $mk( 'staff_assignments', [ 'school_id' => $S, 'staff_id' => $sV, 'assignment_type' => 'class_teacher', 'class_id' => $c1, 'session_id' => $old, 'status' => 'active' ] );
$cur = fn() => [ (int) $wpdb->get_var( "SELECT id FROM {$pre}academic_sessions WHERE school_id = $S AND is_current = 1" ), (int) $wpdb->get_var( "SELECT id FROM {$pre}terms WHERE school_id = $S AND is_current = 1" ) ];
$cnt = fn( int $s ) => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $A WHERE school_id = $S AND session_id = $s AND status = 'active'" );

$login = function ( int $uid, array $actions ) { $exp = time() + 600; $tok = WP_Session_Tokens::get_instance( $uid )->create( $exp ); $c = wp_generate_auth_cookie( $uid, $exp, 'logged_in', $tok ); $_COOKIE[ LOGGED_IN_COOKIE ] = $c; wp_set_current_user( $uid ); $n = []; foreach ( $actions as $a ) { $n[ $a ] = wp_create_nonce( $a ); } return [ LOGGED_IN_COOKIE . '=' . $c, $n ]; };
$post = function ( int $uid, string $action, array $fields ) use ( $site, $login ) { [ $cookie, $n ] = $login( $uid, [ $action ] ); $body = http_build_query( array_merge( [ 'action' => $action, '_wpnonce' => $n[ $action ] ], array_diff_key( $fields, [ 'duty_ids' => 1 ] ) ) ); foreach ( (array) ( $fields['duty_ids'] ?? [] ) as $i ) { $body .= '&duty_ids[]=' . (int) $i; }
    $r = wp_remote_post( $site . '/wp-admin/admin-post.php', [ 'redirection' => 0, 'headers' => [ 'Cookie' => $cookie, 'Referer' => $site . '/portal/school/' ], 'body' => $body, 'timeout' => 30 ] ); return [ wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_header( $r, 'location' ) ]; };
$get = function ( int $uid, string $path ) use ( $site, $login ) { [ $cookie ] = $login( $uid, [] ); $r = wp_remote_get( $site . $path, [ 'redirection' => 0, 'headers' => [ 'Cookie' => $cookie ], 'timeout' => 30 ] ); return [ wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_header( $r, 'location' ), (string) wp_remote_retrieve_body( $r ) ]; };

// ── who may do it
[ , $loc ] = $post( $uT, 'educbt_start_new_term', [ 'session_id' => $new, 'term_id' => 0 ] );
ok( 'a teacher cannot start a session through the old action', $cur() === [ $old, $t1 ] && ! str_contains( $loc, '/duties/' ), $loc );
$post( $uT, 'educbt_switch_session_with_duties', [ 'session_id' => $new, 'term_id' => 0, 'fresh' => 1 ] );
ok( 'a teacher cannot confirm a session switch either', $cur() === [ $old, $t1 ] && $cnt( $new ) === 0 );
$post( $uV, 'educbt_switch_session_with_duties', [ 'session_id' => $new, 'term_id' => 0, 'duty_ids' => [ $d1, $d2 ] ] );
ok( 'a vice principal (can assign staff, cannot change the year) cannot either', $cur() === [ $old, $t1 ] && $cnt( $new ) === 0 );
[ $code, , $body ] = $get( $uT, '/portal/school/duties/?to=' . $new );
ok( 'a teacher opening the review page does not see it', ! str_contains( $body, 'Teaching duties for' ) );
[ $code, $loc, $body ] = $get( $uV, '/portal/school/duties/?to=' . $new );
ok( 'neither does a vice principal', ! str_contains( $body, 'Teaching duties for' ) );
ok( 'and the vice principal is stopped at the door (the router), not by a message inside the page', ! str_contains( $body, 'You do not have permission to start a new session' ), substr( strip_tags( $body ), 0, 80 ) );

// ── the principal: a different session goes via the review, and nothing switches yet
[ $code, $loc ] = $post( $uP, 'educbt_start_new_term', [ 'session_id' => $new, 'term_id' => 0 ] );
ok( 'choosing a different session sends the principal to the duties review', $code === 302 && str_contains( $loc, '/portal/school/duties/' ) && str_contains( $loc, 'to=' . $new ), "$code $loc" );
ok( 'and the session has NOT switched yet', $cur() === [ $old, $t1 ] && $cnt( $new ) === 0 );
[ $code, , $body ] = $get( $uP, '/portal/school/duties/?to=' . $new );
ok( 'the review page shows the table with both duties and the new session name', $code === 200 && str_contains( $body, 'Teaching duties for 2026/2027' ) && substr_count( $body, 'educbt-duty-pick' ) >= 2 && str_contains( $body, 'Swteacher T' ) && str_contains( $body, 'Swvice T' ) );
ok( 'the review page is inside the portal (header, menu, styles), not a bare page', str_contains( $body, 'educbt-portal' ) && str_contains( $body, '<title>' ) && str_contains( $body, 'educbt-table' ) );
ok( 'reviewing it changed nothing', $cur() === [ $old, $t1 ] && $cnt( $new ) === 0 );
[ , , $body ] = $get( $uP, '/portal/school/duties/?to=' . $old );
ok( 'asking to "start" the session that is already current explains instead of showing a table', ! str_contains( $body, 'educbt-duty-pick' ) && str_contains( $body, 'Start New Session' ) );
[ , , $body ] = $get( $uP, '/portal/school/duties/?to=99999999' );
ok( 'a session that does not exist is handled the same way', ! str_contains( $body, 'educbt-duty-pick' ) );

// ── a new term in the same session: no review, no change to duties
[ $code, $loc ] = $post( $uP, 'educbt_start_new_term', [ 'session_id' => 0, 'term_id' => $t2 ] );
ok( 'a new term in the same session switches straight away, with no review', $cur() === [ $old, $t2 ] && ! str_contains( $loc, '/duties/' ), $loc );
ok( 'and leaves every duty where it was', $cnt( $old ) === 2 && $cnt( $new ) === 0 );
$post( $uP, 'educbt_start_new_term', [ 'session_id' => $old, 'term_id' => $t1 ] );
ok( 'naming the session that is already current counts as the same session (no review)', $cur() === [ $old, $t1 ] );

// ── confirming: carry some over, then switch
$post( $uP, 'educbt_switch_session_with_duties', [ 'session_id' => $new, 'term_id' => $n2, 'duty_ids' => [ $d1 ] ] );
ok( 'confirming switches the session AND the term that was chosen (not just the first one)', $cur() === [ $new, $n2 ], json_encode( $cur() ) . ' wanted ' . json_encode( [ $new, $n2 ] ) );
ok( 'only the ticked duty arrived', $cnt( $new ) === 1 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM $A WHERE session_id = $new AND staff_id = $sT AND status = 'active'" ) === 1 );
ok( 'the old session still has both duties', $cnt( $old ) === 2 );
$msg = (array) get_transient( 'educbt_portal_result_' . $uP ); ok( 'the principal is told how many carried over', str_contains( (string) ( $msg['message'] ?? '' ), '1 teaching duty was carried over' ), json_encode( $msg ) );

// ── back to the start, then "start with none" and a forged request
$wpdb->query( "DELETE FROM $A WHERE session_id = $new" ); $wpdb->query( "UPDATE {$pre}academic_sessions SET is_current = IF(id = $old, 1, 0) WHERE school_id = $S" ); $wpdb->query( "UPDATE {$pre}terms SET is_current = IF(id = $t1, 1, 0) WHERE school_id = $S" );
$post( $uP, 'educbt_switch_session_with_duties', [ 'session_id' => $new, 'term_id' => 0, 'fresh' => 1, 'duty_ids' => [ $d1, $d2 ] ] );
ok( '"Start with none" carries nothing over, even if duties were also sent', $cur()[0] === $new && $cnt( $new ) === 0, json_encode( $cur() ) . ' ' . $cnt( $new ) );
$wpdb->query( "UPDATE {$pre}academic_sessions SET is_current = IF(id = $old, 1, 0) WHERE school_id = $S" );
$post( $uP, 'educbt_switch_session_with_duties', [ 'session_id' => $old, 'term_id' => 0, 'fresh' => 1 ] );
ok( 'confirming the session that is already current does nothing', $cur()[0] === $old );
$post( $uP, 'educbt_switch_session_with_duties', [ 'session_id' => 987654321, 'term_id' => 0, 'fresh' => 1 ] );
ok( 'confirming a session that does not exist does nothing', $cur()[0] === $old );
$r = wp_remote_post( $site . '/wp-admin/admin-post.php', [ 'redirection' => 0, 'headers' => [ 'Cookie' => $login( $uP, [] )[0] ], 'body' => [ 'action' => 'educbt_switch_session_with_duties', '_wpnonce' => 'forged', 'session_id' => $new, 'fresh' => 1 ] ] );
ok( 'a request with a forged security token is refused and changes nothing', $cur()[0] === $old && (int) wp_remote_retrieve_response_code( $r ) >= 400 );

// ── a failed copy must NOT switch the session
$wpdb->query( "CREATE TRIGGER educbt_sw_fail BEFORE INSERT ON $A FOR EACH ROW IF NEW.session_id = $new THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'planted failure'; END IF" );
$post( $uP, 'educbt_switch_session_with_duties', [ 'session_id' => $new, 'term_id' => 0, 'duty_ids' => [ $d1 ] ] );
$wpdb->query( 'DROP TRIGGER IF EXISTS educbt_sw_fail' );
ok( 'when copying fails the session is NOT switched and nothing is half-copied', $cur()[0] === $old && $cnt( $new ) === 0, json_encode( $cur() ) . ' ' . $cnt( $new ) );
ok( 'and the principal is told why', str_contains( (string) get_transient( 'educbt_portal_error_' . $uP ), 'Nothing was copied' ) );


// ── catching up: the school is already in the new session but never carried its duties over
$wpdb->query( "DELETE FROM $A WHERE session_id = $new" ); $wpdb->query( "UPDATE {$pre}academic_sessions SET is_current = IF(id = $new, 1, 0) WHERE school_id = $S" );
$wpdb->query( "UPDATE {$pre}terms SET is_current = IF(id = $n1, 1, 0) WHERE school_id = $S" );
$svc = new \EduCBTPro\Services\DutyCarryOverService();
$pend = $svc->pending_review( $S, $new );
ok( 'a current session with no duties, after an earlier one that has them, is flagged', is_array( $pend ) && $pend['id'] === $old && $pend['duties'] === 2, json_encode( $pend ) );
ok( 'the earliest session never has anything to catch up on', $svc->pending_review( $S, $old ) === null );
[ , , $body ] = $get( $uP, '/portal/school/staff/' );
ok( 'the principal sees the notice on the Staff page, naming both sessions and the count', str_contains( $body, 'No teaching duties yet for 2026/2027' ) && str_contains( $body, '2025/2026 has 2 teaching duties' ) && str_contains( $body, 'Review teaching duties' ) );
[ , , $body ] = $get( $uV, '/portal/school/staff/' );
ok( 'a vice principal cannot even open the Staff area (the school area is principal-only), so never sees the notice', ! str_contains( $body, 'No teaching duties yet' ) && ! str_contains( $body, 'Add a staff member' ) );
[ , , $body ] = $get( $uP, '/portal/school/duties/?from=' . $old . '&to=' . $new );
ok( 'the catch-up page shows both duties and says "Carry over", with no "Start with none"', substr_count( $body, 'educbt-duty-pick' ) >= 2 && str_contains( $body, 'Carry over the ticked duties' ) && ! str_contains( $body, 'Start with none' ) );
[ $code, $loc ] = $post( $uP, 'educbt_switch_session_with_duties', [ 'session_id' => $new, 'from_session_id' => $old, 'term_id' => 0, 'duty_ids' => [ $d1 ] ] );
ok( 'confirming carries the ticked duty over and returns to the Staff page', $cnt( $new ) === 1 && str_contains( $loc, '/portal/school/staff/' ), $cnt( $new ) . ' ' . $loc );
ok( 'and switches nothing: same session, same term', $cur() === [ $new, $n1 ], json_encode( $cur() ) );
ok( 'and the old session is untouched', $cnt( $old ) === 2 );
[ , , $body ] = $get( $uP, '/portal/school/staff/' );
ok( 'once the session has a duty of its own, the notice goes away', ! str_contains( $body, 'No teaching duties yet' ) );
$post( $uT, 'educbt_switch_session_with_duties', [ 'session_id' => $new, 'from_session_id' => $old, 'term_id' => 0, 'duty_ids' => [ $d2 ] ] );
ok( 'a teacher cannot use the catch-up route to copy duties', $cnt( $new ) === 1 );
$post( $uV, 'educbt_switch_session_with_duties', [ 'session_id' => $new, 'from_session_id' => $old, 'term_id' => 0, 'duty_ids' => [ $d2 ] ] );
ok( 'nor can a vice principal', $cnt( $new ) === 1 );
$post( $uP, 'educbt_switch_session_with_duties', [ 'session_id' => $new, 'from_session_id' => 987654321, 'term_id' => 0, 'duty_ids' => [ $d2 ] ] );
ok( 'a "from" session that does not exist copies nothing', $cnt( $new ) === 1 );

// ── which earlier session is offered: the MOST RECENT one that has live duties, never a later one, never an empty one
$late = $mk( 'academic_sessions', [ 'school_id' => $S, 'title' => '2099/2100' ] );      // created AFTER the current one, so it is later
$wpdb->query( "DELETE FROM $A WHERE session_id = $new" );
$mkd = fn ( int $sess ) => $mk( 'staff_assignments', [ 'school_id' => $S, 'staff_id' => $sT, 'assignment_type' => 'subject_teacher', 'class_id' => $c1, 'subject_id' => $sb, 'session_id' => $sess, 'status' => 'active' ] );
$mkd( $late );
$pend = $svc->pending_review( $S, $new );
ok( 'a later session is never offered as the one to catch up from', is_array( $pend ) && $pend['id'] === $old, json_encode( $pend ) );
ok( 'a session with no duties is skipped in favour of one that has them', is_array( $pend ) && $pend['id'] === $old );
$wpdb->query( "DELETE FROM $A WHERE session_id = $late" );
$wpdb->query( "UPDATE $A SET status = 'dropped' WHERE session_id = $old" );
ok( 'duties that were dropped do not count as duties to catch up on', $svc->pending_review( $S, $new ) === null );
$wpdb->query( "UPDATE $A SET status = 'active' WHERE session_id = $old" );
$mkd( $mid );
$pend = $svc->pending_review( $S, $new );
ok( 'when two earlier sessions have duties, the most recent one is offered, not the oldest', is_array( $pend ) && $pend['id'] === $mid, json_encode( $pend ) );
$wpdb->query( "DELETE FROM $A WHERE session_id = $mid" );
ok( 'and they count again when active', ( $svc->pending_review( $S, $new )['id'] ?? 0 ) === $old );
$wpdb->query( "DELETE FROM {$pre}academic_sessions WHERE id = $late" );
$wpdb->query( "UPDATE {$pre}academic_sessions SET is_current = IF(id = $old, 1, 0) WHERE school_id = $S" ); $wpdb->query( "UPDATE {$pre}terms SET is_current = IF(id = $t1, 1, 0) WHERE school_id = $S" );
$wpdb->query( "DELETE FROM $A WHERE session_id = $new" );

// ── cleanup
require_once ABSPATH . 'wp-admin/includes/user.php'; foreach ( $users as $u ) { wp_delete_user( $u ); }
foreach ( [ 'staff_assignments', 'staff', 'subjects_v2', 'classes', 'class_levels', 'terms', 'academic_sessions' ] as $t ) { $wpdb->delete( $pre . $t, [ 'school_id' => $S ] ); } $wpdb->delete( $pre . 'schools', [ 'id' => $S ] );
foreach ( $users as $u ) { delete_transient( 'educbt_portal_result_' . $u ); delete_transient( 'educbt_portal_error_' . $u ); }
ok( 'cleanup left nothing behind', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools WHERE id = $S" ) === 0 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM $A WHERE school_id = $S" ) === 0 );
echo "\n" . ( $fail ? 'FAILED' : 'OK' ) . ": $pass passed, $fail failed\n";
