<?php
/**
 * Removes questions written for OTHER class levels from the question POOL of a paper that has already been built.
 *
 * Run (dry run, changes nothing):  wp eval-file tools/repair-paper-level-pool.php <paper_id>
 * Run (apply):                     wp eval-file tools/repair-paper-level-pool.php <paper_id> apply
 *
 * WHY THIS EXISTS: a paper that is already active cannot be recomposed (ExamPaperService::compose refuses, correctly,
 * because that would change a paper students are sitting). But a paper built before the level fix has other levels'
 * questions in its pool, and every student who has NOT yet started would still be dealt some of them. This cleans the
 * pool so those students get a clean paper.
 *
 * WHAT IT DOES NOT DO, ON PURPOSE:
 *   - It never touches a started attempt. A student already dealt a question keeps it (their stored order, their answers,
 *     their score are all left alone). What to do about them is a decision for the school; audit-paper-level-leak.php
 *     lists them.
 *   - It never adds a question. It only removes rows from paper_questions that are clearly foreign.
 *   - It leaves "unplaced" questions (no readable level) alone: not clearly wrong.
 *   - It refuses a WAEC paper, a paper with no resolvable class level, and any removal that would leave the pool smaller
 *     than the paper needs per student (it then changes nothing and says so).
 *   - The rows it removes are written to a log option first, so the removal can be undone.
 */
global $wpdb;

$P      = $wpdb->prefix . 'educbt_';
$paper  = isset( $args[0] ) ? (int) $args[0] : 0;
$apply  = isset( $args[1] ) && $args[1] === 'apply';
$norm   = static fn( string $s ): string => strtoupper( preg_replace( '/\s+/', '', $s ) ?? '' );

if ( $paper <= 0 ) { echo "usage: repair-paper-level-pool.php <paper_id> [apply]\n"; return; }

$p = $wpdb->get_row( $wpdb->prepare(
    "SELECT p.*, c.level_id AS class_level, l.name AS level_name FROM {$P}exam_papers p
     LEFT JOIN {$P}classes c ON c.id = p.class_id LEFT JOIN {$P}class_levels l ON l.id = c.level_id WHERE p.id = %d", $paper ), ARRAY_A );
if ( ! $p )                          { echo "paper $paper not found\n"; return; }
if ( ! empty( $p['waec_mode'] ) )    { echo "refused: a WAEC practice paper is not tied to one class level\n"; return; }
$level_id = (int) $p['class_level'];
if ( $level_id <= 0 )                { echo "refused: this paper's class has no level, so what is foreign cannot be told\n"; return; }
$compact = $norm( (string) $p['level_name'] );

$pool = (array) $wpdb->get_results( $wpdb->prepare(
    "SELECT pq.id AS pq_id, pq.question_id, pq.sort_order, pq.marks, q.class, q.question_set_id, q.question_type, qs.level_id AS set_level
     FROM {$P}paper_questions pq INNER JOIN {$P}questions q ON q.id = pq.question_id
     LEFT JOIN {$P}question_sets qs ON qs.id = q.question_set_id WHERE pq.paper_id = %d", $paper ), ARRAY_A );

$foreign = []; $keep_obj = 0; $keep_theory = 0;
foreach ( $pool as $q ) {
    if ( (int) $q['question_set_id'] > 0 && $q['set_level'] !== null )      { $k = (int) $q['set_level'] === $level_id ? 'own' : 'foreign'; }
    elseif ( (int) $q['question_set_id'] > 0 )                               { $k = 'unplaced'; }
    elseif ( $norm( (string) $q['class'] ) === '' )                          { $k = 'unplaced'; }
    else                                                                     { $k = $norm( (string) $q['class'] ) === $compact ? 'own' : 'foreign'; }
    if ( $k === 'foreign' ) { $foreign[] = $q; continue; }
    if ( $q['question_type'] === 'theory' ) { $keep_theory++; } else { $keep_obj++; }
}

$per_student = (int) ( $p['objective_per_student'] ?: max( 0, (int) $p['question_count'] - $keep_theory ) );
echo sprintf( "paper #%d  %s  status=%s\n  pool now: %d questions; %d are from another level; %d objective + %d theory would remain\n  each student needs %d objective\n",
    $paper, $p['level_name'], $p['status'], count( $pool ), count( $foreign ), $keep_obj, $keep_theory, $per_student );

if ( ! $foreign )                        { echo "nothing to remove.\n"; return; }
if ( $keep_obj < $per_student )          { echo "refused, nothing changed: removing them would leave only $keep_obj objective questions, fewer than the $per_student each student needs. The level needs more questions first.\n"; return; }

$started = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$P}attempts WHERE paper_id = %d", $paper ) );
echo "  $started student attempt(s) already exist on this paper; they are NOT touched.\n";

if ( ! $apply ) { echo "\nDRY RUN: nothing changed. Add 'apply' to remove the " . count( $foreign ) . " foreign question(s) from the pool.\n"; return; }

$log_key = 'educbt_level_repair_' . $paper . '_' . gmdate( 'Ymd_His' );
update_option( $log_key, wp_json_encode( [ 'paper' => $paper, 'removed' => array_map( static fn( $r ) => [ 'question_id' => (int) $r['question_id'], 'sort_order' => (int) $r['sort_order'], 'marks' => (float) $r['marks'] ], $foreign ) ] ), false );

$ids = implode( ',', array_map( static fn( $r ) => (int) $r['pq_id'], $foreign ) );
$wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id = " . (int) $paper . " AND id IN ($ids)" );
$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$P}paper_questions WHERE paper_id = %d", $paper ) );
echo "\nAPPLIED: removed " . count( $foreign ) . " question(s); pool is now $left. Undo record saved in option '$log_key'.\n";
