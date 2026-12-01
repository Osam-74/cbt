<?php
/**
 * Throwaway fixtures for the real-browser timing check. Run: wp eval-file tools/setup-exam-timing-fixtures.php [teardown]
 * Makes real student logins (zet_s1.., password ZetTest#2026x), a subject, one usable question and published papers placed on
 * the day's timeline relative to the real now, so the exam page's on-screen countdown can be read as a student would see it.
 * Prints JSON describing what it made. "teardown" removes everything it made (everything is marked ZZET).
 */
global $wpdb;
$P = $wpdb->prefix . 'educbt_'; $PW = 'ZetTest#2026x';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
$wpdb->suppress_errors( true );

if ( ( $args[0] ?? '' ) === 'teardown' || in_array( 'teardown', $GLOBALS['argv'] ?? [], true ) ) {
    $subs = (array) $wpdb->get_col( "SELECT id FROM {$P}subjects_v2 WHERE code = 'ZZETB'" );
    foreach ( $subs as $sid ) {
        $pids = (array) $wpdb->get_col( "SELECT id FROM {$P}exam_papers WHERE subject_id = " . (int) $sid );
        foreach ( $pids as $pid ) {
            $aids = (array) $wpdb->get_col( "SELECT id FROM {$P}attempts WHERE paper_id = " . (int) $pid );
            foreach ( $aids as $a ) { $wpdb->query( "DELETE FROM {$P}attempt_answers WHERE attempt_id = " . (int) $a ); $wpdb->query( "DELETE FROM {$P}attempt_events WHERE attempt_id = " . (int) $a ); }
            $wpdb->query( "DELETE FROM {$P}attempts WHERE paper_id = " . (int) $pid );
            $wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id = " . (int) $pid );
            $wpdb->query( "DELETE FROM {$P}paper_invigilators WHERE paper_id = " . (int) $pid );
        }
        $wpdb->query( "DELETE FROM {$P}exam_papers WHERE subject_id = " . (int) $sid );
        $qs = (array) $wpdb->get_col( "SELECT id FROM {$P}questions WHERE subject_id = " . (int) $sid );
        foreach ( $qs as $q ) { $wpdb->query( "DELETE FROM {$P}question_options WHERE question_id = " . (int) $q ); }
        $wpdb->query( "DELETE FROM {$P}questions WHERE subject_id = " . (int) $sid );
        $wpdb->query( "DELETE FROM {$P}question_sets WHERE subject_id = " . (int) $sid );
        $wpdb->query( "DELETE FROM {$P}student_subjects WHERE subject_id = " . (int) $sid );
        $wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id = " . (int) $sid );
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( (array) $wpdb->get_results( "SELECT id, wp_user_id FROM {$P}students WHERE admission_number LIKE 'ZZET/%'", ARRAY_A ) as $st ) {
        $wpdb->query( "DELETE FROM {$P}students WHERE id = " . (int) $st['id'] );
        if ( (int) $st['wp_user_id'] > 0 ) { wp_delete_user( (int) $st['wp_user_id'] ); }
    }
    echo "removed\n"; return;
}

$cl = $wpdb->get_row( "SELECT id, level_id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => 'ZZET Browser Maths', 'code' => 'ZZETB', 'status' => 'active' ] ); $subj = (int) $wpdb->insert_id;
$ys = new \EduCBTPro\Services\AcademicYearService(); $ses = (int) ( $ys->current_session( $S )['id'] ?? 0 ); $trm = (int) ( $ys->current_term( $S )['id'] ?? 0 );
$wpdb->insert( "{$P}question_sets", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => $trm, 'subject_id' => $subj, 'level_id' => (int) $cl['level_id'], 'department_id' => 0, 'exam_type' => 'objective', 'status' => 'approved', 'delivery_mode' => 'cbt', 'teacher_id' => 1, 'default_marks' => 1, 'min_required' => 1, 'series_id' => 0 ] ); $set = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $subj, 'subject' => 'ZZ', 'question_set_id' => $set, 'question_type' => 'single_choice', 'question_text' => 'ZZET: what is 2 + 2?', 'marks' => 1, 'status' => 'active', 'approval_status' => 'approved', 'options' => '[]', 'answers' => '[]' ] ); $q = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $q, 'option_text' => '4', 'is_correct' => 1, 'sort_order' => 1 ] );
$wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $q, 'option_text' => '5', 'is_correct' => 0, 'sort_order' => 2 ] );
$staff = (int) $wpdb->get_var( "SELECT id FROM {$P}staff WHERE school_id = $S LIMIT 1" );
$g = static fn( int $t ): string => gmdate( 'Y-m-d H:i:s', $t ); $now = time();

$paper = static function ( int $opens_in, int $closes_in, int $minutes ) use ( $wpdb, $P, $S, $subj, $cl, $q, $staff, $g, $now ): int {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'subject_id' => $subj, 'class_id' => (int) $cl['id'], 'level_id' => (int) $cl['level_id'], 'scheduled_at' => $g( $now + $opens_in ), 'closes_at' => $g( $now + $closes_in ), 'duration_seconds' => $minutes * 60, 'question_count' => 1, 'total_marks' => 1, 'status' => 'published', 'is_practice' => 0, 'delivery_mode' => 'cbt', 'requires_access_code' => 0 ] );
    $id = (int) $wpdb->insert_id;
    $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $id, 'question_id' => $q, 'sort_order' => 1, 'marks' => 1 ] );
    $wpdb->insert( "{$P}paper_invigilators", [ 'school_id' => $S, 'paper_id' => $id, 'staff_id' => $staff, 'assigned_mode' => 'manual' ] );
    return $id;
};
// FULL: opened 90 min ago, closes in 4.5 hours, 60 minute student time -> a fresh start sees ~60:00
// LATE: opened 5.5 hours ago, closes in 30 minutes, 60 minute student time -> a fresh start must see ~30:00, never 60:00
// SOON: opens in 13 hours (published the evening before) -> must not open
$papers = [ 'full' => $paper( -90 * 60, 270 * 60, 60 ), 'late' => $paper( -330 * 60, 30 * 60, 60 ), 'soon' => $paper( 13 * 3600, 19 * 3600, 60 ), 'closed' => $paper( -400 * 60, -1 * 60, 60 ) ];

$students = [];
foreach ( [ 'full', 'late', 'soon', 'closed', 'refresh' ] as $i => $who ) {
    $login = 'zet_' . $who;
    $uid = wp_insert_user( [ 'user_login' => $login, 'user_pass' => $PW, 'user_email' => $login . '@example.invalid', 'role' => 'educbt_student' ] );
    update_user_meta( $uid, '_educbt_school_id', $S );
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'wp_user_id' => $uid, 'login_username' => $login, 'first_name' => 'Zed', 'last_name' => 'ET' . $who, 'admission_number' => 'ZZET/' . $who, 'registration_number' => 'ZZET' . $who, 'class' => '', 'status' => 'active' ] );
    $sid = (int) $wpdb->insert_id;
    $wpdb->insert( "{$P}student_subjects", [ 'school_id' => $S, 'student_id' => $sid, 'subject_id' => $subj, 'session_id' => 0 ] );
    $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $sid, 'class_id' => (int) $cl['id'], 'session_id' => $ses, 'status' => 'active' ] );
    $students[ $who ] = [ 'login' => $login, 'id' => $sid ];
}
echo json_encode( [ 'school' => $S, 'subject' => $subj, 'papers' => $papers, 'students' => $students ] ) . "\n";
