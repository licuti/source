<?php
/**
 * Helper URL cho LMS (D10 — clean URL, không viết tay link trong template).
 *
 * Quy ước (Huong-Dan-Phat-Trien-Page.md §3.3.1 + §3.3.3):
 *   /lms/<portal>                       dashboard
 *   /lms/<portal>/login | /logout       action thuần (không thuộc module)
 *   /lms/<portal>/<alias>[/<action>]    module
 *
 * Base suy ra từ SCRIPT_NAME của entry point (chính xác cả khi deploy subfolder,
 * không phụ thuộc admin/ e-commerce — D2/P4).
 * PHP 7.3 compatible.
 */

if (!function_exists('lms_base_url')) {
    /**
     * Base path của LMS (VD: '/lms' hoặc '/source/lms').
     *
     * @return string
     */
    function lms_base_url()
    {
        static $base = null;
        if ($base === null) {
            $script = isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '';
            $dir = dirname($script); // <base>/lms khi chạy qua entry point lms/*.php
            if (basename($dir) !== 'lms') {
                $dir = '/lms'; // fallback an toàn (CLI / trường hợp lạ)
            }
            $base = rtrim($dir, '/');
        }
        return $base;
    }
}

if (!function_exists('lms_asset_url')) {
    /**
     * URL asset tĩnh trong lms/public/.
     *
     * @param string $relative 'css/lms.css'
     * @return string
     */
    function lms_asset_url($relative)
    {
        $relative = ltrim((string) $relative, '/');
        $fullPath = dirname(__DIR__) . '/public/' . $relative;
        $ver = file_exists($fullPath) ? filemtime($fullPath) : 1;
        return lms_base_url() . '/public/' . $relative . '?v=' . $ver;
    }
}

if (!function_exists('lms_file_secret_key')) {
    /**
     * Khóa bí mật HMAC cho URL tải tệp riêng tư (SEC-06, FILE-SEC-01).
     *
     * @return string
     * @throws RuntimeException nếu thiếu cấu hình secret (fail-closed, chống giả mạo chữ ký)
     */
    function lms_file_secret_key()
    {
        static $key = null;
        if ($key === null) {
            $secret = '';
            if (defined('_LMS_FILE_SECRET') && _LMS_FILE_SECRET !== '') {
                $secret = (string) _LMS_FILE_SECRET;
            } elseif (getenv('LMS_FILE_SECRET') !== false && getenv('LMS_FILE_SECRET') !== '') {
                $secret = (string) getenv('LMS_FILE_SECRET');
            } elseif (function_exists('env_load')) {
                $envRoot = defined('_LMS_ROOT') ? _LMS_ROOT : dirname(__DIR__, 2);
                $envFile = $envRoot . DIRECTORY_SEPARATOR . '.env';
                if (is_file($envFile)) {
                    $env = env_load($envFile);
                    if (!empty($env['LMS_FILE_SECRET'])) {
                        $secret = (string) $env['LMS_FILE_SECRET'];
                    }
                }
            }
            if ($secret === '' || !preg_match('/^[0-9a-fA-F]{64}$/', $secret)) {
                // FILE-SEC-01: Bắt buộc chuẩn 256-bit key (đúng 64 ký tự hex); fail-closed
                throw new \RuntimeException('LMS File HMAC secret must be a 64-character hex string (256-bit key) (FILE-SEC-01).');
            }
            $key = $secret;
        }
        return $key;
    }
}

if (!function_exists('lms_sign_file_path')) {
    /**
     * Ký chữ ký HMAC kèm thời gian hết hạn cho một tệp và một người dùng cụ thể.
     *
     * @param string $relativePath
     * @param int    $userId
     * @param int    $ttl thời gian sống (mặc định 24 giờ)
     * @return string <expires>.<hmac>
     */
    function lms_sign_file_path($relativePath, $userId, $ttl = 86400)
    {
        $relativePath = preg_replace('#^(public/)?uploads/#i', '', ltrim((string) $relativePath, '/'));
        $userId  = (int) $userId;
        $expires = time() + (int) $ttl;
        $key     = lms_file_secret_key();
        $hash    = hash_hmac('sha256', $userId . '|' . $relativePath . '|' . $expires, $key);
        return $expires . '.' . $hash;
    }
}

if (!function_exists('lms_verify_file_signature')) {
    /**
     * Xác thực chữ ký HMAC của tệp.
     *
     * @param string $relativePath
     * @param int    $userId
     * @param string $signature
     * @return bool
     */
    function lms_verify_file_signature($relativePath, $userId, $signature)
    {
        $relativePath = preg_replace('#^(public/)?uploads/#i', '', ltrim((string) $relativePath, '/'));
        $userId    = (int) $userId;
        $signature = (string) $signature;
        if (strpos($signature, '.') === false) {
            return false;
        }
        list($expiresStr, $hash) = explode('.', $signature, 2);
        $expires = (int) $expiresStr;
        if ($expires < time()) {
            return false; // Đã hết hạn
        }
        $key      = lms_file_secret_key();
        $expected = hash_hmac('sha256', $userId . '|' . $relativePath . '|' . $expires, $key);
        return hash_equals($expected, $hash);
    }
}

if (!function_exists('lms_file_url')) {
    /**
     * Sinh URL truy cập/tải tệp qua controller bảo vệ (SEC-06).
     *
     * @param string $relative
     * @param bool   $download Ép tải xuống thay vì xem trực tiếp (inline)
     * @return string
     */
    function lms_file_url($relative, $download = false)
    {
        $relative = trim((string) $relative);
        if ($relative === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $relative)) {
            return $relative;
        }
        $clean = preg_replace('#^(public/)?uploads/#i', '', ltrim($relative, '/'));
        $url = lms_base_url() . '/file.php?f=' . rawurlencode($clean);
        if ($download) {
            $url .= '&download=1';
        }

        $cur = function_exists('lms_current_user') ? lms_current_user() : null;
        $uid = is_array($cur) && !empty($cur['id']) ? (int) $cur['id'] : 0;
        if ($uid > 0) {
            $url .= '&s=' . lms_sign_file_path($clean, $uid);
        }

        return $url;
    }
}

if (!function_exists('lms_upload_url')) {
    /**
     * URL file upload trong lms/public/uploads/.
     * Tự động điều hướng tệp riêng tư qua controller bảo vệ SEC-06.
     *
     * @param string $relative 'hw/202610/abc123.pdf' hoặc 'avatars/xyz.jpg'
     * @return string
     */
    function lms_upload_url($relative)
    {
        $relative = trim((string) $relative);
        if ($relative === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $relative)) {
            return $relative;
        }
        $clean = preg_replace('#^(public/)?uploads/#i', '', ltrim($relative, '/'));

        // Tệp công khai (avatars, images hệ thống) phục vụ trực tiếp qua web server cache
        if (preg_match('#^(avatars/|images/|img/)#i', $clean)) {
            return lms_asset_url('uploads/' . $clean);
        }

        // Tệp riêng tư (hw, feedback, test, test-graded, lesson, library, chat) đi qua file.php
        return lms_file_url($clean);
    }
}

if (!function_exists('lms_subject_cover_url')) {
    /**
     * URL ảnh bìa minh hoạ cho môn học trong các card Student/Teacher.
     *
     * @param string $subjectName
     * @return string '' nếu không có ảnh phù hợp
     */
    function lms_subject_cover_url($subjectName)
    {
        $name = mb_strtolower((string) $subjectName, 'UTF-8');
        if (preg_match('/văn|việt|vietnamese/u', $name)) {
            return lms_asset_url('images/monthly-review/vietnamese.png');
        }
        if (preg_match('/anh|english|reading|ielts|ket|pet/u', $name)) {
            return lms_asset_url('images/monthly-review/english.png');
        }
        if (preg_match('/toán|math/u', $name)) {
            return lms_asset_url('images/monthly-review/math.png');
        }
        return '';
    }
}

if (!function_exists('lms_url_to')) {
    /**
     * Sinh link cho portal bất kỳ (dùng khi redirect chéo portal — D9).
     *
     * @param string $portal  'admin' | 'teacher' | 'student'
     * @param string $alias   '' = dashboard
     * @param string $action
     * @param array  $params
     * @return string
     */
    function lms_url_to($portal, $alias = '', $action = '', array $params = array())
    {
        $url = lms_base_url() . '/' . $portal;
        if ($alias !== '') {
            $url .= '/' . $alias;
        }
        if ($action !== '') {
            $url .= '/' . $action;
        }
        return $params ? $url . '?' . http_build_query($params) : $url;
    }
}

if (!function_exists('lms_url')) {
    /**
     * Sinh link nội bộ portal hiện tại. BẮT BUỘC dùng thay vì viết tay URL.
     *
     * @param string $alias   '' = dashboard
     * @param string $action  action thuần ('login','logout') hoặc action module
     * @param array  $params  query thêm (id, page, search...)
     * @return string
     */
    function lms_url($alias = '', $action = '', array $params = array())
    {
        $portal = defined('_LMS_PORTAL') ? _LMS_PORTAL : 'admin';
        return lms_url_to($portal, $alias, $action, $params);
    }
}

if (!function_exists('lms_portal_label')) {
    /**
     * Tên hiển thị tiếng Việt của portal.
     *
     * @param string $portal
     * @return string
     */
    function lms_portal_label($portal)
    {
        $map = array(
            'admin'   => 'Quản trị',
            'teacher' => 'Giáo viên',
            'student' => 'Học viên',
        );
        $portal = (string) $portal;
        return isset($map[$portal]) ? $map[$portal] : $portal;
    }
}

if (!function_exists('lms_portal_icon')) {
    /**
     * Icon FontAwesome 6 đại diện cho portal (trang chọn vai trò).
     *
     * @param string $portal
     * @return string
     */
    function lms_portal_icon($portal)
    {
        $map = array(
            'admin'   => 'fa-solid fa-user-shield',
            'teacher' => 'fa-solid fa-chalkboard-user',
            'student' => 'fa-solid fa-user-graduate',
        );
        $portal = (string) $portal;
        return isset($map[$portal]) ? $map[$portal] : 'fa-solid fa-school';
    }
}

// ===================== Parse route (router T4) =====================

if (!function_exists('lms_parse_route')) {
    /**
     * Parse route LMS thành (alias, action).
     *
     * 2 dạng URL (guide §3.3.2):
     *  - Mới (D10): 'hoc-vien/them'            → alias=hoc-vien, action=them
     *  - Cũ       : '' + ?p=hoc-vien&a=them     → như nhau (backward compat)
     *
     * Reserved words 'login' | 'logout' | 'dashboard' là action thuần (không thuộc
     * module): alias='' để entry point / router xử lý riêng.
     *
     * @param string|null $route giá trị ?lms_route (null = lấy từ $_GET)
     * @param array|null  $get   query params (null = $_GET) — cho test
     * @return array array('alias' => string, 'action' => string)
     */
    function lms_parse_route($route = null, array $get = null)
    {
        if ($route === null) {
            $route = isset($_GET['lms_route']) ? (string) $_GET['lms_route'] : '';
        }
        if ($get === null) {
            $get = isset($_GET) && is_array($_GET) ? $_GET : array();
        }

        $route = trim((string) $route, "/\r\n");
        $parts = $route !== '' ? explode('/', $route) : array();

        $reserved = array('login', 'logout', 'dashboard');

        $p = null;
        $a = null;

        if (!empty($parts) && in_array($parts[0], $reserved, true)) {
            // /lms/admin/login → action thuần
            $p = '';
            $a = $parts[0];
        } elseif (!empty($parts)) {
            // /lms/admin/lms-hoc-vien[/them]
            $p = $parts[0];
            $a = isset($parts[1]) ? $parts[1] : 'man';
        }

        // Backward compat: ?p=&a= cũ
        if ($p === null) {
            $p = isset($get['p']) ? trim((string) $get['p']) : '';
        }
        if ($a === null) {
            $a = isset($get['a']) ? trim((string) $get['a']) : '';
        }

        // ?p=x (không có a) → action mặc định 'man', giống clean URL /lms/<portal>/x
        if ($p !== '' && $a === '') {
            $a = 'man';
        }

        // Dashboard mặc định
        if ($p === '' && ($a === '' || $a === 'dashboard')) {
            $p = 'lms-tong-quan';
            $a = 'hienthi';
        }

        return array('alias' => $p, 'action' => $a);
    }
}

if (!function_exists('lms_find_module')) {
    /**
     * Lookup module theo alias + portal (bước 4 của router).
     * Sai portal → không trả về (D9).
     *
     * @param LmsDb  $d
     * @param string $alias
     * @param string $portal
     * @return array|null row module hoặc null
     */
    function lms_find_module(LmsDb $d, $alias, $portal)
    {
        $row = $d->safeFetchOne(
            'select id, name, alias from db_lms_modules where alias = ? and portal = ? limit 1',
            array((string) $alias, (string) $portal)
        );
        return is_array($row) && !empty($row) ? $row : null;
    }
}
