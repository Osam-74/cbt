<?php
/**
 * Fixtures for tools/test-theory-on-paper-browser.mjs. Run: wp eval-file tools/setup-theory-paper-fixtures.php [teardown]
 *
 * Creates, all tagged ZZTP so the same script can remove them:
 *   - a teacher login (ztp_teacher) assigned to a throwaway subject + class
 *   - a student login (ztp_student) enrolled in that class
 *   - a theory set flagged "answered on paper" with a question that has two parts, and a standalone one
 *   - an objective set with two questions
 *   - a started paper for the student, with an attempt in progress, and a second student's SUBMITTED attempt for marking
 * Passwords are fixed (ZtpTest#2026x) because this only ever runs on a local test site.
 */
use EduCBTPro\Core\Schema;

global $wpdb;
$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
$TAG = 'ZZTP';

$teardown = static function () use ( $wpdb, $P, $TAG ) {
    $subj  = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}subjects_v2 WHERE code = '{$TAG}'" ) );
    $in    = static fn ( array $a ) => $a ? implode( ',', $a ) : '0';
    $cls   = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}classes WHERE class_name = '{$TAG} Class'" ) );
    $stu   = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}students WHERE last_name = '{$TAG}'" ) );
    $staff = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}staff WHERE last_name = '{$TAG}'" ) );
    $pap   = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}exam_papers WHERE subject_id IN (" . $in( $subj ) . ')' ) );
    $att   = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}attempts WHERE paper_id IN (" . $in( $pap ) . ')' ) );
    $qs    = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}questions WHERE subject_id IN (" . $in( $subj ) . ')' ) );
    $wpuid = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE user_login IN ('ztp_teacher','ztp_student','ztp_student2')" ) );

    $wpdb->query( "DELETE FROM {$P}attempt_answers WHERE attempt_id IN (" . $in( $att ) . ')' );
    $wpdb->query( "DELETE FROM {$P}assessment_scores WHERE subject_id IN (" . $in( $subj ) . ')' );
    $wpdb->query( "DELETE FROM {$P}attempts WHERE id IN (" . $in( $att ) . ')' );
    $wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id IN (" . $in( $pap ) . ')' );
    $wpdb->query( "DELETE FROM {$P}paper_invigilators WHERE paper_id IN (" . $in( $pap ) . ')' );
    $wpdb->query( "DELETE FROM {$P}exam_papers WHERE id IN (" . $in( $pap ) . ')' );
    $wpdb->query( "DELETE FROM {$P}question_options WHERE question_id IN (" . $in( $qs ) . ')' );
    $wpdb->query( "DELETE FROM {$P}questions WHERE id IN (" . $in( $qs ) . ')' );
    $wpdb->query( "DELETE FROM {$P}question_sets WHERE subject_id IN (" . $in( $subj ) . ')' );
    $wpdb->query( "DELETE FROM {$P}staff_assignments WHERE staff_id IN (" . $in( $staff ) . ')' );
    $wpdb->query( "DELETE FROM {$P}student_subjects WHERE student_id IN (" . $in( $stu ) . ')' );
    $wpdb->query( "DELETE FROM {$P}enrollments WHERE student_id IN (" . $in( $stu ) . ')' );
    $wpdb->query( "DELETE FROM {$P}students WHERE id IN (" . $in( $stu ) . ')' );
    $wpdb->query( "DELETE FROM {$P}staff WHERE id IN (" . $in( $staff ) . ')' );
    $wpdb->query( "DELETE FROM {$P}classes WHERE id IN (" . $in( $cls ) . ')' );
    $wpdb->query( "DELETE FROM {$P}class_levels WHERE code = '{$TAG}' AND school_id = " . (int) $GLOBALS['__ztp_school'] );
    $wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id IN (" . $in( $subj ) . ')' );
    $wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE user_id IN (" . $in( $wpuid ) . ')' );
    $wpdb->query( "DELETE FROM {$wpdb->users} WHERE ID IN (" . $in( $wpuid ) . ')' );
    $wpdb->query( "DELETE FROM {$P}notifications WHERE created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY) AND school_id = " . (int) $GLOBALS['__ztp_school'] . " AND type IN ('exam_scheduled')" );
};
$GLOBALS['__ztp_school'] = $S;

if ( ( $args[0] ?? '' ) === 'teardown' || in_array( 'teardown', $GLOBALS['argv'] ?? [], true ) ) {
    $teardown();
    echo "removed\n";
    return;
}
$teardown(); // start clean if a previous run was interrupted

$ys      = new \EduCBTPro\Services\AcademicYearService();
$SESSION = (int) $ys->current_session( $S )['id'];
$TERM    = (int) $ys->current_term( $S )['id'];
$wpdb->insert( "{$P}class_levels", [ 'school_id' => $S, 'name' => "{$TAG} Level", 'code' => $TAG, 'stage' => 'senior', 'level_order' => 99 ] );
$LEVEL = (int) $wpdb->insert_id;

$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => 'ZZTP Biology', 'code' => $TAG, 'status' => 'active' ] );
$SUBJ = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}classes", [ 'school_id' => $S, 'class_name' => "{$TAG} Class", 'arm' => '', 'display_name' => "{$TAG} Class", 'level_id' => $LEVEL, 'status' => 'active' ] );
$CLASS = (int) $wpdb->insert_id;

// teacher, created the way the school does it, then given a known password and no forced change
$staffsvc = new \EduCBTPro\Services\StaffService();
$wpdb->insert( "{$P}staff", [ 'school_id' => $S, 'staff_number' => 'ZZTP/T/001', 'first_name' => 'Zed', 'last_name' => $TAG, 'email' => 'ztp.teacher@example.invalid', 'role_slug' => 'educbt_teacher', 'status' => 'active' ] );
$STAFF = (int) $wpdb->insert_id;
$tid = wp_insert_user( [ 'user_login' => 'ztp_teacher', 'user_pass' => 'ZtpTest#2026x', 'user_email' => 'ztp.teacher@example.invalid', 'first_name' => 'Zed', 'last_name' => $TAG, 'role' => 'educbt_teacher' ] );
update_user_meta( $tid, '_educbt_school_id', $S );
$wpdb->update( "{$P}staff", [ 'wp_user_id' => $tid ], [ 'id' => $STAFF ] );
$wpdb->insert( "{$P}staff_assignments", [ 'school_id' => $S, 'staff_id' => $STAFF, 'class_id' => $CLASS, 'subject_id' => $SUBJ, 'session_id' => $SESSION, 'status' => 'active' ] );

$mkstudent = static function ( string $first, string $login ) use ( $wpdb, $P, $S, $SESSION, $CLASS, $SUBJ, $TAG ) {
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => $TAG . '/' . random_int( 1000, 99999 ), 'registration_number' => $TAG . random_int( 1000, 99999 ), 'first_name' => $first, 'last_name' => $TAG, 'status' => 'active' ] );
    $sid = (int) $wpdb->insert_id;
    $uid = wp_insert_user( [ 'user_login' => $login, 'user_pass' => 'ZtpTest#2026x', 'user_email' => $login . '@example.invalid', 'first_name' => $first, 'last_name' => $TAG, 'role' => 'educbt_student' ] );
    update_user_meta( $uid, '_educbt_school_id', $S );
    update_user_meta( $uid, 'educbt_student_record_id', $sid );
    $wpdb->update( "{$P}students", [ 'wp_user_id' => $uid ], [ 'id' => $sid ] );
    $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $sid, 'class_id' => $CLASS, 'session_id' => $SESSION, 'status' => 'active' ] );
    $wpdb->insert( "{$P}student_subjects", [ 'school_id' => $S, 'student_id' => $sid, 'subject_id' => $SUBJ, 'session_id' => $SESSION ] );
    return $sid;
};
$ST1 = $mkstudent( 'Ola', 'ztp_student' );      // sits the paper in the browser
$ST2 = $mkstudent( 'Ife', 'ztp_student2' );     // has already submitted, waiting for the teacher's marks

$sets = new \EduCBTPro\Services\QuestionSetService();
// Sets belong to whichever examination window the office has open, exactly as a teacher's real sets do.
$window = ( new \EduCBTPro\Services\QuestionWindowService() )->current( $S );
$SERIES = (int) ( $window['series_id'] ?? 0 );
$obj  = (int) $sets->create_set( $S, $SESSION, $TERM, $SUBJ, $LEVEL, 0, 'objective', $STAFF, 2.0, 'cbt', false, $SERIES, false )['id'];
$thy  = (int) $sets->create_set( $S, $SESSION, $TERM, $SUBJ, $LEVEL, 0, 'theory', $STAFF, 1.0, 'cbt', false, $SERIES, true )['id'];
$wpdb->update( "{$P}question_sets", [ 'status' => 'approved' ], [ 'id' => $obj ] );
$wpdb->update( "{$P}question_sets", [ 'status' => 'approved' ], [ 'id' => $thy ] );

$q = static function ( int $set, string $type, string $text, float $marks, int $parent = 0, string $label = '' ) use ( $wpdb, $P, $S, $SUBJ ) {
    $wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $SUBJ, 'subject' => 'ZZTP Biology', 'question_set_id' => $set, 'question_type' => $type, 'question_text' => $text, 'marks' => $marks, 'status' => 'active', 'approval_status' => 'approved', 'parent_id' => $parent ?: null, 'part_label' => $label, 'explanations' => $type === 'theory' ? 'Award 1 mark per correct point.' : '' ] );
    return (int) $wpdb->insert_id;
};
$o1 = $q( $obj, 'objective', 'Which organelle makes energy?', 2 );
$o2 = $q( $obj, 'objective', 'Which gas do plants take in?', 2 );
foreach ( [ $o1, $o2 ] as $oq ) {
    foreach ( [ [ 'Correct choice', 1 ], [ 'Wrong choice', 0 ] ] as [ $t, $c ] ) {
        $wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $oq, 'option_text' => $t, 'is_correct' => $c ] );
    }
}
$t1  = $q( $thy, 'theory', 'Describe the process of photosynthesis.', 0 );
$t1a = $q( $thy, 'theory', 'State the raw materials.', 6, $t1, '1a' );
$t1b = $q( $thy, 'theory', 'Name the products.', 4, $t1, '1b' );
$t2  = $q( $thy, 'theory', 'Explain why leaves are green.', 10 );

$wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'subject_id' => $SUBJ, 'class_id' => $CLASS, 'level_id' => $LEVEL, 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() - 600 ), 'closes_at' => gmdate( 'Y-m-d H:i:s', time() + 7200 ), 'duration_seconds' => 3600, 'question_count' => 4, 'total_marks' => 24, 'requires_access_code' => 0, 'status' => 'published', 'theory_on_paper' => 1, 'is_practice' => 0 ] );
$PAPER = (int) $wpdb->insert_id;
foreach ( [ [ $o1, 2 ], [ $o2, 2 ], [ $t1, 10 ], [ $t2, 10 ] ] as $i => [ $qid, $m ] ) {
    $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $PAPER, 'question_id' => $qid, 'sort_order' => $i + 1, 'marks' => $m ] );
}

// Ife has already sat and submitted: objective answered, theory done on paper
$wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $PAPER, 'student_id' => $ST2, 'session_token' => bin2hex( random_bytes( 16 ) ), 'question_order' => wp_json_encode( [ $o1, $o2, $t1, $t2 ] ), 'started_at' => gmdate( 'Y-m-d H:i:s', time() - 500 ), 'submitted_at' => gmdate( 'Y-m-d H:i:s', time() - 100 ), 'status' => 'submitted' ] );
$A2 = (int) $wpdb->insert_id;
foreach ( [ $o1, $o2 ] as $oq ) {
    $opt = (int) $wpdb->get_var( "SELECT id FROM {$P}question_options WHERE question_id = $oq AND is_correct = 1" );
    $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $A2, 'question_id' => $oq, 'option_id' => $opt ] );
}
( new \EduCBTPro\Core\GradingWorker() )->grade( $S, $A2 );

echo json_encode( [ 'school' => $S, 'subject' => $SUBJ, 'class' => $CLASS, 'level' => $LEVEL, 'staff' => $STAFF, 'paper' => $PAPER, 'obj_set' => $obj, 'thy_set' => $thy, 'student' => $ST1, 'student2' => $ST2, 'attempt2' => $A2, 'parts' => [ $t1a, $t1b, $t2 ] ] ) . "\n";
