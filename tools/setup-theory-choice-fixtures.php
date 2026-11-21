<?php
/**
 * Fixtures for tools/test-theory-choice-browser.mjs. Run: wp eval-file tools/setup-theory-choice-fixtures.php [teardown]
 *
 * Everything is tagged ZZTC so the same script can remove it. Logins (password ZtcTest#2026x):
 *   ztc_teacher        teacher assigned to the subject and class, with an UNSUBMITTED theory set he can edit
 *   ztc_typed          sits a paper whose theory is TYPED on screen
 *   ztc_paper          sits a paper whose theory is read-only (answered on paper)
 *
 * Each paper has 2 objective questions and 5 theory questions (numbers 1 and 4 compulsory), and the teacher chose that every
 * student answers 3. Each student is dealt through the real build_question_order, exactly as start() does.
 * Prints JSON the test needs.
 */
global $wpdb;
$P   = $wpdb->prefix . 'educbt_';
$S   = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
$TAG = 'ZZTC';
$PW  = 'ZtcTest#2026x';

$teardown = static function () use ( $wpdb, $P, $TAG, $S ) {
    $in    = static fn ( array $a ) => $a ? implode( ',', $a ) : '0';
    $subj  = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}subjects_v2 WHERE code = '{$TAG}'" ) );
    $cls   = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}classes WHERE class_name = '{$TAG} Class'" ) );
    $stu   = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}students WHERE last_name = '{$TAG}'" ) );
    $staff = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}staff WHERE last_name = '{$TAG}'" ) );
    $pap   = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}exam_papers WHERE subject_id IN (" . $in( $subj ) . ')' ) );
    $att   = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}attempts WHERE paper_id IN (" . $in( $pap ) . ')' ) );
    $qs    = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}questions WHERE subject_id IN (" . $in( $subj ) . ')' ) );
    $wpuid = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE user_login IN ('ztc_teacher','ztc_typed','ztc_paper')" ) );

    $wpdb->query( "DELETE FROM {$P}attempt_answers WHERE attempt_id IN (" . $in( $att ) . ')' );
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
    $wpdb->query( "DELETE FROM {$P}class_levels WHERE code = '{$TAG}' AND school_id = " . (int) $S );
    $wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id IN (" . $in( $subj ) . ')' );
    $wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE user_id IN (" . $in( $wpuid ) . ')' );
    $wpdb->query( "DELETE FROM {$wpdb->users} WHERE ID IN (" . $in( $wpuid ) . ')' );
};

if ( ( $args[0] ?? '' ) === 'teardown' || in_array( 'teardown', $GLOBALS['argv'] ?? [], true ) ) {
    $teardown();
    echo "removed\n";
    return;
}
$teardown();

$ys      = new \EduCBTPro\Services\AcademicYearService();
$SESSION = (int) $ys->current_session( $S )['id'];
$TERM    = (int) $ys->current_term( $S )['id'];
$wpdb->insert( "{$P}class_levels", [ 'school_id' => $S, 'name' => "{$TAG} Level", 'code' => $TAG, 'stage' => 'senior', 'level_order' => 98 ] );
$LEVEL = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => 'ZZTC Chemistry', 'code' => $TAG, 'status' => 'active' ] );
$SUBJ = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}classes", [ 'school_id' => $S, 'class_name' => "{$TAG} Class", 'arm' => '', 'display_name' => "{$TAG} Class", 'level_id' => $LEVEL, 'status' => 'active' ] );
$CLASS = (int) $wpdb->insert_id;

$wpdb->insert( "{$P}staff", [ 'school_id' => $S, 'staff_number' => 'ZZTC/T/001', 'first_name' => 'Zed', 'last_name' => $TAG, 'email' => 'ztc.teacher@example.invalid', 'role_slug' => 'educbt_teacher', 'status' => 'active' ] );
$STAFF = (int) $wpdb->insert_id;
$tid = wp_insert_user( [ 'user_login' => 'ztc_teacher', 'user_pass' => $PW, 'user_email' => 'ztc.teacher@example.invalid', 'first_name' => 'Zed', 'last_name' => $TAG, 'role' => 'educbt_teacher' ] );
update_user_meta( $tid, '_educbt_school_id', $S );
$wpdb->update( "{$P}staff", [ 'wp_user_id' => $tid ], [ 'id' => $STAFF ] );
$wpdb->insert( "{$P}staff_assignments", [ 'school_id' => $S, 'staff_id' => $STAFF, 'class_id' => $CLASS, 'subject_id' => $SUBJ, 'session_id' => $SESSION, 'status' => 'active' ] );

$mkstudent = static function ( string $first, string $login ) use ( $wpdb, $P, $S, $SESSION, $CLASS, $SUBJ, $TAG, $PW ) {
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => $TAG . '/' . random_int( 1000, 99999 ), 'registration_number' => $TAG . random_int( 1000, 99999 ), 'first_name' => $first, 'last_name' => $TAG, 'status' => 'active' ] );
    $sid = (int) $wpdb->insert_id;
    $uid = wp_insert_user( [ 'user_login' => $login, 'user_pass' => $PW, 'user_email' => $login . '@example.invalid', 'first_name' => $first, 'last_name' => $TAG, 'role' => 'educbt_student' ] );
    update_user_meta( $uid, '_educbt_school_id', $S );
    update_user_meta( $uid, 'educbt_student_record_id', $sid );
    $wpdb->update( "{$P}students", [ 'wp_user_id' => $uid ], [ 'id' => $sid ] );
    $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $sid, 'class_id' => $CLASS, 'session_id' => $SESSION, 'status' => 'active' ] );
    $wpdb->insert( "{$P}student_subjects", [ 'school_id' => $S, 'student_id' => $sid, 'subject_id' => $SUBJ, 'session_id' => $SESSION ] );
    return $sid;
};
$ST_TYPED = $mkstudent( 'Tola', 'ztc_typed' );
$ST_PAPER = $mkstudent( 'Pere', 'ztc_paper' );

$sets   = new \EduCBTPro\Services\QuestionSetService();
$window = ( new \EduCBTPro\Services\QuestionWindowService() )->current( $S );
$SERIES = (int) ( $window['series_id'] ?? 0 );
$obj = (int) $sets->create_set( $S, $SESSION, $TERM, $SUBJ, $LEVEL, 0, 'objective', $STAFF, 2.0, 'cbt', false, $SERIES, false )['id'];
$thy = (int) $sets->create_set( $S, $SESSION, $TERM, $SUBJ, $LEVEL, 0, 'theory', $STAFF, 1.0, 'cbt', false, $SERIES, false )['id'];
$wpdb->update( "{$P}question_sets", [ 'status' => 'approved' ], [ 'id' => $obj ] );
// the theory set stays a DRAFT, so the teacher's page can still edit the number and the ticks
$wpdb->update( "{$P}question_sets", [ 'theory_answer_count' => 3 ], [ 'id' => $thy ] );

$q = static function ( int $set, string $type, string $text, float $marks, int $compulsory = 0 ) use ( $wpdb, $P, $S, $SUBJ ) {
    $wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $SUBJ, 'subject' => 'ZZTC Chemistry', 'question_set_id' => $set, 'question_type' => $type, 'question_text' => $text, 'marks' => $marks, 'status' => 'active', 'approval_status' => 'approved', 'is_compulsory' => $compulsory ] );
    return (int) $wpdb->insert_id;
};
$o1 = $q( $obj, 'single_choice', 'Which element has symbol Na?', 2 );
$o2 = $q( $obj, 'single_choice', 'Which gas supports burning?', 2 );
foreach ( [ $o1, $o2 ] as $oq ) {
    foreach ( [ [ 'Correct choice', 1 ], [ 'Wrong choice', 0 ] ] as [ $t, $c ] ) {
        $wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $oq, 'option_text' => $t, 'is_correct' => $c ] );
    }
}
$theory = [];
foreach ( [ [ 'ZZTC theory one: define an acid.', 1 ], [ 'ZZTC theory two: define a base.', 0 ], [ 'ZZTC theory three: define a salt.', 0 ], [ 'ZZTC theory four: define a mole.', 1 ], [ 'ZZTC theory five: define an ion.', 0 ] ] as [ $text, $c ] ) {
    $theory[] = $q( $thy, 'theory', $text, 10, $c );
}

$svc  = new \EduCBTPro\Services\AttemptService();
$deal = new ReflectionMethod( $svc, 'build_question_order' ); $deal->setAccessible( true );

$mkpaper = static function ( bool $on_paper ) use ( $wpdb, $P, $S, $SUBJ, $CLASS, $LEVEL, $o1, $o2, $theory, $svc, $deal ) {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'subject_id' => $SUBJ, 'class_id' => $CLASS, 'level_id' => $LEVEL, 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() - 600 ), 'closes_at' => gmdate( 'Y-m-d H:i:s', time() + 7200 ), 'duration_seconds' => 3600, 'question_count' => 5, 'objective_per_student' => 2, 'total_marks' => 34, 'requires_access_code' => 0, 'status' => 'published', 'theory_on_paper' => $on_paper ? 1 : 0, 'theory_answer_count' => 3, 'is_practice' => 0 ] );
    $id = (int) $wpdb->insert_id;
    $n  = 1;
    // A plain list of pairs: array_merge() would renumber integer question ids used as keys.
    $links = [ [ $o1, 2 ], [ $o2, 2 ] ];
    foreach ( $theory as $tq ) { $links[] = [ $tq, 10 ]; }
    foreach ( $links as [ $qid, $m ] ) {
        $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $id, 'question_id' => $qid, 'sort_order' => $n++, 'marks' => $m ] );
    }
    return $id;
};
$sit = static function ( int $paper, int $student ) use ( $wpdb, $P, $S, $svc, $deal ) {
    $row   = (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $paper", ARRAY_A );
    $order = $deal->invoke( $svc, $S, $paper, $row );
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $paper, 'student_id' => $student, 'session_token' => bin2hex( random_bytes( 16 ) ), 'question_order' => wp_json_encode( array_values( $order ) ), 'started_at' => gmdate( 'Y-m-d H:i:s' ), 'status' => 'in_progress', 'max_score' => 0 ] );
    return [ (int) $wpdb->insert_id, array_values( $order ) ];
};

$PAPER_TYPED = $mkpaper( false );
$PAPER_PAPER = $mkpaper( true );
[ $A_TYPED, $ORDER_TYPED ] = $sit( $PAPER_TYPED, $ST_TYPED );
[ $A_PAPER, $ORDER_PAPER ] = $sit( $PAPER_PAPER, $ST_PAPER );

echo json_encode( [
    'school' => $S, 'subject' => $SUBJ, 'class' => $CLASS, 'level' => $LEVEL, 'staff' => $STAFF,
    'obj_set' => $obj, 'thy_set' => $thy, 'theory' => $theory, 'compulsory' => [ $theory[0], $theory[3] ],
    'paper_typed' => $PAPER_TYPED, 'paper_paper' => $PAPER_PAPER,
    'order_typed' => $ORDER_TYPED, 'order_paper' => $ORDER_PAPER,
] ) . "\n";
