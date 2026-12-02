<?php
/**
 * The buttons for one paper: only those that make sense for its state and for this person.
 *
 * The state comes from PaperLifecycleService, the same call the status indicator uses, so the two can never disagree. The
 * confirmation text is built here, from the real number of students writing, and only for a paper that offers Unpublish.
 *
 * @var array<string,mixed> $paper     the exam_papers row (with series_type / composed when known)
 * @var int                 $attempts  attempts of any kind on it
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
// Every action is an icon-only button except Publish, the one action that is a step forward and so keeps its words.
// Each icon has a tooltip (title), a screen-reader name (aria-label) and visually hidden text, so nothing depends on the picture alone.
$lc_icons = [
    'recompose'    => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12a9 9 0 1 1-3-6.7"/><path d="M21 4v5h-5"/></svg>',
    'view_details' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M1.5 12S5.5 5 12 5s10.5 7 10.5 7-4 7-10.5 7S1.5 12 1.5 12z"/><circle cx="12" cy="12" r="3"/></svg>',
    'reschedule'   => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4.5" width="18" height="16" rx="2"/><path d="M3 9.5h18M8 3v3M16 3v3"/><path d="M12 13v3l2 1"/></svg>',
    'view_progress'=> '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12h4l2.5-6 4 12 2.5-6H21"/></svg>',
    'view_attempts'=> '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 11l2 2 4-4"/><rect x="4" y="3.5" width="16" height="17" rx="2"/></svg>',
    'retake'       => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 0 1 15.5-6.2L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-15.5 6.2L3 16"/><path d="M3 21v-5h5"/></svg>',
    'unpublish'    => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M1.5 12S5.5 5 12 5c2 0 3.8.7 5.3 1.7M22.5 12s-4 7-10.5 7c-2 0-3.8-.7-5.3-1.7"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/><path d="M3 3l18 18"/></svg>',
    'delete'       => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16"/><path d="M9 7V4h6v3"/><path d="M6 7l1 13h10l1-13"/><path d="M10 11v6M14 11v6"/></svg>',
];
?>
<span class="educbt-actions" role="group" aria-label="Paper actions">
<?php
foreach ( $lc_actions as $lc_action ) :
    switch ( $lc_action ) :
        case \EduCBTPro\Services\PaperLifecycleService::ACTION_RECOMPOSE :
            $lc_lbl = (int) ( $paper['composed'] ?? 0 ) > 0 ? 'Recompose: refresh the question pool from the approved questions' : 'Compose: draw the questions for this paper from the approved bank';
            ?>
            <form method="post" action="<?php echo $lc_post; ?>" class="educbt-actions__form" data-lc-action="recompose"
                  onsubmit="return confirm('Recompose this paper? This will refresh the question pool from all approved questions.');">
                <input type="hidden" name="action" value="educbt_recompose_paper">
                <input type="hidden" name="paper_id" value="<?php echo esc_attr( (string) $lc_id ); ?>">
                <?php wp_nonce_field( 'educbt_recompose_paper' ); ?>
                <button type="submit" class="educbt-ibtn" title="<?php echo esc_attr( $lc_lbl ); ?>" data-tip="<?php echo esc_attr( $lc_lbl ); ?>" aria-label="<?php echo esc_attr( (int) ( $paper['composed'] ?? 0 ) > 0 ? 'Recompose' : 'Compose' ); ?>"><?php echo $lc_icons['recompose'] . '<span class="educbt-sr">' . esc_html( (int) ( $paper['composed'] ?? 0 ) > 0 ? 'Recompose' : 'Compose' ) . '</span>'; ?></button>
            </form>
            <?php
            break;
        case \EduCBTPro\Services\PaperLifecycleService::ACTION_PUBLISH :
            ?>
            <form method="post" action="<?php echo $lc_post; ?>" class="educbt-actions__form" data-lc-action="publish">
                <input type="hidden" name="action" value="educbt_publish_paper">
                <input type="hidden" name="paper_id" value="<?php echo esc_attr( (string) $lc_id ); ?>">
                <?php wp_nonce_field( 'educbt_publish_paper' ); ?>
                <button type="submit" class="educbt-btn educbt-btn--primary educbt-btn--sm">Publish</button>
            </form>
            <?php
            break;
        case \EduCBTPro\Services\PaperLifecycleService::ACTION_VIEW :
            ?>
            <a class="educbt-ibtn" data-lc-action="view_details" href="<?php echo esc_url( $lc_tt ); ?>" title="View details: open this paper's schedule and settings" data-tip="View details: open this paper's schedule and settings" aria-label="View details"><?php echo $lc_icons['view_details']; ?><span class="educbt-sr">View details</span></a>
            <?php
            break;
        case \EduCBTPro\Services\PaperLifecycleService::ACTION_RESCHEDULE :
            ?>
            <a class="educbt-ibtn" data-lc-action="reschedule" href="<?php echo esc_url( $lc_tt ); ?>" title="Reschedule: change when this paper opens and closes" data-tip="Reschedule: change when this paper opens and closes" aria-label="Reschedule"><?php echo $lc_icons['reschedule']; ?><span class="educbt-sr">Reschedule</span></a>
            <?php
            break;
        case \EduCBTPro\Services\PaperLifecycleService::ACTION_PROGRESS :
            ?>
            <a class="educbt-ibtn" data-lc-action="view_progress" href="<?php echo esc_url( home_url( '/portal/exams/invigilate/?subject=' . (int) ( $paper['subject_id'] ?? 0 ) ) ); ?>" title="View progress: watch who is writing right now" data-tip="View progress: watch who is writing right now" aria-label="View progress"><?php echo $lc_icons['view_progress']; ?><span class="educbt-sr">View progress</span></a>
            <?php
            break;
        case \EduCBTPro\Services\PaperLifecycleService::ACTION_ATTEMPTS :
            ?>
            <a class="educbt-ibtn" data-lc-action="view_attempts" href="<?php echo esc_url( home_url( '/portal/exams/sessions/?paper=' . $lc_id ) ); ?>" title="View attempts: see every student's sitting and result" data-tip="View attempts: see every student's sitting and result" aria-label="View attempts"><?php echo $lc_icons['view_attempts']; ?><span class="educbt-sr">View attempts</span></a>
            <?php
            break;
        case \EduCBTPro\Services\PaperLifecycleService::ACTION_RETAKE :
            ?>
            <a class="educbt-ibtn" data-lc-action="retake" href="<?php echo esc_url( $lc_tt ); ?>" title="Retake: the whole class sits this paper again. The first sitting and every mark are kept" data-tip="Retake: the whole class sits this paper again. The first sitting and every mark are kept" aria-label="Retake"><?php echo $lc_icons['retake']; ?><span class="educbt-sr">Retake</span></a>
            <?php
            break;
        case \EduCBTPro\Services\PaperLifecycleService::ACTION_UNPUBLISH :
            ?>
            <form method="post" action="<?php echo $lc_post; ?>" class="educbt-actions__form" data-lc-action="unpublish"
                  data-live="<?php echo $lc_state === \EduCBTPro\Core\ExamClock::STATE_LIVE ? '1' : '0'; ?>"
                  onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( $lc_confirm ) ); ?>);">
                <input type="hidden" name="action" value="educbt_unpublish_paper">
                <input type="hidden" name="paper_id" value="<?php echo esc_attr( (string) $lc_id ); ?>">
                <input type="hidden" name="confirmed" value="1">
                <?php wp_nonce_field( 'educbt_unpublish_paper' ); ?>
                <button type="submit" class="educbt-ibtn educbt-ibtn--warn" title="Unpublish: take this paper away from students. Nothing is deleted" data-tip="Unpublish: take this paper away from students. Nothing is deleted" aria-label="Unpublish"><?php echo $lc_icons['unpublish']; ?><span class="educbt-sr">Unpublish</span></button>
            </form>
            <?php
            break;
        case \EduCBTPro\Services\PaperLifecycleService::ACTION_DELETE :
            ?>
            <form method="post" action="<?php echo $lc_post; ?>" class="educbt-actions__form" data-lc-action="delete"
                  onsubmit="return confirm('Delete this paper? This cannot be undone.');">
                <input type="hidden" name="action" value="educbt_delete_paper">
                <input type="hidden" name="paper_id" value="<?php echo esc_attr( (string) $lc_id ); ?>">
                <?php wp_nonce_field( 'educbt_delete_paper' ); ?>
                <button type="submit" class="educbt-ibtn educbt-ibtn--danger" title="Delete: remove this paper (only possible before anyone has started)" data-tip="Delete: remove this paper (only possible before anyone has started)" aria-label="Delete"><?php echo $lc_icons['delete']; ?><span class="educbt-sr">Delete</span></button>
            </form>
            <?php
            break;
    endswitch;
endforeach;
?>
</span>
