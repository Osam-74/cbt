<?php

namespace EduCBTPro\Backup;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * What a school backup contains, in what order, and how each column is treated.
 *
 * This is a declarative description, read by both the exporter and the restorer, so the two can never
 * disagree about the shape of a school. Table names are WITHOUT the "{$wpdb->prefix}educbt_" prefix.
 *
 * Column rules (anything not listed is copied verbatim):
 *   pk      the row's own id. A restore gives every row a NEW id and remembers old => new.
 *   school  the school id. Replaced by the id of the school being created.
 *   ref     another table's id: remapped through that table's old => new map. 'null' => may be empty.
 *   user    a WordPress user id: remapped to the NEW WordPress user created on restore.
 *   file    a URL to a file in wp-content/uploads: the file is embedded in the backup and re-saved.
 *   strip   a credential or live token: replaced with a fixed value, never carried.
 *   fresh   a live token that must be unique: replaced with a NEW random value, never carried.
 *   ids     a JSON list of ids of another table, remapped inside the JSON.
 *
 * ORDER IS INSERT ORDER: every table appears after every table it references. A test proves this.
 */
final class Registry {

    public const FORMAT         = 'educbt-wp-school-backup';
    public const FORMAT_VERSION = 1;

    /** The school's own row. Restored by creating a NEW school, never by overwriting one. */
    public const SCHOOL_TABLE = 'schools';

    /**
     * Columns of the school row that identify it, or that only the platform administrator may set, and are therefore
     * never copied. A restore creates a NEW school, so it must not carry a design the administrator assigned to the old
     * one, and a tampered backup file must not be able to pick one. A restored school prints with the site default.
     */
    public const SCHOOL_STRIP = [ 'id', 'school_code', 'subdomain', 'custom_domain', 'created_at', 'updated_at', 'report_template', 'transcript_template', 'broadsheet_template' ];

    /** School row columns that hold a file. */
    public const SCHOOL_FILES = [ 'logo', 'principal_photo' ];

    /**
     * @return array<string,array{about:string,cols:array<string,array<string,mixed>>}>
     */
    public static function tables(): array {
        $pk     = [ 'rule' => 'pk' ];
        $school = [ 'rule' => 'school' ];
        $ref    = static fn ( string $t, bool $null = false ): array => [ 'rule' => 'ref', 'table' => $t, 'null' => $null ];
        $user   = static fn ( bool $null = true ): array => [ 'rule' => 'user', 'null' => $null ];
        $file   = [ 'rule' => 'file' ];
        $ids    = static fn ( string $t ): array => [ 'rule' => 'ids', 'table' => $t ];

        return [
            // ── Structure ──────────────────────────────────────────────
            'academic_sessions'     => [ 'about' => 'Academic sessions', 'cols' => [ 'id' => $pk, 'school_id' => $school ] ],
            'terms'                 => [ 'about' => 'Terms of each session', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'session_id' => $ref( 'academic_sessions' ) ] ],
            'class_levels'          => [ 'about' => 'Year groups', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'next_level_id' => $ref( 'class_levels', true ) ], 'self' => [ 'next_level_id' ] ],
            'departments'           => [ 'about' => 'Senior school departments', 'cols' => [ 'id' => $pk, 'school_id' => $school ] ],
            'classes'               => [ 'about' => 'Class arms', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'level_id' => $ref( 'class_levels', true ), 'department_id' => $ref( 'departments', true ) ] ],
            'subjects'              => [ 'about' => 'Subjects (original list)', 'cols' => [ 'id' => $pk, 'school_id' => $school ] ],
            'subjects_v2'           => [ 'about' => 'Subjects', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'department_id' => $ref( 'departments', true ), 'legacy_subject_id' => $ref( 'subjects', true ) ] ],
            'class_subjects'        => [ 'about' => 'Subjects offered by each year group', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'level_id' => $ref( 'class_levels' ), 'department_id' => $ref( 'departments', true ), 'subject_id' => $ref( 'subjects_v2' ) ] ],
            'assessment_components' => [ 'about' => 'CA and exam components', 'cols' => [ 'id' => $pk, 'school_id' => $school ] ],
            'grading_scales'        => [ 'about' => 'Grading scales', 'cols' => [ 'id' => $pk, 'school_id' => $school ] ],
            // No school_id of its own: it belongs to a school through its scale.
            'grade_bands'           => [ 'about' => 'Grade bands of each scale', 'via' => [ 'column' => 'scale_id', 'table' => 'grading_scales' ], 'cols' => [ 'id' => $pk, 'scale_id' => $ref( 'grading_scales' ) ] ],
            'remark_ranges'         => [ 'about' => 'Report remark ranges', 'cols' => [ 'id' => $pk, 'school_id' => $school ] ],

            // ── People ─────────────────────────────────────────────────
            'users'                 => [ 'about' => 'Plugin logins', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'wp_user_id' => $user( false ) ] ],
            'staff'                 => [ 'about' => 'Teachers and office staff', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'wp_user_id' => $user(), 'photo' => $file, 'legacy_teacher_id' => [ 'rule' => 'clear' ] ] ],
            'teachers'              => [ 'about' => 'Teachers (original list)', 'cols' => [ 'id' => $pk, 'school_id' => $school ] ],
            'staff_assignments'     => [ 'about' => 'Teaching duties', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'staff_id' => $ref( 'staff' ), 'class_id' => $ref( 'classes', true ), 'subject_id' => $ref( 'subjects_v2', true ), 'department_id' => $ref( 'departments', true ), 'session_id' => $ref( 'academic_sessions', true ) ] ],
            'signatures'            => [ 'about' => 'Signatures printed on report cards', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'staff_id' => $ref( 'staff', true ) ] ],
            'students'              => [ 'about' => 'Students', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'wp_user_id' => $user(), 'passport_photo' => $file ] ],
            'enrollments'           => [ 'about' => 'Class of each student per session', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'student_id' => $ref( 'students' ), 'class_id' => $ref( 'classes' ), 'session_id' => $ref( 'academic_sessions' ), 'department_id' => $ref( 'departments', true ) ] ],
            'student_subjects'      => [ 'about' => 'Subjects each student registered for', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'student_id' => $ref( 'students' ), 'subject_id' => $ref( 'subjects_v2' ), 'session_id' => $ref( 'academic_sessions' ) ] ],
            'guardians'             => [ 'about' => 'Parents and guardians', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'wp_user_id' => $user(), 'invite_token' => [ 'rule' => 'strip', 'value' => '' ] ] ],
            'guardian_student'      => [ 'about' => 'Which guardian belongs to which student', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'guardian_id' => $ref( 'guardians' ), 'student_id' => $ref( 'students' ) ] ],

            // ── Questions ──────────────────────────────────────────────
            'exam_series'           => [ 'about' => 'CA tests and examination series', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'session_id' => $ref( 'academic_sessions', true ), 'term_id' => $ref( 'terms', true ), 'component_id' => $ref( 'assessment_components', true ), 'created_by' => $user() ] ],
            'question_sets'         => [ 'about' => 'Question sets', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'session_id' => $ref( 'academic_sessions', true ), 'term_id' => $ref( 'terms', true ), 'subject_id' => $ref( 'subjects_v2', true ), 'level_id' => $ref( 'class_levels', true ), 'department_id' => $ref( 'departments', true ), 'class_id' => $ref( 'classes', true ), 'teacher_id' => $ref( 'staff', true ), 'series_id' => $ref( 'exam_series', true ), 'submitted_by' => $user(), 'reviewed_by' => $user() ] ],
            'passages'              => [ 'about' => 'Comprehension passages', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'subject_id' => $ref( 'subjects_v2', true ), 'author_staff_id' => $ref( 'staff', true ), 'image' => $file ] ],
            'questions'             => [ 'about' => 'Questions', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'question_set_id' => $ref( 'question_sets', true ), 'subject_id' => $ref( 'subjects_v2', true ), 'passage_id' => $ref( 'passages', true ), 'parent_id' => $ref( 'questions', true ), 'created_by_staff' => $ref( 'staff', true ), 'reviewed_by' => $user(), 'image_reference' => $file ], 'self' => [ 'parent_id' ] ],
            'question_options'      => [ 'about' => 'Answer options', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'question_id' => $ref( 'questions' ), 'option_image' => $file ] ],
            'question_sub_items'    => [ 'about' => 'Parts of theory questions', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'question_id' => $ref( 'questions' ) ] ],
            'question_drafts'       => [ 'about' => 'Unpublished imported questions', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'author_staff_id' => $ref( 'staff', true ), 'subject_id' => $ref( 'subjects_v2', true ), 'published_question_id' => $ref( 'questions', true ) ] ],

            // ── Exams ──────────────────────────────────────────────────
            'exam_papers'           => [ 'about' => 'Scheduled exam papers', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'series_id' => $ref( 'exam_series', true ), 'subject_id' => $ref( 'subjects_v2', true ), 'class_id' => $ref( 'classes', true ), 'level_id' => $ref( 'class_levels', true ), 'department_id' => $ref( 'departments', true ), 'created_by_staff' => $ref( 'staff', true ), 'legacy_exam_id' => [ 'rule' => 'clear' ], 'access_code' => [ 'rule' => 'strip', 'value' => '' ] ] ],
            'paper_questions'       => [ 'about' => 'Questions on each paper', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'paper_id' => $ref( 'exam_papers' ), 'question_id' => $ref( 'questions' ) ] ],
            'paper_invigilators'    => [ 'about' => 'Invigilators of each paper', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'paper_id' => $ref( 'exam_papers' ), 'staff_id' => $ref( 'staff' ) ] ],
            'exams'                 => [ 'about' => 'Exams (original)', 'cols' => [ 'id' => $pk, 'school_id' => $school ] ],
            'exam_questions'        => [ 'about' => 'Questions of each original exam', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'exam_id' => $ref( 'exams' ), 'question_id' => $ref( 'questions' ) ] ],
            'exam_timetables'       => [ 'about' => 'Exam timetable (original)', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'exam_id' => $ref( 'exams', true ) ] ],

            // ── Sittings and results ───────────────────────────────────
            'attempts'              => [ 'about' => 'Student exam sittings', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'paper_id' => $ref( 'exam_papers' ), 'student_id' => $ref( 'students' ), 'enrollment_id' => $ref( 'enrollments', true ), 'question_order' => $ids( 'questions' ), 'session_token' => [ 'rule' => 'fresh' ], 'legacy_attempt_id' => [ 'rule' => 'clear' ] ] ],
            'attempt_answers'       => [ 'about' => 'Answers given in each sitting', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'attempt_id' => $ref( 'attempts' ), 'question_id' => $ref( 'questions' ), 'option_id' => $ref( 'question_options', true ) ] ],
            'attempt_events'        => [ 'about' => 'Integrity events during sittings', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'attempt_id' => $ref( 'attempts' ) ] ],
            'exam_attempts'         => [ 'about' => 'Student sittings (original)', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'exam_id' => $ref( 'exams' ), 'student_id' => $ref( 'students' ), 'question_order' => $ids( 'questions' ), 'session_key' => [ 'rule' => 'fresh' ] ] ],
            'exam_integrity_events' => [ 'about' => 'Integrity events (original)', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'attempt_id' => $ref( 'exam_attempts', true ), 'exam_id' => $ref( 'exams', true ), 'student_id' => $ref( 'students', true ) ] ],
            'results'               => [ 'about' => 'Results (original)', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'exam_id' => $ref( 'exams', true ), 'exam_attempt_id' => $ref( 'exam_attempts', true ), 'student_id' => $ref( 'students' ) ] ],
            'assessment_scores'     => [ 'about' => 'CA and exam scores', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'student_id' => $ref( 'students' ), 'subject_id' => $ref( 'subjects_v2' ), 'class_id' => $ref( 'classes', true ), 'session_id' => $ref( 'academic_sessions' ), 'term_id' => $ref( 'terms' ), 'component_id' => $ref( 'assessment_components' ), 'attempt_id' => $ref( 'attempts', true ), 'entered_by' => $user() ] ],
            'subject_results'       => [ 'about' => 'Compiled subject results', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'student_id' => $ref( 'students' ), 'subject_id' => $ref( 'subjects_v2' ), 'class_id' => $ref( 'classes', true ), 'session_id' => $ref( 'academic_sessions' ), 'term_id' => $ref( 'terms' ) ] ],
            'term_results'          => [ 'about' => 'Term totals, positions and remarks', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'student_id' => $ref( 'students' ), 'class_id' => $ref( 'classes', true ), 'session_id' => $ref( 'academic_sessions' ), 'term_id' => $ref( 'terms' ), 'submitted_by' => $user(), 'approved_by' => $user() ] ],
            'promotion_batches'     => [ 'about' => 'Promotion runs', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'from_session_id' => $ref( 'academic_sessions', true ), 'to_session_id' => $ref( 'academic_sessions', true ), 'level_id' => $ref( 'class_levels', true ), 'created_by' => $user(), 'committed_by' => $user() ] ],
            'promotion_decisions'   => [ 'about' => 'Promotion decision per student', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'batch_id' => $ref( 'promotion_batches' ), 'student_id' => $ref( 'students' ), 'from_class_id' => $ref( 'classes', true ), 'to_class_id' => $ref( 'classes', true ), 'overridden_by' => $user() ] ],
            'promotions'            => [ 'about' => 'Promotions (original)', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'student_id' => $ref( 'students' ) ] ],
            'transcripts'           => [ 'about' => 'Issued transcripts', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'student_id' => $ref( 'students' ), 'issued_by' => $user() ] ],

            // ── Communication ──────────────────────────────────────────
            'announcements'         => [ 'about' => 'Announcements', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'created_by' => $user() ] ],
            'message_threads'       => [ 'about' => 'Message threads', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'created_by' => $user(), 'participants' => [ 'rule' => 'userids' ] ] ],
            'messages'              => [ 'about' => 'Messages', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'thread_id' => $ref( 'message_threads' ), 'sender_user_id' => $user() ] ],
            'notifications'         => [ 'about' => 'Notifications', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'user_id' => $user( false ) ] ],

            // ── Calendar and timetable (3.32.0) ────────────────────────
            // Examinations are never stored here: the calendar reads exam papers live, so nothing is duplicated.
            'academic_calendars'    => [ 'about' => 'Academic calendar of each session', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'session_id' => $ref( 'academic_sessions' ), 'published_by' => $user(), 'share_token' => [ 'rule' => 'fresh' ] ] ],
            'calendar_events'       => [ 'about' => 'Calendar events', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'session_id' => $ref( 'academic_sessions' ), 'warning_overridden_by' => $user(), 'created_by' => $user() ] ],
            'calendar_event_classes' => [ 'about' => 'Classes a calendar event applies to', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'event_id' => $ref( 'calendar_events' ), 'class_id' => $ref( 'classes' ) ] ],
            'timetable_periods'     => [ 'about' => 'Timetable periods and breaks', 'cols' => [ 'id' => $pk, 'school_id' => $school ] ],
            'timetable_lessons'     => [ 'about' => 'Class teaching timetable', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'session_id' => $ref( 'academic_sessions' ), 'class_id' => $ref( 'classes' ), 'period_id' => $ref( 'timetable_periods' ), 'subject_id' => $ref( 'subjects_v2' ), 'staff_id' => $ref( 'staff', true ), 'created_by' => $user() ] ],
            'timetable_publication' => [ 'about' => 'Which class timetables are published', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'session_id' => $ref( 'academic_sessions' ), 'class_id' => $ref( 'classes' ), 'published_by' => $user() ] ],
            'message_reads'         => [ 'about' => 'Which messages each person has read', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'thread_id' => $ref( 'message_threads' ), 'user_id' => $user( false ) ] ],

            // ── History ────────────────────────────────────────────────
            // object_id points at many kinds of row under inconsistent names, so it is cleared on restore:
            // a wrong link is worse than none. The readable before/after of every entry is kept.
            'audit_logs'            => [ 'about' => 'Activity log', 'cols' => [ 'id' => $pk, 'school_id' => $school, 'user_id' => $user(), 'object_id' => [ 'rule' => 'clear' ] ] ],
        ];
    }

    /**
     * Tables that exist in the plugin but are deliberately NOT part of a school backup, with the reason.
     * A test insists every plugin table is either listed above or here, so a new table cannot be forgotten.
     *
     * @return array<string,string>
     */
    public static function excluded(): array {
        return [
            'schools'         => 'The school row itself: written separately, as a NEW school.',
            'tenants'         => 'Install-level tenant labels, recreated for the new school.',
            'licenses'        => 'Licence keys belong to the install, never to a backup file.',
            'email_queue'     => 'Pending mail: sending it again from a restore would email people twice.',
            'migration_map'   => 'Bookkeeping from the original WordPress import, meaningless elsewhere.',
            'trial_questions' => 'Public practice questions shared by every school.',
            'trial_attempts'  => 'Anonymous practice sittings, not school data.',
        ];
    }

    /** Table names in insert order. */
    public static function order(): array {
        return array_keys( self::tables() );
    }

    /**
     * Columns that hold a user's password material or live session. Listed so the exporter can prove it
     * never writes them, whatever the table is.
     */
    /**
     * Tables that no other table points at. Their new ids never have to be remembered, so their rows can be added many
     * at a time. This is where nearly all the volume is (activity logs, scores, results, answers).
     *
     * @return array<string,true>
     */
    public static function leaves(): array {
        static $leaves = null;

        if ( $leaves !== null ) {
            return $leaves;
        }

        $tables  = self::tables();
        $pointed = [];

        foreach ( $tables as $def ) {
            foreach ( $def['cols'] as $rule ) {
                if ( isset( $rule['table'] ) ) {
                    $pointed[ $rule['table'] ] = true;   // ref, ids
                }
            }
            if ( isset( $def['via']['table'] ) ) {
                $pointed[ $def['via']['table'] ] = true;
            }
        }

        $leaves = [];
        foreach ( array_keys( $tables ) as $name ) {
            if ( ! isset( $pointed[ $name ] ) && ! self::has_self_link( $tables[ $name ], $name ) ) {
                $leaves[ $name ] = true;
            }
        }

        return $leaves;
    }

    private static function has_self_link( array $def, string $name ): bool {
        foreach ( $def['cols'] as $rule ) {
            if ( ( $rule['table'] ?? '' ) === $name ) {
                return true;
            }
        }

        return false;
    }

    public const FORBIDDEN_COLUMNS = [ 'user_pass', 'user_activation_key', 'session_tokens', 'two_factor_secret', 'totp_secret' ];
}
