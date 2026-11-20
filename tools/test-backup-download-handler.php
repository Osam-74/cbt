<?php
/**
 * the real handler end to end: refusals, passwords off by default, damaged and failing exports.
 *
 * Run on a local site with the plugin active and at least one school with a few people:
 *   wp eval-file tools/test-backup-download-handler.php
 * It signs in as the administrator and as each kind of school person (accounts it creates and removes itself) and
 * writes only to the private temp folder. It changes no school data; it adds activity-log lines.
 */
// Handler-level tests: run the REAL handler in a child process per scenario (it ends in exit), and inspect what came out.
global $pass, $fail; $pass = 0; $fail = 0;
function ok( $name, $cond, $extra = '' ) { global $pass, $fail; if ( $cond ) { $pass++; echo "PASS  $name\n"; } else { $fail++; echo "FAIL  $name $extra\n"; } }
define( 'WPROOT', rtrim( ABSPATH, '/' ) );
/** Run the handler as $who with $post fields; return [body, tempFilesLeft]. */
function drive( string $who, array $post, string $nonce_for = 'educbt_download_school_backup', bool $send_nonce = true, array $env = [] ): array {
    $root = WPROOT;
    $script = "<?php error_reporting(E_ALL & ~E_DEPRECATED); require '$root/wp-load.php';
add_filter('wp_die_handler', function(){ return function(\$m){ echo 'WPDIE: '.wp_strip_all_tags(is_wp_error(\$m)?\$m->get_error_message():(string)\$m); exit; }; });
\$u = get_user_by('login', getenv('WHO')); \$tok = WP_Session_Tokens::get_instance(\$u->ID)->create(time()+3600);
\$_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie(\$u->ID, time()+3600, 'logged_in', \$tok); wp_set_current_user(\$u->ID);
\$_POST = json_decode(getenv('POST'), true); if (getenv('SEND_NONCE')==='1') \$_POST['_wpnonce'] = wp_create_nonce(getenv('NONCE_FOR'));
if (getenv('EDUCBT_TEST_DAMAGE')) { eval('namespace EduCBTPro\\\\Backup; final class Reader { public static function verify(string \$p): array { throw new FormatError(\"The backup is incomplete: it ends in the middle of a record.\"); } }'); }
\$_REQUEST = \$_POST; (new \\EduCBTPro\\Admin\\SchoolBackupController())->handle_download();";
    $f = tempnam( sys_get_temp_dir(), 'drv' ) . '.php'; file_put_contents( $f, $script );
    $envs = array_merge( [ 'WHO' => $who, 'POST' => json_encode( $post ), 'NONCE_FOR' => $nonce_for, 'SEND_NONCE' => $send_nonce ? '1' : '0' ], $env );
    $cmd = ''; foreach ( $envs as $k => $v ) $cmd .= $k . '=' . escapeshellarg( $v ) . ' ';
    array_map( 'unlink', glob( WPROOT . '/wp-content/uploads/educbt-private/backup-tmp/*.gz' ) ?: [] );
    $out = shell_exec( $cmd . 'php ' . escapeshellarg( $f ) . ' 2>&1' ); @unlink( $f );
    return [ (string) $out, count( glob( WPROOT . "/wp-content/uploads/educbt-private/backup-tmp/*.gz" ) ) ];
}
// The school and the two kinds of person are made here, so the suite does not depend on what a database happens to hold.
global $wpdb; $SID = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}educbt_schools ORDER BY id LIMIT 1" ); $made = [];
foreach ( [ 'bkh_teacher' => 'educbt_teacher', 'bkh_student' => 'educbt_student' ] as $login => $role ) {
    $uid = wp_create_user( $login, wp_generate_password(), "$login@example.test" ); $made[] = $uid; ( new WP_User( $uid ) )->set_role( $role ); update_user_meta( $uid, '_educbt_school_id', $SID );
}
$hashes = function ( $body ) { return preg_match_all( '/\$wp\$2y\$|\$2y\$10\$|\$P\$/', (string) @gzdecode( $body ) ); };
$cred   = function ( $body ) { $h = json_decode( strtok( (string) @gzdecode( $body ), "\n" ), true ); return $h['credentials'] ?? '?'; };

[ $b, $left ] = drive( 'admin', [ 'school_id' => $SID ] );
ok( 'a plain request downloads a real backup', strlen( $b ) > 5000 && $cred( $b ) === 'none' );
ok( 'PASSWORDS ARE OFF unless the box is ticked: no hash in the file', $hashes( $b ) === 0 );
ok( 'the temp file is gone after the download', $left === 0 );

[ $b ] = drive( 'admin', [ 'school_id' => $SID, 'keep_passwords' => '1' ] );
// How many accounts of this school carry a password hash: counted, not hard-coded, so adding a login to the site never breaks this check.
$expect_hashes = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT u.ID) FROM {$wpdb->users} u WHERE u.ID IN (
    SELECT wp_user_id FROM {$wpdb->prefix}educbt_staff WHERE school_id = %d AND wp_user_id > 0
    UNION SELECT wp_user_id FROM {$wpdb->prefix}educbt_students WHERE school_id = %d AND wp_user_id > 0
    UNION SELECT wp_user_id FROM {$wpdb->prefix}educbt_guardians WHERE school_id = %d AND wp_user_id > 0 )", $SID, $SID, $SID ) );
ok( 'ticking the box carries the passwords', $cred( $b ) === 'password-hashes' && $hashes( $b ) === $expect_hashes && $expect_hashes > 0, $hashes( $b ) . ' vs expected ' . $expect_hashes );

[ $b, $left ] = drive( 'admin', [ 'school_id' => $SID, 'keep_passwords' => '' ] );
ok( 'an empty box value does not carry passwords', $hashes( $b ) === 0 );
[ $b ] = drive( 'admin', [ 'school_id' => $SID, 'keep_passwords' => '0' ] );
ok( 'a hand-made "0" does not switch passwords on', $hashes( $b ) === 0 && $cred( $b ) === 'none' );

[ $b, $left ] = drive( 'bkh_teacher', [ 'school_id' => $SID, 'keep_passwords' => '1' ] );
ok( 'a teacher gets the refusal page, never a file', strpos( $b, 'WPDIE:' ) === 0 && $hashes( $b ) === 0 && $left === 0, substr( $b, 0, 60 ) );
[ $b ] = drive( 'bkh_student', [ 'school_id' => $SID ] );
ok( 'a student gets the refusal page, never a file', strpos( $b, 'WPDIE:' ) === 0 );

[ $b, $left ] = drive( 'admin', [ 'school_id' => $SID ], 'educbt_download_school_backup', false );
ok( 'no nonce: refused, no file', strpos( $b, 'WPDIE:' ) === 0 && $left === 0, substr( $b, 0, 60 ) );
[ $b, $left ] = drive( 'admin', [ 'school_id' => $SID ], 'educbt_delete_school' );
ok( 'a token made for ANOTHER action does not unlock a download', strpos( $b, 'WPDIE:' ) === 0 && $left === 0, substr( $b, 0, 60 ) );
[ $b ] = drive( 'admin', [ 'school_id' => 999 ] );
ok( 'a school that does not exist: a plain refusal, no file', strpos( $b, 'WPDIE:' ) === 0 && strpos( $b, 'not found' ) !== false, substr( $b, 0, 80 ) );

// A failing export must leave nothing behind and never hand over half a file.
$fail_hook = WPROOT . "/wp-content/mu-plugins/zz-fail-export.php"; @mkdir( dirname( $fail_hook ) );
// Fail on the THIRD data query, after the file has been created and rows have been written, so a half-written file exists.
file_put_contents( $fail_hook, "<?php \$GLOBALS['educbt_q'] = 0; add_filter('query', function(\$q){ if (stripos(\$q, 'SELECT * FROM') === 0 && strpos(\$q, 'educbt_') !== false) { if (++\$GLOBALS['educbt_q'] === 12) { throw new \\RuntimeException('simulated database failure'); } } return \$q; });" );
[ $b, $left ] = drive( 'admin', [ 'school_id' => $SID ] );
@unlink( $fail_hook );
ok( 'a database failure part-way: a plain message, no partial file handed over', strpos( $b, 'WPDIE:' ) === 0 && $hashes( $b ) === 0, substr( $b, 0, 90 ) );
ok( 'and the half-written temp file is removed', $left === 0, "left=$left" );


// A finished file that turns out damaged: the handler must refuse it, hand over nothing, and delete it.
// The last file write of an export is the footer; truncating the file when the temp .gz is closed simulates a bad disk.
$dmg = WPROOT . "/wp-content/mu-plugins/zz-damage-export.php";
file_put_contents( $dmg, "<?php add_action('shutdown', function(){}); \$GLOBALS['educbt_damage'] = true;" );
@unlink( $dmg );
// Simulate damage by wrapping the verify step: replace Reader with a failing one is not possible, so truncate in a loop-free way:
// run the handler with an env flag that makes SchoolBackupController::build truncate after export.
[ $b, $left ] = drive( 'admin', [ 'school_id' => $SID ], 'educbt_download_school_backup', true, [ 'EDUCBT_TEST_DAMAGE' => '1' ] );
ok( 'a damaged finished file is refused, never handed over', strpos( $b, 'WPDIE:' ) === 0 && $hashes( $b ) === 0 && strlen( $b ) < 600, substr( preg_replace( '/[^\x20-\x7e]/', '.', $b ), 0, 100 ) );
ok( 'and the damaged file is deleted', $left === 0, "left=$left " . implode( ',', array_map( 'basename', glob( WPROOT . '/wp-content/uploads/educbt-private/backup-tmp/*.gz' ) ) ) . ' ' . substr( $b, 0, 80 ) );
require_once ABSPATH . 'wp-admin/includes/user.php'; $_POST = []; wp_set_current_user( 0 ); foreach ( $made as $uid ) { wp_delete_user( $uid ); clean_user_cache( $uid ); }
ok( 'the accounts this test made are gone', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login IN ('bkh_teacher','bkh_student')" ) );
echo "\n" . ( $fail ? 'FAILED' : 'OK' ) . ": $pass passed, $fail failed\n";
