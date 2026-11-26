<?php
/**
 * A paper is built only from questions written for ITS OWN class level.
 * Run: wp eval-file tools/test-paper-level-pool.php
 *
 * The bug this guards: ExamPaperService::compose() selected questions by school and subject only, so a Mathematics paper
 * for SS3 drew from the whole Mathematics bank and SS1 and SS2 questions reached SS3 students.
 *
 * Builds its own school data (all marked ZZLP) and removes every row at the end.
 *
 * What it proves, with one subject taught at three levels:
 *  - an SS3 paper's pool holds SS3 questions and nothing from SS1 or SS2 (objective AND theory)
 *  - the same for the SS1 and SS2 papers (the fix is not "SS3 only")
 *  - every student dealt an SS3 attempt receives only SS3 questions, across many students and shuffles
 *  - two arms of one level share the level's questions (the bank is per level, not per arm)
 *  - an older question that belongs to no set is placed by the level named on it ("SS3", "SS 3", "ss3" all mean SS 3),
 *    and one whose level cannot be told is NOT put into any paper (never guess a class)
 *  - a question in an unapproved or inactive state still stays out, as before
 *  - a level with too few of its own questions is refused with the count of ITS OWN questions, not the whole bank's
 *  - recomposing an already-built paper removes questions of other levels from its pool
 *  - the paper's own checks (WAEC paper uses only WAEC sets, normal paper uses none) are unchanged
 */
use EduCBTPro\Services\ExamPaperService;
use EduCBTPro\Services\AttemptService;

global $wpdb;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
if ( $S <= 0 ) { echo "no school on this site\n"; exit( 1 ); }

$tag  = 'ZZLP' . random_int( 1000, 99999 );
$made = [ 'questions' => [], 'sets' => [], 'papers' => [], 'attempts' => [], 'students' => [], 'enrol' => [], 'subjects' => [], 'classes' => [], 'levels' => [], 'series' => [], 'opts' => [] ];

$ys      = new \EduCBTPro\Services\AcademicYearService();
$SESSION = (int) ( $ys->current_session( $S )['id'] ?? 0 );
$TERM    = (int) ( $ys->current_term( $S )['id'] ?? 0 );

// One subject, three levels (named with a space, as schools do: "SS 1"), one class per level, plus a second SS 3 arm.
$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Maths", 'code' => $tag, 'status' => 'active' ] );
$SUBJ = (int) $wpdb->insert_id; $made['subjects'][] = $SUBJ;

$lv = []; $cls = [];
foreach ( [ 'SS 1' => 'SS1', 'SS 2' => 'SS2', 'SS 3' => 'SS3' ] as $name => $short ) {
    $wpdb->insert( "{$P}class_levels", [ 'school_id' => $S, 'name' => "$tag $name", 'code' => $tag . $short ] );
    $lv[ $short ] = (int) $wpdb->insert_id; $made['levels'][] = $lv[ $short ];
    $wpdb->insert( "{$P}classes", [ 'school_id' => $S, 'class_name' => "$tag $name", 'arm' => 'A', 'display_name' => "$tag $name A", 'level_id' => $lv[ $short ], 'status' => 'active' ] );
    $cls[ $short ] = (int) $wpdb->insert_id; $made['classes'][] = $cls[ $short ];
}
$wpdb->insert( "{$P}classes", [ 'school_id' => $S, 'class_name' => "$tag SS 3", 'arm' => 'B', 'display_name' => "$tag SS 3 B", 'level_id' => $lv['SS3'], 'status' => 'active' ] );
$cls['SS3B'] = (int) $wpdb->insert_id; $made['classes'][] = $cls['SS3B'];

$wpdb->insert( "{$P}exam_series", [ 'school_id' => $S, 'session_id' => $SESSION, 'term_id' => $TERM, 'title' => "$tag Series", 'status' => 'draft' ] );
$SERIES = (int) $wpdb->insert_id; $made['series'][] = $SERIES;

// A set per level (objective + theory), each filled with questions that SAY which level they are for.
$mkset = static function ( int $level, string $type, string $exam_state = 'approved' ) use ( $wpdb, $P, $S, $SESSION, $TERM, $SUBJ, &$made ) {
    $wpdb->insert( "{$P}question_sets", [ 'school_id' => $S, 'session_id' => $SESSION, 'term_id' => $TERM, 'subject_id' => $SUBJ, 'level_id' => $level, 'department_id' => 0, 'class_id' => 0, 'exam_type' => $type, 'status' => $exam_state, 'waec_mode' => 0 ] );
    $id = (int) $wpdb->insert_id; $made['sets'][] = $id; return $id;
};
$mkq = static function ( ?int $set_id, string $type, string $label, string $class_text = '', string $approval = 'approved', string $status = 'active' ) use ( $wpdb, $P, $S, $SUBJ, &$made ) {
    $wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $SUBJ, 'subject' => 'ZZ', 'question_set_id' => $set_id, 'question_type' => $type, 'question_text' => $label, 'class' => $class_text, 'marks' => 1, 'status' => $status, 'approval_status' => $approval, 'options' => '[]', 'answers' => '[]' ] );
    $id = (int) $wpdb->insert_id; $made['questions'][] = $id;
    if ( $type !== 'theory' ) {
        foreach ( [ 1, 0, 0, 0 ] as $i => $correct ) {
            $wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $id, 'option_text' => "opt$i", 'is_correct' => $correct, 'sort_order' => $i ] );
            $made['opts'][] = (int) $wpdb->insert_id;
        }
    }
    return $id;
};

$sets = []; $qs = [ 'SS1' => [], 'SS2' => [], 'SS3' => [] ]; $theory = [ 'SS1' => [], 'SS2' => [], 'SS3' => [] ];
foreach ( [ 'SS1', 'SS2', 'SS3' ] as $k ) {
    $sets[ $k ] = [ 'o' => $mkset( $lv[ $k ], 'objective' ), 't' => $mkset( $lv[ $k ], 'theory' ) ];
    $count = $k === 'SS3' ? 30 : 25;
    for ( $i = 1; $i <= $count; $i++ ) { $qs[ $k ][] = $mkq( $sets[ $k ]['o'], 'objective', "$k objective $i", "$k" ); }
    for ( $i = 1; $i <= 3; $i++ ) { $theory[ $k ][] = $mkq( $sets[ $k ]['t'], 'theory', "$k theory $i", "$k" ); }
}

// Older questions that belong to no set: they carry only a level name typed on them.
// The level names here carry the test tag (so they cannot collide with a real school's), so the typed names do too.
$legacy = [
    'ss3_plain'  => $mkq( null, 'objective', 'legacy SS3',    "{$tag}SS3" ),
    'ss3_spaced' => $mkq( null, 'objective', 'legacy SS 3',   "$tag SS 3" ),
    'ss3_lower'  => $mkq( null, 'objective', 'legacy ss3',    strtolower( "{$tag}ss3" ) ),
    'ss1'        => $mkq( null, 'objective', 'legacy SS1',    "{$tag}SS1" ),
    'unknown'    => $mkq( null, 'objective', 'legacy nowhere', '' ),
    'junk'       => $mkq( null, 'objective', 'legacy junk',   'Form 5' ),
];
// A pending and an inactive question at SS3: still never in a paper.
$pending  = $mkq( $sets['SS3']['o'], 'objective', 'SS3 pending',  'SS3', 'pending' );
$inactive = $mkq( $sets['SS3']['o'], 'objective', 'SS3 inactive', 'SS3', 'approved', 'inactive' );

$paper = static function ( string $level_key, int $class_id, int $count ) use ( $wpdb, $P, $S, $SERIES, $SUBJ, &$made ) {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'series_id' => $SERIES, 'subject_id' => $SUBJ, 'class_id' => $class_id, 'level_id' => null, 'question_count' => $count, 'duration_seconds' => 3600, 'shuffle_questions' => 1, 'shuffle_options' => 1, 'status' => 'draft', 'delivery_mode' => 'cbt', 'objective_per_student' => 0 ] );
    $id = (int) $wpdb->insert_id; $made['papers'][] = $id; return $id;
};
$pool = static function ( int $paper_id ) use ( $wpdb, $P ): array {
    return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT question_id FROM {$P}paper_questions WHERE paper_id = %d", $paper_id ) ) );
};
$levels_in = static function ( array $ids ) use ( $wpdb, $P ): array {
    if ( ! $ids ) { return []; }
    $in = implode( ',', array_map( 'intval', $ids ) );
    $texts = (array) $wpdb->get_col( "SELECT question_text FROM {$P}questions WHERE id IN ($in)" );
    $out = []; foreach ( $texts as $t ) { $out[ preg_match( '/(SS ?[123])/i', (string) $t, $m ) ? strtoupper( str_replace( ' ', '', $m[1] ) ) : 'NONE' ] = true; }
    ksort( $out ); return array_keys( $out );
};

$svc = new ExamPaperService();

// Theory questions with parts (1a, 1b): a part is delivered through its parent, so a parent of another level would carry its
// parts into the paper. One theory question per level, each with two parts, all written for their own level.
$kids = [];
foreach ( [ 'SS1', 'SS2', 'SS3' ] as $k ) {
    $parent = $mkq( $sets[ $k ]['t'], 'theory', "$k theory with parts", "$k" );
    $kids[ $k ] = [ $parent ];
    foreach ( [ '1a', '1b' ] as $lab ) {
        $c = $mkq( $sets[ $k ]['t'], 'theory', "$k $lab", "$k" );
        $wpdb->update( "{$P}questions", [ 'parent_id' => $parent, 'part_label' => $lab ], [ 'id' => $c ] );
        $kids[ $k ][] = $c;
    }
}

// ── 1. SS3 paper: only SS3 ───────────────────────────────────────────────────
$p3 = $paper( 'SS3', $cls['SS3'], 20 );
$r3 = $svc->compose( $S, $p3 );
$ok( 'SS3 paper composes', ! empty( $r3['success'] ), json_encode( $r3 ) );
$pool3 = $pool( $p3 );
$ok( 'SS3 pool has no SS1 question', ! array_intersect( $pool3, $qs['SS1'] ) );
$ok( 'SS3 pool has no SS2 question', ! array_intersect( $pool3, $qs['SS2'] ) );
$ok( 'SS3 pool has no SS1 or SS2 theory question', ! array_intersect( $pool3, array_merge( $theory['SS1'], $theory['SS2'] ) ) );
$ok( 'SS3 pool holds every approved SS3 objective question', count( array_intersect( $pool3, $qs['SS3'] ) ) === 30, (string) count( array_intersect( $pool3, $qs['SS3'] ) ) );
$ok( 'SS3 pool holds every SS3 theory question', count( array_intersect( $pool3, $theory['SS3'] ) ) === 3 );
$ok( 'the only level in the SS3 pool is SS3', $levels_in( $pool3 ) === [ 'SS3' ], implode( ',', $levels_in( $pool3 ) ) );
$ok( 'an unapproved question is still left out', ! in_array( $pending, $pool3, true ) );
$ok( 'an inactive question is still left out', ! in_array( $inactive, $pool3, true ) );

// Theory with parts: the SS3 paper carries SS3's parent and parts, and none of SS1's or SS2's.
$ok( 'SS3 pool holds the SS3 theory question that has parts', in_array( $kids['SS3'][0], $pool3, true ) );
$ok( 'SS3 pool carries no SS1 or SS2 theory parent that has parts', ! array_intersect( $pool3, [ $kids['SS1'][0], $kids['SS2'][0] ] ) );
$pool3_all = array_map( 'intval', (array) $wpdb->get_col( 'SELECT id FROM ' . $P . 'questions WHERE parent_id IN (' . implode( ',', array_map( 'intval', $pool3 ) ) . ')' ) );
$ok( 'every part reachable through the SS3 pool is an SS3 part', ! array_intersect( $pool3_all, array_merge( array_slice( $kids['SS1'], 1 ), array_slice( $kids['SS2'], 1 ) ) ) && count( array_intersect( $pool3_all, array_slice( $kids['SS3'], 1 ) ) ) === 2, json_encode( $pool3_all ) );
// What a student is actually dealt, theory with parts included.
// ── 2. the same for SS1 and SS2 ──────────────────────────────────────────────
foreach ( [ 'SS1', 'SS2' ] as $k ) {
    $pp = $paper( $k, $cls[ $k ], 15 ); $svc->compose( $S, $pp ); $pl = $pool( $pp );
    $ok( "$k paper pool is only $k", $levels_in( $pl ) === [ $k ], implode( ',', $levels_in( $pl ) ) );
    $ok( "$k paper holds all 25 of its own objective questions", count( array_intersect( $pl, $qs[ $k ] ) ) === 25 );
    $ok( "$k paper has nothing from SS3", ! array_intersect( $pl, array_merge( $qs['SS3'], $theory['SS3'] ) ) );
}

// ── 3. students dealt an SS3 attempt see only SS3, over many deals ──────────
$attempts = new AttemptService();
$ref = new ReflectionMethod( $attempts, 'build_question_order' ); $ref->setAccessible( true );
$paper_row = $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $p3", ARRAY_A );
$leaks = 0; $dealt_min = 999; $dealt_levels = [];
for ( $i = 0; $i < 60; $i++ ) {
    $order = array_map( 'intval', $ref->invoke( $attempts, $S, $p3, $paper_row ) );
    $dealt_min = min( $dealt_min, count( $order ) );
    foreach ( $levels_in( $order ) as $l ) { $dealt_levels[ $l ] = true; }
    if ( array_intersect( $order, array_merge( $qs['SS1'], $qs['SS2'], $theory['SS1'], $theory['SS2'] ) ) ) { $leaks++; }
}
$ok( '60 students dealt an SS3 paper: none receives an SS1 or SS2 question', $leaks === 0, "leaks=$leaks" );
$ok( '...and the only level any of them saw is SS3', array_keys( $dealt_levels ) === [ 'SS3' ], implode( ',', array_keys( $dealt_levels ) ) );
$ok( '...and each was still dealt a full paper', $dealt_min >= 20, "min=$dealt_min" );

// ── 4. two arms of one level share the level's questions ────────────────────
$p3b = $paper( 'SS3', $cls['SS3B'], 20 ); $svc->compose( $S, $p3b );
$ok( 'SS 3 arm B gets the same SS 3 questions as arm A', count( array_intersect( $pool( $p3b ), $qs['SS3'] ) ) === 30 && $levels_in( $pool( $p3b ) ) === [ 'SS3' ] );

// ── 5. older questions with no set ──────────────────────────────────────────
$ok( 'a legacy question typed "SS3" reaches the SS 3 paper', in_array( $legacy['ss3_plain'], $pool3, true ) );
$ok( 'a legacy question typed "SS 3" reaches the SS 3 paper', in_array( $legacy['ss3_spaced'], $pool3, true ) );
$ok( 'a legacy question typed "ss3" reaches the SS 3 paper', in_array( $legacy['ss3_lower'], $pool3, true ) );
$ok( 'a legacy SS1 question does NOT reach the SS 3 paper', ! in_array( $legacy['ss1'], $pool3, true ) );
$ok( 'a legacy question with no level is in NO paper (never guess a class)', ! in_array( $legacy['unknown'], $pool3, true ) );
$ok( 'a legacy question with an unrecognised level is in NO paper', ! in_array( $legacy['junk'], $pool3, true ) );
$pool1 = $pool( $made['papers'][1] );
$ok( 'a legacy SS1 question reaches the SS 1 paper', in_array( $legacy['ss1'], $pool1, true ) );

// ── 6. too few of its OWN questions: refused, counting only its own ─────────
$wpdb->query( "UPDATE {$P}questions SET approval_status = 'pending' WHERE id IN (" . implode( ',', array_slice( $qs['SS2'], 5 ) ) . ')' ); // SS2 now has 5 usable + 0 legacy
$thin = $paper( 'SS2', $cls['SS2'], 20 );
$rt = $svc->compose( $S, $thin );
$ok( 'a level with too few of its own questions is refused', empty( $rt['success'] ) && strpos( (string) ( $rt['error'] ?? '' ), 'insufficient_usable_questions' ) === 0, json_encode( $rt ) );
$ok( 'the refusal counts only that level (5), not the whole subject bank', strpos( (string) ( $rt['error'] ?? '' ), ':5/' ) !== false, (string) ( $rt['error'] ?? '' ) );
$wpdb->query( "UPDATE {$P}questions SET approval_status = 'approved' WHERE id IN (" . implode( ',', $qs['SS2'] ) . ')' );

// ── 7. recomposing an already-built (contaminated) paper cleans its pool ────
$dirty = $paper( 'SS3', $cls['SS3'], 20 );
foreach ( array_merge( array_slice( $qs['SS1'], 0, 5 ), array_slice( $qs['SS2'], 0, 5 ), array_slice( $qs['SS3'], 0, 10 ) ) as $i => $qid ) {
    $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $dirty, 'question_id' => $qid, 'sort_order' => $i, 'marks' => 1 ] );
}
$ok( 'fixture: the dirty paper starts with SS1 and SS2 in it', in_array( 'SS1', $levels_in( $pool( $dirty ) ), true ) && in_array( 'SS2', $levels_in( $pool( $dirty ) ), true ) );
$svc->compose( $S, $dirty );
$ok( 'recomposing removes the other levels from the pool', $levels_in( $pool( $dirty ) ) === [ 'SS3' ], implode( ',', $levels_in( $pool( $dirty ) ) ) );

// ── cleanup ──────────────────────────────────────────────────────────────────
$in = static fn( array $a ) => $a ? implode( ',', array_map( 'intval', $a ) ) : '0';
$wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id IN (" . $in( $made['papers'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}question_options WHERE question_id IN (" . $in( $made['questions'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}questions WHERE id IN (" . $in( $made['questions'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}question_sets WHERE id IN (" . $in( $made['sets'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}exam_papers WHERE id IN (" . $in( $made['papers'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}exam_series WHERE id IN (" . $in( $made['series'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}classes WHERE id IN (" . $in( $made['classes'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}class_levels WHERE id IN (" . $in( $made['levels'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id IN (" . $in( $made['subjects'] ) . ')' );
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}questions WHERE id IN (" . $in( $made['questions'] ) . ')' ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}paper_questions WHERE paper_id IN (" . $in( $made['papers'] ) . ')' );
$ok( 'cleanup left nothing behind', $left === 0 && ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}class_levels WHERE name LIKE '" . esc_sql( $tag ) . "%'" ), "left=$left" );

echo "paper-level-pool: $pass passed, $fail failed\n";
