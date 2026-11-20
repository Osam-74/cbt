<?php

namespace EduCBTPro\Services;

use EduCBTPro\Core\Capabilities;
use EduCBTPro\Core\Gate;
use EduCBTPro\Core\Schema;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Academic calendar.
 *
 * Only events that PEOPLE create live in calendar_events. Terms and examinations are
 * never copied: they are read from terms / exam_series / exam_papers at the moment the
 * calendar is shown, so an exam that moves is already moved on the calendar and the two
 * can never disagree.
 *
 * Dates are plain calendar dates (Y-m-d) and local times (H:i:s). Nothing here converts
 * through the server's timezone, so an all-day event cannot drift by a day.
 *
 * Repeats are a rule (daily, weekly, monthly, yearly + interval + end date), expanded
 * when read. Editing the rule edits every future occurrence; no rows fall out of step.
 */
class CalendarService {

    public const CATEGORIES = [
        'academic'       => 'Academic',
        'examination'    => 'Examination',
        'school_event'   => 'School event',
        'public_holiday' => 'Public holiday',
        'school_holiday' => 'School holiday',
        'administrative' => 'Administrative',
        'deadline'       => 'Deadline',
        'ceremonial'     => 'Ceremonial',
        'mid_term_break' => 'Mid-term break',
        'non_instructional' => 'Other non-instructional day',
    ];

    /** Categories an administrator can lay over a date to change what that day is. Anything else is an ordinary event. */
    public const OVERRIDES = [ 'public_holiday', 'school_holiday', 'mid_term_break', 'school_event', 'non_instructional' ];

    /** The overrides that mean no lessons that day. A special event is an override too, but lessons may still run. */
    public const NON_INSTRUCTIONAL = [ 'public_holiday', 'school_holiday', 'mid_term_break', 'non_instructional' ];

    public const STATUSES  = [ 'draft', 'scheduled', 'completed', 'cancelled' ];
    public const REPEATS   = [ 'none', 'daily', 'weekly', 'monthly', 'yearly' ];
    public const AUDIENCES = [
        'everyone'  => 'Everyone',
        'staff'     => 'All staff',
        'teachers'  => 'Teachers',
        'students'  => 'Students',
        'guardians' => 'Parents and guardians',
        'classes'   => 'Particular classes',
    ];

    /** Hard stop on expansion so a bad rule can never run away. */
    private const MAX_OCCURRENCES = 400;

    // ── Who may manage ───────────────────────────────────────────────

    /**
     * Managing the calendar (terms, exams, holidays, school events) is for the people who run
     * the school's year. Capability-based, not role-named: anyone holding MANAGE_ACADEMIC_YEAR
     * or MANAGE_EXAM_SERIES may manage it, and nobody else may, however senior their title.
     */
    public static function can_manage(): bool {
        return Gate::allows( Capabilities::MANAGE_ACADEMIC_YEAR ) || Gate::allows( Capabilities::MANAGE_EXAM_SERIES );
    }

    // ── Validation (pure) ────────────────────────────────────────────

    /**
     * @param array<string,mixed> $in
     * @return array{ok:bool,errors:array<int,string>,clean:array<string,mixed>}
     */
    public static function validate( array $in ): array {
        $errors = [];
        $clean  = [];

        $title = trim( sanitize_text_field( (string) ( $in['title'] ?? '' ) ) );
        if ( $title === '' ) {
            $errors[] = 'A title is required.';
        }
        if ( mb_strlen( $title ) > 191 ) {
            $errors[] = 'The title is too long (191 characters at most).';
        }
        $clean['title'] = $title;

        $category = (string) ( $in['category'] ?? 'school_event' );
        if ( ! isset( self::CATEGORIES[ $category ] ) ) {
            $errors[]  = 'Choose a valid category.';
            $category = 'school_event';
        }
        $clean['category'] = $category;

        $status = (string) ( $in['status'] ?? 'scheduled' );
        if ( ! in_array( $status, self::STATUSES, true ) ) {
            $errors[] = 'Choose a valid status.';
            $status   = 'scheduled';
        }
        $clean['status'] = $status;

        $starts = self::clean_date( (string) ( $in['starts_on'] ?? '' ) );
        $ends   = self::clean_date( (string) ( $in['ends_on'] ?? '' ) );
        if ( $starts === '' ) {
            $errors[] = 'A valid start date is required.';
        }
        if ( $ends === '' ) {
            $ends = $starts;
        }
        if ( $starts !== '' && $ends !== '' && $ends < $starts ) {
            $errors[] = 'The end date cannot be before the start date.';
        }
        $clean['starts_on'] = $starts;
        $clean['ends_on']   = $ends;

        // An event is all-day unless the form says otherwise. Defaulting the other way made every event
        // saved without the box ticked fail with "needs a start and end time".
        $all_day = ! array_key_exists( 'all_day', $in ) || ! empty( $in['all_day'] );
        $st      = self::clean_time( (string) ( $in['start_time'] ?? '' ) );
        $et      = self::clean_time( (string) ( $in['end_time'] ?? '' ) );
        if ( ! $all_day ) {
            if ( $st === '' || $et === '' ) {
                $errors[] = 'A timed event needs both a start and an end time.';
            } elseif ( $starts !== '' && $starts === $ends && $et <= $st ) {
                $errors[] = 'The end time must be after the start time.';
            }
        } else {
            $st = '';
            $et = '';
        }
        $clean['all_day']    = $all_day ? 1 : 0;
        $clean['start_time'] = $st === '' ? null : $st;
        $clean['end_time']   = $et === '' ? null : $et;

        $clean['description']    = wp_kses_post( (string) ( $in['description'] ?? '' ) );
        $clean['venue']          = mb_substr( sanitize_text_field( (string) ( $in['venue'] ?? '' ) ), 0, 191 );
        $clean['staff_group']    = mb_substr( sanitize_text_field( (string) ( $in['staff_group'] ?? '' ) ), 0, 100 );
        $clean['attachment_url'] = esc_url_raw( (string) ( $in['attachment_url'] ?? '' ) );

        $audience = (string) ( $in['audience'] ?? 'everyone' );
        if ( ! isset( self::AUDIENCES[ $audience ] ) ) {
            $errors[]  = 'Choose who the event is for.';
            $audience = 'everyone';
        }
        $clean['audience'] = $audience;
        $classes           = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $in['class_ids'] ?? [] ) ) ) ) );
        if ( $audience === 'classes' && empty( $classes ) ) {
            $errors[] = 'Choose at least one class.';
        }
        $clean['class_ids'] = $audience === 'classes' ? $classes : [];

        $repeat = (string) ( $in['repeat_rule'] ?? 'none' );
        if ( ! in_array( $repeat, self::REPEATS, true ) ) {
            $errors[] = 'Choose a valid repeat.';
            $repeat   = 'none';
        }
        $every = (int) ( $in['repeat_every'] ?? 1 );
        if ( $every < 1 || $every > 52 ) {
            $errors[] = 'Repeat every must be between 1 and 52.';
            $every    = 1;
        }
        $until = self::clean_date( (string) ( $in['repeat_until'] ?? '' ) );
        if ( $repeat !== 'none' && $until !== '' && $starts !== '' && $until < $starts ) {
            $errors[] = 'A repeat cannot end before the event starts.';
        }
        $clean['repeat_rule']  = $repeat;
        $clean['repeat_every'] = $every;
        $clean['repeat_until'] = ( $repeat === 'none' || $until === '' ) ? null : $until;

        $remind = (int) ( $in['remind_days_before'] ?? 0 );
        if ( $remind < 0 || $remind > 60 ) {
            $errors[] = 'Reminders can be 0 to 60 days ahead.';
            $remind   = 0;
        }
        $clean['remind_days_before'] = $remind;
        $clean['published']          = ! empty( $in['published'] ) ? 1 : 0;

        return [ 'ok' => empty( $errors ), 'errors' => $errors, 'clean' => $clean ];
    }

    public static function clean_date( string $v ): string {
        $v = trim( $v );
        if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m ) ) {
            return '';
        }

        return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $v : '';
    }

    public static function clean_time( string $v ): string {
        $v = trim( $v );
        if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $v, $m ) ) {
            return '';
        }

        return sprintf( '%s:%s:%s', $m[1], $m[2], $m[3] ?? '00' );
    }

    // ── Repeat expansion (pure) ──────────────────────────────────────

    /**
     * The start dates of an event inside [from, to], repeats included.
     *
     * @param array<string,mixed> $e event row (starts_on, ends_on, repeat_rule, repeat_every, repeat_until)
     * @return array<int,array{starts_on:string,ends_on:string}>
     */
    public static function occurrences( array $e, string $from, string $to ): array {
        $start = (string) $e['starts_on'];
        $end   = (string) $e['ends_on'];
        $rule  = (string) ( $e['repeat_rule'] ?? 'none' );
        $every = max( 1, (int) ( $e['repeat_every'] ?? 1 ) );
        $until = (string) ( $e['repeat_until'] ?? '' );

        if ( $start === '' ) {
            return [];
        }

        $span = (int) ( ( strtotime( $end . ' UTC' ) - strtotime( $start . ' UTC' ) ) / 86400 );
        $out  = [];

        if ( $rule === 'none' ) {
            if ( $end >= $from && $start <= $to ) {
                $out[] = [ 'starts_on' => $start, 'ends_on' => $end ];
            }

            return $out;
        }

        $unit = [ 'daily' => 'day', 'weekly' => 'week', 'monthly' => 'month', 'yearly' => 'year' ][ $rule ] ?? 'day';
        $base = new \DateTimeImmutable( $start . ' 00:00:00', new \DateTimeZone( 'UTC' ) );

        for ( $i = 0; $i < self::MAX_OCCURRENCES; $i++ ) {
            // Step from the ORIGINAL date each time. Adding "1 month" repeatedly to Jan 31 would
            // slide to Mar 3 and stay there; counting from the base keeps Jan 31 -> Feb 28 -> Mar 31.
            $n = $i * $every;
            $d = $i === 0 ? $base : self::add_clamped( $base, $unit, $n );
            $s = $d->format( 'Y-m-d' );

            if ( $until !== '' && $s > $until ) {
                break;
            }
            if ( $s > $to ) {
                break;
            }
            $e_date = $d->modify( "+{$span} days" )->format( 'Y-m-d' );
            if ( $e_date >= $from ) {
                $out[] = [ 'starts_on' => $s, 'ends_on' => $e_date ];
            }
        }

        return $out;
    }

    /** Add n units to a date; a month or year that lacks the day clamps to its last day. */
    private static function add_clamped( \DateTimeImmutable $base, string $unit, int $n ): \DateTimeImmutable {
        if ( $unit === 'day' || $unit === 'week' ) {
            return $base->modify( '+' . ( $unit === 'week' ? $n * 7 : $n ) . ' days' );
        }

        $y = (int) $base->format( 'Y' );
        $m = (int) $base->format( 'n' );
        $d = (int) $base->format( 'j' );

        if ( $unit === 'month' ) {
            $total = ( $m - 1 ) + $n;
            $y    += intdiv( $total, 12 );
            $m     = ( $total % 12 ) + 1;
        } else {
            $y += $n;
        }

        $last = (int) ( new \DateTimeImmutable( sprintf( '%04d-%02d-01', $y, $m ), new \DateTimeZone( 'UTC' ) ) )->format( 't' );

        return new \DateTimeImmutable( sprintf( '%04d-%02d-%02d', $y, $m, min( $d, $last ) ), new \DateTimeZone( 'UTC' ) );
    }

    // ── Audience (pure) ──────────────────────────────────────────────

    /**
     * Can a person with these traits see an event? A draft event is never shown to anyone but
     * managers, even inside a published calendar.
     *
     * @param array<string,mixed> $event
     * @param array{manager:bool,staff:bool,teacher:bool,student:bool,guardian:bool,class_ids:array<int,int>} $viewer
     */
    public static function visible_to( array $event, array $viewer, bool $calendar_published ): bool {
        if ( $viewer['manager'] ) {
            return true;
        }
        if ( ! $calendar_published || empty( $event['published'] ) || ( $event['status'] ?? '' ) === 'draft' ) {
            return false;
        }

        switch ( (string) ( $event['audience'] ?? 'everyone' ) ) {
            case 'everyone':
                return true;
            case 'staff':
                return $viewer['staff'];
            case 'teachers':
                return $viewer['teacher'];
            case 'students':
                return $viewer['student'];
            case 'guardians':
                return $viewer['guardian'];
            case 'classes':
                return (bool) array_intersect( array_map( 'intval', (array) ( $event['class_ids'] ?? [] ) ), $viewer['class_ids'] );
        }

        return false;
    }

    // ── Telling people ───────────────────────────────────────────────

    /**
     * Of these viewers, who should be told about this event? Exactly the people who can see it: the same visibility rule as the
     * calendar itself, so a notice and the calendar can never disagree. The person who made the change is never told about it.
     *
     * Pure: no database.
     *
     * @param array<string,mixed>                $event
     * @param array<int,array<string,mixed>>     $viewers  user id => viewer() result
     * @return array<int,int>
     */
    public static function who_to_tell( array $event, array $viewers, bool $calendar_published, int $actor_id ): array {
        $out = [];
        foreach ( $viewers as $uid => $viewer ) {
            if ( (int) $uid === $actor_id ) {
                continue;
            }
            // A manager sees drafts, but a draft is nobody's news: only tell people about what is actually published.
            if ( empty( $event['published'] ) || ( $event['status'] ?? '' ) === 'draft' || ! $calendar_published ) {
                continue;
            }
            if ( self::visible_to( $event, $viewer, $calendar_published ) ) {
                $out[] = (int) $uid;
            }
        }

        return $out;
    }

    /** Every user who belongs to this school, with what kind of viewer each is. @return array<int,array<string,mixed>> */
    public function school_viewers( int $school_id ): array {
        global $wpdb;
        $ids = [];
        foreach ( [ 'staff', 'students' ] as $tbl ) {
            foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT wp_user_id FROM ' . Schema::table( $tbl ) . ' WHERE school_id = %d AND wp_user_id > 0', $school_id ) ) as $u ) {
                $ids[ (int) $u ] = true;
            }
        }
        foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT wp_user_id FROM ' . Schema::table( 'guardians' ) . ' WHERE school_id = %d AND wp_user_id > 0', $school_id ) ) as $u ) {
            $ids[ (int) $u ] = true;
        }
        $viewers = [];
        foreach ( array_keys( $ids ) as $uid ) {
            $viewers[ $uid ] = $this->viewer( $school_id, $uid );
        }

        return $viewers;
    }

    /** Tell the people an event is for. Quiet when the calendar is not published or the event is a draft. */
    public function announce_event( int $school_id, int $session_id, int $actor_id, int $event_id, string $verb ): int {
        global $wpdb;
        $e = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'calendar_events' ) . ' WHERE id = %d AND school_id = %d', $event_id, $school_id ), ARRAY_A );
        if ( ! $e ) {
            return 0;
        }
        $e['class_ids'] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT class_id FROM ' . Schema::table( 'calendar_event_classes' ) . ' WHERE event_id = %d AND school_id = %d', $event_id, $school_id ) ) );
        $cal            = $this->calendar_for( $school_id, $session_id );
        $published      = ( $cal['state'] ?? 'draft' ) === 'published';
        $who            = self::who_to_tell( $e, $this->school_viewers( $school_id ), $published, $actor_id );
        if ( empty( $who ) ) {
            return 0;
        }
        $when = date_i18n( 'D j M Y', strtotime( (string) $e['starts_on'] ) );
        $body = trim( $when . ( ! empty( $e['venue'] ) ? ' · ' . $e['venue'] : '' ) );

        return ( new NotificationService() )->notify_many( $school_id, $who, NotificationService::CALENDAR_EVENT, $verb . ': ' . $e['title'], $body );
    }

    // ── Reading ──────────────────────────────────────────────────────

    /** The calendar row for a session, created as a draft on first use. */
    public function calendar_for( int $school_id, int $session_id ): array {
        global $wpdb;
        $t   = Schema::table( 'academic_calendars' );
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE school_id = %d AND session_id = %d", $school_id, $session_id ), ARRAY_A );

        if ( $row ) {
            return $row;
        }

        $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$t} (school_id, session_id, state) VALUES (%d, %d, 'draft')", $school_id, $session_id ) );

        return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE school_id = %d AND session_id = %d", $school_id, $session_id ), ARRAY_A );
    }

    /** The school's current session id, or 0 when none is set. */
    public function current_session_id( int $school_id ): int {
        global $wpdb;

        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT id FROM ' . Schema::table( 'academic_sessions' ) . ' WHERE school_id = %d ORDER BY is_current DESC, id DESC LIMIT 1',
            $school_id
        ) );
    }

    /** @return array<int,array<string,mixed>> */
    public function sessions( int $school_id ): array {
        global $wpdb;

        return (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT id, title, is_current FROM ' . Schema::table( 'academic_sessions' ) . ' WHERE school_id = %d ORDER BY id DESC',
            $school_id
        ), ARRAY_A );
    }

    /**
     * Everything to show between two dates: terms and examinations (read live), then the school's own
     * events with repeats expanded, filtered to what this viewer may see.
     *
     * @param array{manager:bool,staff:bool,teacher:bool,student:bool,guardian:bool,class_ids:array<int,int>} $viewer
     * @return array<int,array<string,mixed>> sorted by date then time
     */
    /**
     * What a date is when nobody has said anything about it, worked out from the term dates each time (nothing is stored):
     * a weekday inside a term is a regular school day, a Saturday or Sunday inside a term is a weekend, and a date outside
     * every term has no default. A date's override (an event in one of OVERRIDES) is applied on top by the page.
     *
     * @param array<int,array<string,mixed>> $terms rows with starts_on and ends_on
     * @return string 'school_day' | 'weekend' | ''
     */
    public static function default_status( string $date, array $terms ): string {
        $date = self::clean_date( $date );
        if ( $date === '' ) {
            return '';
        }
        foreach ( $terms as $t ) {
            $from = self::clean_date( (string) ( $t['starts_on'] ?? '' ) );
            $to   = self::clean_date( (string) ( $t['ends_on'] ?? '' ) );
            if ( $from === '' || $to === '' || $date < $from || $date > $to ) {
                continue;
            }

            return (int) gmdate( 'N', strtotime( $date . ' UTC' ) ) >= 6 ? 'weekend' : 'school_day';
        }

        return '';
    }

    /** Terms of one session with usable dates, oldest first. */
    public function terms_for( int $school_id, int $session_id ): array {
        global $wpdb;

        return (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT id, title, term_order, starts_on, ends_on, is_current FROM ' . Schema::table( 'terms' ) . ' WHERE school_id = %d AND session_id = %d ORDER BY term_order, id',
            $school_id, $session_id
        ), ARRAY_A );
    }

    /**
     * Set when a term resumes and closes. This writes the same terms table School Settings and the rest of the plugin read, so
     * nothing has to be kept in step. Only dates change; no result, paper or enrolment is touched.
     *
     * @return array{success:bool,error?:string}
     */
    public function save_term_dates( int $school_id, int $session_id, int $term_id, string $starts_on, string $ends_on ): array {
        global $wpdb;

        if ( ! self::can_manage() ) {
            return [ 'success' => false, 'error' => 'Only the school office can change term dates.' ];
        }
        $starts_on = self::clean_date( $starts_on );
        $ends_on   = self::clean_date( $ends_on );
        if ( $starts_on === '' || $ends_on === '' ) {
            return [ 'success' => false, 'error' => 'Choose both the resumption date and the closing date.' ];
        }
        if ( $ends_on < $starts_on ) {
            return [ 'success' => false, 'error' => 'The closing date cannot be before the resumption date.' ];
        }
        $table = Schema::table( 'terms' );
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d AND school_id = %d AND session_id = %d", $term_id, $school_id, $session_id ), ARRAY_A );
        if ( ! $row ) {
            return [ 'success' => false, 'error' => 'That term was not found.' ];
        }
        // Two terms of one session may not overlap: the calendar would then give one date two meanings.
        $clash = $wpdb->get_var( $wpdb->prepare(
            "SELECT title FROM {$table} WHERE school_id = %d AND session_id = %d AND id <> %d AND starts_on IS NOT NULL AND ends_on IS NOT NULL AND starts_on <= %s AND ends_on >= %s LIMIT 1",
            $school_id, $session_id, $term_id, $ends_on, $starts_on
        ) );
        if ( $clash ) {
            return [ 'success' => false, 'error' => 'Those dates overlap ' . $clash . '. Terms cannot overlap.' ];
        }
        $wpdb->update( $table, [ 'starts_on' => $starts_on, 'ends_on' => $ends_on ], [ 'id' => $term_id, 'school_id' => $school_id ], [ '%s', '%s' ], [ '%d', '%d' ] );

        return [ 'success' => true ];
    }

    public function entries( int $school_id, int $session_id, string $from, string $to, array $viewer ): array {
        global $wpdb;
        $cal       = $this->calendar_for( $school_id, $session_id );
        $published = ( $cal['state'] ?? 'draft' ) === 'published';
        $out       = [];

        // Terms: a read-only entry per term (start and end), straight from the terms table.
        $terms = (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT id, title, starts_on, ends_on FROM ' . Schema::table( 'terms' ) . ' WHERE school_id = %d AND session_id = %d',
            $school_id, $session_id
        ), ARRAY_A );
        if ( $viewer['manager'] || $published ) {
            foreach ( $terms as $term ) {
                if ( empty( $term['starts_on'] ) || empty( $term['ends_on'] ) ) {
                    continue;
                }
                if ( $term['ends_on'] >= $from && $term['starts_on'] <= $to ) {
                    $out[] = [
                        'kind' => 'term', 'id' => 0, 'title' => (string) $term['title'], 'category' => 'academic',
                        'starts_on' => (string) $term['starts_on'], 'ends_on' => (string) $term['ends_on'],
                        'all_day' => 1, 'start_time' => null, 'end_time' => null, 'venue' => '', 'status' => 'scheduled',
                        'description' => '', 'readonly' => true,
                    ];
                }
            }
        }

        // Examinations: papers read live. A paper's date is its scheduled_at; a series gives the window.
        if ( $viewer['manager'] || $published ) {
            $papers = (array) $wpdb->get_results( $wpdb->prepare(
                'SELECT p.id, p.class_id, p.scheduled_at, p.duration_seconds, s.title AS series_title, s.series_type, sub.name AS subject
                 FROM ' . Schema::table( 'exam_papers' ) . ' p
                 JOIN ' . Schema::table( 'exam_series' ) . ' s ON s.id = p.series_id AND s.school_id = p.school_id
                 LEFT JOIN ' . Schema::table( 'subjects_v2' ) . ' sub ON sub.id = p.subject_id
                 WHERE p.school_id = %d AND s.session_id = %d AND p.scheduled_at IS NOT NULL
                   AND DATE(p.scheduled_at) BETWEEN %s AND %s AND p.is_practice = 0',
                $school_id, $session_id, $from, $to
            ), ARRAY_A );
            foreach ( $papers as $p ) {
                $cid = (int) $p['class_id'];
                // A paper for one class is visible to everyone in the school, but a student or parent
                // sees only their own class's papers.
                if ( ! $viewer['manager'] && ( $viewer['student'] || $viewer['guardian'] ) && $cid > 0 && ! in_array( $cid, $viewer['class_ids'], true ) ) {
                    continue;
                }
                $day   = substr( (string) $p['scheduled_at'], 0, 10 );
                $time  = substr( (string) $p['scheduled_at'], 11, 8 );
                $until = gmdate( 'H:i:s', strtotime( $p['scheduled_at'] . ' UTC' ) + max( 0, (int) $p['duration_seconds'] ) );
                $out[] = [
                    'kind' => 'exam', 'id' => (int) $p['id'], 'category' => 'examination', 'readonly' => true,
                    'title' => trim( (string) $p['series_title'] . ( $p['subject'] ? ': ' . $p['subject'] : '' ) ),
                    'starts_on' => $day, 'ends_on' => $day, 'all_day' => 0, 'start_time' => $time,
                    'end_time' => $until >= $time ? $until : null, 'venue' => '', 'status' => 'scheduled', 'description' => '',
                ];
            }
        }

        // The school's own events.
        $events = (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . Schema::table( 'calendar_events' ) . ' WHERE school_id = %d AND session_id = %d',
            $school_id, $session_id
        ), ARRAY_A );
        $links = [];
        foreach ( (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT event_id, class_id FROM ' . Schema::table( 'calendar_event_classes' ) . ' WHERE school_id = %d',
            $school_id
        ), ARRAY_A ) as $l ) {
            $links[ (int) $l['event_id'] ][] = (int) $l['class_id'];
        }
        foreach ( $events as $ev ) {
            $ev['class_ids'] = $links[ (int) $ev['id'] ] ?? [];
            if ( ! self::visible_to( $ev, $viewer, $published ) ) {
                continue;
            }
            foreach ( self::occurrences( $ev, $from, $to ) as $occ ) {
                $out[] = [
                    'kind' => 'event', 'id' => (int) $ev['id'], 'title' => (string) $ev['title'], 'category' => (string) $ev['category'],
                    'starts_on' => $occ['starts_on'], 'ends_on' => $occ['ends_on'], 'all_day' => (int) $ev['all_day'],
                    'start_time' => $ev['start_time'], 'end_time' => $ev['end_time'], 'venue' => (string) $ev['venue'],
                    'status' => (string) $ev['status'], 'description' => (string) $ev['description'], 'readonly' => false,
                    'audience' => (string) $ev['audience'], 'repeats' => $ev['repeat_rule'] !== 'none', 'published' => (int) $ev['published'],
                    'attachment_url' => (string) $ev['attachment_url'],
                ];
            }
        }

        usort( $out, static fn ( $a, $b ) => [ $a['starts_on'], (string) $a['start_time'], $a['title'] ] <=> [ $b['starts_on'], (string) $b['start_time'], $b['title'] ] );

        return $out;
    }

    /**
     * Warnings a manager should see before saving: an exam inside a holiday, or an event outside the session.
     * Returned, never blocking: the manager may save knowingly and the override is recorded.
     *
     * @return array<int,string>
     */
    public function warnings( int $school_id, int $session_id, array $clean ): array {
        global $wpdb;
        $w = [];
        if ( empty( $clean['starts_on'] ) ) {
            return $w;
        }

        $session = $wpdb->get_row( $wpdb->prepare(
            'SELECT starts_on, ends_on FROM ' . Schema::table( 'academic_sessions' ) . ' WHERE id = %d AND school_id = %d',
            $session_id, $school_id
        ), ARRAY_A );
        if ( $session && ! empty( $session['starts_on'] ) && ! empty( $session['ends_on'] )
            && ( $clean['starts_on'] < $session['starts_on'] || $clean['ends_on'] > $session['ends_on'] ) ) {
            $w[] = 'This event falls outside the session dates.';
        }

        if ( in_array( $clean['category'], [ 'public_holiday', 'school_holiday' ], true ) ) {
            $n = (int) $wpdb->get_var( $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . Schema::table( 'exam_papers' ) . ' p JOIN ' . Schema::table( 'exam_series' ) . ' s ON s.id = p.series_id
                 WHERE p.school_id = %d AND s.session_id = %d AND DATE(p.scheduled_at) BETWEEN %s AND %s',
                $school_id, $session_id, $clean['starts_on'], $clean['ends_on']
            ) );
            if ( $n > 0 ) {
                $w[] = sprintf( 'This holiday covers %d scheduled exam paper%s.', $n, $n === 1 ? '' : 's' );
            }
        }

        return $w;
    }

    // ── Writing ──────────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $in raw input
     * @return array{success:bool,errors?:array<int,string>,warnings?:array<int,string>,id?:int}
     */
    public function save_event( int $school_id, int $session_id, int $user_id, int $event_id, array $in, bool $override = false, string $override_note = '' ): array {
        if ( ! self::can_manage() ) {
            return [ 'success' => false, 'errors' => [ 'You do not have permission to manage the calendar.' ] ];
        }

        $v = self::validate( $in );
        if ( ! $v['ok'] ) {
            return [ 'success' => false, 'errors' => $v['errors'] ];
        }
        $clean = $v['clean'];

        $warn = $this->warnings( $school_id, $session_id, $clean );
        if ( ! empty( $warn ) && ! $override ) {
            return [ 'success' => false, 'warnings' => $warn, 'errors' => [] ];
        }

        global $wpdb;
        $t         = Schema::table( 'calendar_events' );
        $class_ids = $clean['class_ids'];
        unset( $clean['class_ids'] );

        // A class chosen for an event must belong to this school: never trust a posted id.
        if ( ! empty( $class_ids ) ) {
            $in_list = implode( ',', array_map( 'intval', $class_ids ) );
            $valid   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
                'SELECT id FROM ' . Schema::table( 'classes' ) . " WHERE school_id = %d AND id IN ({$in_list})", $school_id
            ) ) );
            if ( count( $valid ) !== count( $class_ids ) ) {
                return [ 'success' => false, 'errors' => [ 'One of the chosen classes does not belong to this school.' ] ];
            }
        }

        $clean['school_id']  = $school_id;
        $clean['session_id'] = $session_id;
        if ( ! empty( $warn ) ) {
            $clean['warning_overridden_by']  = $user_id;
            $clean['warning_override_note'] = mb_substr( sanitize_text_field( $override_note ), 0, 300 );
        }

        if ( $event_id > 0 ) {
            $owned = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE id = %d AND school_id = %d", $event_id, $school_id ) );
            if ( $owned !== $event_id ) {
                return [ 'success' => false, 'errors' => [ 'That event was not found.' ] ];
            }
            $was = $wpdb->get_row( $wpdb->prepare( "SELECT starts_on, ends_on, start_time, end_time, venue, status, published FROM {$t} WHERE id = %d", $event_id ), ARRAY_A );
            $wpdb->update( $t, $clean, [ 'id' => $event_id, 'school_id' => $school_id ] );
            $verb = 'Updated';
        } else {
            $clean['created_by'] = $user_id;
            $wpdb->insert( $t, $clean );
            $event_id = (int) $wpdb->insert_id;
            if ( $event_id <= 0 ) {
                return [ 'success' => false, 'errors' => [ 'The event could not be saved.' ] ];
            }
        }

        $wpdb->delete( Schema::table( 'calendar_event_classes' ), [ 'event_id' => $event_id, 'school_id' => $school_id ] );
        foreach ( $class_ids as $cid ) {
            $wpdb->insert( Schema::table( 'calendar_event_classes' ), [ 'school_id' => $school_id, 'event_id' => $event_id, 'class_id' => $cid ] );
        }

        // Tell the people it is for, but only when something they would care about is new: a new event, a moved date or time or
        // place, or a cancellation. Fixing a typo in the description does not ping a whole school.
        $verb   = $verb ?? 'New event';
        $should = ! isset( $was ) || ! $was
            || (string) $was['starts_on'] !== (string) ( $clean['starts_on'] ?? '' ) || (string) $was['ends_on'] !== (string) ( $clean['ends_on'] ?? '' )
            || (string) ( $was['start_time'] ?? '' ) !== (string) ( $clean['start_time'] ?? '' ) || (string) ( $was['end_time'] ?? '' ) !== (string) ( $clean['end_time'] ?? '' )
            || (string) $was['venue'] !== (string) ( $clean['venue'] ?? '' ) || (int) $was['published'] !== (int) ( $clean['published'] ?? 0 )
            || (string) $was['status'] !== (string) ( $clean['status'] ?? '' );
        if ( $should ) {
            if ( ( $clean['status'] ?? '' ) === 'cancelled' ) { $verb = 'Cancelled'; }
            $this->announce_event( $school_id, $session_id, $user_id, $event_id, $verb );
        }

        return [ 'success' => true, 'id' => $event_id ];
    }

    /** Cancelling keeps the record; only a draft may be removed outright. */
    public function delete_event( int $school_id, int $event_id ): array {
        if ( ! self::can_manage() ) {
            return [ 'success' => false, 'error' => 'You do not have permission to manage the calendar.' ];
        }
        global $wpdb;
        $t   = Schema::table( 'calendar_events' );
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$t} WHERE id = %d AND school_id = %d", $event_id, $school_id ), ARRAY_A );
        if ( ! $row ) {
            return [ 'success' => false, 'error' => 'That event was not found.' ];
        }
        if ( $row['status'] !== 'draft' ) {
            $already = $row['status'] === 'cancelled';
            $wpdb->update( $t, [ 'status' => 'cancelled' ], [ 'id' => $event_id, 'school_id' => $school_id ] );
            if ( ! $already ) {
                $sid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT session_id FROM {$t} WHERE id = %d", $event_id ) );
                $this->announce_event( $school_id, $sid, get_current_user_id(), $event_id, 'Cancelled' );
            }

            return [ 'success' => true, 'cancelled' => true ];
        }
        $wpdb->delete( Schema::table( 'calendar_event_classes' ), [ 'event_id' => $event_id, 'school_id' => $school_id ] );
        $wpdb->delete( $t, [ 'id' => $event_id, 'school_id' => $school_id ] );

        return [ 'success' => true, 'cancelled' => false ];
    }

    /** Publish or withdraw the whole calendar for a session. */
    public function set_state( int $school_id, int $session_id, int $user_id, string $state ): array {
        if ( ! self::can_manage() ) {
            return [ 'success' => false, 'error' => 'You do not have permission to manage the calendar.' ];
        }
        if ( ! in_array( $state, [ 'draft', 'published', 'archived' ], true ) ) {
            return [ 'success' => false, 'error' => 'Unknown state.' ];
        }
        $before = (string) ( $this->calendar_for( $school_id, $session_id )['state'] ?? 'draft' );
        global $wpdb;
        $wpdb->update(
            Schema::table( 'academic_calendars' ),
            [ 'state' => $state, 'published_at' => $state === 'published' ? current_time( 'mysql', true ) : null, 'published_by' => $state === 'published' ? $user_id : null ],
            [ 'school_id' => $school_id, 'session_id' => $session_id ]
        );
        // Going live is news once, for everyone, not once per event.
        if ( $state === 'published' && $before !== 'published' ) {
            $title = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT title FROM ' . Schema::table( 'academic_sessions' ) . ' WHERE id = %d AND school_id = %d', $session_id, $school_id ) );
            $who   = [];
            foreach ( $this->school_viewers( $school_id ) as $uid => $v ) {
                if ( $uid !== $user_id ) { $who[] = $uid; }
            }
            ( new NotificationService() )->notify_many( $school_id, $who, NotificationService::CALENDAR_EVENT, 'The academic calendar is published' . ( $title !== '' ? ': ' . $title : '' ), 'See the term dates, exams and events for the year.' );
        }

        return [ 'success' => true ];
    }

    /**
     * What kind of viewer is this user? Built from capabilities and assignments, not role names.
     *
     * @return array{manager:bool,staff:bool,teacher:bool,student:bool,guardian:bool,class_ids:array<int,int>}
     */
    public function viewer( int $school_id, int $user_id ): array {
        global $wpdb;
        $class_ids = [];

        if ( user_can( $user_id, Capabilities::STUDENT_PORTAL ) ) {
            $class_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
                'SELECT e.class_id FROM ' . Schema::table( 'enrollments' ) . ' e JOIN ' . Schema::table( 'students' ) . ' st ON st.id = e.student_id
                 WHERE st.school_id = %d AND st.wp_user_id = %d', $school_id, $user_id
            ) ) );
        } elseif ( user_can( $user_id, Capabilities::GUARDIAN_PORTAL ) ) {
            $class_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
                'SELECT e.class_id FROM ' . Schema::table( 'enrollments' ) . ' e
                 JOIN ' . Schema::table( 'guardian_student' ) . ' gs ON gs.student_id = e.student_id
                 JOIN ' . Schema::table( 'guardians' ) . ' g ON g.id = gs.guardian_id
                 WHERE g.school_id = %d AND g.wp_user_id = %d', $school_id, $user_id
            ) ) );
        } else {
            $class_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
                'SELECT DISTINCT sa.class_id FROM ' . Schema::table( 'staff_assignments' ) . ' sa JOIN ' . Schema::table( 'staff' ) . ' sf ON sf.id = sa.staff_id
                 WHERE sf.school_id = %d AND sf.wp_user_id = %d', $school_id, $user_id
            ) ) );
        }

        $student  = user_can( $user_id, Capabilities::STUDENT_PORTAL );
        $guardian = user_can( $user_id, Capabilities::GUARDIAN_PORTAL );

        return [
            // Derived from THIS user's capabilities, not from whoever happens to be signed in: viewer() takes a
            // user id, so it must describe that user. (Scope still narrows what a manager may touch on writes.)
            'manager'  => user_can( $user_id, Capabilities::MANAGE_ACADEMIC_YEAR ) || user_can( $user_id, Capabilities::MANAGE_EXAM_SERIES ),
            'staff'    => ! $student && ! $guardian,
            'teacher'  => user_can( $user_id, Capabilities::ENTER_SCORES ),
            'student'  => $student,
            'guardian' => $guardian,
            'class_ids' => array_values( array_unique( array_filter( $class_ids ) ) ),
        ];
    }
}
