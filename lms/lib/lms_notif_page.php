<?php
/**
 * Logic chung cho module ẩn `lms-thong-bao` (T10 — chuông thông báo).
 *
 * Được require từ lms/app/<portal>/sources/lms-thong-bao.php của 3 portal.
 * Router đã check auth gate + quyền view trước khi vào đây.
 *
 * Action:
 *   - 'unread'         (GET)  → JSON danh sách thông báo chưa đọc (cho dropdown chuông)
 *   - 'mark_read'      (POST) → JSON đánh dấu 1 thông báo đã đọc (CSRF bắt buộc)
 *   - 'mark_all_read'  (POST) → JSON đánh dấu tất cả đã đọc (CSRF bắt buộc)
 *   - mặc định         (GET)  → trang danh sách đầy đủ (template)
 *
 * Endpoint AJAX có đủ: auth gate (router) + CSRF (POST) + quyền portal (router).
 * Row-level: NotificationService chỉ trả/đánh dấu thông báo của user hiện tại.
 *
 * PHP 7.3 compatible.
 */

if (!defined('_source')) {
    die('Error');
}

$d    = lms_db();
$user = lms_current_user();
$userId = is_array($user) && !empty($user['id']) ? (int) $user['id'] : 0;

$notifSvc = new \Lms\NotificationService($d);

$typeIcons = array(
    'tick_warning'               => 'fa-solid fa-triangle-exclamation',
    'violation_tick_late_summary'=> 'fa-solid fa-triangle-exclamation',
    'violation_tick_late_grading'=> 'fa-solid fa-triangle-exclamation',
    'violation_adjusted'         => 'fa-solid fa-scale-balanced',
    'request_approved'           => 'fa-solid fa-circle-check',
    'request_rejected'           => 'fa-solid fa-circle-xmark',
    'request_created'            => 'fa-solid fa-bell',
    'session_reminder'           => 'fa-solid fa-calendar-day',
    'teacher_session_reminder'   => 'fa-solid fa-calendar-day',
    'payment_received'           => 'fa-solid fa-money-bill-wave',
    'homework_assigned'          => 'fa-solid fa-book-open',
    'homework_submitted'         => 'fa-solid fa-file-arrow-up',
    'homework_graded'            => 'fa-solid fa-award',
    'homework_approved'          => 'fa-solid fa-clipboard-check',
    'test_published'             => 'fa-solid fa-file-lines',
    'test_submitted'             => 'fa-solid fa-file-arrow-up',
    'test_graded'                => 'fa-solid fa-award',
    'topic_unlocked'             => 'fa-solid fa-lock-open',
    'monthly_review_published'   => 'fa-solid fa-comment-dots',
    'class_assigned'             => 'fa-solid fa-chalkboard-user',
    'class_enrolled'             => 'fa-solid fa-graduation-cap',
    'class_student_joined'       => 'fa-solid fa-user-plus',
    'class_student_left'         => 'fa-solid fa-user-minus',
    'schedule_changed'           => 'fa-solid fa-calendar-week',
    'session_adjusted'           => 'fa-solid fa-sliders',
    'system'                     => 'fa-solid fa-circle-info',
);

$typeColors = array(
    'tick_warning'               => '#dc3545',
    'violation_tick_late_summary'=> '#dc3545',
    'violation_tick_late_grading'=> '#dc3545',
    'violation_adjusted'         => '#F26B2A',
    'request_approved'           => '#198754',
    'request_rejected'           => '#dc3545',
    'request_created'            => '#F26B2A',
    'session_reminder'           => '#0d6efd',
    'teacher_session_reminder'   => '#0d6efd',
    'payment_received'           => '#198754',
    'homework_assigned'          => '#F26B2A',
    'homework_submitted'         => '#0d6efd',
    'homework_graded'            => '#198754',
    'homework_approved'          => '#198754',
    'test_published'             => '#F26B2A',
    'test_submitted'             => '#0d6efd',
    'test_graded'                => '#198754',
    'topic_unlocked'             => '#0d6efd',
    'monthly_review_published'   => '#6f42c1',
    'class_assigned'             => '#198754',
    'class_enrolled'             => '#0d6efd',
    'class_student_joined'       => '#198754',
    'class_student_left'         => '#dc3545',
    'schedule_changed'           => '#F26B2A',
    'session_adjusted'           => '#0d6efd',
    'system'                     => '#6c757d',
);

// ===================== AJAX actions =====================

$action = isset($a) ? (string) $a : (isset($_GET['a']) ? (string) $_GET['a'] : '');

if ($action === 'unread') {
    $items = $notifSvc->listForUser($userId, 8);
    $unread = $notifSvc->unreadCount($userId);

    $out = array();
    foreach ($items as $row) {
        $type = isset($row['type']) ? (string) $row['type'] : 'system';
        $out[] = array(
            'id'         => (int) $row['id'],
            'type'       => $type,
            'icon'       => isset($typeIcons[$type]) ? $typeIcons[$type] : $typeIcons['system'],
            'color'      => isset($typeColors[$type]) ? $typeColors[$type] : $typeColors['system'],
            'title'      => (string) $row['title'],
            'message'    => (string) $row['message'],
            'link_url'   => (string) $row['link_url'],
            'is_read'    => (int) $row['is_read'],
            'created_at' => (string) $row['created_at'],
        );
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('ok' => true, 'items' => $out, 'unread' => $unread), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'mark_read') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !lms_csrf_verify()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('ok' => false, 'error' => 'Yêu cầu không hợp lệ (CSRF).'), JSON_UNESCAPED_UNICODE);
        exit;
    }
    $notifId = isset($_POST['id']) ? (int) $_POST['id'] : 0;
    if ($notifId <= 0) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('ok' => false, 'error' => 'ID thông báo không hợp lệ.'), JSON_UNESCAPED_UNICODE);
        exit;
    }
    $ok = $notifSvc->markRead($notifId, $userId);
    if (!$ok) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('ok' => false, 'error' => 'Không tìm thấy hoặc không thể đánh dấu thông báo.'), JSON_UNESCAPED_UNICODE);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('ok' => true, 'unread' => $notifSvc->unreadCount($userId)), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'mark_all_read') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !lms_csrf_verify()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('ok' => false, 'error' => 'Yêu cầu không hợp lệ (CSRF).'), JSON_UNESCAPED_UNICODE);
        exit;
    }
    $ok = $notifSvc->markAllRead($userId);
    if (!$ok) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('ok' => false, 'error' => 'Không thể đánh dấu tất cả thông báo.'), JSON_UNESCAPED_UNICODE);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('ok' => true, 'unread' => $notifSvc->unreadCount($userId)), JSON_UNESCAPED_UNICODE);
    exit;
}

// ===================== Trang danh sách đầy đủ =====================

$notifications = $notifSvc->listForUser($userId, 50);
$unreadCount = $notifSvc->unreadCount($userId);

$title    = 'Thông báo';
$template = 'lms-thong-bao/hienthi';
