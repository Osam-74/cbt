<?php
/**
 * English passages: the order a student receives, and that a question never arrives without its passage.
 * Run on a local site with the plugin active:   wp eval-file tools/test-passages.php
 * Makes its own passages, questions and a paper, and removes them at the end.
 */
global $pass, $fail, $wpdb; $pass = 0; $fail = 0;
function ok( $name, $cond ) { global $pass, $fail; if ( $cond ) { $pass++; } else { $fail++; echo "FAIL  $name\n"; } }
use EduCBTPro\Services\PassageService as PS;

$ps = new PS();
// ── pure ordering: blocks stay together, in reading order, however often it is shuffled
$qs = [];
$id = 1;
foreach ( [ 10 => 4, 20 => 3 ] as $pid => $n ) { for ( $i = $n; $i >= 1; $i-- ) { $qs[] = [ 'id' => $id++, 'passage_id' => $pid, 'passage_position' => $i ]; } }   // positions given out of order
for ( $i = 0; $i < 6; $i++ ) { $qs[] = [ 'id' => $id++, 'passage_id' => 0, 'passage_position' => 0 ]; }
$by = array_column( $qs, null, 'id' );
$bad_adjacent = 0; $bad_order = 0; $moved = 0; $first = null;
for ( $run = 0; $run < 400; $run++ ) {
    $o = $ps->order_for_delivery( $qs, true );
    if ( count( $o ) !== count( $qs ) || count( array_unique( $o ) ) !== count( $qs ) ) { $bad_adjacent++; continue; }
    if ( $first === null ) { $first = $o; } elseif ( $o !== $first ) { $moved++; }
    foreach ( [ 10, 20 ] as $pid ) {
        $pos = array_keys( array_filter( $o, fn( $q ) => $by[ $q ]['passage_id'] === $pid ) );
        if ( max( $pos ) - min( $pos ) + 1 !== count( $pos ) ) { $bad_adjacent++; }                       // not one contiguous run
        $pp = array_map( fn( $k ) => $by[ $o[ $k ] ]['passage_position'], $pos );
        if ( $pp !== range( 1, count( $pp ) ) ) { $bad_order++; }                                          // not in reading order
    }
}
ok( '400 shuffles: every passage block stays contiguous', $bad_adjacent === 0 );
ok( '400 shuffles: questions inside a block stay in reading order', $bad_order === 0 );
ok( 'the shuffle really does move things (it is not a no-op)', $moved > 50 );
$o = $ps->order_for_delivery( $qs, false );
ok( 'with shuffle off, nothing is lost or repeated', count( $o ) === count( $qs ) && count( array_unique( $o ) ) === count( $qs ) );


// ── linking questions to a passage, against the real database
use EduCBTPro\Services\QuestionSetService as QSS;
use EduCBTPro\Core\Schema;
use EduCBTPro\Core\Capabilities as Cap;
$P = $wpdb->prefix . 'educbt_'; $S = 819; $SES = 1233; $TERM = 3212; $ENG = 5889; $MATHS = 5890; $LVL = 1530;
$q = new QSS();

$made = [];
$acct = function ( $login, $role ) use ( &$made, $S ) { $u = get_user_by( 'login', $login ); if ( ! $u ) { $id = wp_create_user( $login, wp_generate_password(), "$login@example.test" ); $u = get_user_by( 'id', $id ); $made[] = $id; } $u->set_role( $role ); update_user_meta( $u->ID, '_educbt_school_id', $S ); return $u->ID; };
$U_eng = $acct( 'ps_eng', Cap::ROLE_TEACHER ); $U_math = $acct( 'ps_math', Cap::ROLE_TEACHER ); $U_prin = $acct( 'ps_prin', Cap::ROLE_PRINCIPAL );
$staff = []; $assign = [];
foreach ( [ [ $U_eng, 'PS-ENG' ], [ $U_math, 'PS-MATH' ] ] as [ $uid, $num ] ) { $wpdb->insert( "{$P}staff", [ 'school_id' => $S, 'staff_number' => $num, 'wp_user_id' => $uid, 'first_name' => $num, 'last_name' => 'T', 'role_slug' => 'educbt_teacher', 'status' => 'active' ] ); $staff[ $uid ] = (int) $wpdb->insert_id; }
$cls = (int) $wpdb->get_var( "SELECT id FROM {$P}classes WHERE school_id=$S AND level_id=$LVL ORDER BY id LIMIT 1" );
foreach ( [ [ $U_eng, $ENG ], [ $U_math, $MATHS ] ] as [ $uid, $sub ] ) { $wpdb->insert( "{$P}staff_assignments", [ 'school_id' => $S, 'staff_id' => $staff[ $uid ], 'assignment_type' => 'subject_teacher', 'class_id' => $cls, 'subject_id' => $sub, 'session_id' => $SES, 'status' => 'active' ] ); $assign[] = (int) $wpdb->insert_id; }

wp_set_current_user( $U_prin );
$set = $q->create_set( $S, $SES, $TERM, $ENG, $LVL, 0, 'objective', $staff[ $U_eng ] ); $SET = (int) $set['id'];
ok( 'fixture: an English set exists', $SET > 0 );
$qid = [];
for ( $i = 1; $i <= 7; $i++ ) { $r = $q->add_question( $S, $SET, [ 'stem' => "Question $i", 'marks' => 1, 'options' => [ [ 'text' => 'A', 'is_correct' => true ], [ 'text' => 'B' ] ] ], $staff[ $U_eng ], true ); $qid[ $i ] = (int) ( $r['id'] ?? 0 ); }
ok( 'fixture: seven questions added', ! in_array( 0, $qid, true ) );
$pa = $wpdb->insert( "{$P}passages", [ 'school_id' => $S, 'subject_id' => $ENG, 'title' => 'The Village Well', 'passage_type' => 'comprehension', 'body' => 'Long text...', 'status' => 'active' ] ); $PA = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}passages", [ 'school_id' => $S, 'subject_id' => $ENG, 'title' => 'The River', 'passage_type' => 'comprehension', 'body' => 'Other text...', 'status' => 'active' ] ); $PB = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}schools", [ 'school_name' => 'ZZ Other', 'school_code' => 'ZZ-PS-TEST' ] ); $S2 = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}passages", [ 'school_id' => $S2, 'title' => 'Foreign passage', 'passage_type' => 'comprehension', 'body' => 'Secret', 'status' => 'active' ] ); $PF = (int) $wpdb->insert_id;
$row = fn( $n ) => $wpdb->get_row( "SELECT passage_id, passage_position FROM {$P}questions WHERE id={$qid[$n]}", ARRAY_A );

// one passage for four of the questions, chosen out of order: reading order is the order given
$r = $q->link_questions_to_passage( $S, $SET, $PA, [ $qid[4], $qid[2], $qid[3], $qid[6] ] );
ok( 'four questions are linked to one passage', $r['success'] && $r['linked'] === 4 );
ok( 'they carry that passage', (int) $row( 4 )['passage_id'] === $PA && (int) $row( 2 )['passage_id'] === $PA && (int) $row( 3 )['passage_id'] === $PA && (int) $row( 6 )['passage_id'] === $PA );
ok( 'reading order follows the order given (4,2,3,6 -> 0,1,2,3)', [ (int) $row( 4 )['passage_position'], (int) $row( 2 )['passage_position'], (int) $row( 3 )['passage_position'], (int) $row( 6 )['passage_position'] ] === [ 0, 1, 2, 3 ] );
ok( 'the other questions are left alone', empty( $row( 1 )['passage_id'] ) && empty( $row( 5 )['passage_id'] ) && empty( $row( 7 )['passage_id'] ) );

// ticking fewer releases the rest
$r = $q->link_questions_to_passage( $S, $SET, $PA, [ $qid[2], $qid[3] ] );
ok( 'ticking fewer questions releases the others', $r['success'] && empty( $row( 4 )['passage_id'] ) && empty( $row( 6 )['passage_id'] ) && (int) $row( 2 )['passage_id'] === $PA );
// a second passage on other questions does not disturb the first
$q->link_questions_to_passage( $S, $SET, $PB, [ $qid[5], $qid[7] ] );
ok( 'a second passage keeps its own questions and leaves the first intact', (int) $row( 5 )['passage_id'] === $PB && (int) $row( 2 )['passage_id'] === $PA && (int) $row( 7 )['passage_id'] === $PB );
// moving a question from one passage to another
$q->link_questions_to_passage( $S, $SET, $PB, [ $qid[5], $qid[7], $qid[3] ] );
ok( 'a question can be moved to another passage', (int) $row( 3 )['passage_id'] === $PB );
// detach
$r = $q->link_questions_to_passage( $S, $SET, 0, [ $qid[3] ] );
ok( 'passage 0 detaches', $r['success'] && empty( $row( 3 )['passage_id'] ) && (int) $row( 3 )['passage_position'] === 0 );

// refusals
$r = $q->link_questions_to_passage( $S, $SET, $PF, [ $qid[1] ] );
ok( 'ANOTHER school\'s passage is refused', ! $r['success'] && $r['error'] === 'passage_not_found' && empty( $row( 1 )['passage_id'] ) );
$r = $q->link_questions_to_passage( $S, $SET, 99999999, [ $qid[1] ] );
ok( 'a passage that does not exist is refused', ! $r['success'] );
$wpdb->insert( "{$P}question_sets", [ 'school_id' => $S, 'session_id' => $SES, 'term_id' => $TERM, 'subject_id' => $MATHS, 'level_id' => $LVL, 'teacher_id' => $staff[ $U_math ], 'exam_type' => 'objective', 'status' => 'draft' ] ); $SET2 = (int) $wpdb->insert_id;
$r = $q->link_questions_to_passage( $S, $SET2, $PA, [ $qid[1] ] );
ok( 'a question that belongs to a DIFFERENT set is refused', ! $r['success'] && $r['error'] === 'question_not_in_set' && empty( $row( 1 )['passage_id'] ) );
$r = $q->link_questions_to_passage( $S, 99999999, $PA, [ $qid[1] ] );
ok( 'a set that does not exist is refused', ! $r['success'] && $r['error'] === 'set_not_found' );
$r = $q->link_questions_to_passage( $S2, $SET, $PA, [ $qid[1] ] );
ok( 'another school cannot link into our set', ! $r['success'] && empty( $row( 1 )['passage_id'] ) );

// who may do it: the English teacher yes, the Maths teacher no
wp_set_current_user( $U_eng );  $r = $q->link_questions_to_passage( $S, $SET, $PA, [ $qid[1] ] );
ok( 'the English teacher may link English questions', $r['success'] && (int) $row( 1 )['passage_id'] === $PA );
wp_set_current_user( $U_math ); $r = $q->link_questions_to_passage( $S, $SET, $PB, [ $qid[1] ] );
ok( 'a Maths teacher may NOT link English questions', ! $r['success'] && $r['error'] === 'not_assigned' && (int) $row( 1 )['passage_id'] === $PA );
// a locked set cannot change
wp_set_current_user( $U_prin ); $wpdb->update( "{$P}question_sets", [ 'status' => 'approved' ], [ 'id' => $SET ] );
$r = $q->link_questions_to_passage( $S, $SET, $PB, [ $qid[1] ] );
ok( 'a locked (approved) set cannot be re-linked', ! $r['success'] && $r['error'] === 'set_locked' && (int) $row( 1 )['passage_id'] === $PA );
$wpdb->update( "{$P}question_sets", [ 'status' => 'draft' ], [ 'id' => $SET ] );

// the single-question paths refuse a foreign passage too (create and edit)
$r = $q->add_question( $S, $SET, [ 'stem' => 'Q forged', 'marks' => 1, 'passage_id' => $PF, 'options' => [ [ 'text' => 'A', 'is_correct' => true ], [ 'text' => 'B' ] ] ], $staff[ $U_eng ], true );
ok( 'creating a question with another school\'s passage is refused', empty( $r['success'] ) && ( $r['error'] ?? '' ) === 'passage_not_found' );
$r = $q->update_question( $S, $SET, $qid[7], [ 'stem' => 'Question 7', 'passage_id' => $PF ] );
ok( 'editing a question to another school\'s passage is refused', empty( $r['success'] ) && ( $r['error'] ?? '' ) === 'passage_not_found' && (int) $row( 7 )['passage_id'] === $PB );
$r = $q->update_question( $S, $SET, $qid[7], [ 'stem' => 'Question 7', 'passage_id' => 0 ] );
ok( 'editing a question to "no passage" detaches it', ! empty( $r['success'] ) && empty( $row( 7 )['passage_id'] ) );

// ── cleanup: remove everything this suite made
$ids = implode( ',', array_filter( array_map( 'intval', array_merge( [ 0 ], $qid ) ) ) );
// options and sub-items of EVERY question in the two sets (also any the suite made without recording the id)
$wpdb->query( "DELETE o FROM {$P}question_options o JOIN {$P}questions q ON q.id = o.question_id WHERE q.question_set_id IN ($SET,$SET2)" );
$wpdb->query( "DELETE FROM {$P}question_options WHERE question_id IN ($ids)" );
$wpdb->query( "DELETE FROM {$P}question_sub_items WHERE question_id IN ($ids)" );
$wpdb->query( "DELETE FROM {$P}questions WHERE question_set_id IN ($SET,$SET2)" );
$wpdb->query( "DELETE FROM {$P}question_sets WHERE id IN ($SET,$SET2)" );
$wpdb->query( "DELETE FROM {$P}passages WHERE id IN ($PA,$PB,$PF)" );
foreach ( $assign as $a ) { $wpdb->delete( "{$P}staff_assignments", [ 'id' => $a ] ); }
foreach ( $staff as $a ) { $wpdb->delete( "{$P}staff", [ 'id' => $a ] ); }
$wpdb->delete( "{$P}schools", [ 'id' => $S2 ] );
require_once ABSPATH . 'wp-admin/includes/user.php'; foreach ( $made as $id ) { wp_delete_user( $id ); }
wp_set_current_user( 0 );
echo "\n$pass passed, $fail failed\n";
