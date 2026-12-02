<?php
/**
 * The Publish confirmation for one paper: what is about to be released, and the timings, editable.
 *
 * Confirming posts to the same handler as Publish always did (educbt_publish_paper). That handler saves the three timings through
 * ExamPaperService::save_schedule(), the routine Reschedule also uses, so what is saved here is exactly what the timetable and the
 * student portal read. The dialog is a native <dialog>: closed it takes no space; opened it is modal, traps focus and closes on Escape.
 *
 * @var array{id:int,subject:string,class:string,eligible:int,opens:string,minutes:int,closes:string} $pm
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$pm_id = (int) $pm['id'];
?>
<dialog class="educbt-pubmodal" id="educbt-pub-<?php echo esc_attr( (string) $pm_id ); ?>" aria-labelledby="educbt-pub-h-<?php echo esc_attr( (string) $pm_id ); ?>" data-pub-modal="<?php echo esc_attr( (string) $pm_id ); ?>">
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="educbt-form educbt-pubmodal__form" data-pub-form>
        <input type="hidden" name="action" value="educbt_publish_paper">
        <input type="hidden" name="paper_id" value="<?php echo esc_attr( (string) $pm_id ); ?>">
        <?php wp_nonce_field( 'educbt_publish_paper' ); ?>

        <h3 id="educbt-pub-h-<?php echo esc_attr( (string) $pm_id ); ?>" class="educbt-pubmodal__title">Publish this paper?</h3>
        <p class="educbt-pubmodal__lead">Students will see it from the opening time below. It does not open early, and nothing is deleted.</p>

        <dl class="educbt-pubmodal__facts">
            <div><dt>Subject</dt><dd data-pub-fact="subject"><?php echo esc_html( $pm['subject'] ); ?></dd></div>
            <div><dt>Class</dt><dd data-pub-fact="class"><?php echo esc_html( $pm['class'] !== '' ? $pm['class'] : 'Not set' ); ?></dd></div>
            <div><dt>Students who can sit it</dt><dd data-pub-fact="eligible"><?php echo esc_html( (string) $pm['eligible'] ); ?></dd></div>
        </dl>

        <div class="educbt-pubmodal__fields">
            <div>
                <label for="pub-open-<?php echo esc_attr( (string) $pm_id ); ?>">Opens at (date &amp; time)</label>
                <input type="datetime-local" id="pub-open-<?php echo esc_attr( (string) $pm_id ); ?>" name="new_scheduled_at" value="<?php echo esc_attr( $pm['opens'] ); ?>" required>
            </div>
            <div>
                <label for="pub-dur-<?php echo esc_attr( (string) $pm_id ); ?>">Each student's time (minutes)</label>
                <input type="number" id="pub-dur-<?php echo esc_attr( (string) $pm_id ); ?>" name="duration_minutes" min="5" max="300" step="5" value="<?php echo esc_attr( (string) $pm['minutes'] ); ?>" required>
            </div>
            <div>
                <label for="pub-close-<?php echo esc_attr( (string) $pm_id ); ?>">Paper closes at</label>
                <input type="datetime-local" id="pub-close-<?php echo esc_attr( (string) $pm_id ); ?>" name="closes_at" value="<?php echo esc_attr( $pm['closes'] ); ?>">
                <small class="educbt-muted">Nobody can start after this, and anyone still writing is submitted at this time. Leave blank to close at the end of the opening day.</small>
            </div>
        </div>

        <div class="educbt-pubmodal__actions">
            <button type="button" class="educbt-btn educbt-btn--sm educbt-btn--more" data-pub-cancel>Cancel</button>
            <button type="submit" class="educbt-btn educbt-btn--sm educbt-btn--primary" data-pub-confirm>Publish</button>
        </div>
    </form>
</dialog>
