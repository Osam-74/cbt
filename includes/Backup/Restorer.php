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

    /**
     * Names one restore. Every account and photo it makes carries this, written in the SAME call that creates it, so even
     * a request killed before it could write anything down leaves things that can be found and removed by this name.
     */
    private string $job = '';

    /** The school this object created itself, if any. Only a school this restore made may ever be removed by it. */
    private int $made_school = 0;

    /** Marks an account made by a restore that has not finished. Cleared when the account is unlocked in the last step. */
    private const TAG = 'educbt-restore:';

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

    // ───────────────────────── the same restore, in bounded steps ─────────────────────────
    //
    // A host may kill any one request after 30 to 300 seconds, and a database transaction cannot span requests. So a large
    // school is added in steps, and the guarantee changes shape without getting weaker:
    //
    //   * every row carries the NEW school's id, and the new school is announced to nobody until the last step;
    //   * everything created outside the school's rows (accounts, photos) is written down in the state the moment it exists;
    //   * abort(), or a sweep of a stale job, removes all of it by that record, even if the request that made it was killed.
    //
    // Accounts are created FIRST (the rows refer to them) but LOCKED: no school link and an unusable password. Only the
    // final step puts each person's real password back and links them, so a half-restored school has nobody who can sign in.

    /**
     * Start a stepped restore. Nothing is written yet except the state's description.
     *
     * @return array<string,mixed> the state to pass to every step() and to keep between requests
     * @throws FormatError
     */
    public function begin( string $path, string $name = '' ): array {
        $header = null;

        foreach ( Reader::records( $path ) as $record ) {
            $header = $record;
            break;
        }

        if ( ! is_array( $header ) || ( $header['t'] ?? '' ) !== 'header' ) {
            throw new FormatError( 'This file is not an EduCBT WordPress school backup.' );
        }

        $this->require_transactions( $this->db->prefix . 'educbt_', Registry::tables() );

        $this->job = bin2hex( random_bytes( 8 ) );

        return [
            'v'        => 1,
            'job'      => $this->job,
            'phase'    => 'people',      // people -> school -> rows -> finish -> done
            'offset'   => 0,             // uncompressed byte offset to continue reading from
            'header'   => $header,
            'name'     => $name,
            'school'   => 0,
            'remap'    => null,
            'locked'   => [],            // old WordPress user id => [ new id, original password hash or '' ]
            'users'    => [],            // created account ids
            'files'    => [],            // created file paths
            'report'   => $this->report,
            'rows_in'  => 0,
            'started'  => time(),
        ];
    }

    /**
     * Do roughly $seconds of work, then return the new state. Call again until $state['phase'] === 'done'.
     * On any failure everything this restore created is removed and a plain-words error is thrown.
     *
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     * @throws FormatError
     */
    public function step( string $path, array $state, float $seconds = 4.0 ): array {
        $deadline = microtime( true ) + max( 0.5, $seconds );
        $prefix   = $this->db->prefix . 'educbt_';
        $tables   = Registry::tables();

        $this->resume( $state );

        try {
            while ( $state['phase'] !== 'done' && microtime( true ) < $deadline ) {
                $before = [ $state['phase'], (int) $state['offset'] ];

                $state = match ( $state['phase'] ) {
                    'people' => $this->step_people( $path, $state, $deadline ),
                    'school' => $this->step_school( $state ),
                    'rows'   => $this->step_rows( $path, $prefix, $tables, $state, $deadline ),
                    'finish' => $this->step_finish( $prefix, $state ),
                    default  => throw new FormatError( 'The restore in progress is damaged. Start it again.' ),
                };

                // A capped step does one slice and returns, so the caller sees real progress between calls.
                if ( $this->max_records_per_step > 0 && $before === [ $state['phase'], (int) $state['offset'] ] ) {
                    break;
                }
                if ( $this->max_records_per_step > 0 ) {
                    break;
                }
            }
        } catch ( \Throwable $e ) {
            $this->abort_state( $state );

            throw $e instanceof FormatError ? $e : new FormatError( 'The backup could not be restored, and nothing was changed: ' . $e->getMessage() );
        }

        $state['report'] = $this->report;

        return $state;
    }

    /** Undo a restore that is part-way, or was killed. Safe to call twice, and on a state that never got far. */
    public function abort( array $state ): void {
        $this->resume( $state );
        $this->abort_state( $state );

        if ( $this->job !== '' ) {
            $this->recover( $this->job );   // anything a killed request made and never wrote down
        }
    }

    /**
     * Remove everything a restore made, knowing only its job id. This is what finds things when the request that made
     * them was killed before it could save any state: accounts and photos carry the job id, and the school is found by the
     * code written down just before it was created.
     *
     * @return array{accounts:int,files:int,school:int}
     */
    public function recover( string $job ): array {
        $out = [ 'accounts' => 0, 'files' => 0, 'school' => 0 ];

        if ( ! preg_match( '/^[a-f0-9]{16}$/', $job ) ) {
            return $out;
        }

        $this->job = $job;
        $prefix    = $this->db->prefix . 'educbt_';
        $note      = get_option( 'educbt_restore_job_' . $job );

        if ( is_array( $note ) && ! empty( $note['code'] ) ) {
            $school = (int) $this->db->get_var( $this->db->prepare( "SELECT id FROM {$prefix}schools WHERE school_code = %s LIMIT 1", (string) $note['code'] ) );

            if ( $school > 0 ) {
                $this->abort_state( [ 'school' => $school ] );
                $out['school'] = $school;
            }
        }

        require_once ABSPATH . 'wp-admin/includes/user.php';

        $ids = $this->db->get_col( $this->db->prepare( "SELECT ID FROM {$this->db->users} WHERE user_activation_key = %s", self::TAG . $job ) );

        foreach ( $ids as $id ) {
            if ( wp_delete_user( (int) $id ) ) {
                ++$out['accounts'];
            }
        }

        $uploads = wp_upload_dir();

        foreach ( (array) glob( trailingslashit( (string) $uploads['basedir'] ) . 'educbt-restored/restored-' . $job . '-*' ) as $file ) {
            if ( @unlink( $file ) ) {
                ++$out['files'];
            }
        }

        delete_option( 'educbt_restore_job_' . $job );

        return $out;
    }

    /** Load the working memory back from the saved state. */
    private function resume( array $state ): void {
        $job                 = (string) ( $state['job'] ?? '' );
        $this->job           = preg_match( '/^[a-f0-9]{16}$/', $job ) ? $job : '';
        $this->report        = $state['report'] ?? $this->report;
        $this->created_users = array_map( 'intval', (array) ( $state['users'] ?? [] ) );
        $this->created_files = array_map( 'strval', (array) ( $state['files'] ?? [] ) );
    }

    /** True only for a school this restore created: the one this object made, or the one whose code the job wrote down. */
    private function made_by_this_restore( int $school ): bool {
        if ( $school === $this->made_school ) {
            return true;
        }

        if ( $this->job === '' ) {
            return false;
        }

        $note = get_option( 'educbt_restore_job_' . $this->job );

        if ( ! is_array( $note ) || empty( $note['code'] ) ) {
            return false;
        }

        $code = (string) $this->db->get_var( $this->db->prepare( "SELECT school_code FROM {$this->db->prefix}educbt_schools WHERE id = %d", $school ) );

        return $code !== '' && hash_equals( (string) $note['code'], $code );
    }

    /** Remove the school's rows and everything made outside them, found from the state alone. */
    private function abort_state( array $state ): void {
        $school = (int) ( $state['school'] ?? 0 );

        // A school is only ever removed if THIS restore made it. A state that names any other school (a forged or stale one,
        // a bug) removes nothing: the accounts and photos the restore made are still cleaned up, the school is left alone.
        if ( $school > 0 && ! $this->made_by_this_restore( $school ) ) {
            $school = 0;
        }

        if ( $school > 0 ) {
            $prefix = $this->db->prefix . 'educbt_';
            $tables = Registry::tables();

            // Children before parents, so nothing is ever deleted while something still points at it.
            foreach ( array_reverse( array_keys( $tables ) ) as $table ) {
                $def = $tables[ $table ];

                if ( isset( $def['via'] ) ) {
                    $this->db->query( $this->db->prepare( "DELETE c FROM {$prefix}{$table} c JOIN {$prefix}{$def['via']['table']} p ON p.id = c.{$def['via']['column']} WHERE p.school_id = %d", $school ) );
                } else {
                    $this->db->query( $this->db->prepare( "DELETE FROM {$prefix}{$table} WHERE school_id = %d", $school ) );
                }
            }

            $this->db->delete( $prefix . 'schools', [ 'id' => $school ] );
        }

        $this->undo_outside_database();
    }

    /**
     * Phase 1: accounts (locked) and photos. They sit AFTER the rows in the file (the exporter writes them last), but the
     * rows refer to them, so the whole file is read once for them first. Skipping rows is cheap (hundreds of thousands a
     * second), and the position is saved so a long file can take several steps.
     */
    private function step_people( string $path, array $state, float $deadline ): array {
        $seen = 0;

        foreach ( $this->read_from( $path, (int) $state['offset'] ) as [ $record, $next ] ) {
            ++$seen;
            $type = $record['t'] ?? '';

            if ( $type === 'wpuser' ) {
                $old  = (int) ( $record['data']['wp_user_id'] ?? 0 );
                $hash = (string) ( $record['data']['user_pass'] ?? '' );
                $new  = $this->create_account( (array) ( $record['data'] ?? [] ), true );

                if ( $old > 0 && $new > 0 ) {
                    $state['locked'][ $old ] = [ $new, $hash ];
                }
            } elseif ( $type === 'file' ) {
                $old = (string) ( $record['name'] ?? '' );
                $new = $this->save_file( $record );

                if ( $old !== '' && $new !== '' ) {
                    $state['files_map'][ $old ] = $new;
                }
            }

            // The position is saved after every record, and the accounts and photos made so far are written into the state
            // immediately: if this request is killed the next one carries on from here, and abort() knows what to remove.
            $state['offset'] = $next;
            $state['users']  = $this->created_users;
            $state['files']  = $this->created_files;

            if ( microtime( true ) >= $deadline || ( $this->max_records_per_step > 0 && $seen >= $this->max_records_per_step ) ) {
                $state['report'] = $this->report;

                return $state;
            }
        }

        // The whole file has been read for people and photos. The rows are read from the start in the next phases.
        $state['phase']  = 'school';
        $state['offset'] = 0;
        $state['users']  = $this->created_users;
        $state['files']  = $this->created_files;
        $state['report'] = $this->report;

        return $state;
    }

    /** Phase 2: the new school's own record. From here on, an abort has a school to remove. */
    private function step_school( array $state ): array {
        $school_id = $this->create_school( (array) $state['header'], (string) $state['name'], (array) ( $state['files_map'] ?? [] ) );
        $remap     = new Remapper( $school_id );
        $prefix    = $this->db->prefix . 'educbt_';

        $remap->on_missing_parent( fn ( string $parent, int $old ): int => $this->stand_in_parent( $prefix, $school_id, $parent, $old, $remap ) );

        foreach ( (array) $state['locked'] as $old => [ $new ] ) {
            $remap->learn_user( (int) $old, (int) $new );
        }
        foreach ( (array) ( $state['files_map'] ?? [] ) as $old => $new ) {
            $remap->learn_file( (string) $old, (string) $new );
        }

        $state['school'] = $school_id;
        $state['remap']  = $remap->export();
        $state['phase']  = 'rows';
        $state['report'] = $this->report;

        return $state;
    }

    /**
     * Phase 3: the rows, from where the last step stopped, for about as long as the deadline allows.
     *
     * RECOVERY RULE: a step that was KILLED is never resumed. Rows may exist past the last saved position, so the only way back is abort(),
     * which removes the whole school by its id. The saved position is therefore only ever trusted when it came from a step that FINISHED.
     *
     * THE POSITION RULE: the saved position is the end of the last row that has been WRITTEN to the database. Rows waiting
     * in a batch are not written yet, so the position never moves past them. If the request is killed, the next step starts
     * at the saved position, so no row is skipped and none is added twice. (A killed step can leave rows written after the
     * saved position: abort() removes the whole school by its id, which is the only way back.)
     */
    private function step_rows( string $path, string $prefix, array $tables, array $state, float $deadline ): array {
        $school = (int) $state['school'];
        $remap  = new Remapper( $school );
        $remap->import( (array) $state['remap'] );
        $remap->on_missing_parent( fn ( string $parent, int $old ): int => $this->stand_in_parent( $prefix, $school, $parent, $old, $remap ) );

        $leaves     = Registry::leaves();
        $batch      = [];
        $bytes      = 0;
        $in         = '';
        $written_to = (int) $state['offset'];
        $batch_end  = $written_to;   // the end of the last row sitting in the batch
        $finished   = true;
        $seen       = 0;

        foreach ( Reader::records_from( $path, $written_to ) as [ $record, $next ] ) {
            if ( ( $record['t'] ?? '' ) !== 'row' ) {
                if ( ! $batch ) {
                    $written_to = $next;
                }

                continue;
            }

            $table = (string) ( $record['table'] ?? '' );

            if ( ! isset( $tables[ $table ] ) ) {
                throw new FormatError( "The backup mentions a table this version does not know ({$table})." );
            }

            // A different table starts: write what is waiting, so nothing later can need a row still in memory.
            if ( $in !== $table && $batch ) {
                $this->flush( $prefix, $in, $batch );
                $batch      = [];
                $bytes      = 0;
                $written_to = $batch_end;   // everything up to the last row of the previous table is now written
            }
            $in = $table;

            $data = (array) ( $record['data'] ?? [] );
            $old  = (int) ( $data['id'] ?? 0 );
            $row  = $this->avoid_site_wide_collisions( $prefix, $table, $remap->row( $table, $tables[ $table ], $data ) );

            if ( isset( $leaves[ $table ] ) ) {
                $batch[]   = $row;
                $bytes    += strlen( (string) wp_json_encode( $row ) );
                $batch_end = $next;

                if ( count( $batch ) >= self::BATCH_ROWS || $bytes >= self::BATCH_BYTES ) {
                    $this->flush( $prefix, $table, $batch );
                    $batch      = [];
                    $bytes      = 0;
                    $written_to = $next;
                }
            } else {
                if ( $this->db->insert( $prefix . $table, $row ) === false ) {
                    throw new FormatError( "A record in {$table} could not be added: " . $this->db->last_error );
                }
                if ( $old > 0 ) {
                    $remap->learn( $table, $old, (int) $this->db->insert_id );
                }
                $this->report['tables'][ $table ] = ( $this->report['tables'][ $table ] ?? 0 ) + 1;
                $written_to                       = $next;
            }

            if ( microtime( true ) >= $deadline || ( $this->max_records_per_step > 0 && ++$seen >= $this->max_records_per_step ) ) {
                $finished = false;
                break;
            }
        }

        // Out of time or out of file: write whatever is waiting, then the position is where reading stopped.
        if ( $batch ) {
            $this->flush( $prefix, $in, $batch );
            $written_to = $batch_end;
        }

        $state['offset'] = $written_to;
        $state['remap']  = $remap->export();
        $state['report'] = $this->report;

        if ( $finished ) {
            $state['phase'] = 'finish';
        }

        return $state;
    }

    /** Phase 4: fix links that pointed forward, then unlock the accounts and link them to the school. Only now can anyone sign in. */
    private function step_finish( string $prefix, array $state ): array {
        $school = (int) $state['school'];
        $remap  = new Remapper( $school );
        $remap->import( (array) $state['remap'] );

        $this->fix_self_links( $prefix, Registry::tables(), $remap );

        foreach ( $remap->dangling() as $what => $count ) {
            $this->report['notes'][] = "{$count} record(s) in {$what} pointed at something that was already missing on the original site. They were kept, with no link.";
        }

        $users = [];
        foreach ( (array) $state['locked'] as [ $new, $hash ] ) {
            $users[ (int) $new ] = (int) $new;
            $this->db->update( $this->db->users, [ 'user_activation_key' => '' ], [ 'ID' => (int) $new ] );   // no longer part of an unfinished restore

            if ( $hash !== '' ) {
                $this->db->update( $this->db->users, [ 'user_pass' => $hash ], [ 'ID' => (int) $new ] );
                clean_user_cache( (int) $new );
                ++$this->report['users']['with_password'];
            } else {
                update_user_meta( (int) $new, '_educbt_must_change_password', '1' );
                ++$this->report['users']['without_password'];
            }
        }

        $this->link_accounts( $prefix, $school, $users );

        $this->report['school_id'] = $school;
        $state['report']           = $this->report;
        $state['phase']            = 'done';

        // A finished restore leaves nothing behind that could ever lead back to its school: with the note gone, recover() has no
        // code to look the school up by, so an old job id can never remove a completed school.
        delete_option( 'educbt_restore_job_' . $this->job );

        return $state;
    }

    /** Where the last record read ended, so a final partial batch can record its position. */
    private int $last_read = 0;

    /**
     * Stop a step after this many records, whatever the clock says. 0 = no cap (the normal case). Lets a test force
     * hundreds of resumes deterministically instead of depending on how fast the machine is.
     */
    public int $max_records_per_step = 0;

    /**
     * Records from a byte offset onwards, each with the offset just after it.
     *
     * @return \Generator<int,array{0:array<string,mixed>,1:int}>
     */
    private function read_from( string $path, int $offset ): \Generator {
        foreach ( Reader::records_from( $path, $offset ) as $pair ) {
            $this->last_read = $pair[1];

            yield $pair;
        }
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
    private function create_account( array $data, bool $locked = false ): int {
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

        // The job's name goes into the account's OWN row, in the same single INSERT that creates it. (Account meta is written
        // in separate statements afterwards, so a request killed in between would leave an account with no name on it.)
        $tag = fn ( array $row ): array => array_merge( $row, [ 'user_activation_key' => self::TAG . $this->job ] );

        if ( $this->job !== '' ) {
            add_filter( 'wp_pre_insert_user_data', $tag );
        }

        try {
            $id = wp_insert_user( [
                'user_login'   => $login,
                'user_email'   => $email,
                'user_pass'    => $password,
                'display_name' => sanitize_text_field( (string) ( $data['display_name'] ?? $login ) ),
                'role'         => '',   // the plugin's own role comes from the restored staff/student row, never from the file
            ] );
        } finally {
            remove_filter( 'wp_pre_insert_user_data', $tag );
        }

        if ( is_wp_error( $id ) ) {
            $this->report['users']['skipped'][] = $wanted . ': ' . $id->get_error_message();

            return 0;
        }

        $id                  = (int) $id;
        $this->created_users[] = $id;
        ++$this->report['users']['created'];

        if ( $locked ) {
            // A stepped restore: the account exists (the rows refer to it) but keeps its random password and no school link
            // until the very last step, so a half-restored school has nobody who can sign in.
            return $id;
        }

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
        $name = wp_unique_filename( $sub, 'restored-' . ( $this->job !== '' ? $this->job . '-' : '' ) . wp_generate_password( 10, false, false ) . '.' . $ext );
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

        // Written down BEFORE the school exists, so a kill right after the insert still leaves a way to find it.
        if ( $this->job !== '' ) {
            update_option( 'educbt_restore_job_' . $this->job, [ 'code' => $code, 'at' => time() ], false );
        }

        $ok = $this->db->insert( $this->db->prefix . 'educbt_schools', array_merge( $columns, [ 'school_name' => $title, 'school_code' => $code, 'subdomain' => $subdomain ] ) );

        if ( ! $ok ) {
            throw new FormatError( 'The school could not be created: ' . $this->db->last_error );
        }

        $this->report['school_code'] = $code;
        $this->report['subdomain']   = $subdomain;
        $this->made_school           = (int) $this->db->insert_id;

        return $this->made_school;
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
