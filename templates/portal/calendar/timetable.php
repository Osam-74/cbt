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
    } elseif ( $act === 'schedule' && wp_verify_nonce( $nonce, 'educbt_tt_period' ) ) {
        $rows_in = [];
        foreach ( (array) ( $post['row'] ?? [] ) as $r ) {
            $rows_in[] = [ 'id' => absint( $r['id'] ?? 0 ), 'name' => wp_unslash( (string) ( $r['name'] ?? '' ) ), 'minutes' => (int) ( $r['minutes'] ?? 0 ), 'is_break' => ! empty( $r['is_break'] ) ];
        }
        $res = $tt->save_schedule( $school_id, wp_unslash( (string) ( $post['day_start'] ?? '' ) ), $rows_in );
        if ( ! empty( $res['errors'] ) ) { $res['error'] = implode( ' ', $res['errors'] ); }
    } elseif ( $act === 'typical_day' && wp_verify_nonce( $nonce, 'educbt_tt_period' ) ) {
        $res = $tt->apply_typical_day( $school_id, wp_unslash( $post ) );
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
$viewer_is_staff = ( $cal->viewer( $school_id, $user_id )['staff'] ?? false ) === true;

$sched_rows  = $tt->schedule_rows( $school_id );
$day_start   = $periods ? substr( (string) $periods[0]['start_time'], 0, 5 ) : '08:15';
if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && ( $post['tt_action'] ?? '' ) === 'schedule' && ! empty( $errors ) ) {
    $sched_rows = [];
    foreach ( (array) ( $post['row'] ?? [] ) as $r ) { $sched_rows[] = [ 'id' => absint( $r['id'] ?? 0 ), 'name' => (string) wp_unslash( $r['name'] ?? '' ), 'minutes' => (int) ( $r['minutes'] ?? 0 ), 'is_break' => ! empty( $r['is_break'] ) ? 1 : 0 ]; }
    $day_start = (string) wp_unslash( $post['day_start'] ?? $day_start );
}
$tt_nonce = wp_create_nonce( \EduCBTPro\Frontend\TimetableAjax::NONCE );
$tt_boot  = $class_id ? \EduCBTPro\Frontend\TimetableAjax::snapshot( $school_id, $user_id, $class_id ) : [ 'ok' => false ];

$educbt_title = 'Class Timetable';
$educbt_body  = static function () use ( $notice, $errors, $session_id, $classes, $class_id, $label, $can_edit, $manage_all, $periods, $slot, $published, $subjects, $staff, $days, $hidden, $viewer_is_staff, $tt_nonce, $tt_boot, $sched_rows, $day_start ): void {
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
            <p class="educbt-muted">This class's timetable has not been published yet.<?php echo $viewer_is_staff ? ' Only the class teacher of this class can publish it, and only while that assignment is active. If you are the class teacher, ask the school office to check your assignment under Staff.' : ''; ?></p>
        <?php elseif ( empty( $periods ) ) : ?>
            <p class="educbt-muted">The school's periods have not been set up yet.<?php echo $manage_all ? ' Add them below.' : ''; ?></p>
        <?php else : ?>
        <div class="tt-live" id="tt-live" data-class="<?php echo esc_attr( (string) $class_id ); ?>" data-edit="<?php echo $can_edit ? '1' : '0'; ?>"
             data-nonce="<?php echo esc_attr( $tt_nonce ); ?>" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
             data-version="<?php echo esc_attr( (string) ( $tt_boot['version'] ?? '' ) ); ?>">
        <div class="tt-scroll"><table class="tt-board" aria-label="<?php echo esc_attr( $label . ' timetable' ); ?>">
            <thead><tr>
                <th class="tt-corner" scope="col">Day</th>
                <?php foreach ( $periods as $p ) : $brk = (int) $p['is_break'] === 1; ?>
                    <th scope="col" class="<?php echo $brk ? 'tt-brk' : ''; ?>">
                        <span class="tt-pname"><?php echo esc_html( (string) $p['name'] ); ?></span>
                        <span class="tt-ptime"><?php echo esc_html( substr( (string) $p['start_time'], 0, 5 ) . ' - ' . substr( (string) $p['end_time'], 0, 5 ) ); ?></span>
                    </th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ( $days as $d ) : ?>
                <tr data-day="<?php echo esc_attr( (string) $d ); ?>">
                    <th scope="row" class="tt-day"><?php echo esc_html( $wd[ $d ] ); ?></th>
                    <?php foreach ( $periods as $p ) :
                        $brk = (int) $p['is_break'] === 1; $l = $slot[ $d ][ (int) $p['id'] ] ?? null; ?>
                        <?php if ( $brk ) : ?>
                            <td class="tt-brk" aria-label="<?php echo esc_attr( (string) $p['name'] ); ?>"><span><?php echo esc_html( (string) $p['name'] ); ?></span></td>
                        <?php else : ?>
                            <td class="tt-cell <?php echo $l ? 'has-lesson' : ''; ?>" data-day="<?php echo esc_attr( (string) $d ); ?>" data-period="<?php echo esc_attr( (string) $p['id'] ); ?>"
                                <?php if ( $can_edit ) : ?>tabindex="0" role="button" aria-label="<?php echo esc_attr( $wd[ $d ] . ', ' . $p['name'] . ': ' . ( $l ? $l['subject_name'] : 'empty. Select to add a lesson' ) ); ?>"<?php endif; ?>>
                                <?php if ( $l ) : ?>
                                    <span class="tt-lesson"><?php echo esc_html( (string) $l['subject_name'] ); ?></span>
                                    <span class="tt-sub"><?php echo esc_html( trim( (string) $l['teacher_name'] . ( $l['room'] !== '' ? ' · ' . $l['room'] : '' ) ) ); ?></span>
                                <?php elseif ( $can_edit ) : ?><span class="tt-add">+</span><?php endif; ?>
                            </td>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>

        <?php if ( $can_edit ) : ?>
        <div class="tt-editor cal-noprint" id="tt-editor" hidden>
            <div class="cal-panel__head"><h3 id="tt-editor-title">Lesson</h3><button type="button" class="educbt-btn" id="tt-editor-close">Close</button></div>
            <form class="educbt-form cal-form" id="tt-editor-form" autocomplete="off">
                <label><span>Subject</span>
                    <select name="subject_id" required><option value="">Choose a subject</option>
                        <?php foreach ( $subjects as $sb ) : ?><option value="<?php echo esc_attr( (string) $sb['id'] ); ?>"><?php echo esc_html( (string) $sb['name'] ); ?></option><?php endforeach; ?>
                    </select></label>
                <label><span>Teacher</span>
                    <select name="staff_id"><option value="0">No teacher</option>
                        <?php foreach ( $staff as $st ) : ?><option value="<?php echo esc_attr( (string) $st['id'] ); ?>"><?php echo esc_html( (string) $st['name'] ); ?></option><?php endforeach; ?>
                    </select></label>
                <label class="full"><span>Room (optional)</span><input type="text" name="room" maxlength="60" placeholder="e.g. Room 4"></label>
                <div class="full tt-msg" id="tt-msg" role="status" aria-live="polite"></div>
                <div class="full cal-actions">
                    <button type="submit" class="educbt-btn educbt-btn--primary" id="tt-save">Save lesson</button>
                    <button type="button" class="educbt-btn" id="tt-clear" style="color:#c44;border-color:#e0c4c4" hidden>Clear this lesson</button>
                </div>
            </form>
        </div>
        <?php endif; ?>
        <p class="educbt-muted cal-noprint tt-foot"><span class="tt-dot" id="tt-dot"></span><span id="tt-status"><?php echo $can_edit ? 'Select a box to add or change a lesson. Changes show straight away.' : 'This timetable updates by itself when it changes.'; ?></span></p>
        </div>
        <?php endif; ?>
    </section>

    <?php if ( $manage_all ) : ?>
    <details class="educbt-card cal-noprint" <?php echo empty( $periods ) ? 'open' : ''; ?>>
        <summary style="cursor:pointer;font-weight:600">School periods and breaks</summary>

        <?php if ( empty( $periods ) ) : ?>
        <div class="tt-preset">
            <form method="post" class="educbt-form cal-form">
                <?php wp_nonce_field( 'educbt_tt_period' ); ?><input type="hidden" name="tt_action" value="typical_day">
                <label><span>School starts</span><input type="time" name="day_start" value="08:15"></label>
                <label><span>Minutes per period</span><input type="number" name="period_minutes" min="20" max="90" value="40"></label>
                <label><span>Short break (minutes)</span><input type="number" name="short_break" min="5" max="60" value="15"></label>
                <label><span>Long break (minutes)</span><input type="number" name="long_break" min="5" max="90" value="30"></label>
                <label><span>Number of periods</span><input type="number" name="period_count" min="2" max="12" value="8"></label>
                <div class="full cal-actions"><button class="educbt-btn educbt-btn--primary" type="submit">Create this school day</button></div>
            </form>
        </div>
        <?php else : ?>
        <p class="educbt-muted" style="margin:10px 0 0">Set how long each period and break lasts. Times are worked out from the top, so adding a period before a break, or changing a length, moves everything after it. Lessons stay on their period.</p>
        <?php endif; ?>

        <form method="post" class="tt-sched" id="tt-sched" data-count="<?php echo esc_attr( (string) count( $sched_rows ) ); ?>">
            <?php wp_nonce_field( 'educbt_tt_period' ); ?><input type="hidden" name="tt_action" value="schedule">
            <div class="tt-sched__start">
                <label><span>The school day starts at</span><input type="time" name="day_start" id="tt-day-start" value="<?php echo esc_attr( $day_start ); ?>" required></label>
            </div>
            <ol class="tt-rows" id="tt-rows">
            <?php foreach ( $sched_rows as $i => $r ) : ?>
                <li class="tt-row <?php echo $r['is_break'] ? 'is-break' : ''; ?>">
                    <input type="hidden" name="row[<?php echo esc_attr( (string) $i ); ?>][id]" value="<?php echo esc_attr( (string) $r['id'] ); ?>" data-f="id">
                    <span class="tt-row__time" data-time>--:--</span>
                    <input type="text" name="row[<?php echo esc_attr( (string) $i ); ?>][name]" value="<?php echo esc_attr( (string) $r['name'] ); ?>" maxlength="60" required aria-label="Name" data-f="name">
                    <span class="tt-row__len"><input type="number" name="row[<?php echo esc_attr( (string) $i ); ?>][minutes]" value="<?php echo esc_attr( (string) $r['minutes'] ); ?>" min="1" max="240" required aria-label="Minutes" data-f="minutes"><em>min</em></span>
                    <label class="tt-row__brk"><input type="checkbox" name="row[<?php echo esc_attr( (string) $i ); ?>][is_break]" value="1" <?php checked( (int) $r['is_break'], 1 ); ?> data-f="is_break"> <span>Break</span></label>
                    <span class="tt-row__tools"><button type="button" data-act="up" aria-label="Move up">&uarr;</button><button type="button" data-act="down" aria-label="Move down">&darr;</button><button type="button" data-act="remove" aria-label="Remove" class="is-danger">&times;</button></span>
                </li>
            <?php endforeach; ?>
            </ol>
            <div class="tt-sched__add">
                <button type="button" class="educbt-btn" id="tt-add-period">+ Add a period</button>
                <button type="button" class="educbt-btn" id="tt-add-break">+ Add a break</button>
                <span class="educbt-muted" id="tt-sched-end"></span>
            </div>
            <p class="educbt-muted" style="margin:10px 0 0;font-size:12.5px">Use the arrows to move a row. To put a period before a break, add a period, then move it up above the break.</p>
            <div class="cal-actions" style="margin-top:12px"><button class="educbt-btn educbt-btn--primary" type="submit">Save the school day</button></div>
        </form>
    </details>
    <?php endif; ?>
    <?php
};

require EDUCBT_PRO_PATH . 'templates/portal/shell.php';
