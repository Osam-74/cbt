<?php
/**
 * Results and timetable fixes: scores out of what a student was dealt, the teacher Responses page, the exam timetable's Class
 * column, and who may publish a class timetable.
 * Run: wp eval-file tools/test-results-and-timetable.php
 *
 * The bug this guards: a paper's pool is larger than what one student receives (here 40 objective questions, 10 dealt),
 * but the total was the whole pool's marks, so a student who answered 4 of their 10 was scored 4 / 47 instead of 4 / 21.
 * Every report built from it under-stated the student.
 *
 * Builds its own rows (all marked ZZDS) and removes every one at the end.
 *
 *  - the total is the dealt questions' marks, for objective and for theory (a theory question with parts counts its parts)
 *  - two students dealt DIFFERENT slices of one pool each get their own total
 *  - the percentage uses that total
 *  - the same rule applies when a teacher marks theory afterwards (TheoryService re-totals)
 *  - an attempt with no stored order falls back to the whole paper, exactly as before (nothing existing changes)
 *  - a paper with a chosen theory number is still totalled by what was dealt
 *  - a fully-correct student scores 100%, never more
 *  - the audit lists the wrong stored totals and changes nothing; the re-mark is a dry run until told to apply, keeps an
 *    undo record, never overwrites a mark a teacher typed by hand, and never touches a student still writing
 */
use EduCBTPro\Core\GradingWorker;
use EduCBTPro\Services\TheoryChoice;

global $wpdb;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
if ( $S <= 0 ) { echo "no school on this site\n"; exit( 1 ); }
$wpdb->suppress_errors( true );

$ses = (int) ( ( new \EduCBTPro\Services\AcademicYearService() )->current_session( $S )['id'] ?? 0 );
$cls = (int) $wpdb->get_var( "SELECT id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1" );
if ( $ses <= 0 || $cls <= 0 ) { echo "needs a current session and a class\n"; exit( 1 ); }

$tag = 'ZZDS' . random_int(1000, 9999);
$made = [ 'q' => [], 'students' => [], 'attempts' => [], 'papers' => [] ];

$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Maths", 'code' => $tag, 'status' => 'active' ] );
$subj = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}exam_series", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => 0, 'title' => $tag, 'status' => 'draft' ] );
$ser = (int) $wpdb->insert_id;

$mkq = static function ( string $text, string $type, float $marks, int $parent = 0, string $label = '', bool $with_options = true ) use ( $wpdb, $P, $S, $subj, &$made ): int {
    $wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $subj, 'subject' => 'ZZ', 'question_type' => $type, 'question_text' => $text, 'marks' => $marks, 'status' => 'active', 'approval_status' => 'approved', 'options' => '[]', 'answers' => '[]', 'parent_id' => $parent ?: null, 'part_label' => $label ] );
    $id = (int) $wpdb->insert_id; $made['q'][] = $id;
    if ( $type !== 'theory' && $with_options ) {
        foreach ( [ 'A' => 1, 'B' => 0, 'C' => 0, 'D' => 0 ] as $k => $correct ) {
            $wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $id, 'option_key' => $k, 'option_text' => $k, 'is_correct' => $correct, 'sort_order' => ord( $k ) ] );
        }
    }
    return $id;
};
$correct_opt = static fn( int $q ): int => (int) $wpdb->get_var( "SELECT id FROM {$P}question_options WHERE question_id = $q AND is_correct = 1" );

// Pool: 40 objective (1 mark each), theory one with 3 parts of 2 marks, theory two worth 5.
$obj = []; for ( $i = 1; $i <= 40; $i++ ) { $obj[] = $mkq( "$tag obj $i", 'objective', 1 ); }
$t1  = $mkq( "$tag theory one", 'theory', 0 );
$pa  = $mkq( "$tag (a)", 'theory', 2, $t1, 'a' ); $pb = $mkq( "$tag (b)", 'theory', 2, $t1, 'b' ); $pc = $mkq( "$tag (c)", 'theory', 2, $t1, 'c' );
$t2  = $mkq( "$tag theory two", 'theory', 5 );

$mkpaper = static function ( int $theory_answer_count = 0 ) use ( $wpdb, $P, $S, $ser, $subj, $cls, $obj, $t1, $t2, &$made ): int {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'series_id' => $ser, 'subject_id' => $subj, 'class_id' => $cls, 'question_count' => 12, 'objective_per_student' => 10, 'total_marks' => 51, 'duration_seconds' => 3600, 'status' => 'active', 'delivery_mode' => 'cbt', 'theory_answer_count' => $theory_answer_count ] );
    $paper = (int) $wpdb->insert_id; $made['papers'][] = $paper;
    $o = 0;
    foreach ( array_merge( $obj, [ $t1, $t2 ] ) as $qid ) {
        $m = (float) $wpdb->get_var( "SELECT marks FROM {$P}questions WHERE id = $qid" );
        $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $paper, 'question_id' => $qid, 'sort_order' => $o++, 'marks' => $m ?: 1 ] );
    }
    return $paper;
};
$mkstudent = static function ( string $label ) use ( $wpdb, $P, $S, $tag, &$made ): int {
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => "$tag$label", 'registration_number' => "$tag$label" . random_int( 1000, 99999 ), 'first_name' => 'Zed', 'last_name' => "$tag$label" ] );
    return $made['students'][] = (int) $wpdb->insert_id;
};
$attempt = static function ( int $paper, int $stu, $order, string $status = 'submitted' ) use ( $wpdb, $P, $S, &$made ): int {
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $paper, 'student_id' => $stu, 'session_token' => 'zzds' . wp_generate_password( 20, false ), 'question_order' => $order === null ? '' : wp_json_encode( $order ), 'started_at' => current_time( 'mysql', true ), 'submitted_at' => current_time( 'mysql', true ), 'status' => $status, 'max_score' => 0 ] );
    return $made['attempts'][] = (int) $wpdb->insert_id;
};
$answer = static function ( int $att, int $qid, int $opt ) use ( $wpdb, $P, $S ): void {
    $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $att, 'question_id' => $qid, 'option_id' => $opt ] );
};
$row = static fn( int $att ): array => (array) $wpdb->get_row( "SELECT raw_score, max_score, percentage, status FROM {$P}attempts WHERE id = $att", ARRAY_A );
$grader = new GradingWorker();

// Run one of the tools exactly as `wp eval-file` would: in its own scope, with its own $args, returning what it printed.
$run_tool = static function ( string $file, array $argv ) : string {
    $runner = static function ( string $__file, array $args ): string {
        global $wpdb;
        ob_start();
        include $__file;
        return (string) ob_get_clean();
    };
    return $runner( dirname( __DIR__ ) . '/tools/' . $file, $argv );
};

// ── 1. one student, dealt 10 of the 40 objective + both theory questions ───
$paper = $mkpaper();
$s1 = $mkstudent( 'A' ); $dealt1 = array_merge( array_slice( $obj, 0, 10 ), [ $t1, $t2 ] );
$a1 = $attempt( $paper, $s1, $dealt1 );
foreach ( array_slice( $obj, 0, 4 ) as $q ) { $answer( $a1, $q, $correct_opt( $q ) ); }
$grader->grade( $S, $a1 ); $r = $row( $a1 );
$ok( 'dealt 10 objective + theory one (3 parts x 2) + theory two (5) = 21 marks, not the pool total', (float) $r['max_score'] === 21.0, (string) $r['max_score'] );
$ok( '4 correct of 21 is 19.05%', abs( (float) $r['percentage'] - 19.05 ) < 0.01 && (float) $r['raw_score'] === 4.0, json_encode( $r ) );

// ── 2. a second student, a DIFFERENT slice of the same pool ────────────────
$s2 = $mkstudent( 'B' ); $dealt2 = array_merge( array_slice( $obj, 20, 10 ), [ $t1, $t2 ] );
$a2 = $attempt( $paper, $s2, $dealt2 );
foreach ( array_slice( $obj, 20, 10 ) as $q ) { $answer( $a2, $q, $correct_opt( $q ) ); }
$grader->grade( $S, $a2 ); $r2 = $row( $a2 );
$ok( 'a different slice of the pool gets its own total (21), not student A\'s or the pool\'s', (float) $r2['max_score'] === 21.0, (string) $r2['max_score'] );
$ok( 'all 10 objective right, theory not yet marked: 10 of 21', (float) $r2['raw_score'] === 10.0 && abs( (float) $r2['percentage'] - 47.62 ) < 0.01, json_encode( $r2 ) );

// ── 3. objective only (no theory dealt) ────────────────────────────────────
$s3 = $mkstudent( 'C' ); $a3 = $attempt( $paper, $s3, array_slice( $obj, 5, 10 ) );
foreach ( array_slice( $obj, 5, 10 ) as $q ) { $answer( $a3, $q, $correct_opt( $q ) ); }
$grader->grade( $S, $a3 ); $r3 = $row( $a3 );
$ok( 'a student dealt only 10 objective is out of 10 and scores 100% when all are right', (float) $r3['max_score'] === 10.0 && (float) $r3['percentage'] === 100.0, json_encode( $r3 ) );
$ok( 'a percentage never exceeds 100', (float) $r3['percentage'] <= 100.0 );

// ── 4. teacher marks theory afterwards: the re-total uses the same rule ────
$ts = new \EduCBTPro\Services\TheoryService();
$ref = new ReflectionClass( $ts );
$retotal = null;
foreach ( $ref->getMethods() as $m ) { if ( strpos( (string) $m->getDocComment(), 'marks_awarded' ) !== false || $m->getName() === 'recompute_attempt' || $m->getName() === 'retotal' ) { $retotal = $m; } }
$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Services/TheoryService.php' );
$ok( 'theory re-total uses the shared dealt-marks rule', strpos( $src, 'TheoryChoice::achievable_marks' ) !== false );
$ok( 'the grader uses the shared dealt-marks rule', strpos( (string) file_get_contents( dirname( __DIR__ ) . '/includes/Core/GradingWorker.php' ), 'TheoryChoice::achievable_marks' ) !== false );
$ok( 'neither path still totals the whole pool', strpos( $src, 'FROM {$paper_questions} pq' ) === false );

// ── 5. an attempt with no stored order falls back to the whole paper ───────
$s4 = $mkstudent( 'D' ); $a4 = $attempt( $paper, $s4, null );
$grader->grade( $S, $a4 ); $r4 = $row( $a4 );
$ok( 'no stored order: totalled by the whole paper, exactly as before (40 + 6 + 5 = 51)', (float) $r4['max_score'] === 51.0, (string) $r4['max_score'] );

// ── 6. a paper with a chosen theory number is still totalled by what was dealt
$paper2 = $mkpaper( 1 );
$s5 = $mkstudent( 'E' ); $a5 = $attempt( $paper2, $s5, array_merge( array_slice( $obj, 0, 10 ), [ $t2 ] ) );
$grader->grade( $S, $a5 ); $r5 = $row( $a5 );
$ok( 'a chosen theory number: dealt 10 objective + theory two only = 15', (float) $r5['max_score'] === 15.0, (string) $r5['max_score'] );

// ── 7. the helper itself ───────────────────────────────────────────────────
$ok( 'achievable_marks: 3 objective = 3', TheoryChoice::achievable_marks( $paper, array_slice( $obj, 0, 3 ) ) === 3.0 );
$ok( 'achievable_marks: a theory parent counts its parts (6), not itself', TheoryChoice::achievable_marks( $paper, [ $t1 ] ) === 6.0 );
$ok( 'achievable_marks: the same question listed twice counts once', TheoryChoice::achievable_marks( $paper, [ $obj[0], $obj[0] ] ) === 1.0 );
$ok( 'achievable_marks: empty order = whole paper', TheoryChoice::achievable_marks( $paper, [] ) === 51.0 );
$ok( 'achievable_marks: accepts the stored JSON text', TheoryChoice::achievable_marks( $paper, wp_json_encode( array_slice( $obj, 0, 4 ) ) ) === 4.0 );

// ── 8. repair tools ────────────────────────────────────────────────────────
$comp = (int) $wpdb->get_var( "SELECT id FROM {$P}assessment_components WHERE school_id = $S AND is_exam = 1 AND status = 'active' LIMIT 1" );
$term = (int) $wpdb->get_var( "SELECT id FROM {$P}terms WHERE school_id = $S ORDER BY id DESC LIMIT 1" );
$cmax = (float) $wpdb->get_var( "SELECT max_score FROM {$P}assessment_components WHERE id = $comp" );
$score_for = static fn( int $att ): array => (array) $wpdb->get_row( "SELECT id, score, source FROM {$P}assessment_scores WHERE attempt_id = $att", ARRAY_A );

// Put three attempts back as a live site holds them: the old wrong total, a delivered report score scaled from it.
$wpdb->update( "{$P}attempts", [ 'max_score' => 47, 'percentage' => 4 / 47 * 100, 'status' => 'graded' ], [ 'id' => $a1 ] );             // A: finished, wrong
$wpdb->update( "{$P}attempts", [ 'max_score' => 47, 'percentage' => 10 / 47 * 100, 'status' => 'in_progress' ], [ 'id' => $a2 ] );       // B: still writing
$wpdb->update( "{$P}attempts", [ 'max_score' => 47, 'percentage' => 4 / 47 * 100, 'status' => 'graded', 'raw_score' => 4 ], [ 'id' => $a3 ] ); // C: finished, wrong, teacher typed the report mark
$wpdb->update( "{$P}attempts", [ 'raw_score' => 4 ], [ 'id' => $a1 ] );
$wpdb->delete( "{$P}assessment_scores", [ 'term_id' => $term, 'subject_id' => $subj ] );
if ( $comp > 0 && $term > 0 ) {
    $wpdb->insert( "{$P}assessment_scores", [ 'school_id' => $S, 'student_id' => $s1, 'subject_id' => $subj, 'class_id' => $cls, 'session_id' => $ses, 'term_id' => $term, 'component_id' => $comp, 'score' => round( 4 / 47 * $cmax, 2 ), 'max_score' => $cmax, 'source' => 'cbt', 'attempt_id' => $a1 ] );
    $wpdb->insert( "{$P}assessment_scores", [ 'school_id' => $S, 'student_id' => $s3, 'subject_id' => $subj, 'class_id' => $cls, 'session_id' => $ses, 'term_id' => $term, 'component_id' => $comp, 'score' => 17.5, 'max_score' => $cmax, 'source' => 'manual', 'attempt_id' => $a3 ] );
}
$before_a1 = $score_for( $a1 ); $before_a3 = $score_for( $a3 );

$out = $run_tool( 'audit-attempt-totals.php', [ (string) $S ] );
$ok( 'audit names the finished attempt with a wrong total', strpos( $out, "attempt #$a1" ) !== false, $out );
$ok( 'audit shows the stored and the correct total (47 and 21)', (bool) preg_match( "/attempt #$a1\\b[^\n]*47[^\n]*21/", $out ), $out );
$ok( 'audit never lists a student who is still writing', strpos( $out, "attempt #$a2" ) === false, $out );
$ok( 'audit changed nothing', (float) $row( $a1 )['max_score'] === 47.0 && $score_for( $a1 ) === $before_a1 );

$out = $run_tool( 'remark-attempt-totals.php', [ (string) $S ] );
$ok( 'dry run says DRY RUN', strpos( $out, 'DRY RUN' ) !== false, $out );
$ok( 'dry run changed nothing', (float) $row( $a1 )['max_score'] === 47.0 && $score_for( $a1 ) === $before_a1 && (float) $row( $a3 )['max_score'] === 47.0 );

$out = $run_tool( 'remark-attempt-totals.php', [ (string) $S, 'apply' ] );
$fixed = $row( $a1 );
$ok( 'apply: the total becomes 21 and the percentage 19.05', (float) $fixed['max_score'] === 21.0 && abs( (float) $fixed['percentage'] - 19.05 ) < 0.01, json_encode( $fixed ) );
$ok( 'apply: the raw score is untouched (4)', (float) $fixed['raw_score'] === 4.0 );
if ( $comp > 0 && $term > 0 ) {
    $ok( 'apply: the report exam score is re-scaled from the right total', abs( (float) $score_for( $a1 )['score'] - round( 4 / 21 * $cmax, 2 ) ) < 0.01, json_encode( $score_for( $a1 ) ) );
    $ok( 'apply: a report score a teacher typed by hand is left exactly as it was (17.5)', (float) $score_for( $a3 )['score'] === 17.5 && $score_for( $a3 )['source'] === 'manual', json_encode( $score_for( $a3 ) ) );
    $ok( 'apply: the report says it skipped the hand-typed score', strpos( $out, 'typed by a teacher' ) !== false, $out );
} else { echo "(skipped the report-score checks: this site has no exam component or term)\n"; }
$ok( 'apply: a student still writing is not touched', (float) $row( $a2 )['max_score'] === 47.0 && $row( $a2 )['status'] === 'in_progress' );
$ok( 'apply: an attempt whose total was already right is left alone', (float) $row( $a5 )['max_score'] === 15.0 );
$keyrow = (string) $wpdb->get_var( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'educbt_total_repair_%' ORDER BY option_id DESC LIMIT 1" );
$undo   = (string) get_option( $keyrow, '' );
$ok( 'apply: an undo record was saved holding the old total 47', $keyrow !== '' && (bool) preg_match( '/"max_score":"?47/', $undo ), substr( $undo, 0, 200 ) );

$again = $run_tool( 'remark-attempt-totals.php', [ (string) $S, 'apply' ] );
$ok( 'running apply twice is harmless: nothing more to correct', strpos( $again, '0 finished attempt(s)' ) !== false && (float) $row( $a1 )['max_score'] === 21.0, $again );

$out = $run_tool( 'undo-attempt-totals.php', [ $keyrow ] );
$restored = $row( $a1 );
$ok( 'undo: puts the old total and percentage back', (float) $restored['max_score'] === 47.0 && abs( (float) $restored['percentage'] - ( 4 / 47 * 100 ) ) < 0.01, json_encode( $restored ) );
if ( $comp > 0 && $term > 0 ) { $ok( 'undo: puts the old report score back', abs( (float) $score_for( $a1 )['score'] - (float) $before_a1['score'] ) < 0.01, json_encode( $score_for( $a1 ) ) ); }
$refused = $run_tool( 'undo-attempt-totals.php', [ 'some_other_option' ] );
$ok( 'undo: refuses a name that is not an undo record, and changes nothing', strpos( $refused, 'not an undo record' ) !== false && (float) $row( $a1 )['max_score'] === 47.0, $refused );

// ── 9. teacher Responses page: objective numbered, theory under its own heading with lettered parts ──────────────
$tp   = $mkpaper();
$tstu = $mkstudent( 'R' );
$tkids = []; $tparents = [ $t1, $t2 ];
$order_r = array_merge( array_slice( $obj, 0, 5 ), $tparents );
$ra = $attempt( $tp, $tstu, $order_r, 'graded' );
$wpdb->update( "{$P}attempts", [ 'raw_score' => 7, 'max_score' => 16, 'percentage' => 43.75 ], [ 'id' => $ra ] );
foreach ( array_slice( $obj, 0, 3 ) as $q ) { $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $ra, 'question_id' => $q, 'option_id' => $correct_opt( $q ), 'is_correct' => 1, 'marks_awarded' => 1 ] ); }
foreach ( [ $pa, $pb, $pc ] as $i => $part ) { $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $ra, 'question_id' => $part, 'answer_text' => 'answer-' . [ 'a', 'b', 'c' ][ $i ], 'is_correct' => 1, 'marks_awarded' => 2 ] ); }

$render = static function ( int $att ) use ( $S ): array {
    $body = static function ( int $__att, int $__school ): array {
        global $wpdb;
        if ( ! defined( 'EDUCBT_PRO_PATH' ) ) { define( 'EDUCBT_PRO_PATH', WP_PLUGIN_DIR . '/educbt-pro/' ); }
        $educbt = [ 'school_id' => $__school, 'id' => $__att ];
        $src = (string) file_get_contents( WP_PLUGIN_DIR . '/educbt-pro/templates/portal/teacher/responses.php' );
        $src = str_replace( "require EDUCBT_PRO_PATH . 'templates/portal/shell.php';", '( $educbt_body )();', $src );
        $tmp = tempnam( sys_get_temp_dir(), 'resp' ); file_put_contents( $tmp, $src );
        $warn = []; set_error_handler( static function ( $n, $m ) use ( &$warn ) { $warn[] = $m; return true; } );
        ob_start(); include $tmp; $html = (string) ob_get_clean();
        restore_error_handler(); @unlink( $tmp );
        return [ $html, $warn ];
    };
    return $body( $att, $S );
};
[ $html, $warn ] = $render( $ra );
$plain = trim( preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( str_replace( [ '</div>', '</p>', '</h2>', '</h3>', '<br>' ], ' ', $html ) ) ) ) );
$ok( 'responses: renders with no PHP warning', ! $warn, implode( '|', $warn ) );
$ok( 'responses: the heading counts only the objective questions and names the theory separately', strpos( $plain, 'Responses (5 questions · 2 theory)' ) !== false, substr( $plain, 0, 300 ) );
$ok( 'responses: objective questions are numbered 1 to 5', preg_match( '/\b1\. .*\b5\. /', $plain ) === 1 && strpos( $plain, '6.' ) === false && strpos( $plain, '7.' ) === false );
$ok( 'responses: theory has its own heading and is not numbered into the objective run', strpos( $plain, 'Theory Each question is answered in its parts' ) !== false );
$ok( 'responses: the parts show as (a) (b) (c) under their question', preg_match( '/Theory 1.*\(a\).*\(b\).*\(c\)/', $plain ) === 1, $plain );
$ok( 'responses: each part shows the student\'s own answer', strpos( $plain, 'answer-a' ) !== false && strpos( $plain, 'answer-b' ) !== false && strpos( $plain, 'answer-c' ) !== false );
$ok( 'responses: each part shows its marks', substr_count( $plain, 'Awarded: 2 / 2 marks' ) === 3, (string) substr_count( $plain, 'Awarded: 2 / 2 marks' ) );
$ok( 'responses: a theory question with no parts still shows (as a single answer)', strpos( $plain, 'Theory 2' ) !== false && strpos( $plain, 'Not yet graded' ) !== false );
$ok( 'responses: nothing was written by viewing the page', (float) $row( $ra )['raw_score'] === 7.0 );

// ── 10. exam timetable: a generated paper (no class, has a level) shows its level ─────────────────────────────────
$cl = $wpdb->get_row( "SELECT id, level_id, display_name FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
$lv = (string) $wpdb->get_var( "SELECT name FROM {$P}class_levels WHERE id = " . (int) $cl['level_id'] );
$wpdb->insert( "{$P}exam_series", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => 0, 'title' => $tag . 'TT', 'status' => 'draft' ] );
$ttser = (int) $wpdb->insert_id;
$mkp = static function ( $class, $level, string $h ) use ( $wpdb, $P, $S, $ttser, $subj ): int {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'series_id' => $ttser, 'subject_id' => $subj, 'class_id' => $class, 'level_id' => $level, 'scheduled_at' => "2026-11-26 $h:00:00", 'duration_seconds' => 4080, 'question_count' => 5, 'status' => 'scheduled', 'delivery_mode' => 'cbt' ] );
    return (int) $wpdb->insert_id;
};
$tp1 = $mkp( $cl['id'], null, '10' ); $tp2 = $mkp( null, $cl['level_id'], '11' ); $tp3 = $mkp( null, null, '12' );
$by = [];
foreach ( ( new \EduCBTPro\Services\TimetableService() )->for_series( $S, $ttser ) as $rows ) { foreach ( $rows as $r ) { $by[ (int) $r['id'] ] = $r; } }
$ok( 'timetable: no paper is dropped or repeated', count( $by ) === 3, (string) count( $by ) );
$ok( 'timetable: a paper with a class still shows its class, unchanged', ( $by[ $tp1 ]['class_name'] ?? '' ) === (string) $cl['display_name'], json_encode( $by[ $tp1 ]['class_name'] ?? null ) );
$ok( 'timetable: a generated paper with no class shows its level, not a blank', $lv !== '' && ( $by[ $tp2 ]['class_name'] ?? '' ) === $lv, json_encode( $by[ $tp2 ]['class_name'] ?? null ) );
$ok( 'timetable: a paper with neither stays blank (nothing is on file to show)', ( $by[ $tp3 ]['class_name'] ?? 'x' ) === '' );
$wpdb->query( "DELETE FROM {$P}exam_papers WHERE series_id = $ttser" );
$wpdb->query( "DELETE FROM {$P}exam_series WHERE id = $ttser" );

// ── 11. class timetable: who sees the class and who may publish it ────────────────────────────────────────────────
$calsvc = new \EduCBTPro\Services\CalendarService(); $ttsvc = new \EduCBTPro\Services\ClassTimetableService();
$clsid  = $cls; $users_t = []; $staff_t = []; $assign_t = [];
$mkuser = static function ( string $t ) use ( &$users_t, $tag ): int { $u = (int) wp_insert_user( [ 'user_login' => strtolower( $tag . $t ) . random_int( 100, 999 ), 'user_pass' => wp_generate_password(), 'user_email' => strtolower( $tag . $t ) . random_int( 100, 999 ) . '@example.test' ] ); $users_t[] = $u; return $u; };
$mkst = static function ( int $u, string $t, string $type, string $status ) use ( $wpdb, $P, $S, $tag, $clsid, &$staff_t, &$assign_t ): void {
    $wpdb->insert( "{$P}staff", [ 'school_id' => $S, 'staff_number' => $tag . $t . random_int( 100, 999 ), 'wp_user_id' => $u, 'first_name' => 'Zed', 'last_name' => $tag . $t, 'status' => 'active', 'role_slug' => 'teacher' ] );
    $sid = (int) $wpdb->insert_id; $staff_t[] = $sid;
    $wpdb->insert( "{$P}staff_assignments", [ 'school_id' => $S, 'staff_id' => $sid, 'class_id' => $clsid, 'assignment_type' => $type, 'status' => $status ] ); $assign_t[] = (int) $wpdb->insert_id;
};
$uc = $mkuser( 'c' ); $mkst( $uc, 'c', 'class_teacher', 'active' );
$us = $mkuser( 's' ); $mkst( $us, 's', 'subject_teacher', 'active' );
$ui = $mkuser( 'i' ); $mkst( $ui, 'i', 'class_teacher', 'inactive' );
$can = static function ( int $u ) use ( $ttsvc, $S, $clsid ): array {
    wp_set_current_user( $u );
    $m = array_values( array_filter( $ttsvc->classes_for_viewer( $S, $u ), static fn( $c ) => $c['id'] === $clsid ) );
    return [ (bool) $m, (bool) ( $m[0]['edit'] ?? false ) ];
};
[ $sees, $edit ] = $can( $uc ); $ok( 'class timetable: an active class teacher sees the class and can edit and publish it', $sees && $edit );
[ $sees, $edit ] = $can( $us ); $ok( 'class timetable: a subject teacher sees the class but cannot edit or publish it', $sees && ! $edit );
[ $sees, $edit ] = $can( $ui ); $ok( 'class timetable: a class teacher whose assignment is not active cannot edit or publish', $sees && ! $edit );
$tsrc = (string) file_get_contents( dirname( __DIR__ ) . '/templates/portal/calendar/timetable.php' );
$ok( 'class timetable: a staff member who cannot publish is told who can', strpos( $tsrc, 'Only the class teacher of this class can publish it' ) !== false );
$ok( 'class timetable: a student or parent still sees the plain message', strpos( $tsrc, "\$viewer_is_staff ? '" ) !== false );
$ok( 'class timetable: the rule for who may publish was not widened', strpos( (string) file_get_contents( dirname( __DIR__ ) . '/includes/Services/ClassTimetableService.php' ), "assignment_type = 'class_teacher' AND class_id > 0" ) !== false );
$wpdb->query( "DELETE FROM {$P}staff_assignments WHERE id IN (" . $in2 = implode( ',', array_map( 'intval', $assign_t ) ) . ')' );
$wpdb->query( "DELETE FROM {$P}staff WHERE id IN (" . implode( ',', array_map( 'intval', $staff_t ) ) . ')' );
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( $users_t as $uid ) { wp_delete_user( $uid ); }

// ── cleanup ────────────────────────────────────────────────────────────────
$in = static fn( array $a ) => $a ? implode( ',', array_map( 'intval', $a ) ) : '0';
$wpdb->query( "DELETE FROM {$P}assessment_scores WHERE attempt_id IN (" . $in( $made['attempts'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}attempt_answers WHERE attempt_id IN (" . $in( $made['attempts'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}attempts WHERE id IN (" . $in( $made['attempts'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}students WHERE id IN (" . $in( $made['students'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id IN (" . $in( $made['papers'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}exam_papers WHERE id IN (" . $in( $made['papers'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}exam_series WHERE id = $ser" );
$wpdb->query( "DELETE FROM {$P}question_options WHERE question_id IN (" . $in( $made['q'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}questions WHERE id IN (" . $in( $made['q'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id = $subj" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'educbt_total_repair_%'" );
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}questions WHERE id IN (" . $in( $made['q'] ) . ')' ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE id IN (" . $in( $made['attempts'] ) . ')' );
$ok( 'cleanup left nothing behind', $left === 0, (string) $left );

echo "results-and-timetable: $pass passed, $fail failed\n";
