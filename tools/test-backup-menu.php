<?php
/**
 * the EduCBT Backup menu: who sees it, who can open its address, and what the page lists.
 *
 * Run on a local site with the plugin active and at least one school with a few people:
 *   wp eval-file tools/test-backup-menu.php
 * It signs in as the administrator and as each kind of school person (accounts it creates and removes itself) and
 * writes only to the private temp folder. It changes no school data; it adds activity-log lines.
 */
global $pass, $fail; $pass = 0; $fail = 0;
function ok( $name, $cond, $extra = '' ) { global $pass, $fail; if ( $cond ) { $pass++; echo "PASS  $name\n"; } else { $fail++; echo "FAIL  $name $extra\n"; } }
use EduCBTPro\Admin\SchoolBackupController as C;

// accounts for each kind of school person (created once, removed at the end)
// The school these checks run against is whichever one exists, so the suite never depends on a particular database.
$SCHOOL = $GLOBALS['wpdb']->get_row( "SELECT id, school_code FROM {$GLOBALS['wpdb']->prefix}educbt_schools ORDER BY id LIMIT 1", ARRAY_A ); $SID = (int) $SCHOOL['id']; $SCODE = (string) $SCHOOL['school_code'];
$made = []; $acct = function ( $login, $role ) use ( &$made ) {
    $u = get_user_by( 'login', $login );
    if ( ! $u ) { $id = wp_create_user( $login, wp_generate_password(), "$login@example.test" ); $u = get_user_by( 'id', $id ); $made[] = $id; }
    $u->set_role( $role ); update_user_meta( $u->ID, '_educbt_school_id', $SID ); return $u->ID;
};
$ids = [ 'school administrator' => $acct( 'bkt_schooladmin', 'educbt_school_administrator' ), 'principal' => $acct( 'bkt_principal', 'educbt_principal' ),
         'platform-data role'   => $acct( 'bkt_platform', 'educbt_platform_admin' ), 'teacher' => $acct( 'bkt_teacher', 'educbt_teacher' ),
         'student' => $acct( 'bkt_student', 'educbt_student' ) ];
$admin = get_user_by( 'login', 'admin' )->ID;

// ── who SEES the menu
global $menu, $submenu;
$sees = function ( $uid ) { global $menu; wp_set_current_user( $uid ); $menu = []; ( new C() )->register_menu(); foreach ( (array) $menu as $m ) { if ( ( $m[2] ?? '' ) === C::MENU_SLUG ) return true; } return false; };
ok( 'the site administrator sees the EduCBT Backup menu', $sees( $admin ) );
foreach ( $ids as $label => $uid ) { ok( "a $label does NOT see the menu", ! $sees( $uid ) ); }
wp_set_current_user( 0 ); $menu = []; ( new C() )->register_menu();
ok( 'a signed-out visitor does NOT see the menu', ! array_filter( (array) $menu, fn( $m ) => ( $m[2] ?? '' ) === C::MENU_SLUG ) );

// ── who may OPEN the page (typing the address by hand)
$page = function ( $uid ) { wp_set_current_user( $uid );
    add_filter( 'wp_die_handler', fn() => function ( $m ) { throw new \RuntimeException( 'DIE' ); } );
    ob_start(); try { ( new C() )->render_page(); $out = ob_get_clean(); } catch ( \RuntimeException $e ) { ob_end_clean(); $out = 'DIE'; } remove_all_filters( 'wp_die_handler' ); return $out; };
$html = $page( $admin );
ok( 'the administrator gets the page, with a table of schools to choose from', strpos( $html, 'Download backup' ) !== false && strpos( $html, 'type="radio"' ) !== false );
ok( 'the list names the school and shows its code and people counts', strpos( $html, $SCODE ) !== false && preg_match( '#<td>\d+</td>\s*<td>\d+</td>#', $html ) );
ok( 'passwords are NOT pre-ticked on the page', ! preg_match( '/name="keep_passwords"[^>]*checked/', $html ) );
foreach ( $ids as $label => $uid ) { ok( "a $label opening the address by hand is refused", $page( $uid ) === 'DIE' ); }


// ── WordPress's OWN door check for the page address (separate from our code): it uses the capability the menu was registered with
$wp_allows = function ( $uid ) use ( $admin ) {
    global $menu, $submenu, $pagenow, $plugin_page, $_wp_menu_nopriv, $_wp_submenu_nopriv, $admin_page_hooks;
    // The menu exists on the site (the owner has it). Now ask WordPress whether THIS person may open its address:
    // that check uses the capability the menu was registered with, and does not depend on our own early return.
    wp_set_current_user( $admin ); $menu = []; $submenu = []; $_wp_menu_nopriv = []; $_wp_submenu_nopriv = []; $admin_page_hooks = [];
    ( new C() )->register_menu();
    wp_set_current_user( $uid );
    $pagenow = 'admin.php'; $plugin_page = C::MENU_SLUG; $_GET['page'] = C::MENU_SLUG;
    return (bool) user_can_access_admin_page();
};
require_once ABSPATH . 'wp-admin/includes/plugin.php';
ok( 'WordPress itself lets the administrator through to the page address', $wp_allows( $admin ) );
foreach ( $ids as $label => $uid ) { ok( "WordPress itself turns a $label away from the page address", ! $wp_allows( $uid ) ); }

// ── the page is not offered on the Schools list any more
$schools_page = file_get_contents( ( new ReflectionClass( \EduCBTPro\Admin\PlatformAdminController::class ) )->getFileName() );
ok( 'the Schools list no longer carries per-row backup buttons', strpos( $schools_page, 'SchoolBackupController' ) === false );

foreach ( $made as $id ) { wp_delete_user( $id ); }
echo "\n" . ( $fail ? 'FAILED' : 'OK' ) . ": $pass passed, $fail failed\n";
