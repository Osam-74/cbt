<?php
/**
 * Communications → Messages.
 *
 * One-to-one and small-group conversations for staff and parents. A student has no inbox. A person sees only
 * threads they take part in (AnnouncementService checks participation on every read and every reply), and may
 * start a conversation only with people recipients_for() allows: a parent can write to the teachers of their
 * own children's classes, never to the whole school.
 *
 * @var array<string,mixed> $educbt
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$school_id = (int) $educbt['school_id'];
$user_id   = get_current_user_id();
$svc       = new \EduCBTPro\Services\AnnouncementService();
$errors    = [];
$notice    = '';
$open_id   = absint( $_GET['thread'] ?? 0 );
$err_text  = [
    'no_recipients' => 'Choose who it is for.', 'body_required' => 'Write a message.', 'not_a_participant' => 'You are not part of that conversation.',
    'thread_not_found' => 'That conversation was not found.', 'could_not_create_thread' => 'The conversation could not be started.',
    'student_to_student_messaging_is_not_supported' => 'Students cannot message each other.',
];

if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
    $nonce = (string) ( $_POST['_wpnonce'] ?? '' );
    $kind  = sanitize_key( (string) ( $_POST['msg_action'] ?? '' ) );

    if ( $kind === 'reply' && wp_verify_nonce( $nonce, 'educbt_msg_reply' ) ) {
        $tid = absint( $_POST['thread_id'] ?? 0 );
        $r   = $svc->reply( $school_id, $tid, $user_id, (string) wp_unslash( $_POST['body'] ?? '' ) );
        if ( empty( $r['success'] ) ) { $errors[] = $err_text[ $r['error'] ?? '' ] ?? 'Could not send.'; } else { $open_id = $tid; }
    } elseif ( $kind === 'new' && wp_verify_nonce( $nonce, 'educbt_msg_new' ) ) {
        // Only people this person is allowed to write to. A posted id outside that list is dropped, never trusted.
        $allowed = array_column( $svc->recipients_for( $school_id, $user_id ), 'user_id' );
        $chosen  = array_values( array_intersect( array_map( 'absint', (array) ( $_POST['to'] ?? [] ) ), $allowed ) );
        $r       = $svc->start_thread( $school_id, $user_id, $chosen, (string) wp_unslash( $_POST['subject'] ?? '' ), (string) wp_unslash( $_POST['body'] ?? '' ) );
        if ( empty( $r['success'] ) ) { $errors[] = $err_text[ $r['error'] ?? '' ] ?? 'Could not send.'; } else { $open_id = (int) $r['thread_id']; $notice = 'Message sent.'; }
    } elseif ( $kind !== '' ) {
        $errors[] = 'This page expired. Reload it and try again.';
    }
}

$thread = null; $messages = [];
if ( $open_id > 0 ) {
    $messages = $svc->thread_messages( $school_id, $open_id, $user_id );
    if ( empty( $messages ) ) {
        $open_id = 0;                       // not a participant, or no such thread: show nothing about it
    } else {
        $svc->mark_thread_read( $school_id, $open_id, $user_id );
        foreach ( $svc->threads_for( $school_id, $user_id, 100 ) as $t ) { if ( (int) $t['id'] === $open_id ) { $thread = $t; } }
    }
}
$inbox      = $svc->inbox( $school_id, $user_id, 50 );
$recipients = $open_id ? [] : $svc->recipients_for( $school_id, $user_id );
$name_of    = static function ( int $uid ): string { $u = get_userdata( $uid ); return $u ? (string) $u->display_name : 'Someone'; };

$educbt_title = 'Messages';
$educbt_body  = static function () use ( $inbox, $thread, $messages, $open_id, $recipients, $errors, $notice, $name_of, $user_id ): void {
    ?>
    <?php if ( $notice !== '' ) : ?><div class="educbt-card" role="status"><p><?php echo esc_html( $notice ); ?></p></div><?php endif; ?>
    <?php foreach ( $errors as $e ) : ?><div class="educbt-card" role="alert"><p style="color:#a33"><?php echo esc_html( $e ); ?></p></div><?php endforeach; ?>

    <?php if ( $open_id && $thread ) : ?>
        <section class="educbt-card">
            <p><a class="educbt-btn" href="<?php echo esc_url( remove_query_arg( 'thread' ) ); ?>">&larr; Inbox</a></p>
            <h2 style="margin:8px 0 14px"><?php echo esc_html( (string) ( $thread['subject'] ?: '(no subject)' ) ); ?></h2>
            <ul class="educbt-list" style="display:flex;flex-direction:column;gap:10px">
            <?php foreach ( $messages as $m ) : $mine = (int) $m['sender_user_id'] === $user_id; ?>
                <li style="border:1px solid var(--edu-line);border-radius:10px;padding:10px;<?php echo $mine ? 'background:var(--edu-accent-soft)' : ''; ?>">
                    <strong><?php echo esc_html( $mine ? 'You' : $name_of( (int) $m['sender_user_id'] ) ); ?></strong>
                    <span class="educbt-muted" style="font-size:12.5px"> · <?php echo esc_html( mysql2date( 'j M Y, g:ia', (string) $m['created_at'] ) ); ?></span>
                    <div style="margin-top:6px"><?php echo wp_kses_post( wpautop( (string) $m['body'] ) ); ?></div>
                </li>
            <?php endforeach; ?>
            </ul>
            <form method="post" style="margin-top:14px;display:flex;flex-direction:column;gap:8px">
                <?php wp_nonce_field( 'educbt_msg_reply' ); ?>
                <input type="hidden" name="msg_action" value="reply"><input type="hidden" name="thread_id" value="<?php echo esc_attr( (string) $open_id ); ?>">
                <textarea name="body" class="educbt-input" rows="3" required placeholder="Write a reply"></textarea>
                <div><button type="submit" class="educbt-btn educbt-btn--primary">Send reply</button></div>
            </form>
        </section>
    <?php else : ?>
        <?php if ( ! empty( $recipients ) ) : ?>
        <details class="educbt-card">
            <summary style="cursor:pointer;font-weight:600">New message</summary>
            <form method="post" id="msg-new" style="display:flex;flex-direction:column;gap:10px;margin-top:12px">
                <?php wp_nonce_field( 'educbt_msg_new' ); ?><input type="hidden" name="msg_action" value="new">
                <div class="educbt-field">
                    <span class="educbt-field__label" id="msg-to-label">To</span>
                    <div id="msg-to" aria-labelledby="msg-to-label">
                        <?php echo \EduCBTPro\Frontend\ChipField::render( 'to[]', array_map( static fn ( $r ) => [ 'value' => (string) $r['user_id'], 'label' => $r['name'] . ' (' . $r['kind'] . ')' ], $recipients ), [], 'Choose who this is for', true ); ?>
                    </div>
                    <p class="educbt-muted" id="msg-to-hint" style="margin:4px 0 0;font-size:12.5px;display:none;color:#b3261e">Choose at least one person.</p>
                </div>
                <label>Subject <input type="text" name="subject" class="educbt-input" maxlength="191"></label>
                <label>Message <textarea name="body" class="educbt-input" rows="4" required></textarea></label>
                <div><button type="submit" class="educbt-btn educbt-btn--primary">Send</button></div>
            </form>
            <script>
            (function () {
                var f = document.getElementById('msg-new'), hint = document.getElementById('msg-to-hint');
                if (!f) { return; }
                f.addEventListener('submit', function (e) {
                    var chosen = f.querySelectorAll('input[type="hidden"][name="to[]"]').length;
                    hint.style.display = chosen ? 'none' : 'block';
                    if (!chosen) { e.preventDefault(); }
                });
            })();
            </script>
        </details>
        <?php endif; ?>

        <section class="educbt-card">
        <?php if ( empty( $inbox ) ) : ?>
            <p class="educbt-muted">No messages yet.</p>
        <?php else : ?>
            <ul class="educbt-list" style="display:flex;flex-direction:column;gap:8px">
            <?php foreach ( $inbox as $t ) : ?>
                <li style="border:1px solid var(--edu-line);border-radius:10px;<?php echo ! empty( $t['unread'] ) ? 'background:var(--edu-accent-soft)' : ''; ?>">
                    <a href="<?php echo esc_url( add_query_arg( 'thread', (int) $t['id'] ) ); ?>" style="display:block;padding:12px;text-decoration:none;color:inherit">
                        <strong><?php echo esc_html( (string) ( $t['subject'] ?: '(no subject)' ) ); ?></strong>
                        <?php if ( ! empty( $t['unread'] ) ) : ?><span class="educbt-pill educbt-pill--draft" style="font-size:.7rem;margin-left:6px">New</span><?php endif; ?>
                        <div class="educbt-muted" style="margin-top:4px;font-size:12.5px"><?php echo esc_html( (string) $t['last_body'] ); ?></div>
                    </a>
                </li>
            <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php
};

require EDUCBT_PRO_PATH . 'templates/portal/shell.php';
