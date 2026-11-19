<?php
/**
 * who may download, the form fields, the file, and the activity log.
 *
 * Run on a local site with the plugin active and at least one school with a few people:
 *   wp eval-file tools/test-backup-download.php
 * It signs in as the administrator and as each kind of school person (accounts it creates and removes itself) and
 * writes only to the private temp folder. It changes no school data; it adds activity-log lines.
 */
// Drives the REAL handler inside WordPress. wp_die is replaced so refusals can be observed instead of ending the process.
use EduCBTPro\Admin\SchoolBackupController as C;
global $wpdb, $pass, $fail; $pass = 0; $fail = 0;
function ok( $name, $cond, $extra = '' ) { global $pass, $fail; if ( $cond ) { $pass++; echo "PASS  $name\n"; } else { $fail++; echo "FAIL  $name $extra\n"; } }
$dir = wp_upload_dir()['basedir'] . '/educbt-private/backup-tmp';
$leftovers = function () use ( $dir ) { return is_dir( $dir ) ? count( glob( $dir . '/*.gz' ) ) : 0; };
$logs = function ( $action ) use ( $wpdb ) { return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}educbt_audit_logs WHERE action = %s", $action ) ); };
// The school and the two kinds of person are made here, so the suite does not depend on what a database happens to hold.
$SID = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}educbt_schools ORDER BY id LIMIT 1" ); $made = [];
$SLUG = strtolower( (string) $wpdb->get_var( $wpdb->prepare( "SELECT school_code FROM {$wpdb->prefix}educbt_schools WHERE id = %d", $SID ) ) );
foreach ( [ 'bkd_teacher' => 'educbt_teacher', 'bkd_student' => 'educbt_student' ] as $login => $role ) {
    $uid = wp_create_user( $login, wp_generate_password(), "$login@example.test" ); $made[] = $uid; ( new WP_User( $uid ) )->set_role( $role ); update_user_meta( $uid, '_educbt_school_id', $SID );
}
$as = function ( $login ) { $u = get_user_by( 'login', $login ); wp_set_current_user( $u->ID ); return $u->ID; };

// ── who may download
$as( 'admin' );          ok( 'a site administrator may download', C::can_download() === true );
$as( 'bkd_teacher' ); ok( 'a teacher may not', C::can_download() === false );
$as( 'bkd_student' );    ok( 'a student may not', C::can_download() === false );
wp_set_current_user( 0 ); ok( 'a signed-out visitor may not', C::can_download() === false );

// ── the handler itself, as a teacher: refused BEFORE any file is made
$as( 'bkd_teacher' ); $_POST = [ 'school_id' => $SID, '_wpnonce' => wp_create_nonce( C::ACTION ) ];
add_filter( 'wp_die_handler', function () { return function ( $msg, $title = '', $args = [] ) { throw new \RuntimeException( 'DIE:' . ( is_array( $args ) ? ( $args['response'] ?? '' ) : '' ) . ':' . wp_strip_all_tags( (string) $msg ) ); }; } );
$before = $leftovers(); $died = '';
try { ( new C() )->handle_download(); } catch ( \RuntimeException $e ) { $died = $e->getMessage(); }
ok( 'a teacher posting the form is refused with 403', strpos( $died, 'DIE:403:' ) === 0, $died );
ok( 'and no file was made', $leftovers() === $before );

// ── an administrator with a wrong or missing nonce
$as( 'admin' ); $died = '';
$_POST = [ 'school_id' => $SID, '_wpnonce' => 'forged' ];
try { ( new C() )->handle_download(); } catch ( \RuntimeException $e ) { $died = $e->getMessage(); }
ok( 'a forged nonce is refused', $died !== '' );
$_POST = [ 'school_id' => $SID ]; $died = '';
try { ( new C() )->handle_download(); } catch ( \RuntimeException $e ) { $died = $e->getMessage(); }
ok( 'a missing nonce is refused', $died !== '' );
$_POST = [ 'school_id' => $SID, '_wpnonce' => wp_create_nonce( 'educbt_delete_school' ) ]; $died = '';
try { ( new C() )->handle_download(); } catch ( \RuntimeException $e ) { $died = $e->getMessage(); }
ok( 'a token made for a DIFFERENT action (deleting a school) is refused', $died !== '' );
ok( 'none of those refusals left a file behind', $leftovers() === $before );

// ── building the file (the part the handler streams)
$as( 'admin' );
[ $path, $name, $report ] = C::build( $SID, false );
ok( 'a backup file is made and exists', is_file( $path ) && filesize( $path ) > 1000 );
ok( 'it lives in the private folder', strpos( $path, '/educbt-private/backup-tmp/' ) !== false );
ok( 'the private folder is closed to the web (index + deny rule)', is_file( $dir . '/index.php' ) && is_file( $dir . '/.htaccess' ) );
ok( 'the file name says which school and day, with no passwords label', (bool) preg_match( '/^educbt-' . preg_quote( $SLUG, '/' ) . '-\d{4}-\d{2}-\d{2}\.gz$/', $name ), $name );
$v = \EduCBTPro\Backup\Reader::verify( $path );
ok( 'it reads back clean', $v['header']['credentials'] === 'none' && $v['wp_users'] >= 3, json_encode( $v['header'] ) );
ok( 'it holds no password hash anywhere', ! preg_match( '/\$wp\$|\$2y\$|\$P\$/', gzdecode( file_get_contents( $path ) ) ) );
@unlink( $path );

[ $path2, $name2 ] = C::build( $SID, true );
ok( 'with passwords ticked, the name carries a WITH-PASSWORDS label', substr( $name2, -18 ) === '-WITH-PASSWORDS.gz', $name2 );
$v2 = \EduCBTPro\Backup\Reader::verify( $path2 );
ok( 'and the file says it holds password hashes', $v2['header']['credentials'] === 'password-hashes' );
@unlink( $path2 );

// ── bad requests never leave a file or crash
foreach ( [ 0, -5, 999 ] as $bad ) {
    $err = ''; try { C::build( $bad, false ); } catch ( \EduCBTPro\Backup\FormatError $e ) { $err = $e->getMessage(); }
    ok( "school id $bad is refused with a plain message", $err !== '', $err );
}
ok( 'no stray files after every case above', $leftovers() === $before );

// ── the activity log
$n0 = $logs( 'backup_downloaded' ); $n1 = $logs( 'backup_downloaded_with_passwords' );
C::record( $SID, false, [ 'passwords' => [ 'carried' => 0 ] ] ); C::record( $SID, true, [ 'passwords' => [ 'carried' => $v2['wp_users'] ] ] );
ok( 'a plain download is logged', $logs( 'backup_downloaded' ) === $n0 + 1 );
ok( 'a download WITH passwords is logged under its own action', $logs( 'backup_downloaded_with_passwords' ) === $n1 + 1 );
$row = $wpdb->get_row( "SELECT user_id, new_value FROM {$wpdb->prefix}educbt_audit_logs WHERE action='backup_downloaded_with_passwords' ORDER BY id DESC LIMIT 1", ARRAY_A );
ok( 'the log names who took it and how many accounts', (int) $row['user_id'] === (int) get_user_by( 'login', 'admin' )->ID && ( json_decode( $row['new_value'], true )['accounts'] ?? null ) === $v2['wp_users'] && ( json_decode( $row['new_value'], true )['passwords'] ?? '' ) === 'included', json_encode( $row ) );

require_once ABSPATH . 'wp-admin/includes/user.php'; $_POST = []; wp_set_current_user( 0 ); foreach ( $made as $uid ) { wp_delete_user( $uid ); clean_user_cache( $uid ); }
ok( 'the accounts this test made are gone', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login IN ('bkd_teacher','bkd_student')" ) );
global $pass, $fail; echo "\n" . ( $fail ? 'FAILED' : 'OK' ) . ": $pass passed, $fail failed\n";
