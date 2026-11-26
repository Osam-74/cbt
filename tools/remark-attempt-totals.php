<?php
/**
 * Corrects the stored total ("out of N") and percentage of finished attempts to the marks of the questions each student was
 * actually dealt, and re-scales the exam score that was delivered to the report from that attempt.
 *
 * Run (dry run, changes nothing): wp eval-file tools/remark-attempt-totals.php [school_id] [paper_id]
 * Run (apply):                    wp eval-file tools/remark-attempt-totals.php [school_id] [paper_id] apply
 *
 * WHAT IT CHANGES, and only this:
 *   - attempts.max_score and attempts.percentage, for a FINISHED attempt whose stored total is wrong.
 *   - the assessment_scores row that this very attempt delivered (source 'cbt', attempt_id = this attempt): its score is
 *     re-scaled from raw / correct total, so the report's exam column is right.
 *
 * WHAT IT NEVER TOUCHES:
 *   - raw_score, answers, marks awarded, submission times: the student's actual work is not edited.
 *   - a student still writing.
 *   - a score a teacher typed by hand (source 'manual'): it is skipped and reported, never overwritten.
 *   - an attempt with no stored order (nothing says what was dealt).
 *   - compiled or published term results. Those are copies; the tool reports them so the school recompiles on purpose.
 *
 * SAFETY: every old value is written to a log option BEFORE any change, so the whole run can be undone. A dry run is the
 * default. Only an attempt whose corrected total is a real number greater than zero is changed.
 */
global $wpdb;

$P     = $wpdb->prefix . 'educbt_';
$a_    = array_values( (array) ( $args ?? [] ) );
$apply = in_array( 'apply', $a_, true );
$nums  = array_values( array_filter( $a_, static fn( $x ) => ctype_digit( (string) $x ) ) );
$only  = isset( $nums[0] ) ? (int) $nums[0] : 0;
$paper = isset( $nums[1] ) ? (int) $nums[1] : 0;

$cond = '1 = 1';
if ( $only > 0 )  { $cond .= $wpdb->prepare( ' AND a.school_id = %d', $only ); }
if ( $paper > 0 ) { $cond .= $wpdb->prepare( ' AND a.paper_id = %d', $paper ); }

$rows = (array) $wpdb->get_results(
    "SELECT a.id, a.school_id, a.paper_id, a.student_id, a.status, a.raw_score, a.max_score, a.percentage, a.question_order
     FROM {$P}attempts a WHERE $cond ORDER BY a.school_id, a.paper_id, a.id",
    ARRAY_A
);

$component_max = static function ( int $component_id ) use ( $wpdb, $P ): float {
    return (float) $wpdb->get_var( $wpdb->prepare( "SELECT max_score FROM {$P}assessment_components WHERE id = %d", $component_id ) );
};

$plan = []; $skipped_writing = 0; $skipped_order = 0; $manual = [];

foreach ( $rows as $a ) {
    if ( in_array( (string) $a['status'], [ 'in_progress', 'started', 'active' ], true ) ) { $skipped_writing++; continue; }
    $order = json_decode( (string) $a['question_order'], true );
    if ( ! is_array( $order ) || ! array_filter( $order ) ) { $skipped_order++; continue; }

    $should = \EduCBTPro\Services\TheoryChoice::achievable_marks( (int) $a['paper_id'], $order );
    if ( $should <= 0 || abs( $should - (float) $a['max_score'] ) < 0.005 ) { continue; }

    $new_pct = round( ( (float) $a['raw_score'] / $should ) * 100, 2 );
    $score   = $wpdb->get_row( $wpdb->prepare( "SELECT id, score, max_score, component_id, source, term_id, student_id, subject_id FROM {$P}assessment_scores WHERE attempt_id = %d LIMIT 1", (int) $a['id'] ), ARRAY_A );

    $item = [ 'attempt' => $a, 'should' => $should, 'new_pct' => $new_pct, 'score' => null, 'new_scaled' => null ];

    if ( $score ) {
        if ( (string) $score['source'] === 'manual' ) {
            $manual[] = [ $a['id'], $score['id'] ];          // a teacher typed this: leave it exactly as it is
        } else {
            $cmax = $component_max( (int) $score['component_id'] ) ?: (float) $score['max_score'];
            $item['score']      = $score;
            $item['new_scaled'] = round( ( (float) $a['raw_score'] / $should ) * $cmax, 2 );
        }
    }
    $plan[] = $item;
}

echo sprintf( "%d finished attempt(s) have a wrong total and would be corrected.\n", count( $plan ) );
echo sprintf( "  skipped: %d still writing, %d with no stored order, %d whose report score was typed by a teacher (kept exactly as is).\n", $skipped_writing, $skipped_order, count( $manual ) );

$published = 0;
foreach ( $plan as $it ) {
    if ( $it['score'] ) {
        $st = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$P}subject_results WHERE student_id = %d AND subject_id = %d AND term_id = %d LIMIT 1", $it['score']['student_id'], $it['score']['subject_id'], $it['score']['term_id'] ) );
        if ( $st && in_array( $st, [ 'compiled', 'approved', 'published' ], true ) ) { $published++; }
    }
}
if ( $published > 0 ) {
    echo "  NOTE: $published of these already sit in a compiled, approved or published term result. This tool corrects the exam score\n        but does NOT rebuild those term results. Recompile the term after applying, on purpose, so positions and grades follow.\n";
}

if ( ! $plan ) { echo "Nothing to do.\n"; return; }

if ( ! $apply ) {
    foreach ( array_slice( $plan, 0, 12 ) as $it ) {
        $a = $it['attempt'];
        echo sprintf( "  attempt #%d: out of %s -> %s, %s%% -> %s%%%s\n", $a['id'], $a['max_score'] + 0, $it['should'] + 0, round( (float) $a['percentage'], 1 ), $it['new_pct'],
            $it['score'] ? sprintf( '; report exam %s -> %s', $it['score']['score'] + 0, $it['new_scaled'] ) : '' );
    }
    if ( count( $plan ) > 12 ) { echo '  ... and ' . ( count( $plan ) - 12 ) . " more\n"; }
    echo "\nDRY RUN: nothing was changed. Add 'apply' to correct these " . count( $plan ) . " attempt(s).\n";
    return;
}

// Write the undo record FIRST. If this fails, nothing is changed.
$undo = [ 'when' => gmdate( 'c' ), 'attempts' => [], 'scores' => [] ];
foreach ( $plan as $it ) {
    $a = $it['attempt'];
    $undo['attempts'][] = [ 'id' => (int) $a['id'], 'max_score' => $a['max_score'], 'percentage' => $a['percentage'] ];
    if ( $it['score'] ) { $undo['scores'][] = [ 'id' => (int) $it['score']['id'], 'score' => $it['score']['score'] ]; }
}
$key = 'educbt_total_repair_' . gmdate( 'Ymd_His' );
if ( ! update_option( $key, wp_json_encode( $undo ), false ) ) { echo "Could not save the undo record, so NOTHING was changed.\n"; return; }

$done = 0; $scaled = 0;
foreach ( $plan as $it ) {
    $a = $it['attempt'];
    $ok = $wpdb->update( "{$P}attempts", [ 'max_score' => $it['should'], 'percentage' => $it['new_pct'] ], [ 'id' => (int) $a['id'] ], [ '%f', '%f' ], [ '%d' ] );
    if ( $ok !== false ) { $done++; }
    if ( $it['score'] && $it['new_scaled'] !== null ) {
        $wpdb->update( "{$P}assessment_scores", [ 'score' => $it['new_scaled'] ], [ 'id' => (int) $it['score']['id'], 'source' => 'cbt' ], [ '%f' ], [ '%d', '%s' ] );
        $scaled++;
    }
}

echo sprintf( "\nAPPLIED: corrected %d attempt(s) and re-scaled %d report exam score(s). Undo record saved as option '%s'.\n", $done, $scaled, $key );
echo "To undo: wp eval-file tools/undo-attempt-totals.php $key\n";
