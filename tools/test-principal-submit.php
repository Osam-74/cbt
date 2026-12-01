<?php
/**
 * A principal, vice principal or exam officer who has been given a subject can submit it for approval.
 * Run: wp eval-file tools/test-principal-submit.php
 *
 * Runs the real code as real accounts (a principal and a teacher). Builds its own subject, class level and question sets, all
 * marked ZZPS, and removes every one at the end.
 *
 * The rule under test:
 *   - A subject given to a principal: they submit it like a teacher, and their own questions start pending, not approved.
 *   - A subject NOT given to them (prepared for a teacher): they still cannot submit it, and their questions still approve
 *     as they are typed, exactly as before. The teacher sees it as a draft and submits it.
 *   - Submitting never approves anything. Approving stays a separate step that only the approve capability allows.
 *   - A teacher gains nothing: no approval power, no submitting subjects that are not theirs.
 */
use EduCBTPro\Core\Capabilities;
use EduCBTPro\Core\Gate;
use EduCBTPro\Services\QuestionSetService;

global $wpdb;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
if ( $S <= 0 ) { echo "no school on this site\n"; exit( 1 ); }
$wpdb->suppress_errors( true );

$principal = get_user_by( 'login', 'zzcb_officer' );
$teacher   = get_user_by( 'login', 'zzcb_teacher' );
if ( ! $principal || ! $teacher ) { echo "needs the zzcb_officer (principal) and zzcb_teacher accounts\n"; exit( 1 ); }
$p_staff = (int) $wpdb->get_var( "SELECT id FROM {$P}staff WHERE wp_user_id = {$principal->ID}" );
$t_staff = (int) $wpdb->get_var( "SELECT id FROM {$P}staff WHERE wp_user_id = {$teacher->ID}" );

$ys   = new \EduCBTPro\Services\AcademicYearService();
$ses  = (int) ( $ys->current_session( $S )['id'] ?? 0 );
$term = (int) ( $ys->current_term( $S )['id'] ?? 0 );
$cl   = $wpdb->get_row( "SELECT id, level_id, department_id FROM {$P}classes WHERE school_id = $S AND status = 'active' ORDER BY id LIMIT 1", ARRAY_A );
$tag  = 'ZZPS' . random_int( 1000, 9999 );

$subs = []; $sets = []; $assign = [];
// A CA test is objective only and submitted on its own, so no theory half is demanded. Its minimum still applies, so each set
// below is filled up to it.
$wpdb->insert( "{$P}exam_series", [ 'school_id' => $S, 'session_id' => $ses, 'term_id' => $term, 'title' => $tag, 'series_type' => 'ca_test', 'status' => 'draft' ] );
$ser = (int) $wpdb->insert_id;
$min = ( new \EduCBTPro\Services\QuestionSetService() )->get_min_required( $S, 0, (int) $cl['level_id'], 'objective' );
$mk_subject = static function ( string $label ) use ( $wpdb, $P, $S, $tag, &$subs ): int {
    $wpdb->insert( "{$P}subjects_v2", [ 'school_id' => $S, 'name' => "$tag $label", 'code' => $tag . strtoupper( $label ), 'status' => 'active' ] );
    return $subs[] = (int) $wpdb->insert_id;
};
$mk_set = static function ( int $subj, int $by ) use ( $wpdb, $P, $S, $ses, $term, $cl, $ser, &$sets ): int {
    $wpdb->insert( "{$P}question_sets", [
        'school_id' => $S, 'session_id' => $ses, 'term_id' => $term, 'subject_id' => $subj, 'level_id' => (int) $cl['level_id'],
        'department_id' => (int) $cl['department_id'], 'exam_type' => 'objective', 'status' => 'draft', 'delivery_mode' => 'cbt',
        'teacher_id' => $by, 'default_marks' => 1, 'min_required' => 1, 'series_id' => $ser,
    ] );
    return $sets[] = (int) $wpdb->insert_id;
};
$give = static function ( int $staff, int $subj ) use ( $wpdb, $P, $S, $cl, &$assign ): void {
    $wpdb->insert( "{$P}staff_assignments", [ 'school_id' => $S, 'staff_id' => $staff, 'class_id' => (int) $cl['id'], 'subject_id' => $subj, 'assignment_type' => 'subject_teacher', 'status' => 'active' ] );
    $assign[] = (int) $wpdb->insert_id;
};
$as = static function ( $user ): void {
    wp_set_current_user( $user->ID );
    // Scope remembers who the actor is for as long as the object lives, so each change of person gets a fresh one, and the
    // Gate (which keeps its own) is handed it through its test seam.
    \EduCBTPro\Core\Gate::set_scope( new \EduCBTPro\Core\Scope() );
};
$q = static function ( int $set ) use ( $wpdb, $P ) { return (array) $wpdb->get_results( "SELECT approval_status FROM {$P}questions WHERE question_set_id = $set", ARRAY_A ); };
$status = static function ( int $set ) use ( $wpdb, $P ) { return (string) $wpdb->get_var( "SELECT status FROM {$P}question_sets WHERE id = $set" ); };

// Subjects: OWN is given to the principal; OTHER is given to the teacher; MINE is the teacher's own.
$s_own = $mk_subject( 'Own' ); $s_other = $mk_subject( 'Other' ); $s_mine = $mk_subject( 'Mine' ); $s_own_b = $mk_subject( 'OwnB' ); $s_own_c = $mk_subject( 'OwnC' );
$give( $p_staff, $s_own ); $give( $t_staff, $s_other ); $give( $t_staff, $s_mine ); $give( $p_staff, $s_own_b ); $give( $p_staff, $s_own_c );
$set_own = $mk_set( $s_own, $p_staff ); $set_other = $mk_set( $s_other, $t_staff ); $set_mine = $mk_set( $s_mine, $t_staff );

$svc = new QuestionSetService();
$mcq = static fn( string $t ) => [ 'stem' => $t, 'marks' => 1, 'question_type' => 'single_choice', 'options' => [ [ 'text' => 'A', 'is_correct' => true ], [ 'text' => 'B' ], [ 'text' => 'C' ], [ 'text' => 'D' ] ], 'source_method' => 'manual' ];

$fill = static function ( int $set, int $staff, bool $can_approve ) use ( $svc, $mcq, $min, $tag, $S ): void {
    for ( $i = $svc->question_count( $set ); $i < $min; $i++ ) { $svc->add_question( $S, $set, $mcq( "$tag fill $i" ), $staff, $can_approve ); }
};

// ---------- the principal ----------
$as( $principal );
$ok( 'the principal really can approve (so the test is meaningful)', Gate::allows( Capabilities::APPROVE_QUESTIONS ) );
$ok( 'the principal is school-wide', ( new \EduCBTPro\Core\Scope() )->is_school_wide() );

$ok( 'a subject given to the principal: actor_teaches_set is true', $svc->actor_teaches_set( $S, $svc->get_set( $S, $set_own ) ) );
$ok( 'a subject given to a teacher: actor_teaches_set is false for the principal', ! $svc->actor_teaches_set( $S, $svc->get_set( $S, $set_other ) ) );
$ok( 'the set payload tells the page: own subject', ! empty( $svc->get_set( $S, $set_own )['actor_teaches'] ) );
$ok( 'the set payload tells the page: not their subject', empty( $svc->get_set( $S, $set_other )['actor_teaches'] ) );

// Authoring: own subject starts pending; someone else's subject approves as typed (unchanged).
$r1 = $svc->add_question( $S, $set_own, $mcq( "$tag own q" ), $p_staff, true );
$ok( 'the principal can write to their own subject', ! empty( $r1['success'] ), json_encode( $r1 ) );
$ok( 'and that question starts PENDING, not approved', array_column( $q( $set_own ), 'approval_status' ) === [ 'pending' ], json_encode( $q( $set_own ) ) );

$r2 = $svc->add_question( $S, $set_other, $mcq( "$tag other q" ), $p_staff, true );
$ok( 'the principal can still write for a teacher\'s subject', ! empty( $r2['success'] ), json_encode( $r2 ) );
$ok( 'and that question is approved as typed, exactly as before', array_column( $q( $set_other ), 'approval_status' ) === [ 'approved' ], json_encode( $q( $set_other ) ) );

// Submitting.
$fill( $set_own, $p_staff, true );
$sub = $svc->submit_set( $S, $set_own, $p_staff );
$ok( 'the principal can submit their own subject', ! empty( $sub['success'] ), json_encode( $sub ) );
$ok( 'it is now submitted, not approved', $status( $set_own ) === 'submitted', $status( $set_own ) );
$ok( 'submitting approved none of the questions', ! in_array( 'approved', array_column( $q( $set_own ), 'approval_status' ), true ), json_encode( array_count_values( array_column( $q( $set_own ), 'approval_status' ) ) ) );

// The controller: same answer through the real endpoint.
$req = static function ( int $id ) { $r = new WP_REST_Request( 'POST', "/educbt/v1/question-sets/$id/submit" ); $r->set_param( 'set_id', $id ); return $r; };
$ctl = new \EduCBTPro\Api\QuestionController();
$mk_set2 = $mk_set( $s_own_b, $p_staff ); $fill( $mk_set2, $p_staff, true );
$res = $ctl->submit_set( $req( $mk_set2 ) );
$ok( 'endpoint: the principal submits their own subject', is_array( $res ) && ! empty( $res['success'] ), json_encode( $res ) );
$res = $ctl->submit_set( $req( $set_other ) );
$ok( 'endpoint: the principal still cannot submit a teacher\'s subject', is_array( $res ) && empty( $res['success'] ) && ( $res['error'] ?? '' ) === 'reviewers_cannot_submit', json_encode( $res ) );
$ok( 'and that set stays a draft for its teacher', $status( $set_other ) === 'draft', $status( $set_other ) );

// A subject the principal teaches in ANOTHER level is not theirs for this set.
$other_level = (int) $wpdb->get_var( "SELECT level_id FROM {$P}classes WHERE school_id = $S AND status = 'active' AND level_id <> " . (int) $cl['level_id'] . " LIMIT 1" );
if ( $other_level > 0 ) {
    $probe = $svc->get_set( $S, $set_own ); $probe['level_id'] = $other_level; $probe['department_id'] = 0;
    $ok( 'the same subject in a level they do not teach is not theirs', ! $svc->actor_teaches_set( $S, $probe ) );
}

// Approval is still a separate step and still available to the principal.
$ok( 'the principal still holds the approve capability afterwards', Gate::allows( Capabilities::APPROVE_QUESTIONS ) );

// ---------- the teacher ----------
$as( $teacher );
$ok( 'the teacher is NOT school-wide', ! ( new \EduCBTPro\Core\Scope() )->is_school_wide() );
$ok( 'the teacher has NO approve capability', ! Gate::allows( Capabilities::APPROVE_QUESTIONS ) );
$ok( 'the teacher\'s own set carries actor_teaches false (no special case needed)', empty( $svc->get_set( $S, $set_mine )['actor_teaches'] ) );

$rt = $svc->add_question( $S, $set_mine, $mcq( "$tag teacher q" ), $t_staff, Gate::allows( Capabilities::APPROVE_QUESTIONS ) );
$ok( 'a teacher\'s question is pending', ! empty( $rt['success'] ) && array_column( $q( $set_mine ), 'approval_status' ) === [ 'pending' ], json_encode( $q( $set_mine ) ) );
$fill( $set_mine, $t_staff, false );
$res = $ctl->submit_set( $req( $set_mine ) );
$ok( 'endpoint: the teacher submits their own subject as always', is_array( $res ) && ! empty( $res['success'] ), json_encode( $res ) );

// The teacher cannot submit the principal's subject (unchanged by this work).
$res = $svc->submit_set( $S, $set_own, $t_staff );
$ok( 'the teacher cannot submit the principal\'s subject', empty( $res['success'] ), json_encode( $res ) );
$set_own2 = $mk_set( $s_own_c, $p_staff ); $fill( $set_own2, $p_staff, false );
$res = $svc->submit_set( $S, $set_own2, $t_staff );
$ok( 'a draft of a subject that is not the teacher\'s is refused for the teacher (not_assigned)', empty( $res['success'] ) && ( $res['error'] ?? '' ) === 'not_assigned', json_encode( $res ) );

// The approval endpoints stay closed to a teacher, and open to the principal.
$routes = rest_get_server()->get_routes();
$gate = static function ( string $route ) use ( $routes ) {
    foreach ( ( $routes[ $route ] ?? [] ) as $h ) { $cb = $h['permission_callback'] ?? null; if ( is_callable( $cb ) ) { return (bool) call_user_func( $cb, new WP_REST_Request( 'POST', $route ) ); } }
    return null;
};
foreach ( [ '/educbt/v1/questions/decide', '/educbt/v1/review-queue' ] as $route ) {
    $ok( "route $route exists", $gate( $route ) !== null );
    $ok( "route $route refuses the teacher", $gate( $route ) === false );
}
$as( $principal );
foreach ( [ '/educbt/v1/questions/decide', '/educbt/v1/review-queue' ] as $route ) { $ok( "route $route still admits the principal", $gate( $route ) === true ); }

// ---------- the principal, other roles ----------
foreach ( [ Capabilities::ROLE_VICE_PRINCIPAL, Capabilities::ROLE_EXAM_OFFICER ] as $role ) {
    $role_obj = get_role( $role );
    $ok( "$role is school-wide", in_array( $role, Capabilities::school_wide_roles(), true ) );
    $ok( "$role can approve, so the same rule covers them", $role_obj && $role_obj->has_cap( Capabilities::APPROVE_QUESTIONS ) );
}

// ---------- tidy ----------
$wpdb->query( 'DELETE FROM ' . $P . 'questions WHERE question_set_id IN (' . implode( ',', $sets ) . ')' );
$wpdb->query( 'DELETE FROM ' . $P . 'question_sets WHERE id IN (' . implode( ',', $sets ) . ')' );
$wpdb->query( 'DELETE FROM ' . $P . 'staff_assignments WHERE id IN (' . implode( ',', $assign ) . ')' );
$wpdb->query( 'DELETE FROM ' . $P . 'subjects_v2 WHERE id IN (' . implode( ',', $subs ) . ')' );
wp_set_current_user( 0 );

echo "principal-submit: $pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
