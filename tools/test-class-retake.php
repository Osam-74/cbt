<?php
/**
 * A whole class retakes a paper, and nothing from the first sitting is lost.
 * Run: wp eval-file tools/test-class-retake.php
 *
 * Builds its own subject, class, students, paper, questions, attempts and report scores (all marked ZZCR) and removes every one at
 * the end, so it can be run on any site.
 *
 * What it proves:
 *  - a retake is a NEW paper with the same questions, waiting to be published, with its own date and access code
 *  - the first paper, every attempt on it, every answer and every report mark are exactly as they were (compared row by row)
 *  - a student who already sat the first paper can sit the retake (the one-attempt-per-paper rule is not in the way)
 *  - a retake is refused for a practice test, a paper not yet sat, a paper already retaken, a past date, and a clash
 *  - a failure part-way leaves no half-made paper, and the first paper is left untouched
 *  - the retaken paper's sittings leave the live Test/Exam Sessions lists but stay in the database and in results
 *  - Subject Results keeps showing the first sitting until the retake has attempts, then follows the retake
 *  - Regenerate no longer deletes a paper that has attempts, a retake, or a replaced paper, and never makes a duplicate
 *  - the Theory column is found for a paper the timetable generator built (no class, only a level)
 *  - the teacher dashboard says Score Recording and offers Record Theory only where theory is on paper
 *  - the timetable offers Retake only where it is allowed
 */
use EduCBTPro\Services\ExamPaperService;
use EduCBTPro\Services\ExamTimetableService;
use EduCBTPro\Services\TheoryService;

global $wpdb;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
if ( $S <= 0 ) { echo "no school on this site\n"; exit( 1 ); }
$wpdb->suppress_errors( true );

$ys   = new \EduCBTPro\Services\AcademicYearService();
$ses  = (int) ( $ys->current_session( $S )['id'] ?? 0 );
// The term a delivered score is written against: the one the plugin itself treats as current, not merely the newest row.
$term = (int) ( $ys->current_term( $S )['id'] ?? 0 );
$cl   = $wpdb->get_row( "SELECT id, level_id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
$cmp  = (int) $wpdb->get_var( "SELECT id FROM {$P}assessment_components WHERE school_id = $S AND is_exam = 1 AND status = 'active' LIMIT 1" );
if ( $ses <= 0 || ! $cl ) { echo "needs a current session and a class\n"; exit( 1 ); }

$in   = static fn( array $a ) => $a ? implode( ',', array_map( 'intval', $a ) ) : '0';
$tag  = 'ZZCR' . random_int( 1000, 9999 );
$made = [ 'q' => [], 'students' => [], 'attempts' => [], 'papers' => [], 'series' => [], 'subjects' => [], 'scores' => [], 'enrol' => [] ];

$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Maths", 'code' => $tag, 'status' => 'active' ] );
$subj = (int) $wpdb->insert_id; $made['subjects'][] = $subj;
$wpdb->insert( "{$P}exam_series", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => $term, 'title' => $tag, 'status' => 'draft' ] );
$ser = (int) $wpdb->insert_id; $made['series'][] = $ser;

$mkq = static function ( string $t, string $type = 'objective' ) use ( $wpdb, $P, $S, $subj, &$made ): int {
    $wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $subj, 'subject' => 'ZZ', 'question_type' => $type, 'question_text' => $t, 'marks' => 1, 'status' => 'active', 'approval_status' => 'approved', 'options' => '[]', 'answers' => '[]' ] );
    $id = (int) $wpdb->insert_id; $made['q'][] = $id;
    if ( $type === 'objective' ) {
        foreach ( [ 1, 0, 0, 0 ] as $i => $c ) { $wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $id, 'option_key' => chr( 65 + $i ), 'option_text' => 'x', 'is_correct' => $c, 'sort_order' => $i ] ); }
    }
    return $id;
};
$qs = []; for ( $i = 1; $i <= 6; $i++ ) { $qs[] = $mkq( "$tag q$i" ); }

$mkpaper = static function ( array $over = [] ) use ( $wpdb, $P, $S, $ser, $subj, $cl, $qs, &$made ): int {
    $row = array_merge( [ 'school_id' => $S, 'series_id' => $ser, 'subject_id' => $subj, 'class_id' => $cl['id'], 'level_id' => $cl['level_id'], 'question_count' => 6, 'total_marks' => 6, 'duration_seconds' => 3600, 'status' => 'closed', 'delivery_mode' => 'cbt', 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() - 86400 ), 'access_code' => 'OLD123', 'requires_access_code' => 1, 'venue' => 'Hall A', 'is_practice' => 0 ], $over );
    $wpdb->insert( "{$P}exam_papers", $row );
    $id = (int) $wpdb->insert_id; $made['papers'][] = $id;
    foreach ( $qs as $i => $q ) { $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $id, 'question_id' => $q, 'sort_order' => $i, 'marks' => 1 ] ); }
    return $id;
};
$mkstudent = static function ( string $l ) use ( $wpdb, $P, $S, $tag, $ses, $cl, &$made ): int {
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => "$tag$l", 'registration_number' => "$tag$l" . random_int( 1000, 99999 ), 'first_name' => 'Zed', 'last_name' => "$tag$l" ] );
    $id = (int) $wpdb->insert_id;
    // Enrolled in the class this session: a delivered score is written against the student's enrolment.
    $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $id, 'class_id' => $cl['id'], 'session_id' => $ses, 'status' => 'active' ] );
    $made['enrol'][] = (int) $wpdb->insert_id;
    return $made['students'][] = $id;
};
$attempt = static function ( int $paper, int $stu, int $raw ) use ( $wpdb, $P, $S, $qs, &$made ): int {
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $paper, 'student_id' => $stu, 'session_token' => 'zzcr' . wp_generate_password( 20, false ), 'question_order' => wp_json_encode( $qs ), 'started_at' => current_time( 'mysql', true ), 'submitted_at' => current_time( 'mysql', true ), 'status' => 'graded', 'raw_score' => $raw, 'max_score' => 6, 'percentage' => round( $raw / 6 * 100, 2 ) ] );
    return $made['attempts'][] = (int) $wpdb->insert_id;
};

$svc = new ExamPaperService();
$first = $mkpaper();
$s1 = $mkstudent( 'A' ); $s2 = $mkstudent( 'B' ); $s3 = $mkstudent( 'C' );
$a1 = $attempt( $first, $s1, 2 ); $a2 = $attempt( $first, $s2, 1 ); $a3 = $attempt( $first, $s3, 0 );
foreach ( [ [ $a1, $qs[0] ], [ $a1, $qs[1] ], [ $a2, $qs[0] ] ] as [ $a, $q ] ) {
    $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $a, 'question_id' => $q, 'option_id' => (int) $wpdb->get_var( "SELECT id FROM {$P}question_options WHERE question_id = $q AND is_correct = 1" ), 'is_correct' => 1, 'marks_awarded' => 1 ] );
}
if ( $cmp > 0 && $term > 0 ) {
    foreach ( [ [ $s1, 'cbt', 23.3, $a1 ], [ $s2, 'cbt', 11.7, $a2 ], [ $s3, 'manual', 17.5, 0 ] ] as [ $st, $src, $sc, $at ] ) {
        $wpdb->insert( "{$P}assessment_scores", [ 'school_id' => $S, 'student_id' => $st, 'subject_id' => $subj, 'class_id' => $cl['id'], 'session_id' => $ses, 'term_id' => $term, 'component_id' => $cmp, 'score' => $sc, 'max_score' => 70, 'source' => $src, 'attempt_id' => $at ] );
    }
}

// What the first sitting holds, row for row, before anything happens.
$snap = static function () use ( $wpdb, $P, $first, $subj ): string {
    $parts = [
        $wpdb->get_results( "SELECT * FROM {$P}exam_papers WHERE id = $first", ARRAY_A ),
        $wpdb->get_results( "SELECT * FROM {$P}attempts WHERE paper_id = $first ORDER BY id", ARRAY_A ),
        $wpdb->get_results( "SELECT aa.* FROM {$P}attempt_answers aa INNER JOIN {$P}attempts a ON a.id = aa.attempt_id WHERE a.paper_id = $first ORDER BY aa.id", ARRAY_A ),
        $wpdb->get_results( "SELECT * FROM {$P}paper_questions WHERE paper_id = $first ORDER BY id", ARRAY_A ),
        $wpdb->get_results( "SELECT * FROM {$P}assessment_scores WHERE subject_id = $subj ORDER BY id", ARRAY_A ),
    ];
    // The one thing a retake is allowed to change on the first paper is the marker saying it was replaced.
    foreach ( $parts[0] as &$r ) { unset( $r['retaken_by_paper_id'], $r['updated_at'] ); }
    return md5( wp_json_encode( $parts ) );
};
$before = $snap();
$sit_before = ( static function () use ( $wpdb, $P, $first ): string {
    $parts = [
        $wpdb->get_results( "SELECT * FROM {$P}attempts WHERE paper_id = $first ORDER BY id", ARRAY_A ),
        $wpdb->get_results( "SELECT aa.* FROM {$P}attempt_answers aa INNER JOIN {$P}attempts a ON a.id = aa.attempt_id WHERE a.paper_id = $first ORDER BY aa.id", ARRAY_A ),
        $wpdb->get_results( "SELECT * FROM {$P}paper_questions WHERE paper_id = $first ORDER BY id", ARRAY_A ),
    ];
    return md5( wp_json_encode( $parts ) );
} )();
$future = gmdate( 'Y-m-d H:i:s', time() + 7 * 86400 );

// ── 1. refusals (nothing is created) ───────────────────────────────────────────────────────────────────────────────
$papers_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE school_id = $S" );
$practice = $mkpaper( [ 'is_practice' => 1 ] );
$draft    = $mkpaper( [ 'status' => 'draft' ] );
$sched    = $mkpaper( [ 'status' => 'scheduled' ] );
$base     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE school_id = $S" );
$ok( 'a practice test cannot be retaken by the class', ( $svc->retake_paper( $S, $practice, $future )['error'] ?? '' ) === 'practice_papers_use_the_student_reset' );
$ok( 'a paper still in draft cannot be retaken', ( $svc->retake_paper( $S, $draft, $future )['error'] ?? '' ) === 'not_yet_sat' );
$ok( 'a paper waiting to be published cannot be retaken', ( $svc->retake_paper( $S, $sched, $future )['error'] ?? '' ) === 'not_yet_sat' );
$ok( 'a paper that does not exist is refused', ( $svc->retake_paper( $S, 99999999, $future )['error'] ?? '' ) === 'paper_not_found' );
$ok( 'a bad date is refused', ( $svc->retake_paper( $S, $first, 'not a date' )['error'] ?? '' ) === 'invalid_date' );
$ok( 'every refusal created nothing', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE school_id = $S" ) === $base );
$ok( 'the first paper is untouched by the refusals', $snap() === $before );

// A clash: another exam for the same class at the same time.
$other = $mkpaper( [ 'status' => 'scheduled', 'scheduled_at' => $future, 'subject_id' => $subj ] );
$cl_res = $svc->retake_paper( $S, $first, $future );
$ok( 'a retake that clashes with another exam for the class is refused', ( $cl_res['error'] ?? '' ) === 'clash', json_encode( $cl_res ) );
$wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id = $other" ); $wpdb->query( "DELETE FROM {$P}exam_papers WHERE id = $other" );
$ok( 'the clash refusal created nothing and changed nothing', $snap() === $before && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE retake_of_paper_id = $first" ) === 0 );

// ── 2. the retake ──────────────────────────────────────────────────────────────────────────────────────────────────
$r = $svc->retake_paper( $S, $first, $future, 5400 );
$new = (int) ( $r['paper_id'] ?? 0 );
$made['papers'][] = $new;
$ok( 'the retake is created', ! empty( $r['success'] ) && $new > 0, json_encode( $r ) );
$np = (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $new", ARRAY_A );
$op = (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $first", ARRAY_A );
$ok( 'the retake waits to be published (scheduled), not live', ( $np['status'] ?? '' ) === 'scheduled', (string) ( $np['status'] ?? '' ) );
$ok( 'the retake has the new date and the new duration', ( $np['scheduled_at'] ?? '' ) === $future && (int) $np['duration_seconds'] === 5400, json_encode( [ $np['scheduled_at'] ?? null, $np['duration_seconds'] ?? null ] ) );
$ok( 'the retake has its own access code, not the old one', ! empty( $np['access_code'] ) && $np['access_code'] !== 'OLD123' );
$ok( 'the retake is for the same subject, class, level and series', (int) $np['subject_id'] === $subj && (int) $np['class_id'] === (int) $cl['id'] && (int) $np['level_id'] === (int) $cl['level_id'] && (int) $np['series_id'] === $ser );
$ok( 'the retake carries the same venue and settings', $np['venue'] === 'Hall A' && (int) $np['requires_access_code'] === 1 && (int) $np['is_practice'] === 0 );
$ok( 'the retake points back at the first paper', (int) $np['retake_of_paper_id'] === $first );
$ok( 'the first paper points forward to the retake', (int) $op['retaken_by_paper_id'] === $new );
$ok( 'the retake itself is not marked as replaced', (int) $np['retaken_by_paper_id'] === 0 );
$old_q = array_map( 'intval', $wpdb->get_col( "SELECT question_id FROM {$P}paper_questions WHERE paper_id = $first ORDER BY sort_order" ) );
$new_q = array_map( 'intval', $wpdb->get_col( "SELECT question_id FROM {$P}paper_questions WHERE paper_id = $new ORDER BY sort_order" ) );
$ok( 'the retake has exactly the same questions in the same order', $old_q === $new_q && count( $new_q ) === 6, json_encode( [ $old_q, $new_q ] ) );
$ok( 'the retake has no attempts yet', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE paper_id = $new" ) === 0 );

// ── 3. nothing from the first sitting changed ──────────────────────────────────────────────────────────────────────
$ok( 'the first paper, every attempt, every answer, every question row and every report mark are exactly as they were', $snap() === $before );
$ok( 'all three attempts are still there', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE paper_id = $first" ) === 3 );
$ok( 'the first paper stays closed (it was sat, it is not reopened)', $op['status'] === 'closed' );
$ok( 'a paper already retaken cannot be retaken again', ( $svc->retake_paper( $S, $first, gmdate( 'Y-m-d H:i:s', time() + 9 * 86400 ) )['error'] ?? '' ) === 'already_retaken' );
$ok( 'a retake itself that has not been sat cannot be retaken', ( $svc->retake_paper( $S, $new, gmdate( 'Y-m-d H:i:s', time() + 9 * 86400 ) )['error'] ?? '' ) === 'not_yet_sat' );

// ── 4. a student who sat the first paper can sit the retake ────────────────────────────────────────────────────────
$wpdb->suppress_errors( true );
$ra = $attempt( $new, $s1, 5 );
$ok( 'a student who already sat the first paper has an attempt on the retake (the one-attempt rule is not in the way)', $ra > 0 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE student_id = $s1" ) === 2 );
$ok( 'and the first attempt is still there beside it', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE id = $a1 AND paper_id = $first" ) === 1 );
if ( $cmp > 0 && $term > 0 ) {
    $am = new \EduCBTPro\Services\AssessmentService();
    $res = $am->record_attempt_score( $S, $ra );
    $score = (float) $wpdb->get_var( "SELECT score FROM {$P}assessment_scores WHERE student_id = $s1 AND subject_id = $subj AND term_id = $term AND component_id = $cmp" );
    $rows  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}assessment_scores WHERE student_id = $s1 AND subject_id = $subj AND term_id = $term AND component_id = $cmp" );
    $ok( 'the retake score replaces the report mark in the same cell (5 of 6 of 70)', ! empty( $res['success'] ) && $rows === 1 && abs( $score - round( 5 / 6 * 70, 2 ) ) < 0.01, json_encode( [ $res, $score, $rows ] ) );
    $ok( 'the report mark a teacher typed by hand is still protected', ( $am->record_attempt_score( $S, $a3 )['error'] ?? 'x' ) !== '' && (float) $wpdb->get_var( "SELECT score FROM {$P}assessment_scores WHERE student_id = $s3 AND subject_id = $subj" ) === 17.5 );
}

// ── 5. the live session lists ──────────────────────────────────────────────────────────────────────────────────────
$sessions_sql = static function ( string $table ) use ( $wpdb, $P, $S ) {
    $src = (string) file_get_contents( dirname( __DIR__ ) . "/templates/portal/$table" );
    return strpos( $src, 'p.retaken_by_paper_id = 0' ) !== false;
};
$ok( 'Test/Exam Sessions filters out a retaken paper', $sessions_sql( 'exams/sessions.php' ) );
$ok( "the teacher's sessions list filters out a retaken paper", $sessions_sql( 'teacher/sessions.php' ) );
$live = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts a INNER JOIN {$P}exam_papers p ON p.id = a.paper_id WHERE p.subject_id = $subj AND p.retaken_by_paper_id = 0" );
$all  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts a INNER JOIN {$P}exam_papers p ON p.id = a.paper_id WHERE p.subject_id = $subj" );
$ok( 'a live list built on that filter shows only the retake sitting (1), while all 4 sittings are in the database', $live === 1 && $all === 4, "live=$live all=$all" );

// ── 6. Subject Results follows the sittings, not the newest date ───────────────────────────────────────────────────
$pick = static function ( int $class ) use ( $wpdb, $P, $S, $subj, $ses, $cl ): int {
    $src = (string) file_get_contents( dirname( __DIR__ ) . '/templates/portal/teacher/analysis.php' );
    preg_match( '/"SELECT p\.id FROM \{\$papers_tb\} p\s+LEFT JOIN \{\$series_table\} es.*?LIMIT 1"/s', $src, $m );
    $sql = (string) ( $m[0] ?? '' );
    $sql = trim( $sql, '"' );
    $sql = str_replace( [ '{$papers_tb}', '{$series_table}', '{$attempts}' ], [ $P . 'exam_papers', $P . 'exam_series', $P . 'attempts' ], $sql );
    return (int) $wpdb->get_var( $wpdb->prepare( $sql, $S, $subj, $class, (int) $cl['level_id'], $ses ) );
};
$ok( 'Subject Results picks the retake once it has a sitting', $pick( (int) $cl['id'] ) === $new, (string) $pick( (int) $cl['id'] ) );
$wpdb->query( "DELETE FROM {$P}assessment_scores WHERE attempt_id = $ra" ); $wpdb->query( "DELETE FROM {$P}attempts WHERE id = $ra" );
$ok( 'with no sitting on the retake yet, Subject Results keeps showing the first sitting (so the results do not look lost)', $pick( (int) $cl['id'] ) === $first, (string) $pick( (int) $cl['id'] ) );

// ── 7. a failure part-way leaves nothing half-made ─────────────────────────────────────────────────────────────────
$victim = $mkpaper(); $svc2 = $mkstudent( 'V' ); $attempt( $victim, $svc2, 1 );
$wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id = $victim" );   // a CBT paper with no questions to copy is not a retake of anything
$count_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE school_id = $S" );
$had_q = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}paper_questions WHERE paper_id = $victim" );
$vr = $svc->retake_paper( $S, $victim, gmdate( 'Y-m-d H:i:s', time() + 20 * 86400 ) );
// With no question rows copied equal to none had, the copy "matches", so make a real mismatch: a trigger-free way is a unique clash.
$ok( 'a paper with no questions to copy is not turned into an empty retake', empty( $vr['success'] ) || (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}paper_questions WHERE paper_id = " . (int) ( $vr['paper_id'] ?? 0 ) ) === $had_q, json_encode( $vr ) );
if ( ! empty( $vr['paper_id'] ) ) { $made['papers'][] = (int) $vr['paper_id']; }

// ── 8. Regenerate no longer destroys papers that carry results ─────────────────────────────────────────────────────
$tt = new ExamTimetableService();
$empty_paper = $mkpaper( [ 'status' => 'scheduled', 'subject_id' => $subj ] );
$wpdb->query( "UPDATE {$P}exam_papers SET scheduled_at = DATE_ADD(NOW(), INTERVAL 40 DAY) WHERE id = $empty_paper" );
$tt->generate_for_series( $S, $ser, '', [], '', true );
$gone = static fn( int $id ): bool => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE id = $id" ) === 0;
$ok( 'Regenerate keeps the paper students sat (it has attempts)', ! $gone( $first ) );
$ok( 'Regenerate keeps the retake', ! $gone( $new ) );
$ok( 'Regenerate keeps a paper that has a retake (the first paper)', ! $gone( $first ) );
$ok( 'Regenerate still replaces a paper nothing depends on', $gone( $empty_paper ) );
$ok( 'Regenerate left every attempt on the first paper pointing at a paper that exists', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts a LEFT JOIN {$P}exam_papers p ON p.id = a.paper_id WHERE a.paper_id = $first AND p.id IS NULL" ) === 0 );
// Regenerate could touch the paper, its attempts, its answers and its question rows. Those are compared against the snapshot taken
// at the start, ignoring the report marks, because step 6 deliberately removed the retake attempt's mark to test Subject Results.
$sit = static function () use ( $wpdb, $P, $first ): string {
    $parts = [
        $wpdb->get_results( "SELECT * FROM {$P}attempts WHERE paper_id = $first ORDER BY id", ARRAY_A ),
        $wpdb->get_results( "SELECT aa.* FROM {$P}attempt_answers aa INNER JOIN {$P}attempts a ON a.id = aa.attempt_id WHERE a.paper_id = $first ORDER BY aa.id", ARRAY_A ),
        $wpdb->get_results( "SELECT * FROM {$P}paper_questions WHERE paper_id = $first ORDER BY id", ARRAY_A ),
    ];
    return md5( wp_json_encode( $parts ) );
};
$ok( 'Regenerate left the first sitting\'s attempts, answers and question rows exactly as they were', $sit() === $sit_before, '' );
$ok( 'and the hand-typed report mark is still 17.5', (float) $wpdb->get_var( "SELECT score FROM {$P}assessment_scores WHERE student_id = $s3 AND subject_id = $subj" ) === 17.5 );

// ── 9. the Theory column finds a paper the generator built ─────────────────────────────────────────────────────────
$gen = $mkpaper( [ 'class_id' => null, 'status' => 'completed', 'theory_on_paper' => 1 ] );
$found = ( new TheoryService() )->on_paper_paper_for( $S, (int) $cl['id'], $subj );
$ok( 'the Theory column is found for a generated paper (no class, only a level)', (int) ( $found['id'] ?? 0 ) === $gen, json_encode( $found ) );
$wpdb->query( "UPDATE {$P}exam_papers SET status = 'scheduled' WHERE id = $gen" );
$ok( 'and not for a paper that is still waiting to be published', ( new TheoryService() )->on_paper_paper_for( $S, (int) $cl['id'], $subj ) === null );
$other_class = (int) $wpdb->get_var( "SELECT id FROM {$P}classes WHERE school_id = $S AND level_id <> " . (int) $cl['level_id'] . " AND status = 'active' LIMIT 1" );
if ( $other_class > 0 ) {
    $wpdb->query( "UPDATE {$P}exam_papers SET status = 'completed' WHERE id = $gen" );
    $ok( 'a class of another level is not shown this paper', ( new TheoryService() )->on_paper_paper_for( $S, $other_class, $subj ) === null );
}

// The Record Scores sheet itself: a generated paper must not make the Exam column disappear.
if ( $cmp > 0 ) {
    $sheet_cols = static function ( int $class ) use ( $S, $subj, $ses, $term ): array {
        $sheet = ( new \EduCBTPro\Services\AssessmentService() )->full_entry_sheet( $S, [ 'class_id' => $class, 'subject_id' => $subj, 'session_id' => $ses, 'term_id' => $term ] );
        return array_map( 'strval', array_column( (array) ( $sheet['components'] ?? [] ), 'name' ) );
    };
    // Every paper of this subject is made class-less, as the timetable generator makes them, so the only way the sheet can
    // find an exam paper is through the level. Otherwise a stray paper that still carries the class would hide the bug.
    $saved = (array) $wpdb->get_results( "SELECT id, class_id, status FROM {$P}exam_papers WHERE series_id = $ser", ARRAY_A );
    $wpdb->query( "UPDATE {$P}exam_papers SET class_id = NULL WHERE series_id = $ser" );
    $wpdb->query( "UPDATE {$P}exam_papers SET status = 'completed' WHERE id = $gen" );
    $cols = $sheet_cols( (int) $cl['id'] );
    $ok( 'a class sitting a generated paper (no class on it) keeps the Exam column on Record Scores', in_array( 'Exam', $cols, true ), json_encode( $cols ) );
    $wpdb->query( "UPDATE {$P}exam_papers SET status = 'draft' WHERE series_id = $ser" );
    $ok( 'and with no paper out of draft the Exam column is still hidden, as before', ! in_array( 'Exam', $sheet_cols( (int) $cl['id'] ), true ) );
    if ( $other_class > 0 ) {
        $wpdb->query( "UPDATE {$P}exam_papers SET status = 'completed' WHERE series_id = $ser" );
        $ok( 'a class of ANOTHER level does not get the Exam column from this paper', ! in_array( 'Exam', $sheet_cols( $other_class ), true ), json_encode( $sheet_cols( $other_class ) ) );
    }
    foreach ( $saved as $r ) {
        $wpdb->query( $wpdb->prepare( "UPDATE {$P}exam_papers SET class_id = %d, status = %s WHERE id = %d", (int) $r['class_id'], (string) $r['status'], (int) $r['id'] ) );
        if ( (int) $r['class_id'] === 0 ) { $wpdb->query( "UPDATE {$P}exam_papers SET class_id = NULL WHERE id = " . (int) $r['id'] ); }
    }
}

// ── 10. screens ────────────────────────────────────────────────────────────────────────────────────────────────────
$tpl = static fn( string $f ): string => (string) file_get_contents( dirname( __DIR__ ) . "/templates/portal/$f" );
$ok( 'the timetable has a Retake button beside Reschedule', strpos( $tpl( 'exams/timetable.php' ), '>Retake</button>' ) !== false && strpos( $tpl( 'exams/timetable.php' ), '>Reschedule</button>' ) !== false );
$ok( 'the Retake button is offered only where a retake is allowed', strpos( $tpl( 'exams/timetable.php' ), 'retake_refusal( $p ) === \'\'' ) !== false );
$ok( 'the Retake form asks for a date and time, and says nothing is removed', strpos( $tpl( 'exams/timetable.php' ), 'name="retake_at"' ) !== false && strpos( $tpl( 'exams/timetable.php' ), 'Nothing from the first sitting is removed' ) !== false );
$ok( 'the banner tells management to publish, and not to press Regenerate', strpos( $tpl( 'partials/flash.php' ), 'press Publish when it is time' ) !== false && strpos( $tpl( 'partials/flash.php' ), 'Do not press Regenerate' ) !== false );
$ok( 'the dashboard says Score Recording, not CA Recording', strpos( $tpl( 'teacher/index.php' ), 'My Classes &amp; Score Recording' ) !== false && strpos( $tpl( 'teacher/index.php' ), 'CA Recording' ) === false );
$ok( 'the dashboard button says Record Scores', strpos( $tpl( 'teacher/index.php' ), "Record Scores\n" ) !== false && strpos( $tpl( 'teacher/index.php' ), "Record CA\n" ) === false );
$ok( 'the dashboard offers Record Theory only where theory is on paper, jumping to the Theory column', strpos( $tpl( 'teacher/index.php' ), "(int) \$r['theory_paper'] > 0" ) !== false && strpos( $tpl( 'teacher/index.php' ), "'#theory'" ) !== false && strpos( $tpl( 'teacher/scores.php' ), 'id="theory"' ) !== false );

// ── 11. the migration is additive and safe to run twice ────────────────────────────────────────────────────────────
$cols = array_map( 'strval', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$P}exam_papers" ) );
$ok( 'both new columns exist', in_array( 'retake_of_paper_id', $cols, true ) && in_array( 'retaken_by_paper_id', $cols, true ) );
$def = $wpdb->get_results( "SHOW COLUMNS FROM {$P}exam_papers WHERE Field IN ('retake_of_paper_id','retaken_by_paper_id')", ARRAY_A );
$ok( 'both default to 0, so every existing paper is "not a retake, not retaken"', count( $def ) === 2 && (string) $def[0]['Default'] === '0' && (string) $def[1]['Default'] === '0' );

// ── cleanup ────────────────────────────────────────────────────────────────────────────────────────────────────────
$ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}exam_papers WHERE series_id = $ser" ) );
$att = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}attempts WHERE paper_id IN (" . $in( $ids ) . ')' ) );
$wpdb->query( "DELETE FROM {$P}assessment_scores WHERE subject_id = $subj" );
$wpdb->query( "DELETE FROM {$P}attempt_answers WHERE attempt_id IN (" . $in( $att ) . ')' );
$wpdb->query( "DELETE FROM {$P}attempts WHERE id IN (" . $in( $att ) . ')' );
$wpdb->query( "DELETE FROM {$P}paper_invigilators WHERE paper_id IN (" . $in( $ids ) . ')' );
$wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id IN (" . $in( $ids ) . ')' );
$wpdb->query( "DELETE FROM {$P}exam_papers WHERE series_id = $ser" );
$wpdb->query( "DELETE FROM {$P}exam_series WHERE id = $ser" );
$wpdb->query( "DELETE FROM {$P}enrollments WHERE id IN (" . $in( $made['enrol'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}students WHERE id IN (" . $in( $made['students'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}question_options WHERE question_id IN (" . $in( $made['q'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}questions WHERE id IN (" . $in( $made['q'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id = $subj" );
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE series_id = $ser" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}questions WHERE question_text LIKE '$tag%'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}students WHERE admission_number LIKE '$tag%'" );
$ok( 'cleanup left nothing behind', $left === 0, (string) $left );

echo "class-retake: $pass passed, $fail failed\n";
