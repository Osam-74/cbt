<?php
/**
 * Writes one rendered transcript per design to a folder, for tools/test-document-templates-browser.mjs.
 * Run: wp eval-file tools/render-transcripts-for-browser.php <schoolId> <studentId> <dir>
 * Nothing is issued and nothing is written to the database (the serial is a placeholder, not allocated).
 * The school's own designs are put back afterwards.
 */
use EduCBTPro\Services\DocumentTemplates as T;
use EduCBTPro\Services\TranscriptService;

[ $school, $student, $dir ] = [ (int) $args[0], (int) $args[1], rtrim( (string) $args[2], '/' ) ];
if ( ! is_dir( $dir ) ) { mkdir( $dir, 0775, true ); }
wp_set_current_user( 1 );
$orig = T::stored_for_school( $school );
$svc  = new T();
$ts   = new TranscriptService();
$data = $ts->compile( $school, $student );
foreach ( [ 'classic', 'heritage', 'metro', 'ledger', 'royal', 'bright' ] as $d ) {
    $v = $d === 'classic' ? '' : $d;
    $e = $svc->set_for_school( $school, [ 'report' => $v, 'transcript' => $v, 'broadsheet' => $v ] );
    if ( $e !== '' ) { echo "could not set $d: $e\n"; exit( 1 ); }
    file_put_contents( "$dir/$d.html", $ts->render( $school, $data, 'TEST-0000' ) );
}
$svc->set_for_school( $school, [ 'report' => $orig['report'] ?? '', 'transcript' => $orig['transcript'] ?? '', 'broadsheet' => $orig['broadsheet'] ?? '' ] );
echo "rendered ", count( glob( "$dir/*.html" ) ), " transcripts into $dir\n";
