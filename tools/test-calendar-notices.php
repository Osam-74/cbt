<?php
/**
 * People are told about calendar and timetable changes, and only the right people, only when it is real news.
 * Run: wp eval-file tools/test-calendar-notices.php
 */
use EduCBTPro\Core\Schema;
use EduCBTPro\Services\CalendarService as C;
use EduCBTPro\Services\ClassTimetableService as T;
use EduCBTPro\Services\NotificationService as N;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };
$v = static fn ( array $o ) => $o + [ 'manager' => false, 'staff' => false, 'teacher' => false, 'student' => false, 'guardian' => false, 'class_ids' => [] ];

// ── pure: who is told is exactly who can see it
$viewers = [
    1 => $v( [ 'manager' => true, 'staff' => true ] ),
    2 => $v( [ 'staff' => true, 'teacher' => true, 'class_ids' => [ 10 ] ] ),
    3 => $v( [ 'staff' => true ] ),
    4 => $v( [ 'student' => true, 'class_ids' => [ 10 ] ] ),
    5 => $v( [ 'student' => true, 'class_ids' => [ 20 ] ] ),
    6 => $v( [ 'guardian' => true, 'class_ids' => [ 10 ] ] ),
    7 => $v( [ 'guardian' => true, 'class_ids' => [ 20 ] ] ),
];
$ev = static fn ( string $aud, array $cls = [], array $o = [] ) => $o + [ 'audience' => $aud, 'class_ids' => $cls, 'published' => 1, 'status' => 'scheduled' ];
$told = static fn ( array $e, bool $pub = true, int $actor = 0 ) => C::who_to_tell( $e, $viewers, $pub, $actor );
$ok( 'everyone: all but the person who made it', $told( $ev( 'everyone' ), true, 1 ) === [ 2, 3, 4, 5, 6, 7 ], json_encode( $told( $ev( 'everyone' ), true, 1 ) ) );
$ok( 'students only: students, and the office', $told( $ev( 'students' ) ) === [ 1, 4, 5 ], json_encode( $told( $ev( 'students' ) ) ) );
$ok( 'parents only', $told( $ev( 'guardians' ) ) === [ 1, 6, 7 ] );
$ok( 'teachers only', $told( $ev( 'teachers' ) ) === [ 1, 2 ] );
$ok( 'staff only', $told( $ev( 'staff' ) ) === [ 1, 2, 3 ] );
$ok( 'one class: its students, its parents, its teacher, and the office. Not another class', $told( $ev( 'classes', [ 10 ] ) ) === [ 1, 2, 4, 6 ], json_encode( $told( $ev( 'classes', [ 10 ] ) ) ) );
$ok( 'two classes reach both', $told( $ev( 'classes', [ 10, 20 ] ) ) === [ 1, 2, 4, 5, 6, 7 ] );
$ok( 'a draft event tells nobody (not even the office)', $told( $ev( 'everyone', [], [ 'published' => 0 ] ) ) === [] && $told( $ev( 'everyone', [], [ 'status' => 'draft' ] ) ) === [] );
$ok( 'an unpublished calendar tells nobody', $told( $ev( 'everyone' ), false ) === [] );
$ok( 'a cancelled event still tells the people who had it', count( $told( $ev( 'everyone', [], [ 'status' => 'cancelled' ] ) ) ) === 7 );
// and it agrees with visible_to for every audience and viewer
$agree = true;
foreach ( [ 'everyone', 'staff', 'teachers', 'students', 'guardians', 'classes' ] as $aud ) {
    foreach ( [ [], [ 10 ], [ 20 ], [ 10, 20 ] ] as $cl ) {
        $e = $ev( $aud, $cl );
        $expect = []; foreach ( $viewers as $id => $vw ) { if ( C::visible_to( $e, $vw, true ) ) { $expect[] = $id; } }
        if ( $told( $e ) !== $expect ) { $agree = false; echo "  mismatch $aud " . json_encode( $cl ) . "\n"; }
    }
}
$ok( 'who is told always equals who can see it (every audience, every viewer)', $agree );

// ── real flow on the test school
global $wpdb;
$S = 819; $P = $wpdb->prefix . 'educbt_';
$svc = new C(); $tt = new T(); $session = $svc->current_session_id( $S );
$pr  = get_user_by( 'login', 'DSS001.STF.007' ); $stu = get_user_by( 'login', 'pst_student1' );
$cls = (int) $wpdb->get_var( "SELECT e.class_id FROM {$P}enrollments e JOIN {$P}students s ON s.id = e.student_id WHERE s.wp_user_id = {$stu->ID} LIMIT 1" );
$other_stu = $wpdb->get_var( "SELECT s.wp_user_id FROM {$P}students s JOIN {$P}enrollments e ON e.student_id = s.id WHERE s.school_id = $S AND e.class_id <> $cls AND s.wp_user_id > 0 LIMIT 1" );
$unread = static fn ( int $uid, string $type ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$P}notifications WHERE school_id = %d AND user_id = %d AND type = %s", 819, $uid, $type ) );
$clear  = static function () use ( $wpdb, $P ) { $wpdb->query( "DELETE FROM {$P}notifications WHERE type IN ('calendar_event','timetable_published') AND school_id = 819" ); };
$wpdb->query( "DELETE FROM {$P}calendar_event_classes WHERE event_id IN (SELECT id FROM {$P}calendar_events WHERE title LIKE 'NOTICE TEST%')" ); $wpdb->query( "DELETE FROM {$P}calendar_events WHERE title LIKE 'NOTICE TEST%'" );
$clear();
wp_set_current_user( $pr->ID );
$base = [ 'title' => 'NOTICE TEST event', 'category' => 'school_event', 'starts_on' => '2027-05-12', 'ends_on' => '2027-05-12', 'all_day' => 1, 'audience' => 'classes', 'class_ids' => [ $cls ], 'published' => 1, 'status' => 'scheduled', 'venue' => 'Hall' ];

$svc->set_state( $S, $session, $pr->ID, 'draft' );
$r = $svc->save_event( $S, $session, $pr->ID, 0, $base, true ); $eid = (int) ( $r['id'] ?? 0 );
$ok( 'event saved while the calendar is a draft', $eid > 0, json_encode( $r ) );
$ok( 'a draft calendar tells nobody', $unread( $stu->ID, 'calendar_event' ) === 0 );

$svc->set_state( $S, $session, $pr->ID, 'published' );
$ok( 'publishing the calendar tells a student once', $unread( $stu->ID, 'calendar_event' ) === 1, (string) $unread( $stu->ID, 'calendar_event' ) );
$ok( '...and does not tell the person who published it', $unread( $pr->ID, 'calendar_event' ) === 0 );
$svc->set_state( $S, $session, $pr->ID, 'published' );
$ok( 'publishing again changes nothing', $unread( $stu->ID, 'calendar_event' ) === 1 );
$clear();

$r = $svc->save_event( $S, $session, $pr->ID, 0, array_merge( $base, [ 'title' => 'NOTICE TEST two' ] ), true ); $e2 = (int) $r['id'];
$ok( 'a new event tells a student in its class', $unread( $stu->ID, 'calendar_event' ) === 1 );
if ( $other_stu ) { $ok( 'a student in another class is not told', $unread( (int) $other_stu, 'calendar_event' ) === 0 ); }
$ok( 'the notice names the event and the date', (bool) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}notifications WHERE user_id = {$stu->ID} AND title LIKE '%NOTICE TEST two%' AND body LIKE '%12 May 2027%'" ) );
$ok( 'it points to the calendar', (string) $wpdb->get_var( "SELECT link FROM {$P}notifications WHERE user_id = {$stu->ID} AND type = 'calendar_event' LIMIT 1" ) === home_url( '/portal/calendar/' ) || str_contains( (string) $wpdb->get_var( "SELECT link FROM {$P}notifications WHERE user_id = {$stu->ID} AND type = 'calendar_event' LIMIT 1" ), '/portal/calendar/' ) );
$clear();
$svc->save_event( $S, $session, $pr->ID, $e2, array_merge( $base, [ 'title' => 'NOTICE TEST two', 'description' => 'typo fixed' ] ), true );
$ok( 'fixing a description does not ping anyone', $unread( $stu->ID, 'calendar_event' ) === 0 );
$svc->save_event( $S, $session, $pr->ID, $e2, array_merge( $base, [ 'title' => 'NOTICE TEST two', 'starts_on' => '2027-05-14', 'ends_on' => '2027-05-14' ] ), true );
$ok( 'moving the date tells them', $unread( $stu->ID, 'calendar_event' ) === 1 && (bool) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}notifications WHERE user_id = {$stu->ID} AND title LIKE 'Updated:%'" ) );
$clear();
$svc->delete_event( $S, $e2 );
$ok( 'cancelling tells them', $unread( $stu->ID, 'calendar_event' ) === 1 && (bool) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}notifications WHERE user_id = {$stu->ID} AND title LIKE 'Cancelled:%'" ) );
$clear(); $svc->delete_event( $S, $e2 );
$ok( 'cancelling twice does not tell them twice', $unread( $stu->ID, 'calendar_event' ) === 0 );
$r = $svc->save_event( $S, $session, $pr->ID, 0, array_merge( $base, [ 'title' => 'NOTICE TEST draft', 'published' => 0 ] ), true );
$ok( 'an unpublished event tells nobody', $unread( $stu->ID, 'calendar_event' ) === 0 );

// ── timetable
$clear(); $wpdb->query( "DELETE FROM {$P}timetable_publication WHERE school_id = $S AND class_id = $cls" );
$aud = T::class_audience( $S, $cls );
$ok( 'the class audience has the student, and not the other class', in_array( $stu->ID, $aud, true ) && ( ! $other_stu || ! in_array( (int) $other_stu, $aud, true ) ) );
$ok( '...and is made only of real users', $aud === array_values( array_filter( array_map( 'intval', $aud ) ) ) );
// the class teacher publishes
$ct = (int) $wpdb->get_var( "SELECT sf.wp_user_id FROM {$P}staff_assignments sa JOIN {$P}staff sf ON sf.id = sa.staff_id WHERE sa.class_id = $cls AND sa.assignment_type = 'class_teacher' AND sf.wp_user_id > 0 LIMIT 1" );
wp_set_current_user( $ct ?: $pr->ID );
$tt->set_published( $S, $session, get_current_user_id(), $cls, true );
$ok( 'publishing a class timetable tells its student', $unread( $stu->ID, 'timetable_published' ) === 1, (string) $unread( $stu->ID, 'timetable_published' ) );
$ok( '...but not a student in another class', ! $other_stu || $unread( (int) $other_stu, 'timetable_published' ) === 0 );
$ok( '...nor the person who published it', $unread( get_current_user_id(), 'timetable_published' ) === 0 );
$tt->set_published( $S, $session, get_current_user_id(), $cls, true );
$ok( 'publishing again does not tell them again', $unread( $stu->ID, 'timetable_published' ) === 1 );
$tt->set_published( $S, $session, get_current_user_id(), $cls, false ); $tt->set_published( $S, $session, get_current_user_id(), $cls, false );
$ok( 'withdrawing it tells nobody', $unread( $stu->ID, 'timetable_published' ) === 1 );
$tt->set_published( $S, $session, get_current_user_id(), $cls, true );
$ok( 'publishing again after a withdrawal does tell them', $unread( $stu->ID, 'timetable_published' ) === 2 );
$ok( 'the notice points to the timetable', str_contains( (string) $wpdb->get_var( "SELECT link FROM {$P}notifications WHERE user_id = {$stu->ID} AND type = 'timetable_published' LIMIT 1" ), '/portal/calendar/timetable/' ) );

// tidy
$clear(); $wpdb->query( "DELETE FROM {$P}calendar_event_classes WHERE event_id IN (SELECT id FROM {$P}calendar_events WHERE title LIKE 'NOTICE TEST%')" ); $wpdb->query( "DELETE FROM {$P}calendar_events WHERE title LIKE 'NOTICE TEST%'" );
$wpdb->query( "DELETE FROM {$P}timetable_publication WHERE school_id = $S AND class_id = $cls" );
echo "\n$pass passed, $fail failed\n";
