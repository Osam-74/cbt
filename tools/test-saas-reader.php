<?php
/**
 * Opening a school backup made by the EduCBT platform: real platform files pass; damage of every kind is refused.
 *   SAAS_FIXTURES=/tmp/saas-fixture wp eval-file tools/test-saas-reader.php
 * The fixtures are produced by the platform's own exporter (src/db/make-saas-backup-fixture.ts), so this tests genuine output.
 */
$GLOBALS['pass'] = 0; $GLOBALS['fail'] = 0;
function ok( $n, $c, $x = '' ) { if ( $c ) { $GLOBALS['pass']++; echo "PASS  $n\n"; } else { $GLOBALS['fail']++; echo "FAIL  $n $x\n"; } }
use EduCBTPro\Backup\{ SaasReader, FormatError };
$dir = rtrim( getenv( 'SAAS_FIXTURES' ) ?: '/tmp/saas-fixture', '/' ); $tmp = sys_get_temp_dir() . '/educbt-sr-' . getmypid();
$refuses = function ( string $path ): string { try { SaasReader::open( $path ); } catch ( FormatError $e ) { return $e->getMessage(); } return ''; };
$raw_for_seal = fn() => gzdecode( file_get_contents( "$dir/saas-with-passwords.gz" ) );
$write = function ( string $name, string $bytes ) use ( $tmp ) { $p = "$tmp-$name.gz"; file_put_contents( $p, $bytes ); return $p; };
$parts = fn( string $f ) => json_decode( gzdecode( file_get_contents( $f ) ), true );
/** Edit a real file's document, then re-seal it with a VALID checksum so only the rule under test can refuse it. */
$resealed = function ( callable $edit ) use ( $raw_for_seal ) { $d = json_decode( $raw_for_seal() ); $edit( $d ); unset( $d->checksum ); $d->checksum = hash( 'sha256', SaasReader::canon( $d ) ); return gzencode( json_encode( $d ) ); };

// ── real platform output
$with = SaasReader::open( "$dir/saas-with-passwords.gz" ); $none = SaasReader::open( "$dir/saas-no-passwords.gz" );
ok( 'a real platform backup (with passwords) opens', ( $with['format'] ?? '' ) === 'educbt-school-backup' && count( $with['tables']['students'] ) === 3 );
ok( 'a real platform backup (without passwords) opens', count( $none['tables']['students'] ) === 3 );
ok( 'the credentials flag survives: hashes on, hashes off', $with['credentials'] === 'password-hashes' && $none['credentials'] === 'none' );
ok( 'the hashes are really in the first file and really not in the second', str_starts_with( (string) $with['tables']['users'][0]['password_hash'], '$argon2id$' ) && ! isset( $none['tables']['users'][0]['password_hash'] ) );
ok( 'an empty settings object is still an object after opening (not turned into a list)', $with['school']['settings'] === [] );
ok( 'every table the file counts is there with that many rows', ! array_filter( $with['counts'], fn( $n, $t ) => count( $with['tables'][ $t ] ) !== $n, ARRAY_FILTER_USE_BOTH ) );

// ── damage of every kind is refused, with a reason a person can act on
$good = file_get_contents( "$dir/saas-with-passwords.gz" ); $raw = gzdecode( $good );
$m = $refuses( $write( 'empty', '' ) );                          ok( 'an empty file is refused', stripos( $m, 'empty' ) !== false, $m );
$m = $refuses( "$tmp-missing.gz" );                              ok( 'a missing file is refused', stripos( $m, 'could not be found' ) !== false, $m );
$m = $refuses( $write( 'text', 'hello, not a backup' ) );        ok( 'a plain text file is refused', $m !== '' && stripos( $m, 'valid' ) !== false, $m );
$m = $refuses( $write( 'trunc', substr( $good, 0, (int) ( strlen( $good ) / 2 ) ) ) ); ok( 'a truncated file is refused', $m !== '', $m );
$m = $refuses( $write( 'junkgz', gzencode( 'not json at all' ) ) ); ok( 'valid gzip holding something that is not JSON is refused', $m !== '', $m );
$m = $refuses( $write( 'arr', gzencode( '[1,2,3]' ) ) );         ok( 'JSON that is not an object is refused', $m !== '', $m );
$d = json_decode( $raw ); $d->format = 'something-else'; $m = $refuses( $write( 'fmt', gzencode( json_encode( $d ) ) ) ); ok( 'the wrong format is refused', stripos( $m, 'not an EduCBT school backup' ) !== false, $m );
$d = json_decode( $raw ); $d->version = 99; $m = $refuses( $write( 'ver', gzencode( json_encode( $d ) ) ) ); ok( 'a newer version is refused with advice to update', stripos( $m, 'newer version' ) !== false, $m );
$d = json_decode( $raw ); $d->tables->students[0]->first_name = 'Edited'; $m = $refuses( $write( 'edit', gzencode( json_encode( $d ) ) ) ); ok( 'one edited value is caught by the checksum', stripos( $m, 'integrity' ) !== false, $m );
$d = json_decode( $raw ); array_pop( $d->tables->students ); $m = $refuses( $write( 'rows', gzencode( json_encode( $d ) ) ) ); ok( 'a removed row is caught by the row count', stripos( $m, 'incomplete' ) !== false, $m );
$d = json_decode( $raw ); $d->checksum = str_repeat( '0', 64 ); $m = $refuses( $write( 'sum', gzencode( json_encode( $d ) ) ) ); ok( 'a wrong checksum is refused', stripos( $m, 'integrity' ) !== false, $m );
$d = json_decode( $raw ); unset( $d->checksum ); $m = $refuses( $write( 'nosum', gzencode( json_encode( $d ) ) ) ); ok( 'a missing checksum is refused', stripos( $m, 'integrity' ) !== false, $m );
$d = json_decode( $raw ); $d->checksum = 'ZZ'; $m = $refuses( $write( 'badsum', gzencode( json_encode( $d ) ) ) ); ok( 'a malformed checksum is refused', stripos( $m, 'integrity' ) !== false, $m );
$d = json_decode( $raw ); unset( $d->tables ); $m = $refuses( $write( 'notables', gzencode( json_encode( $d ) ) ) ); ok( 'a file with no tables is refused', stripos( $m, 'missing' ) !== false, $m );
$d = json_decode( $raw ); $d->tables->students = 'oops'; $m = $refuses( $write( 'badtable', gzencode( json_encode( $d ) ) ) ); ok( 'a table that is not a list is refused', stripos( $m, 'malformed' ) !== false, $m );


// ── each rule ALONE: the file is re-sealed with a valid checksum, so nothing but the rule under test can refuse it
$m = $refuses( $write( 'r-fmt', $resealed( fn( $d ) => $d->format = 'something-else' ) ) );      ok( 'ALONE: the wrong format is refused', stripos( $m, 'not an EduCBT school backup' ) !== false, $m );
$m = $refuses( $write( 'r-ver', $resealed( fn( $d ) => $d->version = 99 ) ) );                    ok( 'ALONE: a newer version is refused', stripos( $m, 'newer version' ) !== false, $m );
$m = $refuses( $write( 'r-vers', $resealed( fn( $d ) => $d->version = '1' ) ) );                  ok( 'ALONE: a version that is not a number is refused', stripos( $m, 'newer version' ) !== false, $m );
$m = $refuses( $write( 'r-cnt', $resealed( fn( $d ) => $d->counts->students = 9 ) ) );            ok( 'ALONE: a row count that does not match is refused', stripos( $m, 'incomplete' ) !== false, $m );
$m = $refuses( $write( 'r-cnt2', $resealed( function ( $d ) { unset( $d->counts->students ); } ) ) ); ok( 'ALONE: a table with no count is refused', stripos( $m, 'incomplete' ) !== false, $m );
$m = $refuses( $write( 'r-tab', $resealed( fn( $d ) => $d->tables->students = 'oops' ) ) );       ok( 'ALONE: a table that is not a list is refused', stripos( $m, 'malformed' ) !== false, $m );
$m = $refuses( $write( 'r-sch', $resealed( function ( $d ) { unset( $d->school ); } ) ) );        ok( 'ALONE: no school record is refused', stripos( $m, 'missing' ) !== false, $m );
$m = $refuses( $write( 'r-tabs', $resealed( fn( $d ) => $d->tables = [ 1, 2 ] ) ) );              ok( 'ALONE: tables that are a list, not named tables, are refused', stripos( $m, 'missing' ) !== false, $m );
$ok = SaasReader::open( $write( 'r-ok', $resealed( fn( $d ) => $d->note = 'harmless' ) ) );     ok( 'ALONE: the same re-sealing of an untouched-but-extended file DOES open (the helper is not what refuses things)', ( $ok['note'] ?? '' ) === 'harmless' );
foreach ( [ 'wordpress-hashes', 'PASSWORD-HASHES', 'yes', '', 7 ] as $i => $v ) {
    $o = SaasReader::open( $write( "r-cr$i", $resealed( fn( $d ) => $d->credentials = $v ) ) );
    ok( 'ALONE: a credentials value of ' . json_encode( $v ) . ' is never trusted as passwords', $o['credentials'] === 'none' );
}
$o = SaasReader::open( $write( 'r-cr-none', $resealed( function ( $d ) { unset( $d->credentials ); } ) ) ); ok( 'ALONE: a file from before the credentials field existed carries none', $o['credentials'] === 'none' );
$o = SaasReader::open( $write( 'r-cr-ok', $resealed( fn( $d ) => $d->credentials = 'password-hashes' ) ) ); ok( 'ALONE: only the exact value "password-hashes" turns hashes on', $o['credentials'] === 'password-hashes' );
$m = $refuses( $write( 'r-short', ( function () use ( $raw_for_seal ) { $d = json_decode( $raw_for_seal() ); $d->checksum = substr( hash( 'sha256', SaasReader::canon( ( function ( $x ) { unset( $x->checksum ); return $x; } )( clone $d ) ) ), 0, 40 ); return gzencode( json_encode( $d ) ); } )() ) );
ok( 'ALONE: a shortened (40 character) checksum is refused even though it is a correct prefix', stripos( $m, 'integrity' ) !== false, $m );

// ── things that are not gzip, or that expand without limit
$m = $refuses( $write( 'plainjson', json_encode( [ 'format' => 'educbt-school-backup' ] ) ) );   ok( 'a file that is plain JSON (never compressed) is refused', stripos( $m, 'could not be unpacked' ) !== false, $m );
$m = $refuses( $write( 'plainbrace', '{"format":"educbt-school-backup","version":1}' ) );         ok( 'a plain file that merely starts like JSON is refused', stripos( $m, 'could not be unpacked' ) !== false, $m );

// ── the flag that turns passwords on cannot be forged by editing the file
$d = json_decode( $raw ); $d->credentials = 'password-hashes'; $nh = json_decode( gzdecode( file_get_contents( "$dir/saas-no-passwords.gz" ) ) ); $nh->credentials = 'password-hashes';
$m = $refuses( $write( 'forge', gzencode( json_encode( $nh ) ) ) ); ok( 'turning the passwords flag on in a file that has none breaks its checksum', stripos( $m, 'integrity' ) !== false, $m );
$d = json_decode( $raw ); $d->credentials = 'wordpress-hashes'; $m = $refuses( $write( 'wph', gzencode( json_encode( $d ) ) ) ); ok( 'an unrecognised credentials value is refused by the checksum, never trusted', stripos( $m, 'integrity' ) !== false, $m );

// ── a tiny file that expands enormously is stopped
$bomb = $write( 'bomb', gzencode( '{"format":"educbt-school-backup","pad":"' . str_repeat( 'A', 8 * 1024 * 1024 ) . '"}', 9 ) );
$m = $refuses( $bomb ); ok( 'the real ceiling lets an 8 MB document through to be judged on its content', stripos( $m, 'expands to more than' ) === false, $m );
SaasReader::$ceiling_override = 1024 * 1024; $m = $refuses( $bomb ); SaasReader::$ceiling_override = 0;
ok( 'a tiny file that expands past the ceiling is stopped', stripos( $m, 'expands to more than' ) !== false, $m );
ok( 'and the ceiling is back to normal afterwards', $refuses( $bomb ) === $m ? false : true );
ok( 'the expansion ceiling is a real, finite number', SaasReader::MAX_EXPANDED > 0 && SaasReader::MAX_EXPANDED < 2 * 1024 * 1024 * 1024 );

// ── the canonicaliser agrees with the platform's on hostile input
$cases = json_decode( file_get_contents( "$dir/fuzz.json" ), true ) ?: []; $bad = 0;
foreach ( $cases as $c ) { if ( SaasReader::canon( json_decode( $c['json'] ) ) !== $c['canon'] ) { $bad++; } }
ok( 'the canonicaliser matches the platform byte for byte on ' . count( $cases ) . ' hostile documents', count( $cases ) >= 1000 && $bad === 0, "$bad differ" );

foreach ( glob( "$tmp-*" ) ?: [] as $f ) { @unlink( $f ); }
echo "\n" . ( $GLOBALS['fail'] ? 'FAILED' : 'OK' ) . ": {$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
