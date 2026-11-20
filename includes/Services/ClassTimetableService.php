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
        $t = Schema::table( 'timetable_publication' );
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$t} (school_id, session_id, class_id, published_at, published_by) VALUES (%d, %d, %d, %s, %d)
             ON DUPLICATE KEY UPDATE published_at = VALUES(published_at), published_by = VALUES(published_by)",
            $school_id, $session_id, $class_id, $publish ? current_time( 'mysql', true ) : null, $user_id
        ) );
        if ( ! $publish ) {
            $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET published_at = NULL WHERE session_id = %d AND class_id = %d AND school_id = %d", $session_id, $class_id, $school_id ) );
        }

        return [ 'success' => true ];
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
