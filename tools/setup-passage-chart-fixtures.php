<?php
/**
 * Fixtures for tools/test-passage-chart-browser.mjs. Run: wp eval-file tools/setup-passage-chart-fixtures.php [teardown]
 * Tagged ZPC. Two classes in a private level (A: 2 boys + 1 girl, B: 1 girl + 1 not stated), and four logins (password ZpcTest#2026x):
 *   zpc_principal, zpc_ct_a (class teacher of A only), zpc_ct_ab (class teacher of A and B), zpc_subject (teaches English, class teacher of nothing).
 * Plus an English set with a passage and 2 questions the subject teacher may edit. Local test sites only.
 */
use EduCBTPro\Core\Schema;
global $wpdb;
$P = $wpdb->prefix . 'educbt_'; $S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" ); $PW = 'ZpcTest#2026x';

$teardown = static function () use ( $wpdb, $P, $S ) {
    foreach ( (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE 'zpc\\_%'" ) as $id ) { wp_delete_user( (int) $id ); }
    $cls = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}classes WHERE school_id=$S AND class_name LIKE 'ZPC %'" ) ); $in = $cls ? implode( ',', $cls ) : '0';
    $wpdb->query( "DELETE FROM {$P}enrollments WHERE class_id IN ($in)" );
    $wpdb->query( "DELETE FROM {$P}staff_assignments WHERE school_id=$S AND (class_id IN ($in) OR staff_id IN (SELECT id FROM {$P}staff WHERE last_name='ZPC'))" );
    $wpdb->query( "DELETE FROM {$P}staff WHERE last_name='ZPC'" ); $wpdb->query( "DELETE FROM {$P}students WHERE last_name='ZPC'" );
    $qs = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}questions WHERE school_id=$S AND question_text LIKE 'ZPC %'" ) );
    if ( $qs ) { $l = implode( ',', $qs ); $wpdb->query( "DELETE FROM " . Schema::table( 'question_options' ) . " WHERE question_id IN ($l)" ); $wpdb->query( "DELETE FROM {$P}questions WHERE id IN ($l)" ); }
    $wpdb->query( "DELETE FROM " . Schema::table( 'passages' ) . " WHERE school_id=$S AND title LIKE 'ZPC %'" );
    $wpdb->query( "DELETE FROM " . Schema::table( 'question_sets' ) . " WHERE school_id=$S AND reviewer_comment='ZPC'" );
    $wpdb->query( "DELETE FROM {$P}classes WHERE class_name LIKE 'ZPC %'" ); $wpdb->query( "DELETE FROM {$P}class_levels WHERE code='ZPCL'" );
};
$teardown();
if ( in_array( 'teardown', (array) ( $GLOBALS['argv'] ?? [] ), true ) ) { echo json_encode( [ 'removed' => true ] ); return; }

$eng  = (int) $wpdb->get_var( "SELECT id FROM {$P}subjects_v2 WHERE name='English Language' AND school_id=$S LIMIT 1" );
$sess = (int) $wpdb->get_var( "SELECT session_id FROM {$P}enrollments WHERE school_id=$S AND status='active' LIMIT 1" );
$wpdb->insert( $P . 'class_levels', [ 'school_id' => $S, 'name' => 'ZPC Level', 'code' => 'ZPCL', 'stage' => 'senior', 'level_order' => 99 ] ); $lvl = (int) $wpdb->insert_id;
$cl = [];
foreach ( [ 'A', 'B' ] as $arm ) { $wpdb->insert( $P . 'classes', [ 'school_id' => $S, 'class_name' => 'ZPC ' . $arm, 'arm' => $arm, 'level_id' => $lvl, 'display_name' => 'ZPC ' . $arm, 'status' => 'active' ] ); $cl[ $arm ] = (int) $wpdb->insert_id; }
$kids = [ [ 'A', 'male' ], [ 'A', 'male' ], [ 'A', 'female' ], [ 'B', 'female' ], [ 'B', '' ] ]; $i = 0;
foreach ( $kids as [ $arm, $g ] ) { $i++;
    $wpdb->insert( $P . 'students', [ 'school_id' => $S, 'first_name' => 'Kid' . $i, 'last_name' => 'ZPC', 'admission_number' => 'ZPC/' . $i, 'registration_number' => 'ZPC-REG-' . $i, 'gender' => $g, 'status' => 'active' ] ); $sid = (int) $wpdb->insert_id;
    $wpdb->insert( $P . 'enrollments', [ 'school_id' => $S, 'student_id' => $sid, 'class_id' => $cl[ $arm ], 'session_id' => $sess, 'status' => 'active' ] ); }

$mk = static function ( string $login, string $role ) use ( $wpdb, $P, $S, $PW ) {
    $uid = wp_insert_user( [ 'user_login' => $login, 'user_pass' => $PW, 'user_email' => $login . '@example.invalid', 'role' => $role ] ); update_user_meta( $uid, '_educbt_school_id', $S );
    $wpdb->insert( $P . 'staff', [ 'school_id' => $S, 'staff_number' => strtoupper( $login ), 'wp_user_id' => $uid, 'first_name' => 'Zed', 'last_name' => 'ZPC', 'role_slug' => $role, 'status' => 'active' ] );
    return (int) $wpdb->insert_id; };
$mk( 'zpc_principal', 'educbt_principal' );
$a  = $mk( 'zpc_ct_a', 'educbt_teacher' ); $ab = $mk( 'zpc_ct_ab', 'educbt_teacher' ); $sj = $mk( 'zpc_subject', 'educbt_teacher' );
$asg = static function ( int $staff, string $type, int $class, int $subject = 0 ) use ( $wpdb, $P, $S, $sess ) { $wpdb->insert( $P . 'staff_assignments', [ 'school_id' => $S, 'staff_id' => $staff, 'assignment_type' => $type, 'class_id' => $class, 'subject_id' => $subject ?: null, 'session_id' => $sess, 'status' => 'active' ] ); };
$asg( $a, 'class_teacher', $cl['A'] ); $asg( $ab, 'class_teacher', $cl['A'] ); $asg( $ab, 'class_teacher', $cl['B'] );
$asg( $sj, 'subject_teacher', $cl['A'], $eng );

$term   = (int) $wpdb->get_var( "SELECT id FROM {$P}terms WHERE school_id=$S AND is_current=1 LIMIT 1" );
// the Question Bank writes into whichever window the office has open, so that is the series a real set carries
$window = ( new \EduCBTPro\Services\QuestionWindowService() )->current( $S );
$series = (int) ( $window['series_id'] ?? 0 );
// an English set with a passage and 2 questions on it, plus 1 loose question, editable by the subject teacher
$wpdb->insert( Schema::table( 'question_sets' ), [ 'school_id' => $S, 'session_id' => $sess, 'subject_id' => $eng, 'level_id' => $lvl, 'exam_type' => 'objective', 'delivery_mode' => 'cbt', 'term_id' => $term, 'series_id' => $series, 'status' => 'draft', 'reviewer_comment' => 'ZPC', 'teacher_id' => $sj ] ); $set = (int) $wpdb->insert_id;
$wpdb->insert( Schema::table( 'passages' ), [ 'school_id' => $S, 'subject_id' => $eng, 'title' => 'ZPC River passage', 'instructions' => 'Read it', 'body' => 'The river ran quietly past the old mill.', 'status' => 'active' ] ); $pid = (int) $wpdb->insert_id;
$ids = [];
foreach ( [ [ 'q1', $pid ], [ 'q2', $pid ], [ 'loose', 0 ] ] as $n => [ $t, $p ] ) {
    $wpdb->insert( $P . 'questions', [ 'school_id' => $S, 'subject_id' => $eng, 'question_set_id' => $set, 'passage_id' => $p ?: null, 'question_text' => 'ZPC ' . $t, 'question_type' => 'mcq', 'status' => 'active', 'approval_status' => 'pending', 'marks' => 1, 'sequence' => $n + 1 ] ); $q = (int) $wpdb->insert_id; $ids[] = $q;
    foreach ( [ [ 'A', 1 ], [ 'B', 0 ] ] as [ $k, $c ] ) { $wpdb->insert( Schema::table( 'question_options' ), [ 'question_id' => $q, 'option_text' => 'ZPC ' . $k, 'is_correct' => $c, 'sort_order' => 0 ] ); } }
echo json_encode( [ 'set' => $set, 'passage' => $pid, 'classes' => $cl, 'questions' => $ids, 'subject' => $eng, 'level' => $lvl ] );
