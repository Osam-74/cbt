<?php
/**
 * A paper stays open until the "closes at" time the office set, not until the first sitting's length has run out.
 * Run: wp eval-file tools/test-paper-close-window.php
 *
 * The rule, in the words a school uses:
 *   - "Starts at" is when students may begin. "Closes at" is the last moment anyone may BEGIN.
 *   - "Duration" is how long each student has once they begin. Their own timer, counted from when THEY started.
 *   - A student's deadline is the EARLIER of their own timer and the paper's closing time, so nobody writes past closing time.
 *   - With no closing time set, the paper closes at the end of its opening day. It is never derived from a student's duration.
 *   (The complete specification is tested in tools/test-exam-timing.php; this suite is an additional safety net.)
 * So a paper that starts Monday 9:00 with 1 hour duration and closes Wednesday 9:00 (48 hours) lets several students share one
 * computer on Monday and Tuesday, each with their own hour, and shuts to NEW starts on Wednesday 9:00.
 *
 * Builds its own subject, papers, students and attempts (all marked ZZPC) and removes them at the end.
 */
use EduCBTPro\Services\ExamPaperService;
use EduCBTPro\Services\TimetableService;

global $wpdb;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
if ( $S <= 0 ) { echo "no school on this site\n"; exit( 1 ); }
$wpdb->suppress_errors( true );

$cl   = $wpdb->get_row( "SELECT id, level_id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
$tag  = 'ZZPC' . random_int( 1000, 9999 );
$made = [ 'papers' => [], 'attempts' => [], 'students' => [] ];
$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Maths", 'code' => $tag, 'status' => 'active' ] );
$subj = (int) $wpdb->insert_id; $GLOBALS['__pc_subj'] = $subj;

$gmt = static fn( int $ts ): string => gmdate( 'Y-m-d H:i:s', $ts );
$now = time();
$H   = 3600;

$paper = static function ( int $start_off, int $duration, ?int $close_off, int $practice = 0 ) use ( $wpdb, $P, $S, $subj, $cl, $gmt, $now, &$made ): int {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'subject_id' => $subj, 'class_id' => (int) $cl['id'], 'level_id' => (int) $cl['level_id'],
        'scheduled_at' => $gmt( $now + $start_off ), 'closes_at' => $close_off === null ? null : $gmt( $now + $close_off ), 'duration_seconds' => $duration,
        'question_count' => 1, 'total_marks' => 1, 'status' => 'published', 'is_practice' => $practice, 'delivery_mode' => 'cbt' ] );
    $id = (int) $wpdb->insert_id; $made['papers'][] = $id; return $id;
};
$student = static function () use ( $wpdb, $P, $S, $cl, $tag, &$made ): int {
    static $n = 0; $n++;
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'registration_number' => $tag . $n, 'first_name' => 'Zed', 'last_name' => $tag, 'status' => 'active' ] );
    $id = (int) $wpdb->insert_id; $made['students'][] = $id;
    // Registered for the subject, as a real student sitting it would be.
    $wpdb->insert( "{$P}student_subjects", [ 'school_id' => $S, 'student_id' => $id, 'subject_id' => $GLOBALS['__pc_subj'], 'session_id' => 0 ] );
    return $id;
};
$attempt = static function ( int $paper, int $stu, int $started_off, int $extension = 0 ) use ( $wpdb, $P, $S, $gmt, $now, &$made ): int {
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $paper, 'student_id' => $stu, 'session_token' => bin2hex( random_bytes( 16 ) ),
        'started_at' => $gmt( $now + $started_off ), 'status' => 'in_progress', 'extension_seconds' => $extension ] );
    $id = (int) $wpdb->insert_id; $made['attempts'][] = $id; return $id;
};
$status  = static fn( int $p ) => (string) $wpdb->get_var( "SELECT status FROM {$P}exam_papers WHERE id = $p" );
$astatus = static fn( int $a ) => (string) $wpdb->get_var( "SELECT status FROM {$P}attempts WHERE id = $a" );
$svc = new ExamPaperService();

// ── 1. THE REPORTED CASE: 1 hour exam, window open 48 hours. Now is 3 hours after the start, well past one sitting.
$p48 = $paper( -3 * $H, $H, 45 * $H );
$s_new = $student(); $s_mid = $student();
$a_mid = $attempt( $p48, $s_mid, -1800 );               // began 30 minutes ago: has 30 more minutes of their own hour
$svc->maybe_auto_close();
$ok( '48h window, 3 hours in: the paper is still published (was closed after the first hour)', $status( $p48 ) === 'published', $status( $p48 ) );
$ok( 'a student who began 30 minutes ago is NOT cut off', $astatus( $a_mid ) === 'in_progress', $astatus( $a_mid ) );

// ── 2. the student's own timer still applies: began 70 minutes ago on a 60-minute paper, so their time IS up
$a_over = $attempt( $p48, $student(), -70 * 60 );
$svc->maybe_auto_close();
$ok( 'a student whose OWN hour has run out is closed, even though the paper window is open', $astatus( $a_over ) !== 'in_progress', $astatus( $a_over ) );
$ok( '...and that did not close the paper for everyone else', $status( $p48 ) === 'published' && $astatus( $a_mid ) === 'in_progress' );

// ── 3. an extension granted to a student is honoured
$a_ext = $attempt( $p48, $student(), -70 * 60, 1800 );  // 60 min + 30 min extension = 90 min, started 70 min ago
$svc->maybe_auto_close();
$ok( 'a student given extra time keeps it', $astatus( $a_ext ) === 'in_progress', $astatus( $a_ext ) );

// ── 4. the window really closes at the time set
$p_done = $paper( -50 * $H, $H, -2 * $H );             // started 50h ago, closed 2h ago
$a_late = $attempt( $p_done, $student(), -2 * $H - 600 ); // began 10 minutes before closing: own hour ran out too
$svc->maybe_auto_close();
$ok( 'past its closes-at time the paper is closed', $status( $p_done ) === 'closed', $status( $p_done ) );

// ── 5. a student who began just before closing is submitted AT closing time, never given time past it
//      (their effective deadline is the EARLIER of their own timer and the paper's closing time)
$p_edge = $paper( -3 * $H, $H, -600 );                   // closed 10 minutes ago
$a_edge = $attempt( $p_edge, $student(), -1200 );        // began 20 minutes ago (10 min before closing), 40 min of own time unused
$svc->maybe_auto_close();
$ok( 'the paper closing ends a sitting still running on it, even with their own time unused', $astatus( $a_edge ) === 'submitted', $astatus( $a_edge ) );
$ok( '...and the paper itself is closed to anyone new', $status( $p_edge ) === 'closed' );

// ── 6. NO closing time set: the paper closes at the END OF ITS OPENING DAY, never from one student's duration.
//      (Opened a minute ago so it is still its opening day; a paper opened two days ago has passed its day.)
$p_none = $paper( -60, $H, null );
$a_none = $attempt( $p_none, $student(), -30 * 60 );
$svc->maybe_auto_close();
$ok( 'no closing time set: the paper is NOT closed after one sitting\'s length, it stays open for its day', $status( $p_none ) === 'published', $status( $p_none ) );
$p_none_old = $paper( -50 * $H, $H, null );
$svc->maybe_auto_close();
$ok( 'no closing time set: once its opening day has ended the paper is closed', $status( $p_none_old ) === 'closed', $status( $p_none_old ) );

// ── 7. a paper still inside its first sitting is untouched either way
$p_live = $paper( -600, $H, 48 * $H );
$a_live = $attempt( $p_live, $student(), -300 );
$svc->maybe_auto_close();
$ok( 'a paper that is mid-sitting is left alone', $status( $p_live ) === 'published' && $astatus( $a_live ) === 'in_progress' );

// ── 8. the rule that lets a student START agrees with the rule that CLOSES the paper
$tt = new TimetableService();
$can = static function ( int $paper, int $stu ) use ( $tt, $S ) { $r = $tt->can_open( $S, $stu, $paper, "" ); return $r['reason'] ?? ''; };
$ok( 'start rule: a student can still start on a 48h window 3 hours in (not window_closed)', $can( $p48, $s_new ) !== 'window_closed', $can( $p48, $s_new ) );
// A published paper whose closing time has just passed, BEFORE the closer has had a chance to run: the start rule itself must
// refuse a new student, so there is no gap between the paper's closing time and the moment it is actually shut.
$p_gap = $paper( -3 * $H, $H, -60 );
$ok( 'start rule: one minute past the closing time a new student is refused (window_closed)', $can( $p_gap, $student() ) === 'window_closed', $can( $p_gap, $student() ) );
$p_open = $paper( -3 * $H, $H, 60 );
$ok( 'start rule: one minute before the closing time a new student is still let in', $can( $p_open, $student() ) !== 'window_closed', $can( $p_open, $student() ) );

// ── 9. the cron sweeper follows the SAME rule (it used to carry its own copy that cut students off at the first sitting)
$p_sw = $paper( -3 * $H, $H, 45 * $H );
$a_sw_ok  = $attempt( $p_sw, $student(), -1200 );        // began 20 minutes ago: still has 40 minutes
$a_sw_out = $attempt( $p_sw, $student(), -75 * 60 );     // began 75 minutes ago: their hour is over
( new \EduCBTPro\Core\AttemptSweeper() )->run();
$ok( 'sweeper: a student still inside their own time is left alone on a 48h window', $astatus( $a_sw_ok ) === 'in_progress', $astatus( $a_sw_ok ) );
$ok( 'sweeper: a student whose own time is over is closed', $astatus( $a_sw_out ) !== 'in_progress', $astatus( $a_sw_out ) );
$p_sw2 = $paper( -50 * $H, $H, null );
$a_sw2 = $attempt( $p_sw2, $student(), -1200 );
( new \EduCBTPro\Core\AttemptSweeper() )->run();
$ok( 'sweeper: a paper with no closing time whose opening day has ended stops everyone', $astatus( $a_sw2 ) !== 'in_progress', $astatus( $a_sw2 ) );

// ── tidy
$in = static fn( array $a ) => $a ? implode( ',', array_map( 'intval', $a ) ) : '0';
$wpdb->query( "DELETE FROM {$P}attempt_answers WHERE attempt_id IN (" . $in( $made['attempts'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}attempts WHERE id IN (" . $in( $made['attempts'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}exam_papers WHERE id IN (" . $in( $made['papers'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}student_subjects WHERE student_id IN (" . $in( $made['students'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}students WHERE id IN (" . $in( $made['students'] ) . ')' );
$wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id = $subj" );
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}subjects_v2 WHERE name LIKE '$tag%'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}students WHERE last_name = '$tag'" );
$ok( 'cleanup left nothing behind', $left === 0, (string) $left );

echo "paper-close-window: $pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
