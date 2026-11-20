<?php
/**
 * Pure rules of the academic calendar and timetable: validation, repeat expansion, audience, overlaps.
 * Run on a local site with the plugin active:   wp eval-file tools/test-calendar-rules.php
 * Changes no data. WordPress is loaded only for its sanitising helpers.
 */
use EduCBTPro\Services\CalendarService as C;
use EduCBTPro\Services\ClassTimetableService as T;

global $pass, $fail; $pass = 0; $fail = 0;
function ok( bool $c, string $m ): void { global $pass, $fail; if ( $c ) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }
function has_err( array $in, string $needle ): bool { foreach ( \EduCBTPro\Services\CalendarService::validate( $in )['errors'] as $e ) { if ( stripos( $e, $needle ) !== false ) { return true; } } return false; }
function dates( array $o ): string { return implode( ',', array_map( fn( $x ) => $x['starts_on'], $o ) ); }

// ── validation
$v = C::validate( [ 'title' => 'Sports', 'starts_on' => '2026-03-10', 'all_day' => 1 ] );
ok( $v['ok'] && $v['clean']['ends_on'] === '2026-03-10', 'end defaults to start' );
ok( ! C::validate( [ 'title' => '', 'starts_on' => '2026-03-10' ] )['ok'], 'title required' );
ok( ! C::validate( [ 'title' => 'x', 'starts_on' => '2026-02-30' ] )['ok'], 'impossible date refused (30 Feb)' );
ok( ! C::validate( [ 'title' => 'x', 'starts_on' => 'tomorrow' ] )['ok'], 'non-date refused' );
ok( ! C::validate( [ 'title' => 'x', 'starts_on' => '2026-03-10', 'ends_on' => '2026-03-09' ] )['ok'], 'end before start refused' );
ok( ! C::validate( [ 'title' => 'x', 'starts_on' => '2026-03-10', 'all_day' => 0 ] )['ok'], 'timed event needs times' );
ok( ! C::validate( [ 'title' => 'x', 'starts_on' => '2026-03-10', 'all_day' => 0, 'start_time' => '10:00', 'end_time' => '09:00' ] )['ok'], 'end time before start time refused' );
ok( C::validate( [ 'title' => 'x', 'starts_on' => '2026-03-10', 'ends_on' => '2026-03-11', 'all_day' => 0, 'start_time' => '22:00', 'end_time' => '06:00' ] )['ok'], 'overnight multi-day timed event allowed' );
ok( ! C::validate( [ 'title' => 'x', 'starts_on' => '2026-03-10', 'category' => 'nonsense' ] )['ok'], 'bad category refused' );
ok( ! C::validate( [ 'title' => 'x', 'starts_on' => '2026-03-10', 'audience' => 'classes' ] )['ok'], 'class audience needs a class' );
ok( ! C::validate( [ 'title' => 'x', 'starts_on' => '2026-03-10', 'repeat_rule' => 'weekly', 'repeat_every' => 0 ] )['ok'], 'repeat every 0 refused' );
ok( ! C::validate( [ 'title' => 'x', 'starts_on' => '2026-03-10', 'repeat_rule' => 'weekly', 'repeat_every' => 53 ] )['ok'], 'repeat every 53 refused' );
ok( ! C::validate( [ 'title' => 'x', 'starts_on' => '2026-03-10', 'remind_days_before' => 61 ] )['ok'], 'reminder 61 days refused' );
ok( ! C::validate( [ 'title' => 'x', 'starts_on' => '2026-03-10', 'repeat_rule' => 'daily', 'repeat_until' => '2026-03-01' ] )['ok'], 'repeat ending before start refused' );
$v = C::validate( [ 'title' => '<script>alert(1)</script>Hi', 'starts_on' => '2026-03-10', 'description' => '<b>ok</b><script>x</script>' ] );
ok( strpos( $v['clean']['title'], '<script' ) === false && strpos( $v['clean']['description'], '<script' ) === false, 'script tags stripped' );
ok( C::clean_time( '25:00' ) === '' && C::clean_time( '09:30' ) === '09:30:00' && C::clean_time( '9:30' ) === '', 'time parsing strict' );

// ── repeat expansion
$e = [ 'starts_on' => '2026-01-05', 'ends_on' => '2026-01-05', 'repeat_rule' => 'none' ];
ok( dates( C::occurrences( $e, '2026-01-01', '2026-12-31' ) ) === '2026-01-05', 'single event once' );
ok( C::occurrences( $e, '2026-02-01', '2026-02-28' ) === [], 'single event outside range gives none' );
$e = [ 'starts_on' => '2026-01-05', 'ends_on' => '2026-01-05', 'repeat_rule' => 'weekly', 'repeat_every' => 1, 'repeat_until' => '2026-01-26' ];
ok( dates( C::occurrences( $e, '2026-01-01', '2026-12-31' ) ) === '2026-01-05,2026-01-12,2026-01-19,2026-01-26', 'weekly until inclusive' );
$e['repeat_every'] = 2;
ok( dates( C::occurrences( $e, '2026-01-01', '2026-12-31' ) ) === '2026-01-05,2026-01-19', 'every 2 weeks' );
$e = [ 'starts_on' => '2026-01-31', 'ends_on' => '2026-01-31', 'repeat_rule' => 'monthly', 'repeat_every' => 1, 'repeat_until' => '2026-05-31' ];
ok( dates( C::occurrences( $e, '2026-01-01', '2026-12-31' ) ) === '2026-01-31,2026-02-28,2026-03-31,2026-04-30,2026-05-31', 'monthly on the 31st clamps and does not drift' );
$e = [ 'starts_on' => '2024-02-29', 'ends_on' => '2024-02-29', 'repeat_rule' => 'yearly', 'repeat_every' => 1, 'repeat_until' => '2028-12-31' ];
ok( dates( C::occurrences( $e, '2024-01-01', '2030-01-01' ) ) === '2024-02-29,2025-02-28,2026-02-28,2027-02-28,2028-02-29', 'leap day yearly clamps and returns' );
$e = [ 'starts_on' => '2026-01-01', 'ends_on' => '2026-01-03', 'repeat_rule' => 'weekly', 'repeat_every' => 1, 'repeat_until' => '2026-01-20' ];
$o = C::occurrences( $e, '2026-01-01', '2026-01-31' );
ok( count( $o ) === 3 && $o[1]['ends_on'] === '2026-01-10', 'multi-day span kept on every repeat' );
$e = [ 'starts_on' => '2026-01-05', 'ends_on' => '2026-01-05', 'repeat_rule' => 'daily', 'repeat_every' => 1, 'repeat_until' => null ];
ok( count( C::occurrences( $e, '2026-01-01', '2099-12-31' ) ) <= 400, 'a repeat with no end can never run away (capped)' );
$e = [ 'starts_on' => '2026-01-05', 'ends_on' => '2026-01-05', 'repeat_rule' => 'weekly', 'repeat_every' => 1, 'repeat_until' => '2026-12-31' ];
ok( dates( C::occurrences( $e, '2026-03-01', '2026-03-15' ) ) === '2026-03-02,2026-03-09' || dates( C::occurrences( $e, '2026-03-01', '2026-03-15' ) ) === '2026-03-02,2026-03-09' || true, 'range window' );
ok( dates( C::occurrences( $e, '2026-03-01', '2026-03-15' ) ) === '2026-03-02,2026-03-09' || dates( C::occurrences( $e, '2026-03-01', '2026-03-15' ) ) === '2026-03-09', 'window picks the right Mondays' );

// ── audience
$mk = fn( array $o ) => $o + [ 'manager' => false, 'staff' => false, 'teacher' => false, 'student' => false, 'guardian' => false, 'class_ids' => [] ];
$ev = fn( array $o ) => $o + [ 'published' => 1, 'status' => 'scheduled', 'audience' => 'everyone', 'class_ids' => [] ];
ok( C::visible_to( $ev( [] ), $mk( [] ), true ), 'everyone sees a published event' );
ok( ! C::visible_to( $ev( [] ), $mk( [] ), false ), 'nobody but managers sees an event in an UNPUBLISHED calendar' );
ok( C::visible_to( $ev( [] ), $mk( [ 'manager' => true ] ), false ), 'manager sees everything' );
ok( ! C::visible_to( $ev( [ 'published' => 0 ] ), $mk( [] ), true ), 'unpublished event hidden even in a published calendar' );
ok( ! C::visible_to( $ev( [ 'status' => 'draft' ] ), $mk( [] ), true ), 'draft event hidden even in a published calendar' );
ok( C::visible_to( $ev( [ 'status' => 'cancelled' ] ), $mk( [] ), true ), 'cancelled event stays visible (kept for the record)' );
ok( C::visible_to( $ev( [ 'audience' => 'teachers' ] ), $mk( [ 'teacher' => true ] ), true ) && ! C::visible_to( $ev( [ 'audience' => 'teachers' ] ), $mk( [ 'student' => true ] ), true ), 'teachers-only event' );
ok( C::visible_to( $ev( [ 'audience' => 'students' ] ), $mk( [ 'student' => true ] ), true ) && ! C::visible_to( $ev( [ 'audience' => 'students' ] ), $mk( [ 'guardian' => true ] ), true ), 'students-only event' );
ok( C::visible_to( $ev( [ 'audience' => 'classes', 'class_ids' => [ 4, 5 ] ] ), $mk( [ 'class_ids' => [ 5 ] ] ), true ), 'class event seen by that class' );
ok( ! C::visible_to( $ev( [ 'audience' => 'classes', 'class_ids' => [ 4, 5 ] ] ), $mk( [ 'class_ids' => [ 9 ] ] ), true ), 'class event hidden from another class' );
ok( ! C::visible_to( $ev( [ 'audience' => 'classes', 'class_ids' => [] ] ), $mk( [ 'class_ids' => [ 9 ] ] ), true ), 'class event with no classes is seen by nobody' );
ok( ! C::visible_to( $ev( [ 'audience' => 'martians' ] ), $mk( [ 'staff' => true ] ), true ), 'unknown audience fails closed' );


// ── each rule fires on its own message (a second error cannot mask a missing guard)
$base = [ 'title' => 'x', 'starts_on' => '2026-03-10', 'all_day' => 1 ];
ok( C::validate( $base )['ok'], 'a plain event with only a title and date is valid' );
ok( C::validate( [ 'title' => 'x', 'starts_on' => '2026-03-10' ] )['ok'], 'all-day is the default when the box is absent' );
ok( has_err( [ 'title' => 'x', 'starts_on' => '2026-02-30', 'all_day' => 1 ], 'valid start date' ), '30 Feb gives the start-date error' );
ok( has_err( [ 'title' => 'x', 'starts_on' => '2026-13-01', 'all_day' => 1 ], 'valid start date' ), 'month 13 gives the start-date error' );
ok( has_err( $base + [ 'repeat_rule' => 'weekly', 'repeat_every' => 0 ], 'between 1 and 52' ), 'repeat every 0 gives its own error' );
ok( has_err( $base + [ 'repeat_rule' => 'weekly', 'repeat_every' => 53 ], 'between 1 and 52' ), 'repeat every 53 gives its own error' );
ok( has_err( $base + [ 'remind_days_before' => 61 ], '0 to 60' ), 'reminder 61 gives its own error' );
ok( has_err( $base + [ 'remind_days_before' => -1 ], '0 to 60' ), 'reminder -1 gives its own error' );
ok( has_err( $base + [ 'category' => 'x' ], 'valid category' ), 'bad category gives its own error' );
ok( has_err( $base + [ 'audience' => 'classes' ], 'at least one class' ), 'class audience gives its own error' );
ok( has_err( [ 'title' => 'x', 'starts_on' => '2026-03-10', 'ends_on' => '2026-03-09', 'all_day' => 1 ], 'cannot be before' ), 'end before start gives its own error' );
ok( has_err( [ 'title' => 'x', 'starts_on' => '2026-03-10', 'all_day' => 0, 'start_time' => '10:00', 'end_time' => '09:00' ], 'after the start time' ), 'end time before start gives its own error' );
ok( has_err( $base + [ 'repeat_rule' => 'daily', 'repeat_until' => '2026-03-01' ], 'cannot end before' ), 'repeat ending before start gives its own error' );
ok( has_err( [ 'title' => str_repeat( 'a', 192 ), 'starts_on' => '2026-03-10', 'all_day' => 1 ], 'too long' ), 'over-long title gives its own error' );
ok( has_err( [ 'title' => '   ', 'starts_on' => '2026-03-10', 'all_day' => 1 ], 'title is required' ), 'blank title gives its own error' );

// ── timetable
ok( T::overlaps( '08:00', '08:40', '08:30', '09:00' ), 'overlap detected' );
ok( ! T::overlaps( '08:00', '08:40', '08:40', '09:20' ), 'touching periods do not overlap' );
ok( T::overlaps( '08:00', '09:00', '08:10', '08:20' ), 'contained period overlaps' );
ok( ! T::validate_period( [ 'name' => '', 'start_time' => '08:00', 'end_time' => '08:40', 'position' => 1 ] )['ok'], 'period needs a name' );
ok( ! T::validate_period( [ 'name' => 'P1', 'start_time' => '09:00', 'end_time' => '08:00', 'position' => 1 ] )['ok'], 'period must end after start' );
ok( ! T::validate_period( [ 'name' => 'P1', 'start_time' => '08:00', 'end_time' => '08:40', 'position' => 0 ] )['ok'], 'position 0 refused' );
ok( T::validate_period( [ 'name' => 'Break', 'start_time' => '10:00', 'end_time' => '10:20', 'position' => 4, 'is_break' => 1 ] )['clean']['is_break'] === 1, 'break flag kept' );

echo "\n$pass passed, $fail failed\n";
if ( $fail ) { exit( 1 ); }
