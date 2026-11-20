<?php
/**
 * Enrolled students by class, stacked by gender. Server-drawn SVG (no chart library, so it also prints), with hover and keyboard
 * focus tooltips. A visually hidden table carries the same numbers for screen readers.
 *
 * @var array<int,array{class_id:int,name:string,male:int,female:int,unknown:int,total:int}> $pop_classes
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
$pop_t   = \EduCBTPro\Services\PopulationService::totals( $pop_classes );
$pop_max = max( 1, ...array_map( static fn( $c ) => (int) $c['total'], $pop_classes ) );
// A "nice" top for the axis: 5, 10, 20, 25, 50, 100...
$pop_top = 5; foreach ( [ 5, 10, 20, 25, 50, 100, 200, 250, 500, 1000, 2000, 5000 ] as $step ) { $pop_top = $step; if ( $step >= $pop_max ) { break; } }
if ( $pop_top < $pop_max ) { $pop_top = (int) ( ceil( $pop_max / 100 ) * 100 ); }
$pop_has_unknown = $pop_t['unknown'] > 0;

$n       = count( $pop_classes );
$slot    = 64;                         // width per class
$maxlen  = 22;                         // longer names are shortened on the axis; the tooltip and screen-reader label keep the full name
$short   = static fn( string $t ): string => mb_strlen( $t ) > $maxlen ? mb_substr( $t, 0, $maxlen - 1 ) . '…' : $t;
$longest = 1; foreach ( $pop_classes as $c ) { $longest = max( $longest, mb_strlen( $short( (string) $c['name'] ) ) ); }
// A label turned -38 degrees takes about (chars * 6.4px * sin 38deg) of height; leave room for the colour tick and padding.
$bot     = (int) min( 150, max( 58, 30 + $longest * 6.4 * 0.62 ) );
// The first label slants to the LEFT of its bar, so the left gutter must hold its horizontal reach (chars * ~6.4px * cos 38deg),
// less the half-slot of empty space that already sits left of the first bar.
$first_len = mb_strlen( $short( (string) ( $pop_classes[0]['name'] ?? '' ) ) );
$reach     = (int) ceil( $first_len * 6.4 * 0.79 );
$left      = max( 44, $reach - (int) ( ( $slot - 36 ) / 2 ) - (int) ( 36 / 2 ) + 18 );
$right     = 14; $top = 22;
$w       = $left + $right + max( 6, $n ) * $slot;
$h       = 250 + $bot;
$plot_h  = 220;
$h       = $top + $plot_h + $bot;
$bar_w   = 36;
$y       = static fn( float $v ): float => $top + $plot_h - ( $v / $pop_top ) * $plot_h;
// One accent per class, repeating. The male/female colours still carry the meaning; the accent only helps the eye find a class.
$accents = [ '#2f7d4f', '#2b7bb9', '#e0803a', '#8e5bb5', '#d1495b', '#1f9e9a', '#c9a227', '#5b6bd6' ];
?>
<div class="pop-chart" data-pop-chart>
    <div class="pop-legend" aria-hidden="true">
        <span><i style="background:linear-gradient(135deg,#43a56b,#1f6b41)"></i> Male <b><?php echo esc_html( (string) $pop_t['male'] ); ?></b></span>
        <span><i style="background:linear-gradient(135deg,#f5c25b,#e08a1e)"></i> Female <b><?php echo esc_html( (string) $pop_t['female'] ); ?></b></span>
        <?php if ( $pop_has_unknown ) : ?><span><i style="background:#aab3ad"></i> Not stated <b><?php echo esc_html( (string) $pop_t['unknown'] ); ?></b></span><?php endif; ?>
        <span class="pop-legend__total">Total enrolled <b><?php echo esc_html( (string) $pop_t['total'] ); ?></b></span>
    </div>
    <div class="pop-scroll">
        <div class="pop-stage" style="min-width:<?php echo (int) ( $left + $right + max( 3, $n ) * 46 ); ?>px">
            <svg viewBox="0 0 <?php echo (int) $w; ?> <?php echo (int) $h; ?>" width="100%" role="img" aria-label="Enrolled students by class and gender" focusable="false">
                <defs>
                    <linearGradient id="pop-g-male" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#43a56b"/><stop offset="1" stop-color="#1f6b41"/></linearGradient>
                    <linearGradient id="pop-g-female" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#f5c25b"/><stop offset="1" stop-color="#e08a1e"/></linearGradient>
                    <linearGradient id="pop-g-unknown" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#c3cbc6"/><stop offset="1" stop-color="#9aa59e"/></linearGradient>
                </defs>
                <?php foreach ( [ 0, .25, .5, .75, 1 ] as $g ) : $gy = $y( $pop_top * $g ); ?>
                    <line x1="<?php echo (int) $left; ?>" x2="<?php echo (int) ( $w - $right ); ?>" y1="<?php echo esc_attr( (string) round( $gy, 1 ) ); ?>" y2="<?php echo esc_attr( (string) round( $gy, 1 ) ); ?>" stroke="<?php echo $g === 0 ? '#c9d3cd' : '#e8eeea'; ?>" stroke-width="1"/>
                    <text x="<?php echo (int) ( $left - 8 ); ?>" y="<?php echo esc_attr( (string) round( $gy + 4, 1 ) ); ?>" text-anchor="end" font-size="11" fill="#69766c"><?php echo esc_html( (string) round( $pop_top * $g ) ); ?></text>
                <?php endforeach; ?>
                <?php foreach ( $pop_classes as $i => $c ) :
                    $x   = $left + $i * $slot + ( $slot - $bar_w ) / 2;
                    $yb  = $y( 0 );
                    $segs = [ [ 'male', 'url(#pop-g-male)' ], [ 'female', 'url(#pop-g-female)' ], [ 'unknown', 'url(#pop-g-unknown)' ] ];
                    $accent = $accents[ $i % count( $accents ) ];
                    $cum = 0; ?>
                    <g class="pop-bar" tabindex="0" data-accent="<?php echo esc_attr( $accent ); ?>" data-name="<?php echo esc_attr( $c['name'] ); ?>" data-male="<?php echo esc_attr( (string) $c['male'] ); ?>" data-female="<?php echo esc_attr( (string) $c['female'] ); ?>" data-unknown="<?php echo esc_attr( (string) $c['unknown'] ); ?>" data-total="<?php echo esc_attr( (string) $c['total'] ); ?>"
                       aria-label="<?php echo esc_attr( $c['name'] . ': ' . $c['total'] . ' students, ' . $c['male'] . ' male, ' . $c['female'] . ' female' . ( $c['unknown'] ? ', ' . $c['unknown'] . ' not stated' : '' ) ); ?>">
                        <rect x="<?php echo (int) ( $left + $i * $slot ); ?>" y="<?php echo (int) $top; ?>" width="<?php echo (int) $slot; ?>" height="<?php echo (int) $plot_h; ?>" fill="transparent" class="pop-hit"/>
                        <?php foreach ( $segs as [ $key, $col ] ) : $v = (int) $c[ $key ]; if ( $v <= 0 ) { continue; }
                            $y1 = $y( $cum + $v ); $hh = $y( $cum ) - $y1; $cum += $v; ?>
                            <rect x="<?php echo esc_attr( (string) round( $x, 1 ) ); ?>" y="<?php echo esc_attr( (string) round( $y1, 1 ) ); ?>" width="<?php echo (int) $bar_w; ?>" height="<?php echo esc_attr( (string) round( $hh, 1 ) ); ?>" fill="<?php echo esc_attr( $col ); ?>" rx="2" class="pop-seg"/>
                            <?php if ( $hh >= 15 ) : ?><text x="<?php echo esc_attr( (string) round( $x + $bar_w / 2, 1 ) ); ?>" y="<?php echo esc_attr( (string) round( $y1 + $hh / 2 + 4, 1 ) ); ?>" text-anchor="middle" font-size="11" font-weight="600" fill="#fff" pointer-events="none"><?php echo esc_html( (string) $v ); ?></text><?php endif; ?>
                        <?php endforeach; ?>
                        <text x="<?php echo esc_attr( (string) round( $x + $bar_w / 2, 1 ) ); ?>" y="<?php echo esc_attr( (string) round( $y( $c['total'] ) - 5, 1 ) ); ?>" text-anchor="middle" font-size="11.5" font-weight="700" fill="#152019" pointer-events="none"><?php echo esc_html( (string) $c['total'] ); ?></text>
<?php $lx = round( $x + $bar_w / 2, 1 ); $ly = $top + $plot_h + 16; ?>
                        <rect x="<?php echo esc_attr( (string) round( $x, 1 ) ); ?>" y="<?php echo (int) ( $top + $plot_h + 2 ); ?>" width="<?php echo (int) $bar_w; ?>" height="4" rx="2" fill="<?php echo esc_attr( $accent ); ?>" pointer-events="none"/>
                        <text class="pop-xlabel" transform="translate(<?php echo esc_attr( (string) $lx ); ?>,<?php echo (int) $ly; ?>) rotate(-38)" text-anchor="end" font-size="12" font-weight="600" fill="#2a3a31" pointer-events="none"><?php echo esc_html( $short( (string) $c['name'] ) ); ?></text>
                    </g>
                <?php endforeach; ?>
            </svg>
            <div class="pop-tip" role="status" aria-live="polite" hidden></div>
        </div>
    </div>
    <table class="pop-sr-only">
        <caption>Enrolled students by class and gender</caption>
        <thead><tr><th>Class</th><th>Male</th><th>Female</th><?php if ( $pop_has_unknown ) : ?><th>Not stated</th><?php endif; ?><th>Total</th></tr></thead>
        <tbody><?php foreach ( $pop_classes as $c ) : ?><tr><th><?php echo esc_html( $c['name'] ); ?></th><td><?php echo esc_html( (string) $c['male'] ); ?></td><td><?php echo esc_html( (string) $c['female'] ); ?></td><?php if ( $pop_has_unknown ) : ?><td><?php echo esc_html( (string) $c['unknown'] ); ?></td><?php endif; ?><td><?php echo esc_html( (string) $c['total'] ); ?></td></tr><?php endforeach; ?></tbody>
    </table>
</div>
<style>
    /* Visually hidden but read aloud. Defined here so it never depends on the theme providing a screen-reader class. */
    .pop-chart { position:relative; overflow:hidden; }
    .pop-sr-only { position:absolute !important; width:1px; height:1px; margin:-1px; padding:0; border:0; overflow:hidden; clip:rect(0 0 0 0); clip-path:inset(50%); white-space:nowrap; left:0; top:0; }
    .pop-legend { display:flex; flex-wrap:wrap; gap:6px 18px; align-items:center; margin:0 0 8px; font-size:13px; color:#37453d; }
    .pop-legend i { display:inline-block; width:12px; height:12px; border-radius:4px; margin-right:5px; vertical-align:-1px; }
    .pop-legend b { margin-left:3px; color:#152019; }
    .pop-legend__total { margin-left:auto; }
    .pop-scroll { overflow-x:auto; }
    .pop-stage { position:relative; }
    .pop-stage svg { display:block; width:100%; height:auto; max-height:520px; }
    .pop-xlabel { font-family:inherit; }
    .pop-bar { cursor:pointer; outline:none; }
    .pop-bar .pop-seg { transition:opacity .12s; }
    .pop-chart.is-hover .pop-bar:not(.is-on) .pop-seg { opacity:.35; }
    .pop-bar:focus-visible .pop-hit { stroke:#2f7d4f; stroke-width:2; fill:rgba(47,125,79,.06); }
    .pop-tip { position:absolute; z-index:5; pointer-events:none; background:#102c20; color:#fff; border-radius:10px; padding:9px 12px; font-size:12.5px; line-height:1.5; box-shadow:0 8px 24px rgba(16,32,23,.25); min-width:130px; }
    .pop-tip strong { display:block; font-size:13px; margin-bottom:2px; }
    .pop-tip i { display:inline-block; width:9px; height:9px; border-radius:2px; margin-right:6px; }
    @media print { .pop-tip { display:none !important; } }
</style>
<script>
(function () {
    var root = document.querySelector('[data-pop-chart]');
    if (!root) { return; }
    var stage = root.querySelector('.pop-stage'), tip = root.querySelector('.pop-tip');
    function show(g, evt) {
        var d = g.dataset, rows = '<strong style="border-left:4px solid ' + d.accent + ';padding-left:8px">' + g.getAttribute('data-name').replace(/</g, '&lt;') + '</strong>'
            + '<div><i style="background:linear-gradient(135deg,#43a56b,#1f6b41)"></i>Male: ' + d.male + '</div>'
            + '<div><i style="background:linear-gradient(135deg,#f5c25b,#e08a1e)"></i>Female: ' + d.female + '</div>'
            + (+d.unknown ? '<div><i style="background:#aab3ad"></i>Not stated: ' + d.unknown + '</div>' : '')
            + '<div style="margin-top:2px;border-top:1px solid rgba(255,255,255,.2);padding-top:3px">Total: <b>' + d.total + '</b></div>';
        tip.innerHTML = rows; tip.hidden = false; root.classList.add('is-hover');
        root.querySelectorAll('.pop-bar').forEach(function (b) { b.classList.toggle('is-on', b === g); });
        var s = stage.getBoundingClientRect(), r = g.getBoundingClientRect();
        var x = (evt && evt.clientX ? evt.clientX - s.left : r.left - s.left + r.width / 2) + 14;
        var y = (evt && evt.clientY ? evt.clientY - s.top : r.top - s.top + 20) - 10;
        if (x + tip.offsetWidth > s.width) { x = Math.max(4, x - tip.offsetWidth - 28); }
        tip.style.left = Math.max(4, x) + 'px'; tip.style.top = Math.max(4, y) + 'px';
    }
    function hide() { tip.hidden = true; root.classList.remove('is-hover'); root.querySelectorAll('.pop-bar').forEach(function (b) { b.classList.remove('is-on'); }); }
    root.querySelectorAll('.pop-bar').forEach(function (g) {
        g.addEventListener('mousemove', function (e) { show(g, e); });
        g.addEventListener('mouseleave', hide);
        g.addEventListener('focus', function () { show(g); });
        g.addEventListener('blur', hide);
        g.addEventListener('click', function (e) { show(g, e); }); // touch: a tap shows it
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { hide(); } });
})();
</script>
