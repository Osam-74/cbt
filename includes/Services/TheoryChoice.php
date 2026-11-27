<?php
/**
 * The teacher decides how many theory questions each student answers, and which ones every student must get.
 *
 * This class holds only the rules, with no database and no WordPress calls, so the same decisions can be tested
 * on their own and then relied on by the code that saves a set, builds a paper and draws a student's questions.
 *
 *   answer_count  0 means "every student gets every theory question" (what the plugin always did, and what every
 *                 existing set and paper still means). A number N above 0 means each student gets N.
 *   compulsory    a question the teacher ticked: every student gets it, whatever the draw.
 *
 * Compulsory always wins. If a teacher ticks more questions than the number each student answers, every student
 * still gets all of the ticked ones, and the teacher is told so at hand-in rather than having a tick ignored.
 *
 * @package EduCBTPro
 */

declare( strict_types=1 );

namespace EduCBTPro\Services;

use EduCBTPro\Core\Schema;

defined( 'ABSPATH' ) || exit;

final class TheoryChoice {

    /**
     * What a teacher typed for "how many does each student answer", as a safe whole number.
     * Blank, negative or nonsense means 0, which means "all".
     */
    public static function normalise_answer_count( $raw ): int {
        if ( is_string( $raw ) ) {
            $raw = trim( $raw );
            if ( $raw === '' || ! preg_match( '/^\d+$/', $raw ) ) {
                return 0;
            }
        }

        if ( ! is_numeric( $raw ) ) {
            return 0;
        }

        $n = (int) $raw;

        return $n > 0 ? min( $n, 1000 ) : 0;
    }

    /**
     * Whether a set may be handed in with this choice. Returns a plain-words problem, or '' when it is fine.
     *
     * @param int $answer_count   what the teacher chose (0 = all)
     * @param int $written        how many whole theory questions the set holds
     * @param int $compulsory     how many of them are ticked compulsory
     */
    public static function problem( int $answer_count, int $written, int $compulsory ): string {
        if ( $answer_count <= 0 ) {
            return '';
        }

        if ( $answer_count > $written ) {
            return sprintf(
                'You chose that each student answers %d theory question%s, but only %d %s written. Write more questions, or lower the number.',
                $answer_count,
                $answer_count === 1 ? '' : 's',
                $written,
                $written === 1 ? 'is' : 'are'
            );
        }

        return '';
    }

    /**
     * A note (not a refusal) the teacher should see when the ticks outnumber the answers each student gives.
     */
    public static function notice( int $answer_count, int $compulsory ): string {
        if ( $answer_count > 0 && $compulsory > $answer_count ) {
            return sprintf(
                '%d questions are ticked compulsory but each student answers %d. Every student will get all %d compulsory questions, so they will answer %d.',
                $compulsory,
                $answer_count,
                $compulsory,
                $compulsory
            );
        }

        return '';
    }

    /**
     * How many theory questions one student receives.
     *
     * @param int $answer_count the paper's number (0 = all)
     * @param int $available    whole theory questions on the paper
     * @param int $compulsory   how many of them are compulsory
     */
    public static function per_student( int $answer_count, int $available, int $compulsory ): int {
        if ( $answer_count <= 0 || $answer_count >= $available ) {
            return $available;
        }

        return max( $answer_count, min( $compulsory, $available ) );
    }

    /**
     * Pick one student's theory questions, keeping the teacher's order.
     *
     * Every compulsory question is always included. The remaining places are filled by a random draw from the others,
     * and the result is put back in the order the teacher wrote them, so a student reads them in the written order
     * (theory is never shuffled) with only the chosen ones present.
     *
     * @param array<int,array{id:int|string,is_compulsory?:int|string|bool}> $rows  whole theory questions, in authored order
     * @param int                                                              $answer_count 0 = all
     * @param callable|null                                                    $shuffle      test hook: receives and returns an array of ids
     * @return int[] question ids in authored order
     */
    public static function draw( array $rows, int $answer_count, ?callable $shuffle = null ): array {
        $ids = [];
        foreach ( $rows as $row ) {
            $ids[] = (int) $row['id'];
        }

        $total = count( $ids );
        $take  = self::per_student( $answer_count, $total, self::count_compulsory( $rows ) );

        if ( $take >= $total ) {
            return $ids;
        }

        $must  = [];
        $other = [];
        foreach ( $rows as $row ) {
            if ( ! empty( $row['is_compulsory'] ) ) {
                $must[ (int) $row['id'] ] = true;
            } else {
                $other[] = (int) $row['id'];
            }
        }

        $need   = $take - count( $must );
        $chosen = $must;

        if ( $need > 0 && ! empty( $other ) ) {
            $shuffled = $shuffle ? (array) $shuffle( $other ) : self::shuffled( $other );
            foreach ( array_slice( $shuffled, 0, $need ) as $id ) {
                $chosen[ (int) $id ] = true;
            }
        }

        return array_values( array_filter( $ids, static fn( int $id ): bool => isset( $chosen[ $id ] ) ) );
    }

    /**
     * The extra condition that limits a student's achievable marks to the questions that student was dealt.
     *
     * Returns '' for every paper that does not use a chosen number (theory_answer_count 0), so every paper that exists
     * today is totalled by exactly the same SQL as before. When a number was chosen, a student is charged only for the
     * questions in their own stored order, never for a theory question they were not given.
     *
     * @param int|string $theory_answer_count the paper's number
     * @param mixed      $question_order      the attempt's stored question_order (JSON text or array)
     * @param string     $column              the question id column to restrict, e.g. "pq.question_id"
     */
    public static function dealt_restriction( $theory_answer_count, $question_order, string $column ): string {
        if ( (int) $theory_answer_count <= 0 ) {
            return '';
        }

        $order = is_array( $question_order ) ? $question_order : json_decode( (string) $question_order, true );

        if ( ! is_array( $order ) || ! $order ) {
            return '';
        }

        $ids = array_values( array_unique( array_filter( array_map( 'intval', $order ) ) ) );

        if ( ! $ids ) {
            return '';
        }

        return ' AND ' . $column . ' IN (' . implode( ',', $ids ) . ')';
    }

    /**
     * The marks a student could have earned: the questions THEY were dealt, not every question in the paper's pool.
     *
     * A paper's pool is usually bigger than what one student receives (a pool of 90 objective questions dealt 30 each,
     * or a theory pool of which each student answers some). The pool total used to be the denominator, so a student
     * who answered 13 of the 30 they were given was scored 13 / 136.
     *
     * Each question in the student's own stored order counts once. A theory question with parts (a, b, c) counts as the
     * sum of its parts, unless the teacher switched on "one mark for the whole question" (questions.parent_graded). Then the
     * question counts as that single mark (say 10 for the main question and all five parts together) and its parts are not
     * added. It is a switch and not a guess from the number: a main question nobody gave marks takes the set's default
     * (usually 1), and treating that as the whole mark would shrink the question. Every question that exists has the switch
     * off, so its total is exactly what it was. An attempt with no stored order (very old rows) has no way to say what it was
     * dealt, so it falls back to the whole paper, exactly as before.
     *
     * @param mixed $question_order the attempt's stored question_order (JSON text or array)
     */
    public static function achievable_marks( int $paper_id, $question_order ): float {
        global $wpdb;

        $order = is_array( $question_order ) ? $question_order : json_decode( (string) $question_order, true );
        $ids   = is_array( $order ) ? array_values( array_unique( array_filter( array_map( 'intval', $order ) ) ) ) : [];

        $paper_questions = Schema::table( 'paper_questions' );
        $questions_t     = $wpdb->prefix . 'educbt_questions';
        $restrict        = $ids ? ' AND pq.question_id IN (' . implode( ',', $ids ) . ')' : '';

        return (float) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COALESCE(SUM(
                    CASE
                        WHEN pq_q.parent_graded = 1 THEN COALESCE(pq.marks, 0)
                        WHEN children.total > 0 THEN children.total
                        ELSE pq.marks
                    END
                ), 0)
                 FROM {$paper_questions} pq
                 INNER JOIN {$questions_t} pq_q ON pq_q.id = pq.question_id
                 LEFT JOIN (
                     SELECT parent_id, SUM(marks) AS total
                     FROM {$questions_t}
                     WHERE parent_id IS NOT NULL AND parent_id > 0
                     GROUP BY parent_id
                 ) children ON children.parent_id = pq.question_id
                 WHERE pq.paper_id = %d" . $restrict,
                $paper_id
            )
        );
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     */
    public static function count_compulsory( array $rows ): int {
        $n = 0;
        foreach ( $rows as $row ) {
            if ( ! empty( $row['is_compulsory'] ) ) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * @param int[] $ids
     * @return int[]
     */
    private static function shuffled( array $ids ): array {
        $ids = array_values( $ids );
        for ( $i = count( $ids ) - 1; $i > 0; $i-- ) {
            $j = function_exists( 'wp_rand' ) ? wp_rand( 0, $i ) : random_int( 0, $i );
            [ $ids[ $i ], $ids[ $j ] ] = [ $ids[ $j ], $ids[ $i ] ];
        }

        return $ids;
    }
}
