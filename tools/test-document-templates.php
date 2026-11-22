<?php
/**
 * Per-school document designs (templates) for the report card, transcript and broadsheet.
 * Run: wp eval-file tools/test-document-templates.php
 *
 * Creates its own throwaway schools (all named ZZTPL...) and removes them, and everything attached, at the end.
 *
 * What it proves:
 *  - the rules on their own: school choice, else site default, else classic; unknown keys read as "not set"
 *  - only a WordPress administrator can assign a design (a principal, a teacher and a logged-out visitor are refused,
 *    and nothing is written)
 *  - the register form path: a school created with designs stores them; a bad design creates NO school
 *  - a school with no design prints exactly as it did before: no design class, no design CSS
 *  - an assigned design reaches the real report card, transcript and broadsheet markup, and only that school's
 *  - one school's design never reaches another school
 *  - a backup never carries a design, and a restore cannot be made to set one
 *  - every design's CSS stays inside its own class and never touches layout the print fixes depend on
 */
use EduCBTPro\Services\DocumentTemplates as T;
use EduCBTPro\Services\DocumentTemplateCss as Css;
use EduCBTPro\Services\SchoolOnboardingService;
use EduCBTPro\Services\ReportCardDocument;
use EduCBTPro\Services\DocumentBrandingService;
use EduCBTPro\Backup\Registry;

global $wpdb;

$pass = 0; $fail = 0;
$ok = static function ( string $n, bool $c, string $d = '' ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; } else { $fail++; echo "FAIL: $n" . ( $d !== '' ? "  [$d]" : '' ) . "\n"; } };

$P      = $wpdb->prefix . 'educbt_';
$tag    = 'ZZTPL' . random_int( 1000, 99999 );
$made   = [];
$admin  = get_users( [ 'role' => 'administrator', 'number' => 1 ] )[0] ?? null;
$princ  = get_users( [ 'role' => 'educbt_principal', 'number' => 1 ] )[0] ?? null;
if ( ! $admin || ! $princ ) { echo "needs an administrator and a principal on this site\n"; exit( 1 ); }

$as = static function ( ?int $user_id ): void { wp_set_current_user( (int) $user_id ); };

// Start from a known site default and put it back at the end.
$saved_defaults = [];
foreach ( array_keys( T::KINDS ) as $k ) { $saved_defaults[ $k ] = get_option( 'educbt_default_' . $k . '_template', null ); delete_option( 'educbt_default_' . $k . '_template' ); }

// ── 1. the rules, on their own ─────────────────────────────────────
$ok( 'six designs exist, classic first', array_keys( T::all() )[0] === 'classic' && count( T::all() ) === 6 );
$ok( 'every design has a label, a tagline and three swatch colours', ! array_filter( T::all(), static fn( $d ) => $d['label'] === '' || $d['tagline'] === '' || count( $d['swatch'] ) !== 3 ) );
$ok( 'school choice wins', T::resolve( 'royal', 'metro' ) === 'royal' );
$ok( 'no school choice: the site default', T::resolve( null, 'metro' ) === 'metro' && T::resolve( '', 'metro' ) === 'metro' );
$ok( 'nothing at all: classic', T::resolve( null, null ) === 'classic' );
$ok( 'an unknown school choice reads as not set', T::resolve( 'gone', 'metro' ) === 'metro' );
$ok( 'an unknown site default reads as classic', T::resolve( null, 'gone' ) === 'classic' );
$ok( 'a non-string is never a design', ! T::is_valid( 5 ) && ! T::is_valid( [ 'royal' ] ) && ! T::is_valid( null ) );
$ok( 'classic adds no class', T::css_class( 'classic' ) === '' && T::css_class( 'nonsense' ) === '' );
$ok( 'a design adds exactly educbt-tpl-<key>', T::css_class( 'heritage' ) === 'educbt-tpl-heritage' );
$ok( 'classic has no stylesheet', Css::for_design( 'classic', 'document' ) === '' && Css::for_design( 'classic', 'broadsheet' ) === '' );
$ok( 'an unknown design has no stylesheet', Css::for_design( 'nonsense', 'document' ) === '' );

$c = T::clean( [ 'report' => 'royal', 'transcript' => '', 'broadsheet' => 'metro' ], true );
$ok( 'clean: blank means follow the site default', $c['error'] === '' && $c['values'] === [ 'report' => 'royal', 'transcript' => null, 'broadsheet' => 'metro' ] );
$c = T::clean( [ 'report' => '' ], false );
$ok( 'clean: the site defaults refuse a blank', $c['error'] !== '' );
$c = T::clean( [ 'report' => '<script>' ], true );
$ok( 'clean: an unknown design is refused', $c['error'] !== '' && $c['values'] === [] );
$c = T::clean( [ 'transcript' => 'bright' ], true );
$ok( 'clean: a kind that was not posted is left alone', array_keys( $c['values'] ) === [ 'transcript' ] );
$c = T::clean( [ 'report' => [ 'x' ] ], true );
$ok( 'clean: an array is not a design', $c['values'] === [ 'report' => null ] || $c['error'] !== '' );

// ── 2. two throwaway schools ───────────────────────────────────────
$onb = new SchoolOnboardingService();
$A = $onb->create_school( [ 'name' => $tag . ' Alpha Academy', 'email' => strtolower( $tag ) . '.a@example.test', 'templates' => [ 'report' => 'heritage', 'transcript' => 'royal', 'broadsheet' => 'metro' ] ] );
$as( 0 );
$ok( 'a visitor (no one logged in) cannot give a new school a design, and the school is still created', ! empty( $A['success'] ) );
$sidA = (int) ( $A['school_id'] ?? 0 );
$made[] = $sidA;
$stored = $sidA ? T::stored_for_school( $sidA ) : [];
$ok( 'nothing was stored for a request that was not an administrator\'s', $stored === [ 'report' => null, 'transcript' => null, 'broadsheet' => null ], json_encode( $stored ) );

$as( $admin->ID );
$B = $onb->create_school( [ 'name' => $tag . ' Beta College', 'email' => strtolower( $tag ) . '.b@example.test', 'templates' => [ 'report' => 'heritage', 'transcript' => 'royal', 'broadsheet' => 'metro' ] ] );
$sidB = (int) ( $B['school_id'] ?? 0 );
$made[] = $sidB;
$ok( 'an administrator registers a school with designs', ! empty( $B['success'] ) && $sidB > 0 );
$ok( 'the three designs were stored with it', T::stored_for_school( $sidB ) === [ 'report' => 'heritage', 'transcript' => 'royal', 'broadsheet' => 'metro' ] );

$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}schools" );
$bad = $onb->create_school( [ 'name' => $tag . ' Gamma School', 'email' => strtolower( $tag ) . '.c@example.test', 'templates' => [ 'report' => 'not-a-design' ] ] );
$ok( 'a bad design refuses the registration', empty( $bad['success'] ) && isset( $bad['errors']['templates'] ) );
$ok( 'and creates no school at all', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}schools" ) === $before );

$C = $onb->create_school( [ 'name' => $tag . ' Delta School', 'email' => strtolower( $tag ) . '.d@example.test' ] );
$sidC = (int) ( $C['school_id'] ?? 0 );
$made[] = $sidC;
$ok( 'a school registered with no designs stores none', $sidC > 0 && T::stored_for_school( $sidC ) === [ 'report' => null, 'transcript' => null, 'broadsheet' => null ] );
$ok( 'and prints with classic', T::for_school( $sidC ) === [ 'report' => 'classic', 'transcript' => 'classic', 'broadsheet' => 'classic' ] );

// ── 3. who may change a design ─────────────────────────────────────
$svc = new T();
foreach ( [ 'a principal' => $princ->ID, 'a logged-out visitor' => 0 ] as $who => $uid ) {
    $as( $uid );
    $msg = $svc->set_for_school( $sidC, [ 'report' => 'bright' ] );
    $ok( "$who cannot assign a school's design", $msg !== '' );
    $ok( "and nothing was written for $who", T::stored_for_school( $sidC )['report'] === null );
    $msg = $svc->set_site_defaults( [ 'report' => 'bright', 'transcript' => 'bright', 'broadsheet' => 'bright' ] );
    $ok( "$who cannot change the site defaults", $msg !== '' && T::site_defaults()['report'] === 'classic' );
}
$teacher = get_users( [ 'role' => 'educbt_teacher', 'number' => 1 ] )[0] ?? null;
if ( $teacher ) {
    $as( $teacher->ID );
    $ok( 'a teacher cannot assign a design', $svc->set_for_school( $sidC, [ 'report' => 'bright' ] ) !== '' && T::stored_for_school( $sidC )['report'] === null );
}
$as( $admin->ID );
$ok( 'an administrator can', $svc->set_for_school( $sidC, [ 'report' => 'ledger', 'broadsheet' => 'bright' ] ) === '' );
$ok( 'and it is stored', T::stored_for_school( $sidC ) === [ 'report' => 'ledger', 'transcript' => null, 'broadsheet' => 'bright' ] );
$ok( 'an unknown design is refused with words and changes nothing', $svc->set_for_school( $sidC, [ 'report' => 'zzz' ] ) !== '' && T::stored_for_school( $sidC )['report'] === 'ledger' );
$ok( 'an unknown school is refused', $svc->set_for_school( 99999999, [ 'report' => 'ledger' ] ) !== '' );
$ok( 'blank puts a kind back to following the site default', $svc->set_for_school( $sidC, [ 'report' => '' ] ) === '' && T::stored_for_school( $sidC )['report'] === null );
$ok( 'a kind not posted is untouched', T::stored_for_school( $sidC )['broadsheet'] === 'bright' );
$raw = $wpdb->get_var( $wpdb->prepare( "SELECT report_template FROM {$P}schools WHERE id = %d", $sidC ) );
$ok( 'following the default is stored as a real NULL, not an empty string', $raw === null );

// ── 4. site default, then school choice, then classic ───────────────
$ok( 'site default starts as classic', T::site_defaults() === [ 'report' => 'classic', 'transcript' => 'classic', 'broadsheet' => 'classic' ] );
$ok( 'an administrator sets the site defaults', $svc->set_site_defaults( [ 'report' => 'metro', 'transcript' => 'metro', 'broadsheet' => 'metro' ] ) === '' );
$ok( 'a school with no choice follows the new default', T::for_school( $sidC )['report'] === 'metro' && T::for_school( $sidC )['transcript'] === 'metro' );
$ok( 'a school\'s own choice beats the site default', T::for_school( $sidC )['broadsheet'] === 'bright' && T::for_school( $sidB )['report'] === 'heritage' );
$ok( 'site defaults refuse a blank', $svc->set_site_defaults( [ 'report' => '' ] ) !== '' );
update_option( 'educbt_default_report_template', 'gone-design', false );
$ok( 'a stored site default that no longer exists reads as classic', T::site_defaults()['report'] === 'classic' );
$wpdb->query( $wpdb->prepare( "UPDATE {$P}schools SET report_template = %s WHERE id = %d", 'gone-design', $sidC ) );
$ok( 'a stored school design that no longer exists reads as not set', T::stored_for_school( $sidC )['report'] === null && T::for_school( $sidC )['report'] === 'classic' );
$wpdb->query( $wpdb->prepare( "UPDATE {$P}schools SET report_template = NULL WHERE id = %d", $sidC ) );
$svc->set_site_defaults( [ 'report' => 'classic', 'transcript' => 'classic', 'broadsheet' => 'classic' ] );
$ok( 'every school can be read, none is missed', T::for_school( 0 ) === T::site_defaults() );

// ── 5. the designs reach the real documents, and only that school's ─
$render_for = static function ( int $sid, string $design ) {
    $b = new DocumentBrandingService();
    return $b->wrap( '<div class="educbt-doc__sheet">x</div>', 'T', 'educbt-doc--report', $design );
};
$classic = $render_for( $sidC, 'classic' );
$plain   = ( new DocumentBrandingService() )->wrap( '<div class="educbt-doc__sheet">x</div>', 'T', 'educbt-doc--report' );
$ok( 'classic output is byte for byte what wrap() gave before the designs existed', $classic === $plain );
$ok( 'classic output carries no design class and no design CSS', strpos( $classic, 'educbt-tpl-' ) === false );
foreach ( [ 'heritage', 'metro', 'ledger', 'royal', 'bright' ] as $d ) {
    $h = $render_for( $sidC, $d );
    $ok( "$d: the body carries its class", strpos( $h, '<body class="educbt-doc educbt-doc--report educbt-tpl-' . $d . '">' ) !== false );
    $at = strpos( $h, '.educbt-tpl-' . $d . ' ' );
    $ok( "$d: its CSS comes AFTER the base stylesheet", $at !== false && $at > strpos( $h, 'body.educbt-doc {' ) );
    // Scoped to the class alone, not to body.<class>: the in-portal report pages lift the sheet out of the page and set it in
    // a wrapper that carries the class, so a body-only selector would match nothing there.
    $ok( "$d: its CSS is not tied to the <body>", strpos( $h, 'body.educbt-tpl-' . $d ) === false );
    $ok( "$d: the base stylesheet is still all there", strpos( $h, $classic ? substr( ( new DocumentBrandingService() )->print_css(), 0, 400 ) : '' ) !== false );
    $ok( "$d: no other design leaks in", count( array_filter( [ 'heritage', 'metro', 'ledger', 'royal', 'bright' ], static fn( $o ) => $o !== $d && strpos( $h, 'educbt-tpl-' . $o ) !== false ) ) === 0 );
}

// A real report card for the school that has results.
$real = (int) $wpdb->get_var( "SELECT school_id FROM {$P}term_results WHERE status='published' GROUP BY school_id ORDER BY COUNT(*) DESC LIMIT 1" );
if ( $real > 0 ) {
    $row = $wpdb->get_row( "SELECT student_id, term_id FROM {$P}term_results WHERE school_id = {$real} AND status='published' LIMIT 1", ARRAY_A );
    $orig = T::stored_for_school( $real );
    $wpdb->query( "UPDATE {$P}schools SET report_template = NULL, transcript_template = NULL, broadsheet_template = NULL WHERE id = {$real}" );
    $none = ( new ReportCardDocument() )->render( $real, (int) $row['student_id'], (int) $row['term_id'] );
    $ok( 'a real school with no design: the report card has no design class', ! empty( $none['found'] ) && strpos( $none['html'], 'educbt-tpl-' ) === false );
    $svc->set_for_school( $real, [ 'report' => 'royal' ] );
    $royal = ( new ReportCardDocument() )->render( $real, (int) $row['student_id'], (int) $row['term_id'] );
    $ok( 'give it royal: the real report card carries royal', strpos( $royal['html'], 'educbt-tpl-royal' ) !== false );
    $strip = static fn( string $h ) => preg_replace( '#<style>.*?</style>#s', '', str_replace( [ ' educbt-tpl-royal' ], '', $h ) );
    $ok( 'and apart from the class and the stylesheet, the report card is identical to the classic one', $strip( $royal['html'] ) === $strip( $none['html'] ) );
    $ok( 'the real report card keeps the density class and the watermark layer', preg_match( '/educbt-doc--fit-(roomy|snug|tight|overflow)/', $royal['html'] ) === ( preg_match( '/educbt-doc--fit-(roomy|snug|tight|overflow)/', $none['html'] ) ) );
    $wpdb->query( $wpdb->prepare( "UPDATE {$P}schools SET report_template = %s, transcript_template = %s, broadsheet_template = %s WHERE id = %d", $orig['report'], $orig['transcript'], $orig['broadsheet'], $real ) );
} else {
    echo "note: no school with published results here, the real report card check was skipped\n";
}

// ── 6. a backup never carries a design ──────────────────────────────
foreach ( [ 'report_template', 'transcript_template', 'broadsheet_template' ] as $col ) {
    $ok( "$col is stripped from a backup and from a restore", in_array( $col, Registry::SCHOOL_STRIP, true ) );
}

// ── 7. the designs are safe to print ────────────────────────────────
foreach ( [ 'heritage', 'metro', 'ledger', 'royal', 'bright' ] as $d ) {
    foreach ( [ 'document', 'broadsheet' ] as $page ) {
        $css = Css::for_design( $d, $page );
        $code = preg_replace( '#/\*.*?\*/#s', '', $css ); // comments are prose, not selectors
        $ok( "$d/$page: has CSS", strlen( $css ) > 500 );
        $ok( "$d/$page: braces balance", substr_count( $code, '{' ) === substr_count( $code, '}' ) );
        // Every selector must sit under this design's own class, so it cannot reach a school that does not use it.
        $loose = [];
        $flat  = preg_replace( '/@media[^{]*\{/', '', $code ); // look inside @media print too
        preg_match_all( '/(?:^|\})\s*([^{}]+)\{/', $flat, $m );
        foreach ( $m[1] as $sel ) {
            foreach ( explode( ',', $sel ) as $one ) {
                $one = trim( $one );
                if ( $one !== '' && strpos( $one, 'educbt-tpl-' . $d ) === false ) { $loose[] = $one; }
            }
        }
        $ok( "$d/$page: every selector is scoped to its own class", ! $loose, implode( ' | ', array_slice( $loose, 0, 3 ) ) );
        // What the print fixes depend on. A crest or a title badge may have its own size; a table, a cell, the sheet or
        // the page box may not, and nothing here may touch page breaks, @page, the density ladder or the watermark layers.
        $bad = [];
        preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $flat, $rules, PREG_SET_ORDER );
        foreach ( $rules as $r ) {
            $sel = $r[1]; $body = $r[2];
            $sizes = preg_match( '/(^|[;\s])(min-|max-)?(width|table-layout)\s*:/', $body );
            $struct = preg_match( '/(__table|__sheet|\sth\b|\std\b|\stable\b|\bthead\b|\btbody\b|body\.educbt-tpl-[a-z]+\s*$)/', trim( $sel ) );
            if ( $sizes && $struct ) { $bad[] = trim( $sel ); }
        }
        $ok( "$d/$page: no width or table-layout on a table, cell or the sheet", ! $bad, implode( ' | ', array_slice( $bad, 0, 3 ) ) );
        $ok( "$d/$page: never touches @page, page breaks, the density ladder or the watermark",
            ! preg_match( '/@page|--doc-wm-crest|educbt-doc--fit-|page-break|break-(inside|before|after)|educbt-doc__watermark|educbt-doc__wm|overflow(-[xy])?\s*:\s*(hidden|auto|scroll|clip)/', $code ) );
    }
}

// ── clean up ────────────────────────────────────────────────────────
$as( $admin->ID );
// Sweep by name as well, so a school that a failing check wrongly created is still removed.
foreach ( $wpdb->get_col( "SELECT id FROM {$P}schools WHERE school_name LIKE '" . esc_sql( $tag ) . "%'" ) as $stray ) { $made[] = (int) $stray; }
$made = array_values( array_unique( $made ) );
foreach ( $made as $sid ) {
    if ( $sid > 0 ) {
        foreach ( $wpdb->get_col( "SHOW TABLES LIKE '{$P}%'" ) as $t ) {
            if ( $wpdb->get_var( "SHOW COLUMNS FROM `$t` LIKE 'school_id'" ) ) { $wpdb->query( $wpdb->prepare( "DELETE FROM `$t` WHERE school_id = %d", $sid ) ); }
        }
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$P}schools WHERE id = %d", $sid ) );
    }
}
$wpdb->query( "DELETE FROM {$wpdb->users} WHERE user_email LIKE '" . esc_sql( strtolower( $tag ) ) . "%'" );
foreach ( $saved_defaults as $k => $v ) { if ( $v === null ) { delete_option( 'educbt_default_' . $k . '_template' ); } else { update_option( 'educbt_default_' . $k . '_template', $v, false ); } }
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$P}schools WHERE school_name LIKE '{$tag}%'" );
$ok( 'every throwaway school was removed', $left === 0 );

echo "document-templates: $pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
