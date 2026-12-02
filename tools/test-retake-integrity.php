<?php
/**
 * Creating a retake never overwrites the original paper, its attempts, answers, scores or grading records, and the retake gets its own
 * valid schedule. Run: wp eval-file tools/test-retake-integrity.php
 *
 * Builds its own subject, class students, paper, questions, graded attempts and report marks (all tagged ZZRI) and removes them at the
 * end. It goes through the real request handler (PortalActions::retake_paper) as a signed-in exam officer, not just the service, so the
 * permission check, the date validation and the saved result are the ones a person gets.
 *
 * What it proves:
 *  - the original paper row, EVERY column except the one "replaced by" marker, is unchanged after a retake is created
 *  - every attempt on it keeps its status, raw score, max score, percentage, submit reason and timestamps (graded fields compared field by field)
 *  - every answer, every question row and every report mark is unchanged
 *  - the retake is a different paper with its own id, its own opening time, closing time, duration, access code and status
 *  - the retake's schedule is valid in every shape: explicit close, blank close (closes at end of the opening day), and it is refused
 *    when the close is before the open, equal to it, or the date is in the past; a refusal changes nothing
 *  - a student sitting and being graded on the retake does not change the original attempt's score, and the report mark that moves to the
 *    retake can be put back from the original attempt, which still holds the number it came from
 *  - a teacher (no manage right) cannot create a retake, by the form or by a crafted request, and nothing is created
 */
use EduCBTPro\Services\ExamPaperService;
use EduCBTPro\Services\AssessmentService;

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
$cl   = $wpdb->get_row( "SELECT id, level_id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
$cmp  = (int) $wpdb->get_var( "SELECT id FROM {$P}assessment_components WHERE school_id = $S AND is_exam = 1 AND status = 'active' LIMIT 1" );
if ( $ses <= 0 || $term <= 0 || ! $cl || $cmp <= 0 ) { echo "needs a current session, term, class and an exam component\n"; exit( 1 ); }

$tag  = 'ZZRI' . random_int( 1000, 9999 );
$made = [ 'q' => [], 'students' => [], 'attempts' => [], 'papers' => [], 'series' => [], 'subjects' => [], 'enrol' => [], 'users' => [], 'staff' => [] ];
$gmt  = static fn( int $t ): string => gmdate( 'Y-m-d H:i:s', $t );
$now  = time();

$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Maths", 'code' => $tag, 'status' => 'active' ] );
$subj = (int) $wpdb->insert_id; $made['subjects'][] = $subj;
$wpdb->insert( "{$P}exam_series", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => $term, 'title' => $tag, 'status' => 'draft' ] );
$ser = (int) $wpdb->insert_id; $made['series'][] = $ser;

$qs = [];
for ( $i = 1; $i <= 4; $i++ ) {
    $wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $subj, 'subject' => 'ZZ', 'question_type' => 'objective', 'question_text' => "$tag q$i", 'marks' => 1, 'status' => 'active', 'approval_status' => 'approved' ] );
    $q = (int) $wpdb->insert_id; $made['q'][] = $q; $qs[] = $q;
    foreach ( [ 1, 0 ] as $k => $c ) { $wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $q, 'option_key' => chr( 65 + $k ), 'option_text' => 'x', 'is_correct' => $c ] ); }
}

// The paper the class SAT: closed, with a venue and an access code, so there is something to compare.
$wpdb->insert( "{$P}exam_papers", [
    'school_id' => $S, 'series_id' => $ser, 'subject_id' => $subj, 'class_id' => $cl['id'], 'level_id' => $cl['level_id'],
    'question_count' => 4, 'total_marks' => 4, 'duration_seconds' => 3600, 'status' => 'closed', 'is_practice' => 0, 'venue' => 'Hall A',
    'requires_access_code' => 1, 'access_code' => 'ORIG42', 'scheduled_at' => $gmt( $now - 3 * 86400 ), 'closes_at' => $gmt( $now - 3 * 86400 + 4 * 3600 ),
] );
$first = (int) $wpdb->insert_id; $made['papers'][] = $first;
foreach ( $qs as $i => $q ) { $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $first, 'question_id' => $q, 'sort_order' => $i, 'marks' => 1 ] ); }

$stu = [];
foreach ( [ 'A', 'B', 'C' ] as $l ) {
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => "$tag$l", 'registration_number' => "$tag$l" . random_int( 1000, 99999 ), 'first_name' => 'Zed', 'last_name' => "$tag$l", 'status' => 'active' ] );
    $sid = (int) $wpdb->insert_id; $made['students'][] = $sid; $stu[$l] = $sid;
    $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $sid, 'class_id' => $cl['id'], 'session_id' => $ses, 'status' => 'active' ] ); $made['enrol'][] = (int) $wpdb->insert_id;
}
// Three GRADED attempts with different scores, so a score being overwritten would show.
$att = [];
foreach ( [ 'A' => [ 3, 75.00 ], 'B' => [ 2, 50.00 ], 'C' => [ 0, 0.00 ] ] as $l => [ $raw, $pc ] ) {
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $first, 'student_id' => $stu[$l], 'session_token' => 'zzri' . wp_generate_password( 20, false ), 'question_order' => wp_json_encode( $qs ),
        'started_at' => $gmt( $now - 3 * 86400 + 600 ), 'submitted_at' => $gmt( $now - 3 * 86400 + 2400 ), 'status' => 'graded', 'raw_score' => $raw, 'max_score' => 4, 'percentage' => $pc, 'submit_reason' => 'student' ] );
    $att[$l] = (int) $wpdb->insert_id; $made['attempts'][] = $att[$l];
}
foreach ( [ [ 'A', 0 ], [ 'A', 1 ], [ 'A', 2 ], [ 'B', 0 ], [ 'B', 1 ] ] as [ $l, $qi ] ) {
    $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $att[$l], 'question_id' => $qs[$qi], 'option_id' => (int) $wpdb->get_var( "SELECT id FROM {$P}question_options WHERE question_id = {$qs[$qi]} AND is_correct = 1 LIMIT 1" ), 'is_correct' => 1, 'marks_awarded' => 1 ] );
}
// The report marks, delivered from those attempts the way grading does it.
$am = new AssessmentService();
foreach ( [ 'A', 'B', 'C' ] as $l ) { $am->record_attempt_score( $S, $att[$l] ); }

// People: an exam officer and an ordinary teacher, as real WordPress users with the roles the plugin gives them.
$mkuser = static function ( string $login, string $role ) use ( $wpdb, $P, $S, $tag, &$made ): int {
    $uid = wp_insert_user( [ 'user_login' => strtolower( "{$tag}_$login" ), 'user_pass' => 'Zz!' . wp_generate_password( 14 ), 'user_email' => strtolower( "{$tag}_$login" ) . '@example.invalid', 'role' => $role ] );
    $made['users'][] = (int) $uid;
    $wpdb->insert( "{$P}staff", [ 'school_id' => $S, 'staff_number' => "$tag/$login", 'wp_user_id' => $uid, 'first_name' => 'Zed', 'last_name' => "$tag$login", 'role' => $role, 'status' => 'active' ] );
    $made['staff'][] = (int) $wpdb->insert_id;
    update_user_meta( $uid, '_educbt_school_id', $S );
    return (int) $uid;
};
$officer = $mkuser( 'eo', 'educbt_exam_officer' );
$teacher = $mkuser( 'tc', 'educbt_teacher' );

// ── fingerprints ───────────────────────────────────────────────────────────────────────────────────────────────
// Every column of the original paper except the one marker a retake is allowed to set (and the auto-touched timestamp).
$paper_fp = static function () use ( $wpdb, $P, $first ): string {
    $r = $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $first", ARRAY_A ); unset( $r['retaken_by_paper_id'], $r['updated_at'] ); return md5( wp_json_encode( $r ) );
};
// Each attempt's graded fields, spelled out so a changed score names itself.
$graded = static function () use ( $wpdb, $P, $first ): array {
    return (array) $wpdb->get_results( "SELECT id, student_id, status, raw_score, max_score, percentage, submit_reason, started_at, submitted_at FROM {$P}attempts WHERE paper_id = $first ORDER BY id", ARRAY_A );
};
$answers = static fn(): string => md5( wp_json_encode( $wpdb->get_results( "SELECT aa.* FROM {$P}attempt_answers aa INNER JOIN {$P}attempts a ON a.id = aa.attempt_id WHERE a.paper_id = $first ORDER BY aa.id", ARRAY_A ) ) );
$qrows   = static fn(): string => md5( wp_json_encode( $wpdb->get_results( "SELECT * FROM {$P}paper_questions WHERE paper_id = $first ORDER BY id", ARRAY_A ) ) );
$marks   = static fn(): string => md5( wp_json_encode( $wpdb->get_results( "SELECT * FROM {$P}assessment_scores WHERE subject_id = $subj ORDER BY id", ARRAY_A ) ) );
$all     = static fn(): array => [ $paper_fp(), md5( wp_json_encode( $graded() ) ), $answers(), $qrows(), $marks() ];

$before_all    = $all();
$before_graded = $graded();
$ok( 'the starting point is real: three graded attempts and three report marks', count( $before_graded ) === 3 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}assessment_scores WHERE subject_id = $subj" ) === 3 );

// ── calling the real handler ─────────────────────────────────────────────────────────────────────────────────────
// PortalActions ends every request with a redirect and exit, so each call runs in its own PHP process through WP-CLI's `eval`.
$call = static function ( int $user_id, array $post ) use ( $S ): array {
    // What a person sees after a request is the banner the handler stores for them (a transient keyed by their user id), so that is
    // what is read back: the error if it refused, the result if it worked. Anything left over from an earlier call is cleared first.
    global $wpdb; $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s,%s,%s,%s)", '_transient_educbt_portal_error_' . $user_id, '_transient_timeout_educbt_portal_error_' . $user_id, '_transient_educbt_portal_result_' . $user_id, '_transient_timeout_educbt_portal_result_' . $user_id ) ); wp_cache_flush();
    $payload = base64_encode( wp_json_encode( [ 'u' => $user_id, 'post' => $post ] ) );
    $code = '$d=json_decode(base64_decode("' . $payload . '"),true); wp_set_current_user($d["u"]); $_POST=$d["post"]; $_POST["_wpnonce"]=wp_create_nonce("educbt_retake_paper"); $_REQUEST=$_POST; $_SERVER["REQUEST_METHOD"]="POST";'
          . ' add_filter("wp_redirect", function($u){ exit; }, 0); try { (new EduCBTPro\Frontend\PortalActions())->retake_paper(); } catch (\Throwable $e) { echo "THROW:".$e->getMessage(); }';
    $cmd = 'cd ' . escapeshellarg( ABSPATH ) . ' && php ' . escapeshellarg( dirname( ABSPATH ) . '/wp-cli.phar' ) . ' --path=' . escapeshellarg( rtrim( ABSPATH, '/' ) ) . ' --allow-root eval ' . escapeshellarg( $code ) . ' 2>&1';
    $out = (string) shell_exec( $cmd );
    // Read straight from the options table: the request ran in another process, and this one may hold a stale copy of the cache.
    global $wpdb;
    $raw = static fn( string $k ) => $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . $k . $user_id ) );
    $err = $raw( 'educbt_portal_error_' ); $res = $raw( 'educbt_portal_result_' );
    return [ 'out' => $out, 'error' => is_string( $err ) ? $err : '', 'result' => $res ? (array) maybe_unserialize( $res ) : [] ];
};
$papers_n = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE school_id = $S" );

// Local time strings the way a datetime-local field sends them.
$loc = static fn( int $t ): string => str_replace( ' ', 'T', substr( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $t ) ), 0, 16 ) );

// ── 1. refusals change nothing ───────────────────────────────────────────────────────────────────────────────────
$n0 = $papers_n();
$r = $call( $officer, [ 'paper_id' => $first, 'retake_at' => $loc( $now + 5 * 86400 ), 'duration_minutes' => 60, 'closes_at' => $loc( $now + 5 * 86400 - 3600 ) ] );
$ok( 'a retake closing BEFORE it opens is refused with the reason', stripos( $r['error'], 'close after it opens' ) !== false, substr( $r['out'], 0, 200 ) );
$r = $call( $officer, [ 'paper_id' => $first, 'retake_at' => $loc( $now + 5 * 86400 ), 'duration_minutes' => 60, 'closes_at' => $loc( $now + 5 * 86400 ) ] );
$ok( 'a retake closing at the SAME moment it opens is refused', stripos( $r['error'], 'close after it opens' ) !== false, substr( $r['out'], 0, 200 ) );
$r = $call( $officer, [ 'paper_id' => $first, 'retake_at' => $loc( $now - 3600 ), 'duration_minutes' => 60, 'closes_at' => '' ] );
$ok( 'a retake in the PAST is refused', stripos( $r['error'], 'still ahead' ) !== false, substr( $r['out'], 0, 200 ) );
$r = $call( $officer, [ 'paper_id' => $first, 'retake_at' => '', 'duration_minutes' => 60 ] );
$ok( 'a retake with no date is refused', stripos( $r['error'], 'choose the date' ) !== false, substr( $r['out'], 0, 200 ) );
$ok( 'every refusal created no paper', $papers_n() === $n0, "$n0 -> " . $papers_n() );
$ok( 'every refusal left the original, its attempts, answers, questions and report marks identical', $all() === $before_all );
$ok( 'and the original is still not marked as replaced', (int) $wpdb->get_var( "SELECT retaken_by_paper_id FROM {$P}exam_papers WHERE id = $first" ) === 0 );

// ── 2. a TEACHER cannot create a retake, by the form or by a crafted request ───────────────────────────────────
$r = $call( $teacher, [ 'paper_id' => $first, 'retake_at' => $loc( $now + 6 * 86400 ), 'duration_minutes' => 60, 'closes_at' => $loc( $now + 6 * 86400 + 3 * 3600 ) ] );
$ok( 'a teacher who posts a perfectly valid retake is refused with a permission message', stripos( $r['error'], 'permission' ) !== false, substr( $r['out'], 0, 240 ) );
$ok( 'and no paper was created, and the original is untouched', $papers_n() === $n0 && $all() === $before_all );

// ── 3. the officer creates a retake WITH an explicit closing time ────────────────────────────────────────────
$open1  = $now + 7 * 86400; $close1 = $open1 + 4 * 3600;
$r = $call( $officer, [ 'paper_id' => $first, 'retake_at' => $loc( $open1 ), 'duration_minutes' => 90, 'closes_at' => $loc( $close1 ) ] );
$new = (int) $wpdb->get_var( "SELECT id FROM {$P}exam_papers WHERE retake_of_paper_id = $first" );
$ok( 'the officer creates the retake', $new > 0 && $papers_n() === $n0 + 1, substr( $r['out'], 0, 200 ) );
$np = (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $new", ARRAY_A );
$ok( 'the retake is a DIFFERENT paper from the original', $new !== $first && (int) $np['retake_of_paper_id'] === $first );
$ok( 'it has its own opening time (the one chosen, not the original\'s)', abs( strtotime( $np['scheduled_at'] . ' UTC' ) - $open1 ) < 90 && $np['scheduled_at'] !== (string) $wpdb->get_var( "SELECT scheduled_at FROM {$P}exam_papers WHERE id = $first" ), $np['scheduled_at'] );
$ok( 'it has its own closing time (the one chosen)', abs( strtotime( $np['closes_at'] . ' UTC' ) - $close1 ) < 90, (string) $np['closes_at'] );
$ok( 'the retake closes AFTER it opens', strtotime( $np['closes_at'] . ' UTC' ) > strtotime( $np['scheduled_at'] . ' UTC' ) );
$ok( 'it has its own duration (90 minutes), not the original\'s 60', (int) $np['duration_seconds'] === 5400 );
$ok( 'it has its own access code, not the original\'s', ! empty( $np['access_code'] ) && $np['access_code'] !== 'ORIG42' );
$ok( 'it waits to be published (scheduled), it is not live and not closed', $np['status'] === 'scheduled' );
$lcs = new \EduCBTPro\Services\PaperLifecycleService();
$ok( 'a new retake is UNPUBLISHED (not live, not closed, invisible to students) until an officer publishes it', $lcs->state( $np ) === 'unpublished', $lcs->state( $np ) );
$pub = ( new ExamPaperService() )->publish( $S, $new );
$ok( 'the retake can be published with the schedule it was given (its window is valid, so publishing is accepted)', ! empty( $pub['success'] ) || in_array( 'no_invigilator', (array) ( $pub['errors'] ?? [] ), true ), json_encode( $pub ) );
if ( ! empty( $pub['success'] ) ) {
    $np_pub = (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $new", ARRAY_A );
    $ok( 'once published, a retake with a future opening is SCHEDULED, and publishing did not move its dates', $lcs->state( $np_pub ) === 'scheduled' && $np_pub['scheduled_at'] === $np['scheduled_at'] && $np_pub['closes_at'] === $np['closes_at'], $lcs->state( $np_pub ) );
    $wpdb->update( "{$P}exam_papers", [ 'status' => 'scheduled' ], [ 'id' => $new ] );   // back to how the rest of this test expects it
    $np = (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $new", ARRAY_A );
}
$ok( 'it has the same questions', $wpdb->get_col( "SELECT question_id FROM {$P}paper_questions WHERE paper_id = $new ORDER BY sort_order" ) == $qs );

// ── 4. the original after creation: every column, every graded field ─────────────────────────────────────────────
$ok( 'the ORIGINAL PAPER row is identical in every column except the replaced-by marker', $paper_fp() === $before_all[0] );
$ok( 'the marker is the only difference: it now points at the retake', (int) $wpdb->get_var( "SELECT retaken_by_paper_id FROM {$P}exam_papers WHERE id = $first" ) === $new );
$ok( 'the original is still closed (it is not reopened) and keeps its own schedule and code', ( $row = $wpdb->get_row( "SELECT status, access_code, venue FROM {$P}exam_papers WHERE id = $first", ARRAY_A ) ) && $row['status'] === 'closed' && $row['access_code'] === 'ORIG42' && $row['venue'] === 'Hall A' );
$g = $graded();
$ok( 'every attempt on the original is still there', count( $g ) === 3 );
$ok( 'every attempt keeps its status, raw score, max score, percentage, reason and timestamps (field by field)', $g === $before_graded, json_encode( $g ) );
$ok( 'the scores are what they were: 3/4, 2/4 and 0/4', array_map( fn( $x ) => (float) $x['raw_score'], $g ) === [ 3.0, 2.0, 0.0 ] && array_map( fn( $x ) => (float) $x['percentage'], $g ) === [ 75.0, 50.0, 0.0 ] );
$ok( 'every answer on the original is unchanged', $answers() === $before_all[2] );
$ok( 'every question row on the original is unchanged', $qrows() === $before_all[3] );
$ok( 'every report mark is unchanged by CREATING the retake', $marks() === $before_all[4] );
$ok( 'the retake has no attempts and no answers yet', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE paper_id = $new" ) === 0 );

// ── 5. a retake with a BLANK closing time still has a valid window ───────────────────────────────────────────────
// (A second retake of a different original, because one paper can only be retaken once.)
$wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'series_id' => $ser, 'subject_id' => $subj, 'class_id' => $cl['id'], 'level_id' => $cl['level_id'], 'question_count' => 4, 'total_marks' => 4, 'duration_seconds' => 1800, 'status' => 'closed', 'is_practice' => 0, 'requires_access_code' => 0, 'scheduled_at' => $gmt( $now - 5 * 86400 ), 'closes_at' => $gmt( $now - 5 * 86400 + 7200 ) ] );
$second = (int) $wpdb->insert_id; $made['papers'][] = $second;
foreach ( $qs as $i => $q ) { $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $second, 'question_id' => $q, 'sort_order' => $i, 'marks' => 1 ] ); }
$open2 = $now + 9 * 86400;
$r = $call( $officer, [ 'paper_id' => $second, 'retake_at' => $loc( $open2 ), 'duration_minutes' => 30, 'closes_at' => '' ] );
$new2 = (int) $wpdb->get_var( "SELECT id FROM {$P}exam_papers WHERE retake_of_paper_id = $second" );
$np2  = (array) $wpdb->get_row( "SELECT * FROM {$P}exam_papers WHERE id = $new2", ARRAY_A );
$clock = new \EduCBTPro\Core\ExamClock();
$closing2 = $clock->paper_closes_at( $np2 );
$ok( 'a retake with no closing time is created', $new2 > 0, substr( $r['out'], 0, 200 ) );
$ok( 'its window is valid: the paper clock gives it a closing time after it opens (end of the opening day), never "start + duration"', $closing2 !== null && $closing2 > strtotime( $np2['scheduled_at'] . ' UTC' ) && $closing2 >= strtotime( $np2['scheduled_at'] . ' UTC' ) + 1800, (string) $closing2 );
$ok( 'that closing time is on the opening day in the site timezone, at the end of it', wp_date( 'Y-m-d', $closing2 ) === wp_date( 'Y-m-d', strtotime( $np2['scheduled_at'] . ' UTC' ) ) && wp_date( 'H:i', $closing2 ) >= '23:59' );

// ── 6. a student SITS the retake and is graded: the original attempt keeps its score, the report mark moves and can be put back ──
$wpdb->update( "{$P}exam_papers", [ 'status' => 'published' ], [ 'id' => $new ] );
$wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $new, 'student_id' => $stu['A'], 'session_token' => 'zzri' . wp_generate_password( 20, false ), 'question_order' => wp_json_encode( $qs ),
    'started_at' => $gmt( $now ), 'submitted_at' => $gmt( $now + 600 ), 'status' => 'graded', 'raw_score' => 4, 'max_score' => 4, 'percentage' => 100, 'submit_reason' => 'student' ] );
$retake_attempt = (int) $wpdb->insert_id; $made['attempts'][] = $retake_attempt;
$res = $am->record_attempt_score( $S, $retake_attempt );
$cell = (array) $wpdb->get_row( "SELECT score, attempt_id FROM {$P}assessment_scores WHERE student_id = {$stu['A']} AND subject_id = $subj AND term_id = $term AND component_id = $cmp", ARRAY_A );
$ok( 'grading the retake works', ! empty( $res['success'] ) );
$ok( 'the report mark for that student now comes from the retake (4 of 4)', $cell && (int) $cell['attempt_id'] === $retake_attempt );
$g2 = $graded();
$ok( 'but the ORIGINAL attempt still holds its own score, 3 of 4 and 75%, and is still graded', $g2 === $before_graded && (float) $g2[0]['raw_score'] === 3.0 );
$ok( 'every original answer is still there', $answers() === $before_all[2] );
$ok( 'and the other students\' report marks did not move', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}assessment_scores WHERE subject_id = $subj AND student_id <> {$stu['A']} AND attempt_id IN ({$att['B']},{$att['C']})" ) === 2 );
// The report cell is re-pointed, so the old figure is not in the cell any more. It must be recoverable from the original attempt.
$orig_scaled = ( new \ReflectionMethod( $am, 'scale_score' ) );
$orig_scaled->setAccessible( true );
$comp_max   = (float) $wpdb->get_var( "SELECT max_score FROM {$P}assessment_components WHERE id = $cmp" );
$recovered  = (float) $orig_scaled->invoke( $am, (float) $g2[0]['raw_score'], (float) $g2[0]['max_score'], $comp_max );
$ok( 'the superseded report figure is recoverable: the original attempt still scales to the number the report showed before', abs( $recovered - ( 3 / 4 * $comp_max ) ) < 0.01, (string) $recovered );
$res2 = $am->record_attempt_score( $S, $att['A'] );
$back = (float) $wpdb->get_var( "SELECT score FROM {$P}assessment_scores WHERE student_id = {$stu['A']} AND subject_id = $subj AND term_id = $term AND component_id = $cmp" );
$ok( 'and re-recording the original attempt puts the original report figure back', ! empty( $res2['success'] ) && abs( $back - $recovered ) < 0.01, (string) $back );

// ── 7. the clash check works in GMT, the way papers are stored (a boundary that does not depend on the time of day) ──────────────
// Another paper for the class opens at exactly T, lasting an hour. A retake or schedule save that opens at T must clash with it. The
// check used to treat a GMT time as local and move its window by the site's UTC offset, so a paper exactly one hour long slid off the
// other one and the clash was missed.
$T = gmdate( 'Y-m-d H:i:s', ( (int) floor( ( $now + 11 * 86400 ) / 60 ) ) * 60 );
$wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'series_id' => $ser, 'subject_id' => $subj, 'class_id' => $cl['id'], 'level_id' => $cl['level_id'], 'question_count' => 4, 'total_marks' => 4, 'duration_seconds' => 3600, 'status' => 'scheduled', 'is_practice' => 0, 'scheduled_at' => $T ] );
$blocker = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$P}exam_papers WHERE subject_id = $subj" );
$svc2 = new ExamPaperService();
$ok( 'a GMT opening time identical to another paper\'s is a clash (find_clash told it is GMT)', is_array( $svc2->find_clash( $S, (int) $cl['id'], $T, 3600, 0, true ) ) );
$ok( 'a one-hour paper opening exactly when another one-hour paper CLOSES is not a clash', $svc2->find_clash( $S, (int) $cl['id'], gmdate( 'Y-m-d H:i:s', strtotime( $T . ' UTC' ) + 3600 ), 3600, 0, true ) === null );
$ok( 'a one-hour paper opening exactly one hour BEFORE another opens is not a clash (it ends as the other begins)', $svc2->find_clash( $S, (int) $cl['id'], gmdate( 'Y-m-d H:i:s', strtotime( $T . ' UTC' ) - 3600 ), 3600, 0, true ) === null );
$ok( 'one minute either side of those edges IS a clash', is_array( $svc2->find_clash( $S, (int) $cl['id'], gmdate( 'Y-m-d H:i:s', strtotime( $T . ' UTC' ) - 60 ), 3600, 0, true ) ) && is_array( $svc2->find_clash( $S, (int) $cl['id'], gmdate( 'Y-m-d H:i:s', strtotime( $T . ' UTC' ) + 3540 ), 3600, 0, true ) ) );
$n_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE school_id = $S" );
$wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'series_id' => $ser, 'subject_id' => $subj, 'class_id' => $cl['id'], 'level_id' => $cl['level_id'], 'question_count' => 4, 'total_marks' => 4, 'duration_seconds' => 3600, 'status' => 'closed', 'is_practice' => 0, 'scheduled_at' => $gmt( $now - 9 * 86400 ), 'closes_at' => $gmt( $now - 9 * 86400 + 7200 ) ] );
$third = (int) $wpdb->insert_id;
foreach ( $qs as $i => $q ) { $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $third, 'question_id' => $q, 'sort_order' => $i, 'marks' => 1 ] ); }
$n_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE school_id = $S" );
$rr = $svc2->retake_paper( $S, $third, $T, 3600, '' );
$ok( 'a retake opening at that exact time is REFUSED as a clash, and creates nothing', ( $rr['error'] ?? '' ) === 'clash' && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE school_id = $S" ) === $n_before, json_encode( $rr ) );

// ── cleanup ──────────────────────────────────────────────────────────────────────────────────────────────────
$in = static fn( array $a ) => $a ? implode( ',', array_map( 'intval', $a ) ) : '0';
$pids = $wpdb->get_col( "SELECT id FROM {$P}exam_papers WHERE subject_id = $subj" );
$aids = $wpdb->get_col( "SELECT id FROM {$P}attempts WHERE paper_id IN (" . $in( $pids ) . ")" );
$wpdb->query( "DELETE FROM {$P}attempt_answers WHERE attempt_id IN (" . $in( $aids ) . ")" );
$wpdb->query( "DELETE FROM {$P}assessment_scores WHERE subject_id = $subj" );
$wpdb->query( "DELETE FROM {$P}attempts WHERE paper_id IN (" . $in( $pids ) . ")" );
$wpdb->query( "DELETE FROM {$P}paper_invigilators WHERE paper_id IN (" . $in( $pids ) . ")" );
$wpdb->query( "DELETE FROM {$P}paper_questions WHERE paper_id IN (" . $in( $pids ) . ")" );
$wpdb->query( "DELETE FROM {$P}exam_papers WHERE subject_id = $subj" );
$wpdb->query( "DELETE FROM {$P}question_options WHERE question_id IN (" . $in( $made['q'] ) . ")" );
$wpdb->query( "DELETE FROM {$P}questions WHERE id IN (" . $in( $made['q'] ) . ")" );
$wpdb->query( "DELETE FROM {$P}enrollments WHERE id IN (" . $in( $made['enrol'] ) . ")" );
$wpdb->query( "DELETE FROM {$P}students WHERE id IN (" . $in( $made['students'] ) . ")" );
$wpdb->query( "DELETE FROM {$P}staff WHERE id IN (" . $in( $made['staff'] ) . ")" );
$wpdb->query( "DELETE FROM {$P}exam_series WHERE id IN (" . $in( $made['series'] ) . ")" );
$wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id IN (" . $in( $made['subjects'] ) . ")" );
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( $made['users'] as $u ) { wp_delete_user( (int) $u ); }
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}subjects_v2 WHERE code = '$tag'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}students WHERE last_name LIKE '{$tag}%'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}staff WHERE last_name LIKE '{$tag}%'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE '" . strtolower( $tag ) . "%'" );
$ok( 'cleanup left nothing behind', $left === 0, (string) $left );

echo "retake-integrity: $pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
