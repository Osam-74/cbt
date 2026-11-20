<?php
/**
 * Splitting a class into arms: moving students from a class that has no arms (SS1) into the arm classes of the SAME level
 * (SS1 A, SS1 B...).
 *
 * This is not a promotion. Nobody is promoted, repeated or demoted, so it does not go through PromotionService (which demands an
 * outcome and a reason, and marks the old enrolment "transferred"). The student's enrolment row is kept and simply points at the
 * new class, so everything that hangs off it (attempts, history, registrations) stays attached.
 *
 * What it will NOT do: move a student who already has scores recorded THIS TERM in the old class. Scores and results are filed per
 * class (positions and class averages are worked out per class), so the student would arrive in the new arm with no scores and
 * the old class would lose a student its scores still name. The school splits first, then records scores; the refusal says so.
 */

namespace EduCBTPro\Services;

use EduCBTPro\Core\Schema;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class ArmAssignmentService {

    /**
     * The rules for one student, with no database in sight.
     *
     * @param array{class_id:int,level_id:int} $from   The class the student is in now.
     * @param array{class_id:int,level_id:int,active:bool} $to  The class they are going to.
     * @return string '' when it is allowed, otherwise a short reason the office can act on.
     */
    public static function refusal( array $from, array $to, bool $in_current_session, int $scores_this_term ): string {
        if ( ! $in_current_session ) {
            return 'Not enrolled in the current session.';
        }
        if ( (int) $to['class_id'] === (int) $from['class_id'] ) {
            return 'Already in that class.';
        }
        if ( empty( $to['active'] ) ) {
            return 'That class is not active.';
        }
        if ( (int) $to['level_id'] <= 0 || (int) $to['level_id'] !== (int) $from['level_id'] ) {
            return 'A different level. Use Promotion to move students between levels.';
        }
        if ( $scores_this_term > 0 ) {
            return 'Already has ' . $scores_this_term . ' score' . ( $scores_this_term === 1 ? '' : 's' ) . ' recorded this term in the current class. Scores are filed per class, so split before scores are recorded.';
        }

        return '';
    }

    /**
     * Classes a student of $class_id could be split into: same level, active, not the class itself.
     *
     * @return array<int,array{id:int,name:string,arm:string}>
     */
    public function arm_targets( int $school_id, int $class_id ): array {
        global $wpdb;
        $t   = Schema::table( 'classes' );
        $lvl = (int) $wpdb->get_var( $wpdb->prepare( "SELECT level_id FROM {$t} WHERE id = %d AND school_id = %d", $class_id, $school_id ) );
        if ( $lvl <= 0 ) {
            return [];
        }
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT id, display_name, arm FROM {$t} WHERE school_id = %d AND level_id = %d AND status = 'active' AND id <> %d ORDER BY arm, display_name",
            $school_id, $lvl, $class_id
        ), ARRAY_A );

        return array_map( static fn ( $r ) => [ 'id' => (int) $r['id'], 'name' => (string) $r['display_name'], 'arm' => (string) $r['arm'] ], $rows );
    }

    /**
     * Move the given students into $to_class_id.
     *
     * @param int[] $student_ids
     * @param int[] $allowed_class_ids  Classes the person may manage; empty means the whole school. Both ends of every move must be inside it.
     * @return array{success:bool,error?:string,moved:int,skipped:array<int,array{student_id:int,name:string,reason:string}>}
     */
    public function assign( int $school_id, array $student_ids, int $to_class_id, int $actor_id, array $allowed_class_ids = [] ): array {
        global $wpdb;
        $student_ids = array_values( array_unique( array_filter( array_map( 'intval', $student_ids ), static fn ( $i ) => $i > 0 ) ) );
        $out         = [ 'success' => false, 'moved' => 0, 'skipped' => [] ];

        if ( ! $student_ids ) {
            $out['error'] = 'Tick at least one student.';
            return $out;
        }
        if ( count( $student_ids ) > 500 ) {
            $out['error'] = 'Move at most 500 students at a time.';
            return $out;
        }

        $classes = Schema::table( 'classes' );
        $enr     = Schema::table( 'enrollments' );
        $stu     = $wpdb->prefix . 'educbt_students';
        $scores  = Schema::table( 'assessment_scores' );

        $target = $wpdb->get_row( $wpdb->prepare( "SELECT id, level_id, status, display_name FROM {$classes} WHERE id = %d AND school_id = %d", $to_class_id, $school_id ), ARRAY_A );
        if ( ! $target ) {
            $out['error'] = 'Choose the arm to move them into.';
            return $out;
        }
        if ( $allowed_class_ids && ! in_array( $to_class_id, array_map( 'intval', $allowed_class_ids ), true ) ) {
            $out['error'] = 'You cannot move students into that class.';
            return $out;
        }

        $session    = ( new AcademicYearService() )->current_session( $school_id );
        $session_id = (int) ( $session['id'] ?? 0 );
        $term_id    = (int) ( ( new AcademicYearService() )->current_term( $school_id )['id'] ?? 0 );
        if ( $session_id <= 0 ) {
            $out['error'] = 'There is no current session.';
            return $out;
        }

        $in = implode( ',', array_fill( 0, count( $student_ids ), '%d' ) );
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT e.id AS enrollment_id, e.student_id, e.class_id, c.level_id, CONCAT(s.first_name, ' ', s.last_name) AS name
               FROM {$enr} e JOIN {$stu} s ON s.id = e.student_id AND s.school_id = e.school_id
               LEFT JOIN {$classes} c ON c.id = e.class_id
              WHERE e.school_id = %d AND e.session_id = %d AND e.status = 'active' AND e.student_id IN ({$in})",
            array_merge( [ $school_id, $session_id ], $student_ids )
        ), ARRAY_A );
        $by_student = [];
        foreach ( $rows as $r ) { $by_student[ (int) $r['student_id'] ] = $r; }

        $audit = new AuditLogService();
        // One transaction: a database error part-way rolls the whole batch back instead of leaving it half done.
        // (A student who is merely refused by a rule is skipped and reported; that is not an error.)
        $wpdb->query( 'START TRANSACTION' );
        foreach ( $student_ids as $sid ) {
            $r = $by_student[ $sid ] ?? null;
            if ( ! $r ) {
                $known = (string) $wpdb->get_var( $wpdb->prepare( "SELECT CONCAT(first_name, ' ', last_name) FROM {$stu} WHERE id = %d AND school_id = %d", $sid, $school_id ) );
                $out['skipped'][] = [ 'student_id' => $sid, 'name' => $known !== '' ? $known : 'Unknown student', 'reason' => $known !== '' ? 'Not enrolled in the current session.' : 'Not a student of this school.' ];
                continue;
            }
            if ( $allowed_class_ids && ! in_array( (int) $r['class_id'], array_map( 'intval', $allowed_class_ids ), true ) ) {
                $out['skipped'][] = [ 'student_id' => $sid, 'name' => $r['name'], 'reason' => 'Not in a class you manage.' ];
                continue;
            }
            $n = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$scores} WHERE school_id = %d AND student_id = %d AND class_id = %d AND session_id = %d AND term_id = %d",
                $school_id, $sid, (int) $r['class_id'], $session_id, $term_id
            ) );
            $why = self::refusal(
                [ 'class_id' => (int) $r['class_id'], 'level_id' => (int) $r['level_id'] ],
                [ 'class_id' => $to_class_id, 'level_id' => (int) $target['level_id'], 'active' => $target['status'] === 'active' ],
                true, $n
            );
            if ( $why !== '' ) {
                $out['skipped'][] = [ 'student_id' => $sid, 'name' => $r['name'], 'reason' => $why ];
                continue;
            }
            $done = $wpdb->update( $enr, [ 'class_id' => $to_class_id ], [ 'id' => (int) $r['enrollment_id'], 'school_id' => $school_id, 'status' => 'active' ], [ '%d' ], [ '%d', '%d', '%s' ] );
            if ( $done === false ) {
                $wpdb->query( 'ROLLBACK' );

                return [ 'success' => false, 'error' => 'The move could not be saved, so nothing was changed.', 'moved' => 0, 'skipped' => [] ];
            }
            $out['moved']++;
            $audit->log_action( $school_id, $actor_id, 'student_arm_assigned', 'enrollment', (int) $r['enrollment_id'], [ 'class_id' => (int) $r['class_id'] ], [ 'class_id' => $to_class_id ] );
        }
        $wpdb->query( 'COMMIT' );
        $out['success'] = true;

        return $out;
    }
}
