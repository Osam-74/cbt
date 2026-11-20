<?php
/**
 * Plain-words notice for passages that will not reach the paper whole.
 * Expects $passage_warnings: the list returned by ExamPaperService::compose() under "warnings".
 */
defined( 'ABSPATH' ) || exit;
$passage_warnings = isset( $passage_warnings ) ? (array) $passage_warnings : [];
if ( empty( $passage_warnings ) ) { return; }
?>
<div class="educbt-notice educbt-notice--warn" role="alert" style="margin:12px 0;padding:10px 14px;border:1px solid #f0c36d;background:#fff8e6;border-radius:8px;font-size:.9rem">
    <strong>Check the comprehension passages</strong>
    <ul style="margin:6px 0 0 18px">
    <?php foreach ( $passage_warnings as $w ) : ?>
        <?php if ( ( $w['type'] ?? '' ) === 'passage_incomplete' ) : ?>
            <li>
                <?php
                echo esc_html( sprintf(
                    '"%1$s" will reach students with %2$d of its %3$d questions. The others are not approved yet, or have no correct answer marked. Approve or fix them, then fill this paper again.',
                    (string) ( $w['title'] ?? 'A passage' ),
                    (int) ( $w['in_paper'] ?? 0 ),
                    (int) ( $w['written'] ?? 0 )
                ) );
                ?>
            </li>
        <?php elseif ( ( $w['type'] ?? '' ) === 'paper_short' ) : ?>
            <li>
                <?php
                echo esc_html( sprintf(
                    'Each student should get %1$d questions, but passages are never split, so some students will get %2$d fewer. Change the number of questions, or add standalone questions so the total can be met exactly.',
                    (int) ( $w['per_student'] ?? 0 ),
                    (int) ( $w['short_by'] ?? 0 )
                ) );
                ?>
            </li>
        <?php endif; ?>
    <?php endforeach; ?>
    </ul>
</div>
