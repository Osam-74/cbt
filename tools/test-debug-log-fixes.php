<?php
/**
 * Regressions found by reading a live site's debug.log. Each of these failed silently or showed wrong numbers.
 * Run: wp eval-file tools/test-debug-log-fixes.php
 *
 * Builds its own rows (all marked ZZDL) and removes every one at the end.
 *
 *  1. Teacher "Subject results" page, exam mode: the ranking query must return the score under the name the page reads,
 *     or every student's score shows as "0 / N" and PHP logs two warnings per row.
 *  2. When results are approved, the class teacher is notified. The notifier looked for staff.user_id, a column that does
 *     not exist (it is wp_user_id), so the query failed quietly and no teacher was ever told.
 *  3. A teacher adding a student writes a pending enrolment. It used a column that does not exist (enrolled_at, it is
 *     enrolled_on), so the insert failed and the screen still said "Student added".
 *  4. Moving one student to another class (principal's "Move a student"):
 *       - it reported success while changing nothing (wrong column names, and a second row the table forbids);
 *       - it now moves the single enrolment row, once per session, and never claims a move that did not happen.
 *  5. The student "Save my subjects" button cannot send the same save twice from repeated taps.
 *  6. Source guard: no enrolment write uses a column the table does not have.
 */
use EduCBTPro\Services\NotificationService;
use EduCBTPro\Services\PromotionService;
use EduCBTPro\Services\AcademicYearService;

global $wpdb;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
if ( $S <= 0 ) { echo "no school on this site\n"; exit( 1 ); }
$wpdb->suppress_errors( true );

$root    = dirname( __DIR__ );
$ses     = (int) ( ( new AcademicYearService() )->current_session( $S )['id'] ?? 0 );
$classes = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 2" ) );
if ( count( $classes ) < 2 || $ses <= 0 ) { echo "needs a current session and two active classes\n"; exit( 1 ); }
[ $from, $to ] = $classes;

$students = []; $users = []; $staff = []; $assigns = []; $attempts = [];
$tag = 'ZZDL' . random_int( 1000, 9999 );
$mk  = static function ( string $label ) use ( $wpdb, $P, $S, $tag, &$students ): int {
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => "$tag$label", 'registration_number' => "$tag$label" . random_int( 1000, 99999 ), 'first_name' => 'Zed', 'last_name' => "$tag$label" ] );
    return $students[] = (int) $wpdb->insert_id;
};
$rows = static function ( int $stu ) use ( $wpdb, $P ): array {
    return (array) $wpdb->get_results( "SELECT class_id, status, exited_on FROM {$P}enrollments WHERE student_id = $stu ORDER BY id", ARRAY_A );
};

// ── 1. analysis page ranking ────────────────────────────────────────────────
$paper = (int) $wpdb->get_var( "SELECT id FROM {$P}exam_papers WHERE school_id = $S ORDER BY id LIMIT 1" );
$src   = (string) file_get_contents( $root . '/templates/portal/teacher/analysis.php' );
$ok( 'analysis page: the exam query returns the score as "score"', (bool) preg_match( '/at\.raw_score\s+AS\s+score/i', $src ) );
if ( $paper > 0 ) {
    $a = $mk( 'A' );
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $paper, 'student_id' => $a, 'session_token' => 'zzdl' . wp_generate_password( 20, false ), 'question_order' => '[]', 'started_at' => current_time( 'mysql', true ), 'status' => 'graded', 'raw_score' => 37.5, 'max_score' => 50, 'percentage' => 75 ] );
    $attempts[] = (int) $wpdb->insert_id;
    $warn = []; set_error_handler( static function ( $no, $str ) use ( &$warn ) { $warn[] = $str; return true; } );
    // The page's own query, taken from the source so this test cannot drift from it.
    preg_match( '/SELECT at\.id AS attempt_id.*?ORDER BY at\.percentage DESC, st\.last_name ASC/s', $src, $m );
    $tpl = str_replace( [ '{$attempts}', '{$students_t}' ], [ "{$P}attempts", "{$P}students" ], $m[0] ?? '' );
    $sql = $wpdb->prepare( $tpl, $paper, $S );
    $got = (array) $wpdb->get_results( str_replace( 'WHERE at.paper_id', "WHERE st.id = $a AND at.paper_id", (string) $sql ), ARRAY_A );
    $cell = $got ? (float) $got[0]['score'] . ' / ' . (float) $got[0]['max_score'] : 'no row';
    restore_error_handler();
    $ok( 'analysis page: a student who scored 37.5 of 50 is shown as 37.5 / 50', $cell === '37.5 / 50', $cell );
    $ok( 'analysis page: no "Undefined array key score" warning', ! array_filter( $warn, static fn( $w ) => strpos( $w, 'score' ) !== false ), implode( '|', $warn ) );
} else {
    echo "(skipped the live ranking check: this site has no exam paper)\n";
}

// ── 2. class teacher is told when results are approved ─────────────────────
$u = wp_insert_user( [ 'user_login' => $tag . 'u', 'user_pass' => wp_generate_password(), 'user_email' => strtolower( $tag ) . '@example.test' ] );
$users[] = (int) $u;
$wpdb->insert( "{$P}staff", [ 'school_id' => $S, 'staff_number' => $tag, 'wp_user_id' => $u, 'first_name' => 'Zed', 'last_name' => 'Teacher', 'status' => 'active', 'role_slug' => 'teacher' ] );
$stf = (int) $wpdb->insert_id; $staff[] = $stf;
$wpdb->insert( "{$P}staff_assignments", [ 'school_id' => $S, 'staff_id' => $stf, 'class_id' => $from, 'assignment_type' => 'class_teacher', 'status' => 'active' ] );
$assigns[] = (int) $wpdb->insert_id;
$told = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$P}notifications WHERE school_id = %d AND user_id = %d AND title = 'Results approved'", $S, $u ) );
$ok( 'notification: the class teacher starts with none', $told() === 0 );
( new NotificationService() )->on_results_transitioned( [ 'to' => 'approved', 'school_id' => $S, 'class_id' => $from, 'term_id' => 1 ] );
$ok( 'notification: approving results notifies the class teacher (once)', $told() === 1, (string) $told() );
$before = $told();
( new NotificationService() )->on_results_transitioned( [ 'to' => 'reviewed', 'school_id' => $S, 'class_id' => $from, 'term_id' => 1 ] );
$ok( 'notification: only the "approved" step notifies', $told() === $before );
$ok( 'notification: no database error from the lookup', $wpdb->last_error === '' || strpos( $wpdb->last_error, 'user_id' ) === false, $wpdb->last_error );

// ── 3. teacher adds a student: the pending enrolment is really written ─────
$b = $mk( 'B' );
$wpdb->last_error = '';
$pending = $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $b, 'class_id' => $from, 'session_id' => $ses, 'status' => 'pending_approval', 'enrolled_on' => gmdate( 'Y-m-d' ) ] );
$ok( 'add student: the pending enrolment row is written with the real column', (bool) $pending && $wpdb->last_error === '', $wpdb->last_error );
$act = (string) file_get_contents( $root . '/includes/Frontend/PortalActions.php' );
$ok( 'add student: the action writes enrolled_on, not enrolled_at', strpos( $act, "'enrolled_on'=> gmdate( 'Y-m-d' )" ) !== false && strpos( $act, "'enrolled_at'" ) === false );

// ── 4. moving a student ────────────────────────────────────────────────────
$svc = new PromotionService();
$c = $mk( 'C' );
$wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $c, 'class_id' => $from, 'session_id' => $ses, 'status' => 'active', 'enrolled_on' => gmdate( 'Y-m-d' ) ] );
$r = $svc->move_student( $S, $c, $to, 'promote', 'test', 1 );
$e = $rows( $c );
$ok( 'move: reports success', ! empty( $r['success'] ), json_encode( $r ) );
$ok( 'move: the student is now in the new class, active', count( $e ) === 1 && (int) $e[0]['class_id'] === $to && $e[0]['status'] === 'active', json_encode( $e ) );
$svc->move_student( $S, $c, $from, 'repeat', 'test', 1 );
$e = $rows( $c );
$ok( 'move: moving back keeps ONE row for the session', count( $e ) === 1 && (int) $e[0]['class_id'] === $from, json_encode( $e ) );
$wpdb->update( "{$P}enrollments", [ 'status' => 'transferred', 'exited_on' => gmdate( 'Y-m-d' ) ], [ 'student_id' => $c ] );
$svc->move_student( $S, $c, $to, 'promote', 'test', 1 );
$e = $rows( $c );
$ok( 'move: a transferred student comes back active with the exit date cleared', $e && $e[0]['status'] === 'active' && $e[0]['exited_on'] === null, json_encode( $e ) );
$d = $mk( 'D' );
$ok( 'move: a student with no enrolment yet gets one', ! empty( $svc->move_student( $S, $d, $to, 'promote', 'test', 1 )['success'] ) && count( $rows( $d ) ) === 1 );
$ok( 'move: an unknown outcome is refused', ( $svc->move_student( $S, $c, $to, 'bogus', 'x', 1 )['error'] ?? '' ) === 'invalid_outcome' );
$ok( 'move: a missing reason is refused', ( $svc->move_student( $S, $c, $to, 'promote', '  ', 1 )['error'] ?? '' ) === 'reason_required' );
$ok( 'move: a class that does not exist is refused', ( $svc->move_student( $S, $c, 99999999, 'promote', 'x', 1 )['error'] ?? '' ) === 'target_class_not_found' );
$after = json_encode( $rows( $c ) );
$svc->move_student( $S, $c, 99999999, 'promote', 'x', 1 );
$ok( 'move: a refused move changes nothing', json_encode( $rows( $c ) ) === $after );
$other = (int) $wpdb->get_var( "SELECT id FROM {$P}classes WHERE school_id <> $S LIMIT 1" );
if ( $other > 0 ) { $ok( "move: another school's class is refused", ( $svc->move_student( $S, $c, $other, 'promote', 'x', 1 )['error'] ?? '' ) === 'target_class_not_found' ); }

// ── 5. the student's save button ───────────────────────────────────────────
$sub = (string) file_get_contents( $root . '/templates/portal/student/subjects.php' );
$ok( 'subjects page: the form ignores a second submit and shows "Saving"', strpos( $sub, "data-saving" ) !== false && strpos( $sub, 'Saving' ) !== false );
$ok( 'subjects page: the guard only disables the button, so no tick is dropped', (bool) preg_match( "/b\.disabled\s*=\s*true/", $sub ) && ! preg_match( "/data-saving[^}]*checkbox[^}]*disabled/s", $sub ) );

// ── 6. source guard ────────────────────────────────────────────────────────
$cols = array_map( static fn( $r ) => $r['Field'], (array) $wpdb->get_results( "SHOW COLUMNS FROM {$P}enrollments", ARRAY_A ) );
$bad  = [];
foreach ( [ 'includes/Services/PromotionService.php', 'includes/Frontend/PortalActions.php' ] as $rel ) {
    $text = (string) file_get_contents( $root . '/' . $rel );
    foreach ( [ 'enrolled_at', 'ended_at' ] as $ghost ) { if ( strpos( $text, "'$ghost'" ) !== false && ! in_array( $ghost, $cols, true ) ) { $bad[] = "$rel uses $ghost"; } }
}
$ok( 'source: no enrolment write names a column the table does not have', ! $bad, implode( '; ', $bad ) );
$ok( 'source: the table really has enrolled_on and exited_on', in_array( 'enrolled_on', $cols, true ) && in_array( 'exited_on', $cols, true ) );
$ok( 'source: the notifier reads the staff login from wp_user_id', strpos( (string) file_get_contents( $root . '/includes/Services/NotificationService.php' ), 'SELECT wp_user_id FROM' ) !== false );

// ── cleanup ────────────────────────────────────────────────────────────────
$in = static fn( array $a ) => $a ? implode( ',', array_map( 'intval', $a ) ) : '0';
$wpdb->query( "DELETE FROM {$P}attempts WHERE id IN (" . $in( $attempts ) . ')' );
$wpdb->query( "DELETE FROM {$P}enrollments WHERE student_id IN (" . $in( $students ) . ')' );
$wpdb->query( "DELETE FROM {$P}students WHERE id IN (" . $in( $students ) . ')' );
$wpdb->query( "DELETE FROM {$P}notifications WHERE user_id IN (" . $in( $users ) . ')' );
$wpdb->query( "DELETE FROM {$P}staff_assignments WHERE id IN (" . $in( $assigns ) . ')' );
$wpdb->query( "DELETE FROM {$P}staff WHERE id IN (" . $in( $staff ) . ')' );
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( $users as $uid ) { wp_delete_user( $uid ); }
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}students WHERE id IN (" . $in( $students ) . ')' ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}staff WHERE id IN (" . $in( $staff ) . ')' );
$ok( 'cleanup left nothing behind', $left === 0, (string) $left );

echo "debug-log-fixes: $pass passed, $fail failed\n";
