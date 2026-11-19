<?php

namespace EduCBTPro\Admin;

use EduCBTPro\Backup\Exporter;
use EduCBTPro\Backup\FormatError;
use EduCBTPro\Backup\Reader;
use EduCBTPro\Services\AuditLogService;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Download one school as a backup file. Platform owner only.
 *
 * Lives on its own menu, "EduCBT Backup", separate from the Schools list: the owner picks a school from a list and
 * downloads it. The menu and the download are gated by ONE function (can_download), so a school administrator, a
 * principal or any other school role, none of whom hold manage_options, can neither see the menu nor post to the handler.
 *
 * Exporting a school is read-only: nothing on the site changes. The file is built in a private temporary file, checked
 * by reading it back (the same reader the platform uses), streamed to the browser, and deleted whatever happens.
 *
 * Passwords are OFF unless the owner ticks the box. With the box ticked the file holds each person's password hash, so
 * anyone who gets the file could try to crack them; the screen says so, the file is labelled, and every download is
 * written to the school's activity log with who took it and whether passwords were included.
 */
class SchoolBackupController {

    public const ACTION    = 'educbt_download_school_backup';
    public const MENU_SLUG = 'educbt-backup';

    public function init(): void {
        add_action( 'admin_menu', [ $this, 'register_menu' ] );
        add_action( 'admin_post_' . self::ACTION, [ $this, 'handle_download' ] );
    }

    /** The menu is only added for someone who may use it: everyone else does not see it at all. */
    public function register_menu(): void {
        if ( ! self::can_download() ) {
            return;
        }

        add_menu_page(
            __( 'EduCBT Backup', 'educbt-pro' ),
            __( 'EduCBT Backup', 'educbt-pro' ),
            'manage_options',
            self::MENU_SLUG,
            [ $this, 'render_page' ],
            'dashicons-download',
            27
        );
    }

    /** Whether this person may download a backup. Kept as one function so the screen and the handler cannot disagree. */
    public static function can_download(): bool {
        return current_user_can( 'manage_options' );
    }

    /** The page: a list of schools, choose one, choose options, download. */
    public function render_page(): void {
        if ( ! self::can_download() ) {
            wp_die( esc_html__( 'Permission denied.', 'educbt-pro' ), '', [ 'response' => 403 ] );
        }

        global $wpdb;
        $p       = $wpdb->prefix . 'educbt_';
        $schools = $wpdb->get_results( "SELECT id, school_name, school_code FROM {$p}schools ORDER BY school_name ASC", ARRAY_A ) ?: [];
        $people  = static function ( string $table, int $sid ) use ( $wpdb, $p ): int {
            return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}{$table} WHERE school_id = %d", $sid ) );
        };

        // Records that belong to no school are only worth a question when the site has several schools.
        $unassigned = count( $schools ) > 1 ? ( new Exporter( $wpdb ) )->unassigned_records() : 0;
        $id_ok      = isset( $_GET['school'] ) ? absint( $_GET['school'] ) : ( count( $schools ) === 1 ? (int) $schools[0]['id'] : 0 );
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'EduCBT Backup', 'educbt-pro' ); ?></h1>
            <p class="description" style="max-width:720px">
                <?php esc_html_e( 'Download a school as one file: its people, classes, results, exams and question bank. Choose a school from the list. Nothing on this site is changed or removed by a download.', 'educbt-pro' ); ?>
            </p>

            <?php if ( ! $schools ) : ?>
                <div class="notice notice-info inline"><p><?php esc_html_e( 'There are no schools on this site yet.', 'educbt-pro' ); ?></p></div>
            <?php else : ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="educbt-backup-form">
                    <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
                    <?php wp_nonce_field( self::ACTION, '_wpnonce' ); ?>

                    <table class="widefat striped" style="max-width:760px;margin-top:14px">
                        <thead><tr>
                            <th style="width:36px"></th>
                            <th><?php esc_html_e( 'School', 'educbt-pro' ); ?></th>
                            <th><?php esc_html_e( 'Code', 'educbt-pro' ); ?></th>
                            <th><?php esc_html_e( 'Students', 'educbt-pro' ); ?></th>
                            <th><?php esc_html_e( 'Staff', 'educbt-pro' ); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ( $schools as $school ) :
                            $sid = (int) $school['id']; ?>
                            <tr>
                                <td><input type="radio" name="school_id" id="school-<?php echo esc_attr( (string) $sid ); ?>" value="<?php echo esc_attr( (string) $sid ); ?>" <?php checked( $id_ok, $sid ); ?> required></td>
                                <td><label for="school-<?php echo esc_attr( (string) $sid ); ?>"><strong><?php echo esc_html( (string) $school['school_name'] ); ?></strong></label></td>
                                <td><code><?php echo esc_html( (string) $school['school_code'] ); ?></code></td>
                                <td><?php echo esc_html( (string) $people( 'students', $sid ) ); ?></td>
                                <td><?php echo esc_html( (string) $people( 'staff', $sid ) ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>

                    <div style="max-width:760px;margin-top:16px;padding:12px 14px;background:#fff;border:1px solid #c3c4c7;border-radius:4px">
                        <p style="margin:0 0 6px"><label>
                            <input type="checkbox" name="keep_passwords" value="1">
                            <strong><?php esc_html_e( 'Keep passwords, so people can sign in with the ones they already have', 'educbt-pro' ); ?></strong>
                        </label></p>
                        <p class="description" style="margin:0 0 4px;color:#8a6d1f"><?php esc_html_e( 'The file then holds scrambled passwords and must be kept private. Leave this off if the file is only a record.', 'educbt-pro' ); ?></p>

                        <?php if ( $unassigned > 0 ) : ?>
                            <p style="margin:12px 0 4px"><label>
                                <input type="checkbox" name="include_unassigned" value="1">
                                <?php
                                /* translators: %d: number of records */
                                echo esc_html( sprintf( _n( 'Also include %d record that belongs to no school', 'Also include %d records that belong to no school', $unassigned, 'educbt-pro' ), $unassigned ) );
                                ?>
                            </label></p>
                            <p class="description" style="margin:0"><?php esc_html_e( 'This site has several schools, so these are never guessed. Tick it only if they are this school\'s.', 'educbt-pro' ); ?></p>
                        <?php endif; ?>
                    </div>

                    <p style="margin-top:16px"><button type="submit" class="button button-primary"><?php esc_html_e( 'Download backup', 'educbt-pro' ); ?></button></p>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    public function handle_download(): void {
        if ( ! self::can_download() ) {
            wp_die( esc_html__( 'Permission denied.', 'educbt-pro' ), '', [ 'response' => 403 ] );
        }

        check_admin_referer( self::ACTION );
        $school_id = absint( $_POST['school_id'] ?? 0 );

        $keep_passwords = ! empty( $_POST['keep_passwords'] );
        $unassigned     = ! empty( $_POST['include_unassigned'] );

        try {
            [ $path, $name, $report ] = self::build( $school_id, $keep_passwords, $unassigned );
        } catch ( FormatError $e ) {
            wp_die( esc_html( $e->getMessage() ), esc_html__( 'Backup', 'educbt-pro' ), [ 'back_link' => true ] );
        } catch ( \Throwable $e ) {
            wp_die( esc_html__( 'The backup could not be made. Nothing was changed. Try again, and if it keeps happening check that the site can write temporary files.', 'educbt-pro' ), esc_html__( 'Backup', 'educbt-pro' ), [ 'back_link' => true ] );
        }

        self::record( $school_id, $keep_passwords, $report );
        self::stream( $path, $name );
    }

    /**
     * Make the file. The file is verified by reading it back before anyone is given it.
     *
     * @return array{0:string,1:string,2:array<string,mixed>} the path, a file name, and what was written
     * @throws FormatError
     */
    public static function build( int $school_id, bool $keep_passwords, bool $include_unassigned = false ): array {
        global $wpdb;

        if ( $school_id <= 0 ) {
            throw new FormatError( 'Choose a school to back up.' );
        }

        $dir = self::private_temp_dir();
        $tmp = $dir . '/' . wp_generate_password( 20, false, false ) . '.gz';

        $exporter = new Exporter( $wpdb );
        try {
            $exporter->export( $school_id, $tmp, $keep_passwords, $include_unassigned ? $school_id : 0 );
            Reader::verify( $tmp );   // never hand over a file this site itself cannot read back
        } catch ( \Throwable $e ) {
            if ( is_file( $tmp ) ) {
                @unlink( $tmp );
            }
            throw $e instanceof FormatError ? $e : new FormatError( 'The backup could not be completed.' );
        }

        $school = $wpdb->get_row( $wpdb->prepare( "SELECT school_code, school_name FROM {$wpdb->prefix}educbt_schools WHERE id = %d", $school_id ), ARRAY_A );
        $slug   = sanitize_file_name( strtolower( (string) ( $school['school_code'] ?? 'school' ) ) );
        $name   = sprintf( 'educbt-%s-%s%s.gz', $slug !== '' ? $slug : 'school', gmdate( 'Y-m-d' ), $keep_passwords ? '-WITH-PASSWORDS' : '' );

        return [ $tmp, $name, $exporter->report() ];
    }

    /** A folder nobody can browse to: under uploads, with an index file and a deny rule, created once. */
    private static function private_temp_dir(): string {
        $uploads = wp_upload_dir();
        $dir     = trailingslashit( (string) $uploads['basedir'] ) . 'educbt-private/backup-tmp';
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        foreach ( [ 'index.php' => "<?php\n// Silence.\n", '.htaccess' => "Require all denied\nDeny from all\n" ] as $file => $body ) {
            if ( ! is_file( $dir . '/' . $file ) ) {
                @file_put_contents( $dir . '/' . $file, $body );
            }
        }
        return $dir;
    }

    /** Write one line to the school's activity log: who took which kind of file. */
    public static function record( int $school_id, bool $keep_passwords, array $report ): void {
        try {
            ( new AuditLogService() )->create_log( $school_id, [
                'user_id'     => get_current_user_id(),
                'action'      => $keep_passwords ? 'backup_downloaded_with_passwords' : 'backup_downloaded',
                'object_type' => 'school_backup',
                'object_id'   => $school_id,
                // The log repository JSON-encodes this itself, so it is passed as an array, not as text.
                'new_value'   => [
                    'passwords' => $keep_passwords ? 'included' : 'not included',
                    'accounts'  => (int) ( $report['passwords']['carried'] ?? 0 ),
                ],
                'ip_address'  => sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ),
                'device'      => sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ),
            ] );
        } catch ( \Throwable $e ) {
            // A log failure must not stop the owner getting their own data.
        }
    }

    /** Send the file and delete it, whether or not the browser stays connected. */
    private static function stream( string $path, string $name ): void {
        ignore_user_abort( true );
        register_shutdown_function( static function () use ( $path ) {
            if ( is_file( $path ) ) {
                @unlink( $path );
            }
        } );

        nocache_headers();
        header( 'Content-Type: application/gzip' );
        header( 'Content-Disposition: attachment; filename="' . $name . '"' );
        header( 'Content-Length: ' . (string) filesize( $path ) );
        header( 'X-Content-Type-Options: nosniff' );
        while ( ob_get_level() > 0 ) {
            @ob_end_clean();
        }
        readfile( $path );
        exit;
    }
}
