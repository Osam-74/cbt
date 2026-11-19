<?php
/**
 * Clears away restores that were started and never finished (the browser was closed, the host killed a request, the person
 * walked away). It needs no scheduler: it runs when an administrator opens the Backup or Restore screen and when a new restore
 * begins, which is exactly when a leftover would matter.
 *
 * Every running restore is listed in one option, with the time of its last activity. A job that has been quiet for STALE_SECONDS
 * is undone through Restorer::recover(), which finds what it made by the job id (accounts and photos carry it, the school is
 * found by the code written down before it was made). A job that is still being worked on is never touched, because each step
 * refreshes its time.
 */

namespace EduCBTPro\Backup;

defined( 'ABSPATH' ) || exit;

final class RestoreSweeper {

    public const OPTION = 'educbt_restore_jobs';

    /** Quiet for this long means abandoned. A step is about 8 seconds, so an hour is far beyond any slow connection. */
    public const STALE_SECONDS = HOUR_IN_SECONDS;

    /** Note that a restore is running (or still is). Called when it begins and after every step. */
    public static function touch( string $job, string $upload_id = '' ): void {
        if ( ! preg_match( '/^[a-f0-9]{16}$/', $job ) ) {
            return;
        }

        $jobs         = self::all();
        $jobs[ $job ] = [ 'at' => time(), 'upload' => $upload_id !== '' ? $upload_id : ( $jobs[ $job ]['upload'] ?? '' ) ];
        update_option( self::OPTION, $jobs, false );
    }

    /** A restore that finished or was stopped: nothing left to watch. */
    public static function forget( string $job ): void {
        $jobs = self::all();

        if ( isset( $jobs[ $job ] ) ) {
            unset( $jobs[ $job ] );
            update_option( self::OPTION, $jobs, false );
        }
    }

    /**
     * Undo every restore that has been quiet too long.
     *
     * @param string $keep a job to leave alone even if old (the one being started right now)
     * @return array<string,array{accounts:int,files:int,school:int}> what was removed, by job
     */
    public static function sweep( \wpdb $db, ?callable $discard_upload = null, string $keep = '', ?int $now = null ): array {
        $now     = $now ?? time();
        $removed = [];

        foreach ( self::all() as $job => $info ) {
            if ( $job === $keep || ( (int) ( $info['at'] ?? 0 ) ) > $now - self::STALE_SECONDS ) {
                continue;
            }

            $removed[ $job ] = ( new Restorer( $db ) )->recover( (string) $job );

            if ( $discard_upload && ! empty( $info['upload'] ) ) {
                $discard_upload( (string) $info['upload'] );
            }

            self::forget( (string) $job );
        }

        return $removed;
    }

    /** @return array<string,array{at:int,upload:string}> */
    private static function all(): array {
        $jobs = get_option( self::OPTION, [] );

        return is_array( $jobs ) ? $jobs : [];
    }
}
