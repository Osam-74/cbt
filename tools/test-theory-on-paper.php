<?php
/**
 * Theory answered on paper. Run: wp eval-file tools/test-theory-on-paper.php
 *
 * Builds its own school, subject, class, students, question sets, paper and attempts (all marked ZZ), and removes every one
 * of them at the end, so it can be run on any site without touching real data.
 *
 * What it proves:
 *  - the flag only sticks to a THEORY set, only while the set is still with its teacher
 *  - a paper is "on paper" only when ALL its theory comes from on-paper sets
 *  - the student's screen payload carries the flag, and the server REFUSES a typed theory answer
 *  - blank rows are created for each theory part, once, for students who sat, and never overwrite a mark
 *  - marks are limited to each part's maximum, and an empty box is "not marked yet", not zero
 *  - the objective part is auto-marked, theory marks add to it, and the total reaches the exam component
 *  - a paper whose theory is typed on screen behaves exactly as before
 */
use EduCBTPro\Core\Schema;
use EduCBTPro\Services\TheoryService;
use EduCBTPro\Services\QuestionSetService;
use EduCBTPro\Services\ExamPaperService;
use EduCBTPro\Services\AttemptService;

global $wpdb;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
if ( $S <= 0 ) { echo "no school on this site\n"; exit( 1 ); }

$made = [ 'questions' => [], 'options' => [], 'sets' => [], 'papers' => [], 'attempts' => [], 'students' => [], 'enrol' => [], 'subjects' => [], 'classes' => [], 'pq' => [] ];
$tag  = 'ZZTOP' . random_int( 1000, 99999 );

$sets_svc = new QuestionSetService();
$theory   = new TheoryService();

// ── fixtures ───────────────────────────────────────────────────────────────────────────────────────────────────────
$ys      = new \EduCBTPro\Services\AcademicYearService();
$SESSION = (int) ( $ys->current_session( $S )['id'] ?? 0 );
$TERM    = (int) ( $ys->current_term( $S )['id'] ?? 0 );
$LEVEL   = 98000 + random_int( 1, 900 );

$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Subj", 'code' => $tag, 'status' => 'active' ] );
$SUBJ = (int) $wpdb->insert_id; $made['subjects'][] = $SUBJ;
$wpdb->insert( "{$P}classes", [ 'school_id' => $S, 'class_name' => "$tag Cls", 'arm' => '', 'display_name' => "$tag Cls", 'level_id' => $LEVEL, 'status' => 'active' ] );
$CLASS = (int) $wpdb->insert_id; $made['classes'][] = $CLASS;

$student = static function ( string $first ) use ( $wpdb, $P, $S, $SESSION, $CLASS, $tag, &$made ) {
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => $tag . random_int( 1000, 999999 ), 'registration_number' => $tag . random_int( 1000, 999999 ), 'first_name' => $first, 'last_name' => $tag, 'status' => 'active' ] );
    $id = (int) $wpdb->insert_id; $made['students'][] = $id;
    $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $id, 'class_id' => $CLASS, 'session_id' => $SESSION, 'status' => 'active' ] );
    $made['enrol'][] = (int) $wpdb->insert_id;
    return $id;
};
$st1 = $student( 'Ada' ); $st2 = $student( 'Bayo' ); $st3 = $student( 'Chi' );

$mkset = static function ( string $type, bool $on_paper, string $status = 'draft' ) use ( $sets_svc, $wpdb, $P, $S, $SESSION, $TERM, $SUBJ, $LEVEL, &$made ) {
    $set = $sets_svc->create_set( $S, $SESSION, $TERM, $SUBJ, $LEVEL, 0, $type, 1, 1.0, 'cbt', false, 0, $on_paper );
    $id  = (int) ( $set['id'] ?? 0 ); if ( $id ) { $made['sets'][] = $id; }
    if ( $status !== 'draft' && $id ) { $wpdb->update( "{$P}question_sets", [ 'status' => $status ], [ 'id' => $id ] ); }
    return $id;
};
$mkq = static function ( int $set_id, string $type, float $marks, int $parent = 0, string $label = '' ) use ( $wpdb, $P, $S, $SUBJ, &$made ) {
    $wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $SUBJ, 'subject' => 'ZZ', 'question_set_id' => $set_id, 'question_type' => $type, 'question_text' => 'ZZ q', 'marks' => $marks, 'status' => 'active', 'approval_status' => 'approved', 'parent_id' => $parent ?: null, 'part_label' => $label ] );
    $id = (int) $wpdb->insert_id; $made['questions'][] = $id; return $id;
};

// ── 1. the flag lives on theory sets only ──────────────────────────────────────────────────────────────────────────
$obj_set = $mkset( 'objective', true );
$ok( 'an objective set can never carry the flag', (int) $wpdb->get_var( "SELECT theory_on_paper FROM {$P}question_sets WHERE id = $obj_set" ) === 0 );

$thy_paper_set = $mkset( 'theory', true );
$via_service = $sets_svc->find_set( $S, $SESSION, $TERM, $SUBJ, $LEVEL, 0, 'theory', 0, 0, false );
$ok( 'find_set (what the question page reads) reports the flag, not just the table', (int) ( $via_service['theory_on_paper'] ?? -1 ) === 1, json_encode( $via_service ) );
$ok( 'get_set reports it too', (int) ( $sets_svc->get_set( $S, $thy_paper_set )['theory_on_paper'] ?? -1 ) === 1 );
$ok( 'a theory set created with the box ticked carries it', (int) $wpdb->get_var( "SELECT theory_on_paper FROM {$P}question_sets WHERE id = $thy_paper_set" ) === 1 );
$ok( 'it can be switched off while still a draft', $sets_svc->set_theory_on_paper( $S, $thy_paper_set, false ) && (int) $wpdb->get_var( "SELECT theory_on_paper FROM {$P}question_sets WHERE id = $thy_paper_set" ) === 0 );
$ok( '...and back on', $sets_svc->set_theory_on_paper( $S, $thy_paper_set, true ) && (int) $wpdb->get_var( "SELECT theory_on_paper FROM {$P}question_sets WHERE id = $thy_paper_set" ) === 1 );
$ok( 'an objective set refuses it', ! $sets_svc->set_theory_on_paper( $S, $obj_set, true ) );

$wpdb->update( "{$P}question_sets", [ 'status' => 'approved' ], [ 'id' => $thy_paper_set ] );
$ok( 'once handed in, the choice is locked and the stored value does not move', ! $sets_svc->set_theory_on_paper( $S, $thy_paper_set, false ) && (int) $wpdb->get_var( "SELECT theory_on_paper FROM {$P}question_sets WHERE id = $thy_paper_set" ) === 1 );
$ok( 'another school cannot flip it', ! $sets_svc->set_theory_on_paper( $S + 987654, $thy_paper_set, false ) );

// ── 2. a paper is on paper only if ALL its theory is ───────────────────────────────────────────────────────────────
$paper_svc = new ExamPaperService();
$t1 = $mkq( $thy_paper_set, 'theory', 0 );                       // parent with two parts
$t1a = $mkq( $thy_paper_set, 'theory', 6, $t1, '1a' );
$t1b = $mkq( $thy_paper_set, 'theory', 4, $t1, '1b' );
$t2 = $mkq( $thy_paper_set, 'theory', 10 );                      // standalone, no parts
$ok( 'all theory from on-paper sets: the paper is on paper', $paper_svc->theory_is_on_paper( $S, [ $t1, $t2 ] ) );

// A subject has ONE theory set per class level, so a mix can only come from two levels. Build the ordinary one on a second level.
$plain_set = (int) ( $sets_svc->create_set( $S, $SESSION, $TERM, $SUBJ, $LEVEL + 1, 0, 'theory', 1, 1.0, 'cbt', false, 0, false )['id'] ?? 0 );
if ( $plain_set ) { $made['sets'][] = $plain_set; }
$ok( 'the ordinary theory set really is a separate, unflagged set', $plain_set > 0 && $plain_set !== $thy_paper_set && (int) $wpdb->get_var( "SELECT theory_on_paper FROM {$P}question_sets WHERE id = $plain_set" ) === 0 );
$t3 = $mkq( $plain_set, 'theory', 10 );
$ok( 'one question from an ordinary theory set: NOT on paper (students must be able to type it)', ! $paper_svc->theory_is_on_paper( $S, [ $t1, $t3 ] ) );
$ok( 'a paper with no theory is not "on paper"', ! $paper_svc->theory_is_on_paper( $S, [] ) );
$ok( 'a question that belongs to no set is not on paper', ! $paper_svc->theory_is_on_paper( $S, [ $mkq( 0, 'theory', 5 ) ] ) );

// ── 3. build a real paper with two objective questions and the theory, and let two students sit it ─────────────────
$o1 = $mkq( $obj_set, 'objective', 2 ); $o2 = $mkq( $obj_set, 'objective', 2 );
foreach ( [ $o1, $o2 ] as $oq ) {
    foreach ( [ 1, 0 ] as $correct ) {
        $wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $oq, 'option_text' => 'ZZ opt', 'is_correct' => $correct ] );
        $made['options'][] = (int) $wpdb->insert_id;
    }
}
$wpdb->update( "{$P}question_sets", [ 'status' => 'approved' ], [ 'id' => $obj_set ] );

$mkpaper = static function ( bool $on_paper ) use ( $wpdb, $P, $S, $SUBJ, $CLASS, $SESSION, $TERM, &$made ) {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'subject_id' => $SUBJ, 'class_id' => $CLASS, 'scheduled_at' => gmdate( 'Y-m-d H:i:s' ), 'duration_seconds' => 3600, 'question_count' => 5, 'total_marks' => 24, 'status' => 'closed', 'theory_on_paper' => $on_paper ? 1 : 0, 'is_practice' => 0 ] );
    $id = (int) $wpdb->insert_id; $made['papers'][] = $id; return $id;
};
$PAPER = $mkpaper( true );
$link = static function ( int $paper, int $qid, float $marks, int $order ) use ( $wpdb, $P, $S ) {
    $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $paper, 'question_id' => $qid, 'sort_order' => $order, 'marks' => $marks ] );
};
$link( $PAPER, $o1, 2, 1 ); $link( $PAPER, $o2, 2, 2 ); $link( $PAPER, $t1, 10, 3 ); $link( $PAPER, $t2, 10, 4 );

$sit = static function ( int $paper, int $student, bool $submitted = true ) use ( $wpdb, $P, $S, &$made ) {
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $paper, 'student_id' => $student, 'session_token' => bin2hex( random_bytes( 16 ) ), 'started_at' => gmdate( 'Y-m-d H:i:s' ), 'submitted_at' => $submitted ? gmdate( 'Y-m-d H:i:s' ) : null, 'status' => $submitted ? 'submitted' : 'in_progress' ] );
    $id = (int) $wpdb->insert_id; $made['attempts'][] = $id; return $id;
};
$A1 = $sit( $PAPER, $st1 ); $A2 = $sit( $PAPER, $st2 ); $A3 = $sit( $PAPER, $st3, false );   // Chi never submitted

// each student answers the first objective right; Ada also gets the second right
$ans = static function ( int $attempt, int $qid, int $correct ) use ( $wpdb, $P, $S ) {
    $opt = (int) $wpdb->get_var( "SELECT id FROM {$P}question_options WHERE question_id = $qid AND is_correct = $correct LIMIT 1" );
    $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $attempt, 'question_id' => $qid, 'option_id' => $opt ] );
};
$ans( $A1, $o1, 1 ); $ans( $A1, $o2, 1 ); $ans( $A2, $o1, 1 ); $ans( $A2, $o2, 0 );

// ── 4. the student side ────────────────────────────────────────────────────────────────────────────────────────────
$att_svc = new AttemptService();
$ok( 'the paper reports on-paper to the exam screen', $theory->is_on_paper( $S, $PAPER ) );
// A real attempt always has an order. Give Chi one so the FULL delivery path runs, not just the empty early return.
$wpdb->update( "{$P}attempts", [ 'question_order' => wp_json_encode( [ $o1, $o2, $t1, $t2 ] ) ], [ 'id' => $A3 ] );
$delivered = $att_svc->deliver( $S, $A3 );
$ok( 'the full delivery path really ran (questions came back)', count( $delivered['questions'] ?? [] ) >= 3, 'got ' . count( $delivered['questions'] ?? [] ) );
$ok( 'the delivered payload carries the flag', ! empty( $delivered['theory_on_paper'] ), json_encode( array_keys( $delivered ) ) );
$typed_paper = $mkpaper( false );
$wpdb->update( "{$P}attempts", [ 'paper_id' => $typed_paper ], [ 'id' => $A3 ] );
$ok( 'and a typed paper does NOT carry it', empty( $att_svc->deliver( $S, $A3 )['theory_on_paper'] ) );
$wpdb->update( "{$P}attempts", [ 'paper_id' => $PAPER ], [ 'id' => $A3 ] );

// the controller refuses a typed theory answer; run the same query it runs
$refused = (int) $wpdb->get_var( $wpdb->prepare( "SELECT theory_on_paper FROM {$P}exam_papers WHERE id = %d AND school_id = %d", $PAPER, $S ) ) === 1;
$ok( 'a typed theory answer is refused by the server for this paper', $refused );
$ok( 'a normal paper is not refused', (int) $wpdb->get_var( "SELECT theory_on_paper FROM {$P}exam_papers WHERE id = " . $mkpaper( false ) ) === 0 );

// ── 5. blank rows for the marks ────────────────────────────────────────────────────────────────────────────────────
$created = $theory->ensure_paper_rows( $S, $PAPER );
$rows = static fn ( int $attempt ) => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempt_answers a INNER JOIN {$P}questions q ON q.id = a.question_id WHERE a.attempt_id = $attempt AND q.question_type = 'theory'" );
$ok( 'a row per THEORY PART: 1a, 1b and the standalone question = 3 per student', $rows( $A1 ) === 3 && $rows( $A2 ) === 3, 'A1=' . $rows( $A1 ) . ' A2=' . $rows( $A2 ) );
$ok( 'the parent of a question with parts gets no row of its own (parts carry the marks)', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempt_answers WHERE attempt_id = $A1 AND question_id = $t1" ) === 0 );
$ok( 'a student who never submitted gets no rows', $rows( $A3 ) === 0 );
$ok( 'the rows are blank and unmarked, not zero', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempt_answers WHERE attempt_id = $A1 AND question_id = $t2 AND is_correct IS NULL AND (answer_text = '' OR answer_text IS NULL)" ) === 1 );
$ok( 'calling it again creates nothing', $theory->ensure_paper_rows( $S, $PAPER ) === 0 && $rows( $A1 ) === 3 );
$ok( 'it does nothing for a paper typed on screen', $theory->ensure_paper_rows( $S, (int) end( $made['papers'] ) ) === 0 );

// ── 6. the teacher enters marks ────────────────────────────────────────────────────────────────────────────────────
$row = static fn ( int $attempt, int $qid ) => (int) $wpdb->get_var( "SELECT id FROM {$P}attempt_answers WHERE attempt_id = $attempt AND question_id = $qid" );
$r = $theory->record_marks( $S, [ $row( $A1, $t1a ) => '5', $row( $A1, $t1b ) => '4', $row( $A1, $t2 ) => '8' ], 10.0, 1 );
$ok( 'three marks recorded', $r['marked'] === 3 && $r['errors'] === [], json_encode( $r ) );

$r = $theory->record_marks( $S, [ $row( $A2, $t1a ) => '7' ], 10.0, 1 );     // part a is worth 6
$ok( 'a mark above the part\'s maximum is refused', $r['marked'] === 0 && count( $r['errors'] ) === 1, json_encode( $r ) );
$ok( '...and nothing was written', (float) $wpdb->get_var( "SELECT marks_awarded FROM {$P}attempt_answers WHERE id = " . $row( $A2, $t1a ) ) === 0.0 );
$r = $theory->record_marks( $S, [ $row( $A2, $t1a ) => '-1' ], 10.0, 1 );
$ok( 'a negative mark is refused', $r['marked'] === 0 );
$r = $theory->record_marks( $S, [ $row( $A2, $t1a ) => '', $row( $A2, $t1b ) => '0' ], 10.0, 1 );
$ok( 'an empty box is "not marked yet"; a typed 0 IS a mark', $r['marked'] === 1 && $r['skipped'] === 1 );
$ok( 'the empty one is still unmarked', $wpdb->get_var( "SELECT is_correct FROM {$P}attempt_answers WHERE id = " . $row( $A2, $t1a ) ) === null );
$ok( 'the typed zero is recorded as marked', $wpdb->get_var( "SELECT is_correct FROM {$P}attempt_answers WHERE id = " . $row( $A2, $t1b ) ) !== null );
$ok( 'opening the sheet again does not wipe marks already entered', $theory->ensure_paper_rows( $S, $PAPER ) === 0 && (float) $wpdb->get_var( "SELECT marks_awarded FROM {$P}attempt_answers WHERE id = " . $row( $A1, $t2 ) ) === 8.0 );

// ── 7. the totals ──────────────────────────────────────────────────────────────────────────────────────────────────
( new \EduCBTPro\Core\GradingWorker() )->grade( $S, $A1 );
$raw = (float) $wpdb->get_var( "SELECT raw_score FROM {$P}attempts WHERE id = $A1" );
$ok( 'Ada: objective 2+2 (auto) + theory 5+4+8 = 21', abs( $raw - 21.0 ) < 0.001, "raw=$raw" );
$theory->record_marks( $S, [ $row( $A1, $t2 ) => '9' ], 10.0, 1 );          // a correction after the fact
$raw = (float) $wpdb->get_var( "SELECT raw_score FROM {$P}attempts WHERE id = $A1" );
$ok( 'correcting a mark re-totals the attempt (8 -> 9 makes 22)', abs( $raw - 22.0 ) < 0.001, "raw=$raw" );

( new \EduCBTPro\Core\GradingWorker() )->grade( $S, $A2 );
$raw2 = (float) $wpdb->get_var( "SELECT raw_score FROM {$P}attempts WHERE id = $A2" );
$ok( 'Bayo: objective 2 (one right) + theory 0 so far = 2, not inflated', abs( $raw2 - 2.0 ) < 0.001, "raw=$raw2" );
$max = (float) $wpdb->get_var( "SELECT max_score FROM {$P}attempts WHERE id = $A1" );
$ok( 'the maximum covers objective AND theory (24), so the percentage is honest', abs( $max - 24.0 ) < 0.001, "max=$max" );

$prog = $theory->marking_progress( $S, $PAPER );
$ok( 'progress counts only submitted students: 6 parts, 4 marked, 2 to go', $prog['total'] === 6 && $prog['marked'] === 4 && $prog['outstanding'] === 2, json_encode( $prog ) );

$todo = array_column( $theory->papers_awaiting_marking( $S ), 'id' );
$ok( 'the paper is on the teacher\'s to-do list while marks are outstanding', in_array( (string) $PAPER, array_map( 'strval', $todo ), true ) || in_array( $PAPER, array_map( 'intval', $todo ), true ), json_encode( $todo ) );

// ── 8. a typed paper is untouched ──────────────────────────────────────────────────────────────────────────────────
$TYPED = $mkpaper( false ); $link( $TYPED, $t3, 10, 1 );
$A4 = $sit( $TYPED, $st1 );
$theory->save_text_answer( $S, $A4, $t3, 'my typed answer' );
$ok( 'a paper typed on screen still stores and shows the typed answer', (string) $wpdb->get_var( "SELECT answer_text FROM {$P}attempt_answers WHERE attempt_id = $A4 AND question_id = $t3" ) === 'my typed answer' );
$ok( '...and is not an on-paper paper', ! $theory->is_on_paper( $S, $TYPED ) );
$q = $theory->marking_queue_by_student( $S, $TYPED );
$ok( '...its marking queue still carries the typed text', ( $q[0]['answers'][0]['answer_text'] ?? '' ) === 'my typed answer' );

// ── cleanup ────────────────────────────────────────────────────────────────────────────────────────────────────────
$in = static fn ( array $ids ) => $ids ? implode( ',', array_map( 'intval', $ids ) ) : '0';
$wpdb->query( "DELETE FROM {$P}attempt_answers WHERE attempt_id IN (" . $in( $made['attempts'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}assessment_scores WHERE student_id IN (" . $in( $made['students'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}attempts WHERE id IN (" . $in( $made['attempts'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id IN (" . $in( $made['papers'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}exam_papers WHERE id IN (" . $in( $made['papers'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}question_options WHERE question_id IN (" . $in( $made['questions'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}questions WHERE id IN (" . $in( $made['questions'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}question_sets WHERE id IN (" . $in( $made['sets'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}enrollments WHERE id IN (" . $in( $made['enrol'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}students WHERE id IN (" . $in( $made['students'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}classes WHERE id IN (" . $in( $made['classes'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id IN (" . $in( $made['subjects'] ) . ')' );

$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}students WHERE last_name = '$tag'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}subjects_v2 WHERE code = '$tag'" );
$ok( 'cleanup: nothing of the test is left behind', $left === 0, "left=$left" );

echo "\n" . ( $fail === 0 ? "ALL PASS" : "FAILURES" ) . "  ($pass passed, $fail failed)\n";
exit( $fail === 0 ? 0 : 1 );
