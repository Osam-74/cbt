<?php

namespace EduCBTPro\Backup;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Adds ONE school from a backup file to this site. It only ever ADDS: it never overwrites or deletes an existing
 * school, row, user or file.
 *
 * The file is read twice, both times as a stream:
 *   pass 1  WordPress accounts and photos (the rows refer to them, but come first in the file)
 *   pass 2  the rows, table by table, in the Registry's insert order, inside ONE database transaction
 *
 * If anything fails, the transaction is rolled back AND everything created outside it (accounts, files) is removed
 * again, so a failed restore leaves the site exactly as it was. Verify the file with Reader::verify() first.
 */
final class Restorer {

    /** @var array<string,mixed> */
    private array $report = [ 'school_id' => 0, 'school_code' => '', 'subdomain' => '', 'tables' => [], 'users' => [ 'created' => 0, 'renamed' => [], 'with_password' => 0, 'without_password' => 0, 'skipped' => [] ], 'files' => [ 'saved' => 0, 'skipped' => [] ], 'notes' => [] ];

    /** @var int[] WordPress accounts created by this run, removed again on failure */
    private array $created_users = [];

    /** @var string[] files written by this run, removed again on failure */
    private array $created_files = [];

    public function __construct( private \wpdb $db ) {}

    /** @return array<string,mixed> */
    public function report(): array {
        return $this->report;
    }

    /**
     * @param string $path  a file already checked by Reader::verify()
     * @param string $name  optional new name for the school (default: the name in the file)
     * @return int the NEW school's id
     * @throws FormatError
     */
    public function restore( string $path, string $name = '' ): int {
        $header = null;

        foreach ( Reader::records( $path ) as $record ) {
            $header = $record;
            break;
        }

        if ( ! is_array( $header ) || ( $header['t'] ?? '' ) !== 'header' ) {
            throw new FormatError( 'This file is not an EduCBT WordPress school backup.' );
        }

        $prefix  = $this->db->prefix . 'educbt_';
        $tables  = Registry::tables();
        $started = false;

        $this->require_transactions( $prefix, $tables );

        try {
            // ── pass 1: accounts and files, which the rows refer to ──
            $maps = $this->prepare_people_and_files( $path );

            // ── pass 2: everything else, atomically ──
            $this->db->query( 'START TRANSACTION' );
            $started = true;

            $school_id = $this->create_school( $header, $name, $maps['files'] );
            $remap     = new Remapper( $school_id );

            // A child whose parent was deleted on the original site (it had a dangling link) keeps its place under a stand-in
            // parent, so its data is not lost and its position-in-parent (such as term order) cannot collide with its siblings.
            $remap->on_missing_parent( fn ( string $parent, int $old ): int => $this->stand_in_parent( $prefix, $school_id, $parent, $old, $remap ) );

            foreach ( $maps['users'] as $old => $new ) {
                $remap->learn_user( (int) $old, (int) $new );
            }
            foreach ( $maps['files'] as $old => $new ) {
                $remap->learn_file( (string) $old, (string) $new );
            }

            $this->insert_rows( $path, $prefix, $tables, $remap );
            $this->fix_self_links( $prefix, $tables, $remap );
            foreach ( $remap->dangling() as $what => $count ) {
                $this->report['notes'][] = "{$count} record(s) in {$what} pointed at something that was already missing on the original site. They were kept, with no link.";
            }
            $this->link_accounts( $prefix, $school_id, $maps['users'] );

            $this->db->query( 'COMMIT' );
            $started = false;
        } catch ( \Throwable $e ) {
            if ( $started ) {
                $this->db->query( 'ROLLBACK' );
            }
            $this->undo_outside_database();

            throw $e instanceof FormatError ? $e : new FormatError( 'The backup could not be restored, and nothing was changed: ' . $e->getMessage() );
        }

        $this->report['school_id'] = $school_id;

        return $school_id;
    }

    /**
     * A restore is all-or-nothing only if the tables can roll back. MyISAM cannot (a failure would leave half a school),
     * so it is refused up front rather than discovered afterwards.
     *
     * @param array<string,array<string,mixed>> $tables
     */
    private function require_transactions( string $prefix, array $tables ): void {
        $names = array_map( static fn ( string $t ): string => $prefix . $t, array_keys( $tables ) );
        $names[] = $prefix . 'schools';
        $in    = implode( ',', array_fill( 0, count( $names ), '%s' ) );
        $bad   = $this->db->get_col( $this->db->prepare(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND engine <> 'InnoDB' AND table_name IN ({$in})",
            ...$names
        ) );

        if ( $bad ) {
            throw new FormatError( 'This site stores some EduCBT tables in a way that cannot be undone if a restore fails (' . implode( ', ', array_slice( $bad, 0, 3 ) ) . '). Nothing was changed. Ask your host to convert them to InnoDB first.' );
        }
    }

    // ── pass 1 ────────────────────────────────────────────────────────

    /** @return array{users:array<int,int>,files:array<string,string>} */
    private function prepare_people_and_files( string $path ): array {
        $users = [];
        $files = [];

        foreach ( Reader::records( $path ) as $record ) {
            $type = $record['t'] ?? '';

            if ( $type === 'wpuser' ) {
                $old = (int) ( $record['data']['wp_user_id'] ?? 0 );
                $new = $this->create_account( (array) ( $record['data'] ?? [] ) );
                if ( $old > 0 && $new > 0 ) {
                    $users[ $old ] = $new;
                }
            } elseif ( $type === 'file' ) {
                $old = (string) ( $record['name'] ?? '' );
                $new = $this->save_file( $record );
                if ( $old !== '' && $new !== '' ) {
                    $files[ $old ] = $new;
                }
            }
        }

        return [ 'users' => $users, 'files' => $files ];
    }

    /**
     * A NEW WordPress account for a person in the file. An existing account is never reused or changed: a person
     * in a backup is a new person on this site, so a login that is already taken gets a numbered variant.
     *
     * @param array<string,mixed> $data
     */
    private function create_account( array $data ): int {
        $login = sanitize_user( (string) ( $data['user_login'] ?? '' ), true );
        $email = sanitize_email( (string) ( $data['user_email'] ?? '' ) );

        if ( $login === '' ) {
            $this->report['users']['skipped'][] = 'an account with no login name';

            return 0;
        }

        $wanted = $login;
        for ( $n = 2; username_exists( $login ); $n++ ) {
            $login = $wanted . '-' . $n;
        }
        if ( $login !== $wanted ) {
            $this->report['users']['renamed'][ $wanted ] = $login;
        }

        // An address already used on this site cannot be reused (WordPress needs them unique): make a unique placeholder.
        if ( $email === '' || email_exists( $email ) ) {
            $email = strtolower( preg_replace( '/[^a-z0-9]+/i', '-', $login ) ) . '-restored-' . wp_generate_password( 6, false, false ) . '@restored.invalid';
        }

        $hash     = (string) ( $data['user_pass'] ?? '' );
        $password = $hash !== '' ? wp_generate_password( 32 ) : wp_generate_password( 24 );

        $id = wp_insert_user( [
            'user_login'   => $login,
            'user_email'   => $email,
            'user_pass'    => $password,
            'display_name' => sanitize_text_field( (string) ( $data['display_name'] ?? $login ) ),
            'role'         => '',   // the plugin's own role comes from the restored staff/student row, never from the file
        ] );

        if ( is_wp_error( $id ) ) {
            $this->report['users']['skipped'][] = $wanted . ': ' . $id->get_error_message();

            return 0;
        }

        $id                  = (int) $id;
        $this->created_users[] = $id;
        ++$this->report['users']['created'];

        if ( $hash !== '' ) {
            // Put back the original hash exactly as it was, so the person's existing password keeps working.
            $this->db->update( $this->db->users, [ 'user_pass' => $hash ], [ 'ID' => $id ] );
            clean_user_cache( $id );
            ++$this->report['users']['with_password'];
        } else {
            update_user_meta( $id, '_educbt_must_change_password', '1' );
            ++$this->report['users']['without_password'];
        }

        return $id;
    }

    /**
     * Re-save an embedded photo under uploads. Only images; the bytes must decode and the real content must be an image,
     * whatever the file claims to be.
     *
     * @param array<string,mixed> $record
     */
    private function save_file( array $record ): string {
        $url   = (string) ( $record['name'] ?? '' );   // the writer names a file by the address it had on the old site
        $bytes = base64_decode( (string) ( $record['base64'] ?? '' ), true );

        if ( $bytes === false || $bytes === '' ) {
            $this->report['files']['skipped'][] = $url;

            return '';
        }

        $info = @getimagesizefromstring( $bytes );
        $ext  = [ IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp' ][ $info[2] ?? 0 ] ?? '';

        if ( $ext === '' ) {
            $this->report['files']['skipped'][] = $url;

            return '';
        }

        $dir = wp_upload_dir();
        if ( ! empty( $dir['error'] ) ) {
            $this->report['files']['skipped'][] = $url;

            return '';
        }

        $sub = trailingslashit( $dir['basedir'] ) . 'educbt-restored';
        wp_mkdir_p( $sub );
        $name = wp_unique_filename( $sub, 'restored-' . wp_generate_password( 10, false, false ) . '.' . $ext );
        $file = trailingslashit( $sub ) . $name;

        if ( file_put_contents( $file, $bytes ) === false ) {
            $this->report['files']['skipped'][] = $url;

            return '';
        }

        $this->created_files[] = $file;
        ++$this->report['files']['saved'];

        return trailingslashit( $dir['baseurl'] ) . 'educbt-restored/' . $name;
    }

    // ── pass 2 ────────────────────────────────────────────────────────

    /** @param array<string,string> $files */
    private function create_school( array $header, string $name, array $files ): int {
        $school = (array) ( $header['school'] ?? [] );
        $onb    = new \EduCBTPro\Services\SchoolOnboardingService();
        $title  = trim( $name ) !== '' ? trim( $name ) : trim( (string) ( $school['school_name'] ?? '' ) );

        if ( strlen( $title ) < 3 ) {
            throw new FormatError( 'The backup has no usable school name. Type one for the restored school.' );
        }

        // Identity is NEVER carried: the code and the address are allocated fresh, so they cannot collide with a school here.
        $code      = $onb->allocate_code( $title );
        $subdomain = \EduCBTPro\Core\HostRouter::allocate( $title );

        $columns = [];
        foreach ( $school as $column => $value ) {
            if ( in_array( $column, Registry::SCHOOL_STRIP, true ) || in_array( $column, [ 'school_name', 'school_code', 'subdomain' ], true ) ) {
                continue;
            }
            $columns[ $column ] = in_array( $column, Registry::SCHOOL_FILES, true ) ? ( $files[ (string) $value ] ?? '' ) : $value;
        }

        $ok = $this->db->insert( $this->db->prefix . 'educbt_schools', array_merge( $columns, [ 'school_name' => $title, 'school_code' => $code, 'subdomain' => $subdomain ] ) );

        if ( ! $ok ) {
            throw new FormatError( 'The school could not be created: ' . $this->db->last_error );
        }

        $this->report['school_code'] = $code;
        $this->report['subdomain']   = $subdomain;

        return (int) $this->db->insert_id;
    }

    /** Rows per multi-row insert. Large enough to be fast, small enough to stay under the database's packet limit. */
    private const BATCH_ROWS  = 400;
    private const BATCH_BYTES = 512 * 1024;

    /** @param array<string,array<string,mixed>> $tables */
    private function insert_rows( string $path, string $prefix, array $tables, Remapper $remap ): void {
        // The file lists tables in the order they were exported, which is the Registry's insert order, so every
        // row's references already exist when it arrives.
        $leaves = Registry::leaves();
        $batch  = [];      // rows waiting to be written, for ONE leaf table
        $bytes  = 0;
        $in     = '';

        foreach ( Reader::records( $path ) as $record ) {
            if ( ( $record['t'] ?? '' ) !== 'row' ) {
                continue;
            }

            $table = (string) ( $record['table'] ?? '' );

            if ( ! isset( $tables[ $table ] ) ) {
                throw new FormatError( "The backup mentions a table this version does not know ({$table})." );
            }

            // A different table starts: write what is waiting first, so nothing later can need a row still in memory.
            if ( $in !== $table && $batch ) {
                $this->flush( $prefix, $in, $batch );
                $batch = [];
                $bytes = 0;
            }
            $in = $table;

            $def  = $tables[ $table ];
            $data = (array) ( $record['data'] ?? [] );
            $old  = (int) ( $data['id'] ?? 0 );
            $row  = $remap->row( $table, $def, $data );
            $row  = $this->avoid_site_wide_collisions( $prefix, $table, $row );

            if ( isset( $leaves[ $table ] ) ) {
                $batch[] = $row;
                $bytes  += strlen( (string) wp_json_encode( $row ) );

                if ( count( $batch ) >= self::BATCH_ROWS || $bytes >= self::BATCH_BYTES ) {
                    $this->flush( $prefix, $table, $batch );
                    $batch = [];
                    $bytes = 0;
                }

                continue;
            }

            $ok = $this->db->insert( $prefix . $table, $row );

            if ( $ok === false ) {
                throw new FormatError( "A record in {$table} could not be added: " . $this->db->last_error );
            }

            if ( $old > 0 ) {
                $remap->learn( $table, $old, (int) $this->db->insert_id );
            }

            $this->report['tables'][ $table ] = ( $this->report['tables'][ $table ] ?? 0 ) + 1;
        }

        if ( $batch ) {
            $this->flush( $prefix, $in, $batch );
        }
    }

    /**
     * Write many rows of one table in a single statement. All rows of a table have the same columns (the Remapper builds
     * them the same way), which is checked rather than assumed.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    private function flush( string $prefix, string $table, array $rows ): void {
        $columns = array_keys( $rows[0] );

        foreach ( $rows as $row ) {
            if ( array_keys( $row ) !== $columns ) {
                // Rows of differing shape cannot share a statement: write them one at a time instead.
                foreach ( $rows as $one ) {
                    if ( $this->db->insert( $prefix . $table, $one ) === false ) {
                        throw new FormatError( "A record in {$table} could not be added: " . $this->db->last_error );
                    }
                }
                $this->report['tables'][ $table ] = ( $this->report['tables'][ $table ] ?? 0 ) + count( $rows );

                return;
            }
        }

        $marks  = [];
        $values = [];

        foreach ( $rows as $row ) {
            $one = [];

            foreach ( $row as $value ) {
                if ( $value === null ) {
                    $one[] = 'NULL';
                } else {
                    $one[]    = '%s';
                    $values[] = is_bool( $value ) ? (int) $value : (string) $value;
                }
            }

            $marks[] = '(' . implode( ',', $one ) . ')';
        }

        $list = '`' . implode( '`,`', array_map( static fn ( $c ) => str_replace( '`', '', (string) $c ), $columns ) ) . '`';
        $sql  = "INSERT INTO `{$prefix}{$table}` ({$list}) VALUES " . implode( ',', $marks );

        if ( $this->db->query( $values ? $this->db->prepare( $sql, $values ) : $sql ) === false ) {
            throw new FormatError( "Records in {$table} could not be added: " . $this->db->last_error );
        }

        $this->report['tables'][ $table ] = ( $this->report['tables'][ $table ] ?? 0 ) + count( $rows );
    }

    /**
     * Most unique keys in the plugin include the school or a parent id, which are new on restore, so they cannot collide.
     * These few are unique across the WHOLE site. When the value is already taken (for instance a copy restored next to
     * the original), the record is kept, the value gets a numbered suffix, and the change is reported by name.
     * When it is free, it is kept exactly, because it is a person's real sign-in or a document's real serial.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function avoid_site_wide_collisions( string $prefix, string $table, array $row ): array {
        $unique = [ 'students' => [ 'registration_number' ], 'transcripts' => [ 'serial' ] ];

        foreach ( $unique[ $table ] ?? [] as $column ) {
            $value = (string) ( $row[ $column ] ?? '' );

            if ( $value === '' ) {
                continue;
            }

            $taken = fn ( string $v ): bool => (bool) $this->db->get_var( $this->db->prepare( "SELECT 1 FROM {$prefix}{$table} WHERE {$column} = %s LIMIT 1", $v ) );

            if ( ! $taken( $value ) ) {
                continue;
            }

            for ( $n = 2; $taken( $value . '-' . $n ); $n++ ) {
                // keep counting until a free one is found
            }

            $row[ $column ] = $value . '-' . $n;
            $this->report['renumbered'][ "{$table}.{$column}" ][ $value ] = $value . '-' . $n;
        }

        return $row;
    }

    /**
     * A stand-in for a parent record the original site had already deleted. Only academic sessions need one (their terms are
     * unique per session). It is labelled so nobody mistakes it for a real session, and is reported.
     */
    private function stand_in_parent( string $prefix, int $school_id, string $parent, int $old, Remapper $remap ): int {
        if ( $parent !== 'academic_sessions' ) {
            return 0;
        }

        $existing = $remap->new_id( $parent, $old );
        if ( $existing !== null ) {
            return $existing;
        }

        $title = 'Removed session (#' . $old . ')';
        $ok    = $this->db->insert( $prefix . $parent, [ 'school_id' => $school_id, 'title' => $title, 'is_current' => 0, 'status' => 'archived' ] );

        if ( ! $ok ) {
            return 0;
        }

        $new = (int) $this->db->insert_id;
        $remap->learn( $parent, $old, $new );
        $this->report['notes'][] = "A session that had already been deleted on the original site still had terms. They were kept under a placeholder named \"{$title}\".";

        return $new;
    }

    /** @param array<string,array<string,mixed>> $tables */
    private function fix_self_links( string $prefix, array $tables, Remapper $remap ): void {
        foreach ( $tables as $table => $def ) {
            foreach ( $remap->resolved_deferred( $table ) as [ $row, $column, $target ] ) {
                $this->db->update( $prefix . $table, [ $column => $target ], [ 'id' => $row ] );
            }
        }
    }

    /**
     * Each restored person's WordPress account must know which school it belongs to, and a student's account which
     * student record it is. The rows were remapped; these two pieces of account data live outside the plugin tables.
     *
     * @param array<int,int> $users old WordPress user id => new
     */
    private function link_accounts( string $prefix, int $school_id, array $users ): void {
        foreach ( array_values( $users ) as $new ) {
            update_user_meta( $new, '_educbt_school_id', $school_id );
        }

        $students = $this->db->get_results( $this->db->prepare( "SELECT id, wp_user_id FROM {$prefix}students WHERE school_id = %d AND wp_user_id > 0", $school_id ), ARRAY_A ) ?: [];
        foreach ( $students as $s ) {
            update_user_meta( (int) $s['wp_user_id'], 'educbt_student_record_id', (int) $s['id'] );
        }
    }

    /** Undo what a transaction cannot: accounts and files created on the way. */
    private function undo_outside_database(): void {
        require_once ABSPATH . 'wp-admin/includes/user.php';

        foreach ( $this->created_users as $id ) {
            wp_delete_user( $id );
        }
        foreach ( $this->created_files as $file ) {
            @unlink( $file );
        }

        $this->created_users = [];
        $this->created_files = [];
    }
}
