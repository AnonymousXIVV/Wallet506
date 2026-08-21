<?php
declare(strict_types=1);

/**
 * PUT /api/admin/messages/{id}
 *
 * Silently edits the body of a chat message. The updated content is
 * immediately visible to the client on their next poll — they see the
 * corrected text with no "edited" label or indication.
 *
 * On the admin side, messages_list.php returns `edited_at` so supervisors
 * can see which messages were modified and when.
 *
 * Rules:
 *  - Any admin who can see the message's user thread may edit any message
 *    in that thread (not limited to own messages), so managers can fix
 *    agent mistakes without reassigning the thread.
 *  - Body must be 1–4000 chars (same limit as the send endpoint).
 *  - Editing a deleted message returns 404 (row is gone).
 *
 * Body (JSON):
 *   body  string  required  new message text
 *
 * 200: { ok: true, message: { id, sender, body, created_at, edited_at } }
 * 400: missing/empty body or body too long
 * 403: user not visible to this admin (silo)
 * 404: message not found
 */

use CIQ\Db;
use CIQ\Lib\UserAcl;
use CIQ\Middleware\AuthGuard;

const CIQ_MSG_EDIT_MAX_LEN = 4000;

$actor = AuthGuard::requireAdmin();
$msgId = trim((string)($_GET['message_id'] ?? ''));
if ($msgId === '') {
    ciq_error('bad_request', 'message_id is required', 400);
}

$body = ciq_json_body();
$text = trim((string)($body['body'] ?? ''));
if ($text === '') {
    ciq_error('bad_request', 'body is required', 400);
}
if (mb_strlen($text) > CIQ_MSG_EDIT_MAX_LEN) {
    ciq_error('bad_request', 'body exceeds ' . CIQ_MSG_EDIT_MAX_LEN . ' characters', 400);
}

$pdo = Db::pdo();

// Fetch the message to get its user_id for the silo check.
$row = $pdo->prepare('SELECT id, user_id, sender, created_at FROM messages WHERE id = :id LIMIT 1');
$row->execute([':id' => $msgId]);
$msg = $row->fetch();
if (!$msg) {
    ciq_error('not_found', 'message not found', 404);
}

// Silo guard: admin must be able to see this client's thread.
$user = UserAcl::fetchVisibleUser($actor, (string)$msg['user_id']);
if (!$user) {
    ciq_error('not_found', 'message not found', 404);
}

$now = gmdate('Y-m-d\TH:i:s\Z');

$pdo->prepare(
    'UPDATE messages SET body = :body, edited_at = :now WHERE id = :id'
)->execute([':body' => $text, ':now' => $now, ':id' => $msgId]);

ciq_json([
    'ok'      => true,
    'message' => [
        'id'         => $msgId,
        'sender'     => $msg['sender'],
        'body'       => $text,
        'created_at' => $msg['created_at'],
        'edited_at'  => $now,
    ],
]);
