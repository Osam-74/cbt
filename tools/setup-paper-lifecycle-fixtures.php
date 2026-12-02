<?php
/**
 * Throwaway fixtures for the real-browser lifecycle check. Run: wp eval-file tools/setup-paper-lifecycle-fixtures.php [teardown]
 * Makes an exam officer (zlc_officer), a teacher (zlc_teacher) and four students (zlc_s1..zlc_s4), all with the fixed password
 * ZlcTest#2026x, one subject, one usable question, and one paper in each situation the lifecycle has. Everything is marked ZZLC and
 * removed by "teardown". Local test sites only. Prints JSON describing what it made.
 */
global $wpdb;
$P = $wpdb->prefix . 'educbt_'; $PW = 'ZlcTest#2026x';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
$wpdb->suppress_errors( true );

$teardown = static function () use ( $wpdb, $P ) {
    foreach ( (array) $wpdb->get_col( "SELECT id FROM {$P}subjects_v2 WHERE code = 'ZZLCB'" ) as $sid ) {
        foreach ( (array) $wpdb->get_col( "SELECT id FROM {$P}exam_papers WHERE subject_id = " . (int) $sid ) as $pid ) {
            foreach ( (array) $wpdb->get_col( "SELECT id FROM {$P}attempts WHERE paper_id = " . (int) $pid ) as $a ) {
                $wpdb->query( "DELETE FROM {$P}attempt_answers WHERE attempt_id = " . (int) $a ); $wpdb->query( "DELETE FROM {$P}attempt_events WHERE attempt_id = " . (int) $a );
            }
            foreach ( [ 'attempts', 'paper_questions', 'paper_invigilators' ] as $t ) { $wpdb->query( "DELETE FROM {$P}$t WHERE paper_id = " . (int) $pid ); }
        }
        $wpdb->query( "DELETE FROM {$P}exam_papers WHERE subject_id = " . (int) $sid );
        foreach ( (array) $wpdb->get_col( "SELECT id FROM {$P}questions WHERE subject_id = " . (int) $sid ) as $q ) { $wpdb->query( "DELETE FROM {$P}question_options WHERE question_id = " . (int) $q ); }
        foreach ( [ 'questions', 'question_sets', 'student_subjects' ] as $t ) { $wpdb->query( "DELETE FROM {$P}$t WHERE subject_id = " . (int) $sid ); }
        $wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id = " . (int) $sid );
    }
    $wpdb->query( "DELETE FROM {$P}exam_series WHERE title = 'ZZLC Series'" );
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE 'zlc\\_%'" ) as $id ) { wp_delete_user( (int) $id ); }
    $wpdb->query( "DELETE FROM {$P}staff WHERE last_name = 'ZLC'" );
    $wpdb->query( "DELETE FROM {$P}students WHERE last_name = 'ZLC'" );
};
$teardown();
if ( in_array( 'teardown', $GLOBALS['argv'] ?? [], true ) ) { echo "removed\n"; return; }

$cl = $wpdb->get_row( "SELECT id, level_id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => 'ZZLC Lifecycle Studies', 'code' => 'ZZLCB', 'status' => 'active' ] ); $subj = (int) $wpdb->insert_id;
$ys = new \EduCBTPro\Services\AcademicYearService(); $ses = (int) ( $ys->current_session( $S )['id'] ?? 0 ); $trm = (int) ( $ys->current_term( $S )['id'] ?? 0 );
$wpdb->insert( "{$P}question_sets", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => $trm, 'subject_id' => $subj, 'level_id' => (int) $cl['level_id'], 'department_id' => 0, 'exam_type' => 'objective', 'status' => 'approved', 'delivery_mode' => 'cbt', 'teacher_id' => 1, 'default_marks' => 1, 'min_required' => 1, 'series_id' => 0 ] ); $set = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $subj, 'subject' => 'ZZ', 'question_set_id' => $set, 'question_type' => 'single_choice', 'question_text' => 'ZZLC: what is 3 + 3?', 'marks' => 1, 'status' => 'active', 'approval_status' => 'approved', 'options' => '[]', 'answers' => '[]' ] ); $q = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $q, 'option_text' => '6', 'is_correct' => 1, 'sort_order' => 1 ] );
$wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $q, 'option_text' => '7', 'is_correct' => 0, 'sort_order' => 2 ] );
$staff0 = (int) $wpdb->get_var( "SELECT id FROM {$P}staff WHERE school_id = $S AND last_name <> 'ZLC' LIMIT 1" );
$g = static fn( int $t ): string => gmdate( 'Y-m-d H:i:s', $t ); $now = time();

$mk = static function ( string $login, string $role ) use ( $PW, $S ) {
    $uid = wp_insert_user( [ 'user_login' => $login, 'user_pass' => $PW, 'user_email' => $login . '@example.invalid', 'role' => $role ] );
    update_user_meta( $uid, '_educbt_school_id', $S );
    return (int) $uid;
};
$ou = $mk( 'zlc_officer', 'educbt_exam_officer' ); $tu = $mk( 'zlc_teacher', 'educbt_teacher' );
$wpdb->insert( "{$P}staff", [ 'school_id' => $S, 'staff_number' => 'ZLC/eo', 'wp_user_id' => $ou, 'first_name' => 'Zed', 'last_name' => 'ZLC', 'role_slug' => 'educbt_exam_officer', 'status' => 'active' ] ); $eo_staff = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}staff", [ 'school_id' => $S, 'staff_number' => 'ZLC/t', 'wp_user_id' => $tu, 'first_name' => 'Zed', 'last_name' => 'ZLC', 'role_slug' => 'educbt_teacher', 'status' => 'active' ] );

// A real examination series, created by the app's own service, so these papers sit in a timetable the way production papers do.
$ser = ( new \EduCBTPro\Services\ExamPaperService() )->create_series( $S, [ 'title' => 'ZZLC Series', 'series_type' => 'terminal', 'session_id' => $ses, 'term_id' => $trm ] );
$series_id = (int) ( $ser['series_id'] ?? $ser['id'] ?? 0 );
if ( $series_id <= 0 ) { fwrite( STDERR, 'could not create the fixture series: ' . json_encode( $ser ) . "\n" ); }
$paper = static function ( int $opens, ?int $closes, string $status, string $label ) use ( $wpdb, $P, $S, $subj, $cl, $q, $eo_staff, $g, $now, $series_id ): int {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'series_id' => $series_id, 'subject_id' => $subj, 'class_id' => (int) $cl['id'], 'level_id' => (int) $cl['level_id'], 'scheduled_at' => $g( $now + $opens ), 'closes_at' => $closes === null ? null : $g( $now + $closes ), 'duration_seconds' => 3600, 'question_count' => 1, 'total_marks' => 1, 'status' => $status, 'is_practice' => 0, 'delivery_mode' => 'cbt', 'requires_access_code' => 0, 'venue' => $label ] );
    $id = (int) $wpdb->insert_id;
    $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $id, 'question_id' => $q, 'sort_order' => 1, 'marks' => 1 ] );
    $wpdb->insert( "{$P}paper_invigilators", [ 'school_id' => $S, 'paper_id' => $id, 'staff_id' => $eo_staff, 'assigned_mode' => 'manual' ] );
    return $id;
};
$papers = [
    'unpublished' => $paper( 13 * 3600, 19 * 3600, 'scheduled', 'ZLC unpublished' ),
    'scheduled'   => $paper( 13 * 3600, 19 * 3600, 'published', 'ZLC scheduled' ),
    'live2'       => $paper( -2 * 3600, 4 * 3600, 'published', 'ZLC live with 2 writing' ),
    'live0'       => $paper( -2 * 3600, 4 * 3600, 'published', 'ZLC live nobody writing' ),
    'closed'      => $paper( -9 * 3600, -2 * 3600, 'closed', 'ZLC closed' ),
    'closed_pub'  => $paper( -9 * 3600, -2 * 3600, 'published', 'ZLC closed not swept' ),
];
$students = [];
foreach ( [ 's1', 's2', 's3', 's4' ] as $w ) {
    $uid = $mk( 'zlc_' . $w, 'educbt_student' );
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'wp_user_id' => $uid, 'login_username' => 'zlc_' . $w, 'first_name' => 'Zed', 'last_name' => 'ZLC', 'admission_number' => 'ZZLC/' . $w, 'registration_number' => 'ZZLC' . $w, 'class' => '', 'status' => 'active' ] );
    $sid = (int) $wpdb->insert_id;
    $wpdb->insert( "{$P}student_subjects", [ 'school_id' => $S, 'student_id' => $sid, 'subject_id' => $subj, 'session_id' => 0 ] );
    $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $sid, 'class_id' => (int) $cl['id'], 'session_id' => $ses, 'status' => 'active' ] );
    $students[ $w ] = [ 'login' => 'zlc_' . $w, 'id' => $sid ];
}
// two students mid-sitting on live2, one finished and graded on the closed paper
foreach ( [ 's1', 's2' ] as $w ) {
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $papers['live2'], 'student_id' => $students[ $w ]['id'], 'session_token' => bin2hex( random_bytes( 16 ) ), 'started_at' => $g( $now - 10 * 60 ), 'status' => 'in_progress', 'extension_seconds' => 0 ] );
    $aid = (int) $wpdb->insert_id;
    $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $aid, 'question_id' => $q, 'option_id' => (int) $wpdb->get_var( "SELECT id FROM {$P}question_options WHERE question_id = $q AND is_correct = 1" ) ] );
}
$wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $papers['closed'], 'student_id' => $students['s4']['id'], 'session_token' => bin2hex( random_bytes( 16 ) ), 'started_at' => $g( $now - 8 * 3600 ), 'submitted_at' => $g( $now - 7 * 3600 ), 'status' => 'graded', 'raw_score' => 1, 'max_score' => 1, 'percentage' => 100, 'graded_at' => $g( $now - 7 * 3600 ), 'submit_reason' => 'manual', 'extension_seconds' => 0 ] );
echo json_encode( [ 'school' => $S, 'subject' => $subj, 'papers' => $papers, 'students' => $students, 'officer' => 'zlc_officer', 'teacher' => 'zlc_teacher', 'pw' => $PW ] ) . "\n";
