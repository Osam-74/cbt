<?php
/**
 * A student's own exam timetable — only papers for subjects they offer.
 *
 * @var array<string,mixed> $educbt
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$school_id  = (int) $educbt['school_id'];
$actor      = $educbt['scope']->actor();
$student_id = (int) $actor['id'];

$timetable = new \EduCBTPro\Services\TimetableService();
$lifecycle = new \EduCBTPro\Services\PaperLifecycleService();
// One list, one rule: every paper released to this student with its state. The same derivation the office sees, so the two agree.
$schedule  = $timetable->schedule_for_student( $school_id, $student_id, 60 );
$active    = $timetable->active_for_student( $school_id, $student_id );   // what can be opened right now (honours access gates)

$educbt_title = 'My Timetable';

$educbt_body = static function () use ( $schedule, $active, $lifecycle ): void {
    $by_state = [ 'live' => [], 'scheduled' => [], 'closed' => [] ];
    foreach ( $schedule as $p ) {
        $by_state[ (string) $p['lifecycle'] ][] = $p;
    }

    $when = static function ( array $p ): string {
        $start = wp_date( 'D j M, g:ia', strtotime( (string) $p['scheduled_at'] . ' UTC' ) );
        $raw   = (string) ( $p['closes_at'] ?? '' );
        if ( $raw !== '' && $raw !== '0000-00-00 00:00:00' ) {
            return $start . ' – ' . wp_date( 'g:ia', strtotime( $raw . ' UTC' ) );
        }
        return $start;
    };
    $attempt_words = [ 'in_progress' => 'In progress', 'submitted' => 'Submitted', 'graded' => 'Completed' ];

    if ( ! empty( $active ) ) : ?>
        <section class="educbt-card educbt-card--live" data-section="open-now">
            <h2>Open now</h2>
            <?php foreach ( $active as $p ) : ?>
                <div class="educbt-live">
                    <strong><?php echo esc_html( (string) $p['subject_name'] ); ?></strong>
                    <?php $paper = [ 'status' => 'published', 'scheduled_at' => $p['scheduled_at'], 'closes_at' => $p['closes_at'] ?? null, 'is_practice' => 0 ]; require EDUCBT_PRO_PATH . 'templates/portal/partials/paper-lifecycle-indicator.php'; ?>
                    <a class="educbt-btn educbt-btn--primary" href="<?php echo esc_url( home_url( '/portal/student/exam/' . (int) $p['id'] ) ); ?>">Open</a>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <section class="educbt-card" data-section="coming-up">
        <h2>Coming up</h2>
        <?php if ( empty( $by_state['scheduled'] ) && empty( $by_state['live'] ) ) : ?>
            <p class="educbt-muted">Nothing scheduled yet.</p>
        <?php else : ?>
            <table class="educbt-table">
                <thead><tr><th>Subject</th><th>Status</th><th>Date</th><th>Duration</th><th>Venue</th></tr></thead>
                <tbody>
                <?php foreach ( array_merge( $by_state['live'], $by_state['scheduled'] ) as $p ) : ?>
                    <tr data-paper="<?php echo esc_attr( (string) (int) $p['id'] ); ?>" data-lifecycle="<?php echo esc_attr( (string) $p['lifecycle'] ); ?>">
                        <td><?php echo esc_html( (string) $p['subject_name'] ); ?></td>
                        <td><?php $paper = $p; require EDUCBT_PRO_PATH . 'templates/portal/partials/paper-lifecycle-indicator.php'; ?></td>
                        <td><?php echo esc_html( $when( $p ) ); ?></td>
                        <td><?php echo esc_html( (string) round( (int) $p['duration_seconds'] / 60 ) ); ?> min</td>
                        <td><?php echo esc_html( (string) ( $p['venue'] ?: '—' ) ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <?php if ( ! empty( $by_state['closed'] ) ) : ?>
    <section class="educbt-card" data-section="closed">
        <h2>Closed</h2>
        <p class="educbt-muted" style="margin-bottom:8px">These papers have reached their closing time. They stay here so you can see they were held; they were not withdrawn.</p>
        <table class="educbt-table">
            <thead><tr><th>Subject</th><th>Status</th><th>Date</th><th>Your sitting</th></tr></thead>
            <tbody>
            <?php foreach ( $by_state['closed'] as $p ) : ?>
                <tr data-paper="<?php echo esc_attr( (string) (int) $p['id'] ); ?>" data-lifecycle="closed">
                    <td><?php echo esc_html( (string) $p['subject_name'] ); ?></td>
                    <td><?php $paper = $p; require EDUCBT_PRO_PATH . 'templates/portal/partials/paper-lifecycle-indicator.php'; ?></td>
                    <td><?php echo esc_html( $when( $p ) ); ?></td>
                    <td><?php echo esc_html( $attempt_words[ (string) ( $p['attempt_status'] ?? '' ) ] ?? 'Not taken' ); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php endif; ?>
    <?php
};

require EDUCBT_PRO_PATH . 'templates/portal/shell.php';
