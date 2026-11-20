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
    } elseif ( $act === 'term_dates' && $ok( 'educbt_cal_term_dates' ) ) {
        $r = $svc->save_term_dates( $school_id, $session_id, absint( $post['term_id'] ?? 0 ), (string) wp_unslash( $post['starts_on'] ?? '' ), (string) wp_unslash( $post['ends_on'] ?? '' ) );
        if ( ! empty( $r['success'] ) ) { $notice = 'Term dates saved. The calendar and School Settings now show them.'; } else { $errors[] = (string) ( $r['error'] ?? 'Those dates could not be saved.' ); }
    } elseif ( $act === 'mark_day' && $ok( 'educbt_cal_mark_day' ) ) {
        // One click: lay a status over a single date. It is an ordinary event, so removing it brings the default back.
        $cat  = sanitize_key( (string) ( $post['category'] ?? '' ) );
        $day  = C::clean_date( (string) wp_unslash( $post['sel_date'] ?? '' ) );
        $name = sanitize_text_field( (string) wp_unslash( $post['title'] ?? '' ) );
        if ( ! in_array( $cat, C::OVERRIDES, true ) || $day === '' ) {
            $errors[] = 'Choose a status for the date.';
        } else {
            $r = $svc->save_event( $school_id, $session_id, $user_id, 0, [
                'title' => $name !== '' ? $name : ( C::CATEGORIES[ $cat ] ?? 'Event' ), 'category' => $cat, 'status' => 'scheduled',
                'starts_on' => $day, 'ends_on' => $day, 'all_day' => 1, 'audience' => 'everyone', 'repeat_rule' => 'none',
            ], true, '' );
            if ( ! empty( $r['success'] ) ) { $notice = mysql2date( 'l j F', $day ) . ' is now marked as ' . strtolower( C::CATEGORIES[ $cat ] ) . '.'; } else { $errors = array_merge( $errors, (array) ( $r['errors'] ?? [ 'That could not be saved.' ] ) ); }
        }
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
$url     = static fn ( array $q ): string => esc_url( add_query_arg( $q, remove_query_arg( [ 'm', 'session', 'edit', 'd', 'add' ] ) ) );

$terms_of_session = $session_id ? $svc->terms_for( $school_id, $session_id ) : [];
// A date's override is an ordinary event in one of the non-instructional categories. A special event is shown as a chip but does not
// turn a school day into a non-school day, so only these categories change how a date is shaded.
$override_on = [];
foreach ( $entries as $e ) {
    if ( $e['kind'] !== 'event' || $e['status'] === 'cancelled' || ! in_array( $e['category'], C::NON_INSTRUCTIONAL, true ) ) { continue; }
    for ( $d = max( $e['starts_on'], $grid_from ), $n = 0; $n < 62 && $d <= min( $e['ends_on'], $grid_to ); $n++, $d = gmdate( 'Y-m-d', strtotime( $d . ' UTC +1 day' ) ) ) { $override_on[ $d ] = $override_on[ $d ] ?? $e['category']; }
}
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

// The date picked on the grid. Its entries open in a panel under the grid, where a manager can edit them or add one.
$sel = (string) ( $_GET['d'] ?? $_POST['sel_date'] ?? '' );
$sel = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $sel ) && checkdate( (int) substr( $sel, 5, 2 ), (int) substr( $sel, 8, 2 ), (int) substr( $sel, 0, 4 ) ) ? $sel : '';
if ( $sel === '' && $edit !== null && ! empty( $edit['starts_on'] ) ) { $sel = (string) $edit['starts_on']; }
$sel_entries = [];
if ( $sel !== '' && $session_id ) {
    $sel_entries = array_values( array_filter( $svc->entries( $school_id, $session_id, $sel, $sel, $viewer ), static fn ( $e ) => $e['starts_on'] <= $sel && $e['ends_on'] >= $sel ) );
}


$educbt_title = 'Academic Calendar';
$educbt_body  = static function () use ( $notice, $errors, $warnings, $manage, $cal, $sessions, $session_id, $ym, $y, $mo, $first, $lead, $days_in, $cells, $grid_from, $by_day, $in_month, $today, $prev, $next, $url, $edit, $ev, $classes, $sel, $sel_entries, $terms_of_session, $override_on ): void {
    $cats = C::CATEGORIES;
    ?>
    <?php if ( $notice !== '' ) : ?><div class="educbt-card" role="status"><p><?php echo esc_html( $notice ); ?></p></div><?php endif; ?>
    <?php foreach ( $errors as $e ) : ?><div class="educbt-card" role="alert"><p style="color:#a33"><?php echo esc_html( $e ); ?></p></div><?php endforeach; ?>

    <?php if ( ! $session_id ) : ?>
        <div class="educbt-card"><p class="educbt-muted">No academic session has been set up yet.</p></div>
        <?php return; ?>
    <?php endif; ?>

    <?php
    $pick_term = absint( $_GET['term'] ?? $_POST['term_id'] ?? 0 );
    $term_ids  = array_map( 'intval', array_column( $terms_of_session, 'id' ) );
    if ( ! in_array( $pick_term, $term_ids, true ) ) {
        $pick_term = 0;
        foreach ( $terms_of_session as $t ) { if ( (int) $t['is_current'] === 1 ) { $pick_term = (int) $t['id']; } }
        if ( ! $pick_term && $terms_of_session ) { $pick_term = (int) $terms_of_session[0]['id']; }
    }
    $term_row = [ 'starts_on' => '', 'ends_on' => '', 'title' => '' ];
    foreach ( $terms_of_session as $t ) { if ( (int) $t['id'] === $pick_term ) { $term_row = $t; } }
    ?>
    <section class="educbt-card cal-noprint cal-termbar" id="cal-termbar">
        <h3 style="margin:0 0 4px">Session and term dates</h3>
        <p class="educbt-muted" style="margin:0 0 12px">Every weekday between a term's resumption and closing dates shows as a school day, and every weekend as a non-school day. <?php echo $manage ? 'Set the dates here. They are the same dates School Settings uses.' : ''; ?></p>
        <form method="get" class="educbt-form cal-form cal-termpick">
            <label><span>Session</span><select name="session" onchange="this.form.submit()">
                <?php foreach ( $sessions as $s ) : ?><option value="<?php echo esc_attr( (string) $s['id'] ); ?>" <?php selected( (int) $s['id'], $session_id ); ?>><?php echo esc_html( (string) $s['title'] ); ?></option><?php endforeach; ?>
            </select></label>
            <label><span>Term</span><select name="term" onchange="this.form.submit()">
                <?php foreach ( $terms_of_session as $t ) : ?><option value="<?php echo esc_attr( (string) $t['id'] ); ?>" <?php selected( (int) $t['id'], $pick_term ); ?>><?php echo esc_html( (string) $t['title'] ); ?></option><?php endforeach; ?>
            </select></label>
            <input type="hidden" name="m" value="<?php echo esc_attr( $ym ); ?>">
        </form>
        <?php if ( $manage && $pick_term ) : ?>
        <form method="post" class="educbt-form cal-form cal-termdates">
            <?php wp_nonce_field( 'educbt_cal_term_dates' ); ?>
            <input type="hidden" name="cal_action" value="term_dates"><input type="hidden" name="term_id" value="<?php echo esc_attr( (string) $pick_term ); ?>">
            <label><span>Resumption date</span><input type="date" name="starts_on" required value="<?php echo esc_attr( (string) ( $term_row['starts_on'] ?? '' ) ); ?>"></label>
            <label><span>Closing date</span><input type="date" name="ends_on" required value="<?php echo esc_attr( (string) ( $term_row['ends_on'] ?? '' ) ); ?>"></label>
            <div class="cal-termdates__go"><button class="educbt-btn educbt-btn--primary" type="submit">Save term dates</button></div>
        </form>
        <?php elseif ( $pick_term ) : ?>
        <p style="margin:8px 0 0"><strong><?php echo esc_html( (string) $term_row['title'] ); ?>:</strong> resumes <?php echo esc_html( $term_row['starts_on'] ? mysql2date( 'D j M Y', (string) $term_row['starts_on'] ) : 'date not set' ); ?>, closes <?php echo esc_html( $term_row['ends_on'] ? mysql2date( 'D j M Y', (string) $term_row['ends_on'] ) : 'date not set' ); ?>.</p>
        <?php endif; ?>
    </section>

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
            <button class="educbt-btn" onclick="window.print()">Print</button>
        </div>

        <div class="cal-grid" role="grid" aria-label="<?php echo esc_attr( $first->format( 'F Y' ) ); ?>">
            <?php foreach ( [ 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun' ] as $d ) : ?><div class="cal-dow"><?php echo esc_html( $d ); ?></div><?php endforeach; ?>
            <?php for ( $i = 0; $i < $cells; $i++ ) :
                $date = gmdate( 'Y-m-d', strtotime( $grid_from . ' UTC +' . $i . ' day' ) );
                $out  = substr( $date, 0, 7 ) !== $ym;
                $n_on = count( $by_day[ $date ] ?? [] );
                $dflt = C::default_status( $date, $terms_of_session );
                $ovr  = $override_on[ $date ] ?? '';
                $look = $ovr !== '' ? 'off-' . $ovr : ( $dflt !== '' ? 'dflt-' . $dflt : '' ); ?>
                <a class="cal-day <?php echo $out ? 'is-out' : ''; ?> <?php echo esc_attr( $look ); ?> <?php echo $date === $today ? 'is-today' : ''; ?> <?php echo $date === $sel ? 'is-selected' : ''; ?>"
                   href="<?php echo $url( [ 'm' => $ym, 'session' => $session_id, 'd' => $date ] ); ?>#cal-day-panel" role="gridcell" data-date="<?php echo esc_attr( $date ); ?>"
                   aria-label="<?php echo esc_attr( mysql2date( 'l j F Y', $date ) . ( $n_on ? ', ' . $n_on . ' ' . ( $n_on === 1 ? 'entry' : 'entries' ) : '' ) ); ?>" <?php echo $date === $sel ? 'aria-current="date"' : ''; ?>>
                    <span class="cal-num"><?php echo esc_html( (string) (int) substr( $date, 8, 2 ) ); ?></span>
                    <?php if ( $ovr !== '' ) : ?><span class="cal-state"><?php echo esc_html( $cats[ $ovr ] ?? '' ); ?></span>
                    <?php elseif ( $dflt === 'weekend' ) : ?><span class="cal-state">Weekend</span>
                    <?php elseif ( $dflt === 'school_day' ) : ?><span class="cal-state">School day</span><?php endif; ?>
                    <?php foreach ( array_slice( $by_day[ $date ] ?? [], 0, 3 ) as $e ) : ?>
                        <span class="cal-chip cat-<?php echo esc_attr( (string) $e['category'] ); ?> <?php echo $e['status'] === 'cancelled' ? 'is-cancelled' : ''; ?>" title="<?php echo esc_attr( (string) $e['title'] ); ?>"><?php echo esc_html( (string) $e['title'] ); ?></span>
                    <?php endforeach; ?>
                    <?php if ( $n_on > 3 ) : ?><span class="cal-more">+<?php echo esc_html( (string) ( $n_on - 3 ) ); ?> more</span><?php endif; ?>
                </a>
            <?php endfor; ?>
        </div>
        <p class="cal-legend cal-noprint" aria-label="Key">
            <span><i class="lg lg-school_day"></i>School day</span><span><i class="lg lg-weekend"></i>Weekend</span>
            <span><i class="lg lg-public_holiday"></i>Public holiday</span><span><i class="lg lg-school_holiday"></i>School holiday</span>
            <span><i class="lg lg-mid_term_break"></i>Mid-term break</span><span><i class="lg lg-non_instructional"></i>Other non-instructional</span>
        </p>
        <p class="educbt-muted cal-noprint cal-hint"><?php echo $manage ? 'Select a date to see what is on it, change it, or add something to it.' : 'Select a date to see what is on it.'; ?></p>

        <?php if ( $sel !== '' ) :
            $sel_nice = mysql2date( 'l j F Y', $sel );
            $form_open = $manage && ( $edit || ! empty( $warnings ) || ! empty( $errors ) || isset( $_GET['add'] ) );
        ?>
        <div id="cal-day-panel" class="cal-panel" tabindex="-1">
            <div class="cal-panel__head">
                <h3><?php echo esc_html( $sel_nice ); ?></h3>
                <a class="educbt-btn cal-noprint" href="<?php echo $url( [ 'm' => $ym, 'session' => $session_id ] ); ?>">Close</a>
            </div>
            <?php
            $sel_default = C::default_status( $sel, $terms_of_session );
            $sel_over    = [];
            foreach ( $sel_entries as $e ) { if ( $e['kind'] === 'event' && $e['status'] !== 'cancelled' && in_array( $e['category'], C::NON_INSTRUCTIONAL, true ) ) { $sel_over[] = $e; } }
            $sel_label = $sel_over ? ( $cats[ $sel_over[0]['category'] ] ?? '' ) : ( $sel_default === 'weekend' ? 'Weekend / non-academic day' : ( $sel_default === 'school_day' ? 'Regular academic day' : 'Outside any term' ) );
            ?>
            <p class="cal-daystate"><strong>This date:</strong> <span class="educbt-pill"><?php echo esc_html( $sel_label ); ?></span>
                <?php if ( $sel_over ) : ?><span class="educbt-muted">Changed from <?php echo esc_html( $sel_default === 'weekend' ? 'weekend' : ( $sel_default === 'school_day' ? 'a regular academic day' : 'no default' ) ); ?>.</span>
                <?php elseif ( $sel_default !== '' ) : ?><span class="educbt-muted">Set automatically from the term dates.</span><?php endif; ?></p>
            <?php if ( empty( $sel_entries ) ) : ?>
                <p class="educbt-muted" style="margin:6px 0 0">Nothing is scheduled for this date.</p>
            <?php else : ?>
            <ul class="cal-agenda">
                <?php foreach ( $sel_entries as $e ) : $is_edit = $edit && (int) ( $edit['event_id'] ?? 0 ) === (int) $e['id'] && $e['kind'] === 'event'; ?>
                <li>
                    <strong <?php echo $e['status'] === 'cancelled' ? 'style="text-decoration:line-through"' : ''; ?>><?php echo esc_html( (string) $e['title'] ); ?></strong>
                    <span class="educbt-pill"><?php echo esc_html( $cats[ $e['category'] ] ?? '' ); ?></span>
                    <?php if ( $e['status'] === 'cancelled' ) : ?><span class="educbt-pill educbt-pill--draft">Cancelled</span><?php endif; ?>
                    <?php if ( $manage && $e['kind'] === 'event' && isset( $e['published'] ) && ! (int) $e['published'] ) : ?><span class="educbt-pill educbt-pill--draft">Hidden from others</span><?php endif; ?>
                    <div class="educbt-muted" style="font-size:12.5px;margin-top:3px">
                        <?php echo esc_html( mysql2date( 'D j M', $e['starts_on'] ) . ( $e['ends_on'] !== $e['starts_on'] ? ' to ' . mysql2date( 'D j M', $e['ends_on'] ) : '' ) ); ?>
                        <?php if ( ! $e['all_day'] && $e['start_time'] ) : ?> · <?php echo esc_html( substr( (string) $e['start_time'], 0, 5 ) . ( $e['end_time'] ? ' to ' . substr( (string) $e['end_time'], 0, 5 ) : '' ) ); ?><?php endif; ?>
                        <?php if ( ! empty( $e['venue'] ) ) : ?> · <?php echo esc_html( (string) $e['venue'] ); ?><?php endif; ?>
                        <?php if ( ! empty( $e['repeats'] ) ) : ?> · repeats<?php endif; ?>
                    </div>
                    <?php if ( ! empty( $e['description'] ) ) : ?><div style="margin-top:6px"><?php echo wp_kses_post( wpautop( (string) $e['description'] ) ); ?></div><?php endif; ?>
                    <?php if ( ! empty( $e['attachment_url'] ) ) : ?><div style="margin-top:4px"><a href="<?php echo esc_url( (string) $e['attachment_url'] ); ?>" rel="noopener">Related document</a></div><?php endif; ?>
                    <?php if ( $manage && $e['kind'] === 'event' ) : ?>
                    <div class="cal-noprint" style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
                        <?php if ( ! $is_edit ) : ?><a class="educbt-btn" style="padding:4px 12px;font-size:12.5px" href="<?php echo $url( [ 'edit' => (int) $e['id'], 'm' => $ym, 'session' => $session_id, 'd' => $sel ] ); ?>#cal-form">Edit</a><?php endif; ?>
                        <form method="post"><?php wp_nonce_field( 'educbt_cal_delete' ); ?><input type="hidden" name="cal_action" value="delete"><input type="hidden" name="sel_date" value="<?php echo esc_attr( $sel ); ?>"><input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $e['id'] ); ?>">
                            <button class="educbt-btn" style="padding:4px 12px;font-size:12.5px;color:#c44;border-color:#e0c4c4" onclick="return confirm('Remove this event? A scheduled event is cancelled and kept on the calendar.')"><?php echo in_array( $e['category'], C::NON_INSTRUCTIONAL, true ) ? 'Restore default' : 'Cancel event'; ?></button></form>
                    </div>
                    <?php elseif ( $manage && $e['kind'] !== 'event' ) : ?>
                        <div class="educbt-muted cal-noprint" style="font-size:12px;margin-top:6px">Kept up to date from <?php echo $e['kind'] === 'exam' ? 'the exam timetable' : 'the term dates'; ?>.</div>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>

            <?php if ( $manage ) : ?>
            <form method="post" class="educbt-form cal-form cal-markday cal-noprint">
                <?php wp_nonce_field( 'educbt_cal_mark_day' ); ?>
                <input type="hidden" name="cal_action" value="mark_day"><input type="hidden" name="sel_date" value="<?php echo esc_attr( $sel ); ?>">
                <label><span>Change this date to</span><select name="category" required>
                    <option value="">Choose a status</option>
                    <?php foreach ( [ 'public_holiday', 'school_holiday', 'mid_term_break', 'school_event', 'non_instructional' ] as $k ) : ?><option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $cats[ $k ] ?? $k ); ?></option><?php endforeach; ?>
                </select></label>
                <label><span>Name (optional)</span><input type="text" name="title" maxlength="191" placeholder="e.g. Independence Day"></label>
                <div class="cal-termdates__go"><button class="educbt-btn educbt-btn--primary" type="submit">Apply</button></div>
            </form>
            <div id="cal-form" class="cal-noprint cal-formwrap">
                <?php if ( ! $form_open ) : ?>
                    <a class="educbt-btn educbt-btn--primary" href="<?php echo $url( [ 'm' => $ym, 'session' => $session_id, 'd' => $sel, 'add' => 1 ] ); ?>#cal-form">Add an event on this date</a>
                <?php else : ?>
                <h4 style="margin:0 0 10px"><?php echo $edit && ! empty( $edit['event_id'] ) ? 'Edit event' : 'Add an event on ' . esc_html( $sel_nice ); ?></h4>
                <?php if ( ! empty( $warnings ) ) : ?>
                    <div class="cal-warn">
                        <strong>Check before saving</strong>
                        <ul style="margin:6px 0 0 18px"><?php foreach ( $warnings as $w ) : ?><li><?php echo esc_html( $w ); ?></li><?php endforeach; ?></ul>
                    </div>
                <?php endif; ?>
                <form method="post" class="educbt-form cal-form">
                    <?php wp_nonce_field( 'educbt_cal_save' ); ?>
                    <input type="hidden" name="cal_action" value="save"><input type="hidden" name="sel_date" value="<?php echo esc_attr( $sel ); ?>"><input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $ev( 'event_id', 0 ) ); ?>">
                    <?php $d_start = (string) $ev( 'starts_on', $sel ); $d_end = (string) $ev( 'ends_on', $edit ? '' : $sel ); ?>
                    <label class="full"><span>Title</span><input type="text" name="title" maxlength="191" required value="<?php echo esc_attr( (string) $ev( 'title' ) ); ?>"></label>
                    <label><span>Category</span><select name="category"><?php foreach ( $cats as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $ev( 'category', 'school_event' ), $k ); ?>><?php echo esc_html( $l ); ?></option><?php endforeach; ?></select></label>
                    <label><span>Status</span><select name="status"><?php foreach ( C::STATUSES as $k ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $ev( 'status', 'scheduled' ), $k ); ?>><?php echo esc_html( ucfirst( $k ) ); ?></option><?php endforeach; ?></select></label>
                    <label><span>Starts</span><input type="date" name="starts_on" required value="<?php echo esc_attr( $d_start ); ?>"></label>
                    <label><span>Ends</span><input type="date" name="ends_on" value="<?php echo esc_attr( $d_end ); ?>"></label>
                    <label class="full cal-check"><input type="checkbox" name="all_day" value="1" id="cal-allday" <?php checked( ! isset( $edit['all_day'] ) || (int) $edit['all_day'] === 1 ); ?>> <span>All-day event</span></label>
                    <label class="cal-time"><span>From</span><input type="time" name="start_time" value="<?php echo esc_attr( substr( (string) $ev( 'start_time' ), 0, 5 ) ); ?>"></label>
                    <label class="cal-time"><span>To</span><input type="time" name="end_time" value="<?php echo esc_attr( substr( (string) $ev( 'end_time' ), 0, 5 ) ); ?>"></label>
                    <label><span>Venue</span><input type="text" name="venue" maxlength="191" value="<?php echo esc_attr( (string) $ev( 'venue' ) ); ?>"></label>
                    <label><span>Who is it for?</span><select name="audience" id="cal-aud"><?php foreach ( C::AUDIENCES as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $ev( 'audience', 'everyone' ), $k ); ?>><?php echo esc_html( $l ); ?></option><?php endforeach; ?></select></label>
                    <div class="full" id="cal-classes" style="display:none">
                        <span class="cal-lbl">Classes</span>
                        <?php echo \EduCBTPro\Frontend\ChipField::render( 'class_ids[]', array_map( static fn ( $c ) => [ 'value' => (string) $c['id'], 'label' => (string) $c['display_name'] ], $classes ), array_map( 'strval', (array) $ev( 'class_ids', [] ) ), 'Click to choose one or more classes…', true ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                    </div>
                    <label><span>Repeats</span><select name="repeat_rule"><?php foreach ( [ 'none' => 'Does not repeat', 'daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'yearly' => 'Yearly' ] as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $ev( 'repeat_rule', 'none' ), $k ); ?>><?php echo esc_html( $l ); ?></option><?php endforeach; ?></select></label>
                    <label><span>Every</span><input type="number" name="repeat_every" min="1" max="52" value="<?php echo esc_attr( (string) $ev( 'repeat_every', 1 ) ); ?>"></label>
                    <label><span>Until</span><input type="date" name="repeat_until" value="<?php echo esc_attr( (string) $ev( 'repeat_until' ) ); ?>"></label>
                    <label><span>Remind (days before)</span><input type="number" name="remind_days_before" min="0" max="60" value="<?php echo esc_attr( (string) $ev( 'remind_days_before', 0 ) ); ?>"></label>
                    <label class="full"><span>Description</span><textarea name="description" rows="3"><?php echo esc_textarea( (string) $ev( 'description' ) ); ?></textarea></label>
                    <label class="full"><span>Link to a document (optional)</span><input type="url" name="attachment_url" placeholder="https://" value="<?php echo esc_attr( (string) $ev( 'attachment_url' ) ); ?>"></label>
                    <label class="full cal-check"><input type="checkbox" name="published" value="1" <?php checked( ! isset( $edit['published'] ) || (int) $edit['published'] === 1 ); ?>> <span>Show to the people it is for (once the calendar is published)</span></label>
                    <?php if ( ! empty( $warnings ) ) : ?>
                        <label class="full cal-check"><input type="checkbox" name="override" value="1"> <span>Save anyway</span></label>
                        <label class="full"><span>Why?</span><input type="text" name="override_note" maxlength="300" placeholder="Kept with the event for the record"></label>
                    <?php endif; ?>
                    <div class="full cal-actions"><button class="educbt-btn educbt-btn--primary" type="submit">Save event</button>
                        <a class="educbt-btn" href="<?php echo $url( [ 'm' => $ym, 'session' => $session_id, 'd' => $sel ] ); ?>#cal-day-panel">Cancel</a></div>
                </form>
                <script>
                (function(){var a=document.getElementById('cal-aud'),d=document.getElementById('cal-allday');
                  function f(){document.getElementById('cal-classes').style.display=a.value==='classes'?'block':'none';
                    document.querySelectorAll('.cal-time').forEach(function(x){x.style.display=d.checked?'none':'flex';});}
                  a.addEventListener('change',f);d.addEventListener('change',f);f();})();
                </script>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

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
                    <a class="educbt-btn" style="padding:4px 12px;font-size:12.5px" href="<?php echo $url( [ 'edit' => (int) $e['id'], 'm' => $ym, 'session' => $session_id, 'd' => $e['starts_on'] ] ); ?>#cal-form">Edit</a>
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

    <?php
};

require EDUCBT_PRO_PATH . 'templates/portal/shell.php';
