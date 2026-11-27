<?php
namespace Tests\Services;

use Lms\NotificationService;
use Lms\UserService;
use Tests\LmsTestCase;

class NotificationServiceTest extends LmsTestCase
{
    public function testNotifyAndUnreadCount()
    {
        $users = new UserService($this->db);
        $user1 = $users->createUser('notif_user_1', 'pass123', 'student');
        $user2 = $users->createUser('notif_user_2', 'pass123', 'teacher');

        $notif = new NotificationService($this->db);

        $this->assertSame(0, $notif->unreadCount($user1));
        $this->assertSame(0, $notif->unreadCount($user2));

        $n1 = $notif->notify($user1, 'homework_assigned', 'BTVN Buổi 1', 'Nội dung 1', '/link1');
        $n2 = $notif->notify($user1, 'request_approved', 'Duyệt yêu cầu', 'Nội dung 2', '/link2');
        $n3 = $notif->notify($user2, 'homework_submitted', 'Nộp bài', 'Nội dung 3', '/link3');

        $this->assertNotNull($n1);
        $this->assertNotNull($n2);
        $this->assertNotNull($n3);

        $this->assertSame(2, $notif->unreadCount($user1));
        $this->assertSame(1, $notif->unreadCount($user2));
    }

    public function testMarkReadSingleNotification()
    {
        $users = new UserService($this->db);
        $user1 = $users->createUser('notif_user_single', 'pass123', 'student');

        $notif = new NotificationService($this->db);
        $n1 = $notif->notify($user1, 'system', 'Thông báo 1');
        $n2 = $notif->notify($user1, 'system', 'Thông báo 2');

        $this->assertSame(2, $notif->unreadCount($user1));

        $ok = $notif->markRead($n1, $user1);
        $this->assertTrue($ok);
        $this->assertSame(1, $notif->unreadCount($user1));

        $items = $notif->listForUser($user1, 10);
        $byId = array();
        foreach ($items as $row) {
            $byId[$row['id']] = $row;
        }

        $this->assertSame(1, (int) $byId[$n1]['is_read']);
        $this->assertNotEmpty($byId[$n1]['read_at']);
        $this->assertSame(0, (int) $byId[$n2]['is_read']);
        $this->assertNull($byId[$n2]['read_at']);
    }

    public function testMarkAllReadForUser()
    {
        $users = new UserService($this->db);
        $user1 = $users->createUser('notif_user_all1', 'pass123', 'student');
        $user2 = $users->createUser('notif_user_all2', 'pass123', 'teacher');

        $notif = new NotificationService($this->db);

        $notif->notify($user1, 'homework_assigned', 'BTVN 1');
        $notif->notify($user1, 'homework_assigned', 'BTVN 2');
        $notif->notify($user1, 'homework_assigned', 'BTVN 3');

        $notif->notify($user2, 'system', 'Thông báo GV 1');

        $this->assertSame(3, $notif->unreadCount($user1));
        $this->assertSame(1, $notif->unreadCount($user2));

        // Đánh dấu tất cả của user1
        $ok = $notif->markAllRead($user1);
        $this->assertTrue($ok);

        $this->assertSame(0, $notif->unreadCount($user1));
        // user2 không bị ảnh hưởng
        $this->assertSame(1, $notif->unreadCount($user2));

        $items1 = $notif->listForUser($user1, 10);
        foreach ($items1 as $row) {
            $this->assertSame(1, (int) $row['is_read']);
            $this->assertNotEmpty($row['read_at']);
        }
    }

    public function testNotifyManyBulkInsertsDeduplicatedRecipients()
    {
        $users = new UserService($this->db);
        $u1 = $users->createUser('notif_many_1', 'pass123', 'student');
        $u2 = $users->createUser('notif_many_2', 'pass123', 'student');
        $u3 = $users->createUser('notif_many_3', 'pass123', 'student');

        $notif = new NotificationService($this->db);
        $count = $notif->notifyMany(
            array($u1, $u2, $u1, 0, -5, $u3),
            'homework_assigned',
            'BTVN mới',
            'Làm bài tập chương 2',
            '/lms/student/lms-lich-hoc'
        );

        $this->assertSame(3, $count);
        $this->assertSame(1, $notif->unreadCount($u1));
        $this->assertSame(1, $notif->unreadCount($u2));
        $this->assertSame(1, $notif->unreadCount($u3));
        $this->assertSame(0, $notif->notifyMany(array(0, -1), 'system', 'Rỗng'));
    }

    public function testNotifyManyRollsBackAllChunksWhenSecondChunkFails()
    {
        $users = new UserService($this->db);
        $u1 = $users->createUser('notif_chunk_1', 'pass123', 'student');
        $u2 = $users->createUser('notif_chunk_2', 'pass123', 'student');
        $u3 = $users->createUser('notif_chunk_3', 'pass123', 'student');

        // Subclass với batchChunkSize = 2 để ép chia thành 2 chunk ([u1, u2] và [u3])
        $notif = new class($this->db) extends NotificationService {
            protected $batchChunkSize = 2;
        };

        $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_fail_notif_chunk2');
        $this->db->safeExec(
            'CREATE TRIGGER trg_test_fail_notif_chunk2 BEFORE INSERT ON db_lms_notifications FOR EACH ROW'
            . ' BEGIN IF NEW.user_id = ' . (int) $u3 . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced chunk 2 failure'; END IF; END"
        );

        try {
            $threw = false;
            try {
                $notif->notifyMany(array($u1, $u2, $u3), 'system', 'Batch Atomic Test', 'Body', '/lms/student');
            } catch (\Throwable $e) {
                $threw = true;
            }

            $this->assertTrue($threw, 'notifyMany phải ném ngoại lệ khi chunk thứ 2 thất bại');
            // Chunk 1 (u1, u2) phải bị rollback hoàn toàn, không còn bản ghi mồ côi
            $this->assertSame(0, (int) $this->db->count('db_lms_notifications', 'title = ?', array('Batch Atomic Test')));
            $this->assertSame(0, $notif->unreadCount($u1));
            $this->assertSame(0, $notif->unreadCount($u2));
            $this->assertSame(0, $notif->unreadCount($u3));
        } finally {
            $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_fail_notif_chunk2');
        }
    }

    public function testMarkReadRejectsInvalidAndForeignNotifications()
    {
        $users = new UserService($this->db);
        $owner = $users->createUser('notif_owner_1', 'pass123', 'student');
        $other = $users->createUser('notif_other_1', 'pass123', 'student');

        $notif = new NotificationService($this->db);
        $nid = $notif->notify($owner, 'system', 'Của owner');
        $this->assertNotNull($nid);

        // ID không hợp lệ hoặc không tồn tại -> false
        $this->assertFalse($notif->markRead(0, $owner));
        $this->assertFalse($notif->markRead(-10, $owner));
        $this->assertFalse($notif->markRead(999999, $owner));

        // User khác cố gắng đánh dấu thông báo của owner -> false & thông báo vẫn chưa đọc
        $this->assertFalse($notif->markRead($nid, $other));
        $this->assertSame(1, $notif->unreadCount($owner));

        // Đúng owner -> true & unread về 0
        $this->assertTrue($notif->markRead($nid, $owner));
        $this->assertSame(0, $notif->unreadCount($owner));

        // markAllRead với user không hợp lệ -> false
        $this->assertFalse($notif->markAllRead(0));
        $this->assertFalse($notif->markAllRead(-1));
    }

    public function testNotifPageMarkReadHttpStatusAndOwnership()
    {
        $users = new UserService($this->db);
        $owner = $users->createUser('notif_http_owner', 'pass123', 'student');
        $other = $users->createUser('notif_http_other', 'pass123', 'student');

        $notif = new NotificationService($this->db);
        $nid = $notif->notify($owner, 'system', 'Thông báo HTTP test');
        $this->assertNotNull($nid);

        // 1. id = 0 -> HTTP 400 + ok = false
        $res400 = $this->dispatchNotifPage($owner, 'mark_read', array('id' => 0));
        $this->assertSame(400, $res400['status']);
        $this->assertFalse($res400['json']['ok']);

        // 2. Notification của user khác -> HTTP 404 + ok = false
        $res404Foreign = $this->dispatchNotifPage($other, 'mark_read', array('id' => $nid));
        $this->assertSame(404, $res404Foreign['status']);
        $this->assertFalse($res404Foreign['json']['ok']);
        $this->assertSame(1, $notif->unreadCount($owner));

        // 3. Notification không tồn tại -> HTTP 404 + ok = false
        $res404Missing = $this->dispatchNotifPage($owner, 'mark_read', array('id' => 999999));
        $this->assertSame(404, $res404Missing['status']);
        $this->assertFalse($res404Missing['json']['ok']);

        // 4. Đúng chủ sở hữu -> HTTP 200 + ok = true + unread = 0
        $res200 = $this->dispatchNotifPage($owner, 'mark_read', array('id' => $nid));
        $this->assertSame(200, $res200['status']);
        $this->assertTrue($res200['json']['ok']);
        $this->assertSame(0, (int) $res200['json']['unread']);

        // 5. mark_all_read -> HTTP 200 + ok = true + unread = 0
        $notif->notify($owner, 'system', 'Thông báo HTTP test 2');
        $resAll = $this->dispatchNotifPage($owner, 'mark_all_read', array());
        $this->assertSame(200, $resAll['status']);
        $this->assertTrue($resAll['json']['ok']);
        $this->assertSame(0, (int) $resAll['json']['unread']);
        $this->assertSame(0, $notif->unreadCount($owner));
    }

    private function dispatchNotifPage($userId, $action, array $postData)
    {
        $root = dirname(__DIR__, 2);
        $dbName = getenv('LMS_TEST_DB') ?: 'phuongnamv_db_lms_test';
        $payload = json_encode(array(
            'root'    => $root,
            'db_name' => $dbName,
            'user_id' => (int) $userId,
            'action'  => (string) $action,
            'post'    => $postData,
        ));
        $runner = <<<'PHP'
<?php
$cfg = json_decode(stream_get_contents(STDIN), true);
putenv('LMS_DB_NAME=' . $cfg['db_name']);
define('_LMS_PORTAL', 'student');
define('_source', $cfg['root'] . '/lms/app/student/sources/');
require_once $cfg['root'] . '/lms/lib/lms_bootstrap.php';
lms_session_ensure();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION['lms_user'] = array('id' => (int) $cfg['user_id'], 'role' => 'student', 'username' => 'test');
$_SESSION['lms_csrf'] = 'test_csrf_token_123';
$_POST = array_merge($cfg['post'], array('csrf_token' => 'test_csrf_token_123'));
$a = $cfg['action'];
register_shutdown_function(function () {
    $code = http_response_code();
    echo "\n__HTTP_CODE__=" . ($code === false ? 200 : (int) $code);
});
require $cfg['root'] . '/lms/lib/lms_notif_page.php';
PHP;

        $tmpScript = tempnam(sys_get_temp_dir(), 'lmsnotifhttp');
        file_put_contents($tmpScript, $runner);
        try {
            $proc = proc_open(
                escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmpScript),
                array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
                $pipes
            );
            $this->assertIsResource($proc);
            fwrite($pipes[0], $payload);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);

            $status = 200;
            if (preg_match('/__HTTP_CODE__=(\d+)/', $stdout, $m)) {
                $status = (int) $m[1];
                $stdout = trim(preg_replace('/__HTTP_CODE__=\d+/', '', $stdout));
            }
            $json = json_decode(trim($stdout), true);
            $this->assertIsArray($json, 'Output không phải JSON hợp lệ: ' . $stdout . ' | stderr: ' . $stderr);
            return array('status' => $status, 'json' => $json);
        } finally {
            @unlink($tmpScript);
        }
    }
}
