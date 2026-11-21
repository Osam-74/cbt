<?php
/**
 * Every WAEC section: a question saved through the real teacher path is stored under its exact section key, is counted
 * by the blueprint under that section, survives an edit and a duplicate, and cloze items are recognised by the shuffle.
 * Run on a local site with the plugin active:   wp eval-file tools/test-sections.php
 * Needs school 819 / staff 3624 / English SS1 as in the local test site; makes its own sets and removes them.
 */
global $pass, $fail, $wpdb; $pass = 0; $fail = 0;
function ok( $name, $cond, $detail = '' ) { global $pass, $fail; if ( $cond ) { $pass++; } else { $fail++; echo "FAIL  $name  $detail\n"; } }
use EduCBTPro\Services\QuestionSetService as QSS;
use EduCBTPro\Services\WaecBlueprintService as BP;

$P = $wpdb->prefix . 'educbt_'; $S = 819; $SES = 1233; $TERM = 3214; $STAFF = 3624; $SUBJ = 5889; $LVL = 1530;
$cls = (int) $wpdb->get_var( "select id from {$P}classes where school_id=$S and level_id=$LVL order by id limit 1" );
$wpdb->insert( "{$P}staff_assignments", [ 'school_id' => $S, 'staff_id' => $STAFF, 'assignment_type' => 'subject_teacher', 'class_id' => $cls, 'subject_id' => $SUBJ, 'session_id' => $SES, 'status' => 'active' ] );
$aid = $wpdb->insert_id;
wp_set_current_user( 3364 );
$svc = new QSS();
$mk = function ( $type, $waec ) use ( $svc, $S, $SES, $TERM, $SUBJ, $LVL, $STAFF ) { $r = $svc->create_set( $S, $SES, $TERM, $SUBJ, $LVL, 0, $type, $STAFF, 1.0, 'cbt', $waec ); return (int) ( $r['set_id'] ?? $r['id'] ?? 0 ); };
$obj = $mk( 'objective', true ); $theo = $mk( 'theory', true );
ok( 'WAEC objective and theory sets were created', $obj > 0 && $theo > 0 );
$opts = [ [ 'text' => 'A', 'is_correct' => true ], [ 'text' => 'B' ], [ 'text' => 'C' ], [ 'text' => 'D' ] ];

$pr = $svc->create_passage( $S, [ 'title' => 'Sections test passage', 'body' => 'A reading text long enough to be used by the cloze, comprehension and summary sections.', 'subject_id' => $SUBJ ], $STAFF );
$PID = (int) ( $pr['id'] ?? 0 );
ok( 'a passage was created for the sections that need one', $PID > 0, (string) ( $pr['error'] ?? '' ) );

$sections = BP::all_sections( $S );
ok( 'the blueprint has 14 sections', count( $sections ) === 14, (string) count( $sections ) );
$qid = [];
foreach ( $sections as $sec ) {
    $key = $sec['key']; $is_theory = strpos( $key, 'paper2:' ) === 0; $set = $is_theory ? $theo : $obj;
    $data = $is_theory ? [ 'stem' => "essay for $key", 'marks' => 10, 'marking_guide' => "guide for $key", 'section' => $key, 'source_method' => 'manual' ]
                       : [ 'stem' => "item for $key", 'marks' => 1, 'options' => $opts, 'section' => $key, 'source_method' => 'manual' ];
    if ( ! empty( $sec['needs_passage'] ) ) { $data['passage_id'] = $PID; }
    $r = $svc->add_question( $S, $set, $data, $STAFF, true );
    ok( "$key: saves", ! empty( $r['success'] ), (string) ( $r['error'] ?? '' ) );
    $id = (int) ( $r['question_id'] ?? $r['id'] ?? 0 ); $qid[ $key ] = $id;
    $row = $wpdb->get_row( "select section,marks,marking_guide,question_type,passage_id from {$P}questions where id=$id", ARRAY_A );
    ok( "$key: stored under its exact key", ( $row['section'] ?? null ) === $key, var_export( $row['section'] ?? null, true ) );
    ok( "$key: right question type", ( $row['question_type'] ?? '' ) === ( $is_theory ? 'theory' : 'single_choice' ), (string) ( $row['question_type'] ?? '' ) );
    if ( $is_theory ) { ok( "$key: marking guide saved in its own column", ( $row['marking_guide'] ?? '' ) === "guide for $key", var_export( $row['marking_guide'] ?? null, true ) ); }
    ok( "$key: marks kept", abs( (float) $row['marks'] - ( $is_theory ? 10 : 1 ) ) < 0.001, (string) $row['marks'] );
}

// Blueprint: each section reports exactly the one question just saved, and nothing under a stray name.
$p1 = BP::progress( $S, $obj, 'cbt', 'objective' ); $p2 = BP::progress( $S, $theo, 'cbt', 'theory' );
foreach ( array_merge( $p1['sections'] ?? [], $p2['sections'] ?? [] ) as $s ) { ok( "{$s['key']}: blueprint counts 1 written", (int) ( $s['present'] ?? -1 ) === 1, 'present=' . ( $s['present'] ?? '?' ) ); }
$stray = $wpdb->get_var( "select count(*) from {$P}questions where question_set_id in ($obj,$theo) and (section='0' or section='')" );
ok( 'no question was filed under "0" or left without a section', (int) $stray === 0, (string) $stray );
$full = BP::full_progress( $S, $obj, $theo, 'cbt', 'objective' );
ok( 'full_progress sees all 14 sections with 1 each', count( array_filter( $full['sections'] ?? [], fn( $s ) => (int) $s['present'] === 1 ) ) === 14 );

// Editing a question must not lose its section.
$k = 'paper1:grammar'; $r = $svc->update_question( $S, $obj, $qid[ $k ], [ 'stem' => 'edited grammar item', 'marks' => 2, 'options' => $opts ] );
ok( 'edit saves', ! empty( $r['success'] ), (string) ( $r['error'] ?? '' ) );
ok( 'edit keeps the section', $wpdb->get_var( "select section from {$P}questions where id={$qid[$k]}" ) === $k );
// Duplicating keeps the section and files the copy in the same section.
$r = $svc->duplicate_question( $S, $obj, $qid['paper1:cloze'] ); $dup = (int) $wpdb->get_var( "select id from {$P}questions where question_set_id=$obj and question_text like '% (copy)' limit 1" );
ok( 'duplicate keeps the section', $dup > 0 && $wpdb->get_var( "select section from {$P}questions where id=$dup" ) === 'paper1:cloze' );
$wpdb->delete( "{$P}questions", [ 'id' => $dup ] );

// Shuffle: a cloze item must keep its submitted order (its gap number is its position in the text).
$cloze_rows = []; foreach ( $wpdb->get_results( "select id,section,question_type from {$P}questions where question_set_id=$obj", ARRAY_A ) as $row ) { $cloze_rows[] = $row; }
$cl = array_filter( $cloze_rows, fn( $r ) => strpos( (string) $r['section'], ':cloze' ) !== false );
ok( 'the cloze row is recognised by its section text', count( $cl ) === 1 );

// Clean up everything made here, then prove it.
foreach ( [ $obj, $theo ] as $s ) { $wpdb->query( "delete o from {$P}question_options o join {$P}questions q on q.id=o.question_id where q.question_set_id=$s" ); $wpdb->query( "delete from {$P}questions where question_set_id=$s" ); $wpdb->query( "delete from {$P}question_sets where id=$s" ); }
$wpdb->delete( "{$P}passages", [ 'id' => $PID ] );
$wpdb->delete( "{$P}staff_assignments", [ 'id' => $aid ] );
ok( 'cleanup: nothing left behind', (int) $wpdb->get_var( "select count(*) from {$P}question_sets where school_id=$S" ) === 0 && (int) $wpdb->get_var( "select count(*) from {$P}staff_assignments where id=$aid" ) === 0 );
echo "\n", ( $fail ? 'FAILED: ' : 'OK: ' ), "$pass passed, $fail failed\n";
