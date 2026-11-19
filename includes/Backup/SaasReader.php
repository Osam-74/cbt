<?php

namespace EduCBTPro\Backup;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Opens and VERIFIES a school backup made by the EduCBT platform (one gzip file holding one JSON document).
 *
 * The platform seals the document with a SHA-256 checksum over its "canonical JSON": keys sorted, no escaping of slashes or
 * non-ASCII text. The checksum is only worth anything if this side reproduces those exact bytes, so the canonicaliser below
 * follows JavaScript's own rules (JSON.stringify and Number#toString) rather than PHP's, and is fuzz-tested against the
 * platform's real function. A file that fails ANY check is refused before one row is read by the translator.
 */
final class SaasReader {

    public const FORMAT          = 'educbt-school-backup';
    public const MAX_VERSION     = 1;
    public const MAX_COMPRESSED  = 150 * 1024 * 1024;
    public const MAX_EXPANDED    = 600 * 1024 * 1024;

    /** A lower ceiling for a test to prove the limit really stops a read. 0 = use MAX_EXPANDED. Never set outside tests. */
    public static int $ceiling_override = 0;

    /**
     * @return array<string,mixed> the verified document, as arrays
     * @throws FormatError
     */
    public static function open( string $path ): array {
        if ( ! is_file( $path ) || ! is_readable( $path ) ) {
            throw new FormatError( 'The backup file could not be found on this server.' );
        }

        $size = (int) filesize( $path );

        if ( $size === 0 ) {
            throw new FormatError( 'The file is empty.' );
        }

        if ( $size > self::MAX_COMPRESSED ) {
            throw new FormatError( 'The file is larger than the supported maximum.' );
        }

        $raw = self::gunzip_bounded( $path );

        try {
            $doc = json_decode( $raw, false, 512, JSON_THROW_ON_ERROR );
        } catch ( \JsonException $e ) {
            throw new FormatError( 'This is not a valid EduCBT school backup (its contents are not readable).' );
        }

        unset( $raw );

        if ( ! $doc instanceof \stdClass || ( $doc->format ?? '' ) !== self::FORMAT ) {
            throw new FormatError( 'This file is not an EduCBT school backup.' );
        }

        if ( ! is_int( $doc->version ?? null ) || $doc->version > self::MAX_VERSION ) {
            throw new FormatError( 'This backup was made by a newer version of EduCBT. Update the plugin before restoring it.' );
        }

        if ( ! ( $doc->tables ?? null ) instanceof \stdClass || ! ( $doc->school ?? null ) instanceof \stdClass ) {
            throw new FormatError( 'The backup is missing its school or its tables.' );
        }

        $counts = ( $doc->counts ?? null ) instanceof \stdClass ? (array) $doc->counts : [];

        foreach ( (array) $doc->tables as $table => $rows ) {
            if ( ! is_array( $rows ) ) {
                throw new FormatError( "Table \"{$table}\" in the backup is malformed." );
            }

            if ( ( $counts[ $table ] ?? null ) !== count( $rows ) ) {
                throw new FormatError( "Table \"{$table}\" says it has " . var_export( $counts[ $table ] ?? null, true ) . ' rows but contains ' . count( $rows ) . '. The file is incomplete.' );
            }
        }

        $sum = (string) ( $doc->checksum ?? '' );
        $rest = clone $doc;
        unset( $rest->checksum );

        if ( ! preg_match( '/^[a-f0-9]{64}$/', $sum ) || ! hash_equals( $sum, hash( 'sha256', self::canon( $rest ) ) ) ) {
            throw new FormatError( 'The backup failed its integrity check: it was changed or damaged after it was created. It will not be restored.' );
        }

        // Only the exact value "password-hashes" ever turns hashes on; anything else is treated as no credentials.
        $doc->credentials = ( $doc->credentials ?? '' ) === 'password-hashes' ? 'password-hashes' : 'none';

        return self::to_arrays( $doc );
    }

    /** Objects become arrays, value for value. (Not a json round trip: that would re-format numbers.) */
    private static function to_arrays( $v ) {
        if ( $v instanceof \stdClass ) {
            $v = (array) $v;
        }

        return is_array( $v ) ? array_map( [ self::class, 'to_arrays' ], $v ) : $v;
    }

    /** Unpack with a hard ceiling, so a tiny file that expands to gigabytes cannot exhaust a small host. */
    private static function gunzip_bounded( string $path ): string {
        // gzopen() quietly passes a file that is NOT compressed straight through, so ask for the gzip signature first.
        $fh    = fopen( $path, 'rb' );
        $magic = $fh === false ? '' : (string) fread( $fh, 2 );

        if ( $fh !== false ) {
            fclose( $fh );
        }

        if ( $magic !== "\x1f\x8b" ) {
            throw new FormatError( 'This is not a valid EduCBT school backup (it could not be unpacked). The file may be damaged or incomplete.' );
        }

        $gz = gzopen( $path, 'rb' );

        if ( $gz === false ) {
            throw new FormatError( 'This is not a valid EduCBT school backup (it could not be unpacked). The file may be damaged or incomplete.' );
        }

        $out = '';

        while ( ! gzeof( $gz ) ) {
            $chunk = gzread( $gz, 1024 * 1024 );

            if ( $chunk === false ) {
                gzclose( $gz );
                throw new FormatError( 'This is not a valid EduCBT school backup (it could not be unpacked). The file may be damaged or incomplete.' );
            }

            $out .= $chunk;

            if ( strlen( $out ) > ( self::$ceiling_override > 0 ? self::$ceiling_override : self::MAX_EXPANDED ) ) {
                gzclose( $gz );
                throw new FormatError( 'The file expands to more than the supported maximum.' );
            }
        }

        gzclose( $gz );

        return $out;
    }

    /** Number as JavaScript prints it (Number.prototype.toString): shortest round-trip digits; plain up to 1e21, plain down to 1e-6. */
    public static function js_number( $n ): string {
        if ( is_int( $n ) ) { return (string) $n; }
        if ( $n == 0 ) { return '0'; }
        $s = sprintf( '%.17g', $n ); for ( $p = 1; $p <= 17; $p++ ) { $t = sprintf( "%.{$p}g", $n ); if ( (float) $t === (float) $n ) { $s = $t; break; } }
        $neg = $s[0] === '-'; $s = ltrim( $s, '-' ); $exp = 0;
        if ( stripos( $s, 'e' ) !== false ) { [ $m, $e ] = preg_split( '/e/i', $s ); $exp = (int) $e; $s = $m; }
        $dot = strpos( $s, '.' ); $digits = str_replace( '.', '', $s ); $point = ( $dot === false ? strlen( $s ) : $dot ) + $exp;
        $lead = strlen( $digits ) - strlen( ltrim( $digits, '0' ) ); $digits = ltrim( $digits, '0' ); $point -= $lead; $digits = rtrim( $digits, '0' ); if ( $digits === '' ) { return '0'; }
        $k = strlen( $digits ); $n10 = $point;   // value = 0.DIGITS * 10^n10
        if ( $k <= $n10 && $n10 <= 21 ) { $out = $digits . str_repeat( '0', $n10 - $k ); }
        elseif ( 0 < $n10 && $n10 <= 21 ) { $out = substr( $digits, 0, $n10 ) . '.' . substr( $digits, $n10 ); }
        elseif ( -6 < $n10 && $n10 <= 0 ) { $out = '0.' . str_repeat( '0', -$n10 ) . $digits; }
        else { $e = $n10 - 1; $out = ( $k === 1 ? $digits : $digits[0] . '.' . substr( $digits, 1 ) ) . 'e' . ( $e < 0 ? '-' : '+' ) . abs( $e ); }
        return ( $neg ? '-' : '' ) . $out;
    }
    /** A string as JSON.stringify writes it: no escaping of slashes or non-ASCII, control characters as \u00xx, lone surrogates escaped. */
    public static function js_string( string $s ): string {
        $o = '';
        foreach ( preg_split( '//u', $s, -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $ch ) {
            $c = ord( $ch[0] );
            if ( $ch === '"' ) { $o .= '\\"'; } elseif ( $ch === '\\' ) { $o .= '\\\\'; } elseif ( $ch === "\n" ) { $o .= '\\n'; } elseif ( $ch === "\r" ) { $o .= '\\r'; } elseif ( $ch === "\t" ) { $o .= '\\t'; }
            elseif ( $ch === "\x08" ) { $o .= '\\b'; } elseif ( $ch === "\x0c" ) { $o .= '\\f'; } elseif ( strlen( $ch ) === 1 && $c < 0x20 ) { $o .= sprintf( '\\u%04x', $c ); } else { $o .= $ch; }
        }
        return '"' . $o . '"';
    }
    /** Key order as JavaScript objects iterate: array-index keys ascending first, then the others in insertion order (here: sorted by UTF-16 code unit). */
    public static function js_key_order( array $keys ): array {
        $idx = []; $rest = [];
        foreach ( $keys as $k ) { $k = (string) $k; if ( preg_match( '/^(0|[1-9][0-9]{0,9})$/', $k ) && (int) $k < 4294967295 ) { $idx[] = $k; } else { $rest[] = $k; } }
        usort( $idx, static fn ( $a, $b ) => (int) $a <=> (int) $b );
        usort( $rest, static function ( $a, $b ) { $x = mb_convert_encoding( $a, 'UTF-16BE', 'UTF-8' ); $y = mb_convert_encoding( $b, 'UTF-16BE', 'UTF-8' ); return strcmp( $x, $y ); } );
        return array_merge( $idx, $rest );
    }
    public static function canon( $v ) {
        if ( $v instanceof \stdClass ) { $a = (array) $v; $p = []; foreach ( self::js_key_order( array_keys( $a ) ) as $k ) { $p[] = self::js_string( (string) $k ) . ':' . self::canon( $a[ $k ] ); } return '{' . implode( ',', $p ) . '}'; }
        if ( is_array( $v ) ) { return '[' . implode( ',', array_map( [ self::class, 'canon' ], $v ) ) . ']'; }
        if ( is_string( $v ) ) { return self::js_string( $v ); } if ( is_bool( $v ) ) { return $v ? 'true' : 'false'; } if ( $v === null ) { return 'null'; }
        return self::js_number( $v );
    }
}
