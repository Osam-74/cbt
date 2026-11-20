<?php
/**
 * English passages: when the pool is bigger than the paper, a student must get whole passages, never part of one.
 * Run on a local site with the plugin active:   wp eval-file tools/test-passage-draw.php
 * Pure logic, writes nothing.
 */
global $pass, $fail; $pass = 0; $fail = 0;
function ok( $name, $cond, $detail = '' ) { global $pass, $fail; if ( $cond ) { $pass++; } else { $fail++; echo "FAIL  $name  $detail\n"; } }
function pool( $sizes, $standalone ) { $p = []; $id = 1; foreach ( $sizes as $pid => $n ) { for ( $i = 0; $i < $n; $i++ ) { $p[] = [ 'id' => $id++, 'passage_id' => $pid, 'passage_position' => $i ]; } } for ( $i = 0; $i < $standalone; $i++ ) { $p[] = [ 'id' => $id++, 'passage_id' => 0, 'passage_position' => 0 ]; } return $p; }
function whole( $rows, $sizes ) { $c = []; foreach ( $rows as $r ) { if ( $r['passage_id'] > 0 ) { $c[ $r['passage_id'] ] = ( $c[ $r['passage_id'] ] ?? 0 ) + 1; } } foreach ( $c as $pid => $n ) { if ( $n !== $sizes[ $pid ] ) { return false; } } return true; }
$svc = new EduCBTPro\Services\PassageService();

$sizes = [ 9 => 4 ]; $pl = pool( $sizes, 6 ); $bad = $over = $dup = $short = 0;
for ( $r = 0; $r < 3000; $r++ ) { $d = $svc->draw_for_student( $pl, 5 ); if ( ! whole( $d['rows'], $sizes ) ) { $bad++; } if ( count( $d['rows'] ) > 5 ) { $over++; } if ( $d['short_by'] > 0 ) { $short++; } $ids = array_column( $d['rows'], 'id' ); if ( count( $ids ) !== count( array_unique( $ids ) ) ) { $dup++; } }
ok( 'one 4-question passage, 5 of 10: never a partial passage', 0 === $bad, "$bad broken" );
ok( 'never over the target', 0 === $over ); ok( 'never repeats a question', 0 === $dup ); ok( 'paper is full in that case', 0 === $short );

$sizes = [ 1 => 5, 2 => 4, 3 => 3, 4 => 2 ]; $pl = pool( $sizes, 8 ); $bad = $over = 0;
foreach ( [ 6, 8, 10, 12, 15, 18 ] as $t ) { for ( $r = 0; $r < 600; $r++ ) { $d = $svc->draw_for_student( $pl, $t ); if ( ! whole( $d['rows'], $sizes ) ) { $bad++; } if ( count( $d['rows'] ) > $t ) { $over++; } } }
ok( 'four passages of mixed size, many targets: never a partial passage', 0 === $bad, "$bad broken" );
ok( 'mixed passages: never over the target', 0 === $over );

$sizes = [ 1 => 5, 2 => 6 ]; $d = $svc->draw_for_student( pool( $sizes, 7 ), 4 );
ok( 'target smaller than any passage: whole standalone questions only', whole( $d['rows'], $sizes ) && 4 === count( $d['rows'] ) && ! array_filter( $d['rows'], fn( $r ) => $r['passage_id'] > 0 ) );

$sizes = [ 1 => 4, 2 => 4 ]; $d = $svc->draw_for_student( pool( $sizes, 0 ), 6 );
ok( 'cannot fill exactly: one whole passage, shortfall reported, never cut', whole( $d['rows'], $sizes ) && 4 === count( $d['rows'] ) && 2 === $d['short_by'] );

$pl = pool( [], 20 ); $d = $svc->draw_for_student( $pl, 8 );
ok( 'no passages: exactly the target', 8 === count( $d['rows'] ) && 0 === $d['short_by'] );
$seen = []; for ( $r = 0; $r < 400; $r++ ) { foreach ( $svc->draw_for_student( $pl, 8 )['rows'] as $x ) { $seen[ $x['id'] ] = 1; } }
ok( 'no passages: every question can be drawn', 20 === count( $seen ), count( $seen ) . ' of 20' );

$d = $svc->draw_for_student( pool( [ 9 => 4 ], 2 ), 10 );
ok( 'pool not larger than the target: everything used', 6 === count( $d['rows'] ) && 0 === $d['short_by'] );

$sizes = [ 9 => 4 ]; $pl = pool( $sizes, 6 ); $sp = 0; $ss = [];
for ( $r = 0; $r < 1000; $r++ ) { foreach ( $svc->draw_for_student( $pl, 5 )['rows'] as $x ) { if ( $x['passage_id'] ) { $sp++; } else { $ss[ $x['id'] ] = 1; } } }
ok( 'fair: the passage appears and every standalone question can', $sp > 0 && 6 === count( $ss ) );

// ── best_shortfall must agree with brute force over every possible set of whole units
function brute( $sizes, $single, $target ) { $best = 0; $n = count( $sizes ); for ( $m = 0; $m < ( 1 << $n ); $m++ ) { $t = 0; for ( $i = 0; $i < $n; $i++ ) { if ( $m & ( 1 << $i ) ) { $t += $sizes[ $i ]; } } if ( $t > $target ) { continue; } $best = max( $best, min( $target, $t + $single ) ); } return $target - $best; }
mt_srand( 42 ); $mismatch = 0; $cases = 0;
for ( $c = 0; $c < 400; $c++ ) {
    $np = mt_rand( 0, 5 ); $sizes = []; for ( $i = 0; $i < $np; $i++ ) { $sizes[] = mt_rand( 2, 7 ); } $single = mt_rand( 0, 6 );
    $total = array_sum( $sizes ) + $single; if ( $total < 2 ) { continue; } $target = mt_rand( 1, $total );
    $rows = []; $id = 1; foreach ( $sizes as $k => $n ) { for ( $j = 0; $j < $n; $j++ ) { $rows[] = [ 'id' => $id++, 'passage_id' => $k + 1 ]; } } for ( $j = 0; $j < $single; $j++ ) { $rows[] = [ 'id' => $id++, 'passage_id' => 0 ]; }
    $want = ( $target >= $total ) ? 0 : brute( $sizes, $single, $target ); $got = $svc->best_shortfall( $rows, $target ); $cases++;
    if ( $want !== $got ) { $mismatch++; if ( $mismatch < 3 ) { echo "  mismatch sizes=" . json_encode( $sizes ) . " single=$single target=$target want=$want got=$got\n"; } }
}
ok( "best_shortfall matches brute force on $cases random pools", 0 === $mismatch, "$mismatch mismatches" );
ok( 'two 4-question passages, target 6: 2 short (cannot fill without cutting)', 2 === $svc->best_shortfall( pool( [ 1 => 4, 2 => 4 ], 0 ), 6 ) );
ok( 'two 4-question passages + 2 standalone, target 6: fillable exactly', 0 === $svc->best_shortfall( pool( [ 1 => 4, 2 => 4 ], 2 ), 6 ) );
ok( 'the actual draw never comes up shorter than best_shortfall says is unavoidable', ( function() use ( $svc ) { for ( $r = 0; $r < 300; $r++ ) { $pl = pool( [ 1 => 5, 2 => 3, 3 => 4 ], 1 ); $d = $svc->draw_for_student( $pl, 9 ); if ( $d['short_by'] < $svc->best_shortfall( $pl, 9 ) ) { return false; } } return true; } )() );

echo "{$pass} passed, {$fail} failed\n";
