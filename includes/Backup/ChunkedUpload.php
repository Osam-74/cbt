<?php

namespace EduCBTPro\Backup;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Receives a backup file in small pieces, because a typical host accepts only 2 to 8 MB in one request and a school's
 * backup can be tens of megabytes.
 *
 * State lives in the private temp folder only (no database): one ".part" file per upload, named by a random id.
 * Pieces must arrive in order, so the file on disk is always exactly the pieces received so far and a repeated or
 * skipped piece is refused instead of silently corrupting the file. Nothing here reads the file as a backup: that is
 * Reader::verify(), run afterwards.
 */
final class ChunkedUpload {

    /** Largest single piece accepted. The browser sends well under this. */
    public const MAX_PIECE_BYTES = 4 * 1024 * 1024;

    /** An unfinished upload older than this is removed the next time anyone uploads. */
    public const STALE_SECONDS = 6 * HOUR_IN_SECONDS;

    public function __construct( private string $dir ) {}

    /** A new random upload id: 32 hex characters, so it can never be a path. */
    public static function new_id(): string {
        return bin2hex( random_bytes( 16 ) );
    }

    public static function valid_id( string $id ): bool {
        return (bool) preg_match( '/^[a-f0-9]{32}$/', $id );
    }

    /**
     * Begin an upload. Returns its id.
     *
     * @param int $total_bytes the size the browser says the whole file is (checked at the end)
     * @throws FormatError
     */
    public function start( int $total_bytes ): string {
        if ( $total_bytes <= 0 ) {
            throw new FormatError( 'The file is empty.' );
        }
        if ( $total_bytes > Format::MAX_COMPRESSED_BYTES ) {
            throw new FormatError( 'The file is too large to be a school backup.' );
        }

        $this->sweep();

        $id = self::new_id();
        if ( file_put_contents( $this->part( $id ), '' ) === false ) {
            throw new FormatError( 'The server could not prepare room for the upload.' );
        }
        file_put_contents( $this->meta( $id ), (string) wp_json_encode( [ 'total' => $total_bytes, 'next' => 0, 'by' => get_current_user_id() ] ) );

        return $id;
    }

    /**
     * Add the next piece.
     *
     * @param int    $index  0, 1, 2 ... in order
     * @param string $bytes  the piece
     * @return array{received:int,total:int,done:bool}
     * @throws FormatError
     */
    public function add( string $id, int $index, string $bytes ): array {
        $meta = $this->load( $id );
        $len  = strlen( $bytes );

        if ( $len === 0 || $len > self::MAX_PIECE_BYTES ) {
            throw new FormatError( 'A piece of the file was empty or too large.' );
        }
        if ( $index !== $meta['next'] ) {
            throw new FormatError( 'A piece arrived out of order. Start the upload again.' );
        }

        $have = (int) filesize( $this->part( $id ) );
        if ( $have + $len > $meta['total'] ) {
            throw new FormatError( 'More data arrived than the file said it had. Start the upload again.' );
        }
        if ( file_put_contents( $this->part( $id ), $bytes, FILE_APPEND | LOCK_EX ) === false ) {
            throw new FormatError( 'The server could not store the file. Check that it has free space.' );
        }

        $meta['next'] = $index + 1;
        file_put_contents( $this->meta( $id ), (string) wp_json_encode( $meta ) );

        $now = $have + $len;

        return [ 'received' => $now, 'total' => $meta['total'], 'done' => $now === $meta['total'] ];
    }

    /**
     * The finished file's path, once every byte has arrived.
     *
     * @throws FormatError
     */
    public function finish( string $id ): string {
        $meta = $this->load( $id );
        $size = (int) filesize( $this->part( $id ) );

        if ( $size !== $meta['total'] ) {
            throw new FormatError( 'The upload is incomplete. Start it again.' );
        }

        return $this->part( $id );
    }

    /** Remove an upload, finished or not. Safe to call twice. */
    public function discard( string $id ): void {
        if ( ! self::valid_id( $id ) ) {
            return;
        }
        @unlink( $this->part( $id ) );
        @unlink( $this->meta( $id ) );
    }

    /** Remove uploads nobody finished, and records whose file is already gone. */
    public function sweep(): int {
        $removed = 0;
        $ids     = [];

        foreach ( (array) glob( $this->dir . '/up-*' ) as $file ) {
            if ( preg_match( '/up-([a-f0-9]{32})\.(part|json)$/', $file, $m ) && filemtime( $file ) < time() - self::STALE_SECONDS ) {
                $ids[ $m[1] ] = true;
            }
        }

        foreach ( array_keys( $ids ) as $id ) {
            $this->discard( $id );
            ++$removed;
        }

        return $removed;
    }

    /** Whether this person started this upload, so one administrator cannot finish or read another's. */
    public function belongs_to( string $id, int $user_id ): bool {
        try {
            return $this->load( $id )['by'] === $user_id;
        } catch ( FormatError $e ) {
            return false;
        }
    }

    /** @return array{total:int,next:int,by:int} */
    private function load( string $id ): array {
        if ( ! self::valid_id( $id ) || ! is_file( $this->meta( $id ) ) || ! is_file( $this->part( $id ) ) ) {
            throw new FormatError( 'That upload was not found. Start it again.' );
        }

        $meta = json_decode( (string) file_get_contents( $this->meta( $id ) ), true );

        if ( ! is_array( $meta ) || ! isset( $meta['total'], $meta['next'], $meta['by'] ) ) {
            throw new FormatError( 'That upload was not found. Start it again.' );
        }

        return [ 'total' => (int) $meta['total'], 'next' => (int) $meta['next'], 'by' => (int) $meta['by'] ];
    }

    private function part( string $id ): string {
        return $this->dir . '/up-' . $id . '.part';
    }

    private function meta( string $id ): string {
        return $this->dir . '/up-' . $id . '.json';
    }
}
