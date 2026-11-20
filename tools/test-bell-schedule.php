<?php
/**
 * The school day is one editable list. Times are worked out from lengths, a period can be added anywhere (for example four periods
 * before the short break), and no lesson is ever moved, lost or left sitting in a break by an edit.
 * Run: wp eval-file tools/test-bell-schedule.php
 */
use EduCBTPro\Core\Schema;
use EduCBTPro\Services\ClassTimetableService as T;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL  $n  $d\n"; } };
$row = static fn ( string $name, int $min, int $brk = 0, int $id = 0 ) => [ 'id' => $id, 'name' => $name, 'minutes' => $min, 'is_break' => $brk ];
$times = static fn ( array $r ) => implode( ' ', array_map( static fn ( $x ) => $x['start_time'] . '-' . $x['end_time'], $r ) );

// ── pure: laying the day out
$four = T::lay_out( '08:15', [ $row( 'Period 1', 40 ), $row( 'Period 2', 40 ), $row( 'Period 3', 40 ), $row( 'Period 4', 40 ), $row( 'Short break', 15, 1 ), $row( 'Period 5', 40 ) ] );
$ok( 'four periods before the short break lay out', $four['ok'] );
$ok( 'times follow from lengths', $times( $four['rows'] ) === '08:15-08:55 08:55-09:35 09:35-10:15 10:15-10:55 10:55-11:10 11:10-11:50', $times( $four['rows'] ) );
$ok( 'positions run 1..n', array_column( $four['rows'], 'position' ) === [ 1, 2, 3, 4, 5, 6 ] );
$five = T::lay_out( '08:15', [ $row( 'P1', 40 ), $row( 'P2', 40 ), $row( 'P3', 40 ), $row( 'P4', 40 ), $row( 'P5', 40 ), $row( 'Short break', 15, 1 ), $row( 'P6', 40 ) ] );
$ok( 'adding a period before the break pushes the break and everything after it', $five['rows'][5]['start_time'] === '11:35' && $five['rows'][6]['start_time'] === '11:50', $times( $five['rows'] ) );
$short = T::lay_out( '08:15', [ $row( 'P1', 30 ), $row( 'P2', 30 ), $row( 'Break', 10, 1 ), $row( 'P3', 30 ) ] );
$ok( 'a school with 30 minute periods works too', $times( $short['rows'] ) === '08:15-08:45 08:45-09:15 09:15-09:25 09:25-09:55', $times( $short['rows'] ) );
$ok( 'a different start time shifts the whole day', T::lay_out( '07:30', [ $row( 'P1', 45 ) ] )['rows'][0]['start_time'] === '07:30' );
$ok( 'a break can come first, last, or twice in a row', T::lay_out( '08:00', [ $row( 'Assembly', 20, 1 ), $row( 'P1', 40 ), $row( 'B1', 10, 1 ), $row( 'B2', 10, 1 ), $row( 'P2', 40 ) ] )['ok'] );
foreach ( [
    'no periods' => [ '08:15', [] ],
    'only breaks' => [ '08:15', [ $row( 'Break', 15, 1 ) ] ],
    'zero length' => [ '08:15', [ $row( 'P1', 0 ) ] ],
    'negative length' => [ '08:15', [ $row( 'P1', -5 ) ] ],
    'a day of 5 hours per period' => [ '08:15', [ $row( 'P1', 400 ) ] ],
    'no name' => [ '08:15', [ $row( '', 40 ) ] ],
    'same name twice' => [ '08:15', [ $row( 'P1', 40 ), $row( 'p1', 40 ) ] ],
    'bad start time' => [ 'late', [ $row( 'P1', 40 ) ] ],
    'runs past midnight' => [ '23:00', [ $row( 'P1', 120 ) ] ],
    'too many rows' => [ '06:00', array_map( static fn ( $i ) => $row( 'R' . $i, 5 ), range( 1, 31 ) ) ],
] as $label => $in ) {
    $r = T::lay_out( $in[0], $in[1] );
    $ok( "refused: $label", ! $r['ok'] && ! empty( $r['errors'] ), json_encode( $r['errors'] ) );
}

// ── database: a throwaway school
global $wpdb;
$pt = Schema::table( 'timetable_periods' ); $lt = Schema::table( 'timetable_lessons' );
$SCHOOL = 987654; // not a real school; every row below is removed at the end
$wpdb->query( "DELETE FROM {$lt} WHERE school_id = $SCHOOL" ); $wpdb->query( "DELETE FROM {$pt} WHERE school_id = $SCHOOL" );
wp_set_current_user( 1 ); // a site administrator may manage the bell schedule
$svc = new T();
$ok( 'the test user may manage the schedule', T::can_manage_all() );

$res = $svc->save_schedule( $SCHOOL, '08:15', [ $row( 'Period 1', 40 ), $row( 'Period 2', 40 ), $row( 'Short break', 15, 1 ), $row( 'Period 3', 40 ) ] );
$ok( 'a new day is saved', ! empty( $res['success'] ), json_encode( $res ) );
$p = $svc->periods( $SCHOOL );
$ids = array_column( $p, 'id', 'name' );
$ok( 'four rows stored in order', array_column( $p, 'name' ) === [ 'Period 1', 'Period 2', 'Short break', 'Period 3' ] );
$ok( 'stored times match the layout', substr( $p[3]['start_time'], 0, 5 ) === '09:50' && substr( $p[3]['end_time'], 0, 5 ) === '10:30', $p[3]['start_time'] );

// a lesson on Period 3 (after the break) so we can watch it survive
$subject = (int) $wpdb->get_var( "SELECT id FROM " . Schema::table( 'subjects_v2' ) . " LIMIT 1" );
$class   = (int) $wpdb->get_var( "SELECT id FROM " . Schema::table( 'classes' ) . " LIMIT 1" );
$wpdb->insert( $lt, [ 'school_id' => $SCHOOL, 'session_id' => 1, 'class_id' => $class, 'period_id' => (int) $ids['Period 3'], 'weekday' => 1, 'subject_id' => $subject, 'room' => 'R9', 'created_by' => 1 ] );
$lesson_id = (int) $wpdb->insert_id;

// YOUR CASE: put two more periods in before the short break
$res = $svc->save_schedule( $SCHOOL, '08:15', [
    $row( 'Period 1', 40, 0, (int) $ids['Period 1'] ), $row( 'Period 2', 40, 0, (int) $ids['Period 2'] ), $row( 'Period 3 (new)', 40 ), $row( 'Period 4 (new)', 40 ),
    $row( 'Short break', 15, 1, (int) $ids['Short break'] ), $row( 'Period 3', 40, 0, (int) $ids['Period 3'] ),
] );
$ok( 'two periods inserted before the short break', ! empty( $res['success'] ), json_encode( $res ) );
$p = $svc->periods( $SCHOOL );
$ok( 'six rows, break now fifth', count( $p ) === 6 && $p[4]['name'] === 'Short break' && substr( $p[4]['start_time'], 0, 5 ) === '10:55', json_encode( array_column( $p, 'name' ) ) );
$ok( 'the old Period 3 kept its id', (int) $p[5]['id'] === (int) $ids['Period 3'] );
$l = $wpdb->get_row( "SELECT * FROM {$lt} WHERE id = $lesson_id", ARRAY_A );
$ok( 'the lesson is still there, on the same period, same room', $l && (int) $l['period_id'] === (int) $ids['Period 3'] && $l['room'] === 'R9' );
$ok( 'and that period moved later in the day, taking the lesson with it', substr( $p[5]['start_time'], 0, 5 ) === '11:10' );

// the safety rules
$res = $svc->save_schedule( $SCHOOL, '08:15', [ $row( 'Period 1', 40, 0, (int) $ids['Period 1'] ), $row( 'Period 3', 40, 1, (int) $ids['Period 3'] ) ] );
$ok( 'a period holding a lesson cannot become a break', empty( $res['success'] ) && preg_match( '/cannot become a break/', implode( ' ', $res['errors'] ?? [] ) ) === 1, json_encode( $res ) );
$ok( '...and nothing at all was written by that refused edit', count( $svc->periods( $SCHOOL ) ) === 6 );
$res = $svc->save_schedule( $SCHOOL, '08:15', [ $row( 'Period 1', 40, 0, (int) $ids['Period 1'] ) ] );
$ok( 'a period holding a lesson cannot be left out', empty( $res['success'] ) && preg_match( '/cannot be removed/', implode( ' ', $res['errors'] ?? [] ) ) === 1, json_encode( $res ) );
$ok( '...still six periods and the lesson intact', count( $svc->periods( $SCHOOL ) ) === 6 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$lt} WHERE id = $lesson_id" ) === 1 );
$res = $svc->save_schedule( $SCHOOL, '08:15', [ $row( 'Period 1', 40, 0, 99999999 ), $row( 'Period 3', 40, 0, (int) $ids['Period 3'] ) ] );
$ok( 'an id that is not this school\'s is refused', empty( $res['success'] ) );
// another school's period id must not be editable through this school
$other = (int) $wpdb->get_var( "SELECT id FROM {$pt} WHERE school_id <> $SCHOOL LIMIT 1" );
if ( $other ) {
    $before = $wpdb->get_row( "SELECT name,start_time FROM {$pt} WHERE id = $other", ARRAY_A );
    $svc->save_schedule( $SCHOOL, '08:15', [ $row( 'Hijack', 40, 0, $other ), $row( 'Period 3', 40, 0, (int) $ids['Period 3'] ) ] );
    $ok( 'another school\'s period cannot be touched', $wpdb->get_row( "SELECT name,start_time FROM {$pt} WHERE id = $other", ARRAY_A ) === $before );
}
// a period with no lessons can be removed, renamed and shortened
$res = $svc->save_schedule( $SCHOOL, '08:15', [ $row( 'Lesson 1', 45, 0, (int) $ids['Period 1'] ), $row( 'Period 3', 40, 0, (int) $ids['Period 3'] ) ] );
$ok( 'empty periods can be removed; others renamed and lengthened', ! empty( $res['success'] ), json_encode( $res ) );
$p = $svc->periods( $SCHOOL );
$ok( 'result: two rows, renamed, retimed', count( $p ) === 2 && $p[0]['name'] === 'Lesson 1' && substr( $p[0]['end_time'], 0, 5 ) === '09:00' && substr( $p[1]['start_time'], 0, 5 ) === '09:00' );
$ok( 'the lesson is still attached after all of that', (int) $wpdb->get_var( "SELECT period_id FROM {$lt} WHERE id = $lesson_id" ) === (int) $ids['Period 3'] );
// moving rows around (swap the order) keeps ids and lessons
$res = $svc->save_schedule( $SCHOOL, '08:15', [ $row( 'Period 3', 40, 0, (int) $ids['Period 3'] ), $row( 'Lesson 1', 45, 0, (int) $ids['Period 1'] ) ] );
$ok( 'rows can be reordered', ! empty( $res['success'] ) && $svc->periods( $SCHOOL )[0]['name'] === 'Period 3', json_encode( $res ) );
$ok( '...and the lesson moved with its period to first thing', (int) $wpdb->get_var( "SELECT period_id FROM {$lt} WHERE id = $lesson_id" ) === (int) $ids['Period 3'] );
// someone who is signed in and in a school, but is not the office, is refused (this isolates the capability check itself)
$teacher_login = (string) $wpdb->get_var( "SELECT u.user_login FROM " . Schema::table( 'staff' ) . " s JOIN {$wpdb->users} u ON u.ID = s.wp_user_id WHERE u.user_login LIKE 'pst\\_%' LIMIT 1" );
$teacher = $teacher_login ? get_user_by( 'login', $teacher_login ) : false;
if ( $teacher ) {
    wp_set_current_user( $teacher->ID );
    $ok( 'a teacher is not the office', ! T::can_manage_all() );
    $before = count( $svc->periods( $SCHOOL ) );
    $res = $svc->save_schedule( $SCHOOL, '08:15', [ $row( 'Hacked', 40 ) ] );
    $ok( 'a teacher cannot change the bell schedule', empty( $res['success'] ) && preg_match( '/Only the school office/', implode( ' ', $res['errors'] ?? [] ) ) === 1, json_encode( $res ) );
    $ok( '...and nothing changed', count( $svc->periods( $SCHOOL ) ) === $before );
    $ok( 'a teacher cannot load the typical day either', empty( $svc->apply_typical_day( $SCHOOL )['success'] ) );
} else { $ok( 'found a teacher account to test with', false, 'no pst_ teacher' ); }
wp_set_current_user( 1 );
// typical day only on an empty school
$ok( 'the typical day is refused when periods exist', empty( $svc->apply_typical_day( $SCHOOL )['success'] ) );
$wpdb->query( "DELETE FROM {$lt} WHERE school_id = $SCHOOL" ); $wpdb->query( "DELETE FROM {$pt} WHERE school_id = $SCHOOL" );
$ok( 'the typical day fills an empty school', ! empty( $svc->apply_typical_day( $SCHOOL )['success'] ) && count( $svc->periods( $SCHOOL ) ) === 10 );
$wpdb->query( "DELETE FROM {$pt} WHERE school_id = $SCHOOL" );

echo "\n$pass passed, $fail failed\n";
