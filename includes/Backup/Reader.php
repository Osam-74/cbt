<?php

namespace EduCBTPro\Backup;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Reads a backup one record at a time, in bounded memory.
 *
 *   $summary = Reader::verify( $path );          // pass 1: reads EVERYTHING, writes NOTHING, throws if bad
 *   foreach ( Reader::records( $path ) as $r )   // pass 2: only after verify() has passed
 *
 * verify() is the gate. It checks every line, the totals the footer claims, and the running checksum, so a
 * damaged, truncated or edited file is refused before a single row reaches the database.
 */
final class Reader {

    /**
     * @return array{header:array<string,mixed>,counts:array<string,int>,files:int,lines:int,checksum:string,bytes:int}
     * @throws FormatError
     */
    public static function verify( string $path ): array {
        if ( ! is_file( $path ) || ! is_readable( $path ) ) {
            throw new FormatError( 'The backup file could not be found on this server.' );
        }

        $size = (int) filesize( $path );

        if ( $size === 0 ) {
            throw new FormatError( 'The file is empty.' );
        }

        if ( $size > Format::MAX_COMPRESSED_BYTES ) {
            throw new FormatError( 'The file is too large to be a school backup.' );
        }

        $fh    = fopen( $path, 'rb' );
        $magic = $fh === false ? '' : (string) fread( $fh, 2 );

        if ( $fh !== false ) {
            fclose( $fh );
        }

        if ( $magic !== "\x1f\x8b" ) {
            throw new FormatError( 'This is not a school backup file. Choose the .gz file you downloaded from the backup page.' );
        }

        $hash     = hash_init( 'sha256' );
        $header   = null;
        $counts   = [];
        $files    = 0;
        $wp_users = 0;
        $lines    = 0;
        $bytes    = 0;
        $footer   = null;
        $valid    = array_fill_keys( Registry::order(), true );

        foreach ( self::lines( $path ) as $number => $raw ) {
            $bytes += strlen( $raw );

            if ( $bytes > Format::MAX_UNCOMPRESSED_BYTES ) {
                throw new FormatError( 'The file expands to an unreasonable size, so it was refused.' );
            }

            if ( $footer !== null ) {
                throw new FormatError( 'The backup is damaged: there is data after its end marker.' );
            }

            $record = self::decode( $raw, $number );
            $type   = $record['t'] ?? null;

            if ( $number === 1 ) {
                $header = self::check_header( $record );
                hash_update( $hash, $raw );
                ++$lines;
                continue;
            }

            if ( $type === 'row' ) {
                $table = $record['table'] ?? null;

                if ( ! is_string( $table ) || ! isset( $valid[ $table ] ) ) {
                    throw new FormatError( "The backup contains an unknown table ('" . self::safe( $table ) . "') on line {$number}." );
                }

                if ( ! isset( $record['data'] ) || ! is_array( $record['data'] ) ) {
                    throw new FormatError( "The backup is damaged: line {$number} has no row data." );
                }

                $counts[ $table ] = ( $counts[ $table ] ?? 0 ) + 1;
            } elseif ( $type === 'file' ) {
                if ( ! is_string( $record['name'] ?? null ) || ! is_string( $record['mime'] ?? null ) || ! is_string( $record['base64'] ?? null ) ) {
                    throw new FormatError( "The backup is damaged: line {$number} is an incomplete file." );
                }

                ++$files;
            } elseif ( $type === 'wpuser' ) {
                if ( ! isset( $record['data'] ) || ! is_array( $record['data'] ) || ! is_int( $record['data']['wp_user_id'] ?? null ) ) {
                    throw new FormatError( "The backup is damaged: line {$number} is an incomplete account." );
                }

                // A hash in a file that says it carries none is the one mistake that must never pass.
                if ( isset( $record['data']['user_pass'] ) && ( $header['credentials'] ?? '' ) !== Format::CREDENTIALS_HASHES ) {
                    throw new FormatError( 'The backup holds a password although it says it holds none, so it was refused.' );
                }

                ++$wp_users;
            } elseif ( $type === 'footer' ) {
                $footer = $record;
                // The footer's checksum cannot cover itself: hash the footer WITHOUT it.
                $without = $record;
                unset( $without['checksum'] );
                hash_update( $hash, Format::line( $without ) );
                ++$lines;
                continue;
            } else {
                throw new FormatError( "The backup is damaged: line {$number} is not a recognised record." );
            }

            hash_update( $hash, $raw );
            ++$lines;
        }

        if ( $header === null ) {
            throw new FormatError( 'The file is empty.' );
        }

        if ( $footer === null ) {
            throw new FormatError( 'The backup is incomplete: it ends early. The download or upload was probably cut off. Try again.' );
        }

        ksort( $counts, SORT_STRING );
        $claimed = (array) ( $footer['counts'] ?? [] );
        ksort( $claimed, SORT_STRING );

        if ( $claimed !== $counts ) {
            throw new FormatError( 'The backup is damaged: its row totals do not match its contents.' );
        }

        if ( (int) ( $footer['files'] ?? -1 ) !== $files ) {
            throw new FormatError( 'The backup is damaged: its file total does not match its contents.' );
        }

        if ( (int) ( $footer['wp_users'] ?? 0 ) !== $wp_users ) {
            throw new FormatError( 'The backup is damaged: its account total does not match its contents.' );
        }

        if ( (int) ( $footer['lines'] ?? -1 ) !== $lines ) {
            throw new FormatError( 'The backup is damaged: its record total does not match its contents.' );
        }

        $stored = (string) ( $footer['checksum'] ?? '' );

        if ( ! hash_equals( hash_final( $hash ), $stored ) ) {
            throw new FormatError( 'The backup failed its integrity check. It was changed or damaged after it was made, so it was refused.' );
        }

        return [ 'header' => $header, 'counts' => $counts, 'files' => $files, 'wp_users' => $wp_users, 'lines' => $lines, 'checksum' => $stored, 'bytes' => $bytes ];
    }

    /**
     * Records in order, header and footer included. Call verify() first.
     *
     * @return \Generator<int,array<string,mixed>>
     */
    public static function records( string $path ): \Generator {
        foreach ( self::lines( $path ) as $number => $raw ) {
            yield $number => self::decode( $raw, $number );
        }
    }

    /**
     * Raw lines, one at a time, with a hard cap on a single line so a file with no newlines cannot be read
     * into memory whole. gzgets() returns at most the length asked for, which is what bounds each step.
     *
     * @return \Generator<int,string>
     */
    /**
     * Records from a position onwards, each paired with the position just after it. A restore that continues in a later
     * request resumes here instead of reading the file from the start.
     *
     * A position is only ever one this method handed out earlier (the end of a line). The first line after jumping is
     * checked to be a complete record, so a wrong position fails loudly instead of silently reading from the middle of one.
     *
     * @return \Generator<int,array{0:array<string,mixed>,1:int}>
     * @throws FormatError
     */
    public static function records_from( string $path, int $offset ): \Generator {
        $h = @gzopen( $path, 'rb' );

        if ( $h === false ) {
            throw new FormatError( 'The file is damaged and could not be opened. Download the backup again.' );
        }

        try {
            $first = true;

            if ( $offset > 0 && gzseek( $h, $offset ) !== 0 ) {
                throw new FormatError( 'The restore could not continue where it stopped. Start it again.' );
            }

            $number = 0;
            $buffer = '';

            while ( ! gzeof( $h ) ) {
                $piece = @gzgets( $h, 1048576 );

                if ( $piece === false ) {
                    if ( gzeof( $h ) ) {
                        break;
                    }

                    throw new FormatError( 'The file is damaged and could not be opened. Download the backup again.' );
                }

                $buffer .= $piece;

                if ( strlen( $buffer ) > Format::MAX_LINE_BYTES ) {
                    throw new FormatError( 'The file is not a school backup: a single record is far too large.' );
                }

                if ( substr( $buffer, -1 ) !== "\n" ) {
                    continue;
                }

                try {
                    $record = self::decode( $buffer, ++$number );
                } catch ( FormatError $e ) {
                    throw $first && $offset > 0 ? new FormatError( 'The restore could not continue where it stopped. Start it again.' ) : $e;
                }

                $first  = false;
                $buffer = '';

                yield $number => [ $record, (int) gztell( $h ) ];
            }

            if ( $buffer !== '' ) {
                throw new FormatError( 'The backup is incomplete: it ends in the middle of a record. The download or upload was probably cut off.' );
            }
        } finally {
            gzclose( $h );
        }
    }

    private static function lines( string $path ): \Generator {
        $h = @gzopen( $path, 'rb' );

        if ( $h === false ) {
            throw new FormatError( 'The file is damaged and could not be opened. Download the backup again.' );
        }

        try {
            $number = 0;
            $buffer = '';

            while ( ! gzeof( $h ) ) {
                $piece = @gzgets( $h, 1048576 );

                if ( $piece === false ) {
                    if ( gzeof( $h ) ) {
                        break;
                    }

                    throw new FormatError( 'The file is damaged and could not be opened. Download the backup again.' );
                }

                $buffer .= $piece;

                if ( strlen( $buffer ) > Format::MAX_LINE_BYTES ) {
                    throw new FormatError( 'The file is not a school backup: a single record is far too large.' );
                }

                if ( substr( $buffer, -1 ) !== "\n" ) {
                    continue; // a long line arriving in pieces
                }

                yield ++$number => $buffer;
                $buffer = '';
            }

            if ( $buffer !== '' ) {
                throw new FormatError( 'The backup is incomplete: it ends in the middle of a record. The download or upload was probably cut off.' );
            }
        } finally {
            gzclose( $h );
        }
    }

    /** @return array<string,mixed> */
    private static function decode( string $raw, int $number ): array {
        $record = json_decode( $raw, true );

        if ( ! is_array( $record ) ) {
            throw new FormatError( "The backup is damaged: line {$number} could not be read." );
        }

        return $record;
    }

    /**
     * @param array<string,mixed> $h
     * @return array<string,mixed>
     */
    private static function check_header( array $h ): array {
        if ( ( $h['t'] ?? null ) !== 'header' ) {
            throw new FormatError( 'This file is not an EduCBT WordPress school backup.' );
        }

        if ( ( $h['format'] ?? '' ) !== Registry::FORMAT ) {
            throw new FormatError( 'This file is not an EduCBT WordPress school backup.' );
        }

        $version = $h['version'] ?? null;

        if ( ! is_int( $version ) || $version < 1 ) {
            throw new FormatError( 'The backup has no valid version number.' );
        }

        if ( $version > Registry::FORMAT_VERSION ) {
            throw new FormatError( 'This backup was made by a newer version of EduCBT. Update the plugin, then try again.' );
        }

        if ( ! in_array( $h['credentials'] ?? null, [ Format::CREDENTIALS_NONE, Format::CREDENTIALS_HASHES ], true ) ) {
            throw new FormatError( 'The backup does not say whether it carries passwords.' );
        }

        if ( ! is_array( $h['school'] ?? null ) ) {
            throw new FormatError( "The backup is incomplete: the school's details are missing." );
        }

        return $h;
    }

    /** @param mixed $v */
    private static function safe( $v ): string {
        return is_string( $v ) ? substr( preg_replace( '/[^\w .\-]/', '?', $v ) ?? '', 0, 40 ) : '?';
    }
}
