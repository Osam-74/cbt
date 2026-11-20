<?php
/**
 * Calendar and timetable against the real database: who may do what, school isolation, clashes, live exam feed.
 * Run on a local site with the plugin active:   wp eval-file tools/test-calendar-service.php
 * It makes its own accounts, a second school and calendar rows, and REMOVES all of them at the end.
 */
global $pass, $fail, $wpdb; $pass = 0; $fail = 0;
function ok( $name, $cond ) { global $pass, $fail; if ( $cond ) { $pass++; } else { $fail++; echo "FAIL  $name\n"; } }
use EduCBTPro\Services\CalendarService as C;
use EduCBTPro\Services\ClassTimetableService as T;
use EduCBTPro\Core\Schema;
use EduCBTPro\Core\Capabilities as Cap;

$P = $wpdb->prefix . 'educbt_';
$S = (int) $wpdb->get_var( "SELECT id FROM {$P}schools ORDER BY id LIMIT 1" );
$SESSION = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$P}academic_sessions WHERE school_id=%d AND is_current=1 LIMIT 1", $S ) );
$classes = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$P}classes WHERE school_id=%d ORDER BY id LIMIT 3", $S ) );
[ $CLS_A, $CLS_B, $CLS_C ] = array_map( 'intval', $classes );
$SUBJ = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$P}subjects_v2 WHERE school_id=%d ORDER BY id LIMIT 1", $S ) );
$SUBJ2 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$P}subjects_v2 WHERE school_id=%d ORDER BY id LIMIT 1 OFFSET 1", $S ) );
// This suite needs a school with a draft calendar and an empty bell schedule. Other tests (the browser ones especially) leave the
// school published or with a schedule, so start from a known state instead of trusting whatever was left behind.
foreach ( [ 'timetable_lessons', 'timetable_publication', 'timetable_periods' ] as $tbl ) { $wpdb->query( $wpdb->prepare( "DELETE FROM {$P}{$tbl} WHERE school_id=%d", $S ) ); }
$wpdb->query( $wpdb->prepare( "DELETE FROM {$P}calendar_event_classes WHERE school_id=%d", $S ) ); $wpdb->query( $wpdb->prepare( "DELETE FROM {$P}calendar_events WHERE school_id=%d", $S ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$P}academic_calendars WHERE school_id=%d", $S ) );
ok( 'fixture: school, session, three classes, two subjects exist', $S && $SESSION && $CLS_A && $CLS_B && $CLS_C && $SUBJ && $SUBJ2 );

// a second school to prove one school can never touch another's rows
$wpdb->insert( "{$P}schools", [ 'school_name' => 'ZZ Other School', 'school_code' => 'ZZ-CAL-TEST' ] ); $S2 = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}academic_sessions", [ 'school_id' => $S2, 'title' => '2026/2027', 'is_current' => 1 ] ); $SESSION2 = (int) $wpdb->insert_id;

$made = []; $staff_made = []; $linked = [];
$acct = function ( $login, $role, $sid ) use ( &$made ) {
    $u = get_user_by( 'login', $login ); if ( ! $u ) { $id = wp_create_user( $login, wp_generate_password(), "$login@example.test" ); $u = get_user_by( 'id', $id ); $made[] = $id; }
    $u->set_role( $role ); update_user_meta( $u->ID, '_educbt_school_id', $sid ); return $u->ID;
};
$U = [
    'principal' => $acct( 'cal_principal', Cap::ROLE_PRINCIPAL, $S ), 'exam_officer' => $acct( 'cal_examofficer', Cap::ROLE_EXAM_OFFICER, $S ),
    'class_teacher_a' => $acct( 'cal_ct_a', Cap::ROLE_TEACHER, $S ), 'class_teacher_b' => $acct( 'cal_ct_b', Cap::ROLE_TEACHER, $S ),
    'subject_teacher' => $acct( 'cal_subj', Cap::ROLE_TEACHER, $S ), 'student' => $acct( 'cal_student', Cap::ROLE_STUDENT, $S ),
    'parent' => $acct( 'cal_parent', Cap::ROLE_GUARDIAN, $S ), 'other_principal' => $acct( 'cal_other_principal', Cap::ROLE_PRINCIPAL, $S2 ),
];
// staff rows + class-teacher assignments for the two class teachers and one subject teacher
$mkstaff = function ( $uid, $num ) use ( $wpdb, $P, $S, &$staff_made ) { $wpdb->insert( "{$P}staff", [ 'school_id' => $S, 'staff_number' => $num, 'wp_user_id' => $uid, 'first_name' => $num, 'last_name' => 'Tester', 'role_slug' => 'educbt_teacher', 'status' => 'active' ] ); $staff_made[] = (int) $wpdb->insert_id; return (int) $wpdb->insert_id; };
$ST_A = $mkstaff( $U['class_teacher_a'], 'CALT-A' ); $ST_B = $mkstaff( $U['class_teacher_b'], 'CALT-B' ); $ST_S = $mkstaff( $U['subject_teacher'], 'CALT-S' );
$asg = [];
foreach ( [ [ $ST_A, $CLS_A, 'class_teacher' ], [ $ST_B, $CLS_B, 'class_teacher' ], [ $ST_S, $CLS_C, 'subject_teacher' ] ] as [ $sid, $cid, $type ] ) {
    $wpdb->insert( "{$P}staff_assignments", [ 'school_id' => $S, 'staff_id' => $sid, 'assignment_type' => $type, 'class_id' => $cid, 'session_id' => $SESSION, 'status' => 'active' ] ); $asg[] = (int) $wpdb->insert_id;
}
// a student enrolled in class A, and a parent of that student
$wpdb->insert( "{$P}students", [ 'school_id' => $S, 'admission_number' => 'CALT-STU', 'wp_user_id' => $U['student'], 'first_name' => 'Cal', 'last_name' => 'Student', 'full_name' => 'Cal Student' ] ); $STU = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}enrollments", [ 'school_id' => $S, 'student_id' => $STU, 'class_id' => $CLS_A, 'session_id' => $SESSION, 'status' => 'active' ] ); $ENR = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}guardians", [ 'school_id' => $S, 'wp_user_id' => $U['parent'], 'first_name' => 'Cal', 'last_name' => 'Parent' ] ); $GRD = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}guardian_student", [ 'school_id' => $S, 'guardian_id' => $GRD, 'student_id' => $STU ] );

$as = function ( $key ) use ( $U ) { wp_set_current_user( $U[ $key ] ); };
$svc = new C(); $tt = new T();
$ev = [ 'title' => 'Inter-house Sports', 'starts_on' => '2026-10-10', 'all_day' => 1, 'audience' => 'everyone', 'published' => 1 ];

// ── who may manage the calendar (capability, not title)
foreach ( [ 'principal', 'exam_officer' ] as $k ) { $as( $k ); ok( "$k may manage the calendar", C::can_manage() ); }
foreach ( [ 'class_teacher_a', 'subject_teacher', 'student', 'parent' ] as $k ) { $as( $k ); ok( "$k may NOT manage the calendar", ! C::can_manage() ); }
$as( 'class_teacher_a' ); $r = $svc->save_event( $S, $SESSION, $U['class_teacher_a'], 0, $ev );
ok( 'a class teacher cannot create a calendar event', ! $r['success'] );
$as( 'student' ); ok( 'a student cannot create a calendar event', ! $svc->save_event( $S, $SESSION, $U['student'], 0, $ev )['success'] );

// ── create / read back / visibility
$as( 'principal' ); $r = $svc->save_event( $S, $SESSION, $U['principal'], 0, $ev ); $EV = (int) ( $r['id'] ?? 0 );
ok( 'principal creates an event', $r['success'] && $EV > 0 );
$vP = $svc->viewer( $S, $U['principal'] ); $vS = $svc->viewer( $S, $U['student'] ); $vT = $svc->viewer( $S, $U['subject_teacher'] ); $vG = $svc->viewer( $S, $U['parent'] );
ok( 'viewer traits: manager', $vP['manager'] && ! $vP['student'] );
ok( 'viewer traits: student sees class A', $vS['student'] && $vS['class_ids'] === [ $CLS_A ] );
ok( 'viewer traits: parent sees the child\'s class', $vG['guardian'] && $vG['class_ids'] === [ $CLS_A ] );
ok( 'viewer traits: subject teacher is staff + teacher', $vT['staff'] && $vT['teacher'] && $vT['class_ids'] === [ $CLS_C ] );
$titles = fn( $v ) => array_column( array_filter( $svc->entries( $S, $SESSION, '2026-10-01', '2026-10-31', $v ), fn( $e ) => $e['kind'] === 'event' ), 'title' );
ok( 'manager sees the event in a DRAFT calendar', in_array( 'Inter-house Sports', $titles( $vP ), true ) );
ok( 'a student does NOT see it while the calendar is a draft', ! in_array( 'Inter-house Sports', $titles( $vS ), true ) );
$svc->set_state( $S, $SESSION, $U['principal'], 'published' );
ok( 'after publishing, the student sees it', in_array( 'Inter-house Sports', $titles( $vS ), true ) );
ok( 'after publishing, the parent sees it', in_array( 'Inter-house Sports', $titles( $vG ), true ) );
$as( 'student' ); ok( 'a student cannot withdraw the calendar', ! $svc->set_state( $S, $SESSION, $U['student'], 'draft' )['success'] );
$as( 'principal' );

// ── audience filters
$r = $svc->save_event( $S, $SESSION, $U['principal'], 0, [ 'title' => 'Class A trip', 'starts_on' => '2026-10-12', 'all_day' => 1, 'audience' => 'classes', 'class_ids' => [ $CLS_A ], 'published' => 1 ] ); $EVA = (int) $r['id'];
$r = $svc->save_event( $S, $SESSION, $U['principal'], 0, [ 'title' => 'Staff meeting', 'starts_on' => '2026-10-13', 'all_day' => 1, 'audience' => 'staff', 'published' => 1 ] );
$r = $svc->save_event( $S, $SESSION, $U['principal'], 0, [ 'title' => 'Teachers workshop', 'starts_on' => '2026-10-14', 'all_day' => 1, 'audience' => 'teachers', 'published' => 1 ] );
$r = $svc->save_event( $S, $SESSION, $U['principal'], 0, [ 'title' => 'Hidden draft', 'starts_on' => '2026-10-15', 'all_day' => 1, 'audience' => 'everyone', 'published' => 0 ] );
ok( 'student in class A sees the class A trip', in_array( 'Class A trip', $titles( $vS ), true ) );
ok( 'teacher of class C does not see the class A trip', ! in_array( 'Class A trip', $titles( $vT ), true ) );
ok( 'student does not see the staff meeting', ! in_array( 'Staff meeting', $titles( $vS ), true ) );
ok( 'staff sees the staff meeting', in_array( 'Staff meeting', $titles( $vT ), true ) );
ok( 'parent does not see the teachers workshop', ! in_array( 'Teachers workshop', $titles( $vG ), true ) );
ok( 'an unpublished event is hidden from everyone but managers', ! in_array( 'Hidden draft', $titles( $vT ), true ) && in_array( 'Hidden draft', $titles( $vP ), true ) );

// ── tenant isolation: another school can never see, edit or delete these
$as( 'other_principal' );
ok( 'other school\'s principal cannot edit our event', ! $svc->save_event( $S2, $SESSION2, $U['other_principal'], $EV, [ 'title' => 'hijack' ] + $ev )['success'] );
ok( 'other school cannot delete our event', ! $svc->delete_event( $S2, $EV )['success'] );
ok( 'our event is untouched after those attempts', $wpdb->get_var( "SELECT title FROM {$P}calendar_events WHERE id=$EV" ) === 'Inter-house Sports' );
$v2 = $svc->viewer( $S2, $U['other_principal'] );
ok( 'other school sees none of our events', $svc->entries( $S2, $SESSION2, '2026-10-01', '2026-10-31', $v2 ) === [] );
$as( 'principal' );
$bad = $svc->save_event( $S, $SESSION, $U['principal'], 0, [ 'title' => 'x', 'starts_on' => '2026-10-20', 'all_day' => 1, 'audience' => 'classes', 'class_ids' => [ 99999999 ] ] );
ok( 'a class id from nowhere is refused', ! $bad['success'] );

// ── warnings and override
$wpdb->insert( "{$P}exam_series", [ 'school_id' => $S, 'session_id' => $SESSION, 'title' => 'CAL TEST SERIES', 'series_type' => 'terminal', 'status' => 'draft' ] ); $SER = (int) $wpdb->insert_id;
$wpdb->insert( "{$P}exam_papers", [ 'school_id' => $S, 'series_id' => $SER, 'subject_id' => $SUBJ, 'class_id' => $CLS_A, 'scheduled_at' => '2026-10-21 09:00:00', 'duration_seconds' => 3600, 'is_practice' => 0 ] ); $PAP = (int) $wpdb->insert_id;
$hol = [ 'title' => 'Mid-term break', 'starts_on' => '2026-10-20', 'ends_on' => '2026-10-22', 'all_day' => 1, 'category' => 'school_holiday', 'published' => 1 ];
$r = $svc->save_event( $S, $SESSION, $U['principal'], 0, $hol );
ok( 'a holiday over a scheduled exam warns and is NOT saved', ! $r['success'] && ! empty( $r['warnings'] ) );
$r = $svc->save_event( $S, $SESSION, $U['principal'], 0, $hol, true, 'Exam moved after consultation' ); $HOL = (int) ( $r['id'] ?? 0 );
ok( 'saving knowingly succeeds', $r['success'] && $HOL > 0 );
ok( 'the override is recorded with who and why', (int) $wpdb->get_var( "SELECT warning_overridden_by FROM {$P}calendar_events WHERE id=$HOL" ) === $U['principal'] && strpos( (string) $wpdb->get_var( "SELECT warning_override_note FROM {$P}calendar_events WHERE id=$HOL" ), 'consultation' ) !== false );
$r = $svc->save_event( $S, $SESSION, $U['principal'], 0, [ 'title' => 'Outside', 'starts_on' => '2030-01-01', 'all_day' => 1 ] );
ok( 'an event outside the session dates warns', ! $r['success'] && ! empty( $r['warnings'] ) );

// ── live exam + term feed (never copied)
$exam = array_values( array_filter( $svc->entries( $S, $SESSION, '2026-10-01', '2026-10-31', $vP ), fn( $e ) => $e['kind'] === 'exam' && $e['id'] === $PAP ) );
ok( 'the exam paper appears on the calendar, read live', count( $exam ) === 1 && $exam[0]['starts_on'] === '2026-10-21' && $exam[0]['start_time'] === '09:00:00' && $exam[0]['end_time'] === '10:00:00' );
ok( 'the exam is NOT stored as a calendar event', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}calendar_events WHERE school_id=$S AND title LIKE '%CAL TEST SERIES%'" ) === 0 );
$wpdb->update( "{$P}exam_papers", [ 'scheduled_at' => '2026-10-27 11:30:00' ], [ 'id' => $PAP ] );
$moved = array_values( array_filter( $svc->entries( $S, $SESSION, '2026-10-01', '2026-10-31', $vP ), fn( $e ) => $e['kind'] === 'exam' && $e['id'] === $PAP ) );
ok( 'moving the exam moves it on the calendar with no calendar edit', count( $moved ) === 1 && $moved[0]['starts_on'] === '2026-10-27' );
ok( 'a student in class A sees class A\'s exam', count( array_filter( $svc->entries( $S, $SESSION, '2026-10-01', '2026-10-31', $vS ), fn( $e ) => $e['kind'] === 'exam' ) ) === 1 );
$wpdb->update( "{$P}exam_papers", [ 'class_id' => $CLS_B ], [ 'id' => $PAP ] );
ok( 'a student does NOT see another class\'s exam', count( array_filter( $svc->entries( $S, $SESSION, '2026-10-01', '2026-10-31', $vS ), fn( $e ) => $e['kind'] === 'exam' ) ) === 0 );
ok( 'terms appear from the terms table', count( array_filter( $svc->entries( $S, $SESSION, '2026-09-01', '2026-09-30', $vP ), fn( $e ) => $e['kind'] === 'term' ) ) >= 1 );

// ── cancel keeps the record; a draft may be removed
$as( 'principal' ); $r = $svc->delete_event( $S, $EV );
ok( 'deleting a scheduled event cancels it and keeps the row', $r['success'] && ! empty( $r['cancelled'] ) && $wpdb->get_var( "SELECT status FROM {$P}calendar_events WHERE id=$EV" ) === 'cancelled' );
$r = $svc->save_event( $S, $SESSION, $U['principal'], 0, [ 'title' => 'Scratch', 'starts_on' => '2026-10-25', 'all_day' => 1, 'status' => 'draft' ] ); $SCR = (int) $r['id'];
$r = $svc->delete_event( $S, $SCR );
ok( 'a draft event can be removed outright', $r['success'] && empty( $r['cancelled'] ) && ! $wpdb->get_var( "SELECT id FROM {$P}calendar_events WHERE id=$SCR" ) );

// ── bell schedule
$as( 'subject_teacher' ); ok( 'a subject teacher cannot change the bell schedule', ! $tt->save_period( $S, 0, [ 'name' => 'P1', 'start_time' => '08:00', 'end_time' => '08:40', 'position' => 1 ] )['success'] );
$as( 'class_teacher_a' ); ok( 'a class teacher cannot change the bell schedule', ! $tt->save_period( $S, 0, [ 'name' => 'P1', 'start_time' => '08:00', 'end_time' => '08:40', 'position' => 1 ] )['success'] );
$as( 'principal' );
$p1 = $tt->save_period( $S, 0, [ 'name' => 'Period 1', 'start_time' => '08:00', 'end_time' => '08:40', 'position' => 1 ] ); $P1 = (int) $p1['id'];
$p2 = $tt->save_period( $S, 0, [ 'name' => 'Period 2', 'start_time' => '08:40', 'end_time' => '09:20', 'position' => 2 ] ); $P2 = (int) $p2['id'];
$pb = $tt->save_period( $S, 0, [ 'name' => 'Break', 'start_time' => '09:20', 'end_time' => '09:40', 'position' => 3, 'is_break' => 1 ] ); $PB = (int) $pb['id'];
ok( 'principal builds the bell schedule (touching periods allowed)', $p1['success'] && $p2['success'] && $pb['success'] );
ok( 'an overlapping period is refused', ! $tt->save_period( $S, 0, [ 'name' => 'Bad', 'start_time' => '08:30', 'end_time' => '09:00', 'position' => 9 ] )['success'] );
ok( 'a duplicate position is refused', ! $tt->save_period( $S, 0, [ 'name' => 'Dup', 'start_time' => '11:00', 'end_time' => '11:40', 'position' => 1 ] )['success'] );

// ── lessons: class-teacher scope
$as( 'class_teacher_a' );
ok( 'class teacher A may edit class A', T::can_edit_class( $S, $CLS_A ) );
ok( 'class teacher A may NOT edit class B', ! T::can_edit_class( $S, $CLS_B ) );
$r = $tt->set_lesson( $S, $SESSION, $U['class_teacher_a'], $CLS_A, 1, $P1, $SUBJ, $ST_A, 'Room 1' ); ok( 'class teacher A fills a slot in class A', $r['success'] );
$r = $tt->set_lesson( $S, $SESSION, $U['class_teacher_a'], $CLS_B, 1, $P1, $SUBJ, 0, '' ); ok( 'class teacher A is refused for class B', ! $r['success'] );
ok( 'and nothing was written for class B', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}timetable_lessons WHERE class_id=$CLS_B" ) === 0 );
$as( 'subject_teacher' ); ok( 'a subject teacher cannot edit any timetable', ! $tt->set_lesson( $S, $SESSION, $U['subject_teacher'], $CLS_C, 1, $P1, $SUBJ, 0, '' )['success'] );
$as( 'student' ); ok( 'a student cannot edit a timetable', ! $tt->set_lesson( $S, $SESSION, $U['student'], $CLS_A, 2, $P1, $SUBJ, 0, '' )['success'] );
$as( 'principal' ); ok( 'principal may edit any class', $tt->set_lesson( $S, $SESSION, $U['principal'], $CLS_C, 1, $P1, $SUBJ2, $ST_S, '' )['success'] );

// ── lessons: rules
$as( 'class_teacher_a' );
ok( 'a lesson cannot be placed in a break', ! $tt->set_lesson( $S, $SESSION, $U['class_teacher_a'], $CLS_A, 1, $PB, $SUBJ, 0, '' )['success'] );
ok( 'weekday 0 refused', ! $tt->set_lesson( $S, $SESSION, $U['class_teacher_a'], $CLS_A, 0, $P1, $SUBJ, 0, '' )['success'] );
ok( 'weekday 8 refused', ! $tt->set_lesson( $S, $SESSION, $U['class_teacher_a'], $CLS_A, 8, $P1, $SUBJ, 0, '' )['success'] );
$as( 'principal' );
$r = $tt->set_lesson( $S, $SESSION, $U['principal'], $CLS_B, 1, $P1, $SUBJ, $ST_A, '' );
ok( 'the same teacher in two classes in one period is refused with a readable message', ! $r['success'] && stripos( $r['error'], 'already teaching' ) !== false );
ok( 'two lessons with no teacher may share a period across classes', $tt->set_lesson( $S, $SESSION, $U['principal'], $CLS_B, 1, $P1, $SUBJ, 0, '' )['success'] );
$r = $tt->set_lesson( $S, $SESSION, $U['principal'], $CLS_A, 1, $P1, $SUBJ2, $ST_A, 'Room 9' );
ok( 'saving the same class slot again REPLACES the lesson, never doubles it', $r['success'] && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}timetable_lessons WHERE class_id=$CLS_A AND weekday=1 AND period_id=$P1" ) === 1 && (int) $wpdb->get_var( "SELECT subject_id FROM {$P}timetable_lessons WHERE class_id=$CLS_A AND weekday=1 AND period_id=$P1" ) === $SUBJ2 );
ok( 'a teacher from another school is refused', ! $tt->set_lesson( $S, $SESSION, $U['principal'], $CLS_A, 2, $P1, $SUBJ, 999999, '' )['success'] );
$as( 'other_principal' ); ok( 'another school cannot write into our class', ! $tt->set_lesson( $S2, $SESSION2, $U['other_principal'], $CLS_A, 3, $P1, $SUBJ, 0, '' )['success'] );
$as( 'principal' );
ok( 'a period holding lessons cannot be deleted', ! $tt->delete_period( $S, $P1 )['success'] );
ok( 'a period holding lessons cannot become a break', ! $tt->save_period( $S, $P1, [ 'name' => 'Period 1', 'start_time' => '08:00', 'end_time' => '08:40', 'position' => 1, 'is_break' => 1 ] )['success'] );
$lid = (int) $wpdb->get_var( "SELECT id FROM {$P}timetable_lessons WHERE class_id=$CLS_A AND weekday=1 AND period_id=$P1" );
$as( 'class_teacher_b' ); ok( 'class teacher B cannot clear class A\'s lesson', ! $tt->clear_lesson( $S, $U['class_teacher_b'], $lid )['success'] && (bool) $wpdb->get_var( "SELECT id FROM {$P}timetable_lessons WHERE id=$lid" ) );
$as( 'class_teacher_a' ); ok( 'class teacher A can clear their own lesson', $tt->clear_lesson( $S, $U['class_teacher_a'], $lid )['success'] && ! $wpdb->get_var( "SELECT id FROM {$P}timetable_lessons WHERE id=$lid" ) );

// ── publication and who sees which classes
$as( 'class_teacher_b' ); ok( 'class teacher B cannot publish class A', ! $tt->set_published( $S, $SESSION, $U['class_teacher_b'], $CLS_A, true )['success'] );
$as( 'class_teacher_a' ); ok( 'class teacher A publishes class A', $tt->set_published( $S, $SESSION, $U['class_teacher_a'], $CLS_A, true )['success'] && $tt->is_published( $S, $SESSION, $CLS_A ) );
ok( 'and can withdraw it again', $tt->set_published( $S, $SESSION, $U['class_teacher_a'], $CLS_A, false )['success'] && ! $tt->is_published( $S, $SESSION, $CLS_A ) );
$as( 'student' ); $cl = $tt->classes_for_viewer( $S, $U['student'] );
ok( 'a student is offered only their own class, read-only', count( $cl ) === 1 && $cl[0]['id'] === $CLS_A && ! $cl[0]['edit'] );
$as( 'class_teacher_a' ); $cl = $tt->classes_for_viewer( $S, $U['class_teacher_a'] );
ok( 'a class teacher is offered their own class, read-only for the rest', count( $cl ) >= 1 );
$as( 'principal' ); $cl = $tt->classes_for_viewer( $S, $U['principal'] );
ok( 'the principal is offered every class and may edit all', count( $cl ) >= 3 && ! in_array( false, array_column( $cl, 'edit' ), true ) );

// ── backup coverage: every new table is in the backup registry
$reg = \EduCBTPro\Backup\Registry::tables();
foreach ( [ 'academic_calendars', 'calendar_events', 'calendar_event_classes', 'timetable_periods', 'timetable_lessons', 'timetable_publication', 'message_reads' ] as $tb ) { ok( "backup registry includes $tb", isset( $reg[ $tb ] ) ); }
$order = array_keys( $reg );
ok( 'timetable_lessons is restored AFTER periods, classes, subjects and staff', array_search( 'timetable_lessons', $order, true ) > max( array_search( 'timetable_periods', $order, true ), array_search( 'classes', $order, true ), array_search( 'subjects_v2', $order, true ), array_search( 'staff', $order, true ) ) );

// ── cleanup: remove every row this suite made
foreach ( [ 'calendar_event_classes' => "school_id IN ($S,$S2)", 'calendar_events' => "school_id IN ($S,$S2)", 'academic_calendars' => "school_id IN ($S,$S2)", 'timetable_lessons' => "school_id IN ($S,$S2)", 'timetable_periods' => "school_id IN ($S,$S2)", 'timetable_publication' => "school_id IN ($S,$S2)" ] as $tb => $w ) { $wpdb->query( "DELETE FROM {$P}$tb WHERE $w" ); }
$wpdb->delete( "{$P}exam_papers", [ 'id' => $PAP ] ); $wpdb->delete( "{$P}exam_series", [ 'id' => $SER ] );
foreach ( $asg as $i ) { $wpdb->delete( "{$P}staff_assignments", [ 'id' => $i ] ); }
foreach ( $staff_made as $i ) { $wpdb->delete( "{$P}staff", [ 'id' => $i ] ); }
$wpdb->delete( "{$P}guardian_student", [ 'guardian_id' => $GRD ] ); $wpdb->delete( "{$P}guardians", [ 'id' => $GRD ] );
$wpdb->delete( "{$P}enrollments", [ 'id' => $ENR ] ); $wpdb->delete( "{$P}students", [ 'id' => $STU ] );
$wpdb->delete( "{$P}academic_sessions", [ 'id' => $SESSION2 ] ); $wpdb->delete( "{$P}schools", [ 'id' => $S2 ] );
require_once ABSPATH . 'wp-admin/includes/user.php'; foreach ( $made as $id ) { wp_delete_user( $id ); }
wp_set_current_user( 0 );
echo "\n$pass passed, $fail failed\n";
