<?php

namespace EduCBTPro\Services;

use EduCBTPro\Core\Capabilities;
use EduCBTPro\Core\Gate;
use EduCBTPro\Core\Schema;
use EduCBTPro\Core\Scope;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class teaching timetable.
 *
 * A bell schedule of periods (a break is a period, so no lesson can be placed in it), and lessons:
 * a class, on a weekday (1 = Monday ... 7 = Sunday), in a period, for a subject, taught by a teacher.
 *
 * WHO MAY EDIT
 *   - The school's bell schedule (periods) is the calendar managers' job (CalendarService::can_manage()).
 *   - A class's lessons: the managers for any class, and a CLASS TEACHER for the class they are class
 *     teacher of, and no other. Checked here on every write against the database, never against a
 *     posted class id: a class teacher who posts someone else's class id is refused.
 *
 * CLASHES are impossible at the database: class_slot (a class has one lesson per slot) and teacher_slot
 * (a teacher is in one place per slot) are unique keys, so two people saving at the same moment cannot
 * both win. This service checks first only to give a readable message.
 */
class ClassTimetableService {

    public const WEEKDAYS = [ 1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday' ];

    // ── Permissions ──────────────────────────────────────────────────

    public static function can_manage_all(): bool {
        return CalendarService::can_manage();
    }

    /** @return array<int,int> ids of the classes this user is class teacher of */
    public static function my_class_ids( int $school_id ): array {
        $actor = ( new Scope() )->actor();
        if ( $actor['type'] !== Scope::ACTOR_STAFF || absint( $actor['id'] ) === 0 ) {
            return [];
        }
        global $wpdb;

        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            'SELECT DISTINCT class_id FROM ' . Schema::table( 'staff_assignments' ) . "
             WHERE school_id = %d AND staff_id = %d AND status = 'active' AND assignment_type = 'class_teacher' AND class_id > 0",
            $school_id, absint( $actor['id'] )
        ) ) );
    }

    public static function can_edit_class( int $school_id, int $class_id ): bool {
        if ( $class_id <= 0 ) {
            return false;
        }
        if ( self::can_manage_all() ) {
            return true;
        }

        return in_array( $class_id, self::my_class_ids( $school_id ), true );
    }

    // ── Pure helpers ─────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $in
     * @return array{ok:bool,errors:array<int,string>,clean:array<string,mixed>}
     */
    public static function validate_period( array $in ): array {
        $errors = [];
        $name   = trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) );
        if ( $name === '' ) {
            $errors[] = 'A period needs a name.';
        }
        $st = CalendarService::clean_time( (string) ( $in['start_time'] ?? '' ) );
        $et = CalendarService::clean_time( (string) ( $in['end_time'] ?? '' ) );
        if ( $st === '' || $et === '' ) {
            $errors[] = 'Give a valid start and end time.';
        } elseif ( $et <= $st ) {
            $errors[] = 'A period must end after it starts.';
        }
        $pos = (int) ( $in['position'] ?? 0 );
        if ( $pos < 1 || $pos > 30 ) {
            $errors[] = 'Position must be between 1 and 30.';
        }

        return [
            'ok'     => empty( $errors ),
            'errors' => $errors,
            'clean'  => [ 'name' => mb_substr( $name, 0, 60 ), 'start_time' => $st, 'end_time' => $et, 'position' => $pos, 'is_break' => ! empty( $in['is_break'] ) ? 1 : 0 ],
        ];
    }

    /**
     * Do two periods overlap in time? Touching (one ends as the next begins) is allowed.
     */
    public static function overlaps( string $a_start, string $a_end, string $b_start, string $b_end ): bool {
        return $a_start < $b_end && $b_start < $a_end;
    }

    // ── Periods ──────────────────────────────────────────────────────

    /** @return array<int,array<string,mixed>> */
    public function periods( int $school_id ): array {
        global $wpdb;

        return (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . Schema::table( 'timetable_periods' ) . ' WHERE school_id = %d ORDER BY position ASC', $school_id
        ), ARRAY_A );
    }

    /** @return array{success:bool,errors?:array<int,string>,id?:int} */
    public function save_period( int $school_id, int $period_id, array $in ): array {
        if ( ! self::can_manage_all() ) {
            return [ 'success' => false, 'errors' => [ 'Only the school office can change the bell schedule.' ] ];
        }
        $v = self::validate_period( $in );
        if ( ! $v['ok'] ) {
            return [ 'success' => false, 'errors' => $v['errors'] ];
        }
        $c = $v['clean'];
        global $wpdb;
        $t = Schema::table( 'timetable_periods' );

        foreach ( $this->periods( $school_id ) as $p ) {
            if ( (int) $p['id'] === $period_id ) {
                continue;
            }
            if ( (int) $p['position'] === $c['position'] ) {
                return [ 'success' => false, 'errors' => [ 'Another period already has that position.' ] ];
            }
            if ( self::overlaps( $c['start_time'], $c['end_time'], (string) $p['start_time'], (string) $p['end_time'] ) ) {
                return [ 'success' => false, 'errors' => [ sprintf( 'This overlaps "%s".', $p['name'] ) ] ];
            }
        }

        if ( $period_id > 0 ) {
            $own = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE id = %d AND school_id = %d", $period_id, $school_id ) );
            if ( $own !== $period_id ) {
                return [ 'success' => false, 'errors' => [ 'That period was not found.' ] ];
            }
            // A period that already holds lessons cannot become a break: its lessons would sit in a break.
            if ( $c['is_break'] && (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'timetable_lessons' ) . ' WHERE period_id = %d AND school_id = %d', $period_id, $school_id ) ) > 0 ) {
                return [ 'success' => false, 'errors' => [ 'This period already has lessons, so it cannot be made a break.' ] ];
            }
            $wpdb->update( $t, $c, [ 'id' => $period_id, 'school_id' => $school_id ] );

            return [ 'success' => true, 'id' => $period_id ];
        }

        $c['school_id'] = $school_id;
        $wpdb->insert( $t, $c );

        return $wpdb->insert_id ? [ 'success' => true, 'id' => (int) $wpdb->insert_id ] : [ 'success' => false, 'errors' => [ 'The period could not be saved.' ] ];
    }

    /**
     * A typical Nigerian school day, as a starting point the office can then adjust: lessons begin at 08:15, each period is
     * 40 minutes, with a short break after the second period and a long break after the fifth.
     *
     * Pure: it only works out the rows, so it can be tested without a database. Nothing is stored here.
     *
     * @return array<int,array{name:string,start_time:string,end_time:string,position:int,is_break:int}>
     */
    public static function typical_day( string $start = '08:15', int $period_minutes = 40, int $short_break = 15, int $long_break = 30, int $periods = 8 ): array {
        $period_minutes = max( 20, min( 90, $period_minutes ) );
        $periods        = max( 2, min( 12, $periods ) );
        [ $h, $m ]      = array_map( 'intval', explode( ':', $start ) );
        $t              = $h * 60 + $m;
        $fmt            = static fn ( int $x ): string => sprintf( '%02d:%02d', intdiv( $x, 60 ), $x % 60 );
        $out            = [];
        $pos            = 1;
        $n              = 0;

        for ( $i = 1; $i <= $periods; $i++ ) {
            $out[] = [ 'name' => 'Period ' . $i, 'start_time' => $fmt( $t ), 'end_time' => $fmt( $t + $period_minutes ), 'position' => $pos++, 'is_break' => 0 ];
            $t    += $period_minutes;
            $n++;
            if ( $i === 2 && $i < $periods ) {
                $out[] = [ 'name' => 'Short break', 'start_time' => $fmt( $t ), 'end_time' => $fmt( $t + $short_break ), 'position' => $pos++, 'is_break' => 1 ];
                $t    += $short_break;
            }
            if ( $i === 5 && $i < $periods ) {
                $out[] = [ 'name' => 'Long break', 'start_time' => $fmt( $t ), 'end_time' => $fmt( $t + $long_break ), 'position' => $pos++, 'is_break' => 1 ];
                $t    += $long_break;
            }
        }

        return $out;
    }

    /**
     * Fill an empty bell schedule with the typical day. Refuses when the school already has periods: an existing
     * schedule (and the lessons built on it) is never replaced or reshuffled by this.
     *
     * @return array{success:bool,error?:string,added?:int}
     */
    public function apply_typical_day( int $school_id, array $in = [] ): array {
        if ( ! self::can_manage_all() ) {
            return [ 'success' => false, 'error' => 'Only the school office can change the bell schedule.' ];
        }
        if ( ! empty( $this->periods( $school_id ) ) ) {
            return [ 'success' => false, 'error' => 'This school already has periods. Edit the day below, so no lesson is moved by accident.' ];
        }
        $start = CalendarService::clean_time( (string) ( $in['day_start'] ?? '08:15' ) ) ?: '08:15';
        $rows  = [];
        foreach ( self::typical_day( substr( $start, 0, 5 ), (int) ( $in['period_minutes'] ?? 40 ), (int) ( $in['short_break'] ?? 15 ), (int) ( $in['long_break'] ?? 30 ), (int) ( $in['period_count'] ?? 8 ) ) as $r ) {
            [ $sh, $sm ] = array_map( 'intval', explode( ':', $r['start_time'] ) );
            [ $eh, $em ] = array_map( 'intval', explode( ':', $r['end_time'] ) );
            $rows[]      = [ 'id' => 0, 'name' => $r['name'], 'minutes' => ( $eh * 60 + $em ) - ( $sh * 60 + $sm ), 'is_break' => $r['is_break'] ];
        }
        $res = $this->save_schedule( $school_id, $start, $rows );

        return ! empty( $res['success'] ) ? [ 'success' => true, 'added' => count( $rows ) ] : [ 'success' => false, 'error' => implode( ' ', (array) ( $res['errors'] ?? [] ) ) ];
    }

    /**
     * Turn the office's list (in order, each row a lesson period or a break with a length in minutes) into timed rows.
     * Each row starts when the one above ends, so changing one length, or adding a period before a break, moves everything after it.
     *
     * Pure: no database. Rows keep the id they came with so a lesson stays on its period when times change.
     *
     * @param array<int,array<string,mixed>> $rows  each: id (0 for a new row), name, minutes, is_break
     * @return array{ok:bool,errors:array<int,string>,rows:array<int,array<string,mixed>>}
     */
    public static function lay_out( string $day_start, array $rows ): array {
        $errors = [];
        $start  = CalendarService::clean_time( $day_start );
        if ( $start === '' ) {
            $errors[] = 'Give the time the school day starts.';
        }
        $rows = array_values( $rows );
        if ( empty( $rows ) ) {
            $errors[] = 'Add at least one period.';
        }
        if ( count( $rows ) > 30 ) {
            $errors[] = 'A day can have at most 30 periods and breaks.';
        }
        $out = [];
        $t   = 0;
        if ( $start !== '' ) {
            [ $h, $m ] = array_map( 'intval', explode( ':', $start ) );
            $t         = $h * 60 + $m;
        }
        $fmt   = static fn ( int $x ): string => sprintf( '%02d:%02d', intdiv( $x, 60 ), $x % 60 );
        $names = [];
        $lessons_seen = 0;
        foreach ( $rows as $i => $r ) {
            $name = trim( sanitize_text_field( (string) ( $r['name'] ?? '' ) ) );
            $mins = (int) ( $r['minutes'] ?? 0 );
            $brk  = ! empty( $r['is_break'] ) ? 1 : 0;
            $n    = $i + 1;
            if ( $name === '' ) {
                $errors[] = "Row $n needs a name.";
            }
            if ( $mins < 1 || $mins > 240 ) {
                $errors[] = "Row $n ($name): the length must be between 1 and 240 minutes.";
            }
            $key = mb_strtolower( $name );
            if ( $name !== '' && isset( $names[ $key ] ) ) {
                $errors[] = "\"$name\" is used twice. Give each period its own name.";
            }
            $names[ $key ] = true;
            if ( ! $brk ) {
                $lessons_seen++;
            }
            $end = $t + max( 0, $mins );
            if ( $end > 24 * 60 - 1 ) {
                $errors[] = 'The day runs past midnight. Shorten something.';
                break;
            }
            $out[] = [ 'id' => (int) ( $r['id'] ?? 0 ), 'name' => mb_substr( $name, 0, 60 ), 'start_time' => $fmt( $t ), 'end_time' => $fmt( $end ), 'position' => $n, 'is_break' => $brk, 'minutes' => $mins ];
            $t = $end;
        }
        if ( ! empty( $rows ) && $lessons_seen === 0 ) {
            $errors[] = 'A day needs at least one lesson period, not only breaks.';
        }

        return [ 'ok' => empty( $errors ), 'errors' => array_values( array_unique( $errors ) ), 'rows' => $out ];
    }

    /** The current bell schedule as editable rows: the day start, and each row's length in minutes. */
    public function schedule_rows( int $school_id ): array {
        $rows = [];
        foreach ( $this->periods( $school_id ) as $p ) {
            [ $sh, $sm ] = array_map( 'intval', explode( ':', substr( (string) $p['start_time'], 0, 5 ) ) );
            [ $eh, $em ] = array_map( 'intval', explode( ':', substr( (string) $p['end_time'], 0, 5 ) ) );
            $rows[]      = [ 'id' => (int) $p['id'], 'name' => (string) $p['name'], 'minutes' => ( $eh * 60 + $em ) - ( $sh * 60 + $sm ), 'is_break' => (int) $p['is_break'] ];
        }

        return $rows;
    }

    /**
     * Save the whole day in one go. Rows that already exist keep their id (so every lesson stays where it is, whatever the times do);
     * new rows are added; rows left out are removed only when they hold no lessons. A period that holds lessons can never become a break.
     * Nothing is written unless the whole list is valid.
     *
     * @return array{success:bool,errors?:array<int,string>}
     */
    public function save_schedule( int $school_id, string $day_start, array $rows ): array {
        if ( ! self::can_manage_all() ) {
            return [ 'success' => false, 'errors' => [ 'Only the school office can change the bell schedule.' ] ];
        }
        global $wpdb;
        $pt = Schema::table( 'timetable_periods' );
        $lt = Schema::table( 'timetable_lessons' );

        $plan = self::lay_out( $day_start, $rows );
        if ( ! $plan['ok'] ) {
            return [ 'success' => false, 'errors' => $plan['errors'] ];
        }
        $existing = [];
        foreach ( $this->periods( $school_id ) as $p ) {
            $existing[ (int) $p['id'] ] = $p;
        }
        $keep   = [];
        $errors = [];
        foreach ( $plan['rows'] as $r ) {
            if ( $r['id'] > 0 ) {
                if ( ! isset( $existing[ $r['id'] ] ) ) {
                    $errors[] = 'One of the periods was not found. Reload the page and try again.';
                    continue;
                }
                $keep[ $r['id'] ] = true;
                $held = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$lt} WHERE period_id = %d AND school_id = %d", $r['id'], $school_id ) );
                if ( $r['is_break'] && $held > 0 && (int) $existing[ $r['id'] ]['is_break'] === 0 ) {
                    $errors[] = sprintf( '"%s" holds %d lesson%s, so it cannot become a break. Clear them first.', $existing[ $r['id'] ]['name'], $held, $held === 1 ? '' : 's' );
                }
            }
        }
        foreach ( $existing as $id => $p ) {
            if ( isset( $keep[ $id ] ) ) {
                continue;
            }
            $held = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$lt} WHERE period_id = %d AND school_id = %d", $id, $school_id ) );
            if ( $held > 0 ) {
                $errors[] = sprintf( '"%s" holds %d lesson%s, so it cannot be removed. Clear them first.', $p['name'], $held, $held === 1 ? '' : 's' );
            }
        }
        if ( ! empty( $errors ) ) {
            return [ 'success' => false, 'errors' => array_values( array_unique( $errors ) ) ];
        }

        // Positions are unique per school, so move the survivors out of the way first, then write the final values.
        $wpdb->query( 'START TRANSACTION' );
        $ok = true;
        $wpdb->query( $wpdb->prepare( "UPDATE {$pt} SET position = position + 1000 WHERE school_id = %d", $school_id ) );
        foreach ( $existing as $id => $p ) {
            if ( ! isset( $keep[ $id ] ) ) {
                $ok = $ok && $wpdb->delete( $pt, [ 'id' => $id, 'school_id' => $school_id ] ) !== false;
            }
        }
        foreach ( $plan['rows'] as $r ) {
            $data = [ 'name' => $r['name'], 'start_time' => $r['start_time'], 'end_time' => $r['end_time'], 'position' => $r['position'], 'is_break' => $r['is_break'] ];
            if ( $r['id'] > 0 ) {
                $ok = $ok && $wpdb->update( $pt, $data, [ 'id' => $r['id'], 'school_id' => $school_id ] ) !== false;
            } else {
                $ok = $ok && (bool) $wpdb->insert( $pt, $data + [ 'school_id' => $school_id ] );
            }
        }
        if ( $ok ) {
            $wpdb->query( 'COMMIT' );

            return [ 'success' => true ];
        }
        $wpdb->query( 'ROLLBACK' );

        return [ 'success' => false, 'errors' => [ 'The schedule could not be saved. Nothing was changed.' ] ];
    }

    /** A period with lessons in it is kept: removing it would silently delete those lessons. */
    public function delete_period( int $school_id, int $period_id ): array {
        if ( ! self::can_manage_all() ) {
            return [ 'success' => false, 'error' => 'Only the school office can change the bell schedule.' ];
        }
        global $wpdb;
        $n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'timetable_lessons' ) . ' WHERE period_id = %d AND school_id = %d', $period_id, $school_id ) );
        if ( $n > 0 ) {
            return [ 'success' => false, 'error' => sprintf( 'This period holds %d lesson%s. Clear them first.', $n, $n === 1 ? '' : 's' ) ];
        }
        $wpdb->delete( Schema::table( 'timetable_periods' ), [ 'id' => $period_id, 'school_id' => $school_id ] );

        return [ 'success' => true ];
    }

    // ── Lessons ──────────────────────────────────────────────────────

    /** @return array<int,array<string,mixed>> */
    public function lessons_for_class( int $school_id, int $session_id, int $class_id ): array {
        global $wpdb;

        return (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT l.*, sub.name AS subject_name, TRIM(CONCAT(st.first_name, CHAR(32), st.last_name)) AS teacher_name
             FROM ' . Schema::table( 'timetable_lessons' ) . ' l
             LEFT JOIN ' . Schema::table( 'subjects_v2' ) . ' sub ON sub.id = l.subject_id
             LEFT JOIN ' . Schema::table( 'staff' ) . ' st ON st.id = l.staff_id
             WHERE l.school_id = %d AND l.session_id = %d AND l.class_id = %d',
            $school_id, $session_id, $class_id
        ), ARRAY_A );
    }

    /**
     * A teacher's own week: every lesson where they are the teacher, in any class. Only lessons of PUBLISHED class timetables are
     * included, so a half-built timetable never reaches a teacher's dashboard before the class teacher has published it.
     *
     * @return array<int,array<string,mixed>>
     */
    public function lessons_for_staff( int $school_id, int $session_id, int $staff_id ): array {
        global $wpdb;
        if ( $staff_id <= 0 ) {
            return [];
        }

        return (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT l.*, sub.name AS subject_name, c.display_name AS class_name
             FROM ' . Schema::table( 'timetable_lessons' ) . ' l
             INNER JOIN ' . Schema::table( 'timetable_publication' ) . ' pub ON pub.school_id = l.school_id AND pub.session_id = l.session_id AND pub.class_id = l.class_id AND pub.published_at IS NOT NULL
             LEFT JOIN ' . Schema::table( 'subjects_v2' ) . ' sub ON sub.id = l.subject_id
             LEFT JOIN ' . Schema::table( 'classes' ) . ' c ON c.id = l.class_id
             WHERE l.school_id = %d AND l.session_id = %d AND l.staff_id = %d',
            $school_id, $session_id, $staff_id
        ), ARRAY_A );
    }

    /**
     * The lessons a student (or parent) may see for a class: nothing until the timetable is published.
     *
     * @return array<int,array<string,mixed>>
     */
    public function published_lessons_for_class( int $school_id, int $session_id, int $class_id ): array {
        return $this->is_published( $school_id, $session_id, $class_id ) ? $this->lessons_for_class( $school_id, $session_id, $class_id ) : [];
    }

    /**
     * Put a lesson in a slot (or replace what is there).
     *
     * @return array{success:bool,error?:string}
     */
    public function set_lesson( int $school_id, int $session_id, int $user_id, int $class_id, int $weekday, int $period_id, int $subject_id, int $staff_id, string $room ): array {
        if ( ! self::can_edit_class( $school_id, $class_id ) ) {
            return [ 'success' => false, 'error' => 'You can only edit the timetable of a class you are class teacher of.' ];
        }
        if ( $weekday < 1 || $weekday > 7 ) {
            return [ 'success' => false, 'error' => 'Choose a weekday.' ];
        }
        global $wpdb;

        // Every id posted must belong to THIS school: never trust the form.
        $class_ok  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'classes' ) . ' WHERE id = %d AND school_id = %d', $class_id, $school_id ) );
        $period    = $wpdb->get_row( $wpdb->prepare( 'SELECT id, is_break FROM ' . Schema::table( 'timetable_periods' ) . ' WHERE id = %d AND school_id = %d', $period_id, $school_id ), ARRAY_A );
        $subject_ok = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'subjects_v2' ) . ' WHERE id = %d AND school_id = %d', $subject_id, $school_id ) );
        $session_ok = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'academic_sessions' ) . ' WHERE id = %d AND school_id = %d', $session_id, $school_id ) );
        if ( ! $class_ok || ! $period || ! $subject_ok || ! $session_ok ) {
            return [ 'success' => false, 'error' => 'That class, period, subject or session was not found.' ];
        }
        if ( (int) $period['is_break'] === 1 ) {
            return [ 'success' => false, 'error' => 'A lesson cannot be placed in a break.' ];
        }
        if ( $staff_id > 0 ) {
            $staff_ok = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'staff' ) . ' WHERE id = %d AND school_id = %d', $staff_id, $school_id ) );
            if ( ! $staff_ok ) {
                return [ 'success' => false, 'error' => 'That teacher was not found.' ];
            }
            // The teacher must be in one place at a time. Readable message first; the unique key is the real guard.
            $clash = $wpdb->get_row( $wpdb->prepare(
                'SELECT l.class_id, c.display_name AS class_name FROM ' . Schema::table( 'timetable_lessons' ) . ' l LEFT JOIN ' . Schema::table( 'classes' ) . ' c ON c.id = l.class_id
                 WHERE l.session_id = %d AND l.staff_id = %d AND l.weekday = %d AND l.period_id = %d AND l.class_id <> %d',
                $session_id, $staff_id, $weekday, $period_id, $class_id
            ), ARRAY_A );
            if ( $clash ) {
                return [ 'success' => false, 'error' => sprintf( 'That teacher is already teaching %s in this period.', $clash['class_name'] ?: 'another class' ) ];
            }
        }

        $t   = Schema::table( 'timetable_lessons' );
        $row = [
            'school_id' => $school_id, 'session_id' => $session_id, 'class_id' => $class_id, 'period_id' => $period_id,
            'weekday' => $weekday, 'subject_id' => $subject_id, 'staff_id' => $staff_id > 0 ? $staff_id : null,
            'room' => mb_substr( sanitize_text_field( $room ), 0, 60 ), 'created_by' => $user_id,
        ];

        $existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE session_id = %d AND class_id = %d AND weekday = %d AND period_id = %d", $session_id, $class_id, $weekday, $period_id ) );
        $wpdb->suppress_errors( true );
        $ok = $existing
            ? $wpdb->update( $t, $row, [ 'id' => $existing, 'school_id' => $school_id ] ) !== false
            : (bool) $wpdb->insert( $t, $row );
        $wpdb->suppress_errors( false );

        return $ok ? [ 'success' => true ] : [ 'success' => false, 'error' => 'Someone else just filled that slot. Reload and try again.' ];
    }

    public function clear_lesson( int $school_id, int $user_id, int $lesson_id ): array {
        global $wpdb;
        $t   = Schema::table( 'timetable_lessons' );
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, class_id FROM {$t} WHERE id = %d AND school_id = %d", $lesson_id, $school_id ), ARRAY_A );
        if ( ! $row ) {
            return [ 'success' => false, 'error' => 'That lesson was not found.' ];
        }
        if ( ! self::can_edit_class( $school_id, (int) $row['class_id'] ) ) {
            return [ 'success' => false, 'error' => 'You can only edit the timetable of a class you are class teacher of.' ];
        }
        $wpdb->delete( $t, [ 'id' => $lesson_id, 'school_id' => $school_id ] );

        return [ 'success' => true ];
    }

    // ── Publication ──────────────────────────────────────────────────

    public function is_published( int $school_id, int $session_id, int $class_id ): bool {
        global $wpdb;

        return (bool) $wpdb->get_var( $wpdb->prepare(
            'SELECT 1 FROM ' . Schema::table( 'timetable_publication' ) . ' WHERE school_id = %d AND session_id = %d AND class_id = %d AND published_at IS NOT NULL',
            $school_id, $session_id, $class_id
        ) );
    }

    public function set_published( int $school_id, int $session_id, int $user_id, int $class_id, bool $publish ): array {
        if ( ! self::can_edit_class( $school_id, $class_id ) ) {
            return [ 'success' => false, 'error' => 'You can only publish the timetable of a class you are class teacher of.' ];
        }
        global $wpdb;
        $t      = Schema::table( 'timetable_publication' );
        $was_on = $this->is_published( $school_id, $session_id, $class_id );
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$t} (school_id, session_id, class_id, published_at, published_by) VALUES (%d, %d, %d, %s, %d)
             ON DUPLICATE KEY UPDATE published_at = VALUES(published_at), published_by = VALUES(published_by)",
            $school_id, $session_id, $class_id, $publish ? current_time( 'mysql', true ) : null, $user_id
        ) );
        if ( ! $publish ) {
            $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET published_at = NULL WHERE session_id = %d AND class_id = %d AND school_id = %d", $session_id, $class_id, $school_id ) );
        }
        // Tell the class once, when it goes live: not on a re-save, and not when it is withdrawn.
        if ( $publish && ! $was_on ) {
            $this->tell_class( $school_id, $class_id, $user_id );
        }

        return [ 'success' => true ];
    }

    /** The people who read a class timetable: its students, their parents, and the teachers who teach it. Never the person publishing. */
    public static function class_audience( int $school_id, int $class_id ): array {
        global $wpdb;
        $ids = [];
        $q   = [
            'SELECT st.wp_user_id FROM ' . Schema::table( 'enrollments' ) . ' e JOIN ' . Schema::table( 'students' ) . ' st ON st.id = e.student_id WHERE st.school_id = %d AND e.class_id = %d',
            'SELECT g.wp_user_id FROM ' . Schema::table( 'enrollments' ) . ' e JOIN ' . Schema::table( 'guardian_student' ) . ' gs ON gs.student_id = e.student_id JOIN ' . Schema::table( 'guardians' ) . ' g ON g.id = gs.guardian_id WHERE g.school_id = %d AND e.class_id = %d',
            'SELECT sf.wp_user_id FROM ' . Schema::table( 'staff_assignments' ) . ' sa JOIN ' . Schema::table( 'staff' ) . ' sf ON sf.id = sa.staff_id WHERE sf.school_id = %d AND sa.class_id = %d',
        ];
        foreach ( $q as $sql ) {
            foreach ( (array) $wpdb->get_col( $wpdb->prepare( $sql, $school_id, $class_id ) ) as $u ) {
                if ( (int) $u > 0 ) { $ids[ (int) $u ] = true; }
            }
        }

        return array_keys( $ids );
    }

    private function tell_class( int $school_id, int $class_id, int $actor_id ): void {
        global $wpdb;
        $name = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT display_name FROM ' . Schema::table( 'classes' ) . ' WHERE id = %d AND school_id = %d', $class_id, $school_id ) );
        $who  = array_values( array_diff( self::class_audience( $school_id, $class_id ), [ $actor_id ] ) );
        ( new NotificationService() )->notify_many( $school_id, $who, NotificationService::TIMETABLE_PUBLISHED, ( $name !== '' ? $name . ' timetable' : 'Class timetable' ) . ' is published', 'Open it to see your week.' );
    }

    /**
     * The classes this person may see a timetable for, and whether they may edit it.
     * Managers: every class. A class teacher: their own to edit, plus any class they teach in to read.
     * A student or parent: only their own classes, and only once published.
     *
     * @return array<int,array{id:int,name:string,edit:bool}>
     */
    public function classes_for_viewer( int $school_id, int $user_id ): array {
        global $wpdb;
        $ct      = Schema::table( 'classes' );
        $viewer  = ( new CalendarService() )->viewer( $school_id, $user_id );
        $editors = self::can_manage_all() ? null : self::my_class_ids( $school_id );

        if ( $viewer['manager'] ) {
            $rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, display_name AS name FROM {$ct} WHERE school_id = %d ORDER BY display_name", $school_id ), ARRAY_A );
        } elseif ( empty( $viewer['class_ids'] ) ) {
            return [];
        } else {
            $in   = implode( ',', array_map( 'intval', $viewer['class_ids'] ) );
            $rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, display_name AS name FROM {$ct} WHERE school_id = %d AND id IN ({$in}) ORDER BY display_name", $school_id ), ARRAY_A );
        }

        $out = [];
        foreach ( $rows as $r ) {
            $cid  = (int) $r['id'];
            $edit = $editors === null ? true : in_array( $cid, $editors, true );
            $out[] = [ 'id' => $cid, 'name' => (string) $r['name'], 'edit' => $edit ];
        }

        return $out;
    }
}
