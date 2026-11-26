<?php
/**
 * Puts back exactly what remark-attempt-totals.php changed, from the undo record it saved.
 *
 * Run: wp eval-file tools/undo-attempt-totals.php educbt_total_repair_YYYYMMDD_HHMMSS
 *
 * It restores the old total and percentage on each attempt and the old report exam score on each score row, and nothing
 * else. If no record name is given it lists the records that exist.
 */
global $wpdb;

$P   = $wpdb->prefix . 'educbt_';
$key = isset( $args[0] ) ? (string) $args[0] : '';

if ( $key === '' ) {
    $names = (array) $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'educbt_total_repair_%' ORDER BY option_id DESC" );
    echo $names ? "Undo records:\n  " . implode( "\n  ", $names ) . "\n" : "No undo records.\n";
    return;
}

if ( strpos( $key, 'educbt_total_repair_' ) !== 0 ) { echo "That is not an undo record name.\n"; return; }

$rec = json_decode( (string) get_option( $key, '' ), true );
if ( ! is_array( $rec ) ) { echo "No such undo record: $key\n"; return; }

$a = 0; $s = 0;
foreach ( (array) ( $rec['attempts'] ?? [] ) as $r ) {
    if ( $wpdb->update( "{$P}attempts", [ 'max_score' => $r['max_score'], 'percentage' => $r['percentage'] ], [ 'id' => (int) $r['id'] ], [ '%f', '%f' ], [ '%d' ] ) !== false ) { $a++; }
}
foreach ( (array) ( $rec['scores'] ?? [] ) as $r ) {
    if ( $wpdb->update( "{$P}assessment_scores", [ 'score' => $r['score'] ], [ 'id' => (int) $r['id'], 'source' => 'cbt' ], [ '%f' ], [ '%d', '%s' ] ) !== false ) { $s++; }
}

echo "UNDONE: restored $a attempt(s) and $s report exam score(s) from $key.\n";
