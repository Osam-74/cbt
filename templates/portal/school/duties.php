<?php
/**
 * Teaching duties for a new session: look at every duty from the session that is ending, and choose which carry over.
 *
 *   /portal/school/duties/?to=<new session id>[&term=<term id>]
 *
 * The session is NOT switched until the principal confirms here, so there is never a moment when teachers have no duties.
 *
 * @var array<string,mixed> $educbt
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

use EduCBTPro\Core\Capabilities;
use EduCBTPro\Core\Gate;
use EduCBTPro\Services\AcademicYearService;
use EduCBTPro\Services\DutyCarryOverService;

$school_id = (int) $educbt['school_id'];
$flash     = \EduCBTPro\Frontend\PortalActions::flash();
$year      = new AcademicYearService();
$current   = $year->current_session( $school_id );
$to_id     = absint( $_GET['to'] ?? 0 );
$from_id   = absint( $_GET['from'] ?? 0 );
$term_id   = absint( $_GET['term'] ?? 0 );
$target    = null;
$source    = $current;

foreach ( $year->list_sessions( $school_id ) as $sess ) {
    if ( (int) $sess['id'] === $to_id ) {
        $target = $sess;
    }
    if ( $from_id > 0 && (int) $sess['id'] === $from_id ) {
        $source = $sess;
    }
}

// Two ways in. Starting a new session: "to" is the session about to begin, duties come from the current one, and confirming switches.
// Catching up: "to" is ALREADY the current session and "from" an earlier one, so confirming only carries duties over.
$catching_up = $current && $target && (int) $current['id'] === $to_id && $from_id > 0 && $source && (int) $source['id'] !== $to_id;

$educbt_title = 'Teaching duties';

$educbt_body = static function () use ( $educbt, $school_id, $flash, $current, $target, $to_id, $from_id, $source, $catching_up, $term_id ): void {
    $back = esc_url( home_url( '/portal/school/' ) );

    if ( ! Gate::allows( Capabilities::MANAGE_ACADEMIC_YEAR ) ) {
        echo '<section class="educbt-card"><h2>Teaching duties</h2><p class="educbt-flash educbt-flash--error">You do not have permission to start a new session.</p></section>';
        return;
    }

    if ( ! $target || ! $current || ( (int) $current['id'] === $to_id && ! $catching_up ) ) {
        echo '<section class="educbt-card"><h2>Teaching duties</h2><p class="educbt-muted">Choose the new session from <a href="' . $back . '">Start New Session/Term</a> on the Overview page first.</p></section>';
        return;
    }

    $rows  = ( new DutyCarryOverService() )->preview( $school_id, (int) $source['id'], $to_id );
    $carry = count( array_filter( $rows, static fn ( array $r ): bool => $r['carry'] ) );
    ?>
    <?php if ( ! empty( $flash['error'] ) ) : ?>
        <p class="educbt-flash educbt-flash--error"><?php echo esc_html( (string) $flash['error'] ); ?></p>
    <?php endif; ?>

    <section class="educbt-card educbt-duties">
        <h2>Teaching duties for <?php echo esc_html( (string) $target['title'] ); ?></h2>
        <p class="educbt-muted">
            Teachers are assigned to classes and subjects one session at a time. Tick the duties that carry on from
            <strong><?php echo esc_html( (string) $source['title'] ); ?></strong>. You can change any of them afterwards on the Staff page.
            Nothing from <?php echo esc_html( (string) $source['title'] ); ?> is removed.
        </p>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="educbt_switch_session_with_duties">
            <input type="hidden" name="session_id" value="<?php echo esc_attr( (string) $to_id ); ?>">
            <input type="hidden" name="from_session_id" value="<?php echo esc_attr( $catching_up ? (string) $from_id : '0' ); ?>">
            <input type="hidden" name="term_id" value="<?php echo esc_attr( (string) $term_id ); ?>">
            <?php wp_nonce_field( 'educbt_switch_session_with_duties' ); ?>

            <?php if ( empty( $rows ) ) : ?>
                <p class="educbt-muted">There are no teaching duties in <?php echo esc_html( (string) $source['title'] ); ?> to carry over.</p>
            <?php else : ?>
                <div class="educbt-duties__bar">
                    <label><input type="checkbox" id="educbt-duty-all" checked> Select all that can carry over</label>
                    <span class="educbt-muted" id="educbt-duty-count"><?php echo esc_html( $carry . ' of ' . count( $rows ) . ' selected' ); ?></span>
                </div>
                <div class="educbt-table-wrap">
                    <table class="educbt-table educbt-duties__table">
                        <thead>
                            <tr><th aria-label="Carry over"></th><th>Teacher</th><th>Duty</th><th>Class</th><th>Subject</th><th>Note</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ( $rows as $r ) : ?>
                            <tr class="<?php echo $r['carry'] ? '' : 'educbt-duties__blocked'; ?>">
                                <td>
                                    <input type="checkbox" class="educbt-duty-pick" name="duty_ids[]" value="<?php echo esc_attr( (string) $r['id'] ); ?>"
                                        aria-label="Carry over <?php echo esc_attr( $r['staff_name'] ); ?>"
                                        <?php echo $r['carry'] ? 'checked' : 'disabled'; ?>>
                                </td>
                                <td><strong><?php echo esc_html( $r['staff_name'] ); ?></strong></td>
                                <td><?php echo $r['assignment_type'] === 'class_teacher' ? 'Class teacher' : 'Subject teacher'; ?></td>
                                <td><?php echo esc_html( $r['class_name'] !== '' ? $r['class_name'] : 'None' ); ?></td>
                                <td><?php echo esc_html( $r['subject_name'] !== '' ? $r['subject_name'] : 'None' ); ?></td>
                                <td class="educbt-muted"><?php echo esc_html( $r['reason'] ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <div class="educbt-duties__actions">
                <?php if ( $catching_up ) : ?>
                    <button type="submit" class="educbt-btn educbt-btn--primary">Carry over the ticked duties</button>
                <?php else : ?>
                    <button type="submit" class="educbt-btn educbt-btn--primary">Start <?php echo esc_html( (string) $target['title'] ); ?> with the ticked duties</button>
                    <button type="submit" name="fresh" value="1" class="educbt-btn"
                        onclick="return confirm('Start <?php echo esc_js( (string) $target['title'] ); ?> with no teaching duties? You will assign every teacher again on the Staff page.');">Start with none</button>
                <?php endif; ?>
                <a class="educbt-btn" href="<?php echo $back; // phpcs:ignore WordPress.Security.EscapeOutput ?>">Cancel</a>
            </div>
        </form>
    </section>

    <script>
    (function () {
        var all = document.getElementById('educbt-duty-all'), count = document.getElementById('educbt-duty-count');
        var picks = Array.prototype.slice.call(document.querySelectorAll('.educbt-duty-pick:not([disabled])'));
        if (!all) { return; }
        function update() { var n = picks.filter(function (p) { return p.checked; }).length; count.textContent = n + ' of ' + <?php echo (int) count( $rows ); ?> + ' selected'; all.checked = n === picks.length && n > 0; }
        all.addEventListener('change', function () { picks.forEach(function (p) { p.checked = all.checked; }); update(); });
        picks.forEach(function (p) { p.addEventListener('change', update); });
    })();
    </script>
    <?php
};

require EDUCBT_PRO_PATH . 'templates/portal/shell.php';
