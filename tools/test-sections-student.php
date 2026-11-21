<?php
/**
 * What a student actually receives for a WAEC sitting. Every section is saved through the real teacher path, a paper is built
 * from the questions, and the student's delivery is checked: each item carries its exact section, cloze gaps keep their order
 * however often the paper is shuffled, essay alternatives are all recognisable as alternatives, and nothing is lost.
 * Run:   wp eval-file tools/test-sections-student.php      (local test site: school 819, staff 3624, English SS1)
 */
global $pass, $fail, $wpdb; $pass = 0; $fail = 0;
function ok( $name, $cond, $detail = '' ) { global $pass, $fail; if ( $cond ) { $pass++; } else { $fail++; echo "FAIL  $name  $detail\n"; } }
use EduCBTPro\Services\QuestionSetService as QSS;
use EduCBTPro\Services\WaecBlueprintService as BP;

$P = $wpdb->prefix . 'educbt_'; $S = 819; $SES = 1233; $TERM = 3214; $STAFF = 3624; $SUBJ = 5889; $LVL = 1530;
$cls = (int) $wpdb->get_var( "select id from {$P}classes where school_id=$S and level_id=$LVL order by id limit 1" );
$wpdb->insert( "{$P}staff_assignments", [ 'school_id' => $S, 'staff_id' => $STAFF, 'assignment_type' => 'subject_teacher', 'class_id' => $cls, 'subject_id' => $SUBJ, 'session_id' => $SES, 'status' => 'active' ] );
$aid = $wpdb->insert_id; wp_set_current_user( 3364 ); $svc = new QSS();
$mk = function ( $type ) use ( $svc, $S, $SES, $TERM, $SUBJ, $LVL, $STAFF ) { $r = $svc->create_set( $S, $SES, $TERM, $SUBJ, $LVL, 0, $type, $STAFF, 1.0, 'cbt', true ); return (int) ( $r['set_id'] ?? $r['id'] ?? 0 ); };
$obj = $mk( 'objective' ); $theo = $mk( 'theory' );
$opts = [ [ 'text' => 'A', 'is_correct' => true ], [ 'text' => 'B' ], [ 'text' => 'C' ], [ 'text' => 'D' ] ];

$pr = $svc->create_passage( $S, [ 'title' => 'Student sections passage', 'body' => 'A reading text long enough for the cloze, comprehension and summary questions below.', 'subject_id' => $SUBJ ], $STAFF ); $PID = (int) ( $pr['id'] ?? 0 );
// A realistic spread: several items in the sections that have several, in the order a teacher writes them.
$plan = [ 'paper1:antonyms' => 3, 'paper1:synonyms' => 3, 'paper1:idioms' => 2, 'paper1:grammar' => 4, 'paper1:cloze' => 5,
          'paper2:essay' => 5, 'paper2:comprehension' => 1, 'paper2:summary' => 1, 'paper3:vowels' => 2, 'paper3:rhymes' => 2 ];
$ids = []; $cloze_ids = []; $essay_ids = [];
foreach ( $plan as $key => $n ) {
    for ( $i = 1; $i <= $n; $i++ ) {
        $theory = strpos( $key, 'paper2:' ) === 0;
        $d = $theory ? [ 'stem' => "$key #$i", 'marks' => 10, 'marking_guide' => 'g', 'section' => $key ] : [ 'stem' => "$key #$i", 'marks' => 1, 'options' => $opts, 'section' => $key ];
        if ( preg_match( '/:(cloze|comprehension|summary)$/', $key ) ) { $d['passage_id'] = $PID; }
        $r = $svc->add_question( $S, $theory ? $theo : $obj, $d, $STAFF, true ); $id = (int) ( $r['question_id'] ?? $r['id'] ?? 0 );
        ok( "$key #$i saved", $id > 0, (string) ( $r['error'] ?? '' ) ); $ids[] = $id;
        if ( strpos( $key, ':cloze' ) ) { $cloze_ids[] = $id; } if ( strpos( $key, ':essay' ) ) { $essay_ids[] = $id; }
    }
}
$expected_section = []; foreach ( $wpdb->get_results( "select id,section from {$P}questions where id in (" . implode( ',', $ids ) . ")", ARRAY_A ) as $r ) { $expected_section[ (int) $r['id'] ] = $r['section']; }

$series = (int) $wpdb->get_var( "select id from {$P}exam_series where school_id=$S order by id desc limit 1" );
$wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'series_id' => $series, 'subject_id' => $SUBJ, 'class_id' => $cls, 'duration_seconds' => 3600, 'question_count' => count( $ids ), 'total_marks' => count( $ids ), 'shuffle_questions' => 1, 'venue' => 'SECTION-PROBE', 'status' => 'published' ] );
$paper = (int) $wpdb->insert_id; ok( 'paper created', $paper > 0, $wpdb->last_error );
foreach ( $ids as $i => $q ) { $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $paper, 'question_id' => $q, 'sort_order' => $i, 'marks' => 1 ] ); }
$stu = (int) $wpdb->get_var( "select id from {$P}students where school_id=$S limit 1" ); $att_svc = new EduCBTPro\Services\AttemptService();

$cloze_ok = true; $sec_ok = true; $count_ok = true; $essay_ok = true; $first = null;
for ( $run = 1; $run <= 30; $run++ ) {
    $wpdb->query( "delete from {$P}attempts where paper_id=$paper" );
    // The REAL order builder (private), so the cloze/theory handling under test is production code, not a copy of it.
    $m = new ReflectionMethod( $att_svc, 'build_question_order' ); $m->setAccessible( true );
    $paper_row = $wpdb->get_row( "select * from {$P}exam_papers where id=$paper", ARRAY_A );
    $ordered = $m->invoke( $att_svc, $S, $paper, $paper_row );
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $paper, 'student_id' => $stu, 'session_token' => 'sprobe' . $run, 'question_order' => json_encode( array_map( 'intval', $ordered ) ), 'status' => 'in_progress', 'started_at' => current_time( 'mysql' ) ] );
    $att = (int) $wpdb->insert_id; $d = $att_svc->deliver( $S, $att ); $qs = $d['questions'] ?? [];
    if ( count( $qs ) !== count( $ids ) ) { $count_ok = false; }
    foreach ( $qs as $q ) { if ( ( $q['section'] ?? null ) !== ( $expected_section[ (int) $q['id'] ] ?? '?' ) ) { $sec_ok = false; } }
    // cloze gaps appear in the order they were written, however the rest is shuffled
    $got_cloze = array_values( array_map( fn( $q ) => (int) $q['id'], array_filter( $qs, fn( $q ) => strpos( (string) $q['section'], ':cloze' ) !== false ) ) );
    if ( $got_cloze !== $cloze_ids ) { $cloze_ok = false; if ( $first === null ) { $first = "run $run cloze order " . json_encode( $got_cloze ) . ' wanted ' . json_encode( $cloze_ids ); } }
    // every essay alternative reaches the student marked as an essay choice (the exam page groups them by this)
    $got_essay = array_filter( $qs, fn( $q ) => strpos( (string) $q['section'], ':essay' ) !== false );
    if ( count( $got_essay ) !== count( $essay_ids ) ) { $essay_ok = false; }
}
ok( '30 sittings: every question delivered', $count_ok );
ok( '30 sittings: every item carries its exact stored section', $sec_ok );
ok( '30 sittings: cloze gaps always in the order written', $cloze_ok, (string) $first );
ok( '30 sittings: all 5 essay alternatives reach the student as essay choices', $essay_ok );

$wpdb->query( "delete from {$P}attempts where session_token like 'sprobe%'" ); $wpdb->query( "delete from {$P}paper_questions where paper_id=$paper" ); $wpdb->query( "delete from {$P}exam_papers where id=$paper" );
foreach ( [ $obj, $theo ] as $s ) { $wpdb->query( "delete o from {$P}question_options o join {$P}questions q on q.id=o.question_id where q.question_set_id=$s" ); $wpdb->query( "delete from {$P}questions where question_set_id=$s" ); $wpdb->query( "delete from {$P}question_sets where id=$s" ); }
$wpdb->delete( "{$P}passages", [ 'id' => $PID ] );
$wpdb->delete( "{$P}staff_assignments", [ 'id' => $aid ] );
ok( 'cleanup: nothing left behind', (int) $wpdb->get_var( "select count(*) from {$P}question_sets where school_id=$S" ) === 0 && (int) $wpdb->get_var( "select count(*) from {$P}exam_papers where venue='SECTION-PROBE'" ) === 0 );
echo "\n", ( $fail ? 'FAILED: ' : 'OK: ' ), "$pass passed, $fail failed\n";
