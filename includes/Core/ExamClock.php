<?php

namespace EduCBTPro\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * PHASE 0 SECURITY FIX — server-authoritative exam timing.
 *
 * The previous implementation accepted `timer_seconds_remaining` from the browser
 * and treated it as the authority for session expiry. A student could post 3600
 * every few seconds and sit an unlimited exam.
 *
 * THERE ARE TWO INDEPENDENT CLOCKS, and this class is the one place that combines them.
 *
 *   PAPER CLOCK   - when the paper opens (scheduled_at) and when it closes (closes_at). Nothing about any student's own
 *                   duration enters it. A paper opened for a six-hour window stays available for six hours.
 *   STUDENT CLOCK - how long one student gets once THEY start: started_at + duration_seconds + extension_seconds.
 *
 * A student's effective deadline is the EARLIER of the two:
 *
 *     deadline  = MIN( started_at + duration + extension , paper closing time )
 *     remaining = deadline - now
 *
 * so a student who starts late is stopped when the paper closes, not later, and nobody is ever given more time than the
 * paper's window allows. The paper closing time is closes_at when set; when it is not set see paper_closes_at().
 *
 * The client countdown is cosmetic. The stored `timer_seconds_remaining` column is
 * retained only as a denormalised cache for reporting; it is written by the server
 * and never read as an authority.
 */
class ExamClock {

    /** Grace period (seconds) allowed for a submit request in flight at expiry. */
    public const SUBMIT_GRACE_SECONDS = 15;

    /**
     * UTC timestamp for "now", independent of display timezone.
     */
    public function now(): int {
        return function_exists( 'current_time' ) ? (int) current_time( 'timestamp', true ) : time();
    }

    /**
     * Convert a stored MySQL datetime to a UTC timestamp.
     *
     * All datetimes in this system are stored as UTC via current_time('mysql', true)
     * or gmdate(). The previous implementation called get_gmt_from_date() which
     * treated the already-UTC value as site-local time and subtracted the timezone
     * offset — inflating elapsed_seconds by the offset (e.g., +3600s for UTC+1).
     * That caused short CA tests to expire immediately on start.
     */
    public function to_timestamp( ?string $mysql_datetime ): ?int {
        if ( $mysql_datetime === null || trim( $mysql_datetime ) === '' || $mysql_datetime === '0000-00-00 00:00:00' ) {
            return null;
        }

        $ts = strtotime( $mysql_datetime . ' UTC' );
        return $ts === false ? null : $ts;
    }

    /**
     * Total allowed seconds for an attempt, including any authorised extension.
     */
    public function allowed_seconds( array $attempt, array $exam ): int {
        $duration = 0;

        if ( isset( $exam['duration_seconds'] ) && (int) $exam['duration_seconds'] > 0 ) {
            $duration = (int) $exam['duration_seconds'];
        } elseif ( isset( $exam['duration_minutes'] ) ) {
            $duration = (int) $exam['duration_minutes'] * 60;
        }

        $extension = isset( $attempt['extension_seconds'] ) ? max( 0, (int) $attempt['extension_seconds'] ) : 0;

        return max( 0, $duration + $extension );
    }

    /**
     * THE PAPER CLOCK: the UTC timestamp at which the paper stops being available, or null when the row carries no
     * paper window at all (the legacy v1 exam rows, which have no scheduled_at / closes_at, are therefore untouched).
     *
     *   closes_at set      -> exactly that moment.
     *   closes_at not set  -> the END OF THE SCHEDULED DAY (the last second of the exam date in the school's timezone).
     *
     * The blank case is deliberately NOT derived from duration_seconds. That would make the paper's availability depend on
     * one student's allowance and close a paper meant for a whole day after the first sitting. The end of the scheduled day
     * depends only on the timetable, is the same for every student, and cannot leave a paper open for days. Staff see this
     * time on the timetable, and setting "Closes at" always overrides it.
     *
     * Practice and CA papers (is_practice) have their own rule, a paper that stays open while published, so they return
     * their closes_at when set and null otherwise, which leaves a student's own timer as their only limit, as before.
     */
    public function paper_closes_at( array $paper ): ?int {
        $closes = $this->to_timestamp( isset( $paper['closes_at'] ) ? (string) $paper['closes_at'] : null );
        if ( $closes !== null ) {
            return $closes;
        }

        if ( ! array_key_exists( 'scheduled_at', $paper ) || ! empty( $paper['is_practice'] ) ) {
            return null;
        }

        $opens = $this->to_timestamp( (string) $paper['scheduled_at'] );
        if ( $opens === null ) {
            return null;
        }

        return $this->end_of_scheduled_day( $opens );
    }

    /**
     * The last second of the calendar day (school timezone) that contains $utc_ts, as a UTC timestamp.
     */
    public function end_of_scheduled_day( int $utc_ts ): int {
        $tz  = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
        $day = ( new \DateTimeImmutable( '@' . $utc_ts ) )->setTimezone( $tz );

        return $day->setTime( 23, 59, 59 )->getTimestamp();
    }

    /**
     * THE PAPER OPENING: the UTC timestamp at which the paper becomes available, or null when the row has none.
     */
    public function paper_opens_at( array $paper ): ?int {
        return $this->to_timestamp( isset( $paper['scheduled_at'] ) ? (string) $paper['scheduled_at'] : null );
    }

    // ── PAPER LIFECYCLE ─────────────────────────────────────────────────────────────────────────────────────────────────
    //
    // A paper is in exactly one of four states, DERIVED from two things that already exist and are authoritative: the stored
    // publication status and the paper clock (opens / closes). Nothing new is stored, so no historical row is rewritten.
    //
    //   UNPUBLISHED  Not released to students. Stored draft/scheduled (composed but not published), or a paper that was
    //                withdrawn by hand: stored 'closed' while its closing time has NOT yet arrived.
    //   SCHEDULED    Published, and its opening time has not arrived.
    //   LIVE         Published (or ended-but-not-yet-swept), opening time reached, closing time not yet reached.
    //   CLOSED       The closing time has passed. Whether the stored status still reads 'published' (the sweeper has not run
    //                yet) or has become 'closed' makes no difference: both are Closed.
    //
    // Why a stored 'closed' with a FUTURE closing time means "withdrawn": the automatic closers only ever write 'closed' once
    // the closing time has passed, so a 'closed' paper that still has time left can only have been unpublished by a person.
    // A paper withdrawn AFTER its closing time is simply Closed, which is correct because it could never be live again.
    public const STATE_UNPUBLISHED = 'unpublished';
    public const STATE_SCHEDULED   = 'scheduled';
    public const STATE_LIVE        = 'live';
    public const STATE_CLOSED      = 'closed';

    /**
     * The lifecycle state of a paper row (an exam_papers row, with at least status; scheduled_at/closes_at/is_practice when present).
     *
     * @param int|null $now UTC timestamp to evaluate at; defaults to the server clock.
     */
    public function lifecycle( array $paper, ?int $now = null ): string {
        $now    = $now ?? $this->now();
        $status = (string) ( $paper['status'] ?? '' );

        // Legacy v1 value: a paper already sat. It is a finished examination, never a withdrawn one.
        if ( $status === 'completed' ) {
            return self::STATE_CLOSED;
        }

        $opens  = $this->paper_opens_at( $paper );
        $closes = $this->paper_closes_at( $paper );
        $ended  = $closes !== null && $now >= $closes;

        if ( $status === 'closed' ) {
            // Stored closed. Naturally ended if the closing time has come; otherwise a person withdrew it. (A practice paper
            // with no closing time can only have been closed by a person: its automatic closer needs a closes_at.)
            return $ended ? self::STATE_CLOSED : self::STATE_UNPUBLISHED;
        }

        if ( $status !== 'published' ) {
            return self::STATE_UNPUBLISHED;
        }

        if ( $ended ) {
            return self::STATE_CLOSED;
        }

        if ( $opens !== null && $now < $opens ) {
            return self::STATE_SCHEDULED;
        }

        return self::STATE_LIVE;
    }

    /**
     * THE EFFECTIVE DEADLINE for one attempt: the earlier of the student's own timer and the paper's closing time.
     * Returns null when there is no student timer to run (no start time).
     */
    public function effective_deadline( array $attempt, array $exam ): ?int {
        $started = $this->to_timestamp( $attempt['time_started'] ?? null );
        if ( $started === null ) {
            return null;
        }

        $own   = $started + $this->allowed_seconds( $attempt, $exam );
        $paper = $this->paper_closes_at( $exam );

        return $paper === null ? $own : min( $own, $paper );
    }

    /**
     * Seconds elapsed since the attempt began, per the server clock.
     */
    public function elapsed_seconds( array $attempt ): int {
        $started = $this->to_timestamp( $attempt['time_started'] ?? null );
        if ( $started === null ) {
            return 0;
        }

        return max( 0, $this->now() - $started );
    }

    /**
     * THE authoritative remaining-seconds value. Never trust any client input here.
     */
    public function remaining_seconds( array $attempt, array $exam ): int {
        $allowed = $this->allowed_seconds( $attempt, $exam );
        if ( $allowed <= 0 ) {
            return 0;
        }

        $deadline = $this->effective_deadline( $attempt, $exam );
        if ( $deadline === null ) {
            return max( 0, $allowed - $this->elapsed_seconds( $attempt ) );
        }

        return max( 0, $deadline - $this->now() );
    }

    /**
     * Has the attempt's window closed on the server clock?
     */
    public function has_expired( array $attempt, array $exam ): bool {
        return $this->remaining_seconds( $attempt, $exam ) <= 0;
    }

    /**
     * Whether a submission arriving now should still be accepted.
     * A short grace window absorbs requests already in flight at the moment of expiry.
     */
    public function accepts_submission( array $attempt, array $exam ): bool {
        $allowed = $this->allowed_seconds( $attempt, $exam );
        if ( $allowed <= 0 ) {
            return false;
        }

        $deadline = $this->effective_deadline( $attempt, $exam );
        if ( $deadline === null ) {
            return $this->elapsed_seconds( $attempt ) <= ( $allowed + self::SUBMIT_GRACE_SECONDS );
        }

        return $this->now() <= ( $deadline + self::SUBMIT_GRACE_SECONDS );
    }

    /**
     * Wall-clock UTC timestamp at which the attempt expires.
     */
    public function expires_at( array $attempt, array $exam ): ?int {
        return $this->effective_deadline( $attempt, $exam );
    }

    /**
     * Payload handed to the browser so it can render a countdown and resync after a
     * refresh or network drop. `server_time` lets the client correct for clock skew.
     */
    public function client_payload( array $attempt, array $exam ): array {
        return [
            'remaining_seconds' => $this->remaining_seconds( $attempt, $exam ),
            'allowed_seconds'   => $this->allowed_seconds( $attempt, $exam ),
            'server_time'       => $this->now(),
            'expires_at'        => $this->expires_at( $attempt, $exam ),
            'expired'           => $this->has_expired( $attempt, $exam ),
        ];
    }
}
