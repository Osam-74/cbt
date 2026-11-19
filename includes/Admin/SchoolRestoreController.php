<?php

namespace EduCBTPro\Admin;

use EduCBTPro\Backup\ChunkedUpload;
use EduCBTPro\Backup\RestoreSweeper;
use EduCBTPro\Backup\FormatError;
use EduCBTPro\Backup\Reader;
use EduCBTPro\Backup\Restorer;
use EduCBTPro\Services\AuditLogService;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * "Restore" inside the EduCBT Backup menu: add a school from a backup file.
 *
 * Three owner-only steps, each with its own security token, so nothing is written until the person has seen what is in
 * the file and said go:
 *
 *   1. upload   the browser sends the file in small pieces (a host may accept only a few MB per request)
 *   2. check    the whole file is read and verified, and the person is shown what it contains. Nothing is written.
 *   3. restore  only now is a NEW school added. An existing school is never changed.
 *
 * Gated by the same function as the Backup screen (SchoolBackupController::can_download), so the two can never disagree.
 */
class SchoolRestoreController {

    public const MENU_SLUG = 'educbt-restore';
    public const NONCE     = 'educbt_restore_school';

    public function init(): void {
        add_action( 'admin_menu', [ $this, 'register_menu' ] );
        add_action( 'wp_ajax_educbt_restore_start', [ $this, 'ajax_start' ] );
        add_action( 'wp_ajax_educbt_restore_piece', [ $this, 'ajax_piece' ] );
        add_action( 'wp_ajax_educbt_restore_check', [ $this, 'ajax_check' ] );
        add_action( 'wp_ajax_educbt_restore_run', [ $this, 'ajax_run' ] );
        add_action( 'wp_ajax_educbt_restore_begin', [ $this, 'ajax_begin' ] );
        add_action( 'wp_ajax_educbt_restore_step', [ $this, 'ajax_step' ] );
        add_action( 'wp_ajax_educbt_restore_cancel', [ $this, 'ajax_cancel' ] );
    }

    public function register_menu(): void {
        if ( ! SchoolBackupController::can_download() ) {
            return;
        }

        add_submenu_page(
            SchoolBackupController::MENU_SLUG,
            __( 'Restore a school', 'educbt-pro' ),
            __( 'Restore', 'educbt-pro' ),
            'manage_options',
            self::MENU_SLUG,
            [ $this, 'render_page' ]
        );
    }

    // ── the steps, as plain functions so they can be tested without a browser ──

    /** @throws FormatError */
    public static function start( int $total_bytes ): string {
        return ( new ChunkedUpload( self::temp_dir() ) )->start( $total_bytes );
    }

    /**
     * @return array{received:int,total:int,done:bool}
     * @throws FormatError
     */
    public static function piece( string $id, int $index, string $bytes ): array {
        $up = new ChunkedUpload( self::temp_dir() );
        self::must_own( $up, $id );

        return $up->add( $id, $index, $bytes );
    }

    /**
     * Read the whole file and describe it. Writes nothing. A file that fails is discarded straight away.
     *
     * @return array<string,mixed>
     * @throws FormatError
     */
    public static function check( string $id ): array {
        $up = new ChunkedUpload( self::temp_dir() );
        self::must_own( $up, $id );

        try {
            $path    = $up->finish( $id );
            $summary = Reader::verify( $path );
        } catch ( FormatError $e ) {
            $up->discard( $id );

            throw $e;
        }

        $school = (array) ( $summary['header']['school'] ?? [] );
        $counts = (array) $summary['counts'];
        $with   = ( $summary['header']['credentials'] ?? '' ) === \EduCBTPro\Backup\Format::CREDENTIALS_HASHES;

        return [
            'school_name'  => (string) ( $school['school_name'] ?? '' ),
            'made_at'      => (string) ( $summary['header']['created_at'] ?? '' ),
            'passwords'    => $with,
            'students'     => (int) ( $counts['students'] ?? 0 ),
            'staff'        => (int) ( $counts['staff'] ?? 0 ),
            'classes'      => (int) ( $counts['classes'] ?? 0 ),
            'questions'    => (int) ( $counts['questions'] ?? 0 ),
            'scores'       => (int) ( $counts['assessment_scores'] ?? 0 ),
            'accounts'     => (int) $summary['wp_users'],
            'photos'       => (int) $summary['files'],
            'records'      => (int) array_sum( $counts ),
        ];
    }

    /**
     * Add the school. Only ever adds. The temporary file is removed whether this works or not.
     *
     * @return array<string,mixed> what was added
     * @throws FormatError
     */
    public static function run( string $id, string $name = '' ): array {
        global $wpdb;

        $up = new ChunkedUpload( self::temp_dir() );
        self::must_own( $up, $id );

        try {
            $path = $up->finish( $id );
            Reader::verify( $path );   // checked again: the file could have changed between the two steps

            $restorer  = new Restorer( $wpdb );
            $school_id = $restorer->restore( $path, $name );
            $report    = $restorer->report();
        } finally {
            $up->discard( $id );
        }

        self::record( $school_id, $report );

        return [ 'school_id' => $school_id, 'report' => $report ];
    }

    /** Seconds one step may work. Kept well under the shortest limit hosts commonly set (30). */
    public const STEP_SECONDS = 8.0;

    /** Undo restores that were started and abandoned. Runs when someone opens the screen or begins a restore, never in the background. */
    public static function sweep_abandoned( string $keep = '' ): array {
        global $wpdb;

        $up = new ChunkedUpload( self::temp_dir() );

        return RestoreSweeper::sweep( $wpdb, static function ( string $upload ) use ( $up ): void {
            delete_transient( self::state_key( $upload ) );
            delete_transient( 'educbt_rs_lock_' . $upload );
            $up->discard( $upload );
        }, $keep );
    }

    /** @return string the transient that holds a running restore's state; only the server ever writes it */
    private static function state_key( string $id ): string {
        return 'educbt_rs_' . $id;
    }

    /**
     * Start a restore that runs in steps. The saved state lives on the server, never in the browser, so a person cannot hand
     * a step a state they made up.
     *
     * @return array<string,mixed> progress
     * @throws FormatError
     */
    public static function begin( string $id, string $name = '' ): array {
        global $wpdb;

        $up = new ChunkedUpload( self::temp_dir() );
        self::must_own( $up, $id );

        if ( get_transient( self::state_key( $id ) ) ) {
            throw new FormatError( 'This restore has already started.' );
        }

        self::sweep_abandoned();

        $path  = $up->finish( $id );
        $count = Reader::verify( $path );   // checked again: the file could have changed between the two steps
        $state = ( new Restorer( $wpdb ) )->begin( $path, $name );
        RestoreSweeper::touch( (string) $state['job'], $id );   // listed BEFORE anything is made, so even a request killed at once can be found

        $state['user']  = get_current_user_id();
        $state['total'] = (int) array_sum( $count['counts'] ?? [] );
        set_transient( self::state_key( $id ), $state, DAY_IN_SECONDS );

        return self::progress( $state );
    }

    /**
     * Do one step of a running restore. On any failure everything is removed (by the Restorer), the upload is discarded, and
     * a plain-words error comes back.
     *
     * @return array<string,mixed> progress, plus the report once the phase is 'done'
     * @throws FormatError
     */
    public static function step( string $id ): array {
        global $wpdb;

        $up = new ChunkedUpload( self::temp_dir() );
        self::must_own( $up, $id );

        $state = get_transient( self::state_key( $id ) );

        if ( ! is_array( $state ) || (int) ( $state['user'] ?? 0 ) !== get_current_user_id() ) {
            throw new FormatError( 'That restore was not found. Start it again.' );
        }

        // One step at a time: a second tab, or a retry after a slow reply, must not run the same step twice.
        $lock = 'educbt_rs_lock_' . $id;

        if ( get_transient( $lock ) ) {
            throw new FormatError( 'busy' );
        }

        set_transient( $lock, 1, 90 );

        try {
            $path    = $up->finish( $id );
            $restore = new Restorer( $wpdb );

            // Never set by the screen. Lets a test make a small school take many steps, so a restore that is still running can be inspected.
            $restore->max_records_per_step = max( 0, (int) apply_filters( 'educbt_restore_max_records_per_step', 0 ) );

            try {
                $state = $restore->step( $path, $state, self::STEP_SECONDS );
            } catch ( \Throwable $e ) {
                // The Restorer has already removed what it made. Take the upload and the saved state away too.
                RestoreSweeper::forget( (string) ( $state['job'] ?? '' ) );
                delete_transient( self::state_key( $id ) );
                $up->discard( $id );

                throw $e instanceof FormatError ? $e : new FormatError( 'Something went wrong on the server, and nothing was changed. Try again.' );
            }

            if ( $state['phase'] === 'done' ) {
                RestoreSweeper::forget( (string) $state['job'] );
                delete_transient( self::state_key( $id ) );
                $up->discard( $id );
                self::record( (int) $state['school'], (array) $state['report'] );

                return array_merge( self::progress( $state ), [ 'school_id' => (int) $state['school'], 'report' => $state['report'] ] );
            }

            set_transient( self::state_key( $id ), $state, DAY_IN_SECONDS );
            RestoreSweeper::touch( (string) $state['job'], $id );

            return self::progress( $state );
        } finally {
            delete_transient( $lock );
        }
    }

    /** What the screen needs to draw a progress bar, nothing else. */
    private static function progress( array $state ): array {
        $phase = (string) $state['phase'];
        $label = [ 'people' => 'Preparing accounts', 'school' => 'Creating the school', 'rows' => 'Adding records', 'finish' => 'Finishing', 'done' => 'Done' ][ $phase ] ?? 'Working';

        return [ 'phase' => $phase, 'label' => $label, 'rows' => (int) ( $state['report']['tables'] ? array_sum( $state['report']['tables'] ) : 0 ), 'total' => (int) ( $state['total'] ?? 0 ) ];
    }

    public static function cancel( string $id ): void {
        global $wpdb;

        $up = new ChunkedUpload( self::temp_dir() );

        if ( ! $up->belongs_to( $id, get_current_user_id() ) ) {
            return;
        }

        $state = get_transient( self::state_key( $id ) );

        if ( is_array( $state ) && (int) ( $state['user'] ?? 0 ) === get_current_user_id() ) {
            ( new Restorer( $wpdb ) )->abort( $state );   // removes the half-made school, its accounts and photos
            RestoreSweeper::forget( (string) ( $state['job'] ?? '' ) );
            delete_transient( self::state_key( $id ) );
        }

        $up->discard( $id );
    }

    /** One person cannot read, check or restore another person's upload. */
    private static function must_own( ChunkedUpload $up, string $id ): void {
        if ( ! $up->belongs_to( $id, get_current_user_id() ) ) {
            throw new FormatError( 'That upload was not found. Start it again.' );
        }
    }

    private static function temp_dir(): string {
        $uploads = wp_upload_dir();
        $dir     = trailingslashit( (string) $uploads['basedir'] ) . 'educbt-private/restore-tmp';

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

    /** One line in the NEW school's activity log: who added it, from what. */
    public static function record( int $school_id, array $report ): void {
        try {
            ( new AuditLogService() )->create_log( $school_id, [
                'user_id'     => get_current_user_id(),
                'action'      => 'school_restored_from_backup',
                'object_type' => 'school_backup',
                'object_id'   => $school_id,
                'new_value'   => [
                    'accounts'  => (int) ( $report['users']['created'] ?? 0 ),
                    'passwords' => (int) ( $report['users']['with_password'] ?? 0 ) > 0 ? 'kept' : 'not kept',
                    'photos'    => (int) ( $report['files']['saved'] ?? 0 ),
                ],
                'ip_address'  => sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ),
                'device'      => sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ),
            ] );
        } catch ( \Throwable $e ) {
            // The school is already added. A log failure must not make that look like a failure.
        }
    }

    // ── the AJAX doors: gate, token, then the step ──

    private function gate(): void {
        if ( ! SchoolBackupController::can_download() ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'educbt-pro' ) ], 403 );
        }

        if ( ! check_ajax_referer( self::NONCE, '_wpnonce', false ) ) {
            wp_send_json_error( [ 'message' => __( 'This page has expired. Reload it and try again.', 'educbt-pro' ) ], 403 );
        }
    }

    /** Run a step; a plain-words failure for the person, never a stack trace. */
    private function answer( callable $step ): void {
        try {
            wp_send_json_success( $step() );
        } catch ( FormatError $e ) {
            wp_send_json_error( [ 'message' => $e->getMessage() ] );
        } catch ( \Throwable $e ) {
            wp_send_json_error( [ 'message' => __( 'Something went wrong on the server, and nothing was changed. Try again.', 'educbt-pro' ) ] );
        }
    }

    public function ajax_start(): void {
        $this->gate();
        $this->answer( fn () => [ 'id' => self::start( absint( $_POST['size'] ?? 0 ) ) ] );
    }

    public function ajax_piece(): void {
        $this->gate();
        $this->answer( function () {
            $file = $_FILES['piece'] ?? null;

            if ( ! is_array( $file ) || ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
                throw new FormatError( 'A piece of the file did not arrive. Try again.' );
            }

            return self::piece( sanitize_key( (string) ( $_POST['id'] ?? '' ) ), absint( $_POST['index'] ?? 0 ), (string) file_get_contents( (string) $file['tmp_name'] ) );
        } );
    }

    public function ajax_check(): void {
        $this->gate();
        $this->answer( fn () => self::check( sanitize_key( (string) ( $_POST['id'] ?? '' ) ) ) );
    }

    public function ajax_run(): void {
        $this->gate();
        $this->answer( fn () => self::run( sanitize_key( (string) ( $_POST['id'] ?? '' ) ), sanitize_text_field( wp_unslash( (string) ( $_POST['name'] ?? '' ) ) ) ) );
    }

    public function ajax_begin(): void {
        $this->gate();
        $this->answer( fn () => self::begin( sanitize_key( (string) ( $_POST['id'] ?? '' ) ), sanitize_text_field( wp_unslash( (string) ( $_POST['name'] ?? '' ) ) ) ) );
    }

    public function ajax_step(): void {
        $this->gate();
        $this->answer( fn () => self::step( sanitize_key( (string) ( $_POST['id'] ?? '' ) ) ) );
    }

    public function ajax_cancel(): void {
        $this->gate();
        $this->answer( function () {
            self::cancel( sanitize_key( (string) ( $_POST['id'] ?? '' ) ) );

            return [ 'cancelled' => true ];
        } );
    }

    // ── the page ──

    public function render_page(): void {
        if ( ! SchoolBackupController::can_download() ) {
            wp_die( esc_html__( 'Permission denied.', 'educbt-pro' ), '', [ 'response' => 403 ] );
        }

        self::sweep_abandoned();   // only after the permission check: a restore someone walked away from is undone when the screen is next opened

        $piece = 1024 * 1024;   // 1 MB: under the 2 MB many hosts allow
        $max   = (int) min( wp_max_upload_size(), $piece );
        ?>
        <div class="wrap" id="educbt-restore" data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>" data-piece="<?php echo esc_attr( (string) min( $piece, max( 65536, $max ) ) ); ?>" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
            <h1><?php esc_html_e( 'Restore a school', 'educbt-pro' ); ?></h1>
            <p class="description" style="max-width:720px">
                <?php esc_html_e( 'Add a school from a backup file made by EduCBT. The school is added as a new one. No school, person or result already on this site is changed or removed.', 'educbt-pro' ); ?>
            </p>

            <div id="er-step-pick" style="max-width:760px;margin-top:16px;padding:14px;background:#fff;border:1px solid #c3c4c7;border-radius:4px">
                <p style="margin:0 0 8px"><strong><?php esc_html_e( 'Choose the backup file (.gz)', 'educbt-pro' ); ?></strong></p>
                <input type="file" id="er-file" accept=".gz,application/gzip,application/x-gzip">
                <p class="description" style="margin:8px 0 0"><?php esc_html_e( 'Large files are sent in small pieces, so this works even where the host limits uploads to a few megabytes. Keep this page open until it finishes.', 'educbt-pro' ); ?></p>
            </div>

            <div id="er-progress" hidden style="max-width:760px;margin-top:16px">
                <p id="er-status" style="margin:0 0 6px" aria-live="polite"></p>
                <progress id="er-bar" max="100" value="0" style="width:100%"></progress>
                <p><button type="button" class="button" id="er-stop" hidden><?php esc_html_e( 'Stop and remove what was added', 'educbt-pro' ); ?></button></p>
            </div>

            <div id="er-review" hidden style="max-width:760px;margin-top:16px;padding:14px;background:#fff;border:1px solid #c3c4c7;border-radius:4px">
                <h2 style="margin-top:0"><?php esc_html_e( 'This file contains', 'educbt-pro' ); ?></h2>
                <table class="widefat striped" id="er-facts" style="max-width:520px"><tbody></tbody></table>
                <p id="er-pw" class="description" style="margin:10px 0 0"></p>
                <p style="margin:14px 0 4px"><label for="er-name"><strong><?php esc_html_e( 'Name for the restored school', 'educbt-pro' ); ?></strong></label></p>
                <input type="text" id="er-name" class="regular-text" maxlength="150">
                <p class="description" style="margin:4px 0 0"><?php esc_html_e( 'It gets its own school code and web address. Change the name if a school with this name already exists.', 'educbt-pro' ); ?></p>
                <p style="margin-top:16px">
                    <button type="button" class="button button-primary" id="er-run"><?php esc_html_e( 'Restore this school', 'educbt-pro' ); ?></button>
                    <button type="button" class="button" id="er-cancel"><?php esc_html_e( 'Cancel', 'educbt-pro' ); ?></button>
                </p>
            </div>

            <div id="er-done" hidden style="max-width:760px;margin-top:16px"></div>
            <div id="er-error" hidden class="notice notice-error inline" style="max-width:760px"><p></p></div>
        </div>
        <?php
        $this->print_script();
    }

    /** The page's script: small, no libraries. Text is put in with textContent, never as HTML. */
    private function print_script(): void {
        $t = [
            'sending'  => __( 'Sending the file', 'educbt-pro' ),
            'checking' => __( 'Checking the whole file. Nothing is being added yet.', 'educbt-pro' ),
            'adding'   => __( 'Adding the school. This can take a few minutes for a large school. Keep this page open.', 'educbt-pro' ),
            'working'  => __( 'Working', 'educbt-pro' ),
            'records'  => __( 'records added', 'educbt-pro' ),
            'stop'     => __( 'Stop and remove what was added', 'educbt-pro' ),
            'stopped'  => __( 'Stopped. Everything that had been added was removed.', 'educbt-pro' ),
            'retrying' => __( 'The connection is slow. Trying again...', 'educbt-pro' ),
            'lost'     => __( 'The connection was lost. Nothing was added. Reload the page and start again.', 'educbt-pro' ),
            'name'     => __( 'A school name is needed (at least 3 letters).', 'educbt-pro' ),
            'facts'    => [
                'school_name' => __( 'School', 'educbt-pro' ),
                'made_at'     => __( 'Backup made', 'educbt-pro' ),
                'students'    => __( 'Students', 'educbt-pro' ),
                'staff'       => __( 'Staff', 'educbt-pro' ),
                'classes'     => __( 'Classes', 'educbt-pro' ),
                'questions'   => __( 'Questions', 'educbt-pro' ),
                'scores'      => __( 'Scores', 'educbt-pro' ),
                'accounts'    => __( 'Sign-in accounts', 'educbt-pro' ),
                'photos'      => __( 'Photos', 'educbt-pro' ),
            ],
            'pw_yes'   => __( 'This file holds scrambled passwords. People will sign in with the passwords they already have.', 'educbt-pro' ),
            'pw_no'    => __( 'This file holds no passwords. Each person will be asked to choose a password the first time they sign in.', 'educbt-pro' ),
            'ok'       => __( 'The school was added.', 'educbt-pro' ),
            'code'     => __( 'School code', 'educbt-pro' ),
            'notes'    => __( 'Worth knowing', 'educbt-pro' ),
            'renamed'  => __( 'Sign-in names that were already taken on this site, so a number was added:', 'educbt-pro' ),
            'renum'    => __( 'Numbers that were already taken, so a number was added:', 'educbt-pro' ),
        ];
        ?>
        <script>
        (function () {
            var T = <?php echo wp_json_encode( $t ); ?>;
            var root = document.getElementById('educbt-restore');
            var $ = function (id) { return document.getElementById(id); };
            var nonce = root.dataset.nonce, ajax = root.dataset.ajax, PIECE = parseInt(root.dataset.piece, 10) || 1048576;
            var upId = '';

            function fail(msg) {
                var box = $('er-error'); box.querySelector('p').textContent = msg; box.hidden = false;
                $('er-progress').hidden = true; $('er-review').hidden = true; $('er-step-pick').hidden = false; $('er-file').value = '';
            }
            function call(action, fields, blob) {
                var f = new FormData(); f.append('action', action); f.append('_wpnonce', nonce);
                Object.keys(fields || {}).forEach(function (k) { f.append(k, fields[k]); });
                if (blob) { f.append('piece', blob, 'piece.bin'); }
                return fetch(ajax, { method: 'POST', body: f, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (j) { if (!j || !j.success) { throw new Error((j && j.data && j.data.message) || T.lost); } return j.data; });
            }
            function status(text, pct) { $('er-progress').hidden = false; $('er-status').textContent = text; if (pct !== undefined) { $('er-bar').value = pct; } }

            $('er-file').addEventListener('change', function () {
                var file = this.files[0]; if (!file) { return; }
                $('er-error').hidden = true; $('er-step-pick').hidden = true; status(T.sending + ' 0%', 0);
                call('educbt_restore_start', { size: file.size }).then(function (d) {
                    upId = d.id; var i = 0, sent = 0;
                    function next() {
                        if (sent >= file.size) { return Promise.resolve(); }
                        var end = Math.min(sent + PIECE, file.size), blob = file.slice(sent, end);
                        return call('educbt_restore_piece', { id: upId, index: i }, blob).then(function () {
                            sent = end; i++; status(T.sending + ' ' + Math.round(sent / file.size * 100) + '%', sent / file.size * 100); return next();
                        });
                    }
                    return next();
                }).then(function () { status(T.checking); $('er-bar').removeAttribute('value'); return call('educbt_restore_check', { id: upId }); })
                .then(function (s) {
                    var body = $('er-facts').querySelector('tbody'); body.textContent = '';
                    Object.keys(T.facts).forEach(function (k) {
                        var tr = document.createElement('tr'), a = document.createElement('td'), b = document.createElement('td');
                        a.textContent = T.facts[k]; b.textContent = String(s[k]); tr.appendChild(a); tr.appendChild(b); body.appendChild(tr);
                    });
                    $('er-pw').textContent = s.passwords ? T.pw_yes : T.pw_no; $('er-name').value = s.school_name;
                    $('er-progress').hidden = true; $('er-review').hidden = false;
                }).catch(function (e) { fail(e.message); });
            });

            $('er-cancel').addEventListener('click', function () {
                call('educbt_restore_cancel', { id: upId }).catch(function () {}).then(function () { upId = ''; $('er-review').hidden = true; $('er-step-pick').hidden = false; $('er-file').value = ''; });
            });

            $('er-run').addEventListener('click', function () {
                var name = $('er-name').value.trim(); if (name.length < 3) { fail(T.name); $('er-review').hidden = false; $('er-step-pick').hidden = true; return; }
                $('er-review').hidden = true; $('er-error').hidden = true; status(T.adding); $('er-bar').removeAttribute('value');
                var stopped = false, tries = 0, runId = upId;
                $('er-stop').hidden = false;
                function pause(ms) { return new Promise(function (ok) { setTimeout(ok, ms); }); }
                function loop() {
                    if (stopped) { return Promise.reject(new Error('stopped')); }
                    return call('educbt_restore_step', { id: runId }).then(function (d) {
                        tries = 0;
                        var pct = d.total > 0 ? Math.min(99, Math.round(100 * d.rows / d.total)) : undefined;
                        status(d.label + (d.rows ? ' (' + d.rows.toLocaleString() + ' ' + T.records + ')' : ''), d.phase === 'done' ? 100 : pct);
                        return d.phase === 'done' ? d : loop();
                    }, function (e) {
                        // 'busy' = the last step is still finishing; a network blip: wait and ask for the SAME step again (safe, the server holds the state)
                        var retry = (e.message === 'busy' || e.message === T.lost) && tries++ < 6;
                        if (!retry) { throw e; }
                        status(T.retrying); return pause(2000 * tries).then(loop);
                    });
                }
                $('er-stop').onclick = function () {
                    stopped = true; $('er-stop').disabled = true;
                    call('educbt_restore_cancel', { id: runId }).catch(function () {}).then(function () { $('er-progress').hidden = true; $('er-stop').hidden = true; $('er-stop').disabled = false; var b = $('er-done'); b.hidden = false; b.textContent = T.stopped; upId = ''; });
                };
                call('educbt_restore_begin', { id: runId, name: name }).then(loop).then(function (d) {
                    $('er-stop').hidden = true;
                    var r = d.report, box = $('er-done'); box.textContent = ''; box.hidden = false; $('er-progress').hidden = true;
                    var p = document.createElement('div'); p.className = 'notice notice-success inline'; var pp = document.createElement('p');
                    var strong = document.createElement('strong'); strong.textContent = T.ok; pp.appendChild(strong); pp.appendChild(document.createTextNode(' ' + T.code + ': ' + r.school_code)); p.appendChild(pp); box.appendChild(p);
                    function list(title, items) { if (!items.length) { return; } var h = document.createElement('p'); h.textContent = title; h.style.marginBottom = '2px'; box.appendChild(h); var ul = document.createElement('ul'); ul.style.listStyle = 'disc'; ul.style.marginLeft = '22px'; items.forEach(function (x) { var li = document.createElement('li'); li.textContent = x; ul.appendChild(li); }); box.appendChild(ul); }
                    list(T.notes, r.notes || []);
                    list(T.renamed, Object.keys(r.users.renamed || {}).map(function (k) { return k + ' \u2192 ' + r.users.renamed[k]; }));
                    var rn = []; Object.keys(r.renumbered || {}).forEach(function (c) { Object.keys(r.renumbered[c]).forEach(function (k) { rn.push(k + ' \u2192 ' + r.renumbered[c][k]); }); }); list(T.renum, rn);
                    upId = '';
                }).catch(function (e) { $('er-stop').hidden = true; if (e.message !== 'stopped') { fail(e.message); } });
            });
        })();
        </script>
        <?php
    }
}
