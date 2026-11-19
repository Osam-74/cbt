<?php

namespace EduCBTPro\Services;

use EduCBTPro\Core\Schema;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Teaching duties when a school starts a new academic session.
 *
 * A duty ("Mrs Bello teaches Maths to JSS 1A") belongs to one session, so when the school moves to the next one every teacher's
 * duties would otherwise vanish from their screens. This lets the principal look at every duty from the old session in one table
 * and decide, row by row, which carry over.
 *
 * Nothing here ever deletes or edits a duty in the old session: it stays as the record of who taught what that year. Copying
 * is all-or-nothing, and running it twice never makes a duplicate.
 */
class DutyCarryOverService {

    public const TYPES = [ 'class_teacher', 'subject_teacher' ];

    /**
     * Every duty of the old session, with whether it can sensibly carry over and, if not, why.
     *
     * @return array<int,array<string,mixed>> id, staff_id, staff_name, assignment_type, class_id, class_name, subject_id, subject_name,
     *                                        carry (bool: suggested), reason (string: why not, or '')
     */
    public function preview( int $school_id, int $from_session_id, int $to_session_id ): array {
        global $wpdb;

        $a  = Schema::table( 'staff_assignments' );
        $st = Schema::table( 'staff' );
        $c  = Schema::table( 'classes' );
        $s  = Schema::table( 'subjects_v2' );
        $l  = Schema::table( 'class_levels' );

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT a.id, a.staff_id, a.assignment_type, a.class_id, a.subject_id,
                        TRIM(CONCAT(st.first_name, ' ', st.last_name)) AS staff_name, st.status AS staff_status,
                        COALESCE(NULLIF(c.display_name, ''), c.class_name) AS class_name, c.status AS class_status, l.level_order,
                        s.name AS subject_name, s.status AS subject_status
                 FROM {$a} a
                 LEFT JOIN {$st} st ON st.id = a.staff_id AND st.school_id = a.school_id
                 LEFT JOIN {$c} c ON c.id = a.class_id AND c.school_id = a.school_id
                 LEFT JOIN {$l} l ON l.id = c.level_id
                 LEFT JOIN {$s} s ON s.id = a.subject_id AND s.school_id = a.school_id
                 WHERE a.school_id = %d AND a.session_id = %d AND a.status = 'active'
                   AND a.assignment_type IN ('class_teacher','subject_teacher')
                 ORDER BY staff_name ASC, a.assignment_type ASC, s.name ASC, l.level_order ASC, class_name ASC",
                $school_id,
                $from_session_id
            ),
            ARRAY_A
        );

        // What the new session already has, so a duty set up by hand there is never doubled or overwritten.
        $existing = [];
        foreach ( (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT staff_id, assignment_type, class_id, subject_id FROM {$a} WHERE school_id = %d AND session_id = %d AND status = 'active'",
                $school_id,
                $to_session_id
            ),
            ARRAY_A
        ) as $e ) {
            $existing[ $this->key( (int) $e['staff_id'], (string) $e['assignment_type'], (int) $e['class_id'], (int) $e['subject_id'] ) ] = true;
        }

        $class_teacher_taken = [];
        foreach ( (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT class_id, staff_id FROM {$a} WHERE school_id = %d AND session_id = %d AND status = 'active' AND assignment_type = 'class_teacher'",
                $school_id,
                $to_session_id
            ),
            ARRAY_A
        ) as $e ) {
            $class_teacher_taken[ (int) $e['class_id'] ] = (int) $e['staff_id'];
        }

        $out = [];

        foreach ( $rows as $r ) {
            $reason = '';

            if ( $r['staff_name'] === null || $r['staff_name'] === '' ) {
                $reason = 'This staff member no longer exists.';
            } elseif ( (string) $r['staff_status'] !== 'active' ) {
                $reason = 'This staff member is no longer active.';
            } elseif ( $r['class_id'] !== null && ( $r['class_name'] === null || (string) $r['class_status'] !== 'active' ) ) {
                $reason = 'This class no longer exists.';
            } elseif ( $r['assignment_type'] === 'subject_teacher' && ( $r['subject_name'] === null || (string) $r['subject_status'] !== 'active' ) ) {
                $reason = 'This subject is no longer offered.';
            } elseif ( isset( $existing[ $this->key( (int) $r['staff_id'], (string) $r['assignment_type'], (int) $r['class_id'], (int) $r['subject_id'] ) ] ) ) {
                $reason = 'Already set up in the new session.';
            } elseif ( $r['assignment_type'] === 'class_teacher' && isset( $class_teacher_taken[ (int) $r['class_id'] ] ) && $class_teacher_taken[ (int) $r['class_id'] ] !== (int) $r['staff_id'] ) {
                $reason = 'This class already has a different class teacher in the new session.';
            }

            $r['staff_name']   = (string) ( $r['staff_name'] ?: 'Unknown staff member' );
            $r['class_name']   = (string) ( $r['class_name'] ?? '' );
            $r['subject_name'] = (string) ( $r['subject_name'] ?? '' );
            $r['reason']       = $reason;
            $r['carry']        = $reason === '';
            $out[]             = $r;
        }

        return $out;
    }

    /**
     * Copy the chosen duties from the old session into the new one. All or nothing.
     *
     * Only duties that are still active in the old session, and that pass the same checks as the preview, are copied, whatever ids the
     * caller sends: a tampered form cannot copy another school's duty, an ended duty, or a second class teacher for one class.
     *
     * @param array<int,int> $duty_ids Ids from the preview. Empty copies none (a clean start).
     * @return array{copied:int,skipped:array<int,string>,failed:bool}
     */
    public function carry_over( int $school_id, int $from_session_id, int $to_session_id, array $duty_ids ): array {
        global $wpdb;

        $result = [ 'copied' => 0, 'skipped' => [], 'failed' => false ];
        $wanted = array_flip( array_filter( array_map( 'absint', $duty_ids ) ) );

        if ( $wanted === [] || $from_session_id === $to_session_id ) {
            return $result;
        }

        $a = Schema::table( 'staff_assignments' );

        $wpdb->query( 'START TRANSACTION' );

        try {
            foreach ( $this->preview( $school_id, $from_session_id, $to_session_id ) as $r ) {
                if ( ! isset( $wanted[ (int) $r['id'] ] ) ) {
                    continue;
                }

                $label = $r['staff_name'] . ': ' . ( $r['assignment_type'] === 'class_teacher' ? 'class teacher of ' . $r['class_name'] : $r['subject_name'] . ' in ' . $r['class_name'] );

                if ( ! $r['carry'] ) {
                    $result['skipped'][] = $label . ' (' . $r['reason'] . ')';
                    continue;
                }

                $ok = $wpdb->query(
                    $wpdb->prepare(
                        "INSERT INTO {$a} (school_id, staff_id, assignment_type, class_id, subject_id, department_id, session_id, status)
                         SELECT school_id, staff_id, assignment_type, class_id, subject_id, department_id, %d, 'active'
                         FROM {$a} WHERE id = %d AND school_id = %d AND session_id = %d AND status = 'active'
                         ON DUPLICATE KEY UPDATE status = 'active'",
                        $to_session_id,
                        (int) $r['id'],
                        $school_id,
                        $from_session_id
                    )
                );

                if ( $ok === false ) {
                    throw new \RuntimeException( 'A duty could not be copied: ' . $wpdb->last_error );
                }

                ++$result['copied'];
            }

            $wpdb->query( 'COMMIT' );
        } catch ( \Throwable $e ) {
            $wpdb->query( 'ROLLBACK' );

            return [ 'copied' => 0, 'skipped' => [ 'Nothing was copied, and nothing was changed: ' . $e->getMessage() ], 'failed' => true ];
        }

        return $result;
    }


    /**
     * When the current session has no teaching duties at all but an earlier one does, the school has probably moved on without carrying
     * them over (a session started some other way, or before this review existed). Returns that earlier session so the Staff page can
     * offer the same review, or null when there is nothing to point out.
     *
     * Only a real, earlier session with live duties counts; a brand new school, or a session that simply has its own duties, gets nothing.
     *
     * @return array{id:int,title:string,duties:int}|null
     */
    public function pending_review( int $school_id, int $current_session_id ): ?array {
        global $wpdb;

        $a = Schema::table( 'staff_assignments' );
        $t = Schema::table( 'academic_sessions' );

        $has_own = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$a} WHERE school_id = %d AND session_id = %d AND status = 'active' AND assignment_type IN ('class_teacher','subject_teacher')",
                $school_id,
                $current_session_id
            )
        );

        if ( $has_own > 0 ) {
            return null;
        }

        // The most recent earlier session that still has live duties, by the order sessions were created.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT s.id, s.title, COUNT(*) AS duties
                 FROM {$a} a INNER JOIN {$t} s ON s.id = a.session_id AND s.school_id = a.school_id
                 WHERE a.school_id = %d AND a.session_id < %d AND a.status = 'active' AND a.assignment_type IN ('class_teacher','subject_teacher')
                 GROUP BY s.id, s.title ORDER BY s.id DESC LIMIT 1",
                $school_id,
                $current_session_id
            ),
            ARRAY_A
        );

        return $row ? [ 'id' => (int) $row['id'], 'title' => (string) $row['title'], 'duties' => (int) $row['duties'] ] : null;
    }

    private function key( int $staff_id, string $type, int $class_id, int $subject_id ): string {
        return "{$staff_id}|{$type}|{$class_id}|{$subject_id}";
    }
}
