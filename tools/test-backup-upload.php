<?php
/**
 * The chunked upload service: pieces in order, size limits, no path tricks, one person's upload is not another's,
 * and unfinished uploads are cleaned up.
 *   wp eval-file tools/test-backup-upload.php
 */
use EduCBTPro\Backup\{ ChunkedUpload as U, FormatError };
$GLOBALS['pass'] = 0; $GLOBALS['fail'] = 0;
function ok( $n, $c, $x = '' ) { global $pass, $fail; if ( $c ) { $pass++; echo "PASS  $n\n"; } else { $fail++; echo "FAIL  $n $x\n"; } }
function refused( callable $f ): ?string { try { $f(); } catch ( FormatError $e ) { return $e->getMessage(); } return null; }

$dir = sys_get_temp_dir() . '/educbt-up-' . getmypid(); mkdir( $dir );
$u = new U( $dir ); $data = random_bytes( 3000 ); $a = substr( $data, 0, 1000 ); $b = substr( $data, 1000, 1000 ); $c = substr( $data, 2000 );
$admin = (int) get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0]; wp_set_current_user( $admin );

$id = $u->start( 3000 );
ok( 'an upload gets a random 32-character id that can never be a path', preg_match( '/^[a-f0-9]{32}$/', $id ) === 1 && U::new_id() !== U::new_id() );
ok( 'pieces in order add up to exactly the original file, byte for byte', ( function () use ( $u, $id, $a, $b, $c, $data ) { $u->add( $id, 0, $a ); $u->add( $id, 1, $b ); $r = $u->add( $id, 2, $c ); return $r['done'] && file_get_contents( $u->finish( $id ) ) === $data; } )() );
$u->discard( $id ); ok( 'discard removes the file and its record', ! glob( "$dir/up-*" ) );

$id = $u->start( 3000 ); $u->add( $id, 0, $a );
ok( 'the same piece twice is refused (it would corrupt the file)', refused( fn() => $u->add( $id, 0, $a ) ) !== null );
ok( 'a skipped piece is refused', refused( fn() => $u->add( $id, 2, $c ) ) !== null );
ok( 'and the file still holds only the good piece', filesize( "$dir/up-$id.part" ) === 1000 );
ok( 'finishing early is refused', refused( fn() => $u->finish( $id ) ) !== null );
ok( 'more data than announced is refused', refused( fn() => $u->add( $id, 1, str_repeat( 'x', 2500 ) ) ) !== null && filesize( "$dir/up-$id.part" ) === 1000 );
ok( 'an empty piece is refused', refused( fn() => $u->add( $id, 1, '' ) ) !== null );
$big = new U( $dir ); $bid = $big->start( 20 * 1024 * 1024 );
ok( 'one oversized piece is refused', refused( fn() => $big->add( $bid, 0, str_repeat( 'x', U::MAX_PIECE_BYTES + 1 ) ) ) !== null ); $big->discard( $bid );

ok( 'an empty file is refused up front', refused( fn() => $u->start( 0 ) ) !== null );
ok( 'a file bigger than any backup can be is refused up front', refused( fn() => $u->start( 500 * 1024 * 1024 ) ) !== null );

foreach ( [ '../../etc/passwd', '..%2f..%2fwp-config', str_repeat( 'a', 31 ), str_repeat( 'g', 32 ), str_repeat( 'A', 32 ), '', "$id/../x" ] as $bad ) {
    ok( 'a made-up upload id is refused: ' . substr( json_encode( $bad ), 0, 28 ), refused( fn() => $u->add( $bad, 0, 'x' ) ) !== null && refused( fn() => $u->finish( $bad ) ) !== null && ! U::valid_id( $bad ) );
}
ok( 'discarding a made-up id does nothing and touches nothing', ( function () use ( $u, $dir, $id ) { $u->discard( '../../x' ); return is_file( "$dir/up-$id.part" ); } )() );
ok( 'an id that is well formed but does not exist is refused', refused( fn() => $u->add( str_repeat( 'a', 32 ), 0, 'x' ) ) !== null );

ok( 'the person who started an upload owns it', $u->belongs_to( $id, $admin ) );
ok( 'another person does not', ! $u->belongs_to( $id, $admin + 999 ) );
ok( 'an upload that does not exist belongs to no one', ! $u->belongs_to( str_repeat( 'b', 32 ), $admin ) );

// stale uploads are swept, including a record whose file is already gone
$old = $u->start( 100 ); touch( "$dir/up-$old.part", time() - U::STALE_SECONDS - 60 );
file_put_contents( "$dir/up-" . str_repeat( 'c', 32 ) . '.json', '{}' ); touch( "$dir/up-" . str_repeat( 'c', 32 ) . '.json', time() - U::STALE_SECONDS - 60 );
$u->sweep();
ok( 'an unfinished upload older than six hours is removed', ! is_file( "$dir/up-$old.part" ) && ! is_file( "$dir/up-$old.json" ) );
ok( 'a leftover record with no file is removed too', ! is_file( "$dir/up-" . str_repeat( 'c', 32 ) . '.json' ) );
ok( 'a recent unfinished upload is left alone', is_file( "$dir/up-$id.part" ) );

array_map( 'unlink', glob( "$dir/*" ) ); rmdir( $dir );
echo "\n" . ( $GLOBALS['fail'] ? 'FAILED' : 'OK' ) . ": {$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
