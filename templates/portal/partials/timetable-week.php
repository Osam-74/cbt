<?php
/**
 * A read-only week of lessons for a dashboard: periods across the top, days down the left (the same board as the Class Timetable page).
 *
 * @var array<int,array<string,mixed>> $tt_periods  Periods in order (id, name, start_time, end_time, is_break).
 * @var array<int,array<int,array<string,mixed>>> $tt_slot  [weekday][period_id] => lesson (subject_name, class_name?, teacher_name?, room).
 * @var string $tt_label  Accessible name for the table.
 * @var bool   $tt_show_class  Show the class in each cell (a teacher teaches several classes).
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
$wd   = [ 1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday' ];
$days = [ 1, 2, 3, 4, 5 ];
foreach ( $tt_slot as $d => $_ ) { if ( (int) $d > 5 ) { $days = [ 1, 2, 3, 4, 5, 6, 7 ]; break; } }
$today = (int) wp_date( 'N' );
?>
<div class="tt-scroll"><table class="tt-board tt-board--readonly" aria-label="<?php echo esc_attr( $tt_label ); ?>">
    <thead><tr>
        <th class="tt-corner" scope="col">Day</th>
        <?php foreach ( $tt_periods as $p ) : $brk = (int) $p['is_break'] === 1; ?>
            <th scope="col" class="<?php echo $brk ? 'tt-brk' : ''; ?>">
                <span class="tt-pname"><?php echo esc_html( (string) $p['name'] ); ?></span>
                <span class="tt-ptime"><?php echo esc_html( substr( (string) $p['start_time'], 0, 5 ) . ' - ' . substr( (string) $p['end_time'], 0, 5 ) ); ?></span>
            </th>
        <?php endforeach; ?>
    </tr></thead>
    <tbody>
    <?php foreach ( $days as $d ) : ?>
        <tr data-day="<?php echo esc_attr( (string) $d ); ?>"<?php echo $d === $today ? ' class="tt-today"' : ''; ?>>
            <th scope="row" class="tt-day"><?php echo esc_html( $wd[ $d ] ); ?><?php echo $d === $today ? ' <span class="educbt-muted">(today)</span>' : ''; ?></th>
            <?php foreach ( $tt_periods as $p ) :
                $brk = (int) $p['is_break'] === 1; $l = $tt_slot[ $d ][ (int) $p['id'] ] ?? null; ?>
                <?php if ( $brk ) : ?>
                    <td class="tt-brk"><span><?php echo esc_html( (string) $p['name'] ); ?></span></td>
                <?php else : ?>
                    <td class="tt-cell <?php echo $l ? 'has-lesson' : ''; ?>">
                        <?php if ( $l ) : ?>
                            <span class="tt-lesson"><?php echo esc_html( (string) $l['subject_name'] ); ?></span>
                            <?php $sub = $tt_show_class ? (string) ( $l['class_name'] ?? '' ) : (string) ( $l['teacher_name'] ?? '' );
                                  $sub = trim( $sub . ( ( $l['room'] ?? '' ) !== '' ? ' · ' . $l['room'] : '' ) ); ?>
                            <?php if ( $sub !== '' ) : ?><span class="tt-sub"><?php echo esc_html( $sub ); ?></span><?php endif; ?>
                        <?php endif; ?>
                    </td>
                <?php endif; ?>
            <?php endforeach; ?>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
