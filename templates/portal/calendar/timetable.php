<?php
/**
 * Class Timetable.
 *
 * A week grid per class: periods down, weekdays across. A class teacher edits the timetable of their own class and
 * no other; the school office edits any class and the bell schedule. Students and parents see their own class's
 * timetable once its teacher has published it. Every write checks a nonce here, and TimetableService checks who may
 * edit which class again on the server, against the database, never against the posted class id.
 *
 * @var array<string,mixed> $educbt
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

use EduCBTPro\Core\Schema;
use EduCBTPro\Services\CalendarService;
use EduCBTPro\Services\ClassTimetableService as T;

$school_id  = (int) $educbt['school_id'];
$user_id    = get_current_user_id();
$tt         = new T();
$cal        = new CalendarService();
$session_id = $cal->current_session_id( $school_id );
$classes    = $tt->classes_for_viewer( $school_id, $user_id );
$manage_all = T::can_manage_all();
$post       = $_POST ?? [];
$errors     = [];
$notice     = '';

// The class shown. One the person cannot see is never shown, whatever the address says.
$class_id = absint( $_GET['class'] ?? $post['class_id'] ?? 0 );
$ids      = array_column( $classes, 'id' );
if ( ! in_array( $class_id, $ids, true ) ) { $class_id = (int) ( $ids[0] ?? 0 ); }
$can_edit = false;
$label    = '';
foreach ( $classes as $c ) { if ( $c['id'] === $class_id ) { $can_edit = (bool) $c['edit']; $label = $c['name']; } }

if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && $session_id ) {
    $act   = sanitize_key( (string) ( $post['tt_action'] ?? '' ) );
    $nonce = (string) ( $post['_wpnonce'] ?? '' );
    $res   = null;

    if ( $act === 'lesson' && wp_verify_nonce( $nonce, 'educbt_tt_lesson' ) ) {
        if ( ( $post['clear'] ?? '' ) !== '' ) {
            $res = $tt->clear_lesson( $school_id, $user_id, absint( $post['lesson_id'] ?? 0 ) );
        } else {
            $res = $tt->set_lesson( $school_id, $session_id, $user_id, absint( $post['class_id'] ?? 0 ), absint( $post['weekday'] ?? 0 ), absint( $post['period_id'] ?? 0 ), absint( $post['subject_id'] ?? 0 ), absint( $post['staff_id'] ?? 0 ), (string) wp_unslash( $post['room'] ?? '' ) );
        }
    } elseif ( $act === 'publish' && wp_verify_nonce( $nonce, 'educbt_tt_publish' ) ) {
        $res = $tt->set_published( $school_id, $session_id, $user_id, absint( $post['class_id'] ?? 0 ), ! empty( $post['publish'] ) );
    } elseif ( $act === 'period' && wp_verify_nonce( $nonce, 'educbt_tt_period' ) ) {
        $res = $tt->save_period( $school_id, absint( $post['period_id'] ?? 0 ), wp_unslash( $post ) );
        if ( ! empty( $res['errors'] ) ) { $res['error'] = implode( ' ', $res['errors'] ); }
    } elseif ( $act === 'period_delete' && wp_verify_nonce( $nonce, 'educbt_tt_period' ) ) {
        $res = $tt->delete_period( $school_id, absint( $post['period_id'] ?? 0 ) );
    } else {
        $errors[] = 'This page expired. Reload it and try again.';
    }

    if ( $res !== null ) {
        if ( ! empty( $res['success'] ) ) { $notice = 'Saved.'; } else { $errors[] = (string) ( $res['error'] ?? 'Could not save.' ); }
    }
}

global $wpdb;
$periods   = $tt->periods( $school_id );
$lessons   = ( $class_id && $session_id ) ? $tt->lessons_for_class( $school_id, $session_id, $class_id ) : [];
$published = $class_id ? $tt->is_published( $school_id, $session_id, $class_id ) : false;
$slot      = [];
foreach ( $lessons as $l ) { $slot[ (int) $l['weekday'] ][ (int) $l['period_id'] ] = $l; }
$subjects = $can_edit ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, name FROM ' . Schema::table( 'subjects_v2' ) . " WHERE school_id = %d AND status = 'active' ORDER BY name", $school_id ), ARRAY_A ) : [];
$staff    = $can_edit ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, TRIM(CONCAT(first_name, CHAR(32), last_name)) AS name FROM ' . Schema::table( 'staff' ) . " WHERE school_id = %d AND status = 'active' ORDER BY first_name", $school_id ), ARRAY_A ) : [];
$days     = [ 1, 2, 3, 4, 5 ];
foreach ( $lessons as $l ) { if ( (int) $l['weekday'] > 5 ) { $days = [ 1, 2, 3, 4, 5, 6, 7 ]; break; } }
// Students and parents see nothing for a class until its teacher publishes it.
$hidden = ! $can_edit && ! $manage_all && ! $published;

$educbt_title = 'Class Timetable';
$educbt_body  = static function () use ( $notice, $errors, $session_id, $classes, $class_id, $label, $can_edit, $manage_all, $periods, $slot, $published, $subjects, $staff, $days, $hidden ): void {
    $wd = T::WEEKDAYS;
    ?>
    <?php if ( $notice !== '' ) : ?><div class="educbt-card" role="status"><p><?php echo esc_html( $notice ); ?></p></div><?php endif; ?>
    <?php foreach ( $errors as $e ) : ?><div class="educbt-card" role="alert"><p style="color:#a33"><?php echo esc_html( $e ); ?></p></div><?php endforeach; ?>

    <?php if ( ! $session_id ) : ?>
        <div class="educbt-card"><p class="educbt-muted">No academic session has been set up yet.</p></div>
        <?php return; ?>
    <?php endif; ?>
    <?php if ( empty( $classes ) ) : ?>
        <div class="educbt-card"><p class="educbt-muted">There is no class timetable for you to see yet.</p></div>
        <?php return; ?>
    <?php endif; ?>

    <section class="educbt-card">
        <div class="cal-bar cal-noprint">
            <?php if ( count( $classes ) > 1 ) : ?>
                <form method="get"><select name="class" class="educbt-input" onchange="this.form.submit()">
                    <?php foreach ( $classes as $c ) : ?><option value="<?php echo esc_attr( (string) $c['id'] ); ?>" <?php selected( $c['id'], $class_id ); ?>><?php echo esc_html( $c['name'] ); ?></option><?php endforeach; ?>
                </select></form>
            <?php else : ?>
                <strong><?php echo esc_html( $label ); ?></strong>
            <?php endif; ?>

            <?php if ( $can_edit ) : ?>
                <span class="educbt-pill <?php echo $published ? '' : 'educbt-pill--draft'; ?>"><?php echo $published ? 'Published' : 'Draft'; ?></span>
                <form method="post" style="margin-left:auto">
                    <?php wp_nonce_field( 'educbt_tt_publish' ); ?>
                    <input type="hidden" name="tt_action" value="publish"><input type="hidden" name="class_id" value="<?php echo esc_attr( (string) $class_id ); ?>">
                    <?php if ( $published ) : ?>
                        <button class="educbt-btn" name="publish" value="0">Withdraw</button>
                    <?php else : ?>
                        <button class="educbt-btn educbt-btn--primary" name="publish" value="1" onclick="return confirm('Publish this timetable so students and parents can see it?')">Publish</button>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
            <button class="educbt-btn" onclick="window.print()">Print</button>
        </div>

        <?php if ( $hidden ) : ?>
            <p class="educbt-muted">This class's timetable has not been published yet.</p>
        <?php elseif ( empty( $periods ) ) : ?>
            <p class="educbt-muted">The school's periods have not been set up yet.<?php echo $manage_all ? ' Add them below.' : ''; ?></p>
        <?php else : ?>
        <div class="tt-scroll"><table class="tt-grid">
            <thead><tr><th>Period</th><?php foreach ( $days as $d ) : ?><th><?php echo esc_html( $wd[ $d ] ); ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ( $periods as $p ) : ?>
                <tr>
                    <th><?php echo esc_html( (string) $p['name'] ); ?><br><span class="educbt-muted" style="font-weight:400"><?php echo esc_html( substr( (string) $p['start_time'], 0, 5 ) . ' to ' . substr( (string) $p['end_time'], 0, 5 ) ); ?></span></th>
                    <?php if ( (int) $p['is_break'] === 1 ) : ?>
                        <td class="is-break" colspan="<?php echo esc_attr( (string) count( $days ) ); ?>"><?php echo esc_html( (string) $p['name'] ); ?></td>
                    <?php else : foreach ( $days as $d ) : $l = $slot[ $d ][ (int) $p['id'] ] ?? null; ?>
                        <td>
                            <?php if ( $l ) : ?>
                                <div class="tt-lesson"><?php echo esc_html( (string) $l['subject_name'] ); ?></div>
                                <div class="educbt-muted"><?php echo esc_html( trim( (string) $l['teacher_name'] . ( $l['room'] !== '' ? ' · ' . $l['room'] : '' ) ) ); ?></div>
                            <?php endif; ?>
                            <?php if ( $can_edit ) : ?>
                            <details class="cal-noprint" style="margin-top:4px">
                                <summary style="cursor:pointer;font-size:12px;color:#2f7a52"><?php echo $l ? 'Change' : 'Add'; ?></summary>
                                <form method="post" style="display:flex;flex-direction:column;gap:4px;margin-top:6px">
                                    <?php wp_nonce_field( 'educbt_tt_lesson' ); ?>
                                    <input type="hidden" name="tt_action" value="lesson">
                                    <input type="hidden" name="class_id" value="<?php echo esc_attr( (string) $class_id ); ?>">
                                    <input type="hidden" name="weekday" value="<?php echo esc_attr( (string) $d ); ?>">
                                    <input type="hidden" name="period_id" value="<?php echo esc_attr( (string) $p['id'] ); ?>">
                                    <?php if ( $l ) : ?><input type="hidden" name="lesson_id" value="<?php echo esc_attr( (string) $l['id'] ); ?>"><?php endif; ?>
                                    <select name="subject_id" class="educbt-input" required>
                                        <option value="">Subject</option>
                                        <?php foreach ( $subjects as $s ) : ?><option value="<?php echo esc_attr( (string) $s['id'] ); ?>" <?php selected( $l ? (int) $l['subject_id'] : 0, (int) $s['id'] ); ?>><?php echo esc_html( (string) $s['name'] ); ?></option><?php endforeach; ?>
                                    </select>
                                    <select name="staff_id" class="educbt-input">
                                        <option value="0">No teacher</option>
                                        <?php foreach ( $staff as $s ) : ?><option value="<?php echo esc_attr( (string) $s['id'] ); ?>" <?php selected( $l ? (int) $l['staff_id'] : 0, (int) $s['id'] ); ?>><?php echo esc_html( (string) $s['name'] ); ?></option><?php endforeach; ?>
                                    </select>
                                    <input name="room" class="educbt-input" maxlength="60" placeholder="Room" value="<?php echo esc_attr( $l ? (string) $l['room'] : '' ); ?>">
                                    <div style="display:flex;gap:4px">
                                        <button class="educbt-btn educbt-btn--primary" style="padding:3px 10px;font-size:12px">Save</button>
                                        <?php if ( $l ) : ?><button class="educbt-btn" name="clear" value="1" style="padding:3px 10px;font-size:12px;color:#c44" onclick="return confirm('Clear this lesson?')">Clear</button><?php endif; ?>
                                    </div>
                                </form>
                            </details>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </section>

    <?php if ( $manage_all ) : ?>
    <details class="educbt-card cal-noprint" <?php echo empty( $periods ) ? 'open' : ''; ?>>
        <summary style="cursor:pointer;font-weight:600">School periods and breaks</summary>
        <?php if ( ! empty( $periods ) ) : ?>
        <table class="educbt-table" style="margin-top:10px">
            <thead><tr><th>#</th><th>Name</th><th>From</th><th>To</th><th>Break</th><th></th></tr></thead>
            <tbody>
            <?php foreach ( $periods as $p ) : ?>
                <tr>
                    <td><?php echo esc_html( (string) $p['position'] ); ?></td><td><?php echo esc_html( (string) $p['name'] ); ?></td>
                    <td><?php echo esc_html( substr( (string) $p['start_time'], 0, 5 ) ); ?></td><td><?php echo esc_html( substr( (string) $p['end_time'], 0, 5 ) ); ?></td>
                    <td><?php echo (int) $p['is_break'] ? 'Yes' : ''; ?></td>
                    <td><form method="post"><?php wp_nonce_field( 'educbt_tt_period' ); ?><input type="hidden" name="tt_action" value="period_delete"><input type="hidden" name="period_id" value="<?php echo esc_attr( (string) $p['id'] ); ?>"><button class="educbt-btn" style="padding:3px 10px;font-size:12px;color:#c44" onclick="return confirm('Remove this period?')">Remove</button></form></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        <form method="post" class="cal-form" style="margin-top:12px">
            <?php wp_nonce_field( 'educbt_tt_period' ); ?><input type="hidden" name="tt_action" value="period">
            <label>Name <input class="educbt-input" name="name" maxlength="60" required placeholder="Period 1"></label>
            <label>Position <input class="educbt-input" type="number" name="position" min="1" max="30" required value="<?php echo esc_attr( (string) ( count( $periods ) + 1 ) ); ?>"></label>
            <label>From <input class="educbt-input" type="time" name="start_time" required></label>
            <label>To <input class="educbt-input" type="time" name="end_time" required></label>
            <label class="full" style="flex-direction:row;align-items:center;gap:8px"><input type="checkbox" name="is_break" value="1"> This is a break (no lessons can be placed in it)</label>
            <div class="full"><button class="educbt-btn educbt-btn--primary">Add period</button></div>
        </form>
    </details>
    <?php endif; ?>
    <?php
};

require EDUCBT_PRO_PATH . 'templates/portal/shell.php';
