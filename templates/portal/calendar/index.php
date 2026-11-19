<?php
/**
 * Academic Calendar.
 *
 * Everyone signed in to the school sees the calendar once it is published, filtered to what is meant for them.
 * Terms and examinations are read live from where they are kept, so a moved exam is already moved here. People
 * who run the school's year (CalendarService::can_manage) also add, edit and cancel events and publish the calendar.
 * Every write checks a nonce here and the permission again inside CalendarService.
 *
 * @var array<string,mixed> $educbt
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

use EduCBTPro\Services\CalendarService as C;

$school_id = (int) $educbt['school_id'];
$user_id   = get_current_user_id();
$svc       = new C();
$viewer    = $svc->viewer( $school_id, $user_id );
$manage    = $viewer['manager'];

$sessions   = $svc->sessions( $school_id );
$session_id = absint( $_GET['session'] ?? 0 );
if ( ! in_array( $session_id, array_map( 'intval', array_column( $sessions, 'id' ) ), true ) ) { $session_id = $svc->current_session_id( $school_id ); }
$cal = $session_id ? $svc->calendar_for( $school_id, $session_id ) : [ 'state' => 'draft' ];

$errors = []; $warnings = []; $notice = ''; $edit = null;
$post = $_POST ?? [];

if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && $manage && $session_id ) {
    $act = sanitize_key( (string) ( $post['cal_action'] ?? '' ) );
    $ok  = static fn ( string $n ): bool => (bool) wp_verify_nonce( (string) ( $post['_wpnonce'] ?? '' ), $n );

    if ( $act === 'save' && $ok( 'educbt_cal_save' ) ) {
        $r = $svc->save_event( $school_id, $session_id, $user_id, absint( $post['event_id'] ?? 0 ), wp_unslash( $post ), ! empty( $post['override'] ), (string) wp_unslash( $post['override_note'] ?? '' ) );
        if ( ! empty( $r['success'] ) ) { $notice = 'Event saved.'; } else { $errors = (array) ( $r['errors'] ?? [] ); $warnings = (array) ( $r['warnings'] ?? [] ); $edit = wp_unslash( $post ); }
    } elseif ( $act === 'delete' && $ok( 'educbt_cal_delete' ) ) {
        $r = $svc->delete_event( $school_id, absint( $post['event_id'] ?? 0 ) );
        if ( ! empty( $r['success'] ) ) { $notice = ! empty( $r['cancelled'] ) ? 'Event cancelled. It stays on the calendar, marked as cancelled.' : 'Draft removed.'; } else { $errors[] = (string) ( $r['error'] ?? 'Could not remove it.' ); }
    } elseif ( $act === 'state' && $ok( 'educbt_cal_state' ) ) {
        $r = $svc->set_state( $school_id, $session_id, $user_id, sanitize_key( (string) ( $post['state'] ?? '' ) ) );
        if ( ! empty( $r['success'] ) ) { $notice = 'Calendar updated.'; $cal = $svc->calendar_for( $school_id, $session_id ); } else { $errors[] = (string) ( $r['error'] ?? 'Could not update.' ); }
    } else { $errors[] = 'This page expired. Reload it and try again.'; }
}

// month shown
$ym = preg_match( '/^(\d{4})-(\d{2})$/', (string) ( $_GET['m'] ?? '' ), $mm ) && checkdate( (int) $mm[2], 1, (int) $mm[1] ) ? $mm[0] : gmdate( 'Y-m', (int) current_time( 'timestamp' ) );
[ $y, $mo ] = array_map( 'intval', explode( '-', $ym ) );
$first   = new DateTimeImmutable( sprintf( '%04d-%02d-01', $y, $mo ), new DateTimeZone( 'UTC' ) );
$days_in = (int) $first->format( 't' );
$lead    = (int) $first->format( 'N' ) - 1;                                   // Monday first
$grid_from = $first->modify( "-{$lead} days" )->format( 'Y-m-d' );
$cells   = (int) ceil( ( $lead + $days_in ) / 7 ) * 7;
$grid_to = $first->modify( '+' . ( $cells - $lead - 1 ) . ' days' )->format( 'Y-m-d' );
$entries = $session_id ? $svc->entries( $school_id, $session_id, $grid_from, $grid_to, $viewer ) : [];
$today   = gmdate( 'Y-m-d', (int) current_time( 'timestamp' ) );
$prev    = $first->modify( '-1 month' )->format( 'Y-m' ); $next = $first->modify( '+1 month' )->format( 'Y-m' );
$url     = static fn ( array $q ): string => esc_url( add_query_arg( $q, remove_query_arg( [ 'm', 'session', 'edit' ] ) ) );

$by_day = [];
foreach ( $entries as $e ) {
    $d = max( $e['starts_on'], $grid_from );
    for ( $n = 0; $n < 62 && $d <= min( $e['ends_on'], $grid_to ); $n++ ) { $by_day[ $d ][] = $e; $d = gmdate( 'Y-m-d', strtotime( $d . ' UTC +1 day' ) ); }
}
$in_month = array_values( array_filter( $entries, static fn ( $e ) => $e['ends_on'] >= $first->format( 'Y-m-d' ) && $e['starts_on'] <= $first->format( 'Y-m-t' ) ) );

// event being edited
$edit_id = absint( $_GET['edit'] ?? 0 );
if ( $manage && $edit_id && $edit === null ) {
    global $wpdb;
    $edit = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . \EduCBTPro\Core\Schema::table( 'calendar_events' ) . ' WHERE id = %d AND school_id = %d', $edit_id, $school_id ), ARRAY_A );
    if ( $edit ) {
        $edit['event_id'] = $edit_id;
        $edit['class_ids'] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT class_id FROM ' . \EduCBTPro\Core\Schema::table( 'calendar_event_classes' ) . ' WHERE event_id = %d AND school_id = %d', $edit_id, $school_id ) ) );
    } else { $edit = null; }
}
$classes = $manage ? (array) $GLOBALS['wpdb']->get_results( $GLOBALS['wpdb']->prepare( 'SELECT id, display_name FROM ' . \EduCBTPro\Core\Schema::table( 'classes' ) . ' WHERE school_id = %d ORDER BY display_name', $school_id ), ARRAY_A ) : [];
$ev = static fn ( string $k, $d = '' ) => $edit[ $k ] ?? $d;

$educbt_title = 'Academic Calendar';
$educbt_body  = static function () use ( $notice, $errors, $warnings, $manage, $cal, $sessions, $session_id, $ym, $y, $mo, $first, $lead, $days_in, $cells, $grid_from, $by_day, $in_month, $today, $prev, $next, $url, $edit, $ev, $classes ): void {
    $cats = C::CATEGORIES;
    ?>
    <?php if ( $notice !== '' ) : ?><div class="educbt-card" role="status"><p><?php echo esc_html( $notice ); ?></p></div><?php endif; ?>
    <?php foreach ( $errors as $e ) : ?><div class="educbt-card" role="alert"><p style="color:#a33"><?php echo esc_html( $e ); ?></p></div><?php endforeach; ?>

    <?php if ( ! $session_id ) : ?>
        <div class="educbt-card"><p class="educbt-muted">No academic session has been set up yet.</p></div>
        <?php return; ?>
    <?php endif; ?>

    <?php if ( $manage ) : ?>
    <section class="educbt-card cal-noprint">
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between">
            <div>
                <strong>Status:</strong> <?php echo ( $cal['state'] ?? 'draft' ) === 'published' ? 'Published. Staff, students and parents can see it.' : 'Draft. Only you can see it.'; ?>
            </div>
            <form method="post" style="display:flex;gap:8px;align-items:center">
                <?php wp_nonce_field( 'educbt_cal_state' ); ?><input type="hidden" name="cal_action" value="state">
                <?php if ( ( $cal['state'] ?? 'draft' ) === 'published' ) : ?>
                    <button class="educbt-btn" name="state" value="draft" onclick="return confirm('Withdraw the calendar? Everyone but you will stop seeing it.')">Withdraw</button>
                <?php else : ?>
                    <button class="educbt-btn educbt-btn--primary" name="state" value="published" onclick="return confirm('Publish the calendar so staff, students and parents can see it?')">Publish calendar</button>
                <?php endif; ?>
            </form>
        </div>
    </section>
    <?php elseif ( ( $cal['state'] ?? 'draft' ) !== 'published' ) : ?>
        <div class="educbt-card"><p class="educbt-muted">The academic calendar has not been published yet.</p></div>
    <?php endif; ?>

    <?php if ( $manage || ( $cal['state'] ?? '' ) === 'published' ) : ?>
    <section class="educbt-card">
        <div class="cal-bar cal-noprint">
            <a class="educbt-btn" href="<?php echo $url( [ 'm' => $prev, 'session' => $session_id ] ); ?>">&larr;</a>
            <span class="cal-title"><?php echo esc_html( $first->format( 'F Y' ) ); ?></span>
            <a class="educbt-btn" href="<?php echo $url( [ 'm' => $next, 'session' => $session_id ] ); ?>">&rarr;</a>
            <a class="educbt-btn" href="<?php echo $url( [ 'session' => $session_id ] ); ?>">Today</a>
            <?php if ( count( $sessions ) > 1 ) : ?>
                <form method="get" style="margin-left:auto"><select name="session" class="educbt-input" onchange="this.form.submit()">
                    <?php foreach ( $sessions as $s ) : ?><option value="<?php echo esc_attr( (string) $s['id'] ); ?>" <?php selected( (int) $s['id'], $session_id ); ?>><?php echo esc_html( (string) $s['title'] ); ?></option><?php endforeach; ?>
                </select><input type="hidden" name="m" value="<?php echo esc_attr( $ym ); ?>"></form>
            <?php endif; ?>
            <button class="educbt-btn" onclick="window.print()">Print</button>
        </div>

        <div class="cal-grid" role="grid" aria-label="<?php echo esc_attr( $first->format( 'F Y' ) ); ?>">
            <?php foreach ( [ 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun' ] as $d ) : ?><div class="cal-dow"><?php echo esc_html( $d ); ?></div><?php endforeach; ?>
            <?php for ( $i = 0; $i < $cells; $i++ ) :
                $date = gmdate( 'Y-m-d', strtotime( $grid_from . ' UTC +' . $i . ' day' ) );
                $out  = substr( $date, 0, 7 ) !== $ym; ?>
                <div class="cal-day <?php echo $out ? 'is-out' : ''; ?> <?php echo $date === $today ? 'is-today' : ''; ?>">
                    <span class="cal-num"><?php echo esc_html( (string) (int) substr( $date, 8, 2 ) ); ?></span>
                    <?php foreach ( array_slice( $by_day[ $date ] ?? [], 0, 3 ) as $e ) : ?>
                        <span class="cal-chip cat-<?php echo esc_attr( (string) $e['category'] ); ?> <?php echo $e['status'] === 'cancelled' ? 'is-cancelled' : ''; ?>" title="<?php echo esc_attr( (string) $e['title'] ); ?>"><?php echo esc_html( (string) $e['title'] ); ?></span>
                    <?php endforeach; ?>
                    <?php if ( count( $by_day[ $date ] ?? [] ) > 3 ) : ?><span class="educbt-muted" style="font-size:11px">+<?php echo esc_html( (string) ( count( $by_day[ $date ] ) - 3 ) ); ?> more</span><?php endif; ?>
                </div>
            <?php endfor; ?>
        </div>

        <h3 style="margin:18px 0 8px">This month</h3>
        <?php if ( empty( $in_month ) ) : ?>
            <p class="educbt-muted">Nothing is scheduled this month.</p>
        <?php else : ?>
        <ul class="cal-agenda">
            <?php foreach ( $in_month as $e ) : ?>
            <li>
                <strong class="<?php echo $e['status'] === 'cancelled' ? 'is-cancelled' : ''; ?>" <?php echo $e['status'] === 'cancelled' ? 'style="text-decoration:line-through"' : ''; ?>><?php echo esc_html( (string) $e['title'] ); ?></strong>
                <span class="educbt-pill"><?php echo esc_html( $cats[ $e['category'] ] ?? '' ); ?></span>
                <?php if ( $e['status'] === 'cancelled' ) : ?><span class="educbt-pill educbt-pill--draft">Cancelled</span><?php endif; ?>
                <div class="educbt-muted" style="font-size:12.5px;margin-top:3px">
                    <?php echo esc_html( mysql2date( 'D j M', $e['starts_on'] ) . ( $e['ends_on'] !== $e['starts_on'] ? ' to ' . mysql2date( 'D j M', $e['ends_on'] ) : '' ) ); ?>
                    <?php if ( ! $e['all_day'] && $e['start_time'] ) : ?> · <?php echo esc_html( substr( (string) $e['start_time'], 0, 5 ) . ( $e['end_time'] ? ' to ' . substr( (string) $e['end_time'], 0, 5 ) : '' ) ); ?><?php endif; ?>
                    <?php if ( ! empty( $e['venue'] ) ) : ?> · <?php echo esc_html( (string) $e['venue'] ); ?><?php endif; ?>
                    <?php if ( ! empty( $e['repeats'] ) ) : ?> · repeats<?php endif; ?>
                </div>
                <?php if ( ! empty( $e['description'] ) ) : ?><div style="margin-top:6px"><?php echo wp_kses_post( wpautop( (string) $e['description'] ) ); ?></div><?php endif; ?>
                <?php if ( ! empty( $e['attachment_url'] ) ) : ?><div style="margin-top:4px"><a href="<?php echo esc_url( (string) $e['attachment_url'] ); ?>" rel="noopener">Related document</a></div><?php endif; ?>
                <?php if ( $manage && $e['kind'] === 'event' ) : ?>
                <div class="cal-noprint" style="display:flex;gap:6px;margin-top:8px">
                    <a class="educbt-btn" style="padding:4px 12px;font-size:12.5px" href="<?php echo $url( [ 'edit' => (int) $e['id'], 'm' => $ym, 'session' => $session_id ] ); ?>">Edit</a>
                    <form method="post"><?php wp_nonce_field( 'educbt_cal_delete' ); ?><input type="hidden" name="cal_action" value="delete"><input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $e['id'] ); ?>">
                        <button class="educbt-btn" style="padding:4px 12px;font-size:12.5px;color:#c44;border-color:#e0c4c4" onclick="return confirm('Remove this event? A scheduled event is cancelled and kept on the calendar.')">Cancel event</button></form>
                </div>
                <?php elseif ( $manage && $e['kind'] !== 'event' ) : ?>
                    <div class="educbt-muted cal-noprint" style="font-size:12px;margin-top:6px">Kept up to date from <?php echo $e['kind'] === 'exam' ? 'the exam timetable' : 'the term dates'; ?>.</div>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ( $manage ) : ?>
    <details class="educbt-card cal-noprint" <?php echo ( $edit || ! empty( $warnings ) || ! empty( $errors ) ) ? 'open' : ''; ?>>
        <summary style="cursor:pointer;font-weight:600"><?php echo $edit && ! empty( $edit['event_id'] ) ? 'Edit event' : 'Add an event'; ?></summary>
        <?php if ( ! empty( $warnings ) ) : ?>
            <div style="margin:10px 0;padding:10px;border:1px solid #e6c97a;background:#fdf6df;border-radius:8px">
                <strong>Check before saving</strong>
                <ul style="margin:6px 0 0 18px"><?php foreach ( $warnings as $w ) : ?><li><?php echo esc_html( $w ); ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>
        <form method="post" class="cal-form" style="margin-top:12px">
            <?php wp_nonce_field( 'educbt_cal_save' ); ?>
            <input type="hidden" name="cal_action" value="save"><input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $ev( 'event_id', 0 ) ); ?>">
            <label class="full">Title <input class="educbt-input" name="title" maxlength="191" required value="<?php echo esc_attr( (string) $ev( 'title' ) ); ?>"></label>
            <label>Category <select class="educbt-input" name="category"><?php foreach ( $cats as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $ev( 'category', 'school_event' ), $k ); ?>><?php echo esc_html( $l ); ?></option><?php endforeach; ?></select></label>
            <label>Status <select class="educbt-input" name="status"><?php foreach ( C::STATUSES as $k ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $ev( 'status', 'scheduled' ), $k ); ?>><?php echo esc_html( ucfirst( $k ) ); ?></option><?php endforeach; ?></select></label>
            <label>Starts <input class="educbt-input" type="date" name="starts_on" required value="<?php echo esc_attr( (string) $ev( 'starts_on' ) ); ?>"></label>
            <label>Ends <input class="educbt-input" type="date" name="ends_on" value="<?php echo esc_attr( (string) $ev( 'ends_on' ) ); ?>"></label>
            <label class="full" style="flex-direction:row;align-items:center;gap:8px"><input type="checkbox" name="all_day" value="1" id="cal-allday" <?php checked( ! isset( $edit['all_day'] ) || (int) $edit['all_day'] === 1 ); ?>> All-day event</label>
            <label class="cal-time">From <input class="educbt-input" type="time" name="start_time" value="<?php echo esc_attr( substr( (string) $ev( 'start_time' ), 0, 5 ) ); ?>"></label>
            <label class="cal-time">To <input class="educbt-input" type="time" name="end_time" value="<?php echo esc_attr( substr( (string) $ev( 'end_time' ), 0, 5 ) ); ?>"></label>
            <label>Venue <input class="educbt-input" name="venue" maxlength="191" value="<?php echo esc_attr( (string) $ev( 'venue' ) ); ?>"></label>
            <label>Who is it for? <select class="educbt-input" name="audience" id="cal-aud"><?php foreach ( C::AUDIENCES as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $ev( 'audience', 'everyone' ), $k ); ?>><?php echo esc_html( $l ); ?></option><?php endforeach; ?></select></label>
            <label class="full" id="cal-classes" style="display:none">Classes <select class="educbt-input" name="class_ids[]" multiple size="5"><?php foreach ( $classes as $c ) : ?><option value="<?php echo esc_attr( (string) $c['id'] ); ?>" <?php echo in_array( (int) $c['id'], array_map( 'intval', (array) $ev( 'class_ids', [] ) ), true ) ? 'selected' : ''; ?>><?php echo esc_html( (string) $c['display_name'] ); ?></option><?php endforeach; ?></select></label>
            <label>Repeats <select class="educbt-input" name="repeat_rule"><?php foreach ( [ 'none' => 'Does not repeat', 'daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'yearly' => 'Yearly' ] as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $ev( 'repeat_rule', 'none' ), $k ); ?>><?php echo esc_html( $l ); ?></option><?php endforeach; ?></select></label>
            <label>Every <input class="educbt-input" type="number" name="repeat_every" min="1" max="52" value="<?php echo esc_attr( (string) $ev( 'repeat_every', 1 ) ); ?>"></label>
            <label>Until <input class="educbt-input" type="date" name="repeat_until" value="<?php echo esc_attr( (string) $ev( 'repeat_until' ) ); ?>"></label>
            <label>Remind (days before) <input class="educbt-input" type="number" name="remind_days_before" min="0" max="60" value="<?php echo esc_attr( (string) $ev( 'remind_days_before', 0 ) ); ?>"></label>
            <label class="full">Description <textarea class="educbt-input" name="description" rows="3"><?php echo esc_textarea( (string) $ev( 'description' ) ); ?></textarea></label>
            <label class="full">Link to a document (optional) <input class="educbt-input" type="url" name="attachment_url" value="<?php echo esc_attr( (string) $ev( 'attachment_url' ) ); ?>"></label>
            <label class="full" style="flex-direction:row;align-items:center;gap:8px"><input type="checkbox" name="published" value="1" <?php checked( ! isset( $edit['published'] ) || (int) $edit['published'] === 1 ); ?>> Show to the people it is for (once the calendar is published)</label>
            <?php if ( ! empty( $warnings ) ) : ?>
                <label class="full" style="flex-direction:row;align-items:center;gap:8px"><input type="checkbox" name="override" value="1"> Save anyway</label>
                <label class="full">Why? <input class="educbt-input" name="override_note" maxlength="300" placeholder="Kept with the event for the record"></label>
            <?php endif; ?>
            <div class="full"><button class="educbt-btn educbt-btn--primary" type="submit">Save event</button>
                <?php if ( $edit ) : ?><a class="educbt-btn" href="<?php echo $url( [ 'm' => $ym, 'session' => $session_id ] ); ?>">Cancel</a><?php endif; ?></div>
        </form>
        <script>
        (function(){var a=document.getElementById('cal-aud'),d=document.getElementById('cal-allday');
          function f(){document.getElementById('cal-classes').style.display=a.value==='classes'?'flex':'none';
            document.querySelectorAll('.cal-time').forEach(function(x){x.style.display=d.checked?'none':'flex';});}
          a.addEventListener('change',f);d.addEventListener('change',f);f();})();
        </script>
    </details>
    <?php endif; ?>
    <?php
};

require EDUCBT_PRO_PATH . 'templates/portal/shell.php';
