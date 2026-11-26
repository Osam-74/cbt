<?php
/**
 * READ-ONLY. For each class, shows who the class teacher is, whether that assignment is active, whether the class's lesson
 * timetable is published, and how many lessons it holds. Changes nothing.
 *
 * Run: wp eval-file tools/audit-class-timetable-access.php [school_id]
 *
 * Why: a class teacher who opens Calendar > Class Timetable and reads "This class's timetable has not been published yet"
 * is being treated as a viewer. That happens when (1) they are a subject teacher of that class, not its class teacher,
 * (2) their class-teacher assignment is not active, or (3) the timetable truly has not been published. This tells you which.
 */
global $wpdb;

$P    = $wpdb->prefix . 'educbt_';
$only = isset( $args[0] ) && ctype_digit( (string) $args[0] ) ? (int) $args[0] : 0;
$sch  = $only > 0 ? $wpdb->prepare( 'AND c.school_id = %d', $only ) : '';

// The same session the timetable page uses: the current one, else the most recent.
$ses = [];
foreach ( (array) $wpdb->get_col( "SELECT DISTINCT school_id FROM {$P}academic_sessions" ) as $sid ) {
    $ses[ (int) $sid ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$P}academic_sessions WHERE school_id = %d ORDER BY is_current DESC, id DESC LIMIT 1", (int) $sid ) );
}

$classes = (array) $wpdb->get_results( "SELECT c.id, c.school_id, c.display_name FROM {$P}classes c WHERE c.status = 'active' $sch ORDER BY c.school_id, c.display_name", ARRAY_A );

$no_ct = 0; $inactive = 0; $unpub = 0; $ok = 0;
echo sprintf( "%-6s %-18s %-26s %-10s %-12s %s\n", 'class', 'name', 'class teacher', 'assignment', 'timetable', 'lessons' );

foreach ( $classes as $c ) {
    $sid = (int) $c['school_id']; $session = $ses[ $sid ] ?? 0;
    $ct  = (array) $wpdb->get_results( $wpdb->prepare(
        "SELECT sa.status, TRIM(CONCAT(st.first_name,' ',st.last_name)) AS name, st.wp_user_id
         FROM {$P}staff_assignments sa LEFT JOIN {$P}staff st ON st.id = sa.staff_id
         WHERE sa.school_id = %d AND sa.class_id = %d AND sa.assignment_type = 'class_teacher'", $sid, (int) $c['id'] ), ARRAY_A );
    $pub = $session ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$P}timetable_publication WHERE school_id = %d AND session_id = %d AND class_id = %d AND published_at IS NOT NULL", $sid, $session, (int) $c['id'] ) ) : 0;
    $les = $session ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$P}timetable_lessons WHERE school_id = %d AND session_id = %d AND class_id = %d", $sid, $session, (int) $c['id'] ) ) : 0;

    if ( ! $ct ) { $who = '(none assigned)'; $state = '-'; $no_ct++; }
    else {
        $active = array_filter( $ct, static fn( $r ) => $r['status'] === 'active' );
        $who    = implode( ', ', array_unique( array_map( static fn( $r ) => $r['name'] ?: 'unknown', $ct ) ) );
        $state  = $active ? 'active' : 'NOT ACTIVE';
        if ( ! $active ) { $inactive++; }
    }
    if ( $ct && $state === 'active' ) { if ( $pub ) { $ok++; } else { $unpub++; } }

    echo sprintf( "%-6d %-18s %-26s %-10s %-12s %d\n", $c['id'], mb_strimwidth( (string) $c['display_name'], 0, 18, '' ), mb_strimwidth( $who, 0, 26, '' ), $state, $pub ? 'published' : 'NOT published', $les );
}

echo sprintf( "\nSUMMARY: %d class(es). %d with no class teacher; %d whose class-teacher assignment is NOT active; %d active and unpublished; %d active and published.\n", count( $classes ), $no_ct, $inactive, $unpub, $ok );
echo "A class with no active class teacher cannot edit or publish its timetable. Nothing was changed.\n";
