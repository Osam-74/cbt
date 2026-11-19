<?php

namespace EduCBTPro\Backup;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Writes ONE school to a backup file. Read-only: it never changes a row, a user or a file.
 *
 * Streamed: rows are read in small batches by id and written one at a time, so a large school costs the
 * memory of one batch, not of the school.
 *
 * What is NOT carried, ever: two-factor secrets, sessions, activation keys, invite tokens, licence keys,
 * pending mail (see Registry::excluded() and Registry::FORBIDDEN_COLUMNS).
 *
 * Passwords: by default nobody's password leaves the site. With $carry_passwords the WordPress password
 * hash of each person who has a WordPress account is written as a "wpuser" record, and the file says so in
 * its header, so whoever holds it knows it is a credential store.
 */
final class Exporter {

    public const BATCH = 500;

    /**
     * Only these columns say "this WordPress account IS this person". Every other user column (who entered a
     * score, who approved a result) points at whoever acted, which is often the site administrator, and that
     * person is not part of the school.
     */
    public const LOGIN_LINKS = [ 'users.wp_user_id', 'staff.wp_user_id', 'students.wp_user_id', 'guardians.wp_user_id' ];

    /** Plugin tables keep "no link" as 0. These hold school-less rows only when the site has one school. */
    public const ORPHAN_TABLES_NOTE = 'rows with school_id 0';

    /** @var array<string,mixed> */
    private array $report = [ 'tables' => [], 'files' => [ 'embedded' => 0, 'missing' => [] ], 'notes' => [], 'passwords' => [ 'carried' => 0, 'none' => 0 ] ];

    public function __construct( private \wpdb $db ) {}

    /** @return array<string,mixed> what was written, and anything that could not be (shown to the person) */
    public function report(): array {
        return $this->report;
    }

    /**
     * @param int    $school_id        the school to export
     * @param string $path             where to write the .gz
     * @param bool   $carry_passwords  opt-in: add each WordPress password hash
     * @param int    $orphans_to       when the site has several schools, the school that receives school_id 0 rows (0 = none)
     * @return string the checksum
     * @throws FormatError
     */
    public function export( int $school_id, string $path, bool $carry_passwords = false, int $orphans_to = 0 ): string {
        $prefix  = $this->db->prefix . 'educbt_';
        $schools = $prefix . Registry::SCHOOL_TABLE;
        $school  = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$schools} WHERE id = %d", $school_id ), ARRAY_A );

        if ( ! $school ) {
            throw new FormatError( 'That school was not found.' );
        }

        $school_count = (int) $this->db->get_var( "SELECT COUNT(*) FROM {$schools}" );
        // A row with school_id 0 belongs to no school. On a one-school site it can only be this school's.
        // With several schools it cannot be known whose it is, so it is NEVER guessed: it goes only where the
        // person said, and is otherwise listed in the report.
        $take_orphans = $school_count === 1 || ( $orphans_to > 0 && $orphans_to === $school_id );

        $identity = array_diff_key( $school, array_flip( Registry::SCHOOL_STRIP ) );
        $writer   = new Writer( $path, [
            'school'         => $identity,
            'credentials'    => $carry_passwords ? Format::CREDENTIALS_HASHES : Format::CREDENTIALS_NONE,
            'plugin_version' => defined( 'EDUCBT_PRO_VERSION' ) ? (string) EDUCBT_PRO_VERSION : '',
        ] );

        try {
            $uploads = [];
            $wp_ids  = [];

            foreach ( Registry::SCHOOL_FILES as $column ) {
                $this->remember_file( $uploads, (string) ( $school[ $column ] ?? '' ) );
            }

            foreach ( Registry::tables() as $table => $def ) {
                $written = 0;

                foreach ( $this->rows( $prefix . $table, $table, $def, $school_id, $take_orphans ) as $row ) {
                    foreach ( $def['cols'] as $column => $rule ) {
                        $kind = $rule['rule'] ?? '';

                        if ( $kind === 'strip' ) {
                            $row[ $column ] = $rule['value'] ?? '';
                        } elseif ( $kind === 'file' ) {
                            $this->remember_file( $uploads, (string) ( $row[ $column ] ?? '' ) );
                        } elseif ( $kind === 'user' && isset( $row[ $column ] ) && (int) $row[ $column ] > 0 && in_array( $table . '.' . $column, self::LOGIN_LINKS, true ) ) {
                            $wp_ids[ (int) $row[ $column ] ] = true;
                        }
                    }

                    $writer->row( $table, $row );
                    ++$written;
                }

                $this->report['tables'][ $table ] = $written;
            }

            $this->write_orphan_note( $prefix, $school_id, $take_orphans, $school_count );

            foreach ( array_keys( $wp_ids ) as $wp_id ) {
                $this->write_wp_user( $writer, (int) $wp_id, $school_id, $carry_passwords );
            }

            foreach ( $uploads as $url => $file ) {
                $bytes = @file_get_contents( $file['path'] );

                if ( $bytes === false ) {
                    $this->report['files']['missing'][] = $url;
                    continue;
                }

                $writer->file( $url, $file['mime'], $bytes );
                ++$this->report['files']['embedded'];
            }

            return $writer->finish();
        } catch ( \Throwable $e ) {
            $writer->abort();
            @unlink( $path );

            throw $e instanceof FormatError ? $e : new FormatError( 'The backup could not be completed: ' . $e->getMessage() );
        }
    }

    /**
     * Rows of one table that belong to the school, in id order, a batch at a time.
     *
     * @param array<string,mixed> $def
     * @return \Generator<int,array<string,mixed>>
     */
    private function rows( string $full, string $table, array $def, int $school_id, bool $take_orphans ): \Generator {
        $last = 0;

        while ( true ) {
            if ( isset( $def['via'] ) ) {
                $parent = $this->db->prefix . 'educbt_' . $def['via']['table'];
                $batch  = $this->db->get_results( $this->db->prepare(
                    "SELECT c.* FROM {$full} c INNER JOIN {$parent} p ON p.id = c.{$def['via']['column']}
                     WHERE p.school_id = %d AND c.id > %d ORDER BY c.id ASC LIMIT %d", $school_id, $last, self::BATCH
                ), ARRAY_A );
            } else {
                $scope = $take_orphans ? '(school_id = %d OR school_id = 0)' : 'school_id = %d';
                $batch = $this->db->get_results( $this->db->prepare(
                    "SELECT * FROM {$full} WHERE {$scope} AND id > %d ORDER BY id ASC LIMIT %d", $school_id, $last, self::BATCH
                ), ARRAY_A );
            }

            if ( ! $batch ) {
                return;
            }

            foreach ( $batch as $row ) {
                $last = (int) $row['id'];

                foreach ( Registry::FORBIDDEN_COLUMNS as $forbidden ) {
                    unset( $row[ $forbidden ] );
                }

                yield $row;
            }

            if ( count( $batch ) < self::BATCH ) {
                return;
            }
        }
    }

    /** A person's WordPress account. The password hash only when it was asked for. */
    private function write_wp_user( Writer $writer, int $wp_id, int $school_id, bool $carry_passwords ): void {
        $user = get_userdata( $wp_id );

        if ( ! $user ) {
            return;
        }

        // A site administrator is never part of a school's file, even if a row links to one by mistake:
        // restoring it elsewhere could create or overwrite an administrator on the other site.
        if ( user_can( $user, 'manage_options' ) || is_super_admin( $wp_id ) ) {
            $this->report['notes'][] = 'A row was linked to a site administrator account (' . $user->user_login . '). The account was NOT exported; that person arrives without a login.';

            return;
        }

        $record = [
            'wp_user_id'   => $wp_id,
            'user_login'   => (string) $user->user_login,
            'user_email'   => (string) $user->user_email,
            'display_name' => (string) $user->display_name,
            'meta'         => [
                '_educbt_must_change_password' => get_user_meta( $wp_id, '_educbt_must_change_password', true ),
                '_educbt_school_id'            => get_user_meta( $wp_id, '_educbt_school_id', true ),
                'educbt_student_record_id'     => get_user_meta( $wp_id, 'educbt_student_record_id', true ),
            ],
        ];

        if ( $carry_passwords && (string) $user->user_pass !== '' ) {
            $record['user_pass'] = (string) $user->user_pass;
            ++$this->report['passwords']['carried'];
        } else {
            ++$this->report['passwords']['none'];
        }

        $writer->wp_user( $record );
    }

    private function write_orphan_note( string $prefix, int $school_id, bool $taken, int $school_count ): void {
        if ( $taken && $school_count === 1 ) {
            $n = $this->count_orphans( $prefix );
            $n && $this->report['notes'][] = "{$n} row(s) belonged to no school (written before the plugin supported several schools). This site has one school, so they were included.";
        } elseif ( ! $taken ) {
            $n = $this->count_orphans( $prefix );
            $n && $this->report['notes'][] = "{$n} row(s) belong to no school and this site has several, so they were NOT included. Export again and choose which school should receive them.";
        }
    }

    /** How many rows belong to no school. The screen offers to include them only when this is above zero. */
    public function unassigned_records(): int {
        return $this->count_orphans( $this->db->prefix . 'educbt_' );
    }

    private function count_orphans( string $prefix ): int {
        $total = 0;

        foreach ( Registry::tables() as $table => $def ) {
            if ( isset( $def['via'] ) || ! isset( $def['cols']['school_id'] ) ) {
                continue;
            }

            $total += (int) $this->db->get_var( "SELECT COUNT(*) FROM {$prefix}{$table} WHERE school_id = 0" );
        }

        return $total;
    }

    /**
     * Remember an uploaded file to embed. Only files that really live under wp-content/uploads are read:
     * a URL pointing anywhere else is left as text, never fetched.
     *
     * @param array<string,array{path:string,mime:string}> $uploads
     */
    private function remember_file( array &$uploads, string $url ): void {
        if ( $url === '' || isset( $uploads[ $url ] ) ) {
            return;
        }

        $dir = wp_get_upload_dir();
        $base = trailingslashit( (string) $dir['baseurl'] );

        if ( strpos( $url, $base ) !== 0 ) {
            return;
        }

        $relative = substr( $url, strlen( $base ) );
        $path     = wp_normalize_path( trailingslashit( (string) $dir['basedir'] ) . $relative );
        $root     = wp_normalize_path( trailingslashit( (string) $dir['basedir'] ) );

        // Never follow ../ out of the uploads folder.
        if ( strpos( $path, '..' ) !== false || strpos( $path, $root ) !== 0 || ! is_file( $path ) ) {
            $this->report['files']['missing'][] = $url;

            return;
        }

        $type = wp_check_filetype( $path );
        $mime = (string) ( $type['type'] ?: 'application/octet-stream' );

        if ( strpos( $mime, 'image/' ) !== 0 ) {
            $this->report['notes'][] = 'A file that is not an image was left out: ' . basename( $path );

            return;
        }

        $uploads[ $url ] = [ 'path' => $path, 'mime' => $mime ];
    }
}
