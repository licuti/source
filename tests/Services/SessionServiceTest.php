<?php
/**
 * Tests cho SessionService — sinh sessions từ lịch, idempotency, hạn BTVN.
 */

namespace Tests\Services;

use Lms\ClassService;
use Lms\ScheduleService;
use Lms\SessionService;
use Tests\LmsTestCase;

class SessionServiceTest extends LmsTestCase
{
    /** @var SessionService */
    private $svc;

    /** @var int */
    private $classId;

    /** @var int */
    private $teacherId;

    /** @var int */
    private $studentId;

    protected function setUp(): void
    {
        parent::setUp();

        $schedSvc = new ScheduleService($this->db);
        $classSvc = new ClassService($this->db, $schedSvc);
        $this->svc = new SessionService($this->db);

        $this->db->insert('db_lms_programs', array('name' => 'Chương trình test'));
        $programId = (int) $this->db->insertId;
        $this->db->insert('db_lms_subjects', array('program_id' => $programId, 'name' => 'Môn test'));
        $subjectId = (int) $this->db->insertId;

        $userSvc = new \Lms\UserService($this->db);
        $this->teacherId = $userSvc->createUser('gv_sess', 'matkhau123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $this->teacherId,
            'teacher_code' => 'TE001',
            'full_name'    => 'GV Session',
            'status'       => 'active',
            // BR max_classes (ADM-03): test tạo 2 lớp cùng GV nên để giới hạn rộng
            'max_classes'  => 10,
        ));

        $this->studentId = $userSvc->createUser('hv_sess', 'matkhau123', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id'      => $this->studentId,
            'student_code' => 'ST001',
            'full_name'    => 'HV Session',
            'status'       => 'studying',
        ));

        $this->classId = $classSvc->createClass(array(
            'program_id'        => $programId,
            'subject_id'        => $subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp test',
            'price_per_session' => 500000,
            'total_sessions'    => 16,
            'hw_deadline_time'  => '12:00',
        ));
        $classSvc->enrollStudent($this->classId, $this->studentId);

        // Lịch cố định: thứ 2 + thứ 4
        $monday = date('Y-m-d', strtotime('monday this week'));
        $schedSvc->addSchedule($this->classId, 2, '17:30', '19:00', $monday);
        $schedSvc->addSchedule($this->classId, 4, '17:30', '19:00', $monday);
    }

    /**
     * DATA-04: generateForCycle độc lập phải atomic — lỗi giữa chừng thì không còn session/schedule dở dang.
     */
    public function testGenerateForCycleRollsBackWhenInsertFailsMidway()
    {
        $monday = strtotime('next monday');
        $failDate = date('Y-m-d', strtotime('+2 days', $monday)); // thứ 4 tuần đầu = lần insert thứ 2
        $from = date('Y-m-d', $monday);
        $to = date('Y-m-d', strtotime('+13 days', $monday));

        $cycle = $this->db->safeFetchOne('select id from db_lms_course_cycles where class_id = ? limit 1', array($this->classId));
        $cycleId = (int) $cycle['id'];
        $sessionsBefore = (int) $this->db->count('db_lms_sessions', 'class_id = ?', array($this->classId));
        $schedBefore = (int) $this->db->count('db_lms_cycle_schedules', 'cycle_id = ?', array($cycleId));

        $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_block_session');
        $this->db->safeExec(
            'CREATE TRIGGER trg_test_block_session BEFORE INSERT ON db_lms_sessions FOR EACH ROW'
            . " BEGIN IF NEW.session_date = '" . $failDate . "' THEN"
            . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure'; END IF; END"
        );

        try {
            $created = $this->svc->generateForCycle($this->classId, $cycleId, $this->teacherId, $from, $to);
        } finally {
            $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_block_session');
        }

        $this->assertSame(0, $created);
        $this->assertArrayHasKey('system', $this->svc->errors());
        $this->assertSame($sessionsBefore, (int) $this->db->count('db_lms_sessions', 'class_id = ?', array($this->classId)));
        $this->assertSame($schedBefore, (int) $this->db->count('db_lms_cycle_schedules', 'cycle_id = ?', array($cycleId)));
        $this->assertSame(0, $this->db->transactionDepth());
    }

    public function testGenerateForClassCreatesSessions()
    {
        $from = date('Y-m-d', strtotime('monday this week'));
        $to = date('Y-m-d', strtotime('+4 weeks'));
        $created = $this->svc->generateForClass($this->classId, $this->teacherId, $from, $to);
        // 4 tuần x 2 buổi = 8 (trừ các buổi đã qua nếu tuần này đã qua thứ 2/4)
        $this->assertGreaterThanOrEqual(1, $created);

        $count = $this->db->count('db_lms_sessions', 'class_id = ?', array($this->classId));
        $this->assertSame($created, $count);
    }

    public function testBulkGenerateForClassesCreatesSessionsAndHydratesStudents()
    {
        $monday = date('Y-m-d', strtotime('next monday'));
        $to     = date('Y-m-d', strtotime('+6 days', strtotime($monday)));

        $res = $this->svc->bulkGenerateForClasses(array($this->classId), $monday, $to);
        $this->assertSame(2, $res['total_created']);
        $this->assertSame(1, $res['classes_affected']);
        $this->assertSame(0, $res['errors']);

        // Chạy lại cùng khoảng ngày không tạo trùng
        $resDup = $this->svc->bulkGenerateForClasses(array($this->classId), $monday, $to);
        $this->assertSame(0, $resDup['total_created']);
    }

    public function testGenerateForClassIsIdempotent()
    {
        $from = date('Y-m-d', strtotime('monday this week'));
        $to = date('Y-m-d', strtotime('+4 weeks'));
        $first = $this->svc->generateForClass($this->classId, $this->teacherId, $from, $to);
        $second = $this->svc->generateForClass($this->classId, $this->teacherId, $from, $to);

        $this->assertSame(0, $second, 'Chạy lại không được sinh thêm session');
        $this->assertSame($first, (int) $this->db->count('db_lms_sessions', 'class_id = ?', array($this->classId)));
    }

    public function testGeneratedSessionsAreUpcoming()
    {
        $from = date('Y-m-d', strtotime('monday this week'));
        $this->svc->generateForClass($this->classId, $this->teacherId, $from, date('Y-m-d', strtotime('+4 weeks')));

        $rows = $this->db->safeFetch('select status from db_lms_sessions where class_id = ?', array($this->classId));
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertSame('upcoming', $row['status']);
        }
    }

    public function testComputeHwDeadline()
    {
        $this->assertSame('2026-10-08 12:00:00', $this->svc->computeHwDeadline('2026-10-07', '12:00'));
        $this->assertNull($this->svc->computeHwDeadline('2026-10-07', null));
        $this->assertSame('2026-10-08 18:00:00', $this->svc->computeHwDeadline('2026-10-07', '18:00'));
    }

    public function testEnsureSessionStudents()
    {
        $from = date('Y-m-d', strtotime('monday this week'));
        $this->svc->generateForClass($this->classId, $this->teacherId, $from, date('Y-m-d', strtotime('+4 weeks')));

        $session = $this->db->safeFetchOne('select id from db_lms_sessions where class_id = ? limit 1', array($this->classId));
        $this->assertNotEmpty($session);

        $n = $this->svc->ensureSessionStudents((int) $session['id']);
        $this->assertSame(1, $n);

        // Chạy lại không tạo trùng
        $this->assertSame(1, $this->svc->ensureSessionStudents((int) $session['id']));
        $this->assertSame(1, (int) $this->db->count('db_lms_session_students', 'session_id = ?', array((int) $session['id'])));
    }

    public function testGenerateUpcomingAcrossActiveClasses()
    {
        // Tạo thêm 1 lớp active không có lịch → không sinh session
        $classSvc = new ClassService($this->db);
        $class2 = $classSvc->createClass(array(
            'program_id'        => 1,
            'subject_id'        => 1,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'group',
            'name'              => 'Lớp rỗng',
            'price_per_session' => 500000,
        ));

        $created = $this->svc->generateUpcoming(4);
        $this->assertGreaterThanOrEqual(1, $created);

        // Lớp không có lịch → 0 session
        $this->assertSame(0, (int) $this->db->count('db_lms_sessions', 'class_id = ?', array($class2)));
    }

    // ===================== TCH-01/02 — listWeek / summary / grading =====================

    /**
     * Tạo 1 session trong tuần hiện tại cho class của setUp.
     *
     * @param string $date
     * @return int session id
     */
    private function makeSession($date, $startTime = '00:00', $endTime = '00:01')
    {
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'teacher_id'   => $this->teacherId,
            'session_date' => (string) $date,
            'start_time'   => $startTime,
            'end_time'     => $endTime,
            'status'       => 'upcoming',
        ));
        return (int) $this->db->insertId;
    }

    public function testListWeekReturnsOnlyOwnSessions()
    {
        $monday = date('Y-m-d', strtotime('monday this week'));
        $wednesday = date('Y-m-d', strtotime('+2 days', strtotime($monday)));
        $this->makeSession($wednesday);

        // GV khác + session khác
        $userSvc = new \Lms\UserService($this->db);
        $otherTeacher = $userSvc->createUser('gv_sess2', 'matkhau123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $otherTeacher,
            'teacher_code' => 'TE002',
            'full_name'    => 'GV Session 2',
            'status'       => 'active',
            'max_classes'  => 10,
        ));
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'teacher_id'   => $otherTeacher,
            'session_date' => $wednesday,
            'start_time'   => '20:00',
            'end_time'     => '21:00',
            'status'       => 'upcoming',
        ));

        $map = $this->svc->listWeek($this->teacherId, $monday, 1);
        $this->assertArrayHasKey($wednesday, $map);
        foreach ($map[$wednesday] as $row) {
            $this->assertSame((string) $this->teacherId, (string) $row['teacher_id']);
        }
    }

    // ===================== STU-01..04 — listWeekForStudent =====================

    public function testListWeekForStudentReturnsOnlyOwnSessions()
    {
        $monday = date('Y-m-d', strtotime('monday this week'));
        $wednesday = date('Y-m-d', strtotime('+2 days', strtotime($monday)));
        $this->makeSession($wednesday);

        // HV khác không thuộc lớp → không thấy session nào
        $userSvc = new \Lms\UserService($this->db);
        $otherStudent = $userSvc->createUser('hv_sess2', 'matkhau123', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id'      => $otherStudent,
            'student_code' => 'ST002',
            'full_name'    => 'HV Session 2',
            'status'       => 'studying',
        ));

        $map = $this->svc->listWeekForStudent($this->studentId, $monday, 1);
        $this->assertArrayHasKey($wednesday, $map);
        $this->assertSame((string) $this->classId, (string) $map[$wednesday][0]['class_id']);

        $this->assertSame(array(), $this->svc->listWeekForStudent($otherStudent, $monday, 1));
    }

    public function testListWeekForStudentIgnoresInactiveEnrolment()
    {
        $monday = date('Y-m-d', strtotime('monday this week'));
        $wednesday = date('Y-m-d', strtotime('+2 days', strtotime($monday)));
        $this->makeSession($wednesday);

        $this->db->update(
            'db_lms_class_students',
            array('status' => 'cancelled'),
            'class_id = ? and student_id = ?',
            array($this->classId, $this->studentId)
        );

        $this->assertSame(array(), $this->svc->listWeekForStudent($this->studentId, $monday, 1));
    }

    public function testUpdateLessonSummarySuccess()
    {
        $today = date('Y-m-d');
        $sessionId = $this->makeSession($today);

        // Topic thuộc subject của lớp
        $class = $this->db->safeFetchOne('select subject_id from db_lms_classes where id = ?', array($this->classId));
        $this->db->insert('db_lms_topics', array('subject_id' => (int) $class['subject_id'], 'name' => 'Chuyên đề 1'));
        $topicId = (int) $this->db->insertId;
        $this->db->insert('db_lms_topics', array('subject_id' => (int) $class['subject_id'], 'name' => 'Chuyên đề 2'));
        $topicId2 = (int) $this->db->insertId;

        $ok = $this->svc->updateLessonSummary($sessionId, $this->teacherId, array(
            'topic_ids'     => array($topicId2, $topicId),
            'lesson_summary' => 'Học chuyên đề 1',
            'hw_content'     => 'Làm bài trong sách',
        ));
        $this->assertTrue($ok);

        $row = $this->db->safeFetchOne('select * from db_lms_sessions where id = ?', array($sessionId));
        $this->assertSame('finished', $row['status']);
        $this->assertNotEmpty($row['summary_submitted_at']);
        $this->assertSame('Học chuyên đề 1', $row['lesson_summary']);
        $this->assertSame('Làm bài trong sách', $row['hw_content']);
        $this->assertSame(array($topicId2, $topicId), json_decode((string) $row['topic_ids'], true));
        $this->assertSame((string) $topicId2, (string) $row['topic_id'], 'topic_id = phần tử đầu topic_ids');
        $this->assertSame(1, (int) $this->db->count('db_lms_audit_logs', 'action = ?', array('update_lesson_summary')));

        // Kiểm tra thông báo được gửi cho học viên
        $notif = $this->db->safeFetchOne(
            'select * from db_lms_notifications where user_id = ? and type = ?',
            array($this->studentId, 'homework_assigned')
        );
        $this->assertNotEmpty($notif, 'Học sinh phải nhận được thông báo homework_assigned');
        $this->assertStringContainsString('Bài tập về nhà mới', (string) $notif['title']);
    }

    public function testUpdateLessonSummaryBeforeEndTimeDoesNotFinishSession()
    {
        $today = date('Y-m-d');
        $sessionId = $this->makeSession($today, '23:00', '23:59:59');

        $ok = $this->svc->updateLessonSummary($sessionId, $this->teacherId, array(
            'lesson_summary' => 'Nộp sớm trước khi buổi học kết thúc',
            'hw_content'     => 'Bài tập về nhà',
        ));
        $this->assertTrue($ok);

        $row = $this->db->safeFetchOne('select * from db_lms_sessions where id = ?', array($sessionId));
        $this->assertSame('upcoming', $row['status'], 'Buổi học chưa đến giờ kết thúc không được tự chuyển thành finished');
        $this->assertSame('Nộp sớm trước khi buổi học kết thúc', $row['lesson_summary']);
    }

    public function testUpdateLessonSummaryRemoveFiles()
    {
        $today = date('Y-m-d');
        $sessionId = $this->makeSession($today);

        // Giả lập buổi học đã có 2 file đính kèm
        $this->db->update('db_lms_sessions', array(
            'hw_attached_files' => json_encode(array('hw/202611/file1.pdf', 'hw/202611/file2.pdf')),
        ), 'id = ?', array($sessionId));

        // GV bấm xóa file1
        $ok = $this->svc->updateLessonSummary($sessionId, $this->teacherId, array(
            'lesson_summary'  => 'Đã sửa tệp',
            'remove_hw_files' => array('hw/202611/file1.pdf'),
        ));
        $this->assertTrue($ok);

        $row = $this->db->safeFetchOne('select * from db_lms_sessions where id = ?', array($sessionId));
        $attached = json_decode((string) $row['hw_attached_files'], true);
        $this->assertSame(array('hw/202611/file2.pdf'), $attached);

        // GV bấm xóa nốt file2
        $ok2 = $this->svc->updateLessonSummary($sessionId, $this->teacherId, array(
            'remove_hw_files' => array('hw/202611/file2.pdf'),
        ));
        $this->assertTrue($ok2);

        $row2 = $this->db->safeFetchOne('select * from db_lms_sessions where id = ?', array($sessionId));
        $this->assertNull($row2['hw_attached_files']);
    }

    public function testUpdateLessonSummaryRowLevel()
    {
        $today = date('Y-m-d');
        $sessionId = $this->makeSession($today);

        $userSvc = new \Lms\UserService($this->db);
        $otherTeacher = $userSvc->createUser('gv_sess3', 'matkhau123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $otherTeacher,
            'teacher_code' => 'TE003',
            'full_name'    => 'GV Session 3',
            'status'       => 'active',
        ));

        $ok = $this->svc->updateLessonSummary($sessionId, $otherTeacher, array(
            'lesson_summary' => 'Sửa của người khác',
        ));
        $this->assertFalse($ok);
        $this->assertArrayHasKey('session_id', $this->svc->errors());
    }

    public function testUpdateLessonSummaryLateSubmissionAllowedAndViolated()
    {
        // Session 2 ngày trước → chắc chắn đã quá 12h trưa hôm sau
        $past = date('Y-m-d', strtotime('-2 days'));
        $sessionId = $this->makeSession($past);

        $ok = $this->svc->updateLessonSummary($sessionId, $this->teacherId, array(
            'lesson_summary' => 'Nội dung nộp trễ',
            'hw_content'     => 'Bài tập về nhà nộp trễ',
        ));
        $this->assertTrue($ok, 'Cho phép giáo viên giao bài trễ thay vì chặn cứng');
        $this->assertTrue($this->svc->isLastUpdateLate(), 'Đánh cờ cập nhật trễ');

        // Session được update cờ is_summary_late = 1
        $session = $this->db->safeFetchOne('select * from db_lms_sessions where id = ?', array($sessionId));
        $this->assertEquals(1, (int) $session['is_summary_late']);
        $this->assertNotNull($session['summary_submitted_at']);
        $this->assertNotNull($session['hw_deadline']);
        $this->assertGreaterThan(date('Y-m-d'), $session['hw_deadline'], 'Hạn nộp BTVN cho học sinh được gia hạn ở tương lai');

        // Bảng db_lms_violations có đúng 1 tick
        $violations = $this->db->safeFetch(
            'select * from db_lms_violations where session_id = ? and reason = ?',
            array($sessionId, \Lms\TickService::REASON_LESSON_SUMMARY)
        );
        $this->assertCount(1, $violations);
        $this->assertEquals(1, (int) $violations[0]['tick_amount']);
        $this->assertEquals($this->teacherId, (int) $violations[0]['teacher_id']);

        // Idempotency: lưu lại một lần nữa không tạo thêm vi phạm
        $ok2 = $this->svc->updateLessonSummary($sessionId, $this->teacherId, array(
            'lesson_summary' => 'Nội dung cập nhật lại lần 2',
        ));
        $this->assertTrue($ok2);
        $violationsAfter = $this->db->safeFetch(
            'select * from db_lms_violations where session_id = ? and reason = ?',
            array($sessionId, \Lms\TickService::REASON_LESSON_SUMMARY)
        );
        $this->assertCount(1, $violationsAfter, 'Không tạo trùng violation tick');
    }

    public function testUpdateLessonSummaryWhenDeadlineDisabledNeverViolated()
    {
        // Lớp tắt hạn giao BTVN: hw_deadline_time = null
        $this->db->update('db_lms_classes', array('hw_deadline_time' => null), 'id = ?', array($this->classId));

        $past = date('Y-m-d', strtotime('-3 days'));
        $sessionId = $this->makeSession($past);

        $ok = $this->svc->updateLessonSummary($sessionId, $this->teacherId, array(
            'lesson_summary' => 'Nội dung nộp sau 3 ngày nhưng lớp không áp dụng hạn',
        ));
        $this->assertTrue($ok);
        $this->assertFalse($this->svc->isLastUpdateLate(), 'Không bị tính trễ khi lớp tắt hạn giao BTVN');

        $session = $this->db->safeFetchOne('select * from db_lms_sessions where id = ?', array($sessionId));
        $this->assertEquals(0, (int) $session['is_summary_late']);

        // Không có bất kỳ violation nào
        $violations = $this->db->safeFetch(
            'select * from db_lms_violations where session_id = ? and reason = ?',
            array($sessionId, \Lms\TickService::REASON_LESSON_SUMMARY)
        );
        $this->assertEmpty($violations, 'Không ghi nhận tick vi phạm');
    }

    public function testUpdateLessonSummaryRejectsForeignTopic()
    {
        $today = date('Y-m-d');
        $sessionId = $this->makeSession($today);

        // Topic thuộc subject khác
        $this->db->insert('db_lms_subjects', array('program_id' => 1, 'name' => 'Môn khác'));
        $otherSubject = (int) $this->db->insertId;
        $this->db->insert('db_lms_topics', array('subject_id' => $otherSubject, 'name' => 'Chuyên đề lạ'));
        $otherTopic = (int) $this->db->insertId;

        $ok = $this->svc->updateLessonSummary($sessionId, $this->teacherId, array(
            'topic_ids' => array($otherTopic),
        ));
        $this->assertFalse($ok);
        $this->assertArrayHasKey('topic_ids', $this->svc->errors());
    }

    public function testGradeHomeworkSuccess()
    {
        $today = date('Y-m-d');
        $sessionId = $this->makeSession($today);

        // HV nộp bài 2 ngày trước, class hw_check_hours mặc định 24 → đã chậm
        $this->db->insert('db_lms_session_students', array(
            'session_id'           => $sessionId,
            'student_id'           => $this->studentId,
            'hw_submitted_at'      => date('Y-m-d H:i:s', strtotime('-2 days')),
            'hw_submission_status' => 'submitted_on_time',
            'status'               => 'submitted',
        ));
        $ssId = (int) $this->db->insertId;

        $ok = $this->svc->gradeHomework($ssId, $this->teacherId, array(
            'grade'                => '18.5',
            'teacher_feedback_text' => 'Làm tốt',
        ));
        $this->assertTrue($ok);

        $row = $this->db->safeFetchOne('select * from db_lms_session_students where id = ?', array($ssId));
        $this->assertSame('graded', $row['status']);
        $this->assertSame('18.50', (string) $row['grade']);
        $this->assertSame('1', (string) $row['is_graded_late'], 'Quá hw_check_hours → is_graded_late = 1');
        $this->assertNotEmpty($row['hw_graded_at']);
        $this->assertSame(1, (int) $this->db->count('db_lms_audit_logs', 'action = ?', array('grade_homework')));
    }

    public function testGradeHomeworkRejectsInvalidGrade()
    {
        $today = date('Y-m-d');
        $sessionId = $this->makeSession($today);

        $this->db->insert('db_lms_session_students', array(
            'session_id'      => $sessionId,
            'student_id'      => $this->studentId,
            'hw_submitted_at' => date('Y-m-d H:i:s'),
            'status'          => 'submitted',
        ));
        $ssId = (int) $this->db->insertId;

        $ok = $this->svc->gradeHomework($ssId, $this->teacherId, array('grade' => '25'));
        $this->assertFalse($ok);
        $this->assertArrayHasKey('grade', $this->svc->errors());
    }

    public function testGradeHomeworkRowLevel()
    {
        $today = date('Y-m-d');
        $sessionId = $this->makeSession($today);

        $this->db->insert('db_lms_session_students', array(
            'session_id'      => $sessionId,
            'student_id'      => $this->studentId,
            'hw_submitted_at' => date('Y-m-d H:i:s'),
            'status'          => 'submitted',
        ));
        $ssId = (int) $this->db->insertId;

        $userSvc = new \Lms\UserService($this->db);
        $otherTeacher = $userSvc->createUser('gv_sess4', 'matkhau123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $otherTeacher,
            'teacher_code' => 'TE004',
            'full_name'    => 'GV Session 4',
            'status'       => 'active',
        ));

        $ok = $this->svc->gradeHomework($ssId, $otherTeacher, array('grade' => '10'));
        $this->assertFalse($ok);
        $this->assertArrayHasKey('system', $this->svc->errors());
    }

    public function testAdminGradeHomeworkSendsNotifications()
    {
        $today = date('Y-m-d');
        $sessionId = $this->makeSession($today);

        $this->db->insert('db_lms_session_students', array(
            'session_id'            => $sessionId,
            'student_id'            => $this->studentId,
            'hw_submitted_at'       => date('Y-m-d H:i:s'),
            'hw_submission_status'  => 'submitted_on_time',
            'status'                => 'graded',
            'grade'                 => '17.0',
            'teacher_feedback_text' => 'Khá',
        ));
        $ssId = (int) $this->db->insertId;

        $reportSvc = new \Lms\AdminReportService($this->db);
        $ok = $reportSvc->adminGradeHomework($ssId, array(
            'grade'                 => '18.0',
            'teacher_feedback_text' => 'Rất tốt',
        ), null, 'Admin duyệt');
        $this->assertTrue($ok);

        $ssRow = $this->db->safeFetchOne('select status from db_lms_session_students where id = ?', array($ssId));
        $this->assertSame('approved', $ssRow['status']);

        // Học sinh nhận homework_graded
        $sNotif = $this->db->safeFetchOne(
            'select * from db_lms_notifications where user_id = ? and type = ?',
            array($this->studentId, 'homework_graded')
        );
        $this->assertNotEmpty($sNotif, 'Học sinh phải nhận thông báo homework_graded');

        // Giáo viên nhận homework_approved
        $tNotif = $this->db->safeFetchOne(
            'select * from db_lms_notifications where user_id = ? and type = ?',
            array($this->teacherId, 'homework_approved')
        );
        $this->assertNotEmpty($tNotif, 'Giáo viên phải nhận thông báo homework_approved');
    }

    public function testGenerateForClassRollsBackOnFailure()
    {
        // Xóa cycle để kích hoạt nhánh legacy generateForClass
        $this->db->safeExec('DELETE FROM db_lms_course_cycles WHERE class_id = ?', array($this->classId));
        $initialCount = (int) $this->db->count('db_lms_sessions', 'class_id = ?', array($this->classId));

        // Subclass giả lập lỗi ngoại lệ khi sinh buổi học
        $failingSvc = new class($this->db) extends \Lms\SessionService {
            public function resolveSessionFeeSnapshot($classId, $cycleId = 0, $teacherId = 0) {
                throw new \RuntimeException('Simulated fee resolution failure in generateForClass');
            }
        };

        $from = date('Y-m-d', strtotime('next monday'));
        $to   = date('Y-m-d', strtotime('+3 weeks', strtotime($from)));
        $res = $failingSvc->generateForClass($this->classId, $this->teacherId, $from, $to);
        $this->assertSame(0, $res);

        // Số session không đổi: transaction đã rollback sạch sẽ
        $afterCount = (int) $this->db->count('db_lms_sessions', 'class_id = ?', array($this->classId));
        $this->assertSame($initialCount, $afterCount);
    }

    public function testEnsureUpcomingSessionStudentsBatchChunking()
    {
        $userSvc = new \Lms\UserService($this->db);
        $uniqueSuffix = bin2hex(random_bytes(4));
        for ($i = 0; $i < 22; $i++) {
            $uId = $userSvc->createUser('batch_std_' . $uniqueSuffix . '_' . $i, 'pass123', 'student');
            $this->db->insert('db_lms_students', array(
                'user_id' => $uId, 'student_code' => 'B' . substr($uniqueSuffix, 0, 3) . $i, 'full_name' => 'Batch Student ' . $i, 'status' => 'studying'
            ));
            $this->db->insert('db_lms_class_students', array(
                'class_id' => $this->classId, 'student_id' => $uId, 'status' => 'active'
            ));
        }

        // Tạo 10 session upcoming cho lớp
        for ($s = 1; $s <= 10; $s++) {
            $this->db->insert('db_lms_sessions', array(
                'class_id' => $this->classId, 'teacher_id' => $this->teacherId,
                'session_date' => date('Y-m-d', strtotime('+' . $s . ' days')),
                'start_time' => '19:00', 'end_time' => '20:30', 'status' => 'upcoming',
            ));
        }

        // > 200 bản ghi cần hydrate (22 học sinh x 10 buổi = 220 records)
        $created = $this->svc->ensureUpcomingSessionStudents(date('Y-m-d'), 4);
        $this->assertGreaterThanOrEqual(220, $created);

        // Chạy lại không tạo trùng (idempotent)
        $second = $this->svc->ensureUpcomingSessionStudents(date('Y-m-d'), 4);
        $this->assertSame(0, $second);
    }

    public function testBulkGenerateForClassesRollsBackClassOnInsertFailure()
    {
        $from = date('Y-m-d', strtotime('next monday'));
        $to   = date('Y-m-d', strtotime('+20 days', strtotime($from)));

        $testDbConfig = array(
            'host' => '127.0.0.1',
            'name' => getenv('LMS_TEST_DB') ?: 'phuongnamv_db_lms_test',
            'user' => 'root',
            'pass' => '',
        );

        $dbMock = new class($testDbConfig) extends \LmsDb {
            public $insertCount = 0;
            public function insert($table, array $data) {
                if ($table === 'db_lms_sessions') {
                    $this->insertCount++;
                    if ($this->insertCount === 3) {
                        return false;
                    }
                }
                return parent::insert($table, $data);
            }
        };

        $mockSvc = new SessionService($dbMock);
        $res = $mockSvc->bulkGenerateForClasses(array($this->classId), $from, $to);

        $this->assertSame(0, $res['total_created']);
        $this->assertSame(0, $res['classes_affected']);
        $this->assertSame(1, $res['errors']);

        // Xác nhận trong DB: các buổi đã insert trước đó được rollback sạch sẽ
        $count = (int) $this->db->count('db_lms_sessions', 'class_id = ?', array($this->classId));
        $this->assertSame(0, $count, 'Các session đã insert trước khi lỗi phải được rollback hoàn toàn.');
    }

    public function testEstimateUpcomingSessionStudentsQueryCountIsConstant()
    {
        $testDbConfig = array(
            'host' => '127.0.0.1',
            'name' => getenv('LMS_TEST_DB') ?: 'phuongnamv_db_lms_test',
            'user' => 'root',
            'pass' => '',
        );

        $dbSpy = new class($testDbConfig) extends \LmsDb {
            public $queryCount = 0;
            public function safeFetch($sql, array $params = array()) {
                $this->queryCount++;
                return parent::safeFetch($sql, $params);
            }
            public function safeFetchOne($sql, array $params = array()) {
                $this->queryCount++;
                return parent::safeFetchOne($sql, $params);
            }
        };

        $spySvc = new SessionService($dbSpy);
        $from = date('Y-m-d');
        $to   = date('Y-m-d', strtotime('+30 days'));

        $initialQueries = $dbSpy->queryCount;
        $count = $spySvc->estimateUpcomingSessionStudents($from, $to);
        $queriesRun = $dbSpy->queryCount - $initialQueries;

        // Tổng số query SQL khi chạy estimate là hằng số batch cố định <= 10
        $this->assertLessThanOrEqual(10, $queriesRun, 'Số lượng query phải là hằng số batch <= 10.');
        $this->assertGreaterThanOrEqual(0, $count);

        // Chạy tiếp với khoảng thời gian gấp 3 (+90 ngày), số câu query vẫn giữ nguyên không đổi
        $to90 = date('Y-m-d', strtotime('+90 days'));
        $queriesBefore90 = $dbSpy->queryCount;
        $count90 = $spySvc->estimateUpcomingSessionStudents($from, $to90);
        $queriesRun90 = $dbSpy->queryCount - $queriesBefore90;

        $this->assertSame($queriesRun, $queriesRun90, 'Số query phải hoàn toàn cố định, không tăng theo số ngày hoặc số lớp (triệt tiêu triệt để N+1).');
    }

    public function testEnsureSessionStudentsThrowsWhenSafeExecFails()
    {
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('+5 days')),
            'start_time'   => '18:00',
            'end_time'     => '19:30',
            'status'       => 'upcoming',
        ));
        $sessionId = (int) $this->db->insertId;

        $testDbConfig = array(
            'host' => '127.0.0.1',
            'name' => getenv('LMS_TEST_DB') ?: 'phuongnamv_db_lms_test',
            'user' => 'root',
            'pass' => '',
        );
        $dbFail = new class($testDbConfig) extends \LmsDb {
            public function safeExec($sql, array $params = array()) {
                if (stripos($sql, 'db_lms_session_students') !== false) {
                    return false;
                }
                return parent::safeExec($sql, $params);
            }
        };

        $failSvc = new SessionService($dbFail);

        // 1. Gọi độc lập: ném ngoại lệ, tự rollback và đóng transaction sạch sẽ
        $caught = false;
        try {
            $failSvc->ensureSessionStudents($sessionId);
        } catch (\RuntimeException $e) {
            $caught = true;
            $this->assertStringContainsString('Không thể tạo session_students.', $e->getMessage());
        }
        $this->assertTrue($caught, 'Phải ném RuntimeException khi batch insert thất bại');
        $this->assertFalse($dbFail->inTransaction(), 'Transaction nội bộ phải được rollback hoàn toàn');
        $this->assertSame(0, (int) $this->db->count('db_lms_session_students', 'session_id = ?', array($sessionId)));

        // 2. Gọi bên trong outer transaction: khi thất bại, caller bắt exception và rollback cả session vừa tạo
        $dbFail->beginTransaction();
        $outerCaught = false;
        $outerSessId = 0;
        try {
            $dbFail->insert('db_lms_sessions', array(
                'class_id'     => $this->classId,
                'teacher_id'   => $this->teacherId,
                'session_date' => date('Y-m-d', strtotime('+15 days')),
                'start_time'   => '18:00',
                'end_time'     => '19:30',
                'status'       => 'upcoming',
            ));
            $outerSessId = (int) $dbFail->insertId;
            $failSvc->ensureSessionStudents($outerSessId);
            $dbFail->commit();
        } catch (\RuntimeException $e) {
            $outerCaught = true;
            if ($dbFail->inTransaction()) {
                $dbFail->rollBack();
            }
        }
        $this->assertTrue($outerCaught);
        $this->assertFalse($dbFail->inTransaction());
        $this->assertSame(0, (int) $this->db->count('db_lms_sessions', 'id = ?', array($outerSessId)), 'Outer session phải được rollback khi ensureSessionStudents thất bại');
    }

    public function testUpdateLessonSummaryRollsBackWhenRecordFinishedSessionsFails()
    {
        $cycle = $this->db->safeFetchOne('select id from db_lms_course_cycles where class_id = ? and status = ?', array($this->classId, 'active'));
        $cycleId = !empty($cycle['id']) ? (int) $cycle['id'] : 0;

        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'cycle_id'     => $cycleId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d'),
            'start_time'   => '00:00',
            'end_time'     => '00:01',
            'status'       => 'upcoming',
        ));
        $sessionId = (int) $this->db->insertId;

        $testDbConfig = array(
            'host' => '127.0.0.1',
            'name' => getenv('LMS_TEST_DB') ?: 'phuongnamv_db_lms_test',
            'user' => 'root',
            'pass' => '',
        );
        $dbFail = new class($testDbConfig) extends \LmsDb {
            public function safeExec($sql, array $params = array()) {
                if (stripos($sql, 'db_lms_cycle_session_completions') !== false) {
                    return false;
                }
                return parent::safeExec($sql, $params);
            }
        };

        $failSvc = new SessionService($dbFail);
        $ok = $failSvc->updateLessonSummary($sessionId, $this->teacherId, array(
            'lesson_summary' => 'Tóm tắt buổi học bị lỗi ghi nhận cycle',
            'hw_content'     => 'BTVN',
        ));

        $this->assertFalse($ok, 'updateLessonSummary phải trả về false khi recordFinishedSessions thất bại');
        $this->assertFalse($dbFail->inTransaction(), 'Transaction phải được rollback hoàn toàn');

        $row = $this->db->safeFetchOne('select status, lesson_summary from db_lms_sessions where id = ?', array($sessionId));
        $this->assertSame('upcoming', (string) $row['status'], 'Trạng thái buổi học phải rollback về upcoming');
        $this->assertNull($row['lesson_summary'], 'Nội dung lesson_summary phải được rollback');
    }

    public function testEnsureSessionStudentsRespectsOuterTransactionAndIsIdempotent()
    {
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('+6 days')),
            'start_time'   => '18:00',
            'end_time'     => '19:30',
            'status'       => 'upcoming',
        ));
        $sessionId = (int) $this->db->insertId;

        // 1. Gọi trong outer transaction rồi rollback -> dữ liệu phải được rollback
        $this->db->beginTransaction();
        $countInTx = $this->svc->ensureSessionStudents($sessionId);
        $this->assertSame(1, $countInTx);
        $this->assertTrue($this->db->inTransaction(), 'Outer transaction vẫn phải mở');
        $this->db->rollBack();

        $this->assertSame(0, (int) $this->db->count('db_lms_session_students', 'session_id = ?', array($sessionId)));

        // 2. Gọi độc lập lần 1 -> tạo 1 row, lần 2 -> idempotent không tạo duplicate
        $c1 = $this->svc->ensureSessionStudents($sessionId);
        $c2 = $this->svc->ensureSessionStudents($sessionId);
        $this->assertSame(1, $c1);
        $this->assertSame(1, $c2);
        $this->assertSame(1, (int) $this->db->count('db_lms_session_students', 'session_id = ?', array($sessionId)));
    }

    public function testEditLessonSummaryAfterDeadlineWhenAlreadySubmittedOnTimeDoesNotTick()
    {
        $pastDate = date('Y-m-d', strtotime('-3 days'));
        $firstSubmittedAt = $pastDate . ' 21:00:00'; // Trước 12:00 trưa hôm sau
        $sessionId = $this->makeSession($pastDate);
        $this->db->update(
            'db_lms_sessions',
            array(
                'status'               => 'finished',
                'lesson_summary'       => 'Nhận xét ban đầu đúng hạn',
                'hw_content'           => 'BTVN ban đầu',
                'summary_submitted_at' => $firstSubmittedAt,
                'is_summary_late'      => 0,
            ),
            'id = ?',
            array($sessionId)
        );

        // Chỉnh sửa bổ sung sau deadline -> KHÔNG được phạt tick & giữ nguyên summary_submitted_at
        $ok = $this->svc->updateLessonSummary($sessionId, $this->teacherId, array(
            'lesson_summary' => 'Nhận xét đã chỉnh sửa bổ sung',
            'hw_content'     => 'BTVN ban đầu + bổ sung thêm bài 5',
        ));
        $this->assertTrue($ok);
        $this->assertFalse($this->svc->isLastUpdateLate());

        $row = $this->db->safeFetchOne(
            'select is_summary_late, summary_submitted_at, hw_content from db_lms_sessions where id = ?',
            array($sessionId)
        );
        $this->assertSame(0, (int) $row['is_summary_late']);
        $this->assertSame($firstSubmittedAt, (string) $row['summary_submitted_at']);
        $this->assertSame('BTVN ban đầu + bổ sung thêm bài 5', (string) $row['hw_content']);
        $this->assertSame(0, (int) $this->db->count('db_lms_violations', 'session_id = ?', array($sessionId)));
    }

    public function testGradeHomeworkAcceptsMoreThanFourFeedbackFilesUpToFifty()
    {
        $sessionId = $this->makeSession(date('Y-m-d'));
        $this->db->update('db_lms_sessions', array('status' => 'finished'), 'id = ?', array($sessionId));
        $this->db->insert('db_lms_session_students', array(
            'session_id'      => $sessionId,
            'student_id'      => $this->studentId,
            'hw_submitted_at' => date('Y-m-d H:i:s'),
            'status'          => 'submitted',
        ));
        $ssId = (int) $this->db->insertId;

        // 1x1 PNG hợp lệ để pass finfo MIME check — test đúng biên tối đa 50 file
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        $tmpFiles = array();
        $filesArr = array(
            'name'     => array(),
            'type'     => array(),
            'tmp_name' => array(),
            'error'    => array(),
            'size'     => array(),
        );
        for ($i = 1; $i <= 50; $i++) {
            $tmp = tempnam(sys_get_temp_dir(), 'lms_fb_');
            file_put_contents($tmp, $pngBytes);
            $tmpFiles[] = $tmp;
            $filesArr['name'][]     = 'cham_' . $i . '.png';
            $filesArr['type'][]     = 'image/png';
            $filesArr['tmp_name'][] = $tmp;
            $filesArr['error'][]    = UPLOAD_ERR_OK;
            $filesArr['size'][]     = strlen($pngBytes);
        }

        $savedPaths = array();
        try {
            $ok = $this->svc->gradeHomework($ssId, $this->teacherId, array(
                'teacher_feedback_text' => 'Đã chấm đủ 50 ảnh bài làm của con.',
            ), $filesArr, $sessionId);
            $this->assertTrue($ok, 'gradeHomework phải cho phép upload tối đa 50 file: ' . implode('; ', $this->svc->errors()));

            $row = $this->db->safeFetchOne('select teacher_feedback_files, status from db_lms_session_students where id = ?', array($ssId));
            $this->assertSame('graded', (string) $row['status']);
            $savedPaths = \Lms\UserService::decodeJsonArray($row['teacher_feedback_files']);
            $this->assertCount(50, $savedPaths);

            // Upload thêm file thứ 51 -> phải bị từ chối
            $extraTmp = tempnam(sys_get_temp_dir(), 'lms_fb51_');
            file_put_contents($extraTmp, $pngBytes);
            $tmpFiles[] = $extraTmp;
            $extraFile = array(
                'name'     => array('cham_51.png'),
                'type'     => array('image/png'),
                'tmp_name' => array($extraTmp),
                'error'    => array(UPLOAD_ERR_OK),
                'size'     => array(strlen($pngBytes)),
            );
            $ok51 = $this->svc->gradeHomework($ssId, $this->teacherId, array(
                'teacher_feedback_text' => 'Thử thêm file 51',
            ), $extraFile, $sessionId);
            $this->assertFalse($ok51, 'Vượt quá 50 file phải bị từ chối');
            $this->assertArrayHasKey('teacher_feedback_files', $this->svc->errors());
        } finally {
            foreach ($tmpFiles as $tmp) {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
            $baseDir = lms_upload_dir();
            if ($baseDir !== null) {
                foreach ($savedPaths as $rel) {
                    $full = $baseDir . '/' . ltrim((string) $rel, '/\\');
                    if (is_file($full)) {
                        @unlink($full);
                    }
                }
            }
        }
    }

    public function testAdminSessionDetailFormatsAuditHistoryDiff()
    {
        $sessionId = $this->makeSession(date('Y-m-d'));
        $this->assertTrue($this->svc->updateLessonSummary($sessionId, $this->teacherId, array(
            'lesson_summary' => 'Nhận xét lần 1',
            'hw_content'     => 'Làm bài 1-3',
        )));
        $this->assertTrue($this->svc->updateLessonSummary($sessionId, $this->teacherId, array(
            'lesson_summary' => 'Nhận xét lần 2 đã bổ sung',
            'hw_content'     => 'Làm bài 1-5',
        )));

        $reportSvc = new \Lms\AdminReportService($this->db);
        $detail = $reportSvc->sessionDetail($sessionId);
        $this->assertNotEmpty($detail['audit_logs']);

        $latest = $detail['audit_logs'][0];
        $this->assertSame('GV cập nhật Lesson Summary & BTVN', (string) $latest['action_label']);
        $this->assertNotEmpty($latest['changes']);

        $byField = array();
        foreach ($latest['changes'] as $ch) {
            $byField[$ch['field']] = $ch;
        }
        $this->assertArrayHasKey('hw_content', $byField);
        $this->assertSame('Làm bài 1-3', $byField['hw_content']['before']);
        $this->assertSame('Làm bài 1-5', $byField['hw_content']['after']);
        $this->assertArrayHasKey('lesson_summary', $byField);
        $this->assertSame('Nhận xét lần 1', $byField['lesson_summary']['before']);
        $this->assertSame('Nhận xét lần 2 đã bổ sung', $byField['lesson_summary']['after']);
    }

    public function testCalendarMissingHwKeepsRedCrossForLateSummary()
    {
        require_once dirname(__DIR__, 2) . '/lms/lib/lms_calendar.php';

        // BTVN-05: Buổi finished bị giao bổ sung trễ (is_summary_late = 1) vẫn hiện dấu đỏ X
        $this->assertTrue(lms_cal_missing_hw(array(
            'status'               => 'finished',
            'summary_submitted_at' => '2026-12-02 10:00:00',
            'hw_content'           => 'Bài tập đã bổ sung trễ',
            'is_summary_late'      => 1,
        )));
        $this->assertTrue(lms_cal_missing_hw(array(
            'status'               => 'finished',
            'summary_submitted_at' => '2026-12-02 10:00:00',
            'hw_content'           => 'Bài tập đã bổ sung trễ',
            'is_summary_late'      => 1,
        ), true));

        // Đúng hạn -> không bị missing
        $this->assertFalse(lms_cal_missing_hw(array(
            'status'               => 'finished',
            'summary_submitted_at' => '2026-11-30 21:00:00',
            'hw_content'           => 'Bài tập đúng hạn',
            'is_summary_late'      => 0,
        ), true));

        // Buổi upcoming -> không bị missing
        $this->assertFalse(lms_cal_missing_hw(array(
            'status'               => 'upcoming',
            'summary_submitted_at' => null,
            'is_summary_late'      => 0,
        )));
    }

    public function testComputeExpandedSessionIdsOnlyExpandsCurrentWeekAndCollapsesAllWhenEmpty()
    {
        require_once dirname(__DIR__, 2) . '/lms/lib/lms_calendar.php';

        // Reference date: Thứ 4 2026-12-02 -> tuần hiện tại là 2026-11-30 (Thứ 2) .. 2026-12-06 (CN)
        $sessions = array(
            array('id' => 10, 'session_date' => '2026-11-29', 'status' => 'finished'),
            array('id' => 11, 'session_date' => '2026-11-30', 'status' => 'finished'),
            array('id' => 12, 'session_date' => '2026-12-06', 'status' => 'upcoming'),
            array('id' => 13, 'session_date' => '2026-12-03', 'status' => 'cancelled'),
            array('id' => 14, 'session_date' => '2026-12-07', 'status' => 'upcoming'),
        );
        $expanded = lms_cal_compute_expanded_session_ids($sessions, '2026-12-02');
        $this->assertSame(array(11 => true, 12 => true), $expanded);

        // Nếu tuần hiện tại không có buổi nào -> thu gọn toàn bộ (mảng rỗng)
        $noCurrentWeek = array(
            array('id' => 20, 'session_date' => '2026-11-28', 'status' => 'finished'),
            array('id' => 21, 'session_date' => '2026-12-08', 'status' => 'upcoming'),
        );
        $this->assertSame(array(), lms_cal_compute_expanded_session_ids($noCurrentWeek, '2026-12-02'));

        // Heading định dạng Thứ x (dd/mm/yyyy) (+ khung giờ nếu trùng ngày)
        $s1 = array('session_date' => '2026-11-30', 'start_time' => '19:00:00', 'end_time' => '20:30:00');
        $this->assertSame('Thứ 2 (30/11/2026)', lms_cal_session_heading_date($s1, true, false));
        $this->assertSame('Thứ 2 (30/11/2026) (19:00 – 20:30)', lms_cal_session_heading_date($s1, true, true));
    }

    public function testUpdateLessonSummaryRecordsCustomClassPenaltyTicksAndSkipsWhenZero()
    {
        // BTVN-07: Lớp phạt 2 tick khi giao bài trễ
        $this->db->update('db_lms_classes', array('hw_deadline_ticks' => 2), 'id = ?', array($this->classId));
        $pastDate = date('Y-m-d', strtotime('-3 days'));
        $s1 = $this->makeSession($pastDate);

        $ok1 = $this->svc->updateLessonSummary($s1, $this->teacherId, array(
            'lesson_summary' => 'Giao bổ sung trễ (2 tick)',
            'hw_content'     => 'BTVN',
        ));
        $this->assertTrue($ok1);
        $this->assertTrue($this->svc->isLastUpdateLate());

        $v1 = $this->db->safeFetchOne('select tick_amount from db_lms_violations where session_id = ?', array($s1));
        $this->assertNotEmpty($v1);
        $this->assertSame(2, (int) $v1['tick_amount']);

        // Lớp cấu hình 0 tick -> không ghi nhận violation
        $this->db->update('db_lms_classes', array('hw_deadline_ticks' => 0), 'id = ?', array($this->classId));
        $s2 = $this->makeSession(date('Y-m-d', strtotime('-4 days')));
        $ok2 = $this->svc->updateLessonSummary($s2, $this->teacherId, array(
            'lesson_summary' => 'Giao bổ sung trễ (0 tick)',
            'hw_content'     => 'BTVN',
        ));
        $this->assertTrue($ok2);
        $this->assertSame(0, (int) $this->db->count('db_lms_violations', 'session_id = ?', array($s2)));
    }

    public function testComputeGradingDeadlineModesAndFallbackAndLateSubmission()
    {
        // BTVN-08: Lớp 1-1 chế độ before_next_session (00:00 trước buổi tiếp theo)
        $this->db->update(
            'db_lms_classes',
            array(
                'hw_check_mode'  => 'before_next_session',
                'hw_check_time'  => '00:00:00',
                'hw_check_hours' => 24,
            ),
            'id = ?',
            array($this->classId)
        );

        $s1 = $this->makeSession('2026-11-30');
        // Buổi ở giữa bị hủy -> phải bỏ qua
        $sCancelled = $this->makeSession('2026-12-02');
        $this->db->update('db_lms_sessions', array('status' => 'cancelled'), 'id = ?', array($sCancelled));
        // Buổi tiếp theo hợp lệ -> 2026-12-04
        $sNext = $this->makeSession('2026-12-04');

        $deadline = $this->svc->computeGradingDeadline(array(
            'class_id'             => $this->classId,
            'cycle_id'             => 0,
            'session_date'         => '2026-11-30',
            'hw_submitted_at'      => '2026-12-01 10:00:00',
            'hw_submission_status' => 'submitted_on_time',
            'hw_check_mode'        => 'before_next_session',
            'hw_check_time'        => '00:00:00',
            'hw_check_hours'       => 24,
        ));
        $this->assertSame('2026-12-04 00:00:00', $deadline);

        // Buổi cuối khóa (không có buổi kế tiếp sau 2026-12-04) -> fallback hw_submitted_at + 24h
        $lastDeadline = $this->svc->computeGradingDeadline(array(
            'class_id'             => $this->classId,
            'cycle_id'             => 0,
            'session_date'         => '2026-12-04',
            'hw_submitted_at'      => '2026-12-05 09:30:00',
            'hw_submission_status' => 'submitted_on_time',
            'hw_check_mode'        => 'before_next_session',
            'hw_check_time'        => '00:00:00',
            'hw_check_hours'       => 24,
        ));
        $this->assertSame('2026-12-06 09:30:00', $lastDeadline);

        // HS nộp trễ hạn (submitted_late) -> KHÔNG áp dụng hạn chấm phạt (null)
        $this->assertNull($this->svc->computeGradingDeadline(array(
            'class_id'             => $this->classId,
            'cycle_id'             => 0,
            'session_date'         => '2026-11-30',
            'hw_submitted_at'      => '2026-12-03 10:00:00',
            'hw_submission_status' => 'submitted_late',
            'hw_check_mode'        => 'before_next_session',
            'hw_check_time'        => '00:00:00',
        )));

        // gradeHomework cho bài nộp trễ hạn (dù đã quá nhiều ngày) -> is_graded_late = 0
        $this->db->insert('db_lms_session_students', array(
            'session_id'           => $s1,
            'student_id'           => $this->studentId,
            'hw_submitted_at'      => date('Y-m-d H:i:s', strtotime('-72 hours')),
            'hw_submission_status' => 'submitted_late',
            'status'               => 'submitted',
        ));
        $ssId = (int) $this->db->insertId;
        $this->assertTrue($this->svc->gradeHomework($ssId, $this->teacherId, array(
            'grade'                 => '15',
            'teacher_feedback_text' => 'Đã chấm bài nộp muộn',
        ), null, $s1));
        $ssAfter = $this->db->safeFetchOne('select is_graded_late from db_lms_session_students where id = ?', array($ssId));
        $this->assertSame(0, (int) $ssAfter['is_graded_late']);

        // Lớp nhóm (hours_after_submit) -> hw_submitted_at + 24h; disabled -> null
        $this->assertSame('2026-12-02 10:00:00', $this->svc->computeGradingDeadline(array(
            'hw_submitted_at'      => '2026-12-01 10:00:00',
            'hw_submission_status' => 'submitted_on_time',
            'hw_check_mode'        => 'hours_after_submit',
            'hw_check_hours'       => 24,
        )));
        $this->assertNull($this->svc->computeGradingDeadline(array(
            'hw_submitted_at'      => '2026-12-01 10:00:00',
            'hw_submission_status' => 'submitted_on_time',
            'hw_check_mode'        => 'disabled',
            'hw_check_hours'       => 24,
        )));

        // Đồng nhất giữa formatGradingDueLabel() và computeGradingDeadline()
        $dueBeforeNext = $this->svc->formatGradingDueLabel(array(
            'class_id'             => $this->classId,
            'cycle_id'             => 0,
            'session_date'         => '2026-11-30',
            'hw_submitted_at'      => '2026-12-01 10:00:00',
            'hw_submission_status' => 'submitted_on_time',
            'hw_check_mode'        => 'before_next_session',
            'hw_check_time'        => '00:00:00',
        ), strtotime('2026-12-02 00:00:00'));
        $this->assertSame('2026-12-04 00:00:00', $dueBeforeNext['deadline']);
        $this->assertFalse($dueBeforeNext['overdue']);
        $this->assertStringContainsString('00:00 04/12/2026', $dueBeforeNext['label']);

        $dueLateSub = $this->svc->formatGradingDueLabel(array(
            'class_id'             => $this->classId,
            'cycle_id'             => 0,
            'session_date'         => '2026-11-30',
            'hw_submitted_at'      => '2026-12-03 10:00:00',
            'hw_submission_status' => 'submitted_late',
            'hw_check_mode'        => 'before_next_session',
            'hw_check_time'        => '00:00:00',
        ));
        $this->assertNull($dueLateSub['deadline']);
        $this->assertFalse($dueLateSub['overdue']);
        $this->assertStringContainsString('không áp dụng hạn chấm phạt', $dueLateSub['label']);
    }

    public function testListWeekIncludesIsSummaryLateFlagForCalendar()
    {
        $monday = date('Y-m-d', strtotime('monday this week'));
        $sLate = $this->makeSession($monday);
        $this->db->update(
            'db_lms_sessions',
            array('status' => 'finished', 'summary_submitted_at' => date('Y-m-d H:i:s'), 'is_summary_late' => 1),
            'id = ?',
            array($sLate)
        );

        $map = $this->svc->listWeek($this->teacherId, $monday, 1);
        $this->assertArrayHasKey($monday, $map);
        $found = null;
        foreach ($map[$monday] as $row) {
            if ((int) $row['id'] === $sLate) {
                $found = $row;
                break;
            }
        }
        $this->assertNotNull($found);
        $this->assertSame(1, (int) $found['is_summary_late']);
    }

    public function testUploadOverflowAndDbFailureCleanUpOrphanFiles()
    {
        $sessionId = $this->makeSession(date('Y-m-d'));
        // Giả lập buổi học đã có sẵn 50 tệp đính kèm
        $existing50 = array();
        for ($i = 1; $i <= 50; $i++) {
            $existing50[] = 'hw/202612/existing_' . $i . '.png';
        }
        $this->db->update(
            'db_lms_sessions',
            array('hw_attached_files' => json_encode($existing50)),
            'id = ?',
            array($sessionId)
        );

        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        $listDirFiles = function ($dir) {
            if (!is_dir($dir)) {
                return array();
            }
            return array_values(array_diff(scandir($dir), array('.', '..')));
        };
        $monthDir = lms_upload_dir() . '/hw/' . date('Ym');
        $beforeFiles = $listDirFiles($monthDir);

        $tmp = tempnam(sys_get_temp_dir(), 'lms_ovf_');
        file_put_contents($tmp, $pngBytes);
        $extraFile = array(
            'name'     => array('overflow_51.png'),
            'type'     => array('image/png'),
            'tmp_name' => array($tmp),
            'error'    => array(UPLOAD_ERR_OK),
            'size'     => array(strlen($pngBytes)),
        );

        $ok = $this->svc->updateLessonSummary($sessionId, $this->teacherId, array(
            'lesson_summary' => 'Thử vượt 50 tệp',
            'hw_content'     => 'BTVN',
        ), $extraFile);
        if (is_file($tmp)) {
            @unlink($tmp);
        }

        $this->assertFalse($ok, 'Vượt quá 50 tệp sau khi merge phải bị từ chối');
        $this->assertArrayHasKey('hw_files', $this->svc->errors());

        // Tệp mới upload bị từ chối phải được cleanup sạch khỏi thư mục uploads/
        $afterFiles = $listDirFiles($monthDir);
        $this->assertSame($beforeFiles, $afterFiles, 'Không được để lại tệp mồ côi trên đĩa khi tổng file > 50');

        // Kiểm tra cleanup khi DB update thất bại trong gradeHomework()
        $this->db->insert('db_lms_session_students', array(
            'session_id'      => $sessionId,
            'student_id'      => $this->studentId,
            'hw_submitted_at' => date('Y-m-d H:i:s'),
            'status'          => 'submitted',
        ));
        $ssId = (int) $this->db->insertId;

        $testDbConfig = array(
            'host' => '127.0.0.1',
            'name' => getenv('LMS_TEST_DB') ?: 'phuongnamv_db_lms_test',
            'user' => 'root',
            'pass' => '',
        );
        $dbFail = new class($testDbConfig) extends \LmsDb {
            public function update($table, array $data, $where, array $params = array()) {
                if ($table === 'db_lms_session_students') {
                    return false;
                }
                return parent::update($table, $data, $where, $params);
            }
        };
        $failSvc = new SessionService($dbFail);

        $fbDir = lms_upload_dir() . '/feedback/' . date('Ym');
        $fbBefore = $listDirFiles($fbDir);

        $tmpFb = tempnam(sys_get_temp_dir(), 'lms_fbfail_');
        file_put_contents($tmpFb, $pngBytes);
        $fbFile = array(
            'name'     => array('fail_db.png'),
            'type'     => array('image/png'),
            'tmp_name' => array($tmpFb),
            'error'    => array(UPLOAD_ERR_OK),
            'size'     => array(strlen($pngBytes)),
        );
        $okFail = $failSvc->gradeHomework($ssId, $this->teacherId, array(
            'teacher_feedback_text' => 'DB fail test',
        ), $fbFile, $sessionId);
        if (is_file($tmpFb)) {
            @unlink($tmpFb);
        }

        $this->assertFalse($okFail);
        $fbAfter = $listDirFiles($fbDir);
        $this->assertSame($fbBefore, $fbAfter, 'Không được để lại tệp mồ côi khi DB update thất bại');
    }

    public function testHomeworkThreadMultiRoundAndUpdateHomeworkEntry()
    {
        $sessionId = $this->makeSession(date('Y-m-d'));
        $this->db->update('db_lms_sessions', array('status' => 'finished'), 'id = ?', array($sessionId));

        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        $makePngUpload = function ($filename) use ($pngBytes) {
            $tmp = tempnam(sys_get_temp_dir(), 'lms_p3_');
            file_put_contents($tmp, $pngBytes);
            return array(
                'tmp'  => $tmp,
                'file' => array(
                    'name'     => array($filename),
                    'type'     => array('image/png'),
                    'tmp_name' => array($tmp),
                    'error'    => array(UPLOAD_ERR_OK),
                    'size'     => array(strlen($pngBytes)),
                ),
            );
        };

        $tmpFiles = array();
        $createdUploads = array();
        try {
            $stuSvc = new \Lms\StudentCourseService($this->db);

            // 1. HV nộp lượt 1
            $uSub1 = $makePngUpload('sub1.png');
            $tmpFiles[] = $uSub1['tmp'];
            $this->assertTrue($stuSvc->submitHomework($sessionId, $this->studentId, $uSub1['file'], false, array(
                'cli'             => true,
                'submission_text' => 'Bài làm lần 1',
            )));

            $ssRow = $this->db->safeFetchOne(
                'select * from db_lms_session_students where session_id = ? and student_id = ? limit 1',
                array($sessionId, $this->studentId)
            );
            $ssId = (int) $ssRow['id'];

            // 2. GV chấm lượt 1
            $uFb1 = $makePngUpload('fb1.png');
            $tmpFiles[] = $uFb1['tmp'];
            $this->assertTrue($this->svc->gradeHomework($ssId, $this->teacherId, array(
                'teacher_feedback_text' => 'Nhận xét lần 1: sửa câu 2.',
            ), $uFb1['file'], $sessionId));

            $afterGrade1 = $this->db->safeFetchOne(
                'select hw_graded_at, is_graded_late, teacher_feedback_files from db_lms_session_students where id = ?',
                array($ssId)
            );
            $firstGradedAt   = (string) $afterGrade1['hw_graded_at'];
            $firstGradedLate = (int) $afterGrade1['is_graded_late'];
            $fb1Files        = \Lms\UserService::decodeJsonArray($afterGrade1['teacher_feedback_files']);
            $this->assertCount(1, $fb1Files);

            // 2b. Trước khi HV nộp bài sửa lần 2: GV ĐƯỢC PHÉP chỉnh sửa nhận xét lần 1
            $entriesAfterG1 = $this->svc->listHomeworkEntries($sessionId, $this->studentId);
            $this->assertCount(2, $entriesAfterG1);
            $fb1PreRevId = (int) $entriesAfterG1[1]['id'];
            $this->assertTrue($this->svc->updateHomeworkEntry($fb1PreRevId, $this->teacherId, array(
                'content' => 'Nhận xét lần 1: sửa câu 2 (đã sửa trước khi HV nộp lại).',
            )));

            // 3. HV nộp bài sửa lần 2
            $uSub2 = $makePngUpload('sub2.png');
            $tmpFiles[] = $uSub2['tmp'];
            $this->assertTrue($stuSvc->submitHomework($sessionId, $this->studentId, $uSub2['file'], false, array(
                'cli'             => true,
                'submission_text' => 'Con nộp bài sửa lần 2',
            )));

            // 4. GV chấm bài sửa lần 2 -> phải tạo lượt feedback round_no = 2 và giữ nguyên hw_graded_at / is_graded_late lượt 1
            $uFb2 = $makePngUpload('fb2.png');
            $tmpFiles[] = $uFb2['tmp'];
            $this->assertTrue($this->svc->gradeHomework($ssId, $this->teacherId, array(
                'teacher_feedback_text' => 'Nhận xét lần 2: làm tốt rồi!',
            ), $uFb2['file'], $sessionId));

            $afterGrade2 = $this->db->safeFetchOne(
                'select status, hw_graded_at, is_graded_late, teacher_feedback_text, teacher_feedback_files from db_lms_session_students where id = ?',
                array($ssId)
            );
            $this->assertSame('graded', (string) $afterGrade2['status']);
            $this->assertSame($firstGradedAt, (string) $afterGrade2['hw_graded_at']);
            $this->assertSame($firstGradedLate, (int) $afterGrade2['is_graded_late']);
            $this->assertSame('Nhận xét lần 2: làm tốt rồi!', (string) $afterGrade2['teacher_feedback_text']);

            $fb2Files = \Lms\UserService::decodeJsonArray($afterGrade2['teacher_feedback_files']);
            $this->assertCount(1, $fb2Files, 'Đợt chấm 2 phải có ngân sách file độc lập, không trộn lẫn file đợt 1');
            $this->assertNotSame($fb1Files[0], $fb2Files[0]);

            // 5. listSessionStudentsForGrading phải preload sẵn homework_entries (4 lượt theo thứ tự thời gian)
            $gradingRows = $this->svc->listSessionStudentsForGrading($sessionId, $this->teacherId);
            $this->assertCount(1, $gradingRows);
            $entries = $gradingRows[0]['homework_entries'];
            $this->assertCount(4, $entries);
            $this->assertSame(array('submission', 'feedback', 'submission', 'feedback'), array_column($entries, 'entry_type'));
            $this->assertSame(array(1, 1, 2, 2), array_column($entries, 'round_no'));

            foreach ($entries as $e) {
                foreach ($e['files'] as $p) {
                    $createdUploads[] = $p;
                }
            }

            $sub1EntryId = (int) $entries[0]['id'];
            $fb1EntryId  = (int) $entries[1]['id'];
            $fb2EntryId  = (int) $entries[3]['id'];

            // 6. GV chỉnh sửa lượt feedback 2 (lượt mới nhất): đổi text, xoá file cũ, thêm file mới -> đồng bộ session_students
            $uFb2Edit = $makePngUpload('fb2_edit.png');
            $tmpFiles[] = $uFb2Edit['tmp'];
            $okEdit2 = $this->svc->updateHomeworkEntry($fb2EntryId, $this->teacherId, array(
                'content'      => 'Nhận xét lần 2 (đã chỉnh sửa)',
                'remove_files' => array($fb2Files[0]),
            ), $uFb2Edit['file']);
            $this->assertTrue($okEdit2, implode('; ', $this->svc->errors()));

            $ssSynced = $this->db->safeFetchOne(
                'select teacher_feedback_text, teacher_feedback_files from db_lms_session_students where id = ?',
                array($ssId)
            );
            $this->assertSame('Nhận xét lần 2 (đã chỉnh sửa)', (string) $ssSynced['teacher_feedback_text']);
            $fb2EditedFiles = \Lms\UserService::decodeJsonArray($ssSynced['teacher_feedback_files']);
            $this->assertCount(1, $fb2EditedFiles);
            $this->assertNotSame($fb2Files[0], $fb2EditedFiles[0]);
            $createdUploads[] = $fb2EditedFiles[0];

            $auditCnt = (int) $this->db->count(
                'db_lms_audit_logs',
                'action = ? and target_type = ? and target_id = ?',
                array('update_homework_entry', 'homework_entries', $fb2EntryId)
            );
            $this->assertSame(1, $auditCnt);

            // 7. GV thử chỉnh sửa lượt feedback 1 (sau khi HV đã nộp bài sửa lần 2) -> PHẢI BỊ CHẶN!
            $okEdit1 = $this->svc->updateHomeworkEntry($fb1EntryId, $this->teacherId, array(
                'content' => 'Cố sửa lại nhận xét lần 1 sau khi HV đã nộp bài sửa',
            ));
            $this->assertFalse($okEdit1, 'Không được cho GV sửa nhận xét cũ sau khi HV đã nộp bài sửa mới');
            $this->assertArrayHasKey('entry_id', $this->svc->errors());
            $this->assertStringContainsString('học sinh đã nộp lại bài sửa', (string) $this->svc->errors()['entry_id']);

            $fb1After = $this->db->safeFetchOne('select content from db_lms_homework_entries where id = ?', array($fb1EntryId));
            $this->assertSame('Nhận xét lần 1: sửa câu 2 (đã sửa trước khi HV nộp lại).', (string) $fb1After['content']);

            $ssStillLatest = $this->db->safeFetchOne('select teacher_feedback_text from db_lms_session_students where id = ?', array($ssId));
            $this->assertSame('Nhận xét lần 2 (đã chỉnh sửa)', (string) $ssStillLatest['teacher_feedback_text']);

            // 8. Các ràng buộc bảo mật của updateHomeworkEntry()
            // 8a. Không cho sửa lượt submission của HV
            $this->assertFalse($this->svc->updateHomeworkEntry($sub1EntryId, $this->teacherId, array('content' => 'Hack HV')));
            // 8b. Không cho GV khác lớp sửa
            $otherTeacherId = (new \Lms\UserService($this->db))->createUser('gv_other_p3', 'matkhau123', 'teacher');
            $this->assertFalse($this->svc->updateHomeworkEntry($fb2EntryId, $otherTeacherId, array('content' => 'Hack GV khác')));
            // 8c. Không cho xoá sạch cả text lẫn file
            $this->assertFalse($this->svc->updateHomeworkEntry($fb2EntryId, $this->teacherId, array(
                'content'      => '',
                'remove_files' => $fb2EditedFiles,
            )));

            // 9. Kiểm tra fallback cho dữ liệu legacy không có dòng trong db_lms_homework_entries
            $legacySessionId = $this->makeSession(date('Y-m-d', strtotime('-1 day')));
            $this->db->insert('db_lms_session_students', array(
                'session_id'            => $legacySessionId,
                'student_id'            => $this->studentId,
                'hw_submission_files'   => json_encode(array('hw/202611/legacy_sub.pdf')),
                'hw_submitted_at'       => date('Y-m-d H:i:s', strtotime('-1 day')),
                'teacher_feedback_text' => 'Legacy feedback',
                'hw_graded_at'          => date('Y-m-d H:i:s', strtotime('-12 hours')),
                'status'                => 'graded',
            ));
            $legacyEntries = $this->svc->listHomeworkEntries($legacySessionId, $this->studentId);
            $this->assertCount(2, $legacyEntries);
            $this->assertTrue(!empty($legacyEntries[0]['is_legacy_fallback']));
            $this->assertSame('Legacy feedback', $legacyEntries[1]['content']);
        } finally {
            foreach ($tmpFiles as $tmp) {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
            if (!empty($createdUploads)) {
                lms_delete_uploaded_files($createdUploads);
            }
        }
    }
}
