<?php
/**
 * Enrolled students by class, split by gender, for the dashboard chart.
 *
 * Only students who are enrolled in the CURRENT session count (an active enrolment on an active student), because the chart answers
 * "how many students do we have in each class right now". A student whose gender is blank or anything other than male/female is
 * counted as "not stated" rather than dropped, so the bars always add up to the school's real enrolment.
 */

namespace EduCBTPro\Services;

use EduCBTPro\Core\Schema;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class PopulationService {

    /** Male, female or not stated, whatever way it was typed or imported ("Male", " F ", "m", "FEMALE"). */
    public static function normalise_gender( ?string $raw ): string {
        $g = strtolower( trim( (string) $raw ) );
        if ( in_array( $g, [ 'male', 'm', 'boy' ], true ) ) {
            return 'male';
        }
        if ( in_array( $g, [ 'female', 'f', 'girl' ], true ) ) {
            return 'female';
        }

        return 'unknown';
    }

    /**
     * @param array<int,array{class_id:int|string,class_name:string,gender:?string,n:int|string}> $rows  One row per (class, gender) as stored.
     * @return array<int,array{class_id:int,name:string,male:int,female:int,unknown:int,total:int}>  In the order the classes first appear.
     */
    public static function fold( array $rows ): array {
        $out = [];
        foreach ( $rows as $r ) {
            $id = (int) $r['class_id'];
            $out[ $id ] ??= [ 'class_id' => $id, 'name' => (string) $r['class_name'], 'male' => 0, 'female' => 0, 'unknown' => 0, 'total' => 0 ];
            $k  = self::normalise_gender( $r['gender'] ?? '' );
            $n  = (int) $r['n'];
            $out[ $id ][ $k ]    += $n;
            $out[ $id ]['total'] += $n;
        }

        return array_values( $out );
    }

    /**
     * @param array<int,int>|null $only_classes null = every class (the principal's view). A list limits the chart to those classes, in the
     *                                          query itself, so a class teacher's page never carries another class's numbers. An empty list gives nothing.
     * @return array<int,array{class_id:int,name:string,male:int,female:int,unknown:int,total:int}> Classes with no students are left out, ordered by level then arm.
     */
    public function by_class( int $school_id, ?array $only_classes = null ): array {
        global $wpdb;
        $only = '';
        if ( $only_classes !== null ) {
            $ids = array_values( array_unique( array_filter( array_map( 'intval', $only_classes ), static fn( $i ) => $i > 0 ) ) );
            if ( ! $ids ) {
                return [];
            }
            $only = ' AND en.class_id IN (' . implode( ',', $ids ) . ')';
        }
        $session = ( new AcademicYearService() )->current_session( $school_id );
        $sid     = (int) ( $session['id'] ?? 0 );
        if ( $sid <= 0 ) {
            return [];
        }
        $e  = Schema::table( 'enrollments' );
        $c  = Schema::table( 'classes' );
        $l  = Schema::table( 'class_levels' );
        $st = $wpdb->prefix . 'educbt_students';

        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT c.id AS class_id, c.display_name AS class_name, s.gender AS gender, COUNT(*) AS n
               FROM {$e} en
               INNER JOIN {$st} s ON s.id = en.student_id AND s.school_id = en.school_id AND s.status = 'active'
               INNER JOIN {$c} c ON c.id = en.class_id AND c.school_id = en.school_id
               LEFT JOIN {$l} lv ON lv.id = c.level_id
              WHERE en.school_id = %d AND en.session_id = %d AND en.status = 'active'{$only}
              GROUP BY c.id, c.display_name, s.gender, lv.level_order, c.arm
              ORDER BY lv.level_order ASC, c.arm ASC, c.id ASC",
            $school_id, $sid
        ), ARRAY_A );

        return self::fold( $rows );
    }

    /** @param array<int,array{male:int,female:int,unknown:int,total:int}> $classes */
    public static function totals( array $classes ): array {
        $t = [ 'male' => 0, 'female' => 0, 'unknown' => 0, 'total' => 0 ];
        foreach ( $classes as $c ) {
            foreach ( $t as $k => $_ ) { $t[ $k ] += (int) $c[ $k ]; }
        }

        return $t;
    }
}
