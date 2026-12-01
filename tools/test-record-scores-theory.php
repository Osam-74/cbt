<?php
/**
 * Record Scores: the Theory (on paper) column. Run: wp eval-file tools/test-record-scores-theory.php
 *
 * Builds its own subject, class, students, sets, paper, attempts and exam score (all tagged ZZRT) and removes them at the end.
 *
 * What it proves:
 *  - a subject whose exam paper is theory-on-paper shows a Theory column on Record Scores; a typed-on-screen paper does not
 *  - a student with ONE theory unit gets a box; a student whose theory has parts gets the total and an Enter marks link
 *  - a student who did not sit shows "Not sat"; unmarked shows blank / "Not marked", not 0
 *  - typing a theory total on Record Scores goes through the marking path: the theory row, the attempt total and the Exam
 *    column all move together; the Total does not count theory twice
 *  - a mark above the maximum is refused and writes nothing; an empty box leaves the student unmarked
 *  - a posted answer that is not this paper's single-unit row is ignored
 */
use EduCBTPro\Services\TheoryService;
use EduCBTPro\Services\AssessmentService;

global $wpdb;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
if ( $S <= 0 ) { echo "no school on this site\n"; exit( 1 ); }
$tag = 'ZZRT' . random_int( 1000, 99999 );
$made = [ 'questions' => [], 'sets' => [], 'papers' => [], 'attempts' => [], 'students' => [], 'enrol' => [], 'reg' => [], 'classes' => [], 'subjects' => [], 'opts' => [] ];

$ys      = new \EduCBTPro\Services\AcademicYearService();
$SESSION = (int) ( $ys->current_session( $S )['id'] ?? 0 );
$TERM    = (int) ( $ys->current_term( $S )['id'] ?? 0 );
$LEVEL   = 97000 + random_int( 1, 900 );
$EXAM    = (int) $wpdb->get_var( "SELECT id FROM {$P}assessment_components WHERE school_id = $S AND is_exam = 1 AND status = 'active' ORDER BY id LIMIT 1" );
$EXAMMAX = (float) $wpdb->get_var( "SELECT max_score FROM {$P}assessment_components WHERE id = $EXAM" );
$ok( 'fixture: the school has a current session, term and an exam component', $SESSION > 0 && $TERM > 0 && $EXAM > 0 );

$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Subj", 'code' => $tag, 'status' => 'active' ] );
$SUBJ = (int) $wpdb->insert_id; $made['subjects'][] = $SUBJ;
$wpdb->insert( "{$P}classes", [ 'school_id' => $S, 'class_name' => "$tag Cls", 'arm' => '', 'display_name' => "$tag Cls", 'level_id' => $LEVEL, 'status' => 'active' ] );
$CLASS = (int) $wpdb->insert_id; $made['classes'][] = $CLASS;

$student = static function ( string $first ) use ( $wpdb, $P, $S, $SESSION, $CLASS, $tag, &$made ): int {
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => $tag . $first, 'registration_number' => $tag . $first . random_int( 100, 999 ), 'first_name' => $first, 'last_name' => $tag ] );
    $id = (int) $wpdb->insert_id; $made['students'][] = $id;
    $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $id, 'class_id' => $CLASS, 'session_id' => $SESSION, 'status' => 'active' ] );
    $made['enrol'][] = (int) $wpdb->insert_id;
    return $id;
};
$ONE = $student( 'One' ); $PARTS = $student( 'Parts' ); $ABSENT = $student( 'Absent' );

$mkset = static function ( string $type, int $on_paper ) use ( $wpdb, $P, $S, $SESSION, $TERM, $SUBJ, $LEVEL, $tag, &$made ): int {
    $wpdb->insert( "{$P}question_sets", [ 'school_id' => $S, 'session_id' => $SESSION, 'term_id' => $TERM, 'subject_id' => $SUBJ, 'level_id' => $LEVEL, 'exam_type' => $type, 'status' => 'approved', 'delivery_mode' => 'cbt', 'theory_on_paper' => $on_paper ] );
    $id = (int) $wpdb->insert_id; $made['sets'][] = $id; return $id;
};
$mkq = static function ( int $set, string $type, float $marks, int $parent = 0, string $label = '' ) use ( $wpdb, $P, $S, $SUBJ, &$made ): int {
    $wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $SUBJ, 'subject' => 'ZZ', 'question_set_id' => $set, 'question_type' => $type, 'question_text' => 'ZZRT q', 'marks' => $marks, 'status' => 'active', 'approval_status' => 'approved', 'parent_id' => $parent ?: null, 'part_label' => $label, 'options' => '[]', 'answers' => '[]' ] );
    $id = (int) $wpdb->insert_id; $made['questions'][] = $id; return $id;
};
$OSET = $mkset( 'objective', 0 ); $TSET = $mkset( 'theory', 1 );
$o1 = $mkq( $OSET, 'objective', 1 ); $o2 = $mkq( $OSET, 'objective', 1 );
foreach ( [ $o1, $o2 ] as $oq ) { foreach ( [ 1, 0 ] as $c ) { $wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $oq, 'option_text' => 'x', 'is_correct' => $c ] ); $made['opts'][] = (int) $wpdb->insert_id; } }
$tSingle = $mkq( $TSET, 'theory', 10 );                                    // one markable unit
$tParent = $mkq( $TSET, 'theory', 0 ); $tA = $mkq( $TSET, 'theory', 6, $tParent, 'a' ); $tB = $mkq( $TSET, 'theory', 4, $tParent, 'b' );

$wpdb->insert( "{$P}exam_series", [ 'school_id' => $S, 'session_id' => $SESSION, 'term_id' => $TERM, 'title' => $tag, 'status' => 'draft' ] );
$SER = (int) $wpdb->insert_id;
$mkpaper = static function ( int $on_paper ) use ( $wpdb, $P, $S, $SER, $SUBJ, $CLASS, &$made ): int {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'series_id' => $SER, 'subject_id' => $SUBJ, 'class_id' => $CLASS, 'scheduled_at' => gmdate( 'Y-m-d H:i:s' ), 'duration_seconds' => 3600, 'question_count' => 4, 'status' => 'closed', 'delivery_mode' => 'cbt', 'is_practice' => 0, 'theory_on_paper' => $on_paper ] );
    $id = (int) $wpdb->insert_id; $made['papers'][] = $id; return $id;
};
$PAPER = $mkpaper( 1 );
foreach ( [ [ $o1, 1 ], [ $o2, 1 ], [ $tSingle, 10 ], [ $tParent, 10 ] ] as $i => [ $q, $m ] ) {
    $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $PAPER, 'question_id' => $q, 'sort_order' => $i + 1, 'marks' => $m ] );
}
$sit = static function ( int $stu, array $order ) use ( $wpdb, $P, $S, $PAPER, &$made ): int {
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $PAPER, 'student_id' => $stu, 'session_token' => bin2hex( random_bytes( 12 ) ), 'question_order' => wp_json_encode( $order ), 'started_at' => gmdate( 'Y-m-d H:i:s' ), 'submitted_at' => gmdate( 'Y-m-d H:i:s' ), 'status' => 'graded', 'raw_score' => 1, 'max_score' => 12, 'percentage' => 8.33 ] );
    $id = (int) $wpdb->insert_id; $made['attempts'][] = $id; return $id;
};
// "One" was dealt the single theory question; "Parts" the one with parts (a theory-choice paper deals different questions).
$A1 = $sit( $ONE, [ $o1, $o2, $tSingle ] );
$A2 = $sit( $PARTS, [ $o1, $o2, $tParent ] );
foreach ( [ $A1, $A2 ] as $a ) {
    $opt = (int) $wpdb->get_var( "SELECT id FROM {$P}question_options WHERE question_id = $o1 AND is_correct = 1 LIMIT 1" );
    $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $a, 'question_id' => $o1, 'option_id' => $opt, 'is_correct' => 1, 'marks_awarded' => 1 ] );
}

// The teacher chose that each student answers ONE theory question, so each is given only the rows for what they were dealt.
$wpdb->update( "{$P}exam_papers", [ 'theory_answer_count' => 1 ], [ 'id' => $PAPER ] );
$theory = new TheoryService();
$theory->ensure_paper_rows( $S, $PAPER );

// ── 1. the service reads ────────────────────────────────────────────────────────────────────────────────────────────
$ok( 'the on-paper paper is found for this class and subject', (int) ( $theory->on_paper_paper_for( $S, $CLASS, $SUBJ )['id'] ?? 0 ) === $PAPER );
$tot = $theory->theory_totals_by_student( $S, $PAPER );
$ok( 'a student with one theory unit: one unit, max 10, a single answer row to type into', ( $tot[ $ONE ]['units'] ?? 0 ) === 1 && (float) ( $tot[ $ONE ]['max'] ?? 0 ) === 10.0 && ( $tot[ $ONE ]['answer_id'] ?? 0 ) > 0, json_encode( $tot[ $ONE ] ?? null ) );
$ok( 'a student whose theory has parts: two units, max 6 + 4 = 10, no single row (parts are entered separately)', ( $tot[ $PARTS ]['units'] ?? 0 ) === 2 && (float) ( $tot[ $PARTS ]['max'] ?? 0 ) === 10.0 && ( $tot[ $PARTS ]['answer_id'] ?? -1 ) === 0, json_encode( $tot[ $PARTS ] ?? null ) );
$ok( 'a student who did not sit has no theory row', ! isset( $tot[ $ABSENT ] ) );
$ok( 'nothing is marked yet', ( $tot[ $ONE ]['marked'] ?? -1 ) === 0 && ( $tot[ $PARTS ]['marked'] ?? -1 ) === 0 );

// ── 2. the page ────────────────────────────────────────────────────────────────────────────────────────────────────
$render = static function () use ( $S, $CLASS, $SUBJ ): array {
    $_GET = [ 'class' => (string) $CLASS, 'subject' => (string) $SUBJ ];
    if ( ! defined( 'EDUCBT_PRO_PATH' ) ) { define( 'EDUCBT_PRO_PATH', WP_PLUGIN_DIR . '/educbt-pro/' ); }
    $educbt = [ 'school_id' => $S, 'scope' => new class { public function is_school_wide(): bool { return true; } public function actor(): array { return [ 'id' => 0, 'type' => 'admin' ]; } } ];
    $src = (string) file_get_contents( WP_PLUGIN_DIR . '/educbt-pro/templates/portal/teacher/scores.php' );
    $src = str_replace( "require EDUCBT_PRO_PATH . 'templates/portal/shell.php';", '( $educbt_body )();', $src );
    $src = str_replace( "require EDUCBT_PRO_PATH . 'templates/portal/partials/flash.php';", '', $src );
    $tmp = tempnam( sys_get_temp_dir(), 'rs' ); file_put_contents( $tmp, $src );
    $warn = []; set_error_handler( static function ( $n, $m ) use ( &$warn ) { $warn[] = $m; return true; } );
    ob_start(); include $tmp; $html = (string) ob_get_clean();
    restore_error_handler(); @unlink( $tmp ); $_GET = [];
    return [ $html, $warn ];
};
[ $html, $warn ] = $render();
$ok( 'Record Scores renders with no PHP warning', ! $warn, implode( ' | ', $warn ) );
$ok( 'it shows a Theory column marked "on paper"', strpos( $html, 'Theory' ) !== false && strpos( $html, '· on paper' ) !== false );
$ok( 'the student with one theory unit has a theory box out of 10', strpos( $html, 'name="theory[' . $ONE . ']"' ) !== false && strpos( $html, 'Theory mark out of 10' ) !== false );
$ok( 'the student with parts also gets ONE total box, out of the whole theory maximum (10)', preg_match( '/name="theory\[' . $PARTS . '\]"[^>]*max="10(\.0)?"/s', $html ) === 1 || preg_match( '/max="10(\.0)?"[^>]*name="theory\[' . $PARTS . '\]"/s', $html ) === 1 );
$ok( 'an unmarked student with parts is offered a box, not a "Not marked" dead end', strpos( $html, 'Not marked' ) === false );
$ok( 'a student who did not sit reads "Not sat"', substr_count( $html, 'Not sat' ) >= 1 );
$row_text = static function ( string $html, string $first ) use ( $tag ): string {
    return preg_match( '#<tr>(?:(?!</tr>).)*?' . preg_quote( $tag, '#' ) . ', ' . preg_quote( $first, '#' ) . '(?:(?!</tr>).)*</tr>#s', $html, $m ) ? trim( preg_replace( '/\s+/', ' ', strip_tags( $m[0] ) ) ) : '';
};
$ok( 'a student who sat, theory unmarked: the Exam cell says "Theory not marked", not "Not yet sat"', strpos( $row_text( $html, 'Parts' ), 'Theory not marked' ) !== false && strpos( $row_text( $html, 'Parts' ), 'Not yet sat' ) === false, $row_text( $html, 'Parts' ) );
$ok( 'a student who did not sit still reads "Not yet sat"', strpos( $row_text( $html, 'Absent' ), 'Not yet sat' ) !== false, $row_text( $html, 'Absent' ) );
$ok( 'the page explains theory is already inside the Exam column', strpos( $html, 'already counted inside the Exam column' ) !== false );

// ── 3. saving from Record Scores ───────────────────────────────────────────────────────────────────────────────────
// The same calls save_scores makes for the theory boxes: only this paper's single-unit rows are allowed.
$save_theory = static function ( array $posted ) use ( $theory, $S, $CLASS, $SUBJ ): array {
    $paper = $theory->on_paper_paper_for( $S, $CLASS, $SUBJ );
    $out = [ 'marked' => 0, 'skipped' => 0, 'errors' => [] ];
    foreach ( $posted as $sid => $v ) {
        $r = $theory->record_total( $S, (int) $paper['id'], (int) $sid, $v, 1 );
        $out['marked'] += $r['marked']; $out['skipped'] += $r['skipped']; $out['errors'] = array_merge( $out['errors'], $r['errors'] );
    }
    return $out;
};
$src_actions = (string) file_get_contents( WP_PLUGIN_DIR . '/educbt-pro/includes/Frontend/PortalActions.php' );
$ok( 'save_scores really contains this theory path (the test mirrors it)', strpos( $src_actions, "\$theory_in = (array) ( \$_POST['theory'] ?? [] );" ) !== false && strpos( $src_actions, '$theory_svc->record_total( $school_id' ) !== false );

$exam = static fn ( int $stu ) => $wpdb->get_row( "SELECT score, max_score, source FROM {$P}assessment_scores WHERE student_id = $stu AND subject_id = $SUBJ AND term_id = $TERM AND component_id = $EXAM", ARRAY_A );
$att  = static fn ( int $a ) => $wpdb->get_row( "SELECT raw_score, max_score, percentage FROM {$P}attempts WHERE id = $a", ARRAY_A );

$r = $save_theory( [ $ONE => '11' ] );
$ok( 'a theory mark above the maximum is refused', $r['marked'] === 0 && count( $r['errors'] ) === 1, json_encode( $r ) );
$ok( '...and writes nothing', ( $theory->theory_totals_by_student( $S, $PAPER )[ $ONE ]['marked'] ?? -1 ) === 0 );

$r = $save_theory( [ $ONE => '' ] );
$ok( 'an empty theory box leaves the student unmarked (not 0)', $r['marked'] === 0 && ( $theory->theory_totals_by_student( $S, $PAPER )[ $ONE ]['marked'] ?? -1 ) === 0 );

$r = $save_theory( [ $ONE => '7', $ABSENT => '5' ] );
$ok( 'the student who sat is written; a student who did not sit is ignored', $r['marked'] === 1 && ! isset( $theory->theory_totals_by_student( $S, $PAPER )[ $ABSENT ] ), json_encode( $r ) );
$t = $theory->theory_totals_by_student( $S, $PAPER );
$ok( 'the theory total now reads 7 / 10', (float) $t[ $ONE ]['awarded'] === 7.0 && $t[ $ONE ]['marked'] === 1 );
$ok( 'the single-unit student can still be corrected from this sheet', ! empty( $t[ $ONE ]['total_entry'] ) );

// A student whose theory has parts: ONE typed total of 9 out of 10 is laid across the parts (6 + 4), filling each to its own
// maximum, so the parts add up to exactly the typed total.
$r = $save_theory( [ $PARTS => '9' ] );
$t = $theory->theory_totals_by_student( $S, $PAPER );
$ok( 'a typed total of 9 for a student with parts is accepted', $r['marked'] === 2 && empty( $r['errors'] ), json_encode( $r ) );
$ok( '...the parts add up to exactly 9 out of 10', (float) $t[ $PARTS ]['awarded'] === 9.0 && (float) $t[ $PARTS ]['max'] === 10.0 && $t[ $PARTS ]['marked'] === 2, json_encode( $t[ $PARTS ] ) );
$parts_rows = array_map( static fn( $x ) => (float) $x['awarded'], $t[ $PARTS ]['rows'] );
sort( $parts_rows );
$ok( '...laid as 6 on the first part and 3 on the second (each part capped at its own maximum)', $parts_rows === [ 3.0, 6.0 ], json_encode( $parts_rows ) );
$ok( 'a typed total can be corrected from the same sheet (it was not a marking-sheet mark)', ! empty( $t[ $PARTS ]['total_entry'] ) );
$r = $save_theory( [ $PARTS => '4' ] ); $t = $theory->theory_totals_by_student( $S, $PAPER );
$ok( 'correcting 9 to 4 rewrites the parts to add up to 4 (no leftover from the first total)', (float) $t[ $PARTS ]['awarded'] === 4.0, json_encode( $t[ $PARTS ] ) );
$r = $save_theory( [ $PARTS => '11' ] ); $t = $theory->theory_totals_by_student( $S, $PAPER );
$ok( 'a total above the theory maximum (10) is refused and the earlier 4 stays', $r['marked'] === 0 && count( $r['errors'] ) === 1 && (float) $t[ $PARTS ]['awarded'] === 4.0, json_encode( $r ) );
// put the student back to untouched so the marking-sheet scenario below starts clean
$wpdb->query( "UPDATE {$P}attempt_answers SET marks_awarded = 0, is_correct = NULL WHERE attempt_id = $A2 AND question_id IN ( $tA, $tB )" );
$a = $att( $A1 );
$ok( 'the attempt total includes it: 1 objective + 7 theory = 8 out of 2 + 10 = 12', (float) $a['raw_score'] === 8.0 && (float) $a['max_score'] === 12.0, json_encode( $a ) );
$e = $exam( $ONE );
$want = round( 8 / 12 * $EXAMMAX, 2 );
$ok( "the Exam column follows: 8 / 12 scaled to the exam's $EXAMMAX = $want", $e && abs( (float) $e['score'] - $want ) < 0.01 && $e['source'] === 'cbt', json_encode( $e ) );

// a typed 0 is a mark, and changing it moves the Exam column again
$r = $save_theory( [ $ONE => '0' ] );
$ok( 'a typed 0 is a mark', $r['marked'] === 1 && $theory->theory_totals_by_student( $S, $PAPER )[ $ONE ]['marked'] === 1 && (float) $att( $A1 )['raw_score'] === 1.0 );
$save_theory( [ $ONE => '7' ] );

// parts entered on the marking sheet show up in the column
$row = static fn ( int $a, int $q ) => (int) $wpdb->get_var( "SELECT id FROM {$P}attempt_answers WHERE attempt_id = $a AND question_id = $q" );
$theory->record_marks( $S, [ $row( $A2, $tA ) => '5' ], 0.0, 1 );
$theory->note_marked_by_question( $S, [ $row( $A2, $tA ) ] );   // what the marking sheet does after saving
$t = $theory->theory_totals_by_student( $S, $PAPER );
$ok( 'one part marked on the marking sheet: 5 of 10, 1 of 2 parts', (float) $t[ $PARTS ]['awarded'] === 5.0 && $t[ $PARTS ]['marked'] === 1 && $t[ $PARTS ]['units'] === 2, json_encode( $t[ $PARTS ] ) );
$ok( 'once a part is marked on the marking sheet, a typed total can no longer overwrite it', empty( $t[ $PARTS ]['total_entry'] ) );
$r = $save_theory( [ $PARTS => '9' ] ); $t = $theory->theory_totals_by_student( $S, $PAPER );
$ok( '...an attempt to type one is refused and the 5 stays', $r['marked'] === 0 && (float) $t[ $PARTS ]['awarded'] === 5.0, json_encode( $r ) );
[ $html ] = $render();
$ok( 'the page shows it as 5.0 /10 with "1 of 2 marked", read-only, and no box to overwrite it', strpos( $html, '1 of 2 marked' ) !== false && strpos( $html, 'name="theory[' . $PARTS . ']"' ) === false );
$ok( 'the single-unit box now holds 7', preg_match( '/name="theory\[' . $ONE . '\]"\s+value="7"/', $html ) === 1 );

// the Total column is the sum of the component cells only: theory is inside Exam, so it must not be added again
$exam_shown = (float) $exam( $ONE )['score'];
$ok( 'the Total does not count theory twice (Total = Exam cell, no CA entered)', strpos( $html, number_format( $exam_shown, 1 ) ) !== false && strpos( $html, number_format( $exam_shown + 7, 1 ) ) === false );

// ── 4. a paper typed on screen shows no Theory column ─────────────────────────────────────────────────────────────
$wpdb->update( "{$P}exam_papers", [ 'theory_on_paper' => 0 ], [ 'id' => $PAPER ] );
$ok( 'no on-paper paper: nothing is found', $theory->on_paper_paper_for( $S, $CLASS, $SUBJ ) === null );
[ $html ] = $render();
$ok( 'and Record Scores has no Theory column', strpos( $html, '· on paper' ) === false && strpos( $html, 'name="theory[' ) === false );
$wpdb->update( "{$P}exam_papers", [ 'theory_on_paper' => 1 ], [ 'id' => $PAPER ] );

// a practice paper never counts
$wpdb->update( "{$P}exam_papers", [ 'is_practice' => 1 ], [ 'id' => $PAPER ] );
$ok( 'a practice paper is never treated as the exam', $theory->on_paper_paper_for( $S, $CLASS, $SUBJ ) === null );

// ── cleanup ────────────────────────────────────────────────────────────────────────────────────────────────────────
$in = static fn ( array $a ) => $a ? implode( ',', array_map( 'intval', $a ) ) : '0';
$wpdb->query( "DELETE FROM {$P}assessment_scores WHERE subject_id = $SUBJ" );
$wpdb->query( "DELETE FROM {$P}attempt_answers WHERE attempt_id IN (" . $in( $made['attempts'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}attempts WHERE id IN (" . $in( $made['attempts'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id IN (" . $in( $made['papers'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}exam_papers WHERE id IN (" . $in( $made['papers'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}exam_series WHERE id = $SER" );
$wpdb->query( "DELETE FROM {$P}question_options WHERE id IN (" . $in( $made['opts'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}questions WHERE id IN (" . $in( $made['questions'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}question_sets WHERE id IN (" . $in( $made['sets'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}enrollments WHERE id IN (" . $in( $made['enrol'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}students WHERE id IN (" . $in( $made['students'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}classes WHERE id IN (" . $in( $made['classes'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id IN (" . $in( $made['subjects'] ) . ')' );
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}students WHERE last_name LIKE 'ZZRT%'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}questions WHERE question_text = 'ZZRT q'" );
$ok( 'cleanup left nothing behind', $left === 0, (string) $left );

echo "record-scores-theory: $pass passed, $fail failed\n";
