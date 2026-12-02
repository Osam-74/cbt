<?php
/**
 * The buttons for one paper: only those that make sense for its state and for this person, as plain words (not icons), because the
 * people using this are not all technical.
 *
 * Two buttons are visible: ONE main button (chosen by PaperLifecycleService::split_actions) and "More". Everything else is behind More.
 * This partial prints the main button and the More toggle; the remaining buttons are collected in $lc_more_html for papers.php to place
 * in a panel directly under the row.
 *
 * The state comes from PaperLifecycleService, the same call the status indicator uses, so the two can never disagree. The
 * confirmation text is built here, from the real number of students writing, and only for a paper that offers Unpublish.
 *
 * @var array<string,mixed> $paper     the exam_papers row (with series_type / composed when known)
 * @var int                 $attempts  attempts of any kind on it
 * @out string               $lc_more_html  the buttons that sit under "More" (empty when there are none)
 * @out string               $lc_more_id    the id of that panel
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$lc_service = new \EduCBTPro\Services\PaperLifecycleService();
$lc_state   = $lc_service->state( $paper );
$lc_can     = static fn( string $cap ): bool => \EduCBTPro\Core\Gate::allows( $cap );
$lc_actions = $lc_service->actions( $paper, (int) $attempts, $lc_can );
$lc_id      = (int) $paper['id'];
$lc_series  = (int) ( $paper['series_id'] ?? 0 );
$lc_is_ca   = (int) ( $paper['is_practice'] ?? 0 ) === 1 || (string) ( $paper['series_type'] ?? 'examination' ) === 'ca_test';
$lc_tt      = home_url( '/portal/exams/timetable/' . ( $lc_series > 0 ? '?series=' . $lc_series : '' ) );
$lc_post    = esc_url( admin_url( 'admin-post.php' ) );

// The words of the confirmation come from the server, from the real number of students writing right now.
$lc_preview = in_array( \EduCBTPro\Services\PaperLifecycleService::ACTION_UNPUBLISH, $lc_actions, true )
    ? $lc_service->withdrawal_preview( (int) $paper['school_id'], $lc_id )
    : null;
$lc_confirm = $lc_preview
    ? ( $lc_state === \EduCBTPro\Core\ExamClock::STATE_LIVE ? 'Unpublish a LIVE ' . ( $lc_is_ca ? 'test' : 'exam' ) . "?\n\n" : 'Unpublish this ' . ( $lc_is_ca ? 'test' : 'exam' ) . "?\n\n" ) . $lc_preview['message']
    : '';
?>
<?php
$lc_split = $lc_service->split_actions( $paper, $lc_actions );
$lc_more_extra = isset( $lc_more_extra ) ? (bool) $lc_more_extra : false;   // set by the list when the panel also holds the access code

// What each action is called, how it is drawn and the sentence that explains it (shown on hover as before).
$lc_labels = [
    'recompose'     => [ (int) ( $paper['composed'] ?? 0 ) > 0 ? 'Recompose' : 'Compose', (int) ( $paper['composed'] ?? 0 ) > 0 ? 'Recompose: refresh the question pool from the approved questions' : 'Compose: draw the questions for this paper from the approved bank' ],
    'publish'       => [ 'Publish', 'Publish: release this paper to students at its opening time' ],
    'view_details'  => [ 'View details', "View details: open this paper's schedule and settings" ],
    'reschedule'    => [ 'Reschedule', 'Reschedule: change when this paper opens and closes' ],
    'view_progress' => [ 'View progress', 'View progress: watch who is writing right now' ],
    'view_attempts' => [ 'View attempts', "View attempts: see every student's sitting and result" ],
    'retake'        => [ 'Retake', 'Retake: the whole class sits this paper again. The first sitting and every mark are kept' ],
    'unpublish'     => [ 'Unpublish', 'Unpublish: take this paper away from students. Nothing is deleted' ],
    'delete'        => [ 'Delete', 'Delete: remove this paper (only possible before anyone has started)' ],
];

/**
 * One button as HTML. $main is true for the single main button (solid green) and false inside More (outlined).
 * Buttons that change something are small forms with their own confirmation; the rest are links.
 */
$lc_button = static function ( string $action, bool $main ) use ( $lc_labels, $lc_id, $lc_post, $lc_tt, $lc_state, $lc_confirm, $paper ): string {
    [ $label, $tip ] = $lc_labels[ $action ];
    $cls = 'educbt-btn educbt-btn--sm ' . ( $main ? 'educbt-btn--primary' : 'educbt-btn--more' );
    if ( ! $main && $action === 'unpublish' ) { $cls .= ' educbt-btn--warn'; }
    if ( ! $main && $action === 'delete' )    { $cls .= ' educbt-btn--danger'; }
    $attrs = ' class="' . esc_attr( $cls ) . '" title="' . esc_attr( $tip ) . '" data-tip="' . esc_attr( $tip ) . '"';

    $link = [
        'view_details'  => $lc_tt,
        'reschedule'    => $lc_tt,
        'retake'        => $lc_tt,
        'view_progress' => home_url( '/portal/exams/invigilate/?subject=' . (int) ( $paper['subject_id'] ?? 0 ) ),
        'view_attempts' => home_url( '/portal/exams/sessions/?paper=' . $lc_id ),
    ];
    if ( isset( $link[ $action ] ) ) {
        return '<a' . $attrs . ' data-lc-action="' . esc_attr( $action ) . '" href="' . esc_url( $link[ $action ] ) . '">' . esc_html( $label ) . '</a>';
    }

    $handler = [ 'recompose' => 'educbt_recompose_paper', 'publish' => 'educbt_publish_paper', 'unpublish' => 'educbt_unpublish_paper', 'delete' => 'educbt_delete_paper' ][ $action ];
    $ask = [
        'recompose' => 'Recompose this paper? This will refresh the question pool from all approved questions.',
        'delete'    => 'Delete this paper? This cannot be undone.',
        'unpublish' => $lc_confirm,
    ][ $action ] ?? '';
    $form  = '<form method="post" action="' . $lc_post . '" class="educbt-actions__form" data-lc-action="' . esc_attr( $action ) . '"';
    if ( $action === 'unpublish' ) { $form .= ' data-live="' . ( $lc_state === \EduCBTPro\Core\ExamClock::STATE_LIVE ? '1' : '0' ) . '"'; }
    if ( $ask !== '' ) { $form .= ' onsubmit="return confirm(' . esc_attr( wp_json_encode( $ask ) ) . ');"'; }
    $form .= '><input type="hidden" name="action" value="' . esc_attr( $handler ) . '">'
           . '<input type="hidden" name="paper_id" value="' . esc_attr( (string) $lc_id ) . '">'
           . ( $action === 'unpublish' ? '<input type="hidden" name="confirmed" value="1">' : '' )
           . wp_nonce_field( $handler, '_wpnonce', true, false )
           . '<button type="submit"' . $attrs . '>' . esc_html( $label ) . '</button></form>';
    return $form;
};

// The panel under the row: the other buttons, in a sensible reading order, each in words.
$lc_more_id   = 'educbt-more-' . $lc_id;
$lc_more_html = '';
foreach ( $lc_split['more'] as $lc_a ) {
    $lc_more_html .= $lc_button( $lc_a, false );
}
?>
<span class="educbt-actions" role="group" aria-label="Paper actions">
    <?php if ( $lc_split['primary'] !== null ) { echo $lc_button( $lc_split['primary'], true ); } ?>
    <?php if ( $lc_more_html !== '' || ( isset( $lc_more_extra ) && $lc_more_extra ) ) : ?>
        <button type="button" class="educbt-btn educbt-btn--sm educbt-more-toggle" data-more-toggle="<?php echo esc_attr( $lc_more_id ); ?>" aria-expanded="false" aria-controls="<?php echo esc_attr( $lc_more_id ); ?>" title="Show the other actions for this paper" data-tip="Show the other actions for this paper">More <span class="educbt-more-caret" aria-hidden="true"></span></button>
    <?php endif; ?>
</span>
