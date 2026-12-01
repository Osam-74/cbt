<?php
/**
 * WHEN A PUBLISHED PAPER GOES OFFLINE. Run: wp eval-file tools/test-paper-goes-offline.php
 *
 * This is about the PAPER's published status only, not any student's timer.
 *   Opens at   = when the paper goes live to students.
 *   Closes at  = when the paper goes offline. Nothing before it takes the paper offline.
 *   No closing time set = the paper goes offline at the end of its opening day (never from a student's duration).
 * Builds its own papers (marked ZZPO) and removes them.
 */
use EduCBTPro\Services\ExamPaperService;

global $wpdb;
$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
$cl = $wpdb->get_row( "SELECT id, level_id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
$wpdb->suppress_errors( true );
$tag = 'ZZPO' . random_int( 1000, 9999 );
$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Eng", 'code' => $tag, 'status' => 'active' ] );
$subj = (int) $wpdb->insert_id; $made = [];
$H = 3600; $now = time(); $gmt = static fn( int $t ): string => gmdate( 'Y-m-d H:i:s', $t );

$paper = static function ( int $open_off, int $minutes, ?int $close_off ) use ( $wpdb, $P, $S, $subj, $cl, $gmt, $now, &$made ): int {
    $wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'subject_id' => $subj, 'class_id' => (int) $cl['id'], 'level_id' => (int) $cl['level_id'],
        'scheduled_at' => $gmt( $now + $open_off ), 'closes_at' => $close_off === null ? null : $gmt( $now + $close_off ),
        'duration_seconds' => $minutes * 60, 'question_count' => 1, 'total_marks' => 1, 'status' => 'published', 'is_practice' => 0, 'delivery_mode' => 'cbt' ] );
    return $made[] = (int) $wpdb->insert_id;
};
$st = static fn( int $p ) => (string) $wpdb->get_var( "SELECT status FROM {$P}exam_papers WHERE id = $p" );
$svc = new ExamPaperService();

// YOUR CASE. Opened 3 hours ago, 60 minutes per student, set to go offline in 45 hours (a 2-day window).
$a = $paper( -3 * $H, 60, 45 * $H );
// Opened 25 hours ago, 30 minutes per student, offline in 23 hours (a 2-day window, a day in).
$b = $paper( -25 * $H, 30, 23 * $H );
// Opened 47 hours ago, 20 minutes per student, offline in 1 hour: nearly the end of its window.
$c = $paper( -47 * $H, 20, 1 * $H );
// Closing time passed 1 minute ago.
$d = $paper( -49 * $H, 60, -60 );
// No closing time, opened two days ago, so its opening day is over.
$e = $paper( -50 * $H, 60, null );
// No closing time, opened ten minutes ago, so still its opening day.
$f = $paper( -600, 60, null );
// Not opened yet, closing time in the future.
$g = $paper( 2 * $H, 60, 50 * $H );
// Closing time exactly right now minus 1 second vs plus 1 minute (the edge).
$h = $paper( -5 * $H, 60, 60 );
$i = $paper( -5 * $H, 60, -1 );

$svc->maybe_auto_close();

$ok( 'YOUR CASE: opened 3 hours ago, set to go offline in 45 hours: STILL LIVE', $st( $a ) === 'published', $st( $a ) );
$ok( 'a 2-day window a day in: STILL LIVE', $st( $b ) === 'published', $st( $b ) );
$ok( 'one hour before its closing time: STILL LIVE', $st( $c ) === 'published', $st( $c ) );
$ok( 'the closing time has passed: OFFLINE', $st( $d ) === 'closed', $st( $d ) );
$ok( 'closing time passed one second ago: OFFLINE', $st( $i ) === 'closed', $st( $i ) );
$ok( 'one minute before the closing time: STILL LIVE', $st( $h ) === 'published', $st( $h ) );
$ok( 'no closing time set and its opening day is over: offline', $st( $e ) === 'closed', $st( $e ) );
$ok( 'no closing time set, still its opening day: live (not closed after one sitting\'s length)', $st( $f ) === 'published', $st( $f ) );
$ok( 'not opened yet: untouched', $st( $g ) === 'published', $st( $g ) );

// Run the closer repeatedly, as every page load does: a live paper must never flip offline by being checked again.
for ( $k = 0; $k < 5; $k++ ) { $svc->maybe_auto_close(); }
$ok( 'checked five more times (every page load): the 2-day paper is still live', $st( $a ) === 'published' && $st( $b ) === 'published' && $st( $c ) === 'published' );

// Timezone: a closing time stored as UTC must be compared as UTC, so a school at UTC+1 is not shifted an hour.
$tz = $paper( -2 * $H, 30, 90 * 60 );          // goes offline in 90 minutes (UTC)
$svc->maybe_auto_close();
$ok( 'a closing time 90 minutes away is not pulled forward by the site timezone', $st( $tz ) === 'published', $st( $tz ) . ' tz=' . wp_timezone_string() );

// ── Nothing but the closing time may take a LIVE paper offline. compose() is what "Recompose" and the paper builder call, and it
// writes status = 'scheduled'. On a paper that is already published that is an unpublish: students see it vanish mid-exam.
$ys = new \EduCBTPro\Services\AcademicYearService(); $ses = (int) ( $ys->current_session( $S )['id'] ?? 0 ); $trm = (int) ( $ys->current_term( $S )['id'] ?? 0 );
$wpdb->insert( "{$P}question_sets", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => $trm, 'subject_id' => $subj, 'level_id' => (int) $cl['level_id'], 'department_id' => 0, 'exam_type' => 'objective', 'status' => 'approved', 'delivery_mode' => 'cbt', 'teacher_id' => 1, 'default_marks' => 1, 'min_required' => 1, 'series_id' => 0 ] );
$setid = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $subj, 'subject' => 'ZZ', 'question_set_id' => $setid, 'question_type' => 'single_choice', 'question_text' => "$tag q", 'marks' => 1, 'status' => 'active', 'approval_status' => 'approved', 'options' => '[]', 'answers' => '[]' ] );
$qid = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $qid, 'option_text' => 'A', 'is_correct' => 1, 'sort_order' => 1 ] );
$wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $qid, 'option_text' => 'B', 'is_correct' => 0, 'sort_order' => 2 ] );
$live = $paper( -2 * $H, 60, 40 * $H );
$wpdb->update( "{$P}exam_papers", [ 'question_count' => 1 ], [ 'id' => $live ] );
$r = $svc->compose( $S, $live );
$ok( 'recomposing a LIVE paper does not take it offline (it stays published)', $st( $live ) === 'published', 'status=' . $st( $live ) . ' ' . json_encode( $r ) );
$ok( '...and the recompose itself still worked (questions were refreshed)', ! empty( $r['success'] ), json_encode( $r ) );

// A paper that is only SCHEDULED (not yet live) is still moved to scheduled by compose, as before.
$sched = $paper( 5 * $H, 60, 50 * $H ); $wpdb->update( "{$P}exam_papers", [ 'status' => 'draft', 'question_count' => 1 ], [ 'id' => $sched ] );
$svc->compose( $S, $sched );
$ok( 'a draft paper still becomes scheduled when composed (unchanged)', $st( $sched ) === 'scheduled', $st( $sched ) );

$wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id IN (" . implode( ',', array_map( 'intval', $made ) ) . ')' );
$wpdb->query( "DELETE FROM {$P}question_options WHERE question_id = $qid" );
$wpdb->query( "DELETE FROM {$P}questions WHERE id = $qid" );
$wpdb->query( "DELETE FROM {$P}question_sets WHERE id = $setid" );
$in = implode( ',', array_map( 'intval', $made ) );
$wpdb->query( "DELETE FROM {$P}exam_papers WHERE id IN ($in)" );
$wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id = $subj" );
echo "paper-goes-offline: $pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
