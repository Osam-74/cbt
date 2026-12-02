<?php
/**
 * Exam papers — schedule, compose, publish.
 *
 * A paper is one subject, for one class, at one time, for one duration. Composing
 * happens automatically on creation, because a paper with no questions cannot be
 * published and a second click only creates a state to get stuck in.
 *
 * @var array<string,mixed> $educbt
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

global $wpdb;

$school_id = (int) $educbt['school_id'];
$flash     = \EduCBTPro\Frontend\PortalActions::flash();

$structure = new \EduCBTPro\Services\AcademicStructureService();
$classes   = $structure->list_classes( $school_id );

$subjects_table = \EduCBTPro\Core\Schema::table( 'subjects_v2' );
$papers_table   = \EduCBTPro\Core\Schema::table( 'exam_papers' );
$series_table   = \EduCBTPro\Core\Schema::table( 'exam_series' );
$classes_table  = \EduCBTPro\Core\Schema::table( 'classes' );
$pq_table       = \EduCBTPro\Core\Schema::table( 'paper_questions' );
$inv_table      = \EduCBTPro\Core\Schema::table( 'paper_invigilators' );
$staff_table    = \EduCBTPro\Core\Schema::table( 'staff' );
$questions      = $wpdb->prefix . 'educbt_questions';

$subjects = (array) $wpdb->get_results(
    $wpdb->prepare(
        // Approved only — that is the pool a paper is actually built from, and showing
        // the raw bank total made an unbuildable paper look perfectly possible.
        "SELECT s.id, s.name,
                SUM(CASE WHEN q.approval_status = 'approved' THEN 1 ELSE 0 END) AS bank,
                COUNT(q.id) AS submitted
         FROM {$subjects_table} s
         LEFT JOIN {$questions} q ON q.subject_id = s.id AND q.status = 'active'
         WHERE s.school_id = %d AND s.status = 'active'
         GROUP BY s.id ORDER BY s.name ASC",
        $school_id
    ),
    ARRAY_A
);

$sessions_table = \EduCBTPro\Core\Schema::table( 'academic_sessions' );
$terms_table    = \EduCBTPro\Core\Schema::table( 'terms' );

$ay                 = new \EduCBTPro\Services\AcademicYearService();
$current_session    = $ay->current_session( $school_id );
$current_session_id = absint( $current_session['id'] ?? 0 );
$current_term       = $ay->resolve_current_term( $school_id, $current_session_id );
$current_term_id    = absint( $current_term['id'] ?? 0 );

$sessions = (array) $wpdb->get_results(
    $wpdb->prepare( "SELECT id, title FROM {$sessions_table} WHERE school_id = %d ORDER BY id DESC", $school_id ),
    ARRAY_A
);

$terms = (array) $wpdb->get_results(
    $wpdb->prepare(
        "SELECT id, title FROM {$terms_table} WHERE school_id = %d AND session_id = %d ORDER BY term_order ASC",
        $school_id,
        $current_session_id
    ),
    ARRAY_A
);

$series = (array) $wpdb->get_results(
    $wpdb->prepare(
        // EXAMINATIONS ONLY.
        //
        // This listed every series, so a continuous assessment appeared here as well
        // as in its own table — and twice over in the question-bank dropdown, once
        // labelled assessment and once examination. They are different things with
        // different controls, so they belong in different tables.
        "SELECT se.id, se.title, se.status, se.starts_on, se.series_type,
                a.title AS session_title, t.title AS term_title
         FROM {$series_table} se
         LEFT JOIN {$sessions_table} a ON a.id = se.session_id
         LEFT JOIN {$terms_table} t ON t.id = se.term_id
         WHERE se.school_id = %d
           AND COALESCE(se.series_type, 'examination') <> 'ca_test'
         ORDER BY se.id DESC",
        $school_id
    ),
    ARRAY_A
);

$attempts_table_l = \EduCBTPro\Core\Schema::table( 'attempts' );
$papers = (array) $wpdb->get_results(
    $wpdb->prepare(
        "SELECT p.*, sub.name AS subject_name, c.display_name AS class_name,
                COALESCE(es.series_type, 'examination') AS series_type,
                (SELECT COUNT(*) FROM {$pq_table} pq WHERE pq.paper_id = p.id) AS composed,
                (SELECT COUNT(*) FROM {$attempts_table_l} at_all WHERE at_all.paper_id = p.id AND at_all.school_id = p.school_id) AS attempt_total,
                (SELECT COUNT(*) FROM {$attempts_table_l} at_live WHERE at_live.paper_id = p.id AND at_live.school_id = p.school_id AND at_live.status = 'in_progress') AS attempt_active,
                (SELECT CONCAT(st.first_name,' ',st.last_name) FROM {$inv_table} i
                   INNER JOIN {$staff_table} st ON st.id = i.staff_id
                  WHERE i.paper_id = p.id LIMIT 1) AS invigilator
         FROM {$papers_table} p
         INNER JOIN {$subjects_table} sub ON sub.id = p.subject_id
         LEFT JOIN {$classes_table} c ON c.id = p.class_id
         LEFT JOIN {$series_table} es ON es.id = p.series_id
         WHERE p.school_id = %d AND p.status <> 'cancelled'
         ORDER BY p.is_practice DESC, p.scheduled_at DESC LIMIT 60",
        $school_id
    ),
    ARRAY_A
);

// Lookup CA component names for practice papers
$comp_table = \EduCBTPro\Core\Schema::table( 'assessment_components' );
$paper_components = [];
foreach ( $papers as $p ) {
    if ( (int) $p['is_practice'] === 1 ) {
        $comp_id = (int) get_option( 'educbt_paper_component_' . (int) $p['id'], 0 );
        if ( $comp_id > 0 ) {
            $comp_name = $wpdb->get_var( $wpdb->prepare(
                "SELECT name FROM {$comp_table} WHERE id = %d AND school_id = %d", $comp_id, $school_id
            ) );
            $paper_components[ (int) $p['id'] ] = (string) ( $comp_name ?: 'CA Test' );
        } else {
            $paper_components[ (int) $p['id'] ] = 'CA Test';
        }
    }
}

$educbt_title = 'Exam Papers';

// Continuous assessment windows, alongside terminal examinations. Both live in
// exam_series; what separates them is series_type.
$window_service = new \EduCBTPro\Services\QuestionWindowService();
$open_window    = $window_service->current( $school_id );

$ca_service   = new \EduCBTPro\Services\CaTestWindowService();
$ca_windows   = $ca_service->windows( $school_id, $current_session_id, $current_term_id );
$ca_components = (array) $wpdb->get_results(
    $wpdb->prepare(
        'SELECT id, name, max_score FROM ' . \EduCBTPro\Core\Schema::table( 'assessment_components' ) . "
         WHERE school_id = %d AND status = 'active' AND is_exam = 0
         ORDER BY sort_order ASC, id ASC",
        $school_id
    ),
    ARRAY_A
);

$educbt_body = static function () use ( $flash, $subjects, $classes, $series, $papers, $sessions, $terms, $current_session_id, $current_term_id, $paper_components, $wpdb, $papers_table, $school_id, $ca_windows, $ca_components, $open_window ): void {
    require EDUCBT_PRO_PATH . 'templates/portal/partials/flash.php';

    if ( empty( $classes ) || empty( $subjects ) ) {
        echo '<div class="educbt-card"><p class="educbt-note educbt-note--warn">You need at least one class and one subject before creating an examination.</p></div>';
        return;
    }
    ?>
    <?php
    // An examination is created once for a session and term. Teachers then submit
    // their questions against it, and the timetable is generated from what has been
    // approved. Asking for subject, class, date, time, duration and question count
    // up front made the exam office invent a schedule before anyone had submitted
    // anything — the schedule is an OUTPUT of the process, not its input.
    ?>
    <?php
    // The question bank has exactly one open window. This is where it is set.
    //
    // Two open windows would put the question back to the teacher — "is this for
    // the second CA or the examination?" — which is the ambiguity the whole
    // arrangement exists to remove.
    ?>
    <?php
    // Practice sits outside the window arrangement entirely: never scheduled, never
    // reviewed, always open. So it gets a button rather than a place in the
    // dropdown, which is for the one window teachers are being pointed at.
    $practice = ( new \EduCBTPro\Services\QuestionWindowService() )->practice( $school_id );
    ?>
    <section class="educbt-card">
        <h2>Practice exam</h2>
        <?php if ( $practice ) : ?>
            <p class="educbt-muted" style="margin-bottom:10px">
                <strong>Available to students.</strong> Teachers can add practice questions at any
                time, including while the question bank is closed. Nothing here is scheduled or
                reviewed, and marks do not count towards results.
            </p>
        <?php else : ?>
            <p class="educbt-muted" style="margin-bottom:10px">
                A practice exam students can sit at any time. Not scheduled, not reviewed, and it
                does not count towards results.
            </p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="educbt_create_practice">
                <?php wp_nonce_field( 'educbt_create_practice' ); ?>
                <button type="submit" class="educbt-btn educbt-btn--primary">Create practice exam</button>
            </form>
        <?php endif; ?>
    </section>

    <?php
    // WAEC practice is its own thing: teachers write it in their WAEC bank, and it reaches students only when the
    // office opens a window here. English subjects and senior classes only, with the approved WAEC questions counted
    // so the office can see whether there is enough to build a paper before pressing the button.
    $waec_sets_table = \EduCBTPro\Core\Schema::table( 'question_sets' );
    // Own copies of the table names: this page reuses short variable names further up, and one of them was empty here.
    $waec_q_table    = \EduCBTPro\Core\Schema::table( 'questions' );
    $waec_papers_t   = \EduCBTPro\Core\Schema::table( 'exam_papers' );
    $waec_subjects_t = \EduCBTPro\Core\Schema::table( 'subjects_v2' );
    $waec_classes_t  = \EduCBTPro\Core\Schema::table( 'classes' );
    $waec_subjects   = [];

    foreach ( $subjects as $sub ) {
        if ( stripos( (string) $sub['name'], 'english' ) === false ) {
            continue;
        }

        $count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT q.id) FROM {$waec_q_table} q
                 INNER JOIN {$waec_sets_table} qs ON qs.id = q.question_set_id AND qs.waec_mode = 1
                 INNER JOIN (
                     SELECT question_id, COUNT(*) AS total, SUM(is_correct) AS correct
                     FROM " . \EduCBTPro\Core\Schema::table( 'question_options' ) . " GROUP BY question_id
                 ) o ON o.question_id = q.id
                 WHERE q.school_id = %d AND q.subject_id = %d AND q.status = 'active' AND q.approval_status = 'approved'
                   AND o.total >= 2 AND o.correct >= 1",
                $school_id,
                (int) $sub['id']
            )
        );

        $waec_subjects[] = [ 'id' => (int) $sub['id'], 'name' => (string) $sub['name'], 'ready' => $count ];
    }

    $waec_classes = array_values( array_filter( $classes, static function ( $c ): bool {
        return (string) ( $c['stage'] ?? '' ) === 'senior';
    } ) );

    $waec_open = (array) $wpdb->get_results(
        $wpdb->prepare(
            "SELECT p.id, p.closes_at, s.name AS subject_name, c.display_name AS class_name
             FROM {$waec_papers_t} p
             INNER JOIN {$waec_subjects_t} s ON s.id = p.subject_id
             LEFT JOIN {$waec_classes_t} c ON c.id = p.class_id
             WHERE p.school_id = %d AND p.waec_mode = 1 AND p.status = 'published'
             ORDER BY p.closes_at ASC",
            $school_id
        ),
        ARRAY_A
    );
    ?>
    <?php if ( ! empty( $waec_subjects ) && ! empty( $waec_classes ) && \EduCBTPro\Core\Gate::allows( \EduCBTPro\Core\Capabilities::MANAGE_EXAM_SERIES ) ) : ?>
    <section class="educbt-card" id="waec-practice-card">
        <h2>WAEC practice for students</h2>
        <p class="educbt-muted" style="margin-bottom:10px">
            Separate from the school's own English examination. Students see it only once you open it here, it
            closes by itself at the time you choose, and it does not count towards results. It is built only from
            WAEC practice questions that teachers have written and had approved.
        </p>

        <?php if ( ! empty( $waec_open ) ) : ?>
            <table class="educbt-table educbt-cards" style="margin-bottom:14px">
                <thead><tr><th>Open now</th><th>Class</th><th>Closes</th><th><span class="educbt-sr">Actions</span></th></tr></thead>
                <tbody>
                <?php foreach ( $waec_open as $o ) : ?>
                    <tr>
                        <td data-label="Open now" class="educbt-card-title"><?php echo esc_html( (string) $o['subject_name'] ); ?></td>
                        <td data-label="Class"><?php echo esc_html( (string) ( $o['class_name'] ?? '' ) ); ?></td>
                        <td data-label="Closes"><?php echo esc_html( get_date_from_gmt( (string) $o['closes_at'], 'j M Y, g:i a' ) ); ?></td>
                        <td class="educbt-card-actions">
                            <?php
                            // Closing a practice now is a manual withdrawal of a LIVE paper, so it asks first and says how many are writing.
                            $waec_preview = ( new \EduCBTPro\Services\PaperLifecycleService() )->withdrawal_preview( $school_id, (int) $o['id'] );
                            ?>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline"
                                  onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( "Close this practice now?\n\n" . $waec_preview['message'] ) ); ?>);">
                                <input type="hidden" name="action" value="educbt_unpublish_paper">
                                <input type="hidden" name="confirmed" value="1">
                                <?php wp_nonce_field( 'educbt_unpublish_paper' ); ?>
                                <input type="hidden" name="paper_id" value="<?php echo esc_attr( (string) (int) $o['id'] ); ?>">
                                <button type="submit" class="educbt-btn educbt-btn--ghost">Close now</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="educbt-form">
            <input type="hidden" name="action" value="educbt_publish_waec_practice">
            <?php wp_nonce_field( 'educbt_publish_waec_practice' ); ?>
            <div class="educbt-grid">
                <div>
                    <label for="waec_subject">Subject</label>
                    <select id="waec_subject" name="subject_id" required>
                        <?php foreach ( $waec_subjects as $ws ) : ?>
                            <option value="<?php echo esc_attr( (string) $ws['id'] ); ?>">
                                <?php echo esc_html( $ws['name'] . ' (' . $ws['ready'] . ' approved WAEC question' . ( $ws['ready'] === 1 ? '' : 's' ) . ')' ); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="waec_class">Class</label>
                    <select id="waec_class" name="class_id" required>
                        <?php foreach ( $waec_classes as $wc ) : ?>
                            <option value="<?php echo esc_attr( (string) $wc['id'] ); ?>"><?php echo esc_html( (string) ( $wc['display_name'] ?? $wc['name'] ?? '' ) ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="waec_count">Questions per student</label>
                    <input id="waec_count" name="question_count" type="number" min="1" value="40">
                </div>
                <div>
                    <label for="waec_minutes">Minutes</label>
                    <input id="waec_minutes" name="duration_minutes" type="number" min="5" value="60">
                </div>
                <div>
                    <label for="waec_closes">Closes on</label>
                    <input id="waec_closes" name="closes_at" type="datetime-local" required>
                </div>
            </div>
            <button type="submit" class="educbt-btn educbt-btn--primary" style="margin-top:12px">Open WAEC practice</button>
        </form>
    </section>
    <?php endif; ?>

    <section class="educbt-card">
        <h2>Question bank</h2>

        <?php if ( empty( $open_window ) ) : ?>
            <p class="educbt-note educbt-note--warn" style="margin-bottom:12px">
                <strong>Closed.</strong> Teachers cannot set questions for anything at the
                moment. Open it below for whichever examination or assessment is next.
            </p>
        <?php else : ?>
            <p class="educbt-note" style="margin-bottom:12px">
                <strong>Open for <?php echo esc_html( (string) $open_window['title'] ); ?>.</strong>
                Every question a teacher sets now goes to this
                <?php echo ! empty( $open_window['is_ca'] ) ? 'assessment' : 'examination'; ?>.
            </p>
        <?php endif; ?>

        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
                  style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <input type="hidden" name="action" value="educbt_set_question_window">
                <?php wp_nonce_field( 'educbt_set_question_window' ); ?>
                <select name="series_id" style="min-width:220px">
                    <option value="0">— Close the question bank —</option>
                    <?php foreach ( $ca_windows as $w ) : ?>
                        <option value="<?php echo esc_attr( (string) (int) $w['id'] ); ?>"
                            <?php selected( (int) ( $open_window['series_id'] ?? 0 ), (int) $w['id'] ); ?>>
                            <?php echo esc_html( (string) $w['title'] ); ?> (assessment)
                        </option>
                    <?php endforeach; ?>
                    <?php foreach ( $series as $se ) : ?>
                        <?php // Examinations only; assessments are listed above. ?>
                        <option value="<?php echo esc_attr( (string) (int) $se['id'] ); ?>"
                            <?php selected( (int) ( $open_window['series_id'] ?? 0 ), (int) $se['id'] ); ?>>
                            <?php echo esc_html( (string) $se['title'] ); ?> (examination)
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="educbt-btn educbt-btn--primary">Apply</button>
            </form>
        </div>

        <p class="educbt-muted" style="font-size:.8rem;margin-top:10px">
            Creating an examination or an assessment opens the bank for it automatically
            and closes the previous one. Between assessments, closing it means nothing can
            be written into the wrong place.
        </p>
    </section>

    <?php
    // ── Continuous assessment ────────────────────────────────────────────────
    // Opened by the office, written into by teachers, composed and published here.
    // Teachers set no dates: a test each class sits on a different afternoon is not
    // a school assessment, it is thirty separate quizzes that cannot be compared.
    ?>
    <section class="educbt-card">
        <h2>Continuous assessment tests</h2>

        <?php if ( empty( $ca_components ) ) : ?>
            <p class="educbt-note educbt-note--warn">
                No continuous assessment components are defined yet. Set them under
                <strong>School &rarr; Settings &rarr; Assessment</strong> first — a CA test needs to
                know which column its marks belong in.
            </p>
        <?php else : ?>
            <?php if ( empty( $ca_windows ) ) : ?>
                <p class="educbt-muted">None yet. Open one below.</p>
            <?php else : ?>
                <table class="educbt-table educbt-cards" style="margin-bottom:16px">
                    <thead><tr><th>Assessment</th><th>Window</th><th>Per student</th><th>Subjects written</th><th>Papers</th><th>Status</th><th><span class="educbt-sr">Actions</span></th></tr></thead>
                    <tbody>
                    <?php foreach ( $ca_windows as $w ) : ?>
                        <tr>
                            <td data-label="Assessment" class="educbt-card-title"><strong><?php echo esc_html( (string) $w['title'] ); ?></strong>
                                <?php if ( ! empty( $w['component_name'] ) ) : ?>
                                    <br><span class="educbt-muted" style="font-size:.78rem">
                                        counts towards <?php echo esc_html( (string) $w['component_name'] ); ?>
                                        (max <?php echo esc_html( (string) (float) $w['max_score'] ); ?>)
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Window">
                                <?php echo esc_html( mysql2date( 'j M', (string) $w['starts_on'] ) ); ?>
                                &ndash;
                                <?php echo esc_html( mysql2date( 'j M Y', (string) $w['ends_on'] ) ); ?>
                            </td>
                            <td data-label="Per student"><?php echo esc_html( (string) (int) $w['questions_per_student'] ); ?>
                                <span class="educbt-muted">in <?php echo esc_html( (string) (int) $w['duration_minutes'] ); ?> min</span>
                            </td>
                            <td data-label="Subjects written"><?php echo esc_html( (string) (int) $w['set_count'] ); ?></td>
                            <td data-label="Papers"><?php echo esc_html( (string) (int) $w['paper_count'] ); ?></td>
                            <td data-label="Status"><span class="educbt-pill"><?php echo esc_html( ucfirst( (string) $w['status'] ) ); ?></span></td>
                            <td class="educbt-card-actions">
                                <?php if ( (int) $w['set_count'] > 0 ) : ?>
                                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
                                        <input type="hidden" name="action" value="educbt_compose_ca_window">
                                        <input type="hidden" name="series_id" value="<?php echo esc_attr( (string) (int) $w['id'] ); ?>">
                                        <?php wp_nonce_field( 'educbt_compose_ca_window' ); ?>
                                        <button type="submit" class="educbt-btn"><?php echo (int) $w['paper_count'] > 0 ? 'Re-compose' : 'Compose papers'; ?></button>
                                    </form>
                                <?php endif; ?>
                                <?php if ( (int) $w['paper_count'] > 0 ) : ?>
                                    <a class="educbt-btn" href="<?php echo esc_url( home_url( '/portal/exams/timetable/?series=' . (int) $w['id'] ) ); ?>">Build timetable</a>
                                <?php endif; ?>
                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline"
                                      onsubmit="return confirm('Delete <?php echo esc_js( (string) $w['title'] ); ?>? Its papers and timetable go with it. Questions stay in the bank.');">
                                    <input type="hidden" name="action" value="educbt_delete_series">
                                    <input type="hidden" name="series_id" value="<?php echo esc_attr( (string) (int) $w['id'] ); ?>">
                                    <?php wp_nonce_field( 'educbt_delete_series' ); ?>
                                    <button type="submit" class="educbt-btn" style="color:#b91c1c;border-color:#fca5a5">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

        <?php endif; ?>
    </section>

    <?php // Creating an assessment is a separate act from reviewing the ones that
          // exist, so it gets its own card rather than sitting under the table. ?>
    <section class="educbt-card">
        <h2>Open a new assessment window</h2>

        <?php if ( empty( $ca_components ) ) : ?>
            <p class="educbt-note educbt-note--warn">
                Define your continuous assessment components under
                <strong>School &rarr; Settings &rarr; Assessment</strong> first.
            </p>
        <?php else : ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="educbt-form">
                <input type="hidden" name="action" value="educbt_create_ca_window">
                <?php wp_nonce_field( 'educbt_create_ca_window' ); ?>

                <div class="educbt-grid">
                    <div>
                        <label for="ca_component">Counts towards *</label>
                        <select id="ca_component" name="component_id" required>
                            <?php foreach ( $ca_components as $c ) : ?>
                                <option value="<?php echo esc_attr( (string) $c['id'] ); ?>">
                                    <?php echo esc_html( (string) $c['name'] ); ?>
                                    (max <?php echo esc_html( (string) (float) $c['max_score'] ); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <small class="educbt-muted">Taken from your assessment settings, so the mark lands in the right column.</small>
                    </div>
                    <div>
                        <label for="ca_title">Name</label>
                        <input id="ca_title" name="title" type="text" placeholder="Leave blank to name it after the assessment">
                    </div>
                    <div>
                        <label for="ca_mode">Assessment mode</label>
                        <select id="ca_mode" name="assessment_mode" onchange="educbtToggleCaWritten(this.value)">
                            <option value="mixed" selected>Mixed &mdash; each teacher chooses CBT or Written</option>
                            <option value="cbt">CBT &mdash; every subject is a CBT test</option>
                            <option value="written">Written &mdash; every subject is on paper</option>
                        </select>
                        <small class="educbt-muted">CBT/Written locks the format for every subject; a Written choice under Mixed still needs the exam office's approval.</small>
                    </div>
                    <div id="ca_opens_wrap">
                        <label for="ca_opens">Question window opens *</label>
                        <input id="ca_opens" name="starts_on" type="date" required>
                        <small class="educbt-muted">Date teachers can begin submitting questions.</small>
                    </div>
                    <div id="ca_closes_wrap">
                        <label for="ca_closes">Question window closes *</label>
                        <input id="ca_closes" name="ends_on" type="date" required>
                        <small class="educbt-muted">Deadline for teachers to submit questions.</small>
                    </div>
                    <div id="ca_count_wrap">
                        <label for="ca_count">Questions per student *</label>
                        <input id="ca_count" name="questions_per_student" type="number" min="1" max="100" value="20" required>
                        <small class="educbt-muted">Teachers may write more than this; each student answers this many.</small>
                    </div>
                    <div id="ca_duration_wrap">
                        <label for="ca_duration">Duration (minutes) *</label>
                        <input id="ca_duration" name="duration_minutes" type="number" min="5" max="180" step="5" value="30" required>
                    </div>
                </div>
                <p id="ca_written_note" class="educbt-note educbt-note--info" style="display:none;margin-top:10px">
                    Every subject in this window is on paper &mdash; there is nothing to time or pool questions for, so the question window and per-student/duration settings are skipped.
                </p>

                <button type="submit" class="educbt-btn educbt-btn--primary" style="margin-top:14px">Open assessment window</button>
            </form>
            <script>
            // Written mode has no CBT sitting to size, time, or open a submission
            // window for — those four fields become dead inputs, so they are
            // hidden (not removed) and given quiet defaults, matching the
            // website's CaWindowForm. The office still sees a plain note instead
            // of a form that just looks broken.
            function educbtToggleCaWritten( mode ) {
                var isWritten = mode === 'written';
                var opensWrap = document.getElementById( 'ca_opens_wrap' );
                var closesWrap = document.getElementById( 'ca_closes_wrap' );
                var countWrap = document.getElementById( 'ca_count_wrap' );
                var durationWrap = document.getElementById( 'ca_duration_wrap' );
                var note = document.getElementById( 'ca_written_note' );
                var opensInput = document.getElementById( 'ca_opens' );
                var closesInput = document.getElementById( 'ca_closes' );
                var countInput = document.getElementById( 'ca_count' );
                var durationInput = document.getElementById( 'ca_duration' );

                if ( opensWrap ) opensWrap.style.display = isWritten ? 'none' : '';
                if ( closesWrap ) closesWrap.style.display = isWritten ? 'none' : '';
                if ( countWrap ) countWrap.style.display = isWritten ? 'none' : '';
                if ( durationWrap ) durationWrap.style.display = isWritten ? 'none' : '';
                if ( note ) note.style.display = isWritten ? '' : 'none';
                if ( opensInput ) opensInput.required = ! isWritten;
                if ( closesInput ) closesInput.required = ! isWritten;
                if ( countInput ) countInput.required = ! isWritten;
                if ( durationInput ) durationInput.required = ! isWritten;

                // The window still needs SOME opening/closing date on the row even
                // with no CBT sitting to time — default to "today, open two
                // weeks" rather than leaving the office to invent a number for a
                // field they can no longer see. Only fills blanks, never
                // overwrites a date the office already chose.
                if ( isWritten ) {
                    if ( opensInput && ! opensInput.value ) {
                        opensInput.value = new Date().toISOString().slice( 0, 10 );
                    }
                    if ( closesInput && ! closesInput.value ) {
                        var d = new Date();
                        d.setDate( d.getDate() + 14 );
                        closesInput.value = d.toISOString().slice( 0, 10 );
                    }
                }
            }
            </script>
        <?php endif; ?>
    </section>

    <section class="educbt-card">
        <h2>Create examination</h2>
        <p class="educbt-muted">
            Choose the session and term this examination covers. Teachers submit their
            questions against it, and you build the timetable once questions are in.
        </p>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="educbt-form">
            <input type="hidden" name="action" value="educbt_create_examination">
            <?php wp_nonce_field( 'educbt_create_examination' ); ?>

            <div>
                <label for="series_title">Name</label>
                <input id="series_title" name="title" type="text" placeholder="First Term Examination" style="max-width:420px">
                <small class="educbt-muted">Leave blank to name it after the term.</small>
            </div>

            <?php // Session, Term and Assessment mode sit together — they are the
                  // fields that identify WHICH sitting this is, same grouping as
                  // the website. Assessment mode goes right after Term so the
                  // office reads "which term, what format" in one line. ?>
            <div class="educbt-grid" style="margin-top:14px">
                <div>
                    <label for="session_id">Session *</label>
                    <select id="session_id" name="session_id" required>
                        <?php foreach ( $sessions as $sess ) : ?>
                            <option value="<?php echo esc_attr( (string) $sess['id'] ); ?>"
                                <?php selected( (int) $sess['id'], $current_session_id ); ?>>
                                <?php echo esc_html( (string) $sess['title'] ); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="term_id">Term *</label>
                    <select id="term_id" name="term_id" required>
                        <?php foreach ( $terms as $t ) : ?>
                            <option value="<?php echo esc_attr( (string) $t['id'] ); ?>"
                                <?php selected( (int) $t['id'], $current_term_id ); ?>>
                                <?php echo esc_html( (string) $t['title'] ); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="exam_mode">Assessment mode</label>
                    <select id="exam_mode" name="assessment_mode" onchange="educbtToggleExamWritten(this.value)">
                        <option value="mixed" selected>Mixed &mdash; each teacher chooses CBT or Written</option>
                        <option value="cbt">CBT &mdash; every subject is a CBT test</option>
                        <option value="written">Written &mdash; every subject is on paper</option>
                    </select>
                    <small class="educbt-muted">CBT/Written locks the format for every subject; a Written choice under Mixed still needs the exam office's approval.</small>
                </div>
                <div id="exam_opens_wrap">
                    <label for="starts_on">Question window opens</label>
                    <input id="starts_on" name="starts_on" type="date">
                    <small class="educbt-muted">Date teachers can begin submitting questions.</small>
                </div>
                <div id="exam_closes_wrap">
                    <label for="ends_on">Question window closes</label>
                    <input id="ends_on" name="ends_on" type="date">
                    <small class="educbt-muted">Deadline for teachers to submit questions. Exam sitting dates are set when the timetable is created.</small>
                </div>
            </div>
            <p id="exam_written_note" class="educbt-note educbt-note--info" style="display:none;margin-top:10px">
                Every subject in this examination is on paper &mdash; there is nothing to time or pool questions for, so the question window is skipped.
            </p>

            <button type="submit" class="educbt-btn educbt-btn--primary" style="margin-top:16px">Create examination</button>
        </form>
        <script>
        // These dates are optional even in Mixed/CBT mode, so unlike the CA
        // window there is nothing to backfill — Written just has no use for a
        // teacher question-submission window at all, so it hides with no
        // default needed.
        function educbtToggleExamWritten( mode ) {
            var isWritten = mode === 'written';
            var opensWrap = document.getElementById( 'exam_opens_wrap' );
            var closesWrap = document.getElementById( 'exam_closes_wrap' );
            var note = document.getElementById( 'exam_written_note' );
            if ( opensWrap ) opensWrap.style.display = isWritten ? 'none' : '';
            if ( closesWrap ) closesWrap.style.display = isWritten ? 'none' : '';
            if ( note ) note.style.display = isWritten ? '' : 'none';
        }
        </script>
    </section>

    <section class="educbt-card">
        <h2>Examinations <span class="educbt-muted">(<?php echo esc_html( (string) count( $series ) ); ?>)</span></h2>
        <?php if ( empty( $series ) ) : ?>
            <p class="educbt-muted">None yet. Create one above.</p>
        <?php else : ?>
            <table class="educbt-table educbt-cards">
                <thead><tr><th>Examination</th><th>Session / Term</th><th>Q-Bank Opens</th><th>Q-Bank Closes</th><th>Status</th><th><span class="educbt-sr">Actions</span></th></tr></thead>
                <tbody>
                <?php foreach ( $series as $s ) :
                    $has_papers = (int) $wpdb->get_var(
                        $wpdb->prepare(
                            "SELECT COUNT(*) FROM {$papers_table} WHERE series_id = %d AND school_id = %d AND status <> 'cancelled'",
                            (int) $s['id'], $school_id
                        )
                    );
                    $series_status = $has_papers > 0 ? 'Timetable Built' : ucfirst( (string) $s['status'] );
                ?>
                    <tr>
                        <td data-label="Examination" class="educbt-card-title"><strong><?php echo esc_html( (string) $s['title'] ); ?></strong></td>
                        <td data-label="Session / Term"><?php echo esc_html( trim( (string) ( $s['session_title'] ?? '' ) . ' · ' . (string) ( $s['term_title'] ?? '' ), ' ·' ) ); ?></td>
                        <td data-label="Q-Bank opens"><?php echo esc_html( (string) ( $s['starts_on'] ?: '—' ) ); ?></td>
                        <td data-label="Q-Bank closes"><?php echo esc_html( (string) ( $s['ends_on'] ?? '—' ) ?: '—' ); ?></td>
                        <td data-label="Status"><span class="educbt-pill <?php echo $has_papers > 0 ? 'educbt-pill--published' : ''; ?>"><?php echo esc_html( $series_status ); ?></span></td>
                        <td class="educbt-card-actions">
                            <?php if ( $has_papers > 0 ) : ?>
                                <a class="educbt-btn" style="font-size:.78rem;padding:4px 10px" href="<?php echo esc_url( home_url( '/portal/exams/timetable/?series=' . (int) $s['id'] ) ); ?>">View timetable</a>
                            <?php else : ?>
                                <a class="educbt-btn" style="font-size:.78rem;padding:4px 10px" href="<?php echo esc_url( home_url( '/portal/exams/timetable/?series=' . (int) $s['id'] ) ); ?>">Build timetable</a>
                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline"
                                      onsubmit="return confirm('Delete <?php echo esc_js( (string) $s['title'] ); ?>? Its papers and timetable go with it. Questions stay in the bank.');">
                                    <input type="hidden" name="action" value="educbt_delete_series">
                                    <input type="hidden" name="series_id" value="<?php echo esc_attr( (string) (int) $s['id'] ); ?>">
                                    <?php wp_nonce_field( 'educbt_delete_series' ); ?>
                                    <button type="submit" class="educbt-btn" style="font-size:.78rem;padding:4px 10px;color:#b91c1c;border-color:#fca5a5">Delete</button>
                                </form>
                            <?php endif; ?>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin-left:4px"
                                  onsubmit="return confirm('Delete this examination and all its papers? This cannot be undone.');">
                                <input type="hidden" name="action" value="educbt_delete_examination">
                                <input type="hidden" name="series_id" value="<?php echo esc_attr( (string) $s['id'] ); ?>">
                                <?php wp_nonce_field( 'educbt_delete_examination' ); ?>
                                <button type="submit" class="educbt-btn" style="color:#b91c1c;border-color:#f3c9c9;font-size:.78rem;padding:4px 10px">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <section class="educbt-card">
        <h2>Papers <span class="educbt-muted">(<?php echo esc_html( (string) count( $papers ) ); ?>)</span></h2>
        <p class="educbt-muted" style="margin-bottom:12px;font-size:.85rem">
            Papers are created when you build the timetable. Once a paper exists, click
            <strong>Compose</strong> to pull all approved questions into the pool. Each
            student sees a random subset — not the full pool. Written papers need no composition.
        </p>

        <?php if ( empty( $papers ) ) : ?>
            <p class="educbt-muted">No papers yet. Build the timetable from an examination above to create papers.</p>
        <?php else : ?>
            <script>
/* "More": opens the panel under a paper's row (and closes it again). The panel is its own table row, so it pushes the rows below it down.
   Also keeps each button's hover sentence inside the screen. Plain script, no library; every button also works without it (the panel is
   simply shown) because the row is only hidden once this script has run. */
(function () {
    if (window.__educbtPapers) { return; } window.__educbtPapers = true;
    document.documentElement.classList.add('educbt-js');
    document.addEventListener('click', function (e) {
        var t = e.target.closest ? e.target.closest('[data-more-toggle]') : null;
        if (!t) { return; }
        var row = document.getElementById(t.getAttribute('data-more-toggle'));
        if (!row) { return; }
        var open = row.hasAttribute('hidden');
        if (open) { row.removeAttribute('hidden'); } else { row.setAttribute('hidden', ''); }
        t.setAttribute('aria-expanded', open ? 'true' : 'false');
        t.classList.toggle('is-open', open);
        var owner = t.closest('tr'); if (owner) { owner.classList.toggle('educbt-paper-row--open', open); }
    });
    /* PUBLISH: for a paper that has a confirmation, the Publish button opens it instead of posting straight away. Without this script
       (or if <dialog> is unsupported) the button posts exactly as it always did, so Publish can never become unusable. */
    document.addEventListener('click', function (e) {
        var pub = e.target.closest ? e.target.closest('tr.educbt-paper-row .educbt-actions form[data-lc-action="publish"] button') : null;
        if (pub) {
            var row = pub.closest('tr.educbt-paper-row'), dlg = row ? row.querySelector('dialog[data-pub-modal]') : null;
            if (dlg && typeof dlg.showModal === 'function') { e.preventDefault(); dlg.showModal(); var f = dlg.querySelector('input'); if (f) { f.focus(); } }
            return;
        }
        var cancel = e.target.closest ? e.target.closest('[data-pub-cancel]') : null;
        if (cancel) { var d = cancel.closest('dialog'); if (d) { d.close(); } return; }
        if (e.target && e.target.matches && e.target.matches('dialog[data-pub-modal]')) { e.target.close(); }   /* a click on the backdrop */
    });
    document.addEventListener('submit', function (e) {
        var f = e.target; if (!f || !f.hasAttribute || !f.hasAttribute('data-pub-form')) { return; }
        var b = f.querySelector('[data-pub-confirm]'); if (b) { b.disabled = true; b.textContent = 'Publishing...'; }   /* one click, one publish */
    });
    function fit(btn) {
        btn.style.setProperty('--tip-shift', '0px');
        var tip = btn.getAttribute('data-tip') || ''; if (!tip) { return; }
        var vw = document.documentElement.clientWidth, r = btn.getBoundingClientRect();
        var w = vw < 861 ? Math.min(220, vw - 24) : 240;
        var probe = document.createElement('span');
        probe.style.cssText = 'position:absolute;visibility:hidden;white-space:normal;max-width:' + w + 'px;width:max-content;font:500 12px/1.35 sans-serif;padding:7px 10px;';
        probe.textContent = tip; document.body.appendChild(probe);
        var bw = probe.getBoundingClientRect().width; document.body.removeChild(probe);
        var left = r.right - bw, right = r.right, shift = 0;
        if (left < 8) { shift = left - 8; }
        if (right - shift > vw - 8) { shift = right - (vw - 8); }
        btn.style.setProperty('--tip-shift', shift + 'px');
    }
    ['mouseover', 'focusin', 'touchstart'].forEach(function (ev) {
        document.addEventListener(ev, function (e) { var b = e.target && e.target.closest ? e.target.closest('.educbt-btn[data-tip]') : null; if (b) { fit(b); } }, { passive: true });
    });
})();
</script>
<div class="educbt-papers-wrap">
            <table class="educbt-table educbt-cards educbt-papers">
                <thead><tr><th>Subject</th><th>Class</th><th>Opens / closes</th><th>Invigilator</th><th>Status</th><th><span class="educbt-sr">Actions</span></th></tr></thead>
                <tbody>
                <?php foreach ( $papers as $p ) : ?>
                    <?php
                    $p_series_type = (string) ( $p['series_type'] ?? 'examination' );
                    $p_is_ca       = (int) $p['is_practice'] === 1 || $p_series_type === 'ca_test';
                    $p_written     = (string) ( $p['delivery_mode'] ?? 'cbt' ) === 'written';
                    $p_closes      = (string) ( $p['closes_at'] ?? '' );
                    $p_has_close   = $p_closes !== '' && $p_closes !== '0000-00-00 00:00:00';
                    $pool          = (int) $p['composed'];
                    $per_student   = (int) $p['question_count'];
                    ?>
                    <tr class="educbt-paper-row" data-paper="<?php echo esc_attr( (string) (int) $p['id'] ); ?>">
                        <td data-label="Subject" class="educbt-paper-subject educbt-card-title">
                            <strong><?php echo esc_html( (string) $p['subject_name'] ); ?></strong>
                            <span class="educbt-tags">
                                <?php if ( $p_is_ca ) : ?>
                                    <span class="educbt-tag educbt-tag--ca"><?php echo esc_html( $paper_components[ (int) $p['id'] ] ?? 'CA Test' ); ?></span>
                                <?php else : ?>
                                    <span class="educbt-tag educbt-tag--exam">Exam</span>
                                <?php endif; ?>
                                <?php if ( $p_written ) : ?><span class="educbt-tag educbt-tag--written">Written</span><?php endif; ?>
                            </span>
                            <span class="educbt-muted educbt-paper-meta"><?php
                                if ( $p_written ) {
                                    echo 'Written paper';
                                } elseif ( $pool === 0 ) {
                                    echo 'Not composed';
                                } else {
                                    echo esc_html( $pool . ' in pool' . ( $pool !== $per_student ? ', ' . $per_student . ' per student' : '' ) );
                                }
                            ?></span>
                        </td>
                        <td data-label="Class"><?php echo esc_html( educbt_class_level_name( (string) $p['class_name'] ) ); ?></td>
                        <td data-label="Opens / closes">
                            <?php echo esc_html( wp_date( 'j M, g:ia', strtotime( (string) $p['scheduled_at'] . ' UTC' ) ) ); ?>
                            <span class="educbt-muted educbt-paper-meta"><?php
                                echo $p_has_close ? 'closes ' . esc_html( wp_date( 'j M, g:ia', strtotime( $p_closes . ' UTC' ) ) ) : 'no closing time';
                                echo ' &middot; ' . esc_html( (string) round( (int) $p['duration_seconds'] / 60 ) ) . ' min';
                            ?></span>
                        </td>
                        <td data-label="Invigilator"><?php echo esc_html( (string) ( $p['invigilator'] ?: '—' ) ); ?></td>
                        <td data-label="Status"><?php
                            // The STATE of the paper (Unpublished / Scheduled / Live / Closed), derived from its stored status and its
                            // opening and closing times, so a closed paper is never mistaken for one that was unpublished.
                            $p_attempts = (int) ( $p['attempt_total'] ?? 0 );
                            $p_active   = (int) ( $p['attempt_active'] ?? 0 );
                            $paper      = $p;
                            $lc_writing = $p_active;   // the office sees how many are writing; students never do
                            $attempts   = $p_attempts;
                            $p_state    = ( new \EduCBTPro\Services\PaperLifecycleService() )->state( $p );
                            $p_code     = (string) $p['access_code'];
                            require EDUCBT_PRO_PATH . 'templates/portal/partials/paper-lifecycle-indicator.php';
                        ?></td>
                        <?php
                        // The access code belongs to a paper that can still be sat (Unpublished, Scheduled, Live), not a Closed one, and not a CA test.
                        $p_code_state = $p_state !== \EduCBTPro\Core\ExamClock::STATE_CLOSED && ! $p_is_ca;
                        $p_published  = in_array( $p_state, [ \EduCBTPro\Core\ExamClock::STATE_SCHEDULED, \EduCBTPro\Core\ExamClock::STATE_LIVE ], true );
                        $lc_more_extra = $p_code_state;   // tells the actions partial the More panel has content even if there are no other buttons
                        ob_start();
                        require EDUCBT_PRO_PATH . 'templates/portal/partials/paper-lifecycle-actions.php';
                        $p_actions_html = ob_get_clean();
                        $p_more_panel   = $lc_more_html !== '' || $p_code_state;

                        // PUBLISH CONFIRMATION: shown for a paper that offers Publish and is not a CA/practice paper. It carries what the office
                        // needs to see before releasing a paper, and the three timings, pre-filled from the saved schedule in the site timezone.
                        $p_publish_modal = '';
                        if ( in_array( \EduCBTPro\Services\PaperLifecycleService::ACTION_PUBLISH, $lc_actions, true ) && ! $p_is_ca ) {
                            $pm_to_local = static function ( $gmt ): string {
                                $gmt = (string) $gmt;
                                return ( $gmt === '' || $gmt === '0000-00-00 00:00:00' ) ? '' : str_replace( ' ', 'T', substr( get_date_from_gmt( $gmt ), 0, 16 ) );
                            };
                            $pm = [
                                'id'       => (int) $p['id'],
                                'subject'  => (string) $p['subject_name'],
                                'class'    => educbt_class_level_name( (string) $p['class_name'] ),
                                'eligible' => ( new \EduCBTPro\Services\ExamPaperService() )->eligible_student_count( $school_id, (int) $p['id'] ),
                                'opens'    => $pm_to_local( $p['scheduled_at'] ?? '' ),
                                'minutes'  => max( 5, (int) round( (int) $p['duration_seconds'] / 60 ) ),
                                'closes'   => $pm_to_local( $p['closes_at'] ?? '' ),
                            ];
                            ob_start();
                            require EDUCBT_PRO_PATH . 'templates/portal/partials/paper-publish-modal.php';
                            $p_publish_modal = ob_get_clean();
                        }
                        ?>
                        <td data-label="Actions" class="educbt-paper-actions educbt-card-actions"><?php echo $p_actions_html; // built from escaped parts in the partial ?><?php echo $p_publish_modal; // a closed <dialog>, escaped inside the partial ?></td>
                    </tr>
                    <?php if ( $p_more_panel ) : ?>
                    <tr class="educbt-more-row" id="<?php echo esc_attr( $lc_more_id ); ?>" hidden>
                        <td colspan="6" class="educbt-more-cell">
                            <div class="educbt-more-panel" role="group" aria-label="More actions for this paper">
                                <?php echo $lc_more_html; // built from escaped parts in the partial ?>
                                <?php if ( $p_code_state ) : ?>
                                    <span class="educbt-codebox">
                                        <span class="educbt-codebox__label">Access code</span>
                                        <?php if ( $p_code !== '' ) : ?>
                                            <code class="educbt-code<?php echo $p_published ? ' educbt-code--live' : ''; ?>"><?php echo esc_html( $p_code ); ?></code>
                                        <?php else : ?>
                                            <span class="educbt-muted">none yet</span>
                                        <?php endif; ?>
                                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="educbt-actions__form"
                                              onsubmit="return confirm('<?php echo $p_code !== '' ? 'Regenerate access code? The old code will stop working immediately.' : 'Generate an access code for this paper?'; ?>');">
                                            <input type="hidden" name="action" value="educbt_regenerate_access_code">
                                            <input type="hidden" name="paper_id" value="<?php echo esc_attr( (string) $p['id'] ); ?>">
                                            <?php wp_nonce_field( 'educbt_regenerate_access_code' ); ?>
                                            <button type="submit" class="educbt-btn educbt-btn--sm educbt-btn--more" data-code-action="regenerate" title="<?php echo $p_code !== '' ? 'New code: replace the access code; the old one stops working at once' : 'Generate code: create the code the invigilator reads out'; ?>"><?php echo $p_code !== '' ? 'New code' : 'Generate code'; ?></button>
                                        </form>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <p class="educbt-muted" style="margin-top:10px">
                The access code is what the invigilator reads out in the exam hall. Students cannot open the paper without it. Open "More" on a paper to see its code or make a new one.
            </p>
        <?php endif; ?>
    </section>
    <?php
};

require EDUCBT_PRO_PATH . 'templates/portal/shell.php';
