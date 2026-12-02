<?php
/**
 * The status indicator for one paper: Unpublished / Scheduled / Live / Closed. Never conveyed by a button label alone.
 *
 * Reads the paper row and derives the state through PaperLifecycleService, the same call the buttons use, so the status shown beside
 * a paper and the buttons offered for it can never disagree.
 *
 * @var array<string,mixed> $paper   the exam_papers row
 * @var int|null            $lc_writing  OPTIONAL. Students writing it now. Set only by the office's list; students never see it.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$lc_service = new \EduCBTPro\Services\PaperLifecycleService();
$lc_state   = $lc_service->state( $paper );
$lc_ind     = $lc_service->indicator( $lc_state );
?>
<span class="educbt-lifecycle educbt-lifecycle--<?php echo esc_attr( $lc_ind['css'] ); ?>" data-lifecycle="<?php echo esc_attr( $lc_state ); ?>" title="<?php echo esc_attr( $lc_ind['hint'] ); ?>">
    <span class="educbt-lifecycle__dot" aria-hidden="true"></span><?php echo esc_html( $lc_ind['label'] ); ?>
</span>
<?php if ( $lc_state === \EduCBTPro\Core\ExamClock::STATE_LIVE && isset( $lc_writing ) && (int) $lc_writing > 0 ) : ?>
    <span class="educbt-muted" style="font-size:.78rem" data-active-attempts="<?php echo esc_attr( (string) (int) $lc_writing ); ?>"><?php echo esc_html( (int) $lc_writing . ' writing' ); ?></span>
<?php endif; ?>
