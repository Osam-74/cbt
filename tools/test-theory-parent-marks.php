<?php
/**
 * One mark for a whole theory question (the main question and all its parts together).
 * Run: wp eval-file tools/test-theory-parent-marks.php
 *
 * The teacher switches on "one mark for the whole question" for a theory question that has parts. The question then carries a
 * single mark (say 10), the teacher types ONE total per student, its parts have no box, and it counts as one question.
 * Questions with the switch off are marked part by part exactly as before.
 *
 * Builds its own subject, class, students, questions, paper and attempts (all marked ZZPM) and removes every one at the end.
 */
use EduCBTPro\Services\TheoryChoice;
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
$cl   = $wpdb->get_row( "SELECT id, level_id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
$tag  = 'ZZPM' . random_int( 1000, 9999 );
$made = [ 'q' => [], 'students' => [], 'enrol' => [] ];

$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Maths", 'code' => $tag, 'status' => 'active' ] );
$subj = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}exam_series", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => 0, 'title' => $tag, 'status' => 'draft' ] );
$ser = (int) $wpdb->insert_id;

$mkq = static function ( string $t, string $type, float $m, int $parent = 0, string $lab = '', int $graded = 0 ) use ( $wpdb, $P, $S, $subj, &$made ): int {
    $wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $subj, 'subject' => 'ZZ', 'question_type' => $type, 'question_text' => $t, 'marks' => $m, 'status' => 'active', 'approval_status' => 'approved', 'options' => '[]', 'answers' => '[]', 'parent_id' => $parent ?: null, 'part_label' => $lab, 'parent_graded' => $graded ] );
    $id = (int) $wpdb->insert_id; $made['q'][] = $id;
    if ( $type === 'objective' ) {
        foreach ( [ 1, 0, 0, 0 ] as $i => $c ) { $wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $id, 'option_key' => chr( 65 + $i ), 'option_text' => 'x', 'is_correct' => $c, 'sort_order' => $i ] ); }
    }
    return $id;
};

$obj = $mkq( "$tag obj", 'objective', 2 );
// T_WHOLE: theory question 1, one mark of 10 for the main question and its five parts together. Switch ON.
$t_own = $mkq( "$tag whole question", 'theory', 10, 0, '', 1 );
$o_parts = []; foreach ( [ 'a', 'b', 'c', 'd', 'e' ] as $lab ) { $o_parts[] = $mkq( "($lab)", 'theory', 1, $t_own, $lab ); }
// T_INSTR: an ordinary theory question with parts, switch OFF, marked part by part (3 + 4), main question marks 0.
$t_instr = $mkq( "$tag instruction", 'theory', 0 ); $i_a = $mkq( '(a)', 'theory', 3, $t_instr, 'a' ); $i_b = $mkq( '(b)', 'theory', 4, $t_instr, 'b' );
// T_LEGACY: an older paper stored the parts' sum on the parent (7 = 3 + 4). That is not a mark of its own.
$t_leg = $mkq( "$tag legacy sum", 'theory', 7 ); $l_a = $mkq( '(a)', 'theory', 3, $t_leg, 'a' ); $l_b = $mkq( '(b)', 'theory', 4, $t_leg, 'b' );
// T_DEFAULT: a main question nobody gave marks, so it took the set's default of 1. Switch OFF. Must add nothing.
$t_def = $mkq( "$tag default one", 'theory', 1 ); $d_a = $mkq( '(a)', 'theory', 2, $t_def, 'a' ); $d_b = $mkq( '(b)', 'theory', 2, $t_def, 'b' );
// T_PLAIN: no parts at all, 6 marks.
$t_plain = $mkq( "$tag plain", 'theory', 6 );

$wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'series_id' => $ser, 'subject_id' => $subj, 'class_id' => $cl['id'], 'level_id' => $cl['level_id'], 'question_count' => 4, 'duration_seconds' => 3600, 'status' => 'completed', 'delivery_mode' => 'cbt', 'theory_on_paper' => 1, 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ] );
$paper = (int) $wpdb->insert_id;
foreach ( [ [ $obj, 2 ], [ $t_instr, 0 ], [ $t_own, 10 ], [ $t_plain, 6 ], [ $t_leg, 7 ], [ $t_def, 1 ] ] as $i => [ $q, $m ] ) {
    $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $paper, 'question_id' => $q, 'sort_order' => $i, 'marks' => $m ] );
}

$mkstudent = static function ( string $l ) use ( $wpdb, $P, $S, $tag, $ses, $cl, &$made ): int {
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => "$tag$l", 'registration_number' => "$tag$l" . random_int( 1000, 99999 ), 'first_name' => 'Zed', 'last_name' => "$tag$l" ] );
    $id = (int) $wpdb->insert_id; $made['students'][] = $id;
    $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $id, 'class_id' => $cl['id'], 'session_id' => $ses, 'status' => 'active' ] );
    $made['enrol'][] = (int) $wpdb->insert_id;
    return $id;
};
$sit = static function ( int $stu, array $order ) use ( $wpdb, $P, $S, $paper ): int {
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $paper, 'student_id' => $stu, 'session_token' => 'zzpm' . wp_generate_password( 20, false ), 'question_order' => wp_json_encode( $order ), 'started_at' => current_time( 'mysql', true ), 'submitted_at' => current_time( 'mysql', true ), 'status' => 'submitted', 'raw_score' => 0, 'max_score' => 0, 'percentage' => 0 ] );
    return (int) $wpdb->insert_id;
};
$sA = $mkstudent( 'A' ); $sB = $mkstudent( 'B' ); $sC = $mkstudent( 'C' );
$aA = $sit( $sA, [ $obj, $t_instr, $t_own, $t_plain, $t_leg, $t_def ] );    // dealt everything
$aB = $sit( $sB, [ $obj, $t_instr ] );                      // dealt the objective and the instruction question only
$aC = $sit( $sC, [ $obj, $t_own ] );                        // dealt the objective and the question that has marks of its own

// ── 1. the maximum ─────────────────────────────────────────────────────────────────────────────────────────────────
$max = static fn( array $order ) => TheoryChoice::achievable_marks( $paper, wp_json_encode( $order ) );
$ok( 'a whole-question theory (10 marks, five parts of 1) counts as 10, not 15 and not 5', $max( [ $t_own ] ) === 10.0, (string) $max( [ $t_own ] ) );
$ok( 'an ordinary question with parts 3 + 4 (switch off) still counts as 7, exactly as before', $max( [ $t_instr ] ) === 7.0, (string) $max( [ $t_instr ] ) );
$ok( 'a main question that only took the set default of 1 (switch off) counts as its parts, 4: no change', $max( [ $t_def ] ) === 4.0, (string) $max( [ $t_def ] ) );
$ok( 'a legacy question whose marks equal its parts (7 = 3 + 4), switch off, counts as 7', $max( [ $t_leg ] ) === 7.0, (string) $max( [ $t_leg ] ) );
$ok( 'a theory question with no parts counts as its own marks (6), as before', $max( [ $t_plain ] ) === 6.0, (string) $max( [ $t_plain ] ) );
$all = [ $obj, $t_instr, $t_own, $t_plain, $t_leg, $t_def ];
$ok( 'a student dealt all six has 2 + 7 + 10 + 6 + 7 + 4 = 36', $max( $all ) === 36.0, (string) $max( $all ) );
$ok( 'a student dealt the objective and the ordinary question has 2 + 7 = 9 (unchanged)', $max( [ $obj, $t_instr ] ) === 9.0, (string) $max( [ $obj, $t_instr ] ) );

// ── 2. rows ────────────────────────────────────────────────────────────────────────────────────────────────────────
$svc = new TheoryService();
$svc->ensure_paper_rows( $S, $paper );
$every = array_merge( [ $t_instr, $i_a, $i_b, $t_own, $t_plain, $t_leg, $l_a, $l_b, $t_def, $d_a, $d_b ], $o_parts );
$rows = static fn( int $att ): array => array_map( 'intval', (array) $wpdb->get_col( "SELECT question_id FROM {$P}attempt_answers WHERE attempt_id = $att AND question_id IN (" . implode( ',', $every ) . ') ORDER BY question_id' ) );
$sorted = static function ( array $a ): array { sort( $a ); return $a; };
$ok( 'a whole-question theory gets ONE row for the student', in_array( $t_own, $rows( $aA ), true ) );
$ok( 'and none of its five parts', ! array_intersect( $o_parts, $rows( $aA ) ), json_encode( $rows( $aA ) ) );
$ok( 'an ordinary question with parts gets rows for its parts and none for itself', ! in_array( $t_instr, $rows( $aA ), true ) && in_array( $i_a, $rows( $aA ), true ) && in_array( $i_b, $rows( $aA ), true ) );
$ok( 'a legacy question (switch off) gets its parts and not itself', ! in_array( $t_leg, $rows( $aA ), true ) && in_array( $l_a, $rows( $aA ), true ) && in_array( $l_b, $rows( $aA ), true ) );
$ok( 'a default-mark main question (switch off) gets its parts and not itself', ! in_array( $t_def, $rows( $aA ), true ) && in_array( $d_a, $rows( $aA ), true ) && in_array( $d_b, $rows( $aA ), true ) );
$ok( 'a theory question with no parts gets its row, as before', in_array( $t_plain, $rows( $aA ), true ) );
$ok( 'student A (dealt everything) has 1 whole + 2 ordinary + 2 legacy + 2 default + 1 plain = 8 rows', count( $rows( $aA ) ) === 8, (string) count( $rows( $aA ) ) );
$before_ct = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempt_answers WHERE attempt_id IN ($aA,$aB,$aC)" );
$svc->ensure_paper_rows( $S, $paper ); $svc->ensure_paper_rows( $S, $paper );
$ok( 'ensuring rows again, twice, creates nothing new', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempt_answers WHERE attempt_id IN ($aA,$aB,$aC)" ) === $before_ct );

// ── 3. who gets which row ──────────────────────────────────────────────────────────────────────────────────────────
$wpdb->update( "{$P}exam_papers", [ 'theory_answer_count' => 1 ], [ 'id' => $paper ] );
$svc->ensure_paper_rows( $S, $paper );
$ok( 'student B, not dealt the whole-question theory or the plain one, has no row for them', ! array_intersect( $rows( $aB ), array_merge( [ $t_own, $t_plain ], $o_parts ) ), json_encode( $rows( $aB ) ) );
$ok( 'student C, dealt the whole-question theory, has exactly one row for it', $sorted( $rows( $aC ) ) === [ $t_own ], json_encode( $rows( $aC ) ) );

// ── 4. marking: one total ──────────────────────────────────────────────────────────────────────────────────────────
$ans = static fn( int $att, int $q ) => (int) $wpdb->get_var( "SELECT id FROM {$P}attempt_answers WHERE attempt_id = $att AND question_id = $q" );
$queue = [];
foreach ( $svc->marking_queue( $S, $paper ) as $g ) { $queue[ (int) $g['question_id'] ] = $g; }
$ok( 'the marking queue lists the whole question once, with its maximum of 10', isset( $queue[ $t_own ] ) && (float) $queue[ $t_own ]['max_marks'] === 10.0, json_encode( array_map( static fn( $x ) => $x['max_marks'], $queue ) ) );
$ok( 'and lists none of its parts', ! array_intersect_key( array_flip( $o_parts ), $queue ) );
$ok( 'an ordinary question is still listed by its parts (3 and 4)', isset( $queue[ $i_a ], $queue[ $i_b ] ) && (float) $queue[ $i_a ]['max_marks'] === 3.0 && (float) $queue[ $i_b ]['max_marks'] === 4.0 );
$sheet = $svc->marking_queue_by_student( $S, $paper );
$flat  = [];
foreach ( $sheet as $stu ) { foreach ( (array) ( $stu['answers'] ?? $stu['questions'] ?? [] ) as $a ) { $flat[] = (int) ( $a['question_id'] ?? 0 ); } }
$ok( 'the per-student sheet carries the whole question and not its parts', in_array( $t_own, $flat, true ) && ! array_intersect( $o_parts, $flat ), json_encode( $flat ) );

$over = $svc->record_marks( $S, [ $ans( $aC, $t_own ) => '11' ], 0.0, 1 );
$ok( 'a total above 10 (11) is refused', (int) $over['marked'] === 0 && ! empty( $over['errors'] ), json_encode( $over ) );
$good = $svc->record_marks( $S, [ $ans( $aC, $t_own ) => '7' ], 0.0, 1 );
$ok( 'a total of 7 is accepted in one box', (int) $good['marked'] === 1, json_encode( $good ) );
$att = (array) $wpdb->get_row( "SELECT raw_score, max_score, percentage FROM {$P}attempts WHERE id = $aC", ARRAY_A );
$ok( 'the attempt total is 7 of 2 + 10 = 12', abs( (float) $att['raw_score'] - 7.0 ) < 0.001 && abs( (float) $att['max_score'] - 12.0 ) < 0.001, json_encode( $att ) );
$ok( 'a percentage of 58.33', abs( (float) $att['percentage'] - 58.33 ) < 0.01, json_encode( $att ) );

// ── 5. Record Scores ───────────────────────────────────────────────────────────────────────────────────────────────
$tot = $svc->theory_totals_by_student( $S, $paper );
$ok( 'Record Scores sees ONE unit for student C: a single box, 7 of 10', isset( $tot[ $sC ] ) && (int) $tot[ $sC ]['units'] === 1 && abs( (float) $tot[ $sC ]['awarded'] - 7.0 ) < 0.001 && abs( (float) $tot[ $sC ]['max'] - 10.0 ) < 0.001, json_encode( $tot[ $sC ] ?? null ) );
$ok( 'and that single unit has an answer to type into, so the teacher can enter the total there', isset( $tot[ $sC ] ) && (int) $tot[ $sC ]['answer_id'] > 0, json_encode( $tot[ $sC ] ?? null ) );

// ── 6. nothing already marked under the old rule changes ───────────────────────────────────────────────────────────
$old_att = $sit( $mkstudent( 'D' ), [ $obj, $t_instr ] );
$wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $old_att, 'question_id' => $i_a, 'answer_text' => '', 'is_correct' => 1, 'marks_awarded' => 3 ] );
$wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $old_att, 'question_id' => $i_b, 'answer_text' => '', 'is_correct' => 1, 'marks_awarded' => 2 ] );
$snap = md5( wp_json_encode( $wpdb->get_results( "SELECT question_id, marks_awarded, is_correct FROM {$P}attempt_answers WHERE attempt_id = $old_att ORDER BY question_id", ARRAY_A ) ) );
$svc->ensure_paper_rows( $S, $paper );
$ok( 'an attempt already marked part by part keeps every mark and gains no row', $snap === md5( wp_json_encode( $wpdb->get_results( "SELECT question_id, marks_awarded, is_correct FROM {$P}attempt_answers WHERE attempt_id = $old_att ORDER BY question_id", ARRAY_A ) ) ) );
$ok( 'and its maximum is still 2 + 7 = 9', $max( [ $obj, $t_instr ] ) === 9.0 );

// A question that already has part marks and is then switched to "one mark" must not lose them.
$part_marked = $mkstudent( 'E' ); $pm_att = $sit( $part_marked, [ $t_own ] );
foreach ( array_slice( $o_parts, 0, 3 ) as $pid ) { $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $pm_att, 'question_id' => $pid, 'answer_text' => '', 'is_correct' => 1, 'marks_awarded' => 1 ] ); }
$snap2 = md5( wp_json_encode( $wpdb->get_results( "SELECT question_id, marks_awarded FROM {$P}attempt_answers WHERE attempt_id = $pm_att ORDER BY question_id", ARRAY_A ) ) );
$svc->ensure_paper_rows( $S, $paper );
$kept = (array) $wpdb->get_results( "SELECT question_id, marks_awarded FROM {$P}attempt_answers WHERE attempt_id = $pm_att AND question_id IN (" . implode( ',', $o_parts ) . ')', ARRAY_A );
$ok( 'part marks already entered on an attempt are never deleted or changed by the new rule', count( $kept ) === 3 && array_sum( array_map( static fn( $r ) => (float) $r['marks_awarded'], $kept ) ) === 3.0, json_encode( $kept ) );
$ok( 'that attempt also gets its one whole-question row alongside, ready for the single total', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempt_answers WHERE attempt_id = $pm_att AND question_id = $t_own" ) === 1 );

// ── 7. the Responses page, rendered ────────────────────────────────────────────────────────────────────────────────
$src = (string) file_get_contents( dirname( __DIR__ ) . '/templates/portal/teacher/responses.php' );
$ok( 'the Responses page marks the question block for the whole-question switch', strpos( $src, "! empty( \$tq['parent_graded'] )" ) !== false );

// ── 8. the switch itself ───────────────────────────────────────────────────────────────────────────────────────────
$q  = new \EduCBTPro\Services\QuestionSetService();
$cols = array_map( 'strval', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$P}questions" ) );
$ok( 'the questions table has the parent_graded column', in_array( 'parent_graded', $cols, true ) );
$def = (array) $wpdb->get_row( "SHOW COLUMNS FROM {$P}questions WHERE Field = 'parent_graded'", ARRAY_A );
$ok( 'it defaults to 0, so every existing question is unchanged', (string) ( $def['Default'] ?? '' ) === '0' );
$ok( 'a question saved without the switch has it off', (int) $wpdb->get_var( "SELECT parent_graded FROM {$P}questions WHERE id = $t_instr" ) === 0 );
$fmt = new ReflectionMethod( $q, 'question_formats' ); $fmt->setAccessible( true );
$ok( 'the switch is written as a number, not a string (the column-format map knows it)', $fmt->invoke( null, [ 'parent_graded' ] ) === [ '%d' ] );

// The switch can only CHANGE on a question that is in no paper and has no answer. Run as a school-wide user (a principal), who is
// always allowed to write, so the refusal being tested is the switch's own and not the assignment check.
$principal = (int) $wpdb->get_var( "SELECT wp_user_id FROM {$P}staff WHERE school_id = $S AND role_slug IN ('principal','school_administrator') AND wp_user_id > 0 AND status = 'active' LIMIT 1" );
if ( $principal > 0 ) {
    wp_set_current_user( $principal );
    $wpdb->insert( "{$P}question_sets", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => 0, 'subject_id' => $subj, 'level_id' => (int) $cl['level_id'], 'exam_type' => 'theory', 'status' => 'draft', 'delivery_mode' => 'cbt', 'teacher_id' => 1, 'default_marks' => 1 ] );
    $set = (int) $wpdb->insert_id;
    $ok( 'the test question set was really created (so the checks below are about the switch)', $set > 0 && $q->get_set( $S, $set ) !== null, $wpdb->last_error );
    $fresh = $mkq( "$tag editable", 'theory', 3 );  $wpdb->update( "{$P}questions", [ 'question_set_id' => $set ], [ 'id' => $fresh ] );
    $used  = $mkq( "$tag in a paper", 'theory', 3 ); $wpdb->update( "{$P}questions", [ 'question_set_id' => $set ], [ 'id' => $used ] );
    $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $paper, 'question_id' => $used, 'sort_order' => 99, 'marks' => 3 ] );

    $r1 = $q->update_question( $S, $set, $fresh, [ 'parent_graded' => 1 ] );
    $ok( 'on a question in no paper the switch can be turned on', ! empty( $r1['success'] ) && (int) $wpdb->get_var( "SELECT parent_graded FROM {$P}questions WHERE id = $fresh" ) === 1, json_encode( $r1 ) );
    $r2 = $q->update_question( $S, $set, $fresh, [ 'parent_graded' => 0 ] );
    $ok( 'and turned off again', ! empty( $r2['success'] ) && (int) $wpdb->get_var( "SELECT parent_graded FROM {$P}questions WHERE id = $fresh" ) === 0, json_encode( $r2 ) );

    $r3 = $q->update_question( $S, $set, $used, [ 'parent_graded' => 1 ] );
    $ok( 'on a question already in an exam paper the switch cannot be turned on', ( $r3['error'] ?? '' ) === 'parent_graded_locked' && (int) $wpdb->get_var( "SELECT parent_graded FROM {$P}questions WHERE id = $used" ) === 0, json_encode( $r3 ) );
    $r4 = $q->update_question( $S, $set, $used, [ 'parent_graded' => 0, 'marks' => 3 ] );
    $ok( 'but saving the value it already has is fine (the editor sends it with every save)', ! empty( $r4['success'] ), json_encode( $r4 ) );

    $wpdb->update( "{$P}questions", [ 'parent_graded' => 1 ], [ 'id' => $used ] );
    $r5 = $q->update_question( $S, $set, $used, [ 'parent_graded' => 0 ] );
    $ok( 'a switch that is on cannot be turned off once the question is in a paper', ( $r5['error'] ?? '' ) === 'parent_graded_locked' && (int) $wpdb->get_var( "SELECT parent_graded FROM {$P}questions WHERE id = $used" ) === 1, json_encode( $r5 ) );
    $wpdb->query( "DELETE FROM {$P}question_sets WHERE id = $set" );
    wp_set_current_user( 0 );
} else {
    echo "NOTE  no school-wide staff user on this site: the switch-lock checks were skipped\n";
}

// ── cleanup ────────────────────────────────────────────────────────────────────────────────────────────────────────
$in  = static fn( array $a ) => $a ? implode( ',', array_map( 'intval', $a ) ) : '0';
$att = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$P}attempts WHERE paper_id = $paper" ) );
$wpdb->query( "DELETE FROM {$P}attempt_answers WHERE attempt_id IN (" . $in( $att ) . ')' );
$wpdb->query( "DELETE FROM {$P}attempts WHERE paper_id = $paper" );
$wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id = $paper" );
$wpdb->query( "DELETE FROM {$P}exam_papers WHERE id = $paper" );
$wpdb->query( "DELETE FROM {$P}exam_series WHERE id = $ser" );
$wpdb->query( "DELETE FROM {$P}enrollments WHERE id IN (" . $in( $made['enrol'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}students WHERE id IN (" . $in( $made['students'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}question_options WHERE question_id IN (" . $in( $made['q'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}questions WHERE id IN (" . $in( $made['q'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id = $subj" );
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}questions WHERE question_text LIKE '$tag%'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}students WHERE admission_number LIKE '$tag%'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE series_id = $ser" );
$ok( 'cleanup left nothing behind', $left === 0, (string) $left );

echo "theory-parent-marks: $pass passed, $fail failed\n";
