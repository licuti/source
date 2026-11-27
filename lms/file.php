<?php
/**
 * Entry point phục vụ tệp upload riêng tư có xác thực & phân quyền (SEC-06).
 *
 * URLs:
 *   /lms/file.php?f=hw/202611/abc123.pdf[&download=1][&s=expires.hmac]
 *
 * Luồng bảo vệ:
 *  1. Chống path traversal (.., null bytes, format whitelist).
 *  2. Kiểm tra file tồn tại vật lý trong lms/public/uploads/.
 *  3. Nếu là tệp công khai (avatars, images): phục vụ trực tiếp.
 *  4. Nếu là tệp riêng tư:
 *     - Kiểm tra đăng nhập (session). Chưa đăng nhập -> 401.
 *     - Kiểm tra chữ ký HMAC (lms_verify_file_signature).
 *     - Nếu không có chữ ký hoặc chữ ký không khớp: kiểm tra FileAccessService (quan hệ DB).
 *     - Không đủ quyền -> 403.
 *  5. Stream file: Content-Type chuẩn, Content-Disposition (inline cho PDF/ảnh, attachment cho file khác hoặc khi download=1),
 *     X-Content-Type-Options: nosniff, Cache-Control: private, readfile().
 *
 * PHP 7.3 compatible.
 */

define('_LMS_PORTAL', 'file');

require_once __DIR__ . '/lib/lms_bootstrap.php';
require_once __DIR__ . '/lib/lms_upload.php';
require_once __DIR__ . '/lib/lms_url.php';

lms_session_ensure();

$f = isset($_GET['f']) ? trim((string) $_GET['f']) : '';
$f = preg_replace('#^(public/)?uploads/#i', '', ltrim($f, '/'));

if ($f === '' || strpos($f, '..') !== false || strpos($f, "\0") !== false) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Đường dẫn tệp không hợp lệ.';
    exit;
}

if (!preg_match('#^[A-Za-z0-9_./-]+$#', $f)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Tên tệp chứa ký tự không hợp lệ.';
    exit;
}

$base = realpath(_LMS_DIR . '/public/uploads');
$fullPath = realpath(_LMS_DIR . '/public/uploads/' . $f);

if (!$base || !$fullPath || strpos($fullPath, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($fullPath)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Tệp không tồn tại hoặc đã bị xoá khỏi máy chủ.';
    exit;
}

if (!function_exists('lms_serve_file_stream')) {
    /**
     * Phục vụ tệp dạng nhị phân với đầy đủ headers bảo mật
     *
     * @param string $fullPath
     */
    function lms_serve_file_stream($fullPath)
    {
        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));

        $mime = 'application/octet-stream';
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $det = finfo_file($finfo, $fullPath);
                if (is_string($det) && $det !== '') {
                    $mime = strtolower(trim($det));
                }
                finfo_close($finfo);
            }
        }
        if ($mime === 'application/octet-stream' && function_exists('lms_mime_types_for')) {
            $types = lms_mime_types_for($ext);
            if (!empty($types[0])) {
                $mime = $types[0];
            }
        }

        $isViewable = in_array($ext, array('pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'txt'), true);
        $disp = ($isViewable && empty($_GET['download'])) ? 'inline' : 'attachment';

        $safeName = basename($fullPath);

        if (!headers_sent()) {
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . (string) filesize($fullPath));
            header('Content-Disposition: ' . $disp . '; filename="' . rawurlencode($safeName) . '"; filename*=UTF-8\'\'' . rawurlencode($safeName));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, max-age=3600');
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        readfile($fullPath);
        exit;
    }
}

// Nếu là tệp công khai (avatars, images hệ thống): cho phép phục vụ
if (!\Lms\FileAccessService::isPrivatePath($f)) {
    lms_serve_file_stream($fullPath);
}

// Kiểm tra đăng nhập
$user = lms_current_user();
if (!is_array($user) || empty($user['id']) || empty($user['role'])) {
    http_response_code(401);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Vui lòng đăng nhập để truy cập tệp này.';
    exit;
}

$userId = (int) $user['id'];

// Xác thực chữ ký HMAC nếu có tham số chữ ký
$sig = isset($_GET['s']) ? (string) $_GET['s'] : '';
$hasValidSig = false;
if ($sig !== '') {
    try {
        $hasValidSig = lms_verify_file_signature($f, $userId, $sig);
    } catch (\Exception $e) {
        $hasValidSig = false;
    }
}

// Bắt buộc kiểm tra quyền truy cập tệp qua FileAccessService (ACL check)
// Chữ ký HMAC bảo vệ tính toàn vẹn và chống scraping, nhưng không thay thế kiểm tra quyền thực tế
$fileSvc = new \Lms\FileAccessService(lms_db());
if (!$fileSvc->canUserAccessFile($user, $f)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Bạn không có quyền truy cập hoặc tải tệp này.';
    exit;
}

lms_serve_file_stream($fullPath);
