<?php
/**
 * The restore in bounded steps. A school added in many small steps must come out IDENTICAL to one added in a single go,
 * a step that is killed part-way must be fully undone, and nobody can sign in to a half-restored school.
 *   wp eval-file tools/test-backup-steps.php
 * Adds test schools and accounts and removes them again at the end.
 */
global $wpdb; $GLOBALS['pass'] = 0; $GLOBALS['fail'] = 0;
function ok( $n, $c, $x = '' ) { if ( $c ) { $GLOBALS['pass']++; echo "PASS  $n\n"; } else { $GLOBALS['fail']++; echo "FAIL  $n $x\n"; } }
use EduCBTPro\Backup\{ Exporter, Reader, Restorer, Registry, FormatError };
$pre = $wpdb->prefix . 'educbt_'; $T = Registry::tables(); $tmp = sys_get_temp_dir() . '/educbt-st-' . getmypid() . '.gz';
$SRC = (int) $wpdb->get_var( "SELECT id FROM {$pre}schools ORDER BY id LIMIT 1" ); $schools0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ); $users0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
( new Exporter( $wpdb ) )->export( $SRC, $tmp, true ); Reader::verify( $tmp );

/** A school's content with every id and link made comparable: rows listed in a stable order, new ids replaced by their position. */
$content = function ( int $sid ) use ( $wpdb, $pre, $T ) { $o = [];
    foreach ( $T as $t => $d ) { $rows = isset( $d['via'] )
        ? $wpdb->get_results( "SELECT c.* FROM {$pre}{$t} c JOIN {$pre}{$d['via']['table']} p ON p.id = c.{$d['via']['column']} WHERE p.school_id = $sid ORDER BY c.id", ARRAY_A )
        : $wpdb->get_results( "SELECT * FROM {$pre}{$t} WHERE school_id = $sid ORDER BY id", ARRAY_A );
        $skip = [ 'id', 'school_id', 'session_token', 'session_key', 'wp_user_id', 'created_at', 'updated_at', 'registration_number' ]; foreach ( $d['cols'] as $c => $r ) { if ( in_array( $r['rule'] ?? '', [ 'ref', 'ids', 'userids', 'user', 'pk', 'school', 'fresh', 'file' ], true ) ) { $skip[] = $c; } }
        $o[ $t ] = array_map( fn( $r ) => array_diff_key( $r, array_flip( $skip ) ), $rows ); }
    return md5( json_encode( $o ) ); };
$links = function ( int $sid ) use ( $wpdb, $pre, $T ) { $bad = 0;   // every link points inside this school
    foreach ( $T as $t => $d ) { foreach ( $d['cols'] as $c => $r ) { if ( ( $r['rule'] ?? '' ) !== 'ref' ) continue; $p = $r['table']; if ( isset( $d['via'] ) || isset( $T[ $p ]['via'] ) ) continue;
        $bad += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}{$t} x WHERE x.school_id = $sid AND x.$c > 0 AND NOT EXISTS (SELECT 1 FROM {$pre}$p q WHERE q.id = x.$c AND q.school_id = $sid)" ); } } return $bad; };
$remove = function ( int $sid ) use ( $wpdb, $pre, $T ) { require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( [ 'users', 'staff', 'students', 'guardians' ] as $t ) { foreach ( (array) $wpdb->get_col( "SELECT wp_user_id FROM {$pre}{$t} WHERE school_id = $sid AND wp_user_id > 0" ) as $u ) { wp_delete_user( (int) $u ); } }
    foreach ( array_reverse( array_keys( $T ) ) as $t ) { if ( isset( $T[ $t ]['via'] ) ) { $wpdb->query( "DELETE c FROM {$pre}{$t} c JOIN {$pre}{$T[$t]['via']['table']} p ON p.id = c.{$T[$t]['via']['column']} WHERE p.school_id = $sid" ); } else { $wpdb->query( "DELETE FROM {$pre}{$t} WHERE school_id = $sid" ); } }
    $wpdb->delete( $pre . 'schools', [ 'id' => $sid ] ); };
$run_steps = function ( float $seconds, ?int &$count = null, int $cap = 0 ) use ( $wpdb, $tmp ) { $r = new Restorer( $wpdb ); $st = $r->begin( $tmp, 'Stepped' ); $count = 0;
    while ( $st['phase'] !== 'done' ) { $r = new Restorer( $wpdb ); $r->max_records_per_step = $cap; $st = json_decode( json_encode( $r->step( $tmp, $st, $seconds ) ), true ); $count++; if ( $count > 5000 ) { throw new \RuntimeException( 'never finishes' ); } } return $st; };

// ── the reference: one go
$one = ( new Restorer( $wpdb ) ); $A = $one->restore( $tmp, 'One go' ); $ref = $content( $A ); $refcount = array_sum( $one->report()['tables'] );

// ── the same file in a few big steps, and in as many tiny steps as the clock allows
$st = $run_steps( 30.0, $n1 ); $B = (int) $st['school'];
ok( 'a restore in one big step finishes and adds a school', $B > 0 && $B !== $A && $st['phase'] === 'done' );
ok( 'its content is IDENTICAL to the one-go restore (every table, every value)', $content( $B ) === $ref );
ok( 'every row has been written exactly once: the same total number of rows', array_sum( $st['report']['tables'] ) === $refcount, array_sum( $st['report']['tables'] ) . ' vs ' . $refcount );
$st2 = $run_steps( 30.0, $n2, 7 ); $C = (int) $st2['school'];   // at most 7 records per step: hundreds of resumes
ok( "a restore forced into tiny steps ($n2 of them) still finishes", $C > 0 && $st2['phase'] === 'done' && $n2 > 50 );
ok( 'and is IDENTICAL again: no row skipped, none added twice', $content( $C ) === $ref );
ok( 'every link in the tiny-step school points inside that school', $links( $C ) === 0, (string) $links( $C ) );
ok( 'row counts match table by table', $st2['report']['tables'] == $st['report']['tables'] );
/** Every account a school's rows point at must exist, and be the SAME PERSON as in the original (same login, bar a numbered suffix). */
$people = function ( int $sid ) use ( $wpdb, $pre ) { $out = [];
    foreach ( [ 'staff', 'students', 'guardians', 'users' ] as $t ) { foreach ( $wpdb->get_results( "SELECT id, wp_user_id FROM {$pre}{$t} WHERE school_id = $sid AND wp_user_id > 0 ORDER BY id", ARRAY_A ) as $r ) { $u = get_userdata( (int) $r['wp_user_id'] ); $out[ "$t#" . $r['id'] ] = $u ? preg_replace( '/-\d+$/', '', $u->user_login ) : 'MISSING'; } }
    ksort( $out ); return array_values( $out ); };
$orig = $people( $SRC );
ok( 'the original has people with accounts to compare (so the next checks mean something)', count( $orig ) >= 3 );
ok( 'one-big-step: every row points at an account that exists and is the same person', $people( $B ) === $orig && ! in_array( 'MISSING', $people( $B ), true ), json_encode( $people( $B ) ) );
ok( 'tiny steps: every row points at an account that exists and is the same person', $people( $C ) === $orig && ! in_array( 'MISSING', $people( $C ), true ), json_encode( $people( $C ) ) );
ok( 'and the accounts are LINKED to their school once finished', count( array_filter( $wpdb->get_col( "SELECT wp_user_id FROM {$pre}staff WHERE school_id = $C AND wp_user_id > 0" ), fn( $u ) => (int) get_user_meta( (int) $u, '_educbt_school_id', true ) === $C ) ) === count( $wpdb->get_col( "SELECT wp_user_id FROM {$pre}staff WHERE school_id = $C AND wp_user_id > 0" ) ) );
$tagged = fn( int $sid ) => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} u WHERE u.user_activation_key LIKE 'educbt-restore:%' AND u.ID IN (SELECT wp_user_id FROM {$pre}staff WHERE school_id = $sid UNION SELECT wp_user_id FROM {$pre}students WHERE school_id = $sid UNION SELECT wp_user_id FROM {$pre}guardians WHERE school_id = $sid)" );
ok( 'a FINISHED restore leaves no restore tag on any person (so a later sweep can never delete real people)', $tagged( $B ) === 0 && $tagged( $C ) === 0 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_activation_key LIKE 'educbt-restore:%'" ) === 0 );
ok( 'the original school is untouched throughout', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}students WHERE school_id = $SRC" ) === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}students WHERE school_id = $A" ) );

// ── nobody can sign in to a half-restored school
$r = new Restorer( $wpdb ); $half = $r->begin( $tmp, 'Half' ); $guard = 0;
while ( $half['phase'] !== 'rows' && $guard++ < 50 ) { $x = new Restorer( $wpdb ); $x->max_records_per_step = 400; $half = $x->step( $tmp, $half, 30.0 ); }
$cut = new Restorer( $wpdb ); $cut->max_records_per_step = 20; $half = $cut->step( $tmp, $half, 30.0 );   // a little way into the rows, not finished
$locked = array_column( array_values( (array) $half['locked'] ), 0 );
ok( 'part-way through, the accounts exist but are LOCKED: none is linked to the school yet', $locked && ! array_filter( $locked, fn( $id ) => get_user_meta( $id, '_educbt_school_id', true ) ) );
ok( 'and none has the original password back yet (they still hold the random one)', $locked && ! array_filter( $locked, fn( $id ) => get_userdata( $id )->user_pass === ( $half['locked'][ array_search( $id, array_column( $half['locked'], 0 ), true ) ][1] ?? 'x' ) && ( $half['locked'][ array_search( $id, array_column( $half['locked'], 0 ), true ) ][1] ?? '' ) !== '' ) );
$mid_school = (int) $half['school'];

// ── a killed request: the state is gone from memory, only the saved state remains, and abort undoes everything
$saved = json_decode( json_encode( $half ), true ); unset( $half, $r );
( new Restorer( $wpdb ) )->abort( $saved );
ok( 'abort removes the half-made school and all its rows', ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools WHERE id = $mid_school" ) && ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}students WHERE school_id = $mid_school" ) );
ok( 'abort removes the accounts it had made', ! array_filter( $locked, fn( $id ) => get_userdata( $id ) ) );
( new Restorer( $wpdb ) )->abort( $saved );
ok( 'aborting twice is harmless', true );
( new Restorer( $wpdb ) )->abort( [ 'phase' => 'people' ] );
ok( 'aborting a restore that never got started is harmless', true );

// ── a state that names a school this restore did NOT make can never remove it (forged, stale, or a bug)
$before = [ 'students' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}students WHERE school_id = $SRC" ), 'scores' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}assessment_scores WHERE school_id = $SRC" ), 'school' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools WHERE id = $SRC" ) ];
$r = new Restorer( $wpdb ); $evil = $r->begin( $tmp, 'Evil twin' ); $evil['school'] = $SRC;
$r->abort( $evil );
ok( 'abort with a state naming an EXISTING school removes nothing of that school', $before === [ 'students' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}students WHERE school_id = $SRC" ), 'scores' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}assessment_scores WHERE school_id = $SRC" ), 'school' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools WHERE id = $SRC" ) ] );
$r2 = new Restorer( $wpdb ); $evil2 = $r2->begin( $tmp, 'Evil twin two' ); $evil2['school'] = $SRC; $evil2['phase'] = 'rows';
$m = ''; try { for ( $i = 0; $i < 3; $i++ ) { $evil2 = ( new Restorer( $wpdb ) )->step( $tmp, $evil2, 5.0 ); } } catch ( \Throwable $e ) { $m = $e->getMessage(); }
( new Restorer( $wpdb ) )->abort( $evil2 );
ok( 'a step failing on a forged state also leaves the existing school whole', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}students WHERE school_id = $SRC" ) === $before['students'] && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools WHERE id = $SRC" ) === 1 );
$one = new Restorer( $wpdb ); $oneid = $one->restore( $tmp, 'Made and unmade' ); $kept = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}students WHERE school_id = $SRC" );
ok( 'the one-go restore still adds a school normally after all this', $oneid > 0 && $oneid !== $SRC ); $remove( $oneid );
ok( 'and the original is still whole', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}students WHERE school_id = $SRC" ) === $kept && $kept === $before['students'] );

// ── a failure in a later step undoes everything, including work done in earlier steps
$r = new Restorer( $wpdb ); $r->max_records_per_step = 5; $st3 = $r->begin( $tmp, 'Fails' ); $st3 = $r->step( $tmp, $st3, 30.0 );
$k = 0; add_filter( 'query', function ( $q ) use ( &$k, $pre ) { if ( stripos( $q, 'INSERT INTO' ) === 0 && strpos( $q, $pre ) !== false && ++$k === 30 ) { throw new \RuntimeException( 'simulated failure' ); } return $q; } );
$msg = ''; $sid = 0; try { $guard = 0; while ( $st3['phase'] !== 'done' && $guard++ < 900 ) { $x = new Restorer( $wpdb ); $x->max_records_per_step = 5; $st3 = $x->step( $tmp, $st3, 30.0 ); $sid = (int) $st3['school']; } } catch ( FormatError $e ) { $msg = $e->getMessage(); } remove_all_filters( 'query' );
ok( 'a failure in a later step is reported in plain words, and says nothing was changed', $msg !== '' && strpos( $msg, 'nothing was changed' ) !== false, $msg );
ok( 'and the site is back to what it was (the failing step undid the earlier steps too)', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ) === $schools0 + 3 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) === $users0 + 3 * (int) $one->report()['users']['created'] );

// ── a damaged saved state is refused, never guessed at
$r = new Restorer( $wpdb ); $s4 = $r->begin( $tmp, 'Damaged' ); $s4 = $r->step( $tmp, $s4, 30.0 ); $s4['phase'] = 'rows'; $s4['remap'] = [ 'v' => 1, 'school' => 999999, 'ids' => [], 'users' => [], 'files' => [], 'dangling' => [], 'deferred' => [] ];
$m = ''; try { ( new Restorer( $wpdb ) )->step( $tmp, $s4, 5.0 ); } catch ( FormatError $e ) { $m = $e->getMessage(); }
ok( 'a saved state that belongs to a different school is refused', $m !== '' );
$s5 = [ 'v' => 1, 'phase' => 'rows', 'offset' => 123457, 'school' => 0, 'remap' => null ]; $m = '';
try { ( new Restorer( $wpdb ) )->step( $tmp, $s5, 5.0 ); } catch ( \Throwable $e ) { $m = $e->getMessage(); }
ok( 'a position in the middle of a record fails loudly instead of misreading', $m !== '' );

foreach ( [ $A, $B, $C ] as $id ) { $remove( (int) $id ); } @unlink( $tmp );
foreach ( $wpdb->get_col( "SELECT id FROM {$pre}schools WHERE id <> $SRC" ) as $id ) { $remove( (int) $id ); }
ok( 'cleanup leaves the site exactly as it was found', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ) === $schools0 && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) === $users0 );
echo "\n" . ( $GLOBALS['fail'] ? 'FAILED' : 'OK' ) . ": {$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
