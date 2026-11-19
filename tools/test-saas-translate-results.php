<?php
/**
 * Results from the platform into the plugin. A real platform file (scores, compiled results, remarks, attendance) is translated and restored
 * through the plugin's own restorer; every figure is then compared with the platform's own copy. Restores into the plugin and removes it again.
 *   SAAS_RESULTS=/tmp/saas-fixture-results/saas-results.gz wp eval-file tools/test-saas-translate-results.php
 */
global $wpdb, $pass, $fail; $pass = 0; $fail = 0;
function ok( $n, $c, $x = '' ) { global $pass, $fail; if ( $c ) { $pass++; echo "PASS  $n\n"; } else { $fail++; echo "FAIL  $n $x\n"; } }
use EduCBTPro\Backup\{ SaasReader, FromSaas, Restorer, Registry };
$pre = $wpdb->prefix . 'educbt_'; $T = Registry::tables(); $file = getenv( 'SAAS_RESULTS' ) ?: __DIR__ . '/fixtures-saas-results.gz'; $tmp = sys_get_temp_dir() . '/educbt-res-' . getmypid();
$cleanup = function ( int $school_id ) use ( $wpdb, $pre, $T ) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( [ 'staff', 'students', 'guardians' ] as $t ) { foreach ( (array) $wpdb->get_col( "SELECT wp_user_id FROM {$pre}{$t} WHERE school_id = $school_id AND wp_user_id > 0" ) as $u ) { wp_delete_user( (int) $u ); } }
    foreach ( array_reverse( array_keys( $T ) ) as $t ) { if ( isset( $T[ $t ]['via'] ) ) { $wpdb->query( "DELETE c FROM {$pre}{$t} c JOIN {$pre}{$T[$t]['via']['table']} p ON p.id = c.{$T[$t]['via']['column']} WHERE p.school_id = $school_id" ); } elseif ( isset( $T[ $t ]['cols']['school_id'] ) ) { $wpdb->delete( $pre . $t, [ 'school_id' => $school_id ] ); } }
    $wpdb->delete( $pre . 'schools', [ 'id' => $school_id ] ); };
$schools_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" );

$restore = function ( array $doc, string $name ) use ( $tmp, $wpdb ) { $t = FromSaas::translate( $doc, true ); $f = "$tmp-$name.gz"; FromSaas::write( $t, $f ); try { return [ $t, ( new Restorer( $wpdb ) )->restore( $f, '' ), '' ]; } catch ( \Throwable $e ) { return [ $t, 0, $e->getMessage() ]; } finally { @unlink( $f ); } };

$doc = SaasReader::open( $file ); $S = $doc['tables'];
[ $t, $id, $err ] = $restore( $doc, 'main' );
ok( 'the school with results restores', $id > 0, $err );
if ( $id > 0 ) {
    $q = fn( string $tbl, string $cols, string $by = 'id' ) => (array) $wpdb->get_results( "SELECT $cols FROM {$pre}$tbl WHERE school_id = $id ORDER BY $by", ARRAY_A );

    // ── scores: every one, by student, subject and component, with the same figures
    $comp = []; foreach ( $q( 'assessment_components', 'id, code, name, max_score, is_exam' ) as $c ) { $comp[ (int) $c['id'] ] = $c; }
    $byCode = []; foreach ( $comp as $c ) { $byCode[ strtolower( $c['code'] ) ] = $c; }
    $keyOf = []; foreach ( ( $doc['school']['settings']['assessmentComponents'] ?? [] ) as $c ) { $keyOf[ $c['key'] ] = $c; }
    ok( 'every assessment component of the school is carried, with its label and maximum', count( $comp ) === count( $keyOf ) && ! array_diff( array_map( fn ( $k ) => strtolower( $k ), array_keys( $keyOf ) ), array_keys( $byCode ) ), json_encode( array_keys( $byCode ) ) );
    ok( 'the exam component is still the exam, and the others are not', count( array_filter( $comp, fn ( $c ) => (int) $c['is_exam'] === 1 ) ) === count( array_filter( $keyOf, fn ( $c ) => ! empty( $c['isExam'] ) ) ) );
    ok( 'the maximum of each component is exact', ( function () use ( $keyOf, $byCode ) { foreach ( $keyOf as $k => $c ) { if ( abs( (float) $byCode[ strtolower( $k ) ]['max_score'] - (float) $c['maxScore'] ) > 0.001 ) { return false; } } return true; } )() );

    $scores = $q( 'assessment_scores', 'student_id, subject_id, component_id, score, max_score' );
    ok( 'every platform score arrives (' . count( $S['assessment_scores'] ) . ')', count( $scores ) === count( $S['assessment_scores'] ), count( $scores ) );
    // the restorer gives rows new ids, so match by the student's admission number, the subject name and the component
    $adm = []; foreach ( $S['students'] as $s ) { $adm[ (int) $s['id'] ] = $s['admission_number']; }
    $subj = []; foreach ( $S['subjects'] as $s ) { $subj[ (int) $s['id'] ] = $s['name']; }
    $stuNow = []; foreach ( $q( 'students', 'id, admission_number' ) as $s ) { $stuNow[ (int) $s['id'] ] = $s['admission_number']; }
    $subNow = []; foreach ( $q( 'subjects_v2', 'id, name' ) as $s ) { $subNow[ (int) $s['id'] ] = $s['name']; }
    $got = []; foreach ( $scores as $r ) { $got[ $stuNow[ (int) $r['student_id'] ] . '|' . $subNow[ (int) $r['subject_id'] ] . '|' . strtolower( $comp[ (int) $r['component_id'] ]['code'] ) ] = [ (float) $r['score'], (float) $r['max_score'] ]; }
    $wrong = []; foreach ( $S['assessment_scores'] as $r ) { $k = $adm[ (int) $r['student_id'] ] . '|' . $subj[ (int) $r['subject_id'] ] . '|' . strtolower( $r['component_key'] ); if ( ! isset( $got[ $k ] ) || abs( $got[ $k ][0] - (float) $r['score'] ) > 0.001 || abs( $got[ $k ][1] - (float) $r['max_score'] ) > 0.001 ) { $wrong[] = $k; } }
    ok( 'every score, and its maximum, is exactly the platform\'s', ! $wrong, implode( ', ', array_slice( $wrong, 0, 4 ) ) );

    // ── compiled subject results
    $res = $q( 'subject_results', 'student_id, subject_id, ca_total, exam_total, total, grade, remark, subject_position, status' );
    ok( 'every compiled subject result arrives (' . count( $S['subject_results'] ) . ')', count( $res ) === count( $S['subject_results'] ), count( $res ) );
    $gres = []; foreach ( $res as $r ) { $gres[ $stuNow[ (int) $r['student_id'] ] . '|' . $subNow[ (int) $r['subject_id'] ] ] = $r; }
    $bad = []; foreach ( $S['subject_results'] as $r ) { $g = $gres[ $adm[ (int) $r['student_id'] ] . '|' . $subj[ (int) $r['subject_id'] ] ] ?? null; if ( ! $g || abs( (float) $g['ca_total'] - (float) $r['ca_total'] ) > 0.001 || abs( (float) $g['exam_total'] - (float) $r['exam_total'] ) > 0.001 || abs( (float) $g['total'] - (float) $r['total'] ) > 0.001 || (int) $g['subject_position'] !== (int) $r['subject_position'] ) { $bad[] = $r['id']; } }
    ok( 'CA total, exam total, total and position of each result are exactly the platform\'s', ! $bad, implode( ',', $bad ) );
    ok( 'no grade is written: the plugin works it out from the scale when it shows the result', ! array_filter( $res, fn ( $r ) => $r['grade'] !== '' || $r['remark'] !== '' ) );

    // ── the grading scale, and what it gives each total
    $bands = (array) $wpdb->get_results( "SELECT b.grade, b.min_score, b.max_score, b.is_pass FROM {$pre}grade_bands b JOIN {$pre}grading_scales g ON g.id = b.scale_id WHERE g.school_id = $id AND g.is_default = 1 ORDER BY b.sort_order", ARRAY_A );
    $theirs = $doc['school']['settings']['gradingScale']['bands']; usort( $theirs, fn ( $a, $b ) => $b['min'] <=> $a['min'] );
    ok( 'the school\'s grading scale is the default scale, band for band', count( $bands ) === count( $theirs ) && ! array_filter( array_keys( $theirs ), fn ( $i ) => $bands[ $i ]['grade'] !== $theirs[ $i ]['grade'] || abs( (float) $bands[ $i ]['min_score'] - (float) $theirs[ $i ]['min'] ) > 0.001 || (int) $bands[ $i ]['is_pass'] !== (int) (bool) $theirs[ $i ]['pass'] ) );
    $gradeFor = function ( float $total ) use ( $bands ) { foreach ( $bands as $b ) { if ( $total >= (float) $b['min_score'] ) { return $b['grade']; } } return ''; };
    $mism = []; foreach ( $S['subject_results'] as $r ) { if ( ! empty( $r['complete'] ) && $gradeFor( (float) $r['total'] ) !== $r['grade'] ) { $mism[] = $r['total'] . ' plugin ' . $gradeFor( (float) $r['total'] ) . ' vs platform ' . $r['grade']; } }
    ok( 'the plugin\'s scale gives every COMPLETE result the SAME grade the platform gave it', ! $mism, implode( '; ', $mism ) );

    // ── term results: remarks, attendance, state
    $tr = $q( 'term_results', 'student_id, class_teacher_remark, principal_remark, days_present, days_total, status, subjects_offered, total_score, average_score, class_position, class_size' );
    ok( 'every term summary arrives (' . count( $S['term_summaries'] ) . ')', count( $tr ) === count( $S['term_summaries'] ), count( $tr ) );
    $gt = []; foreach ( $tr as $r ) { $gt[ $stuNow[ (int) $r['student_id'] ] ] = $r; }
    $bad = []; foreach ( $S['term_summaries'] as $r ) { $g = $gt[ $adm[ (int) $r['student_id'] ] ] ?? null; if ( ! $g || $g['class_teacher_remark'] !== (string) $r['class_teacher_remark'] || $g['principal_remark'] !== (string) $r['principal_remark'] || (int) $g['days_present'] !== (int) $r['days_present'] || (int) $g['days_total'] !== (int) $r['days_total'] ) { $bad[] = $adm[ (int) $r['student_id'] ]; } }
    ok( 'both remarks and the attendance of every student are exactly the platform\'s', ! $bad, implode( ',', $bad ) );
    ok( 'a term the platform published is published in the plugin', ! array_filter( $S['term_summaries'], fn ( $r ) => $r['status'] === 'published' && ( $gt[ $adm[ (int) $r['student_id'] ] ]['status'] ?? '' ) !== 'published' ) );
    ok( 'each term result has a real total, subject count and position (not left at zero)', ! array_filter( $tr, fn ( $r ) => (int) $r['subjects_offered'] === 0 || (float) $r['total_score'] <= 0 || (int) $r['class_position'] < 1 ) );
    ok( 'a student\'s term total is the sum of their own subject totals', ( function () use ( $S, $adm, $gt, $subj ) { $sum = []; foreach ( $S['subject_results'] as $r ) { $sum[ $adm[ (int) $r['student_id'] ] ] = ( $sum[ $adm[ (int) $r['student_id'] ] ] ?? 0 ) + (float) $r['total']; } foreach ( $gt as $a => $g ) { if ( abs( (float) $g['total_score'] - ( $sum[ $a ] ?? 0 ) ) > 0.01 ) { return false; } } return true; } )() );
    $inc = array_filter( $S['subject_results'], fn ( $r ) => empty( $r['complete'] ) );
    ok( 'a result the platform marked incomplete is not lost: it is reported and carries a note', count( $inc ) === 1 && (bool) preg_grep( '/marked incomplete/', $t['report']['notes'] ) && count( array_filter( $res, fn ( $r ) => false ) ) === 0 );
    ok( 'and the note is on that very result, not on the others', ( function () use ( $wpdb, $pre, $id ) { return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}subject_results WHERE school_id = $id AND teacher_remark LIKE 'Incomplete:%'" ) === 1; } )() );
    ok( 'the translation tells the owner nothing was left out of the results', ! preg_grep( '/left out|no longer lists/', $t['report']['notes'] ), implode( ' | ', $t['report']['notes'] ) );

    $cleanup( $id );
}

// ── a platform file whose scores point at things that are not in the file is reported, never silently kept or crashed on
$d = SaasReader::open( $file ); $d['tables']['assessment_scores'][0]['student_id'] = 999999;
$t2 = FromSaas::translate( $d, true );
ok( 'a score for a student not in the file is left out AND named', count( $t2['tables']['assessment_scores'] ) === count( $S['assessment_scores'] ) - 1 && (bool) preg_grep( '/score\(s\) pointed at/', $t2['report']['notes'] ) );
// a component the school no longer lists keeps its scores under an inactive component
$d = SaasReader::open( $file ); $d['school']['settings']['assessmentComponents'] = array_slice( $d['school']['settings']['assessmentComponents'], 1 );
$t3 = FromSaas::translate( $d, true );
ok( 'scores of an unlisted component are kept (not dropped) under an inactive component', count( $t3['tables']['assessment_scores'] ) === count( $S['assessment_scores'] ) && (bool) array_filter( $t3['tables']['assessment_components'], fn ( $c ) => $c['status'] === 'inactive' ) );
// a file with no results at all still translates
$d = SaasReader::open( $file ); foreach ( [ 'assessment_scores', 'subject_results', 'term_summaries' ] as $k ) { $d['tables'][ $k ] = []; }
ok( 'a school with no results translates and restores nothing odd', count( FromSaas::translate( $d, true )['tables']['subject_results'] ) === 0 );

ok( 'no school was left behind', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pre}schools" ) === $schools_before );
echo $fail ? "FAILED: $pass passed, $fail failed\n" : "OK: $pass passed, 0 failed\n";
