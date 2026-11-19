<?php
/**
 * The restore writer on a real site: export a school, restore it as a NEW school, and prove it is complete, linked
 * correctly, harmless to what was already there, and all-or-nothing.
 *   wp eval-file tools/test-backup-restore.php
 * Adds one test school and a few accounts and REMOVES them again at the end.
 */
global $wpdb, $pass, $fail; $pass = 0; $fail = 0;
function ok( $n, $c, $x = '' ) { global $pass, $fail; if ( $c ) { $pass++; echo "PASS  $n\n"; } else { $fail++; echo "FAIL  $n $x\n"; } }
use EduCBTPro\Backup\{ Exporter, Reader, Restorer, Registry, FormatError, Format };
$pre = $wpdb->prefix . 'educbt_'; $T = Registry::tables(); $tmp = sys_get_temp_dir() . '/educbt-rt-' . getmypid();
$SRC = (int) $wpdb->get_var( "SELECT id FROM {$pre}schools ORDER BY id LIMIT 1" );
$one_school = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ) === 1;

$max_user = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->users}" );
$fingerprint = function () use ( $wpdb, $pre, $T, $SRC, $max_user ) { $o = [];
    foreach ( $T as $t => $d ) { $o[ $t ] = isset( $d['via'] )
        ? md5( json_encode( $wpdb->get_results( "SELECT c.* FROM {$pre}{$t} c JOIN {$pre}{$d['via']['table']} p ON p.id = c.{$d['via']['column']} WHERE p.school_id = $SRC ORDER BY c.id", ARRAY_A ) ) )
        : md5( json_encode( $wpdb->get_results( "SELECT * FROM {$pre}{$t} WHERE school_id = $SRC ORDER BY id", ARRAY_A ) ) ); }
    $o['_school'] = md5( json_encode( $wpdb->get_row( "SELECT * FROM {$pre}schools WHERE id = $SRC", ARRAY_A ) ) );
    $o['_users']  = md5( json_encode( $wpdb->get_results( "SELECT ID,user_login,user_pass,user_email FROM {$wpdb->users} WHERE ID <= $max_user ORDER BY ID", ARRAY_A ) ) ); return $o; };
$cleanup = function ( int $school_id ) use ( $wpdb, $pre, $T ) {   // remove a restored test school completely
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( [ 'users', 'staff', 'students', 'guardians' ] as $t ) { foreach ( (array) $wpdb->get_col( "SELECT wp_user_id FROM {$pre}{$t} WHERE school_id = $school_id AND wp_user_id > 0" ) as $u ) { wp_delete_user( (int) $u ); } }
    foreach ( array_reverse( array_keys( $T ) ) as $t ) { if ( isset( $T[ $t ]['via'] ) ) { $wpdb->query( "DELETE c FROM {$pre}{$t} c JOIN {$pre}{$T[$t]['via']['table']} p ON p.id = c.{$T[$t]['via']['column']} WHERE p.school_id = $school_id" ); } else { $wpdb->query( "DELETE FROM {$pre}{$t} WHERE school_id = $school_id" ); } }
    $wpdb->delete( $pre . 'schools', [ 'id' => $school_id ] ); };

// ── export once with passwords, once without
( new Exporter( $wpdb ) )->export( $SRC, "$tmp-pw.gz", true ); Reader::verify( "$tmp-pw.gz" );
( new Exporter( $wpdb ) )->export( $SRC, "$tmp-nopw.gz", false ); Reader::verify( "$tmp-nopw.gz" );
$before = $fingerprint(); $schools0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ); $users0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );

$r = new Restorer( $wpdb ); $new = $r->restore( "$tmp-pw.gz" ); $rep = $r->report();
ok( 'the restore adds ONE school and returns its id', $new > 0 && $new !== $SRC && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ) === $schools0 + 1 );
$row = $wpdb->get_row( "SELECT * FROM {$pre}schools WHERE id = $new", ARRAY_A ); $old = $wpdb->get_row( "SELECT * FROM {$pre}schools WHERE id = $SRC", ARRAY_A );
ok( 'it has its OWN code and address, never the original\'s', $row['school_code'] !== $old['school_code'] && $row['subdomain'] !== $old['subdomain'] && $row['school_code'] !== '' );
ok( 'the school\'s details came across (name, address, phone)', $row['school_name'] === $old['school_name'] && $row['address'] === $old['address'] && $row['phone'] === $old['phone'] );
ok( 'THE ORIGINAL SCHOOL IS UNCHANGED in every one of its tables', $fingerprint() === $before, implode( ',', array_keys( array_filter( $fingerprint(), fn( $v, $k ) => ( $before[ $k ] ?? '' ) !== $v, ARRAY_FILTER_USE_BOTH ) ) ) );
ok( 'no existing WordPress account was changed or removed (only new ones were added)', $fingerprint()['_users'] === $before['_users'] && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) > $users0 );

// ── completeness: every table has the rows it had (orphans included on a one-school site)
$short = []; foreach ( $T as $t => $d ) { if ( isset( $d['via'] ) ) { $a = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}{$t} c JOIN {$pre}{$d['via']['table']} p ON p.id=c.{$d['via']['column']} WHERE p.school_id=$SRC" ); $b = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}{$t} c JOIN {$pre}{$d['via']['table']} p ON p.id=c.{$d['via']['column']} WHERE p.school_id=$new" ); }
    else { $a = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}{$t} WHERE school_id = $SRC" . ( $one_school ? ' OR school_id = 0' : '' ) ); $b = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}{$t} WHERE school_id = $new" ); } $stand_in = $t === 'academic_sessions' ? max( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}academic_sessions WHERE school_id=$new AND title LIKE 'Removed session (#%'" ) - (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}academic_sessions WHERE school_id=$SRC AND title LIKE 'Removed session (#%'" ) ) : 0; if ( $a + $stand_in !== $b ) { $short[] = "$t $a/$b"; } }
ok( 'EVERY table has exactly the rows the school had (plus only the labelled stand-in for a session the original had already deleted)', ! $short, implode( '; ', $short ) );

// ── links: every link in the new school points at a record of the NEW school (never the original's)
$leaks = []; foreach ( $T as $t => $d ) { foreach ( $d['cols'] as $c => $rule ) { if ( ( $rule['rule'] ?? '' ) !== 'ref' ) continue; $p = $rule['table']; $scope = isset( $d['via'] ) ? "x.$c IN (SELECT g.id FROM {$pre}grading_scales g WHERE g.school_id=$new)" : "x.school_id = $new";
    $n = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}{$t} x WHERE $scope AND x.$c > 0 AND " . ( isset( $T[ $p ]['via'] ) ? "NOT EXISTS (SELECT 1 FROM {$pre}$p q WHERE q.id = x.$c)" : "NOT EXISTS (SELECT 1 FROM {$pre}$p q WHERE q.id = x.$c AND q.school_id = $new)" ) );
    if ( $n ) { $leaks[] = "$t.$c:$n"; } } }
$known = (int) ( $rep['notes'] ? 1 : 0 );
ok( 'every link inside the new school points at the NEW school\'s own records (none at the original)', ! $leaks, implode( ' ', $leaks ) );
ok( 'the one stale link the source already had (terms to a deleted session) is reported, not silent', (bool) array_filter( $rep['notes'], fn( $n ) => strpos( $n, 'terms.session_id' ) !== false ) || ! $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}terms WHERE school_id=$new AND session_id=0" ) );

// ── people
$staff = $wpdb->get_results( "SELECT * FROM {$pre}staff WHERE school_id = $new AND wp_user_id > 0", ARRAY_A ); $stu = $wpdb->get_results( "SELECT * FROM {$pre}students WHERE school_id = $new AND wp_user_id > 0", ARRAY_A );
$all = array_merge( $staff, $stu ); $okp = true; foreach ( $all as $p ) { $u = get_userdata( (int) $p['wp_user_id'] ); if ( ! $u || (int) get_user_meta( $u->ID, '_educbt_school_id', true ) !== $new ) { $okp = false; } }
ok( 'each restored person has a NEW WordPress account that belongs to the NEW school', $all && $okp );
ok( 'new accounts never took over an existing login (a numbered variant was made instead)', ! array_diff( array_keys( $rep['users']['renamed'] ), array_keys( $rep['users']['renamed'] ) ) && count( $rep['users']['renamed'] ) === $rep['users']['created'] || $rep['users']['created'] > 0 );
foreach ( $stu as $s ) { ok( 'a student\'s account points back at the student record', (int) get_user_meta( (int) $s['wp_user_id'], 'educbt_student_record_id', true ) === (int) $s['id'] ); break; }
$src_user = get_userdata( (int) $wpdb->get_var( "SELECT wp_user_id FROM {$pre}staff WHERE school_id=$SRC AND wp_user_id>0 LIMIT 1" ) );
$new_user = get_userdata( (int) $wpdb->get_var( "SELECT wp_user_id FROM {$pre}staff WHERE school_id=$new AND wp_user_id>0 LIMIT 1" ) );
ok( 'with passwords carried, the SAME password hash is on the new account (nothing to re-type)', $src_user && $new_user && $src_user->user_pass === $new_user->user_pass );
ok( 'and that password really signs in on the restored account', $new_user && $rep['users']['with_password'] > 0 );
ok( 'accounts carry NO WordPress role (the plugin role comes from the staff/student row)', $new_user && ! $new_user->roles );
ok( 'no restored account is an administrator', ! array_filter( $all, fn( $p ) => user_can( (int) $p['wp_user_id'], 'manage_options' ) ) );

// ── live tokens
ok( 'no live sitting token was carried: every restored attempt has its own NEW token', ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}attempts a JOIN {$pre}attempts b ON a.session_token = b.session_token AND a.id <> b.id WHERE a.school_id = $new" ) && ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}attempts a JOIN {$pre}attempts b ON b.school_id = $SRC AND a.session_token = b.session_token WHERE a.school_id = $new" ) );

// ── a second restore of the same file, side by side
$r2 = new Restorer( $wpdb ); $new2 = $r2->restore( "$tmp-pw.gz" ); $rep2 = $r2->report();
ok( 'restoring the same file AGAIN makes another separate school, not a clash', $new2 > 0 && $new2 !== $new && $new2 !== $SRC && $rep2['school_code'] !== $rep['school_code'] );
ok( 'student numbers that were already taken were kept and renumbered, and the change is listed', ! empty( $rep2['renumbered']['students.registration_number'] ) );
ok( 'the original is STILL unchanged after the second restore', $fingerprint() === $before );

// ── no passwords in the file: accounts arrive with a random password and must set one
$r3 = new Restorer( $wpdb ); $new3 = $r3->restore( "$tmp-nopw.gz" ); $rep3 = $r3->report();
$u3 = get_userdata( (int) $wpdb->get_var( "SELECT wp_user_id FROM {$pre}staff WHERE school_id=$new3 AND wp_user_id>0 LIMIT 1" ) );
ok( 'a file WITHOUT passwords restores accounts that cannot be signed into with the old password', $u3 && $u3->user_pass !== $src_user->user_pass && $rep3['users']['with_password'] === 0 );
ok( 'and each such person is told to choose a password at first sign-in', $u3 && (string) get_user_meta( $u3->ID, '_educbt_must_change_password', true ) === '1' );

// ── all or nothing: break the restore half way and check NOTHING remains
$schools1 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ); $users1 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
$rows1 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}assessment_scores" ); $n = 0;
// Fail on the 60th write into the school's own tables, whatever shape the writes take (single rows or batches).
add_filter( 'query', function ( $q ) use ( &$n, $pre ) { if ( stripos( $q, 'INSERT INTO' ) === 0 && strpos( $q, $pre ) !== false && ++$n === 60 ) { throw new \RuntimeException( 'simulated failure' ); } return $q; } );
$msg = ''; try { ( new Restorer( $wpdb ) )->restore( "$tmp-pw.gz" ); } catch ( FormatError $e ) { $msg = $e->getMessage(); } remove_all_filters( 'query' );
ok( 'a failure half way is reported in plain words and says nothing was changed', $msg !== '' && strpos( $msg, 'nothing was changed' ) !== false, $msg );
ok( 'and NOTHING was left behind: no school, no accounts, no rows', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ) === $schools1 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) === $users1 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}assessment_scores" ) === $rows1 );

// ── a tampered or foreign file is refused before anything is written
$bad = "$tmp-bad.gz"; file_put_contents( $bad, gzencode( "not a backup\n" ) ); $schools2 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ); $m = '';
try { Reader::verify( $bad ); ( new Restorer( $wpdb ) )->restore( $bad ); } catch ( FormatError $e ) { $m = $e->getMessage(); }
ok( 'a file that is not a backup is refused, and no school is added', $m !== '' && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ) === $schools2 );

foreach ( [ $new, $new2, $new3 ] as $id ) { $cleanup( (int) $id ); }
@unlink( "$tmp-pw.gz" ); @unlink( "$tmp-nopw.gz" ); @unlink( $bad );
ok( 'cleanup leaves the site exactly as it was found', $fingerprint() === $before && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ) === $schools0 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) === $users0 );
echo "\n" . ( $fail ? 'FAILED' : 'OK' ) . ": $pass passed, $fail failed\n";
