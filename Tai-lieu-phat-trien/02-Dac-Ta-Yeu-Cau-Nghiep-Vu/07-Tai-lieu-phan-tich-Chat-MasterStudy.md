# TÀI LIỆU PHÁT TRIỂN CHAT NỘI BỘ (`#lms-chat-fab`)

**Dự án:** LMS MasterStudy — Trung tâm Ngoại ngữ AROMA
**Phạm vi:** 3 portal `admin`, `teacher`, `student`
**Môi trường:** chạy ở local (Laragon / Windows) trước, thiết kế để chuyển lên VPS Linux mà không phải sửa code.
**Tham chiếu:** `../mockups/student-ver2/cửa sổ chat.png`, `../mockups/teacher/Tổng quan - Nút chat.png`, `../mockups/teacher/Chi tiết lớp nhóm - Lộ trình và Danh sách học viên.png` (ghi chú `** icon chat với học viên`).

> Ảnh `cửa sổ chat.png` chỉ dùng làm **bố cục mẫu**. Tên gian hàng, nhãn `Đã bị khóa` / `Đông lạnh`, thẻ sản phẩm… là dữ liệu mẫu, **không đưa vào hệ thống**. Chat **không có tính năng khóa hội thoại**.

---

## 1. Phạm vi

| Có làm (MVP) | Không làm (để sau) |
|---|---|
| Chat 1‑1: Giáo viên ↔ Học viên (cùng lớp), Học viên/Giáo viên ↔ Ban Giáo vụ | Chat nhóm |
| Văn bản, emoji, ảnh (JPG/PNG/WEBP), tệp PDF/DOCX/XLSX ≤ 10MB | Video, ghi âm |
| Tin nhắn đến tức thì qua WebSocket | Đang nhập (typing), trạng thái online |
| Số tin chưa đọc, đồng bộ nhiều tab/thiết bị | Sửa / thu hồi tin nhắn |
| Tìm hội thoại theo tên, lọc `Tất cả / Chưa đọc` | Tìm trong nội dung tin nhắn |
| Nút chat từ danh sách học viên của giáo viên | Thông báo đẩy khi đóng trình duyệt |

---

## 2. Kiến trúc chốt

```mermaid
flowchart LR
    B["Trình duyệt"] -->|"HTTP: gửi tin, upload, tải lịch sử"| P["PHP hiện tại (Apache)<br>ChatService: quyền, CSRF, lưu MySQL"]
    P -->|"Lưu"| D[("MySQL")]
    P -->|"HTTP nội bộ 127.0.0.1:8283/push"| W["WebSocket server (Workerman, PHP CLI)<br>cổng 8282"]
    W -->|"Đẩy tin tức thì"| B
    B <-->|"WebSocket: auth + ping + nhận tin"| W
```

### 2.1. Nguyên tắc (quan trọng nhất)

1. **MySQL là nguồn sự thật duy nhất.** WebSocket chỉ là "chuông báo có tin mới". Mất kết nối, mất push, restart server đều **không làm mất tin**, vì client luôn lấy bù được từ DB.
2. **Mọi thao tác ghi đi qua PHP/HTTP** (gửi tin, upload, đánh dấu đã đọc). Client **không gửi dữ liệu chat qua WebSocket**, chỉ gửi `auth` và `ping`. Nhờ vậy toàn bộ phân quyền, CSRF, validate nằm ở một nơi (`ChatService`), WebSocket server không cần biết nghiệp vụ.
3. **WebSocket server không kết nối MySQL, không chứa nghiệp vụ.** Chỉ giữ bảng `uid → các kết nối` trong RAM. Tránh được lỗi `MySQL server has gone away`, rò rỉ bộ nhớ, và việc phải sync code giữa hai nơi.
4. **Push là "best effort".** PHP gọi push thất bại thì bỏ qua (log), tin vẫn nằm trong DB.

### 2.2. Vì sao Workerman (PHP thuần), `count = 1`

- Dự án thuần PHP, không thêm Node.js để vận hành. Workerman 4.x chạy PHP ≥ 7.0, không cần extension, **chạy được trên Windows/Laragon** (dev) và Linux (production).
- `count = 1` là bắt buộc: bảng kết nối nằm trong RAM của process nên không chia nhiều process được. Một process Linux (kèm extension `event`) giữ được hàng chục nghìn kết nối rảnh, dư cho một trung tâm ngoại ngữ. Windows giới hạn khoảng 1000 kết nối, chỉ đủ cho dev.
- **Đường nâng cấp** khi vượt tải một server: thay phần "push" bằng GatewayWorker hoặc Redis pub/sub. Chỉ đổi `ChatRealtime::publish()` ở PHP và `server.php`; DB, API, frontend giữ nguyên.

---

## 3. Cấu hình môi trường

Thêm vào `.env` / `.env.example`:

```ini
LMS_WS_ENABLED=1
LMS_WS_SECRET=chuoi-ngau-nhien-dai-64-ky-tu     # dùng chung PHP và ws-server, KHÔNG commit
LMS_WS_PUBLIC_URL=ws://localhost:8282           # URL trình duyệt kết nối
LMS_WS_PUSH_URL=http://127.0.0.1:8283/push      # PHP gọi nội bộ
LMS_WS_ALLOWED_ORIGINS=http://localhost,http://aroma.test
```

| | Local (Laragon) | VPS (sau này) |
|---|---|---|
| `LMS_WS_PUBLIC_URL` | `ws://localhost:8282` | `wss://tenmien.vn/ws` (qua Nginx/Apache proxy, dùng chung SSL) |
| Cổng 8282 | mở trực tiếp | **chỉ lắng nghe `127.0.0.1`**, ra ngoài qua proxy |
| Cổng 8283 (push) | `127.0.0.1` | `127.0.0.1` (**không bao giờ mở ra ngoài**) |
| Chạy server | `ws-server\start.bat` | `systemd` (xem mục 9) |

Trang `https://` bắt buộc dùng `wss://` (trình duyệt chặn `ws://` – mixed content). Vì vậy URL phải lấy từ `.env`, **không hard-code**.

---

## 4. Phân quyền giao tiếp

| Người gửi \ nhận | Học viên | Giáo viên | Ban Giáo vụ (Admin) |
|---|---|---|---|
| **Học viên** | ❌ | ✅ chỉ GV đang dạy lớp của mình | ✅ |
| **Giáo viên** | ✅ chỉ HV thuộc lớp mình dạy | ❌ | ✅ |
| **Admin** | ✅ | ✅ | — (Admin không chat với nhau) |

- **Điều kiện "cùng lớp"**: `classes.deleted_at IS NULL`, `classes.status IN ('arranging','active','paused')`, `class_students.status = 'active'`, `classes.teacher_id` = giáo viên đó. *(Khi code, xác nhận `teacher_id` tham chiếu `users.id` hay `teachers.user_id`.)*
- Kiểm tra quyền ở **ba chỗ**: mở hội thoại (`open_with`), danh bạ (`rooms`), và **mỗi lần gửi tin** (`send`). Không đạt → trả lỗi `403` với thông báo thường ("Bạn không thể nhắn tin cho người này"). Không có trạng thái khóa, không có nhãn đặc biệt, không có chế độ chỉ đọc.
- Hội thoại đã có vẫn hiển thị trong danh sách; việc có gửi tiếp được hay không do quy tắc trên quyết định tại thời điểm gửi.
- **Hai loại phòng:**
  - `direct`: GV ↔ HV, hai người tham gia.
  - `support`: một người dùng ↔ **"Ban Giáo vụ"**. Mọi admin đều xem và trả lời được; người dùng chỉ thấy tên "Ban Giáo vụ".

---

## 5. Cơ sở dữ liệu

Quy ước theo `ERD_MasterStudy.md`: prefix `db_lms_`, InnoDB, `utf8mb4_unicode_ci`, khóa `BIGINT UNSIGNED`, `VARCHAR(30)` thay ENUM, `DATETIME`. Migration: `database/migrations/2026_11_16_lms_chat.sql`.

```sql
CREATE TABLE `db_lms_chat_rooms` (
    `id`                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `room_type`             VARCHAR(30)  NOT NULL COMMENT 'direct | support',
    `room_key`              VARCHAR(64)  NOT NULL COMMENT 'direct:{min}:{max} | support:{user_id}  (chống trùng phòng)',
    `class_id`              BIGINT UNSIGNED NULL  COMMENT 'lớp gần nhất làm ngữ cảnh (direct)',
    `last_message_id`       BIGINT UNSIGNED NULL,
    `last_message_at`       DATETIME NULL,
    `staff_last_read_id`    BIGINT UNSIGNED NULL  COMMENT 'con trỏ đã đọc chung của Ban Giáo vụ (chỉ support)',
    `created_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_chat_room_key` (`room_key`),
    KEY `idx_chat_room_last` (`last_message_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `db_lms_chat_participants` (   -- direct: 2 dòng; support: 1 dòng (người dùng)
    `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `room_id`              BIGINT UNSIGNED NOT NULL,
    `user_id`              BIGINT UNSIGNED NOT NULL,
    `last_read_message_id` BIGINT UNSIGNED NULL,
    `created_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_chat_room_user` (`room_id`, `user_id`),
    KEY `idx_chat_part_user` (`user_id`),
    CONSTRAINT `fk_chat_part_room` FOREIGN KEY (`room_id`) REFERENCES `db_lms_chat_rooms` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_chat_part_user` FOREIGN KEY (`user_id`) REFERENCES `db_lms_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `db_lms_chat_messages` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,   -- tăng đơn điệu: dùng làm con trỏ đồng bộ toàn cục
    `room_id`       BIGINT UNSIGNED NOT NULL,
    `sender_id`     BIGINT UNSIGNED NOT NULL,
    `client_msg_id` CHAR(36)     NOT NULL COMMENT 'UUID do client sinh: chống gửi trùng khi retry',
    `message_type`  VARCHAR(30)  NOT NULL DEFAULT 'text' COMMENT 'text | image | file',
    `body`          TEXT NULL,
    `attachments`   TEXT NULL COMMENT 'JSON [{name,path,mime,size}]',
    `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `deleted_at`    DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_chat_client_msg` (`sender_id`, `client_msg_id`),
    KEY `idx_chat_msg_room_id` (`room_id`, `id`),
    CONSTRAINT `fk_chat_msg_room`   FOREIGN KEY (`room_id`)   REFERENCES `db_lms_chat_rooms` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_chat_msg_sender` FOREIGN KEY (`sender_id`) REFERENCES `db_lms_users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Migration cũng đăng ký module ẩn `lms-chat` vào `db_lms_modules` với `can_view = 1` cho cả 3 role.

**Số chưa đọc** của người dùng `U` trong phòng `R` = số tin có `id > last_read_message_id`, `sender_id <> U`. Với phòng `support` phía admin dùng `staff_last_read_id`. Đếm có `LIMIT 100` để hiển thị `99+`, không đếm toàn bộ.

---

## 6. Backend PHP

### 6.1. `lms/services/Lms/ChatService.php` (kế thừa `LmsService`)

| Phương thức | Việc |
|---|---|
| `canChat($userA, $userB): array` | Áp ma trận mục 4. Trả `allowed`, `reason`, `class_id`. |
| `openDirect($me, $target)` / `openSupport($userId)` | Tạo phòng idempotent (`room_key` unique). Race condition: bắt lỗi duplicate key rồi `SELECT` lại. |
| `listRooms($me, $filter, $q)` | Danh bạ + hội thoại sắp xếp theo `last_message_at`. Một query JOIN, **không N+1**. |
| `listMessages($roomId, $me, $beforeId, $limit=30)` | Kiểm tra là thành viên; phân trang theo `before_id` (cuộn lên). |
| `sync($me, $sinceId, $limit=200)` | Trả mọi tin mới `id > $sinceId` của các phòng của $me. Dùng khi mở trang, reconnect, và fallback polling. |
| `send($roomId, $me, $body, $files, $clientMsgId)` | Kiểm tra thành viên + `canChat` + giới hạn tốc độ; `INSERT`; cập nhật phòng; đẩy realtime. Trùng `client_msg_id` thì trả lại tin cũ (idempotent). |
| `markRead($roomId, $me)` | Đẩy con trỏ về `last_message_id`; push `read` tới các tab khác của chính $me. |
| `issueWsToken($userId, $role)` | Sinh token HMAC sống 120 giây (mục 7.2). |

`ChatRealtime::publish(array $targets, array $event)`: gọi `LMS_WS_PUSH_URL` bằng cURL, header `X-Internal-Secret`, timeout 300ms, nuốt lỗi và ghi log. Nếu có `fastcgi_finish_request()` thì trả response cho trình duyệt trước rồi mới push.

### 6.2. Module ẩn `lms-chat`

Dùng chung `lms/lib/lms_chat_page.php`, nạp từ `lms/app/<portal>/sources/lms-chat.php` ở 3 portal (cùng cách `lms-thong-bao`).

| `?a=` | Method | Mục đích |
|---|---|---|
| `ws_token` | GET | Cấp token WebSocket |
| `unread_summary` | GET | Tổng số chưa đọc (badge nút nổi) |
| `rooms` | GET | `q`, `filter=all\|unread` |
| `messages` | GET | `room_id`, `before_id` |
| `sync` | GET | `since_id` |
| `open_with` | POST | `target_user_id` hoặc `support=1` |
| `send` | POST (multipart) | `room_id`, `body`, `client_msg_id`, `files[]` |
| `mark_read` | POST | `room_id` |
| `file` | GET | tải tệp đính kèm sau khi kiểm tra thành viên phòng |

Mọi action: auth gate của router; POST thêm CSRF (`lms_csrf_verify()`); action theo phòng thêm kiểm tra thành viên (row‑level).

**Lưu ý PHP session:** `session_start()` khóa file session, các request của cùng một người **bị xếp hàng**. Các action chỉ đọc (`rooms`, `messages`, `sync`, `unread_summary`, `ws_token`) phải gọi `session_write_close()` ngay sau khi lấy xong `user_id`, kẻo chat làm chậm cả trang.

### 6.3. Tệp đính kèm

- Gọi `lms_save_files($_FILES['files'], 'chat/' . date('Ym'), ['maxFiles'=>4, 'maxSize'=>10*1024*1024, 'mimeWhitelist'=>['jpg','jpeg','png','webp','pdf','docx','xlsx']])`. **Phải truyền whitelist tường minh**, vì mặc định của hàm cho phép cả `mp4`, `mp3`, `zip`.
- Lưu **đường dẫn tương đối** trong DB; tải về qua `?a=file` (kiểm tra quyền), không đưa URL công khai của thư mục `uploads/chat`.
- Tin có ảnh → `message_type = image`, có tệp khác → `file`.

---

## 7. WebSocket server (`ws-server/`)

```
ws-server/
├── composer.json        # chỉ "workerman/workerman": "^4.1" (tách riêng, không đụng composer.json gốc)
├── server.php
├── start.bat            # chạy local (Windows)
└── deploy/              # lms-ws.service, nginx-ws.conf (mục 9)
```

### 7.1. Giao thức

| Hướng | Thông điệp |
|---|---|
| Client → Server | `{"t":"auth","token":"..."}` (trong 5 giây sau khi kết nối), `{"t":"ping"}` mỗi 25 giây |
| Server → Client | `{"t":"auth_ok"}`, `{"t":"pong"}`, `{"t":"message","room_id":..,"message":{..}}`, `{"t":"read","room_id":..,"unread_total":..}` |
| PHP → Server (`POST /push`, nội bộ) | `{"targets":{"uids":[5,12],"roles":["admin"]},"event":{...}}` |

### 7.2. Xác thực

- Token = `base64url(json{uid, role, exp}) . '.' . HMAC_SHA256(phần_trước, LMS_WS_SECRET)`, TTL 120 giây. Client **xin token mới mỗi lần (re)connect** qua `?a=ws_token`, nên tài khoản đã đăng xuất/bị khóa sẽ không kết nối lại được.
- Gửi token bằng message `auth` đầu tiên, **không đặt trong URL** (URL bị ghi vào access log của proxy). Quá 5 giây chưa auth → đóng.
- Kiểm tra header `Origin` theo `LMS_WS_ALLOWED_ORIGINS` khi bắt tay WebSocket.
- Cổng push chỉ lắng nghe `127.0.0.1` và yêu cầu `X-Internal-Secret`.

### 7.3. Khung `server.php`

```php
use Workerman\Worker;
use Workerman\Timer;
use Workerman\Protocols\Http\Response;
require __DIR__ . '/vendor/autoload.php';

$cfg   = parse_env(__DIR__ . '/../.env');      // đọc LMS_WS_SECRET, LMS_WS_ALLOWED_ORIGINS
$users = [];                                   // uid => [connId => conn]
$roles = [];                                   // role => [connId => conn]

Worker::$logFile    = __DIR__ . '/ws.log';
Worker::$stdoutFile = __DIR__ . '/ws.stdout.log';
\Workerman\Connection\TcpConnection::$defaultMaxPackageSize = 65536;   // chặn frame lớn

$ws = new Worker('websocket://0.0.0.0:8282');
$ws->count = 1;                                // BẮT BUỘC = 1

$ws->onWebSocketConnect = function ($c, $header) use ($cfg) {
    if (!origin_allowed($_SERVER['HTTP_ORIGIN'] ?? '', $cfg)) { $c->close(); }
};
$ws->onConnect = function ($c) {
    $c->authTimer = Timer::add(5, function () use ($c) { $c->close(); }, [], false);
    $c->lastActive = time();
};
$ws->onMessage = function ($c, $raw) use (&$users, &$roles, $cfg) {
    $c->lastActive = time();
    $m = json_decode($raw, true);
    if (($m['t'] ?? '') === 'ping') { return $c->send('{"t":"pong"}'); }
    if (($m['t'] ?? '') === 'auth' && empty($c->uid)) {
        $p = verify_token($m['token'] ?? '', $cfg['secret']);        // HMAC + exp
        if (!$p) { return $c->close(); }
        Timer::del($c->authTimer);
        $c->uid = $p['uid']; $c->role = $p['role']; $c->bornAt = time();
        limit_per_user($users[$c->uid] ?? [], 5);                    // đóng kết nối cũ nhất nếu > 5
        $users[$c->uid][$c->id] = $c; $roles[$c->role][$c->id] = $c;
        $c->send('{"t":"auth_ok"}');
    }
};
$ws->onClose = function ($c) use (&$users, &$roles) {
    if (!empty($c->uid)) { unset($users[$c->uid][$c->id], $roles[$c->role][$c->id]); }
};

$ws->onWorkerStart = function () use (&$users, &$roles, $cfg) {
    // Cổng push nội bộ nằm TRONG CÙNG process để dùng chung $users
    $in = new Worker('http://127.0.0.1:8283');
    $in->onMessage = function ($c, $req) use (&$users, &$roles, $cfg) {
        if ($req->header('x-internal-secret') !== $cfg['secret']) { return $c->close(new Response(403)); }
        $p = json_decode($req->rawBody(), true);
        $payload = json_encode($p['event']);
        foreach (($p['targets']['uids'] ?? []) as $u)    foreach (($users[$u] ?? []) as $x) $x->send($payload);
        foreach (($p['targets']['roles'] ?? []) as $r)   foreach (($roles[$r] ?? []) as $x) $x->send($payload);
        $c->send('ok');
    };
    $in->listen();

    // Dọn kết nối chết (không ping > 60s) và kết nối sống quá 30 phút (ép lấy token mới)
    Timer::add(10, function () use (&$users) {
        foreach ($users as $conns) foreach ($conns as $x)
            if (time() - $x->lastActive > 60 || time() - $x->bornAt > 1800) $x->close();
    });
};
Worker::runAll();
```

---

## 8. Frontend

### 8.1. Giao diện (theo bố cục mockup, đã bỏ phần Shopee)

- **Nút nổi `#lms-chat-fab`** góc dưới phải, badge tổng số chưa đọc.
- **Cửa sổ `#lms-chat-window`**, hai cột:
  - Header: `Chat (N)` màu `#F26B2A`, nút thu gọn cột trái, nút hạ cửa sổ.
  - Cột trái: ô tìm kiếm, lọc `Tất cả / Chưa đọc`, danh sách hội thoại (avatar, tên, giờ/ngày, đoạn tin cuối, chấm hoặc số chưa đọc). Người dùng thường luôn thấy mục "Ban Giáo vụ" ở đầu.
  - Cột phải: tên người + lớp/vai trò; luồng tin (đến: nền trắng, trái; đi: nền `#fdf4dc`, phải; giờ `HH:mm`; có vạch phân cách ngày); ô nhập, emoji, ảnh, tệp, nút gửi. **Bỏ nút video.**
- **Điểm chạm:** nút `data-lms-chat-user="<user_id>"` ở cột Hành động của danh sách học viên (trang giáo viên) → `LMS.chat.openWith(userId)`: gọi `open_with`, mở cửa sổ, focus ô nhập.
- Mobile: cửa sổ chiếm toàn màn hình, hai cột chuyển thành hai màn (danh sách → hội thoại).
- Code: `lms/public/js/lms-chat.js`, CSS trong `lms/public/css/lms.css`, HTML trong `lms_layout.php` (thay `#lms-chat-popover` hiện tại).

### 8.2. Luồng hoạt động

1. **Tải trang:** gọi `unread_summary` lấy badge, mở WebSocket (xin `ws_token` → connect → gửi `auth`). Chưa tải danh sách phòng cho tới khi mở cửa sổ.
2. **Gửi tin:** sinh `client_msg_id` (UUID) → hiện ngay bong bóng trạng thái "đang gửi" → `POST send` → thành công thì thay bằng tin thật; lỗi mạng thì hiện "Gửi lại" (dùng lại **cùng** `client_msg_id`, nên không bao giờ trùng).
3. **Nhận tin (`LMS.chat.appendIncoming(msg)`):** bỏ qua nếu `msg.id` đã có trên màn hình (chống trùng, vì tab gửi nhận cả bản echo và push); nếu đang xem đúng phòng và tab đang hiển thị → render + `mark_read`; ngược lại tăng badge và cập nhật dòng trong danh sách. Mọi nguồn tin (WebSocket, `sync`, fallback) đều đi qua hàm này.
4. **Mất kết nối:** tự kết nối lại với backoff lũy thừa có jitter (1s → 2s → 4s … tối đa 30s). Kết nối lại thành công → gọi `sync?since_id=<id lớn nhất đã thấy>` để lấy bù.
5. **Fallback:** nếu WebSocket không kết nối được (mạng công ty chặn, server ws chưa chạy) → tự chuyển sang gọi `sync` mỗi 10–15 giây (chỉ khi tab hiển thị), đồng thời vẫn thử kết nối lại WebSocket nền. Chat luôn dùng được, chỉ chậm hơn.
6. **Nhiều tab:** mỗi tab tự có kết nối; server push tới mọi kết nối của cùng `uid`. `read` được push để badge các tab khớp nhau.

---

## 9. Triển khai lên VPS (làm sau, không cần sửa code)

**systemd** `/etc/systemd/system/lms-ws.service`:

```ini
[Service]
WorkingDirectory=/var/www/source/ws-server
ExecStart=/usr/bin/php server.php start
Restart=always
RestartSec=2
LimitNOFILE=65535
User=www-data
[Install]
WantedBy=multi-user.target
```

**Nginx** (dùng chung SSL của tên miền; bind ws chỉ ở `127.0.0.1`):

```nginx
location /ws {
    proxy_pass http://127.0.0.1:8282;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $host;
    proxy_read_timeout 120s;      # lớn hơn chu kỳ ping 25s, mặc định 60s sẽ cắt kết nối rảnh
}
```

Linux nên cài extension `event` (`pecl install event`) để vượt giới hạn 1024 kết nối của `select`. Apache dùng `mod_proxy_wstunnel` với `ProxyPass /ws ws://127.0.0.1:8282`.

---

## 10. Các vấn đề thường gặp khi làm chat và cách xử lý

| # | Vấn đề | Hậu quả nếu bỏ qua | Cách xử lý trong thiết kế |
|---|---|---|---|
| 1 | **Mất tin khi rớt mạng / server ws restart** | Người dùng bỏ lỡ tin | DB là nguồn sự thật; reconnect → `sync?since_id`; mở trang cũng `sync` |
| 2 | **Tin trùng** (bấm gửi 2 lần, retry khi mạng chậm, tab gửi nhận cả echo) | Tin lặp trên màn hình | `client_msg_id` UNIQUE phía DB + dedupe theo `msg.id` phía client |
| 3 | **Sai thứ tự tin** | Hội thoại khó đọc | Sắp theo `id` tự tăng của DB, không theo giờ client |
| 4 | **Ai cũng kết nối WS, nhận tin của người khác** | Lộ dữ liệu | Token HMAC ngắn hạn, auth trong 5 giây, kiểm tra Origin; server chỉ push theo `uid` do PHP chỉ định |
| 5 | **Client gửi dữ liệu giả qua WS** | Qua mặt phân quyền | Client không ghi được qua WS; mọi ghi qua HTTP có CSRF + `canChat` |
| 6 | **XSS qua nội dung tin nhắn** | Chiếm phiên người khác | Render bằng `textContent`/escape; link tự nhận diện phải escape và gắn `rel="noopener noreferrer"` |
| 7 | **Spam / flood** | Quá tải DB, làm phiền | Giới hạn gửi (vd 20 tin/10s/người), tối đa 2000 ký tự/tin, tối đa 5 kết nối WS/người, `maxPackageSize` 64KB |
| 8 | **Upload nguy hiểm / đầy ổ đĩa** | Lộ mã độc, hết dung lượng | Whitelist tường minh, MIME thật bằng `finfo`, ≤ 10MB, ≤ 4 tệp; không cho video; tải về qua endpoint kiểm tra quyền |
| 9 | **PHP session khóa request** | Chat làm chậm cả hệ thống | `session_write_close()` ở các action chỉ đọc |
| 10 | **Đếm chưa đọc chậm khi dữ liệu lớn** | Danh sách phòng lag | Con trỏ `last_read_message_id` (không update hàng loạt), index `(room_id,id)`, đếm `LIMIT 100`, query JOIN một lần |
| 11 | **Race khi tạo phòng** (hai người cùng bấm mở) | Hai phòng giống nhau | `room_key` UNIQUE, bắt duplicate rồi chọn lại |
| 12 | **Nhiều tab / nhiều thiết bị** | Badge lệch, tin chỉ hiện ở 1 tab | Map `uid → nhiều kết nối`; push `read` đồng bộ badge |
| 13 | **Kết nối "ma"** (ngắt mạng không báo) | Rò rỉ kết nối trong RAM | Ping 25s phía client, server đóng nếu im > 60s; proxy `read_timeout` > ping |
| 14 | **Tài khoản bị khóa/đăng xuất vẫn nhận tin** | Lộ tin sau khi mất quyền | Kết nối sống tối đa 30 phút rồi buộc xin token mới (token yêu cầu session hợp lệ) |
| 15 | **Server ws crash / rò rỉ bộ nhớ** | Mất realtime | Process không chứa nghiệp vụ, không giữ MySQL; `systemd Restart=always`; client tự fallback `sync`; log có xoay vòng |
| 16 | **Push thất bại làm chậm/lỗi request gửi tin** | Người gửi báo lỗi dù tin đã lưu | Push timeout 300ms, nuốt lỗi, chạy sau `fastcgi_finish_request()` |
| 17 | **`ws://` bị chặn trên trang HTTPS** | Không kết nối được trên VPS | URL lấy từ `.env`; production dùng `wss://` qua reverse proxy |
| 18 | **Nginx/Apache cắt kết nối rảnh sau 60s** | Rớt kết nối liên tục | `proxy_read_timeout 120s` + ping 25s |
| 19 | **Quá giới hạn file descriptor / 1024 kết nối** | Từ chối kết nối mới | `LimitNOFILE=65535`, extension `event` (Linux); Windows chỉ dùng dev |
| 20 | **Múi giờ / định dạng giờ** | Hiển thị lệch | Server là nguồn giờ duy nhất (`created_at`), client chỉ format `HH:mm` |
| 21 | **Tin nhắn dài, emoji lỗi** | Mất ký tự | Cột `utf8mb4`, kết nối DB `utf8mb4` |
| 22 | **Dữ liệu chat phình to** | Chậm dần theo năm | Phân trang theo `before_id`, chỉ tải 30 tin/lần; kế hoạch lưu trữ/dọn tệp cũ khi cần |
| 23 | **Mở rộng vượt 1 server** | Một process không đủ | Giữ `ChatRealtime::publish()` làm điểm duy nhất, đổi sang GatewayWorker/Redis pub/sub mà không đổi API |

---

## 11. Lộ trình triển khai và tiêu chí nghiệm thu

| Bước | Việc | Nghiệm thu |
|---|---|---|
| **1. DB + module** | Migration 3 bảng, đăng ký module `lms-chat` (3 role) | Chạy migration lặp lại không lỗi; 3 role gọi được endpoint |
| **2. Backend** | `ChatService`, `ChatRealtime`, `lms_chat_page.php`, 3 file `sources/lms-chat.php`, `ws_token` | PHPUnit: ma trận quyền, tạo phòng idempotent, gửi trùng `client_msg_id`, đếm chưa đọc, giới hạn tốc độ |
| **3. WebSocket server** | `ws-server/` (`server.php`, `start.bat`), `.env` | Chạy `start.bat` trên Laragon; kết nối sai token/sai Origin bị đóng; `/push` sai secret bị 403 |
| **4. Frontend** | HTML `lms_layout.php`, CSS, `lms-chat.js` (gửi/nhận, sync, reconnect, fallback) | Hai trình duyệt (GV và HV) nhắn tin qua lại tức thì; tắt `ws-server` vẫn nhận tin sau ≤ 15s; bật lại tự nối lại và không mất tin |
| **5. Điểm chạm + kiểm thử** | Nút `data-lms-chat-user` ở danh sách học viên GV; kiểm thử tải | Thử 200 kết nối đồng thời bằng script; không có tin trùng/mất; badge đúng khi mở 2 tab |

**Kiểm thử thủ công bắt buộc:** gửi khi rớt mạng rồi nối lại; gửi hai lần liên tiếp; học viên cố nhắn học viên khác (phải bị từ chối); chèn `<script>` vào tin nhắn (phải hiện nguyên văn); tải tệp của phòng không phải của mình (phải 403).

---

## 12. Cần xác nhận trước khi code

1. **Kiểm tra quyền khi gửi**: hiện thiết kế kiểm tra `canChat` mỗi lần gửi (học viên chuyển lớp thì không nhắn tiếp được giáo viên cũ, nhưng không có nhãn khóa). Chỉ cần kiểm tra khi **mở** hội thoại thì nhẹ hơn nhưng kém chặt. Đề xuất: giữ kiểm tra mỗi lần gửi.
2. **Ban Giáo vụ dùng chung hộp thư** (mọi admin thấy và trả lời cùng một hội thoại) hay mỗi admin một hội thoại riêng. Đề xuất: dùng chung.

