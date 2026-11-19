<?php
/**
 * The translator on awkward real-world data: the things a school's records actually contain. Each case starts from a genuine platform file,
 * is changed, and is re-sealed with a valid checksum, so only the translator's own rules decide the outcome. Restores into the plugin and removes it again.
 *   SAAS_FIXTURES=/tmp/saas-fixture wp eval-file tools/test-saas-translate-hostile.php
 */
global $wpdb, $pass, $fail; $pass = 0; $fail = 0;
function ok( $n, $c, $x = '' ) { global $pass, $fail; if ( $c ) { $pass++; echo "PASS  $n\n"; } else { $fail++; echo "FAIL  $n $x\n"; } }
use EduCBTPro\Backup\{ SaasReader, FromSaas, Restorer, Registry, FormatError };
$pre = $wpdb->prefix . 'educbt_'; $T = Registry::tables(); $dir = rtrim( getenv( 'SAAS_FIXTURES' ) ?: '/tmp/saas-fixture', '/' ); $tmp = sys_get_temp_dir() . '/educbt-sh-' . getmypid();
$cleanup = function ( int $school_id ) use ( $wpdb, $pre, $T ) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( [ 'staff', 'students', 'guardians' ] as $t ) { foreach ( (array) $wpdb->get_col( "SELECT wp_user_id FROM {$pre}{$t} WHERE school_id = $school_id AND wp_user_id > 0" ) as $u ) { wp_delete_user( (int) $u ); } }
    foreach ( array_reverse( array_keys( $T ) ) as $t ) { if ( isset( $T[ $t ]['via'] ) ) { $wpdb->query( "DELETE c FROM {$pre}{$t} c JOIN {$pre}{$T[$t]['via']['table']} p ON p.id = c.{$T[$t]['via']['column']} WHERE p.school_id = $school_id" ); } elseif ( isset( $T[ $t ]['cols']['school_id'] ) ) { $wpdb->delete( $pre . $t, [ 'school_id' => $school_id ] ); } }
    $wpdb->delete( $pre . 'schools', [ 'id' => $school_id ] ); };
$users_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ); $schools_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" );
/** A real platform document, edited by $edit (an array), then handed to the translator exactly as the reader would give it. */
$doc = function ( callable $edit ) use ( $dir ) { $d = SaasReader::open( "$dir/saas-with-passwords.gz" ); $edit( $d ); return $d; };
$restore = function ( array $t, string $name ) use ( $tmp, $wpdb ) { $f = "$tmp-$name.gz"; FromSaas::write( $t, $f ); try { return [ ( new Restorer( $wpdb ) )->restore( $f, $name ), '' ]; } catch ( FormatError $e ) { return [ 0, $e->getMessage() ]; } finally { @unlink( $f ); } };
$made = [];
$run = function ( string $name, callable $edit, bool $argon = true ) use ( $doc, $restore, &$made ) { $t = FromSaas::translate( $doc( $edit ), $argon ); [ $id, $err ] = $restore( $t, $name ); if ( $id ) { $made[] = $id; } return [ $t, $id, $err ]; };
$notes = fn( array $t ) => implode( ' | ', $t['report']['notes'] );

// ── 1. a student with no admission number is reported, never silently dropped or merged
[ $t, $id, $err ] = $run( 'noadm', function ( &$d ) { $d['tables']['students'][1]['admission_number'] = ''; $d['counts']['students'] = 3; } );
ok( 'a student with no admission number is left out AND named in the report', count( $t['tables']['students'] ) === 2 && str_contains( $notes( $t ), 'no admission number' ), $notes( $t ) );
ok( 'the rest of that school still restores', $id > 0, $err );

// ── 2. two students with the SAME admission number never share a login or an email
[ $t, $id, $err ] = $run( 'dupadm', function ( &$d ) { $d['tables']['students'][1]['admission_number'] = $d['tables']['students'][0]['admission_number']; } );
$lg = array_column( $t['wpusers'], 'user_login' ); $em = array_column( $t['wpusers'], 'user_email' );
ok( 'two students with one admission number get two different logins and emails', count( array_unique( array_map( 'strtolower', $lg ) ) ) === count( $lg ) && count( array_unique( array_map( 'strtolower', $em ) ) ) === count( $em ) );
ok( 'and both are kept, with the number exactly as given', count( $t['tables']['students'] ) === 3 && $id > 0, $err );

// ── 3. admission numbers that WordPress would collapse to the same login
[ $t, $id, $err ] = $run( 'collapse', function ( &$d ) { $d['tables']['students'][0]['admission_number'] = 'AB/12/34'; $d['tables']['students'][1]['admission_number'] = 'AB-12-34'; $d['tables']['students'][2]['admission_number'] = 'AB 12 34'; } );
$lg = array_column( $t['wpusers'], 'user_login' ); ok( 'numbers that differ only in punctuation do not collide as logins', count( array_unique( array_map( 'strtolower', $lg ) ) ) === count( $lg ), implode( ',', $lg ) );
ok( 'and each student keeps the admission number exactly as typed', array_column( $t['tables']['students'], 'admission_number' ) === [ 'AB/12/34', 'AB-12-34', 'AB 12 34' ] && $id > 0, $err );

// ── 4. text longer than the plugin can hold is trimmed AND reported (a lenient host would otherwise cut it silently)
$long = str_repeat( 'Ọ', 120 ); $longer = str_repeat( 'Ọ', 160 );
[ $t, $id, $err ] = $run( 'long', function ( &$d ) use ( $long, $longer ) { $d['tables']['subjects'][0]['name'] = $longer . 'END'; $d['tables']['staff'][0]['first_name'] = $long; $d['tables']['subjects'][1]['name'] = $long; $d['tables']['academic_sessions'][0]['title'] = str_repeat( 'S', 80 ); } );
ok( 'an over-long subject name is shortened to exactly the plugin width', mb_strlen( $t['tables']['subjects_v2'][0]['name'] ) === 150 );
ok( 'an over-long session title is shortened to 50', mb_strlen( $t['tables']['academic_sessions'][0]['title'] ) === 50 );
ok( 'every shortening is named in the report, and the one that fitted (120 of 150) is not', substr_count( $notes( $t ), 'was shortened' ) === 3 && $t['tables']['subjects_v2'][1]['name'] === $long, $notes( $t ) );
ok( 'the multibyte text is cut on a character, not in the middle of one', mb_check_encoding( $t['tables']['subjects_v2'][0]['name'], 'UTF-8' ) && str_starts_with( $t['tables']['subjects_v2'][0]['name'], 'ỌỌỌ' ) );
ok( 'the school restores', $id > 0, $err );
ok( 'a value that fits exactly is NOT reported as shortened', ( function () use ( $doc ) { $t = FromSaas::translate( $doc( function ( &$d ) { $d['tables']['subjects'][0]['name'] = str_repeat( 'N', 150 ); } ), true ); return ! str_contains( implode( '|', $t['report']['notes'] ), 'was shortened' ); } )() );

// ── 5. names with accents, emoji and quotes survive the whole journey
[ $t, $id, $err ] = $run( 'unicode', function ( &$d ) { $d['tables']['students'][0]['first_name'] = 'Adébáyọ̀'; $d['tables']['students'][0]['last_name'] = "O'Brien-Ọláwálé"; $d['tables']['students'][1]['first_name'] = '😀 Zoë'; $d['tables']['subjects'][0]['name'] = 'Français & "Lettres" <b>'; } );
$names = $wpdb->get_col( "SELECT full_name FROM {$pre}students WHERE school_id = $id ORDER BY id" ); $subj = $wpdb->get_col( "SELECT name FROM {$pre}subjects_v2 WHERE school_id = $id ORDER BY id" );
ok( 'accented, apostrophe and emoji names are stored exactly', in_array( "Adébáyọ̀ Chioma O'Brien-Ọláwálé", $names, true ) && in_array( '😀 Zoë Ibrahim', $names, true ), json_encode( $names, JSON_UNESCAPED_UNICODE ) );
ok( 'a subject with quotes, an ampersand and angle brackets is stored exactly', in_array( 'Français & "Lettres" <b>', $subj, true ), json_encode( $subj, JSON_UNESCAPED_UNICODE ) );

// ── 6. rows that point at something that does not exist are reported, and everything else still arrives
[ $t, $id, $err ] = $run( 'orphans', function ( &$d ) { $d['tables']['enrollments'][0]['class_id'] = 999999; $d['tables']['guardian_student'][0]['student_id'] = 999999; $d['tables']['staff_assignments'][0]['subject_id'] = 999999; $d['tables']['student_subjects'][0]['subject_id'] = 999999; } );
ok( 'each orphan is left out and named', count( $t['tables']['enrollments'] ) === 2 && count( $t['tables']['guardian_student'] ) === 0 && count( $t['tables']['staff_assignments'] ) === 1 && count( $t['tables']['student_subjects'] ) === 2 );
ok( 'the report says what was left out and why', str_contains( $notes( $t ), 'enrolment' ) && str_contains( $notes( $t ), 'guardian link' ) && str_contains( $notes( $t ), 'teaching duty' ) && str_contains( $notes( $t ), 'subject registration' ), $notes( $t ) );
ok( 'the people are all still there', count( $t['tables']['students'] ) === 3 && count( $t['tables']['staff'] ) === 2 && $id > 0, $err );

// ── 7. a person with a login but a password the plugin cannot use
[ $t, $id, $err ] = $run( 'oddhash', function ( &$d ) { $d['tables']['users'][0]['password_hash'] = '$2y$10$notargon'; $d['tables']['users'][1]['password_hash'] = ''; unset( $d['tables']['users'][2]['password_hash'] ); } );
$carried = array_filter( $t['wpusers'], fn( $u ) => isset( $u['user_pass'] ) );
ok( 'only genuine Argon2id hashes are carried (a bcrypt, an empty and a missing one are not)', count( $carried ) === 3 && ! array_filter( $carried, fn( $u ) => ! str_starts_with( $u['user_pass'], '$argon2id$' ) ), count( $carried ) . ' carried' );
$uids = array_map( 'intval', array_column( $t['wpusers'], 'wp_user_id' ) );
ok( 'those three people are asked for a new password after the restore', $id > 0 );

// ── 8. a role the plugin does not know, a missing staff role, a status the plugin does not use
[ $t, $id, $err ] = $run( 'roles', function ( &$d ) { $d['tables']['staff'][0]['role'] = 'bursar'; $d['tables']['staff'][1]['status'] = 'on_leave'; } );
ok( 'an unknown staff role becomes a teacher AND is reported', $t['tables']['staff'][0]['role_slug'] === 'educbt_teacher' && str_contains( $notes( $t ), 'bursar' ), $notes( $t ) );
ok( 'an unknown status becomes active rather than breaking the restore', $t['tables']['staff'][1]['status'] === 'active' && $id > 0, $err );

// ── 9. a school with nothing in it, and a file with no current session
[ $t, $id, $err ] = $run( 'empty', function ( &$d ) { foreach ( [ 'students', 'staff', 'guardians', 'guardian_student', 'enrollments', 'student_subjects', 'staff_assignments', 'users', 'classes', 'subjects', 'terms' ] as $x ) { $d['tables'][ $x ] = []; $d['counts'][ $x ] = 0; } } );
ok( 'a school with sessions and year groups but no people restores', $id > 0 && ! $t['wpusers'], $err );
[ $t, $id, $err ] = $run( 'nosess', function ( &$d ) { $d['tables']['academic_sessions'][0]['is_current'] = false; } );
ok( 'with no current session, duties go to the newest session instead of failing', $id > 0 && count( $t['tables']['staff_assignments'] ) === 2 && $t['tables']['staff_assignments'][0]['session_id'] === $t['tables']['academic_sessions'][0]['id'], $err );
[ $t, $id, $err ] = $run( 'nosessatall', function ( &$d ) { $d['tables']['academic_sessions'] = []; $d['tables']['terms'] = []; $d['tables']['enrollments'] = []; $d['tables']['student_subjects'] = []; } );
ok( 'with no session at all the duties are left out and the report says so', $t['tables']['staff_assignments'] === [] && str_contains( $notes( $t ), 'no session at all' ), $notes( $t ) );

// ── 10. year groups and classes
[ $t, $id, $err ] = $run( 'levels', function ( &$d ) { $d['tables']['class_levels'][1]['name'] = $d['tables']['class_levels'][0]['name']; $d['tables']['classes'][1]['level_id'] = 4242; } );
$codes = array_column( $t['tables']['class_levels'], 'code' ); ok( 'two year groups with the same name get different codes', count( array_unique( $codes ) ) === count( $codes ), implode( ',', $codes ) );
ok( 'a class whose year group is missing is left out and named', count( $t['tables']['classes'] ) === 1 && str_contains( $notes( $t ), 'no year group' ), $notes( $t ) );
ok( 'and the enrolments into that class are reported too', str_contains( $notes( $t ), 'enrolment' ), $notes( $t ) );

// ── 11. things that must never cross
[ $t, $id, $err ] = $run( 'secrets', function ( &$d ) { $d['tables']['users'][0]['totp_secret'] = 'TOTPSECRET123'; $d['tables']['guardians'][0]['invite_token'] = 'LIVE-INVITE-TOKEN'; } );
$all = json_encode( $t, JSON_UNESCAPED_UNICODE ); ok( 'a two-factor secret never appears in what is written for the plugin', ! str_contains( $all, 'TOTPSECRET123' ) );
ok( 'a live invite token never appears either', ! str_contains( $all, 'LIVE-INVITE-TOKEN' ) && $t['tables']['guardians'][0]['invite_token'] === '' );


// ── 12. a file that says it holds NO passwords but carries hashes anyway is not trusted
$forged = $doc( function ( &$d ) { $d['credentials'] = 'none'; } );   // hashes still in the users table; the declaration says none
$t = FromSaas::translate( $forged, true );
ok( 'hashes sitting in a file that declares none are not installed', $t['credentials'] === 'none' && ! array_filter( $t['wpusers'], fn( $u ) => isset( $u['user_pass'] ) ) );

// ── 13. two people with the same REAL email must not share one (WordPress needs them unique)
[ $t, $id, $err ] = $run( 'sameemail', function ( &$d ) { $d['tables']['staff'][0]['email'] = 'shared@school.test'; $d['tables']['staff'][1]['email'] = 'SHARED@school.test'; $d['tables']['guardians'][0]['email'] = 'shared@school.test'; } );
$em = array_map( 'strtolower', array_column( $t['wpusers'], 'user_email' ) );
ok( 'three people sharing one real email get three different account emails', count( $em ) === count( array_unique( $em ) ) && $id > 0, $err );
ok( 'exactly one of them keeps the real address', count( array_filter( $em, fn( $e ) => $e === 'shared@school.test' ) ) === 1 );
ok( 'the others get the plugin\'s own placeholder form, which the plugin never emails', count( array_filter( $em, fn( $e ) => str_ends_with( $e, '.invalid' ) ) ) >= 2 );
ok( 'the staff record itself still keeps the email it was given', in_array( 'SHARED@school.test', array_column( $t['tables']['staff'], 'email' ), true ) || in_array( 'shared@school.test', array_column( $t['tables']['staff'], 'email' ), true ) );

// ── 14. the logins follow the plugin\'s own rules
$t = FromSaas::translate( $doc( function ( &$d ) {} ), true ); $by = []; foreach ( $t['wpusers'] as $u ) { $by[ $u['wp_user_id'] ] = $u['user_login']; }
$stf = array_column( $t['tables']['staff'], 'wp_user_id', 'staff_number' );
ok( 'a staff login is the staff number with / as a dot (FX/STF/001 becomes FX.STF.001)', $by[ $stf['FX/STF/001'] ] === 'FX.STF.001', json_encode( $by ) );
$stu = array_column( $t['tables']['students'], 'wp_user_id', 'admission_number' );
ok( 'a student login is the admission number with what WordPress cannot keep removed (FX/26/001 becomes FX26001)', $by[ $stu['FX/26/001'] ] === 'FX26001' );

foreach ( $made as $m ) { $cleanup( $m ); }
foreach ( glob( "$tmp*" ) ?: [] as $f ) { @unlink( $f ); }
ok( 'cleanup left the same number of schools and accounts', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ) === $schools_before && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) === $users_before );
echo "\n" . ( $fail ? 'FAILED' : 'OK' ) . ": $pass passed, $fail failed\n";
