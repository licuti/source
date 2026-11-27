<?php
/**
 * Logic chung cho module ẩn `lms-chat` (Hệ thống Chat nội bộ #lms-chat-fab).
 *
 * Được require từ lms/app/<portal>/sources/lms-chat.php của 3 portal.
 * Router đã kiểm tra auth gate + quyền view trước khi vào đây.
 *
 * Actions (?a=...):
 *   - 'ws_token'        (GET)  → Cấp token HMAC ngắn hạn cho WebSocket
 *   - 'unread_summary'  (GET)  → Tổng số hội thoại & tin nhắn chưa đọc
 *   - 'rooms'           (GET)  → Danh sách hội thoại (tìm kiếm q, lọc filter=all|unread)
 *   - 'messages'        (GET)  → Lịch sử tin nhắn trong phòng (phân trang before_id)
 *   - 'sync'            (GET)  → Lấy tin nhắn mới có id > since_id
 *   - 'open_with'       (POST) → Mở/tạo hội thoại với target_user_id hoặc support=1 (CSRF)
 *   - 'send'            (POST) → Gửi tin nhắn + tệp đính kèm (CSRF + Row-level + canChat)
 *   - 'mark_read'       (POST) → Đánh dấu đã đọc phòng (CSRF + Row-level)
 *   - 'file'            (GET)  → Tải/xem tệp đính kèm sau khi kiểm tra thành viên phòng
 *
 * Lưu ý hiệu năng (Mục 6.2 & 10 #9):
 *   Gọi session_write_close() ngay sau khi xác thực user_id và CSRF để giải phóng
 *   session file lock, tránh làm nghẽn các request song song của cùng người dùng.
 *
 * PHP 7.3 compatible.
 */

if (!defined('_source')) {
    die('Error');
}

$d      = lms_db();
$user   = lms_current_user();
$userId = is_array($user) && !empty($user['id']) ? (int) $user['id'] : 0;
$role   = is_array($user) && !empty($user['role']) ? (string) $user['role'] : '';

$action = isset($a) ? (string) $a : (isset($_GET['a']) ? (string) $_GET['a'] : 'rooms');

if (!function_exists('lms_chat_json')) {
    function lms_chat_json(array $payload, $statusCode = 200)
    {
        if (!headers_sent()) {
            http_response_code((int) $statusCode);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if (!function_exists('lms_chat_verify_post_csrf')) {
    function lms_chat_verify_post_csrf()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            lms_chat_json(array('ok' => false, 'error' => 'Phương thức không hợp lệ.'), 405);
        }
        $token = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : '';
        if ($token === '' && !empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            $token = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
        }
        if (!lms_csrf_verify($token)) {
            lms_chat_json(array('ok' => false, 'error' => 'Yêu cầu không hợp lệ (CSRF).'), 403);
        }
    }
}

// Kiểm tra CSRF cho các action POST trước khi đóng session lock
if (in_array($action, array('open_with', 'send', 'mark_read'), true)) {
    lms_chat_verify_post_csrf();
}

// Giải phóng khóa session ngay lập tức để các request song song không bị xếp hàng
if (session_status() === PHP_SESSION_ACTIVE) {
    @session_write_close();
}

$chatSvc = new \Lms\ChatService($d);

// ===================== 1. ws_token (GET) =====================
if ($action === 'ws_token') {
    $tk = $chatSvc->issueWsToken($userId, $role);
    lms_chat_json(array(
        'ok'      => true,
        'enabled' => $tk['enabled'],
        'ws_url'  => $tk['ws_url'],
        'token'   => $tk['token'],
        'ttl'     => $tk['ttl'],
    ));
}

// ===================== 2. unread_summary (GET) =====================
if ($action === 'unread_summary') {
    $summary = $chatSvc->unreadSummary($userId);
    lms_chat_json(array(
        'ok'              => true,
        'unread_rooms'    => $summary['unread_rooms'],
        'unread_messages' => $summary['unread_messages'],
    ));
}

// ===================== 3. rooms (GET) =====================
if ($action === 'rooms') {
    $filter  = isset($_GET['filter']) ? (string) $_GET['filter'] : 'all';
    $q       = isset($_GET['q']) ? (string) $_GET['q'] : '';
    $rooms   = $chatSvc->listRooms($userId, $filter, $q);
    $summary = $chatSvc->unreadSummary($userId);

    lms_chat_json(array(
        'ok'              => true,
        'unread_rooms'    => $summary['unread_rooms'],
        'unread_messages' => $summary['unread_messages'],
        'rooms'           => $rooms,
    ));
}

// ===================== 4. messages (GET) =====================
if ($action === 'messages') {
    $roomId   = isset($_GET['room_id']) ? (int) $_GET['room_id'] : 0;
    $beforeId = isset($_GET['before_id']) ? (int) $_GET['before_id'] : 0;
    $res      = $chatSvc->listMessages($roomId, $userId, $beforeId, 30);

    if ($res === null) {
        $errs = $chatSvc->errors();
        $msg  = !empty($errs) ? reset($errs) : 'Không thể tải tin nhắn.';
        lms_chat_json(array('ok' => false, 'error' => $msg), 403);
    }

    lms_chat_json(array(
        'ok'       => true,
        'room'     => $res['room'],
        'messages' => $res['messages'],
        'has_more' => $res['has_more'],
    ));
}

// ===================== 5. sync (GET) =====================
if ($action === 'sync') {
    $sinceId = isset($_GET['since_id']) ? (int) $_GET['since_id'] : 0;
    $res     = $chatSvc->sync($userId, $sinceId, 200);

    lms_chat_json(array(
        'ok'              => true,
        'messages'        => $res['messages'],
        'unread_rooms'    => $res['unread_rooms'],
        'unread_messages' => $res['unread_messages'],
    ));
}

// ===================== 6. open_with (POST) =====================
if ($action === 'open_with') {
    $isSupport    = !empty($_POST['support']);
    $targetUserId = isset($_POST['target_user_id']) ? (int) $_POST['target_user_id'] : 0;

    if ($isSupport) {
        $room = $chatSvc->openSupport($userId);
    } else {
        $room = $chatSvc->openDirect($userId, $targetUserId);
    }

    if ($room === null) {
        $errs = $chatSvc->errors();
        $msg  = !empty($errs) ? reset($errs) : 'Bạn không thể nhắn tin cho người này.';
        lms_chat_json(array('ok' => false, 'error' => $msg), 403);
    }

    lms_chat_json(array(
        'ok'      => true,
        'room_id' => (int) $room['id'],
    ));
}

// ===================== 7. send (POST) =====================
if ($action === 'send') {
    $roomId      = isset($_POST['room_id']) ? (int) $_POST['room_id'] : 0;
    $body        = isset($_POST['body']) ? (string) $_POST['body'] : '';
    $clientMsgId = isset($_POST['client_msg_id']) ? (string) $_POST['client_msg_id'] : '';
    $files       = isset($_FILES['files']) ? $_FILES['files'] : null;

    $message = $chatSvc->send($roomId, $userId, $body, $files, $clientMsgId);
    if ($message === null) {
        $errs = $chatSvc->errors();
        $msg  = !empty($errs) ? reset($errs) : 'Không thể gửi tin nhắn.';
        $code = isset($errs['permission']) ? 403 : (isset($errs['rate_limit']) ? 429 : 400);
        lms_chat_json(array('ok' => false, 'error' => $msg), $code);
    }

    lms_chat_json(array(
        'ok'      => true,
        'message' => $message,
    ));
}

// ===================== 8. mark_read (POST) =====================
if ($action === 'mark_read') {
    $roomId  = isset($_POST['room_id']) ? (int) $_POST['room_id'] : 0;
    $summary = $chatSvc->markRead($roomId, $userId);
    if ($summary === null) {
        lms_chat_json(array('ok' => false, 'error' => 'Không có quyền truy cập phòng này.'), 403);
    }

    lms_chat_json(array(
        'ok'              => true,
        'unread_rooms'    => $summary['unread_rooms'],
        'unread_messages' => $summary['unread_messages'],
    ));
}

// ===================== 9. file (GET) =====================
if ($action === 'file') {
    $msgId = isset($_GET['msg_id']) ? (int) $_GET['msg_id'] : 0;
    $idx   = isset($_GET['idx']) ? (int) $_GET['idx'] : 0;
    $file  = $chatSvc->resolveAttachmentForUser($msgId, $idx, $userId);

    if ($file === null) {
        http_response_code(403);
        echo 'Bạn không có quyền truy cập tệp này hoặc tệp không tồn tại.';
        exit;
    }

    $disp = !empty($file['is_image']) && empty($_GET['download']) ? 'inline' : 'attachment';
    $safeName = str_replace(array('"', "\r", "\n"), '', (string) $file['name']);

    if (!headers_sent()) {
        header('Content-Type: ' . $file['mime']);
        header('Content-Length: ' . (string) filesize($file['abs_path']));
        header('Content-Disposition: ' . $disp . '; filename="' . $safeName . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=3600');
    }
    readfile($file['abs_path']);
    exit;
}

lms_chat_json(array('ok' => false, 'error' => 'Action không hợp lệ.'), 400);
