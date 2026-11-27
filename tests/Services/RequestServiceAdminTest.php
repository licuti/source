<?php
/**
 * Tests cho RequestService — phần admin duyệt/từ chối (ADM-05).
 *
 * Xem plan .kilo/plans/1791466000-adm05-yeu-cau.md Task 4.
 */

namespace Tests\Services;

use Lms\ClassService;
use Lms\RequestService;
use Lms\ScheduleService;
use Lms\SessionService;
use Tests\LmsTestCase;

class RequestServiceAdminTest extends LmsTestCase
{
    /** @var RequestService */
    private $svc;

    /** @var int admin user id (db_lms_admins.user_id) */
    private $adminId;

    /** @var int */
    private $teacherId;

    /** @var int */
    private $classId;

    /** @var int */
    private $studentId;

    /** @var int session upcoming đầu tiên của lớp */
    private $sessionId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->svc = new RequestService($this->db);

        $this->db->insert('db_lms_programs', array('name' => 'Chương trình admin test'));
        $programId = (int) $this->db->insertId;
        $this->db->insert('db_lms_subjects', array('program_id' => $programId, 'name' => 'Môn admin test'));
        $subjectId = (int) $this->db->insertId;

        $userSvc = new \Lms\UserService($this->db);

        // Admin (processed_by FK → db_lms_admins.user_id)
        $this->adminId = $userSvc->createUser('admin_adm05', 'matkhau123', 'admin');
        $this->db->insert('db_lms_admins', array(
            'user_id'    => $this->adminId,
            'full_name'  => 'Admin ADM-05',
            'role_level' => 'super_admin',
        ));

        $this->teacherId = $userSvc->createUser('gv_adm05', 'matkhau123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $this->teacherId,
            'teacher_code' => 'TEA05',
            'full_name'    => 'GV ADM-05',
            'status'       => 'active',
            'max_classes'  => 10,
        ));

        $this->studentId = $userSvc->createUser('hv_adm05', 'matkhau123', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id'      => $this->studentId,
            'student_code' => 'STA05',
            'full_name'    => 'HV ADM-05',
            'status'       => 'studying',
        ));

        // Lớp có lịch cố định T2 18:00-19:30 → sinh sessions 4 tuần tới.
        // Lưu ý: các buổi sinh ra nằm vào thứ 2 → test dùng các ngày khác để
        // không nhầm với session cố định khi đếm.
        $classSvc = new ClassService($this->db, new ScheduleService($this->db));
        $this->classId = $classSvc->createClass(array(
            'program_id'        => $programId,
            'subject_id'        => $subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp ADM-05',
            'price_per_session' => 500000,
            'total_sessions'    => 16,
            'student_ids'       => array($this->studentId),
            'schedules'         => array(
                array('day' => 2, 'start' => '18:00', 'end' => '19:30'),
            ),
            'start_date'        => date('Y-m-d'),
        ));
        $this->assertGreaterThan(0, $this->classId);

        $session = $this->db->safeFetchOne(
            'select id from db_lms_sessions where class_id = ? and session_date >= ?'
            . ' order by session_date, start_time limit 1',
            array($this->classId, date('Y-m-d'))
        );
        $this->sessionId = !empty($session) ? (int) $session['id'] : 0;
    }

    /**
     * @return int remaining_sessions hiện tại của lớp test
     */
    private function remainingSessions()
    {
        $row = $this->db->safeFetchOne(
            'select remaining_sessions from db_lms_classes where id = ?',
            array($this->classId)
        );
        return isset($row['remaining_sessions']) ? (int) $row['remaining_sessions'] : -1;
    }

    /**
     * Tạo request add_session (khung giờ không trùng lịch cố định 18:00-19:30).
     *
     * @param string $date
     * @param string $start
     * @param string $end
     * @return int request id
     */
    private function createAddSessionRequest($date, $start = '20:00', $end = '21:30')
    {
        $id = $this->svc->createRequest($this->teacherId, array(
            'request_type' => 'add_session',
            'class_id'     => $this->classId,
            'student_id'   => $this->studentId,
            'session_date' => $date,
            'start_time'   => $start,
            'end_time'     => $end,
            'note'         => 'Buổi bù',
        ));
        $this->assertGreaterThan(0, $id);
        return $id;
    }

    /**
     * Ngày không phải thứ 2 (tránh session cố định T2 18:00-19:30).
     *
     * @param int $days
     * @return string 'Y-m-d'
     */
    private function nonMonday($days)
    {
        $date = date('Y-m-d', strtotime('+' . (int) $days . ' days'));
        while ((int) date('N', strtotime($date)) === 1) {
            $date = date('Y-m-d', strtotime('+1 day', strtotime($date)));
        }
        return $date;
    }

    // ===================== listRequestsForAdmin =====================

    public function testListFiltersByStatusAndType()
    {
        $this->createAddSessionRequest($this->nonMonday(10));
        $this->createAddSessionRequest($this->nonMonday(11));
        $this->assertGreaterThan(0, $this->svc->createRequest($this->teacherId, array(
            'request_type' => 'request_leave',
            'class_id'     => $this->classId,
            'session_id'   => $this->sessionId,
            'reason'       => 'Bệnh',
        )));

        // Không filter: 3 requests
        $res = $this->svc->listRequestsForAdmin();
        $this->assertSame(3, (int) $res['total']);
        $this->assertCount(3, $res['items']);

        // Filter theo type
        $res = $this->svc->listRequestsForAdmin(array('request_type' => 'add_session'));
        $this->assertSame(2, (int) $res['total']);
        foreach ($res['items'] as $row) {
            $this->assertSame('add_session', (string) $row['request_type']);
        }

        // Filter theo type + status
        $res = $this->svc->listRequestsForAdmin(array(
            'request_type' => 'request_leave',
            'status'       => 'pending',
        ));
        $this->assertSame(1, (int) $res['total']);

        // Filter status không khớp
        $res = $this->svc->listRequestsForAdmin(array('status' => 'approved'));
        $this->assertSame(0, (int) $res['total']);
        $this->assertCount(0, $res['items']);

        // Filter type không hợp lệ → bỏ qua (không crash)
        $res = $this->svc->listRequestsForAdmin(array('request_type' => 'unknown_type'));
        $this->assertSame(3, (int) $res['total']);
    }

    public function testListPagination()
    {
        for ($i = 0; $i < 5; $i++) {
            $this->createAddSessionRequest($this->nonMonday(10 + $i));
        }

        $res = $this->svc->listRequestsForAdmin(array(), 2, 2);
        $this->assertSame(5, (int) $res['total']);
        $this->assertCount(2, $res['items']);

        // Trang 3 (lẻ) → 1 dòng
        $res = $this->svc->listRequestsForAdmin(array(), 3, 2);
        $this->assertCount(1, $res['items']);
    }

    public function testListJoinsTeacherClassStudent()
    {
        $this->createAddSessionRequest($this->nonMonday(10));

        $res = $this->svc->listRequestsForAdmin();
        $row = $res['items'][0];

        $this->assertSame('GV ADM-05', (string) $row['teacher_name']);
        $this->assertSame('TEA05', (string) $row['teacher_code']);
        $this->assertSame('Lớp ADM-05', (string) $row['class_name']);
        $this->assertSame('HV ADM-05', (string) $row['student_name']);
        $this->assertSame('STA05', (string) $row['student_code']);
    }

    // ===================== getRequestForAdmin =====================

    public function testGetDetailDecodesPayload()
    {
        $id = $this->svc->createRequest($this->teacherId, array(
            'request_type' => 'change_schedule',
            'class_id'     => $this->classId,
            'slots'        => array(
                array('date' => date('Y-m-d', strtotime('+7 days', strtotime('monday this week'))), 'start' => '20:00', 'end' => '21:30'),
            ),
        ));

        $row = $this->svc->getRequestForAdmin($id);
        $this->assertIsArray($row);
        $this->assertSame('change_schedule', (string) $row['request_type']);
        $this->assertIsArray($row['payload']);
        $this->assertCount(1, $row['payload']['slots']);
        $this->assertTrue($row['can_approve']);
    }

    public function testGetDetailReturnsNullWhenMissing()
    {
        $this->assertNull($this->svc->getRequestForAdmin(9999));
        $this->assertNull($this->svc->getRequestForAdmin(0));
    }

    public function testCountPending()
    {
        $this->assertSame(0, $this->svc->countPending());
        $this->createAddSessionRequest($this->nonMonday(10));
        $this->assertSame(1, $this->svc->countPending());
    }

    // ===================== approve add_session =====================

    public function testApproveAddSessionInsertsSessionAndDecreasesRemaining()
    {
        $date = $this->nonMonday(10);
        $id = $this->createAddSessionRequest($date);

        $this->assertSame(16, $this->remainingSessions());

        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertTrue($ok, 'approve phải thành công; errors=' . json_encode($this->svc->errors()));

        $req = $this->db->safeFetchOne('select * from db_lms_requests where id = ?', array($id));
        $this->assertSame('approved', (string) $req['status']);
        $this->assertSame((string) $this->adminId, (string) $req['processed_by']);
        $this->assertNotEmpty($req['processed_at']);

        // Session mới status upcoming, teacher_id từ request, không có topic, gắn đúng cycle_id
        $sessions = $this->db->safeFetch(
            'select * from db_lms_sessions where class_id = ? and session_date = ? and start_time = ?',
            array($this->classId, $date, '20:00:00')
        );
        $this->assertCount(1, $sessions);
        $this->assertSame('upcoming', (string) $sessions[0]['status']);
        $this->assertSame((string) $this->teacherId, (string) $sessions[0]['teacher_id']);
        $this->assertNull($sessions[0]['topic_id']);

        $cycleSvc = new \Lms\CourseCycleService($this->db);
        $expectedCycleId = $cycleSvc->resolveActiveCycleId($this->classId);
        $this->assertGreaterThan(0, $expectedCycleId);
        $this->assertSame((string) $expectedCycleId, (string) $sessions[0]['cycle_id']);

        // remaining_sessions giảm 1
        $this->assertSame(15, $this->remainingSessions());

        // session_students được ensure cho học viên active
        $ss = $this->db->safeFetchOne(
            'select id from db_lms_session_students where session_id = ? and student_id = ?',
            array((int) $sessions[0]['id'], $this->studentId)
        );
        $this->assertNotEmpty($ss);

        // Audit row
        $this->assertSame(1, (int) $this->db->count('db_lms_audit_logs', 'action = ?', array('approve_request')));

        // Kiểm tra thông báo request_approved
        $notif = $this->db->safeFetchOne(
            'select * from db_lms_notifications where user_id = ? and type = ?',
            array($this->teacherId, 'request_approved')
        );
        $this->assertNotEmpty($notif, 'Người gửi yêu cầu phải nhận được thông báo request_approved');
    }

    public function testApproveAddSessionFailsWhenDateIsInPast()
    {
        $pastDate = date('Y-m-d', strtotime('-1 day'));
        $this->db->insert('db_lms_requests', array(
            'class_id'     => $this->classId,
            'teacher_id'   => $this->teacherId,
            'request_type' => 'add_session',
            'status'       => 'pending',
            'description'  => 'Buổi học bù',
            'payload'      => json_encode(array(
                'session_date' => $pastDate,
                'start_time'   => '20:00',
                'end_time'     => '21:30',
            )),
            'created_at'   => date('Y-m-d H:i:s'),
        ));
        $id = (int) $this->db->insertId;

        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertFalse($ok);
        $errors = $this->svc->errors();
        $this->assertArrayHasKey('payload', $errors);
        $this->assertStringContainsString('quá khứ', $errors['payload']);

        // Request vẫn pending
        $req = $this->db->safeFetchOne('select status from db_lms_requests where id = ?', array($id));
        $this->assertSame('pending', (string) $req['status']);
    }

    public function testApproveAddSessionFailsWhenNoActiveCycle()
    {
        $date = $this->nonMonday(12);
        $id = $this->createAddSessionRequest($date);

        // Đóng toàn bộ cycle của lớp
        $this->db->update('db_lms_course_cycles', array('status' => 'closed'), 'class_id = ?', array($this->classId));

        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertFalse($ok);
        $errors = $this->svc->errors();
        $this->assertArrayHasKey('class_id', $errors);
        $this->assertStringContainsString('chu kỳ khóa học', $errors['class_id']);

        // Request vẫn pending
        $req = $this->db->safeFetchOne('select status from db_lms_requests where id = ?', array($id));
        $this->assertSame('pending', (string) $req['status']);
    }

    public function testApproveAddSessionFailsWhenNoRemaining()
    {
        $date = $this->nonMonday(10);
        $id = $this->createAddSessionRequest($date);

        $this->db->update('db_lms_classes', array('remaining_sessions' => 0), 'id = ?', array($this->classId));

        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertFalse($ok);
        $this->assertTrue($this->svc->hasErrors());

        // Rollback: request vẫn pending, không có session mới 20:00 ở ngày đó
        $req = $this->db->safeFetchOne('select status from db_lms_requests where id = ?', array($id));
        $this->assertSame('pending', (string) $req['status']);
        $count = (int) $this->db->count(
            'db_lms_sessions',
            'class_id = ? and session_date = ? and start_time = ?',
            array($this->classId, $date, '20:00:00')
        );
        $this->assertSame(0, $count);
    }

    public function testApproveAddSessionConflictWithTeacherSchedule()
    {
        $date = $this->nonMonday(9);

        // Tạo session khác cho cùng GV trùng ngày+giờ với request
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'teacher_id'   => $this->teacherId,
            'session_date' => $date,
            'start_time'   => '20:00',
            'end_time'     => '21:30',
            'status'       => 'upcoming',
        ));

        $id = $this->createAddSessionRequest($date);

        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertFalse($ok);
        $errors = $this->svc->errors();
        $this->assertArrayHasKey('payload', $errors);
        $this->assertStringContainsStringIgnoringCase('trùng', $errors['payload']);

        $req = $this->db->safeFetchOne('select status from db_lms_requests where id = ?', array($id));
        $this->assertSame('pending', (string) $req['status']);
    }

    // ===================== approve request_leave =====================

    public function testApproveRequestLeaveCancelsSession()
    {
        $this->assertGreaterThan(0, $this->sessionId);
        $id = $this->svc->createRequest($this->teacherId, array(
            'request_type' => 'request_leave',
            'class_id'     => $this->classId,
            'session_id'   => $this->sessionId,
            'reason'       => 'Bệnh có đơn bác sĩ',
        ));
        $this->assertGreaterThan(0, $id);

        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertTrue($ok, 'errors=' . json_encode($this->svc->errors()));

        $session = $this->db->safeFetchOne('select id, status from db_lms_sessions where id = ?', array($this->sessionId));
        $this->assertSame('cancelled', (string) $session['status']);

        // Giữ lịch sử: session_students vẫn còn
        $ss = (int) $this->db->count('db_lms_session_students', 'session_id = ?', array($this->sessionId));
        $this->assertGreaterThan(0, $ss);

        // remaining_sessions không đổi
        $this->assertSame(16, $this->remainingSessions());

        $req = $this->db->safeFetchOne('select status from db_lms_requests where id = ?', array($id));
        $this->assertSame('approved', (string) $req['status']);
    }

    public function testApproveRequestLeavePastSessionFails()
    {
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('-10 days')),
            'start_time'   => '18:00',
            'end_time'     => '19:30',
            'status'       => 'finished',
        ));
        $pastSessionId = (int) $this->db->insertId;

        // Tạo request trực tiếp (createRequest chặn session quá khứ)
        $this->db->insert('db_lms_requests', array(
            'request_type' => 'request_leave',
            'class_id'     => $this->classId,
            'session_id'   => $pastSessionId,
            'teacher_id'   => $this->teacherId,
            'title'        => 'Xin nghỉ buổi quá khứ',
            'status'       => 'pending',
        ));
        $id = (int) $this->db->insertId;

        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertFalse($ok);

        $session = $this->db->safeFetchOne('select status from db_lms_sessions where id = ?', array($pastSessionId));
        $this->assertSame('finished', (string) $session['status']);
    }

    // ===================== approve change_schedule =====================

    public function testApproveChangeScheduleInsertsAllSlots()
    {
        $nextMonday = date('Y-m-d', strtotime('+7 days', strtotime('monday this week')));
        $slots = array(
            array('date' => $nextMonday, 'start' => '20:00', 'end' => '21:30'),
            array('date' => date('Y-m-d', strtotime('+1 day', strtotime($nextMonday))), 'start' => '20:00', 'end' => '21:30'),
        );

        $id = $this->svc->createRequest($this->teacherId, array(
            'request_type' => 'change_schedule',
            'class_id'     => $this->classId,
            'slots'        => $slots,
        ));
        $this->assertGreaterThan(0, $id);

        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertTrue($ok, 'errors=' . json_encode($this->svc->errors()));

        // 2 session mới, mỗi slot 1 buổi (20:00 — khác lịch cố định 18:00)
        foreach ($slots as $slot) {
            $count = (int) $this->db->count(
                'db_lms_sessions',
                'class_id = ? and session_date = ? and start_time = ?',
                array($this->classId, $slot['date'], '20:00:00')
            );
            $this->assertSame(1, $count, 'Thiếu session cho slot ' . $slot['date']);
        }

        // remaining_sessions giảm theo số slot (2)
        $this->assertSame(14, $this->remainingSessions());

        // REMAIN-LOGIC-02 (End-to-End):
        // 1. Buổi upcoming đã pre-generate theo lịch cũ (18:00) tại tuần kế tiếp ($nextMonday) phải được dọn sạch, không tồn tại song song với lịch mới (20:00)
        $oldNextMondayCount = (int) $this->db->count(
            'db_lms_sessions',
            'class_id = ? and session_date = ? and start_time = ?',
            array($this->classId, $nextMonday, '18:00:00')
        );
        $this->assertSame(0, $oldNextMondayCount, 'Buổi upcoming theo lịch cũ tại tuần kế tiếp phải được xoá khi đổi lịch cố định');

        // 2. Sinh session cho tuần tương lai qua cả generateForCycle và generateForClass -> chỉ sinh lịch mới (20:00), không sinh lịch cũ (18:00)
        $activeCycle = $this->db->safeFetchOne('select id from db_lms_course_cycles where class_id = ? and status = ?', array($this->classId, 'active'));
        $activeCycleId = (int) $activeCycle['id'];

        $futureMonday = date('Y-m-d', strtotime('+35 days', strtotime('monday this week')));
        $futureSunday = date('Y-m-d', strtotime('+6 days', strtotime($futureMonday)));
        $sessSvc = new SessionService($this->db);
        $sessSvc->generateForCycle($this->classId, $activeCycleId, $this->teacherId, $futureMonday, $futureSunday);

        $newSchedMonCount = (int) $this->db->count(
            'db_lms_sessions',
            'class_id = ? and cycle_id = ? and session_date = ? and start_time = ?',
            array($this->classId, $activeCycleId, $futureMonday, '20:00:00')
        );
        $newSchedTueCount = (int) $this->db->count(
            'db_lms_sessions',
            'class_id = ? and cycle_id = ? and session_date = ? and start_time = ?',
            array($this->classId, $activeCycleId, date('Y-m-d', strtotime('+1 day', strtotime($futureMonday))), '20:00:00')
        );
        $oldSchedCount = (int) $this->db->count(
            'db_lms_sessions',
            'class_id = ? and session_date = ? and start_time = ?',
            array($this->classId, $futureMonday, '18:00:00')
        );
        $this->assertSame(1, $newSchedMonCount, 'Lịch cố định mới Thứ 2 20:00 phải được sinh cho tuần tương lai');
        $this->assertSame(1, $newSchedTueCount, 'Lịch cố định mới Thứ 3 20:00 phải được sinh cho tuần tương lai');
        $this->assertSame(0, $oldSchedCount, 'Lịch cố định cũ 18:00 đã hết hiệu lực không được sinh nữa');
    }

    public function testApproveChangeScheduleConflictRollsBackAll()
    {
        // Slot 2 trùng lịch cố định T2 18:00-19:30 (cùng GV)
        $nextMonday = date('Y-m-d', strtotime('+7 days', strtotime('monday this week')));
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('+1 day', strtotime($nextMonday))),
            'start_time'   => '19:00',
            'end_time'     => '20:30',
            'status'       => 'upcoming',
        ));

        $slots = array(
            array('date' => $nextMonday, 'start' => '20:00', 'end' => '21:30'),
            array('date' => date('Y-m-d', strtotime('+1 day', strtotime($nextMonday))), 'start' => '19:30', 'end' => '21:00'),
        );

        $id = $this->svc->createRequest($this->teacherId, array(
            'request_type' => 'change_schedule',
            'class_id'     => $this->classId,
            'slots'        => $slots,
        ));
        $this->assertGreaterThan(0, $id);

        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertFalse($ok);
        $errors = $this->svc->errors();
        $this->assertArrayHasKey('payload', $errors);

        // All-or-nothing: không có session 20:00 nào cho slot 1
        $count = (int) $this->db->count(
            'db_lms_sessions',
            'class_id = ? and session_date = ? and start_time = ?',
            array($this->classId, $nextMonday, '20:00:00')
        );
        $this->assertSame(0, $count, 'Slot 1 không được insert khi slot 2 trùng');

        // remaining không đổi
        $this->assertSame(16, $this->remainingSessions());

        $req = $this->db->safeFetchOne('select status from db_lms_requests where id = ?', array($id));
        $this->assertSame('pending', (string) $req['status']);
    }

    // ===================== idempotency / trạng thái =====================

    public function testApproveTwiceFailsSecondTime()
    {
        $date = $this->nonMonday(10);
        $id = $this->createAddSessionRequest($date);

        $this->assertTrue($this->svc->approveRequest($id, $this->adminId));

        // Lần 2: request đã approved → lỗi
        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertFalse($ok);
        $errors = $this->svc->errors();
        $this->assertArrayHasKey('status', $errors);

        // DB không đổi thêm: vẫn 16-1 remaining, 1 session 20:00 ở ngày đó
        $this->assertSame(15, $this->remainingSessions());

        $count = (int) $this->db->count(
            'db_lms_sessions',
            'class_id = ? and session_date = ? and start_time = ?',
            array($this->classId, $date, '20:00:00')
        );
        $this->assertSame(1, $count);
    }

    public function testApproveRejectedRequestFails()
    {
        $id = $this->createAddSessionRequest($this->nonMonday(10));
        $this->assertTrue($this->svc->rejectRequest($id, $this->adminId, array('admin_note' => 'Lịch không phù hợp')));

        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertFalse($ok);

        $req = $this->db->safeFetchOne('select status from db_lms_requests where id = ?', array($id));
        $this->assertSame('rejected', (string) $req['status']);
    }

    public function testApproveMissingRequestFails()
    {
        $this->assertFalse($this->svc->approveRequest(9999, $this->adminId));
        $this->assertArrayHasKey('system', $this->svc->errors());
    }

    public function testApproveFailsWhenClassDeleted()
    {
        $date = $this->nonMonday(10);
        $id = $this->createAddSessionRequest($date);

        $this->db->update(
            'db_lms_classes',
            array('deleted_at' => date('Y-m-d H:i:s')),
            'id = ?',
            array($this->classId)
        );

        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertFalse($ok);
        $this->assertArrayHasKey('class_id', $this->svc->errors());

        $count = (int) $this->db->count(
            'db_lms_sessions',
            'class_id = ? and session_date = ? and start_time = ?',
            array($this->classId, $date, '20:00:00')
        );
        $this->assertSame(0, $count);
    }

    public function testApproveUnsupportedTypeFails()
    {
        // createRequest chặn type lạ → insert trực tiếp (giống data cũ)
        $this->db->insert('db_lms_requests', array(
            'request_type' => 'send_test',
            'class_id'     => $this->classId,
            'teacher_id'   => $this->teacherId,
            'title'        => 'Gửi đề test',
            'payload'      => json_encode(array('note' => 'test'), JSON_UNESCAPED_UNICODE),
            'status'       => 'pending',
        ));
        $id = (int) $this->db->insertId;

        $ok = $this->svc->approveRequest($id, $this->adminId);
        $this->assertFalse($ok);
        $errors = $this->svc->errors();
        $this->assertArrayHasKey('request_type', $errors);
        $this->assertStringContainsStringIgnoringCase('chưa hỗ trợ', $errors['request_type']);

        $req = $this->db->safeFetchOne('select status from db_lms_requests where id = ?', array($id));
        $this->assertSame('pending', (string) $req['status']);
    }

    // ===================== rejectRequest =====================

    public function testRejectSuccess()
    {
        $date = $this->nonMonday(10);
        $id = $this->createAddSessionRequest($date);

        $ok = $this->svc->rejectRequest($id, $this->adminId, array('admin_note' => 'Lịch không phù hợp'));
        $this->assertTrue($ok);

        $req = $this->db->safeFetchOne('select * from db_lms_requests where id = ?', array($id));
        $this->assertSame('rejected', (string) $req['status']);
        $this->assertSame((string) $this->adminId, (string) $req['processed_by']);
        $this->assertSame('Lịch không phù hợp', (string) $req['admin_note']);
        $this->assertNotEmpty($req['processed_at']);

        // Không sinh session
        $count = (int) $this->db->count(
            'db_lms_sessions',
            'class_id = ? and session_date = ? and start_time = ?',
            array($this->classId, $date, '20:00:00')
        );
        $this->assertSame(0, $count);

        $this->assertSame(1, (int) $this->db->count('db_lms_audit_logs', 'action = ?', array('reject_request')));

        // Kiểm tra thông báo request_rejected
        $notif = $this->db->safeFetchOne(
            'select * from db_lms_notifications where user_id = ? and type = ?',
            array($this->teacherId, 'request_rejected')
        );
        $this->assertNotEmpty($notif, 'Người gửi yêu cầu phải nhận được thông báo request_rejected');
        $this->assertStringContainsString('Lịch không phù hợp', (string) $notif['message']);
    }

    public function testRejectRequiresAdminNote()
    {
        $id = $this->createAddSessionRequest($this->nonMonday(10));

        // Thiếu note
        $this->assertFalse($this->svc->rejectRequest($id, $this->adminId, array()));
        $this->assertArrayHasKey('admin_note', $this->svc->errors());

        // Note quá ngắn
        $this->assertFalse($this->svc->rejectRequest($id, $this->adminId, array('admin_note' => 'ok')));
        $this->assertArrayHasKey('admin_note', $this->svc->errors());

        // Vẫn pending
        $req = $this->db->safeFetchOne('select status from db_lms_requests where id = ?', array($id));
        $this->assertSame('pending', (string) $req['status']);
    }

    public function testRejectUnsupportedTypeAllowed()
    {
        $this->db->insert('db_lms_requests', array(
            'request_type' => 'request_bonus',
            'class_id'     => $this->classId,
            'teacher_id'   => $this->teacherId,
            'title'        => 'Yêu cầu thưởng',
            'status'       => 'pending',
        ));
        $id = (int) $this->db->insertId;

        $ok = $this->svc->rejectRequest($id, $this->adminId, array('admin_note' => 'Chưa đạt điều kiện'));
        $this->assertTrue($ok);

        $req = $this->db->safeFetchOne('select status from db_lms_requests where id = ?', array($id));
        $this->assertSame('rejected', (string) $req['status']);
    }

    // ===================== hasTeacherScheduleConflict =====================

    public function testHasTeacherScheduleConflict()
    {
        $sessSvc = new SessionService($this->db);
        $nextMonday = date('Y-m-d', strtotime('+7 days', strtotime('monday this week')));

        // Lịch cố định đã sinh session T2 18:00-19:30 → trùng
        $this->assertTrue($sessSvc->hasTeacherScheduleConflict($this->teacherId, $nextMonday, '18:30', '20:00'));

        // Không trùng
        $this->assertFalse($sessSvc->hasTeacherScheduleConflict($this->teacherId, $nextMonday, '20:00', '21:30'));

        // Exclude chính session đó
        $session = $this->db->safeFetchOne(
            'select id from db_lms_sessions where class_id = ? and session_date = ? and start_time = ?',
            array($this->classId, $nextMonday, '18:00:00')
        );
        if (!empty($session)) {
            $this->assertFalse(
                $sessSvc->hasTeacherScheduleConflict($this->teacherId, $nextMonday, '18:30', '20:00', (int) $session['id'])
            );
        }

        // GV khác → không tính
        $this->assertFalse($sessSvc->hasTeacherScheduleConflict(999999, $nextMonday, '18:30', '20:00'));

        // Ngày không hợp lệ → false
        $this->assertFalse($sessSvc->hasTeacherScheduleConflict($this->teacherId, 'bad-date', '18:30', '20:00'));
    }

    public function testGetTestResultDetailCompositeAuthorization()
    {
        $adminReqSvc = new \Lms\AdminRequestService($this->db);

        $cls = $this->db->safeFetchOne('select subject_id from db_lms_classes where id = ?', array($this->classId));
        $subjectId = (int) $cls['subject_id'];

        // Tạo topic
        $this->db->safeExec(
            "INSERT INTO db_lms_topics (subject_id, name, max_sessions, order_index) VALUES (?, 'Admin Test Topic', 2, 1)",
            array($subjectId)
        );
        $topicId = (int) $this->db->insertId;

        // Tạo outsider student
        $users = new \Lms\UserService($this->db);
        $outsiderId = $users->createUser('sec03_outsider', 'pass1234', 'student');
        $this->db->safeExec(
            "INSERT INTO db_lms_students (user_id, student_code, full_name, status) VALUES (?, 'OUT03', 'Outsider Student', 'studying')",
            array($outsiderId)
        );

        // 1. Active student trong lớp ($this->studentId) -> Trả về kết quả
        $resActive = $adminReqSvc->getTestResultDetail($this->classId, $this->studentId, $topicId);
        $this->assertNotNull($resActive);
        $this->assertArrayHasKey('head', $resActive);
        $this->assertEquals($this->classId, (int) $resActive['head']['class_id']);

        // 2. Outsider student không thuộc lớp -> Trả về null
        $resOutsider = $adminReqSvc->getTestResultDetail($this->classId, $outsiderId, $topicId);
        $this->assertNull($resOutsider);

        // 3. Học viên bị đổi trạng thái sang inactive/dropped trong lớp và cycle -> Trả về null
        $this->db->safeExec(
            "UPDATE db_lms_class_students SET status = 'dropped' WHERE class_id = ? AND student_id = ?",
            array($this->classId, $this->studentId)
        );
        $this->db->safeExec(
            "UPDATE db_lms_cycle_students cs JOIN db_lms_course_cycles cc ON cc.id = cs.cycle_id SET cs.status = 'dropped' WHERE cc.class_id = ? AND cs.student_id = ?",
            array($this->classId, $this->studentId)
        );
        $resDropped = $adminReqSvc->getTestResultDetail($this->classId, $this->studentId, $topicId);
        $this->assertNull($resDropped);

        // Revert lại active
        $this->db->safeExec(
            "UPDATE db_lms_class_students SET status = 'active' WHERE class_id = ? AND student_id = ?",
            array($this->classId, $this->studentId)
        );
        $this->db->safeExec(
            "UPDATE db_lms_cycle_students cs JOIN db_lms_course_cycles cc ON cc.id = cs.cycle_id SET cs.status = 'active' WHERE cc.class_id = ? AND cs.student_id = ?",
            array($this->classId, $this->studentId)
        );

        // 4. Lớp bị cancelled -> Trả về null
        $this->db->safeExec(
            "UPDATE db_lms_classes SET status = 'cancelled' WHERE id = ?",
            array($this->classId)
        );
        $resCancelled = $adminReqSvc->getTestResultDetail($this->classId, $this->studentId, $topicId);
        $this->assertNull($resCancelled);
    }

    public function testToggleMinitestRespectsClassStatusLifecycle()
    {
        $adminReqSvc = new \Lms\AdminRequestService($this->db);
        $cls = $this->db->safeFetchOne('select subject_id from db_lms_classes where id = ?', array($this->classId));
        $subjectId = (int) $cls['subject_id'];

        // Tạo topic
        $this->db->safeExec(
            "INSERT INTO db_lms_topics (subject_id, name, max_sessions, has_minitest, minitest_file_url) VALUES (?, 'Topic MiniTest', 4, 1, 'test/202611/mini.pdf')",
            array($subjectId)
        );
        $topicId = (int) $this->db->insertId;
        $this->db->safeExec(
            "INSERT INTO db_lms_class_topics (class_id, topic_id, order_index) VALUES (?, ?, 1)",
            array($this->classId, $topicId)
        );

        // 1. Lớp active -> toggle thành công
        $this->db->safeExec("UPDATE db_lms_classes SET status = 'active' WHERE id = ?", array($this->classId));
        $okActive = $adminReqSvc->toggleMinitest($this->classId, $topicId, true, $this->adminId);
        $this->assertTrue($okActive);

        // 2. Lớp finished -> toggle thất bại (SEC-04)
        $this->db->safeExec("UPDATE db_lms_classes SET status = 'finished' WHERE id = ?", array($this->classId));
        $okFinished = $adminReqSvc->toggleMinitest($this->classId, $topicId, false, $this->adminId);
        $this->assertFalse($okFinished);
        $this->assertArrayHasKey('class', $adminReqSvc->errors());

        // 3. Lớp cancelled -> toggle thất bại (SEC-04)
        $this->db->safeExec("UPDATE db_lms_classes SET status = 'cancelled' WHERE id = ?", array($this->classId));
        $okCancelled = $adminReqSvc->toggleMinitest($this->classId, $topicId, false, $this->adminId);
        $this->assertFalse($okCancelled);
        $this->assertArrayHasKey('class', $adminReqSvc->errors());
    }
}
