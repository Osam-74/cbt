<?php

namespace EduCBTPro\Services;

use EduCBTPro\Core\Schema;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * PHASE 5 — timetable.
 *
 * There is no timetable table. A timetable is papers, grouped by date and sorted by
 * time. Storing it separately was what made v1's `exams` and `exam_timetables` drift
 * apart and disagree about duration.
 *
 * This class also answers the question the student portal actually asks: WHICH PAPER
 * CAN I OPEN RIGHT NOW. That is deliberately narrow — a student sees a paper only
 * when all of the following hold:
 *
 *   - they are enrolled in the class the paper is set for
 *   - they are registered for the subject
 *   - the paper is published
 *   - the clock is inside the sitting window
 *   - they have not already submitted an attempt
 *
 * Every one of those is a filter v1 lacked, and each omission is a support ticket:
 * a student seeing another class's paper, a paper for a subject they dropped, or a
 * paper they already sat.
 */
class TimetableService {

    /** Minutes before the scheduled time that a paper becomes openable. */
    public const EARLY_ENTRY_SECONDS = 900;

    /**
     * Papers for a class in a series, grouped by date — the printed timetable.
     *
     * @return array<string,array<int,array<string,mixed>>>
     */
    public function for_class( int $school_id, int $class_id, int $series_id ): array {
        global $wpdb;

        $papers   = Schema::table( 'exam_papers' );
        $subjects = Schema::table( 'subjects_v2' );

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.id, p.scheduled_at, p.duration_seconds, p.venue, p.question_count,
                        p.status, s.name AS subject_name, s.code AS subject_code
                 FROM {$papers} p
                 INNER JOIN {$subjects} s ON s.id = p.subject_id
                 WHERE p.school_id = %d AND p.class_id = %d AND p.series_id = %d
                   AND p.status <> 'cancelled'
                 ORDER BY p.scheduled_at ASC",
                $school_id,
                $class_id,
                $series_id
            ),
            ARRAY_A
        );

        $grouped = [];

        foreach ( $rows as $row ) {
            $date = substr( (string) $row['scheduled_at'], 0, 10 );

            $row['duration_minutes'] = (int) round( absint( $row['duration_seconds'] ) / 60 );
            // When the PAPER stops being available (its closing time), not when one student's time would end.
            $closing = ( new \EduCBTPro\Core\ExamClock() )->paper_closes_at( $row );
            $row['ends_at'] = $closing !== null ? gmdate( 'Y-m-d H:i:s', $closing ) : '';

            $grouped[ $date ][] = $row;
        }

        return $grouped;
    }

    /**
     * The whole school's timetable for a series — the exam officer's planning view.
     */
    public function for_series( int $school_id, int $series_id ): array {
        global $wpdb;

        $papers   = Schema::table( 'exam_papers' );
        $subjects = Schema::table( 'subjects_v2' );
        $classes  = Schema::table( 'classes' );
        $levels   = Schema::table( 'class_levels' );
        $invig    = Schema::table( 'paper_invigilators' );
        $staff    = Schema::table( 'staff' );

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.id, p.scheduled_at, p.closes_at, p.duration_seconds, p.venue, p.status,
                        p.level_id, p.department_id, p.is_practice, p.delivery_mode, p.requires_access_code, p.access_code,
                        p.retake_of_paper_id, p.retaken_by_paper_id,
                        MIN(pi.staff_id) AS invigilator_id,
                        s.name AS subject_name,
                        COALESCE(NULLIF(c.display_name, ''), lv.name, '') AS class_name,
                        GROUP_CONCAT(CONCAT(st.first_name, ' ', st.last_name) SEPARATOR ', ') AS invigilators
                 FROM {$papers} p
                 INNER JOIN {$subjects} s ON s.id = p.subject_id
                 LEFT JOIN {$classes} c ON c.id = p.class_id
                 LEFT JOIN {$levels} lv ON lv.id = COALESCE(c.level_id, p.level_id) AND lv.school_id = p.school_id
                 LEFT JOIN {$invig} pi ON pi.paper_id = p.id
                 LEFT JOIN {$staff} st ON st.id = pi.staff_id
                 WHERE p.school_id = %d AND p.series_id = %d AND p.status <> 'cancelled'
                 GROUP BY p.id
                 ORDER BY p.scheduled_at ASC",
                $school_id,
                $series_id
            ),
            ARRAY_A
        );

        $grouped = [];

        foreach ( $rows as $row ) {
            // Provide local-time equivalents for datetime-local inputs in the
            // reschedule form. Without these, the form would show UTC times and
            // saving would shift everything by the timezone offset.
            $row['scheduled_at_local'] = str_replace( ' ', 'T', substr( get_date_from_gmt( (string) $row['scheduled_at'] ), 0, 16 ) );
            $row['closes_at_local']     = '';
            if ( ! empty( $row['closes_at'] ) && $row['closes_at'] !== '0000-00-00 00:00:00' ) {
                $row['closes_at_local'] = str_replace( ' ', 'T', substr( get_date_from_gmt( (string) $row['closes_at'] ), 0, 16 ) );
            }
            $grouped[ substr( (string) $row['scheduled_at'], 0, 10 ) ][] = $row;
        }

        return $grouped;
    }

    /**
     * Papers this student may open right now.
     *
     * @return array<int,array<string,mixed>>
     */
    public function active_for_student( int $school_id, int $student_id ): array {
        global $wpdb;

        $papers      = Schema::table( 'exam_papers' );
        $subjects    = Schema::table( 'subjects_v2' );
        $enrollments = Schema::table( 'enrollments' );
        $registered  = Schema::table( 'student_subjects' );
        $attempts    = Schema::table( 'attempts' );

        $now = current_time( 'mysql', true );

        $sessions = Schema::table( 'academic_sessions' );

        // Registration decides what a student sits.
        //
        // The clause below used to read "registered OR enrolled in the class",
        // which meant a student who had never registered the subject was still
        // shown the paper simply for being in that class — registration was
        // optional in practice, and a student could sit a subject they do not
        // offer.
        //
        // Registration is now authoritative. The class fallback applies ONLY to a
        // student who has registered nothing at all, so a school that has not yet
        // rolled registration out is not locked out of its own examinations.
        $open_now = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.id, p.scheduled_at, p.closes_at, p.duration_seconds, p.question_count,
                        p.requires_access_code, p.is_practice, p.delivery_mode, p.allow_review,
                        s.name AS subject_name,
                        (SELECT a.id FROM {$attempts} a
                          WHERE a.paper_id = p.id AND a.student_id = %d
                          ORDER BY a.id DESC LIMIT 1) AS attempt_id,
                        (SELECT a2.status FROM {$attempts} a2
                          WHERE a2.paper_id = p.id AND a2.student_id = %d
                          ORDER BY a2.id DESC LIMIT 1) AS attempt_status
                 FROM {$papers} p
                 INNER JOIN {$subjects} s ON s.id = p.subject_id
                 WHERE p.school_id = %d
                   AND p.status = 'published'
                   AND p.is_practice = 0
                   AND p.scheduled_at <= %s
                   AND (
                       (SELECT a3.status FROM {$attempts} a3
                         WHERE a3.paper_id = p.id AND a3.student_id = %d
                         ORDER BY a3.id DESC LIMIT 1) IS NULL
                       OR (SELECT a4.status FROM {$attempts} a4
                         WHERE a4.paper_id = p.id AND a4.student_id = %d
                         ORDER BY a4.id DESC LIMIT 1) = 'in_progress'
                   )
                   AND (
                       EXISTS (SELECT 1 FROM {$registered} rs WHERE rs.student_id = %d AND rs.subject_id = p.subject_id)
                       OR (
                           NOT EXISTS (SELECT 1 FROM {$registered} rs2 WHERE rs2.student_id = %d)
                           AND p.class_id IS NOT NULL
                           AND EXISTS (
                               SELECT 1 FROM {$enrollments} e
                               INNER JOIN {$sessions} ss ON ss.id = e.session_id AND ss.is_current = 1
                               WHERE e.student_id = %d AND e.class_id = p.class_id AND e.status = 'active'
                           )
                       )
                   )
                 ORDER BY p.scheduled_at ASC",
                $student_id,
                $student_id,
                $school_id,
                $now,
                $student_id,
                $student_id,
                $student_id,
                $student_id,
                // Third $student_id for the registration clause: registered,
                // has-no-registrations-at-all, and enrolled.
                $student_id
            ),
            ARRAY_A
        );

        // The PAPER clock decides whether the paper is still available: its "Closes at" time, or the end of the scheduled day
        // when none was set. It is applied here through ExamClock, the one place the rule lives, and never from any student's
        // duration. (A student who is already writing keeps appearing so they can resume until their own effective deadline.)
        $clock = new \EduCBTPro\Core\ExamClock();
        return array_values( array_filter( $open_now, static function ( array $row ) use ( $clock ): bool {
            $closing = $clock->paper_closes_at( [ 'scheduled_at' => $row['scheduled_at'], 'closes_at' => $row['closes_at'], 'is_practice' => 0 ] );
            return $closing === null || $clock->now() < $closing;
        } ) );
    }

    /**
     * Upcoming papers for a student — the dashboard's "what's next" panel.
     */
    public function upcoming_for_student( int $school_id, int $student_id, int $limit = 10 ): array {
        // Papers that are still ahead or open: Scheduled and Live. A closed paper is not "upcoming" (see schedule_for_student for the
        // full picture, which keeps it visible as Closed). The state is the lifecycle one, from the paper clock, never from a
        // student's duration.
        $rows = array_filter(
            $this->schedule_for_student( $school_id, $student_id, 500 ),
            static fn( array $r ): bool => in_array( (string) $r['lifecycle'], [ \EduCBTPro\Core\ExamClock::STATE_SCHEDULED, \EduCBTPro\Core\ExamClock::STATE_LIVE ], true )
        );

        // Same order callers always had: soonest first (the dashboard's "next exam" reads the first row).
        $rows = array_values( $rows );
        usort( $rows, static fn( array $x, array $y ): int => strcmp( (string) $x['scheduled_at'], (string) $y['scheduled_at'] ) );

        return array_slice( $rows, 0, max( 1, $limit ) );
    }

    /**
     * Every paper released to this student that they should still be able to see, each with its lifecycle state:
     *
     *   scheduled  published, opens later         (an upcoming examination)
     *   live       open now                       (available)
     *   closed     its closing time has passed    (stays visible, marked Closed, so it never looks as if it was unpublished)
     *
     * Unpublished papers are never returned: they were not released. Withdrawn papers are therefore absent too, which is right,
     * and a paper that merely reached its closing time is NOT, which is the point.
     *
     * Closed papers are kept for the current term (via the paper's series), or for 30 days when a paper has no series, so the list
     * does not grow without end. The student's own attempt status is attached so a finished sitting keeps its completion status.
     *
     * @return array<int,array<string,mixed>> ordered: live first, then scheduled by date, then closed newest first
     */
    public function schedule_for_student( int $school_id, int $student_id, int $limit = 60 ): array {
        global $wpdb;

        $papers      = Schema::table( 'exam_papers' );
        $subjects    = Schema::table( 'subjects_v2' );
        $enrollments = Schema::table( 'enrollments' );
        $registered  = Schema::table( 'student_subjects' );
        $sessions    = Schema::table( 'academic_sessions' );
        $series      = Schema::table( 'exam_series' );
        $terms       = Schema::table( 'terms' );
        $attempts    = Schema::table( 'attempts' );

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.id, p.scheduled_at, p.closes_at, p.duration_seconds, p.venue, p.access_code, p.requires_access_code,
                        p.delivery_mode, p.status, p.is_practice, p.series_id, s.name AS subject_name,
                        (SELECT a.status FROM {$attempts} a WHERE a.paper_id = p.id AND a.student_id = %d ORDER BY a.id DESC LIMIT 1) AS attempt_status,
                        (SELECT a2.id FROM {$attempts} a2 WHERE a2.paper_id = p.id AND a2.student_id = %d ORDER BY a2.id DESC LIMIT 1) AS attempt_id,
                        t.is_current AS term_is_current
                 FROM {$papers} p
                 INNER JOIN {$subjects} s ON s.id = p.subject_id
                 LEFT JOIN {$series} se ON se.id = p.series_id
                 LEFT JOIN {$terms} t ON t.id = se.term_id
                 WHERE p.school_id = %d
                   AND p.is_practice = 0
                   AND p.status IN ('published', 'closed', 'completed')
                   AND (
                       EXISTS (SELECT 1 FROM {$registered} rs WHERE rs.student_id = %d AND rs.subject_id = p.subject_id)
                       OR (p.class_id IS NOT NULL AND EXISTS (
                           SELECT 1 FROM {$enrollments} e
                           INNER JOIN {$sessions} ss ON ss.id = e.session_id AND ss.is_current = 1
                           WHERE e.student_id = %d AND e.class_id = p.class_id AND e.status = 'active'
                       ))
                   )
                 ORDER BY p.scheduled_at ASC
                 LIMIT 400",
                $student_id,
                $student_id,
                $school_id,
                $student_id,
                $student_id
            ),
            ARRAY_A
        );

        $clock = new \EduCBTPro\Core\ExamClock();
        $now   = $clock->now();
        $out   = [];

        foreach ( $rows as $row ) {
            $state = $clock->lifecycle( $row, $now );

            // A paper that was withdrawn (stored closed, closing time still ahead) was taken back from students: not shown.
            if ( $state === \EduCBTPro\Core\ExamClock::STATE_UNPUBLISHED ) {
                continue;
            }

            if ( $state === \EduCBTPro\Core\ExamClock::STATE_CLOSED ) {
                $closing = $clock->paper_closes_at( $row );
                $recent  = $closing !== null && ( $now - $closing ) <= 30 * DAY_IN_SECONDS;
                $in_term = $row['term_is_current'] !== null && (int) $row['term_is_current'] === 1;
                if ( ! $in_term && ! ( $row['term_is_current'] === null && $recent ) ) {
                    continue;
                }
            }

            $row['lifecycle'] = $state;
            $out[]            = $row;
        }

        $rank = [
            \EduCBTPro\Core\ExamClock::STATE_LIVE      => 0,
            \EduCBTPro\Core\ExamClock::STATE_SCHEDULED => 1,
            \EduCBTPro\Core\ExamClock::STATE_CLOSED    => 2,
        ];
        usort( $out, static function ( array $x, array $y ) use ( $rank ): int {
            $r = $rank[ $x['lifecycle'] ] <=> $rank[ $y['lifecycle'] ];
            if ( $r !== 0 ) {
                return $r;
            }
            // Closed: newest first. Live and scheduled: soonest first.
            return $x['lifecycle'] === \EduCBTPro\Core\ExamClock::STATE_CLOSED
                ? strcmp( (string) $y['scheduled_at'], (string) $x['scheduled_at'] )
                : strcmp( (string) $x['scheduled_at'], (string) $y['scheduled_at'] );
        } );

        return array_slice( $out, 0, max( 1, $limit ) );
    }

    /**
     * May this student open this specific paper? Returns a reason on refusal so the
     * portal can say something useful rather than "access denied".
     *
     * @return array{allowed:bool,reason:string,paper?:array<string,mixed>}
     */
    public function can_open( int $school_id, int $student_id, int $paper_id, string $access_code = '' ): array {
        global $wpdb;

        $papers      = Schema::table( 'exam_papers' );
        $enrollments = Schema::table( 'enrollments' );
        $registered  = Schema::table( 'student_subjects' );

        $paper = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$papers} WHERE id = %d AND school_id = %d", $paper_id, $school_id ),
            ARRAY_A
        );

        if ( ! $paper ) {
            return [ 'allowed' => false, 'reason' => 'paper_not_found' ];
        }

        if ( (string) $paper['status'] !== 'published' ) {
            // A paper taken offline (its closing time passed, or the office closed it) tells the student it has CLOSED, not
            // the vaguer "not available", so a student who arrives late knows to see their teacher rather than wait.
            return [ 'allowed' => false, 'reason' => (string) $paper['status'] === 'closed' ? 'window_closed' : 'paper_not_published' ];
        }

        // Access gate: the student must be registered for this paper's subject
        // OR be enrolled in the paper's class for the current session. Subject
        // registration is preferred (it survives class promotions) but class
        // enrollment is the fallback for schools that haven't completed subject
        // registration yet.
        $offers = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$registered} WHERE student_id = %d AND subject_id = %d",
                $student_id,
                absint( $paper['subject_id'] )
            )
        );

        if ( ! $offers && ! empty( $paper['class_id'] ) ) {
            $sessions = Schema::table( 'academic_sessions' );
            $offers = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT 1 FROM {$enrollments} e
                     INNER JOIN {$sessions} ss ON ss.id = e.session_id AND ss.is_current = 1
                     WHERE e.student_id = %d AND e.class_id = %d AND e.status = 'active'
                     LIMIT 1",
                    $student_id,
                    absint( $paper['class_id'] )
                )
            );
        }

        // If the paper has no class restriction, any actively enrolled student may sit it.
        if ( ! $offers && empty( $paper['class_id'] ) ) {
            $sessions = Schema::table( 'academic_sessions' );
            $offers = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT 1 FROM {$enrollments} e
                     INNER JOIN {$sessions} ss ON ss.id = e.session_id AND ss.is_current = 1
                     WHERE e.student_id = %d AND e.status = 'active'
                     LIMIT 1",
                    $student_id
                )
            );
        }

        if ( ! $offers ) {
            return [ 'allowed' => false, 'reason' => 'subject_not_registered' ];
        }

        // Two independent clocks (see ExamClock). THIS is the PAPER clock: the paper can be started from its scheduled start
        // time, exactly, until its closing time. Publishing it earlier does not open it. No student's duration is involved.
        $clock = new \EduCBTPro\Core\ExamClock();
        $now   = $clock->now();
        $start = (int) $clock->paper_opens_at( $paper );

        if ( $now < $start ) {
            return [ 'allowed' => false, 'reason' => 'too_early' ];
        }

        // For practice/CA tests, duration_seconds is how long each student has to
        // COMPLETE the test once they start — NOT when the test stops being
        // available. The test stays open as long as it is published, unless an
        // optional closes_at time has been set and has passed.
        if ( ! empty( $paper['is_practice'] ) ) {
            $practice_close = $clock->paper_closes_at( $paper );
            if ( $practice_close !== null && $now >= $practice_close ) {
                return [ 'allowed' => false, 'reason' => 'window_closed' ];
            }
        } else {
            // A scheduled examination stops being available at the paper's closing time: "Closes at", or the end of the
            // scheduled day when none was set. Never scheduled_at + one student's duration.
            $window_end = $clock->paper_closes_at( $paper );
            if ( $window_end !== null && $now >= $window_end ) {
                return [ 'allowed' => false, 'reason' => 'window_closed' ];
            }
        }

        $existing = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, status FROM ' . Schema::table( 'attempts' ) . ' WHERE paper_id = %d AND student_id = %d',
                $paper_id,
                $student_id
            ),
            ARRAY_A
        );

        if ( $existing && (string) $existing['status'] !== 'in_progress' ) {
            return [ 'allowed' => false, 'reason' => 'already_submitted' ];
        }

        // The access code is checked last, so a student who fails an earlier test is
        // not told the code was the problem.
        if ( ! empty( $paper['requires_access_code'] ) ) {
            if ( strcasecmp( trim( $access_code ), (string) $paper['access_code'] ) !== 0 ) {
                return [ 'allowed' => false, 'reason' => 'invalid_access_code' ];
            }
        }

        return [ 'allowed' => true, 'reason' => '', 'paper' => $paper ];
    }
}
