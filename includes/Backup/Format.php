<?php

namespace EduCBTPro\Backup;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The backup file, designed to be STREAMED so a large school never has to fit in memory.
 *
 * It is a gzip file holding one JSON record per line (NDJSON). The first line is the header, the last
 * line is the footer, and every line between is either a table row or an embedded file:
 *
 *   {"t":"header","format":"educbt-wp-school-backup","version":1,"created_at":...,"plugin_version":...,
 *    "credentials":"none"|"password-hashes","school":{...}}
 *   {"t":"row","table":"students","data":{...}}
 *   {"t":"file","name":"<old url>","mime":"image/png","base64":"..."}
 *   {"t":"footer","counts":{"students":7,...},"files":3,"lines":1234,"checksum":"<sha256>"}
 *
 * The checksum is a running SHA-256 over every line EXCEPT the footer's own checksum, so a reader can
 * verify the whole file in a single bounded-memory pass, writing nothing, before it trusts a single row.
 *
 * Pure PHP streams: no database, no WordPress functions, so every rule is unit-testable on its own.
 */
final class Format {

    /** A real school is far below both. They exist so a hostile file cannot exhaust a small host. */
    public const MAX_COMPRESSED_BYTES   = 400 * 1024 * 1024;
    public const MAX_UNCOMPRESSED_BYTES = 2048 * 1024 * 1024;
    /** One line is one row (or one embedded file), so a line past this is not a school backup. */
    public const MAX_LINE_BYTES = 16 * 1024 * 1024;

    public const CREDENTIALS_NONE   = 'none';
    public const CREDENTIALS_HASHES = 'password-hashes';

    /**
     * Strict single-line JSON. A name holding invalid UTF-8 would otherwise be blanked or dropped without a
     * word and a school would restore with missing text. Refuse instead, and say so.
     *
     * @param mixed $value
     * @throws FormatError
     */
    public static function line( $value ): string {
        try {
            $json = json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR );
        } catch ( \JsonException $e ) {
            throw new FormatError( 'Some school data contains text that cannot be saved safely (' . $e->getMessage() . '). Nothing was written.' );
        }

        return $json . "\n";
    }
}
