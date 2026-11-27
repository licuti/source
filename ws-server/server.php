<?php
/**
 * LMS MasterStudy — WebSocket Server (Workerman 4.x, 1 process).
 *
 * Nguyên tắc kiến trúc (Tai-lieu-phan-tich-Chat-MasterStudy.md §2, §7):
 *  - KHÔNG kết nối MySQL, KHÔNG chứa nghiệp vụ.
 *  - Chỉ giữ bảng ánh xạ uid -> kết nối và role -> kết nối trong RAM.
 *  - Cổng WebSocket: 0.0.0.0:8282 (Client chỉ gửi auth + ping, nhận sự kiện).
 *  - Cổng Push nội bộ: 127.0.0.1:8283 (PHP-FPM gọi POST /push kèm X-Internal-Secret).
 *
 * Chạy local (Windows/Laragon):
 *   php ws-server/server.php
 * Chạy Linux (VPS):
 *   php ws-server/server.php start -d
 */

use Workerman\Worker;
use Workerman\Timer;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;

$autoload = __DIR__ . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Thieu vendor/autoload.php. Chay: composer install --working-dir=ws-server\n");
    exit(1);
}
require_once $autoload;

$root = dirname(__DIR__);
if (!defined('_LMS_ROOT')) {
    define('_LMS_ROOT', $root);
}
require_once $root . '/env.php';
require_once $root . '/lms/services/Lms/ChatRealtime.php';

$cfg = \Lms\ChatRealtime::config();
if ($cfg['secret'] === '') {
    fwrite(STDERR, "Canh bao: LMS_WS_SECRET trong .env dang trong!\n");
}

$users = array(); // uid => array(connId => TcpConnection)
$roles = array(); // role => array(connId => TcpConnection)

Worker::$pidFile    = __DIR__ . '/ws.pid';
Worker::$logFile    = __DIR__ . '/ws.log';
Worker::$stdoutFile = __DIR__ . '/ws.stdout.log';
TcpConnection::$defaultMaxPackageSize = 65536; // Giới hạn frame tối đa 64KB

/**
 * Kiểm tra header Origin khi bắt tay WebSocket.
 *
 * @param string $origin
 * @param array  $cfg
 * @return bool
 */
function lms_ws_origin_allowed($origin, array $cfg)
{
    $origin = strtolower(rtrim(trim((string) $origin), '/'));
    if ($origin === '') {
        // Cho phép kết nối từ script kiểm thử CLI nội bộ không gửi Origin
        return true;
    }
    if (empty($cfg['allowed_origins'])) {
        return true;
    }
    if (in_array($origin, $cfg['allowed_origins'], true)) {
        return true;
    }
    // Cho phép cổng bất kỳ trên localhost / 127.0.0.1 / *.test ở môi trường dev
    $parsed = parse_url($origin);
    $host = isset($parsed['host']) ? strtolower((string) $parsed['host']) : '';
    if ($host === 'localhost' || $host === '127.0.0.1' || substr($host, -5) === '.test') {
        return true;
    }
    return false;
}

$ws = new Worker('websocket://0.0.0.0:8282');
$ws->name  = 'LMS-Chat-WS';
$ws->count = 1; // BẮT BUỘC = 1 để bảng $users nằm chung 1 process

$ws->onWebSocketConnect = function (TcpConnection $c, $httpHeader) use ($cfg) {
    $origin = isset($_SERVER['HTTP_ORIGIN']) ? (string) $_SERVER['HTTP_ORIGIN'] : '';
    if (!lms_ws_origin_allowed($origin, $cfg)) {
        $c->close();
    }
};

$ws->onConnect = function (TcpConnection $c) {
    $c->uid        = 0;
    $c->role       = '';
    $c->bornAt     = time();
    $c->lastActive = time();
    // Bắt buộc xác thực trong vòng 5 giây kể từ khi mở kết nối
    $c->authTimer = Timer::add(5, function () use ($c) {
        if (empty($c->uid)) {
            $c->close();
        }
    }, array(), false);
};

$ws->onMessage = function (TcpConnection $c, $raw) use (&$users, &$roles, $cfg) {
    $c->lastActive = time();
    if (!is_string($raw) || $raw === '' || strlen($raw) > 4096) {
        return;
    }
    $msg = json_decode($raw, true);
    if (!is_array($msg) || empty($msg['t'])) {
        return;
    }

    $type = (string) $msg['t'];

    if ($type === 'ping') {
        $c->send('{"t":"pong"}');
        return;
    }

    if ($type === 'auth' && empty($c->uid)) {
        $token   = isset($msg['token']) ? (string) $msg['token'] : '';
        $payload = \Lms\ChatRealtime::verifyToken($token, $cfg['secret']);
        if ($payload === null) {
            $c->send('{"t":"auth_err","error":"invalid_token"}');
            $c->close();
            return;
        }

        if (!empty($c->authTimer)) {
            Timer::del($c->authTimer);
            $c->authTimer = null;
        }

        $uid  = (int) $payload['uid'];
        $role = (string) $payload['role'];

        $c->uid    = $uid;
        $c->role   = $role;
        $c->bornAt = time();

        if (!isset($users[$uid])) {
            $users[$uid] = array();
        }
        // Giới hạn tối đa 5 kết nối đồng thời / người (đóng kết nối cũ nhất nếu vượt)
        while (count($users[$uid]) >= 5) {
            $oldest = reset($users[$uid]);
            if ($oldest instanceof TcpConnection) {
                $oldestId = $oldest->id;
                unset($users[$uid][$oldestId]);
                if (isset($roles[$role][$oldestId])) {
                    unset($roles[$role][$oldestId]);
                }
                $oldest->close();
            } else {
                array_shift($users[$uid]);
            }
        }

        $users[$uid][$c->id]  = $c;
        $roles[$role][$c->id] = $c;

        $c->send(json_encode(array('t' => 'auth_ok', 'uid' => $uid)));
        return;
    }
};

$ws->onClose = function (TcpConnection $c) use (&$users, &$roles) {
    if (!empty($c->authTimer)) {
        Timer::del($c->authTimer);
        $c->authTimer = null;
    }
    if (!empty($c->uid)) {
        $uid  = (int) $c->uid;
        $role = (string) $c->role;
        unset($users[$uid][$c->id]);
        if (empty($users[$uid])) {
            unset($users[$uid]);
        }
        unset($roles[$role][$c->id]);
        if (empty($roles[$role])) {
            unset($roles[$role]);
        }
    }
};

$ws->onWorkerStart = function () use (&$users, &$roles, $cfg) {
    // Cổng HTTP nội bộ chạy trong CÙNG process để truy cập trực tiếp $users & $roles
    $internalHttp = new Worker('http://127.0.0.1:8283');
    $internalHttp->name = 'LMS-Chat-InternalPush';

    $internalHttp->onMessage = function (TcpConnection $c, Request $req) use (&$users, &$roles, $cfg) {
        $path   = $req->path();
        $method = $req->method();

        if ($method === 'GET' && $path === '/health') {
            $totalConns = 0;
            foreach ($users as $list) {
                $totalConns += count($list);
            }
            $c->close(new Response(
                200,
                array('Content-Type' => 'application/json', 'Connection' => 'close'),
                json_encode(array('ok' => true, 'users' => count($users), 'connections' => $totalConns))
            ));
            return;
        }

        if ($method === 'POST' && $path === '/shutdown') {
            $headerSecret = (string) $req->header('x-internal-secret', '');
            if ($cfg['secret'] === '' || $headerSecret === '' || !hash_equals($cfg['secret'], $headerSecret)) {
                $c->close(new Response(403, array('Content-Type' => 'application/json', 'Connection' => 'close'), '{"ok":false}'));
                return;
            }
            $c->close(new Response(200, array('Content-Type' => 'application/json', 'Connection' => 'close'), '{"ok":true}'));
            Timer::add(0.05, function () {
                exit(0);
            }, array(), false);
            return;
        }

        if ($method !== 'POST' || $path !== '/push') {
            $c->close(new Response(404, array('Content-Type' => 'application/json', 'Connection' => 'close'), '{"ok":false,"error":"not_found"}'));
            return;
        }

        $headerSecret = (string) $req->header('x-internal-secret', '');
        if ($cfg['secret'] === '' || $headerSecret === '' || !hash_equals($cfg['secret'], $headerSecret)) {
            $c->close(new Response(403, array('Content-Type' => 'application/json', 'Connection' => 'close'), '{"ok":false,"error":"forbidden"}'));
            return;
        }

        $data = json_decode($req->rawBody(), true);
        if (!is_array($data) || empty($data['event']) || !is_array($data['event'])) {
            $c->close(new Response(400, array('Content-Type' => 'application/json', 'Connection' => 'close'), '{"ok":false,"error":"bad_payload"}'));
            return;
        }

        $payload = json_encode($data['event'], JSON_UNESCAPED_UNICODE);
        $targets = isset($data['targets']) && is_array($data['targets']) ? $data['targets'] : array();

        // Khử trùng kết nối theo $conn->id để 1 tab không nhận 2 lần nếu vừa thuộc uids vừa thuộc roles
        $recipientConns = array();
        if (!empty($targets['uids']) && is_array($targets['uids'])) {
            foreach ($targets['uids'] as $u) {
                $u = (int) $u;
                if (!empty($users[$u])) {
                    foreach ($users[$u] as $connId => $conn) {
                        $recipientConns[$connId] = $conn;
                    }
                }
            }
        }
        if (!empty($targets['roles']) && is_array($targets['roles'])) {
            foreach ($targets['roles'] as $r) {
                $r = (string) $r;
                if (!empty($roles[$r])) {
                    foreach ($roles[$r] as $connId => $conn) {
                        $recipientConns[$connId] = $conn;
                    }
                }
            }
        }

        $sent = 0;
        foreach ($recipientConns as $conn) {
            $conn->send($payload);
            $sent++;
        }

        $c->close(new Response(
            200,
            array('Content-Type' => 'application/json', 'Connection' => 'close'),
            json_encode(array('ok' => true, 'sent' => $sent))
        ));
    };

    $internalHttp->listen();

    // Dọn kết nối "ma" (không ping quá 60s) và kết nối sống quá 30 phút (buộc xin token mới)
    Timer::add(10, function () use (&$users) {
        $now = time();
        foreach ($users as $conns) {
            foreach ($conns as $conn) {
                if (($now - $conn->lastActive) > 60 || ($now - $conn->bornAt) > 1800) {
                    $conn->close();
                }
            }
        }
    });
};

Worker::runAll();
