<?php
/**
 * Passage edit / delete rules and the class teacher's population chart. Self-contained: everything is tagged ZPD and removed at the end.
 * Run: wp eval-file tools/test-passage-delete.php
 */
use EduCBTPro\Services\QuestionSetService as Q;
use EduCBTPro\Services\PopulationService as Pop;
use EduCBTPro\Core\Schema;
global $pass, $fail, $wpdb; $pass = 0; $fail = 0;
function ok( $n, $c, $d = '' ) { global $pass, $fail; if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } }
$P = $wpdb->prefix . 'educbt_'; $S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
$qt = $P . 'questions'; $ot = Schema::table( 'question_options' ); $pt = Schema::table( 'passages' ); $st = Schema::table( 'question_sets' );
$eng = (int) $wpdb->get_var( "SELECT id FROM {$P}subjects_v2 WHERE name='English Language' AND school_id=$S LIMIT 1" );
$lvl = (int) $wpdb->get_var( "SELECT level_id FROM {$P}classes WHERE school_id=$S ORDER BY id LIMIT 1" );
$sess = (int) $wpdb->get_var( "SELECT id FROM {$P}academic_sessions WHERE school_id=$S AND is_current=1 LIMIT 1" ) ?: (int) $wpdb->get_var( "SELECT id FROM {$P}academic_sessions WHERE school_id=$S ORDER BY id DESC LIMIT 1" );
$principal = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->users} WHERE user_login='DSS001.STF.007'" );
$teacher   = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->users} WHERE user_login='DSS001.STF.008'" );

$cleanup = static function () use ( $wpdb, $P, $qt, $ot, $pt, $st, $S ) {
    $ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$qt} WHERE school_id=$S AND question_text LIKE 'ZPD %'" ) );
    if ( $ids ) { $l = implode( ',', $ids ); $wpdb->query( "DELETE FROM {$P}paper_questions WHERE question_id IN ($l)" ); $wpdb->query( "DELETE FROM {$ot} WHERE question_id IN ($l)" ); $wpdb->query( "DELETE FROM {$qt} WHERE id IN ($l)" ); }
    $wpdb->query( "DELETE FROM {$pt} WHERE school_id=$S AND title LIKE 'ZPD %'" );
    $wpdb->query( "DELETE FROM {$st} WHERE school_id=$S AND reviewer_comment='ZPD'" );
    $wpdb->query( "DELETE FROM {$P}exam_papers WHERE school_id=$S AND venue='ZPD paper'" );
};
$cleanup();
$mkset = static function ( string $status ) use ( $wpdb, $st, $S, $eng, $lvl, $sess ) { $wpdb->insert( $st, [ 'school_id' => $S, 'session_id' => $sess, 'subject_id' => $eng, 'level_id' => $lvl, 'status' => $status, 'reviewer_comment' => 'ZPD', 'teacher_id' => 0 ] ); return (int) $wpdb->insert_id; };
$mkpass = static function ( string $title ) use ( $wpdb, $pt, $S, $eng ) { $wpdb->insert( $pt, [ 'school_id' => $S, 'subject_id' => $eng, 'title' => 'ZPD ' . $title, 'body' => 'Some text ' . $title, 'status' => 'active' ] ); return (int) $wpdb->insert_id; };
$mkq = static function ( int $set, int $pass, string $txt, int $parent = 0 ) use ( $wpdb, $qt, $ot, $S, $eng ) {
    $wpdb->insert( $qt, [ 'school_id' => $S, 'subject_id' => $eng, 'question_set_id' => $set, 'passage_id' => $pass ?: null, 'question_text' => 'ZPD ' . $txt, 'question_type' => 'mcq', 'status' => 'active', 'approval_status' => 'pending', 'parent_id' => $parent ?: null, 'marks' => 1 ] );
    $id = (int) $wpdb->insert_id; foreach ( [ 'A', 'B' ] as $k ) { $wpdb->insert( $ot, [ 'question_id' => $id, 'option_text' => 'opt ' . $k, 'is_correct' => 0, 'sort_order' => 0 ] ); } return $id; };
$exists = static fn ( string $t, string $w ) => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE $w" );

wp_set_current_user( $principal ); $svc = new Q();
// ── A: a normal delete ───────────────────────────────────────────────────────────
$draft = $mkset( 'draft' ); $other = $mkset( 'draft' );
$pA = $mkpass( 'A' ); $pB = $mkpass( 'B' );
$a1 = $mkq( $draft, $pA, 'a1' ); $a2 = $mkq( $draft, $pA, 'a2' ); $a3 = $mkq( $draft, $pA, 'a3' );
$child = $mkq( $draft, 0, 'a1 child', $a1 );                        // a part belonging to a1
$b1 = $mkq( $draft, $pB, 'b1' ); $loose = $mkq( $draft, 0, 'loose' ); $o1 = $mkq( $other, $pB, 'other-set b' );
$pv = $svc->passage_delete_preview( $S, $pA );
ok( 'preview finds the passage', $pv['found'] && $pv['title'] === 'ZPD A' );
ok( 'preview counts the 3 questions on it', $pv['questions'] === 3, json_encode( $pv ) );
ok( 'preview says it is allowed when every set is a draft', $pv['allowed'] === true, $pv['reason'] );
ok( 'preview counts how many sets it touches', $pv['sets'] === 1 );
$pvB = $svc->passage_delete_preview( $S, $pB ); ok( 'a passage used in two sets counts both', $pvB['questions'] === 2 && $pvB['sets'] === 2, json_encode( $pvB ) );
$r = $svc->delete_passage_with_questions( $S, $pA );
ok( 'delete succeeds', ! empty( $r['success'] ), json_encode( $r ) );
ok( '...and says how many questions went (3 + the part)', ( $r['deleted_questions'] ?? 0 ) === 4, json_encode( $r ) );
ok( 'its 3 questions are gone', $exists( $qt, "id IN ($a1,$a2,$a3)" ) === 0 );
ok( 'the part under a question is gone too', $exists( $qt, "id=$child" ) === 0 );
ok( 'their options are gone', $exists( $ot, "question_id IN ($a1,$a2,$a3,$child)" ) === 0 );
ok( 'the passage no longer appears in lists', $exists( $pt, "id=$pA AND status='active'" ) === 0 );
ok( 'another passage is untouched', $exists( $pt, "id=$pB AND status='active'" ) === 1 && $exists( $qt, "id=$b1" ) === 1 && $exists( $ot, "question_id=$b1" ) === 2 );
ok( 'a loose question in the same set is untouched', $exists( $qt, "id=$loose" ) === 1 );
ok( 'a question of another passage in another set is untouched', $exists( $qt, "id=$o1" ) === 1 );
$r = $svc->delete_passage_with_questions( $S, $pA ); ok( 'deleting it again is refused cleanly', empty( $r['success'] ) );
ok( 'a passage with no questions can be deleted', ( function () use ( $svc, $S, $mkpass ) { return ! empty( $svc->delete_passage_with_questions( $S, $mkpass( 'empty' ) )['success'] ); } )() );

// ── B: refusals leave everything exactly as it was ────────────────────────────────
$snapshot = static fn ( int $p ) => [ $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['qt']} WHERE passage_id=$p" ), $GLOBALS['wpdb']->get_var( "SELECT status FROM {$GLOBALS['pt']} WHERE id=$p" ) ];
$qt_ = $qt; $pt_ = $pt; $GLOBALS['qt'] = $qt; $GLOBALS['pt'] = $pt;
foreach ( [ 'submitted', 'approved' ] as $status ) {
    $sub = $mkset( $status ); $pp = $mkpass( "locked-$status" ); $mkq( $sub, $pp, "locked-$status q1" );
    $mixed = $mkset( 'draft' ); $mkq( $mixed, $pp, "locked-$status q2" );   // a draft question on the same passage must not be deletable either
    $before = $snapshot( $pp ); $pv = $svc->passage_delete_preview( $S, $pp );
    ok( "a passage with a $status question is not deletable", $pv['allowed'] === false && $pv['reason'] !== '' );
    $r = $svc->delete_passage_with_questions( $S, $pp );
    ok( "...delete is refused ($status)", empty( $r['success'] ) );
    ok( "...and NOTHING was removed ($status), not even the draft question", $snapshot( $pp ) === $before && (int) $before[0] === 2 && $before[1] === 'active', json_encode( $before ) );
}
// used in an exam paper
$usedset = $mkset( 'draft' ); $pu = $mkpass( 'in-paper' ); $uq = $mkq( $usedset, $pu, 'in paper' );
$wpdb->insert( $P . 'exam_papers', [ 'school_id' => $S, 'venue' => 'ZPD paper', 'subject_id' => $eng, 'class_id' => (int) $wpdb->get_var( "SELECT id FROM {$P}classes WHERE school_id=$S LIMIT 1" ), 'series_id' => (int) $wpdb->get_var( "SELECT id FROM {$P}exam_series WHERE school_id=$S LIMIT 1" ) ] );
$paper = (int) $wpdb->insert_id;
$wpdb->insert( $P . 'paper_questions', [ 'school_id' => $S, 'paper_id' => $paper, 'question_id' => $uq, 'sort_order' => 1, 'marks' => 1 ] );
$r = $svc->delete_passage_with_questions( $S, $pu );
ok( 'a passage whose question is in an exam paper is refused', empty( $r['success'] ) && stripos( (string) $r['error'], 'exam paper' ) !== false, json_encode( $r ) );
ok( '...and the question is still there', $exists( $qt, "id=$uq" ) === 1 );
// unknown / wrong school
ok( 'an unknown passage is refused', empty( $svc->delete_passage_with_questions( $S, 999999999 )['success'] ) );
$pz = $mkpass( 'other-school' ); ok( 'another school cannot delete it', empty( $svc->delete_passage_with_questions( $S + 1, $pz )['success'] ) && $exists( $pt, "id=$pz AND status='active'" ) === 1 );

// ── C: an unassigned teacher cannot delete or edit ────────────────────────────────
$tset = $mkset( 'draft' ); $pt2 = $mkpass( 'teacher-test' ); $tq = $mkq( $tset, $pt2, 'teacher q' );
wp_set_current_user( $teacher );
$assigned = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::table( 'staff_assignments' ) . " a JOIN {$P}staff s ON s.id=a.staff_id WHERE s.wp_user_id=$teacher AND a.subject_id=$eng AND a.status='active'" );
$scopeWide = ( new \EduCBTPro\Core\Scope() )->is_school_wide();
$r = $svc->delete_passage_with_questions( $S, $pt2 );
if ( ! $scopeWide && ! $assigned ) { ok( 'a teacher not assigned to English cannot delete the passage', empty( $r['success'] ) && $exists( $qt, "id=$tq" ) === 1, json_encode( $r ) ); ok( '...nor edit it', empty( $svc->edit_passage( $S, $pt2, [ 'title' => 'Hacked', 'body' => 'x' ] )['success'] ) && $wpdb->get_var( "SELECT title FROM $pt WHERE id=$pt2" ) === 'ZPD teacher-test' ); }
else { echo "NOTE  teacher is school-wide or assigned to English; assignment refusal not exercised\n"; }
wp_set_current_user( $principal );

// ── D: editing ────────────────────────────────────────────────────────────────────
$e1 = $mkpass( 'edit-me' ); $eq = $mkq( $draft, $e1, 'edit q' );
$r = $svc->edit_passage( $S, $e1, [ 'title' => 'ZPD edited title', 'instructions' => 'Read carefully', 'body' => 'New <b>text</b>' ] );
$row = $wpdb->get_row( "SELECT title, instructions, body FROM $pt WHERE id=$e1", ARRAY_A );
ok( 'a manager can edit title, instructions and text', ! empty( $r['success'] ) && $row['title'] === 'ZPD edited title' && $row['instructions'] === 'Read carefully' && strpos( $row['body'], 'New' ) === 0, json_encode( $row ) );
ok( 'editing does not touch its questions', $exists( $qt, "id=$eq AND passage_id=$e1" ) === 1 );
ok( 'saving the same text again is not an error', ! empty( $svc->edit_passage( $S, $e1, [ 'title' => 'ZPD edited title', 'instructions' => 'Read carefully', 'body' => 'New <b>text</b>' ] )['success'] ) );
ok( 'a blank title is refused', empty( $svc->edit_passage( $S, $e1, [ 'title' => '  ', 'body' => 'x' ] )['success'] ) );
ok( 'blank text is refused', empty( $svc->edit_passage( $S, $e1, [ 'title' => 'T', 'body' => '<p> </p>' ] )['success'] ) );
ok( 'a refused edit changed nothing', $wpdb->get_var( "SELECT title FROM $pt WHERE id=$e1" ) === 'ZPD edited title' );
ok( 'script in the text is stripped', ( function () use ( $svc, $S, $e1, $wpdb, $pt ) { $svc->edit_passage( $S, $e1, [ 'title' => 'ZPD edited title', 'body' => 'ok<script>alert(1)</script>' ] ); return stripos( (string) $wpdb->get_var( "SELECT body FROM $pt WHERE id=$e1" ), '<script' ) === false; } )() );
$lockset = $mkset( 'approved' ); $pl = $mkpass( 'locked-edit' ); $mkq( $lockset, $pl, 'locked edit q' );
ok( 'a passage on an approved question cannot be edited', empty( $svc->edit_passage( $S, $pl, [ 'title' => 'ZPD changed', 'body' => 'changed' ] )['success'] ) && $wpdb->get_var( "SELECT title FROM $pt WHERE id=$pl" ) === 'ZPD locked-edit' );
ok( 'editing an unknown passage is refused', empty( $svc->edit_passage( $S, 999999999, [ 'title' => 'T', 'body' => 'x' ] )['success'] ) );

// ── E: class teacher's population chart is limited to their classes ───────────────
$pop = new Pop(); $all = $pop->by_class( $S );
ok( 'the school-wide chart has classes to test with', count( $all ) >= 2, (string) count( $all ) );
if ( count( $all ) >= 2 ) {
    $one = (int) $all[0]['class_id']; $two = (int) $all[1]['class_id'];
    $mine = $pop->by_class( $S, [ $one ] );
    ok( 'one class gives exactly that class', count( $mine ) === 1 && (int) $mine[0]['class_id'] === $one );
    ok( '...with the same numbers as the school-wide chart', $mine[0]['total'] === $all[0]['total'] && $mine[0]['male'] === $all[0]['male'] && $mine[0]['female'] === $all[0]['female'] );
    ok( 'two classes give exactly those two', array_column( $pop->by_class( $S, [ $one, $two ] ), 'class_id' ) == [ $one, $two ] || array_map( 'intval', array_column( $pop->by_class( $S, [ $one, $two ] ), 'class_id' ) ) === array_map( 'intval', array_column( array_slice( $all, 0, 2 ), 'class_id' ) ) );
    ok( 'no other class leaks in', ! in_array( (int) ( $all[2]['class_id'] ?? -1 ), array_map( 'intval', array_column( $pop->by_class( $S, [ $one, $two ] ), 'class_id' ) ), true ) );
}
ok( 'an empty list gives nothing (a subject teacher sees no chart)', $pop->by_class( $S, [] ) === [] );
ok( 'junk ids give nothing', $pop->by_class( $S, [ 0, -4 ] ) === [] );
ok( 'an id that is not a class gives nothing', $pop->by_class( $S, [ 987654321 ] ) === [] );
ok( 'null still means every class (the principal view is unchanged)', $pop->by_class( $S, null ) == $all );
ok( 'sql in an id is neutralised', $pop->by_class( $S, [ '1 OR 1=1' ] ) === $pop->by_class( $S, [ 1 ] ) );

$cleanup();
ok( 'all test rows removed', $exists( $qt, "question_text LIKE 'ZPD %'" ) === 0 && $exists( $pt, "title LIKE 'ZPD %'" ) === 0 && $exists( $st, "reviewer_comment='ZPD'" ) === 0 );
echo "\n", ( $fail ? 'FAILED: ' : 'OK: ' ), "$pass passed, $fail failed\n";
