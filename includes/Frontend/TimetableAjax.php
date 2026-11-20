<?php

namespace EduCBTPro\Frontend;

use EduCBTPro\Core\Schema;
use EduCBTPro\Core\TenantContext;
use EduCBTPro\Services\CalendarService;
use EduCBTPro\Services\ClassTimetableService as T;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Live class timetable.
 *
 * Three small actions that let the timetable page save a lesson without reloading and pick up other people's changes:
 *   educbt_tt_state  the grid for one class as JSON (what the page polls)
 *   educbt_tt_save   put a lesson in a slot
 *   educbt_tt_clear  empty a slot
 *
 * None of them decide anything themselves. Who may edit which class, breaks, teacher double-booking and "this id belongs to
 * this school" are all enforced inside ClassTimetableService, the same code the page uses. The school is worked out from the
 * signed-in person's own record, never from anything sent by the browser, and a timetable that has not been published is only
 * ever returned to someone who may edit it.
 */
class TimetableAjax {

    public const NONCE = 'educbt_tt_live';

    public function init(): void {
        add_action( 'wp_ajax_educbt_tt_state', [ $this, 'state' ] );
        add_action( 'wp_ajax_educbt_tt_save', [ $this, 'save' ] );
        add_action( 'wp_ajax_educbt_tt_clear', [ $this, 'clear' ] );
    }

    /** The signed-in person's school, from their own record. 0 when they have none. */
    private function school_id(): int {
        $sid = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        if ( $sid > 0 ) {
            return $sid;
        }
        global $wpdb;
        $uid = get_current_user_id();
        foreach ( [ 'staff', 'students', 'guardians' ] as $tbl ) {
            $sid = absint( $wpdb->get_var( $wpdb->prepare( 'SELECT school_id FROM ' . Schema::table( $tbl ) . ' WHERE wp_user_id = %d LIMIT 1', $uid ) ) );
            if ( $sid > 0 ) {
                return $sid;
            }
        }

        return 0;
    }

    private function guard(): int {
        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'error' => 'Sign in again.' ], 401 );
        }
        if ( ! wp_verify_nonce( (string) ( $_REQUEST['_nonce'] ?? '' ), self::NONCE ) ) {
            wp_send_json_error( [ 'error' => 'This page expired. Reload it and try again.' ], 403 );
        }
        $sid = $this->school_id();
        if ( $sid <= 0 ) {
            wp_send_json_error( [ 'error' => 'No school found for your account.' ], 403 );
        }

        return $sid;
    }

    /** Everything the grid needs for one class, shaped for the page. */
    public static function snapshot( int $school_id, int $user_id, int $class_id ): array {
        $tt         = new T();
        $session_id = ( new CalendarService() )->current_session_id( $school_id );
        $classes    = $tt->classes_for_viewer( $school_id, $user_id );
        $can_edit   = false;
        $label      = '';
        $found      = false;
        foreach ( $classes as $c ) {
            if ( (int) $c['id'] === $class_id ) {
                $found    = true;
                $can_edit = (bool) $c['edit'];
                $label    = (string) $c['name'];
            }
        }
        if ( ! $found ) {
            return [ 'ok' => false, 'error' => 'That class is not available to you.' ];
        }
        $published = $session_id ? $tt->is_published( $school_id, $session_id, $class_id ) : false;
        // Unpublished timetables belong to the people who edit them.
        $hidden  = ! $can_edit && ! T::can_manage_all() && ! $published;
        $lessons = [];
        if ( ! $hidden && $session_id ) {
            foreach ( $tt->lessons_for_class( $school_id, $session_id, $class_id ) as $l ) {
                $lessons[] = [
                    'id' => (int) $l['id'], 'weekday' => (int) $l['weekday'], 'period_id' => (int) $l['period_id'],
                    'subject_id' => (int) $l['subject_id'], 'subject' => (string) $l['subject_name'],
                    'staff_id' => (int) ( $l['staff_id'] ?? 0 ), 'teacher' => trim( (string) $l['teacher_name'] ), 'room' => (string) $l['room'],
                ];
            }
        }
        $state = [ 'ok' => true, 'class_id' => $class_id, 'label' => $label, 'can_edit' => $can_edit, 'published' => $published, 'hidden' => $hidden, 'lessons' => $lessons ];
        // A cheap fingerprint so the page only redraws when something really changed.
        $state['version'] = md5( (string) wp_json_encode( [ $lessons, $published, $hidden ] ) );

        return $state;
    }

    public function state(): void {
        $sid = $this->guard();
        wp_send_json( self::snapshot( $sid, get_current_user_id(), absint( $_REQUEST['class_id'] ?? 0 ) ) );
    }

    public function save(): void {
        $sid        = $this->guard();
        $uid        = get_current_user_id();
        $session_id = ( new CalendarService() )->current_session_id( $sid );
        if ( ! $session_id ) {
            wp_send_json( [ 'ok' => false, 'error' => 'No academic session has been set up yet.' ] );
        }
        $class_id = absint( $_POST['class_id'] ?? 0 );
        $r        = ( new T() )->set_lesson(
            $sid, $session_id, $uid, $class_id, absint( $_POST['weekday'] ?? 0 ), absint( $_POST['period_id'] ?? 0 ),
            absint( $_POST['subject_id'] ?? 0 ), absint( $_POST['staff_id'] ?? 0 ), (string) wp_unslash( $_POST['room'] ?? '' )
        );
        if ( empty( $r['success'] ) ) {
            wp_send_json( [ 'ok' => false, 'error' => (string) ( $r['error'] ?? 'Could not save.' ) ] );
        }
        wp_send_json( self::snapshot( $sid, $uid, $class_id ) );
    }

    public function clear(): void {
        $sid      = $this->guard();
        $uid      = get_current_user_id();
        $class_id = absint( $_POST['class_id'] ?? 0 );
        $r        = ( new T() )->clear_lesson( $sid, $uid, absint( $_POST['lesson_id'] ?? 0 ) );
        if ( empty( $r['success'] ) ) {
            wp_send_json( [ 'ok' => false, 'error' => (string) ( $r['error'] ?? 'Could not clear.' ) ] );
        }
        wp_send_json( self::snapshot( $sid, $uid, $class_id ) );
    }
}
