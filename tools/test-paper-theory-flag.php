<?php
/**
 * A paper's "theory answered on paper" flag must follow the theory sets, not the moment the paper happened to be built.
 * Run: wp eval-file tools/test-paper-theory-flag.php
 *
 * Only a paper whose theory comes from sets the teacher marked "answered on paper" carries the flag (and so gets a Theory
 * column on Record Scores). A paper whose theory is typed on screen must not. The flag used to be worked out once, when the
 * paper was composed, and never again: a paper composed before its theory set was flagged kept 0 and showed only the Exam
 * score. Builds its own subject, sets, questions and papers (all marked ZZPF) and removes them at the end.
 */
use EduCBTPro\Services\ExamPaperService;
use EduCBTPro\Services\QuestionSetService;
use EduCBTPro\Services\TheoryService;

global $wpdb;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
if ( $S <= 0 ) { echo "no school on this site\n"; exit( 1 ); }
$wpdb->suppress_errors( true );

$ys   = new \EduCBTPro\Services\AcademicYearService();
$ses  = (int) ( $ys->current_session( $S )['id'] ?? 0 );
$term = (int) ( $ys->current_term( $S )['id'] ?? 0 );
$cl   = $wpdb->get_row( "SELECT id, level_id, department_id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
$tag  = 'ZZPF' . random_int( 1000, 9999 );
$made = [ 'subjects' => [], 'sets' => [], 'papers' => [] ];

$svc  = new QuestionSetService();
$pap  = new ExamPaperService();

// One subject per scenario so the three papers cannot see each other's questions.
$scenario = static function ( string $label, bool $flag_theory_set ) use ( $wpdb, $P, $S, $ses, $term, $cl, $tag, $svc, &$made ): array {
    $wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag $label", 'code' => $tag . strtoupper( substr( md5( $label ), 0, 4 ) ), 'status' => 'active' ] );
    $subj = (int) $wpdb->insert_id; $made['subjects'][] = $subj;

    $mkset = static function ( string $type, bool $on_paper ) use ( $svc, $S, $ses, $term, $cl, $subj, &$made ): int {
        $set = (int) ( $svc->create_set( $S, $ses, $term, $subj, (int) $cl['level_id'], (int) $cl['department_id'], $type, 1, 1.0, 'cbt', false, 0, $on_paper )['id'] ?? 0 );
        $made['sets'][] = $set;
        return $set;
    };
    $obj = $mkset( 'objective', false );
    $thy = $mkset( 'theory', $flag_theory_set );

    $mkq = static function ( int $set, string $type, float $marks ) use ( $wpdb, $P, $S, $subj, $tag ): int {
        $wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $subj, 'subject' => 'ZZ', 'question_set_id' => $set, 'question_type' => $type === 'objective' ? 'single_choice' : 'theory',
            'question_text' => "$tag $type", 'marks' => $marks, 'status' => 'active', 'approval_status' => 'approved', 'options' => '[]', 'answers' => '[]' ] );
        $id = (int) $wpdb->insert_id;
        if ( $type === 'objective' ) {
            foreach ( [ 1, 0, 0, 0 ] as $i => $c ) { $wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $id, 'option_text' => 'o' . $i, 'is_correct' => $c ] ); }
        }
        return $id;
    };
    for ( $i = 0; $i < 3; $i++ ) { $mkq( $obj, 'objective', 1 ); }
    $mkq( $thy, 'theory', 10 );
    $wpdb->update( "{$P}question_sets", [ 'status' => 'approved' ], [ 'id' => $obj ] );
    $wpdb->update( "{$P}question_sets", [ 'status' => 'approved' ], [ 'id' => $thy ] );

    return [ 'subject' => $subj, 'obj' => $obj, 'thy' => $thy ];
};

$paper_for = static function ( int $subj ) use ( $wpdb, $P, $S, $cl, &$made ): int {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'subject_id' => $subj, 'class_id' => (int) $cl['id'], 'level_id' => (int) $cl['level_id'], 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + 86400 ),
        'duration_seconds' => 3600, 'question_count' => 4, 'total_marks' => 13, 'status' => 'draft', 'is_practice' => 0, 'delivery_mode' => 'cbt' ] );
    $id = (int) $wpdb->insert_id; $made['papers'][] = $id;
    // publish() refuses a paper nobody is invigilating, so give it one.
    $wpdb->insert( "{$P}paper_invigilators", [ 'school_id' => $S, 'paper_id' => $id, 'staff_id' => (int) $wpdb->get_var( "SELECT id FROM {$P}staff WHERE school_id = $S LIMIT 1" ), 'assigned_mode' => 'manual' ] );
    return $id;
};
$flag = static fn( int $paper ) => (int) $wpdb->get_var( "SELECT theory_on_paper FROM {$P}exam_papers WHERE id = $paper" );
$sees = static function ( int $paper ) use ( $S, $cl ): bool { return ( new TheoryService() )->on_paper_paper_for( $S, (int) $cl['id'], (int) $GLOBALS['__subj'] ) !== null; };

// ---- A. theory flagged BEFORE the paper is built: the paper is on paper, and Record Scores shows Theory
$A = $scenario( 'A flagged first', true );  $pa = $paper_for( $A['subject'] );
$r = $pap->compose( $S, $pa ); $ok( 'A: compose works', ! empty( $r['success'] ), json_encode( $r ) );
$ok( 'A: the paper is flagged on paper', $flag( $pa ) === 1, (string) $flag( $pa ) );
$wpdb->update( "{$P}exam_papers", [ 'status' => 'published' ], [ 'id' => $pa ] );
$ok( 'A: Record Scores finds it, so the Theory column shows', ( new TheoryService() )->on_paper_paper_for( $S, (int) $cl['id'], $A['subject'] ) !== null );

// ---- B. theory NOT flagged (typed on screen): never on paper, no Theory column, the CBT exam score stays whole
$B = $scenario( 'B typed on screen', false ); $pb = $paper_for( $B['subject'] );
$pap->compose( $S, $pb ); $wpdb->update( "{$P}exam_papers", [ 'status' => 'published' ], [ 'id' => $pb ] );
$ok( 'B: the paper is NOT flagged', $flag( $pb ) === 0, (string) $flag( $pb ) );
$ok( 'B: Record Scores shows no Theory column', ( new TheoryService() )->on_paper_paper_for( $S, (int) $cl['id'], $B['subject'] ) === null );

// ---- C. the paper is composed FIRST, then the teacher flags the theory set: this is the reported gap
$C = $scenario( 'C flagged late', false ); $pc = $paper_for( $C['subject'] );
$pap->compose( $S, $pc );
$ok( 'C: composed while unflagged, so 0 at that moment (expected)', $flag( $pc ) === 0 );
// the teacher now ticks "answered on paper" on the theory set (it is still a draft in the real flow; approval comes after)
$wpdb->update( "{$P}question_sets", [ 'theory_on_paper' => 1 ], [ 'id' => $C['thy'] ] );
$res = $pap->publish( $S, $pc );
$wpdb->update( "{$P}exam_papers", [ 'status' => 'published' ], [ 'id' => $pc ] );
$ok( 'C: publishing brings the paper flag in line with its theory sets', $flag( $pc ) === 1, 'flag=' . $flag( $pc ) . ' ' . json_encode( $res ) );
$ok( 'C: Record Scores now shows the Theory column', ( new TheoryService() )->on_paper_paper_for( $S, (int) $cl['id'], $C['subject'] ) !== null );

// ---- D. the reverse: flagged when composed, then un-flagged. The paper must not keep hiding answer boxes.
$D = $scenario( 'D unflagged late', true ); $pd = $paper_for( $D['subject'] );
$pap->compose( $S, $pd );
$ok( 'D: composed while flagged', $flag( $pd ) === 1 );
$wpdb->update( "{$P}question_sets", [ 'theory_on_paper' => 0 ], [ 'id' => $D['thy'] ] );
$pap->publish( $S, $pd );
$ok( 'D: publishing clears the flag, so students can type', $flag( $pd ) === 0, 'flag=' . $flag( $pd ) );

// ---- E. once students have sat, the flag is never touched (it would change what they were shown)
$E = $scenario( 'E already sat', true ); $pe = $paper_for( $E['subject'] );
$pap->compose( $S, $pe );
$wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $pe, 'student_id' => 1, 'session_token' => bin2hex( random_bytes( 16 ) ), 'started_at' => gmdate( 'Y-m-d H:i:s' ), 'submitted_at' => gmdate( 'Y-m-d H:i:s' ), 'status' => 'submitted' ] );
$att = (int) $wpdb->insert_id;
$wpdb->update( "{$P}question_sets", [ 'theory_on_paper' => 0 ], [ 'id' => $E['thy'] ] );
$pap->publish( $S, $pe );
$ok( 'E: a paper someone has already sat keeps the flag it was sat under', $flag( $pe ) === 1, 'flag=' . $flag( $pe ) );

// ---- F. a paper ALREADY PUBLISHED with a stale flag (the reported case): Record Scores must show Theory without a re-publish
$F = $scenario( 'F stale and live', false ); $pf = $paper_for( $F['subject'] );
$pap->compose( $S, $pf ); $wpdb->update( "{$P}exam_papers", [ 'status' => 'published' ], [ 'id' => $pf ] );
$ok( 'F: published with the flag at 0', $flag( $pf ) === 0 );
$ok( 'F: so far Record Scores shows no Theory column (the set is not flagged)', ( new TheoryService() )->on_paper_paper_for( $S, (int) $cl['id'], $F['subject'] ) === null );
$wpdb->update( "{$P}question_sets", [ 'theory_on_paper' => 1 ], [ 'id' => $F['thy'] ] );
$ok( 'F: the teacher flags the set; Record Scores now finds the paper with no re-publish', ( new TheoryService() )->on_paper_paper_for( $S, (int) $cl['id'], $F['subject'] ) !== null );
$ok( 'F: and the stored flag was corrected', $flag( $pf ) === 1 );

// ---- G. a paper that has been sat is never rewritten by merely opening Record Scores
$G = $scenario( 'G sat and live', false ); $pg = $paper_for( $G['subject'] );
$pap->compose( $S, $pg ); $wpdb->update( "{$P}exam_papers", [ 'status' => 'published' ], [ 'id' => $pg ] );
$wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $pg, 'student_id' => 1, 'session_token' => bin2hex( random_bytes( 16 ) ), 'started_at' => gmdate( 'Y-m-d H:i:s' ), 'submitted_at' => gmdate( 'Y-m-d H:i:s' ), 'status' => 'submitted' ] );
$att2 = (int) $wpdb->insert_id;
$wpdb->update( "{$P}question_sets", [ 'theory_on_paper' => 1 ], [ 'id' => $G['thy'] ] );
( new TheoryService() )->on_paper_paper_for( $S, (int) $cl['id'], $G['subject'] );
$ok( 'G: a paper students have sat keeps the flag they sat under', $flag( $pg ) === 0, 'flag=' . $flag( $pg ) );

// ---- tidy
foreach ( $made['papers'] as $id ) { $wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id = $id" ); $wpdb->query( "DELETE FROM {$P}paper_invigilators WHERE paper_id = $id" ); }
$wpdb->query( "DELETE FROM {$P}attempts WHERE id IN ($att, $att2)" );
$wpdb->query( 'DELETE FROM ' . $P . 'exam_papers WHERE id IN (' . implode( ',', $made['papers'] ) . ')' );
$sets_in = implode( ',', $made['sets'] );
$wpdb->query( "DELETE FROM {$P}question_options WHERE question_id IN (SELECT id FROM {$P}questions WHERE question_set_id IN ($sets_in))" );
$wpdb->query( "DELETE FROM {$P}questions WHERE question_set_id IN ($sets_in)" );
$wpdb->query( "DELETE FROM {$P}question_sets WHERE id IN ($sets_in)" );
$wpdb->query( 'DELETE FROM ' . $P . 'subjects_v2 WHERE id IN (' . implode( ',', $made['subjects'] ) . ')' );
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}subjects_v2 WHERE name LIKE '$tag%'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}questions WHERE question_text LIKE '$tag%'" );
$ok( 'cleanup left nothing behind', $left === 0, (string) $left );

echo "paper-theory-flag: $pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
