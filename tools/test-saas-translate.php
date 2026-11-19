<?php
/**
 * A school made on the EduCBT platform, translated and restored into the plugin, then compared with the original field by field.
 *   SAAS_FIXTURES=/tmp/saas-fixture wp eval-file tools/test-saas-translate.php
 * The fixture is the platform's own export (src/db/make-saas-backup-fixture.ts). Adds one test school and a few accounts and REMOVES them again.
 */
global $wpdb, $pass, $fail; $pass = 0; $fail = 0;
function ok( $n, $c, $x = '' ) { global $pass, $fail; if ( $c ) { $pass++; echo "PASS  $n\n"; } else { $fail++; echo "FAIL  $n $x\n"; } }
use EduCBTPro\Backup\{ SaasReader, FromSaas, Reader, Restorer, Registry, FormatError };
$pre = $wpdb->prefix . 'educbt_'; $T = Registry::tables(); $dir = rtrim( getenv( 'SAAS_FIXTURES' ) ?: '/tmp/saas-fixture', '/' ); $tmp = sys_get_temp_dir() . '/educbt-st-' . getmypid();
$meta = json_decode( file_get_contents( "$dir/saas-fixture.json" ), true ); $PW = $meta['passwords'];
$cleanup = function ( int $school_id ) use ( $wpdb, $pre, $T ) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( [ 'staff', 'students', 'guardians' ] as $t ) { foreach ( (array) $wpdb->get_col( "SELECT wp_user_id FROM {$pre}{$t} WHERE school_id = $school_id AND wp_user_id > 0" ) as $u ) { wp_delete_user( (int) $u ); } }
    foreach ( array_reverse( array_keys( $T ) ) as $t ) { if ( isset( $T[ $t ]['via'] ) ) { $wpdb->query( "DELETE c FROM {$pre}{$t} c JOIN {$pre}{$T[$t]['via']['table']} p ON p.id = c.{$T[$t]['via']['column']} WHERE p.school_id = $school_id" ); } elseif ( isset( $T[ $t ]['cols']['school_id'] ) ) { $wpdb->delete( $pre . $t, [ 'school_id' => $school_id ] ); } }
    $wpdb->delete( $pre . 'schools', [ 'id' => $school_id ] ); };
$users_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ); $schools_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" );
$demo_before = md5( json_encode( $wpdb->get_results( "SELECT ID,user_login,user_pass FROM {$wpdb->users} ORDER BY ID", ARRAY_A ) ) );

$doc = SaasReader::open( "$dir/saas-with-passwords.gz" ); $S = $doc['tables'];
$byId = function ( array $rows ) { $o = []; foreach ( $rows as $r ) { $o[ $r['id'] ] = $r; } return $o; };

// ── translation is pure and complete
$t = FromSaas::translate( $doc, true );
ok( 'nothing in the file is left untranslated, and the only note is the one about teaching duties and sessions', $t['report']['not_translated_yet'] === [] && count( $t['report']['notes'] ) === 1 && str_contains( $t['report']['notes'][0], 'teaching duty' ), json_encode( $t['report'] ) );
foreach ( [ 'academic_sessions' => 'academic_sessions', 'terms' => 'terms', 'class_levels' => 'class_levels', 'departments' => 'departments', 'classes' => 'classes', 'subjects' => 'subjects_v2', 'staff' => 'staff', 'students' => 'students', 'guardians' => 'guardians', 'guardian_student' => 'guardian_student', 'enrollments' => 'enrollments', 'student_subjects' => 'student_subjects', 'staff_assignments' => 'staff_assignments' ] as $from => $to ) {
    ok( "every $from row is translated into $to (" . count( $S[ $from ] ) . ')', count( $t['tables'][ $to ] ?? [] ) === count( $S[ $from ] ) );
}
ok( 'one WordPress account per platform login', count( $t['wpusers'] ) === count( $S['users'] ) );
$logins = array_column( $t['wpusers'], 'user_login' ); $emails = array_map( 'strtolower', array_column( $t['wpusers'], 'user_email' ) );
ok( 'no two accounts share a login name', count( $logins ) === count( array_unique( array_map( 'strtolower', $logins ) ) ) );
ok( 'no two accounts share an email address', count( $emails ) === count( array_unique( $emails ) ) );
ok( 'passwords are carried when the host can check them', $t['credentials'] === 'password-hashes' && $t['report']['passwords_carried'] === 6 );
$none = FromSaas::translate( $doc, false );
ok( 'and are NOT carried when the host cannot check Argon2id', $none['credentials'] === 'none' && $none['report']['passwords_carried'] === 0 && ! array_filter( $none['wpusers'], fn( $u ) => isset( $u['user_pass'] ) ) );
$nopw = FromSaas::translate( SaasReader::open( "$dir/saas-no-passwords.gz" ), true );
ok( 'and are not carried from a file that holds none', $nopw['credentials'] === 'none' && ! array_filter( $nopw['wpusers'], fn( $u ) => isset( $u['user_pass'] ) ) );
$before = json_encode( $doc ); FromSaas::translate( $doc, true ); ok( 'translating does not change the document it was given', json_encode( $doc ) === $before );

// ── written as a real plugin backup, read back by the plugin's own reader
$file = "$tmp.gz"; FromSaas::write( $t, $file );
$h = null; $rows = 0; $wpu = 0; foreach ( Reader::records( $file ) as $r ) { if ( ( $r['t'] ?? '' ) === 'header' ) { $h = $r; } if ( ( $r['t'] ?? '' ) === 'row' ) { $rows++; } if ( ( $r['t'] ?? '' ) === 'wpuser' ) { $wpu++; } }
ok( 'the plugin reads and verifies the file it was handed (its own checksum)', $h && $h['format'] === 'educbt-wp-school-backup' && $h['credentials'] === 'password-hashes' );
ok( 'it holds every row and every account', $rows === array_sum( array_map( 'count', $t['tables'] ) ) && $wpu === 6 );
ok( 'the school record carries the name and address', $h['school']['school_name'] === 'Fixture College' && $h['school']['address'] === '1 Palm Road', json_encode( $h['school'] ) );

// ── restored with the plugin's own restorer into a NEW school
$r = new Restorer( $wpdb ); $new = 0; $err = '';
try { $new = $r->restore( $file, 'Restored Fixture' ); } catch ( FormatError $e ) { $err = $e->getMessage(); }
ok( 'the plugin restores it as a new school', $new > 0, $err );
if ( $new > 0 ) {
    ok( 'a school was ADDED, none replaced', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ) === $schools_before + 1 );
    $q = fn( string $table, string $w = '' ) => (array) $wpdb->get_results( "SELECT * FROM {$pre}$table WHERE school_id = $new $w ORDER BY id", ARRAY_A );
    $stu = $q( 'students' ); $stf = $q( 'staff' ); $gua = $q( 'guardians' );

    foreach ( [ 'academic_sessions', 'terms', 'class_levels', 'departments', 'classes', 'subjects_v2', 'staff', 'students', 'guardians', 'enrollments', 'student_subjects', 'staff_assignments' ] as $tb ) {
        $expect = count( $t['tables'][ $tb ] ); ok( "$tb: $expect row(s) arrived", count( $q( $tb ) ) === $expect, 'got ' . count( $q( $tb ) ) );
    }
    ok( 'guardian_student: its row arrived', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}guardian_student gs JOIN {$pre}guardians g ON g.id = gs.guardian_id WHERE g.school_id = $new" ) === 1 );

    // exact values: every student against its platform original
    $orig = $byId( $S['students'] ); $byAdm = []; foreach ( $S['students'] as $o ) { $byAdm[ $o['admission_number'] ] = $o; }
    foreach ( $stu as $row ) {
        $o = $byAdm[ $row['admission_number'] ] ?? null;
        ok( "student {$row['admission_number']}: kept its exact admission number", $o !== null );
        if ( ! $o ) { continue; }
        ok( "  names: {$row['first_name']} / {$row['last_name']} / {$row['full_name']}", $row['first_name'] === $o['first_name'] && $row['last_name'] === $o['last_name'] && $row['full_name'] === trim( $o['first_name'] . ' ' . ( $o['middle_name'] ? $o['middle_name'] . ' ' : '' ) . $o['last_name'] ) );
        ok( '  parent details kept', $row['parent_information'] === $o['parent_name'] && $row['parent_phone'] === $o['parent_phone'] );
        $cls = $wpdb->get_row( "SELECT c.display_name, c.class_level, c.arm FROM {$pre}enrollments e JOIN {$pre}classes c ON c.id = e.class_id WHERE e.student_id = {$row['id']}", ARRAY_A );
        ok( "  placed in the same class ({$cls['display_name']}), and the plugin's loose class text agrees", $cls && $row['class'] === $cls['class_level'] && (string) $row['arm'] === (string) $cls['arm'] );
    }
    $sorig = []; foreach ( $S['staff'] as $o ) { $sorig[ $o['staff_number'] ] = $o; }
    foreach ( $stf as $row ) { $o = $sorig[ $row['staff_number'] ] ?? null; ok( "staff {$row['staff_number']}: exact number, name and a plugin role ({$row['role_slug']})", $o && $row['first_name'] === $o['first_name'] && $row['last_name'] === $o['last_name'] && str_starts_with( $row['role_slug'], 'educbt_' ) ); }
    ok( 'the principal got the principal role, the teacher the teacher role', in_array( 'educbt_principal', array_column( $stf, 'role_slug' ), true ) && in_array( 'educbt_teacher', array_column( $stf, 'role_slug' ), true ) );
    ok( 'the guardian kept their full name and real email', $gua && trim( $gua[0]['first_name'] . ' ' . $gua[0]['last_name'] ) === 'Mrs Chioma Obi' && $gua[0]['email'] === 'parent@fx.test' );
    ok( 'the subject registration kept its subject', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}student_subjects ss JOIN {$pre}subjects_v2 s ON s.id = ss.subject_id WHERE ss.school_id = $new AND s.code = 'MTH'" ) === 3 );
    ok( 'the class teacher duty and the subject duty both arrived', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}staff_assignments WHERE school_id = $new AND assignment_type = 'class_teacher'" ) === 1 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}staff_assignments WHERE school_id = $new AND assignment_type = 'subject_teacher'" ) === 1 );
    $dept = $wpdb->get_row( "SELECT c.display_name, d.name FROM {$pre}classes c JOIN {$pre}departments d ON d.id = c.department_id WHERE c.school_id = $new", ARRAY_A );
    ok( 'the Science class is still under the Science department', $dept && $dept['name'] === 'Science' && $dept['display_name'] === 'SS 1 Science' );
    $lv = $q( 'class_levels' ); usort( $lv, fn( $a, $b ) => (int) $a['level_order'] <=> (int) $b['level_order'] );
    ok( 'year groups chain in order and the last is terminal', $lv[0]['next_level_id'] == $lv[1]['id'] && (int) $lv[0]['is_terminal'] === 0 && (int) $lv[1]['is_terminal'] === 1 && $lv[1]['next_level_id'] === null );
    $cur = $q( 'terms', 'AND is_current = 1' ); ok( 'exactly one term is current, the first', count( $cur ) === 1 && $cur[0]['title'] === 'First Term' );

    // passwords: the people sign in with what they used on the platform
    $signin = function ( string $number, string $password ) use ( $wpdb, $pre, $new ) {
        foreach ( [ 'staff' => 'staff_number', 'students' => 'admission_number' ] as $tb => $col ) { $uid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT wp_user_id FROM {$pre}$tb WHERE school_id = %d AND $col = %s", $new, $number ) ); if ( $uid ) { $u = get_user_by( 'id', $uid ); return $u && wp_check_password( $password, $u->user_pass, $u->ID ); } }
        return false; };
    foreach ( [ 'FX/STF/001', 'FX/STF/002', 'FX/26/001', 'FX/26/002', 'FX/26/003' ] as $number ) { ok( "$number signs in with the password they had on the platform", $signin( $number, $PW[ $number ] ) ); ok( "$number does NOT sign in with a wrong password", ! $signin( $number, 'Wrong#999' ) ); }
    $g = get_user_by( 'id', (int) $gua[0]['wp_user_id'] ); ok( 'the parent signs in with their platform password', $g && wp_check_password( $PW['parent@fx.test'], $g->user_pass, $g->ID ) );
    ok( 'nobody is forced to change a password they could carry', ! array_filter( array_merge( $stu, $stf ), fn( $x ) => get_user_meta( (int) $x['wp_user_id'], '_educbt_must_change_password', true ) === '1' ) );
    ok( 'every account is linked to the new school', ! array_filter( array_merge( $stu, $stf, $gua ), fn( $x ) => (int) get_user_meta( (int) $x['wp_user_id'], '_educbt_school_id', true ) !== $new ) );
}

// ── when the host cannot check Argon2id, people are asked for a new password instead of being locked out
$file2 = "$tmp-nopw.gz"; FromSaas::write( $none, $file2 ); $r2 = new Restorer( $wpdb ); $new2 = 0;
try { $new2 = $r2->restore( $file2, 'No password host' ); } catch ( FormatError $e ) { $err = $e->getMessage(); }
ok( 'a restore from a host that cannot verify Argon2id still works', $new2 > 0, $err );
if ( $new2 > 0 ) {
    $uids = array_map( 'intval', $wpdb->get_col( "SELECT wp_user_id FROM {$pre}students WHERE school_id = $new2" ) );
    ok( 'every such student is made to choose a new password', count( $uids ) === 3 && ! array_filter( $uids, fn( $u ) => get_user_meta( $u, '_educbt_must_change_password', true ) !== '1' ) );
    ok( 'and none of them can sign in with their old platform password', ! array_filter( $uids, fn( $u ) => wp_check_password( $PW['FX/26/001'], get_user_by( 'id', $u )->user_pass, $u ) ) );
}

// ── cleanup, then prove the site is exactly as it was
foreach ( [ $new, $new2 ] as $id ) { if ( $id > 0 ) { $cleanup( $id ); } }
foreach ( glob( "$tmp*" ) ?: [] as $f ) { @unlink( $f ); }
ok( 'cleanup left the same number of schools', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ) === $schools_before );
ok( 'cleanup left the same number of accounts', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) === $users_before );
ok( 'and every existing account is untouched', md5( json_encode( $wpdb->get_results( "SELECT ID,user_login,user_pass FROM {$wpdb->users} ORDER BY ID", ARRAY_A ) ) ) === $demo_before );
echo "\n" . ( $fail ? 'FAILED' : 'OK' ) . ": $pass passed, $fail failed\n";
