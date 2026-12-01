<?php

namespace EduCBTPro\Api;

use EduCBTPro\Core\Capabilities;
use EduCBTPro\Core\Gate;
use EduCBTPro\Core\Scope;
use EduCBTPro\Core\TenantContext;
use EduCBTPro\Services\QuestionApprovalService;
use EduCBTPro\Services\QuestionAuthoringService;
use EduCBTPro\Services\QuestionBankService;
use EduCBTPro\Services\QuestionSetService;
use EduCBTPro\Services\TheoryChoice;
use EduCBTPro\Services\AcademicYearService;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Saving questions without losing the page.
 *
 * Writing forty questions meant forty full page loads, each one throwing away the
 * subject, the class and the passage the teacher had already chosen. That is the
 * single thing that made the question bank tiring to use, so saving happens here
 * and the form stays where it is.
 */
class QuestionController {

    public const NAMESPACE = 'educbt/v1';

    public function init(): void {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
    }

    public function register_routes(): void {
        register_rest_route(
            self::NAMESPACE,
            '/questions',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'create' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        // Question Set routes — the new spec-compliant question bank.
        register_rest_route(
            self::NAMESPACE,
            '/question-sets',
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_set' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::VIEW_QUESTIONS ),
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/question-sets',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'create_or_load_set' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        // Questions already written for this term's CA tests, offered as an extra
        // pool when the terminal paper is being built. A term's work compounds
        // instead of being written twice.
        register_rest_route(
            self::NAMESPACE,
            '/ca-pool',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [ $this, 'ca_pool' ],
                    'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
                ],
                [
                    'methods'             => 'POST',
                    'callback'            => [ $this, 'import_ca_pool' ],
                    'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
                ],
            ]
        );

        // Image upload straight from the author's own device.
        //
        // The WordPress media library is the wrong tool here for two reasons: it
        // requires an upload capability that a subject teacher has no business
        // holding, and it exposes every other file in the installation to somebody
        // who only wants to attach one diagram to one question. This takes the file
        // directly, validates it, and returns a URL.
        register_rest_route(
            self::NAMESPACE,
            '/question-image',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'upload_question_image' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/question-sets/(?P<set_id>\d+)/questions',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'add_question' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/question-sets/(?P<set_id>\d+)/questions/(?P<question_id>\d+)',
            [
                'methods'             => 'PUT',
                'callback'            => [ $this, 'update_question' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/question-sets/(?P<set_id>\d+)/questions/(?P<question_id>\d+)',
            [
                'methods'             => 'DELETE',
                'callback'            => [ $this, 'delete_question' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/question-sets/(?P<set_id>\d+)/questions/(?P<question_id>\d+)/duplicate',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'duplicate_question' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/question-sets/(?P<set_id>\d+)/reorder',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'reorder' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/question-sets/(?P<set_id>\d+)/submit',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'submit_set' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/question-sets/(?P<set_id>\d+)/withdraw',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'withdraw_set' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/question-sets/(?P<set_id>\d+)',
            [
                'methods'             => 'DELETE',
                'callback'            => [ $this, 'delete_set' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        // Review queue: fetch questions for a given subject+staff+level so a
        // reviewer can see them inline on the Approve Questions page.
        register_rest_route(
            self::NAMESPACE,
            '/review-queue',
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_review_queue' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::APPROVE_QUESTIONS ),
            ]
        );

        // Decide (approve / send back) from the Question Bank page via REST.
        register_rest_route(
            self::NAMESPACE,
            '/questions/decide',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'decide_questions' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::APPROVE_QUESTIONS ),
            ]
        );

        // Link several questions of a set to one passage, in reading order.
        register_rest_route(
            self::NAMESPACE,
            '/question-sets/(?P<set_id>\d+)/passage-link',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'link_passage' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        // Passages — shared stimulus (comprehension, cloze, instructions).
        register_rest_route(
            self::NAMESPACE,
            '/passages',
            [
                'methods'             => 'GET',
                'callback'             => [ $this, 'list_passages' ],
                'permission_callback'  => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/passages',
            [
                'methods'             => 'POST',
                'callback'             => [ $this, 'create_passage' ],
                'permission_callback'  => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/passages/(?P<passage_id>\d+)',
            [
                'methods'             => 'GET',
                'callback'             => [ $this, 'get_passage' ],
                'permission_callback'  => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        // What deleting a passage would remove, so the teacher can be warned before confirming.
        register_rest_route(
            self::NAMESPACE,
            '/passages/(?P<passage_id>\d+)/delete-preview',
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'passage_delete_preview' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        // Edit a passage's title, instructions and text. It changes for every question that uses it.
        register_rest_route(
            self::NAMESPACE,
            '/passages/(?P<passage_id>\d+)/edit',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'edit_passage' ],
                'permission_callback' => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/passages/(?P<passage_id>\d+)',
            [
                'methods'             => 'DELETE',
                'callback'             => [ $this, 'delete_passage' ],
                'permission_callback'  => static fn(): bool => is_user_logged_in() && Gate::allows( Capabilities::WRITE_QUESTIONS ),
            ]
        );
    }

    public function create( $request ) {
        $school_id = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $scope     = new Scope();
        $actor     = $scope->actor();

        $subject_id = absint( $request->get_param( 'subject_id' ) );

        if ( ! Gate::allows( Capabilities::WRITE_QUESTIONS, [ 'subject_id' => $subject_id ] ) ) {
            return new \WP_Error( 'educbt_not_your_subject', 'You do not teach that subject.', [ 'status' => 403 ] );
        }

        $type = sanitize_key( (string) $request->get_param( 'question_type' ) );

        // Someone who can approve does not need their own work approving.
        $approval = Gate::allows( Capabilities::APPROVE_QUESTIONS )
            ? QuestionApprovalService::APPROVED
            : QuestionApprovalService::PENDING;

        $common = [
            'school_id'        => $school_id,
            'subject_id'       => $subject_id,
            'class_level'      => sanitize_text_field( (string) $request->get_param( 'class_level' ) ),
            'question_text'    => wp_kses_post( (string) $request->get_param( 'question_text' ) ),
            'image_reference'  => esc_url_raw( (string) $request->get_param( 'question_image' ) ),
            'marks'            => (float) $request->get_param( 'marks' ),
            'passage_id'       => absint( $request->get_param( 'passage_id' ) ) ?: null,
            'status'           => 'active',
            'approval_status'  => $approval,
            'created_by_staff' => absint( $actor['id'] ),
            'created_at'       => current_time( 'mysql', true ),
        ];

        if ( trim( wp_strip_all_tags( (string) $common['question_text'] ) ) === '' && $common['image_reference'] === '' ) {
            return new \WP_Error( 'educbt_empty_question', 'The question needs text or an image.', [ 'status' => 400 ] );
        }

        global $wpdb;

        if ( $type === QuestionBankService::TYPE_THEORY ) {
            $wpdb->insert(
                $wpdb->prefix . 'educbt_questions',
                array_merge(
                    $common,
                    [
                        'question_type' => QuestionBankService::TYPE_THEORY,
                        'explanations'  => wp_kses_post( (string) $request->get_param( 'marking_guide' ) ),
                    ]
                ),
                [ '%d', '%d', '%s', '%s', '%s', '%f', '%d', '%s', '%s', '%d', '%s', '%s', '%s' ]
            );

            return $this->result( $wpdb->insert_id, $approval, $school_id, $subject_id, $common['class_level'] );
        }

        $options = [];

        foreach ( [ 'A', 'B', 'C', 'D', 'E', 'F' ] as $key ) {
            $options[] = [
                'text'  => (string) $request->get_param( 'option_' . $key ),
                'image' => (string) $request->get_param( 'option_image_' . $key ),
            ];
        }

        $authoring = new QuestionAuthoringService();

        $payload = $authoring->normalise_payload(
            [
                'subject_id'     => $subject_id,
                'class_level'    => $common['class_level'],
                'difficulty'     => 'medium',
                'marks'          => $common['marks'],
                'question_text'  => (string) $request->get_param( 'question_text' ),
                'question_image' => (string) $request->get_param( 'question_image' ),
                'passage_id'     => absint( $request->get_param( 'passage_id' ) ),
                'correct'        => (string) $request->get_param( 'correct' ),
                'options'        => $options,
            ]
        );

        $check = $authoring->validate_payload( $payload );

        if ( ! $check['valid'] ) {
            return new \WP_Error(
                'educbt_invalid_question',
                $this->explain( $check['errors'] ),
                [ 'status' => 400 ]
            );
        }

        $created = ( new QuestionBankService() )->create( $school_id, $authoring->payload_to_question( $payload ) );

        if ( empty( $created['success'] ) ) {
            return new \WP_Error( 'educbt_save_failed', $this->explain( $created['errors'] ?? [] ), [ 'status' => 400 ] );
        }

        $question_id = absint( $created['question_id'] );

        $wpdb->update(
            $wpdb->prefix . 'educbt_questions',
            [
                'approval_status'  => $approval,
                'created_by_staff' => absint( $actor['id'] ),
                'created_at'       => current_time( 'mysql', true ),
                'passage_id'       => $common['passage_id'],
            ],
            [ 'id' => $question_id, 'school_id' => $school_id ],
            [ '%s', '%d', '%s', '%d' ],
            [ '%d', '%d' ]
        );

        return $this->result( $question_id, $approval, $school_id, $subject_id, $common['class_level'] );
    }

    /**
     * @return array<string,mixed>
     */
    private function result( int $question_id, string $approval, int $school_id, int $subject_id, string $class_level ): array {
        global $wpdb;

        // The running count, so the form can say "Question 12" without a page load.
        $count = absint(
            $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT COUNT(*) FROM ' . $wpdb->prefix . "educbt_questions
                     WHERE school_id = %d AND subject_id = %d AND class_level = %s AND status = 'active'",
                    $school_id,
                    $subject_id,
                    $class_level
                )
            )
        );

        return [
            'saved'       => $question_id > 0,
            'question_id' => $question_id,
            'status'      => $approval,
            'total'       => $count,
            'next_number' => $count + 1,
            'message'     => $approval === QuestionApprovalService::APPROVED
                ? 'Saved and approved.'
                : 'Submitted — waiting for approval.',
        ];
    }

    /**
     * @param array<int|string,string> $errors
     */
    private function explain( array $errors ): string {
        $map = [
            'no_correct_answer'                     => 'Mark which option is correct.',
            'question_needs_text_or_image'          => 'The question needs text or an image.',
            'at_least_two_options_required'         => 'Give at least two options.',
            'duplicate_option_text'                 => 'Two options are identical.',
            'correct_answer_marked_on_empty_option' => 'The correct answer is marked on an empty option.',
        ];

        $out = [];

        foreach ( $errors as $code ) {
            $out[] = $map[ (string) $code ] ?? ucfirst( str_replace( '_', ' ', (string) $code ) );
        }

        return implode( ' ', array_unique( $out ) ) ?: 'That question could not be saved.';
    }

    /**
     * GET /question-sets?subject_id=&level_id=&department_id=&exam_type=
     * Load an existing set (or return null) for the given scope.
     */
    public function get_set( $request ) {
        $school_id  = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $scope      = new Scope();
        $actor      = $scope->actor();
        $subject_id = absint( $request->get_param( 'subject_id' ) ?? 0 );
        $exam_type  = sanitize_key( (string) ( $request->get_param( 'exam_type' ) ?? 'objective' ) );

        // A set is identified by level + department now. class_id is still accepted
        // so an older bookmark or a deep link built from a class keeps working — it
        // is resolved to the level it belongs to.
        $level_id      = absint( $request->get_param( 'level_id' ) ?? 0 );
        $department_id = absint( $request->get_param( 'department_id' ) ?? 0 );
        $class_id      = absint( $request->get_param( 'class_id' ) ?? 0 );

        if ( ! $level_id && $class_id ) {
            $resolved      = ( new QuestionSetService() )->scope_for_class( $school_id, $class_id );
            $level_id      = $resolved['level_id'];
            $department_id = $resolved['department_id'];
        }

        if ( ! $subject_id || ! $level_id ) {
            return [ 'success' => false, 'error' => 'missing_params' ];
        }

        // Which bank is being asked for: the WAEC-structured paper, or the school's
        // own. They are separate sets for the same subject and must not be mixed.
        $waec_mode = (bool) ( $request->get_param( 'waec_mode' ) ?? false );

        $ay_service = new AcademicYearService();
        $session    = $ay_service->current_session( $school_id );
        $session_id = absint( $session['id'] ?? 0 );
        $term       = $ay_service->resolve_current_term( $school_id, $session_id );
        $term_id    = absint( $term['id'] ?? 0 );

        $service = new QuestionSetService();

        // Is a continuous assessment window open right now?
        //
        // If it is, the teacher is writing CA questions and the set belongs to that
        // window — not to the term's examination. Keeping them apart is what lets
        // the CA bank be offered back as an extra pool when the terminal paper is
        // built later, instead of the two silently merging.
        // The bank writes to whichever window the office has opened. There is only
        // ever one, so a teacher cannot write into the wrong assessment.
        $window_service = new \EduCBTPro\Services\QuestionWindowService();
        $window         = $window_service->current( $school_id );

        // Practice requires an explicit opt-in — a teacher must click the
        // "Set Practice Questions" button on the closed notice to enter practice
        // mode. This prevents confusion with live exams or assessments.
        if ( ! $window ) {
            $opt_in = ! empty( $request->get_param( 'opt_in_practice' ) ) || ! empty( $request->get_param( 'practice_opt_in' ) );
            if ( $opt_in ) {
                $window = $window_service->practice( $school_id );
            }
        }
        $series_id = $window ? absint( $window['series_id'] ?? 0 ) : 0;

        $set = $service->find_set( $school_id, $session_id, $term_id, $subject_id, $level_id, $department_id, $exam_type, 0, $series_id, $waec_mode );

        $questions = [];
        $sibling   = null;

        if ( $set ) {
            $set['delivery_mode'] = (string) ( $set['delivery_mode'] ?? 'cbt' );
            $set['waec_mode']     = (int) ( $set['waec_mode'] ?? 0 );
            $set['theory_on_paper'] = (int) ( $set['theory_on_paper'] ?? 0 );

            // When a set is in WAEC mode the client needs the paper blueprint, not
            // just a flag — which sections exist, how many items each needs, and how
            // many are already written.  Fetch the sibling set first so we can pass
            // its ID to full_progress — the panel shows ALL papers at once.
            $sibling   = $service->get_sibling_set( $school_id, $session_id, $term_id, $subject_id, $level_id, $department_id, $exam_type );
            $sibling_id = 0;
            if ( $sibling ) {
                $sibling['delivery_mode'] = (string) ( $sibling['delivery_mode'] ?? 'cbt' );
                $sibling['question_count'] = $service->question_count( absint( $sibling['id'] ) );
                $sibling['min_required'] = $service->get_min_required( $school_id, $subject_id, $level_id, $sibling['exam_type'] );
                $set['_sibling'] = $sibling;
                $sibling_id = absint( $sibling['id'] );
            }

            if ( ! empty( $set['waec_mode'] ) ) {
                $set['waec'] = \EduCBTPro\Services\WaecBlueprintService::full_progress(
                    $school_id,
                    absint( $set['id'] ),
                    $sibling_id,
                    (string) ( $set['delivery_mode'] ?? 'cbt' ),
                    (string) ( $set['exam_type'] ?? 'objective' )
                );
            }
            $questions = $service->get_questions( absint( $set['id'] ) );
            // Also fix the current set's min_required to the live value.
            $set['min_required'] = $service->get_min_required( $school_id, $subject_id, $level_id, $exam_type );
        }

        $quotas = ( new QuestionApprovalService() )->quotas( $school_id );

        return [
            'success'   => true,
            'set'       => $set,
            'questions' => $questions,
            'quotas'    => $quotas,
        ];
    }

    /**
     * POST /question-sets
     * Create a new set (or load existing) for the given scope.
     */
    public function create_or_load_set( $request ) {
        $school_id  = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $scope      = new Scope();
        $actor      = $scope->actor();
        $subject_id = absint( $request->get_param( 'subject_id' ) ?? 0 );
        $exam_type  = sanitize_key( (string) ( $request->get_param( 'exam_type' ) ?? 'objective' ) );
        $marks      = (float) ( $request->get_param( 'default_marks' ) ?? 1 );
        $delivery_mode = sanitize_key( (string) ( $request->get_param( 'delivery_mode' ) ?? 'cbt' ) );
        if ( ! in_array( $delivery_mode, [ 'cbt', 'written' ], true ) ) {
            $delivery_mode = 'cbt';
        }
        $waec_mode = (bool) ( $request->get_param( 'waec_mode' ) ?? false );
        // A theory set the students answer on paper: shown read only on screen, marks entered by the teacher.
        $theory_on_paper = $exam_type === 'theory' && (bool) ( $request->get_param( 'theory_on_paper' ) ?? false );
        $theory_answer_count = TheoryChoice::normalise_answer_count( $request->get_param( 'theory_answer_count' ) );

        // Same resolution as the GET: level + department identify the set, class_id
        // is accepted and resolved so older links keep working.
        $level_id      = absint( $request->get_param( 'level_id' ) ?? 0 );
        $department_id = absint( $request->get_param( 'department_id' ) ?? 0 );
        $class_id      = absint( $request->get_param( 'class_id' ) ?? 0 );

        if ( ! $level_id && $class_id ) {
            $resolved      = ( new QuestionSetService() )->scope_for_class( $school_id, $class_id );
            $level_id      = $resolved['level_id'];
            $department_id = $resolved['department_id'];
        }

        if ( ! $subject_id || ! $level_id ) {
            return new \WP_Error( 'educbt_missing_params', 'Subject and class level are required.', [ 'status' => 400 ] );
        }

        $ay_service = new AcademicYearService();
        $session    = $ay_service->current_session( $school_id );
        $session_id = absint( $session['id'] ?? 0 );
        $term       = $ay_service->resolve_current_term( $school_id, $session_id );
        $term_id    = absint( $term['id'] ?? 0 );

        // Two different failures, two different instructions. Saying only "save
        // failed" for either is what sent this bug round in circles.
        if ( ! $session_id ) {
            return new \WP_Error(
                'educbt_no_active_session',
                'No academic session is marked as current. Open School → Settings → Sessions and mark one current, then reload this page.',
                [ 'status' => 400 ]
            );
        }

        if ( ! $term_id ) {
            return new \WP_Error(
                'educbt_no_active_term',
                'The current session has no terms yet. Add its terms under School → Settings → Sessions, then reload this page.',
                [ 'status' => 400 ]
            );
        }

        $service = new QuestionSetService();

        // Is a continuous assessment window open right now?
        //
        // If it is, the teacher is writing CA questions and the set belongs to that
        // window — not to the term's examination. Keeping them apart is what lets
        // the CA bank be offered back as an extra pool when the terminal paper is
        // built later, instead of the two silently merging.
        // The bank writes to whichever window the office has opened. There is only
        // ever one, so a teacher cannot write into the wrong assessment.
        $window_service = new \EduCBTPro\Services\QuestionWindowService();
        $window         = $window_service->current( $school_id );

        // Practice requires an explicit opt-in — a teacher must click the
        // "Set Practice Questions" button on the closed notice to enter practice
        // mode. This prevents confusion with live exams or assessments.
        if ( ! $window ) {
            $opt_in = ! empty( $request->get_param( 'opt_in_practice' ) ) || ! empty( $request->get_param( 'practice_opt_in' ) );
            if ( $opt_in ) {
                $window = $window_service->practice( $school_id );
            }
        }
        $series_id = $window ? absint( $window['series_id'] ?? 0 ) : 0;

        // Nothing may be written while the bank is shut.
        //
        // Enforced here rather than only in the interface, because a stale browser
        // tab left open from a previous window would otherwise keep posting
        // questions into an assessment the school has already moved on from.
        if ( ! $window ) {
            return new \WP_Error(
                'educbt_bank_closed',
                'The question bank is closed. Your school opens it when an examination or assessment is ready for questions.',
                [ 'status' => 409 ]
            );
        }

        // A CA test is objective only. It is marked the morning after it is sat, and
        // a theory section would defeat that. Practice exams may include theory.
        if ( $series_id > 0 && $exam_type !== 'objective' && $window && ! empty( $window['is_ca'] ) ) {
            return new \WP_Error(
                'educbt_ca_objective_only',
                'A continuous assessment test takes objective questions only.',
                [ 'status' => 400 ]
            );
        }

        // The series may have already decided the format for every subject in it
        // — the client hides the CBT/Written toggle in that case, but the choice
        // is enforced here too rather than trusted from the form.
        $forced_delivery = $service->governing_assessment_mode( $school_id, $series_id );
        if ( in_array( $forced_delivery, [ 'cbt', 'written' ], true ) ) {
            $delivery_mode = $forced_delivery;
        }

        // Try to find existing first.
        $set = $service->find_set( $school_id, $session_id, $term_id, $subject_id, $level_id, $department_id, $exam_type, 0, $series_id, $waec_mode );

        if ( ! $set ) {
            $result = $service->create_set( $school_id, $session_id, $term_id, $subject_id, $level_id, $department_id, $exam_type, (int) $actor['id'], $marks, $delivery_mode, $waec_mode, $series_id, $theory_on_paper );
            if ( empty( $result['id'] ) ) {
                return new \WP_Error( 'educbt_create_failed', 'Could not create question set.', [ 'status' => 400 ] );
            }
            $set = $service->find_set( $school_id, $session_id, $term_id, $subject_id, $level_id, $department_id, $exam_type, 0, $series_id, $waec_mode );
        } else {
            $needs_reload = false;

            if ( (int) ( $set['waec_mode'] ?? 0 ) !== ( $waec_mode ? 1 : 0 ) ) {
                // An EXISTING set had its WAEC flag ignored, so unticking the box saved
                // nothing: the next reload read the old value back and the checkbox
                // reappeared ticked. Switching a set between WAEC and ordinary structure
                // is a normal thing to do while setting a paper, so it is persisted.
                //
                // Only the flag changes. Questions already written stay where they are —
                // discarding them because a teacher toggled a checkbox would be a far
                // worse outcome than a set whose sections need reassigning.
                $service->set_waec_mode( $school_id, absint( $set['id'] ), $waec_mode );
                $needs_reload = true;
            }

            // Delivery mode is adjustable right up until the set is handed in —
            // after that it describes work already submitted, so an approved or
            // submitted set is left alone rather than silently rewritten. This is
            // what makes the forced governance above actually stick for a set
            // that was created before the series decided the format.
            if (
                $service->is_editable_status( (string) ( $set['status'] ?? '' ) )
                && $delivery_mode !== (string) ( $set['delivery_mode'] ?? 'cbt' )
            ) {
                $service->set_delivery_mode( $school_id, absint( $set['id'] ), $delivery_mode );
                $needs_reload = true;
            }

            // The on-paper choice behaves like the delivery mode: adjustable until the set is handed in. Only a
            // request that actually carries the field changes it, so an older client that never sends it cannot
            // switch a set back by accident.
            if ( $exam_type === 'theory' && $request->get_param( 'theory_on_paper' ) !== null
                && (int) ( $set['theory_on_paper'] ?? 0 ) !== ( $theory_on_paper ? 1 : 0 )
                && $service->set_theory_on_paper( $school_id, absint( $set['id'] ), $theory_on_paper )
            ) {
                $needs_reload = true;
            }

            // How many theory questions each student answers: the same rule, adjustable until the set is handed in, and
            // changed only by a request that carries it.
            if ( $exam_type === 'theory' && $request->get_param( 'theory_answer_count' ) !== null
                && (int) ( $set['theory_answer_count'] ?? 0 ) !== $theory_answer_count
                && $service->set_theory_answer_count( $school_id, absint( $set['id'] ), $theory_answer_count )
            ) {
                $needs_reload = true;
            }

            if ( $needs_reload ) {
                $set = $service->find_set( $school_id, $session_id, $term_id, $subject_id, $level_id, $department_id, $exam_type, 0, $series_id, $waec_mode );
            }
        }

        $questions = $set ? $service->get_questions( absint( $set['id'] ) ) : [];
        if ( $set ) {
            $set['delivery_mode'] = (string) ( $set['delivery_mode'] ?? 'cbt' );
            $set['waec_mode']     = (int) ( $set['waec_mode'] ?? 0 );
            $set['theory_on_paper'] = (int) ( $set['theory_on_paper'] ?? 0 );
            $set['theory_answer_count'] = (int) ( $set['theory_answer_count'] ?? 0 );
            if ( $exam_type === 'theory' ) {
                $tally = $service->theory_tally( absint( $set['id'] ) );
                $set['theory_written']    = $tally['written'];
                $set['theory_compulsory'] = $tally['compulsory'];
                $set['theory_notice']     = TheoryChoice::notice( $set['theory_answer_count'], $tally['compulsory'] );
            }
        }

        return [
            'success'   => true,
            'set'       => $set,
            'questions' => $questions,
        ];
    }

    /**
     * POST /question-sets/{id}/questions
     */



    /**
     * List this term's CA questions for a subject and level.
     */
    public function ca_pool( $request ) {
        $school_id = absint( ( new TenantContext() )->get_school_id() ?? 0 );

        $ay         = new AcademicYearService();
        $session    = $ay->current_session( $school_id );
        $session_id = absint( $session['id'] ?? 0 );
        $term       = $ay->resolve_current_term( $school_id, $session_id );

        $pool = ( new \EduCBTPro\Services\CaTestWindowService() )->reusable_pool(
            $school_id,
            $session_id,
            absint( $term['id'] ?? 0 ),
            absint( $request->get_param( 'subject_id' ) ?? 0 ),
            absint( $request->get_param( 'level_id' ) ?? 0 )
        );

        return [ 'success' => true, 'questions' => $pool ];
    }

    /**
     * Copy selected CA questions into the set being built.
     *
     * Copied, not moved. The CA test has already been sat and its results stand on
     * those questions; moving them would break the record of what was asked.
     */
    public function import_ca_pool( $request ) {
        global $wpdb;

        $school_id = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $set_id    = absint( $request->get_param( 'set_id' ) ?? 0 );
        $ids       = array_values( array_filter( array_map( 'absint', (array) $request->get_param( 'question_ids' ) ) ) );

        if ( $set_id <= 0 || empty( $ids ) ) {
            return new \WP_Error( 'educbt_nothing_selected', 'Choose at least one question to bring across.', [ 'status' => 400 ] );
        }

        $service = new QuestionSetService();
        $set     = $service->get_set( $school_id, $set_id );

        if ( ! $set ) {
            return new \WP_Error( 'educbt_set_not_found', 'Question set not found.', [ 'status' => 404 ] );
        }

        $questions = $wpdb->prefix . 'educbt_questions';
        $options   = \EduCBTPro\Core\Schema::table( 'question_options' );

        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$questions} WHERE school_id = %d AND id IN ({$placeholders})",
                array_merge( [ $school_id ], $ids )
            ),
            ARRAY_A
        );

        $sequence = absint(
            $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(sequence),0) FROM {$questions} WHERE question_set_id = %d", $set_id ) )
        );

        $copied = 0;

        foreach ( $rows as $row ) {
            $original = absint( $row['id'] );

            unset( $row['id'], $row['created_at'], $row['updated_at'] );

            $row['question_set_id'] = $set_id;
            $row['sequence']        = ++$sequence;
            // A copied question starts unreviewed. It was approved for a CA test,
            // not for this paper, and the reviewer must see it here too.
            $row['approval_status'] = 'pending';
            $row['reviewed_by']     = null;
            $row['reviewed_at']     = null;

            $wpdb->insert( $questions, $row );
            $new_id = absint( $wpdb->insert_id );

            if ( $new_id <= 0 ) {
                continue;
            }

            $opts = (array) $wpdb->get_results(
                $wpdb->prepare( "SELECT * FROM {$options} WHERE question_id = %d ORDER BY sort_order ASC", $original ),
                ARRAY_A
            );

            foreach ( $opts as $opt ) {
                unset( $opt['id'] );
                $opt['question_id'] = $new_id;
                $wpdb->insert( $options, $opt );
            }

            $copied++;
        }

        return [ 'success' => true, 'copied' => $copied ];
    }

    /**
     * Accept an image file from the author's device and return a usable URL.
     *
     * Deliberately narrow: images only, size capped, and the file is renamed so a
     * user-supplied filename can never be used to place something executable in the
     * uploads directory.
     */
    public function upload_question_image( $request ) {
        if ( empty( $_FILES['file'] ) ) {
            return new \WP_Error( 'educbt_no_file', 'No image was received.', [ 'status' => 400 ] );
        }

        $file = $_FILES['file'];

        if ( ! empty( $file['error'] ) ) {
            return new \WP_Error( 'educbt_upload_error', 'That image could not be uploaded.', [ 'status' => 400 ] );
        }

        // 5 MB. A question diagram photographed on a phone is well under this; a
        // larger file is almost always an unscaled photo that would slow the exam
        // room down for every student sitting the paper.
        if ( (int) $file['size'] > 5 * 1024 * 1024 ) {
            return new \WP_Error( 'educbt_too_large', 'That image is larger than 5MB. Please reduce it and try again.', [ 'status' => 400 ] );
        }

        $check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
        $allowed = [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ];

        if ( empty( $check['type'] ) || ! in_array( $check['type'], $allowed, true ) ) {
            return new \WP_Error( 'educbt_bad_type', 'Only JPG, PNG, GIF or WEBP images can be attached.', [ 'status' => 400 ] );
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';

        $school_id = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $ext       = pathinfo( (string) $check['proper_filename'] ?: $file['name'], PATHINFO_EXTENSION );
        $ext       = preg_replace( '/[^a-zA-Z0-9]/', '', (string) $ext ) ?: 'jpg';

        // Never trust the supplied name.
        $file['name'] = sprintf( 'educbt-q%d-%s.%s', $school_id, wp_generate_password( 12, false ), strtolower( $ext ) );

        $moved = wp_handle_upload( $file, [ 'test_form' => false, 'mimes' => [
            'jpg|jpeg' => 'image/jpeg',
            'png'      => 'image/png',
            'gif'      => 'image/gif',
            'webp'     => 'image/webp',
        ] ] );

        if ( ! empty( $moved['error'] ) ) {
            return new \WP_Error( 'educbt_move_failed', (string) $moved['error'], [ 'status' => 500 ] );
        }

        return [ 'success' => true, 'url' => esc_url_raw( (string) $moved['url'] ) ];
    }

    public function add_question( $request ) {
        $school_id = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $set_id    = absint( $request['set_id'] ?? 0 );

        $data = [
            'stem'          => (string) ( $request->get_param( 'stem' ) ?? $request->get_param( 'question_text' ) ?? '' ),
            'marks'         => (float) ( $request->get_param( 'marks' ) ?? 1 ),
            'options'       => (array) ( $request->get_param( 'options' ) ?? [] ),
            'sub_items'     => (array) ( $request->get_param( 'sub_items' ) ?? [] ),
            'explanation'   => (string) ( $request->get_param( 'explanation' ) ?? '' ),
            'marking_guide' => (string) ( $request->get_param( 'marking_guide' ) ?? '' ),
            'source_method' => sanitize_key( (string) ( $request->get_param( 'source_method' ) ?? 'manual' ) ),
            // Which WAEC section this question belongs to, e.g. "paper1:antonyms".
            // Empty for an ordinary paper, which has no sections.
            'section'       => sanitize_text_field( (string) ( $request->get_param( 'section' ) ?? '' ) ),
            'difficulty'    => sanitize_key( (string) ( $request->get_param( 'difficulty' ) ?? 'medium' ) ),
            'passage_id'    => absint( $request->get_param( 'passage_id' ) ?? 0 ),
            'stem_image_id' => (string) ( $request->get_param( 'stem_image_id' ) ?? '' ),
            // Theory only: every student gets this question.
            'is_compulsory' => ! empty( $request->get_param( 'is_compulsory' ) ) ? 1 : 0,
            'parent_graded' => ! empty( $request->get_param( 'parent_graded' ) ) ? 1 : 0,
        ];

        $scope      = new Scope();
        $actor      = $scope->actor();
        $can_approve = Gate::allows( Capabilities::APPROVE_QUESTIONS );

        $service = new QuestionSetService();
        $result  = $service->add_question( $school_id, $set_id, $data, (int) $actor['id'], $can_approve );

        if ( empty( $result['success'] ) ) {
            $code = (string) ( $result['error'] ?? '' );

            $messages = [
                'set_not_found'     => 'Question set not found.',
                'set_locked'        => 'This set is locked — it has been submitted or approved.',
                'not_assigned'      => 'You are not assigned to this subject/class.',
                'stem_required'     => 'Question text is required.',
                'no_correct_answer' => 'Mark which option is correct.',
                'min_two_options'   => 'Give at least two options.',
                'marks_required'    => 'Marks must be greater than zero.',
                'passage_required'  => 'Cloze, comprehension and summary questions are written about a passage. Choose or add the passage first.',
                'insert_failed'     => 'The database rejected the question. This usually means a pending schema update — deactivate and reactivate EduCBT Pro, then try again.',
            ];

            $msg = $messages[ $code ] ?? 'Could not save the question.';

            return new \WP_Error( 'educbt_add_failed', $msg, [ 'status' => 400, 'reason' => $code ] );
        }

        return [ 'success' => true, 'id' => absint( $result['id'] ) ];
    }

    /**
     * PUT /question-sets/{id}/questions/{qid}
     */
    public function update_question( $request ) {
        $school_id   = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $set_id      = absint( $request['set_id'] ?? 0 );
        $question_id = absint( $request['question_id'] ?? 0 );

        // Only pass through what was actually sent. The service treats a present
        // `options` or `sub_items` key as "replace these", so defaulting them to an
        // empty array meant any partial update silently deleted the options or the
        // sub-questions it had not been given.
        $data = [
            'stem'  => (string) ( $request->get_param( 'stem' ) ?? $request->get_param( 'question_text' ) ?? '' ),
            'marks' => (float) ( $request->get_param( 'marks' ) ?? 1 ),
        ];

        foreach ( [ 'options', 'sub_items' ] as $key ) {
            $value = $request->get_param( $key );
            if ( $value !== null ) {
                $data[ $key ] = (array) $value;
            }
        }

        // The image, the passage it belongs to, and its instructions are all
        // editable after saving. They must be forwarded when present, or an edit
        // silently strips the diagram off a question that had one.
        foreach ( [ 'image_reference', 'instructions' ] as $key ) {
            $value = $request->get_param( $key );
            if ( $value !== null ) {
                $data[ $key ] = $key === 'image_reference'
                    ? esc_url_raw( (string) $value )
                    : sanitize_textarea_field( (string) $value );
            }
        }

        $passage = $request->get_param( 'passage_id' );
        if ( $passage !== null ) {
            $data['passage_id'] = absint( $passage ) ?: null;
        }

        $section = $request->get_param( 'section' );
        if ( $section !== null ) {
            $data['section'] = (string) $section;
        }

        // Only a request that actually carries the tick changes it, so an older client cannot clear it by accident.
        if ( $request->get_param( 'is_compulsory' ) !== null ) {
            $data['is_compulsory'] = ! empty( $request->get_param( 'is_compulsory' ) ) ? 1 : 0;
        }

        if ( $request->get_param( 'parent_graded' ) !== null ) {
            $data['parent_graded'] = ! empty( $request->get_param( 'parent_graded' ) ) ? 1 : 0;
        }

        foreach ( [ 'explanation', 'marking_guide' ] as $key ) {
            $value = $request->get_param( $key );
            if ( $value !== null ) {
                $data[ $key ] = (string) $value;
            }
        }

        $service = new QuestionSetService();
        $result  = $service->update_question( $school_id, $set_id, $question_id, $data );

        if ( empty( $result['success'] ) ) {
            $code = (string) ( $result['error'] ?? '' );

            $messages = [
                'set_locked'         => 'This set is locked.',
                'not_assigned'       => 'You are not assigned to this subject/class.',
                'set_not_found'      => 'Question set not found.',
                'question_not_found' => 'That question is not in this set.',
                'parent_graded_locked' => 'This question is already in an exam paper or has been answered, so whether the main question carries its own marks can no longer be changed.',
                'passage_not_found'  => 'That passage was not found.',
                'passage_required'   => 'Cloze, comprehension and summary questions are written about a passage. Choose or add the passage first.',
                'no_correct_answer'  => 'Mark which option is correct.',
                'min_two_options'    => 'Give at least two options.',
            ];

            $msg = $messages[ $code ] ?? 'Could not update the question.';

            return new \WP_Error( 'educbt_update_failed', $msg, [ 'status' => 400, 'reason' => $code ] );
        }

        return [ 'success' => true ];
    }

    /**
     * DELETE /question-sets/{id}/questions/{qid}
     */
    public function delete_question( $request ) {
        $school_id   = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $set_id      = absint( $request['set_id'] ?? 0 );
        $question_id = absint( $request['question_id'] ?? 0 );

        $service = new QuestionSetService();
        $result  = $service->delete_question( $school_id, $set_id, $question_id );

        if ( empty( $result['success'] ) ) {
            $msg = $result['error'] === 'set_locked' ? 'This set is locked.'
                : 'Could not delete the question.';
            return new \WP_Error( 'educbt_delete_q_failed', $msg, [ 'status' => 400 ] );
        }

        return [ 'success' => true ];
    }

    /**
     * POST /question-sets/{id}/questions/{qid}/duplicate
     */
    public function duplicate_question( $request ) {
        $school_id   = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $set_id      = absint( $request['set_id'] ?? 0 );
        $question_id = absint( $request['question_id'] ?? 0 );

        $service = new QuestionSetService();
        $result  = $service->duplicate_question( $school_id, $set_id, $question_id );

        if ( empty( $result['success'] ) ) {
            return new \WP_Error( 'educbt_duplicate_failed', 'Could not duplicate the question.', [ 'status' => 400 ] );
        }

        return [ 'success' => true, 'id' => absint( $result['id'] ) ];
    }

    /**
     * POST /question-sets/{id}/reorder
     */
    public function reorder( $request ) {
        $school_id = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $set_id    = absint( $request['set_id'] ?? 0 );
        $order     = (array) ( $request->get_json_params() ?? [] );

        $service = new QuestionSetService();
        $result  = $service->reorder( $school_id, $set_id, $order );

        if ( empty( $result['success'] ) ) {
            return new \WP_Error( 'educbt_reorder_failed', 'Could not reorder questions.', [ 'status' => 400 ] );
        }

        return [ 'success' => true ];
    }

    /**
     * POST /question-sets/{id}/submit
     */
    public function submit_set( $request ) {
        $school_id = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $scope     = new Scope();
        $actor     = $scope->actor();
        $set_id    = absint( $request['set_id'] ?? 0 );

        $service = new QuestionSetService();

        // Principals, vice principals and exam officers review questions, so they do not submit other people's. The one
        // exception is a subject that has been assigned to them: there they are the subject teacher, and the questions must
        // be submitted like anyone's. Being allowed to approve does not change that, since approval is still a separate step
        // in the approvals queue. A set they prepared on a teacher's behalf is the teacher's to submit.
        if ( $scope->is_school_wide() ) {
            $own_set = $service->get_set( $school_id, $set_id );
            if ( ! $own_set || ! $service->actor_teaches_set( $school_id, $own_set ) ) {
                return [
                    'success' => false,
                    'error'   => 'reviewers_cannot_submit',
                    'message' => 'You can submit only subjects assigned to you. This one belongs to its subject teacher, who will see it as a draft and submit it.',
                ];
            }
        }

        $result  = $service->submit_set( $school_id, $set_id, (int) $actor['id'] );

        if ( empty( $result['success'] ) ) {
            // Return structured data for below_minimum so the frontend can show
            // the combined shortfall (objective + theory) instead of a generic
            // message that only mentions the first shortfall type.
            if ( $result['error'] === 'below_minimum' ) {
                return [
                    'success'   => false,
                    'error'     => 'below_minimum',
                    'shortfall' => $result['shortfall'] ?? [],
                    'min'       => absint( $result['min'] ?? 0 ),
                    'count'     => absint( $result['count'] ?? 0 ),
                ];
            }

            if ( $result['error'] === 'theory_choice' ) {
                return new \WP_Error( 'educbt_theory_choice', (string) ( $result['message'] ?? 'Check how many theory questions each student answers.' ), [ 'status' => 400 ] );
            }

            $msg = $result['error'] === 'wrong_status' ? 'This set cannot be submitted in its current status.'
                : ( $result['error'] === 'not_assigned' ? 'You are not assigned to this subject/class.'
                : 'Set not found.' );
            return new \WP_Error( 'educbt_submit_failed', $msg, [ 'status' => 400 ] );
        }

        return [ 'success' => true, 'message' => 'Submitted for review.' ];
    }

    public function withdraw_set( $request ) {
        $school_id = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $scope     = new Scope();
        $actor     = $scope->actor();
        $set_id    = absint( $request['set_id'] ?? 0 );

        $service = new QuestionSetService();
        $result = $service->withdraw_set( $school_id, $set_id, (int) $actor['id'] );

        if ( empty( $result['success'] ) ) {
            $msg = $result['error'] === 'cannot_withdraw' ? 'This set cannot be withdrawn in its current status.'
                : ( $result['error'] === 'not_assigned' ? 'You are not assigned to this subject/class.'
                : 'Set not found.' );
            return new \WP_Error( 'educbt_withdraw_failed', $msg, [ 'status' => 400 ] );
        }

        return [ 'success' => true, 'message' => 'Submission withdrawn. The set is back to draft.' ];
    }

    public function delete_set( $request ) {
        $school_id = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $scope     = new Scope();
        $actor     = $scope->actor();
        $set_id    = absint( $request['set_id'] ?? 0 );

        $service = new QuestionSetService();
        $result = $service->delete_set( $school_id, $set_id, (int) $actor['id'] );

        if ( empty( $result['success'] ) ) {
            $msg = $result['error'] === 'cannot_delete' ? 'Only draft or returned sets can be deleted.'
                : ( $result['error'] === 'not_assigned' ? 'You are not assigned to this subject/class.'
                : 'Set not found.' );
            return new \WP_Error( 'educbt_delete_failed', $msg, [ 'status' => 400 ] );
        }

        return [ 'success' => true, 'message' => 'Draft set deleted.' ];
    }

    /**
     * GET /review-queue?subject_id=X&staff_id=Y&level_id=Z
     * Returns questions for inline review on the Approve Questions page.
     */
    public function get_review_queue( $request ) {
        $school_id  = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $subject_id = absint( $request->get_param( 'subject_id' ) );
        $staff_id   = absint( $request->get_param( 'staff_id' ) );
        $level_id   = absint( $request->get_param( 'level_id' ) );
        $set_ids    = sanitize_text_field( (string) $request->get_param( 'set_ids' ) );

        if ( $school_id <= 0 || $subject_id <= 0 ) {
            return new \WP_Error( 'educbt_missing_params', 'Subject and school are required.', [ 'status' => 400 ] );
        }

        $service = new QuestionApprovalService();
        $rows    = $service->review_queue( $school_id, $subject_id, $staff_id, $level_id, $set_ids );

        return [ 'success' => true, 'questions' => $rows ];
    }

    /**
     * POST /questions/decide
     * Approve or send back questions from the Question Bank page.
     */
    public function decide_questions( $request ) {
        $school_id = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $scope     = new Scope();
        $actor     = $scope->actor();

        $subject_id   = absint( $request->get_param( 'subject_id' ) );
        $staff_id     = absint( $request->get_param( 'staff_id' ) );
        $decision     = sanitize_key( (string) $request->get_param( 'decision' ) );
        $note         = (string) $request->get_param( 'note' );
        $question_ids = array_map( 'absint', (array) $request->get_param( 'question_ids' ) );
        $set_ids      = sanitize_text_field( (string) $request->get_param( 'set_ids' ) );

        if ( ! in_array( $decision, [ 'approve', 'revision', 'pending' ], true ) ) {
            return new \WP_Error( 'educbt_invalid_decision', 'Decision must be approve or revision.', [ 'status' => 400 ] );
        }

        $decision_const = $decision === 'approve'
            ? QuestionApprovalService::APPROVED
            : ( $decision === 'revision' ? QuestionApprovalService::REVISION : QuestionApprovalService::PENDING );

        $result = ( new QuestionApprovalService() )->decide(
            $school_id,
            $subject_id,
            $staff_id,
            $decision_const,
            $note,
            (int) $actor['id'],
            $question_ids,
            $set_ids
        );

        if ( empty( $result['success'] ) ) {
            $msg = ( $result['error'] ?? '' ) === 'note_required'
                ? 'Say what needs changing before sending work back.'
                : 'That decision could not be recorded.';
            return new \WP_Error( 'educbt_decide_failed', $msg, [ 'status' => 400 ] );
        }

        return [
            'success' => true,
            'changed' => (int) $result['changed'],
            'sets'    => (int) ( $result['sets'] ?? 0 ),
        ];
    }

    // ---------------------------------------------------------------
    // Passage handlers
    // ---------------------------------------------------------------

    public function list_passages( $request ) {
        $school_id  = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $service    = new QuestionSetService();
        $subject_id = absint( $request->get_param( 'subject_id' ) ?? 0 );

        return rest_ensure_response(
            $service->list_passages( $school_id, $subject_id )
        );
    }

    public function create_passage( $request ) {
        $school_id = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $scope     = new Scope();
        $actor     = $scope->actor();
        $staff_id  = absint( $actor['id'] ?? 0 );
        $service   = new QuestionSetService();

        $result = $service->create_passage( $school_id, $request->get_json_params(), $staff_id );

        return rest_ensure_response( $result );
    }

    public function get_passage( $request ) {
        $school_id   = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $passage_id  = absint( $request->get_param( 'passage_id' ) ?? 0 );
        $service     = new QuestionSetService();

        $passage = $service->get_passage( $school_id, $passage_id );

        if ( ! $passage ) {
            return new \WP_Error( 'not_found', 'Passage not found', [ 'status' => 404 ] );
        }

        return rest_ensure_response( $passage );
    }

    /**
     * POST /question-sets/{set_id}/passage-link   { passage_id, question_ids: [..in reading order..] }
     * passage_id 0 releases the listed questions from any passage.
     */
    public function link_passage( $request ) {
        $school_id = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $set_id    = absint( $request['set_id'] ?? 0 );
        $result    = ( new QuestionSetService() )->link_questions_to_passage(
            $school_id,
            $set_id,
            absint( $request->get_param( 'passage_id' ) ?? 0 ),
            (array) ( $request->get_param( 'question_ids' ) ?? [] )
        );

        if ( empty( $result['success'] ) ) {
            $messages = [
                'set_not_found'     => 'Question set not found.',
                'set_locked'        => 'This set is locked.',
                'not_assigned'      => 'You are not assigned to this subject/class.',
                'passage_not_found' => 'That passage was not found.',
                'question_not_in_set' => 'One of those questions is not in this set.',
            ];
            $code = (string) ( $result['error'] ?? '' );

            return new \WP_Error( 'educbt_passage_link_failed', $messages[ $code ] ?? 'Could not link the questions.', [ 'status' => 400, 'reason' => $code ] );
        }

        return [ 'success' => true, 'linked' => (int) ( $result['linked'] ?? 0 ) ];
    }

    /**
     * DELETE /passages/{id}: removes the passage AND every question written on it. The page shows the warning first
     * (passage_delete_preview) and only sends this once the teacher confirms; the service refuses again if anything
     * is submitted, approved, in a paper or answered, so a stale page cannot erase exam material.
     */
    public function delete_passage( $request ) {
        $school_id   = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $passage_id  = absint( $request->get_param( 'passage_id' ) ?? 0 );
        $service     = new QuestionSetService();

        $r = $service->delete_passage_with_questions( $school_id, $passage_id );

        return rest_ensure_response( [ 'success' => ! empty( $r['success'] ), 'error' => $r['error'] ?? '', 'deleted_questions' => (int) ( $r['deleted_questions'] ?? 0 ) ] );
    }

    public function passage_delete_preview( $request ) {
        $school_id  = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $passage_id = absint( $request->get_param( 'passage_id' ) ?? 0 );

        return rest_ensure_response( ( new QuestionSetService() )->passage_delete_preview( $school_id, $passage_id ) );
    }

    /** POST /passages/{id}/edit { title, instructions, body }. Same permission rule as deleting: only where the questions on it are still editable. */
    public function edit_passage( $request ) {
        $school_id  = absint( ( new TenantContext() )->get_school_id() ?? 0 );
        $passage_id = absint( $request->get_param( 'passage_id' ) ?? 0 );
        $service    = new QuestionSetService();

        $r = $service->edit_passage( $school_id, $passage_id, [
            'title'        => (string) $request->get_param( 'title' ),
            'instructions' => (string) $request->get_param( 'instructions' ),
            'body'         => (string) $request->get_param( 'body' ),
        ] );

        return rest_ensure_response( $r );
    }

}
