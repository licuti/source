<?php
/**
 * Ma trận kiểm thử toàn diện hệ thống thông báo chuông liên cổng (NOTIF-ADM / TCH / STU / SYS).
 *
 * Bao phủ đầy đủ các luồng thực tế trong codebase cùng:
 *  - Kiểm tra đúng người nhận (recipient), loại (type), nội dung, link đúng portal, is_read = 0
 *  - Biên giao dịch Payroll (NOTIF-ADM-08): chỉ gửi sau commit, rollback không gửi, retry không trùng
 *  - Biên người nhận Test submission (NOTIF-STU-02): chỉ GV hiện tại nhận, GV cũ sau đổi lớp không nhận, fail không gửi
 *  - Idempotency nhắc lịch dạy GV (NOTIF-SYS-01/02)
 *  - Tính non-blocking: lỗi insert notification không làm rollback nghiệp vụ chính
 */

namespace Tests\Services;

use Lms\AdminReportService;
use Lms\AdminRequestService;
use Lms\ClassService;
use Lms\CourseCycleService;
use Lms\EnrolmentService;
use Lms\MonthlyReviewService;
use Lms\NotificationService;
use Lms\PayrollService;
use Lms\RequestService;
use Lms\SessionService;
use Lms\StudentCourseService;
use Lms\TickService;
use Lms\UserService;
use Tests\LmsTestCase;

class CrossPortalNotificationTest extends LmsTestCase
{
    private $adminId;
    private $inactiveAdminId;
    private $teacherId;
    private $teacherId2;
    private $studentId;
    private $studentId2;
    private $programId;
    private $subjectId;
    private $topicId1;
    private $topicId2;
    private $tempFiles = array();

    protected function setUp(): void
    {
        parent::setUp();

        $userSvc = new UserService($this->db);

        // Admin active & Admin inactive
        $this->adminId = $userSvc->createUser('admin_cross_notif', 'pass123', 'admin');
        $this->db->insert('db_lms_admins', array(
            'user_id'   => $this->adminId,
            'full_name' => 'Admin Cross Test',
        ));
        $this->inactiveAdminId = $userSvc->createUser('admin_cross_inactive', 'pass123', 'admin');
        $this->db->update('db_lms_users', array('status' => 'inactive'), 'id = ?', array($this->inactiveAdminId));
        $this->db->insert('db_lms_admins', array(
            'user_id'   => $this->inactiveAdminId,
            'full_name' => 'Admin Inactive',
        ));

        // Teacher 1 & Teacher 2
        $this->teacherId = $userSvc->createUser('tch_cross_1', 'pass123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'                => $this->teacherId,
            'teacher_code'           => 'TCHCR1',
            'full_name'              => 'Teacher One',
            'service_fee_percentage' => 50.00,
            'status'                 => 'active',
            'max_classes'            => 10,
        ));

        $this->teacherId2 = $userSvc->createUser('tch_cross_2', 'pass123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'                => $this->teacherId2,
            'teacher_code'           => 'TCHCR2',
            'full_name'              => 'Teacher Two',
            'service_fee_percentage' => 50.00,
            'status'                 => 'active',
            'max_classes'            => 10,
        ));

        // Student 1 & Student 2
        $this->studentId = $userSvc->createUser('stu_cross_1', 'pass123', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id'      => $this->studentId,
            'student_code' => 'STUCR1',
            'full_name'    => 'Student One',
            'status'       => 'studying',
        ));

        $this->studentId2 = $userSvc->createUser('stu_cross_2', 'pass123', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id'      => $this->studentId2,
            'student_code' => 'STUCR2',
            'full_name'    => 'Student Two',
            'status'       => 'studying',
        ));

        // Chương trình, Môn học & 2 Chuyên đề
        $this->db->insert('db_lms_programs', array('name' => 'Chương trình Notif Test'));
        $this->programId = (int) $this->db->insertId;

        $this->db->insert('db_lms_subjects', array(
            'program_id' => $this->programId,
            'name'       => 'Tiếng Anh Giao Tiếp',
        ));
        $this->subjectId = (int) $this->db->insertId;

        $this->db->insert('db_lms_topics', array(
            'subject_id'   => $this->subjectId,
            'name'         => 'Chuyên đề 1',
            'has_test'     => 1,
            'has_minitest' => 1,
            'max_sessions' => 1,
            'order_index'  => 1,
        ));
        $this->topicId1 = (int) $this->db->insertId;

        $this->db->insert('db_lms_topics', array(
            'subject_id'   => $this->subjectId,
            'name'         => 'Chuyên đề 2',
            'has_test'     => 1,
            'has_minitest' => 0,
            'max_sessions' => 2,
            'order_index'  => 2,
        ));
        $this->topicId2 = (int) $this->db->insertId;
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $tmp) {
            @unlink($tmp);
        }
        // Dọn file test upload do submitHomework/submitTest sinh ra
        $uploadBase = dirname(__DIR__, 2) . '/lms/public/uploads';
        $monthDir = date('Ym');
        foreach (array('hw/' . $monthDir, 'test/' . $monthDir) as $rel) {
            $dir = $uploadBase . '/' . $rel;
            if (is_dir($dir)) {
                foreach (glob($dir . '/*') as $f) {
                    if (is_file($f) && (strpos(basename($f), 'btvn') !== false || strpos(basename($f), 'test1') !== false || strpos(basename($f), 'draft') !== false)) {
                        @unlink($f);
                    }
                }
            }
        }
        $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_block_notif_insert');
        $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_fail_payroll_batch');
        parent::tearDown();
    }

    private function createTestClass(array $overrides = array())
    {
        $classSvc = new ClassService($this->db);
        $data = array_merge(array(
            'name'               => 'Lớp Notif Test',
            'program_id'         => $this->programId,
            'subject_id'         => $this->subjectId,
            'teacher_id'         => $this->teacherId,
            'class_type'         => 'group',
            'total_sessions'     => 10,
            'price_per_session'  => 200000,
            'teacher_percentage' => 50,
            'start_date'         => date('Y-m-d'),
            'topic_ids'          => array($this->topicId1, $this->topicId2),
        ), $overrides);
        $classId = $classSvc->createClass($data);
        $this->assertNotNull($classId, 'createTestClass failed: ' . json_encode($classSvc->errors()));
        return (int) $classId;
    }

    private function makePdfFilesFixture($name = 'submission.pdf')
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lmsnotif');
        file_put_contents($tmp, "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n");
        $this->tempFiles[] = $tmp;
        return array(
            'name'     => array($name),
            'tmp_name' => array($tmp),
            'error'    => array(UPLOAD_ERR_OK),
            'size'     => array(filesize($tmp)),
        );
    }

    private function findNotification($userId, $type)
    {
        $notifs = (new NotificationService($this->db))->listForUser($userId, 50);
        foreach ($notifs as $n) {
            if ((string) $n['type'] === (string) $type) {
                return $n;
            }
        }
        return null;
    }

    // ===================== NOTIF-ADM-04 =====================

    public function testNotifAdm04ClassAssignmentAndReassignment()
    {
        $classSvc = new ClassService($this->db);
        $classId = $this->createTestClass(array('name' => 'Lớp Notif 01'));
        $cls = $classSvc->getClass($classId);

        $n1 = $this->findNotification($this->teacherId, 'class_assigned');
        $this->assertNotNull($n1, 'Teacher 1 phải nhận class_assigned');
        $this->assertStringContainsString($cls['class_code'], $n1['title']);
        $this->assertStringContainsString('lms/teacher/lms-hoc-vien-cua-toi', (string) $n1['link_url']);
        $this->assertSame(0, (int) $n1['is_read']);

        $okUpdate = $classSvc->updateClass($classId, array(
            'name'               => 'Lớp Notif 01 Đổi GV',
            'program_id'         => $this->programId,
            'subject_id'         => $this->subjectId,
            'teacher_id'         => $this->teacherId2,
            'class_type'         => 'group',
            'total_sessions'     => 10,
            'price_per_session'  => 200000,
            'teacher_percentage' => 50,
            'start_date'         => date('Y-m-d'),
        ));
        $this->assertTrue($okUpdate);

        $n2 = $this->findNotification($this->teacherId2, 'class_assigned');
        $this->assertNotNull($n2, 'Teacher 2 phải nhận class_assigned khi được điều chuyển');
        $this->assertSame(0, (int) $n2['is_read']);
    }

    // ===================== NOTIF-ADM-10 =====================

    public function testNotifAdm10AdjustSessions()
    {
        $classSvc = new ClassService($this->db);
        $classId = $this->createTestClass(array('name' => 'Lớp Adjust'));

        $this->assertTrue($classSvc->adjustSessions($classId, 12, 'Thêm 2 buổi ôn tập', $this->adminId));

        $n = $this->findNotification($this->teacherId, 'session_adjusted');
        $this->assertNotNull($n);
        $this->assertStringContainsString('+2', $n['message']);
        $this->assertStringContainsString('lms/teacher/lms-hoc-vien-cua-toi', (string) $n['link_url']);
        $this->assertSame(0, (int) $n['is_read']);
    }

    // ===================== NOTIF-ADM-05 =====================

    public function testNotifAdm05EnrolmentTransferAndRemove()
    {
        $classId1 = $this->createTestClass(array('name' => 'Lớp Enrol 01', 'teacher_id' => $this->teacherId));
        $classId2 = $this->createTestClass(array('name' => 'Lớp Enrol 02', 'teacher_id' => $this->teacherId2));

        $enrolSvc = new EnrolmentService($this->db);
        $notifSvc = new NotificationService($this->db);

        // 1. Enroll
        $this->assertTrue($enrolSvc->enrollStudent($classId1, $this->studentId));
        $sNotifs = $notifSvc->listForUser($this->studentId, 10);
        $this->assertSame('class_enrolled', $sNotifs[0]['type']);
        $this->assertStringContainsString('lms/student/lms-khoa-hoc/lop?id=' . $classId1, (string) $sNotifs[0]['link_url']);
        $this->assertSame(0, (int) $sNotifs[0]['is_read']);

        $tNotifs = $notifSvc->listForUser($this->teacherId, 10);
        $this->assertSame('class_student_joined', $tNotifs[0]['type']);

        // 2. Transfer
        $this->assertTrue($enrolSvc->transferStudent($this->studentId, $classId1, $classId2));
        $t1Notifs = $notifSvc->listForUser($this->teacherId, 10);
        $this->assertSame('class_student_left', $t1Notifs[0]['type']);

        $t2Notifs = $notifSvc->listForUser($this->teacherId2, 10);
        $this->assertSame('class_student_joined', $t2Notifs[0]['type']);

        $sNotifsAfter = $notifSvc->listForUser($this->studentId, 10);
        $this->assertSame('class_enrolled', $sNotifsAfter[0]['type']);
        $this->assertStringContainsString('lms/student/lms-khoa-hoc/lop?id=' . $classId2, (string) $sNotifsAfter[0]['link_url']);

        // 3. Remove
        $this->assertTrue($enrolSvc->removeStudentFromClass($classId2, $this->studentId));
        $t2NotifsAfter = $notifSvc->listForUser($this->teacherId2, 10);
        $this->assertSame('class_student_left', $t2NotifsAfter[0]['type']);
        $sNotifsRemoved = $notifSvc->listForUser($this->studentId, 10);
        $this->assertSame('class_student_left', $sNotifsRemoved[0]['type']);
    }

    // ===================== NOTIF-TCH-06, NOTIF-ADM-01, NOTIF-ADM-02, NOTIF-ADM-06 =====================

    public function testNotifRequestsCreateApproveRejectAndChangeSchedule()
    {
        $classId = $this->createTestClass(array(
            'name'        => 'Lớp Request',
            'student_ids' => array($this->studentId),
            'schedules'   => array(array('day' => 2, 'start' => '18:00', 'end' => '19:30')),
        ));

        // Tạo 1 học viên đã chuyển lớp (transferred_out) -> KHÔNG được nhận thông báo đổi lịch
        $this->db->insert('db_lms_class_students', array(
            'class_id'   => $classId,
            'student_id' => $this->studentId2,
            'status'     => 'transferred_out',
        ));

        $reqSvc = new RequestService($this->db);

        // 1. NOTIF-TCH-06: GV gửi request -> Admin active nhận, Admin inactive KHÔNG nhận
        $reqAddId = $reqSvc->createRequest($this->teacherId, array(
            'request_type' => 'add_session',
            'class_id'     => $classId,
            'session_date' => date('Y-m-d', strtotime('+3 days')),
            'start_time'   => '09:00',
            'end_time'     => '10:30',
            'note'         => 'Học bù bài trước',
        ));
        $this->assertNotNull($reqAddId);

        $admNotif = $this->findNotification($this->adminId, 'request_created');
        $this->assertNotNull($admNotif);
        $this->assertStringContainsString('lms/admin/lms-yeu-cau', (string) $admNotif['link_url']);
        $this->assertSame(0, (int) $admNotif['is_read']);
        $this->assertNull($this->findNotification($this->inactiveAdminId, 'request_created'));

        // 2. NOTIF-ADM-02: Admin từ chối request -> GV nhận request_rejected
        $this->assertTrue($reqSvc->rejectRequest($reqAddId, $this->adminId, array('admin_note' => 'Trùng lịch phòng học')));
        $rejNotif = $this->findNotification($this->teacherId, 'request_rejected');
        $this->assertNotNull($rejNotif);
        $this->assertStringContainsString('Trùng lịch phòng học', $rejNotif['message']);
        $this->assertStringContainsString('lms/teacher/lms-lich-day', (string) $rejNotif['link_url']);

        // 3. NOTIF-ADM-01 & NOTIF-ADM-06: Admin duyệt change_schedule -> GV nhận request_approved, HV active nhận schedule_changed
        $nextWeekDate = date('Y-m-d', strtotime('monday next week +2 days'));
        $reqChangeId = $reqSvc->createRequest($this->teacherId, array(
            'request_type' => 'change_schedule',
            'class_id'     => $classId,
            'slots'        => array(array('date' => $nextWeekDate, 'start' => '19:00', 'end' => '20:30')),
            'reason'       => 'Đổi sang tối thứ 4',
        ));
        $this->assertNotNull($reqChangeId, json_encode($reqSvc->errors()));
        $this->assertTrue($reqSvc->approveRequest($reqChangeId, $this->adminId, array('admin_note' => 'Đồng ý đổi lịch')));

        $appNotif = $this->findNotification($this->teacherId, 'request_approved');
        $this->assertNotNull($appNotif);
        $this->assertStringContainsString('lms/teacher/lms-lich-day', (string) $appNotif['link_url']);

        $stuSchedNotif = $this->findNotification($this->studentId, 'schedule_changed');
        $this->assertNotNull($stuSchedNotif, 'Học viên active phải nhận schedule_changed');
        $this->assertStringContainsString('lms/student/lms-lich-hoc', (string) $stuSchedNotif['link_url']);
        $this->assertNull($this->findNotification($this->studentId2, 'schedule_changed'), 'Học viên transferred_out không được nhận');
    }

    // ===================== NOTIF-ADM-07 =====================

    public function testNotifAdm07PublishTest()
    {
        $classId = $this->createTestClass(array('student_ids' => array($this->studentId)));
        $this->db->insert('db_lms_class_students', array(
            'class_id'   => $classId,
            'student_id' => $this->studentId2,
            'status'     => 'transferred_out',
        ));
        $this->db->insert('db_lms_tests', array(
            'class_id'   => $classId,
            'topic_id'   => $this->topicId1,
            'test_type'  => 'minitest',
            'title'      => 'Minitest Unit 1',
            'status'     => 'draft',
            'created_by' => $this->teacherId,
            'deadline'   => date('Y-m-d H:i:s', strtotime('+3 days')),
        ));
        $testId = (int) $this->db->insertId;

        $adminReqSvc = new AdminRequestService($this->db);
        $this->assertTrue($adminReqSvc->publishTest($testId, $this->adminId));

        $tNotif = $this->findNotification($this->teacherId, 'test_published');
        $this->assertNotNull($tNotif);
        $this->assertStringContainsString('lms/teacher/lms-hoc-vien-cua-toi', (string) $tNotif['link_url']);

        $sNotif = $this->findNotification($this->studentId, 'test_published');
        $this->assertNotNull($sNotif);
        $this->assertStringContainsString('lms/student/lms-khoa-hoc', (string) $sNotif['link_url']);
        $this->assertNull($this->findNotification($this->studentId2, 'test_published'));
    }

    // ===================== NOTIF-ADM-08 (Payroll Transaction Boundary) =====================

    public function testNotifAdm08PayrollCommitRollbackAndIdempotency()
    {
        $classId = $this->createTestClass(array(
            'teacher_id'        => $this->teacherId,
            'price_per_session' => 500000,
        ));
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $classId,
            'teacher_id'   => $this->teacherId,
            'session_date' => '2026-10-05',
            'start_time'   => '17:30',
            'end_time'     => '19:00',
            'status'       => 'finished',
        ));

        $payrollSvc = new PayrollService($this->db);

        // 1. Giả lập rollback transaction batch -> KHÔNG được gửi notification
        $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_fail_payroll_batch');
        $this->db->safeExec(
            'CREATE TRIGGER trg_test_fail_payroll_batch BEFORE INSERT ON db_lms_payment_batches FOR EACH ROW'
            . " BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced batch insert fail'; END"
        );
        $failedRes = $payrollSvc->payBatch(array($this->teacherId), '2026-10-01', '2026-10-15', 'Đợt lỗi', $this->adminId);
        $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_fail_payroll_batch');

        $this->assertFalse($failedRes['ok']);
        $this->assertSame(0, (int) $this->db->count('db_lms_notifications', 'type = ?', array('payment_received')));

        // 2. Commit thành công -> đúng Teacher 1 nhận, Teacher 2 không nhận
        $okRes = $payrollSvc->payBatch(array($this->teacherId), '2026-10-01', '2026-10-15', 'Đợt 1', $this->adminId);
        $this->assertTrue($okRes['ok']);
        $this->assertSame(1, $okRes['paid_teachers']);

        $nPay = $this->findNotification($this->teacherId, 'payment_received');
        $this->assertNotNull($nPay);
        $this->assertStringContainsString('lms/teacher/lms-phi-dv', (string) $nPay['link_url']);
        $this->assertSame(0, (int) $nPay['is_read']);
        $this->assertNull($this->findNotification($this->teacherId2, 'payment_received'));

        // 3. Retry cùng khoảng ngày -> idempotent, KHÔNG gửi duplicate notification
        $dupRes = $payrollSvc->payBatch(array($this->teacherId), '2026-10-01', '2026-10-15', 'Đợt 1 retry', $this->adminId);
        $this->assertSame(0, $dupRes['paid_teachers']);
        $this->assertSame(1, (int) $this->db->count('db_lms_notifications', 'user_id = ? and type = ?', array($this->teacherId, 'payment_received')));
    }

    // ===================== NOTIF-ADM-09 =====================

    public function testNotifAdm09ManualTickAndDeleteTick()
    {
        $tickSvc = new TickService($this->db);
        $this->assertTrue($tickSvc->addManualTick($this->teacherId, 'manual_penalty', 1, 'Đi dạy muộn 15p', $this->adminId));

        $n = $this->findNotification($this->teacherId, 'violation_adjusted');
        $this->assertNotNull($n);
        $this->assertStringContainsString('+1', $n['message']);
        $this->assertStringContainsString('lms/teacher/lms-vi-pham', (string) $n['link_url']);

        $vRow = $this->db->safeFetchOne('select id from db_lms_violations where teacher_id = ? order by id desc limit 1', array($this->teacherId));
        $this->assertTrue($tickSvc->deleteTick((int) $vRow['id']));
        $this->assertSame(2, (int) $this->db->count('db_lms_notifications', 'user_id = ? and type = ?', array($this->teacherId, 'violation_adjusted')));
    }

    // ===================== NOTIF-TCH-01, NOTIF-STU-01, NOTIF-TCH-02, NOTIF-ADM-03 =====================

    public function testNotifHomeworkFullLifecycle()
    {
        $classId = $this->createTestClass(array(
            'student_ids' => array($this->studentId),
            'schedules'   => array(array('day' => 2, 'start' => '17:00', 'end' => '18:30')),
        ));

        // Dùng khung giờ 19:00-20:30 để tránh trùng slot cố định 17:00 khi chạy test vào Thứ Hai
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $classId,
            'teacher_id'   => $this->teacherId,
            'topic_id'     => $this->topicId1,
            'session_date' => date('Y-m-d'),
            'start_time'   => '19:00',
            'end_time'     => '20:30',
            'status'       => 'finished',
        ));
        $sessionId = (int) $this->db->insertId;

        $sessionSvc = new SessionService($this->db);

        // 1. NOTIF-TCH-01: GV lưu tóm tắt & giao BTVN -> HV nhận homework_assigned
        $okSummary = $sessionSvc->updateLessonSummary($sessionId, $this->teacherId, array(
            'lesson_summary' => 'Ôn tập thì hiện tại đơn',
            'hw_content'     => 'Làm bài tập trang 12',
            'hw_deadline'    => date('Y-m-d', strtotime('+2 days')) . 'T23:59',
        ));
        $this->assertTrue($okSummary, json_encode($sessionSvc->errors()));

        $nAssigned = $this->findNotification($this->studentId, 'homework_assigned');
        $this->assertNotNull($nAssigned);
        $this->assertStringContainsString('lms/student/lms-lich-hoc/buoi?id=' . $sessionId, (string) $nAssigned['link_url']);

        // 2. NOTIF-STU-01: HV nộp BTVN -> GV nhận homework_submitted
        $stuCourseSvc = new StudentCourseService($this->db);
        $okSub = $stuCourseSvc->submitHomework($sessionId, $this->studentId, $this->makePdfFilesFixture('btvn.pdf'), false, array('cli' => true));
        $this->assertTrue($okSub, json_encode($stuCourseSvc->errors()));

        $nSubmitted = $this->findNotification($this->teacherId, 'homework_submitted');
        $this->assertNotNull($nSubmitted);
        $this->assertStringContainsString('lms/teacher/lms-lich-day/buoi?id=' . $sessionId, (string) $nSubmitted['link_url']);

        // 3. NOTIF-TCH-02: GV chấm BTVN -> HV nhận homework_graded
        $ssRow = $this->db->safeFetchOne('select id from db_lms_session_students where session_id = ? and student_id = ? limit 1', array($sessionId, $this->studentId));
        $okGrade = $sessionSvc->gradeHomework((int) $ssRow['id'], $this->teacherId, array(
            'grade'                 => '18.5',
            'teacher_feedback_text' => 'Làm bài rất tốt',
        ));
        $this->assertTrue($okGrade, json_encode($sessionSvc->errors()));

        $nGraded = $this->findNotification($this->studentId, 'homework_graded');
        $this->assertNotNull($nGraded);
        $this->assertStringContainsString('18.5/20', $nGraded['message']);

        // 4. NOTIF-ADM-03: Admin duyệt/sửa nhận xét BTVN -> cả HV (homework_graded) và GV (homework_approved) đều nhận
        $adminReportSvc = new AdminReportService($this->db);
        $okAdmGrade = $adminReportSvc->adminGradeHomework((int) $ssRow['id'], array(
            'grade'                 => '19',
            'teacher_feedback_text' => 'Admin xác nhận điểm xuất sắc',
        ), null, 'Kiểm định chất lượng');
        $this->assertTrue($okAdmGrade, json_encode($adminReportSvc->errors()));

        $nApproved = $this->findNotification($this->teacherId, 'homework_approved');
        $this->assertNotNull($nApproved);
        $this->assertStringContainsString('lms/teacher/lms-lich-day/buoi?id=' . $sessionId, (string) $nApproved['link_url']);
        $this->assertSame(2, (int) $this->db->count('db_lms_notifications', 'user_id = ? and type = ?', array($this->studentId, 'homework_graded')));
    }

    // ===================== NOTIF-STU-02, NOTIF-TCH-03, NOTIF-TCH-04 =====================

    public function testNotifTestSubmissionRecipientBoundaryGradingAndTopicUnlock()
    {
        $classSvc = new ClassService($this->db);
        $classId = $this->createTestClass(array(
            'class_type'  => 'one_on_one',
            'student_ids' => array($this->studentId),
            'topic_ids'   => array($this->topicId1, $this->topicId2),
        ));

        $cycleSvc = new CourseCycleService($this->db);
        $cycleId = $cycleSvc->resolveActiveCycleId($classId);

        // Hoàn thành 1 buổi thuộc chuyên đề 1 (đủ max_sessions = 1 để làm test & mở khóa chuyên đề 2)
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $classId,
            'cycle_id'     => $cycleId,
            'teacher_id'   => $this->teacherId,
            'topic_id'     => $this->topicId1,
            'session_date' => date('Y-m-d', strtotime('-1 day')),
            'start_time'   => '17:00',
            'end_time'     => '18:00',
            'status'       => 'finished',
        ));

        // Đổi giáo viên phụ trách từ Teacher 1 sang Teacher 2 trước khi HV nộp test
        $this->assertTrue($classSvc->updateClass($classId, array(
            'name'               => 'Lớp Test Boundary',
            'program_id'         => $this->programId,
            'subject_id'         => $this->subjectId,
            'teacher_id'         => $this->teacherId2,
            'class_type'         => 'one_on_one',
            'total_sessions'     => 10,
            'price_per_session'  => 200000,
            'teacher_percentage' => 50,
            'start_date'         => date('Y-m-d'),
            'student_ids'        => array($this->studentId),
            'topic_ids'          => array($this->topicId1, $this->topicId2),
        )));

        // Draft minitest -> submit fail -> KHÔNG gửi thông báo
        $this->db->insert('db_lms_tests', array(
            'class_id'   => $classId,
            'cycle_id'   => $cycleId,
            'topic_id'   => $this->topicId1,
            'test_type'  => 'minitest',
            'title'      => 'Minitest Draft',
            'status'     => 'draft',
            'created_by' => $this->teacherId2,
            'deadline'   => date('Y-m-d H:i:s', strtotime('+2 days')),
        ));
        $draftTestId = (int) $this->db->insertId;

        $stuSvc = new StudentCourseService($this->db);
        $this->assertFalse($stuSvc->submitTest($draftTestId, $this->studentId, $this->makePdfFilesFixture('draft.pdf'), array('cli' => true)));
        $this->assertSame(0, (int) $this->db->count('db_lms_notifications', 'type = ?', array('test_submitted')));

        // Published test -> submit thành công -> CHỈ Teacher 2 (GV hiện tại) nhận, Teacher 1 (GV cũ) KHÔNG nhận
        $this->db->insert('db_lms_tests', array(
            'class_id'   => $classId,
            'cycle_id'   => $cycleId,
            'topic_id'   => $this->topicId1,
            'test_type'  => 'test',
            'title'      => 'Bài Test Chuyên Đề 1',
            'status'     => 'published',
            'created_by' => $this->teacherId2,
            'deadline'   => date('Y-m-d H:i:s', strtotime('+2 days')),
        ));
        $pubTestId = (int) $this->db->insertId;

        $okSub = $stuSvc->submitTest($pubTestId, $this->studentId, $this->makePdfFilesFixture('test1.pdf'), array('cli' => true));
        $this->assertTrue($okSub, json_encode($stuSvc->errors()));

        $nSubT2 = $this->findNotification($this->teacherId2, 'test_submitted');
        $this->assertNotNull($nSubT2, 'GV hiện tại (Teacher 2) phải nhận test_submitted');
        $this->assertStringContainsString('lms/teacher/lms-hoc-vien-cua-toi', (string) $nSubT2['link_url']);
        $this->assertNull($this->findNotification($this->teacherId, 'test_submitted'), 'GV cũ (Teacher 1) sau khi đổi lớp không được nhận');

        // NOTIF-TCH-03: GV chấm bài Test -> HV nhận test_graded
        $this->assertTrue($cycleSvc->gradeTestSubmission($pubTestId, $this->studentId, $this->teacherId2, array('score_x' => '17')));
        $nTestGraded = $this->findNotification($this->studentId, 'test_graded');
        $this->assertNotNull($nTestGraded);
        $this->assertStringContainsString('17/20', $nTestGraded['message']);
        $this->assertStringContainsString('lms/student/lms-khoa-hoc', (string) $nTestGraded['link_url']);

        // NOTIF-TCH-04: Mở khóa chuyên đề tiếp theo -> HV nhận topic_unlocked
        $this->assertTrue($cycleSvc->teacherUnlockNextTopic($classId, $cycleId, $this->studentId, $this->teacherId2));
        $nUnlocked = $this->findNotification($this->studentId, 'topic_unlocked');
        $this->assertNotNull($nUnlocked);
        $this->assertStringContainsString('Chuyên đề 2', $nUnlocked['message']);
        $this->assertStringContainsString('lms/student/lms-khoa-hoc', (string) $nUnlocked['link_url']);
    }

    // ===================== NOTIF-TCH-05 =====================

    public function testNotifTch05MonthlyReviewDraftVsPublished()
    {
        $classId = $this->createTestClass(array('student_ids' => array($this->studentId)));
        $reviewSvc = new MonthlyReviewService($this->db);
        $payload = array(
            'class_id'         => $classId,
            'student_id'       => $this->studentId,
            'review_month'     => '2026-10',
            'overall_rating'   => 'good',
            'content'          => 'Học viên tiến bộ đều.',
            'progress_percent' => 80,
        );

        // Lưu nháp -> KHÔNG gửi thông báo
        $this->assertTrue($reviewSvc->saveForTeacher($this->teacherId, $payload, false));
        $this->assertNull($this->findNotification($this->studentId, 'monthly_review_published'));

        // Công bố (publish = true) -> gửi monthly_review_published
        $this->assertTrue($reviewSvc->saveForTeacher($this->teacherId, $payload, true));
        $nPub = $this->findNotification($this->studentId, 'monthly_review_published');
        $this->assertNotNull($nPub);
        $this->assertStringContainsString('2026-10', $nPub['message']);
        $this->assertStringContainsString('lms/student/lms-nhan-xet-thang', (string) $nPub['link_url']);
    }

    // ===================== NOTIF-SYS-01, 02, 03, 04, 05 =====================

    public function testNotifSys01To05CronRemindersAndViolations()
    {
        $classId = $this->createTestClass(array(
            'student_ids' => array($this->studentId),
            'hw_deadline_time' => '12:00',
            'hw_check_hours'   => 24,
        ));
        $this->db->insert('db_lms_violation_thresholds', array(
            'min_classes'                 => 1,
            'max_classes'                 => 5,
            'ticks_to_warn'               => 1,
            'ticks_to_demote_fee'         => 5,
            'fee_percentage_after_demote' => 30.00,
            'ticks_exempted'              => 0,
            'effective_from'              => date('Y-m-01'),
            'effective_to'                => null,
        ));

        $tickSvc = new TickService($this->db);

        // 1. NOTIF-SYS-01 & NOTIF-SYS-02: Nhắc lịch học (HV) & lịch dạy (GV), idempotent khi chạy lại
        $startRow = $this->db->safeFetchOne('select date_add(now(), interval 60 minute) as s', array());
        $startTs = strtotime((string) $startRow['s']);
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $classId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d', $startTs),
            'start_time'   => date('H:i:s', $startTs),
            'end_time'     => date('H:i:s', $startTs + 3600),
            'status'       => 'upcoming',
        ));
        $remSessionId = (int) $this->db->insertId;
        $this->db->insert('db_lms_session_students', array(
            'session_id' => $remSessionId,
            'student_id' => $this->studentId,
            'status'     => 'not_submitted',
        ));

        $tickSvc->sendUpcomingSessionReminders();
        $this->assertNotNull($this->findNotification($this->studentId, 'session_reminder'));
        $tRem = $this->findNotification($this->teacherId, 'teacher_session_reminder');
        $this->assertNotNull($tRem);
        $this->assertStringContainsString('lms/teacher/lms-lich-day/buoi?id=' . $remSessionId, (string) $tRem['link_url']);

        // Thêm HV 2 vào ca học và chạy lại cron -> HV 2 nhận nhắc lịch, GV vẫn chỉ có ĐÚNG 1 thông báo
        $this->db->insert('db_lms_class_students', array('class_id' => $classId, 'student_id' => $this->studentId2, 'status' => 'active'));
        $this->db->insert('db_lms_session_students', array('session_id' => $remSessionId, 'student_id' => $this->studentId2, 'status' => 'not_submitted'));
        $tickSvc->sendUpcomingSessionReminders();
        $this->assertNotNull($this->findNotification($this->studentId2, 'session_reminder'));
        $this->assertSame(1, (int) $this->db->count('db_lms_notifications', 'user_id = ? and type = ?', array($this->teacherId, 'teacher_session_reminder')));

        // 2. NOTIF-SYS-04: Quá hạn tóm tắt buổi học -> GV nhận violation_tick_late_summary
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $classId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('-2 days')),
            'start_time'   => '17:00',
            'end_time'     => '18:30',
            'status'       => 'finished',
        ));
        $tickSvc->scanLateLessonSummary();
        $this->assertNotNull($this->findNotification($this->teacherId, 'violation_tick_late_summary'));

        // 3. NOTIF-SYS-05: Quá hạn chấm BTVN -> GV nhận violation_tick_late_grading
        $this->db->insert('db_lms_sessions', array(
            'class_id'             => $classId,
            'teacher_id'           => $this->teacherId,
            'session_date'         => date('Y-m-d', strtotime('-3 days')),
            'start_time'           => '17:00',
            'end_time'             => '18:30',
            'status'               => 'finished',
            'summary_submitted_at' => date('Y-m-d H:i:s', strtotime('-3 days')),
        ));
        $lateGradeSessId = (int) $this->db->insertId;
        $this->db->insert('db_lms_session_students', array(
            'session_id'           => $lateGradeSessId,
            'student_id'           => $this->studentId,
            'hw_submitted_at'      => date('Y-m-d H:i:s', strtotime('-48 hours')),
            'hw_submission_status' => 'submitted_on_time',
            'status'               => 'submitted',
        ));
        $tickSvc->scanLateHwGrading();
        $this->assertNotNull($this->findNotification($this->teacherId, 'violation_tick_late_grading'));

        // 4. NOTIF-SYS-03: Cảnh báo ngưỡng tick -> GV nhận tick_warning (1 lần/tháng)
        $tickSvc->evaluateTickPenalty();
        $nWarn = $this->findNotification($this->teacherId, 'tick_warning');
        $this->assertNotNull($nWarn);
        $this->assertStringContainsString('lms/teacher/lms-vi-pham', (string) $nWarn['link_url']);
        $tickSvc->evaluateTickPenalty();
        $this->assertSame(1, (int) $this->db->count('db_lms_notifications', 'user_id = ? and type = ?', array($this->teacherId, 'tick_warning')));
    }

    // ===================== NON-BLOCKING RESILIENCE =====================

    public function testPrimaryBusinessMutationsSucceedWhenNotificationInsertFails()
    {
        // Giả lập lỗi hệ thống trên bảng db_lms_notifications
        $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_block_notif_insert');
        $this->db->safeExec(
            'CREATE TRIGGER trg_test_block_notif_insert BEFORE INSERT ON db_lms_notifications FOR EACH ROW'
            . " BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated notification outage'; END"
        );

        try {
            $classId = $this->createTestClass(array('name' => 'Lớp Non-Blocking'));
            $this->assertGreaterThan(0, $classId);

            $enrolSvc = new EnrolmentService($this->db);
            $this->assertTrue($enrolSvc->enrollStudent($classId, $this->studentId));

            $reqSvc = new RequestService($this->db);
            $reqId = $reqSvc->createRequest($this->teacherId, array(
                'request_type' => 'add_session',
                'class_id'     => $classId,
                'session_date' => date('Y-m-d', strtotime('+4 days')),
                'start_time'   => '14:00',
                'end_time'     => '15:30',
                'note'         => 'Non-blocking request',
            ));
            $this->assertNotNull($reqId);
            $this->assertTrue($reqSvc->approveRequest($reqId, $this->adminId, array('admin_note' => 'Vẫn duyệt được dù notif lỗi')));
            $this->assertSame(0, (int) $this->db->count('db_lms_notifications', '1=1'));
        } finally {
            $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_block_notif_insert');
        }
    }
}
