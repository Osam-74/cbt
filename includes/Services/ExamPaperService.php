<?php

namespace EduCBTPro\Services;

use EduCBTPro\Core\EventDispatcher;
use EduCBTPro\Core\Schema;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * PHASE 5 — exam series and papers.
 *
 * You said `exams` and `exam_timetables` were confusing, and they were: two tables
 * both carrying `duration_minutes` with nothing defining which won, one holding a
 * title and the other holding the class and subject that give the title meaning.
 *
 * The real-world objects are:
 *
 *   SERIES  "First Term Examination 2025/2026" — the sitting
 *   PAPER   one subject, for one class, at one datetime, for one duration
 *
 * A timetable is not an entity. It is a query over papers grouped by date, which is
 * why TimetableService reads rather than stores. Duration lives on the paper, where
 * you said it should be, and is stored in SECONDS because ExamClock computes in
 * seconds and a minutes/seconds conversion at the boundary is exactly the sort of
 * thing that silently loses thirty seconds off a paper.
 */
class ExamPaperService {

    public const TYPE_TERMINAL = 'terminal';
    public const TYPE_MOCK     = 'mock';
    public const TYPE_PRACTICE = 'practice';

    // ---------------------------------------------------------------
    // Series
    // ---------------------------------------------------------------

    /**
     * @return array{success:bool,series_id?:int,error?:string}
     */
    public function create_series( int $school_id, array $data ): array {
        global $wpdb;

        $title = trim( (string) ( $data['title'] ?? '' ) );

        if ( $title === '' ) {
            return [ 'success' => false, 'error' => 'title_required' ];
        }

        $session_id = absint( $data['session_id'] ?? 0 );

        if ( $session_id <= 0 ) {
            $current    = ( new AcademicYearService() )->current_session( $school_id );
            $session_id = absint( $current['id'] ?? 0 );
        }

        if ( $session_id <= 0 ) {
            return [ 'success' => false, 'error' => 'no_current_session' ];
        }

        $type = (string) ( $data['series_type'] ?? self::TYPE_TERMINAL );

        if ( ! in_array( $type, [ self::TYPE_TERMINAL, self::TYPE_MOCK, self::TYPE_PRACTICE ], true ) ) {
            return [ 'success' => false, 'error' => 'invalid_series_type' ];
        }

        // 'cbt' or 'written' forces that delivery mode on every subject in this
        // examination; 'mixed' (the default) leaves each subject-teacher's own
        // choice as-is, except a 'written' choice under 'mixed' still goes to the
        // exam office for approval. See QuestionSetService::governing_assessment_mode().
        $assessment_mode = (string) ( $data['assessment_mode'] ?? 'mixed' );
        if ( ! in_array( $assessment_mode, [ 'cbt', 'written', 'mixed' ], true ) ) {
            $assessment_mode = 'mixed';
        }

        $wpdb->insert(
            Schema::table( 'exam_series' ),
            [
                'school_id'       => $school_id,
                'session_id'      => $session_id,
                'term_id'         => absint( $data['term_id'] ?? 0 ) ?: null,
                'title'           => sanitize_text_field( $title ),
                'series_type'     => $type,
                'starts_on'       => sanitize_text_field( (string) ( $data['starts_on'] ?? '' ) ) ?: null,
                'ends_on'         => sanitize_text_field( (string) ( $data['ends_on'] ?? '' ) ) ?: null,
                'status'          => 'draft',
                'created_by'      => get_current_user_id(),
                'assessment_mode' => $assessment_mode,
            ],
            [ '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' ]
        );

        return [ 'success' => true, 'series_id' => absint( $wpdb->insert_id ) ];
    }

    // ---------------------------------------------------------------
    // Papers
    // ---------------------------------------------------------------

    /**
     * @return array{success:bool,paper_id?:int,access_code?:string,warnings?:array,errors?:array}
     */
    public function create_paper( int $school_id, array $data ): array {
        global $wpdb;

        $errors   = [];
        $warnings = [];

        // A WAEC practice paper is always a practice paper: students sit it in the window the office opens, it needs
        // no access code, and it stays out of official results and the exam timetable.
        $waec_paper  = ! empty( $data['waec_mode'] );
        $is_practice = $waec_paper || ! empty( $data['is_practice'] );
        $series_id  = absint( $data['series_id'] ?? 0 );
        $subject_id = absint( $data['subject_id'] ?? 0 );
        $class_id   = absint( $data['class_id'] ?? 0 );
        $scheduled  = trim( (string) ( $data['scheduled_at'] ?? '' ) );

        // A practice/CA test is a standalone class test — it does not belong to an
        // examination series and does not need one.  Requiring series_id here was
        // the reason a teacher clicking "Create and compose" got back
        // "Choose an examination" with no examination selector on the form.
        if ( ! $is_practice && $series_id <= 0 ) {
            $errors[] = 'series_required';
        }

        if ( $subject_id <= 0 ) {
            $errors[] = 'subject_required';
        }

        if ( $class_id <= 0 ) {
            $errors[] = 'class_required';
        }

        $duration = $this->resolve_duration( $data );

        if ( $duration <= 0 ) {
            $errors[] = 'duration_required';
        } elseif ( $duration < 300 ) {
            $errors[] = 'duration_too_short';
        } elseif ( $duration > 5 * HOUR_IN_SECONDS ) {
            $errors[] = 'duration_too_long';
        }

        if ( $scheduled === '' || ! strtotime( $scheduled ) ) {
            $errors[] = 'invalid_schedule';
        }

        $question_count = absint( $data['question_count'] ?? 0 );

        if ( $question_count <= 0 ) {
            $errors[] = 'question_count_required';
        }

        if ( ! empty( $errors ) ) {
            return [ 'success' => false, 'errors' => $errors ];
        }

        // Scheduling a 60-question paper against a bank of 40 is a failure the exam
        // officer must see now, not when the first student opens it.
        //
        // Counted over the APPROVED pool, which is the pool compose() actually draws
        // from. Counting every active question let a paper be created that could
        // never be filled: composition came up short, the paper stayed unpublished,
        // and its access code never appeared anywhere.
        $delivery_mode = in_array( (string) ( $data['delivery_mode'] ?? 'cbt' ), [ 'cbt', 'written' ], true )
            ? (string) $data['delivery_mode']
            : 'cbt';

        // Written papers don't draw from the question bank — the questions are on
        // the printed paper. Skip the availability check entirely.
        if ( $delivery_mode !== 'written' ) {
            $available = ( new QuestionApprovalService() )->approved_count( $school_id, $subject_id, $waec_paper );

            if ( $available < $question_count ) {
                return [
                    'success' => false,
                    'errors'  => [ 'insufficient_questions:' . $available . '/' . $question_count ],
                ];
            }
        }

        // A clash is only a clash for the SAME class. SS3 and JSS2 sitting at the
        // same time is normal — different candidates, different halls — so cross-class
        // concurrency is deliberately permitted.
        // A WAEC practice sitting is not an official sitting: it has no invigilator and no place on the exam
        // timetable, so it neither blocks nor is blocked by the class's examinations.
        $clash = $waec_paper ? null : $this->find_clash( $school_id, $class_id, $scheduled, $duration );

        if ( $clash !== null ) {
            return [
                'success' => false,
                'errors'  => [ 'clashes_with_paper:' . $clash['id'] ],
            ];
        }

        // A second paper for the SAME subject and class on the SAME day is
        // almost always an accidental duplicate — e.g. someone re-submitting a
        // "create paper" form, or picking a class incorrectly. This does not
        // rely on scheduled_at overlap (find_clash above), because two papers
        // for the same subject/class an hour apart on the same day would not
        // "clash" on time but would still both show up on every student's
        // dashboard as two separate exams for the one subject. That produced
        // exactly this bug: a student saw "Basic Science" twice with "0 of 2"
        // completed, because a duplicate paper existed with a slightly
        // different time.
        global $wpdb;
        $day_start = substr( get_gmt_from_date( $scheduled ), 0, 10 ) . ' 00:00:00';
        $day_end   = substr( get_gmt_from_date( $scheduled ), 0, 10 ) . ' 23:59:59';

        $duplicate_same_day = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id FROM " . Schema::table( 'exam_papers' ) . "
                 WHERE school_id = %d AND subject_id = %d AND class_id = %d
                   AND status <> 'cancelled' AND is_practice = %d
                   AND scheduled_at BETWEEN %s AND %s
                 LIMIT 1",
                $school_id, $subject_id, $class_id, $is_practice ? 1 : 0, $day_start, $day_end
            ),
            ARRAY_A
        );

        if ( $duplicate_same_day && empty( $data['confirm_duplicate'] ) ) {
            return [
                'success' => false,
                'errors'  => [ 'duplicate_paper_same_day:' . $duplicate_same_day['id'] ],
            ];
        }

        // Venue is NOT a scheduling constraint. This is computer-based testing: a
        // "hall" is a label for the register, not a room two classes must queue for.
        // What can genuinely run out is TERMINALS, so the check is on concurrent
        // seats and only fires when a school has told us how many it has.
        $seat_warning = $this->check_seat_capacity( $school_id, $scheduled, $duration, $class_id );

        if ( $seat_warning !== null ) {
            $warnings[] = $seat_warning;
        }

        // Written papers have no access code — students sit in a hall with printed
        // papers, not at computers entering a code.
        $access_code  = ( $is_practice || $delivery_mode === 'written' ) ? '' : $this->generate_access_code();

        $wpdb->insert(
            Schema::table( 'exam_papers' ),
            [
                'school_id'            => $school_id,
                'series_id'            => $series_id,
                'subject_id'           => $subject_id,
                'class_id'             => $class_id,
                'level_id'             => absint( $data['level_id'] ?? 0 ) ?: null,
                'department_id'        => absint( $data['department_id'] ?? 0 ) ?: null,
                'scheduled_at'         => get_gmt_from_date( $scheduled ),
                'closes_at'            => ! empty( $data['closes_at'] ) ? get_gmt_from_date( (string) $data['closes_at'] ) : null,
                'duration_seconds'     => $duration,
                'question_count'       => $question_count,
                'total_marks'          => (float) ( $data['total_marks'] ?? $question_count ),
                'shuffle_questions'    => isset( $data['shuffle_questions'] ) ? absint( $data['shuffle_questions'] ) : 1,
                'shuffle_options'      => isset( $data['shuffle_options'] ) ? absint( $data['shuffle_options'] ) : 1,
                'access_code'          => $access_code,
                'requires_access_code' => ( $is_practice || $delivery_mode === 'written' ) ? 0 : 1,
                'allow_review'         => ! empty( $data['allow_review'] ) ? 1 : 0,
                'venue'                => sanitize_text_field( (string) ( $data['venue'] ?? '' ) ),
                'is_practice'          => $is_practice ? 1 : 0,
                'waec_mode'            => $waec_paper ? 1 : 0,
                'delivery_mode'        => $delivery_mode,
                'status'               => 'draft',
                'created_by_staff'     => absint( $data['created_by_staff'] ?? 0 ) ?: null,
            ],
            [ '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%f', '%d', '%d', '%s', '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%d' ]
        );

        $paper_id = absint( $wpdb->insert_id );

        if ( $paper_id <= 0 ) {
            return [ 'success' => false, 'errors' => [ 'insert_failed' ] ];
        }

        // Invigilator assignment is automatic for exam papers, and overridable after.
        // A practice/CA test has no invigilator — students take it in their own time.
        if ( ! $is_practice ) {
            $assignment = ( new StaffService() )->auto_assign_invigilator( $school_id, $paper_id );

            if ( empty( $assignment['success'] ) ) {
                $warnings[] = 'no_invigilator_assigned:' . ( $assignment['error'] ?? 'unknown' );
            }
        }

        EventDispatcher::action( 'educbt_paper_created', [
            'school_id' => $school_id,
            'paper_id'  => $paper_id,
            'series_id' => $series_id,
        ] );

        return [
            'success'     => true,
            'paper_id'    => $paper_id,
            'access_code' => $access_code,
            'warnings'    => $warnings,
        ];
    }

    /**
     * Accept minutes from a form but store seconds, so the conversion happens once
     * at the boundary rather than being rediscovered at every read.
     */
    private function resolve_duration( array $data ): int {
        if ( isset( $data['duration_seconds'] ) && absint( $data['duration_seconds'] ) > 0 ) {
            return absint( $data['duration_seconds'] );
        }

        return absint( $data['duration_minutes'] ?? 0 ) * 60;
    }

    /**
     * A class cannot sit two papers at once. Overlap is checked as a real interval
     * comparison, not by matching start times — a 09:00 two-hour paper genuinely
     * clashes with a 10:00 one-hour paper, and a start-time check would miss it.
     *
     * @return array<string,mixed>|null
     */
    public function find_clash( int $school_id, int $class_id, string $scheduled_at, int $duration_seconds, int $ignore_paper_id = 0, bool $is_gmt = false ): ?array {
        global $wpdb;

        // Papers are stored in GMT. A caller holding a LOCAL time (the create form) leaves $is_gmt false and it is converted; a caller that
        // already holds a GMT time (retake, schedule save) passes true. Converting a GMT value as if it were local moves the window by the
        // site's UTC offset, so a clash exactly one paper-length away could be missed.
        $start = $is_gmt ? $scheduled_at : get_gmt_from_date( $scheduled_at );
        $table = Schema::table( 'exam_papers' );

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, subject_id, scheduled_at, duration_seconds FROM {$table}
                 WHERE school_id = %d AND class_id = %d AND id <> %d
                   AND status <> 'cancelled' AND waec_mode = 0
                   AND scheduled_at < DATE_ADD(%s, INTERVAL %d SECOND)
                   AND DATE_ADD(scheduled_at, INTERVAL duration_seconds SECOND) > %s
                 LIMIT 1",
                $school_id,
                $class_id,
                $ignore_paper_id,
                $start,
                $duration_seconds,
                $start
            ),
            ARRAY_A
        );

        return $row ?: null;
    }

    /**
     * The only physical limit that matters in CBT: how many students can be sitting
     * simultaneously. A school with one lab of 40 machines cannot run two classes of
     * 35 at once, however many halls it has.
     *
     * Returns null unless the school has recorded a terminal count, because guessing
     * a capacity is worse than not checking one. Advisory in all cases — plenty of
     * schools run BYOD, where the limit is bandwidth rather than seats.
     */
    public function check_seat_capacity( int $school_id, string $scheduled_at, int $duration_seconds, int $class_id ): ?string {
        $capacity = absint( get_option( 'educbt_concurrent_seats_' . $school_id, 0 ) );

        if ( $capacity <= 0 ) {
            return null;
        }

        global $wpdb;

        $start       = get_gmt_from_date( $scheduled_at );
        $papers      = Schema::table( 'exam_papers' );
        $enrollments = Schema::table( 'enrollments' );

        $concurrent = absint(
            $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$enrollments} e
                     INNER JOIN {$papers} p ON p.class_id = e.class_id
                     WHERE p.school_id = %d AND p.status <> 'cancelled'
                       AND e.status = 'active'
                       AND p.scheduled_at < DATE_ADD(%s, INTERVAL %d SECOND)
                       AND DATE_ADD(p.scheduled_at, INTERVAL p.duration_seconds SECOND) > %s",
                    $school_id,
                    $start,
                    $duration_seconds,
                    $start
                )
            )
        );

        $incoming = absint(
            $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$enrollments} WHERE class_id = %d AND status = 'active'",
                    $class_id
                )
            )
        );

        $total = $concurrent + $incoming;

        return $total > $capacity ? 'exceeds_concurrent_seats:' . $total . '/' . $capacity : null;
    }

    /**
     * Why a paper cannot be retaken by the whole class, or '' when it can.
     *
     * Only an official exam that has been sat can be retaken, and only once at a time: a paper that has already been replaced
     * by a retake is finished with. A practice test, a paper still in draft, and a paper not yet live have nothing to retake.
     */
    public function retake_refusal( array $paper ): string {
        if ( ! $paper ) {
            return 'paper_not_found';
        }

        if ( ! empty( $paper['is_practice'] ) ) {
            return 'practice_papers_use_the_student_reset';
        }

        if ( absint( $paper['retaken_by_paper_id'] ?? 0 ) > 0 ) {
            return 'already_retaken';
        }

        if ( ! in_array( (string) ( $paper['status'] ?? '' ), [ 'closed', 'completed' ], true ) ) {
            return 'not_yet_sat';
        }

        return '';
    }

    /**
     * The whole class retakes a paper: make a NEW paper from the old one, wait for management to publish it, keep everything.
     *
     * Nothing is deleted. The first sitting, every student's answers and every mark stay on the old paper exactly as they are,
     * because the one-attempt-per-student-per-paper rule is what stops a second sitting on the same paper and deleting that
     * attempt would destroy the first result. The retake is a separate paper:
     *   - the same questions (the paper's question rows are copied, not re-drawn, so the retake is the same exam);
     *   - the same subject, class, level, department, series, duration, theory settings and venue, copied from the old row;
     *   - a new date and time, a new access code, status 'scheduled' (waiting to be published, not live);
     *   - the old paper is marked as replaced, so the live session lists and "the paper for this subject" stop showing it.
     * When a student sits the retake, the exam mark on their report is rewritten by the same path every graded paper uses,
     * which is keyed by student, subject, term and component, so the report simply carries the latest sitting.
     * All or nothing: if any step fails the new paper and what was copied for it are removed and the old paper is untouched.
     *
     * @return array{success:bool,paper_id?:int,error?:string,copied?:int}
     */
    public function retake_paper( int $school_id, int $paper_id, string $scheduled_at_gmt, int $duration_seconds = 0, string $closes_at_gmt = '', int $actor_staff_id = 0 ): array {
        global $wpdb;

        $papers = Schema::table( 'exam_papers' );
        $pq     = Schema::table( 'paper_questions' );
        $inv    = Schema::table( 'paper_invigilators' );

        $old = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$papers} WHERE id = %d AND school_id = %d", $paper_id, $school_id ), ARRAY_A );

        $why = $this->retake_refusal( is_array( $old ) ? $old : [] );
        if ( $why !== '' ) {
            return [ 'success' => false, 'error' => $why ];
        }

        $start = strtotime( $scheduled_at_gmt . ' UTC' );
        if ( ! $start || $start <= 0 ) {
            return [ 'success' => false, 'error' => 'invalid_date' ];
        }

        $duration = $duration_seconds > 0 ? $duration_seconds : absint( $old['duration_seconds'] );
        if ( $duration <= 0 ) {
            return [ 'success' => false, 'error' => 'no_duration' ];
        }

        $clash = $this->find_clash( $school_id, absint( $old['class_id'] ?? 0 ), $scheduled_at_gmt, $duration, $paper_id, true );
        if ( $clash ) {
            return [ 'success' => false, 'error' => 'clash', 'clash' => $clash ];
        }

        $code = ( (string) ( $old['delivery_mode'] ?? 'cbt' ) === 'written' || empty( $old['requires_access_code'] ) ) ? '' : $this->generate_access_code();

        // One row copied from the old one, so a column added to papers later is carried over without anyone remembering to.
        $columns = array_values( array_diff(
            array_map( static fn( $c ) => (string) $c, (array) $wpdb->get_col( "SHOW COLUMNS FROM {$papers}" ) ),
            [ 'id', 'scheduled_at', 'closes_at', 'duration_seconds', 'access_code', 'status', 'retake_of_paper_id', 'retaken_by_paper_id', 'legacy_exam_id', 'created_at', 'updated_at' ]
        ) );
        $list = '`' . implode( '`,`', $columns ) . '`';

        $wpdb->query( 'START TRANSACTION' );

        $closes_sql = $closes_at_gmt !== '' ? $wpdb->prepare( '%s', $closes_at_gmt ) : 'NULL';

        $ok = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$papers} ({$list}, scheduled_at, closes_at, duration_seconds, access_code, status, retake_of_paper_id, retaken_by_paper_id, created_at, updated_at)
             SELECT {$list}, %s, {$closes_sql}, %d, %s, 'scheduled', id, 0, %s, %s FROM {$papers} WHERE id = %d AND school_id = %d",
            $scheduled_at_gmt,
            $duration,
            $code,
            current_time( 'mysql', true ),
            current_time( 'mysql', true ),
            $paper_id,
            $school_id
        ) );

        $new_id = absint( $wpdb->insert_id );

        $undo = function () use ( $wpdb, $papers, $pq, $inv, &$new_id, $paper_id, $school_id ): void {
            $wpdb->query( 'ROLLBACK' );

            // A table that cannot roll back (not InnoDB) keeps what was written, so remove it by hand. Only rows that belong
            // to the NEW paper are touched, and the old paper's own marker is put back if it was set.
            if ( $new_id > 0 ) {
                $wpdb->delete( $inv, [ 'paper_id' => $new_id, 'school_id' => $school_id ], [ '%d', '%d' ] );
                $wpdb->delete( $pq, [ 'paper_id' => $new_id, 'school_id' => $school_id ], [ '%d', '%d' ] );
                $wpdb->delete( $papers, [ 'id' => $new_id, 'school_id' => $school_id ], [ '%d', '%d' ] );
                $wpdb->update( $papers, [ 'retaken_by_paper_id' => 0 ], [ 'id' => $paper_id, 'school_id' => $school_id, 'retaken_by_paper_id' => $new_id ], [ '%d' ], [ '%d', '%d', '%d' ] );
            }
        };

        if ( $ok === false || $new_id <= 0 ) {
            $undo();
            return [ 'success' => false, 'error' => 'could_not_create_retake' ];
        }

        $copied = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$pq} (school_id, paper_id, question_id, sort_order, marks)
             SELECT school_id, %d, question_id, sort_order, marks FROM {$pq} WHERE paper_id = %d AND school_id = %d",
            $new_id,
            $paper_id,
            $school_id
        ) );

        $had = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$pq} WHERE paper_id = %d AND school_id = %d", $paper_id, $school_id ) );

        // A CBT paper with no questions copied is not a retake of anything. A written paper has none to copy.
        if ( $copied === false || ( (int) $copied !== $had ) ) {
            $undo();
            return [ 'success' => false, 'error' => 'could_not_copy_questions' ];
        }

        // The same invigilator carries over; management can change it, and publishing still insists on one.
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$inv} (school_id, paper_id, staff_id, assigned_mode, created_at)
             SELECT school_id, %d, staff_id, assigned_mode, %s FROM {$inv} WHERE paper_id = %d AND school_id = %d",
            $new_id,
            current_time( 'mysql', true ),
            $paper_id,
            $school_id
        ) );

        // Only now is the old paper marked as replaced: nothing about it is read or removed, one marker is set.
        $marked = $wpdb->update( $papers, [ 'retaken_by_paper_id' => $new_id ], [ 'id' => $paper_id, 'school_id' => $school_id ], [ '%d' ], [ '%d', '%d' ] );

        if ( $marked === false ) {
            $undo();
            return [ 'success' => false, 'error' => 'could_not_mark_replaced' ];
        }

        $wpdb->query( 'COMMIT' );

        EventDispatcher::action( 'educbt_paper_retake_created', [
            'school_id'    => $school_id,
            'old_paper_id' => $paper_id,
            'paper_id'     => $new_id,
            'staff_id'     => $actor_staff_id,
        ] );

        return [ 'success' => true, 'paper_id' => $new_id, 'copied' => $had ];
    }

    /**
     * Six characters, no vowels and no visually ambiguous glyphs, because an
     * invigilator reads this aloud to a hall and a student types it under pressure.
     * Excluding vowels also avoids accidentally generating a real word.
     */
    public function generate_access_code(): string {
        $alphabet = 'BCDFGHJKMNPQRSTVWXYZ23456789';
        $code     = '';

        for ( $i = 0; $i < 6; $i++ ) {
            $code .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
        }

        return $code;
    }

    /**
     * The SQL condition that keeps a paper's pool to its own class level.
     *
     * A paper's level is its class's level (the paper row's own level_id is often empty, class_id never is). A question
     * belongs to a level through its question set, which is per level. An older question that sits in no set carries only
     * the level's name typed on it ("SS3", "SS 3", "ss3"), so it is matched on the name with spaces and case ignored.
     * Anything whose level cannot be told is left OUT of every paper: guessing a class is how SS1 questions reach SS3.
     *
     * If the paper's level cannot be found at all the condition matches nothing, so an unplaceable paper fails to compose
     * ("not enough questions") instead of quietly drawing from every level.
     */
    private function level_filter( int $school_id, int $class_id, int $paper_level_id, string $sets_table ): string {
        global $wpdb;

        $level_id = $paper_level_id;

        if ( $class_id > 0 ) {
            $from_class = absint( $wpdb->get_var( $wpdb->prepare(
                'SELECT level_id FROM ' . Schema::table( 'classes' ) . ' WHERE id = %d AND school_id = %d',
                $class_id,
                $school_id
            ) ) );
            // The class is the authority: a paper row can carry a stale level_id, a class cannot.
            if ( $from_class > 0 ) {
                $level_id = $from_class;
            }
        }

        if ( $level_id <= 0 ) {
            return ' AND 1 = 0';
        }

        $level_name = (string) $wpdb->get_var( $wpdb->prepare(
            'SELECT name FROM ' . Schema::table( 'class_levels' ) . ' WHERE id = %d AND school_id = %d',
            $level_id,
            $school_id
        ) );
        $compact = strtoupper( preg_replace( '/\s+/', '', $level_name ) ?? '' );

        $by_set = 'q.question_set_id IN (SELECT id FROM ' . $sets_table . ' WHERE school_id = ' . (int) $school_id . ' AND level_id = ' . (int) $level_id . ')';

        // No set: only the typed level name can place it, and only if it names this level exactly.
        $by_name = $compact === ''
            ? '1 = 0'
            : '((q.question_set_id IS NULL OR q.question_set_id = 0) AND UPPER(REPLACE(REPLACE(q.class, " ", ""), CHAR(9), "")) = ' . "'" . esc_sql( $compact ) . "')";

        return ' AND (' . $by_set . ' OR ' . $by_name . ')';
    }

    /**
     * Compose a paper by selecting questions from the bank.
     *
     * Selection is stratified by difficulty where possible, so a paper is not
     * accidentally all-easy or all-hard — a genuine risk with random selection over
     * a bank that is unevenly weighted.
     *
     * @return array{success:bool,selected?:int,error?:string}
     */
    public function compose( int $school_id, int $paper_id, array $options = [] ): array {
        global $wpdb;

        $papers = Schema::table( 'exam_papers' );

        $paper = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$papers} WHERE id = %d AND school_id = %d", $paper_id, $school_id ),
            ARRAY_A
        );

        if ( ! $paper ) {
            return [ 'success' => false, 'error' => 'paper_not_found' ];
        }

        if ( in_array( (string) $paper['status'], [ 'active', 'completed' ], true ) ) {
            return [ 'success' => false, 'error' => 'paper_already_started' ];
        }

        // Written papers have no questions to draw — they are printed on paper.
        // Mark as composed with zero bank questions and move on.
        if ( (string) ( $paper['delivery_mode'] ?? 'cbt' ) === 'written' ) {
            $wpdb->update(
                Schema::table( 'exam_papers' ),
                [ 'status' => 'published' ],
                [ 'id' => $paper_id, 'school_id' => $school_id ],
                [ '%s' ],
                [ '%d', '%d' ]
            );
            return [ 'success' => true, 'paper_id' => $paper_id, 'composed' => 0 ];
        }

        $subject_id = absint( $paper['subject_id'] );

        $questions = $wpdb->prefix . 'educbt_questions';
        $opts      = Schema::table( 'question_options' );

        // Which bank this paper draws from. A WAEC practice paper uses only WAEC question sets; every other paper
        // uses only the school's own sets (and questions that belong to no set, as older rows do), so WAEC practice
        // questions can never turn up in a normal examination.
        $sets_table  = Schema::table( 'question_sets' );
        $waec_paper  = ! empty( $paper['waec_mode'] );
        $bank_filter = $waec_paper
            ? " AND q.question_set_id IN (SELECT id FROM {$sets_table} WHERE school_id = " . (int) $school_id . ' AND waec_mode = 1)'
            : " AND (q.question_set_id IS NULL OR q.question_set_id = 0 OR q.question_set_id NOT IN (SELECT id FROM {$sets_table} WHERE school_id = " . (int) $school_id . ' AND waec_mode = 1))';

        // A paper is built only from questions written for ITS OWN class level. The bank is per subject, and a school
        // teaches one subject at several levels, so without this a Mathematics paper for SS3 drew from the whole
        // Mathematics bank and SS1 and SS2 questions reached SS3 students. A WAEC practice paper is not tied to one
        // class level and keeps its own rule above.
        if ( ! $waec_paper ) {
            $bank_filter .= $this->level_filter( $school_id, absint( $paper['class_id'] ?? 0 ), absint( $paper['level_id'] ?? 0 ), $sets_table );
        }

        // ── Theory questions ──────────────────────────────────────
        // A subject's paper is objective AND theory together. Theory
        // questions have no options — they are theory answers marked
        // by the teacher after the exam. Fetch them first so we can
        // subtract their count from the paper's total to get the
        // number of objective questions needed.
        // Only parent-level theory questions (parent_id IS NULL or 0) are
        // attached to the paper. Their sub-questions (1A, 1B, 1C…) are
        // fetched at delivery time so they display grouped on one screen.
        $theory_eligible = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT q.id, q.marks, q.is_compulsory
                 FROM {$questions} q
                 WHERE q.school_id = %d AND q.subject_id = %d
                   AND q.status = 'active' AND q.approval_status = 'approved'
                   AND q.question_type = 'theory'
                   AND (q.parent_id IS NULL OR q.parent_id = 0)" . $bank_filter,
                $school_id,
                $subject_id
            ),
            ARRAY_A
        );

        $theory_count = count( $theory_eligible );

        // The paper's question_count is the PER-STUDENT count — how many
        // questions each student sees. The POOL is every approved question.
        // ALL approved objective questions go into the pool; each student
        // gets a random subset of (question_count - theory_count) at exam
        // time, selected in build_question_order(). This means a bank of
        // 40 objective questions can serve a paper that shows each student
        // only 20 — every student sees a different random draw.
        // Use objective_per_student from the paper record (set during timetable
        // building) when available. Fall back to question_count minus theory_count
        // for legacy papers that don't have the column yet.
        $objective_per_student_stored = absint( $paper['objective_per_student'] ?? 0 );
        if ( $objective_per_student_stored > 0 ) {
            $per_student_objective = $objective_per_student_stored;
        } else {
            $per_student_objective = absint( $paper['question_count'] ) - $theory_count;
        }
        if ( $per_student_objective < 0 ) {
            $per_student_objective = 0;
        }

        // Only questions with exactly one identifiable correct answer are eligible.
        // A question that would mark everyone wrong must never reach a paper.
        $eligible = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT q.id, q.difficulty, q.marks, q.passage_id
                 FROM {$questions} q
                 INNER JOIN (
                     SELECT question_id, COUNT(*) AS total, SUM(is_correct) AS correct
                     FROM {$opts} GROUP BY question_id
                 ) o ON o.question_id = q.id
                 WHERE q.school_id = %d AND q.subject_id = %d AND q.status = 'active' AND q.approval_status = 'approved'
                   AND o.total >= 2 AND o.correct >= 1" . $bank_filter,
                $school_id,
                $subject_id
            ),
            ARRAY_A
        );

        // The pool must have at least as many objective questions as each
        // student will see. If the bank is thinner than the per-student
        // count, the paper cannot be built.
        if ( count( $eligible ) < $per_student_objective ) {
            return [
                'success' => false,
                'error'   => 'insufficient_usable_questions:' . count( $eligible ) . '/' . $per_student_objective,
            ];
        }

        // Insert ALL approved objective questions into the pool — not a
        // subset. The per-student selection happens at delivery time.
        $pool_objective = $eligible;

        $pq_table = Schema::table( 'paper_questions' );

        // Use a raw DELETE so the rows are definitely gone before we INSERT.
        // $wpdb->delete() can return false on certain edge cases; a direct
        // query with the school_id scope is more reliable.
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$pq_table} WHERE paper_id = %d AND school_id = %d",
                $paper_id,
                $school_id
            )
        );

        $order = 0;
        $marks = 0.0;
        $pool_count = 0;

        foreach ( $pool_objective as $question ) {
            // INSERT IGNORE as a safety net: if a stale row somehow survived
            // the DELETE (e.g., a concurrent recompose), skip it rather than
            // aborting the whole composition.
            $wpdb->query(
                $wpdb->prepare(
                    "INSERT IGNORE INTO {$pq_table}
                        (school_id, paper_id, question_id, sort_order, marks)
                     VALUES (%d, %d, %d, %d, %f)",
                    $school_id,
                    $paper_id,
                    absint( $question['id'] ),
                    $order++,
                    (float) ( $question['marks'] ?? 1 )
                )
            );

            $marks += (float) ( $question['marks'] ?? 1 );
            $pool_count++;
        }

        // Attach ALL theory questions after the objective pool.
        foreach ( $theory_eligible as $question ) {
            $wpdb->query(
                $wpdb->prepare(
                    "INSERT IGNORE INTO {$pq_table}
                        (school_id, paper_id, question_id, sort_order, marks)
                     VALUES (%d, %d, %d, %d, %f)",
                    $school_id,
                    $paper_id,
                    absint( $question['id'] ),
                    $order++,
                    (float) ( $question['marks'] ?? 1 )
                )
            );

            $marks += (float) ( $question['marks'] ?? 1 );
            $pool_count++;
        }

        // Update total_marks, question_count, and status.
        // question_count is the actual per-student total: objective_per_student
        // + all theory questions shown (NOT theory_min, which is the answerable
        // limit). This ensures the invigilator dashboard and UI show the correct
        // total (e.g. 20 objective + 5 theory = 25, not 20 + 4 = 24).
        // How many theory questions each student answers is the teacher's choice, made on the theory set (0 = all of them).
        $theory_answer_count = $this->theory_answer_count_for( $school_id, array_map( static fn( $q ) => absint( $q['id'] ), $theory_eligible ) );
        $theory_per_student  = TheoryChoice::per_student( $theory_answer_count, count( $theory_eligible ), TheoryChoice::count_compulsory( $theory_eligible ) );
        $actual_question_count = $per_student_objective + $theory_per_student;

        // Also persist objective_per_student so build_question_order() doesn't
        // fall back to the (wrong) question_count - theory_count formula on
        // existing papers that were created before this column existed.
        // Refreshing the questions of a paper that is ALREADY LIVE must not take it offline. compose() is what "Recompose" and the
        // paper builder both call, and it used to write 'scheduled' unconditionally, which for a published paper is an unpublish:
        // students lost the paper in the middle of the exam. A live paper stays live; only the closing time (or the office) ends it.
        $keep_status = (string) ( $paper['status'] ?? '' ) === 'published' ? 'published' : 'scheduled';
        $update_data = [ 'total_marks' => $marks, 'question_count' => $actual_question_count, 'status' => $keep_status ];
        $update_fmt  = [ '%f', '%d', '%s' ];

        // Theory answered on paper. Decided from the sets the theory questions belong to, and only when EVERY attached
        // theory question comes from an on-paper set: a paper that mixed the two would otherwise hide the answer boxes
        // for questions the student is expected to type.
        $update_data['theory_on_paper'] = $this->theory_is_on_paper( $school_id, array_map( static fn( $q ) => absint( $q['id'] ), $theory_eligible ) ) ? 1 : 0;
        $update_fmt[]                   = '%d';

        // The number each student answers travels with the paper, so what a student is dealt never depends on a set
        // that may be edited later.
        $update_data['theory_answer_count'] = $theory_answer_count;
        $update_fmt[]                       = '%d';

        if ( $objective_per_student_stored <= 0 && $per_student_objective > 0 ) {
            $update_data['objective_per_student'] = $per_student_objective;
            $update_fmt[] = '%d';
        }

        $wpdb->update(
            $papers,
            $update_data,
            [ 'id' => $paper_id ],
            $update_fmt,
            [ '%d' ]
        );

        return [
            'success'   => true,
            'selected'  => $pool_count,
            'pool'      => $pool_count,
            'objective' => count( $pool_objective ),
            'theory'    => count( $theory_eligible ),
            // Passages that will reach students with fewer questions than the teacher wrote, and why. Empty when none.
            'warnings'  => $this->passage_warnings( $school_id, $subject_id, $pool_objective, $per_student_objective ),
        ];
    }

    /**
     * The number of theory questions each student answers, as the teacher set it on the theory set the questions sit in.
     *
     * A subject has one theory set per level, so the questions come from one set; if they ever came from several, the
     * largest number is used and 0 ("all") wins over any number, because handing a student fewer questions than a
     * teacher intended is the worse mistake. No theory, or no choice made, is 0.
     *
     * @param int[] $question_ids
     */
    public function theory_answer_count_for( int $school_id, array $question_ids ): int {
        global $wpdb;

        $question_ids = array_values( array_filter( array_map( 'absint', $question_ids ) ) );

        if ( ! $question_ids ) {
            return 0;
        }

        $questions = $wpdb->prefix . 'educbt_questions';
        $sets      = Schema::table( 'question_sets' );
        $in        = implode( ',', $question_ids );

        $rows = (array) $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT COALESCE(qs.theory_answer_count, 0) FROM {$questions} q
                 LEFT JOIN {$sets} qs ON qs.id = q.question_set_id AND qs.school_id = %d
                 WHERE q.id IN ({$in})",
                $school_id
            )
        );

        $counts = array_map( 'intval', $rows );

        if ( ! $counts || in_array( 0, $counts, true ) ) {
            return 0;
        }

        return max( $counts );
    }

    /**
     * Bring a paper's "theory answered on paper" flag in line with the theory sets it was built from.
     *
     * The flag is worked out when the paper is composed, from whether every theory question sits in a set the teacher marked
     * "answered on paper". But the timetable builds papers before every teacher has finished, so a set is often ticked (or
     * un-ticked) AFTER its paper was composed. The paper then kept the old answer: a paper whose theory is marked on paper
     * showed only the Exam score on Record Scores with no Theory column, and the reverse hid the answer boxes from students
     * who were meant to type. This re-reads it from the sets, so the paper always follows the teacher's choice.
     *
     * It never touches a paper somebody has already started or sat: the flag decides what those students were shown, so
     * changing it afterwards would rewrite their exam. Returns true when the stored flag was changed.
     */
    public function refresh_theory_on_paper( int $school_id, int $paper_id ): bool {
        global $wpdb;

        $papers = Schema::table( 'exam_papers' );

        $paper = $wpdb->get_row(
            $wpdb->prepare( "SELECT id, theory_on_paper, delivery_mode FROM {$papers} WHERE id = %d AND school_id = %d", $paper_id, $school_id ),
            ARRAY_A
        );

        if ( ! $paper || (string) ( $paper['delivery_mode'] ?? 'cbt' ) === 'written' ) {
            return false;
        }

        $sat = (int) $wpdb->get_var(
            $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'attempts' ) . ' WHERE paper_id = %d AND school_id = %d', $paper_id, $school_id )
        );
        if ( $sat > 0 ) {
            return false;
        }

        // The theory questions actually attached to this paper, parent level (parts are read with their parent).
        $attached = array_map(
            'absint',
            (array) $wpdb->get_col(
                $wpdb->prepare(
                    'SELECT DISTINCT q.id FROM ' . Schema::table( 'paper_questions' ) . ' pq
                     INNER JOIN ' . $wpdb->prefix . "educbt_questions q ON q.id = pq.question_id
                     WHERE pq.paper_id = %d AND pq.school_id = %d AND q.question_type = 'theory' AND ( q.parent_id IS NULL OR q.parent_id = 0 )",
                    $paper_id,
                    $school_id
                )
            )
        );

        // Nothing attached yet means nothing to decide from: leave whatever is stored.
        if ( ! $attached ) {
            return false;
        }

        $want = $this->theory_is_on_paper( $school_id, $attached ) ? 1 : 0;
        if ( $want === (int) $paper['theory_on_paper'] ) {
            return false;
        }

        $wpdb->update( $papers, [ 'theory_on_paper' => $want ], [ 'id' => $paper_id, 'school_id' => $school_id ], [ '%d' ], [ '%d', '%d' ] );

        return true;
    }

    /**
     * Whether every one of these theory questions belongs to a set the teacher marked as answered on paper.
     *
     * An empty list is not "on paper": a paper with no theory has nothing to hide.
     *
     * @param array<int,int> $question_ids Parent-level theory question ids attached to the paper.
     */
    public function theory_is_on_paper( int $school_id, array $question_ids ): bool {
        global $wpdb;

        $question_ids = array_values( array_filter( array_map( 'absint', $question_ids ) ) );

        if ( ! $question_ids ) {
            return false;
        }

        $questions = $wpdb->prefix . 'educbt_questions';
        $sets      = Schema::table( 'question_sets' );
        $in        = implode( ',', $question_ids );

        // Every attached question must sit in an on-paper set. A question in no set, or in an ordinary set, fails it.
        $not_on_paper = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$questions} q
                 LEFT JOIN {$sets} qs ON qs.id = q.question_set_id AND qs.school_id = %d
                 WHERE q.id IN ({$in}) AND ( qs.id IS NULL OR qs.theory_on_paper = 0 )",
                $school_id
            )
        );

        return $not_on_paper === 0;
    }

    /**
     * Passages that will not reach the paper whole.
     *
     * Two things quietly leave a passage short. A question of the passage that is pending approval, inactive, or has no
     * correct option marked is left out of the pool one question at a time, so the passage arrives with fewer questions
     * than the teacher wrote. And when a student's share of the pool is smaller than the pool, whole passages are drawn
     * as units, so a paper that cannot be filled exactly without cutting a passage comes up a few questions short. Both
     * are reported here so the teacher sees them when the paper is built, not when a student asks why Question 3 is
     * missing.
     *
     * @param array<int,array<string,mixed>> $pool_objective The objective questions that went into the pool.
     * @return array<int,array<string,mixed>> One entry per problem: type, passage_id, title and counts.
     */
    public function passage_warnings( int $school_id, int $subject_id, array $pool_objective, int $per_student ): array {
        global $wpdb;

        $questions = $wpdb->prefix . 'educbt_questions';
        $passages  = Schema::table( 'passages' );
        $warnings  = [];

        $in_pool = [];
        foreach ( $pool_objective as $q ) {
            $pid = absint( $q['passage_id'] ?? 0 );
            if ( $pid > 0 ) { $in_pool[ $pid ] = ( $in_pool[ $pid ] ?? 0 ) + 1; }
        }
        if ( empty( $in_pool ) ) {
            return [];
        }

        // How many questions each of these passages has in total (active, any approval state).
        $ids   = array_map( 'absint', array_keys( $in_pool ) );
        $marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $rows  = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT q.passage_id, COUNT(*) AS total, MAX(p.title) AS title
                 FROM {$questions} q LEFT JOIN {$passages} p ON p.id = q.passage_id
                 WHERE q.school_id = %d AND q.status = 'active' AND q.question_type <> 'theory' AND q.passage_id IN ({$marks})
                 GROUP BY q.passage_id",
                array_merge( [ $school_id ], $ids )
            ),
            ARRAY_A
        );
        foreach ( $rows as $r ) {
            $pid = absint( $r['passage_id'] );
            $got = (int) ( $in_pool[ $pid ] ?? 0 );
            $all = (int) $r['total'];
            if ( $got < $all ) {
                $warnings[] = [
                    'type'       => 'passage_incomplete',
                    'passage_id' => $pid,
                    'title'      => (string) $r['title'],
                    'in_paper'   => $got,
                    'written'    => $all,
                ];
            }
        }

        // Can a student's paper be filled exactly without cutting a passage? (Computed from the pool, not from a random draw.)
        if ( $per_student > 0 && count( $pool_objective ) > $per_student ) {
            $short = ( new PassageService() )->best_shortfall( $pool_objective, $per_student );
            if ( $short > 0 ) {
                $warnings[] = [ 'type' => 'paper_short', 'short_by' => $short, 'per_student' => $per_student ];
            }
        }

        return $warnings;
    }

    /**
     * Draw questions across difficulty bands. Falls back gracefully when the bank
     * cannot supply a band, rather than failing the whole composition.
     *
     * @param array<int,array<string,mixed>> $pool
     * @return array<int,array<string,mixed>>
     */
    public function stratify( array $pool, int $needed, ?array $mix = null ): array {
        $mix = $mix ?: [ 'easy' => 0.3, 'medium' => 0.5, 'hard' => 0.2 ];

        $buckets = [ 'easy' => [], 'medium' => [], 'hard' => [] ];

        foreach ( $pool as $question ) {
            $band = (string) ( $question['difficulty'] ?? 'medium' );
            $band = isset( $buckets[ $band ] ) ? $band : 'medium';

            $buckets[ $band ][] = $question;
        }

        foreach ( $buckets as $band => $items ) {
            shuffle( $items );
            $buckets[ $band ] = $items;
        }

        $selected = [];

        foreach ( $mix as $band => $share ) {
            $take = (int) round( $needed * (float) $share );

            for ( $i = 0; $i < $take && ! empty( $buckets[ $band ] ); $i++ ) {
                $selected[] = array_shift( $buckets[ $band ] );
            }
        }

        // Top up from whatever remains when a band was underfilled.
        if ( count( $selected ) < $needed ) {
            $remaining = array_merge( $buckets['easy'], $buckets['medium'], $buckets['hard'] );
            shuffle( $remaining );

            while ( count( $selected ) < $needed && ! empty( $remaining ) ) {
                $selected[] = array_shift( $remaining );
            }
        }

        return array_slice( $selected, 0, $needed );
    }

    /**
     * Publishing makes a paper visible to students. It is refused unless the paper
     * is actually ready, because a half-composed paper appearing on a student's
     * dashboard is worse than one that appears late.
     *
     * @return array{success:bool,errors?:array<int,string>}
     */
    public function publish( int $school_id, int $paper_id ): array {
        global $wpdb;

        $papers = Schema::table( 'exam_papers' );

        $paper = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$papers} WHERE id = %d AND school_id = %d", $paper_id, $school_id ),
            ARRAY_A
        );

        if ( ! $paper ) {
            return [ 'success' => false, 'errors' => [ 'paper_not_found' ] ];
        }

        $errors = [];

        $composed = absint(
            $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT COUNT(*) FROM ' . Schema::table( 'paper_questions' ) . ' WHERE paper_id = %d',
                    $paper_id
                )
            )
        );

        // If the paper has no questions yet, try to compose now. This handles the
        // common case where questions were approved AFTER the paper was created,
        // or where the initial compose failed because options/correct answers
        // had not been set up yet at that time.
        if ( $composed === 0 ) {
            $compose_result = $this->compose( $school_id, $paper_id );

            if ( ! empty( $compose_result['success'] ) ) {
                $composed = absint( $compose_result['selected'] ?? 0 );
            } else {
                $compose_error = $compose_result['error'] ?? '';

                if ( strpos( $compose_error, 'insufficient_usable_questions' ) === 0 ) {
                    $errors[] = 'not_composed';
                } elseif ( $compose_error === 'paper_already_started' ) {
                    $errors[] = 'paper_already_started';
                } else {
                    $errors[] = 'not_composed';
                }
            }
        }

        // The pool (composed) will typically be LARGER than question_count
        // (per-student), because all approved questions go into the pool
        // and each student sees a random subset. Only flag as short when
        // the pool is smaller than the per-student count.
        if ( $composed > 0 && $composed < absint( $paper['question_count'] ) ) {
            // Pool is smaller than per-student count — students would see
            // fewer questions than expected. This is a real problem.
            $errors[] = 'composed_short:' . $composed . '/' . $paper['question_count'];
        }

        $invigilators = absint(
            $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT COUNT(*) FROM ' . Schema::table( 'paper_invigilators' ) . ' WHERE paper_id = %d',
                    $paper_id
                )
            )
        );

        if ( $invigilators === 0 && empty( $paper['is_practice'] ) ) {
            $errors[] = 'no_invigilator';
        }

        if ( absint( $paper['duration_seconds'] ) <= 0 ) {
            $errors[] = 'no_duration';
        }

        if ( ! empty( $errors ) ) {
            return [ 'success' => false, 'errors' => $errors ];
        }

        // PUBLISHING AND SCHEDULING ARE SEPARATE. Publishing makes the paper ready; it does not open it and it does not touch
        // the schedule. The paper opens at its "Opens at" time and closes at its closing time whenever it is published: a paper
        // published at 7 PM for an 8 AM start stays closed to students until 8 AM, and its timestamps are exactly what the
        // office set. (Publish used to rewrite the schedule, erasing a past closing time and moving the start to "now".)
        //
        // The one thing publish refuses is a paper whose window is ALREADY OVER, since students could never open it. Staff
        // are told to reschedule it, which is the deliberate action for choosing a new window.
        if ( empty( $paper['is_practice'] ) ) {
            $closing = ( new \EduCBTPro\Core\ExamClock() )->paper_closes_at( $paper );
            if ( $closing !== null && $closing <= time() ) {
                return [ 'success' => false, 'errors' => [ 'window_already_over' ] ];
            }
        } elseif ( ! empty( $paper['closes_at'] ) && (int) strtotime( (string) $paper['closes_at'] . ' UTC' ) <= time() ) {
            return [ 'success' => false, 'errors' => [ 'window_already_over' ] ];
        }

        $update_fields = [ 'status' => 'published' ];
        $update_format = [ '%s' ];

        $wpdb->update( $papers, $update_fields, [ 'id' => $paper_id ], $update_format, [ '%d' ] );

        // The teacher may have ticked or un-ticked "answered on paper" since this paper was composed.
        $this->refresh_theory_on_paper( $school_id, $paper_id );

        EventDispatcher::action( 'educbt_paper_published', [
            'school_id' => $school_id,
            'paper_id'  => $paper_id,
        ] );

        return [ 'success' => true ];
    }

    /**
     * Save a paper's timings: when it opens, how long each student has, and when the paper closes.
     *
     * This is the ONE place those three values are validated and written. The Reschedule form on the timetable and the Publish
     * confirmation both call it, so they write the same exam_papers columns the timetable and the student portal read, and the
     * clash and closing-time rules cannot drift apart. It writes nothing else: no status, no questions, no attempts.
     *
     * @param string $opens_local   "Y-m-d\TH:i" or "Y-m-d H:i" in the site timezone (what a datetime-local field sends)
     * @param int    $minutes       each student's time; clamped to 5..300 like the Reschedule form
     * @param string $closes_local  same format, or '' to clear the closing time
     * @param bool   $for_publish   true when these timings are about to be published: a window that is ALREADY OVER is then refused here,
     *                              before anything is written, so a refused publish can never leave the schedule changed. Reschedule passes
     *                              false: moving a past paper to a new window is exactly what Reschedule is for.
     * @return array{success:bool,error?:string,opens_at?:string,closes_at?:?string,duration_seconds?:int,clash?:array}
     */
    public function save_schedule( int $school_id, int $paper_id, string $opens_local, int $minutes, string $closes_local, bool $for_publish = false ): array {
        global $wpdb;
        $papers = Schema::table( 'exam_papers' );
        $paper  = $wpdb->get_row( $wpdb->prepare( "SELECT id, class_id, duration_seconds, is_practice FROM {$papers} WHERE id = %d AND school_id = %d", $paper_id, $school_id ), ARRAY_A );
        if ( ! $paper ) {
            return [ 'success' => false, 'error' => 'paper_not_found' ];
        }

        $to_gmt = static function ( string $local ): string {
            $local = trim( str_replace( 'T', ' ', $local ) );
            if ( $local === '' ) { return ''; }
            if ( strlen( $local ) === 16 ) { $local .= ':00'; }
            $gmt = get_gmt_from_date( $local );
            return ( $gmt && strtotime( $gmt . ' UTC' ) > 0 ) ? $gmt : '';
        };

        $opens_gmt = $to_gmt( $opens_local );
        if ( $opens_gmt === '' ) {
            return [ 'success' => false, 'error' => 'invalid_open' ];
        }

        $duration_s = (int) $paper['duration_seconds'];
        if ( $minutes > 0 ) {
            $duration_s = min( 300, max( 5, $minutes ) ) * 60;
        }

        $closes_gmt = null;
        if ( trim( $closes_local ) !== '' ) {
            $closes_gmt = $to_gmt( $closes_local );
            if ( $closes_gmt === '' ) {
                return [ 'success' => false, 'error' => 'invalid_close' ];
            }
            // The paper clock must make sense: it closes AFTER it opens.
            if ( (int) strtotime( $closes_gmt . ' UTC' ) <= (int) strtotime( $opens_gmt . ' UTC' ) ) {
                return [ 'success' => false, 'error' => 'close_before_open' ];
            }
        }

        $clash = $this->find_clash( $school_id, (int) $paper['class_id'], $opens_gmt, $duration_s, $paper_id, true );
        if ( $clash ) {
            return [ 'success' => false, 'error' => 'clash', 'clash' => $clash ];
        }

        if ( $for_publish ) {
            // Same rule publish() applies, evaluated on the NEW timings, before they are saved. With no closing time the paper clock
            // closes at the end of the opening day (ExamClock), so a past opening day is over too.
            $candidate = $paper + [ 'scheduled_at' => $opens_gmt, 'closes_at' => $closes_gmt, 'duration_seconds' => $duration_s ];
            $closing   = empty( $paper['is_practice'] ) ? ( new \EduCBTPro\Core\ExamClock() )->paper_closes_at( $candidate ) : ( $closes_gmt ? (int) strtotime( $closes_gmt . ' UTC' ) : null );
            if ( $closing !== null && $closing <= time() ) {
                return [ 'success' => false, 'error' => 'window_over' ];
            }
        }

        $wpdb->update(
            $papers,
            [ 'scheduled_at' => $opens_gmt, 'duration_seconds' => $duration_s, 'closes_at' => $closes_gmt ],
            [ 'id' => $paper_id, 'school_id' => $school_id ],
            [ '%s', '%d', '%s' ],
            [ '%d', '%d' ]
        );

        return [ 'success' => true, 'opens_at' => $opens_gmt, 'closes_at' => $closes_gmt, 'duration_seconds' => $duration_s ];
    }

    /**
     * How many students would see this paper. Uses the SAME rule the student portal uses (TimetableService::active_for_student):
     * an ACTIVE student registered for the subject, or, only for a student who has registered nothing at all, one actively enrolled in the
     * paper's class this session. Counted from the school's student records, so the number the office reads here is the number
     * who will actually be offered the paper.
     */
    public function eligible_student_count( int $school_id, int $paper_id ): int {
        global $wpdb;
        $papers = Schema::table( 'exam_papers' ); $students = Schema::table( 'students' ); $reg = Schema::table( 'student_subjects' );
        $enr = Schema::table( 'enrollments' ); $ses = Schema::table( 'academic_sessions' );
        $paper = $wpdb->get_row( $wpdb->prepare( "SELECT subject_id, class_id FROM {$papers} WHERE id = %d AND school_id = %d", $paper_id, $school_id ), ARRAY_A );
        if ( ! $paper ) { return 0; }

        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT st.id) FROM {$students} st
              WHERE st.school_id = %d AND st.status = 'active'
                AND (
                    EXISTS (SELECT 1 FROM {$reg} rs WHERE rs.student_id = st.id AND rs.subject_id = %d)
                    OR (
                        NOT EXISTS (SELECT 1 FROM {$reg} rs2 WHERE rs2.student_id = st.id)
                        AND %d > 0
                        AND EXISTS (
                            SELECT 1 FROM {$enr} e INNER JOIN {$ses} ss ON ss.id = e.session_id AND ss.is_current = 1
                             WHERE e.student_id = st.id AND e.class_id = %d AND e.status = 'active'
                        )
                    )
                )",
            $school_id, (int) $paper['subject_id'], (int) $paper['class_id'], (int) $paper['class_id']
        ) );
    }

    /**
     * Unpublish a paper: a person deliberately withdraws it. Removes it from student dashboards without deleting anything.
     *
     * This is NOT the automatic closure at the closing time. It is done by PaperLifecycleService::withdraw(), which keeps every
     * attempt and answer, submits (rather than drops) any sitting still in progress, and refuses to withdraw a live paper unless the
     * caller has confirmed. The signature is unchanged so existing callers keep working; $confirmed is how a confirmed request says so.
     *
     * @return array{success:bool,errors?:array<int,string>,submitted?:int}
     */
    public function unpublish( int $school_id, int $paper_id, bool $confirmed = false, int $staff_id = 0 ): array {
        return ( new PaperLifecycleService() )->withdraw( $school_id, $paper_id, $staff_id, $confirmed );
    }

    /**
     * Generate a new access code for a paper, replacing the old one.
     * The previous code immediately stops working because can_open() checks
     * against the value stored in the database.
     *
     * @return array{success:bool,access_code?:string,errors?:array<int,string>}
     */
    public function regenerate_access_code( int $school_id, int $paper_id ): array {
        global $wpdb;

        $papers = Schema::table( 'exam_papers' );

        $paper = $wpdb->get_row(
            $wpdb->prepare( "SELECT id, is_practice FROM {$papers} WHERE id = %d AND school_id = %d", $paper_id, $school_id ),
            ARRAY_A
        );

        if ( ! $paper ) {
            return [ 'success' => false, 'errors' => [ 'paper_not_found' ] ];
        }

        // CA tests do not use access codes.
        if ( (int) $paper['is_practice'] === 1 ) {
            return [ 'success' => false, 'errors' => [ 'not_applicable' ] ];
        }

        $new_code = $this->generate_access_code();

        $wpdb->update(
            $papers,
            [ 'access_code' => $new_code ],
            [ 'id' => $paper_id, 'school_id' => $school_id ],
            [ '%s' ],
            [ '%d', '%d' ]
        );

        return [ 'success' => true, 'access_code' => $new_code ];
    }

    /**
     * Auto-close published papers whose time window has passed.
     *
     * CA tests close when closes_at elapses. Exams close when
     * scheduled_at + duration_seconds elapses. Called on portal load
     * so the close happens promptly without needing a cron.
     */
    public function maybe_auto_close(): void {
        global $wpdb;

        $papers = Schema::table( 'exam_papers' );
        $now    = current_time( 'mysql', true );

        // Close CA tests whose closes_at has passed.
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$papers} SET status = 'closed'
                 WHERE status = 'published' AND is_practice = 1
                   AND closes_at IS NOT NULL AND closes_at <= %s",
                $now
            )
        );

        // Take a scheduled exam OFFLINE when its PAPER clock ends: the "Closes at" time, or, when none was set, the end of the
        // scheduled day (ExamClock::paper_closes_at, the one place that rule lives). It never depends on any student's own
        // duration, so the paper stays available for its whole window however many students sit and finish inside it.
        $clock = new \EduCBTPro\Core\ExamClock();
        $live  = (array) $wpdb->get_results(
            "SELECT id, scheduled_at, closes_at FROM {$papers} WHERE status = 'published' AND is_practice = 0",
            ARRAY_A
        );
        $over = [];
        foreach ( $live as $row ) {
            $closing = $clock->paper_closes_at( [ 'scheduled_at' => $row['scheduled_at'], 'closes_at' => $row['closes_at'], 'is_practice' => 0 ] );
            if ( $closing !== null && $clock->now() >= $closing ) {
                $over[] = (int) $row['id'];
            }
        }
        if ( $over ) {
            $wpdb->query( "UPDATE {$papers} SET status = 'closed' WHERE status = 'published' AND id IN (" . implode( ',', $over ) . ')' );
        }

        // Also close any in-progress attempts whose exam window has passed.
        // This runs on every page load so it works even when WP-CRON is disabled
        // or not firing (e.g., no traffic after exam hours). The cron-based
        // AttemptSweeper is still the primary mechanism, but this is the safety net.
        $this->close_expired_attempts();
    }

    /**
     * Close in-progress attempts whose time is up. THE SERVER IS AUTHORITATIVE: this runs from the cron sweeper, on every
     * page load, and from the attempt endpoints, so a student who closed the browser, lost connection or left the page
     * idle is still submitted at the right moment.
     *
     * An attempt's time is up at its EFFECTIVE DEADLINE, the EARLIER of
     *   - started_at + duration_seconds + extension_seconds   (the student's own clock), and
     *   - the paper's closing time                            (the paper clock),
     * so Student D who starts at 1:30 PM on a paper closing at 2:00 PM is submitted at 2:00 PM, not 2:30 PM.
     *
     * There is ONE implementation of that rule, ExamClock::effective_deadline(). The query below only narrows the rows to
     * look at (every in-progress attempt on a paper that has opened); each candidate is then decided by ExamClock, so the
     * countdown the student sees, the answer-save check, the submit check and this sweep can never disagree, whatever the
     * school's timezone or daylight-saving rules.
     */
    public function close_expired_attempts(): int {
        global $wpdb;

        $attempts = Schema::table( 'attempts' );
        $papers   = Schema::table( 'exam_papers' );
        $now      = current_time( 'mysql', true );
        $clock    = new \EduCBTPro\Core\ExamClock();

        $candidates = (array) $wpdb->get_results(
            "SELECT a.id, a.school_id, a.started_at, a.extension_seconds,
                    p.id AS paper_id, p.scheduled_at, p.closes_at, p.duration_seconds, p.is_practice, p.status AS paper_status
             FROM {$attempts} a
             INNER JOIN {$papers} p ON p.id = a.paper_id
             WHERE a.status = 'in_progress'
             ORDER BY a.id
             LIMIT 2000",
            ARRAY_A
        );

        $rows = [];
        foreach ( $candidates as $c ) {
            $shape = [
                'time_started'      => (string) ( $c['started_at'] ?? '' ),
                'extension_seconds' => (int) ( $c['extension_seconds'] ?? 0 ),
            ];
            $paper = [
                'duration_seconds' => (int) $c['duration_seconds'],
                'scheduled_at'     => $c['scheduled_at'],
                'closes_at'        => $c['closes_at'],
                'is_practice'      => (int) $c['is_practice'],
            ];

            if ( (int) $c['duration_seconds'] > 0 ) {
                $up = $c['started_at'] !== null && $clock->has_expired( $shape, $paper );
            } else {
                // No personal duration: only the paper closing (or an office closing the paper by hand) ends the sitting.
                $closing = $clock->paper_closes_at( $paper );
                $up      = ( $closing !== null && $clock->now() >= $closing ) || (string) $c['paper_status'] === 'closed';
            }

            if ( $up ) {
                $rows[] = [ 'id' => $c['id'], 'school_id' => $c['school_id'] ];
            }
        }

        if ( empty( $rows ) ) {
            return 0;
        }

        $service = new \EduCBTPro\Services\AttemptService();
        $closed  = 0;

        foreach ( $rows as $row ) {
            if ( $service->close( absint( $row['school_id'] ), absint( $row['id'] ), \EduCBTPro\Services\AttemptService::REASON_TIMEOUT ) ) {
                $closed++;
            }
        }

        if ( $closed > 0 ) {
            EventDispatcher::action( 'attempts_auto_closed', [
                'closed' => $closed,
                'source' => 'page_load',
            ] );
        }

        return $closed;
    }

}
