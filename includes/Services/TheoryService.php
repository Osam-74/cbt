<?php

namespace EduCBTPro\Services;

use EduCBTPro\Core\EventDispatcher;
use EduCBTPro\Core\Schema;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Theory (essay) questions, and the marking of them.
 *
 * WHY THIS EXISTS.
 *
 * A WAEC paper is not one shape. English Language alone is three papers: objective
 * lexis and structure, then essay plus comprehension plus summary, then orals. Most
 * other subjects have an objective section and a theory section in the same sitting.
 * A platform that can only express multiple choice cannot represent the examination
 * a Nigerian school actually sits, so a school would keep marking on paper and the
 * CBT would only ever be half the job.
 *
 * Two consequences follow, and both are handled here rather than pretended away:
 *
 *  1. A THEORY QUESTION CANNOT BE AUTO-MARKED. It is stored with no correct option,
 *     graded by a human, and until that happens the paper is only part marked.
 *  2. A PAPER WITH THEORY IS NOT FINISHED WHEN THE STUDENT SUBMITS. Results must not
 *     compile as though the theory scored zero — that would fail a whole class
 *     silently, which is exactly the sort of quiet wrongness that reaches a parent.
 */
class TheoryService {

    /**
     * Save a theory answer.
     *
     * Deliberately separate from the objective path: text answers are large, arrive
     * on a timer, and must never touch the correctness columns.
     *
     * @return array{success:bool,reason?:string}
     */
    public function save_text_answer( int $school_id, int $attempt_id, int $question_id, string $text ): array {
        global $wpdb;

        $table = Schema::table( 'attempt_answers' );

        // A generous ceiling rather than a tight one: an essay answer runs long, and
        // truncating a student's work mid-sentence is unforgivable. The cap exists
        // only to stop a runaway paste filling the table.
        $text = mb_substr( wp_kses_post( $text ), 0, 20000 );

        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$table} (school_id, attempt_id, question_id, option_id, answer_text, is_correct, marks_awarded)
                 VALUES (%d, %d, %d, NULL, %s, NULL, 0)
                 ON DUPLICATE KEY UPDATE answer_text = VALUES(answer_text)",
                $school_id,
                $attempt_id,
                $question_id,
                $text
            )
        );

        return [ 'success' => true ];
    }

    /**
     * Whether this paper's theory is answered on paper (read only on screen, marks typed in by the teacher).
     */
    public function is_on_paper( int $school_id, int $paper_id ): bool {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT theory_on_paper FROM ' . Schema::table( 'exam_papers' ) . ' WHERE id = %d AND school_id = %d',
                $paper_id,
                $school_id
            )
        ) === 1;
    }

    /**
     * Give every student who sat an on-paper paper one blank, unmarked row per theory part, so the teacher has something
     * to record a mark against.
     *
     * A student answering on screen creates these rows by typing. A student answering on paper types nothing, so the
     * rows are created here instead, and everything after that (mark limits, totalling, the result) is the ordinary
     * marking path, unchanged. A "part" is a sub-question (1a, 1b) where a question has them, otherwise the question
     * itself, because that is the unit a mark belongs to.
     *
     * Safe to call as often as you like: INSERT IGNORE against the (attempt, question) unique key means a row that
     * already exists, marked or not, is never touched.
     *
     * @return int rows created
     */
    public function ensure_paper_rows( int $school_id, int $paper_id ): int {
        global $wpdb;

        if ( ! $this->is_on_paper( $school_id, $paper_id ) ) {
            return 0;
        }

        $answers   = Schema::table( 'attempt_answers' );
        $attempts  = Schema::table( 'attempts' );
        $paper_q   = Schema::table( 'paper_questions' );
        $questions = $wpdb->prefix . 'educbt_questions';

        // The markable units: a child part where a theory question has parts, otherwise the question itself. A theory question
        // whose "one mark for the whole question" switch is on (parent_graded) is ONE unit: it carries a single mark that covers
        // the main question and all its parts, the teacher types one total, and its parts get no row of their own. Every existing
        // question has the switch off, so it is marked part by part exactly as before.
        $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$answers} (school_id, attempt_id, question_id, option_id, answer_text, is_correct, marks_awarded)
                 SELECT %d, at.id, u.question_id, NULL, '', NULL, 0
                 FROM {$attempts} at
                 INNER JOIN (
                     SELECT pq.question_id
                     FROM {$paper_q} pq
                     INNER JOIN {$questions} q ON q.id = pq.question_id AND q.question_type = %s
                     WHERE pq.paper_id = %d
                       AND ( NOT EXISTS (SELECT 1 FROM {$questions} c WHERE c.parent_id = q.id) OR q.parent_graded = 1 )
                     UNION
                     SELECT c.id
                     FROM {$paper_q} pq
                     INNER JOIN {$questions} pqq ON pqq.id = pq.question_id AND pqq.parent_graded = 0
                     INNER JOIN {$questions} c ON c.parent_id = pq.question_id AND c.question_type = %s
                     WHERE pq.paper_id = %d
                 ) u
                 WHERE at.paper_id = %d AND at.school_id = %d AND at.status IN ('submitted', 'graded')",
                $school_id,
                QuestionBankService::TYPE_THEORY,
                $paper_id,
                QuestionBankService::TYPE_THEORY,
                $paper_id,
                $paper_id,
                $school_id
            )
        );

        $this->drop_undealt_blank_rows( $school_id, $paper_id );

        return max( 0, (int) $wpdb->rows_affected );
    }

    /**
     * When the teacher chose how many theory questions each student answers, a student is only dealt some of the paper's
     * theory questions. The blank rows created above cover every theory question for every student, so remove the blank
     * ones for questions this student was not dealt, or the teacher would be asked to mark work that was never set.
     *
     * Only rows that are still blank and unmarked are touched, and only on a paper that uses a chosen number; every other
     * paper is left exactly as it was.
     */
    private function drop_undealt_blank_rows( int $school_id, int $paper_id ): void {
        global $wpdb;

        $chosen = (int) $wpdb->get_var(
            $wpdb->prepare( 'SELECT theory_answer_count FROM ' . Schema::table( 'exam_papers' ) . ' WHERE id = %d AND school_id = %d', $paper_id, $school_id )
        );

        if ( $chosen <= 0 ) {
            return;
        }

        $answers   = Schema::table( 'attempt_answers' );
        $attempts  = Schema::table( 'attempts' );
        $questions = $wpdb->prefix . 'educbt_questions';

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, question_order FROM {$attempts} WHERE paper_id = %d AND school_id = %d AND status IN ('submitted', 'graded')",
                $paper_id,
                $school_id
            ),
            ARRAY_A
        );

        foreach ( $rows as $attempt ) {
            $order = json_decode( (string) $attempt['question_order'], true );

            if ( ! is_array( $order ) || ! $order ) {
                continue;
            }

            $ids = implode( ',', array_values( array_unique( array_filter( array_map( 'intval', $order ) ) ) ) );

            if ( $ids === '' ) {
                continue;
            }

            // A blank, unmarked theory answer whose question (or whose parent question) is not in this student's order.
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE a FROM {$answers} a
                     INNER JOIN {$questions} q ON q.id = a.question_id AND q.question_type = %s
                     WHERE a.attempt_id = %d AND a.school_id = %d
                       AND a.is_correct IS NULL AND (a.answer_text IS NULL OR a.answer_text = '')
                       AND a.question_id NOT IN ({$ids})
                       AND (q.parent_id IS NULL OR q.parent_id = 0 OR q.parent_id NOT IN ({$ids}))",
                    QuestionBankService::TYPE_THEORY,
                    absint( $attempt['id'] ),
                    $school_id
                )
            );
        }
    }

    /**
     * Theory answers for one paper, ready to mark.
     *
     * Grouped by QUESTION rather than by student on purpose: marking every answer to
     * question 1 before moving to question 2 is how examiners actually work, and it
     * keeps the standard consistent across a class.
     *
     * @return array<int,array<string,mixed>>
     */
    public function marking_queue( int $school_id, int $paper_id ): array {
        global $wpdb;

        $answers   = Schema::table( 'attempt_answers' );
        $attempts  = Schema::table( 'attempts' );
        $questions = $wpdb->prefix . 'educbt_questions';
        $students  = $wpdb->prefix . 'educbt_students';
        $paper_q   = Schema::table( 'paper_questions' );

        // The JOIN on paper_questions validates that the question belongs to the
        // paper. Sub-questions (children) are not directly in paper_questions —
        // their parent is — so we LEFT JOIN through parent_id to find them.
        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT a.id AS answer_id, a.question_id, a.answer_text, a.marks_awarded, a.is_correct,
                        q.question_text, q.explanations AS marking_guide,
                        q.part_label, q.parent_id,
                        COALESCE(pq.marks, q.marks) AS max_marks,
                        st.id AS student_id, st.admission_number,
                        CONCAT(st.first_name, ' ', st.last_name) AS student_name
                 FROM {$answers} a
                 INNER JOIN {$attempts} at ON at.id = a.attempt_id
                 INNER JOIN {$questions} q ON q.id = a.question_id
                 LEFT JOIN {$paper_q} pq ON pq.paper_id = at.paper_id AND pq.question_id = a.question_id
                 LEFT JOIN {$paper_q} pq_parent ON pq_parent.paper_id = at.paper_id AND pq_parent.question_id = q.parent_id
                 INNER JOIN {$students} st ON st.id = at.student_id
                 WHERE a.school_id = %d AND at.paper_id = %d AND q.question_type = %s
                   AND (pq.id IS NOT NULL OR pq_parent.id IS NOT NULL)
                 ORDER BY q.parent_id ASC, a.question_id ASC, st.last_name ASC",
                $school_id,
                $paper_id,
                QuestionBankService::TYPE_THEORY
            ),
            ARRAY_A
        );

        $grouped = [];

        foreach ( $rows as $row ) {
            $qid = absint( $row['question_id'] );

            if ( ! isset( $grouped[ $qid ] ) ) {
                $grouped[ $qid ] = [
                    'question_id'    => $qid,
                    'question_text'  => (string) $row['question_text'],
                    'marking_guide'  => (string) $row['marking_guide'],
                    'max_marks'      => (float) ( $row['max_marks'] ?? 0 ),
                    'part_label'     => (string) ( $row['part_label'] ?? '' ),
                    'parent_id'      => absint( $row['parent_id'] ?? 0 ),
                    'answers'        => [],
                    'marked'         => 0,
                    'total'          => 0,
                ];
            }

            $marked = $row['is_correct'] !== null;

            $grouped[ $qid ]['answers'][] = [
                'answer_id'        => absint( $row['answer_id'] ),
                'student_id'       => absint( $row['student_id'] ),
                'student_name'     => (string) $row['student_name'],
                'admission_number' => (string) $row['admission_number'],
                'answer_text'      => (string) $row['answer_text'],
                'marks_awarded'    => (float) $row['marks_awarded'],
                'marked'           => $marked,
            ];

            $grouped[ $qid ]['total']++;

            if ( $marked ) {
                $grouped[ $qid ]['marked']++;
            }
        }

        return array_values( $grouped );
    }

    /**
     * Theory answers for one paper, grouped by student.
     *
     * The counterpart to marking_queue(): instead of "all answers to Q1A, then all
     * to Q1B", this returns one row per student, each containing every theory
     * question that student answered, ordered by part/sub-question. A teacher
     * marks one student's entire paper before moving to the next — which is how
     * WAEC and NECO examiners actually work, and keeps the standard consistent
     * for each candidate.
     *
     * @return array<int,array<string,mixed>>
     */
    public function marking_queue_by_student( int $school_id, int $paper_id ): array {
        global $wpdb;

        $answers   = Schema::table( 'attempt_answers' );
        $attempts  = Schema::table( 'attempts' );
        $questions = $wpdb->prefix . 'educbt_questions';
        $students  = $wpdb->prefix . 'educbt_students';
        $paper_q   = Schema::table( 'paper_questions' );

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT a.id AS answer_id, a.question_id, a.answer_text, a.marks_awarded, a.is_correct,
                        q.question_text, q.explanations AS marking_guide,
                        q.part_label, q.parent_id,
                        COALESCE(pq.marks, q.marks) AS max_marks,
                        st.id AS student_id, st.admission_number,
                        CONCAT(st.first_name, ' ', st.last_name) AS student_name
                 FROM {$answers} a
                 INNER JOIN {$attempts} at ON at.id = a.attempt_id
                 INNER JOIN {$questions} q ON q.id = a.question_id
                 LEFT JOIN {$paper_q} pq ON pq.paper_id = at.paper_id AND pq.question_id = a.question_id
                 LEFT JOIN {$paper_q} pq_parent ON pq_parent.paper_id = at.paper_id AND pq_parent.question_id = q.parent_id
                 INNER JOIN {$students} st ON st.id = at.student_id
                 WHERE a.school_id = %d AND at.paper_id = %d AND q.question_type = %s
                   AND (pq.id IS NOT NULL OR pq_parent.id IS NOT NULL)
                 ORDER BY st.last_name ASC, st.first_name ASC, q.parent_id ASC, a.question_id ASC",
                $school_id,
                $paper_id,
                QuestionBankService::TYPE_THEORY
            ),
            ARRAY_A
        );

        $grouped = [];

        foreach ( $rows as $row ) {
            $sid = absint( $row['student_id'] );

            if ( ! isset( $grouped[ $sid ] ) ) {
                $grouped[ $sid ] = [
                    'student_id'       => $sid,
                    'student_name'     => (string) $row['student_name'],
                    'admission_number' => (string) $row['admission_number'],
                    'answers'          => [],
                    'marked'           => 0,
                    'total'            => 0,
                    'total_awarded'    => 0.0,
                    'total_max'        => 0.0,
                ];
            }

            $marked = $row['is_correct'] !== null;
            $max    = (float) ( $row['max_marks'] ?? 0 );

            $grouped[ $sid ]['answers'][] = [
                'answer_id'      => absint( $row['answer_id'] ),
                'question_id'    => absint( $row['question_id'] ),
                'question_text'  => (string) $row['question_text'],
                'marking_guide'  => (string) $row['marking_guide'],
                'part_label'     => (string) ( $row['part_label'] ?? '' ),
                'parent_id'      => absint( $row['parent_id'] ?? 0 ),
                'max_marks'      => $max,
                'answer_text'    => (string) $row['answer_text'],
                'marks_awarded'  => (float) $row['marks_awarded'],
                'marked'         => $marked,
            ];

            $grouped[ $sid ]['total']++;
            $grouped[ $sid ]['total_max'] += $max;

            if ( $marked ) {
                $grouped[ $sid ]['marked']++;
                $grouped[ $sid ]['total_awarded'] += (float) $row['marks_awarded'];
            }
        }

        return array_values( $grouped );
    }

    /**
     * The on-paper theory paper for a class and subject, if there is one.
     *
     * "On paper" is a property of the exam paper, so the Record Scores sheet asks here whether to show a theory column.
     * The newest official (not practice) paper that is out of draft is the one a teacher is recording against.
     *
     * @return array<string,mixed>|null paper row, or null when theory is typed on screen, or there is no paper
     */
    public function on_paper_paper_for( int $school_id, int $class_id, int $subject_id ): ?array {
        global $wpdb;

        // A paper belongs to a class in one of two ways. One made by hand carries that class. One built by the timetable
        // generator carries no class (or only a representative one) and is for a whole LEVEL, so a class is matched through
        // its level, the same key the rest of the Record Scores page uses. Matching only on the class hid the column for
        // every generated paper.
        $match = 'SELECT p.id FROM ' . Schema::table( 'exam_papers' ) . ' p
                 INNER JOIN ' . Schema::table( 'classes' ) . " c ON c.id = %d AND c.school_id = p.school_id
                 WHERE p.school_id = %d AND p.subject_id = %d AND p.is_practice = 0
                   AND p.status IN ( 'published', 'closed', 'completed' )
                   AND ( p.class_id = c.id OR ( ( p.class_id IS NULL OR p.class_id = 0 ) AND p.level_id = c.level_id ) )";

        // The flag on a paper is worked out when it is composed, and a teacher may tick "answered on paper" on the theory set
        // afterwards, so a paper already out can carry a stale 0 and show only the Exam score. Re-read it from the sets for
        // the papers this class and subject could be recording against. A paper somebody has already sat is left alone.
        $papers_svc = new ExamPaperService();
        foreach ( (array) $wpdb->get_col( $wpdb->prepare( $match . ' ORDER BY p.id DESC LIMIT 5', $class_id, $school_id, $subject_id ) ) as $pid ) {
            $papers_svc->refresh_theory_on_paper( $school_id, absint( $pid ) );
        }

        $row = $wpdb->get_row(
            $wpdb->prepare( str_replace( 'AND p.is_practice = 0', 'AND p.theory_on_paper = 1 AND p.is_practice = 0', $match ) . ' ORDER BY p.id DESC LIMIT 1', $class_id, $school_id, $subject_id ),
            ARRAY_A
        );

        return $row ?: null;
    }

    /**
     * Each student's theory marks on one on-paper paper, for the Record Scores sheet.
     *
     * One row per student who sat. `units` is how many markable parts the student has (a part is a sub-question where a
     * question has them, otherwise the question). `marked` is how many of those have a mark. `awarded` and `max` are
     * totals over the parts. Reads only: the marks stay where the marking page put them.
     *
     * @return array<int,array{student_id:int,attempt_id:int,units:int,marked:int,awarded:float,max:float,answer_id:int}>
     *         keyed by student id. `answer_id` is set only when the student has exactly one unit, so a single typed total is
     *         unambiguous; with several parts it is 0 and the teacher enters parts on the marking sheet.
     */
    public function theory_totals_by_student( int $school_id, int $paper_id ): array {
        global $wpdb;

        $this->ensure_paper_rows( $school_id, $paper_id );

        $answers   = Schema::table( 'attempt_answers' );
        $attempts  = Schema::table( 'attempts' );
        $paper_q   = Schema::table( 'paper_questions' );
        $questions = $wpdb->prefix . 'educbt_questions';

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT at.student_id, at.id AS attempt_id, a.id AS answer_id, a.marks_awarded, a.is_correct,
                        COALESCE(pq.marks, q.marks, pq_parent.marks, 0) AS max_marks
                 FROM {$answers} a
                 INNER JOIN {$attempts} at ON at.id = a.attempt_id
                 INNER JOIN {$questions} q ON q.id = a.question_id AND q.question_type = %s
                 LEFT JOIN {$paper_q} pq ON pq.paper_id = at.paper_id AND pq.question_id = a.question_id
                 LEFT JOIN {$paper_q} pq_parent ON pq_parent.paper_id = at.paper_id AND pq_parent.question_id = q.parent_id
                 WHERE a.school_id = %d AND at.paper_id = %d AND at.status IN ('submitted', 'graded')
                   AND (pq.id IS NOT NULL OR pq_parent.id IS NOT NULL)",
                QuestionBankService::TYPE_THEORY,
                $school_id,
                $paper_id
            ),
            ARRAY_A
        );

        $out = [];

        foreach ( $rows as $r ) {
            $sid = absint( $r['student_id'] );

            if ( ! isset( $out[ $sid ] ) ) {
                $out[ $sid ] = [ 'student_id' => $sid, 'attempt_id' => absint( $r['attempt_id'] ), 'units' => 0, 'marked' => 0, 'awarded' => 0.0, 'max' => 0.0, 'answer_id' => 0 ];
            }

            $out[ $sid ]['units']++;
            $out[ $sid ]['max'] += (float) $r['max_marks'];

            if ( $r['is_correct'] !== null ) {
                $out[ $sid ]['marked']++;
                $out[ $sid ]['awarded'] += (float) $r['marks_awarded'];
            }

            $out[ $sid ]['answer_id'] = $out[ $sid ]['units'] === 1 ? absint( $r['answer_id'] ) : 0;

            // Every markable row of this student, in a fixed order, so one typed total can be laid across them.
            $out[ $sid ]['rows'][] = [ 'answer_id' => absint( $r['answer_id'] ), 'max' => (float) $r['max_marks'], 'marked' => $r['is_correct'] !== null, 'awarded' => (float) $r['marks_awarded'] ];
        }

        // A single typed total is allowed only while NO individual question has been marked for this student. Once the teacher
        // has marked any question on the marking sheet, that per-question work is the record and a typed total must never
        // overwrite it, so the cell goes read-only and sends them to the marking sheet.
        foreach ( $out as $sid => $t ) {
            // Open for a typed total when nothing is marked yet, or when every mark came from a typed total. A student who has
            // had ANY question marked on the marking sheet is on the list kept by note_marked_by_question() and is never
            // overwritten from here, however the numbers happen to add up.
            $by_question = in_array( $sid, $this->marked_by_question( $paper_id ), true );
            $out[ $sid ]['total_entry'] = ! $by_question && (int) $t['units'] > 0 && (float) $t['max'] > 0;
        }

        return $out;
    }

    /**
     * Students on this paper who have had a question marked on the marking sheet (question by question), as opposed to being
     * given one typed total on Record Scores. Kept per paper in a WordPress option: no database change, and the marks
     * themselves are never touched by it.
     *
     * @return array<int,int> student ids
     */
    public function marked_by_question( int $paper_id ): array {
        return array_map( 'absint', (array) get_option( 'educbt_theory_by_question_' . $paper_id, [] ) );
    }

    /**
     * Remember that these students were marked on the marking sheet, so a typed total can never overwrite that work.
     *
     * @param array<int,int> $answer_ids Answer rows that were just marked on the marking sheet.
     */
    public function note_marked_by_question( int $school_id, array $answer_ids ): void {
        global $wpdb;

        $answer_ids = array_values( array_filter( array_map( 'absint', $answer_ids ) ) );
        if ( ! $answer_ids ) {
            return;
        }

        $rows = (array) $wpdb->get_results(
            'SELECT DISTINCT at.paper_id, at.student_id FROM ' . Schema::table( 'attempt_answers' ) . ' a
             INNER JOIN ' . Schema::table( 'attempts' ) . ' at ON at.id = a.attempt_id
             WHERE a.school_id = ' . (int) $school_id . ' AND a.id IN (' . implode( ',', $answer_ids ) . ')',
            ARRAY_A
        );

        $by_paper = [];
        foreach ( $rows as $r ) {
            $by_paper[ absint( $r['paper_id'] ) ][] = absint( $r['student_id'] );
        }

        foreach ( $by_paper as $paper_id => $students ) {
            $known = $this->marked_by_question( $paper_id );
            $now   = array_values( array_unique( array_merge( $known, $students ) ) );
            if ( count( $now ) !== count( $known ) ) {
                update_option( 'educbt_theory_by_question_' . $paper_id, $now, false );
            }
        }
    }

    /**
     * Record ONE total for a student's whole on-paper theory, typed on the Record Scores sheet.
     *
     * Marks are stored one per question (that is what the marking sheet and the exam total read), so a single total is laid
     * across the student's rows in order, each row filled up to its own maximum before the next, and the rest given 0. The
     * rows then add up to exactly the typed total and the Exam column follows the same path as any other theory mark.
     *
     * It refuses, and changes nothing, when the total is above the paper's theory maximum, or when any question of this student
     * has already been marked individually: that work is the record and is never overwritten by a typed total.
     *
     * @param mixed $value
     * @return array{marked:int,skipped:int,errors:array<int,string>}
     */
    public function record_total( int $school_id, int $paper_id, int $student_id, $value, int $marker_id ): array {
        if ( $value === '' || $value === null ) {
            return [ 'marked' => 0, 'skipped' => 1, 'errors' => [] ];
        }

        $totals = $this->theory_totals_by_student( $school_id, $paper_id );
        $t      = $totals[ $student_id ] ?? null;

        if ( ! $t || empty( $t['total_entry'] ) ) {
            return [ 'marked' => 0, 'skipped' => 1, 'errors' => [] ];
        }

        $total = (float) $value;
        $max   = (float) $t['max'];

        if ( $total < 0 || $total > $max ) {
            return [ 'marked' => 0, 'skipped' => 1, 'errors' => [ sprintf( 'Theory: %s is outside 0 to %s', $total, $max ) ] ];
        }

        $marks     = [];
        $remaining = $total;

        foreach ( (array) $t['rows'] as $row ) {
            $give                             = min( $remaining, (float) $row['max'] );
            $marks[ (int) $row['answer_id'] ] = $give;
            $remaining                       -= $give;
        }

        return $this->record_marks( $school_id, $marks, 0.0, $marker_id );
    }

    /**
     * Record marks for theory answers.
     *
     * `is_correct` is set to 1 or 0 purely to record THAT it was marked — a written
     * answer is rarely wholly right or wrong, and the mark itself is what counts.
     *
     * @param array<int,float> $marks answer_id => marks
     * @return array{marked:int,skipped:int,errors:array<int,string>}
     */
    public function record_marks( int $school_id, array $marks, float $max_marks, int $marker_id ): array {
        global $wpdb;

        $table  = Schema::table( 'attempt_answers' );
        $marked = 0;
        $skipped = 0;
        $errors = [];

        // Marking updates the answer row only. The attempt's total score is a
        // separate column (raw_score/max_score/percentage) that was last written
        // by auto-grading BEFORE any theory mark existed, so every affected
        // attempt must be re-totalled once marking is done — otherwise a
        // teacher's marks sit in attempt_answers forever and never reach the
        // student's result.
        $affected_attempts = [];

        foreach ( $marks as $answer_id => $value ) {
            $answer_id = absint( $answer_id );

            // Blank means "not marked yet", which is different from zero. Skipping
            // keeps a half-finished marking session honest.
            if ( $value === '' || $value === null ) {
                $skipped++;
                continue;
            }

            $score = (float) $value;

            // Look up this answer's per-question max marks from the database.
            // A single student form contains questions with different max marks
            // (Q1A might be 5, Q1B might be 10), so the old single max_marks
            // parameter is only a fallback when the DB lookup fails.
            $paper_q = Schema::table( 'paper_questions' );
            $questions_t = $wpdb->prefix . 'educbt_questions';

            $row_info = (array) $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT a.attempt_id, a.question_id,
                            COALESCE(pq.marks, q.marks, pq_parent.marks, %f) AS per_max
                     FROM {$table} a
                     INNER JOIN {$questions_t} q ON q.id = a.question_id
                     LEFT JOIN {$paper_q} pq ON pq.question_id = a.question_id
                     LEFT JOIN {$paper_q} pq_parent
                            ON pq_parent.question_id = (
                                SELECT parent_id FROM {$questions_t} WHERE id = a.question_id
                            )
                     WHERE a.id = %d AND a.school_id = %d",
                    $max_marks,
                    $answer_id,
                    $school_id
                ),
                ARRAY_A
            );

            $per_max   = (float) ( $row_info['per_max'] ?? $max_marks );
            $attempt_id = absint( $row_info['attempt_id'] ?? 0 );

            if ( $per_max > 0 && ( $score < 0 || $score > $per_max ) ) {
                $errors[] = sprintf( 'Answer %d: %s is outside 0–%s', $answer_id, $score, $per_max );
                $skipped++;
                continue;
            }

            $wpdb->update(
                $table,
                [
                    'marks_awarded' => $score,
                    'is_correct'    => $score > 0 ? 1 : 0,
                ],
                [ 'id' => $answer_id, 'school_id' => $school_id ],
                [ '%f', '%d' ],
                [ '%d', '%d' ]
            );

            $marked++;

            if ( $attempt_id > 0 ) {
                $affected_attempts[ $attempt_id ] = true;
            }
        }

        $regraded = 0;

        foreach ( array_keys( $affected_attempts ) as $attempt_id ) {
            if ( $this->retotal_attempt( $school_id, $attempt_id ) ) {
                $regraded++;
            }
        }

        EventDispatcher::action( 'educbt_theory_marked', [
            'school_id' => $school_id,
            'marked'    => $marked,
            'marker_id' => $marker_id,
            'regraded'  => $regraded,
        ] );

        return [ 'marked' => $marked, 'skipped' => $skipped, 'errors' => $errors ];
    }

    /**
     * Re-total an attempt after theory marks have been recorded, and push the
     * new score into the assessment component it feeds.
     *
     * Mirrors GradingWorker's totalling logic exactly (SUM of marks_awarded over
     * ALL answers — objective and theory together — against SUM of marks in
     * paper_questions), because a paper's score must always be one consistent
     * number regardless of when the theory part happened to get marked.
     */
    private function retotal_attempt( int $school_id, int $attempt_id ): bool {
        global $wpdb;

        $attempts        = Schema::table( 'attempts' );
        $answers         = Schema::table( 'attempt_answers' );
        $paper_questions = Schema::table( 'paper_questions' );

        $attempt = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$attempts} WHERE id = %d AND school_id = %d", $attempt_id, $school_id ),
            ARRAY_A
        );

        if ( ! $attempt ) {
            return false;
        }

        $raw = (float) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COALESCE(SUM(marks_awarded), 0) FROM {$answers} WHERE attempt_id = %d AND school_id = %d",
                $attempt_id,
                $school_id
            )
        );

        // The marks THIS student could earn: the questions in their own stored order, not the whole pool. See
        // TheoryChoice::achievable_marks for why, and for the old-attempt fallback.
        $max = \EduCBTPro\Services\TheoryChoice::achievable_marks( absint( $attempt['paper_id'] ), $attempt['question_order'] ?? '' );

        if ( $max <= 0 ) {
            $max = (float) $attempt['max_score'];
        }

        $percentage = $max > 0 ? round( ( $raw / $max ) * 100, 2 ) : 0.0;

        $wpdb->update(
            $attempts,
            [
                'raw_score'  => $raw,
                'max_score'  => $max,
                'percentage' => $percentage,
            ],
            [ 'id' => $attempt_id ],
            [ '%f', '%f', '%f' ],
            [ '%d' ]
        );

        // Push the corrected score into the assessment component (CA or exam)
        // this attempt feeds, scaled to that component's max — the same step
        // GradingWorker takes right after auto-grading.
        ( new AssessmentService() )->record_attempt_score( $school_id, $attempt_id );

        EventDispatcher::action( 'educbt_attempt_regraded', [
            'school_id'  => $school_id,
            'attempt_id' => $attempt_id,
            'raw_score'  => $raw,
            'max_score'  => $max,
            'percentage' => $percentage,
        ] );

        return true;
    }

    /**
     * How much of a paper's theory is still unmarked.
     *
     * Checked before results are compiled: compiling with theory outstanding scores
     * those answers as zero and fails a class silently.
     *
     * @return array{total:int,marked:int,outstanding:int}
     */
    public function marking_progress( int $school_id, int $paper_id ): array {
        global $wpdb;

        $this->ensure_paper_rows( $school_id, $paper_id );

        $answers   = Schema::table( 'attempt_answers' );
        $attempts  = Schema::table( 'attempts' );
        $questions = $wpdb->prefix . 'educbt_questions';

        $row = (array) $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS total, SUM(CASE WHEN a.is_correct IS NOT NULL THEN 1 ELSE 0 END) AS marked
                 FROM {$answers} a
                 INNER JOIN {$attempts} at ON at.id = a.attempt_id
                 INNER JOIN {$questions} q ON q.id = a.question_id
                 WHERE a.school_id = %d AND at.paper_id = %d AND q.question_type = %s",
                $school_id,
                $paper_id,
                QuestionBankService::TYPE_THEORY
            ),
            ARRAY_A
        );

        $total  = absint( $row['total'] ?? 0 );
        $marked = absint( $row['marked'] ?? 0 );

        return [ 'total' => $total, 'marked' => $marked, 'outstanding' => max( 0, $total - $marked ) ];
    }

    /**
     * Papers with theory still to mark, for the teacher's dashboard.
     *
     * @return array<int,array<string,mixed>>
     */
    public function papers_awaiting_marking( int $school_id, int $staff_id = 0 ): array {
        global $wpdb;

        // Papers whose theory is answered on paper have no rows until someone creates them, so they would never show up as
        // outstanding. Create the blank rows for any such paper that has submissions, then count as normal.
        $sat_on_paper = (array) $wpdb->get_col(
            $wpdb->prepare(
                'SELECT DISTINCT p.id FROM ' . Schema::table( 'exam_papers' ) . ' p
                 INNER JOIN ' . Schema::table( 'attempts' ) . " at ON at.paper_id = p.id AND at.status IN ('submitted', 'graded')
                 WHERE p.school_id = %d AND p.theory_on_paper = 1",
                $school_id
            )
        );

        foreach ( $sat_on_paper as $on_paper_id ) {
            $this->ensure_paper_rows( $school_id, absint( $on_paper_id ) );
        }

        $answers   = Schema::table( 'attempt_answers' );
        $attempts  = Schema::table( 'attempts' );
        $questions = $wpdb->prefix . 'educbt_questions';
        $papers    = Schema::table( 'exam_papers' );
        $subjects  = Schema::table( 'subjects_v2' );
        $classes   = Schema::table( 'classes' );
        $assign    = Schema::table( 'staff_assignments' );

        $where  = 'a.school_id = %d AND q.question_type = %s AND a.is_correct IS NULL';
        $params = [ $school_id, QuestionBankService::TYPE_THEORY ];

        if ( $staff_id > 0 ) {
            $where   .= " AND EXISTS (SELECT 1 FROM {$assign} sa WHERE sa.staff_id = %d
                          AND sa.subject_id = p.subject_id AND sa.class_id = p.class_id AND sa.status = 'active')";
            $params[] = $staff_id;
        }

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.id, s.name AS subject_name, c.display_name AS class_name,
                        COUNT(*) AS outstanding
                 FROM {$answers} a
                 INNER JOIN {$attempts} at ON at.id = a.attempt_id
                 INNER JOIN {$papers} p ON p.id = at.paper_id
                 INNER JOIN {$questions} q ON q.id = a.question_id
                 INNER JOIN {$subjects} s ON s.id = p.subject_id
                 LEFT JOIN {$classes} c ON c.id = p.class_id
                 WHERE {$where}
                 GROUP BY p.id
                 ORDER BY p.scheduled_at DESC",
                $params
            ),
            ARRAY_A
        );
    }
}
