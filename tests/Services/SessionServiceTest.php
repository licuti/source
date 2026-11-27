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
}
