<?php
/**
 * The restore's translation rules, with no WordPress and no database: every column rule of the Registry applied to
 * rows, including the cases that must refuse or clear rather than point at someone else's data.
 *
 *   php tools/test-backup-remapper.php
 */
define( 'ABSPATH', '/' );
foreach ( [ 'Format', 'FormatError', 'Registry', 'Remapper' ] as $f ) { require __DIR__ . "/../includes/Backup/$f.php"; }
use EduCBTPro\Backup\{ Registry, Remapper, FormatError };

$pass = 0; $fail = 0;
function ok( $name, $cond, $extra = '' ) { global $pass, $fail; if ( $cond ) { $pass++; echo "PASS  $name\n"; } else { $fail++; echo "FAIL  $name $extra\n"; } }
function refuses( callable $f ): ?string { try { $f(); } catch ( FormatError $e ) { return $e->getMessage(); } return null; }

$T = Registry::tables();
$r = new Remapper( 77 );

// pk + school
$row = $r->row( 'academic_sessions', $T['academic_sessions'], [ 'id' => 5, 'school_id' => 1, 'name' => '2025/2026' ] );
ok( 'the old id is removed so the database assigns a new one', ! array_key_exists( 'id', $row ) );
ok( 'the school id becomes the NEW school', $row['school_id'] === 77 && $row['name'] === '2025/2026' );
$r->learn( 'academic_sessions', 5, 905 );

// ref, required, translated
$term = $r->row( 'terms', $T['terms'], [ 'id' => 9, 'school_id' => 1, 'session_id' => 5, 'name' => 'First' ] );
ok( 'a link to another table is translated to the NEW id', $term['session_id'] === 905 );
// ref, required, missing from the file: must refuse, never keep the stale id
$kept = $r->row( 'terms', $T['terms'], [ 'id' => 10, 'school_id' => 1, 'session_id' => 4242, 'title' => 'Orphan term' ] );
ok( 'a REQUIRED link to a record not in the file keeps the row (it is the school\'s data)', $kept['title'] === 'Orphan term' );
ok( 'but never keeps the stale id: it becomes "none" (0)', $kept['session_id'] === 0 );
ok( 'and it is reported, summarised per column', $r->dangling() === [ 'terms.session_id -> academic_sessions' => 1 ], json_encode( $r->dangling() ) );

// ref, optional
$cl = $r->row( 'class_levels', $T['class_levels'], [ 'id' => 1, 'school_id' => 1, 'next_level_id' => 0 ] );
ok( 'an empty optional link stays empty (0 stays 0)', $cl['next_level_id'] === 0 );
$cl = $r->row( 'class_levels', $T['class_levels'], [ 'id' => 1, 'school_id' => 1, 'next_level_id' => null ] );
ok( 'an empty optional link stays NULL when the table uses NULL', $cl['next_level_id'] === null );
$q = $r->row( 'subjects_v2', $T['subjects_v2'], [ 'id' => 3, 'school_id' => 1, 'department_id' => 31337, 'legacy_subject_id' => null ] );
ok( 'an OPTIONAL link to a record not in the file is emptied, never left pointing at another school', $q['department_id'] === null );

// self reference, parent comes later
$a = $r->row( 'class_levels', $T['class_levels'], [ 'id' => 1, 'school_id' => 1, 'next_level_id' => 2 ] );
ok( 'a self-link to a row not inserted yet is parked as empty for now', $a['next_level_id'] === 0 || $a['next_level_id'] === null );
$r->learn( 'class_levels', 1, 501 ); $r->learn( 'class_levels', 2, 502 );
ok( 'and resolved on the second pass to the NEW ids', $r->resolved_deferred( 'class_levels' ) === [ [ 501, 'next_level_id', 502 ] ] );
$b = $r->row( 'class_levels', $T['class_levels'], [ 'id' => 7, 'school_id' => 1, 'next_level_id' => 8 ] );
ok( 'a parked link whose target never arrives is dropped, not guessed', ! in_array( [ 0, 'next_level_id', 502 ], $r->resolved_deferred( 'class_levels' ), true ) && count( $r->resolved_deferred( 'class_levels' ) ) === 1 );

// user
$r->learn_user( 40, 9001 );
$st = $r->row( 'students', $T['students'], [ 'id' => 1, 'school_id' => 1, 'wp_user_id' => 40, 'passport_photo' => '' ] );
ok( 'a WordPress user link goes to the NEW account created on restore', $st['wp_user_id'] === 9001 );
$st = $r->row( 'students', $T['students'], [ 'id' => 2, 'school_id' => 1, 'wp_user_id' => 1, 'passport_photo' => '' ] );
ok( 'an account that was NOT carried (e.g. the site administrator) becomes "no one", never the same id here', $st['wp_user_id'] === 0 );
ok( 'a missing user link stays as it was', $r->row( 'students', $T['students'], [ 'id' => 3, 'school_id' => 1, 'wp_user_id' => 0, 'passport_photo' => '' ] )['wp_user_id'] === 0 );

// file
$r->learn_file( 'https://old.example/wp-content/uploads/a.jpg', 'https://new.example/wp-content/uploads/restored/a.jpg' );
$st = $r->row( 'students', $T['students'], [ 'id' => 4, 'school_id' => 1, 'wp_user_id' => 0, 'passport_photo' => 'https://old.example/wp-content/uploads/a.jpg' ] );
ok( 'a file link points at the file re-saved on this site', $st['passport_photo'] === 'https://new.example/wp-content/uploads/restored/a.jpg' );
$st = $r->row( 'students', $T['students'], [ 'id' => 5, 'school_id' => 1, 'wp_user_id' => 0, 'passport_photo' => 'https://old.example/wp-content/uploads/gone.jpg' ] );
ok( 'a photo that could not be carried becomes empty, not a dead link to the old site', $st['passport_photo'] === '' );

// strip / clear
$g = $r->row( 'guardians', $T['guardians'], [ 'id' => 1, 'school_id' => 1, 'wp_user_id' => 0, 'invite_token' => 'SECRET-LIVE-TOKEN' ] );
ok( 'a live invite token is never carried', $g['invite_token'] === '' );
$au = $r->row( 'audit_logs', $T['audit_logs'], [ 'id' => 1, 'school_id' => 1, 'user_id' => 0, 'object_id' => 555 ] );
ok( 'an ambiguous object link is cleared: a wrong link is worse than none', $au['object_id'] === 0 );

// ids (JSON list of ids)
foreach ( [ 11 => 211, 12 => 212 ] as $o => $n ) { $r->learn( 'questions', $o, $n ); }
$r->learn( 'exams', 1, 301 ); $r->learn( 'students', 1, 401 );
$ea = $r->row( 'exam_attempts', $T['exam_attempts'], [ 'id' => 1, 'school_id' => 1, 'exam_id' => 1, 'student_id' => 1, 'question_order' => '[12,11,99]', 'session_key' => 'live' ] );
ok( 'a JSON list of question ids is translated, keeping the order', strpos( $ea['question_order'], '212,211' ) !== false || $ea['question_order'] === '[212,211]', $ea['question_order'] );
ok( 'an id in the list that is not in the file is DROPPED, never left pointing at another school', $ea['question_order'] === '[212,211]', $ea['question_order'] );
ok( 'a live session key is never carried, and is replaced by a NEW random value', $ea['session_key'] !== 'live' && strlen( $ea['session_key'] ) === 40 );
$ea2 = $r->row( 'exam_attempts', $T['exam_attempts'], [ 'id' => 9, 'school_id' => 1, 'exam_id' => 1, 'student_id' => 1, 'question_order' => '', 'session_key' => 'live' ] );
ok( 'two rows never get the same replacement (the column is unique)', $ea2['session_key'] !== $ea['session_key'] );
ok( 'an empty list stays empty', $r->row( 'exam_attempts', $T['exam_attempts'], [ 'id' => 2, 'school_id' => 1, 'exam_id' => 1, 'student_id' => 1, 'question_order' => '', 'session_key' => '' ] )['question_order'] === '' );
ok( 'text that is not a list is left untouched, not damaged', $r->row( 'exam_attempts', $T['exam_attempts'], [ 'id' => 3, 'school_id' => 1, 'exam_id' => 1, 'student_id' => 1, 'question_order' => 'not json', 'session_key' => '' ] )['question_order'] === 'not json' );

// userids (JSON list of WordPress user ids)
$r->learn_user( 41, 9002 );
$mt = $r->row( 'message_threads', $T['message_threads'], [ 'id' => 1, 'school_id' => 1, 'created_by' => 40, 'participants' => '[40,41,1]' ] );
ok( 'thread participants are translated to the NEW accounts', $mt['participants'] === '[9001,9002]', $mt['participants'] );
ok( 'and an account that was not carried (the administrator, id 1) is dropped from the list', strpos( $mt['participants'], ',1]' ) === false );
ok( 'the person who created it is translated too', $mt['created_by'] === 9001 );

// "0 = no link" on a required column is the plugin's own convention and is allowed
$sr = $r->row( 'results', $T['results'], [ 'id' => 1, 'school_id' => 1, 'exam_id' => 0, 'exam_attempt_id' => 0, 'student_id' => 1 ] );
ok( 'a required link written as 0 by the plugin ("none") passes through as 0', $sr['exam_id'] === 0 && $sr['student_id'] === 401 );

// columns the registry does not mention are copied verbatim
$row = $r->row( 'academic_sessions', $T['academic_sessions'], [ 'id' => 9, 'school_id' => 1, 'name' => "O'Brien \"quoted\" \u{00e9}\u{4e2d}", 'extra_future_col' => 'kept' ] );
ok( 'ordinary columns are copied exactly, including quotes and non-English text', $row['name'] === "O'Brien \"quoted\" \u{00e9}\u{4e2d}" && $row['extra_future_col'] === 'kept' );

// two schools restored one after the other must not share memory
$r2 = new Remapper( 88 );
ok( 'a second restore starts with no memory of the first', $r2->new_id( 'academic_sessions', 5 ) === null && $r2->new_user( 40 ) === null );

// every rule kind in the registry is handled by the engine
$kinds = []; foreach ( $T as $t => $d ) { foreach ( $d['cols'] as $c => $rule ) { $kinds[ $rule['rule'] ] = true; } }
$handled = [ 'pk', 'school', 'strip', 'fresh', 'clear', 'ref', 'user', 'file', 'ids', 'userids' ];
ok( 'the registry uses no rule kind the engine does not know', array_diff( array_keys( $kinds ), $handled ) === [], implode( ',', array_diff( array_keys( $kinds ), $handled ) ) );

echo "\n" . ( $fail ? 'FAILED' : 'OK' ) . ": $pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
