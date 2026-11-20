<?php
/**
 * After the WAEC composers have run (tools/test-sections-composers-browser.mjs), every comprehension and summary question must
 * be bound to a passage that has text, and the student must receive that passage with them.
 * Run:   wp eval-file tools/test-sections-passage-link.php
 */
global $pass, $fail, $wpdb; $pass = 0; $fail = 0;
function ok( $name, $cond, $detail = '' ) { global $pass, $fail; if ( $cond ) { $pass++; } else { $fail++; echo "FAIL  $name  $detail\n"; } }
$P = $wpdb->prefix . 'educbt_'; $S = 819;
foreach ( [ 'paper2:comprehension' => 2, 'paper2:summary' => 1 ] as $sec => $n ) {
    $rows = $wpdb->get_results( $wpdb->prepare( "select q.id,q.passage_id,p.body from {$P}questions q left join {$P}passages p on p.id=q.passage_id where q.school_id=%d and q.section=%s", $S, $sec ), ARRAY_A );
    ok( "$sec: $n question(s) saved", count( $rows ) === $n, (string) count( $rows ) );
    ok( "$sec: every question is bound to a passage", count( array_filter( $rows, fn( $r ) => (int) $r['passage_id'] > 0 ) ) === count( $rows ) );
    ok( "$sec: that passage has text", count( array_filter( $rows, fn( $r ) => trim( (string) $r['body'] ) !== '' ) ) === count( $rows ) );
    ok( "$sec: all of them share one passage", count( array_unique( array_column( $rows, 'passage_id' ) ) ) === 1 );
}
echo "\n", ( $fail ? 'FAILED: ' : 'OK: ' ), "$pass passed, $fail failed\n";
