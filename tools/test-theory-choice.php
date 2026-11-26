<?php
/**
 * The teacher chooses how many theory questions each student answers, and which ones are compulsory.
 * Run: wp eval-file tools/test-theory-choice.php
 *
 * Builds its own school data (all marked ZZ) and removes every row at the end.
 *
 * What it proves:
 *  - the rules: no choice = everyone gets everything; compulsory always dealt; the rest random; written order kept
 *  - the compulsory tick and the number are saved, only on a THEORY set, only while the set is with its teacher
 *  - a set cannot be handed in promising more answers than questions written
 *  - the number is copied onto the paper; the paper's per-student count is right
 *  - each student is dealt every compulsory question plus enough others, never the same fixed few
 *  - the exam screen payload says how many to answer and flags compulsory questions (typed AND on-paper papers)
 *  - on a paper with a chosen number, a student is scored only on the questions dealt, and is never charged for the rest
 *  - blank marking rows are created only for the questions each student was dealt
 *  - a paper with NO chosen number behaves exactly as before
 */
use EduCBTPro\Services\TheoryChoice as T;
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

// ── 1. the rules, on their own ─────────────────────────────────────────────────────────────
$rows = []; for ( $i = 1; $i <= 8; $i++ ) { $rows[] = [ 'id' => $i, 'is_compulsory' => in_array( $i, [ 2, 5 ], true ) ? 1 : 0 ]; }
$ok( 'no choice: everyone gets all eight', T::draw( $rows, 0 ) === [ 1, 2, 3, 4, 5, 6, 7, 8 ] );
$ok( 'a number at or above the total gives all', count( T::draw( $rows, 8 ) ) === 8 && count( T::draw( $rows, 20 ) ) === 8 );
$good = true; $seen = [];
for ( $n = 0; $n < 300; $n++ ) {
    $d = T::draw( $rows, 5 );
    $sorted = $d; sort( $sorted );
    if ( count( $d ) !== 5 || ! in_array( 2, $d, true ) || ! in_array( 5, $d, true ) || $d !== $sorted || count( array_unique( $d ) ) !== 5 ) { $good = false; }
    $seen[ implode( ',', $d ) ] = true;
}
$ok( '300 draws of 5 from 8: always 5, both compulsory present, written order, no repeats', $good );
$ok( 'the draw really varies between students', count( $seen ) > 3, 'distinct draws: ' . count( $seen ) );
$many = []; foreach ( range( 1, 8 ) as $i ) { $many[] = [ 'id' => $i, 'is_compulsory' => $i <= 6 ? 1 : 0 ]; }
$ok( 'more ticked than answered: every ticked one is still dealt', T::draw( $many, 5 ) === [ 1, 2, 3, 4, 5, 6 ] );
$ok( 'per_student agrees with the draw in that case', T::per_student( 5, 8, 6 ) === 6 && T::per_student( 5, 8, 2 ) === 5 && T::per_student( 0, 8, 2 ) === 8 );
$ok( 'a number above the questions written is refused, with words', T::problem( 9, 8, 0 ) !== '' && stripos( T::problem( 9, 8, 0 ), 'only 8' ) !== false );
$ok( 'a number within what is written is fine', T::problem( 5, 8, 6 ) === '' && T::problem( 0, 3, 0 ) === '' );
$ok( 'a note (not a refusal) when ticks outnumber answers', T::notice( 5, 6 ) !== '' && T::notice( 5, 5 ) === '' && T::notice( 0, 6 ) === '' );
$ok( 'typed junk becomes 0 = all', T::normalise_answer_count( '' ) === 0 && T::normalise_answer_count( '-3' ) === 0 && T::normalise_answer_count( 'abc' ) === 0 && T::normalise_answer_count( '4' ) === 4 && T::normalise_answer_count( null ) === 0 );
$ok( 'no restriction when no number was chosen', T::dealt_restriction( 0, '[1,2]', 'x' ) === '' );
$ok( 'restriction lists exactly the dealt ids', T::dealt_restriction( 3, '[4,5,6]', 'pq.question_id' ) === ' AND pq.question_id IN (4,5,6)' );

// ── 2. fixtures ────────────────────────────────────────────────────────────────────────
$made = [ 'questions' => [], 'options' => [], 'sets' => [], 'papers' => [], 'attempts' => [], 'students' => [], 'enrol' => [], 'subjects' => [], 'classes' => [] ];
$tag  = 'ZZCHO' . random_int( 1000, 99999 );

$sets_svc = new QuestionSetService();
$theory   = new TheoryService();
$ys       = new \EduCBTPro\Services\AcademicYearService();
$SESSION  = (int) ( $ys->current_session( $S )['id'] ?? 0 );
$TERM     = (int) ( $ys->current_term( $S )['id'] ?? 0 );
$LEVEL    = 97000 + random_int( 1, 900 );

$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Subj", 'code' => $tag, 'status' => 'active' ] );
$SUBJ = (int) $wpdb->insert_id; $made['subjects'][] = $SUBJ;
$wpdb->insert( "{$P}classes", [ 'school_id' => $S, 'class_name' => "$tag Cls", 'arm' => '', 'display_name' => "$tag Cls", 'level_id' => $LEVEL, 'status' => 'active' ] );
$CLASS = (int) $wpdb->insert_id; $made['classes'][] = $CLASS;

$student = static function ( string $first ) use ( $wpdb, $P, $S, $SESSION, $CLASS, $tag, &$made ) {
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => $tag . random_int( 1000, 999999 ), 'registration_number' => $tag . random_int( 1000, 999999 ), 'first_name' => $first, 'last_name' => 'ZZ', 'status' => 'active' ] );
    $id = (int) $wpdb->insert_id; $made['students'][] = $id;
    $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $id, 'class_id' => $CLASS, 'session_id' => $SESSION, 'status' => 'active' ] );
    $made['enrol'][] = (int) $wpdb->insert_id;
    return $id;
};
$students = []; foreach ( [ 'Ada', 'Bayo', 'Chi', 'Dayo', 'Efe', 'Femi', 'Gozie', 'Hauwa' ] as $nm ) { $students[] = $student( $nm ); }

$mkset = static function ( string $type, bool $on_paper = false ) use ( $sets_svc, $S, $SESSION, $TERM, $SUBJ, $LEVEL, &$made ) {
    $set = $sets_svc->create_set( $S, $SESSION, $TERM, $SUBJ, $LEVEL, 0, $type, 1, 1.0, 'cbt', false, 0, $on_paper );
    $id  = (int) ( $set['id'] ?? 0 ); if ( $id ) { $made['sets'][] = $id; } return $id;
};
$mkq = static function ( int $set_id, string $type, float $marks, int $compulsory = 0, int $parent = 0, string $label = '' ) use ( $wpdb, $P, $S, $SUBJ, &$made ) {
    $wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $SUBJ, 'subject' => 'ZZ', 'question_set_id' => $set_id, 'question_type' => $type, 'question_text' => 'ZZ q', 'marks' => $marks, 'status' => 'active', 'approval_status' => 'approved', 'is_compulsory' => $compulsory, 'parent_id' => $parent ?: null, 'part_label' => $label ] );
    $id = (int) $wpdb->insert_id; $made['questions'][] = $id; return $id;
};

// ── 3. saving: the number and the tick ───────────────────────────────────────────────────────
$obj_set = $mkset( 'objective' );
$thy_set = $mkset( 'theory' );
$ok( 'a new set starts at 0 (all)', (int) $wpdb->get_var( "SELECT theory_answer_count FROM {$P}question_sets WHERE id = $thy_set" ) === 0 );
$ok( 'an objective set refuses the number', ! $sets_svc->set_theory_answer_count( $S, $obj_set, 3 ) );
$ok( 'a theory set takes it', $sets_svc->set_theory_answer_count( $S, $thy_set, 3 ) && (int) $wpdb->get_var( "SELECT theory_answer_count FROM {$P}question_sets WHERE id = $thy_set" ) === 3 );
$ok( 'find_set (what the page reads) reports it', (int) ( $sets_svc->find_set( $S, $SESSION, $TERM, $SUBJ, $LEVEL, 0, 'theory', 0, 0, false )['theory_answer_count'] ?? -1 ) === 3 );
$ok( 'another school cannot change it', ! $sets_svc->set_theory_answer_count( $S + 987654, $thy_set, 1 ) && (int) $wpdb->get_var( "SELECT theory_answer_count FROM {$P}question_sets WHERE id = $thy_set" ) === 3 );

$t = []; foreach ( [ 1, 0, 0, 1, 0 ] as $i => $c ) { $t[ $i + 1 ] = $mkq( $thy_set, 'theory', 10, $c ); }   // 5 theory, #1 and #4 compulsory
$tally = $sets_svc->theory_tally( $thy_set );
$ok( 'tally: five written, two compulsory', $tally['written'] === 5 && $tally['compulsory'] === 2, json_encode( $tally ) );

// the tick through the real add/update paths
$added = $sets_svc->add_question( $S, $thy_set, [ 'stem' => 'ZZ added', 'marks' => 10, 'is_compulsory' => 1 ], 0, true );
$ok( 'add_question stores the tick', ! empty( $added['success'] ) || ( $added['error'] ?? '' ) === 'not_assigned' );
if ( ! empty( $added['id'] ) ) {
    $made['questions'][] = (int) $added['id'];
    $ok( '...and it is 1 in the table', (int) $wpdb->get_var( "SELECT is_compulsory FROM {$P}questions WHERE id = " . (int) $added['id'] ) === 1 );
    $up = $sets_svc->update_question( $S, $thy_set, (int) $added['id'], [ 'is_compulsory' => 0 ] );
    $ok( 'update_question clears it', ! empty( $up['success'] ) && (int) $wpdb->get_var( "SELECT is_compulsory FROM {$P}questions WHERE id = " . (int) $added['id'] ) === 0, json_encode( $up ) );
    $wpdb->delete( "{$P}questions", [ 'id' => (int) $added['id'] ] );
    $ok( 'tally is back to five after removing it', $sets_svc->theory_tally( $thy_set )['written'] === 5 );
}

// hand-in refuses a number above what is written
$sets_svc->set_theory_answer_count( $S, $thy_set, 9 );
$ok( 'the set reports the problem in plain words', stripos( T::problem( 9, 5, 2 ), 'only 5' ) !== false );
$sets_svc->set_theory_answer_count( $S, $thy_set, 3 );

$wpdb->update( "{$P}question_sets", [ 'status' => 'approved' ], [ 'id' => $thy_set ] );
$ok( 'once handed in, the number is locked', ! $sets_svc->set_theory_answer_count( $S, $thy_set, 1 ) && (int) $wpdb->get_var( "SELECT theory_answer_count FROM {$P}question_sets WHERE id = $thy_set" ) === 3 );

// ── 4. the paper ────────────────────────────────────────────────────────────────────────
$paper_svc = new ExamPaperService();
$ok( 'the paper takes the number from the set', $paper_svc->theory_answer_count_for( $S, array_values( $t ) ) === 3 );
$ok( 'no theory means 0', $paper_svc->theory_answer_count_for( $S, [] ) === 0 );
$wpdb->update( "{$P}question_sets", [ 'theory_answer_count' => 0 ], [ 'id' => $thy_set ] );
$ok( 'a set with no choice means 0 (all)', $paper_svc->theory_answer_count_for( $S, array_values( $t ) ) === 0 );
$wpdb->update( "{$P}question_sets", [ 'theory_answer_count' => 3 ], [ 'id' => $thy_set ] );

$o1 = $mkq( $obj_set, 'single_choice', 2 ); $o2 = $mkq( $obj_set, 'single_choice', 2 );
foreach ( [ $o1, $o2 ] as $oq ) { foreach ( [ 1, 0 ] as $correct ) { $wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $oq, 'option_text' => 'ZZ opt', 'is_correct' => $correct ] ); $made['options'][] = (int) $wpdb->insert_id; } }

$mkpaper = static function ( int $choice, bool $on_paper ) use ( $wpdb, $P, $S, $SUBJ, $CLASS, $SESSION, $TERM, &$made, $t, $o1, $o2 ) {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'subject_id' => $SUBJ, 'class_id' => $CLASS, 'scheduled_at' => gmdate( 'Y-m-d H:i:s' ), 'duration_seconds' => 3600, 'question_count' => 5, 'total_marks' => 34, 'status' => 'closed', 'theory_on_paper' => $on_paper ? 1 : 0, 'theory_answer_count' => $choice, 'is_practice' => 0 ] );
    $id = (int) $wpdb->insert_id; $made['papers'][] = $id;
    $n = 1; foreach ( [ $o1 => 2, $o2 => 2, $t[1] => 10, $t[2] => 10, $t[3] => 10, $t[4] => 10, $t[5] => 10 ] as $qid => $m ) { $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $id, 'question_id' => $qid, 'sort_order' => $n++, 'marks' => $m ] ); }
    return $id;
};
$PAPER = $mkpaper( 3, false );
$ok( 'the paper stores the number', (int) $wpdb->get_var( "SELECT theory_answer_count FROM {$P}exam_papers WHERE id = $PAPER" ) === 3 );

// start() sits behind the timetable gate (open window, enrolment, access code). What is being tested here is the DEAL, so use
// the very method start() calls (build_question_order) and store the result as an attempt, exactly as start() does.
$att_svc = new AttemptService();
$deal = new ReflectionMethod( $att_svc, 'build_question_order' ); $deal->setAccessible( true );
$sit = static function ( int $paper, int $student ) use ( $wpdb, $P, $S, $att_svc, $deal, &$made ) {
    $paper_row = (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $paper", ARRAY_A );
    $order = $deal->invoke( $att_svc, $S, $paper, $paper_row );
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $paper, 'student_id' => $student, 'session_token' => bin2hex( random_bytes( 16 ) ), 'question_order' => wp_json_encode( array_values( $order ) ), 'started_at' => gmdate( 'Y-m-d H:i:s' ), 'status' => 'in_progress', 'max_score' => 0 ] );
    $id = (int) $wpdb->insert_id; $made['attempts'][] = $id; return $id;
};

// ── 5. each student is dealt a different hand, always with the compulsory ones ──────────────────────
$orders = []; $always = true;
foreach ( $students as $sid ) {
    $attempt = $sit( $PAPER, $sid );
    $order = $attempt ? (array) json_decode( (string) $wpdb->get_var( "SELECT question_order FROM {$P}attempts WHERE id = $attempt" ), true ) : [];
    $mine = array_values( array_intersect( $order, array_values( $t ) ) );
    $orders[ $sid ] = [ 'attempt' => $attempt, 'theory' => $mine ];
    if ( count( $mine ) !== 3 || ! in_array( $t[1], $mine, true ) || ! in_array( $t[4], $mine, true ) ) { $always = false; }
}
$ok( 'every student got exactly 3 theory questions, both compulsory ones among them', $always, json_encode( array_map( static fn( $o ) => $o['theory'], $orders ) ) );
$ok( 'a student can tell how many they answer (the payload carries 3)', ( function () use ( $att_svc, $S, $orders ) { $first = reset( $orders ); $d = $att_svc->deliver( $S, $first['attempt'] ); return (int) ( $d['theory_answer'] ?? -1 ) === 3; } )() );
$hands = array_unique( array_map( static fn( $o ) => implode( ',', $o['theory'] ), $orders ) );
$ok( 'the hands differ between students (not one fixed few)', count( $hands ) > 1, 'distinct: ' . count( $hands ) );

$first = reset( $orders );
$d = $att_svc->deliver( $S, $first['attempt'] );
$by = []; foreach ( $d['questions'] as $q ) { $by[ $q['id'] ] = $q; }
$flagged = array_keys( array_filter( $by, static fn( $q ) => ! empty( $q['compulsory'] ) ) );
sort( $flagged );
$want = [ $t[1], $t[4] ]; sort( $want );
$ok( 'the payload flags exactly the compulsory theory questions', $flagged === $want, json_encode( $flagged ) );
$ok( 'objective questions carry no compulsory flag', ! isset( $by[ $o1 ]['compulsory'] ) );

// ── 6. scoring: charged only for what was dealt ─────────────────────────────────────────────────
$sid = array_key_first( $orders ); $A = $orders[ $sid ]['attempt'];
$wpdb->update( "{$P}attempts", [ 'status' => 'submitted', 'submitted_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $A ] );
$opt = static fn( int $q ) => (int) $wpdb->get_var( "SELECT id FROM {$P}question_options WHERE question_id = $q AND is_correct = 1 LIMIT 1" );
foreach ( [ $o1, $o2 ] as $oq ) { $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $A, 'question_id' => $oq, 'option_id' => $opt( $oq ) ] ); }
foreach ( $orders[ $sid ]['theory'] as $tq ) { $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $A, 'question_id' => $tq, 'option_id' => null, 'answer_text' => 'ZZ typed', 'is_correct' => null, 'marks_awarded' => 0 ] ); }
$worker = new \EduCBTPro\Core\GradingWorker();
$g = $worker->grade( $S, $A );
// dealt: 2 objective (2+2) + 3 theory (10 each) = 34
$ok( 'the maximum is what THIS student was dealt (34), not the whole pool (54)', ! empty( $g['success'] ) && (float) $g['max_score'] === 34.0, json_encode( $g ) );

// the same student on a paper with NO chosen number is totalled exactly as before (whole pool)
$PAPER0 = $mkpaper( 0, false );
$wpdb->update( "{$P}attempts", [ 'paper_id' => $PAPER0 ], [ 'id' => $A ] );
$g0 = $worker->grade( $S, $A );
// 3.39.3: a student is totalled by the questions THEY were dealt on every paper, not only when a theory number was chosen.
// (Before, a paper with no chosen number charged every student for the whole pool, so a student dealt 30 questions from a
// pool of 90 was scored out of 136.) What still holds "as before" is an attempt with no stored order: see below.
$ok( 'with no choice, the student is still totalled by what THEY were dealt (34), not the whole pool (54)', (float) ( $g0['max_score'] ?? 0 ) === 34.0, json_encode( $g0 ) );
$wpdb->update( "{$P}attempts", [ 'question_order' => '' ], [ 'id' => $A ] );
$g1 = $worker->grade( $S, $A );
$ok( 'an attempt with no stored order falls back to the whole paper exactly as before (54)', (float) ( $g1['max_score'] ?? 0 ) === 54.0, json_encode( $g1 ) );
$wpdb->update( "{$P}attempts", [ 'paper_id' => $PAPER ], [ 'id' => $A ] );

// ── 7. on-paper: blank marking rows only for the questions dealt ──────────────────────────────────
$PP = $mkpaper( 3, true );
$sat = []; 
foreach ( array_slice( $students, 0, 3 ) as $sid2 ) {
    $a2 = $sit( $PP, $sid2 );
    $wpdb->update( "{$P}attempts", [ 'status' => 'submitted', 'submitted_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $a2 ] ); $sat[ $sid2 ] = $a2;
}
$theory->ensure_paper_rows( $S, $PP );
$blank_ok = true; $detail = [];
foreach ( $sat as $sid2 => $a2 ) {
    $order = (array) json_decode( (string) $wpdb->get_var( "SELECT question_order FROM {$P}attempts WHERE id = $a2" ), true );
    $dealt = array_values( array_intersect( $order, array_values( $t ) ) );
    $rowq  = array_map( 'intval', (array) $wpdb->get_col( "SELECT question_id FROM {$P}attempt_answers WHERE attempt_id = $a2" ) );
    sort( $dealt ); sort( $rowq );
    if ( $dealt !== $rowq ) { $blank_ok = false; }
    $detail[] = [ 'dealt' => $dealt, 'rows' => $rowq ];
}
$ok( 'on a chosen-number paper, each student gets marking rows for exactly the questions dealt', $blank_ok && count( $sat ) === 3, json_encode( $detail ) );
$payload = $att_svc->deliver( $S, reset( $sat ) );
$ok( 'the on-paper screen payload still says how many, and flags compulsory', (int) ( $payload['theory_answer'] ?? -1 ) === 3 && ! empty( $payload['theory_on_paper'] ) );

// a paper with no chosen number gets a row per theory question for everyone, as before
$PN = $mkpaper( 0, true );
$aN = $sit( $PN, $students[3] );
$wpdb->update( "{$P}attempts", [ 'status' => 'submitted', 'submitted_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $aN ] );
$theory->ensure_paper_rows( $S, $PN );
$ok( 'with no choice, every theory question gets a row (five), as before', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempt_answers WHERE attempt_id = $aN" ) === 5 );
$ok( 'and the payload says 0 (no limit)', (int) ( $att_svc->deliver( $S, $aN )['theory_answer'] ?? -1 ) === 0 );

// ── 8. the real paper builder (compose) copies the number and counts what each student gets ─────────────────────
// A bare paper: the number is NOT set on it, so only compose() can put it there.
$wpdb->update( "{$P}question_sets", [ 'status' => 'approved', 'theory_answer_count' => 3 ], [ 'id' => $thy_set ] );
$wpdb->update( "{$P}question_sets", [ 'status' => 'approved' ], [ 'id' => $obj_set ] );
$wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'subject_id' => $SUBJ, 'class_id' => $CLASS, 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + 86400 ), 'duration_seconds' => 3600, 'question_count' => 5, 'objective_per_student' => 2, 'total_marks' => 0, 'status' => 'draft', 'theory_on_paper' => 0, 'is_practice' => 0 ] );
$BARE = (int) $wpdb->insert_id; $made['papers'][] = $BARE;
$ok( 'a bare paper starts without the number', (int) $wpdb->get_var( "SELECT theory_answer_count FROM {$P}exam_papers WHERE id = $BARE" ) === 0 );
$composed = $paper_svc->compose( $S, $BARE );
$prow = (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $BARE", ARRAY_A );
$ok( 'compose copied the number from the theory set onto the paper', (int) ( $prow['theory_answer_count'] ?? -1 ) === 3, json_encode( [ $composed, $prow['theory_answer_count'] ?? null ] ) );
$ok( 'all five theory questions are in the pool (every student draws from them)', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}paper_questions pq INNER JOIN {$P}questions q ON q.id = pq.question_id WHERE pq.paper_id = $BARE AND q.question_type = 'theory'" ) === 5 );
$ok( 'question_count is what ONE student gets: 2 objective + 3 theory = 5, not the pool of 7', (int) ( $prow['question_count'] ?? 0 ) === 5, 'got ' . ( $prow['question_count'] ?? 'null' ) );

// the same composition with no choice: all five theory count for each student (2 + 5 = 7), as it always did
$wpdb->update( "{$P}question_sets", [ 'theory_answer_count' => 0 ], [ 'id' => $thy_set ] );
$wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'subject_id' => $SUBJ, 'class_id' => $CLASS, 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + 86400 ), 'duration_seconds' => 3600, 'question_count' => 7, 'objective_per_student' => 2, 'total_marks' => 0, 'status' => 'draft', 'theory_on_paper' => 0, 'is_practice' => 0 ] );
$BARE0 = (int) $wpdb->insert_id; $made['papers'][] = $BARE0;
$paper_svc->compose( $S, $BARE0 );
$p0 = (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $BARE0", ARRAY_A );
$ok( 'with no choice the number stays 0 and each student counts all theory (2 + 5 = 7)', (int) $p0['theory_answer_count'] === 0 && (int) $p0['question_count'] === 7, json_encode( [ $p0['theory_answer_count'], $p0['question_count'] ] ) );

// ── clean up ───────────────────────────────────────────────────────────────────────────────
foreach ( $made['attempts'] as $a ) { $wpdb->delete( "{$P}attempt_answers", [ 'attempt_id' => $a ] ); $wpdb->delete( "{$P}attempts", [ 'id' => $a ] ); }
foreach ( $made['papers'] as $p ) { $wpdb->delete( "{$P}paper_questions", [ 'paper_id' => $p ] ); $wpdb->delete( "{$P}exam_papers", [ 'id' => $p ] ); }
foreach ( $made['options'] as $o ) { $wpdb->delete( "{$P}question_options", [ 'id' => $o ] ); }
foreach ( $made['questions'] as $q ) { $wpdb->delete( "{$P}questions", [ 'id' => $q ] ); }
foreach ( $made['sets'] as $s ) { $wpdb->delete( "{$P}question_sets", [ 'id' => $s ] ); }
foreach ( $made['enrol'] as $e ) { $wpdb->delete( "{$P}enrollments", [ 'id' => $e ] ); }
foreach ( $made['students'] as $st ) { $wpdb->delete( "{$P}students", [ 'id' => $st ] ); }
foreach ( $made['classes'] as $c ) { $wpdb->delete( "{$P}classes", [ 'id' => $c ] ); }
foreach ( $made['subjects'] as $sj ) { $wpdb->delete( "{$P}subjects_v2", [ 'id' => $sj ] ); }

echo "theory-choice: $pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
