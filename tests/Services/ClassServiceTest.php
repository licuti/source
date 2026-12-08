<?php
/**
 * Tests cho ClassService — quản lý lớp học (ADM-03, Phase 1.2).
 *
 * Bao gồm: tạo lớp 1-1/nhóm + sinh sessions, BR max_classes, BR-SCHED-01,
 * parseClassSchedules, updateClass, deleteClass (soft-delete), setClassStatus,
 * listClasses filters.
 */

namespace Tests\Services;

use Lms\ClassService;
use Tests\LmsTestCase;

class ClassServiceTest extends LmsTestCase
{
    /** @var ClassService */
    private $svc;

    /** @var int */
    private $programId;

    /** @var int */
    private $subjectId;

    /** @var int */
    private $teacherId;

    /** @var int */
    private $student1;

    /** @var int */
    private $student2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->svc = new ClassService($this->db);

        $this->db->insert('db_lms_programs', array('name' => 'Chương trình Toán'));
        $this->programId = (int) $this->db->insertId;
        $this->db->insert('db_lms_subjects', array('program_id' => $this->programId, 'name' => 'Toán Đại số'));
        $this->subjectId = (int) $this->db->insertId;

        $userSvc = new \Lms\UserService($this->db);
        $this->teacherId = $userSvc->createUser('gv_lop', 'matkhau123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $this->teacherId,
            'teacher_code' => 'TE001',
            'full_name'    => 'GV Lớp',
            'status'       => 'active',
            'max_classes'  => 10,
        ));

        $this->student1 = $userSvc->createUser('hv_lop1', 'matkhau123', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id'      => $this->student1,
            'student_code' => 'ST001',
            'full_name'    => 'HV Một',
            'status'       => 'studying',
        ));
        $this->student2 = $userSvc->createUser('hv_lop2', 'matkhau123', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id'      => $this->student2,
            'student_code' => 'ST002',
            'full_name'    => 'HV Hai',
            'status'       => 'studying',
        ));
    }

    /**
     * Tạo lớp one_on_one đầy đủ: class_code, 1 student, schedules → sessions.
     */
    public function testCreateOneOnOneClassGeneratesSessions()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Toán 1-1 HV Một',
            'price_per_session' => 500000,
            'total_sessions'    => 12,
            'hw_deadline_time'  => '12:00',
            'schedules'         => array(
                array('day' => 2, 'start' => '19:00', 'end' => '20:30'),
            ),
            'student_ids'       => array($this->student1),
        ));

        $this->assertGreaterThan(0, $classId);
        $this->assertSame(array(), $this->svc->errors());

        $row = $this->db->safeFetchOne('select * from db_lms_classes where id = ?', array($classId));
        $this->assertStringStartsWith('CLS11-', (string) $row['class_code']);
        $this->assertSame('one_on_one', $row['class_type']);
        $this->assertSame(12, (int) $row['total_sessions']);
        $this->assertSame(12, (int) $row['remaining_sessions']);
        $this->assertSame('12:00:00', (string) $row['hw_deadline_time']);

        // 1 học viên enrolled
        $this->assertSame(1, (int) $this->db->count('db_lms_class_students', 'class_id = ?', array($classId)));

        // 1 lịch cố định
        $this->assertSame(1, (int) $this->db->count('db_lms_schedules', 'class_id = ?', array($classId)));

        // Sessions được sinh trong 4 tuần, status upcoming
        $sessionCount = (int) $this->db->count(
            'db_lms_sessions',
            'class_id = ? and status = ?',
            array($classId, 'upcoming')
        );
        $this->assertGreaterThan(0, $sessionCount);

        // session_students có đủ cho từng session (1 HV/session)
        $ssCount = (int) $this->db->count(
            'db_lms_session_students',
            'session_id in (select id from db_lms_sessions where class_id = ?)',
            array($classId)
        );
        $this->assertSame($sessionCount, $ssCount);
    }

    public function testCreateClassStoresSelectedTopicsAndTestGraceHours()
    {
        $this->db->insert('db_lms_topics', array(
            'subject_id' => $this->subjectId,
            'name' => 'Phương trình bậc nhất',
        ));
        $topicId = (int) $this->db->insertId;

        $classId = $this->svc->createClass(array(
            'program_id' => $this->programId,
            'subject_id' => $this->subjectId,
            'teacher_id' => $this->teacherId,
            'class_type' => 'one_on_one',
            'name' => 'Lớp có chuyên đề',
            'price_per_session' => 500000,
            'test_grace_hours' => 36,
            'topic_ids' => array($topicId),
            'student_ids' => array($this->student1),
        ));

        $this->assertGreaterThan(0, $classId);
        $row = $this->db->safeFetchOne('select test_grace_hours from db_lms_classes where id = ?', array($classId));
        $this->assertSame(36, (int) $row['test_grace_hours']);
        $this->assertSame(array($topicId), $this->svc->getClass($classId)['topic_ids']);
    }

    public function testAdjustSessionsChangesTotalAndRemaining()
    {
        $classId = $this->svc->createClass(array(
            'program_id' => $this->programId,
            'subject_id' => $this->subjectId,
            'teacher_id' => $this->teacherId,
            'class_type' => 'one_on_one',
            'name' => 'Lớp điều chỉnh số buổi',
            'price_per_session' => 500000,
            'total_sessions' => 8,
            'student_ids' => array($this->student1),
        ));
        $this->assertGreaterThan(0, $classId);

        $this->assertTrue($this->svc->adjustSessions($classId, 10));
        $row = $this->db->safeFetchOne(
            'select total_sessions, remaining_sessions from db_lms_classes where id = ?',
            array($classId)
        );
        $this->assertSame(10, (int) $row['total_sessions']);
        $this->assertSame(10, (int) $row['remaining_sessions']);

        $cycle = $this->db->safeFetchOne(
            'select total_sessions, remaining_sessions from db_lms_course_cycles where class_id = ? and status = ?',
            array($classId, 'active')
        );
        $this->assertSame(10, (int) $cycle['total_sessions']);
        $this->assertSame(10, (int) $cycle['remaining_sessions']);
    }

    public function testAdjustSessionsRejectsTotalBelowFinishedSessions()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp điều chỉnh giới hạn',
            'price_per_session' => 500000,
            'total_sessions'    => 8,
            'schedules'         => array(
                array('day' => 2, 'start' => '19:00', 'end' => '20:30'),
            ),
            'student_ids'       => array($this->student1),
        ));
        $this->assertGreaterThan(0, $classId);

        // 3 buổi đã dạy xong → total_sessions không được thấp hơn 3
        for ($i = 0; $i < 3; $i++) {
            $this->db->insert('db_lms_sessions', array(
                'class_id'     => $classId,
                'teacher_id'   => $this->teacherId,
                'session_date' => date('Y-m-d', strtotime('-' . ($i + 1) . ' days')),
                'start_time'   => '19:00',
                'end_time'     => '20:30',
                'status'       => 'finished',
            ));
        }

        $this->assertFalse($this->svc->adjustSessions($classId, 2));
        $errors = $this->svc->errors();
        $this->assertArrayHasKey('total_sessions', $errors);
        $this->assertStringContainsString('3', (string) $errors['total_sessions']);

        // Giữ nguyên 8 buổi (không thay đổi) → cũng phải báo lỗi
        $this->assertFalse($this->svc->adjustSessions($classId, 8));

        // Chấp nhận đúng số buổi đã hoàn thành
        $this->assertTrue($this->svc->adjustSessions($classId, 3));
        $row = $this->db->safeFetchOne(
            'select total_sessions, remaining_sessions from db_lms_classes where id = ?',
            array($classId)
        );
        $this->assertSame(3, (int) $row['total_sessions']);
        $this->assertSame(3, (int) $row['remaining_sessions']);
    }

    public function testCreateGroupClassWithMultipleStudents()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'group',
            'name'              => 'Toán nhóm A',
            'price_per_session' => 300000,
            'schedules'         => array(
                array('day' => 3, 'start' => '19:00', 'end' => '20:30'),
            ),
            'student_ids'       => array($this->student1, $this->student2),
        ));

        $this->assertGreaterThan(0, $classId);
        $row = $this->db->safeFetchOne('select class_code from db_lms_classes where id = ?', array($classId));
        $this->assertStringStartsWith('CLSGR-', (string) $row['class_code']);
        $this->assertSame(2, (int) $this->db->count('db_lms_class_students', 'class_id = ?', array($classId)));
    }

    public function testOneOnOneRejectsTwoStudents()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp sai sĩ số',
            'price_per_session' => 500000,
            'student_ids'       => array($this->student1, $this->student2),
        ));

        $this->assertNull($classId);
        $this->assertArrayHasKey('student_ids', $this->svc->errors());
        $this->assertSame(0, (int) $this->db->count('db_lms_classes', '1=1'));
    }

    public function testGroupRejectsZeroStudents()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'group',
            'name'              => 'Lớp rỗng',
            'price_per_session' => 300000,
            'student_ids'       => array(),
        ));

        $this->assertNull($classId);
        $this->assertArrayHasKey('student_ids', $this->svc->errors());
    }

    public function testRejectsNonExistentStudent()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp HV lạ',
            'price_per_session' => 500000,
            'student_ids'       => array(99999),
        ));

        $this->assertNull($classId);
        $this->assertArrayHasKey('student_ids', $this->svc->errors());
    }

    public function testRejectsInvalidFields()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp sai giá',
            'price_per_session' => -100,
            'teacher_percentage' => 150,
            'total_sessions'    => -1,
            'hw_deadline_time'  => '25:99',
            'hw_check_hours'    => 9999,
            'start_date'        => '08-10-2026',
            'student_ids'       => array($this->student1),
        ));

        $this->assertNull($classId);
        $errors = $this->svc->errors();
        foreach (array('price_per_session', 'teacher_percentage', 'total_sessions',
                     'hw_deadline_time', 'hw_check_hours', 'start_date') as $field) {
            $this->assertArrayHasKey($field, $errors);
        }
    }

    public function testTeacherPercentageEmptyInheritsAsNull()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp kế thừa %',
            'price_per_session' => 500000,
            'student_ids'       => array($this->student1),
        ));
        $this->assertGreaterThan(0, $classId);

        $row = $this->db->safeFetchOne('select teacher_percentage from db_lms_classes where id = ?', array($classId));
        $this->assertNull($row['teacher_percentage']);
    }

    public function testUpdateClassDisablesDeadlinesCorrectly()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp test toggle',
            'price_per_session' => 500000,
            'student_ids'       => array($this->student1),
            'hw_deadline_time'  => '12:00',
            'hw_check_hours'    => 24,
        ));
        $this->assertGreaterThan(0, $classId);

        // Update với tắt cả 2 toggle: hw_deadline_enabled = 0, hw_check_enabled = 0
        $ok = $this->svc->updateClass($classId, array(
            'program_id'          => $this->programId,
            'subject_id'          => $this->subjectId,
            'teacher_id'          => $this->teacherId,
            'class_type'          => 'one_on_one',
            'name'                => 'Lớp test toggle đã tắt',
            'price_per_session'   => 500000,
            'student_ids'         => array($this->student1),
            'hw_deadline_enabled' => 0,
            'hw_check_enabled'    => 0,
        ));
        $this->assertTrue($ok, 'Update lớp thành công');

        $row = $this->db->safeFetchOne('select hw_deadline_time, hw_check_hours from db_lms_classes where id = ?', array($classId));
        $this->assertNull($row['hw_deadline_time'], 'hw_deadline_time phải lưu NULL khi tắt toggle');
        $this->assertSame(0, (int) $row['hw_check_hours'], 'hw_check_hours phải lưu 0 khi tắt toggle');
    }

    public function testBrMaxClassesRejectsSecondClass()
    {
        $userSvc = new \Lms\UserService($this->db);
        $teacherId = $userSvc->createUser('gv_max', 'matkhau123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $teacherId,
            'teacher_code' => 'TE002',
            'full_name'    => 'GV Max',
            'status'       => 'active',
            'max_classes'  => 1,
        ));

        $first = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp đầu',
            'price_per_session' => 500000,
            'student_ids'       => array($this->student1),
        ));
        $this->assertGreaterThan(0, $first);

        $second = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp thứ 2',
            'price_per_session' => 500000,
            'student_ids'       => array($this->student2),
        ));

        $this->assertNull($second);
        $this->assertArrayHasKey('teacher_id', $this->svc->errors());
        $this->assertSame(1, (int) $this->db->count('db_lms_classes', 'teacher_id = ?', array($teacherId)));
    }

    public function testBrSched01RejectsConflictAndRollsBack()
    {
        $classA = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp A',
            'price_per_session' => 500000,
            'schedules'         => array(
                array('day' => 3, 'start' => '19:00', 'end' => '20:30'),
            ),
            'student_ids'       => array($this->student1),
        ));
        $this->assertGreaterThan(0, $classA);

        $classB = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp B trùng lịch',
            'price_per_session' => 500000,
            'schedules'         => array(
                array('day' => 3, 'start' => '19:30', 'end' => '21:00'),
            ),
            'student_ids'       => array($this->student2),
        ));

        $this->assertNull($classB);
        $errors = $this->svc->errors();
        $this->assertArrayHasKey('schedules', $errors);
        $this->assertStringContainsString('BR-SCHED-01', $errors['schedules']);

        // RollBack: lớp B không được insert
        $this->assertSame(1, (int) $this->db->count('db_lms_classes', 'teacher_id = ?', array($this->teacherId)));
    }

    public function testParseClassSchedulesRejectsOverlapSameDay()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp trùng lịch trong lớp',
            'price_per_session' => 500000,
            'schedules'         => array(
                array('day' => 3, 'start' => '19:00', 'end' => '20:30'),
                array('day' => 3, 'start' => '20:00', 'end' => '21:00'),
            ),
            'student_ids'       => array($this->student1),
        ));

        $this->assertNull($classId);
        $this->assertArrayHasKey('schedules', $this->svc->errors());
        $this->assertStringContainsString('trùng nhau', $this->svc->errors()['schedules']);
    }

    public function testParseClassSchedulesRejectsDuplicateRowsKeepingOne()
    {
        // 2 dòng trùng hoàn toàn → giữ 1, không lỗi
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp lịch trùng lặp',
            'price_per_session' => 500000,
            'schedules'         => array(
                array('day' => 3, 'start' => '19:00', 'end' => '20:30'),
                array('day' => 3, 'start' => '19:00', 'end' => '20:30'),
            ),
            'student_ids'       => array($this->student1),
        ));

        $this->assertGreaterThan(0, $classId);
        $this->assertSame(1, (int) $this->db->count('db_lms_schedules', 'class_id = ?', array($classId)));
    }

    public function testParseClassSchedulesRejectsReversedTime()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp giờ ngược',
            'price_per_session' => 500000,
            'schedules'         => array(
                array('day' => 5, 'start' => '20:00', 'end' => '19:00'),
            ),
            'student_ids'       => array($this->student1),
        ));

        $this->assertNull($classId);
        $this->assertArrayHasKey('schedules', $this->svc->errors());
    }

    public function testParseClassSchedulesIgnoresEmptyRows()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp dòng rỗng',
            'price_per_session' => 500000,
            'schedules'         => array(
                array('day' => '', 'start' => '', 'end' => ''),
                array('day' => 2, 'start' => '19:00', 'end' => '20:30'),
            ),
            'student_ids'       => array($this->student1),
        ));

        $this->assertGreaterThan(0, $classId);
        $this->assertSame(1, (int) $this->db->count('db_lms_schedules', 'class_id = ?', array($classId)));
    }

    public function testCreateClassWithoutSchedulesOrStudentsBackwardCompat()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp tương thích ngược',
            'price_per_session' => 500000,
            'total_sessions'    => 12,
        ));

        $this->assertGreaterThan(0, $classId);
        $this->assertSame(0, (int) $this->db->count('db_lms_schedules', 'class_id = ?', array($classId)));
        $this->assertSame(0, (int) $this->db->count('db_lms_sessions', 'class_id = ?', array($classId)));
        $this->assertSame(0, (int) $this->db->count('db_lms_class_students', 'class_id = ?', array($classId)));
    }

    public function testUpdateClassChangesPriceTeacherSchedulesAndRemaining()
    {
        $userSvc = new \Lms\UserService($this->db);
        $teacher2 = $userSvc->createUser('gv_up', 'matkhau123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $teacher2,
            'teacher_code' => 'TE003',
            'full_name'    => 'GV Up',
            'status'       => 'active',
            'max_classes'  => 10,
        ));

        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp cũ',
            'price_per_session' => 500000,
            'total_sessions'    => 12,
            'schedules'         => array(
                array('day' => 2, 'start' => '19:00', 'end' => '20:30'),
            ),
            'student_ids'       => array($this->student1),
        ));
        $this->assertGreaterThan(0, $classId);

        $ok = $this->svc->updateClass($classId, array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $teacher2,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp mới',
            'price_per_session' => 600000,
            'total_sessions'    => 16,
            'schedules'         => array(
                array('day' => 4, 'start' => '18:00', 'end' => '19:30'),
            ),
            'student_ids'       => array($this->student1),
        ));

        $this->assertTrue($ok);
        $this->assertSame(array(), $this->svc->errors());

        $row = $this->db->safeFetchOne('select * from db_lms_classes where id = ?', array($classId));
        $this->assertSame(600000.0, (float) $row['price_per_session']);
        $this->assertSame(16, (int) $row['total_sessions']);
        $this->assertSame(16, (int) $row['remaining_sessions']); // 12 + delta 4
        $this->assertSame($teacher2, (int) $row['teacher_id']);

        // Lịch thay nguyên khối
        $schedules = $this->db->safeFetch('select * from db_lms_schedules where class_id = ?', array($classId));
        $this->assertCount(1, $schedules);
        $this->assertSame(4, (int) $schedules[0]['day_of_week']);

        // Sessions upcoming regen với GV mới
        $sessions = $this->db->safeFetch(
            'select teacher_id, status from db_lms_sessions where class_id = ?',
            array($classId)
        );
        $this->assertNotEmpty($sessions);
        foreach ($sessions as $s) {
            $this->assertSame($teacher2, (int) $s['teacher_id']);
            $this->assertSame('upcoming', $s['status']);
        }
    }

    public function testUpdateClassWithoutOptionalKeysKeepsSchedulesAndStudents()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp cũ',
            'price_per_session' => 500000,
            'schedules'         => array(
                array('day' => 2, 'start' => '19:00', 'end' => '20:30'),
            ),
            'student_ids'       => array($this->student1),
        ));
        $this->assertGreaterThan(0, $classId);

        // updateClass không truyền schedules/student_ids → giữ nguyên lịch + enrolment
        $ok = $this->svc->updateClass($classId, array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp đã đổi tên',
            'price_per_session' => 550000,
        ));

        $this->assertTrue($ok);
        $this->assertSame(1, (int) $this->db->count('db_lms_schedules', 'class_id = ?', array($classId)));
        $this->assertSame(1, (int) $this->db->count('db_lms_class_students', 'class_id = ?', array($classId)));
    }

    public function testUpdateClassRejectsScheduleConflictAndDoesNotChange()
    {
        $classA = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp A',
            'price_per_session' => 500000,
            'schedules'         => array(
                array('day' => 3, 'start' => '19:00', 'end' => '20:30'),
            ),
            'student_ids'       => array($this->student1),
        ));
        $classB = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp B',
            'price_per_session' => 500000,
            'schedules'         => array(
                array('day' => 5, 'start' => '18:00', 'end' => '19:30'),
            ),
            'student_ids'       => array($this->student2),
        ));
        $this->assertGreaterThan(0, $classA);
        $this->assertGreaterThan(0, $classB);

        $ok = $this->svc->updateClass($classB, array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp B',
            'price_per_session' => 500000,
            'schedules'         => array(
                array('day' => 3, 'start' => '19:30', 'end' => '21:00'), // trùng lớp A
            ),
            'student_ids'       => array($this->student2),
        ));

        $this->assertFalse($ok);
        $this->assertArrayHasKey('schedules', $this->svc->errors());

        // Class B giữ nguyên lịch cũ
        $schedules = $this->db->safeFetch('select day_of_week from db_lms_schedules where class_id = ?', array($classB));
        $this->assertCount(1, $schedules);
        $this->assertSame(5, (int) $schedules[0]['day_of_week']);
    }

    public function testUpdateClassSyncsEnrollments()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'group',
            'name'              => 'Lớp nhóm',
            'price_per_session' => 300000,
            'schedules'         => array(
                array('day' => 6, 'start' => '09:00', 'end' => '10:30'),
            ),
            'student_ids'       => array($this->student1, $this->student2),
        ));
        $this->assertGreaterThan(0, $classId);

        $ok = $this->svc->updateClass($classId, array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'group',
            'name'              => 'Lớp nhóm',
            'price_per_session' => 300000,
            'schedules'         => array(
                array('day' => 6, 'start' => '09:00', 'end' => '10:30'),
            ),
            'student_ids'       => array($this->student2),
        ));

        $this->assertTrue($ok);

        // student1 bị bỏ, chỉ còn student2
        $rows = $this->db->safeFetch(
            'select student_id from db_lms_class_students where class_id = ?',
            array($classId)
        );
        $this->assertCount(1, $rows);
        $this->assertSame($this->student2, (int) $rows[0]['student_id']);

        // session_students của các session upcoming cũng chỉ còn student2
        $ss = $this->db->safeFetchOne(
            'select count(*) as c from db_lms_session_students ss'
            . ' join db_lms_sessions s on s.id = ss.session_id'
            . ' where s.class_id = ? and ss.student_id = ?',
            array($classId, $this->student1)
        );
        $this->assertSame(0, (int) $ss['c']);
    }

    public function testDeleteClassSoftDeletesAndCleansUpcomingSessions()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp xoá',
            'price_per_session' => 500000,
            'schedules'         => array(
                array('day' => 2, 'start' => '19:00', 'end' => '20:30'),
            ),
            'student_ids'       => array($this->student1),
        ));
        $this->assertGreaterThan(0, $classId);

        // Insert tay 1 session finished trong quá khứ (lịch sử giao dịch)
        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $classId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('-7 days')),
            'start_time'   => '19:00',
            'end_time'     => '20:30',
            'status'       => 'finished',
        ));

        $this->assertTrue($this->svc->deleteClass($classId));

        $row = $this->db->safeFetchOne('select deleted_at from db_lms_classes where id = ?', array($classId));
        $this->assertNotNull($row['deleted_at']);

        $this->assertSame(0, (int) $this->db->count('db_lms_schedules', 'class_id = ?', array($classId)));
        $this->assertSame(0, (int) $this->db->count('db_lms_class_students', 'class_id = ?', array($classId)));
        $this->assertSame(0, (int) $this->db->count('db_lms_sessions', 'class_id = ? and status = ?', array($classId, 'upcoming')));
        $this->assertSame(1, (int) $this->db->count('db_lms_sessions', 'class_id = ? and status = ?', array($classId, 'finished')));
    }

    public function testDeleteNonExistentClassFails()
    {
        $this->assertFalse($this->svc->deleteClass(99999));
        $this->assertArrayHasKey('system', $this->svc->errors());
    }

    public function testSetClassStatusActivePausedCycle()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp trạng thái',
            'price_per_session' => 500000,
            'student_ids'       => array($this->student1),
        ));

        $this->assertTrue($this->svc->setClassStatus($classId, 'paused'));
        $row = $this->db->safeFetchOne('select status from db_lms_classes where id = ?', array($classId));
        $this->assertSame('paused', $row['status']);

        $this->assertTrue($this->svc->setClassStatus($classId, 'active'));
        $row = $this->db->safeFetchOne('select status from db_lms_classes where id = ?', array($classId));
        $this->assertSame('active', $row['status']);
    }

    public function testSetClassStatusRejectsInvalidValue()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp trạng thái',
            'price_per_session' => 500000,
            'student_ids'       => array($this->student1),
        ));

        $this->assertFalse($this->svc->setClassStatus($classId, 'finished'));
        $this->assertFalse($this->svc->setClassStatus($classId, 'cancelled'));
        $this->assertArrayHasKey('system', $this->svc->errors());
    }

    public function testSetClassStatusRejectsFinishedOrCancelledClass()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp đã kết thúc',
            'price_per_session' => 500000,
            'student_ids'       => array($this->student1),
        ));
        $this->db->update('db_lms_classes', array('status' => 'finished'), 'id = ?', array($classId));

        $this->assertFalse($this->svc->setClassStatus($classId, 'active'));
        $this->assertArrayHasKey('system', $this->svc->errors());
        $row = $this->db->safeFetchOne('select status from db_lms_classes where id = ?', array($classId));
        $this->assertSame('finished', $row['status']);
    }

    public function testCreateClassWithNewSubjectDoesNotLeaveOrphanSubjectOnFailure()
    {
        $before = (int) $this->db->count('db_lms_subjects', '1 = 1', array());

        $classId = $this->svc->createClass(array(
            'program_id'       => $this->programId,
            'subject_id'       => '__new__',
            'new_subject_name' => 'Chuyên đề mồ côi',
            'teacher_id'       => $this->teacherId,
            'class_type'       => 'one_on_one',
            'name'             => 'Lớp lịch lỗi',
            'price_per_session' => 500000,
            // end <= start → schedule bị từ chối trong transaction
            'schedules'        => array(array('day' => 2, 'start' => '20:00', 'end' => '19:00')),
            'student_ids'      => array($this->student1),
        ));

        $this->assertNull($classId);
        $this->assertSame($before, (int) $this->db->count('db_lms_subjects', '1 = 1', array()));
        $this->assertSame(0, (int) $this->db->count('db_lms_subjects', 'name = ?', array('Chuyên đề mồ côi')));
    }

    public function testGetClassReturnsSchedulesAndStudentIds()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp xem',
            'price_per_session' => 500000,
            'schedules'         => array(
                array('day' => 2, 'start' => '19:00', 'end' => '20:30'),
            ),
            'student_ids'       => array($this->student1),
        ));

        $row = $this->svc->getClass($classId);
        $this->assertSame($classId, (int) $row['id']);
        $this->assertSame('Chương trình Toán', (string) $row['program_name']);
        $this->assertSame('Toán Đại số', (string) $row['subject_name']);
        $this->assertSame('TE001', (string) $row['teacher_code']);
        $this->assertCount(1, $row['schedules']);
        $this->assertSame(array($this->student1), $row['student_ids']);
    }

    public function testGetClassIgnoresDeleted()
    {
        $classId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'one_on_one',
            'name'              => 'Lớp xoá',
            'price_per_session' => 500000,
            'student_ids'       => array($this->student1),
        ));
        $this->assertTrue($this->svc->deleteClass($classId));
        $this->assertSame(array(), $this->svc->getClass($classId));
    }

    public function testListClassesFiltersAndPagination()
    {
        $userSvc = new \Lms\UserService($this->db);
        $teacher2 = $userSvc->createUser('gv_list', 'matkhau123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $teacher2,
            'teacher_code' => 'TE004',
            'full_name'    => 'GV List',
            'status'       => 'active',
            'max_classes'  => 10,
        ));
        $this->db->insert('db_lms_programs', array('name' => 'Chương trình Anh'));
        $program2 = (int) $this->db->insertId;
        $this->db->insert('db_lms_subjects', array('program_id' => $program2, 'name' => 'Tiếng Anh'));
        $subject2 = (int) $this->db->insertId;

        $c1 = $this->svc->createClass(array(
            'program_id' => $this->programId, 'subject_id' => $this->subjectId, 'teacher_id' => $this->teacherId,
            'class_type' => 'one_on_one', 'name' => 'Toán 1-1 Một', 'price_per_session' => 500000,
            'schedules'  => array(array('day' => 2, 'start' => '19:00', 'end' => '20:30')),
            'student_ids' => array($this->student1),
        ));
        $c2 = $this->svc->createClass(array(
            'program_id' => $program2, 'subject_id' => $subject2, 'teacher_id' => $teacher2,
            'class_type' => 'group', 'name' => 'Anh nhóm Hai', 'price_per_session' => 300000,
            'schedules'  => array(array('day' => 4, 'start' => '19:00', 'end' => '20:30')),
            'student_ids' => array($this->student1, $this->student2),
        ));
        $c3 = $this->svc->createClass(array(
            'program_id' => $program2, 'subject_id' => $subject2, 'teacher_id' => $this->teacherId,
            'class_type' => 'group', 'name' => 'Anh nhóm Ba', 'price_per_session' => 300000,
            'student_ids' => array($this->student2),
        ));
        $this->assertGreaterThan(0, $c3);
        $this->assertTrue($this->svc->setClassStatus($c3, 'paused'));

        // Tất cả
        $res = $this->svc->listClasses(array(), 1, 20);
        $this->assertSame(3, (int) $res['total']);
        $this->assertCount(3, $res['items']);

        // Filter q
        $res = $this->svc->listClasses(array('q' => 'nhóm'), 1, 20);
        $this->assertSame(2, (int) $res['total']);

        // Filter teacher_id
        $res = $this->svc->listClasses(array('teacher_id' => $teacher2), 1, 20);
        $this->assertSame(1, (int) $res['total']);

        // Filter program_ids[]
        $res = $this->svc->listClasses(array('program_ids' => array($program2)), 1, 20);
        $this->assertSame(2, (int) $res['total']);
        $res = $this->svc->listClasses(array('program_ids' => array($this->programId, $program2)), 1, 20);
        $this->assertSame(3, (int) $res['total']);

        // Filter status
        $res = $this->svc->listClasses(array('status' => 'paused'), 1, 20);
        $this->assertSame(1, (int) $res['total']);

        // Filter class_type
        $res = $this->svc->listClasses(array('class_type' => 'group'), 1, 20);
        $this->assertSame(2, (int) $res['total']);

        // Filter day_of_week ("Tìm theo TG")
        $res = $this->svc->listClasses(array('day_of_week' => 2), 1, 20);
        $this->assertSame(1, (int) $res['total']);
        $res = $this->svc->listClasses(array('day_of_week' => 4), 1, 20);
        $this->assertSame(1, (int) $res['total']);
        $res = $this->svc->listClasses(array('day_of_week' => 6), 1, 20);
        $this->assertSame(0, (int) $res['total']);

        // Phân trang
        $res = $this->svc->listClasses(array(), 1, 2);
        $this->assertSame(3, (int) $res['total']);
        $this->assertCount(2, $res['items']);
        $res = $this->svc->listClasses(array(), 2, 2);
        $this->assertCount(1, $res['items']);

        // Schedules được gộp 1 query (không N+1)
        foreach ($res['items'] as $item) {
            $this->assertArrayHasKey('schedules', $item);
        }
    }

    public function testListClassesExcludesDeleted()
    {
        $classId = $this->svc->createClass(array(
            'program_id' => $this->programId, 'subject_id' => $this->subjectId, 'teacher_id' => $this->teacherId,
            'class_type' => 'one_on_one', 'name' => 'Lớp xoá', 'price_per_session' => 500000,
            'student_ids' => array($this->student1),
        ));
        $this->assertTrue($this->svc->deleteClass($classId));

        $res = $this->svc->listClasses(array(), 1, 20);
        $this->assertSame(0, (int) $res['total']);
    }

    public function testUpdateClassPreservesFinishedSessionFeeSnapshotsAndUpdatesUpcoming()
    {
        $classId = $this->svc->createClass(array(
            'program_id'         => $this->programId,
            'subject_id'         => $this->subjectId,
            'teacher_id'         => $this->teacherId,
            'class_type'         => 'one_on_one',
            'name'               => 'Lớp snapshot phí',
            'price_per_session'  => 500000,
            'teacher_percentage' => 45.00,
            'total_sessions'     => 8,
            'start_date'         => '2026-11-01',
            'student_ids'        => array($this->student1),
        ));
        $this->assertGreaterThan(0, $classId);

        $this->db->insert('db_lms_sessions', array(
            'class_id'           => $classId,
            'teacher_id'         => $this->teacherId,
            'session_date'       => '2026-11-02',
            'start_time'         => '19:00',
            'end_time'           => '20:30',
            'price_per_session'  => 500000,
            'teacher_percentage' => 45.00,
            'status'             => 'finished',
        ));
        $finishedId = (int) $this->db->insertId;

        $this->db->insert('db_lms_sessions', array(
            'class_id'           => $classId,
            'teacher_id'         => $this->teacherId,
            'session_date'       => '2026-11-16',
            'start_time'         => '19:00',
            'end_time'           => '20:30',
            'price_per_session'  => 500000,
            'teacher_percentage' => 45.00,
            'status'             => 'upcoming',
        ));
        $upcomingId = (int) $this->db->insertId;

        $this->assertTrue($this->svc->updateClass($classId, array(
            'program_id'         => $this->programId,
            'subject_id'         => $this->subjectId,
            'teacher_id'         => $this->teacherId,
            'class_type'         => 'one_on_one',
            'name'               => 'Lớp snapshot phí',
            'price_per_session'  => 500000,
            'teacher_percentage' => 41.00,
            'total_sessions'     => 8,
            'start_date'         => '2026-11-15',
            'student_ids'        => array($this->student1),
        )));

        $finishedRow = $this->db->safeFetchOne('select price_per_session, teacher_percentage from db_lms_sessions where id = ?', array($finishedId));
        $upcomingRow = $this->db->safeFetchOne('select price_per_session, teacher_percentage from db_lms_sessions where id = ?', array($upcomingId));

        $this->assertSame(45.0, (float) $finishedRow['teacher_percentage']);
        $this->assertSame(41.0, (float) $upcomingRow['teacher_percentage']);
    }

    public function testClassStatusesMatchesLmsEnumSingleSourceOfTruth()
    {
        // STATE-01: ClassService::CLASS_STATUSES phải lấy từ \LmsEnum::CLASS_STATUSES
        $this->assertSame(\LmsEnum::CLASS_STATUSES, \Lms\ClassService::CLASS_STATUSES);
        $this->assertArrayHasKey('arranging', \Lms\ClassService::CLASS_STATUSES);
        $this->assertArrayHasKey('active', \Lms\ClassService::CLASS_STATUSES);
        $this->assertArrayHasKey('paused', \Lms\ClassService::CLASS_STATUSES);
        $this->assertArrayHasKey('finished', \Lms\ClassService::CLASS_STATUSES);
        $this->assertArrayHasKey('cancelled', \Lms\ClassService::CLASS_STATUSES);
    }

    public function testCreateAndUpdateClassPersistsCustomPenaltyTicksAndCheckMode()
    {
        // BTVN-07 & BTVN-08: Tạo lớp 1-1 với số tick phạt tùy chỉnh & chế độ 00:00 trước buổi tiếp theo
        $classId = $this->svc->createClass(array(
            'program_id'          => $this->programId,
            'subject_id'          => $this->subjectId,
            'teacher_id'          => $this->teacherId,
            'class_type'          => 'one_on_one',
            'name'                => 'Lớp 1-1 custom ticks',
            'price_per_session'   => 500000,
            'total_sessions'      => 10,
            'hw_deadline_enabled' => 1,
            'hw_deadline_time'    => '12:00',
            'hw_deadline_ticks'   => 2,
            'hw_check_enabled'    => 1,
            'hw_check_mode'       => 'before_next_session',
            'hw_check_time'       => '00:00',
            'hw_check_ticks'      => 3,
            'test_grace_enabled'  => 1,
            'test_grace_hours'    => 48,
            'test_grace_ticks'    => 0,
            'student_ids'         => array($this->student1),
        ));
        $this->assertGreaterThan(0, $classId, 'Lỗi tạo lớp: ' . implode('; ', $this->svc->errors()));

        $cls = $this->svc->getClass($classId);
        $this->assertSame(2, (int) $cls['hw_deadline_ticks']);
        $this->assertSame('before_next_session', (string) $cls['hw_check_mode']);
        $this->assertSame('00:00:00', (string) $cls['hw_check_time']);
        $this->assertSame(3, (int) $cls['hw_check_ticks']);
        $this->assertSame(0, (int) $cls['test_grace_ticks']);

        // Snapshot sang db_lms_course_cycles khớp hoàn toàn
        $cycle = $this->db->safeFetchOne(
            'select hw_deadline_ticks, hw_check_mode, hw_check_time, hw_check_ticks, test_grace_ticks'
            . ' from db_lms_course_cycles where class_id = ? order by id desc limit 1',
            array($classId)
        );
        $this->assertNotEmpty($cycle);
        $this->assertSame(2, (int) $cycle['hw_deadline_ticks']);
        $this->assertSame('before_next_session', (string) $cycle['hw_check_mode']);
        $this->assertSame('00:00:00', (string) $cycle['hw_check_time']);
        $this->assertSame(3, (int) $cycle['hw_check_ticks']);
        $this->assertSame(0, (int) $cycle['test_grace_ticks']);

        // Cập nhật qua alias cũ từ form + tắt hạn check BTVN
        $ok = $this->svc->updateClass($classId, array(
            'program_id'             => $this->programId,
            'subject_id'             => $this->subjectId,
            'teacher_id'             => $this->teacherId,
            'class_type'             => 'one_on_one',
            'name'                   => 'Lớp 1-1 custom ticks updated',
            'price_per_session'      => 500000,
            'total_sessions'         => 10,
            'hw_deadline_enabled'    => 1,
            'hw_deadline_time'       => '14:00',
            'hw_penalty_ticks'       => 4,
            'hw_check_enabled'       => 0,
            'hw_check_penalty_ticks' => 2,
            'test_grace_enabled'     => 1,
            'test_grace_hours'       => 72,
            'test_penalty_ticks'     => 1,
            'student_ids'            => array($this->student1),
        ));
        $this->assertTrue($ok);

        $clsAfter = $this->svc->getClass($classId);
        $this->assertSame(4, (int) $clsAfter['hw_deadline_ticks']);
        $this->assertSame('disabled', (string) $clsAfter['hw_check_mode']);
        $this->assertSame(0, (int) $clsAfter['hw_check_hours']);
        $this->assertSame(2, (int) $clsAfter['hw_check_ticks']);
        $this->assertSame(1, (int) $clsAfter['test_grace_ticks']);

        // Lớp nhóm mặc định dùng hours_after_submit (24h)
        $groupId = $this->svc->createClass(array(
            'program_id'        => $this->programId,
            'subject_id'        => $this->subjectId,
            'teacher_id'        => $this->teacherId,
            'class_type'        => 'group',
            'name'              => 'Lớp nhóm mặc định',
            'price_per_session' => 300000,
            'student_ids'       => array($this->student1, $this->student2),
        ));
        $this->assertGreaterThan(0, $groupId);
        $groupCls = $this->svc->getClass($groupId);
        $this->assertSame('hours_after_submit', (string) $groupCls['hw_check_mode']);
        $this->assertSame(24, (int) $groupCls['hw_check_hours']);
    }

    public function testCompletedCycleSnapshotRemainsImmutableWhenClassSettingsChange()
    {
        // BTVN-07: Khi khóa 1 đã đóng (completed), sửa cấu hình tick/mode của lớp KHÔNG được làm thay đổi snapshot khóa 1
        $classId = $this->svc->createClass(array(
            'program_id'          => $this->programId,
            'subject_id'          => $this->subjectId,
            'teacher_id'          => $this->teacherId,
            'class_type'          => 'one_on_one',
            'name'                => 'Lớp snapshot bất biến',
            'price_per_session'   => 500000,
            'total_sessions'      => 8,
            'hw_deadline_enabled' => 1,
            'hw_deadline_time'    => '12:00',
            'hw_deadline_ticks'   => 2,
            'hw_check_enabled'    => 1,
            'hw_check_mode'       => 'before_next_session',
            'hw_check_time'       => '00:00',
            'hw_check_ticks'      => 3,
            'test_grace_enabled'  => 1,
            'test_grace_hours'    => 48,
            'test_grace_ticks'    => 2,
            'student_ids'         => array($this->student1),
        ));
        $this->assertGreaterThan(0, $classId);

        $cycle1 = $this->db->safeFetchOne(
            'select id from db_lms_course_cycles where class_id = ? and cycle_no = 1 limit 1',
            array($classId)
        );
        $cycle1Id = (int) $cycle1['id'];
        $this->assertGreaterThan(0, $cycle1Id);

        $cycleSvc = new \Lms\CourseCycleService($this->db);
        $this->assertTrue($cycleSvc->closeCycle($cycle1Id, 'completed'));
        $cycle2Id = $cycleSvc->createCycleFromClass($classId, array(
            'total_sessions' => 8,
            'start_date'     => date('Y-m-d'),
        ));
        $this->assertGreaterThan(0, $cycle2Id);

        // Sửa cấu hình lớp sau khi khóa 1 đã hoàn thành
        $ok = $this->svc->updateClass($classId, array(
            'program_id'          => $this->programId,
            'subject_id'          => $this->subjectId,
            'teacher_id'          => $this->teacherId,
            'class_type'          => 'one_on_one',
            'name'                => 'Lớp snapshot bất biến (đã đổi)',
            'price_per_session'   => 500000,
            'total_sessions'      => 8,
            'hw_deadline_enabled' => 1,
            'hw_deadline_time'    => '15:00',
            'hw_deadline_ticks'   => 5,
            'hw_check_enabled'    => 1,
            'hw_check_mode'       => 'hours_after_submit',
            'hw_check_hours'      => 12,
            'hw_check_ticks'      => 0,
            'test_grace_enabled'  => 1,
            'test_grace_hours'    => 24,
            'test_grace_ticks'    => 4,
            'student_ids'         => array($this->student1),
        ));
        $this->assertTrue($ok);

        // Khóa 1 (completed) giữ nguyên 100% snapshot ban đầu
        $c1After = $this->db->safeFetchOne('select * from db_lms_course_cycles where id = ?', array($cycle1Id));
        $this->assertSame(2, (int) $c1After['hw_deadline_ticks']);
        $this->assertSame('before_next_session', (string) $c1After['hw_check_mode']);
        $this->assertSame('00:00:00', (string) $c1After['hw_check_time']);
        $this->assertSame(3, (int) $c1After['hw_check_ticks']);
        $this->assertSame(2, (int) $c1After['test_grace_ticks']);

        // Khóa 2 (active) đồng bộ theo cấu hình mới
        $c2After = $this->db->safeFetchOne('select * from db_lms_course_cycles where id = ?', array($cycle2Id));
        $this->assertSame(5, (int) $c2After['hw_deadline_ticks']);
        $this->assertSame('hours_after_submit', (string) $c2After['hw_check_mode']);
        $this->assertSame(12, (int) $c2After['hw_check_hours']);
        $this->assertSame(0, (int) $c2After['hw_check_ticks']);
        $this->assertSame(4, (int) $c2After['test_grace_ticks']);
    }
}
