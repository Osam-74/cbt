<?php

namespace EduCBTPro\Backup;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Streams a backup to disk one record at a time. Memory use is one row, however large the school is.
 *
 *   $w = new Writer( $path, $header );
 *   $w->row( 'students', [...] );  $w->file( $url, $mime, $bytes );
 *   $w->finish();
 */
final class Writer {

    /** @var resource|null */
    private $handle;
    private \HashContext $hash;
    private int $lines = 0;
    private int $files = 0;
    private int $wp_users = 0;
    private string $credentials = Format::CREDENTIALS_NONE;
    /** @var array<string,int> */
    private array $counts = [];
    private bool $finished = false;

    /** @param array<string,mixed> $header school, credentials, created_at, plugin_version */
    public function __construct( private string $path, array $header ) {
        $handle = gzopen( $path, 'wb6' );

        if ( $handle === false ) {
            throw new FormatError( 'The backup file could not be created on this server.' );
        }

        $this->handle = $handle;
        $this->hash   = hash_init( 'sha256' );

        $credentials = ( $header['credentials'] ?? Format::CREDENTIALS_NONE ) === Format::CREDENTIALS_HASHES ? Format::CREDENTIALS_HASHES : Format::CREDENTIALS_NONE;

        $this->credentials = $credentials;

        $this->emit( [
            't'              => 'header',
            'format'         => Registry::FORMAT,
            'version'        => Registry::FORMAT_VERSION,
            'created_at'     => (string) ( $header['created_at'] ?? gmdate( 'c' ) ),
            'plugin_version' => (string) ( $header['plugin_version'] ?? '' ),
            'credentials'    => $credentials,
            'school'         => (array) ( $header['school'] ?? [] ),
        ] );
    }

    /** @param array<string,mixed> $data */
    public function row( string $table, array $data ): void {
        $this->emit( [ 't' => 'row', 'table' => $table, 'data' => $data ] );
        $this->counts[ $table ] = ( $this->counts[ $table ] ?? 0 ) + 1;
    }

    /**
     * A person's WordPress account. A password hash may only be written into a file that DECLARED it carries
     * passwords, so a file labelled "no passwords" can never hold one by mistake.
     *
     * @param array<string,mixed> $record
     */
    public function wp_user( array $record ): void {
        if ( isset( $record['user_pass'] ) && $this->credentials !== Format::CREDENTIALS_HASHES ) {
            throw new FormatError( 'A password was about to be written into a backup that is labelled as carrying none. Nothing was written.' );
        }

        $this->emit( [ 't' => 'wpuser', 'data' => $record ] );
        ++$this->wp_users;
    }

    public function file( string $name, string $mime, string $bytes ): void {
        $this->emit( [ 't' => 'file', 'name' => $name, 'mime' => $mime, 'base64' => base64_encode( $bytes ) ] );
        ++$this->files;
    }

    /** Write the footer and close the file. Returns the checksum. */
    public function finish(): string {
        if ( $this->finished ) {
            throw new FormatError( 'The backup was already finished.' );
        }

        ksort( $this->counts, SORT_STRING );

        // The footer is part of the hashed stream EXCEPT its own checksum field.
        $footer = [ 't' => 'footer', 'counts' => $this->counts, 'files' => $this->files, 'wp_users' => $this->wp_users, 'lines' => $this->lines + 1 ];
        $this->hash_line( Format::line( $footer ) );
        $checksum = hash_final( $this->hash );

        $footer['checksum'] = $checksum;
        $this->write( Format::line( $footer ) );
        gzclose( $this->handle );
        $this->handle   = null;
        $this->finished = true;

        return $checksum;
    }

    /** Abandon a half-written file. The caller deletes it. */
    public function abort(): void {
        if ( $this->handle !== null ) {
            gzclose( $this->handle );
            $this->handle = null;
        }
    }

    /** @param array<string,mixed> $record */
    private function emit( array $record ): void {
        $line = Format::line( $record );

        if ( strlen( $line ) > Format::MAX_LINE_BYTES ) {
            throw new FormatError( 'One record is too large to back up safely (' . ( $record['table'] ?? $record['t'] ?? 'unknown' ) . ').' );
        }

        $this->hash_line( $line );
        $this->write( $line );
        ++$this->lines;
    }

    private function hash_line( string $line ): void {
        hash_update( $this->hash, $line );
    }

    private function write( string $line ): void {
        if ( $this->handle === null || gzwrite( $this->handle, $line ) === false ) {
            throw new FormatError( 'The backup file could not be written. The server may be out of disk space.' );
        }
    }
}
