<?php

namespace EduCBTPro\Backup;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Turns ONE row of a backup into a row that can be inserted into a different site, by applying the column rules
 * of the Registry. Pure PHP: no database, no WordPress, so every rule is testable alone.
 *
 * It holds the "old id => new id" memory of everything restored so far. The caller inserts each returned row and
 * then tells the Remapper the new id (learn()), so a later row that points at it can be translated.
 *
 * A link that cannot be translated is never kept as-is: a stale id would silently point at some OTHER school's row
 * on this site. It is either cleared (when the column may be empty) or the row is refused with a plain reason.
 */
final class Remapper {

    /** @var array<string,array<int,int>> table => [ old id => new id ] */
    private array $ids = [];

    /** @var array<int,int> old WordPress user id => new WordPress user id */
    private array $users = [];

    /** @var array<string,string> old file URL => new file URL */
    private array $files = [];

    /** @var array<int,array{0:string,1:string,2:string,3:int}> links that pointed at a record missing from the file: table, column, target table, old id */
    private array $dangling = [];

    /** Self-references that could not be translated yet (the parent comes later): table => [ [ old row id, column, old target ], ... ] */
    private array $deferred = [];

    /** @var (callable(string,int):int)|null makes (once) a stand-in record for a parent that is missing from the file */
    private $stand_in = null;

    public function __construct( private int $new_school_id ) {}

    /**
     * Everything this remembers, as plain data, so a restore that continues in a later request picks up exactly where it
     * stopped. A lost or wrong id here would silently point a record at the wrong parent, so import() refuses anything
     * that is not the exact shape export() makes.
     *
     * @return array<string,mixed>
     */
    public function export(): array {
        return [ 'v' => 1, 'school' => $this->new_school_id, 'ids' => $this->ids, 'users' => $this->users, 'files' => $this->files, 'dangling' => $this->dangling, 'deferred' => $this->deferred ];
    }

    /**
     * @param array<string,mixed> $state from export()
     * @throws FormatError
     */
    public function import( array $state ): void {
        if ( ( $state['v'] ?? 0 ) !== 1 || (int) ( $state['school'] ?? -1 ) !== $this->new_school_id ) {
            throw new FormatError( 'The restore in progress does not match this school. Start it again.' );
        }

        foreach ( [ 'ids', 'users', 'files', 'dangling', 'deferred' ] as $key ) {
            if ( ! isset( $state[ $key ] ) || ! is_array( $state[ $key ] ) ) {
                throw new FormatError( 'The restore in progress is damaged. Start it again.' );
            }
        }

        $this->ids      = $state['ids'];
        $this->users    = $state['users'];
        $this->files    = $state['files'];
        $this->dangling = $state['dangling'];
        $this->deferred = $state['deferred'];
    }

    /** @param callable(string,int):int $make table, old id => new id of a stand-in */
    public function on_missing_parent( callable $make ): void {
        $this->stand_in = $make;
    }

    public function learn( string $table, int $old_id, int $new_id ): void {
        $this->ids[ $table ][ $old_id ] = $new_id;
    }

    public function learn_user( int $old_id, int $new_id ): void {
        $this->users[ $old_id ] = $new_id;
    }

    public function learn_file( string $old_url, string $new_url ): void {
        $this->files[ $old_url ] = $new_url;
    }

    /**
     * Links that pointed at nothing in the file and were set to "none". Summarised per column so a large school does not
     * produce a page of text.
     *
     * @return array<string,int> "table.column -> target table" => number of rows
     */
    public function dangling(): array {
        $out = [];
        foreach ( $this->dangling as [ $table, $column, $target ] ) {
            $key         = "{$table}.{$column} -> {$target}";
            $out[ $key ] = ( $out[ $key ] ?? 0 ) + 1;
        }

        return $out;
    }

    public function new_id( string $table, int $old_id ): ?int {
        return $this->ids[ $table ][ $old_id ] ?? null;
    }

    public function new_user( int $old_id ): ?int {
        return $this->users[ $old_id ] ?? null;
    }

    /**
     * @param array<string,mixed> $def  the Registry definition of the table
     * @param array<string,mixed> $row  the row as exported
     * @return array<string,mixed>      the row to insert (without its own id), plus nothing else
     * @throws FormatError when a link that must exist cannot be translated
     */
    public function row( string $table, array $def, array $row ): array {
        $self   = $def['self'] ?? [];
        $old_id = (int) ( $row['id'] ?? 0 );   // kept before the pk rule removes it: parked self-links need it

        foreach ( $def['cols'] as $column => $rule ) {
            $kind = $rule['rule'] ?? '';
            $has  = array_key_exists( $column, $row );

            switch ( $kind ) {
                case 'pk':
                    unset( $row[ $column ] );   // the database gives it a new one
                    break;

                case 'school':
                    $row[ $column ] = $this->new_school_id;
                    break;

                case 'strip':
                    if ( $has ) {
                        $row[ $column ] = $rule['value'] ?? '';
                    }
                    break;

                case 'fresh':
                    // The old token is never carried. The column is unique, so a fixed blank would collide: each row gets its own
                    // new random value, which authenticates nobody (the sitting it belonged to is over).
                    if ( $has ) {
                        $row[ $column ] = bin2hex( random_bytes( 20 ) );
                    }
                    break;

                case 'clear':
                    if ( $has ) {
                        $row[ $column ] = is_int( $row[ $column ] ) || ctype_digit( (string) $row[ $column ] ) ? 0 : null;
                    }
                    break;

                case 'ref':
                    if ( ! $has ) {
                        break;
                    }
                    $old = (int) $row[ $column ];
                    if ( $old === 0 ) {
                        $row[ $column ] = $row[ $column ] === null ? null : 0;   // "no link" stays "no link", in the shape the table uses
                        break;
                    }
                    $new = $this->ids[ $rule['table'] ][ $old ] ?? null;
                    if ( $new !== null ) {
                        $row[ $column ] = $new;
                        break;
                    }
                    if ( in_array( $column, $self, true ) && $rule['table'] === $table ) {
                        // parent not inserted yet: park the link, fix it in a second pass
                        $this->deferred[ $table ][] = [ $old_id, $column, $old ];
                        $row[ $column ] = ! empty( $rule['null'] ) ? null : 0;
                        break;
                    }
                    if ( ! empty( $rule['null'] ) ) {
                        $row[ $column ] = null;   // an optional link to something not in the file: empty, never a stale id
                        break;
                    }
                    // A required link whose target is not in the file: the source site already had a dangling link (a parent
                    // deleted while its children were left behind). The row is the school's data and must not be lost, and the
                    // old id must never be kept (it would point at another school's record here). It becomes "none" (0, the
                    // plugin's own convention) and is reported so the person knows.
                    $this->dangling[] = [ $table, $column, $rule['table'], $old ];
                    $row[ $column ]   = $this->stand_in !== null ? ( $this->stand_in )( $rule['table'], $old ) : 0;
                    break;

                case 'user':
                    if ( ! $has ) {
                        break;
                    }
                    $old = (int) $row[ $column ];
                    if ( $old === 0 ) {
                        break;
                    }
                    // A WordPress account that was not carried (an administrator, or someone outside the school) becomes "no one".
                    $row[ $column ] = $this->users[ $old ] ?? 0;
                    break;

                case 'file':
                    if ( $has && (string) $row[ $column ] !== '' ) {
                        $row[ $column ] = $this->files[ (string) $row[ $column ] ] ?? '';   // a missing file is empty, not a dead link
                    }
                    break;

                case 'ids':
                    if ( $has ) {
                        $row[ $column ] = $this->map_id_list( (string) $row[ $column ], $rule['table'] );
                    }
                    break;

                case 'userids':
                    if ( $has ) {
                        $row[ $column ] = $this->map_user_list( (string) $row[ $column ] );
                    }
                    break;
            }
        }

        return $row;
    }

    /**
     * Second pass for self-references, once every row of the table exists: [ new row id, column, new target id ].
     * A parked link whose target never arrived is left empty (it was already written as empty), never guessed.
     *
     * @return array<int,array{0:int,1:string,2:int}>
     */
    public function resolved_deferred( string $table ): array {
        $out = [];
        foreach ( $this->deferred[ $table ] ?? [] as [ $old_row, $column, $old_target ] ) {
            $row    = $this->ids[ $table ][ $old_row ] ?? null;
            $target = $this->ids[ $table ][ $old_target ] ?? null;
            if ( $row !== null && $target !== null ) {
                $out[] = [ $row, $column, $target ];
            }
        }

        return $out;
    }

    /** json_encode without WordPress, so the engine stays testable on its own. */
    private static function json( $value ): string {
        return (string) json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    /** A JSON list of ids of another table. Ids not in the file are dropped, never left pointing at someone else's rows. */
    private function map_id_list( string $json, string $table ): string {
        if ( $json === '' ) {
            return $json;
        }
        $list = json_decode( $json, true );
        if ( ! is_array( $list ) ) {
            return $json;
        }
        $out = [];
        foreach ( $list as $key => $old ) {
            $new = is_numeric( $old ) ? ( $this->ids[ $table ][ (int) $old ] ?? null ) : null;
            if ( $new !== null ) {
                $out[ $key ] = $new;
            }
        }

        return self::json( array_is_list( $list ) ? array_values( $out ) : $out );
    }

    private function map_user_list( string $json ): string {
        if ( $json === '' ) {
            return $json;
        }
        $list = json_decode( $json, true );
        if ( ! is_array( $list ) ) {
            return $json;
        }
        $out = [];
        foreach ( $list as $key => $old ) {
            $new = is_numeric( $old ) ? ( $this->users[ (int) $old ] ?? null ) : null;
            if ( $new !== null ) {
                $out[ $key ] = $new;
            }
        }

        return self::json( array_is_list( $list ) ? array_values( $out ) : $out );
    }
}

