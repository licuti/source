<?php
namespace Tests\Services;

use Lms\ClassService;
use Lms\CourseCycleService;
use Lms\SessionService;
use Tests\LmsTestCase;

class CourseCycleServiceTest extends LmsTestCase
{
    private $programId;
    private $subjectId;
    private $teacherId;
    private $studentId;
    private $classId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->insert('db_lms_programs', array('name' => 'Cycle program'));
        $this->programId = (int) $this->db->insertId;
        $this->db->insert('db_lms_subjects', array('program_id' => $this->programId, 'name' => 'Cycle subject'));
        $this->subjectId = (int) $this->db->insertId;
        $this->db->insert('db_lms_topics', array('subject_id' => $this->subjectId, 'name' => 'Cycle topic 1', 'max_sessions' => 1, 'order_index' => 1));
        $topic1 = (int) $this->db->insertId;
        $this->db->insert('db_lms_topics', array('subject_id' => $this->subjectId, 'name' => 'Cycle topic 2', 'max_sessions' => 1, 'order_index' => 2));
        $topic2 = (int) $this->db->insertId;
        $users = new \Lms\UserService($this->db);
        $this->teacherId = $users->createUser('cycle_teacher', 'password123', 'teacher');
        $this->db->insert('db_lms_teachers', array('user_id' => $this->teacherId, 'teacher_code' => 'CYC01', 'full_name' => 'Cycle Teacher', 'status' => 'active', 'max_classes' => 10));
        $this->studentId = $users->createUser('cycle_student', 'password123', 'student');
        $this->db->insert('db_lms_students', array('user_id' => $this->studentId, 'student_code' => 'CYC01', 'full_name' => 'Cycle Student', 'status' => 'studying'));
        $clsSvc = new ClassService($this->db);
        $this->classId = $clsSvc->createClass(array(
            'program_id' => $this->programId, 'subject_id' => $this->subjectId, 'teacher_id' => $this->teacherId,
            'class_type' => 'one_on_one', 'name' => 'Cycle class', 'total_sessions' => 2,
            'student_ids' => array($this->studentId), 'topic_ids' => array($topic1, $topic2),
        ));
        $this->assertGreaterThan(0, $this->classId);
    }

    public function testInitialCycleSeedsFirstTopicOnlyUnlocked()
    {
        $cycle = $this->db->safeFetchOne('select id from db_lms_course_cycles where class_id = ?', array($this->classId));
        $rows = $this->db->safeFetch('select status from db_lms_cycle_student_topics where cycle_id = ? and student_id = ? order by id', array($cycle['id'], $this->studentId));
        $this->assertSame(array('unlocked', 'locked'), array_column($rows, 'status'));
    }

    public function testDemoDatabaseWithoutTopicsCreatesNoUnlocksUntilCurriculumExists()
    {
        $this->db->insert('db_lms_subjects', array('program_id' => $this->programId, 'name' => 'Empty curriculum subject'));
        $emptySubjectId = (int) $this->db->insertId;
        $emptyClassId = (new ClassService($this->db))->createClass(array(
            'program_id' => $this->programId,
            'subject_id' => $emptySubjectId,
            'teacher_id' => $this->teacherId,
            'class_type' => 'one_on_one',
            'name' => 'Class awaiting curriculum',
            'total_sessions' => 1,
            'student_ids' => array($this->studentId),
        ));
        $this->assertGreaterThan(0, $emptyClassId);
        $cycleSvc = new CourseCycleService($this->db);
        $cycleId = $cycleSvc->resolveActiveCycleId($emptyClassId);
        $this->assertSame(0, (int) $this->db->count('db_lms_cycle_topics', 'cycle_id = ?', array($cycleId)));
        $this->assertSame(0, (int) $this->db->count('db_lms_cycle_student_topics', 'cycle_id = ?', array($cycleId)));

        $this->db->insert('db_lms_topics', array(
            'subject_id' => $emptySubjectId,
            'name' => 'Temporary curriculum topic 1',
            'max_sessions' => 1,
            'order_index' => 1,
        ));
        $topicId = (int) $this->db->insertId;
        $this->db->insert('db_lms_cycle_topics', array(
            'cycle_id' => $cycleId, 'topic_id' => $topicId,
            'order_index' => 1, 'max_sessions' => 1,
        ));
        $this->db->insert('db_lms_cycle_student_topics', array(
            'cycle_id' => $cycleId, 'student_id' => $this->studentId, 'topic_id' => $topicId,
            'status' => 'unlocked', 'unlocked_at' => date('Y-m-d H:i:s'), 'unlock_reason' => 'smoke fixture',
        ));
        $courseSvc = new \Lms\StudentCourseService($this->db);
        $data = $courseSvc->listTopicsForClass($emptyClassId, $this->studentId);
        $this->assertCount(1, $data['topics']);
        $this->assertSame($topicId, (int) $data['topics'][0]['id']);
        $this->assertSame('unlocked', $data['topics'][0]['unlock_status']);
    }

    public function testCannotCreateSecondCycleUntilCurrentClosed()
    {
        $svc = new CourseCycleService($this->db);
        $id = $svc->createCycleFromClass($this->classId, array('start_date' => date('Y-m-d'), 'total_sessions' => 2));
        $this->assertSame(0, $id);
        $this->assertArrayHasKey('cycle', $svc->errors());
    }

    public function testCloseThenCreateNextCycleKeepsSnapshotsSeparate()
    {
        $svc = new CourseCycleService($this->db);
        $cycle1 = $svc->resolveActiveCycleId($this->classId);
        $this->assertTrue($svc->closeCycle($cycle1));
        $cycle2 = $svc->createCycleFromClass($this->classId, array('start_date' => date('Y-m-d'), 'total_sessions' => 2));
        $this->assertGreaterThan(0, $cycle2);
        $this->assertNotSame((int) $cycle1, (int) $cycle2);
        $this->assertSame(1, (int) $this->db->count('db_lms_cycle_students', 'cycle_id = ?', array($cycle2)));
    }

    public function testFinishedCycleSessionConsumesAllowanceOnlyOnce()
    {
        $cycleId = (new CourseCycleService($this->db))->resolveActiveCycleId($this->classId);
        $this->db->insert('db_lms_sessions', array(
            'class_id' => $this->classId,
            'cycle_id' => $cycleId,
            'teacher_id' => $this->teacherId,
            'session_date' => date('Y-m-d'),
            'start_time' => '19:00',
            'end_time' => '20:00',
            'status' => 'finished',
        ));
        $sessionId = (int) $this->db->insertId;
        $svc = new CourseCycleService($this->db);
        $this->assertSame(1, $svc->recordFinishedSessions(array($sessionId)));
        $this->assertSame(0, $svc->recordFinishedSessions(array($sessionId)));
        $cycle = $this->db->safeFetchOne('select remaining_sessions from db_lms_course_cycles where id = ?', array($cycleId));
        $this->assertSame(1, (int) $cycle['remaining_sessions']);
    }

    public function testFinishedSessionClosesCycleWhenAllowanceReachesZero()
    {
        $cycleId = (new CourseCycleService($this->db))->resolveActiveCycleId($this->classId);
        $this->db->update('db_lms_course_cycles', array('total_sessions' => 1, 'remaining_sessions' => 1), 'id = ?', array($cycleId));
        $this->db->insert('db_lms_sessions', array(
            'class_id' => $this->classId,
            'cycle_id' => $cycleId,
            'teacher_id' => $this->teacherId,
            'session_date' => date('Y-m-d'),
            'start_time' => '20:00',
            'end_time' => '21:00',
            'status' => 'finished',
        ));
        (new CourseCycleService($this->db))->recordFinishedSessions(array((int) $this->db->insertId));
        $cycle = $this->db->safeFetchOne('select status, remaining_sessions from db_lms_course_cycles where id = ?', array($cycleId));
        $this->assertSame('completed', (string) $cycle['status']);
        $this->assertSame(0, (int) $cycle['remaining_sessions']);
    }

    public function testCycleSessionGenerationRespectsTotalSessionLimit()
    {
        $cycleId = (new CourseCycleService($this->db))->resolveActiveCycleId($this->classId);
        $start = date('Y-m-d');
        $end = date('Y-m-d', strtotime('+8 weeks', strtotime($start)));
        $svc = new SessionService($this->db);
        $created = $svc->generateForCycle($this->classId, $cycleId, $this->teacherId, $start, $end);
        $this->assertLessThanOrEqual(2, $created);
        $this->assertSame($created, (int) $this->db->count('db_lms_sessions', 'cycle_id = ?', array($cycleId)));
    }

    public function testEnrollStudentInActiveCycleIsIdempotent()
    {
        $svc = new CourseCycleService($this->db);
        $this->assertTrue($svc->enrollStudentInActiveCycle($this->classId, $this->studentId));
        $cycleId = $svc->resolveActiveCycleId($this->classId);
        $this->assertSame(1, (int) $this->db->count('db_lms_cycle_students', 'cycle_id = ? and student_id = ?', array($cycleId, $this->studentId)));
        $this->assertSame(2, (int) $this->db->count('db_lms_cycle_student_topics', 'cycle_id = ? and student_id = ?', array($cycleId, $this->studentId)));
    }

    public function testTeacherUnlocksNextTopicOnlyAfterRequiredFinishedSessions()
    {
        $svc = new CourseCycleService($this->db);
        $cycleId = $svc->resolveActiveCycleId($this->classId);
        $this->assertFalse($svc->teacherUnlockNextTopic($this->classId, $cycleId, $this->studentId, $this->teacherId));

        $this->db->insert('db_lms_sessions', array(
            'class_id' => $this->classId, 'cycle_id' => $cycleId, 'teacher_id' => $this->teacherId,
            'session_date' => date('Y-m-d'), 'start_time' => '17:00', 'end_time' => '18:00',
            'status' => 'finished', 'topic_id' => (int) $this->db->safeFetchOne(
                'select topic_id from db_lms_cycle_topics where cycle_id = ? order by order_index limit 1', array($cycleId)
            )['topic_id'],
        ));
        $this->assertTrue($svc->teacherUnlockNextTopic($this->classId, $cycleId, $this->studentId, $this->teacherId));
        $states = $this->db->safeFetch(
            'select st.status from db_lms_cycle_student_topics st join db_lms_cycle_topics ct'
            . ' on ct.cycle_id = st.cycle_id and ct.topic_id = st.topic_id'
            . ' where st.cycle_id = ? and st.student_id = ? order by ct.order_index',
            array($cycleId, $this->studentId)
        );
        $this->assertSame(array('unlocked', 'unlocked'), array_column($states, 'status'));
    }

    public function testGradeTestSubmissionRejectsStudentOutsideTestClass()
    {
        $svc = new CourseCycleService($this->db);
        $cycleId = $svc->resolveActiveCycleId($this->classId);
        $topic = $this->db->safeFetchOne('select id from db_lms_topics where subject_id = ? order by id limit 1', array($this->subjectId));

        $this->db->insert('db_lms_tests', array(
            'class_id'  => $this->classId,
            'cycle_id'  => $cycleId,
            'topic_id'  => (int) $topic['id'],
            'test_type' => 'test',
            'title'     => 'BOLA test',
            'deadline'  => date('Y-m-d 23:59:59', strtotime('+3 days')),
            'max_score' => 20,
            'status'    => 'published',
        ));
        $testId = (int) $this->db->insertId;

        $users = new \Lms\UserService($this->db);
        $outsiderId = $users->createUser('outsider_student', 'password123', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id' => $outsiderId, 'student_code' => 'OUT01', 'full_name' => 'Outsider', 'status' => 'studying',
        ));

        // Học viên ngoài lớp: bị chặn, không tạo submission
        $this->assertFalse($svc->gradeTestSubmission($testId, $outsiderId, $this->teacherId, array('score_x' => '10')));
        $this->assertArrayHasKey('system', $svc->errors());
        $this->assertSame(0, (int) $this->db->count('db_lms_test_submissions', 'test_id = ? and student_id = ?', array($testId, $outsiderId)));

        // Học viên thuộc lớp nhưng chưa nộp bài: không tạo fake submission, báo lỗi
        $this->assertFalse($svc->gradeTestSubmission($testId, $this->studentId, $this->teacherId, array('score_x' => '15')));
        $this->assertArrayHasKey('submission', $svc->errors());
        $this->assertSame(0, (int) $this->db->count('db_lms_test_submissions', 'test_id = ? and student_id = ?', array($testId, $this->studentId)));

        // Giả lập học viên đã nộp bài
        $this->db->insert('db_lms_test_submissions', array(
            'test_id' => $testId,
            'student_id' => $this->studentId,
            'submission_status' => 'submitted_on_time',
            'submitted_at' => date('Y-m-d H:i:s'),
        ));

        // Học viên thuộc lớp đã nộp bài: chấm thành công, chuyển status thành graded
        $this->assertTrue($svc->gradeTestSubmission($testId, $this->studentId, $this->teacherId, array('score_x' => '15')));
        $this->assertSame(1, (int) $this->db->count('db_lms_test_submissions', 'test_id = ? and student_id = ?', array($testId, $this->studentId)));
        $sub = $this->db->safeFetchOne('select * from db_lms_test_submissions where test_id = ? and student_id = ?', array($testId, $this->studentId));
        $this->assertSame('graded', $sub['submission_status']);
        $this->assertNotEmpty($sub['graded_at']);
        $this->assertEquals(15.0, (float) $sub['score_x']);
    }

    public function testClosedCycleDataIsNotResolvedAsActiveStudentClass()
    {
        $svc = new CourseCycleService($this->db);
        $cycle1 = $svc->resolveActiveCycleId($this->classId);
        // Chu kỳ bị hủy (cancelled) phải ẩn khỏi danh sách lớp của học viên
        $this->assertTrue($svc->closeCycle($cycle1, 'cancelled'));
        $studentCourse = new \Lms\StudentCourseService($this->db);
        $this->assertSame(array(), $studentCourse->listMyClasses($this->studentId));
    }

    public function testCompletedCycleRemainsVisibleForStudentAndTeacherAfterLastSessionHomework()
    {
        $svc = new CourseCycleService($this->db);
        $cycleId = $svc->resolveActiveCycleId($this->classId);
        $this->db->update(
            'db_lms_course_cycles',
            array('total_sessions' => 1, 'remaining_sessions' => 1),
            'id = ?',
            array($cycleId)
        );
        $this->db->update(
            'db_lms_classes',
            array('total_sessions' => 1, 'remaining_sessions' => 1),
            'id = ?',
            array($this->classId)
        );

        $topic = $this->db->safeFetchOne(
            'select topic_id from db_lms_cycle_topics where cycle_id = ? order by order_index limit 1',
            array($cycleId)
        );
        $topicId = (int) $topic['topic_id'];

        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'cycle_id'     => $cycleId,
            'teacher_id'   => $this->teacherId,
            'session_date' => $yesterday,
            'start_time'   => '18:00:00',
            'end_time'     => '19:30:00',
            'status'       => 'upcoming',
        ));
        $sessionId = (int) $this->db->insertId;
        $this->db->insert('db_lms_session_students', array(
            'session_id' => $sessionId,
            'student_id' => $this->studentId,
            'hw_submission_status' => 'not_submitted',
        ));

        // GV giao BTVN + lesson summary cho buổi cuối → cycle tự động chuyển sang completed
        $sessionSvc = new SessionService($this->db);
        $ok = $sessionSvc->updateLessonSummary($sessionId, $this->teacherId, array(
            'topic_ids'      => array($topicId),
            'lesson_summary' => 'Tổng kết buổi cuối khóa học',
            'hw_content'     => 'Làm bài tập ôn tập cuối khóa',
        ));
        $this->assertTrue($ok);

        $cycleRow = $this->db->safeFetchOne('select status, remaining_sessions from db_lms_course_cycles where id = ?', array($cycleId));
        $this->assertSame('completed', (string) $cycleRow['status']);
        $this->assertSame(0, (int) $cycleRow['remaining_sessions']);

        // 1) Học viên VẪN thấy lớp học, xem được chi tiết lớp & Lesson Summary / BTVN
        $studentCourse = new \Lms\StudentCourseService($this->db);
        $classes = $studentCourse->listMyClasses($this->studentId);
        $this->assertCount(1, $classes);
        $this->assertSame((int) $this->classId, (int) $classes[0]['id']);
        $this->assertSame('completed', (string) $classes[0]['cycle_status']);

        $clsDetail = $studentCourse->getClassForStudent($this->classId, $this->studentId);
        $this->assertNotNull($clsDetail);
        $this->assertSame($cycleId, (int) $clsDetail['cycle_id']);

        $sessDetail = $studentCourse->getSessionForStudent($sessionId, $this->studentId);
        $this->assertNotNull($sessDetail);
        $this->assertSame('Tổng kết buổi cuối khóa học', (string) $sessDetail['lesson_summary']);
        $this->assertSame('Làm bài tập ôn tập cuối khóa', (string) $sessDetail['hw_content']);

        // 2) Giáo viên VẪN mở được trang chi tiết học viên với đầy đủ ViewModel (lộ trình + buổi học)
        $detail = $svc->teacherCourseDetail($this->classId, $this->studentId, $this->teacherId);
        $this->assertNotEmpty($detail);
        $this->assertNotEmpty($detail['topic_groups']);
        $this->assertNotEmpty($detail['topic_name_map']);
        $this->assertArrayHasKey('tests_by_topic', $detail);
        $this->assertArrayHasKey('topic_tests', $detail);
        $this->assertNotEmpty($detail['visible_sessions']);
        $visibleIds = array_map('intval', array_column($detail['visible_sessions'], 'id'));
        $this->assertContains($sessionId, $visibleIds);
    }

    public function testListMyClassesReturnsOnlyLatestActiveCycleWithoutDuplicates()
    {
        $svc = new CourseCycleService($this->db);
        $cycle1 = $svc->resolveActiveCycleId($this->classId);
        $this->assertTrue($svc->closeCycle($cycle1, 'completed'));
        $cycle2 = $svc->createCycleFromClass($this->classId, array(
            'start_date' => date('Y-m-d'),
            'total_sessions' => 4,
        ));
        $this->assertGreaterThan(0, $cycle2);

        $studentCourse = new \Lms\StudentCourseService($this->db);
        $classes = $studentCourse->listMyClasses($this->studentId);
        $this->assertCount(1, $classes);
        $this->assertSame((int) $cycle2, (int) $classes[0]['cycle_id']);
        $this->assertSame('active', (string) $classes[0]['cycle_status']);
    }

    public function testCycleMigrationBackfillStatementsAreIdempotentForLegacyClass()
    {
        $this->db->safeExec('delete from db_lms_course_cycles where class_id = ?', array($this->classId));
        $this->db->insert('db_lms_sessions', array(
            'class_id' => $this->classId, 'teacher_id' => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('-1 day')), 'start_time' => '17:00',
            'end_time' => '18:00', 'status' => 'finished',
        ));

        $this->db->safeExec(
            'insert into db_lms_course_cycles (class_id, cycle_no, name, status, teacher_id, price_per_session, total_sessions, remaining_sessions)'
            . ' select c.id, 1, ?, ?, c.teacher_id, c.price_per_session, c.total_sessions, c.remaining_sessions'
            . ' from db_lms_classes c left join db_lms_course_cycles cc on cc.class_id=c.id and cc.cycle_no=1'
            . ' where c.id=? and cc.id is null',
            array('Khóa 1', 'active', $this->classId)
        );
        $cycle = $this->db->safeFetchOne('select id, remaining_sessions from db_lms_course_cycles where class_id = ?', array($this->classId));
        $this->assertNotEmpty($cycle);
        $cycleId = (int) $cycle['id'];
        $this->db->safeExec('update db_lms_sessions set cycle_id = ? where class_id = ? and cycle_id is null', array($cycleId, $this->classId));
        $this->db->safeExec(
            'insert ignore into db_lms_cycle_session_completions (session_id, cycle_id)'
            . ' select id, cycle_id from db_lms_sessions where class_id=? and cycle_id=? and status=?',
            array($this->classId, $cycleId, 'finished')
        );
        $this->db->safeExec('update db_lms_course_cycles set remaining_sessions=GREATEST(0,total_sessions-(select count(*) from db_lms_cycle_session_completions x where x.cycle_id=db_lms_course_cycles.id)) where id=?', array($cycleId));
        $this->db->safeExec('update db_lms_sessions set cycle_id = ? where class_id = ? and cycle_id is null', array($cycleId, $this->classId));
        $this->db->safeExec(
            'insert ignore into db_lms_cycle_session_completions (session_id, cycle_id)'
            . ' select id, cycle_id from db_lms_sessions where class_id=? and cycle_id=? and status=?',
            array($this->classId, $cycleId, 'finished')
        );
        $cycle = $this->db->safeFetchOne('select remaining_sessions from db_lms_course_cycles where id = ?', array($cycleId));
        $this->assertSame(1, (int) $this->db->count('db_lms_course_cycles', 'class_id = ?', array($this->classId)));
        $this->assertSame(1, (int) $this->db->count('db_lms_cycle_session_completions', 'cycle_id = ?', array($cycleId)));
        $this->assertSame(1, (int) $cycle['remaining_sessions']);
    }

    public function testTeacherGradingRejectsOutsiderEvenIfSubmissionRowExists()
    {
        $cycleSvc = new CourseCycleService($this->db);
        $cycles = $cycleSvc->listCyclesForClass($this->classId);
        $this->assertNotEmpty($cycles);
        $cycleId = (int) $cycles[0]['id'];

        // Tạo bài test thuộc cycle này
        $this->db->insert('db_lms_tests', array(
            'class_id'   => $this->classId,
            'cycle_id'   => $cycleId,
            'topic_id'   => 1,
            'test_type'  => 'test',
            'title'      => 'Test 1',
            'max_score'  => 20.0,
            'deadline'   => '2026-12-01',
            'status'     => 'active',
            'created_by' => $this->teacherId,
        ));
        $testId = (int) $this->db->insertId;

        // Tạo một học viên ngoài lớp (outsider)
        $users = new \Lms\UserService($this->db);
        $outsiderStudentId = $users->createUser('outsider_student', 'password123', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id'      => $outsiderStudentId,
            'student_code' => 'OUT01',
            'full_name'    => 'Outsider Student',
            'status'       => 'studying',
        ));

        // Giả lập một submission cũ đã tồn tại cho học viên outsider
        $this->db->insert('db_lms_test_submissions', array(
            'test_id'           => $testId,
            'student_id'        => $outsiderStudentId,
            'submission_status' => 'submitted',
            'submitted_at'      => date('Y-m-d H:i:s'),
        ));

        // Giáo viên chấm bài test cho học viên outsider -> Phải bị từ chối (reject)
        $result = $cycleSvc->gradeTestSubmission($testId, $outsiderStudentId, $this->teacherId, array(
            'score_x' => '18/20',
        ));

        $this->assertFalse($result);
        $errors = $cycleSvc->errors();
        $this->assertArrayHasKey('system', $errors);
        $this->assertStringContainsString('không thuộc lớp', $errors['system']);
    }

    public function testInitializeClassCycleRollsBackOnFailure()
    {
        $clsSvc = new ClassService($this->db);
        $newClassId = $clsSvc->createClass(array(
            'program_id' => $this->programId, 'subject_id' => $this->subjectId, 'teacher_id' => $this->teacherId,
            'class_type' => 'one_on_one', 'name' => 'Rollback cycle class', 'total_sessions' => 2,
            'student_ids' => array($this->studentId),
        ));

        // Xóa cycle tạo tự động để chuẩn bị test initializeClassCycle
        $this->db->safeExec('DELETE FROM db_lms_course_cycles WHERE class_id = ?', array($newClassId));

        $failingSvc = new class($this->db) extends CourseCycleService {
            protected function copyCycleRelations($cycleId, $classId, array $overrides = array()) {
                throw new \RuntimeException('Simulated write failure in cycle relations');
            }
        };

        $res = $failingSvc->initializeClassCycle($newClassId, true);
        $this->assertSame(0, $res);

        // Đảm bảo không còn cycle nào sót lại trong DB (đã rollback hoàn toàn)
        $cycle = $this->db->safeFetchOne('SELECT id FROM db_lms_course_cycles WHERE class_id = ?', array($newClassId));
        $this->assertEmpty($cycle);
    }

    public function testRecordFinishedSessionsRollsBackOnWriteFailure()
    {
        $cycleSvc = new CourseCycleService($this->db);
        $cycle = $this->db->safeFetchOne('select id, remaining_sessions from db_lms_course_cycles where class_id = ?', array($this->classId));
        $cycleId = (int) $cycle['id'];
        $initialRemaining = (int) $cycle['remaining_sessions'];

        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'cycle_id'     => $cycleId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d'),
            'status'       => 'finished',
        ));
        $sessId = (int) $this->db->insertId;

        // Đặt trigger tạm thời gây lỗi khi insert vào db_lms_cycle_session_completions
        $this->db->safeExec("
            CREATE TRIGGER trg_test_fail_completion BEFORE INSERT ON db_lms_cycle_session_completions
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Simulated completion failure';
            END
        ");

        try {
            $decremented = $cycleSvc->recordFinishedSessions(array($sessId));
        } finally {
            $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_fail_completion');
        }

        $this->assertFalse($decremented);

        // Đảm bảo không bản ghi completion nào được lưu và remaining_sessions không đổi (đã rollback)
        $completions = $this->db->safeFetchOne(
            'select session_id from db_lms_cycle_session_completions where session_id = ?',
            array($sessId)
        );
        $this->assertEmpty($completions);

        $afterCycle = $this->db->safeFetchOne('select remaining_sessions from db_lms_course_cycles where id = ?', array($cycleId));
        $this->assertSame($initialRemaining, (int) $afterCycle['remaining_sessions']);
    }

    public function testRecordFinishedSessionsRollsBackWhenSubsequentCycleUpdateFails()
    {
        $cycle = $this->db->safeFetchOne('select id, remaining_sessions from db_lms_course_cycles where class_id = ?', array($this->classId));
        $cycleId = (int) $cycle['id'];
        $initialRemaining = (int) $cycle['remaining_sessions'];

        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'cycle_id'     => $cycleId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d'),
            'status'       => 'finished',
        ));
        $sessId = (int) $this->db->insertId;

        $testDbConfig = array(
            'host' => '127.0.0.1',
            'name' => getenv('LMS_TEST_DB') ?: 'phuongnamv_db_lms_test',
            'user' => 'root',
            'pass' => '',
        );
        $dbFail = new class($testDbConfig) extends \LmsDb {
            public function safeExec($sql, array $params = array()) {
                if (stripos($sql, 'update db_lms_course_cycles set remaining_sessions') !== false) {
                    return false;
                }
                return parent::safeExec($sql, $params);
            }
        };

        $failCycleSvc = new CourseCycleService($dbFail);
        $res = $failCycleSvc->recordFinishedSessions(array($sessId));

        $this->assertFalse($res, 'recordFinishedSessions phải trả về false khi update remaining_sessions thất bại');
        $this->assertFalse($dbFail->inTransaction(), 'Transaction phải được đóng sạch sau khi rollback');

        // Bản ghi completion đã insert trước đó phải được rollback hoàn toàn
        $completions = $this->db->safeFetchOne(
            'select session_id from db_lms_cycle_session_completions where session_id = ?',
            array($sessId)
        );
        $this->assertEmpty($completions, 'Completion record phải được rollback khi update cycle thất bại');

        $afterCycle = $this->db->safeFetchOne('select remaining_sessions from db_lms_course_cycles where id = ?', array($cycleId));
        $this->assertSame($initialRemaining, (int) $afterCycle['remaining_sessions']);
    }

    public function testCycleSnapshotRollsBackOnUpdateFailure()
    {
        $clsSvc = new ClassService($this->db);
        $newClassId = $clsSvc->createClass(array(
            'program_id' => $this->programId, 'subject_id' => $this->subjectId, 'teacher_id' => $this->teacherId,
            'class_type' => 'one_on_one', 'name' => 'Snapshot fail class', 'total_sessions' => 2,
            'start_date' => date('Y-m-d'),
            'student_ids' => array($this->studentId),
            'schedules'  => array(
                array('day' => 2, 'start' => '19:00', 'end' => '20:30'),
            ),
        ));

        // Xóa cycle vừa tạo để chuẩn bị test initializeClassCycle
        $this->db->safeExec('DELETE FROM db_lms_course_cycles WHERE class_id = ?', array($newClassId));
        $this->db->safeExec('UPDATE db_lms_classes SET expected_end_date = NULL WHERE id = ?', array($newClassId));

        // Đặt trigger tạm thời chặn UPDATE trên db_lms_classes khi đổi expected_end_date
        $this->db->safeExec("
            CREATE TRIGGER trg_test_fail_class_update BEFORE UPDATE ON db_lms_classes
            FOR EACH ROW
            BEGIN
                IF NEW.expected_end_date IS NOT NULL AND (OLD.expected_end_date IS NULL OR NEW.expected_end_date != OLD.expected_end_date) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Simulated class update failure';
                END IF;
            END
        ");

        $cycleSvc = new CourseCycleService($this->db);
        try {
            $res = $cycleSvc->initializeClassCycle($newClassId, true);
        } finally {
            $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_fail_class_update');
        }

        $this->assertSame(0, $res);

        // Đảm bảo cycle không được lưu do đã rollback
        $cycle = $this->db->safeFetchOne('SELECT id FROM db_lms_course_cycles WHERE class_id = ?', array($newClassId));
        $this->assertEmpty($cycle);
    }

    public function testSyncTotalAndRemainingSessionsAfterBulkDelete()
    {
        $cycleSvc = new CourseCycleService($this->db);

        // Tạo 1 cycle có total_sessions ban đầu = 10
        $this->db->insert('db_lms_course_cycles', array(
            'class_id'       => $this->classId,
            'teacher_id'     => $this->teacherId,
            'cycle_no'       => 99,
            'name'           => 'Khóa 99',
            'status'         => 'active',
            'total_sessions' => 10,
        ));
        $cycleId = (int) $this->db->insertId;

        // Tạo 4 sessions: 2 upcoming, 1 finished, 1 cancelled
        $this->db->insert('db_lms_sessions', array(
            'class_id' => $this->classId, 'cycle_id' => $cycleId, 'teacher_id' => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('+1 day')), 'start_time' => '17:30', 'end_time' => '19:00', 'status' => 'upcoming',
        ));
        $s1 = (int) $this->db->insertId;

        $this->db->insert('db_lms_sessions', array(
            'class_id' => $this->classId, 'cycle_id' => $cycleId, 'teacher_id' => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('+2 days')), 'start_time' => '17:30', 'end_time' => '19:00', 'status' => 'upcoming',
        ));
        $s2 = (int) $this->db->insertId;

        $this->db->insert('db_lms_sessions', array(
            'class_id' => $this->classId, 'cycle_id' => $cycleId, 'teacher_id' => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('-1 day')), 'start_time' => '17:30', 'end_time' => '19:00', 'status' => 'finished',
        ));
        $s3 = (int) $this->db->insertId;

        $this->db->insert('db_lms_sessions', array(
            'class_id' => $this->classId, 'cycle_id' => $cycleId, 'teacher_id' => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('-2 days')), 'start_time' => '17:30', 'end_time' => '19:00', 'status' => 'cancelled',
        ));
        $s4 = (int) $this->db->insertId;

        // Ban đầu sync
        $cycleSvc->syncTotalAndRemainingSessions(array($cycleId), array($this->classId));

        $cycle = $this->db->safeFetchOne('SELECT total_sessions FROM db_lms_course_cycles WHERE id = ?', array($cycleId));
        $this->assertSame(4, (int) $cycle['total_sessions']);

        $class = $this->db->safeFetchOne('SELECT remaining_sessions FROM db_lms_classes WHERE id = ?', array($this->classId));
        $this->assertSame(2, (int) $class['remaining_sessions']);

        // Xóa 1 buổi upcoming ($s1)
        $this->db->safeExec('DELETE FROM db_lms_sessions WHERE id = ?', array($s1));

        // Chạy lại sync
        $cycleSvc->syncTotalAndRemainingSessions(array($cycleId), array($this->classId));

        $cycleAfter = $this->db->safeFetchOne('SELECT total_sessions FROM db_lms_course_cycles WHERE id = ?', array($cycleId));
        $this->assertSame(3, (int) $cycleAfter['total_sessions']);

        $classAfter = $this->db->safeFetchOne('SELECT remaining_sessions FROM db_lms_classes WHERE id = ?', array($this->classId));
        $this->assertSame(1, (int) $classAfter['remaining_sessions']);
    }

    public function testSyncTotalAndRemainingSessionsRollsBackWhenClassUpdateFails()
    {
        $cycleSvc = new CourseCycleService($this->db);

        // Tạo 1 cycle có total_sessions ban đầu = 10
        $this->db->insert('db_lms_course_cycles', array(
            'class_id'       => $this->classId,
            'teacher_id'     => $this->teacherId,
            'cycle_no'       => 98,
            'name'           => 'Khóa 98',
            'status'         => 'active',
            'total_sessions' => 10,
        ));
        $cycleId = (int) $this->db->insertId;

        // Tạo 1 session upcoming
        $this->db->insert('db_lms_sessions', array(
            'class_id' => $this->classId, 'cycle_id' => $cycleId, 'teacher_id' => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('+1 day')), 'start_time' => '17:30', 'end_time' => '19:00', 'status' => 'upcoming',
        ));

        // Đặt trigger tạm thời gây lỗi khi UPDATE db_lms_classes
        $this->db->safeExec("
            CREATE TRIGGER trg_test_fail_class_remaining BEFORE UPDATE ON db_lms_classes
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Simulated class update failure in sync';
            END
        ");

        $threw = false;
        try {
            $cycleSvc->syncTotalAndRemainingSessions(array($cycleId), array($this->classId));
        } catch (\Throwable $e) {
            $threw = true;
        } finally {
            $this->db->safeExec('DROP TRIGGER IF EXISTS trg_test_fail_class_remaining');
        }

        $this->assertTrue($threw, 'syncTotalAndRemainingSessions phải throw khi update class thất bại.');

        // Kiểm tra cycle: total_sessions không bị thay đổi (giữ nguyên 10) do đã rollback
        $cycle = $this->db->safeFetchOne('SELECT total_sessions FROM db_lms_course_cycles WHERE id = ?', array($cycleId));
        $this->assertSame(10, (int) $cycle['total_sessions'], 'total_sessions không được cập nhật một phần khi class update lỗi.');
    }
}
