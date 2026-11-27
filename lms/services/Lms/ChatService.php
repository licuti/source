<?php
/**
 * ChatService — Nghiệp vụ hệ thống Chat nội bộ (#lms-chat-fab) cho 3 portal.
 *
 * Tuân thủ Tai-lieu-phan-tich-Chat-MasterStudy.md:
 *  - Ma trận phân quyền (§4): GV <-> HV cùng lớp đang học; HV/GV <-> Ban Giáo vụ (support).
 *    Không có trạng thái khóa hội thoại hay nhãn đặc biệt.
 *  - Phòng idempotent qua room_key UNIQUE (direct:{min}:{max} | support:{user_id}).
 *  - Chống gửi trùng bằng (sender_id, client_msg_id) UNIQUE.
 *  - Đếm chưa đọc qua con trỏ last_read_message_id / staff_last_read_id.
 *  - Giới hạn tốc độ gửi (tối đa 20 tin / 10 giây / người), tối đa 2000 ký tự.
 *  - Tệp đính kèm qua lms_save_files() với whitelist tường minh (JPG/PNG/WEBP/PDF/DOCX/XLSX <= 10MB).
 *
 * PHP 7.3 compatible.
 */

namespace Lms;

class ChatService extends LmsService
{
    const MAX_BODY_LENGTH       = 2000;
    const RATE_LIMIT_WINDOW_SEC = 10;
    const RATE_LIMIT_MAX_MSGS   = 20;
    const MAX_FILES_PER_MSG     = 4;
    const MAX_FILE_SIZE_BYTES   = 10485760; // 10MB

    /** @var array Đuôi file cho phép đính kèm trong chat */
    public static $allowedExtensions = array('jpg', 'jpeg', 'png', 'webp', 'pdf', 'docx', 'xlsx');

    /** @var array Đuôi file được phân loại là hình ảnh */
    public static $imageExtensions = array('jpg', 'jpeg', 'png', 'webp');

    /**
     * Lấy thông tin người dùng kèm tên hiển thị và avatar từ bảng hồ sơ.
     *
     * @param int $userId
     * @return array
     */
    public function getUserProfile($userId)
    {
        $userId = (int) $userId;
        if ($userId <= 0) {
            return array();
        }

        $row = $this->db->safeFetchOne(
            'SELECT u.id, u.username, u.role, u.status,'
            . ' COALESCE(a.full_name, t.full_name, s.full_name, u.username) AS full_name,'
            . ' COALESCE(tp.avatar, s.avatar, \'\') AS avatar,'
            . ' t.teacher_code, s.student_code, s.grade'
            . ' FROM db_lms_users u'
            . ' LEFT JOIN db_lms_admins a ON a.user_id = u.id AND u.role = \'admin\''
            . ' LEFT JOIN db_lms_teachers t ON t.user_id = u.id AND u.role = \'teacher\''
            . ' LEFT JOIN db_lms_teacher_profiles tp ON tp.teacher_id = u.id AND u.role = \'teacher\''
            . ' LEFT JOIN db_lms_students s ON s.user_id = u.id AND u.role = \'student\''
            . ' WHERE u.id = ? LIMIT 1',
            array($userId)
        );

        if (empty($row)) {
            return array();
        }

        return array(
            'id'           => (int) $row['id'],
            'username'     => (string) $row['username'],
            'role'         => (string) $row['role'],
            'status'       => (string) $row['status'],
            'full_name'    => trim((string) $row['full_name']) !== '' ? (string) $row['full_name'] : (string) $row['username'],
            'avatar'       => (string) $row['avatar'],
            'teacher_code' => isset($row['teacher_code']) ? (string) $row['teacher_code'] : '',
            'student_code' => isset($row['student_code']) ? (string) $row['student_code'] : '',
            'grade'        => isset($row['grade']) ? (string) $row['grade'] : '',
        );
    }

    /**
     * Kiểm tra 2 người dùng có được phép nhắn tin 1-1 với nhau không (theo mục 4).
     *
     * @param int $userAId
     * @param int $userBId
     * @return array array('allowed' => bool, 'reason' => string, 'class_id' => int|null, 'subtitle' => string)
     */
    public function canChat($userAId, $userBId)
    {
        $userAId = (int) $userAId;
        $userBId = (int) $userBId;

        if ($userAId <= 0 || $userBId <= 0 || $userAId === $userBId) {
            return array(
                'allowed'  => false,
                'reason'   => 'Đối tượng trò chuyện không hợp lệ.',
                'class_id' => null,
                'subtitle' => '',
            );
        }

        $userA = $this->getUserProfile($userAId);
        $userB = $this->getUserProfile($userBId);

        if (empty($userA) || empty($userB)) {
            return array(
                'allowed'  => false,
                'reason'   => 'Người dùng không tồn tại.',
                'class_id' => null,
                'subtitle' => '',
            );
        }

        if ($userA['status'] !== 'active' || $userB['status'] !== 'active') {
            return array(
                'allowed'  => false,
                'reason'   => 'Bạn không thể nhắn tin cho người này.',
                'class_id' => null,
                'subtitle' => '',
            );
        }

        $roleA = $userA['role'];
        $roleB = $userB['role'];

        // Cùng vai trò: cấm HV-HV, GV-GV, Admin-Admin
        if ($roleA === $roleB) {
            return array(
                'allowed'  => false,
                'reason'   => 'Bạn không thể nhắn tin cho người này.',
                'class_id' => null,
                'subtitle' => '',
            );
        }

        // Một trong hai là Admin -> kênh hỗ trợ Ban Giáo vụ
        if ($roleA === 'admin' || $roleB === 'admin') {
            $nonAdmin = $roleA === 'admin' ? $userB : $userA;
            $sub = $nonAdmin['role'] === 'teacher'
                ? ('Giáo viên' . ($nonAdmin['teacher_code'] !== '' ? ' · ' . $nonAdmin['teacher_code'] : ''))
                : ('Học viên' . ($nonAdmin['student_code'] !== '' ? ' · ' . $nonAdmin['student_code'] : ''));
            return array(
                'allowed'  => true,
                'reason'   => '',
                'class_id' => null,
                'subtitle' => $sub,
            );
        }

        // Giữa Giáo viên và Học viên: bắt buộc có ít nhất 1 lớp học chung đang hoạt động
        $teacherId = $roleA === 'teacher' ? $userAId : $userBId;
        $studentId = $roleA === 'student' ? $userAId : $userBId;

        $sharedClass = $this->findActiveSharedClass($teacherId, $studentId);
        if (empty($sharedClass)) {
            return array(
                'allowed'  => false,
                'reason'   => 'Bạn không thể nhắn tin cho người này.',
                'class_id' => null,
                'subtitle' => '',
            );
        }

        $classLabel = trim((string) $sharedClass['name']) !== ''
            ? (string) $sharedClass['name']
            : (string) $sharedClass['class_code'];

        return array(
            'allowed'  => true,
            'reason'   => '',
            'class_id' => (int) $sharedClass['id'],
            'subtitle' => 'Lớp ' . $classLabel,
        );
    }

    /**
     * Tìm lớp học chung đang hoạt động gần nhất giữa Giáo viên và Học viên.
     *
     * Điều kiện:
     *  - classes.deleted_at IS NULL
     *  - classes.status IN ('arranging', 'active', 'paused')
     *  - class_students.status = 'active'
     *  - classes.teacher_id = $teacherId (hoặc cycle active của lớp có teacher_id = $teacherId)
     *
     * @param int $teacherId
     * @param int $studentId
     * @return array
     */
    public function findActiveSharedClass($teacherId, $studentId)
    {
        $teacherId = (int) $teacherId;
        $studentId = (int) $studentId;
        if ($teacherId <= 0 || $studentId <= 0) {
            return array();
        }

        return $this->db->safeFetchOne(
            'SELECT c.id, c.class_code, c.name, c.status'
            . ' FROM db_lms_classes c'
            . ' JOIN db_lms_class_students cs ON cs.class_id = c.id'
            . ' WHERE c.deleted_at IS NULL'
            . '   AND c.status IN (\'arranging\', \'active\', \'paused\')'
            . '   AND cs.student_id = ?'
            . '   AND cs.status = \'active\''
            . '   AND c.teacher_id = ?'
            . ' ORDER BY FIELD(c.status, \'active\', \'arranging\', \'paused\'), c.id DESC'
            . ' LIMIT 1',
            array($studentId, $teacherId)
        );
    }

    /**
     * Mở hoặc tạo phòng chat 1-1 (direct) giữa 2 người dùng (GV <-> HV).
     * Nếu 1 trong 2 là Admin thì tự động định tuyến về phòng support của người kia.
     *
     * @param int $meId
     * @param int $targetUserId
     * @return array|null Thông tin phòng hoặc null nếu không đủ quyền
     */
    public function openDirect($meId, $targetUserId)
    {
        $this->clearErrors();
        $meId         = (int) $meId;
        $targetUserId = (int) $targetUserId;

        $perm = $this->canChat($meId, $targetUserId);
        if (empty($perm['allowed'])) {
            $this->addError('permission', $perm['reason'] !== '' ? $perm['reason'] : 'Bạn không thể nhắn tin cho người này.');
            return null;
        }

        $me     = $this->getUserProfile($meId);
        $target = $this->getUserProfile($targetUserId);

        // Nếu 1 trong 2 là admin -> dùng phòng support của user thường
        if ($me['role'] === 'admin') {
            return $this->openSupport($targetUserId);
        }
        if ($target['role'] === 'admin') {
            return $this->openSupport($meId);
        }

        $minId   = min($meId, $targetUserId);
        $maxId   = max($meId, $targetUserId);
        $roomKey = 'direct:' . $minId . ':' . $maxId;
        $classId = !empty($perm['class_id']) ? (int) $perm['class_id'] : null;

        return $this->ensureRoomRecord('direct', $roomKey, array($minId, $maxId), $classId);
    }

    /**
     * Mở hoặc tạo phòng hỗ trợ "Ban Giáo vụ" cho 1 người dùng (HV hoặc GV).
     *
     * @param int $userId ID của học viên hoặc giáo viên
     * @return array|null
     */
    public function openSupport($userId)
    {
        $this->clearErrors();
        $userId = (int) $userId;
        if ($userId <= 0) {
            $this->addError('user', 'Người dùng không hợp lệ.');
            return null;
        }

        $profile = $this->getUserProfile($userId);
        if (empty($profile) || $profile['status'] !== 'active' || $profile['role'] === 'admin') {
            $this->addError('user', 'Không thể mở kênh hỗ trợ cho tài khoản này.');
            return null;
        }

        $roomKey = 'support:' . $userId;
        return $this->ensureRoomRecord('support', $roomKey, array($userId), null);
    }

    /**
     * Tạo phòng + thành viên idempotent, chống race condition bằng INSERT IGNORE + SELECT lại.
     *
     * @param string   $roomType
     * @param string   $roomKey
     * @param int[]    $participantIds
     * @param int|null $classId
     * @return array|null
     */
    protected function ensureRoomRecord($roomType, $roomKey, array $participantIds, $classId = null)
    {
        $now = $this->now();
        $this->db->safeExec(
            'INSERT IGNORE INTO db_lms_chat_rooms (room_type, room_key, class_id, created_at, updated_at)'
            . ' VALUES (?, ?, ?, ?, ?)',
            array((string) $roomType, (string) $roomKey, $classId, $now, $now)
        );

        $room = $this->db->safeFetchOne(
            'SELECT * FROM db_lms_chat_rooms WHERE room_key = ? LIMIT 1',
            array((string) $roomKey)
        );
        if (empty($room)) {
            $this->addError('room', 'Không khởi tạo được phòng trò chuyện.');
            return null;
        }

        $roomId = (int) $room['id'];
        if ($classId !== null && (int) $room['class_id'] !== (int) $classId) {
            $this->db->update('db_lms_chat_rooms', array('class_id' => (int) $classId), 'id = ?', array($roomId));
            $room['class_id'] = (int) $classId;
        }

        foreach ($participantIds as $uid) {
            $uid = (int) $uid;
            if ($uid > 0) {
                $this->db->safeExec(
                    'INSERT IGNORE INTO db_lms_chat_participants (room_id, user_id, created_at, updated_at)'
                    . ' VALUES (?, ?, ?, ?)',
                    array($roomId, $uid, $now, $now)
                );
            }
        }

        return $room;
    }

    /**
     * Đồng bộ danh bạ mặc định cho người dùng hiện tại:
     *  - Học viên / Giáo viên: đảm bảo có phòng "Ban Giáo vụ" + các phòng direct với GV/HV cùng lớp đang học.
     *  - Admin: không tự sinh hàng loạt, chỉ mở khi cần hoặc khi có tin nhắn.
     *
     * @param array $me Hồ sơ từ getUserProfile()
     * @return void
     */
    protected function syncDefaultContacts(array $me)
    {
        $meId = (int) $me['id'];
        $role = (string) $me['role'];
        if ($meId <= 0 || $me['status'] !== 'active') {
            return;
        }

        if ($role === 'student') {
            $this->ensureRoomRecord('support', 'support:' . $meId, array($meId), null);
            $rows = $this->db->safeFetch(
                'SELECT c.teacher_id, MAX(c.id) AS class_id'
                . ' FROM db_lms_classes c'
                . ' JOIN db_lms_class_students cs ON cs.class_id = c.id'
                . ' JOIN db_lms_users tu ON tu.id = c.teacher_id AND tu.status = \'active\''
                . ' WHERE c.deleted_at IS NULL'
                . '   AND c.status IN (\'arranging\', \'active\', \'paused\')'
                . '   AND cs.student_id = ?'
                . '   AND cs.status = \'active\''
                . ' GROUP BY c.teacher_id',
                array($meId)
            );
            foreach ($rows as $r) {
                $tid = (int) $r['teacher_id'];
                if ($tid > 0 && $tid !== $meId) {
                    $key = 'direct:' . min($meId, $tid) . ':' . max($meId, $tid);
                    $this->ensureRoomRecord('direct', $key, array(min($meId, $tid), max($meId, $tid)), (int) $r['class_id']);
                }
            }
        } elseif ($role === 'teacher') {
            $this->ensureRoomRecord('support', 'support:' . $meId, array($meId), null);
            $rows = $this->db->safeFetch(
                'SELECT cs.student_id, MAX(c.id) AS class_id'
                . ' FROM db_lms_classes c'
                . ' JOIN db_lms_class_students cs ON cs.class_id = c.id'
                . ' JOIN db_lms_users su ON su.id = cs.student_id AND su.status = \'active\''
                . ' WHERE c.deleted_at IS NULL'
                . '   AND c.status IN (\'arranging\', \'active\', \'paused\')'
                . '   AND c.teacher_id = ?'
                . '   AND cs.status = \'active\''
                . ' GROUP BY cs.student_id',
                array($meId)
            );
            foreach ($rows as $r) {
                $sid = (int) $r['student_id'];
                if ($sid > 0 && $sid !== $meId) {
                    $key = 'direct:' . min($meId, $sid) . ':' . max($meId, $sid);
                    $this->ensureRoomRecord('direct', $key, array(min($meId, $sid), max($meId, $sid)), (int) $r['class_id']);
                }
            }
        }
    }

    /**
     * Kiểm tra người dùng có quyền xem phòng không.
     *
     * @param int|array $roomOrId
     * @param int       $userId
     * @return array|null Trả về dòng room kèm thông tin bổ sung nếu có quyền, null nếu không
     */
    public function getAccessibleRoom($roomOrId, $userId)
    {
        $userId = (int) $userId;
        if ($userId <= 0) {
            return null;
        }
        $me = $this->getUserProfile($userId);
        if (empty($me) || $me['status'] !== 'active') {
            return null;
        }

        $room = is_array($roomOrId)
            ? $roomOrId
            : $this->db->safeFetchOne('SELECT * FROM db_lms_chat_rooms WHERE id = ? LIMIT 1', array((int) $roomOrId));
        if (empty($room)) {
            return null;
        }

        $roomId   = (int) $room['id'];
        $roomType = (string) $room['room_type'];

        if ($roomType === 'support') {
            if ($me['role'] === 'admin') {
                return $room;
            }
            $part = $this->db->safeFetchOne(
                'SELECT * FROM db_lms_chat_participants WHERE room_id = ? AND user_id = ? LIMIT 1',
                array($roomId, $userId)
            );
            return !empty($part) ? $room : null;
        }

        $part = $this->db->safeFetchOne(
            'SELECT * FROM db_lms_chat_participants WHERE room_id = ? AND user_id = ? LIMIT 1',
            array($roomId, $userId)
        );
        return !empty($part) ? $room : null;
    }

    /**
     * Đếm số tin nhắn chưa đọc trong 1 phòng đối với $me (giới hạn đếm tối đa 100).
     *
     * @param array $room
     * @param array $me
     * @param int   $participantLastReadId
     * @return int
     */
    protected function countUnreadInRoom(array $room, array $me, $participantLastReadId = 0)
    {
        $roomId   = (int) $room['id'];
        $roomType = (string) $room['room_type'];
        $meId     = (int) $me['id'];

        if ($roomType === 'support' && $me['role'] === 'admin') {
            $cursor = isset($room['staff_last_read_id']) ? (int) $room['staff_last_read_id'] : 0;
            // Với Ban Giáo vụ: chỉ đếm tin do người dùng (không phải admin) gửi sau staff_last_read_id
            $rows = $this->db->safeFetch(
                'SELECT m.id FROM db_lms_chat_messages m'
                . ' JOIN db_lms_users u ON u.id = m.sender_id'
                . ' WHERE m.room_id = ? AND m.id > ? AND m.deleted_at IS NULL AND u.role != \'admin\''
                . ' LIMIT 100',
                array($roomId, $cursor)
            );
            return count($rows);
        }

        $cursor = (int) $participantLastReadId;
        $rows = $this->db->safeFetch(
            'SELECT m.id FROM db_lms_chat_messages m'
            . ' WHERE m.room_id = ? AND m.id > ? AND m.deleted_at IS NULL AND m.sender_id != ?'
            . ' LIMIT 100',
            array($roomId, $cursor, $meId)
        );
        return count($rows);
    }

    /**
     * Tổng hợp số hội thoại chưa đọc và tổng số tin chưa đọc (cho badge nút nổi #lms-chat-fab).
     *
     * @param int $userId
     * @return array array('unread_rooms' => int, 'unread_messages' => int)
     */
    public function unreadSummary($userId)
    {
        $userId = (int) $userId;
        $me = $this->getUserProfile($userId);
        if (empty($me) || $me['status'] !== 'active') {
            return array('unread_rooms' => 0, 'unread_messages' => 0);
        }

        if ($me['role'] === 'admin') {
            $rooms = $this->db->safeFetch(
                'SELECT r.id, r.room_type, r.staff_last_read_id, r.last_message_id'
                . ' FROM db_lms_chat_rooms r'
                . ' WHERE r.room_type = \'support\' AND r.last_message_id IS NOT NULL'
                . '   AND r.last_message_id > COALESCE(r.staff_last_read_id, 0)'
            );
            $unreadRooms = 0;
            $unreadMsgs  = 0;
            foreach ($rooms as $r) {
                $c = $this->countUnreadInRoom($r, $me, 0);
                if ($c > 0) {
                    $unreadRooms++;
                    $unreadMsgs += $c;
                }
            }
            return array('unread_rooms' => $unreadRooms, 'unread_messages' => $unreadMsgs);
        }

        $rows = $this->db->safeFetch(
            'SELECT r.id, r.room_type, p.last_read_message_id'
            . ' FROM db_lms_chat_participants p'
            . ' JOIN db_lms_chat_rooms r ON r.id = p.room_id'
            . ' WHERE p.user_id = ? AND r.last_message_id IS NOT NULL'
            . '   AND r.last_message_id > COALESCE(p.last_read_message_id, 0)',
            array($userId)
        );

        $unreadRooms = 0;
        $unreadMsgs  = 0;
        foreach ($rows as $r) {
            $c = $this->countUnreadInRoom($r, $me, (int) $r['last_read_message_id']);
            if ($c > 0) {
                $unreadRooms++;
                $unreadMsgs += $c;
            }
        }

        return array('unread_rooms' => $unreadRooms, 'unread_messages' => $unreadMsgs);
    }

    /**
     * Danh sách phòng hội thoại của người dùng, hỗ trợ tìm kiếm theo tên và lọc all|unread.
     *
     * @param int    $userId
     * @param string $filter 'all' | 'unread'
     * @param string $q      Từ khóa tìm theo tên
     * @return array
     */
    public function listRooms($userId, $filter = 'all', $q = '')
    {
        $userId = (int) $userId;
        $filter = $filter === 'unread' ? 'unread' : 'all';
        $q      = trim((string) $q);

        $me = $this->getUserProfile($userId);
        if (empty($me) || $me['status'] !== 'active') {
            return array();
        }

        $this->syncDefaultContacts($me);

        // Nếu Admin tìm kiếm theo tên học viên / giáo viên chưa có phòng support -> tạo sẵn để hiển thị
        if ($me['role'] === 'admin' && $q !== '') {
            $like = '%' . $q . '%';
            $matchedUsers = $this->db->safeFetch(
                'SELECT u.id FROM db_lms_users u'
                . ' LEFT JOIN db_lms_teachers t ON t.user_id = u.id'
                . ' LEFT JOIN db_lms_students s ON s.user_id = u.id'
                . ' WHERE u.status = \'active\' AND u.role IN (\'teacher\', \'student\')'
                . '   AND (u.username LIKE ? OR t.full_name LIKE ? OR s.full_name LIKE ? OR t.teacher_code LIKE ? OR s.student_code LIKE ?)'
                . ' LIMIT 15',
                array($like, $like, $like, $like, $like)
            );
            foreach ($matchedUsers as $mu) {
                $uid = (int) $mu['id'];
                $this->ensureRoomRecord('support', 'support:' . $uid, array($uid), null);
            }
        }

        if ($me['role'] === 'admin') {
            $rawRooms = $this->db->safeFetch(
                'SELECT r.*, p.user_id AS peer_user_id, 0 AS my_last_read_id,'
                . ' m.body AS last_body, m.message_type AS last_msg_type, m.sender_id AS last_sender_id, m.created_at AS last_msg_created_at,'
                . ' c.class_code, c.name AS class_name'
                . ' FROM db_lms_chat_rooms r'
                . ' JOIN db_lms_chat_participants p ON p.room_id = r.id'
                . ' LEFT JOIN db_lms_chat_messages m ON m.id = r.last_message_id'
                . ' LEFT JOIN db_lms_classes c ON c.id = r.class_id'
                . ' WHERE r.room_type = \'support\''
                . ' ORDER BY COALESCE(r.last_message_at, r.created_at) DESC, r.id DESC'
            );
        } else {
            $rawRooms = $this->db->safeFetch(
                'SELECT r.*, p.last_read_message_id AS my_last_read_id,'
                . ' peer_p.user_id AS peer_user_id,'
                . ' m.body AS last_body, m.message_type AS last_msg_type, m.sender_id AS last_sender_id, m.created_at AS last_msg_created_at,'
                . ' c.class_code, c.name AS class_name'
                . ' FROM db_lms_chat_participants p'
                . ' JOIN db_lms_chat_rooms r ON r.id = p.room_id'
                . ' LEFT JOIN db_lms_chat_participants peer_p ON peer_p.room_id = r.id AND peer_p.user_id != p.user_id'
                . ' LEFT JOIN db_lms_chat_messages m ON m.id = r.last_message_id'
                . ' LEFT JOIN db_lms_classes c ON c.id = r.class_id'
                . ' WHERE p.user_id = ?'
                . ' ORDER BY CASE WHEN r.room_type = \'support\' AND r.last_message_at IS NULL THEN 0 ELSE 1 END,'
                . '          COALESCE(r.last_message_at, r.created_at) DESC, r.id DESC',
                array($userId)
            );
        }

        // Batch load hồ sơ các peer_user_id để tránh N+1
        $peerIds = array();
        foreach ($rawRooms as $row) {
            if (!empty($row['peer_user_id'])) {
                $pid = (int) $row['peer_user_id'];
                $peerIds[$pid] = $pid;
            }
        }
        $peerMap = $this->getUsersProfileMap(array_values($peerIds));

        $result = array();
        $qLower = mb_strtolower($q, 'UTF-8');

        foreach ($rawRooms as $row) {
            $formatted = $this->formatRoomRow($row, $me, $peerMap);
            if ($formatted === null) {
                continue;
            }

            if ($filter === 'unread' && (int) $formatted['unread_count'] <= 0) {
                continue;
            }

            if ($qLower !== '') {
                $haystack = mb_strtolower(
                    $formatted['title'] . ' ' . $formatted['subtitle'] . ' ' . $formatted['peer_code'],
                    'UTF-8'
                );
                if (mb_strpos($haystack, $qLower, 0, 'UTF-8') === false) {
                    continue;
                }
            }

            $result[] = $formatted;
        }

        return $result;
    }

    /**
     * Tải hồ sơ nhiều người dùng trong 1 câu truy vấn.
     *
     * @param int[] $userIds
     * @return array Map user_id => profile
     */
    protected function getUsersProfileMap(array $userIds)
    {
        if (empty($userIds)) {
            return array();
        }
        $placeholders = implode(', ', array_fill(0, count($userIds), '?'));
        $rows = $this->db->safeFetch(
            'SELECT u.id, u.username, u.role, u.status,'
            . ' COALESCE(a.full_name, t.full_name, s.full_name, u.username) AS full_name,'
            . ' COALESCE(tp.avatar, s.avatar, \'\') AS avatar,'
            . ' t.teacher_code, s.student_code, s.grade'
            . ' FROM db_lms_users u'
            . ' LEFT JOIN db_lms_admins a ON a.user_id = u.id AND u.role = \'admin\''
            . ' LEFT JOIN db_lms_teachers t ON t.user_id = u.id AND u.role = \'teacher\''
            . ' LEFT JOIN db_lms_teacher_profiles tp ON tp.teacher_id = u.id AND u.role = \'teacher\''
            . ' LEFT JOIN db_lms_students s ON s.user_id = u.id AND u.role = \'student\''
            . ' WHERE u.id IN (' . $placeholders . ')',
            array_values($userIds)
        );
        $map = array();
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $map[$id] = array(
                'id'           => $id,
                'username'     => (string) $row['username'],
                'role'         => (string) $row['role'],
                'status'       => (string) $row['status'],
                'full_name'    => trim((string) $row['full_name']) !== '' ? (string) $row['full_name'] : (string) $row['username'],
                'avatar'       => (string) $row['avatar'],
                'teacher_code' => isset($row['teacher_code']) ? (string) $row['teacher_code'] : '',
                'student_code' => isset($row['student_code']) ? (string) $row['student_code'] : '',
                'grade'        => isset($row['grade']) ? (string) $row['grade'] : '',
            );
        }
        return $map;
    }

    /**
     * Định dạng thông tin phòng trả về cho Frontend.
     *
     * @param array $row
     * @param array $me
     * @param array $peerMap
     * @return array|null
     */
    protected function formatRoomRow(array $row, array $me, array $peerMap)
    {
        $roomId   = (int) $row['id'];
        $roomType = (string) $row['room_type'];
        $peerId   = !empty($row['peer_user_id']) ? (int) $row['peer_user_id'] : 0;

        $title      = 'Ban Giáo vụ';
        $subtitle   = 'Hỗ trợ học vụ MasterStudy';
        $avatarText = 'GV';
        $avatarUrl  = '';
        $peerCode   = '';
        $peerRole   = 'admin';

        if ($roomType === 'support') {
            if ($me['role'] === 'admin') {
                if (!isset($peerMap[$peerId])) {
                    return null;
                }
                $peer       = $peerMap[$peerId];
                $title      = $peer['full_name'];
                $peerRole   = $peer['role'];
                $peerCode   = $peer['role'] === 'teacher' ? $peer['teacher_code'] : $peer['student_code'];
                $subtitle   = ($peer['role'] === 'teacher' ? 'Giáo viên' : 'Học viên')
                    . ($peerCode !== '' ? ' · ' . $peerCode : '');
                $avatarText = function_exists('lms_avatar_text') ? lms_avatar_text($title) : mb_substr($title, 0, 1, 'UTF-8');
                $avatarUrl  = $peer['avatar'];
            } else {
                $title      = 'Ban Giáo vụ';
                $subtitle   = 'Kênh hỗ trợ trực tuyến';
                $avatarText = 'AD';
                $peerRole   = 'admin';
            }
        } else {
            if (!isset($peerMap[$peerId])) {
                return null;
            }
            $peer       = $peerMap[$peerId];
            $title      = $peer['full_name'];
            $peerRole   = $peer['role'];
            $peerCode   = $peer['role'] === 'teacher' ? $peer['teacher_code'] : $peer['student_code'];
            $classLabel = !empty($row['class_name']) ? (string) $row['class_name'] : (string) $row['class_code'];
            if ($classLabel !== '') {
                $subtitle = 'Lớp ' . $classLabel;
            } else {
                $subtitle = ($peer['role'] === 'teacher' ? 'Giáo viên' : 'Học viên')
                    . ($peerCode !== '' ? ' · ' . $peerCode : '');
            }
            $avatarText = function_exists('lms_avatar_text') ? lms_avatar_text($title) : mb_substr($title, 0, 1, 'UTF-8');
            $avatarUrl  = $peer['avatar'];
        }

        // Đoạn trích tin nhắn cuối
        $snippet = 'Bắt đầu cuộc trò chuyện...';
        if (!empty($row['last_message_id'])) {
            $msgType = isset($row['last_msg_type']) ? (string) $row['last_msg_type'] : 'text';
            $rawBody = trim((string) (isset($row['last_body']) ? $row['last_body'] : ''));
            if ($msgType === 'image') {
                $snippet = $rawBody !== '' ? '[Hình ảnh] ' . $rawBody : '[Hình ảnh]';
            } elseif ($msgType === 'file') {
                $snippet = $rawBody !== '' ? '[Tệp đính kèm] ' . $rawBody : '[Tệp đính kèm]';
            } elseif ($rawBody !== '') {
                $snippet = $rawBody;
            }
            if (mb_strlen($snippet, 'UTF-8') > 45) {
                $snippet = mb_substr($snippet, 0, 45, 'UTF-8') . '...';
            }
        }

        $unread = 0;
        if (!empty($row['last_message_id'])) {
            $myLastRead = isset($row['my_last_read_id']) ? (int) $row['my_last_read_id'] : 0;
            if ($roomType === 'support' && $me['role'] === 'admin') {
                $staffRead = isset($row['staff_last_read_id']) ? (int) $row['staff_last_read_id'] : 0;
                if ((int) $row['last_message_id'] > $staffRead) {
                    $unread = $this->countUnreadInRoom($row, $me, 0);
                }
            } elseif ((int) $row['last_message_id'] > $myLastRead) {
                $unread = $this->countUnreadInRoom($row, $me, $myLastRead);
            }
        }

        $lastAt = !empty($row['last_message_at']) ? (string) $row['last_message_at'] : '';

        return array(
            'id'              => $roomId,
            'room_type'       => $roomType,
            'peer_user_id'    => $peerId,
            'peer_role'       => $peerRole,
            'peer_code'       => $peerCode,
            'title'           => $title,
            'subtitle'        => $subtitle,
            'avatar_text'     => $avatarText,
            'avatar_url'      => $avatarUrl,
            'snippet'         => $snippet,
            'unread_count'    => $unread,
            'last_message_id' => !empty($row['last_message_id']) ? (int) $row['last_message_id'] : 0,
            'last_message_at' => $lastAt,
            'time_label'      => $this->formatRoomTimeLabel($lastAt),
        );
    }

    /**
     * Định dạng nhãn thời gian ngắn gọn cho cột trái (HH:mm nếu trong ngày, dd/mm nếu khác ngày).
     *
     * @param string $datetime
     * @return string
     */
    protected function formatRoomTimeLabel($datetime)
    {
        $datetime = trim((string) $datetime);
        if ($datetime === '') {
            return '';
        }
        $ts = strtotime($datetime);
        if ($ts === false) {
            return '';
        }
        if (date('Y-m-d', $ts) === date('Y-m-d')) {
            return date('H:i', $ts);
        }
        return date('d/m', $ts);
    }

    /**
     * Lấy lịch sử tin nhắn trong 1 phòng (phân trang theo before_id khi cuộn lên).
     *
     * @param int $roomId
     * @param int $userId
     * @param int $beforeId Lấy các tin có id < $beforeId (0 = lấy tin mới nhất)
     * @param int $limit
     * @return array|null
     */
    public function listMessages($roomId, $userId, $beforeId = 0, $limit = 30)
    {
        $this->clearErrors();
        $roomId   = (int) $roomId;
        $userId   = (int) $userId;
        $beforeId = (int) $beforeId;
        $limit    = max(1, min(100, (int) $limit));

        $room = $this->getAccessibleRoom($roomId, $userId);
        if ($room === null) {
            $this->addError('permission', 'Bạn không có quyền xem cuộc hội thoại này.');
            return null;
        }

        $me = $this->getUserProfile($userId);

        $params = array($roomId);
        $whereBefore = '';
        if ($beforeId > 0) {
            $whereBefore = ' AND m.id < ?';
            $params[] = $beforeId;
        }

        $rows = $this->db->safeFetch(
            'SELECT m.*, u.role AS sender_role, u.username AS sender_username,'
            . ' COALESCE(a.full_name, t.full_name, s.full_name, u.username) AS sender_name'
            . ' FROM db_lms_chat_messages m'
            . ' JOIN db_lms_users u ON u.id = m.sender_id'
            . ' LEFT JOIN db_lms_admins a ON a.user_id = u.id AND u.role = \'admin\''
            . ' LEFT JOIN db_lms_teachers t ON t.user_id = u.id AND u.role = \'teacher\''
            . ' LEFT JOIN db_lms_students s ON s.user_id = u.id AND u.role = \'student\''
            . ' WHERE m.room_id = ? AND m.deleted_at IS NULL' . $whereBefore
            . ' ORDER BY m.id DESC'
            . ' LIMIT ' . $limit,
            $params
        );

        $rows = array_reverse($rows);
        $messages = array();
        foreach ($rows as $r) {
            $messages[] = $this->formatMessageRow($r, $me, $room);
        }

        // Lấy thông tin hiển thị của phòng
        $peerRow = $this->db->safeFetchOne(
            'SELECT user_id FROM db_lms_chat_participants WHERE room_id = ? AND user_id != ? LIMIT 1',
            array($roomId, $userId)
        );
        if (empty($peerRow) && (string) $room['room_type'] === 'support') {
            $peerRow = $this->db->safeFetchOne(
                'SELECT user_id FROM db_lms_chat_participants WHERE room_id = ? LIMIT 1',
                array($roomId)
            );
        }
        $peerId  = !empty($peerRow['user_id']) ? (int) $peerRow['user_id'] : 0;
        $peerMap = $peerId > 0 ? $this->getUsersProfileMap(array($peerId)) : array();

        $classRow = !empty($room['class_id'])
            ? $this->db->safeFetchOne('SELECT class_code, name FROM db_lms_classes WHERE id = ? LIMIT 1', array((int) $room['class_id']))
            : array();
        $room['peer_user_id'] = $peerId;
        $room['class_code']   = isset($classRow['class_code']) ? $classRow['class_code'] : '';
        $room['class_name']   = isset($classRow['name']) ? $classRow['name'] : '';

        return array(
            'room'     => $this->formatRoomRow($room, $me, $peerMap),
            'messages' => $messages,
            'has_more' => count($messages) === $limit,
        );
    }

    /**
     * Đồng bộ mọi tin nhắn mới có id > $sinceId thuộc các phòng mà $userId có quyền xem.
     * Dùng khi mở trang, sau khi WebSocket reconnect, hoặc khi fallback polling.
     *
     * @param int $userId
     * @param int $sinceId
     * @param int $limit
     * @return array
     */
    public function sync($userId, $sinceId = 0, $limit = 200)
    {
        $userId  = (int) $userId;
        $sinceId = max(0, (int) $sinceId);
        $limit   = max(1, min(200, (int) $limit));

        $me = $this->getUserProfile($userId);
        if (empty($me) || $me['status'] !== 'active') {
            return array('messages' => array(), 'unread_rooms' => 0, 'unread_messages' => 0);
        }

        if ($me['role'] === 'admin') {
            $rows = $this->db->safeFetch(
                'SELECT m.*, r.room_type, u.role AS sender_role, u.username AS sender_username,'
                . ' COALESCE(a.full_name, t.full_name, s.full_name, u.username) AS sender_name'
                . ' FROM db_lms_chat_messages m'
                . ' JOIN db_lms_chat_rooms r ON r.id = m.room_id'
                . ' JOIN db_lms_users u ON u.id = m.sender_id'
                . ' LEFT JOIN db_lms_admins a ON a.user_id = u.id AND u.role = \'admin\''
                . ' LEFT JOIN db_lms_teachers t ON t.user_id = u.id AND u.role = \'teacher\''
                . ' LEFT JOIN db_lms_students s ON s.user_id = u.id AND u.role = \'student\''
                . ' WHERE r.room_type = \'support\' AND m.id > ? AND m.deleted_at IS NULL'
                . ' ORDER BY m.id ASC'
                . ' LIMIT ' . $limit,
                array($sinceId)
            );
        } else {
            $rows = $this->db->safeFetch(
                'SELECT m.*, r.room_type, u.role AS sender_role, u.username AS sender_username,'
                . ' COALESCE(a.full_name, t.full_name, s.full_name, u.username) AS sender_name'
                . ' FROM db_lms_chat_messages m'
                . ' JOIN db_lms_chat_participants p ON p.room_id = m.room_id AND p.user_id = ?'
                . ' JOIN db_lms_chat_rooms r ON r.id = m.room_id'
                . ' JOIN db_lms_users u ON u.id = m.sender_id'
                . ' LEFT JOIN db_lms_admins a ON a.user_id = u.id AND u.role = \'admin\''
                . ' LEFT JOIN db_lms_teachers t ON t.user_id = u.id AND u.role = \'teacher\''
                . ' LEFT JOIN db_lms_students s ON s.user_id = u.id AND u.role = \'student\''
                . ' WHERE m.id > ? AND m.deleted_at IS NULL'
                . ' ORDER BY m.id ASC'
                . ' LIMIT ' . $limit,
                array($userId, $sinceId)
            );
        }

        $messages = array();
        foreach ($rows as $r) {
            $messages[] = $this->formatMessageRow($r, $me, array('id' => (int) $r['room_id'], 'room_type' => (string) $r['room_type']));
        }

        $summary = $this->unreadSummary($userId);

        return array(
            'messages'        => $messages,
            'unread_rooms'    => $summary['unread_rooms'],
            'unread_messages' => $summary['unread_messages'],
        );
    }

    /**
     * Gửi tin nhắn mới trong phòng (kiểm tra quyền mỗi lần gửi, chống trùng client_msg_id,
     * giới hạn tốc độ, lưu tệp đính kèm và đẩy sự kiện WebSocket).
     *
     * @param int        $roomId
     * @param int        $senderId
     * @param string     $body
     * @param array|null $files       Cấu trúc $_FILES['files']
     * @param string     $clientMsgId UUID do client sinh
     * @param array      $opts        Tuỳ chọn: array('cli' => bool) cho PHPUnit test
     * @return array|null
     */
    public function send($roomId, $senderId, $body, $files = null, $clientMsgId = '', array $opts = array())
    {
        $this->clearErrors();
        $roomId      = (int) $roomId;
        $senderId    = (int) $senderId;
        $body        = trim((string) $body);
        $clientMsgId = trim((string) $clientMsgId);

        if ($clientMsgId === '') {
            try {
                $clientMsgId = bin2hex(random_bytes(16));
            } catch (\Throwable $e) {
                error_log('[LMS chat] secure client message ID generation failed: ' . $e->getMessage());
                $this->addError('system', 'Không thể tạo mã tin nhắn an toàn. Vui lòng thử lại.');
                return null;
            }
        } elseif (strlen($clientMsgId) > 64) {
            $clientMsgId = substr($clientMsgId, 0, 64);
        }

        $room = $this->getAccessibleRoom($roomId, $senderId);
        if ($room === null) {
            $this->addError('permission', 'Bạn không thể nhắn tin trong cuộc hội thoại này.');
            return null;
        }

        $me       = $this->getUserProfile($senderId);
        $roomType = (string) $room['room_type'];

        // 1. Kiểm tra nếu client_msg_id đã tồn tại -> trả lại tin cũ ngay (idempotent retry)
        $existing = $this->findMessageByClientId($senderId, $clientMsgId);
        if (!empty($existing) && (int) $existing['room_id'] === $roomId) {
            return $this->formatMessageRow($existing, $me, $room);
        }

        // 2. Kiểm tra quyền gửi tin tại thời điểm gửi (Mục 4 & 12.1)
        $peerIds = array();
        $parts = $this->db->safeFetch(
            'SELECT user_id FROM db_lms_chat_participants WHERE room_id = ?',
            array($roomId)
        );
        foreach ($parts as $p) {
            $uid = (int) $p['user_id'];
            if ($uid !== $senderId) {
                $peerIds[] = $uid;
            }
        }

        if ($roomType === 'direct') {
            $peerId = !empty($peerIds) ? (int) $peerIds[0] : 0;
            $perm = $this->canChat($senderId, $peerId);
            if (empty($perm['allowed'])) {
                $this->addError('permission', $perm['reason'] !== '' ? $perm['reason'] : 'Bạn không thể nhắn tin cho người này.');
                return null;
            }
        } else {
            // Phòng support: kiểm tra chủ phòng vẫn đang active
            $ownerId = $me['role'] === 'admin' ? (!empty($peerIds) ? (int) $peerIds[0] : 0) : $senderId;
            $ownerProfile = $this->getUserProfile($ownerId);
            if (empty($ownerProfile) || $ownerProfile['status'] !== 'active') {
                $this->addError('permission', 'Bạn không thể nhắn tin cho người này.');
                return null;
            }
        }

        // 3. Kiểm tra độ dài nội dung
        if (mb_strlen($body, 'UTF-8') > self::MAX_BODY_LENGTH) {
            $this->addError('body', 'Nội dung tin nhắn không được vượt quá ' . self::MAX_BODY_LENGTH . ' ký tự.');
            return null;
        }

        // 4. Kiểm tra tốc độ gửi (Rate limit: tối đa 20 tin / 10 giây)
        $windowStart = date('Y-m-d H:i:s', time() - self::RATE_LIMIT_WINDOW_SEC);
        $recentCount = $this->db->count(
            'db_lms_chat_messages',
            'sender_id = ? AND created_at >= ?',
            array($senderId, $windowStart)
        );
        if ($recentCount >= self::RATE_LIMIT_MAX_MSGS) {
            $this->addError('rate_limit', 'Bạn gửi tin nhắn quá nhanh. Vui lòng đợi vài giây rồi thử lại.');
            return null;
        }

        // 5. Xử lý tệp đính kèm (nếu có)
        $attachments = array();
        if (!empty($files) && is_array($files)) {
            $uploadRes = $this->processAttachments($files, !empty($opts['cli']));
            if (!$uploadRes['ok']) {
                $this->addError('files', $uploadRes['error']);
                return null;
            }
            $attachments = $uploadRes['items'];
        }

        if ($body === '' && empty($attachments)) {
            $this->addError('body', 'Vui lòng nhập nội dung tin nhắn hoặc chọn tệp đính kèm.');
            return null;
        }

        $messageType = 'text';
        if (!empty($attachments)) {
            $allImages = true;
            foreach ($attachments as $att) {
                if (empty($att['is_image'])) {
                    $allImages = false;
                    break;
                }
            }
            $messageType = $allImages ? 'image' : 'file';
        }

        $now = $this->now();
        $attachmentsJson = !empty($attachments) ? json_encode($attachments, JSON_UNESCAPED_UNICODE) : null;

        // 6. Lưu tin nhắn (chống race condition trùng client_msg_id)
        $this->db->safeExec(
            'INSERT IGNORE INTO db_lms_chat_messages'
            . ' (room_id, sender_id, client_msg_id, message_type, body, attachments, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)',
            array($roomId, $senderId, $clientMsgId, $messageType, $body !== '' ? $body : null, $attachmentsJson, $now)
        );

        $msgRow = $this->findMessageByClientId($senderId, $clientMsgId);
        if (empty($msgRow)) {
            $this->addError('db', 'Không lưu được tin nhắn.');
            return null;
        }

        $msgId = (int) $msgRow['id'];

        // Cập nhật last_message_id của phòng & đánh dấu đã đọc cho chính người gửi
        $roomUpdate = array(
            'last_message_id' => $msgId,
            'last_message_at' => (string) $msgRow['created_at'],
        );
        if ($roomType === 'support' && $me['role'] === 'admin') {
            $roomUpdate['staff_last_read_id'] = $msgId;
        }
        $this->db->update('db_lms_chat_rooms', $roomUpdate, 'id = ?', array($roomId));

        $this->db->safeExec(
            'UPDATE db_lms_chat_participants SET last_read_message_id = ?, last_read_at = ?'
            . ' WHERE room_id = ? AND user_id = ?',
            array($msgId, $now, $roomId, $senderId)
        );

        $formattedForSender = $this->formatMessageRow($msgRow, $me, $room);

        // 7. Đẩy realtime qua WebSocket (best effort)
        $wsTargets = array(
            'uids'  => array_merge(array($senderId), $peerIds),
            'roles' => $roomType === 'support' ? array('admin') : array(),
        );
        ChatRealtime::publish($wsTargets, array(
            't'       => 'message',
            'room_id' => $roomId,
            'message' => $formattedForSender,
        ));

        return $formattedForSender;
    }

    /**
     * Tìm tin nhắn theo (sender_id, client_msg_id).
     *
     * @param int    $senderId
     * @param string $clientMsgId
     * @return array
     */
    protected function findMessageByClientId($senderId, $clientMsgId)
    {
        return $this->db->safeFetchOne(
            'SELECT m.*, u.role AS sender_role, u.username AS sender_username,'
            . ' COALESCE(a.full_name, t.full_name, s.full_name, u.username) AS sender_name'
            . ' FROM db_lms_chat_messages m'
            . ' JOIN db_lms_users u ON u.id = m.sender_id'
            . ' LEFT JOIN db_lms_admins a ON a.user_id = u.id AND u.role = \'admin\''
            . ' LEFT JOIN db_lms_teachers t ON t.user_id = u.id AND u.role = \'teacher\''
            . ' LEFT JOIN db_lms_students s ON s.user_id = u.id AND u.role = \'student\''
            . ' WHERE m.sender_id = ? AND m.client_msg_id = ? LIMIT 1',
            array((int) $senderId, (string) $clientMsgId)
        );
    }

    /**
     * Lưu các tệp đính kèm qua lms_save_files() với whitelist tường minh.
     *
     * @param array $files
     * @param bool  $cli
     * @return array array('ok' => bool, 'items' => array, 'error' => string)
     */
    protected function processAttachments(array $files, $cli = false)
    {
        if (function_exists('lms_prepare_private_upload_dir')) {
            lms_prepare_private_upload_dir('chat');
        }
        $subdir = 'chat/' . date('Ym');
        $res = lms_save_files($files, $subdir, array(
            'maxFiles'      => self::MAX_FILES_PER_MSG,
            'maxSize'       => self::MAX_FILE_SIZE_BYTES,
            'mimeWhitelist' => self::$allowedExtensions,
            'cli'           => (bool) $cli,
        ));

        if (empty($res['ok'])) {
            return array('ok' => false, 'items' => array(), 'error' => isset($res['error']) ? (string) $res['error'] : 'Lỗi tải tệp.');
        }

        $paths = isset($res['paths']) && is_array($res['paths']) ? $res['paths'] : array();
        if (empty($paths)) {
            return array('ok' => true, 'items' => array(), 'error' => '');
        }

        // Lấy tên gốc và kích thước từ $files
        $origNames = array();
        $origSizes = array();
        if (isset($files['name']) && is_array($files['name'])) {
            foreach ($files['name'] as $i => $n) {
                $n = trim((string) $n);
                $err = isset($files['error'][$i]) ? (int) $files['error'][$i] : UPLOAD_ERR_NO_FILE;
                if ($n !== '' && $err !== UPLOAD_ERR_NO_FILE) {
                    $origNames[] = basename($n);
                    $origSizes[] = isset($files['size'][$i]) ? (int) $files['size'][$i] : 0;
                }
            }
        } elseif (!empty($files['name'])) {
            $origNames[] = basename((string) $files['name']);
            $origSizes[] = isset($files['size']) ? (int) $files['size'] : 0;
        }

        $items = array();
        foreach ($paths as $idx => $relPath) {
            $relPath = (string) $relPath;
            $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
            $isImage = in_array($ext, self::$imageExtensions, true);
            $mimes = function_exists('lms_mime_types_for') ? lms_mime_types_for($ext) : array();
            $mime = !empty($mimes) ? $mimes[0] : 'application/octet-stream';

            $items[] = array(
                'name'     => isset($origNames[$idx]) ? $origNames[$idx] : basename($relPath),
                'path'     => $relPath,
                'ext'      => $ext,
                'mime'     => $mime,
                'size'     => isset($origSizes[$idx]) ? (int) $origSizes[$idx] : 0,
                'is_image' => $isImage,
            );
        }

        return array('ok' => true, 'items' => $items, 'error' => '');
    }

    /**
     * Đánh dấu đã đọc toàn bộ tin nhắn trong phòng cho $userId và đồng bộ tới các tab khác.
     *
     * @param int $roomId
     * @param int $userId
     * @return array|null
     */
    public function markRead($roomId, $userId)
    {
        $roomId = (int) $roomId;
        $userId = (int) $userId;

        $room = $this->getAccessibleRoom($roomId, $userId);
        if ($room === null) {
            return null;
        }

        $me        = $this->getUserProfile($userId);
        $lastMsgId = !empty($room['last_message_id']) ? (int) $room['last_message_id'] : 0;

        if ($lastMsgId > 0) {
            if ((string) $room['room_type'] === 'support' && $me['role'] === 'admin') {
                $cur = isset($room['staff_last_read_id']) ? (int) $room['staff_last_read_id'] : 0;
                if ($lastMsgId > $cur) {
                    $this->db->update(
                        'db_lms_chat_rooms',
                        array('staff_last_read_id' => $lastMsgId),
                        'id = ?',
                        array($roomId)
                    );
                }
            } else {
                $this->db->safeExec(
                    'UPDATE db_lms_chat_participants'
                    . ' SET last_read_message_id = GREATEST(COALESCE(last_read_message_id, 0), ?), last_read_at = ?'
                    . ' WHERE room_id = ? AND user_id = ?',
                    array($lastMsgId, $this->now(), $roomId, $userId)
                );
            }
        }

        $summary = $this->unreadSummary($userId);

        $wsTargets = array(
            'uids'  => array($userId),
            'roles' => ((string) $room['room_type'] === 'support' && $me['role'] === 'admin') ? array('admin') : array(),
        );
        ChatRealtime::publish($wsTargets, array(
            't'               => 'read',
            'room_id'         => $roomId,
            'reader_id'       => $userId,
            'unread_rooms'    => $summary['unread_rooms'],
            'unread_messages' => $summary['unread_messages'],
        ));

        return $summary;
    }

    /**
     * Cấp token WebSocket ngắn hạn cho người dùng hiện tại.
     *
     * @param int    $userId
     * @param string $role
     * @return array
     */
    public function issueWsToken($userId, $role)
    {
        $cfg   = ChatRealtime::config();
        $token = ChatRealtime::issueToken((int) $userId, (string) $role, 120, $cfg['secret']);
        return array(
            'enabled' => !empty($cfg['enabled']) && $token !== '',
            'ws_url'  => (string) $cfg['public_url'],
            'token'   => $token,
            'ttl'     => 120,
        );
    }

    /**
     * Kiểm tra quyền tải tệp đính kèm của 1 tin nhắn trong phòng.
     *
     * @param int $messageId
     * @param int $fileIndex
     * @param int $userId
     * @return array|null Thông tin file vật lý (abs_path, name, mime, is_image) hoặc null
     */
    public function resolveAttachmentForUser($messageId, $fileIndex, $userId)
    {
        $messageId = (int) $messageId;
        $fileIndex = (int) $fileIndex;
        $userId    = (int) $userId;

        if ($messageId <= 0 || $fileIndex < 0 || $userId <= 0) {
            return null;
        }

        $msg = $this->db->safeFetchOne(
            'SELECT id, room_id, attachments FROM db_lms_chat_messages WHERE id = ? AND deleted_at IS NULL LIMIT 1',
            array($messageId)
        );
        if (empty($msg) || empty($msg['attachments'])) {
            return null;
        }

        $room = $this->getAccessibleRoom((int) $msg['room_id'], $userId);
        if ($room === null) {
            return null;
        }

        $atts = json_decode((string) $msg['attachments'], true);
        if (!is_array($atts) || !isset($atts[$fileIndex]) || empty($atts[$fileIndex]['path'])) {
            return null;
        }

        $att     = $atts[$fileIndex];
        $relPath = ltrim(str_replace('\\', '/', (string) $att['path']), '/');
        if ($relPath === '' || strpos($relPath, '..') !== false || !preg_match('#^chat/[0-9]{6}/[A-Za-z0-9_.-]+$#', $relPath)) {
            return null;
        }
        $baseDir = function_exists('lms_upload_dir') ? lms_upload_dir() : null;
        if ($baseDir === null) {
            return null;
        }
        $absPath = rtrim($baseDir, '/\\') . '/' . $relPath;
        if (!is_file($absPath)) {
            return null;
        }

        return array(
            'abs_path' => $absPath,
            'name'     => !empty($att['name']) ? basename((string) $att['name']) : basename($absPath),
            'mime'     => !empty($att['mime']) ? (string) $att['mime'] : 'application/octet-stream',
            'is_image' => !empty($att['is_image']),
        );
    }

    /**
     * Định dạng dòng tin nhắn để trả về JSON / bắn qua WebSocket.
     *
     * @param array $row
     * @param array $me
     * @param array $room
     * @return array
     */
    protected function formatMessageRow(array $row, array $me, array $room)
    {
        $msgId      = (int) $row['id'];
        $roomId     = (int) $row['room_id'];
        $senderId   = (int) $row['sender_id'];
        $senderRole = isset($row['sender_role']) ? (string) $row['sender_role'] : '';
        $senderName = isset($row['sender_name']) && trim((string) $row['sender_name']) !== ''
            ? (string) $row['sender_name']
            : (isset($row['sender_username']) ? (string) $row['sender_username'] : 'LMS');

        $roomType = isset($room['room_type']) ? (string) $room['room_type'] : 'direct';
        if ($roomType === 'support' && $senderRole === 'admin' && $me['role'] !== 'admin') {
            $senderName = 'Ban Giáo vụ';
        }

        // Xác định tin nhắn nằm bên phải (của mình) hay bên trái:
        // Trong phòng support, nếu người xem là Admin thì mọi tin do Admin gửi đều nằm bên phải.
        $isMine = ($senderId === (int) $me['id'])
            || ($roomType === 'support' && $me['role'] === 'admin' && $senderRole === 'admin');

        $rawAtts = !empty($row['attachments']) ? json_decode((string) $row['attachments'], true) : array();
        $attachments = array();
        if (is_array($rawAtts)) {
            foreach ($rawAtts as $idx => $att) {
                $attachments[] = array(
                    'index'    => (int) $idx,
                    'name'     => isset($att['name']) ? (string) $att['name'] : 'file',
                    'ext'      => isset($att['ext']) ? (string) $att['ext'] : '',
                    'mime'     => isset($att['mime']) ? (string) $att['mime'] : 'application/octet-stream',
                    'size'     => isset($att['size']) ? (int) $att['size'] : 0,
                    'is_image' => !empty($att['is_image']),
                );
            }
        }

        $createdAt = (string) $row['created_at'];
        $ts        = strtotime($createdAt);

        return array(
            'id'            => $msgId,
            'room_id'       => $roomId,
            'room_type'     => $roomType,
            'sender_id'     => $senderId,
            'sender_role'   => $senderRole,
            'sender_name'   => $senderName,
            'is_mine'       => $isMine,
            'client_msg_id' => isset($row['client_msg_id']) ? (string) $row['client_msg_id'] : '',
            'message_type'  => isset($row['message_type']) ? (string) $row['message_type'] : 'text',
            'body'          => isset($row['body']) && $row['body'] !== null ? (string) $row['body'] : '',
            'attachments'   => $attachments,
            'created_at'    => $createdAt,
            'date_key'      => $ts ? date('Y-m-d', $ts) : substr($createdAt, 0, 10),
            'date_label'    => $ts ? date('d/m/Y', $ts) : substr($createdAt, 0, 10),
            'time_label'    => $ts ? date('H:i', $ts) : '',
        );
    }
}
