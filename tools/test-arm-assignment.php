<?php
/**
 * Splitting a class into arms. Run: wp eval-file tools/test-arm-assignment.php
 * Builds its own throwaway level, classes, students and scores in the first school, and removes them at the end.
 */
use EduCBTPro\Core\Schema;
use EduCBTPro\Services\ArmAssignmentService as A;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };

// ── pure rules
$f = [ 'class_id' => 1, 'level_id' => 10 ];
$t = [ 'class_id' => 2, 'level_id' => 10, 'active' => true ];
$ok( 'a clean move is allowed', A::refusal( $f, $t, true, 0 ) === '' );
$ok( 'not in the current session', A::refusal( $f, $t, false, 0 ) === 'Not enrolled in the current session.' );
$ok( 'same class', A::refusal( $f, [ 'class_id' => 1 ] + $t, true, 0 ) === 'Already in that class.' );
$ok( 'inactive target', str_contains( A::refusal( $f, [ 'active' => false ] + $t, true, 0 ), 'not active' ) );
$ok( 'a different level is refused and points to Promotion', str_contains( A::refusal( $f, [ 'level_id' => 11 ] + $t, true, 0 ), 'Promotion' ) );
$ok( 'a target with no level is refused', A::refusal( $f, [ 'level_id' => 0 ] + $t, true, 0 ) !== '' && A::refusal( [ 'class_id' => 1, 'level_id' => 0 ], [ 'level_id' => 0 ] + $t, true, 0 ) !== '' );
$ok( 'scores this term: refused, with the count', str_contains( A::refusal( $f, $t, true, 3 ), '3 scores' ) );
$ok( 'one score is singular', str_contains( A::refusal( $f, $t, true, 1 ), '1 score ' ) && ! str_contains( A::refusal( $f, $t, true, 1 ), '1 scores' ) );
$ok( 'the reason tells the office what to do', str_contains( A::refusal( $f, $t, true, 2 ), 'split before scores are recorded' ) );

// ── real flow
global $wpdb;
$P = $wpdb->prefix . 'educbt_'; $S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
$sess = ( new \EduCBTPro\Services\AcademicYearService() )->current_session( $S ); $SESSION = (int) $sess['id'];
$term = ( new \EduCBTPro\Services\AcademicYearService() )->current_term( $S ); $TERM = (int) ( $term['id'] ?? 0 );
$svc = new A();
$wpdb->insert( "{$P}schools", [ 'school_name' => 'ZZ Arm Other', 'school_code' => 'ZZ-ARM-TEST' ] ); $S2 = (int) $wpdb->insert_id;
$lv  = (int) $wpdb->get_var( "SELECT level_id FROM {$P}classes WHERE school_id = $S AND level_id > 0 LIMIT 1" );
$mk  = static function ( int $school, int $level, string $name, string $arm, string $status = 'active' ) use ( $wpdb, $P ) { $wpdb->insert( "{$P}classes", [ 'school_id' => $school, 'class_name' => $name, 'arm' => $arm, 'display_name' => $name . $arm, 'level_id' => $level, 'status' => $status ] ); return (int) $wpdb->insert_id; };
$ZLV = 99000 + random_int( 1, 900 ); // a level of its own, so nothing else shares it
$BASE = $mk( $S, $ZLV, 'ZZ SS9', '' ); $ARM_A = $mk( $S, $ZLV, 'ZZ SS9', 'A' ); $ARM_B = $mk( $S, $ZLV, 'ZZ SS9', 'B' ); $ARM_OFF = $mk( $S, $ZLV, 'ZZ SS9', 'X', 'inactive' );
$OTHER_LEVEL = $mk( $S, $ZLV + 1, 'ZZ SS8', 'A' ); $FOREIGN = $mk( $S2, $ZLV, 'ZZ SS9', 'A' );
$student = static function ( string $first ) use ( $wpdb, $P, $S, $SESSION, $BASE ) {
    $wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => 'ZZARM' . random_int( 1000, 999999 ), 'registration_number' => 'ZZR' . random_int( 1000, 999999 ) . $first, 'first_name' => $first, 'last_name' => 'ArmTest', 'status' => 'active' ] ); $id = (int) $wpdb->insert_id;
    $wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $id, 'class_id' => $BASE, 'session_id' => $SESSION, 'status' => 'active' ] );
    return [ $id, (int) $wpdb->insert_id ];
};
[ $s1, $e1 ] = $student( 'One' ); [ $s2, $e2 ] = $student( 'Two' ); [ $s3, $e3 ] = $student( 'Three' ); [ $s4, $e4 ] = $student( 'Four' );
$subj = (int) $wpdb->get_var( "SELECT id FROM {$P}subjects_v2 WHERE school_id = $S LIMIT 1" );
$wpdb->insert( "{$P}student_subjects", [ 'school_id' => $S, 'student_id' => $s1, 'subject_id' => $subj, 'session_id' => $SESSION ] );
$wpdb->insert( "{$P}assessment_scores", [ 'school_id' => $S, 'student_id' => $s3, 'subject_id' => $subj, 'class_id' => $BASE, 'session_id' => $SESSION, 'term_id' => $TERM, 'component_id' => 0, 'score' => 12, 'max_score' => 20 ] ); $score3 = (int) $wpdb->insert_id;
$cls = static fn ( int $e ) => (int) $wpdb->get_var( "SELECT class_id FROM {$P}enrollments WHERE id = $e" );

$tg = $svc->arm_targets( $S, $BASE );
$ok( 'targets: the arms of the same level only', array_column( $tg, 'id' ) === [ $ARM_A, $ARM_B ] || ( count( $tg ) === 2 && in_array( $ARM_A, array_column( $tg, 'id' ), true ) && in_array( $ARM_B, array_column( $tg, 'id' ), true ) ), json_encode( $tg ) );
$ok( 'targets: not the class itself, not an inactive arm, not another level, not another school', ! in_array( $BASE, array_column( $tg, 'id' ), true ) && ! in_array( $ARM_OFF, array_column( $tg, 'id' ), true ) && ! in_array( $OTHER_LEVEL, array_column( $tg, 'id' ), true ) && ! in_array( $FOREIGN, array_column( $tg, 'id' ), true ) );

$r = $svc->assign( $S, [ $s1, $s2 ], $ARM_A, 1 );
$ok( 'moves two students', $r['success'] && $r['moved'] === 2 && $r['skipped'] === [], json_encode( $r ) );
$ok( 'they are now in the arm', $cls( $e1 ) === $ARM_A && $cls( $e2 ) === $ARM_A );
$ok( 'the SAME enrolment row was kept (history stays attached)', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}enrollments WHERE student_id IN ($s1,$s2)" ) === 2 );
$ok( 'their subject registration is untouched', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}student_subjects WHERE student_id = $s1" ) === 1 );
$ok( 'the enrolment is still active, not "transferred"', $wpdb->get_var( "SELECT status FROM {$P}enrollments WHERE id = $e1" ) === 'active' );
$ok( 'each move is written to the audit log', (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$P}audit_logs WHERE school_id = %d AND action = 'student_arm_assigned' AND object_id IN (%d,%d)", $S, $e1, $e2 ) ) === 2 );

$r = $svc->assign( $S, [ $s3, $s4 ], $ARM_B, 1 );
$ok( 'a student with scores this term is refused, the other moves', $r['success'] && $r['moved'] === 1 && count( $r['skipped'] ) === 1 && $r['skipped'][0]['student_id'] === $s3, json_encode( $r ) );
$ok( '...with the reason', str_contains( $r['skipped'][0]['reason'] ?? '', 'score' ) );
$ok( 'the refused student stayed, and their score is untouched', $cls( $e3 ) === $BASE && (int) $wpdb->get_var( "SELECT class_id FROM {$P}assessment_scores WHERE id = $score3" ) === $BASE );
$ok( 'the other one moved', $cls( $e4 ) === $ARM_B );

$r = $svc->assign( $S, [ $s1 ], $ARM_B, 1 );
$ok( 'moving an arm student to another arm of the level is allowed (a correction)', $r['moved'] === 1 && $cls( $e1 ) === $ARM_B );
$r = $svc->assign( $S, [ $s1 ], $OTHER_LEVEL, 1 );
$ok( 'another level is refused', $r['moved'] === 0 && str_contains( $r['skipped'][0]['reason'] ?? '', 'Promotion' ) && $cls( $e1 ) === $ARM_B );
$r = $svc->assign( $S, [ $s2 ], $ARM_OFF, 1 );
$ok( 'an inactive arm is refused', $r['moved'] === 0 && $cls( $e2 ) === $ARM_A );
$r = $svc->assign( $S, [ $s2 ], $FOREIGN, 1 );
$ok( 'another school\'s class is refused outright', ! $r['success'] && $cls( $e2 ) === $ARM_A, json_encode( $r ) );
$r = $svc->assign( $S, [ $s2 ], 99999999, 1 );
$ok( 'a class that does not exist is refused', ! $r['success'] );
$r = $svc->assign( $S, [], $ARM_A, 1 );
$ok( 'no students ticked is refused with a plain message', ! $r['success'] && str_contains( $r['error'], 'Tick' ) );
$r = $svc->assign( $S, [ $s2, $s2, $s2 ], $ARM_B, 1 );
$ok( 'the same student listed three times moves once', $r['moved'] === 1 && $cls( $e2 ) === $ARM_B );

// a student from another school can never be moved by this school's office
$wpdb->insert( "{$P}students", [ 'school_id' => $S2, 'admission_number' => 'ZZARMF' . random_int( 1000, 99999 ), 'registration_number' => 'ZZRF' . random_int( 1000, 99999 ), 'first_name' => 'Foreign', 'last_name' => 'ArmTest', 'status' => 'active' ] ); $sf = (int) $wpdb->insert_id;
$r = $svc->assign( $S, [ $sf ], $ARM_A, 1 );
$ok( 'a student of another school is skipped as not ours', $r['moved'] === 0 && ( $r['skipped'][0]['reason'] ?? '' ) === 'Not a student of this school.' );

// scope: a class teacher may only move within their own classes
$r = $svc->assign( $S, [ $s4 ], $ARM_A, 1, [ $ARM_B ] );
$ok( 'a teacher cannot move students into a class they do not manage', ! $r['success'] && $cls( $e4 ) === $ARM_B );
$r = $svc->assign( $S, [ $s4 ], $ARM_B, 1, [ $BASE ] );
$ok( 'nor out of one they do not manage', $r['moved'] === 0 );
$r = $svc->assign( $S, [ $s4 ], $BASE, 1, [ $BASE, $ARM_B ] );
$ok( 'inside their own classes it works', $r['moved'] === 1 && $cls( $e4 ) === $BASE );

// a student not enrolled this session
$wpdb->update( "{$P}enrollments", [ 'session_id' => $SESSION + 9999 ], [ 'id' => $e4 ] );
$r = $svc->assign( $S, [ $s4 ], $ARM_A, 1 );
$ok( 'a student not enrolled this session is skipped', $r['moved'] === 0 && ( $r['skipped'][0]['reason'] ?? '' ) === 'Not enrolled in the current session.' );
$wpdb->update( "{$P}enrollments", [ 'session_id' => $SESSION, 'status' => 'withdrawn' ], [ 'id' => $e4 ] );
$r = $svc->assign( $S, [ $s4 ], $ARM_A, 1 );
$ok( 'a withdrawn student is never moved', $r['moved'] === 0 );

// tidy
$ids = implode( ',', [ $s1, $s2, $s3, $s4, $sf ] );
$wpdb->query( "DELETE FROM {$P}assessment_scores WHERE student_id IN ($ids)" ); $wpdb->query( "DELETE FROM {$P}student_subjects WHERE student_id IN ($ids)" );
$wpdb->query( "DELETE FROM {$P}enrollments WHERE student_id IN ($ids)" ); $wpdb->query( "DELETE FROM {$P}students WHERE id IN ($ids)" );
$wpdb->query( "DELETE FROM {$P}audit_logs WHERE action = 'student_arm_assigned' AND object_id IN ($e1,$e2,$e3,$e4)" );
$wpdb->query( "DELETE FROM {$P}classes WHERE id IN ($BASE,$ARM_A,$ARM_B,$ARM_OFF,$OTHER_LEVEL,$FOREIGN)" ); $wpdb->query( "DELETE FROM {$P}schools WHERE id = $S2" );
echo "\n$pass passed, $fail failed\n";
