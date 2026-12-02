<?php

namespace EduCBTPro\Services;

use EduCBTPro\Core\Capabilities;
use EduCBTPro\Core\EventDispatcher;
use EduCBTPro\Core\ExamClock;
use EduCBTPro\Core\Schema;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * THE LIFECYCLE OF AN EXAMINATION PAPER, as the office and the students see it.
 *
 *   Unpublished  ->  Scheduled  ->  Live  ->  Closed
 *
 * The state is DERIVED, never stored: it comes from the stored publication status plus the paper clock (ExamClock::lifecycle).
 * No column was added and no existing row is rewritten, so every historical paper keeps its meaning and an upgrade changes nothing.
 *
 * This class answers three questions for the interface, in one place so the list, the dashboard, the student pages and the tests
 * cannot disagree:
 *
 *   state()    which of the four states is this paper in right now?
 *   actions()  which buttons make sense for that state, for this person?
 *   withdraw() manual Unpublish, done safely: attempts are never discarded, and a live paper's active sittings are submitted
 *              (not dropped) through the same path an invigilator uses.
 *
 * MANUAL UNPUBLISH IS NOT AUTOMATIC CLOSURE. A person withdrawing a paper is a deliberate act that is recorded and, for a live
 * paper, needs explicit confirmation. A paper reaching its closing time is the schedule working as set and changes nothing about
 * its publication.
 */
class PaperLifecycleService {

    public const ACTION_EDIT        = 'edit';
    public const ACTION_PUBLISH     = 'publish';
    public const ACTION_RECOMPOSE   = 'recompose';
    public const ACTION_VIEW        = 'view_details';
    public const ACTION_RESCHEDULE  = 'reschedule';
    public const ACTION_UNPUBLISH   = 'unpublish';
    public const ACTION_PROGRESS    = 'view_progress';
    public const ACTION_ATTEMPTS    = 'view_attempts';
    public const ACTION_RETAKE      = 'retake';
    public const ACTION_DELETE      = 'delete';
    public const ACTION_CODE        = 'access_code';

    private ExamClock $clock;

    public function __construct( ?ExamClock $clock = null ) {
        $this->clock = $clock ?? new ExamClock();
    }

    /**
     * The lifecycle state of a paper row.
     */
    public function state( array $paper, ?int $now = null ): string {
        return $this->clock->lifecycle( $paper, $now );
    }

    /**
     * Words and colours for the status indicator. The label is the state in plain words; it is shown beside the buttons so the
     * state never has to be guessed from which button happens to be present.
     *
     * @return array{label:string,hint:string,css:string}
     */
    public function indicator( string $state ): array {
        switch ( $state ) {
            case ExamClock::STATE_SCHEDULED:
                return [ 'label' => 'Scheduled', 'hint' => 'Published. Opens at its start time; students cannot start it yet.', 'css' => 'scheduled' ];
            case ExamClock::STATE_LIVE:
                return [ 'label' => 'Live', 'hint' => 'Open now. Students can start or carry on within their own time.', 'css' => 'live' ];
            case ExamClock::STATE_CLOSED:
                return [ 'label' => 'Closed', 'hint' => 'The closing time has passed. Nobody can start; remaining sittings were submitted.', 'css' => 'closed' ];
            default:
                return [ 'label' => 'Unpublished', 'hint' => 'Not released to students.', 'css' => 'unpublished' ];
        }
    }

    /**
     * The number of students writing this paper right now (attempts still in progress).
     */
    public function active_attempts( int $school_id, int $paper_id ): int {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . Schema::table( 'attempts' ) . ' WHERE school_id = %d AND paper_id = %d AND status = %s',
                $school_id,
                $paper_id,
                AttemptService::STATUS_IN_PROGRESS
            )
        );
    }

    /**
     * How many attempts of any kind exist on the paper: whether anyone has started writing at all.
     */
    public function attempt_count( int $school_id, int $paper_id ): int {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . Schema::table( 'attempts' ) . ' WHERE school_id = %d AND paper_id = %d',
                $school_id,
                $paper_id
            )
        );
    }

    /**
     * The buttons that make sense for a paper, in the order they should appear.
     *
     * It reuses the permissions the plugin already has and invents none: managing a paper needs MANAGE_PAPERS (the same gate every
     * existing paper action uses), watching a live paper needs INVIGILATE, and looking at attempts or results needs VIEW_RESULTS
     * or VIEW_EXAMS. $can is a callable( string $capability ): bool so the rule is testable for any role without a login.
     *
     * @param array<string,mixed> $paper         exam_papers row (+ composed, if known)
     * @param int                 $attempt_count attempts of any kind on the paper
     * @param callable            $can           capability check
     * @return array<int,string>  ACTION_* constants
     */
    public function actions( array $paper, int $attempt_count, callable $can ): array {
        $state  = $this->state( $paper );
        $manage = (bool) $can( Capabilities::MANAGE_PAPERS );
        $watch  = (bool) $can( Capabilities::INVIGILATE ) || $manage;
        $look   = (bool) $can( Capabilities::VIEW_RESULTS ) || (bool) $can( Capabilities::VIEW_EXAMS ) || $manage;
        $is_practice = ! empty( $paper['is_practice'] );
        $out    = [];

        switch ( $state ) {
            case ExamClock::STATE_UNPUBLISHED:
                if ( $manage ) {
                    // Nothing has been released, so everything about the paper may still change. A written paper is printed, so it
                    // has no question pool to compose.
                    if ( (string) ( $paper['delivery_mode'] ?? 'cbt' ) !== 'written' ) {
                        $out[] = self::ACTION_RECOMPOSE;
                    }
                    $out[] = self::ACTION_PUBLISH;
                    if ( $attempt_count === 0 ) {
                        $out[] = self::ACTION_DELETE;
                    }
                }
                break;

            case ExamClock::STATE_SCHEDULED:
                $out[] = self::ACTION_VIEW;
                if ( $manage ) {
                    $out[] = self::ACTION_RESCHEDULE;
                    $out[] = self::ACTION_UNPUBLISH;
                }
                break;

            case ExamClock::STATE_LIVE:
                $out[] = self::ACTION_VIEW;
                if ( $watch ) {
                    $out[] = self::ACTION_PROGRESS;
                }
                if ( $manage ) {
                    // Unpublishing a live paper is allowed, but it is a withdrawal with a confirmation (see withdraw()).
                    $out[] = self::ACTION_UNPUBLISH;
                }
                break;

            case ExamClock::STATE_CLOSED:
                $out[] = self::ACTION_VIEW;
                if ( $look ) {
                    $out[] = self::ACTION_ATTEMPTS;
                }
                // A whole class sits a paper again: the existing retake workflow. Whether it is allowed is the retake's own rule
                // (ExamPaperService::retake_refusal), so this button can never offer what the retake would then refuse.
                if ( $manage && ! $is_practice && ( new ExamPaperService() )->retake_refusal( $paper ) === '' ) {
                    $out[] = self::ACTION_RETAKE;
                }
                break;
        }

        return $out;
    }

    /**
     * The ONE main button for a paper, and the rest (shown under "More").
     *
     * People who are not technical should see a single obvious next step. Which one it is follows what the office usually needs
     * the moment they look at a paper in that state:
     *
     *   Unpublished  Publish         the step that moves it forward (Compose/Recompose is the fallback if the person cannot publish)
     *   Scheduled    View details    it is simply waiting; Reschedule and Unpublish are consequential, so they sit under More
     *   Live         View progress   "who is writing right now?"; Unpublish stays under More so it cannot be hit by accident
     *   Closed       View attempts   the results are why anyone opens a finished paper
     *
     * If the person is not allowed the preferred action, the first action they ARE allowed becomes the main one, so every row has
     * a main button whenever it has any action at all. The two lists together are exactly actions(): nothing is added or hidden.
     *
     * @param array<int,string> $actions the result of actions()
     * @return array{primary:?string,more:array<int,string>}
     */
    public function split_actions( array $paper, array $actions ): array {
        if ( ! $actions ) {
            return [ 'primary' => null, 'more' => [] ];
        }

        $prefer = [
            ExamClock::STATE_UNPUBLISHED => self::ACTION_PUBLISH,
            ExamClock::STATE_SCHEDULED   => self::ACTION_VIEW,
            ExamClock::STATE_LIVE        => self::ACTION_PROGRESS,
            ExamClock::STATE_CLOSED      => self::ACTION_ATTEMPTS,
        ][ $this->state( $paper ) ] ?? null;

        $primary = ( $prefer !== null && in_array( $prefer, $actions, true ) ) ? $prefer : $actions[0];

        return [ 'primary' => $primary, 'more' => array_values( array_diff( $actions, [ $primary ] ) ) ];
    }

    /**
     * What unpublishing this paper would do, for the confirmation shown BEFORE anything changes.
     *
     * @return array{state:string,live:bool,active:int,needs_confirmation:bool,message:string}
     */
    public function withdrawal_preview( int $school_id, int $paper_id ): array {
        $paper = $this->paper( $school_id, $paper_id );
        if ( ! $paper ) {
            return [ 'state' => '', 'live' => false, 'active' => 0, 'needs_confirmation' => false, 'message' => 'That paper was not found.' ];
        }

        $state  = $this->state( $paper );
        $active = $this->active_attempts( $school_id, $paper_id );
        $live   = $state === ExamClock::STATE_LIVE;

        if ( $active > 0 ) {
            $message = sprintf(
                '%d %s writing this paper right now. If you unpublish it, %s will be submitted straight away with the answers saved so far, and marked as normal. Their answers are kept. Nobody can start the paper afterwards unless you publish it again.',
                $active,
                $active === 1 ? 'student is' : 'students are',
                $active === 1 ? 'that student' : 'those students'
            );
        } elseif ( $live ) {
            $message = 'This paper is open to students now. Nobody is writing it at the moment, but anyone could start. If you unpublish it, students will no longer see it. You can publish it again later.';
        } else {
            $message = 'Students will no longer see it. You can publish it again later.';
        }

        return [ 'state' => $state, 'live' => $live, 'active' => $active, 'needs_confirmation' => $live || $active > 0, 'message' => $message ];
    }

    /**
     * Manual Unpublish.
     *
     * - A scheduled paper has no attempts: its status simply goes back to unpublished.
     * - A live paper may have students writing. They are NOT dropped and nothing is deleted: each active sitting is submitted through
     *   AttemptService::close() with the existing "forced" reason, exactly as an invigilator's force-submit does, so the answers
     *   saved so far are kept, the attempt is graded once through the normal flow, and Sessions shows it as "Force-submitted".
     * - It refuses to withdraw a live paper that has active sittings unless the caller states it was confirmed.
     * - It never touches a closed paper (it has nothing left to withdraw) and never rewrites a schedule.
     *
     * @return array{success:bool,errors?:array<int,string>,submitted?:int,state?:string}
     */
    public function withdraw( int $school_id, int $paper_id, int $staff_id = 0, bool $confirmed = false ): array {
        global $wpdb;

        $paper = $this->paper( $school_id, $paper_id );
        if ( ! $paper ) {
            return [ 'success' => false, 'errors' => [ 'paper_not_found' ] ];
        }

        $state = $this->state( $paper );

        if ( $state === ExamClock::STATE_UNPUBLISHED ) {
            return [ 'success' => false, 'errors' => [ 'not_published' ] ];
        }
        if ( $state === ExamClock::STATE_CLOSED ) {
            return [ 'success' => false, 'errors' => [ 'already_closed' ] ];
        }

        $active = $this->active_attempts( $school_id, $paper_id );
        if ( ( $state === ExamClock::STATE_LIVE || $active > 0 ) && ! $confirmed ) {
            return [ 'success' => false, 'errors' => [ 'confirmation_required' ], 'submitted' => 0, 'state' => $state ];
        }

        // Take the paper off first so no new student can begin while the sittings are being finished off.
        $papers  = Schema::table( 'exam_papers' );
        $updated = $wpdb->update( $papers, [ 'status' => 'closed' ], [ 'id' => $paper_id, 'school_id' => $school_id, 'status' => 'published' ], [ '%s' ], [ '%d', '%d', '%s' ] );

        $submitted = 0;
        if ( $active > 0 ) {
            $attempts = (array) $wpdb->get_col(
                $wpdb->prepare(
                    'SELECT id FROM ' . Schema::table( 'attempts' ) . ' WHERE school_id = %d AND paper_id = %d AND status = %s',
                    $school_id,
                    $paper_id,
                    AttemptService::STATUS_IN_PROGRESS
                )
            );
            $service = new AttemptService();
            foreach ( $attempts as $attempt_id ) {
                if ( $service->close( $school_id, (int) $attempt_id, AttemptService::REASON_FORCED ) ) {
                    $submitted++;
                }
            }
        }

        EventDispatcher::action( 'educbt_paper_withdrawn', [
            'school_id'  => $school_id,
            'paper_id'   => $paper_id,
            'staff_id'   => $staff_id,
            'was_state'  => $state,
            'submitted'  => $submitted,
        ] );

        return [ 'success' => $updated !== false, 'submitted' => $submitted, 'state' => $state ];
    }

    /**
     * @return array<string,mixed>|null
     */
    private function paper( int $school_id, int $paper_id ): ?array {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'exam_papers' ) . ' WHERE id = %d AND school_id = %d', $paper_id, $school_id ),
            ARRAY_A
        );

        return is_array( $row ) ? $row : null;
    }
}
