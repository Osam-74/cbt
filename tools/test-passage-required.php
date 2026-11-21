<?php
/**
 * A WAEC cloze, comprehension or summary question must be written about a passage.
 * Judged: a question being ADDED, MOVED into such a section, or having its passage REMOVED.
 * Never judged: an older row (saved before this rule) that is edited for some other reason.
 * Run on a local site with the plugin active:   wp eval-file tools/test-passage-required.php
 * Needs school 819 / staff 3624 / English SS1 as in the local test site; makes its own sets and removes them.
 */
global $pass, $fail, $wpdb; $pass = 0; $fail = 0;
function ok( $name, $cond, $detail = '' ) { global $pass, $fail; if ( $cond ) { $pass++; } else { $fail++; echo "FAIL  $name  $detail\n"; } }
use EduCBTPro\Services\QuestionSetService as QSS;

$P = $wpdb->prefix . 'educbt_'; $S = 819; $SES = 1233; $TERM = 3214; $STAFF = 3624; $SUBJ = 5889; $LVL = 1530;
$cls = (int) $wpdb->get_var( "select id from {$P}classes where school_id=$S and level_id=$LVL order by id limit 1" );
$wpdb->insert( "{$P}staff_assignments", [ 'school_id' => $S, 'staff_id' => $STAFF, 'assignment_type' => 'subject_teacher', 'class_id' => $cls, 'subject_id' => $SUBJ, 'session_id' => $SES, 'status' => 'active' ] );
$aid = $wpdb->insert_id; wp_set_current_user( 3364 ); $svc = new QSS();
$mk = function ( $type, $waec ) use ( $svc, $S, $SES, $TERM, $SUBJ, $LVL, $STAFF ) { $r = $svc->create_set( $S, $SES, $TERM, $SUBJ, $LVL, 0, $type, $STAFF, 1.0, 'cbt', $waec ); return (int) ( $r['set_id'] ?? $r['id'] ?? 0 ); };
$obj = $mk( 'objective', true ); $theo = $mk( 'theory', true );
ok( 'WAEC objective and theory sets exist', $obj > 0 && $theo > 0 );
$opts = [ [ 'text' => 'A', 'is_correct' => true ], [ 'text' => 'B' ], [ 'text' => 'C' ], [ 'text' => 'D' ] ];
$pr = $svc->create_passage( $S, [ 'title' => 'Rule test passage', 'body' => 'A reading text long enough to be a real passage for the rule test.', 'subject_id' => $SUBJ ], $STAFF ); $PID = (int) ( $pr['id'] ?? 0 );
ok( 'a passage exists', $PID > 0 );
$count = function ( $set ) use ( $wpdb, $P ) { return (int) $wpdb->get_var( "select count(*) from {$P}questions where question_set_id=$set" ); };
$row = function ( $id ) use ( $wpdb, $P ) { return $wpdb->get_row( "select section,passage_id from {$P}questions where id=$id", ARRAY_A ); };
$obj_q = fn( $text, $section, $pid = 0 ) => [ 'stem' => $text, 'marks' => 1, 'options' => $opts, 'section' => $section, 'source_method' => 'manual' ] + ( $pid ? [ 'passage_id' => $pid ] : [] );
$th_q  = fn( $text, $section, $pid = 0 ) => [ 'stem' => $text, 'marks' => 10, 'marking_guide' => 'g', 'section' => $section, 'source_method' => 'manual' ] + ( $pid ? [ 'passage_id' => $pid ] : [] );
$id_of = fn( $r ) => (int) ( $r['question_id'] ?? $r['id'] ?? 0 );

// 1. ADD without a passage is refused, and nothing is saved.
foreach ( [ [ $obj, 'paper1:cloze', $obj_q ], [ $theo, 'paper2:comprehension', $th_q ], [ $theo, 'paper2:summary', $th_q ] ] as [ $set, $sec, $build ] ) {
    $before = $count( $set ); $r = $svc->add_question( $S, $set, $build( "no passage $sec", $sec ), $STAFF, true );
    ok( "add $sec without a passage is refused", empty( $r['success'] ) && ( $r['error'] ?? '' ) === 'passage_required', json_encode( $r ) );
    ok( "add $sec without a passage saves nothing", $count( $set ) === $before );
}
// 2. ADD with a passage works.
$r = $svc->add_question( $S, $obj, $obj_q( 'gap with passage', 'paper1:cloze', $PID ), $STAFF, true ); $cloze = $id_of( $r );
ok( 'add cloze with a passage is accepted', ! empty( $r['success'] ) && $cloze > 0, json_encode( $r ) );
ok( 'its passage is stored', (int) $row( $cloze )['passage_id'] === $PID );
// 3. Sections that need no passage, and no section at all, are unaffected.
$r = $svc->add_question( $S, $obj, $obj_q( 'antonym', 'paper1:antonyms' ), $STAFF, true ); $anto = $id_of( $r );
ok( 'a section that needs no passage is unaffected', ! empty( $r['success'] ) );
$r = $svc->add_question( $S, $obj, $obj_q( 'no section yet', '' ), $STAFF, true ); ok( 'a question with no section is unaffected', ! empty( $r['success'] ) );
// 4. Ordinary (non-WAEC) sets are never judged.
$plain = $mk( 'objective', false );
$r = $svc->add_question( $S, $plain, [ 'stem' => 'plain question', 'marks' => 1, 'options' => $opts, 'section' => 'paper1:cloze' ], $STAFF, true );
ok( 'an ordinary (non-WAEC) set is never judged', $plain === 0 || ( ! empty( $r['success'] ) || ( $r['error'] ?? '' ) !== 'passage_required' ), json_encode( $r ) );
// 5. MOVE a question into a passage section.
$r = $svc->update_question( $S, $obj, $anto, [ 'section' => 'paper1:cloze' ] );
ok( 'moving a question into cloze without a passage is refused', empty( $r['success'] ) && ( $r['error'] ?? '' ) === 'passage_required', json_encode( $r ) );
ok( 'and it stays where it was', $row( $anto )['section'] === 'paper1:antonyms' );
$r = $svc->update_question( $S, $obj, $anto, [ 'section' => 'paper1:cloze', 'passage_id' => $PID ] );
ok( 'moving it with a passage works', ! empty( $r['success'] ) && $row( $anto )['section'] === 'paper1:cloze' && (int) $row( $anto )['passage_id'] === $PID, json_encode( $r ) );
// 5b. A question that ALREADY carries a passage can be moved into cloze without sending the passage again.
$r = $svc->add_question( $S, $obj, $obj_q( 'already has a passage', 'paper1:grammar', $PID ), $STAFF, true ); $has = $id_of( $r );
$r = $svc->update_question( $S, $obj, $has, [ 'section' => 'paper1:cloze' ] );
ok( 'a question that already has a passage keeps it when moved into cloze', ! empty( $r['success'] ) && $row( $has )['section'] === 'paper1:cloze' && (int) $row( $has )['passage_id'] === $PID, json_encode( $r ) );
// 6. REMOVE the passage from a question in a passage section.
$r = $svc->update_question( $S, $obj, $cloze, [ 'passage_id' => 0 ] );
ok( 'taking the passage off a cloze question is refused', empty( $r['success'] ) && ( $r['error'] ?? '' ) === 'passage_required', json_encode( $r ) );
ok( 'and the passage is still attached', (int) $row( $cloze )['passage_id'] === $PID );
// 7. An older row (cloze, no passage) is never re-judged by an unrelated edit.
$r = $svc->add_question( $S, $obj, $obj_q( 'older row', 'paper1:grammar' ), $STAFF, true ); $old = $id_of( $r );
$wpdb->update( "{$P}questions", [ 'section' => 'paper1:cloze', 'passage_id' => null ], [ 'id' => $old ] );
$r = $svc->update_question( $S, $obj, $old, [ 'stem' => 'older row, reworded', 'marks' => 2, 'options' => $opts ] );
ok( 'an older passage-less cloze row can still be reworded', ! empty( $r['success'] ), json_encode( $r ) );
ok( 'and it keeps its section', $row( $old )['section'] === 'paper1:cloze' );
// 8. The REST layer says what to do, not a generic failure.
$ctl = file_get_contents( dirname( __DIR__ ) . '/includes/Api/QuestionController.php' );
ok( 'both the add and update messages are wired', substr_count( $ctl, "'passage_required'" ) >= 2 );
ok( 'the message tells the teacher what to do', strpos( $ctl, 'Choose or add the passage first' ) !== false );

foreach ( [ $obj, $theo, $plain ] as $s ) { if ( ! $s ) { continue; } $wpdb->query( "delete o from {$P}question_options o join {$P}questions q on q.id=o.question_id where q.question_set_id=$s" ); $wpdb->delete( "{$P}questions", [ 'question_set_id' => $s ] ); $wpdb->delete( "{$P}question_sets", [ 'id' => $s ] ); }
$wpdb->delete( "{$P}passages", [ 'id' => $PID ] ); $wpdb->delete( "{$P}staff_assignments", [ 'id' => $aid ] );
ok( 'cleanup: nothing left behind', (int) $wpdb->get_var( "select count(*) from {$P}question_sets where school_id=$S" ) === 0 && (int) $wpdb->get_var( "select count(*) from {$P}passages where school_id=$S and id=$PID" ) === 0 );
echo "\n", ( $fail ? 'FAILED: ' : 'OK: ' ), "$pass passed, $fail failed\n";
