<?php

namespace EduCBTPro\Backup;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Turns a school backup made by the EduCBT platform into the plugin's own backup records, so the plugin's Restorer (atomic,
 * resumable, with its own cleanup) can restore it. This class only translates: it touches no database and no WordPress function.
 *
 * Phase 1 covers structure and people: sessions, terms, year groups, departments, classes, subjects, staff, students,
 * guardians, enrolments, subject registration, teaching duties. Everything else in the file is NAMED in the report as not yet
 * translated, never silently dropped.
 *
 * Rules that decide the shape:
 *  - Nothing is lost. A row that cannot be placed is kept where it can be and reported; it is only left out when it points at
 *    something that does not exist at all, and then it is listed.
 *  - A person signs in to the plugin by staff number or admission number, so those travel exactly. Their password hash travels
 *    only when the SaaS file carries Argon2id hashes AND the caller says this host can verify them.
 */
final class FromSaas {

    public const SAAS_FORMAT = 'educbt-school-backup';

    /** SaaS login roles -> the plugin's staff role slugs. */
    private const STAFF_SLUG = [
        'teacher'        => 'educbt_teacher',
        'principal'      => 'educbt_principal',
        'vice_principal' => 'educbt_vice_principal',
        'exam_officer'   => 'educbt_exam_officer',
    ];

    /** SaaS staff status -> the plugin's. */
    private const STAFF_STATUS = [ 'active' => 'active', 'suspended' => 'suspended', 'left' => 'left' ];

    /** SaaS tables this phase translates. Anything else in the file is reported. */
    private const DONE = [
        'academic_sessions', 'terms', 'class_levels', 'departments', 'classes', 'subjects', 'users', 'staff', 'students', 'guardians',
        'guardian_student', 'enrollments', 'student_subjects', 'staff_assignments',
        'assessment_scores', 'subject_results', 'term_summaries',
    ];

    /** The widest text each plugin column holds. A longer value is trimmed ONLY here, and every trim is reported by name. */
    private const WIDTH = [
        'academic_sessions' => [ 'title' => 50 ],
        'terms'             => [ 'title' => 50 ],
        'class_levels'      => [ 'name' => 50, 'code' => 20 ],
        'departments'       => [ 'name' => 100, 'code' => 20 ],
        'classes'           => [ 'arm' => 50, 'display_name' => 100, 'class_name' => 100, 'class_level' => 100 ],
        'subjects_v2'       => [ 'name' => 150, 'code' => 30 ],
        'staff'             => [ 'staff_number' => 50, 'first_name' => 100, 'last_name' => 100, 'email' => 191, 'phone' => 50, 'title' => 20, 'gender' => 20, 'photo' => 255 ],
        'students'          => [ 'admission_number' => 100, 'registration_number' => 100, 'student_id' => 100, 'login_username' => 100, 'first_name' => 150, 'last_name' => 150, 'full_name' => 255, 'gender' => 50,
            'parent_phone' => 100, 'parent_email' => 255, 'class' => 100, 'arm' => 50, 'passport_photo' => 255 ],
        'guardians'         => [ 'first_name' => 100, 'last_name' => 100, 'email' => 191, 'phone' => 50 ],
    ];

    /** Text columns the plugin declares NOT NULL with an empty-text default: "nothing" is stored as '', never as null (which the database refuses). */
    private const EMPTY_TEXT = [
        'staff'     => [ 'title', 'gender', 'email', 'phone', 'photo' ],
        'guardians' => [ 'first_name', 'last_name', 'email', 'phone', 'occupation', 'invite_token' ],
    ];

    /** Tables that exist only to support sign-in on the platform; the plugin signs in a different way. */
    private const SUPPORT = [ 'user_login_aliases' ];

    /**
     * Write a translation as a plugin backup file, which the plugin's own restorer then restores. Nothing here knows about a database.
     *
     * @param array<string,mixed> $t the result of translate()
     * @throws FormatError
     */
    public static function write( array $t, string $path ): string {
        $w = new Writer( $path, [ 'school' => $t['school'], 'credentials' => $t['credentials'] ] );

        foreach ( $t['wpusers'] as $record ) {
            $w->wp_user( $record );
        }

        foreach ( array_keys( Registry::tables() ) as $table ) {
            foreach ( $t['tables'][ $table ] ?? [] as $row ) {
                $w->row( $table, $row );
            }
        }

        return $w->finish();
    }

    /**
     * @param array<string,mixed> $doc            a SaaS backup document, already verified
     * @param bool                $can_verify_argon whether this host's WordPress can check Argon2id passwords
     * @return array{school:array<string,mixed>,tables:array<string,list<array<string,mixed>>>,wpusers:list<array<string,mixed>>,credentials:string,report:array<string,mixed>}
     * @throws FormatError
     */
    public static function translate( array $doc, bool $can_verify_argon = true ): array {
        if ( ( $doc['format'] ?? '' ) !== self::SAAS_FORMAT ) {
            throw new FormatError( 'This is not an EduCBT platform school backup.' );
        }

        $T       = (array) ( $doc['tables'] ?? [] );
        $rows    = static fn ( string $t ): array => array_values( array_filter( (array) ( $T[ $t ] ?? [] ), 'is_array' ) );
        $notes   = [];
        $out     = [];
        $users   = [];
        $carries = ( $doc['credentials'] ?? 'none' ) === 'password-hashes';

        foreach ( $rows( 'users' ) as $u ) {
            $users[ (int) $u['id'] ] = $u;
        }

        // ── Structure ─────────────────────────────────────────────
        $out['academic_sessions'] = array_map( static fn ( array $r ): array => [
            'id' => (int) $r['id'], 'school_id' => 0, 'title' => self::s( $r['title'] ?? null ) ?? 'Session ' . $r['id'],
            'starts_on' => self::d( $r['starts_on'] ?? null ), 'ends_on' => self::d( $r['ends_on'] ?? null ),
            'is_current' => self::b( $r['is_current'] ?? false ) ? 1 : 0, 'status' => 'active',
        ], $rows( 'academic_sessions' ) );
        $sessionIds = array_column( $out['academic_sessions'], 'id' );

        $out['terms'] = [];
        foreach ( $rows( 'terms' ) as $r ) {
            if ( ! in_array( (int) $r['session_id'], $sessionIds, true ) ) {
                $notes[] = 'A term pointed at a session that is not in the file, so it was left out.';
                continue;
            }
            $out['terms'][] = [
                'id' => (int) $r['id'], 'school_id' => 0, 'session_id' => (int) $r['session_id'], 'title' => self::s( $r['title'] ?? null ) ?? 'Term ' . $r['id'],
                'term_order' => (int) ( $r['position'] ?? 1 ), 'starts_on' => self::d( $r['starts_on'] ?? null ), 'ends_on' => self::d( $r['ends_on'] ?? null ),
                'is_current' => self::b( $r['is_current'] ?? false ) ? 1 : 0,
            ];
        }

        $levels = $rows( 'class_levels' );
        usort( $levels, static fn ( $a, $b ): int => (int) ( $a['level_order'] ?? 0 ) <=> (int) ( $b['level_order'] ?? 0 ) );
        $out['class_levels'] = [];
        $levelCodes          = [];
        foreach ( $levels as $i => $r ) {
            $next = $levels[ $i + 1 ]['id'] ?? null;   // the next year group is the next in order; the last one is terminal
            $out['class_levels'][] = [
                'id' => (int) $r['id'], 'school_id' => 0, 'name' => self::s( $r['name'] ?? null ) ?? 'Level ' . $r['id'], 'code' => self::code_of( self::s( $r['name'] ?? null ) ?? 'L' . $r['id'], 20, $levelCodes ),
                'stage' => in_array( $r['stage'] ?? '', [ 'junior', 'senior' ], true ) ? $r['stage'] : 'junior', 'level_order' => (int) ( $r['level_order'] ?? 0 ),
                'is_terminal' => $next === null ? 1 : 0, 'next_level_id' => $next === null ? null : (int) $next,
            ];
        }
        $levelIds = array_column( $out['class_levels'], 'id' );

        $deptCodes          = [];
        $out['departments'] = array_map( static function ( array $r ) use ( &$deptCodes ): array {
            $name = self::s( $r['name'] ?? null ) ?? 'Department ' . $r['id'];

            return [ 'id' => (int) $r['id'], 'school_id' => 0, 'name' => $name, 'code' => self::code_of( $name, 20, $deptCodes ), 'applies_to' => 'senior', 'sort_order' => (int) ( $r['sort_order'] ?? 0 ) ];
        }, $rows( 'departments' ) );
        $deptIds = array_column( $out['departments'], 'id' );

        $levelName = [];
        foreach ( $out['class_levels'] as $l ) {
            $levelName[ $l['id'] ] = $l['name'];
        }

        $out['classes'] = [];
        foreach ( $rows( 'classes' ) as $r ) {
            if ( ! in_array( (int) $r['level_id'], $levelIds, true ) ) {
                $notes[] = 'Class "' . ( self::s( $r['display_name'] ?? null ) ?? $r['id'] ) . '" has no year group in the file, so it was left out.';
                continue;
            }
            $dept = self::link( $r['department_id'] ?? null );
            $out['classes'][] = [
                'id' => (int) $r['id'], 'school_id' => 0, 'level_id' => (int) $r['level_id'], 'department_id' => $dept !== null && in_array( $dept, $deptIds, true ) ? $dept : null,
                'class_name' => $levelName[ (int) $r['level_id'] ], 'class_level' => $levelName[ (int) $r['level_id'] ], 'arm' => self::s( $r['arm'] ?? null ),
                'display_name' => self::s( $r['display_name'] ?? null ) ?? (string) $r['id'], 'status' => self::s( $r['status'] ?? null ) ?? 'active', 'capacity' => (int) ( $r['capacity'] ?? 0 ),
            ];
        }
        $classIds = array_column( $out['classes'], 'id' );

        $out['subjects_v2'] = array_map( static fn ( array $r ): array => [
            'id' => (int) $r['id'], 'school_id' => 0, 'name' => self::s( $r['name'] ?? null ) ?? (string) $r['code'], 'code' => self::s( $r['code'] ?? null ),
            'stage' => self::s( $r['stage'] ?? null ) ?? 'both', 'category' => self::s( $r['category'] ?? null ) ?? 'elective',
            'department_id' => ( $d = self::link( $r['department_id'] ?? null ) ) !== null && in_array( $d, $deptIds, true ) ? $d : null,
            'is_compulsory' => self::b( $r['is_compulsory'] ?? false ) ? 1 : 0, 'status' => self::s( $r['status'] ?? null ) ?? 'active',
        ], $rows( 'subjects' ) );
        $subjectIds = array_column( $out['subjects_v2'], 'id' );

        // ── People ────────────────────────────────────────────────
        $wp      = [];
        $report  = [ 'passwords_carried' => 0, 'passwords_not_carried' => 0 ];
        $taken   = [];   // logins and emails already given out in this file, lower-cased, so no two people can ever share one
        $unique  = static function ( string $want, array &$seen ): string {
            $n = $want;
            for ( $i = 2; isset( $seen[ strtolower( $n ) ] ); $i++ ) {
                $n = $want . '-' . $i;
            }
            $seen[ strtolower( $n ) ] = true;

            return $n;
        };
        $logins  = [];
        $emails  = [];
        /** The plugin's own rules: staff number with / as . (staff); admission number as it is (students); WordPress then strips what it cannot keep. */
        $loginOf = static fn ( string $kind, string $number ): string => $kind === 'staff'
            ? self::wp_login( str_replace( '/', '.', $number ), 'staff' )
            : self::wp_login( $number, $kind );
        $person = static function ( ?int $userId, string $kind, string $number, string $email, int $recordId ) use ( &$wp, $users, $carries, $can_verify_argon, &$report, &$logins, &$emails, $unique, $loginOf ): ?int {
            if ( $userId === null || ! isset( $users[ $userId ] ) ) {
                return null;
            }
            $u     = $users[ $userId ];
            $hash  = (string) ( $u['password_hash'] ?? '' );
            $login = $unique( $loginOf( $kind, $number ), $logins );
            $real  = strtolower( trim( $email !== '' ? $email : (string) ( $u['email'] ?? '' ) ) );
            if ( $real === '' || ! preg_match( '/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $real ) || isset( $emails[ $real ] ) ) {
                $real = $unique( ( $kind === 'guardian' ? 'guardian' . $recordId : self::slug( str_replace( '/', '-', $number ) ) . ( $kind === 'staff' ? '' : '' ) ) . '@' . ( $kind === 'student' ? 'students' : ( $kind === 'staff' ? 'staff' : 'guardians' ) ) . '.invalid', $emails );
            } else {
                $emails[ $real ] = true;
            }
            $ok   = $carries && $hash !== '' && str_starts_with( $hash, '$argon2id$' ) && $can_verify_argon;
            $ok ? ++$report['passwords_carried'] : ++$report['passwords_not_carried'];
            $record = [
                'wp_user_id' => $userId, 'user_login' => $login, 'user_email' => $real,
                'display_name' => $login, 'meta' => [ '_educbt_must_change_password' => '', '_educbt_school_id' => '', 'educbt_student_record_id' => '' ],
            ];
            if ( $ok ) {
                $record['user_pass'] = $hash;   // left out entirely when it cannot be used: the restorer then asks the person for a new password
            }
            $wp[ $userId ] = $record;

            return $userId;
        };

        $out['staff'] = [];
        foreach ( $rows( 'staff' ) as $r ) {
            $role = (string) ( $r['role'] ?? ( $users[ (int) ( $r['user_id'] ?? 0 ) ]['role'] ?? 'teacher' ) );
            if ( ! isset( self::STAFF_SLUG[ $role ] ) ) {
                $notes[] = "Staff member {$r['staff_number']} had the role \"{$role}\", which the plugin does not know, so they were added as a teacher.";
                $role    = 'teacher';
            }
            $number = self::s( $r['staff_number'] ?? null ) ?? 'STF' . $r['id'];
            $uid    = $person( self::link( $r['user_id'] ?? null ), 'staff', $number, (string) ( $r['email'] ?? '' ), (int) $r['id'] );
            $out['staff'][] = [
                'id' => (int) $r['id'], 'school_id' => 0, 'staff_number' => $number, 'wp_user_id' => $uid, 'first_name' => self::s( $r['first_name'] ?? null ) ?? '-',
                'last_name' => self::s( $r['last_name'] ?? null ) ?? '-', 'title' => self::s( $r['title'] ?? null ), 'gender' => self::s( $r['gender'] ?? null ),
                'email' => self::s( $r['email'] ?? null ), 'phone' => self::s( $r['phone'] ?? null ), 'photo' => self::s( $r['photo_url'] ?? null ),
                'role_slug' => self::STAFF_SLUG[ $role ], 'status' => self::STAFF_STATUS[ (string) ( $r['status'] ?? 'active' ) ] ?? 'active',
            ];
        }
        $staffIds = array_column( $out['staff'], 'id' );

        // The class a student is in, for the plugin's loose text columns, comes from the newest enrolment.
        $placed = [];
        foreach ( $rows( 'enrollments' ) as $e ) {
            $sid = (int) $e['student_id'];
            if ( ! isset( $placed[ $sid ] ) || (int) $e['session_id'] > (int) $placed[ $sid ]['session_id'] ) {
                $placed[ $sid ] = $e;
            }
        }
        $classRow = [];
        foreach ( $out['classes'] as $c ) {
            $classRow[ $c['id'] ] = $c;
        }

        $out['students'] = [];
        foreach ( $rows( 'students' ) as $r ) {
            $adm = self::s( $r['admission_number'] ?? null );
            if ( $adm === null ) {
                $notes[] = 'A student (' . trim( ( $r['first_name'] ?? '' ) . ' ' . ( $r['last_name'] ?? '' ) ) . ') has no admission number, so they were left out.';
                continue;
            }
            $uid   = $person( self::link( $r['user_id'] ?? null ), 'student', $adm, '', (int) $r['id'] );
            $first = self::s( $r['first_name'] ?? null ) ?? '-';
            $last  = self::s( $r['last_name'] ?? null ) ?? '-';
            $mid   = self::s( $r['middle_name'] ?? null );
            $c     = isset( $placed[ (int) $r['id'] ] ) ? ( $classRow[ (int) $placed[ (int) $r['id'] ]['class_id'] ] ?? null ) : null;
            $out['students'][] = [
                'id' => (int) $r['id'], 'school_id' => 0, 'admission_number' => $adm, 'registration_number' => $adm, 'student_id' => $adm, 'wp_user_id' => $uid, 'login_username' => $adm,
                'passport_photo' => self::s( $r['photo_url'] ?? null ), 'first_name' => $first, 'last_name' => $last, 'full_name' => trim( $first . ' ' . ( $mid ? $mid . ' ' : '' ) . $last ),
                'gender' => self::s( $r['gender'] ?? null ), 'date_of_birth' => self::d( $r['date_of_birth'] ?? null ), 'parent_information' => self::s( $r['parent_name'] ?? null ),
                'parent_phone' => self::s( $r['parent_phone'] ?? null ), 'parent_email' => self::s( $r['parent_email'] ?? null ), 'address' => self::s( $r['address'] ?? null ),
                'class' => $c['class_level'] ?? null, 'arm' => $c['arm'] ?? null, 'status' => self::s( $r['status'] ?? null ) ?? 'active',
                'status_changed_at' => self::d( $r['status_changed_at'] ?? null ),
            ];
        }
        $studentIds = array_column( $out['students'], 'id' );

        $out['guardians'] = [];
        foreach ( $rows( 'guardians' ) as $r ) {
            $name  = trim( (string) ( $r['full_name'] ?? '' ) );
            $parts = $name === '' ? [ 'Guardian ' . $r['id'] ] : preg_split( '/\s+/', $name, 2 );
            $uid   = $person( self::link( $r['user_id'] ?? null ), 'guardian', self::s( $r['email'] ?? null ) ?? 'parent' . $r['id'], (string) ( $r['email'] ?? '' ), (int) $r['id'] );
            $out['guardians'][] = [
                'id' => (int) $r['id'], 'school_id' => 0, 'wp_user_id' => $uid, 'first_name' => $parts[0], 'last_name' => $parts[1] ?? '', 'email' => self::s( $r['email'] ?? null ),
                'phone' => self::s( $r['phone'] ?? null ), 'invite_token' => '', 'invite_status' => 'none', 'status' => 'active',
            ];
        }
        $guardianIds = array_column( $out['guardians'], 'id' );

        $out['guardian_student'] = [];
        foreach ( $rows( 'guardian_student' ) as $r ) {
            if ( ! in_array( (int) $r['guardian_id'], $guardianIds, true ) || ! in_array( (int) $r['student_id'], $studentIds, true ) ) {
                $notes[] = 'A guardian link pointed at a missing guardian or student and was left out.';
                continue;
            }
            $out['guardian_student'][] = [
                'id' => (int) $r['id'], 'school_id' => 0, 'guardian_id' => (int) $r['guardian_id'], 'student_id' => (int) $r['student_id'],
                'relationship' => self::s( $r['relationship'] ?? null ) ?? 'guardian', 'is_primary' => 0, 'can_view_results' => self::b( $r['can_view_results'] ?? true ) ? 1 : 0,
            ];
        }

        // ── Placement ─────────────────────────────────────────────
        $out['enrollments'] = [];
        foreach ( $rows( 'enrollments' ) as $r ) {
            if ( ! in_array( (int) $r['student_id'], $studentIds, true ) || ! in_array( (int) $r['class_id'], $classIds, true ) || ! in_array( (int) $r['session_id'], $sessionIds, true ) ) {
                $notes[] = 'An enrolment pointed at a missing student, class or session and was left out.';
                continue;
            }
            $out['enrollments'][] = [
                'id' => (int) $r['id'], 'school_id' => 0, 'student_id' => (int) $r['student_id'], 'class_id' => (int) $r['class_id'], 'session_id' => (int) $r['session_id'],
                'department_id' => $classRow[ (int) $r['class_id'] ]['department_id'] ?? null, 'status' => self::s( $r['status'] ?? null ) ?? 'active',
            ];
        }

        $out['student_subjects'] = [];
        foreach ( $rows( 'student_subjects' ) as $r ) {
            if ( ! in_array( (int) $r['student_id'], $studentIds, true ) || ! in_array( (int) $r['subject_id'], $subjectIds, true ) || ! in_array( (int) $r['session_id'], $sessionIds, true ) ) {
                $notes[] = 'A subject registration pointed at a missing student, subject or session and was left out.';
                continue;
            }
            $out['student_subjects'][] = [ 'id' => (int) $r['id'], 'school_id' => 0, 'student_id' => (int) $r['student_id'], 'subject_id' => (int) $r['subject_id'], 'session_id' => (int) $r['session_id'] ];
        }

        $currentSession = null;
        foreach ( $out['academic_sessions'] as $x ) {
            if ( $x['is_current'] ) {
                $currentSession = $x['id'];
            }
        }
        $currentSession ??= $sessionIds ? max( $sessionIds ) : null;
        $out['staff_assignments'] = [];
        foreach ( $rows( 'staff_assignments' ) as $r ) {
            $cls = self::link( $r['class_id'] ?? null );
            $sub = self::link( $r['subject_id'] ?? null );
            $ok  = in_array( (int) $r['staff_id'], $staffIds, true ) && ( $cls === null || in_array( $cls, $classIds, true ) ) && ( $sub === null || in_array( $sub, $subjectIds, true ) );
            if ( ! $ok ) {
                $notes[] = 'A teaching duty pointed at a missing teacher, class or subject and was left out.';
                continue;
            }
            $out['staff_assignments'][] = [
                'id' => (int) $r['id'], 'school_id' => 0, 'staff_id' => (int) $r['staff_id'], 'assignment_type' => (string) $r['assignment_type'],
                'class_id' => $cls, 'subject_id' => $sub, 'session_id' => $currentSession, 'status' => self::s( $r['status'] ?? null ) ?? 'active',
            ];
        }
        if ( $out['staff_assignments'] && $currentSession === null ) {
            $notes[] = 'The platform keeps teaching duties without a session, the plugin needs one, and the file has no session at all, so the duties were left out.';
            $out['staff_assignments'] = [];
        } elseif ( $out['staff_assignments'] ) {
            $notes[] = 'The plugin ties each teaching duty to a session; the platform does not, so each was placed in the current session.';
        }

        // ── Results: components and scale from the school's settings, then scores, subject results and term results
        self::results( $doc, $rows, $out, $notes );

        foreach ( self::EMPTY_TEXT as $table => $columns ) {
            foreach ( $out[ $table ] as $i => $row ) {
                foreach ( $columns as $col ) {
                    $out[ $table ][ $i ][ $col ] = (string) ( $row[ $col ] ?? '' );
                }
            }
        }

        foreach ( array_keys( self::WIDTH ) as $table ) {
            if ( isset( $out[ $table ] ) ) {
                $out[ $table ] = self::fit( $table, $out[ $table ], $notes );
            }
        }

        // ── What this phase did not translate: named, never silent ──
        $skipped = [];
        foreach ( $T as $name => $list ) {
            if ( ! in_array( $name, self::DONE, true ) && ! in_array( $name, self::SUPPORT, true ) && is_array( $list ) && count( $list ) > 0 ) {
                $skipped[ $name ] = count( $list );
            }
        }

        $school = (array) ( $doc['school'] ?? [] );

        return [
            'school'      => [ 'school_name' => self::s( $school['name'] ?? ( $school['school_name'] ?? null ) ) ?? 'Restored school', 'address' => self::s( $school['address'] ?? null ),
                'phone' => self::s( $school['phone'] ?? null ), 'email' => self::s( $school['email'] ?? null ) ],
            'tables'      => $out,
            'wpusers'     => array_values( $wp ),
            'credentials' => $report['passwords_carried'] > 0 ? Format::CREDENTIALS_HASHES : Format::CREDENTIALS_NONE,
            'report'      => $report + [ 'notes' => array_values( array_unique( $notes ) ), 'not_translated_yet' => $skipped ],
        ];
    }

    /** SaaS result state -> the plugin's subject_results.status. The plugin only ever publishes the TERM row; subject rows stay compiled. */
    private const RESULT_STATE = [ 'draft' => 'draft', 'compiled' => 'compiled', 'reviewed' => 'compiled', 'published' => 'compiled', 'locked' => 'compiled' ];

    /** SaaS term-summary status -> the plugin's term_results.status (draft, submitted, compiled, approved, published). */
    private const SUMMARY_STATE = [ 'draft' => 'draft', 'submitted' => 'submitted', 'compiled' => 'compiled', 'approved' => 'approved', 'reviewed' => 'approved', 'published' => 'published', 'locked' => 'published' ];

    /**
     * Scores and results. Nothing here invents a grade: the plugin stores an empty grade and works it out from the school's default scale when it
     * shows a result, so what travels is the scores, the totals and the school's scale. A score whose component the school no longer lists is
     * kept under a component made for it (inactive), never dropped.
     *
     * @param array<string,mixed> $doc
     * @param array<string,mixed> $out
     * @param array<int,string>   $notes
     */
    private static function results( array $doc, callable $rows, array &$out, array &$notes ): void {
        $settings = (array) ( $doc['school']['settings'] ?? [] );
        $out['assessment_components'] = [];
        $out['assessment_scores']     = [];
        $out['subject_results']       = [];
        $out['term_results']          = [];
        $out['grading_scales']        = [];
        $out['grade_bands']           = [];

        // ── components (by the platform's key, which the scores carry)
        $byKey = [];
        foreach ( array_values( (array) ( $settings['assessmentComponents'] ?? [] ) ) as $i => $c ) {
            $c = (array) $c;
            $k = self::s( $c['key'] ?? null );
            if ( $k === null || isset( $byKey[ $k ] ) ) {
                continue;
            }
            $byKey[ $k ] = count( $out['assessment_components'] ) + 1;
            $out['assessment_components'][] = [ 'id' => $byKey[ $k ], 'school_id' => 0, 'name' => self::s( $c['label'] ?? null ) ?? $k, 'code' => strtoupper( substr( $k, 0, 30 ) ),
                'max_score' => round( (float) ( $c['maxScore'] ?? 0 ), 2 ), 'is_exam' => self::b( $c['isExam'] ?? false ) ? 1 : 0, 'sort_order' => $i, 'status' => 'active' ];
        }

        // ── the school's grading scale becomes the plugin's default scale
        $scale = (array) ( $settings['gradingScale'] ?? [] );
        $bands = array_values( array_filter( (array) ( $scale['bands'] ?? [] ), 'is_array' ) );
        if ( $bands ) {
            usort( $bands, static fn ( $a, $b ): int => (float) ( $b['min'] ?? 0 ) <=> (float) ( $a['min'] ?? 0 ) );
            $out['grading_scales'][] = [ 'id' => 1, 'school_id' => 0, 'name' => self::s( $scale['name'] ?? null ) ?? 'School grading scale', 'code' => strtoupper( substr( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $scale['id'] ?? 'SCALE' ) ) ?: 'SCALE', 0, 30 ) ),
                'applies_to_stage' => 'both', 'is_default' => 1 ];
            $upper = 100.0;
            foreach ( $bands as $i => $b ) {
                $min = (float) ( $b['min'] ?? 0 );
                $out['grade_bands'][] = [ 'id' => $i + 1, 'scale_id' => 1, 'grade' => (string) ( $b['grade'] ?? '' ), 'min_score' => $min, 'max_score' => $upper, 'remark' => (string) ( $b['remark'] ?? '' ),
                    'is_pass' => ( $b['pass'] ?? true ) ? 1 : 0, 'sort_order' => $i ];
                $upper = $min - 0.01;
            }
        }

        $sessions = array_column( $out['academic_sessions'] ?? [], 'id' );
        $terms    = array_column( $out['terms'] ?? [], 'id' );
        $students = array_column( $out['students'] ?? [], 'id' );
        $subjects = array_column( $out['subjects_v2'] ?? [], 'id' );

        // the class a student sat in, by session (the platform's result rows carry none)
        $classOf = [];
        foreach ( $out['enrollments'] ?? [] as $e ) {
            $classOf[ (int) $e['student_id'] ][ (int) $e['session_id'] ] = (int) $e['class_id'];
        }
        $inFile = static fn ( $v, array $list ): bool => in_array( (int) $v, $list, true );

        $dropped = 0;
        foreach ( $rows( 'assessment_scores' ) as $r ) {
            $cls = $classOf[ (int) $r['student_id'] ][ (int) $r['session_id'] ] ?? null;
            if ( ! $inFile( $r['student_id'], $students ) || ! $inFile( $r['subject_id'], $subjects ) || ! $inFile( $r['session_id'], $sessions ) || ! $inFile( $r['term_id'], $terms ) || $cls === null ) {
                $dropped++;
                continue;
            }
            $k = (string) ( $r['component_key'] ?? '' );
            if ( ! isset( $byKey[ $k ] ) ) {   // a component the school no longer lists: keep the scores under an inactive one
                $byKey[ $k ] = count( $out['assessment_components'] ) + 1;
                $out['assessment_components'][] = [ 'id' => $byKey[ $k ], 'school_id' => 0, 'name' => $k . ' (no longer used)', 'code' => strtoupper( substr( $k, 0, 30 ) ),
                    'max_score' => round( (float) ( $r['max_score'] ?? 0 ), 2 ), 'is_exam' => 0, 'sort_order' => 99, 'status' => 'inactive' ];
                $notes[] = "Scores were found for a component ('$k') that the school no longer lists; they were kept under an inactive component.";
            }
            $out['assessment_scores'][] = [ 'id' => (int) $r['id'], 'school_id' => 0, 'student_id' => (int) $r['student_id'], 'subject_id' => (int) $r['subject_id'], 'class_id' => $cls,
                'session_id' => (int) $r['session_id'], 'term_id' => (int) $r['term_id'], 'component_id' => $byKey[ $k ], 'score' => round( (float) $r['score'], 2 ), 'max_score' => round( (float) $r['max_score'], 2 ),
                'source' => 'manual', 'attempt_id' => null, 'entered_by' => null, 'created_at' => self::d( $r['updated_at'] ?? null ), 'updated_at' => self::d( $r['updated_at'] ?? null ) ];
        }
        if ( $dropped ) {
            $notes[] = "$dropped score(s) pointed at a student, subject, term or class that is not in the file and were left out.";
        }

        // ── compiled subject results. Class average, highest and lowest are worked out per subject and term from the file itself.
        $cohort = [];
        foreach ( $rows( 'subject_results' ) as $r ) {
            $cohort[ (int) $r['subject_id'] . '|' . (int) $r['term_id'] ][] = (float) $r['total'];
        }
        $summaryState = [];
        foreach ( $rows( 'term_summaries' ) as $r ) {
            $summaryState[ (int) $r['student_id'] . '|' . (int) $r['term_id'] ] = (string) ( $r['status'] ?? 'draft' );
        }
        $dropped = 0;
        foreach ( $rows( 'subject_results' ) as $r ) {
            $cls = $classOf[ (int) $r['student_id'] ][ (int) $r['session_id'] ] ?? null;
            if ( ! $inFile( $r['student_id'], $students ) || ! $inFile( $r['subject_id'], $subjects ) || ! $inFile( $r['session_id'], $sessions ) || ! $inFile( $r['term_id'], $terms ) || $cls === null ) {
                $dropped++;
                continue;
            }
            $all = $cohort[ (int) $r['subject_id'] . '|' . (int) $r['term_id'] ] ?: [ 0.0 ];
            $out['subject_results'][] = [ 'id' => (int) $r['id'], 'school_id' => 0, 'student_id' => (int) $r['student_id'], 'subject_id' => (int) $r['subject_id'], 'class_id' => $cls,
                'session_id' => (int) $r['session_id'], 'term_id' => (int) $r['term_id'], 'ca_total' => round( (float) $r['ca_total'], 2 ), 'exam_total' => round( (float) $r['exam_total'], 2 ),
                'total' => round( (float) $r['total'], 2 ), 'grade' => '', 'remark' => '', 'subject_position' => (int) ( $r['subject_position'] ?? 0 ),
                'class_average' => round( array_sum( $all ) / count( $all ), 2 ), 'highest_in_class' => round( max( $all ), 2 ), 'lowest_in_class' => round( min( $all ), 2 ),
                'teacher_remark' => self::is_incomplete( $r ) ? 'Incomplete: a score was missing when this result was compiled.' : '', 'status' => self::RESULT_STATE[ (string) ( $r['state'] ?? 'compiled' ) ] ?? 'compiled', 'computed_at' => self::d( $r['compiled_at'] ?? null ) ];
        }
        $incomplete = count( array_filter( $rows( 'subject_results' ), static fn ( array $r ): bool => self::is_incomplete( $r ) ) );
        if ( $incomplete ) {
            $notes[] = "$incomplete compiled result(s) were marked incomplete on the platform (a score was missing). The plugin has no such mark and grades whatever total exists, so each carries a note in its remark box.";
        }
        if ( $dropped ) {
            $notes[] = "$dropped compiled subject result(s) pointed at something not in the file and were left out.";
        }

        // ── term results: remarks, attendance and the approval trail. The platform leaves a summary's totals at zero and keeps the figures on the
        // subject results, so a total, average, subject count and position are worked out from those when the summary has none.
        $perTerm = [];
        foreach ( $out['subject_results'] as $sr ) {
            $perTerm[ $sr['student_id'] . '|' . $sr['term_id'] ][] = (float) $sr['total'];
        }
        $termTotals = [];
        foreach ( $perTerm as $key => $list ) {
            $termTotals[ $key ] = array_sum( $list );
        }
        $rankIn = [];
        foreach ( $rows( 'term_summaries' ) as $r ) {
            $rankIn[ (int) $r['term_id'] . '|' . (int) ( $classOf[ (int) $r['student_id'] ][ (int) $r['session_id'] ] ?? 0 ) ][] = $termTotals[ (int) $r['student_id'] . '|' . (int) $r['term_id'] ] ?? 0.0;
        }
        $dropped = 0;
        foreach ( $rows( 'term_summaries' ) as $r ) {
            $cls = $classOf[ (int) $r['student_id'] ][ (int) $r['session_id'] ] ?? ( isset( $r['class_id'] ) ? (int) $r['class_id'] : null );
            if ( ! $inFile( $r['student_id'], $students ) || ! $inFile( $r['session_id'], $sessions ) || ! $inFile( $r['term_id'], $terms ) || $cls === null ) {
                $dropped++;
                continue;
            }
            $key     = (int) $r['student_id'] . '|' . (int) $r['term_id'];
            $offered = (int) ( $r['subjects_offered'] ?? 0 ) ?: count( $perTerm[ $key ] ?? [] );
            $total   = (float) ( $r['total_score'] ?? 0 ) ?: (float) ( $termTotals[ $key ] ?? 0 );
            $average = (float) ( $r['average_score'] ?? 0 ) ?: ( $offered > 0 ? $total / $offered : 0.0 );
            $cohort  = $rankIn[ (int) $r['term_id'] . '|' . $cls ] ?? [];
            $out['term_results'][] = [ 'id' => (int) $r['id'], 'school_id' => 0, 'student_id' => (int) $r['student_id'], 'class_id' => $cls, 'session_id' => (int) $r['session_id'], 'term_id' => (int) $r['term_id'],
                'subjects_offered' => $offered, 'total_score' => round( $total, 2 ), 'average_score' => round( $average, 2 ),
                'class_position' => (int) ( $r['class_position'] ?? 0 ) ?: ( $cohort ? 1 + count( array_filter( $cohort, static fn ( $t ): bool => $t > $total ) ) : 0 ),
                'class_size' => (int) ( $r['class_size'] ?? 0 ) ?: count( $cohort ),
                'class_teacher_remark' => (string) ( $r['class_teacher_remark'] ?? '' ), 'principal_remark' => (string) ( $r['principal_remark'] ?? '' ),
                'days_present' => (int) ( $r['days_present'] ?? 0 ), 'days_total' => (int) ( $r['days_total'] ?? 0 ),
                'status' => self::SUMMARY_STATE[ (string) ( $r['status'] ?? 'draft' ) ] ?? 'draft', 'submitted_by' => null, 'submitted_at' => self::d( $r['submitted_at'] ?? null ),
                'approved_by' => null, 'approved_at' => self::d( $r['approved_at'] ?? null ), 'published_at' => self::d( $r['published_at'] ?? null ) ];
        }
        if ( $dropped ) {
            $notes[] = "$dropped term summary row(s) pointed at something not in the file and were left out.";
        }
    }

    /** The platform withholds grade and rank from a result compiled while a score was missing. */
    private static function is_incomplete( array $r ): bool {
        return array_key_exists( 'complete', $r ) && ! self::b( $r['complete'] );
    }

    /** What WordPress itself would keep of a login: it drops slashes and anything it cannot store. The name is never empty. */
    private static function wp_login( string $name, string $fallback ): string {
        $clean = preg_replace( '/[^A-Za-z0-9 _.\-@]/', '', $name ) ?? '';
        $clean = trim( $clean );

        return $clean === '' ? $fallback : $clean;
    }

    /** A lower-case, dash-separated slug, as the plugin's own placeholder addresses are. */
    private static function slug( string $text ): string {
        $slug = strtolower( trim( (string) preg_replace( '/[^a-zA-Z0-9]+/', '-', $text ), '-' ) );

        return $slug === '' ? 'user' : $slug;
    }

    /**
     * Fit every width-limited column of a table's rows. Nothing is trimmed unless it is genuinely too long, and each trim is listed so the
     * school can see it. A host in non-strict mode would otherwise cut the text silently.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<string>              $notes
     * @return list<array<string,mixed>>
     */
    private static function fit( string $table, array $rows, array &$notes ): array {
        foreach ( $rows as $i => $row ) {
            foreach ( self::WIDTH[ $table ] ?? [] as $col => $max ) {
                $v = $row[ $col ] ?? null;
                if ( is_string( $v ) && mb_strlen( $v ) > $max ) {
                    $rows[ $i ][ $col ] = mb_substr( $v, 0, $max );
                    $notes[]            = "In {$table}, the {$col} \"" . mb_substr( $v, 0, 30 ) . "...\" is longer than the plugin can hold ({$max} characters), so it was shortened.";
                }
            }
        }

        return $rows;
    }

    /** A short upper-case code from a name, for the plugin columns that need one the platform does not have. */
    private static function code_of( string $name, int $max, array &$seen ): string {
        $base = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]+/', '', $name ) );
        $base = $base === '' ? 'X' : substr( $base, 0, $max );
        $code = $base;
        for ( $i = 2; isset( $seen[ $code ] ); $i++ ) {
            $suffix = (string) $i;
            $code   = substr( $base, 0, $max - strlen( $suffix ) ) . $suffix;
        }
        $seen[ $code ] = true;

        return $code;
    }

    private static function s( $v ): ?string {
        return $v === null || trim( (string) $v ) === '' ? null : trim( (string) $v );
    }

    private static function link( $v ): ?int {
        $n = is_numeric( $v ) ? (int) $v : 0;

        return $n === 0 ? null : $n;
    }

    private static function b( $v ): bool {
        return $v === true || $v === 1 || $v === '1' || $v === 'true';
    }

    private static function d( $v ): ?string {
        $s = self::s( $v );

        return $s === null ? null : substr( $s, 0, 10 );
    }
}
