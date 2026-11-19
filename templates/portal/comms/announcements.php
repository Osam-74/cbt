<?php
/**
 * Communications → Announcements.
 *
 * The board: every published announcement this person was addressed by, for everyone, newest first. People who
 * may send announcements (and only them) also see the "New announcement" form. Which audiences a sender may
 * pick is decided by AnnouncementService::capability_for(), so a class teacher cannot address the whole school.
 *
 * @var array<string,mixed> $educbt
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

use EduCBTPro\Core\Capabilities;
use EduCBTPro\Core\Gate;
use EduCBTPro\Services\AnnouncementService as A;

$school_id = (int) $educbt['school_id'];
$user_id   = get_current_user_id();
$svc       = new A();
$notice    = '';
$errors    = [];

// ── sending
if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['educbt_announce'] ) ) {
    if ( ! wp_verify_nonce( (string) ( $_POST['_wpnonce'] ?? '' ), 'educbt_announce' ) ) {
        $errors[] = 'This page expired. Reload it and try again.';
    } else {
        $audience = sanitize_key( (string) ( $_POST['audience_type'] ?? '' ) );
        $ref      = [];
        if ( in_array( $audience, [ A::AUDIENCE_CLASS, A::AUDIENCE_GUARDIANS ], true ) ) { $ref['class_id'] = absint( $_POST['class_id'] ?? 0 ); }
        if ( $audience === A::AUDIENCE_ROLE ) { $ref['role'] = sanitize_key( (string) ( $_POST['role'] ?? '' ) ); }

        // Checked on the server, never trusted from the form: the capability this audience needs, and, for a class,
        // that the class belongs to THIS school and (for a class teacher) is one they are responsible for.
        if ( ! array_key_exists( $audience, A::audiences() ) || ! Gate::allows( A::capability_for( $audience ), [ 'class_id' => (int) ( $ref['class_id'] ?? 0 ) ] ) ) {
            $errors[] = 'You are not allowed to send to that audience.';
        } elseif ( isset( $ref['class_id'] ) && $ref['class_id'] > 0 && ! (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT id FROM ' . \EduCBTPro\Core\Schema::table( 'classes' ) . ' WHERE id = %d AND school_id = %d', $ref['class_id'], $school_id ) ) ) {
            $errors[] = 'That class was not found.';
        } else {
            $made = $svc->create( $school_id, $user_id, [
                'title' => wp_unslash( $_POST['title'] ?? '' ), 'body' => wp_unslash( $_POST['body'] ?? '' ),
                'audience_type' => $audience, 'audience_ref' => $ref, 'send_email' => ! empty( $_POST['send_email'] ),
            ] );
            if ( empty( $made['success'] ) ) {
                $labels = [ 'title_required' => 'Give the announcement a title.', 'body_required' => 'Write the announcement.', 'invalid_audience' => 'Choose who it is for.', 'class_required_for_this_audience' => 'Choose a class.' ];
                foreach ( (array) ( $made['errors'] ?? [] ) as $e ) { $errors[] = $labels[ $e ] ?? 'Could not send.'; }
            } else {
                $pub = $svc->publish( $school_id, (int) $made['announcement_id'] );
                if ( ! empty( $pub['success'] ) ) {
                    $notice = sprintf( 'Sent to %d %s.', (int) $pub['recipients'], (int) $pub['recipients'] === 1 ? 'person' : 'people' );
                } else {
                    $errors[] = ( $pub['error'] ?? '' ) === 'audience_is_empty' ? 'Nobody is in that audience yet, so nothing was sent.' : 'It was saved but could not be sent.';
                }
            }
        }
    }
}

$can_send  = Gate::allows( Capabilities::SEND_ANNOUNCEMENT ) || Gate::allows( Capabilities::SEND_SCHOOL_WIDE );
$open_id   = absint( $_GET['open'] ?? 0 );
$items     = $svc->board_for( $school_id, $user_id, 50 );
$classes   = $can_send ? (array) $GLOBALS['wpdb']->get_results( $GLOBALS['wpdb']->prepare( 'SELECT id, display_name FROM ' . \EduCBTPro\Core\Schema::table( 'classes' ) . ' WHERE school_id = %d ORDER BY display_name', $school_id ), ARRAY_A ) : [];
$audiences = [];
foreach ( A::audiences() as $key => $label ) { if ( Gate::allows( A::capability_for( $key ) ) ) { $audiences[ $key ] = $label; } }

$educbt_title = 'Announcements';
$educbt_body  = static function () use ( $items, $notice, $errors, $can_send, $audiences, $classes, $open_id ): void {
    ?>
    <?php if ( $notice !== '' ) : ?><div class="educbt-card" role="status"><p><?php echo esc_html( $notice ); ?></p></div><?php endif; ?>
    <?php foreach ( $errors as $e ) : ?><div class="educbt-card" role="alert" style="border-color:#e0c4c4"><p style="color:#a33"><?php echo esc_html( $e ); ?></p></div><?php endforeach; ?>

    <?php if ( $can_send && ! empty( $audiences ) ) : ?>
    <details class="educbt-card" <?php echo ( ! empty( $errors ) ) ? 'open' : ''; ?>>
        <summary style="cursor:pointer;font-weight:600">New announcement</summary>
        <form method="post" style="display:flex;flex-direction:column;gap:10px;margin-top:12px">
            <?php wp_nonce_field( 'educbt_announce' ); ?>
            <input type="hidden" name="educbt_announce" value="1">
            <label>Who is it for?
                <select name="audience_type" class="educbt-input" id="ann-aud">
                    <?php foreach ( $audiences as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $l ); ?></option><?php endforeach; ?>
                </select>
            </label>
            <label id="ann-class-wrap" style="display:none">Class
                <select name="class_id" class="educbt-input">
                    <?php foreach ( $classes as $c ) : ?><option value="<?php echo esc_attr( (string) $c['id'] ); ?>"><?php echo esc_html( (string) $c['display_name'] ); ?></option><?php endforeach; ?>
                </select>
            </label>
            <label id="ann-role-wrap" style="display:none">Role
                <select name="role" class="educbt-input">
                    <option value="<?php echo esc_attr( Capabilities::ROLE_TEACHER ); ?>">All teachers</option>
                    <option value="<?php echo esc_attr( Capabilities::ROLE_STUDENT ); ?>">All students</option>
                    <option value="<?php echo esc_attr( Capabilities::ROLE_GUARDIAN ); ?>">All parents</option>
                </select>
            </label>
            <label>Title <input type="text" name="title" class="educbt-input" maxlength="191" required></label>
            <label>Message <textarea name="body" class="educbt-input" rows="5" required></textarea></label>
            <div><button type="submit" class="educbt-btn educbt-btn--primary">Send announcement</button></div>
        </form>
        <script>
        (function(){var a=document.getElementById('ann-aud');if(!a)return;function f(){var v=a.value;
          document.getElementById('ann-class-wrap').style.display=(v==='class'||v==='guardians')?'block':'none';
          document.getElementById('ann-role-wrap').style.display=(v==='role')?'block':'none';}
          a.addEventListener('change',f);f();})();
        </script>
    </details>
    <?php endif; ?>

    <?php if ( empty( $items ) ) : ?>
        <div class="educbt-card"><p class="educbt-muted">No announcements yet.</p></div>
    <?php else : ?>
    <section class="educbt-card">
        <ul class="educbt-list" style="display:flex;flex-direction:column;gap:8px">
        <?php foreach ( $items as $it ) :
            $id   = absint( $it['id'] );
            $open = ( $id === $open_id );
            ?>
            <li id="a<?php echo esc_attr( (string) $id ); ?>" style="display:block;border:1px solid var(--edu-line);border-radius:10px;padding:12px">
                <a href="<?php echo esc_url( $open ? remove_query_arg( 'open' ) : add_query_arg( 'open', $id ) . '#a' . $id ); ?>" style="display:block;text-decoration:none;color:inherit">
                    <strong><?php echo esc_html( (string) $it['title'] ); ?></strong>
                    <div class="educbt-muted" style="margin-top:4px;font-size:12.5px"><?php echo esc_html( mysql2date( 'j M Y, g:ia', (string) $it['published_at'] ) ); ?></div>
                </a>
                <?php if ( $open ) : ?>
                    <div style="margin-top:10px;padding:10px;background:var(--edu-bg);border-radius:8px"><?php echo wp_kses_post( wpautop( (string) $it['body'] ) ); ?></div>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>
    <?php
};

require EDUCBT_PRO_PATH . 'templates/portal/shell.php';
