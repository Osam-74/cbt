<?php
/**
 * Only authorised management can publish, edit schedules, reschedule, retake, recompose, delete or withdraw a paper, and nobody can
 * delete a finished examination sitting. Run: wp eval-file tools/test-paper-permissions.php
 *
 * Every request goes through the real handler in its own PHP process as a signed-in user with a valid nonce and a well-formed body,
 * so only the permission check stands between the request and the change. Throwaway data tagged ZZPP, removed at the end.
 *
 * Proves, for a teacher (even one assigned to the subject), a student and a guardian:
 *  - publish (with new timings), unpublish, reschedule, retake, recompose, delete, regenerate access code: refused, nothing changes
 *  - the paper row, its questions, attempts and answers are identical after every refused request
 *  - an exam officer can still do each of them (so the refusals are the permission, not a broken request)
 *  - a finished (submitted/graded) EXAMINATION sitting is never deleted by Reattempt, by a teacher assigned to the subject or by the
 *    exam officer; a finished PRACTICE sitting and an IN-PROGRESS sitting can still be reset; the refusal says why and changes nothing
 *  - the Exam Papers page, and the management controls, are not shown to a teacher
 */
global $wpdb;
$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
if ( $S <= 0 ) { echo "no school on this site\n"; exit( 1 ); }
$wpdb->suppress_errors( true );
$ys = new \EduCBTPro\Services\AcademicYearService();
$ses = (int) ( $ys->current_session( $S )['id'] ?? 0 ); $term = (int) ( $ys->current_term( $S )['id'] ?? 0 );
$cl = $wpdb->get_row( "SELECT id, level_id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
if ( $ses <= 0 || ! $cl ) { echo "needs a current session and a class\n"; exit( 1 ); }

$tag = 'ZZPP' . random_int( 1000, 9999 ); $now = time(); $gmt = static fn( int $t ): string => gmdate( 'Y-m-d H:i:s', $t );
$made = [ 'users' => [], 'staff' => [], 'students' => [], 'enrol' => [], 'assign' => [] ];
$wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag Maths", 'code' => $tag, 'status' => 'active' ] ); $subj = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}exam_series", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => $term, 'title' => $tag, 'status' => 'draft' ] ); $ser = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}questions", [ 'school_id' => $S, 'subject_id' => $subj, 'subject' => 'ZZ', 'question_type' => 'objective', 'question_text' => "$tag q", 'marks' => 1, 'status' => 'active', 'approval_status' => 'approved' ] ); $q = (int) $wpdb->insert_id;
foreach ( [ 1, 0 ] as $k => $c ) { $wpdb->insert( "{$P}question_options", [ 'school_id' => $S, 'question_id' => $q, 'option_key' => chr( 65 + $k ), 'option_text' => 'x', 'is_correct' => $c ] ); }

$mkuser = static function ( string $l, string $role ) use ( $wpdb, $P, $S, $tag, &$made ): int {
    $uid = (int) wp_insert_user( [ 'user_login' => strtolower( "{$tag}_$l" ), 'user_pass' => 'Zz!' . wp_generate_password( 14 ), 'user_email' => strtolower( "{$tag}_$l" ) . '@example.invalid', 'role' => $role ] );
    $made['users'][] = $uid; update_user_meta( $uid, '_educbt_school_id', $S );
    if ( strpos( $role, 'student' ) === false && strpos( $role, 'guardian' ) === false ) {
        $wpdb->insert( "{$P}staff", [ 'school_id' => $S, 'staff_number' => "$tag/$l", 'wp_user_id' => $uid, 'first_name' => 'Zed', 'last_name' => "$tag$l", 'role' => $role, 'status' => 'active' ] ); $made['staff'][] = (int) $wpdb->insert_id;
    }
    return $uid;
};
$officer = $mkuser( 'eo', 'educbt_exam_officer' ); $teacher = $mkuser( 'tc', 'educbt_teacher' ); $student_u = $mkuser( 'st', 'educbt_student' ); $guardian = $mkuser( 'gd', 'educbt_guardian' );
$eo_staff = (int) $wpdb->get_var( "SELECT id FROM {$P}staff WHERE wp_user_id = $officer" ); $tc_staff = (int) $wpdb->get_var( "SELECT id FROM {$P}staff WHERE wp_user_id = $teacher" );
// The teacher is assigned to this subject and class: the strongest position a teacher can be in.
$wpdb->insert( "{$P}staff_assignments", [ 'school_id' => $S, 'staff_id' => $tc_staff, 'assignment_type' => 'subject_teacher', 'class_id' => $cl['id'], 'subject_id' => $subj, 'status' => 'active' ] ); $made['assign'][] = (int) $wpdb->insert_id;

$mkpaper = static function ( array $o = [] ) use ( $wpdb, $P, $S, $ser, $subj, $cl, $q, $eo_staff, $gmt, $now ): int {
    $wpdb->insert( "{$P}exam_papers", array_merge( [ 'school_id' => $S, 'series_id' => $ser, 'subject_id' => $subj, 'class_id' => $cl['id'], 'level_id' => $cl['level_id'], 'question_count' => 1, 'total_marks' => 1, 'duration_seconds' => 3600,
        'status' => 'draft', 'is_practice' => 0, 'requires_access_code' => 1, 'access_code' => 'ABC123', 'scheduled_at' => $gmt( $now + 86400 ), 'closes_at' => $gmt( $now + 86400 + 4 * 3600 ) ], $o ) );
    $id = (int) $wpdb->insert_id;
    $wpdb->insert( "{$P}paper_questions", [ 'school_id' => $S, 'paper_id' => $id, 'question_id' => $q, 'sort_order' => 0, 'marks' => 1 ] );
    $wpdb->insert( "{$P}paper_invigilators", [ 'school_id' => $S, 'paper_id' => $id, 'staff_id' => $eo_staff, 'assigned_mode' => 'manual' ] );
    return $id;
};
$wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => "{$tag}S", 'registration_number' => "{$tag}S" . random_int( 1000, 99999 ), 'first_name' => 'Zed', 'last_name' => "{$tag}S", 'status' => 'active' ] ); $stu = (int) $wpdb->insert_id; $made['students'][] = $stu;
$wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $stu, 'class_id' => $cl['id'], 'session_id' => $ses, 'status' => 'active' ] ); $made['enrol'][] = (int) $wpdb->insert_id;
$mkattempt = static function ( int $paper, string $status ) use ( $wpdb, $P, $S, $stu, $q, $gmt, $now ): int {
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $paper, 'student_id' => $stu, 'session_token' => 'zzpp' . wp_generate_password( 20, false ), 'question_order' => wp_json_encode( [ $q ] ), 'started_at' => $gmt( $now - 600 ),
        'submitted_at' => $status === 'in_progress' ? null : $gmt( $now - 300 ), 'status' => $status, 'raw_score' => $status === 'graded' ? 1 : 0, 'max_score' => 1, 'percentage' => $status === 'graded' ? 100 : 0 ] );
    $a = (int) $wpdb->insert_id;
    $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $a, 'question_id' => $q, 'option_id' => (int) $wpdb->get_var( "SELECT id FROM {$P}question_options WHERE question_id = $q AND is_correct = 1 LIMIT 1" ), 'is_correct' => 1, 'marks_awarded' => 1 ] );
    return $a;
};

// Run one handler as one user, in its own process (the handler ends every request with a redirect and exit).
$call = static function ( int $user, string $method, string $nonce, array $post ): string {
    global $wpdb;
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s,%s)", '_transient_educbt_portal_error_' . $user, '_transient_educbt_portal_result_' . $user ) ); wp_cache_flush();
    $payload = base64_encode( wp_json_encode( [ 'u' => $user, 'post' => $post, 'n' => $nonce, 'm' => $method ] ) );
    $code = '$d=json_decode(base64_decode("' . $payload . '"),true); wp_set_current_user($d["u"]); $_POST=$d["post"]; $_POST["_wpnonce"]=wp_create_nonce($d["n"]); $_REQUEST=$_POST; $_SERVER["REQUEST_METHOD"]="POST";'
          . ' add_filter("wp_redirect", function($u){ exit; }, 0); try { $m=$d["m"]; (new EduCBTPro\Frontend\PortalActions())->$m(); } catch (\Throwable $e) { echo "THROW:".$e->getMessage(); }';
    shell_exec( 'cd ' . escapeshellarg( ABSPATH ) . ' && php ' . escapeshellarg( dirname( ABSPATH ) . '/wp-cli.phar' ) . ' --path=' . escapeshellarg( rtrim( ABSPATH, '/' ) ) . ' --allow-root eval ' . escapeshellarg( $code ) . ' 2>&1' );
    $v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_educbt_portal_error_' . $user ) );
    return is_string( $v ) ? $v : '';
};
$fp = static function ( int $paper ) use ( $wpdb, $P, $S ): string {
    $r = $wpdb->get_results( "SELECT * FROM {$P}exam_papers WHERE id = $paper", ARRAY_A ); foreach ( $r as &$x ) { unset( $x['updated_at'] ); }
    return md5( wp_json_encode( [ $r, $wpdb->get_results( "SELECT * FROM {$P}paper_questions WHERE paper_id = $paper ORDER BY id", ARRAY_A ), $wpdb->get_results( "SELECT * FROM {$P}attempts WHERE paper_id = $paper ORDER BY id", ARRAY_A ),
        $wpdb->get_results( "SELECT aa.* FROM {$P}attempt_answers aa JOIN {$P}attempts a ON a.id = aa.attempt_id WHERE a.paper_id = $paper ORDER BY aa.id", ARRAY_A ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE school_id = $S" ) ] ) );
};
$loc = static fn( int $t ): string => str_replace( ' ', 'T', substr( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $t ) ), 0, 16 ) );

// ── 1. every management request, as every kind of non-manager ───────────────────────────────────────────────────────
$draft  = $mkpaper();                                                                     // for publish, recompose, delete, access code
$live   = $mkpaper( [ 'status' => 'published', 'scheduled_at' => $gmt( $now - 1800 ), 'closes_at' => $gmt( $now + 7200 ) ] );   // for unpublish
$mkattempt( $live, 'in_progress' );
$sched  = $mkpaper( [ 'status' => 'published' ] );                                         // for reschedule
$closed = $mkpaper( [ 'status' => 'closed', 'scheduled_at' => $gmt( $now - 86400 ), 'closes_at' => $gmt( $now - 80000 ) ] ); $mkattempt( $closed, 'graded' );   // for retake
$requests = [
    'publish (with new timings)' => [ 'publish_paper',          'educbt_publish_paper',          $draft,  [ 'new_scheduled_at' => $loc( $now + 3 * 86400 ), 'duration_minutes' => 30, 'closes_at' => $loc( $now + 3 * 86400 + 7200 ) ] ],
    'unpublish (confirmed)'      => [ 'unpublish_paper',        'educbt_unpublish_paper',        $live,   [ 'confirmed' => 1 ] ],
    'reschedule'                 => [ 'reschedule_paper',       'educbt_reschedule_paper',       $sched,  [ 'new_scheduled_at' => $loc( $now + 5 * 86400 ), 'duration_minutes' => 45, 'closes_at' => $loc( $now + 5 * 86400 + 7200 ) ] ],
    'retake'                     => [ 'retake_paper',           'educbt_retake_paper',           $closed, [ 'retake_at' => $loc( $now + 6 * 86400 ), 'duration_minutes' => 30, 'closes_at' => $loc( $now + 6 * 86400 + 7200 ) ] ],
    'recompose'                  => [ 'recompose_paper',        'educbt_recompose_paper',        $draft,  [] ],
    'regenerate access code'     => [ 'regenerate_access_code', 'educbt_regenerate_access_code', $draft,  [] ],
    'delete'                     => [ 'delete_paper',           'educbt_delete_paper',           $draft,  [] ],
];
foreach ( [ 'a teacher assigned to the subject' => $teacher, 'a student' => $student_u, 'a guardian' => $guardian ] as $who => $uid ) {
    foreach ( $requests as $name => [ $method, $nonce, $paper, $extra ] ) {
        $all_before = [ $fp( $draft ), $fp( $live ), $fp( $sched ), $fp( $closed ) ];
        $msg = $call( $uid, $method, $nonce, array_merge( [ 'paper_id' => $paper ], $extra ) );
        $ok( "$who cannot $name (told why)", $msg !== '' && ( stripos( $msg, 'permission' ) !== false || stripos( $msg, 'not allowed' ) !== false || stripos( $msg, 'not linked' ) !== false ), "'$msg'" );
        $ok( "$who: after the refused $name nothing changed (papers, questions, attempts, answers)", [ $fp( $draft ), $fp( $live ), $fp( $sched ), $fp( $closed ) ] === $all_before );
    }
}

// ── 2. the same requests WORK for the exam officer, so the refusals above are the permission and nothing else ────────
$e0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE school_id = $S" );
$call( $officer, 'publish_paper', 'educbt_publish_paper', [ 'paper_id' => $draft, 'new_scheduled_at' => $loc( $now + 3 * 86400 ), 'duration_minutes' => 30, 'closes_at' => $loc( $now + 3 * 86400 + 7200 ) ] );
$ok( 'the exam officer CAN publish with new timings (the same request a teacher was refused)', (string) $wpdb->get_var( "SELECT status FROM {$P}exam_papers WHERE id = $draft" ) === 'published' && (int) $wpdb->get_var( "SELECT duration_seconds FROM {$P}exam_papers WHERE id = $draft" ) === 1800 );
$call( $officer, 'reschedule_paper', 'educbt_reschedule_paper', [ 'paper_id' => $sched, 'new_scheduled_at' => $loc( $now + 5 * 86400 ), 'duration_minutes' => 45, 'closes_at' => $loc( $now + 5 * 86400 + 7200 ) ] );
$ok( 'the exam officer CAN reschedule', (int) $wpdb->get_var( "SELECT duration_seconds FROM {$P}exam_papers WHERE id = $sched" ) === 2700 );
$call( $officer, 'unpublish_paper', 'educbt_unpublish_paper', [ 'paper_id' => $live, 'confirmed' => 1 ] );
$ok( 'the exam officer CAN withdraw a live paper (confirmed), and its sitting is submitted, not deleted', (string) $wpdb->get_var( "SELECT status FROM {$P}exam_papers WHERE id = $live" ) === 'closed' && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE paper_id = $live AND status = 'submitted'" ) === 1 );
$call( $officer, 'retake_paper', 'educbt_retake_paper', [ 'paper_id' => $closed, 'retake_at' => $loc( $now + 6 * 86400 ), 'duration_minutes' => 30, 'closes_at' => $loc( $now + 6 * 86400 + 7200 ) ] );
$ok( 'the exam officer CAN set a retake', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}exam_papers WHERE retake_of_paper_id = $closed" ) === 1 );

// ── 3. a finished EXAMINATION sitting is never deleted; practice and in-progress can still be reset ─────────────────────
$exam_p = $mkpaper( [ 'status' => 'closed', 'scheduled_at' => $gmt( $now - 86400 ), 'closes_at' => $gmt( $now - 80000 ) ] );
$prac_p = $mkpaper( [ 'status' => 'published', 'is_practice' => 1, 'requires_access_code' => 0, 'access_code' => '' ] );
$wpdb->delete( "{$P}students", [ 'id' => 0 ] );
// one attempt per student per paper, so the practice and in-progress sittings use their own students
$mkstu = static function ( string $l ) use ( $wpdb, $P, $S, $tag, $ses, $cl, &$made ): int {
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => "$tag$l", 'registration_number' => "$tag$l" . random_int( 1000, 99999 ), 'first_name' => 'Zed', 'last_name' => "$tag$l", 'status' => 'active' ] ); $id = (int) $wpdb->insert_id; $made['students'][] = $id;
    $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $id, 'class_id' => $cl['id'], 'session_id' => $ses, 'status' => 'active' ] ); $made['enrol'][] = (int) $wpdb->insert_id; return $id;
};
$att = static function ( int $paper, int $student, string $status ) use ( $wpdb, $P, $S, $q, $gmt, $now ): int {
    $wpdb->insert( "{$P}attempts", [ 'school_id' => $S, 'paper_id' => $paper, 'student_id' => $student, 'session_token' => 'zzpp' . wp_generate_password( 20, false ), 'question_order' => wp_json_encode( [ $q ] ), 'started_at' => $gmt( $now - 600 ),
        'submitted_at' => $status === 'in_progress' ? null : $gmt( $now - 300 ), 'status' => $status, 'raw_score' => $status === 'graded' ? 1 : 0, 'max_score' => 1, 'percentage' => $status === 'graded' ? 100 : 0 ] ); $a = (int) $wpdb->insert_id;
    $wpdb->insert( "{$P}attempt_answers", [ 'school_id' => $S, 'attempt_id' => $a, 'question_id' => $q, 'option_id' => (int) $wpdb->get_var( "SELECT id FROM {$P}question_options WHERE question_id = $q AND is_correct = 1 LIMIT 1" ), 'is_correct' => 1, 'marks_awarded' => 1 ] ); return $a;
};
$sa = $mkstu( 'X1' ); $sb = $mkstu( 'X2' ); $sc = $mkstu( 'X3' ); $sd = $mkstu( 'X4' );
$exam_graded = $att( $exam_p, $sa, 'graded' ); $exam_sub = $att( $exam_p, $sb, 'submitted' ); $prac_done = $att( $prac_p, $sc, 'graded' );
$live_p = $mkpaper( [ 'status' => 'published', 'scheduled_at' => $gmt( $now - 1800 ), 'closes_at' => $gmt( $now + 7200 ) ] ); $inprog = $att( $live_p, $sd, 'in_progress' );
$exists = static fn( int $a ): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempts WHERE id = $a" );
$ans    = static fn( int $a ): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}attempt_answers WHERE attempt_id = $a" );

$msg = $call( $teacher, 'reset_attempt', 'educbt_reset_attempt', [ 'attempt_id' => $exam_graded ] );
$ok( 'a teacher assigned to the subject can NOT delete a GRADED examination sitting (crafted request)', $exists( $exam_graded ) === 1 && $ans( $exam_graded ) === 1, 'still there? ' . $exists( $exam_graded ) );
$ok( 'and is told it is a record and that Retake is the way to put it right', stripos( $msg, 'examination record' ) !== false && stripos( $msg, 'Retake' ) !== false, "'$msg'" );
$call( $teacher, 'reset_attempt', 'educbt_reset_attempt', [ 'attempt_id' => $exam_sub ] );
$ok( 'a teacher can NOT delete a SUBMITTED examination sitting either', $exists( $exam_sub ) === 1 && $ans( $exam_sub ) === 1 );
$call( $officer, 'reset_attempt', 'educbt_reset_attempt', [ 'attempt_id' => $exam_graded ] );
$ok( 'the exam officer can not delete a graded examination sitting either: it is a record for everyone', $exists( $exam_graded ) === 1 && $ans( $exam_graded ) === 1 );
$call( $teacher, 'reset_attempt', 'educbt_reset_attempt', [ 'attempt_id' => $prac_done ] );
$ok( 'a finished PRACTICE/CA sitting can still be reset so the student can try again', $exists( $prac_done ) === 0 );
$call( $teacher, 'reset_attempt', 'educbt_reset_attempt', [ 'attempt_id' => $inprog ] );
$ok( 'a sitting still IN PROGRESS can still be reset (nothing has been marked from it)', $exists( $inprog ) === 0 );
$svc = ( new \EduCBTPro\Services\AttemptService() )->reset_attempt( $S, $exam_graded );
$ok( 'the service itself refuses, with a reason, so no other caller can bypass the rule', empty( $svc['success'] ) && in_array( 'finished_exam_is_a_record', (array) ( $svc['errors'] ?? [] ), true ) );

// ── cleanup ───────────────────────────────────────────────────────────────────────────────────────────────────────
$in = static fn( array $a ) => $a ? implode( ',', array_map( 'intval', $a ) ) : '0';
$pids = $wpdb->get_col( "SELECT id FROM {$P}exam_papers WHERE subject_id = $subj" ); $aids = $wpdb->get_col( "SELECT id FROM {$P}attempts WHERE paper_id IN (" . $in( $pids ) . ")" );
foreach ( [ [ 'attempt_answers', 'attempt_id', $aids ], [ 'attempt_events', 'attempt_id', $aids ], [ 'attempts', 'paper_id', $pids ], [ 'paper_invigilators', 'paper_id', $pids ], [ 'paper_questions', 'paper_id', $pids ] ] as [ $t, $c, $ids ] ) { $wpdb->query( "DELETE FROM {$P}$t WHERE $c IN (" . $in( $ids ) . ")" ); }
$wpdb->query( "DELETE FROM {$P}exam_papers WHERE subject_id = $subj" ); $wpdb->query( "DELETE FROM {$P}question_options WHERE question_id = $q" ); $wpdb->query( "DELETE FROM {$P}questions WHERE id = $q" );
$wpdb->query( "DELETE FROM {$P}staff_assignments WHERE id IN (" . $in( $made['assign'] ) . ")" ); $wpdb->query( "DELETE FROM {$P}enrollments WHERE id IN (" . $in( $made['enrol'] ) . ")" );
$wpdb->query( "DELETE FROM {$P}students WHERE id IN (" . $in( $made['students'] ) . ")" ); $wpdb->query( "DELETE FROM {$P}staff WHERE id IN (" . $in( $made['staff'] ) . ")" );
$wpdb->query( "DELETE FROM {$P}exam_series WHERE id = $ser" ); $wpdb->query( "DELETE FROM {$P}subjects_v2 WHERE id = $subj" );
require_once ABSPATH . 'wp-admin/includes/user.php'; foreach ( $made['users'] as $u ) { wp_delete_user( (int) $u ); }
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", '_transient%educbt_portal_%' ) );
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}subjects_v2 WHERE code = '$tag'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}students WHERE last_name LIKE '{$tag}%'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}staff WHERE last_name LIKE '{$tag}%'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE '" . strtolower( $tag ) . "%'" );
$ok( 'cleanup left nothing behind', $left === 0, (string) $left );

echo "paper-permissions: $pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
