<?php
/**
 * Teaching duties when a new session starts: the preview says what can carry over and why not; the copy is exact, harmless to the old
 * session, safe to repeat, all-or-nothing, and cannot be steered into another school's data.
 *   wp eval-file tools/test-duty-carry-over.php
 * Adds two test schools and REMOVES them again.
 */
global $wpdb, $pass, $fail; $pass = 0; $fail = 0;
function ok( $n, $c, $x = '' ) { global $pass, $fail; if ( $c ) { $pass++; echo "PASS  $n\n"; } else { $fail++; echo "FAIL  $n $x\n"; } }
use EduCBTPro\Services\DutyCarryOverService;
$pre = $wpdb->prefix . 'educbt_'; $A = $pre . 'staff_assignments'; $svc = new DutyCarryOverService();
$ids = [];
$mk = function ( string $table, array $row ) use ( $wpdb, $pre ) { $wpdb->insert( $pre . $table, $row ); return (int) $wpdb->insert_id; };
$school = function ( string $name ) use ( $mk ) { return $mk( 'schools', [ 'school_name' => $name, 'school_code' => strtoupper( substr( md5( $name . microtime() ), 0, 8 ) ) ] ); };

// two schools: the one under test, and an outsider whose data must stay out of reach
$S = $school( 'Duty Test School' ); $O = $school( 'Outsider School' ); $ids = [ $S, $O ];
$sess = function ( int $sid, string $t, int $cur = 0 ) use ( $mk ) { return $mk( 'academic_sessions', [ 'school_id' => $sid, 'title' => $t, 'is_current' => $cur ] ); };
$old = $sess( $S, '2025/2026', 1 ); $new = $sess( $S, '2026/2027' ); $oldO = $sess( $O, 'O 2025/2026', 1 ); $newO = $sess( $O, 'O 2026/2027' );
$lvl = fn( int $sid, string $c ) => $mk( 'class_levels', [ 'school_id' => $sid, 'name' => "Level $c", 'code' => $c, 'stage' => 'junior', 'level_order' => 1 ] );
$cls = fn( int $sid, int $lv, string $n, string $st = 'active' ) => $mk( 'classes', [ 'school_id' => $sid, 'level_id' => $lv, 'class_name' => $n, 'display_name' => $n, 'status' => $st ] );
$sub = fn( int $sid, string $n, string $c, string $st = 'active' ) => $mk( 'subjects_v2', [ 'school_id' => $sid, 'name' => $n, 'code' => $c, 'status' => $st ] );
$stf = fn( int $sid, string $f, string $l, string $num, string $st = 'active' ) => $mk( 'staff', [ 'school_id' => $sid, 'staff_number' => $num, 'first_name' => $f, 'last_name' => $l, 'status' => $st ] );
$lv = $lvl( $S, 'J1' ); $lvO = $lvl( $O, 'O1' );
$c1 = $cls( $S, $lv, 'JSS 1A' ); $c2 = $cls( $S, $lv, 'JSS 1B' ); $cGone = $cls( $S, $lv, 'JSS 1C', 'retired' ); $cO = $cls( $O, $lvO, 'O Class' );
$math = $sub( $S, 'Mathematics', 'MTH' ); $eng = $sub( $S, 'English', 'ENG' ); $subGone = $sub( $S, 'Latin', 'LAT', 'retired' ); $subO = $sub( $O, 'O Subject', 'OSB' );
$bello = $stf( $S, 'Tunde', 'Bello', 'S/1' ); $eze = $stf( $S, 'Ngozi', 'Eze', 'S/2' ); $left = $stf( $S, 'Old', 'Timer', 'S/3', 'inactive' ); $oStaff = $stf( $O, 'Out', 'Sider', 'O/1' );
$duty = function ( int $sid, int $st, string $type, ?int $c, ?int $s, int $sess, string $status = 'active' ) use ( $mk ) { return $mk( 'staff_assignments', [ 'school_id' => $sid, 'staff_id' => $st, 'assignment_type' => $type, 'class_id' => $c, 'subject_id' => $s, 'session_id' => $sess, 'status' => $status ] ); };

$d_math1 = $duty( $S, $bello, 'subject_teacher', $c1, $math, $old );     // ordinary: carries
$d_math2 = $duty( $S, $bello, 'subject_teacher', $c2, $math, $old );     // ordinary: carries
$d_ct1   = $duty( $S, $eze, 'class_teacher', $c1, null, $old );          // class teacher: carries
$d_eng   = $duty( $S, $eze, 'subject_teacher', $c1, $eng, $old );        // will be pre-set in the new session
$d_left  = $duty( $S, $left, 'subject_teacher', $c1, $eng, $old );       // teacher no longer active
$d_cgone = $duty( $S, $bello, 'subject_teacher', $cGone, $math, $old );  // class retired
$d_sgone = $duty( $S, $bello, 'subject_teacher', $c1, $subGone, $old );  // subject retired
$d_ct2   = $duty( $S, $bello, 'class_teacher', $c2, null, $old );        // new session already has a different class teacher for 1B
$d_ended = $duty( $S, $bello, 'subject_teacher', $c2, $eng, $old, 'ended' );      // ended: must never come back
$d_drop  = $duty( $S, $eze, 'subject_teacher', $c2, $math, $old, 'dropped' );     // dropped: must never come back
$d_out   = $duty( $O, $oStaff, 'subject_teacher', $cO, $subO, $oldO );            // another school's duty
// already in the new session
$duty( $S, $eze, 'subject_teacher', $c1, $eng, $new );                    // same as $d_eng
$duty( $S, $eze, 'class_teacher', $c2, null, $new );                      // a different person is class teacher of 1B

$snap_old = fn() => md5( json_encode( $wpdb->get_results( "SELECT * FROM $A WHERE session_id IN ($old,$oldO) ORDER BY id", ARRAY_A ) ) );
$before = $snap_old(); $count_new = fn( int $sid, int $sess ) => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $A WHERE school_id = $sid AND session_id = $sess AND status = 'active'" );

// ── the preview
$p = $svc->preview( $S, $old, $new ); $by = []; foreach ( $p as $r ) { $by[ (int) $r['id'] ] = $r; }
ok( 'the preview lists exactly the active duties of the old session in this school (8)', count( $p ) === 8, count( $p ) );
ok( 'an ended duty and a dropped duty are not listed at all', ! isset( $by[ $d_ended ] ) && ! isset( $by[ $d_drop ] ) );
ok( "another school's duty is never listed", ! isset( $by[ $d_out ] ) );
foreach ( [ $d_math1 => 'an ordinary subject duty', $d_math2 => 'a second ordinary duty', $d_ct1 => 'a class teacher duty' ] as $id => $what ) { ok( "$what is suggested to carry over", $by[ $id ]['carry'] === true && $by[ $id ]['reason'] === '' ); }
ok( 'a duty the new session already has is not suggested, and says why', $by[ $d_eng ]['carry'] === false && str_contains( $by[ $d_eng ]['reason'], 'Already set up' ), $by[ $d_eng ]['reason'] );
ok( 'a teacher who is no longer active is not suggested, and says why', $by[ $d_left ]['carry'] === false && str_contains( $by[ $d_left ]['reason'], 'no longer active' ), $by[ $d_left ]['reason'] );
ok( 'a retired class is not suggested, and says why', $by[ $d_cgone ]['carry'] === false && str_contains( $by[ $d_cgone ]['reason'], 'class no longer exists' ), $by[ $d_cgone ]['reason'] );
ok( 'a retired subject is not suggested, and says why', $by[ $d_sgone ]['carry'] === false && str_contains( $by[ $d_sgone ]['reason'], 'subject is no longer offered' ), $by[ $d_sgone ]['reason'] );
ok( 'a second, different class teacher for one class is not suggested, and says why', $by[ $d_ct2 ]['carry'] === false && str_contains( $by[ $d_ct2 ]['reason'], 'different class teacher' ), $by[ $d_ct2 ]['reason'] );
ok( 'every row carries a readable teacher, class and subject', ! array_filter( $p, fn( $r ) => $r['staff_name'] === '' ) && $by[ $d_math1 ]['staff_name'] === 'Tunde Bello' && $by[ $d_math1 ]['class_name'] === 'JSS 1A' && $by[ $d_math1 ]['subject_name'] === 'Mathematics' );
ok( 'previewing changes nothing', $snap_old() === $before && $count_new( $S, $new ) === 2 );

// ── carrying over a chosen set
$r = $svc->carry_over( $S, $old, $new, [ $d_math1, $d_ct1 ] );
ok( 'two chosen duties are copied', $r['copied'] === 2 && $r['skipped'] === [] && ! $r['failed'], json_encode( $r ) );
ok( 'exactly those two arrived in the new session', $count_new( $S, $new ) === 4 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM $A WHERE session_id = $new AND staff_id = $bello AND class_id = $c1 AND subject_id = $math AND status = 'active'" ) === 1 );
ok( 'a copied duty is the same teacher, class, subject and type', (int) $wpdb->get_var( "SELECT COUNT(*) FROM $A WHERE session_id = $new AND staff_id = $eze AND assignment_type = 'class_teacher' AND class_id = $c1" ) === 1 );
ok( 'the old session is byte-for-byte untouched', $snap_old() === $before );
$r2 = $svc->carry_over( $S, $old, $new, [ $d_math1, $d_ct1 ] );
ok( 'doing it again adds nothing (no duplicates)', $count_new( $S, $new ) === 4, (string) $count_new( $S, $new ) );
ok( 'and the unique key was never violated', $r2['failed'] === false );

// ── a tampered request
$r = $svc->carry_over( $S, $old, $new, [ $d_ended, $d_drop ] );
ok( 'an ended duty and a dropped duty cannot be carried over, even if their ids are sent', $r['copied'] === 0 && $count_new( $S, $new ) === 4, json_encode( $r ) );
$r = $svc->carry_over( $S, $old, $new, [ $d_out ] );
ok( "another school's duty cannot be copied by sending its id", $r['copied'] === 0 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM $A WHERE session_id = $new AND school_id = $O" ) === 0, json_encode( $r ) );
$r = $svc->carry_over( $S, $old, $new, [ $d_left, $d_cgone, $d_sgone, $d_ct2, $d_eng ] );
ok( 'duties that fail the preview checks cannot be forced through', $r['copied'] === 0 && count( $r['skipped'] ) === 5 && $count_new( $S, $new ) === 4, json_encode( $r ) );
ok( 'each refusal is explained in words, naming the teacher', ! array_filter( $r['skipped'], fn( $x ) => ! str_contains( $x, '(' ) ) && str_contains( implode( '|', $r['skipped'] ), 'Old Timer' ) );
$r = $svc->carry_over( $S, $old, $new, [ 999999, 0, -5 ] );
ok( 'ids that do not exist are ignored', $r['copied'] === 0 && ! $r['failed'] );
$r = $svc->carry_over( $S, $old, $new, [] );
ok( 'choosing none copies none (a clean start)', $r['copied'] === 0 && $count_new( $S, $new ) === 4 );
$r = $svc->carry_over( $S, $old, $old, [ $d_math1 ] );
ok( 'copying a session onto itself does nothing', $r['copied'] === 0 );
$r = $svc->carry_over( $S, $new, $old, [ $d_math1 ] );
ok( 'copying with the sessions the wrong way round copies nothing (the duty is not in that session)', $r['copied'] === 0 );

// ── the rest
$r = $svc->carry_over( $S, $old, $new, [ $d_math2 ] );
ok( 'a second batch adds to the first', $r['copied'] === 1 && $count_new( $S, $new ) === 5 );
$ct = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $A WHERE session_id = $new AND class_id = $c2 AND assignment_type = 'class_teacher' AND status = 'active'" );
ok( 'no class ever ends up with two class teachers', $ct === 1, (string) $ct );

// ── all or nothing: make the second copy fail and check the first is rolled back
$before_new = $count_new( $S, $new );
$wpdb->query( "CREATE TRIGGER educbt_test_fail BEFORE INSERT ON $A FOR EACH ROW IF NEW.session_id = $new AND NEW.staff_id = $bello AND NEW.class_id = $c2 AND NEW.assignment_type = 'class_teacher' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'planted failure'; END IF" );
$sess3 = $sess( $S, '2027/2028' ); $r = $svc->carry_over( $S, $old, $sess3, [ $d_math1, $d_ct1, $d_math2 ] );
$wpdb->query( 'DROP TRIGGER IF EXISTS educbt_test_fail' );
ok( 'copying into a third session works normally', $r['copied'] === 3 && $count_new( $S, $sess3 ) === 3, json_encode( $r ) );
$wpdb->query( "DELETE FROM $A WHERE session_id = $sess3" );
$wpdb->query( "CREATE TRIGGER educbt_test_fail BEFORE INSERT ON $A FOR EACH ROW IF NEW.session_id = $sess3 AND NEW.class_id = $c2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'planted failure'; END IF" );
$r = $svc->carry_over( $S, $old, $sess3, [ $d_math1, $d_ct1, $d_math2 ] );   // the third one (class 2) is made to fail
$wpdb->query( 'DROP TRIGGER IF EXISTS educbt_test_fail' );
ok( 'when one copy fails, the whole batch is undone and reported', $r['failed'] === true && $r['copied'] === 0 && $count_new( $S, $sess3 ) === 0, json_encode( $r ) . ' rows=' . $count_new( $S, $sess3 ) );
ok( 'and the old session is still untouched', $snap_old() === $before );

// ── the other school is unaffected throughout
ok( "the outsider school's duty and sessions were never touched", (int) $wpdb->get_var( "SELECT COUNT(*) FROM $A WHERE school_id = $O" ) === 1 && $count_new( $O, $newO ) === 0 );


// ── a school can never see or copy another school's duties, even if it names that school's session
$leak = $svc->preview( $O, $old, $new );
ok( "asking as the outsider school about this school's session shows nothing", $leak === [], count( $leak ) . ' rows leaked' );
$r = $svc->carry_over( $O, $old, $new, [ $d_math1, $d_ct1 ] );
ok( "and the outsider school cannot copy this school's duties into a session", $r['copied'] === 0 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM $A WHERE school_id = $O AND session_id = $new" ) === 0, json_encode( $r ) );
$leak2 = $svc->preview( $S, $oldO, $newO );
ok( "this school asking about the outsider's session sees nothing either", $leak2 === [], count( $leak2 ) . ' rows leaked' );

// ── cleanup
foreach ( [ $S, $O ] as $sid ) { foreach ( [ 'staff_assignments', 'staff', 'subjects_v2', 'classes', 'class_levels', 'academic_sessions' ] as $t ) { $wpdb->delete( $pre . $t, [ 'school_id' => $sid ] ); } $wpdb->delete( $pre . 'schools', [ 'id' => $sid ] ); }
ok( 'cleanup left nothing behind', (int) $wpdb->get_var( "SELECT COUNT(*) FROM $A WHERE school_id IN ($S,$O)" ) === 0 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools WHERE id IN ($S,$O)" ) === 0 );
echo "\n" . ( $fail ? 'FAILED' : 'OK' ) . ": $pass passed, $fail failed\n";
