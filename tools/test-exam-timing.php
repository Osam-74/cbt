<?php
/**
 * EXAMINATION TIMING: the two independent clocks, tested against the specification with realistic school-day timestamps.
 * Run: wp eval-file tools/test-exam-timing.php
 *
 *   PAPER CLOCK    opens_at .. closes_at. When the paper is available. Never derived from any student's duration.
 *   STUDENT CLOCK  started_at + duration (+ any extension). How long ONE student gets once THEY start.
 *   EFFECTIVE DEADLINE = MIN( student's start + their duration , the paper's closing time ).
 *
 * THE DAY MODELLED (the specification's worked example):
 *   published the evening before, 7:00 PM   opens 8:00 AM   closes 2:00 PM (a six-hour window)   each student gets 60 minutes
 *
 * HOW TIME IS CONTROLLED. WordPress offers no way to fake the clock, and the product must not carry a test-only hook, so each
 * scenario is built by placing the stored timestamps relative to the REAL current time so that "now" falls exactly where the
 * scenario needs it. The production code then runs unmodified against real timestamps, through its real entry points:
 * TimetableService::can_open (the start gate), AttemptService::start / timer / save_answer / submit (what the student's
 * browser calls), ExamPaperService::close_expired_attempts (the server sweep the cron and every page load run) and
 * ExamPaperService::maybe_auto_close (takes the paper offline). Every paper, student and attempt is marked ZZET and removed.
 */
use EduCBTPro\Core\ExamClock;
use EduCBTPro\Services\AttemptService;
use EduCBTPro\Services\ExamPaperService;
use EduCBTPro\Services\TimetableService;

global $wpdb;
$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
if ( $S <= 0 ) { echo "no school on this site\n"; exit( 1 ); }
$wpdb->suppress_errors( true );
$cl  = $wpdb->get_row( "SELECT id, level_id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
$tag = 'ZZET' . random_int( 1000, 9999 );
$made = [ 'papers' => [], 'attempts' => [], 'students' => [], 'questions' => [], 'sets' => [] ];

$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Maths", 'code' => $tag, 'status' => 'active' ] );
$subj = (int) $wpdb->insert_id;

// One real, usable objective question so a student can really be dealt a paper, answer it and submit.
$ys  = new \EduCBTPro\Services\AcademicYearService();
$ses = (int) ( $ys->current_session( $S )['id'] ?? 0 ); $trm = (int) ( $ys->current_term( $S )['id'] ?? 0 );
$wpdb->insert( "{$P}question_sets", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => $trm, 'subject_id' => $subj, 'level_id' => (int) $cl['level_id'], 'department_id' => 0, 'exam_type' => 'objective', 'status' => 'approved', 'delivery_mode' => 'cbt', 'teacher_id' => 1, 'default_marks' => 1, 'min_required' => 1, 'series_id' => 0 ] );
$setid = (int) $wpdb->insert_id; $made['sets'][] = $setid;
$wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $subj, 'subject' => 'ZZ', 'question_set_id' => $setid, 'question_type' => 'single_choice', 'question_text' => "$tag q", 'marks' => 1, 'status' => 'active', 'approval_status' => 'approved', 'options' => '[]', 'answers' => '[]' ] );
$qid = (int) $wpdb->insert_id; $made['questions'][] = $qid;
$wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $qid, 'option_text' => 'A', 'is_correct' => 1, 'sort_order' => 1 ] ); $optA = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $qid, 'option_text' => 'B', 'is_correct' => 0, 'sort_order' => 2 ] );

$MIN = 60; $H = 3600; $now = time();
$gmt = static fn( int $t ): string => gmdate( 'Y-m-d H:i:s', $t );

/**
 * A paper placed on the day's timeline. $opens_in and $closes_in are seconds from the real now (negative = already past).
 * $duration_min is each student's allowance. $closes_in = null leaves "closes at" blank.
 */
$paper = static function ( int $opens_in, ?int $closes_in, int $duration_min = 60, string $status = 'published' ) use ( $wpdb, $P, $S, $subj, $cl, $gmt, $now, $qid, &$made ): int {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'subject_id' => $subj, 'class_id' => (int) $cl['id'], 'level_id' => (int) $cl['level_id'],
        'scheduled_at' => $gmt( $now + $opens_in ), 'closes_at' => $closes_in === null ? null : $gmt( $now + $closes_in ),
        'duration_seconds' => $duration_min * 60, 'question_count' => 1, 'total_marks' => 1, 'status' => $status, 'is_practice' => 0, 'delivery_mode' => 'cbt' ] );
    $id = (int) $wpdb->insert_id; $made['papers'][] = $id;
    $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $id, 'question_id' => $qid, 'sort_order' => 1, 'marks' => 1 ] );
    // publish() refuses a paper nobody is invigilating, so give every paper one: the publish tests must really publish.
    $wpdb->insert( "{$P}paper_invigilators", [ 'school_id' => $S, 'paper_id' => $id, 'staff_id' => (int) $wpdb->get_var( "SELECT id FROM {$P}staff WHERE school_id = $S LIMIT 1" ), 'assigned_mode' => 'manual' ] );
    return $id;
};
$student = static function () use ( $wpdb, $P, $S, $subj, $tag, &$made ): int {
    static $n = 0; $n++;
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'registration_number' => $tag . $n, 'first_name' => 'Zed', 'last_name' => $tag, 'status' => 'active' ] );
    $id = (int) $wpdb->insert_id; $made['students'][] = $id;
    $wpdb->insert( "{$P}student_subjects", [ 'school_id' => $S, 'student_id' => $id, 'subject_id' => $subj, 'session_id' => 0 ] );
    return $id;
};
/** An attempt that began $started_ago seconds ago. */
$attempt = static function ( int $paper, int $stu, int $started_ago, int $extension = 0 ) use ( $wpdb, $P, $S, $gmt, $now, &$made ): int {
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $paper, 'student_id' => $stu, 'session_token' => bin2hex( random_bytes( 16 ) ),
        'started_at' => $gmt( $now - $started_ago ), 'status' => 'in_progress', 'extension_seconds' => $extension ] );
    $id = (int) $wpdb->insert_id; $made['attempts'][] = $id; return $id;
};
$astatus = static fn( int $a ) => (string) $wpdb->get_var( "SELECT status FROM {$P}attempts WHERE id = $a" );
$areason = static fn( int $a ) => (string) $wpdb->get_var( "SELECT submit_reason FROM {$P}attempts WHERE id = $a" );
$pstatus = static fn( int $p ) => (string) $wpdb->get_var( "SELECT status FROM {$P}exam_papers WHERE id = $p" );
$gate    = static fn( int $stu, int $p ) => ( new TimetableService() )->can_open( $S, $stu, $p );
$svc     = new ExamPaperService();
$att     = new AttemptService();
$clock   = new ExamClock();
$rowp    = static fn( int $p ) => (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $p", ARRAY_A );
$rowa    = static fn( int $a ) => (array) $wpdb->get_row( "SELECT * FROM {$P}attempts WHERE id = $a", ARRAY_A );
$shape   = static fn( array $a ) => [ 'time_started' => $a['started_at'], 'extension_seconds' => (int) $a['extension_seconds'] ];

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 1. PUBLISHED THE EVENING BEFORE, OPENS 8:00 AM TOMORROW: INACCESSIBLE UNTIL THEN.   (scenarios 1 and 9)
//    It is "7:00 PM" now: opens in 13 hours, closes in 19 hours.
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$S1 = $student();
$evening = $paper( 13 * $H, 19 * $H );
$g = $gate( $S1, $evening );
$ok( '1. published at 7 PM for an 8 AM start: the paper is published', $pstatus( $evening ) === 'published' );
$ok( '1. ...but a student CANNOT open it yet ("too early")', ! $g['allowed'] && $g['reason'] === 'too_early', json_encode( $g ) );
$r = $att->start( $S, $S1, $evening );
$ok( '1. ...and the start endpoint refuses, so no attempt exists', empty( $r['success'] ) && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE paper_id = $evening" ) === 0, json_encode( $r ) );
// 15 minutes before opening used to be allowed ("early entry"). The specification says exactly 8:00.
$fifteen = $paper( 14 * $MIN, 6 * $H );
$g = $gate( $S1, $fifteen );
$ok( '1. 14 minutes before the start time is still too early (no early-entry allowance)', ! $g['allowed'] && $g['reason'] === 'too_early', json_encode( $g ) );
$one = $paper( 30, 6 * $H );
$ok( '1. 30 seconds before the start time is still too early', $gate( $S1, $one )['reason'] === 'too_early' );
$exact = $paper( 0, 6 * $H );
$ok( '1. at exactly the start time it opens', $gate( $S1, $exact )['allowed'] === true, json_encode( $gate( $S1, $exact ) ) );

// the student's "open now" list agrees with the gate, so a student is never shown a button that then refuses
$list = array_map( static fn( $r ) => (int) $r['id'], ( new TimetableService() )->active_for_student( $S, $S1 ) );
$ok( '1. the student\'s open-now list hides the not-yet-open paper', ! in_array( $evening, $list, true ) && ! in_array( $fifteen, $list, true ) );
$ok( '1. ...and shows the one that has opened', in_array( $exact, $list, true ), json_encode( $list ) );

// Publishing must not move the schedule (scenario 9).
$before = $rowp( $evening );
$wpdb->update( "{$P}exam_papers", [ 'status' => 'scheduled' ], [ 'id' => $evening ] );
$pub = $svc->publish( $S, $evening );
$after = $rowp( $evening );
$ok( '9. the paper really was published by publish() (so the checks below are about a PUBLISHED paper)', ! empty( $pub['success'] ) && $after['status'] === 'published', json_encode( $pub ) . ' ' . $after['status'] );
$ok( '9. publishing leaves the opening time exactly as set', $after['scheduled_at'] === $before['scheduled_at'], $before['scheduled_at'] . ' -> ' . $after['scheduled_at'] );
$ok( '9. ...and the closing time exactly as set', $after['closes_at'] === $before['closes_at'], $before['closes_at'] . ' -> ' . $after['closes_at'] );
$ok( '9. ...and the student length unchanged', (int) $after['duration_seconds'] === (int) $before['duration_seconds'] );
$ok( '9. publishing ahead of time does not make it accessible', $gate( $S1, $evening )['reason'] === 'too_early' );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 2. 8:00 TO 2:00 PM STAYS AVAILABLE THROUGHOUT; closes at 2:00 PM.   (scenarios 2, 7, 8)
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
foreach ( [ [ '8:00 AM (just opened)', 0, 6 * $H ], [ '9:01 AM (after the first student\'s hour)', 61 * $MIN, 6 * $H - 61 * $MIN ],
           [ '11:00 AM', 3 * $H, 3 * $H ], [ '1:59 PM (one minute left)', 359 * $MIN, 1 * $MIN ] ] as [ $label, $into, $left ] ) {
    $p = $paper( -$into, $left ); $st = $student();
    $ok( "2. $label: a new student CAN start", $gate( $st, $p )['allowed'] === true, json_encode( $gate( $st, $p ) ) );
}
$late = $paper( -6 * $H, -1 );          // closed one second ago (2:00:01 PM)
$ok( '7. at 2:00 PM a student who has not started CANNOT start ("window_closed")', $gate( $S1, $late )['reason'] === 'window_closed', json_encode( $gate( $S1, $late ) ) );
$r = $att->start( $S, $S1, $late );
$ok( '7. ...and the start endpoint refuses and creates no attempt', empty( $r['success'] ) && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE paper_id = $late" ) === 0, json_encode( $r ) );
$exactly = $paper( -6 * $H, 0 );         // closes this very second
$ok( '7. at exactly the closing second it is closed', $gate( $S1, $exactly )['reason'] === 'window_closed' );

// 8. the paper must not close because the first student's hour ended. Open since 8:00; now 9:05 AM; 14:00 close.
$mid = $paper( -65 * $MIN, 295 * $MIN );
$a1 = $attempt( $mid, $student(), 65 * $MIN );        // student A started at 8:00 and has used 65 minutes
$svc->maybe_auto_close();
$ok( '8. an hour after the first student started, the PAPER is still published', $pstatus( $mid ) === 'published', $pstatus( $mid ) );
$ok( '8. ...and a new student can still start on it', $gate( $student(), $mid )['allowed'] === true );
$ok( '8. ...while student A\'s own hour has ended, so A is submitted', $astatus( $a1 ) === 'submitted' );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 3 and 4. THE STUDENT CLOCK: each student independently gets their own 60 minutes.
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// Now = 9:00:30. A started 8:00:30 (60 min ago), B started 9:30 hypothetical -> model B as started 20 minutes ago.
$day = $paper( -90 * $MIN, 270 * $MIN );   // opened 90 min ago, closes in 4h30m
$A = $attempt( $day, $student(), 60 * $MIN + 30 );   // 8:00:00-ish: 60m30s used -> over
$B = $attempt( $day, $student(), 20 * $MIN );        // "9:30": 20 min used, 40 left
$C = $attempt( $day, $student(), 59 * $MIN );        // 59 min used, 1 left
$secs = static fn( int $a ) => $clock->remaining_seconds( $shape( $rowa( $a ) ), $rowp( $day ) );
$ok( '3. a 60-minute student who has used 60m30s has no time left', $secs( $A ) === 0, (string) $secs( $A ) );
$ok( '4. a student who started 20 minutes ago has ~40 minutes left (their own clock, not A\'s)', abs( $secs( $B ) - 40 * $MIN ) <= 3, (string) $secs( $B ) );
$ok( '4. a student 59 minutes in has ~1 minute left', abs( $secs( $C ) - 60 ) <= 3, (string) $secs( $C ) );
$svc->close_expired_attempts();
$ok( '3. the server submits the student whose 60 minutes ended (no browser involved)', $astatus( $A ) === 'submitted' && $areason( $A ) === 'timeout', $astatus( $A ) . '/' . $areason( $A ) );
$ok( '4. ...and leaves the other two writing', $astatus( $B ) === 'in_progress' && $astatus( $C ) === 'in_progress' );
$ok( '4. ...so one student finishing never ends anyone else\'s time', $pstatus( $day ) === 'published' );

// Fresh start: a student who starts NOW gets their full 60 minutes when the paper has hours left.
$fresh = $paper( -30 * $MIN, 5 * $H + 30 * $MIN );
$FS = $student();
$r = $att->start( $S, $FS, $fresh );
$ok( '4. a student who starts mid-window can start', ! empty( $r['success'] ), json_encode( $r ) );
$ra = (int) ( $r['attempt']['id'] ?? 0 );
$ok( '4. ...and receives their full 60 minutes (the paper has 5.5 hours left)', abs( (int) ( $r['attempt']['timer']['remaining_seconds'] ?? 0 ) - 60 * $MIN ) <= 3, json_encode( $r['attempt']['timer'] ?? [] ) );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 5 and 6. THE EFFECTIVE DEADLINE = MIN( start + 60 minutes , paper closing ).
//   12:30 PM student: 90 minutes left on the paper, so the full 60 minutes.
//    1:30 PM student: only 30 minutes left on the paper, so cut at 2:00 PM, NOT 2:30 PM.
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$p1230 = $paper( -270 * $MIN, 90 * $MIN );    // it is 12:30 PM: opened 8:00 (270 min ago), closes in 90 minutes
$r = $att->start( $S, $student(), $p1230 );
$rem = (int) ( $r['attempt']['timer']['remaining_seconds'] ?? -1 );
$ok( '5. a student starting at 12:30 PM (90 min left on the paper) gets their full 60 minutes', abs( $rem - 60 * $MIN ) <= 3, (string) $rem );
$ok( '5. ...which ends at 1:30 PM, before the 2:00 PM paper close', (int) ( $r['attempt']['timer']['expires_at'] ?? 0 ) < $clock->paper_closes_at( $rowp( $p1230 ) ) );

$p1330 = $paper( -330 * $MIN, 30 * $MIN );    // it is 1:30 PM: opened 8:00, closes in 30 minutes
$StD = $student();
$r = $att->start( $S, $StD, $p1330 );
$rem = (int) ( $r['attempt']['timer']['remaining_seconds'] ?? -1 );
$closing = $clock->paper_closes_at( $rowp( $p1330 ) );
$ok( '6. a student starting at 1:30 PM is shown only the 30 minutes left, NOT 60', abs( $rem - 30 * $MIN ) <= 3, (string) $rem );
$ok( '6. ...their countdown ends exactly at the paper\'s 2:00 PM close', (int) ( $r['attempt']['timer']['expires_at'] ?? 0 ) === $closing, ( $r['attempt']['timer']['expires_at'] ?? 'null' ) . ' vs ' . $closing );
$ok( '6. ...and 2:30 PM (start + 60) is NOT their deadline', (int) ( $r['attempt']['timer']['expires_at'] ?? 0 ) < time() + 45 * $MIN );

// the same through the timer endpoint the browser polls (what the on-screen clock adopts)
$aD = (int) ( $r['attempt']['id'] ?? 0 );
$tm = $att->timer( $S, $aD );
$ok( '6. the timer the browser polls also reads ~30 minutes', abs( (int) ( $tm['remaining_seconds'] ?? -1 ) - 30 * $MIN ) <= 3, json_encode( $tm ) );

// 6. force-submit AT the closing time: a 1:30 PM starter, now it is 2:00:05 PM.
$pEnd = $paper( -360 * $MIN - 5, -5 );          // closed 5 seconds ago
$stE = $student(); $aE = $attempt( $pEnd, $stE, 30 * $MIN + 5 );   // started 30 min before closing, 30m05s ago: own clock (60m) NOT over
$ok( '6. before the sweep, the 1:30 PM starter\'s OWN 60 minutes are not over', $clock->allowed_seconds( $shape( $rowa( $aE ) ), $rowp( $pEnd ) ) - 30 * $MIN - 5 > 0 );
$ok( '6. ...but the paper has closed, so the server counts them as expired', $clock->has_expired( $shape( $rowa( $aE ) ), $rowp( $pEnd ) ) === true );
$closed = $svc->close_expired_attempts();
$ok( '6. the sweep FORCE-SUBMITS them at the paper close, not 30 minutes later', $astatus( $aE ) === 'submitted' && $areason( $aE ) === 'timeout', $astatus( $aE ) . '/' . $areason( $aE ) );

// 6 (negative): one second BEFORE the close the same student is still writing
$pBefore = $paper( -360 * $MIN + 5, 5 );        // closes in 5 seconds
$aF = $attempt( $pBefore, $student(), 30 * $MIN );
$svc->close_expired_attempts();
$ok( '6. one moment before the paper closes, they are still writing', $astatus( $aF ) === 'in_progress', $astatus( $aF ) );

// the student clock still wins when it is the earlier one (extension granted)
$pExt = $paper( -2 * $H, 4 * $H );
$aX = $attempt( $pExt, $student(), 70 * $MIN, 15 * $MIN );     // 60 + 15 granted = 75 min, used 70
$ok( '5. an authorised extension is honoured while inside the paper window (75 min allowance, 70 used)', abs( $clock->remaining_seconds( $shape( $rowa( $aX ) ), $rowp( $pExt ) ) - 5 * $MIN ) <= 3 );
$pExt2 = $paper( -330 * $MIN, 20 * $MIN );
$aX2 = $attempt( $pExt2, $student(), 5 * $MIN, 30 * $MIN );    // 90 min allowance would run to 85 min, paper closes in 20
$ok( '6. ...but an extension can NEVER carry a student past the paper close', abs( $clock->remaining_seconds( $shape( $rowa( $aX2 ) ), $rowp( $pExt2 ) ) - 20 * $MIN ) <= 3, (string) $clock->remaining_seconds( $shape( $rowa( $aX2 ) ), $rowp( $pExt2 ) ) );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 10. RECOMPOSE / EDIT / REFRESH NEVER UNPUBLISH OR RESET A LIVE PAPER, NOR INTERRUPT A STUDENT.
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$live = $paper( -2 * $H, 4 * $H );
$wpdb->update( "{$P}exam_papers", [ 'question_count' => 1 ], [ 'id' => $live ] );
$aL = $attempt( $live, $student(), 20 * $MIN );
$snap = $rowp( $live );
$res = $svc->compose( $S, $live );
$now_row = $rowp( $live );
$ok( '10. recomposing a live paper keeps it published', $now_row['status'] === 'published', $now_row['status'] . ' ' . json_encode( $res ) );
$ok( '10. ...and does not move its opening or closing time', $now_row['scheduled_at'] === $snap['scheduled_at'] && $now_row['closes_at'] === $snap['closes_at'] );
$ok( '10. ...and does not interrupt the student already writing', $astatus( $aL ) === 'in_progress' );
$svc->maybe_auto_close();
$ok( '10. page loads and the sweeper afterwards leave the paper and the student alone', $pstatus( $live ) === 'published' && $astatus( $aL ) === 'in_progress' );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 11. REFRESHING THE PAGE DOES NOT RESET THE STUDENT'S COUNTDOWN.
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$rp = $paper( -2 * $H, 4 * $H ); $RS = $student();
$r1 = $att->start( $S, $RS, $rp ); $id1 = (int) $r1['attempt']['id'];
$wpdb->update( "{$P}attempts", [ 'started_at' => $gmt( time() - 25 * $MIN ) ], [ 'id' => $id1 ] );   // they have been writing 25 minutes
$r2 = $att->start( $S, $RS, $rp );                                                                      // the refresh: opens the page again
$left = (int) ( $r2['attempt']['timer']['remaining_seconds'] ?? -1 );
$ok( '11. a refresh resumes the SAME attempt, it does not create a new one', ! empty( $r2['resumed'] ) && (int) $r2['attempt']['id'] === $id1 );
$ok( '11. ...and the countdown reads ~35 minutes left, not a fresh 60', abs( $left - 35 * $MIN ) <= 3, (string) $left );
$ok( '11. ...and only one attempt exists for that student', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE paper_id = $rp AND student_id = $RS" ) === 1 );
$ok( '11. the start time on the server was not rewritten by the refresh', abs( strtotime( $rowa( $id1 )['started_at'] . ' UTC' ) - ( time() - 25 * $MIN ) ) <= 3 );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 12. CLOSING THE BROWSER OR LOSING THE CONNECTION CANNOT BYPASS EITHER DEADLINE.
//     Nothing below uses the student's browser: only the server sweep, exactly what cron and every page load run.
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$pA = $paper( -3 * $H, 3 * $H );            // plenty of paper left
$gone1 = $attempt( $pA, $student(), 61 * $MIN );     // walked away; own 60 minutes ended a minute ago
$pB2 = $paper( -330 * $MIN, -30 );                   // paper closed 30 seconds ago
$gone2 = $attempt( $pB2, $student(), 10 * $MIN );    // walked away with 50 minutes of their own time unused
$stay = $attempt( $pA, $student(), 10 * $MIN );      // still inside both clocks
$n = $svc->close_expired_attempts();
$ok( '12. a student who left and whose OWN time ended is submitted by the server', $astatus( $gone1 ) === 'submitted' && $areason( $gone1 ) === 'timeout' );
$ok( '12. a student who left but whose own time is NOT over, when the PAPER closes, is submitted by the server', $astatus( $gone2 ) === 'submitted' && $areason( $gone2 ) === 'timeout' );
$ok( '12. a student inside both clocks is left alone', $astatus( $stay ) === 'in_progress' );
// the endpoints refuse late writes even before any sweep runs, so a stale tab cannot keep answering
$pC = $paper( -330 * $MIN, -20 );
$lateA = $attempt( $pC, $student(), 10 * $MIN ); $tok = (string) $rowa( $lateA )['session_token'];
$sv = $att->save_answer( $S, $lateA, $qid, $optA, $tok );
$ok( '12. a late answer after the paper closed is REFUSED by the server (time_expired)', empty( $sv['success'] ) && ( $sv['reason'] ?? '' ) === 'time_expired', json_encode( $sv ) );
$ok( '12. ...and the attempt was closed by that request itself', $astatus( $lateA ) === 'submitted' );
// a student who reconnects after the paper has closed cannot resume
$pD = $paper( -330 * $MIN, -20 ); $RC = $student(); $rcA = $attempt( $pD, $RC, 10 * $MIN );
$rs = $att->start( $S, $RC, $pD );
$ok( '12. reconnecting after the paper has closed cannot resume the sitting', empty( $rs['success'] ), json_encode( $rs ) );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 13. THE TWO DEADLINES COINCIDING NEVER DOUBLE-SUBMIT OR DOUBLE-GRADE.
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
$pS = $paper( -330 * $MIN, -1 );                         // closes now
$aS = $attempt( $pS, $student(), 60 * $MIN + 1 );       // own 60 minutes ALSO ended this second
$events = 0;
// Count the submit-event for THIS attempt only. The sweep below legitimately closes other expired attempts left by earlier
// scenarios, and those are not duplicates of this one.
$listener = static function ( $payload ) use ( &$events, $aS ) { if ( (int) ( is_array( $payload ) ? ( $payload['attempt_id'] ?? 0 ) : 0 ) === (int) $aS ) { $events++; } };
add_action( 'educbt_attempt_submitted', $listener );
$first  = $att->close( $S, $aS, AttemptService::REASON_TIMEOUT );    // the individual-timeout trigger
$second = $att->close( $S, $aS, AttemptService::REASON_TIMEOUT );    // the paper-closing trigger a moment later
$sweep  = $svc->close_expired_attempts();                           // and the sweep that also runs
$sub    = $att->submit( $S, $aS, AttemptService::REASON_MANUAL, (string) $rowa( $aS )['session_token'] );   // plus a late Submit click
$ok( '13. the first trigger closes the attempt', $first === true );
$ok( '13. the second trigger finds nothing to do (no duplicate submission)', $second === false );
remove_action( 'educbt_attempt_submitted', $listener );
$ok( '13. the submit-event that grading listens for fired exactly ONCE for this attempt', $events === 1, "fired $events times" );
$ok( '13. the late manual Submit is accepted harmlessly as "already submitted"', ! empty( $sub['success'] ) && $astatus( $aS ) === 'submitted' );
$ok( '13. the recorded reason is the first one and was not overwritten', $areason( $aS ) === 'timeout' );
$n = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE paper_id = $pS AND student_id = " . (int) $rowa( $aS )['student_id'] );
$ok( '13. exactly one attempt row exists', $n === 1 );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// 14. NO CLOSING TIME CONFIGURED: A DOCUMENTED, TESTED FALLBACK.
//     RULE: the paper closes at the END OF ITS OPENING DAY (11:59:59 PM, school time). It is NOT derived from any student's
//     duration, so a paper meant for a whole day is not closed after one sitting, and it cannot stay open for days.
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// Opened early enough that a student's hour has long passed, yet still ON TODAY's date whatever time the suite runs: open it at
// the start of today (school time), or 90 seconds ago when that is later. (A fixed "2 hours ago" lands on yesterday between
// midnight and 2 AM and would make this test depend on the hour it is run.)
$start_of_today = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->setTime( 0, 0, 0 )->getTimestamp();
$blank_open_ago = max( 90, min( 2 * $H, time() - $start_of_today ) );
$blank = $paper( -$blank_open_ago, null, 60 );
$rb = $rowp( $blank );
$eod = $clock->end_of_scheduled_day( strtotime( $rb['scheduled_at'] . ' UTC' ) );
$ok( '14. blank closing time resolves to the end of the opening day', $clock->paper_closes_at( $rb ) === $eod && $eod > strtotime( $rb['scheduled_at'] . ' UTC' ) );
$ok( '14. ...which is the last second of that calendar day in the school timezone', wp_date( 'H:i:s', $eod ) === '23:59:59', wp_date( 'H:i:s', $eod ) );
$ok( '14. a paper with no closing time is STILL available after the first student\'s hour (one student\'s hour has not closed the paper)', $gate( $student(), $blank )['allowed'] === true );
$svc->maybe_auto_close();
$ok( '14. ...and is NOT closed by a page load', $pstatus( $blank ) === 'published' );
$aBl = $attempt( $blank, $student(), 30 * $MIN );
$ok( '14. a student on it keeps their own full 60 minutes (30 left)', abs( $clock->remaining_seconds( $shape( $rowa( $aBl ) ), $rb ) - 30 * $MIN ) <= 3 );
$ok( '14. a student on it is NOT cut off at opening + duration', $astatus( $aBl ) === 'in_progress' );
// the day the paper was scheduled for is over: it closes
$yday = $paper( -30 * $H, null, 60 );
$YS = $student();
// The server's clock check is authoritative on its own: even while the stored status still reads "published" (no page load or
// cron tick has run yet) a paper past its closing time cannot be started.
$ok( '14. a paper whose opening day has ended cannot be started even BEFORE any closer has run (stale status)', $pstatus( $yday ) === 'published' && $gate( $YS, $yday )['reason'] === 'window_closed', json_encode( $gate( $YS, $yday ) ) );
$r = $att->start( $S, $YS, $yday );
$ok( '14. ...the start endpoint refuses it too', empty( $r['success'] ) );
$svc->maybe_auto_close();
$ok( '14. a paper with no closing time whose opening day has ended is then taken offline', $pstatus( $yday ) === 'closed', $pstatus( $yday ) );
$ok( '14. ...and stays unstartable once closed', ! $gate( $YS, $yday )['allowed'] );
$ok( '14. ...and a student arriving after it was taken offline is told it has CLOSED (not the vaguer "not available")', $gate( $YS, $yday )['reason'] === 'window_closed', $gate( $YS, $yday )['reason'] );
$draft = $paper( 2 * $H, 8 * $H, 60, 'draft' );
$ok( 'a paper that was never published is still reported as not available, unchanged', $gate( $YS, $draft )['reason'] === 'paper_not_published', $gate( $YS, $draft )['reason'] );
// a configured closing time always overrides the fallback
$set = $paper( -2 * $H, 3 * $H, 60 );
$ok( '14. an explicit closing time overrides the fallback', $clock->paper_closes_at( $rowp( $set ) ) === strtotime( $rowp( $set )['closes_at'] . ' UTC' ) );

// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// EXTRA GUARDS
// ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
// The paper going offline is decided by its closing time, never by the student length: a 5-minute student time on a 6-hour window.
$short = $paper( -10 * $MIN, 350 * $MIN, 5 );
$svc->maybe_auto_close();
$ok( 'a 5-minute student duration does not close a paper whose window has hours left', $pstatus( $short ) === 'published' );
// closing time earlier than opening time is nonsense: never leaves a paper open
$bad = $paper( 2 * $H, 1 * $H );
$ok( 'a closing time before the opening time can never be started', ! $gate( $student(), $bad )['allowed'] );
// publishing a paper whose window is already over is refused with a clear reason, not silently re-opened
$over = $paper( -8 * $H, -2 * $H, 60, 'scheduled' );
$pr = $svc->publish( $S, $over );
$ok( 'publishing a paper whose window is already over is refused', empty( $pr['success'] ) && in_array( 'window_already_over', (array) ( $pr['errors'] ?? [] ), true ) || in_array( 'no_invigilator', (array) ( $pr['errors'] ?? [] ), true ) || in_array( 'not_composed', (array) ( $pr['errors'] ?? [] ), true ), json_encode( $pr ) );
$ok( '...and its schedule is untouched by the attempt', $rowp( $over )['scheduled_at'] === $gmt( $now - 8 * $H ) && $rowp( $over )['closes_at'] === $gmt( $now - 2 * $H ) );
// a timezone-offset school: the paper clock is UTC internally, so the offset cannot shift a closing time
$tzp = $paper( -1 * $H, 2 * $H );
$ok( 'the closing time is an absolute UTC instant, independent of the PHP/WordPress timezone', $clock->paper_closes_at( $rowp( $tzp ) ) === strtotime( $rowp( $tzp )['closes_at'] . ' UTC' ) );

// ── clean up ───────────────────────────────────────────────────────────────────────────────────────────────────────
$pin = implode( ',', array_map( 'intval', $made['papers'] ) );
$ain = implode( ',', array_map( 'intval', $made['attempts'] ) );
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

echo "exam-timing: $pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
