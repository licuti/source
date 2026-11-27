<?php
/**
 * ChatRealtime — Cấp phát/xác thực token HMAC cho WebSocket & đẩy sự kiện
 * sang Workerman (ws-server) qua cổng HTTP nội bộ 127.0.0.1:8283/push.
 *
 * Nguyên tắc (Tai-lieu-phan-tich-Chat-MasterStudy.md §2.1, §7):
 *  - Push là "best effort" (timeout 300ms, nuốt lỗi và log) để không bao giờ
 *    làm hỏng hoặc làm chậm request gửi tin nhắn.
 *  - Token HMAC ngắn hạn (TTL mặc định 120s), dùng chung thuật toán giữa
 *    PHP-FPM và ws-server.
 *
 * PHP 7.3 compatible.
 */

namespace Lms;

class ChatRealtime
{
    /** @var array Bộ nhớ đệm sự kiện đã publish (phục vụ kiểm thử PHPUnit) */
    public static $publishedEvents = array();

    /** @var bool Khi bật trong PHPUnit, chỉ ghi vào $publishedEvents mà không gọi mạng */
    public static $testMode = false;

    /**
     * Đọc cấu hình WebSocket từ biến môi trường / file .env.
     *
     * @return array
     */
    public static function config()
    {
        $env = array();
        $root = defined('_LMS_ROOT') ? _LMS_ROOT : dirname(__DIR__, 3);
        if (!function_exists('env_load') && is_file($root . '/env.php')) {
            require_once $root . '/env.php';
        }
        if (function_exists('env_load')) {
            $env = env_load($root . '/.env');
        }

        $get = function ($key, $default = '') use ($env) {
            $v = getenv($key);
            if ($v !== false && $v !== '') {
                return (string) $v;
            }
            return isset($env[$key]) && $env[$key] !== '' ? (string) $env[$key] : (string) $default;
        };

        $enabledRaw = strtolower($get('LMS_WS_ENABLED', '1'));
        $enabled = !in_array($enabledRaw, array('0', 'false', 'off', 'no'), true);

        $originsRaw = $get('LMS_WS_ALLOWED_ORIGINS', 'http://localhost,http://127.0.0.1,http://source.test,https://source.test');
        $origins = array();
        foreach (explode(',', $originsRaw) as $o) {
            $o = rtrim(trim($o), '/');
            if ($o !== '') {
                $origins[] = strtolower($o);
            }
        }

        return array(
            'enabled'         => $enabled,
            'secret'          => $get('LMS_WS_SECRET', ''),
            'public_url'      => $get('LMS_WS_PUBLIC_URL', 'ws://localhost:8282'),
            'push_url'        => $get('LMS_WS_PUSH_URL', 'http://127.0.0.1:8283/push'),
            'allowed_origins' => $origins,
        );
    }

    /**
     * Mã hoá base64url.
     *
     * @param string $data
     * @return string
     */
    public static function base64UrlEncode($data)
    {
        return rtrim(strtr(base64_encode((string) $data), '+/', '-_'), '=');
    }

    /**
     * Giải mã base64url.
     *
     * @param string $data
     * @return string|false
     */
    public static function base64UrlDecode($data)
    {
        $b64 = strtr((string) $data, '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        return base64_decode($b64, true);
    }

    /**
     * Cấp token HMAC ngắn hạn cho kết nối WebSocket.
     *
     * @param int         $userId
     * @param string      $role
     * @param int         $ttl    Thời hạn tính bằng giây (mặc định 120s)
     * @param string|null $secret
     * @return string
     */
    public static function issueToken($userId, $role, $ttl = 120, $secret = null)
    {
        if ($secret === null) {
            $cfg = self::config();
            $secret = $cfg['secret'];
        }
        $secret = (string) $secret;
        if ($secret === '') {
            return '';
        }

        $payload = array(
            'uid'  => (int) $userId,
            'role' => (string) $role,
            'exp'  => time() + max(1, (int) $ttl),
        );
        $body = self::base64UrlEncode(json_encode($payload, JSON_UNESCAPED_UNICODE));
        $sig  = self::base64UrlEncode(hash_hmac('sha256', $body, $secret, true));
        return $body . '.' . $sig;
    }

    /**
     * Xác thực token HMAC. Trả về mảng ['uid' => int, 'role' => string, 'exp' => int]
     * nếu hợp lệ, hoặc null nếu sai chữ ký / hết hạn.
     *
     * @param string      $token
     * @param string|null $secret
     * @param int|null    $now    Timestamp hiện tại (cho phép truyền vào khi test)
     * @return array|null
     */
    public static function verifyToken($token, $secret = null, $now = null)
    {
        if ($secret === null) {
            $cfg = self::config();
            $secret = $cfg['secret'];
        }
        $secret = (string) $secret;
        $token  = (string) $token;
        if ($secret === '' || $token === '') {
            return null;
        }

        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        $expectedSig = self::base64UrlEncode(hash_hmac('sha256', $parts[0], $secret, true));
        if (!hash_equals($expectedSig, $parts[1])) {
            return null;
        }

        $rawJson = self::base64UrlDecode($parts[0]);
        if ($rawJson === false) {
            return null;
        }
        $data = json_decode($rawJson, true);
        if (!is_array($data) || empty($data['uid']) || empty($data['role']) || empty($data['exp'])) {
            return null;
        }

        $nowTs = $now !== null ? (int) $now : time();
        if ((int) $data['exp'] < $nowTs) {
            return null;
        }

        return array(
            'uid'  => (int) $data['uid'],
            'role' => (string) $data['role'],
            'exp'  => (int) $data['exp'],
        );
    }

    /**
     * Đẩy sự kiện tới WebSocket server qua HTTP nội bộ (best effort).
     *
     * @param array $targets array('uids' => int[], 'roles' => string[])
     * @param array $event   Payload gửi xuống client (VD: ['t' => 'message', ...])
     * @return bool
     */
    public static function publish(array $targets, array $event)
    {
        $uids = array();
        if (!empty($targets['uids']) && is_array($targets['uids'])) {
            foreach ($targets['uids'] as $u) {
                $u = (int) $u;
                if ($u > 0) {
                    $uids[$u] = $u;
                }
            }
        }
        $roles = array();
        if (!empty($targets['roles']) && is_array($targets['roles'])) {
            foreach ($targets['roles'] as $r) {
                $r = trim((string) $r);
                if ($r !== '') {
                    $roles[$r] = $r;
                }
            }
        }

        if (empty($uids) && empty($roles)) {
            return false;
        }

        $normalizedTargets = array(
            'uids'  => array_values($uids),
            'roles' => array_values($roles),
        );

        self::$publishedEvents[] = array(
            'targets' => $normalizedTargets,
            'event'   => $event,
        );
        if (count(self::$publishedEvents) > 100) {
            array_shift(self::$publishedEvents);
        }

        if (self::$testMode) {
            return true;
        }

        $cfg = self::config();
        if (empty($cfg['enabled']) || $cfg['secret'] === '' || $cfg['push_url'] === '') {
            return false;
        }

        $payload = json_encode(array(
            'targets' => $normalizedTargets,
            'event'   => $event,
        ), JSON_UNESCAPED_UNICODE);

        if (!function_exists('curl_init')) {
            $ctx = stream_context_create(array(
                'http' => array(
                    'method'  => 'POST',
                    'header'  => "Content-Type: application/json\r\n"
                        . 'X-Internal-Secret: ' . $cfg['secret'] . "\r\n",
                    'content' => $payload,
                    'timeout' => 0.3,
                    'ignore_errors' => true,
                ),
            ));
            $res = @file_get_contents($cfg['push_url'], false, $ctx);
            return $res !== false;
        }

        $ch = curl_init($cfg['push_url']);
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, array(
            CURLOPT_POST              => true,
            CURLOPT_POSTFIELDS        => $payload,
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_HTTPHEADER        => array(
                'Content-Type: application/json',
                'X-Internal-Secret: ' . $cfg['secret'],
            ),
            CURLOPT_CONNECTTIMEOUT_MS => 150,
            CURLOPT_TIMEOUT_MS        => 300,
        ));
        $resp = @curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $resp !== false && $code >= 200 && $code < 300;
    }
}
