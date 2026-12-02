<?php
/**
 * EXAMINATION PAPER LIFECYCLE: Unpublished -> Scheduled -> Live -> Closed, and the buttons that belong to each.
 * Run: wp eval-file tools/test-paper-lifecycle.php
 *
 * The state is DERIVED from the stored publication status and the paper clock (opens / closes). Nothing is stored for it and no
 * existing row is rewritten. This suite proves:
 *   - every state, and the transitions as the clock moves;
 *   - the exact buttons for each state and each real role (read from the shipped Capabilities::role_map, not a copy);
 *   - manual Unpublish of a scheduled paper and of a LIVE paper with active attempts, with nothing discarded;
 *   - automatic closure at the closing time, which is not the same thing as unpublishing;
 *   - what students are shown for scheduled, live and closed papers;
 *   - that historical attempts, answers and scores are untouched;
 *   - that it all agrees with the two-clock timing rules.
 *
 * Time is controlled by placing stored timestamps relative to the REAL now, so the production code runs unmodified.
 * Everything made here is marked ZZLC and removed at the end.
 */
use EduCBTPro\Core\Capabilities;
use EduCBTPro\Core\ExamClock;
use EduCBTPro\Services\AttemptService;
use EduCBTPro\Services\ExamPaperService;
use EduCBTPro\Services\PaperLifecycleService as L;
use EduCBTPro\Services\TimetableService;

global $wpdb;
$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
if ( $S <= 0 ) { echo "no school on this site\n"; exit( 1 ); }
$wpdb->suppress_errors( true );
$cl  = $wpdb->get_row( "SELECT id, level_id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
$tag = 'ZZLC' . random_int( 1000, 9999 );
$made = [ 'papers' => [], 'students' => [] ];

$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Civic", 'code' => $tag, 'status' => 'active' ] );
$subj = (int) $wpdb->insert_id;
$ys  = new \EduCBTPro\Services\AcademicYearService();
$ses = (int) ( $ys->current_session( $S )['id'] ?? 0 ); $trm = (int) ( $ys->current_term( $S )['id'] ?? 0 );
$wpdb->insert( "{$P}question_sets", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => $trm, 'subject_id' => $subj, 'level_id' => (int) $cl['level_id'], 'department_id' => 0, 'exam_type' => 'objective', 'status' => 'approved', 'delivery_mode' => 'cbt', 'teacher_id' => 1, 'default_marks' => 1, 'min_required' => 1, 'series_id' => 0 ] );
$setid = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $subj, 'subject' => 'ZZ', 'question_set_id' => $setid, 'question_type' => 'single_choice', 'question_text' => "$tag q", 'marks' => 1, 'status' => 'active', 'approval_status' => 'approved', 'options' => '[]', 'answers' => '[]' ] );
$qid = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $qid, 'option_text' => 'A', 'is_correct' => 1, 'sort_order' => 1 ] ); $optA = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $qid, 'option_text' => 'B', 'is_correct' => 0, 'sort_order' => 2 ] );
$staff = (int) $wpdb->get_var( "SELECT id FROM {$P}staff WHERE school_id = $S LIMIT 1" );

$H = 3600; $MIN = 60; $now = time();
$gmt = static fn( int $t ): string => gmdate( 'Y-m-d H:i:s', $t );

/** A paper placed on the clock. $opens/$closes are seconds from now. $status is the STORED word. */
$paper = static function ( int $opens, ?int $closes, string $status = 'published', array $extra = [] ) use ( $wpdb, $P, $S, $subj, $cl, $gmt, $now, $qid, $staff, &$made ): int {
    $wpdb->insert( "{$P}exam_papers", array_merge( [ 'school_id' => $S, 'subject_id' => $subj, 'class_id' => (int) $cl['id'], 'level_id' => (int) $cl['level_id'],
        'scheduled_at' => $gmt( $now + $opens ), 'closes_at' => $closes === null ? null : $gmt( $now + $closes ),
        'duration_seconds' => 3600, 'question_count' => 1, 'total_marks' => 1, 'status' => $status, 'is_practice' => 0, 'delivery_mode' => 'cbt' ], $extra ) );
    $id = (int) $wpdb->insert_id; $made['papers'][] = $id;
    $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $id, 'question_id' => $qid, 'sort_order' => 1, 'marks' => 1 ] );
    $wpdb->insert( "{$P}paper_invigilators", [ 'school_id' => $S, 'paper_id' => $id, 'staff_id' => $staff, 'assigned_mode' => 'manual' ] );
    return $id;
};
$student = static function () use ( $wpdb, $P, $S, $subj, $tag, &$made ): int {
    static $n = 0; $n++;
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'registration_number' => $tag . $n, 'first_name' => 'Zed', 'last_name' => $tag, 'status' => 'active' ] );
    $id = (int) $wpdb->insert_id; $made['students'][] = $id;
    $wpdb->insert( "{$P}student_subjects", [ 'school_id' => $S, 'student_id' => $id, 'subject_id' => $subj, 'session_id' => 0 ] );
    return $id;
};
$attempt = static function ( int $p, int $stu, int $started_ago, string $status = 'in_progress' ) use ( $wpdb, $P, $S, $gmt, $now ): int {
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $p, 'student_id' => $stu, 'session_token' => bin2hex( random_bytes( 16 ) ),
        'started_at' => $gmt( $now - $started_ago ), 'status' => $status, 'extension_seconds' => 0 ] );
    return (int) $wpdb->insert_id;
};
$row   = static fn( int $p ) => (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $p", ARRAY_A );
$stored = static fn( int $p ) => (string) $wpdb->get_var( "SELECT status FROM {$P}exam_papers WHERE id = $p" );
$astatus = static fn( int $a ) => (string) $wpdb->get_var( "SELECT status FROM {$P}attempts WHERE id = $a" );
$areason = static fn( int $a ) => (string) $wpdb->get_var( "SELECT submit_reason FROM {$P}attempts WHERE id = $a" );
$svc   = new L();
$state = static fn( int $p ) => ( new L() )->state( ( (array) $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . $GLOBALS['wpdb']->prefix . "educbt_exam_papers WHERE id = $p", ARRAY_A ) ) );
$gate  = static fn( int $stu, int $p ) => ( new TimetableService() )->can_open( $S, $stu, $p );

// A person with a given real role, expressed as the capability check the buttons use.
$roles = Capabilities::role_map();
$as = static function ( string $role ) use ( $roles ): callable {
    $caps = $roles[ $role ] ?? [];
    return static fn( string $cap ): bool => in_array( $cap, $caps, true );
};
$acts = static fn( int $p, string $role, int $attempts = 0 ) => ( new L() )->actions( ( (array) $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . $GLOBALS['wpdb']->prefix . "educbt_exam_papers WHERE id = $p", ARRAY_A ) ), $attempts, $as( $role ) );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 1. EVERY LIFECYCLE STATE
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$draft     = $paper( 13 * $H, 19 * $H, 'draft' );
$composed  = $paper( 13 * $H, 19 * $H, 'scheduled' );                // stored 'scheduled' = composed, NOT published
$sched     = $paper( 13 * $H, 19 * $H, 'published' );                // published at 7 PM for tomorrow 8 AM
$live      = $paper( -2 * $H, 4 * $H, 'published' );
$closed_p  = $paper( -8 * $H, -2 * $H, 'published' );                // closing time passed, sweeper has not run yet
$closed_s  = $paper( -8 * $H, -2 * $H, 'closed' );                   // sweeper has run
$legacy    = $paper( -8 * $H, -2 * $H, 'completed' );                // legacy v1 value
$withdrawn = $paper( -2 * $H, 4 * $H, 'closed' );                    // stored closed but its closing time is still ahead: a person withdrew it

$ok( '1. draft is Unpublished', $state( $draft ) === ExamClock::STATE_UNPUBLISHED, $state( $draft ) );
$ok( '1. a composed-but-unpublished paper (stored "scheduled") is Unpublished, NOT Scheduled', $state( $composed ) === ExamClock::STATE_UNPUBLISHED, $state( $composed ) );
$ok( '1. published for tomorrow is Scheduled', $state( $sched ) === ExamClock::STATE_SCHEDULED, $state( $sched ) );
$ok( '1. published and between opening and closing is Live', $state( $live ) === ExamClock::STATE_LIVE, $state( $live ) );
$ok( '1. published and past its closing time is Closed (even before the sweeper has run)', $state( $closed_p ) === ExamClock::STATE_CLOSED, $state( $closed_p ) );
$ok( '1. stored closed and past its closing time is Closed', $state( $closed_s ) === ExamClock::STATE_CLOSED, $state( $closed_s ) );
$ok( '1. legacy "completed" is Closed', $state( $legacy ) === ExamClock::STATE_CLOSED, $state( $legacy ) );
$ok( '1. a withdrawn paper (stored closed, closing time still ahead) is Unpublished, not Closed', $state( $withdrawn ) === ExamClock::STATE_UNPUBLISHED, $state( $withdrawn ) );
$ok( '1. a Closed paper is NOT mistaken for an Unpublished one', $state( $closed_s ) !== ExamClock::STATE_UNPUBLISHED && $state( $closed_p ) !== ExamClock::STATE_UNPUBLISHED );

// no closing time set: the end of the opening day applies (two-clock rule), so the state follows it
$blank_live = $paper( -90, null, 'published' );
$blank_old  = $paper( -50 * $H, null, 'published' );
$ok( '1. no closing time, opened a moment ago: Live (not closed after one student\'s hour)', $state( $blank_live ) === ExamClock::STATE_LIVE, $state( $blank_live ) );
$ok( '1. no closing time, opening day long over: Closed', $state( $blank_old ) === ExamClock::STATE_CLOSED, $state( $blank_old ) );

// the indicator says the state in words
$ok( '1. indicator words: Scheduled / Live / Closed / Unpublished',
    $svc->indicator( 'scheduled' )['label'] === 'Scheduled' && $svc->indicator( 'live' )['label'] === 'Live'
    && $svc->indicator( 'closed' )['label'] === 'Closed' && $svc->indicator( 'unpublished' )['label'] === 'Unpublished' );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 2. TRANSITIONS AS THE CLOCK MOVES (one paper, its timestamps shifted as time would pass)
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$t = $paper( 13 * $H, 19 * $H, 'published' );               // 7 PM the evening before: opens in 13h, closes in 19h
$shift = static function ( int $p, int $opens, int $closes ) use ( $wpdb, $P, $gmt, $now ) { $wpdb->update( "{$P}exam_papers", [ 'scheduled_at' => $gmt( $now + $opens ), 'closes_at' => $gmt( $now + $closes ) ], [ 'id' => $p ] ); };
$seq = [];
foreach ( [ [ '7:00 PM the evening before', 13 * $H, 19 * $H ], [ '7:59:59 AM (1 second early)', 1, 6 * $H + 1 ], [ '8:00:00 AM (opens)', 0, 6 * $H ],
           [ '1:59:59 PM (one second left)', -( 6 * $H - 1 ), 1 ], [ '2:00:00 PM (closes)', -6 * $H, 0 ], [ '2:00:01 PM', -6 * $H - 1, -1 ] ] as [ $label, $o, $c ] ) {
    $shift( $t, $o, $c ); $seq[ $label ] = $state( $t );
}
$ok( '2. 7 PM the evening before: Scheduled', $seq['7:00 PM the evening before'] === 'scheduled', $seq['7:00 PM the evening before'] );
$ok( '2. one second before opening: still Scheduled', $seq['7:59:59 AM (1 second early)'] === 'scheduled', $seq['7:59:59 AM (1 second early)'] );
$ok( '2. at the opening second: Live', $seq['8:00:00 AM (opens)'] === 'live', $seq['8:00:00 AM (opens)'] );
$ok( '2. one second before closing: still Live', $seq['1:59:59 PM (one second left)'] === 'live', $seq['1:59:59 PM (one second left)'] );
$ok( '2. at the closing second: Closed', $seq['2:00:00 PM (closes)'] === 'closed', $seq['2:00:00 PM (closes)'] );
$ok( '2. after closing: Closed', $seq['2:00:01 PM'] === 'closed', $seq['2:00:01 PM'] );
$ok( '2. the transitions needed NO change to the stored publication status', $stored( $t ) === 'published' );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 3. THE RIGHT BUTTONS FOR EACH STATE (the real roles)
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$A = L::class;
$eo = 'educbt_exam_officer';
$has = static fn( array $set, string $a ) => in_array( $a, $set, true );

$a = $acts( $composed, $eo );
$ok( '3. Unpublished: Compose/Recompose, Publish (and Delete while nobody has sat)', $has( $a, L::ACTION_RECOMPOSE ) && $has( $a, L::ACTION_PUBLISH ) && $has( $a, L::ACTION_DELETE ), json_encode( $a ) );
$ok( '3. Unpublished: no Unpublish, no Reschedule, no View progress', ! $has( $a, L::ACTION_UNPUBLISH ) && ! $has( $a, L::ACTION_RESCHEDULE ) && ! $has( $a, L::ACTION_PROGRESS ), json_encode( $a ) );

$a = $acts( $sched, $eo );
$ok( '3. Scheduled: View details, Reschedule, Unpublish', $has( $a, L::ACTION_VIEW ) && $has( $a, L::ACTION_RESCHEDULE ) && $has( $a, L::ACTION_UNPUBLISH ), json_encode( $a ) );
$ok( '3. Scheduled: no Publish (it is already published), no View progress (nobody can be writing)', ! $has( $a, L::ACTION_PUBLISH ) && ! $has( $a, L::ACTION_PROGRESS ), json_encode( $a ) );

$a = $acts( $live, $eo, 3 );
$ok( '3. Live: View details, View progress, Unpublish', $has( $a, L::ACTION_VIEW ) && $has( $a, L::ACTION_PROGRESS ) && $has( $a, L::ACTION_UNPUBLISH ), json_encode( $a ) );
$ok( '3. Live: no Publish, no Delete, no Reschedule while students may be writing', ! $has( $a, L::ACTION_PUBLISH ) && ! $has( $a, L::ACTION_DELETE ) && ! $has( $a, L::ACTION_RESCHEDULE ), json_encode( $a ) );

$a = $acts( $closed_s, $eo, 5 );
$ok( '3. Closed: View details, View attempts', $has( $a, L::ACTION_VIEW ) && $has( $a, L::ACTION_ATTEMPTS ), json_encode( $a ) );
$ok( '3. Closed: no Unpublish (a closed paper is not withdrawn), no Publish, no Republish', ! $has( $a, L::ACTION_UNPUBLISH ) && ! $has( $a, L::ACTION_PUBLISH ), json_encode( $a ) );
$ok( '3. Closed with attempts: no Delete', ! $has( $a, L::ACTION_DELETE ), json_encode( $a ) );

// ROLES: who sees what. Teachers cannot manage papers; they can look at results.
$a = $acts( $sched, 'educbt_teacher' );
$ok( '4. a teacher sees no Reschedule and no Unpublish on a Scheduled paper', ! $has( $a, L::ACTION_RESCHEDULE ) && ! $has( $a, L::ACTION_UNPUBLISH ), json_encode( $a ) );
$a = $acts( $live, 'educbt_teacher' );
$ok( '4. a teacher cannot Unpublish a Live paper, and without the invigilate right sees no View progress', ! $has( $a, L::ACTION_UNPUBLISH ) && ! $has( $a, L::ACTION_PROGRESS ), json_encode( $a ) );
$a = $acts( $closed_s, 'educbt_teacher', 3 );
$ok( '4. a teacher can View attempts on a Closed paper (they hold the view-results right) but not retake it', $has( $a, L::ACTION_ATTEMPTS ) && ! $has( $a, L::ACTION_RETAKE ), json_encode( $a ) );
$a = $acts( $composed, 'educbt_teacher' );
$ok( '4. a teacher cannot Publish or Compose from the office list', ! $has( $a, L::ACTION_PUBLISH ) && ! $has( $a, L::ACTION_RECOMPOSE ), json_encode( $a ) );
foreach ( [ 'educbt_student', 'educbt_guardian' ] as $r ) {
    $none = true;
    foreach ( [ $composed, $sched, $live, $closed_s ] as $pp ) { if ( $acts( $pp, $r ) !== [ L::ACTION_VIEW ] && $acts( $pp, $r ) !== [] ) { $none = false; } }
    $ok( "4. $r gets no management or monitoring buttons on any state", $none, json_encode( [ $acts( $live, $r ), $acts( $closed_s, $r ) ] ) );
}
foreach ( [ 'educbt_vice_principal', 'educbt_principal', 'educbt_platform_admin' ] as $r ) {
    $a = $acts( $live, $r, 2 );
    $ok( "4. $r (manages papers) sees View progress and Unpublish on a Live paper", $has( $a, L::ACTION_PROGRESS ) && $has( $a, L::ACTION_UNPUBLISH ), json_encode( $a ) );
}
$a = $acts( $composed, $eo, 0 ); $b = $acts( $composed, $eo, 4 );
$ok( '3. Delete is offered only while nobody has started (matches what the server enforces)', $has( $a, L::ACTION_DELETE ) && ! $has( $b, L::ACTION_DELETE ) );
$wr = $paper( 13 * $H, 19 * $H, 'draft', [ 'delivery_mode' => 'written' ] );
$ok( '3. a written paper is not offered Compose (it has no question pool)', ! $has( $acts( $wr, $eo ), L::ACTION_RECOMPOSE ) && $has( $acts( $wr, $eo ), L::ACTION_PUBLISH ) );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 4b. TWO VISIBLE BUTTONS: ONE MAIN ACTION AND "MORE"
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$split = static function ( int $p, string $role, int $attempts = 0 ) use ( $acts ) {
    $row = (array) $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . $GLOBALS['wpdb']->prefix . "educbt_exam_papers WHERE id = $p", ARRAY_A );
    $a   = $acts( $p, $role, $attempts );
    return [ ( new L() )->split_actions( $row, $a ), $a ];
};
[ $sp, $all ] = $split( $composed, $eo );
$ok( '4b. Unpublished: the main button is Publish', $sp['primary'] === L::ACTION_PUBLISH, json_encode( $sp ) );
$ok( '4b. Unpublished: Compose/Recompose and Delete are under More', $has( $sp['more'], L::ACTION_RECOMPOSE ) && $has( $sp['more'], L::ACTION_DELETE ) && ! $has( $sp['more'], L::ACTION_PUBLISH ), json_encode( $sp ) );
[ $sp ] = $split( $sched, $eo );
$ok( '4b. Scheduled: the main button is View details (the safe one); Reschedule and Unpublish are under More', $sp['primary'] === L::ACTION_VIEW && $has( $sp['more'], L::ACTION_RESCHEDULE ) && $has( $sp['more'], L::ACTION_UNPUBLISH ), json_encode( $sp ) );
[ $sp ] = $split( $live, $eo, 2 );
$ok( '4b. Live: the main button is View progress; Unpublish is NOT main (it cannot be hit by accident)', $sp['primary'] === L::ACTION_PROGRESS && $has( $sp['more'], L::ACTION_UNPUBLISH ) && $sp['primary'] !== L::ACTION_UNPUBLISH, json_encode( $sp ) );
[ $sp ] = $split( $closed_s, $eo, 3 );
$ok( '4b. Closed: the main button is View attempts; View details is under More', $sp['primary'] === L::ACTION_ATTEMPTS && $has( $sp['more'], L::ACTION_VIEW ), json_encode( $sp ) );
// the two lists are exactly the action set: nothing is added, nothing is lost, nothing is repeated
$exact = true; $why = '';
foreach ( [ $composed, $sched, $live, $closed_s, $closed_p, $withdrawn, $legacy ] as $pp ) {
    foreach ( [ $eo, 'educbt_teacher', 'educbt_vice_principal', 'educbt_student', 'educbt_guardian' ] as $r ) {
        [ $sp, $all ] = $split( $pp, $r, 2 );
        $merged = array_merge( $sp['primary'] === null ? [] : [ $sp['primary'] ], $sp['more'] );
        $a1 = $all; sort( $a1 ); $a2 = $merged; sort( $a2 );
        if ( $a1 !== $a2 || count( $merged ) !== count( array_unique( $merged ) ) ) { $exact = false; $why .= " $pp/$r"; }
    }
}
$ok( '4b. main + More is always exactly the permitted actions (nothing hidden, added or repeated), every state and role', $exact, $why );
// permission fallbacks: the main button is always one the person may actually use
[ $sp ] = $split( $live, 'educbt_teacher', 2 );
$ok( '4b. a teacher on a Live paper (no invigilate right): the main button is View details, never a management action', $sp['primary'] === L::ACTION_VIEW && ! $has( $sp['more'], L::ACTION_UNPUBLISH ), json_encode( $sp ) );
[ $sp ] = $split( $closed_s, 'educbt_teacher', 3 );
$ok( '4b. a teacher on a Closed paper: View attempts is main, no Retake anywhere', $sp['primary'] === L::ACTION_ATTEMPTS && ! $has( $sp['more'], L::ACTION_RETAKE ), json_encode( $sp ) );
[ $sp ] = $split( $composed, 'educbt_teacher' );
$ok( '4b. a teacher on an Unpublished paper has no buttons at all: no main, no More', $sp['primary'] === null && $sp['more'] === [], json_encode( $sp ) );
foreach ( [ 'educbt_student', 'educbt_guardian' ] as $r ) {
    [ $sp ] = $split( $sched, $r );
    $ok( "4b. $r never gets a management action as the main button", ! in_array( $sp['primary'], [ L::ACTION_PUBLISH, L::ACTION_UNPUBLISH, L::ACTION_RESCHEDULE, L::ACTION_DELETE, L::ACTION_RECOMPOSE, L::ACTION_RETAKE ], true ), json_encode( $sp ) );
}
[ $sp ] = $split( $composed, $eo );
$only_unpub = ( new L() )->split_actions( $row( $composed ), [ L::ACTION_DELETE ] );
$ok( '4b. if the preferred action is not permitted, the first permitted one becomes main', $only_unpub['primary'] === L::ACTION_DELETE && $only_unpub['more'] === [] );
$ok( '4b. a paper with no permitted action has no main button', ( new L() )->split_actions( $row( $composed ), [] ) === [ 'primary' => null, 'more' => [] ] );
// the main button is NOT the same thing as the dangerous one in any state, for a manager
$danger_main = false;
foreach ( [ $composed, $sched, $live, $closed_s ] as $pp ) { [ $sp ] = $split( $pp, $eo, 2 ); if ( in_array( $sp['primary'], [ L::ACTION_UNPUBLISH, L::ACTION_DELETE ], true ) ) { $danger_main = true; } }
$ok( '4b. in no state is Unpublish or Delete the main button', ! $danger_main );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 5. MANUAL UNPUBLISH OF A SCHEDULED PAPER
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$sc = $paper( 13 * $H, 19 * $H, 'published' );
$before = $row( $sc );
$pv = $svc->withdrawal_preview( $S, $sc );
$ok( '5. preview of a scheduled paper: no confirmation needed, nobody writing', $pv['needs_confirmation'] === false && $pv['active'] === 0 && $pv['state'] === 'scheduled', json_encode( $pv ) );
$r = $svc->withdraw( $S, $sc, 1, false );
$after = $row( $sc );
$ok( '5. a scheduled paper can be unpublished with one click', ! empty( $r['success'] ) && $r['submitted'] === 0, json_encode( $r ) );
$ok( '5. it is then Unpublished', $state( $sc ) === ExamClock::STATE_UNPUBLISHED, $state( $sc ) );
$ok( '5. its dates are untouched', $after['scheduled_at'] === $before['scheduled_at'] && $after['closes_at'] === $before['closes_at'] && (int) $after['duration_seconds'] === (int) $before['duration_seconds'] );
$ok( '5. students cannot open it', ! $gate( $student(), $sc )['allowed'] );
$pub = ( new ExamPaperService() )->publish( $S, $sc );
$ok( '5. it can be published again, as Scheduled, with the same dates', ! empty( $pub['success'] ) && $state( $sc ) === ExamClock::STATE_SCHEDULED && $row( $sc )['scheduled_at'] === $before['scheduled_at'], json_encode( $pub ) );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 6. MANUAL UNPUBLISH OF A LIVE PAPER WITH ACTIVE ATTEMPTS
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$lv = $paper( -2 * $H, 4 * $H, 'published' );
$s1 = $student(); $s2 = $student(); $s3 = $student();
$a1 = $attempt( $lv, $s1, 20 * $MIN ); $a2 = $attempt( $lv, $s2, 5 * $MIN );
$a3 = $attempt( $lv, $s3, 50 * $MIN, 'graded' );                       // already finished and graded: must not be touched
foreach ( [ $a1, $a2 ] as $aid ) { $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $aid, 'question_id' => $qid, 'option_id' => $optA ] ); }
$wpdb->update( "{$P}attempts", [ 'submitted_at' => $gmt( $now - 100 ), 'raw_score' => 1, 'max_score' => 1, 'percentage' => 100, 'graded_at' => $gmt( $now - 90 ), 'submit_reason' => 'manual' ], [ 'id' => $a3 ] );
$ok( 'setup: the graded attempt really holds its score (so the history checks below protect something)', (float) $wpdb->get_var( "SELECT raw_score FROM {$P}attempts WHERE id = $a3" ) === 1.0 );
$snap_a3 = (array) $wpdb->get_row( "SELECT * FROM {$P}attempts WHERE id = $a3", ARRAY_A );
$ok( 'setup: the snapshot of the graded attempt is a real, non-empty row (a comparison of two empty arrays would prove nothing)', count( $snap_a3 ) > 8 && (float) $snap_a3['raw_score'] === 1.0 );
$snap_dates = $row( $lv );

$pv = $svc->withdrawal_preview( $S, $lv );
$ok( '6. preview: the paper is Live and 2 students are writing', $pv['live'] === true && $pv['active'] === 2 && $pv['needs_confirmation'] === true, json_encode( $pv ) );
$ok( '6. the message names the number of students', strpos( $pv['message'], '2 students are writing' ) !== false, $pv['message'] );
$ok( '6. the message says what will happen: submitted, answers kept, marked as normal', stripos( $pv['message'], 'submitted' ) !== false && stripos( $pv['message'], 'answers are kept' ) !== false && stripos( $pv['message'], 'marked' ) !== false, $pv['message'] );

$r = $svc->withdraw( $S, $lv, 1, false );
$ok( '6. WITHOUT confirmation a live paper is NOT withdrawn', empty( $r['success'] ) && in_array( 'confirmation_required', (array) $r['errors'], true ), json_encode( $r ) );
$ok( '6. ...and nothing changed: still published, both students still writing', $stored( $lv ) === 'published' && $astatus( $a1 ) === 'in_progress' && $astatus( $a2 ) === 'in_progress' );

$r = $svc->withdraw( $S, $lv, 1, true );
$ok( '6. WITH confirmation the live paper is withdrawn', ! empty( $r['success'] ) && $r['submitted'] === 2 && $r['state'] === 'live', json_encode( $r ) );
$ok( '6. it is now Unpublished', $state( $lv ) === ExamClock::STATE_UNPUBLISHED, $state( $lv ) );
$ok( '6. both active sittings were SUBMITTED, not dropped, with the existing "forced" reason', $astatus( $a1 ) === 'submitted' && $astatus( $a2 ) === 'submitted' && $areason( $a1 ) === 'forced' && $areason( $a2 ) === 'forced', $astatus( $a1 ) . '/' . $areason( $a1 ) );
$ok( '6. every saved answer is still there', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempt_answers WHERE attempt_id IN ($a1,$a2)" ) === 2 );
$ok( '6. the finished, graded attempt was not touched at all', (array) $wpdb->get_row( "SELECT * FROM {$P}attempts WHERE id = $a3", ARRAY_A ) === $snap_a3 );
$ok( '6. the paper\'s dates were not changed', $row( $lv )['scheduled_at'] === $snap_dates['scheduled_at'] && $row( $lv )['closes_at'] === $snap_dates['closes_at'] );
$ok( '6. no attempt row was deleted', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE paper_id = $lv" ) === 3 );
$ok( '6. nobody can start it afterwards', ! $gate( $student(), $lv )['allowed'] );
$ok( '6. the sittings show as "Force-submitted" for the office (the reason the Sessions page already labels)', $areason( $a1 ) === AttemptService::REASON_FORCED );
$again = $svc->withdraw( $S, $lv, 1, true );
$ok( '6. withdrawing again is refused and double-submits nothing', empty( $again['success'] ) && in_array( 'not_published', (array) $again['errors'], true ), json_encode( $again ) );

// a one-student wording check and a live paper with nobody writing
$lv1 = $paper( -2 * $H, 4 * $H, 'published' ); $attempt( $lv1, $student(), 3 * $MIN );
$ok( '6. one student writing: the message says "1 student is writing"', strpos( $svc->withdrawal_preview( $S, $lv1 )['message'], '1 student is writing' ) !== false, $svc->withdrawal_preview( $S, $lv1 )['message'] );
$lv0 = $paper( -2 * $H, 4 * $H, 'published' );
$pv0 = $svc->withdrawal_preview( $S, $lv0 );
$ok( '6. a live paper with nobody writing still needs a confirmation (anyone could start)', $pv0['needs_confirmation'] === true && $pv0['active'] === 0, json_encode( $pv0 ) );
$ok( '6. ...and without it, it is refused', empty( $svc->withdraw( $S, $lv0, 1, false )['success'] ) && $stored( $lv0 ) === 'published' );

// the old service entry point cannot be used to bypass the safeguard
$lvx = $paper( -2 * $H, 4 * $H, 'published' ); $ax = $attempt( $lvx, $student(), 4 * $MIN );
$rx = ( new ExamPaperService() )->unpublish( $S, $lvx );
$ok( '6. ExamPaperService::unpublish (the old entry point) also refuses a live paper without confirmation', empty( $rx['success'] ) && $stored( $lvx ) === 'published' && $astatus( $ax ) === 'in_progress', json_encode( $rx ) );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 7. AUTOMATIC CLOSURE IS NOT MANUAL UNPUBLISH
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$auto = $paper( -6 * $H, -30, 'published' );               // closed 30 seconds ago
$aa = $attempt( $auto, $student(), 20 * $MIN );
( new ExamPaperService() )->maybe_auto_close();
( new ExamPaperService() )->close_expired_attempts();
$ok( '7. at the closing time the paper becomes Closed', $state( $auto ) === ExamClock::STATE_CLOSED, $state( $auto ) );
$ok( '7. ...it is NOT Unpublished', $state( $auto ) !== ExamClock::STATE_UNPUBLISHED );
$ok( '7. ...the remaining attempt was auto-submitted with the TIMEOUT reason (not "forced", which means a person did it)', $astatus( $aa ) === 'submitted' && $areason( $aa ) === 'timeout', $astatus( $aa ) . '/' . $areason( $aa ) );
$ok( '7. ...and nobody can start it', ! $gate( $student(), $auto )['allowed'] );
$no = $svc->withdraw( $S, $auto, 1, true );
$ok( '7. a closed paper cannot be "unpublished" (it is not a withdrawal)', empty( $no['success'] ) && in_array( 'already_closed', (array) $no['errors'], true ), json_encode( $no ) );
$ok( '7. manual withdrawal and automatic closure leave DIFFERENT, distinguishable results (Unpublished vs Closed)', $state( $lv ) === 'unpublished' && $state( $auto ) === 'closed' );
$ok( '7. closure leaves the paper in the Closed family and its dates intact', $row( $auto )['scheduled_at'] === $gmt( $now - 6 * $H ) );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 8. WHAT STUDENTS SEE
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$V = $student();
$vs = $paper( 13 * $H, 19 * $H, 'published' );             // scheduled
$vl = $paper( -1 * $H, 5 * $H, 'published' );              // live
$vc = $paper( -9 * $H, -2 * $H, 'closed' );                // closed, sweeper has run
$vp = $paper( -9 * $H, -2 * $H, 'published' );             // closed, sweeper has not run
$vu = $paper( 13 * $H, 19 * $H, 'draft' );                 // unpublished
$vw = $paper( -1 * $H, 5 * $H, 'closed' );                 // withdrawn
$sched_rows = ( new TimetableService() )->schedule_for_student( $S, $V, 100 );
$by = []; foreach ( $sched_rows as $r ) { $by[ (int) $r['id'] ] = $r['lifecycle']; }
$ok( '8. a scheduled paper shows to the student as an upcoming examination', ( $by[ $vs ] ?? '' ) === 'scheduled', json_encode( $by[ $vs ] ?? null ) );
$ok( '8. a live paper shows as available', ( $by[ $vl ] ?? '' ) === 'live', json_encode( $by[ $vl ] ?? null ) );
$ok( '8. a closed paper stays visible, marked Closed', ( $by[ $vc ] ?? '' ) === 'closed' );
$ok( '8. ...also before the sweeper has run', ( $by[ $vp ] ?? '' ) === 'closed' );
$ok( '8. an unpublished paper is NOT shown to students', ! isset( $by[ $vu ] ) );
$ok( '8. a withdrawn paper is NOT shown to students', ! isset( $by[ $vw ] ) );
$up = array_map( static fn( $r ) => (int) $r['id'], ( new TimetableService() )->upcoming_for_student( $S, $V, 50 ) );
$ok( '8. "upcoming" holds the scheduled and live papers and not the closed ones', in_array( $vs, $up, true ) && in_array( $vl, $up, true ) && ! in_array( $vc, $up, true ) && ! in_array( $vp, $up, true ) );
$ac = array_map( static fn( $r ) => (int) $r['id'], ( new TimetableService() )->active_for_student( $S, $V ) );
$ok( '8. "open now" holds the live paper only', in_array( $vl, $ac, true ) && ! in_array( $vs, $ac, true ) && ! in_array( $vc, $ac, true ) );
$ok( '8. the student cannot start the scheduled paper ("too early")', $gate( $V, $vs )['reason'] === 'too_early' );
$ok( '8. the student CAN start the live paper', $gate( $V, $vl )['allowed'] === true, json_encode( $gate( $V, $vl ) ) );
$ok( '8. the student cannot start the closed paper, and is told it is closed', $gate( $V, $vc )['reason'] === 'window_closed' && $gate( $V, $vp )['reason'] === 'window_closed', $gate( $V, $vc )['reason'] . ' / ' . $gate( $V, $vp )['reason'] );
$ok( '8. the student cannot start an unpublished paper', ! $gate( $V, $vu )['allowed'] && $gate( $V, $vu )['reason'] === 'paper_not_published' );
// the office and the student agree on the state of every paper
$agree = true; $why = '';
foreach ( [ $vs, $vl, $vc, $vp ] as $pp ) { if ( ( $by[ $pp ] ?? '' ) !== $state( $pp ) ) { $agree = false; $why .= " $pp:" . ( $by[ $pp ] ?? 'none' ) . '≠' . $state( $pp ); } }
$ok( '8. the office and the student see the SAME state for every released paper', $agree, $why );

// a student who finished keeps their completion status on the closed paper
$vcd = $paper( -9 * $H, -2 * $H, 'closed' );
$vdone = $attempt( $vcd, $V, 9 * $H, 'graded' );
$rows2 = ( new TimetableService() )->schedule_for_student( $S, $V, 100 );
$mine = null; foreach ( $rows2 as $r ) { if ( (int) $r['id'] === $vcd ) { $mine = $r; } }
$ok( '8. a completed attempt keeps its status on the Closed paper', $mine && $mine['lifecycle'] === 'closed' && $mine['attempt_status'] === 'graded', json_encode( $mine ) );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 9. HISTORY IS NEVER DISTURBED
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$hist = $paper( -30 * $H, -20 * $H, 'closed' );
$hs = $student(); $ha = $attempt( $hist, $hs, 29 * $H, 'graded' );
$wpdb->update( "{$P}attempts", [ 'raw_score' => 7.5, 'max_score' => 10, 'percentage' => 75, 'graded_at' => $gmt( $now - 27 * $H ), 'submitted_at' => $gmt( $now - 28 * $H ), 'submit_reason' => 'manual' ], [ 'id' => $ha ] );
$ok( 'setup: the historical attempt really holds its score of 7.5', (float) $wpdb->get_var( "SELECT raw_score FROM {$P}attempts WHERE id = $ha" ) === 7.5 );
$wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $ha, 'question_id' => $qid, 'option_id' => $optA ] );
$h_before = [ (array) $wpdb->get_row( "SELECT * FROM {$P}attempts WHERE id = $ha", ARRAY_A ), (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $hist", ARRAY_A ),
              (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempt_answers WHERE attempt_id = $ha" ) ];
// run every lifecycle path over it
$svc->state( $row( $hist ) ); $svc->actions( $row( $hist ), 1, $as( $eo ) ); $svc->withdrawal_preview( $S, $hist ); $svc->withdraw( $S, $hist, 1, true );
( new ExamPaperService() )->maybe_auto_close(); ( new ExamPaperService() )->close_expired_attempts(); ( new TimetableService() )->schedule_for_student( $S, $hs, 50 );
$h_after = [ (array) $wpdb->get_row( "SELECT * FROM {$P}attempts WHERE id = $ha", ARRAY_A ), (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $hist", ARRAY_A ),
             (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempt_answers WHERE attempt_id = $ha" ) ];
$ok( 'setup: the historical snapshot is a real row holding score 7.5', count( $h_before[0] ) > 8 && (float) $h_before[0]['raw_score'] === 7.5 );
$ok( '9. a closed historical attempt (status, score, reason, times) is byte-for-byte unchanged by every lifecycle path', $h_before[0] === $h_after[0] );
$ok( '9. its paper row is byte-for-byte unchanged (status, dates, duration)', $h_before[1] === $h_after[1] );
$ok( '9. its saved answers are unchanged', $h_before[2] === $h_after[2] );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 10. INTERACTION WITH THE TWO-CLOCK TIMING RULES
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$clock = new ExamClock();
$tc = $paper( -330 * $MIN, 30 * $MIN, 'published' );       // 1:30 PM on an 8:00 to 2:00 paper, 60-minute students
$ts = $student(); $r = ( new AttemptService() )->start( $S, $ts, $tc );
$rem = (int) ( $r['attempt']['timer']['remaining_seconds'] ?? -1 );
$ok( '10. a Live paper still gives a 1:30 PM starter only the 30 minutes left (effective deadline)', abs( $rem - 30 * $MIN ) <= 3, (string) $rem );
$ok( '10. Live status and the effective deadline agree: still Live while that student writes', $state( $tc ) === 'live' );
$tca = (int) ( $r['attempt']['id'] ?? 0 );
$wpdb->update( "{$P}exam_papers", [ 'scheduled_at' => $gmt( $now - 360 * $MIN ), 'closes_at' => $gmt( $now - 2 ) ], [ 'id' => $tc ] );    // 2:00 PM passes
( new ExamPaperService() )->close_expired_attempts(); ( new ExamPaperService() )->maybe_auto_close();
$ok( '10. when 2:00 PM passes the paper is Closed and the 1:30 PM starter is force-submitted at that moment', $state( $tc ) === 'closed' && $astatus( $tca ) === 'submitted', $state( $tc ) . '/' . $astatus( $tca ) );
$ok( '10. ...with the automatic (timeout) reason, never the manual-withdrawal one', $areason( $tca ) === 'timeout', $areason( $tca ) );
// publishing ahead never starts the availability clock early
$pa = $paper( 13 * $H, 19 * $H, 'scheduled' ); $b4 = $row( $pa );
( new ExamPaperService() )->publish( $S, $pa );
$ok( '10. publishing ahead: it becomes Scheduled, not Live, and its dates do not move', $state( $pa ) === 'scheduled' && $row( $pa )['scheduled_at'] === $b4['scheduled_at'] && $row( $pa )['closes_at'] === $b4['closes_at'], $state( $pa ) );
// recompose of a live paper must keep it Live
$rc = $paper( -2 * $H, 4 * $H, 'published' ); $rca = $attempt( $rc, $student(), 10 * $MIN );
$rr = ( new ExamPaperService() )->compose( $S, $rc );
$ok( '10. Recompose of a Live paper keeps it Live and does not interrupt the student', $state( $rc ) === 'live' && $astatus( $rca ) === 'in_progress', $state( $rc ) . '/' . json_encode( $rr ) );
// a reopened sitting can never outlive the paper
$ro = $paper( -330 * $MIN, 20 * $MIN, 'published' ); $roa = $attempt( $ro, $student(), 25 * $MIN );
( new AttemptService() )->close( $S, $roa, AttemptService::REASON_FORCED );
$re = ( new \EduCBTPro\Services\InvigilatorService() )->reopen( $S, $roa, 1, 'closed in error' );
$ok( '10. an attempt closed in error can be reopened while the paper is still open', ! empty( $re['success'] ) && $astatus( $roa ) === 'in_progress', json_encode( $re ) );
$ro2 = $paper( -330 * $MIN, -60, 'published' ); $roa2 = $attempt( $ro2, $student(), 25 * $MIN );
( new AttemptService() )->close( $S, $roa2, AttemptService::REASON_FORCED );
$re2 = ( new \EduCBTPro\Services\InvigilatorService() )->reopen( $S, $roa2, 1, 'closed in error' );
$ok( '10. ...but NOT after the paper has closed (a sitting cannot outlive the paper)', empty( $re2['success'] ) && $astatus( $roa2 ) === 'submitted', json_encode( $re2 ) );

// ── clean up ───────────────────────────────────────────────────────────────────────────────────────────────────────
$pin = implode( ',', array_map( 'intval', $made['papers'] ) );
$sin = implode( ',', array_map( 'intval', $made['students'] ) );
$allatt = (array) $wpdb->get_col( "SELECT id FROM {$P}attempts WHERE paper_id IN ($pin)" );
if ( $allatt ) { $x = implode( ',', array_map( 'intval', $allatt ) ); $wpdb->query( "DELETE FROM {$P}attempt_answers WHERE attempt_id IN ($x)" ); $wpdb->query( "DELETE FROM {$P}attempt_events WHERE attempt_id IN ($x)" ); }
$wpdb->query( "DELETE FROM {$P}attempts WHERE paper_id IN ($pin)" );
$wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id IN ($pin)" );
$wpdb->query( "DELETE FROM {$P}paper_invigilators WHERE paper_id IN ($pin)" );
$wpdb->query( "DELETE FROM {$P}exam_papers WHERE id IN ($pin)" );
$wpdb->query( "DELETE FROM {$P}student_subjects WHERE student_id IN ($sin)" );
$wpdb->query( "DELETE FROM {$P}students WHERE id IN ($sin)" );
$wpdb->query( "DELETE FROM {$P}question_options WHERE question_id = $qid" );
$wpdb->query( "DELETE FROM {$P}questions WHERE id = $qid" );
$wpdb->query( "DELETE FROM {$P}question_sets WHERE id = $setid" );
$wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id = $subj" );

echo "paper-lifecycle: $pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
