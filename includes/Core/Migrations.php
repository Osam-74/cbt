<?php

namespace EduCBTPro\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * PHASE 1 — migration registry.
 *
 * MigrationManager already existed but nothing was ever registered with it;
 * activation called create_tables() directly, so there was no version history and
 * no way to run a data migration exactly once. This class supplies the ordered map.
 *
 * Schema changes and data backfills are deliberately separate versions. A schema
 * step is fast and safe to rerun; a backfill over 500 students and thousands of
 * questions is neither, and must be resumable on its own.
 */
class Migrations {

    /**
     * Run every migration newer than the stored schema version.
     *
     * This method was missing entirely from the plugin backup this repo started
     * from — Plugin::maybe_upgrade() / run_activation() call Migrations::run()
     * expecting an array of applied versions back, but there was no run() here,
     * only register(). That is a fatal "call to undefined method" — caught
     * silently by the \Throwable catch around it and error_log()'d, so no
     * migration EVER actually ran on an existing install; every ensure_column()
     * added since is dead code until this exists. Restored to the obvious shape:
     * build the registry, hand it to MigrationManager, run it.
     *
     * @return string[] Versions that were applied, oldest to newest.
     */
    public static function run(): array {
        $manager = new MigrationManager();
        self::register( $manager );

        return $manager->run();
    }

    public static function register( MigrationManager $manager ): void {

        // 1.0.0 — the v1 tables, as they shipped. Retained so an existing install
        // records a truthful starting version rather than jumping straight to 2.x.
        $manager->register( '1.0.0', static function (): void {
            ( new TenantContext() )->create_tables();
        } );

        // 2.0.0 — the relational v2 tables, created alongside v1. Non-destructive.
        $manager->register( '2.0.0', static function (): void {
            Schema::install();
        } );

        // 2.0.1 — seed academic defaults, then migrate v1 string data into v2 rows.
        $manager->register( '2.0.1', static function ( $wpdb ): void {
            $schools = (array) $wpdb->get_col( 'SELECT id FROM ' . $wpdb->prefix . 'educbt_schools' );

            $backfill = new Backfill();
            $reports  = [];

            foreach ( $schools as $school_id ) {
                $reports[ absint( $school_id ) ] = $backfill->run( absint( $school_id ) );
            }

            // Kept so an administrator can inspect what could not be mapped rather
            // than discovering it mid-term.
            update_option( 'educbt_backfill_report', $reports, false );
        } );

        // 2.1.2 — Re-open exam prep for every school. A prior version defaulted
        // exam_prep_enabled to false in default_academic_settings(), so the act
        // of adding the academic_settings column (or saving settings after an
        // update) silently closed question submission. This sets it back to true
        // for all existing schools, exactly once.
        $manager->register( '2.1.2', static function ( $wpdb ): void {
            $schools = (array) $wpdb->get_col( 'SELECT id FROM ' . $wpdb->prefix . 'educbt_schools' );
            $svc     = new \EduCBTPro\Services\SchoolService();

            foreach ( $schools as $sid ) {
                $svc->set_exam_prep_enabled( absint( $sid ), true );
            }
        } );

        // 3.1.2 — Clean up theory questions that have stale option rows. The
        // create() and CSV import paths were not branching on question_type, so
        // written questions landed in the bank with empty A-D options attached.
        // This removes those phantom options so the bank renders correctly.
        $manager->register( '3.1.2', static function ( $wpdb ): void {
            $questions = $wpdb->prefix . 'educbt_questions';
            $options   = \EduCBTPro\Core\Schema::table( 'question_options' );

            // Get all theory question IDs
            $theory_ids = (array) $wpdb->get_col(
                "SELECT id FROM {$questions} WHERE question_type = 'theory'"
            );

            if ( empty( $theory_ids ) ) {
                return;
            }

            $id_list = implode( ',', array_map( 'absint', $theory_ids ) );

            $wpdb->query( "DELETE FROM {$options} WHERE question_id IN ({$id_list})" );
        } );

        // 3.1.3 — exam_papers gained no column to record which staff member created
        // a CA test. The teacher dashboard needed one to show "my tests", so this
        // adds it retroactively rather than guessing at an existing column that was
        // never there.
        $manager->register( '3.1.3', static function ( $wpdb ): void {
            $papers = \EduCBTPro\Core\Schema::table( 'exam_papers' );

            $exists = $wpdb->get_col( "SHOW COLUMNS FROM {$papers} LIKE 'created_by_staff'" );

            if ( empty( $exists ) ) {
                $wpdb->query( "ALTER TABLE {$papers} ADD COLUMN created_by_staff bigint(20) unsigned DEFAULT NULL AFTER legacy_exam_id" );
                $wpdb->query( "ALTER TABLE {$papers} ADD KEY created_by_staff (school_id, created_by_staff)" );
            }
        } );

        // 3.2.0 — Question Bank rebuild. New tables: question_sets, question_sub_items.
        // The v1 questions table gains a question_set_id column linking it to a set.
        // This is the data model that makes the spec's resume/submit lifecycle work.
        $manager->register( '3.2.0', static function ( $wpdb ): void {
            // Install the new v2 tables.
            \EduCBTPro\Core\Schema::install();

            // Add question_set_id to the v1 questions table.
            $questions = $wpdb->prefix . 'educbt_questions';

            $has_col = $wpdb->get_col( "SHOW COLUMNS FROM {$questions} LIKE 'question_set_id'" );

            if ( empty( $has_col ) ) {
                $wpdb->query( "ALTER TABLE {$questions} ADD COLUMN question_set_id bigint(20) unsigned DEFAULT NULL AFTER id" );
                $wpdb->query( "ALTER TABLE {$questions} ADD KEY question_set_id (question_set_id)" );
            }

            // Add sequence column for ordering within a set.
            $has_seq = $wpdb->get_col( "SHOW COLUMNS FROM {$questions} LIKE 'sequence'" );

            if ( empty( $has_seq ) ) {
                $wpdb->query( "ALTER TABLE {$questions} ADD COLUMN sequence int(11) NOT NULL DEFAULT 0 AFTER question_set_id" );
            }

            // Add source_method column (manual/paste/import).
            $has_src = $wpdb->get_col( "SHOW COLUMNS FROM {$questions} LIKE 'source_method'" );

            if ( empty( $has_src ) ) {
                $wpdb->query( "ALTER TABLE {$questions} ADD COLUMN source_method varchar(20) NOT NULL DEFAULT 'manual' AFTER sequence" );
            }

            // Add marking_guide column for theory questions.
            $has_guide = $wpdb->get_col( "SHOW COLUMNS FROM {$questions} LIKE 'marking_guide'" );

            if ( empty( $has_guide ) ) {
                $wpdb->query( "ALTER TABLE {$questions} ADD COLUMN marking_guide longtext DEFAULT NULL AFTER explanations" );
            }

            // Add reviewer_comment for per-question review feedback.
            $has_rc = $wpdb->get_col( "SHOW COLUMNS FROM {$questions} LIKE 'reviewer_comment'" );

            if ( empty( $has_rc ) ) {
                $wpdb->query( "ALTER TABLE {$questions} ADD COLUMN reviewer_comment text DEFAULT NULL AFTER marking_guide" );
            }
        } );

        // 3.2.6 — schema catch-up for the question bank.
        //
        // The 3.2.0 columns only landed if maybe_upgrade() happened to notice a
        // PHASE_VERSION change on that release. Where it did not, the questions
        // table was left without question_set_id / sequence / source_method, and
        // $wpdb->insert() then refused the row before it ever reached MySQL —
        // which the browser could only report as "Save failed".
        //
        // Every step is a no-op when the column already exists, so this is safe
        // to run against a healthy install.
        $manager->register( '3.2.6', static function ( $wpdb ): void {
            Schema::install();
            ( new TenantContext() )->create_tables();

            $questions = $wpdb->prefix . 'educbt_questions';

            $columns = [
                'question_set_id'  => 'bigint(20) unsigned DEFAULT NULL',
                'sequence'         => 'int(11) NOT NULL DEFAULT 0',
                'source_method'    => "varchar(20) NOT NULL DEFAULT 'manual'",
                'marking_guide'    => 'longtext DEFAULT NULL',
                'reviewer_comment' => 'text DEFAULT NULL',
            ];

            foreach ( $columns as $column => $definition ) {
                $exists = $wpdb->get_col( "SHOW COLUMNS FROM {$questions} LIKE '{$column}'" );

                if ( empty( $exists ) ) {
                    $wpdb->query( "ALTER TABLE {$questions} ADD COLUMN {$column} {$definition}" );
                }
            }
        } );

        // 3.2.9 — repair duplicated answer options.
        //
        // Questions written while the answer key was mapped by a shifted array
        // index ended up with their option list written more than once, showing
        // as A-H with two options marked correct. Collapse each question back to
        // one row per distinct option text, renumber the keys, and leave exactly
        // one correct answer standing.
        $manager->register( '3.2.9', static function ( $wpdb ): void {
            $options = Schema::table( 'question_options' );

            $question_ids = (array) $wpdb->get_col(
                "SELECT question_id FROM {$options} GROUP BY question_id HAVING COUNT(*) > 1"
            );

            foreach ( $question_ids as $qid ) {
                $qid = absint( $qid );
                if ( $qid <= 0 ) {
                    continue;
                }

                $rows = (array) $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT id, option_text, is_correct FROM {$options}
                         WHERE question_id = %d ORDER BY sort_order ASC, id ASC",
                        $qid
                    ),
                    ARRAY_A
                );

                $seen    = [];
                $keep    = [];
                $delete  = [];
                $correct = 0;

                foreach ( $rows as $row ) {
                    $fingerprint = strtolower( trim( (string) $row['option_text'] ) );

                    if ( $fingerprint === '' || isset( $seen[ $fingerprint ] ) ) {
                        $delete[] = absint( $row['id'] );
                        continue;
                    }

                    $seen[ $fingerprint ] = true;
                    $keep[]               = $row;

                    if ( absint( $row['is_correct'] ) === 1 ) {
                        $correct++;
                    }
                }

                if ( ! empty( $delete ) ) {
                    $wpdb->query( 'DELETE FROM ' . $options . ' WHERE id IN (' . implode( ',', array_map( 'absint', $delete ) ) . ')' );
                }

                // Renumber keys, and keep only the FIRST correct answer.
                $sort       = 0;
                $kept_first = false;

                foreach ( $keep as $row ) {
                    $is_correct = absint( $row['is_correct'] ) === 1 && ! $kept_first;
                    if ( $is_correct ) {
                        $kept_first = true;
                    }

                    $wpdb->update(
                        $options,
                        [
                            'option_key' => chr( 65 + $sort ),
                            'sort_order' => $sort,
                            'is_correct' => $is_correct ? 1 : 0,
                        ],
                        [ 'id' => absint( $row['id'] ) ],
                        [ '%s', '%d', '%d' ],
                        [ '%d' ]
                    );
                    $sort++;
                }
            }
        } );

        // 3.4.0 — question sets move from class arms to class LEVEL + department.
        //
        // JS1 A and JS1 B sit the same paper, so a set keyed on class_id made a
        // teacher enter identical questions once per arm and produced a review queue
        // full of duplicates. After this, one set covers the whole level (and, for
        // senior classes, the department).
        //
        // Existing per-arm sets are merged: the lowest id survives, every question
        // from its siblings is re-pointed at it, and the emptied siblings are
        // dropped. Questions are moved rather than deleted — nobody's work is lost.
        $manager->register( '3.4.0', static function ( $wpdb ): void {
            $sets      = Schema::table( 'question_sets' );
            $classes   = Schema::table( 'classes' );
            $questions = $wpdb->prefix . 'educbt_questions';

            foreach ( [ 'level_id', 'department_id' ] as $column ) {
                $exists = $wpdb->get_col( "SHOW COLUMNS FROM {$sets} LIKE '{$column}'" );
                if ( empty( $exists ) ) {
                    $wpdb->query( "ALTER TABLE {$sets} ADD COLUMN {$column} bigint(20) unsigned NOT NULL DEFAULT 0" );
                }
            }

            // Backfill from the arm each set was created against.
            $wpdb->query(
                "UPDATE {$sets} s
                 INNER JOIN {$classes} c ON c.id = s.class_id
                 SET s.level_id = c.level_id,
                     s.department_id = COALESCE(c.department_id, 0)
                 WHERE s.level_id = 0"
            );

            // Merge the arms that have now collapsed onto one another.
            $groups = (array) $wpdb->get_results(
                "SELECT school_id, session_id, term_id, subject_id, level_id, department_id, exam_type,
                        MIN(id) AS keep_id, COUNT(*) AS total
                 FROM {$sets}
                 WHERE level_id > 0
                 GROUP BY school_id, session_id, term_id, subject_id, level_id, department_id, exam_type
                 HAVING COUNT(*) > 1",
                ARRAY_A
            );

            foreach ( $groups as $group ) {
                $keep = absint( $group['keep_id'] );

                $siblings = (array) $wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT id FROM {$sets}
                         WHERE school_id = %d AND session_id = %d
                           AND COALESCE(term_id,0) = %d AND subject_id = %d
                           AND level_id = %d AND department_id = %d AND exam_type = %s
                           AND id <> %d",
                        absint( $group['school_id'] ),
                        absint( $group['session_id'] ),
                        absint( $group['term_id'] ),
                        absint( $group['subject_id'] ),
                        absint( $group['level_id'] ),
                        absint( $group['department_id'] ),
                        (string) $group['exam_type'],
                        $keep
                    )
                );

                foreach ( $siblings as $sibling ) {
                    $sibling = absint( $sibling );
                    if ( $sibling <= 0 ) {
                        continue;
                    }

                    // Continue the surviving set's numbering rather than restarting.
                    $offset = absint(
                        $wpdb->get_var(
                            $wpdb->prepare( "SELECT COALESCE(MAX(sequence),0) FROM {$questions} WHERE question_set_id = %d", $keep )
                        )
                    );

                    $wpdb->query(
                        $wpdb->prepare(
                            "UPDATE {$questions} SET question_set_id = %d, sequence = sequence + %d WHERE question_set_id = %d",
                            $keep,
                            $offset,
                            $sibling
                        )
                    );

                    $wpdb->query( $wpdb->prepare( "DELETE FROM {$sets} WHERE id = %d", $sibling ) );
                }
            }

            // Swap the identity key over. Dropping first is safe: if the old key is
            // already gone the DROP simply fails and the ADD still runs.
            $wpdb->query( "ALTER TABLE {$sets} DROP INDEX scope" );
            $wpdb->query(
                "ALTER TABLE {$sets}
                 ADD UNIQUE KEY scope (school_id, session_id, term_id, subject_id, level_id, department_id, exam_type)"
            );
        } );

        // 3.5.4 — un-approve work nobody actually reviewed.
        //
        // The approval_status column defaulted to 'approved', so questions arrived
        // pre-approved. The approval screen then showed a queue where everything was
        // already green and there was nothing left for a principal to decide.
        //
        // Only rows whose SET has not been through review are reset: anything in an
        // approved or published set is left exactly as it is, so genuine decisions
        // already made are not undone.
        $manager->register( '3.5.4', static function ( $wpdb ): void {
            $questions = $wpdb->prefix . 'educbt_questions';
            $sets      = Schema::table( 'question_sets' );

            $wpdb->query( "ALTER TABLE {$questions} ALTER COLUMN approval_status SET DEFAULT 'pending'" );

            $wpdb->query(
                "UPDATE {$questions} q
                 LEFT JOIN {$sets} s ON s.id = q.question_set_id
                 SET q.approval_status = 'pending', q.reviewed_by = NULL, q.reviewed_at = NULL
                 WHERE q.approval_status = 'approved'
                   AND q.reviewed_by IS NULL
                   AND ( s.id IS NULL OR s.status NOT IN ('approved','published') )"
            );
        } );

        // 3.6.9 — undo GradingWorker's theory zero-out bug.
        //
        // The auto-grading cron's "unanswered option-based question = wrong"
        // fallback matched on option_id IS NULL, which is true for every theory
        // answer (they are stored as answer_text, never as a chosen option) —
        // not just for a genuinely skipped multiple-choice question. So the
        // instant a student submitted a paper with a theory section, every
        // written answer was stamped is_correct = 0, marks_awarded = 0, making
        // it look already marked before any teacher had read a word of it.
        //
        // That is why the marking dashboard could show "Complete" / "Ready for
        // results" on a paper no teacher had touched, and why the per-paper
        // "papers awaiting marking" list — and its "Mark now" link — never
        // showed up: outstanding was always computed as zero.
        //
        // This resets every theory answer back to a genuine "not yet marked"
        // state (is_correct = NULL, marks_awarded = 0) so it reappears in the
        // marking queue for a teacher to actually read and score. Nothing else
        // is touched: objective answers, attempt scores, and the students'
        // written text are all left exactly as they are. A teacher can now mark
        // properly — no exam reset, no resit needed.
        $manager->register( '3.6.9', static function ( $wpdb ): void {
            $answers   = Schema::table( 'attempt_answers' );
            $questions = $wpdb->prefix . 'educbt_questions';

            $wpdb->query(
                "UPDATE {$answers} a
                 INNER JOIN {$questions} q ON q.id = a.question_id
                 SET a.is_correct = NULL, a.marks_awarded = 0
                 WHERE q.question_type = 'theory'"
            );
        } );

        // 3.7.0 — new tables for signatures and remark ranges.
        //
        // These are created by Schema::install() (dbDelta) on activation, but
        // existing installs that upgrade in place need this migration to create
        // them without requiring a deactivation/reactivation cycle.
        $manager->register( '3.7.0', static function ( $wpdb ): void {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $collate = $wpdb->get_charset_collate();

            foreach ( Schema::statements( $collate ) as $sql ) {
                // Only create the new tables — dbDelta will no-op existing ones.
                dbDelta( $sql );
            }
        } );

        // 3.7.1 — seed the five default remark ranges (0–100 in five bands) for
        // every existing school and both roles. Schools that already set up
        // their own ranges are left alone — seed_defaults() checks first.
        $manager->register( '3.7.1', static function ( $wpdb ): void {
            $schools = (array) $wpdb->get_col( 'SELECT id FROM ' . $wpdb->prefix . 'educbt_schools' );
            $svc     = new \EduCBTPro\Services\RemarkService();

            foreach ( $schools as $sid ) {
                $svc->seed_defaults( absint( $sid ), 'class_teacher' );
                $svc->seed_defaults( absint( $sid ), 'principal' );
            }
        } );

        // 3.7.2 — seed defaults for any school created after 3.7.1 ran. The
        // Seeder already calls seed_defaults() for brand-new schools on
        // activation; this catches schools added through admin UI between
        // migrations. Idempotent — skips schools that already have ranges.
        $manager->register( '3.7.2', static function ( $wpdb ): void {
            $schools = (array) $wpdb->get_col( 'SELECT id FROM ' . $wpdb->prefix . 'educbt_schools' );
            $svc     = new \EduCBTPro\Services\RemarkService();

            foreach ( $schools as $sid ) {
                $svc->seed_defaults( absint( $sid ), 'class_teacher' );
                $svc->seed_defaults( absint( $sid ), 'principal' );
            }
        } );

        // 3.11.8 — question images, instructions, WAEC sections.
        //
        // The questions table predates the question-bank UI and gained
        // passage_id and image_reference in an earlier release, but
        // instructions (per-question guidance shown to students) and
        // section_label (for WAEC English section grouping) are new. The
        // question_sets table also needs a waec_mode flag so the composer
        // knows to render the 60-question English structure.
        $manager->register( '3.11.8', static function ( $wpdb ): void {
            $questions = $wpdb->prefix . 'educbt_questions';
            $sets       = Schema::table( 'question_sets' );

            $q_columns = [
                'instructions' => 'text DEFAULT NULL',
                'section_label' => 'varchar(50) NOT NULL DEFAULT ""',
            ];

            foreach ( $q_columns as $column => $definition ) {
                $exists = $wpdb->get_col( "SHOW COLUMNS FROM {$questions} LIKE '{$column}'" );
                if ( empty( $exists ) ) {
                    $wpdb->query( "ALTER TABLE {$questions} ADD COLUMN {$column} {$definition}" );
                }
            }

            $set_columns = [
                'waec_mode' => 'tinyint(1) NOT NULL DEFAULT 0',
            ];

            foreach ( $set_columns as $column => $definition ) {
                $exists = $wpdb->get_col( "SHOW COLUMNS FROM {$sets} LIKE '{$column}'" );
                if ( empty( $exists ) ) {
                    $wpdb->query( "ALTER TABLE {$sets} ADD COLUMN {$column} {$definition}" );
                }
            }
        } );

        // 12.2.0 — objective_per_student column on exam_papers. Stores how many
        // objective questions each student should see, separate from the theory
        // count. Without this column, build_question_order() falls back to
        // question_count - theory_count, which undercounts by theory_min
        // (e.g. 24 - 5 = 19 instead of 20).
        $manager->register( '12.2.0', static function ( $wpdb ): void {
            $papers = \EduCBTPro\Core\Schema::table( 'exam_papers' );

            $exists = $wpdb->get_col( "SHOW COLUMNS FROM {$papers} LIKE 'objective_per_student'" );

            if ( empty( $exists ) ) {
                $wpdb->query( "ALTER TABLE {$papers} ADD COLUMN objective_per_student int(11) NOT NULL DEFAULT 0 AFTER delivery_mode" );
            }
        } );

        // 12.3.0 — Add series_id to question_sets and update the scope unique key.
        //
        // The scope key was (school, session, term, subject, level, dept, exam_type)
        // without series_id, so a CA test set and a terminal exam set for the same
        // subject collided on INSERT. Adding series_id to the key separates them.
        $manager->register( '12.3.0', static function ( $wpdb ): void {
            $sets = \EduCBTPro\Core\Schema::table( 'question_sets' );

            // Add the column if it doesn't exist (TenantContext may have added it already).
            $col_exists = $wpdb->get_col( "SHOW COLUMNS FROM {$sets} LIKE 'series_id'" );
            if ( empty( $col_exists ) ) {
                $wpdb->query( "ALTER TABLE {$sets} ADD COLUMN series_id bigint(20) unsigned DEFAULT NULL AFTER default_marks" );
            }

            // Drop the old scope key and recreate with series_id included.
            // Dropping first is safe: if the key is already gone, DROP fails silently.
            $wpdb->query( "ALTER TABLE {$sets} DROP INDEX scope" );
            $wpdb->query(
                "ALTER TABLE {$sets}
                 ADD UNIQUE KEY scope (school_id, session_id, term_id, subject_id, level_id, department_id, exam_type, series_id)"
            );
        } );
        // 12.4.0 — Fix paper_invigilators unique key.
        //
        // The key was (paper_id, staff_id), so changing an invigilator INSERTed a
        // new row instead of updating the old one — the old staff row stayed,
        // and the invigilation page showed duplicate rows per paper. This switches
        // the key to (paper_id) only, so each paper has at most one invigilator and
        // ON DUPLICATE KEY UPDATE works correctly on reassignment.
        $manager->register( '12.4.0', static function ( $wpdb ): void {
            $invig = \EduCBTPro\Core\Schema::table( 'paper_invigilators' );

            // Delete duplicate rows, keeping only the latest (highest id) per paper.
            $wpdb->query(
                "DELETE i1 FROM {$invig} i1
                 INNER JOIN {$invig} i2
                 ON i1.paper_id = i2.paper_id AND i1.id < i2.id"
            );

            // Drop the old composite unique key and add a single-column one.
            $wpdb->query( "ALTER TABLE {$invig} DROP INDEX paper_staff" );
            $wpdb->query( "ALTER TABLE {$invig} ADD UNIQUE KEY paper_unique (paper_id)" );
        } );

        // 12.5.0 — exam_series.assessment_mode was added to TenantContext::create_tables()
        // (for CBT/Written/Mixed series-level governance), but create_tables() is only
        // reached automatically via the 1.0.0 migration on a fresh install — an existing
        // site had already completed 1.0.0 long ago, so the new ensure_column() call
        // never ran there and every governing_assessment_mode() lookup 500'd with
        // "Unknown column 'assessment_mode'". Registering any new version here is what
        // makes MigrationManager::has_pending() true again, which is what makes
        // Plugin::maybe_upgrade() call create_tables() on the next request — so this
        // re-runs the (idempotent) full create_tables() rather than only this one
        // column, catching anything else added the same way since 12.4.0.
        $manager->register( '12.5.0', static function (): void {
            ( new \EduCBTPro\Core\TenantContext() )->create_tables();
        } );

        // 12.6.0 (plugin 3.32.0) — Academic calendar, class timetable and message read
        // tracking. Seven NEW tables, created by the same idempotent create_tables(). dbDelta
        // only adds what is missing: no existing table or row is read, changed or dropped,
        // so updating a live school cannot lose data.
        $manager->register( '12.6.0', static function (): void {
            // Schema::install() creates the v2 tables (where these seven live). TenantContext::
            // create_tables() only creates the original v1 tables and would create none of them.
            \EduCBTPro\Core\Schema::install();
        } );

        // 12.7.0 (plugin 3.33.0) — a comprehension passage carries its own instruction ("Read the passage and
        // answer questions 1 to 5"), written once on the passage instead of repeated on every question.
        // One NULLable column is added, only when it is missing. No existing passage or question row is read,
        // changed or removed, so updating a live school cannot lose data.
        $manager->register( '12.7.0', static function ( $wpdb ): void {
            $passages = \EduCBTPro\Core\Schema::table( 'passages' );

            if ( empty( $wpdb->get_col( "SHOW COLUMNS FROM {$passages} LIKE 'instructions'" ) ) ) {
                $wpdb->query( "ALTER TABLE {$passages} ADD COLUMN instructions text DEFAULT NULL AFTER title" );
            }
        } );

        // 12.8.0 (plugin 3.33.0) — A WAEC practice paper and the school's own paper can now exist side by side.
        //
        // The "scope" key allowed ONE question set per school, session, term, subject, class, exam type and
        // series, so a WAEC set and an ordinary set for the same subject collided and the second one failed
        // with "Could not create question set". The code already treats them as two different papers.
        //
        // The key is WIDENED to include waec_mode. It is built under a temporary name first and the old key is
        // dropped only afterwards, so there is never a moment without a unique key, and no row is read,
        // changed or removed. A wider key accepts everything the old one accepted, so it cannot fail on
        // existing data.
        $manager->register( '12.8.0', static function ( $wpdb ): void {
            $sets = \EduCBTPro\Core\Schema::table( 'question_sets' );

            $has_waec_in_key = static function () use ( $wpdb, $sets ): bool {
                $cols = $wpdb->get_col( "SHOW INDEX FROM {$sets} WHERE Key_name = 'scope'", 4 );

                return in_array( 'waec_mode', (array) $cols, true );
            };

            if ( $has_waec_in_key() ) {
                return;
            }

            $wpdb->query( "ALTER TABLE {$sets} DROP INDEX scope_next" );
            $built = $wpdb->query(
                "ALTER TABLE {$sets}
                 ADD UNIQUE KEY scope_next (school_id, session_id, term_id, subject_id, level_id, department_id, exam_type, series_id, waec_mode)"
            );

            if ( false === $built ) {
                return; // Leave the old key exactly as it was; nothing has changed.
            }

            $wpdb->query( "ALTER TABLE {$sets} DROP INDEX scope" );
            $wpdb->query( "ALTER TABLE {$sets} RENAME INDEX scope_next TO scope" );
        } );

        // 12.9.0 (plugin 3.33.0) — A paper can be a WAEC practice paper.
        //
        // One column is added, only when missing, defaulting to 0 so every paper that already exists stays an
        // ordinary paper. It tells the paper builder which questions to draw: a WAEC practice paper draws only
        // from WAEC question sets and an ordinary paper never draws from them. Nothing is read, changed or removed.
        $manager->register( '12.9.0', static function ( $wpdb ): void {
            $papers = \EduCBTPro\Core\Schema::table( 'exam_papers' );

            if ( empty( $wpdb->get_col( "SHOW COLUMNS FROM {$papers} LIKE 'waec_mode'" ) ) ) {
                $wpdb->query( "ALTER TABLE {$papers} ADD COLUMN waec_mode tinyint(1) NOT NULL DEFAULT 0 AFTER is_practice" );
            }
        } );

        // 13.0.0 (plugin 3.35.0) — Theory can be answered on paper while the objective part is taken on the computer.
        //
        // One column is added to each of two tables, only when missing, defaulting to 0 so every question set and every paper
        // that already exists behaves exactly as before. A question set with the flag on has its theory questions shown read
        // only on screen (no answer boxes) and the subject teacher records the theory marks afterwards. Nothing is read,
        // changed or removed.
        $manager->register( '13.0.0', static function ( $wpdb ): void {
            foreach ( [ 'exam_papers' => 'waec_mode', 'question_sets' => 'waec_mode' ] as $name => $after ) {
                $table = \EduCBTPro\Core\Schema::table( $name );

                if ( empty( $wpdb->get_col( "SHOW COLUMNS FROM {$table} LIKE 'theory_on_paper'" ) ) ) {
                    $wpdb->query( "ALTER TABLE {$table} ADD COLUMN theory_on_paper tinyint(1) NOT NULL DEFAULT 0 AFTER {$after}" );
                }
            }
        } );

        // 13.1.0 (plugin 3.38.0) — The teacher decides how many theory questions each student answers, and which theory
        // questions every student must get.
        //
        // Three columns are added, each only when missing, each defaulting to 0, so every question, set and paper that
        // already exists behaves exactly as before (0 = "every student gets every theory question", which is what the
        // plugin did until now). Nothing is read, changed or removed.
        //   questions.is_compulsory           1 = every student's paper carries this theory question
        //   question_sets.theory_answer_count how many theory questions each student answers (0 = all of them)
        //   exam_papers.theory_answer_count   the same number, copied onto the paper when it is built
        $manager->register( '13.1.0', static function ( $wpdb ): void {
            $questions = $wpdb->prefix . 'educbt_questions';

            if ( empty( $wpdb->get_col( "SHOW COLUMNS FROM {$questions} LIKE 'is_compulsory'" ) ) ) {
                $wpdb->query( "ALTER TABLE {$questions} ADD COLUMN is_compulsory tinyint(1) NOT NULL DEFAULT 0" );
            }

            foreach ( [ 'exam_papers' => 'theory_on_paper', 'question_sets' => 'theory_on_paper' ] as $name => $after ) {
                $table = \EduCBTPro\Core\Schema::table( $name );

                if ( empty( $wpdb->get_col( "SHOW COLUMNS FROM {$table} LIKE 'theory_answer_count'" ) ) ) {
                    $wpdb->query( "ALTER TABLE {$table} ADD COLUMN theory_answer_count int(11) NOT NULL DEFAULT 0 AFTER {$after}" );
                }
            }
        } );

        // 13.2.0 (plugin 3.39.0) — Each school can print its report card, transcript and broadsheet in a design chosen
        // by the platform administrator.
        //
        // Three NULLable columns are added to the school's own row, only when missing. NULL means "use the site-wide
        // default", and the site-wide default is "classic", the design every school already prints today, so every
        // school that exists keeps printing exactly as before. Nothing is read, changed or removed.
        $manager->register( '13.2.0', static function ( $wpdb ): void {
            $schools = $wpdb->prefix . 'educbt_schools';

            foreach ( [ 'report_template', 'transcript_template', 'broadsheet_template' ] as $column ) {
                if ( empty( $wpdb->get_col( "SHOW COLUMNS FROM {$schools} LIKE '{$column}'" ) ) ) {
                    $wpdb->query( "ALTER TABLE {$schools} ADD COLUMN {$column} varchar(40) DEFAULT NULL" );
                }
            }
        } );

        // 13.3.0 (plugin 3.40.0) — A whole class can retake a paper without losing the first sitting.
        //
        // Two columns are added to the exam paper, only when missing, both defaulting to 0, so every paper that exists
        // behaves exactly as before (0 = "not a retake, not retaken"). A class retake makes a NEW paper with the same
        // questions and leaves the old paper, every attempt on it and every mark exactly where they are.
        //   exam_papers.retake_of_paper_id    on the new paper: the paper it replaces
        //   exam_papers.retaken_by_paper_id   on the old paper: the paper that replaced it
        // Nothing is read, changed or removed.
        $manager->register( '13.3.0', static function ( $wpdb ): void {
            $papers = \EduCBTPro\Core\Schema::table( 'exam_papers' );

            foreach ( [ 'retake_of_paper_id', 'retaken_by_paper_id' ] as $column ) {
                if ( empty( $wpdb->get_col( "SHOW COLUMNS FROM {$papers} LIKE '{$column}'" ) ) ) {
                    $wpdb->query( "ALTER TABLE {$papers} ADD COLUMN {$column} bigint(20) unsigned NOT NULL DEFAULT 0" );
                }
            }
        } );

        // 13.4.0 (plugin 3.40.0) — A theory question with parts can carry ONE mark for the whole question.
        //
        // One column is added to the question, only when missing, defaulting to 0, so every question that exists is marked
        // exactly as it was (part by part). 1 = the teacher switched on "one mark for the whole question": the main question's
        // marks (say 10) cover it and all its parts together, the teacher types one total, and its parts have no mark box. It is
        // a switch and not a guess from the question's marks, because a main question nobody gave marks takes the set's default
        // (usually 1), and counting that as the whole mark would shrink the question. Nothing is read, changed or removed.
        $manager->register( '13.4.0', static function ( $wpdb ): void {
            $questions = $wpdb->prefix . 'educbt_questions';

            if ( empty( $wpdb->get_col( "SHOW COLUMNS FROM {$questions} LIKE 'parent_graded'" ) ) ) {
                $wpdb->query( "ALTER TABLE {$questions} ADD COLUMN parent_graded tinyint(1) NOT NULL DEFAULT 0" );
            }
        } );
    }

}
