<?php
/**
 * READ-ONLY. Lists every finished exam attempt whose stored total ("out of N") is not the total of the questions that
 * student was actually dealt. Changes nothing.
 *
 * Run: wp eval-file tools/audit-attempt-totals.php [school_id]
 *
 * Why this exists: before 3.39.3 the total was the marks of the whole question POOL, so a student dealt 30 questions from a
 * pool of 90 was shown as, for example, 13 / 136 and a percentage far too low. The percentage was also what was scaled into
 * the exam column of the report, so the exam score on the report was too low too.
 *
 * For each wrong attempt it prints: the student, what is stored, what it should be, the stored and corrected percentage,
 * and where that score has already travelled (the report column, and whether that term's result is compiled or published).
 * A student still writing is listed apart and is never a candidate for change.
 */
global $wpdb;

$P    = $wpdb->prefix . 'educbt_';
$only = isset( $args[0] ) && ctype_digit( (string) $args[0] ) ? (int) $args[0] : 0;
$sch  = $only > 0 ? $wpdb->prepare( 'AND a.school_id = %d', $only ) : '';

$rows = (array) $wpdb->get_results(
    "SELECT a.id, a.school_id, a.paper_id, a.student_id, a.status, a.raw_score, a.max_score, a.percentage, a.question_order,
            CONCAT(st.first_name,' ',st.last_name) AS student, s.name AS subject, p.is_practice
     FROM {$P}attempts a
     INNER JOIN {$P}exam_papers p ON p.id = a.paper_id
     LEFT JOIN {$P}students st ON st.id = a.student_id
     LEFT JOIN {$P}subjects_v2 s ON s.id = p.subject_id
     WHERE 1 = 1 $sch
     ORDER BY a.school_id, a.paper_id, a.id",
    ARRAY_A
);

$wrong = 0; $writing = 0; $no_order = 0; $checked = 0; $by_paper = [];

foreach ( $rows as $a ) {
    $order = json_decode( (string) $a['question_order'], true );
    if ( ! is_array( $order ) || ! array_filter( $order ) ) { $no_order++; continue; }   // nothing says what was dealt: cannot judge

    $should = \EduCBTPro\Services\TheoryChoice::achievable_marks( (int) $a['paper_id'], $order );
    $stored = (float) $a['max_score'];
    $checked++;

    if ( $should <= 0 || abs( $should - $stored ) < 0.005 ) { continue; }

    if ( in_array( (string) $a['status'], [ 'in_progress', 'started', 'active' ], true ) ) { $writing++; continue; }

    $wrong++;
    $new_pct = round( ( (float) $a['raw_score'] / $should ) * 100, 2 );
    $by_paper[ (int) $a['paper_id'] ][] = [ $a, $should, $new_pct ];
}

foreach ( $by_paper as $paper_id => $list ) {
    $first = $list[0][0];
    echo sprintf( "\nPAPER #%d  school %d  %s%s  [%d attempt(s) with a wrong total]\n", $paper_id, $first['school_id'], $first['subject'] ?: 'subject', $first['is_practice'] ? ' (CA / practice)' : '', count( $list ) );
    foreach ( $list as [ $a, $should, $new_pct ] ) {
        $score_row = $wpdb->get_row( $wpdb->prepare( "SELECT id, score, max_score, term_id, class_id, subject_id, student_id, source FROM {$P}assessment_scores WHERE attempt_id = %d LIMIT 1", (int) $a['id'] ), ARRAY_A );
        $where = 'not yet on a report';
        if ( $score_row ) {
            $res = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$P}subject_results WHERE student_id = %d AND subject_id = %d AND term_id = %d LIMIT 1", $score_row['student_id'], $score_row['subject_id'], $score_row['term_id'] ) );
            $where = 'report exam column ' . $score_row['score'] . ' / ' . $score_row['max_score'] . ( $res ? ", term result is '$res'" : ', no term result built yet' );
        }
        echo sprintf( "  attempt #%-6d %-28s %-9s %s / %s = %s%%   should be %s / %s = %s%%   (%s)\n",
            $a['id'], mb_strimwidth( trim( (string) $a['student'] ), 0, 28, '' ), $a['status'],
            $a['raw_score'], $a['max_score'], round( (float) $a['percentage'], 1 ),
            $a['raw_score'], $should + 0, $new_pct, $where );
    }
}

echo sprintf( "\nSUMMARY: %d finished attempt(s) have a wrong total; %d checked; %d still writing (listed nowhere, never changed); %d with no stored order (cannot tell, left alone).\n", $wrong, $checked, $writing, $no_order );
echo "Nothing was changed.\n";
