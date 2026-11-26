<?php
/**
 * READ-ONLY. Finds every paper whose question pool, and every student attempt, holds a question written for a different
 * class level than the paper's own. Changes nothing.
 *
 * Run: wp eval-file tools/audit-paper-level-leak.php [school_id]
 *
 * A question is "foreign" to a paper when:
 *   - it sits in a question set whose level is not the paper's class's level, or
 *   - it sits in no set and the level name typed on it names a different level.
 * A question in no set with no readable level is reported separately as "unplaced" (it was in the pool; it is not clearly
 * wrong, but it is not clearly right either).
 *
 * For each affected paper it prints the pool counts. For each affected attempt it prints the student, how many foreign
 * questions that student was dealt, how many of them the student has already answered, and whether the attempt is still
 * open, so the school can decide what to do about papers that are already being written.
 */
global $wpdb;

$P      = $wpdb->prefix . 'educbt_';
$only   = isset( $args[0] ) ? (int) $args[0] : 0;
$norm   = static fn( string $s ): string => strtoupper( preg_replace( '/\s+/', '', $s ) ?? '' );

$where  = $only > 0 ? $wpdb->prepare( 'AND p.school_id = %d', $only ) : '';
$papers = (array) $wpdb->get_results(
    "SELECT p.id, p.school_id, p.subject_id, p.class_id, p.status, p.scheduled_at, p.waec_mode, p.is_practice,
            c.level_id AS class_level, l.name AS level_name, c.display_name AS class_name, s.name AS subject
     FROM {$P}exam_papers p
     LEFT JOIN {$P}classes c ON c.id = p.class_id
     LEFT JOIN {$P}class_levels l ON l.id = c.level_id
     LEFT JOIN {$P}subjects_v2 s ON s.id = p.subject_id
     WHERE p.waec_mode = 0 $where
     ORDER BY p.school_id, p.id",
    ARRAY_A
);

$classify = static function ( array $q, int $level_id, string $level_compact ) use ( $norm ): string {
    if ( (int) $q['question_set_id'] > 0 && $q['set_level'] !== null ) {
        return (int) $q['set_level'] === $level_id ? 'own' : 'foreign';
    }
    if ( (int) $q['question_set_id'] > 0 ) { return 'unplaced'; }
    $typed = $norm( (string) $q['class'] );
    if ( $typed === '' ) { return 'unplaced'; }
    return $typed === $level_compact ? 'own' : 'foreign';
};

$bad_papers = 0; $bad_attempts = 0; $open_bad = 0; $rows_out = [];

foreach ( $papers as $p ) {
    $level_id = (int) $p['class_level'];
    if ( $level_id <= 0 ) { continue; }
    $compact = $norm( (string) $p['level_name'] );

    $pool = (array) $wpdb->get_results( $wpdb->prepare(
        "SELECT q.id, q.class, q.question_set_id, qs.level_id AS set_level
         FROM {$P}paper_questions pq
         INNER JOIN {$P}questions q ON q.id = pq.question_id
         LEFT JOIN {$P}question_sets qs ON qs.id = q.question_set_id
         WHERE pq.paper_id = %d", (int) $p['id']
    ), ARRAY_A );

    $kind = []; $foreign_ids = [];
    foreach ( $pool as $q ) {
        $k = $classify( $q, $level_id, $compact ); $kind[ $k ] = ( $kind[ $k ] ?? 0 ) + 1;
        if ( $k === 'foreign' ) { $foreign_ids[ (int) $q['id'] ] = true; }
    }
    if ( ! $foreign_ids ) { continue; }
    $bad_papers++;

    echo sprintf( "\nPAPER #%d  school %d  %s  %s  [%s]  scheduled %s\n  pool: %d own, %d FOREIGN, %d unplaced\n",
        $p['id'], $p['school_id'], $p['subject'] ?: 'subject ' . $p['subject_id'], $p['class_name'] ?: 'class ' . $p['class_id'], $p['status'], $p['scheduled_at'] ?: 'n/a',
        $kind['own'] ?? 0, $kind['foreign'] ?? 0, $kind['unplaced'] ?? 0 );

    $attempts = (array) $wpdb->get_results( $wpdb->prepare(
        "SELECT a.id, a.student_id, a.status, a.question_order, a.started_at, a.submitted_at, a.raw_score,
                CONCAT(st.first_name,' ',st.last_name) AS student
         FROM {$P}attempts a LEFT JOIN {$P}students st ON st.id = a.student_id
         WHERE a.paper_id = %d ORDER BY a.id", (int) $p['id']
    ), ARRAY_A );

    foreach ( $attempts as $a ) {
        $order = json_decode( (string) $a['question_order'], true );
        $order = is_array( $order ) ? array_map( 'intval', $order ) : [];
        $got   = array_values( array_filter( $order, static fn( $id ) => isset( $foreign_ids[ $id ] ) ) );
        if ( ! $got ) { continue; }
        $bad_attempts++;
        $answered = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$P}attempt_answers WHERE attempt_id = %d AND question_id IN (" . implode( ',', array_map( 'intval', $got ) ) . ')', (int) $a['id']
        ) );
        $open = in_array( (string) $a['status'], [ 'in_progress', 'started', 'active' ], true );
        if ( $open ) { $open_bad++; }
        echo sprintf( "  attempt #%d  %-28s %-12s dealt %d of %d from another level, %d already answered%s\n",
            $a['id'], trim( (string) $a['student'] ), $a['status'], count( $got ), count( $order ), $answered, $open ? '   <- STILL WRITING' : '' );
    }
}

echo sprintf( "\nSUMMARY: %d paper(s) with questions from another level; %d attempt(s) dealt such questions (%d still in progress).\n", $bad_papers, $bad_attempts, $open_bad );
echo "Nothing was changed.\n";
