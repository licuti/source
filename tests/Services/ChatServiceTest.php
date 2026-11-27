<?php
/**
 * Tests cho ChatService & ChatRealtime — hệ thống Chat nội bộ (#lms-chat-fab).
 *
 * Bao gồm:
 *  - Ma trận phân quyền giao tiếp (GV <-> HV cùng lớp, HV/GV <-> Admin, cấm HV-HV / GV-GV / HV-GV khác lớp)
 *  - Tạo phòng idempotent (direct & support chung hộp thư Ban Giáo vụ)
 *  - Kiểm tra quyền mỗi lần gửi tin (học viên chuyển lớp / lớp kết thúc không gửi tiếp được nhưng vẫn xem được lịch sử)
 *  - Chống gửi trùng qua client_msg_id
 *  - Đếm tin chưa đọc, markRead, đồng bộ sync(since_id)
 *  - Giới hạn tốc độ (rate-limit 20 tin / 10s) và độ dài (2000 ký tự)
 *  - Whitelist tệp đính kèm (chặn video mp4, cho phép ảnh/pdf) và kiểm soát quyền tải tệp
 *  - Xác thực token HMAC WebSocket (ChatRealtime)
 */

namespace Tests\Services;

use Lms\ChatRealtime;
use Lms\ChatService;
use Lms\UserService;
use Tests\LmsTestCase;

class ChatServiceTest extends LmsTestCase
{
    /** @var ChatService */
    private $svc;

    /** @var int */
    private $admin1;

    /** @var int */
    private $admin2;

    /** @var int */
    private $teacher1;

    /** @var int */
    private $teacher2;

    /** @var int */
    private $student1;

    /** @var int */
    private $student2;

    /** @var int */
    private $classId;

    protected function setUp(): void
    {
        parent::setUp();

        ChatRealtime::$testMode = true;
        ChatRealtime::$publishedEvents = array();

        $this->svc = new ChatService($this->db);

        $userSvc = new UserService($this->db);

        $this->admin1 = $userSvc->createUser('admin_chat1', 'matkhau123', 'admin');
        $this->db->insert('db_lms_admins', array(
            'user_id'    => $this->admin1,
            'full_name'  => 'Giáo vụ Một',
            'role_level' => 'staff',
        ));

        $this->admin2 = $userSvc->createUser('admin_chat2', 'matkhau123', 'admin');
        $this->db->insert('db_lms_admins', array(
            'user_id'    => $this->admin2,
            'full_name'  => 'Giáo vụ Hai',
            'role_level' => 'super_admin',
        ));

        $this->teacher1 = $userSvc->createUser('gv_chat1', 'matkhau123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $this->teacher1,
            'teacher_code' => 'TE101',
            'full_name'    => 'Cô Lan Anh',
            'status'       => 'active',
        ));

        $this->teacher2 = $userSvc->createUser('gv_chat2', 'matkhau123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $this->teacher2,
            'teacher_code' => 'TE102',
            'full_name'    => 'Thầy Hoàng',
            'status'       => 'active',
        ));

        $this->student1 = $userSvc->createUser('hv_chat1', 'matkhau123', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id'      => $this->student1,
            'student_code' => 'ST101',
            'full_name'    => 'Học viên Minh',
            'status'       => 'studying',
        ));

        $this->student2 = $userSvc->createUser('hv_chat2', 'matkhau123', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id'      => $this->student2,
            'student_code' => 'ST102',
            'full_name'    => 'Học viên Nam',
            'status'       => 'studying',
        ));

        $this->db->insert('db_lms_programs', array('name' => 'IELTS'));
        $progId = (int) $this->db->insertId;
        $this->db->insert('db_lms_subjects', array('program_id' => $progId, 'name' => 'Listening'));
        $subjId = (int) $this->db->insertId;

        // Tạo lớp đang active giữa teacher1 và student1
        $this->db->insert('db_lms_classes', array(
            'class_code'        => 'CLS-CHAT-01',
            'program_id'        => $progId,
            'subject_id'        => $subjId,
            'teacher_id'        => $this->teacher1,
            'class_type'        => 'one_on_one',
            'name'              => 'IELTS Listening Minh',
            'price_per_session' => 300000,
            'total_sessions'    => 10,
            'remaining_sessions'=> 10,
            'status'            => 'active',
        ));
        $this->classId = (int) $this->db->insertId;

        $this->db->insert('db_lms_class_students', array(
            'class_id'   => $this->classId,
            'student_id' => $this->student1,
            'status'     => 'active',
        ));
    }

    public function testAccessControlMatrix()
    {
        // GV1 <-> HV1 (cùng lớp active) => cho phép
        $p1 = $this->svc->canChat($this->teacher1, $this->student1);
        $this->assertTrue($p1['allowed']);
        $this->assertSame($this->classId, $p1['class_id']);

        $p2 = $this->svc->canChat($this->student1, $this->teacher1);
        $this->assertTrue($p2['allowed']);

        // GV2 <-> HV1 (không cùng lớp) => từ chối
        $p3 = $this->svc->canChat($this->teacher2, $this->student1);
        $this->assertFalse($p3['allowed']);

        // HV1 <-> HV2 => từ chối
        $p4 = $this->svc->canChat($this->student1, $this->student2);
        $this->assertFalse($p4['allowed']);

        // GV1 <-> GV2 => từ chối
        $p5 = $this->svc->canChat($this->teacher1, $this->teacher2);
        $this->assertFalse($p5['allowed']);

        // Admin <-> Admin => từ chối
        $p6 = $this->svc->canChat($this->admin1, $this->admin2);
        $this->assertFalse($p6['allowed']);

        // HV / GV <-> Admin => cho phép
        $this->assertTrue($this->svc->canChat($this->student2, $this->admin1)['allowed']);
        $this->assertTrue($this->svc->canChat($this->teacher2, $this->admin1)['allowed']);
    }

    public function testIdempotentRoomCreationAndSharedSupportInbox()
    {
        $r1 = $this->svc->openDirect($this->teacher1, $this->student1);
        $r2 = $this->svc->openDirect($this->student1, $this->teacher1);

        $this->assertNotNull($r1);
        $this->assertNotNull($r2);
        $this->assertSame((int) $r1['id'], (int) $r2['id']);
        $this->assertSame('direct', $r1['room_type']);

        // Mở với người không có quyền -> trả về null
        $denied = $this->svc->openDirect($this->student1, $this->student2);
        $this->assertNull($denied);
        $this->assertTrue($this->svc->hasErrors());

        // Phòng support dùng chung giữa mọi Admin và 1 Học viên
        $s1 = $this->svc->openSupport($this->student1);
        $s2 = $this->svc->openDirect($this->admin1, $this->student1);
        $s3 = $this->svc->openDirect($this->admin2, $this->student1);

        $this->assertSame((int) $s1['id'], (int) $s2['id']);
        $this->assertSame((int) $s1['id'], (int) $s3['id']);
        $this->assertSame('support:' . $this->student1, $s1['room_key']);
    }

    public function testClientMsgIdDeduplicationAndUnreadSync()
    {
        $room = $this->svc->openDirect($this->teacher1, $this->student1);
        $roomId = (int) $room['id'];

        $m1 = $this->svc->send($roomId, $this->student1, 'Em chào cô ạ!', null, 'uuid-msg-001');
        $m2 = $this->svc->send($roomId, $this->student1, 'Em chào cô ạ!', null, 'uuid-msg-001');

        $this->assertNotNull($m1);
        $this->assertNotNull($m2);
        $this->assertSame((int) $m1['id'], (int) $m2['id']);
        $this->assertSame(1, $this->db->count('db_lms_chat_messages', 'room_id = ?', array($roomId)));

        // Kiểm tra số chưa đọc của GV1 = 1, của HV1 = 0
        $sumTeacher = $this->svc->unreadSummary($this->teacher1);
        $this->assertSame(1, $sumTeacher['unread_rooms']);
        $this->assertSame(1, $sumTeacher['unread_messages']);

        $sumStudent = $this->svc->unreadSummary($this->student1);
        $this->assertSame(0, $sumStudent['unread_rooms']);

        // Đồng bộ delta sync
        $syncRes = $this->svc->sync($this->teacher1, 0);
        $this->assertCount(1, $syncRes['messages']);
        $this->assertSame('Em chào cô ạ!', $syncRes['messages'][0]['body']);

        // GV1 đánh dấu đã đọc
        $afterRead = $this->svc->markRead($roomId, $this->teacher1);
        $this->assertSame(0, $afterRead['unread_rooms']);
        $this->assertSame(0, $afterRead['unread_messages']);
    }

    public function testSupportRoomSharedUnreadAcrossAdmins()
    {
        $room = $this->svc->openSupport($this->student1);
        $roomId = (int) $room['id'];

        $msg = $this->svc->send($roomId, $this->student1, 'Cho em hỏi lịch thi thử ạ', null, 'sup-msg-1');
        $this->assertNotNull($msg);

        // Cả 2 admin đều thấy 1 tin chưa đọc
        $this->assertSame(1, $this->svc->unreadSummary($this->admin1)['unread_messages']);
        $this->assertSame(1, $this->svc->unreadSummary($this->admin2)['unread_messages']);

        // Admin 1 đánh dấu đã đọc -> Admin 2 cũng thấy đã đọc (hộp thư chung Ban Giáo vụ)
        $this->svc->markRead($roomId, $this->admin1);
        $this->assertSame(0, $this->svc->unreadSummary($this->admin1)['unread_messages']);
        $this->assertSame(0, $this->svc->unreadSummary($this->admin2)['unread_messages']);

        // Admin 2 trả lời -> phía Học viên hiển thị tên người gửi là "Ban Giáo vụ"
        $this->svc->send($roomId, $this->admin2, 'Lịch thi vào sáng Chủ nhật em nhé.', null, 'sup-msg-2');
        $history = $this->svc->listMessages($roomId, $this->student1);
        $this->assertNotNull($history);
        $this->assertCount(2, $history['messages']);
        $this->assertSame('Ban Giáo vụ', $history['messages'][1]['sender_name']);
        $this->assertFalse($history['messages'][1]['is_mine']);
    }

    public function testSendChecksPermissionWhenClassEndsButKeepsHistoryAccessible()
    {
        $room = $this->svc->openDirect($this->teacher1, $this->student1);
        $roomId = (int) $room['id'];

        $firstMsg = $this->svc->send($roomId, $this->teacher1, 'Bài tập buổi 1', null, 'cls-active-1');
        $this->assertNotNull($firstMsg);

        // Khi lớp chuyển sang kết thúc ('finished'):
        $this->db->update('db_lms_classes', array('status' => 'finished'), 'id = ?', array($this->classId));

        // Gửi tin nhắn mới bị từ chối
        $blocked = $this->svc->send($roomId, $this->student1, 'Tin nhắn sau khi lớp kết thúc', null, 'cls-fin-1');
        $this->assertNull($blocked);
        $this->assertArrayHasKey('permission', $this->svc->errors());

        // Nhưng cả 2 vẫn xem lại được lịch sử tin nhắn cũ bình thường
        $hist = $this->svc->listMessages($roomId, $this->student1);
        $this->assertNotNull($hist);
        $this->assertCount(1, $hist['messages']);
    }

    public function testRateLimitAndAttachmentWhitelist()
    {
        $room = $this->svc->openDirect($this->teacher1, $this->student1);
        $roomId = (int) $room['id'];

        // 1. Quá 2000 ký tự bị từ chối
        $tooLong = str_repeat('a', 2001);
        $this->assertNull($this->svc->send($roomId, $this->student1, $tooLong));
        $this->assertArrayHasKey('body', $this->svc->errors());

        // 2. Chặn đính kèm video .mp4
        $tmpMp4 = tempnam(sys_get_temp_dir(), 'chat_vid_');
        file_put_contents($tmpMp4, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom");
        $badFile = array(
            'name'     => 'video.mp4',
            'tmp_name' => $tmpMp4,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($tmpMp4),
        );
        $resBad = $this->svc->send($roomId, $this->student1, '', $badFile, 'vid-1', array('cli' => true));
        @unlink($tmpMp4);
        $this->assertNull($resBad);
        $this->assertArrayHasKey('files', $this->svc->errors());

        // 3. Cho phép đính kèm PDF hợp lệ và kiểm tra quyền tải file
        $tmpPdf = tempnam(sys_get_temp_dir(), 'chat_pdf_');
        file_put_contents($tmpPdf, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
        $goodFile = array(
            'name'     => 'tai-lieu.pdf',
            'tmp_name' => $tmpPdf,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($tmpPdf),
        );
        $resGood = $this->svc->send($roomId, $this->student1, 'Em gửi bài', $goodFile, 'pdf-1', array('cli' => true));
        @unlink($tmpPdf);
        $this->assertNotNull($resGood);
        $this->assertSame('file', $resGood['message_type']);
        $this->assertCount(1, $resGood['attachments']);

        // Thành viên phòng tải được, người ngoài (student2) bị chặn
        $resolved = $this->svc->resolveAttachmentForUser((int) $resGood['id'], 0, $this->teacher1);
        $this->assertNotNull($resolved);
        $this->assertNull($this->svc->resolveAttachmentForUser((int) $resGood['id'], 0, $this->student2));
        if (!empty($resolved['abs_path']) && is_file($resolved['abs_path'])) {
            @unlink($resolved['abs_path']);
        }

        // 4. Rate limit: gửi 20 tin trong 10s thành công, tin thứ 21 bị chặn
        for ($i = 1; $i < 20; $i++) {
            $ok = $this->svc->send($roomId, $this->student1, 'Tin số ' . $i, null, 'rl-' . $i);
            $this->assertNotNull($ok);
        }
        $rateLimited = $this->svc->send($roomId, $this->student1, 'Tin vượt ngưỡng', null, 'rl-over');
        $this->assertNull($rateLimited);
        $this->assertArrayHasKey('rate_limit', $this->svc->errors());
    }

    public function testWsHmacTokenIssueAndVerify()
    {
        $secret = 'test-secret-key-64-chars-long-for-hmac-verification-1234567890';
        $token = ChatRealtime::issueToken(42, 'teacher', 120, $secret);
        $this->assertNotSame('', $token);

        $verified = ChatRealtime::verifyToken($token, $secret);
        $this->assertNotNull($verified);
        $this->assertSame(42, $verified['uid']);
        $this->assertSame('teacher', $verified['role']);

        // Sai secret -> null
        $this->assertNull(ChatRealtime::verifyToken($token, 'wrong-secret'));

        // Hết hạn -> null
        $this->assertNull(ChatRealtime::verifyToken($token, $secret, time() + 300));
    }

    public function testWorkermanServerEndToEndPushAndSecurity()
    {
        ChatRealtime::$testMode = false;

        $serverScript = dirname(__DIR__, 2) . '/ws-server/server.php';
        $descriptors = array(
            0 => array('file', 'NUL', 'r'),
            1 => array('file', 'NUL', 'w'),
            2 => array('file', 'NUL', 'w'),
        );
        $proc = proc_open('php "' . $serverScript . '"', $descriptors, $pipes, null, null, array('bypass_shell' => true));
        $this->assertIsResource($proc);

        try {
            // Đợi server lắng nghe cổng 8282 & 8283
            $ready = false;
            for ($attempt = 0; $attempt < 20; $attempt++) {
                usleep(150000);
                $health = @file_get_contents('http://127.0.0.1:8283/health');
                if ($health !== false && strpos($health, '"ok":true') !== false) {
                    $ready = true;
                    break;
                }
            }
            $this->assertTrue($ready, 'ws-server phải khởi động và phản hồi /health trên cổng 8283');

            // 1. Gọi /push sai secret -> phải trả 403
            $ch = curl_init('http://127.0.0.1:8283/push');
            curl_setopt_array($ch, array(
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => '{"event":{"t":"test"}}',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => array('Content-Type: application/json', 'X-Internal-Secret: invalid_secret'),
            ));
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $this->assertSame(403, $code);

            // 2. Kết nối WebSocket với Origin hợp lệ + Token HMAC hợp lệ
            $sock = @stream_socket_client('tcp://127.0.0.1:8282', $errno, $errstr, 2);
            $this->assertIsResource($sock);
            stream_set_timeout($sock, 2);

            $key = base64_encode(random_bytes(16));
            $handshake = "GET / HTTP/1.1\r\n"
                . "Host: localhost:8282\r\n"
                . "Origin: http://source.test\r\n"
                . "Upgrade: websocket\r\n"
                . "Connection: Upgrade\r\n"
                . "Sec-WebSocket-Key: " . $key . "\r\n"
                . "Sec-WebSocket-Version: 13\r\n\r\n";
            fwrite($sock, $handshake);
            $respHeader = fread($sock, 1024);
            $this->assertStringContainsString('101 Switching Protocols', (string) $respHeader);

            $token = ChatRealtime::issueToken(77, 'student', 120);
            fwrite($sock, $this->encodeWsFrame(json_encode(array('t' => 'auth', 'token' => $token))));
            $authFrame = $this->decodeWsFrame(fread($sock, 1024));
            $this->assertStringContainsString('"auth_ok"', $authFrame);

            // 3. Ping -> Pong
            fwrite($sock, $this->encodeWsFrame('{"t":"ping"}'));
            $pongFrame = $this->decodeWsFrame(fread($sock, 1024));
            $this->assertStringContainsString('"pong"', $pongFrame);

            // 4. Đẩy sự kiện từ PHP sang ws-server -> Client nhận được ngay lập tức
            $pushed = ChatRealtime::publish(
                array('uids' => array(77)),
                array('t' => 'message', 'room_id' => 99, 'message' => array('id' => 555, 'body' => 'Realtime OK'))
            );
            $this->assertTrue($pushed);

            $msgFrame = $this->decodeWsFrame(fread($sock, 2048));
            $this->assertStringContainsString('"Realtime OK"', $msgFrame);

            fclose($sock);
        } finally {
            $cfg = ChatRealtime::config();
            $ch = curl_init('http://127.0.0.1:8283/shutdown');
            if ($ch !== false) {
                curl_setopt_array($ch, array(
                    CURLOPT_POST              => true,
                    CURLOPT_RETURNTRANSFER    => true,
                    CURLOPT_HTTPHEADER        => array('X-Internal-Secret: ' . $cfg['secret']),
                    CURLOPT_CONNECTTIMEOUT_MS => 150,
                    CURLOPT_TIMEOUT_MS        => 300,
                ));
                @curl_exec($ch);
                curl_close($ch);
            }
            usleep(100000);
            @proc_terminate($proc);
            @proc_close($proc);
            ChatRealtime::$testMode = true;
        }
    }

    private function encodeWsFrame($payload)
    {
        $len = strlen($payload);
        $mask = random_bytes(4);
        if ($len <= 125) {
            $head = chr(0x81) . chr(0x80 | $len) . $mask;
        } else {
            $head = chr(0x81) . chr(0x80 | 126) . pack('n', $len) . $mask;
        }
        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }
        return $head . $masked;
    }

    private function decodeWsFrame($data)
    {
        if (!is_string($data) || strlen($data) < 2) {
            return '';
        }
        $len = ord($data[1]) & 127;
        $offset = 2;
        if ($len === 126) {
            if (strlen($data) < 4) {
                return '';
            }
            $unpacked = unpack('nlen', substr($data, 2, 2));
            $len = $unpacked['len'];
            $offset = 4;
        }
        return substr($data, $offset, $len);
    }
}
