<?php
/**
 * Tests cho FileAccessService và cơ chế ký/bảo vệ tệp SEC-06.
 */

namespace Tests\Services;

use Lms\FileAccessService;
use Tests\LmsTestCase;

class FileAccessServiceTest extends LmsTestCase
{
    /** @var FileAccessService */
    private $svc;

    private $adminUser;
    private $teacherUser1;
    private $teacherUser2;
    private $studentUser1;
    private $studentUser2;
    private $programId;
    private $subjectId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = new FileAccessService($this->db);

        $this->db->safeExec("INSERT INTO db_lms_programs (name) VALUES ('Program Sec06')");
        $this->programId = (int) $this->db->insertId;
        $this->db->safeExec("INSERT INTO db_lms_subjects (program_id, name) VALUES (?, 'Subject Sec06')", array($this->programId));
        $this->subjectId = (int) $this->db->insertId;

        // 1. Tạo Admin
        $this->db->safeExec(
            "INSERT INTO db_lms_users (username, email, password, role, status) VALUES ('admin_sec06', 'admin@lms.local', 'hashpass', 'admin', 'active')"
        );
        $adminId = (int) $this->db->insertId;
        $this->adminUser = array('id' => $adminId, 'username' => 'admin_sec06', 'role' => 'admin');

        // 2. Tạo Teacher 1 & 2
        $this->db->safeExec(
            "INSERT INTO db_lms_users (username, email, password, role, status) VALUES ('teacher_sec06_1', 't1@lms.local', 'hashpass', 'teacher', 'active')"
        );
        $t1Id = (int) $this->db->insertId;
        $this->db->safeExec("INSERT INTO db_lms_teachers (user_id, teacher_code, full_name, service_fee_percentage) VALUES (?, 'TSEC01', 'Teacher One', 30.00)", array($t1Id));
        $this->teacherUser1 = array('id' => $t1Id, 'username' => 'teacher_sec06_1', 'role' => 'teacher');

        $this->db->safeExec(
            "INSERT INTO db_lms_users (username, email, password, role, status) VALUES ('teacher_sec06_2', 't2@lms.local', 'hashpass', 'teacher', 'active')"
        );
        $t2Id = (int) $this->db->insertId;
        $this->db->safeExec("INSERT INTO db_lms_teachers (user_id, teacher_code, full_name, service_fee_percentage) VALUES (?, 'TSEC02', 'Teacher Two', 30.00)", array($t2Id));
        $this->teacherUser2 = array('id' => $t2Id, 'username' => 'teacher_sec06_2', 'role' => 'teacher');

        // 3. Tạo Student 1 & 2
        $this->db->safeExec(
            "INSERT INTO db_lms_users (username, email, password, role, status) VALUES ('student_sec06_1', 's1@lms.local', 'hashpass', 'student', 'active')"
        );
        $s1Id = (int) $this->db->insertId;
        $this->db->safeExec("INSERT INTO db_lms_students (user_id, student_code, full_name) VALUES (?, 'SSEC01', 'Student One')", array($s1Id));
        $this->studentUser1 = array('id' => $s1Id, 'username' => 'student_sec06_1', 'role' => 'student');

        $this->db->safeExec(
            "INSERT INTO db_lms_users (username, email, password, role, status) VALUES ('student_sec06_2', 's2@lms.local', 'hashpass', 'student', 'active')"
        );
        $s2Id = (int) $this->db->insertId;
        $this->db->safeExec("INSERT INTO db_lms_students (user_id, student_code, full_name) VALUES (?, 'SSEC02', 'Student Two')", array($s2Id));
        $this->studentUser2 = array('id' => $s2Id, 'username' => 'student_sec06_2', 'role' => 'student');
    }

    public function testIsPrivatePathClassifiesCorrectly()
    {
        $this->assertFalse(FileAccessService::isPrivatePath('avatars/user1.jpg'));
        $this->assertFalse(FileAccessService::isPrivatePath('images/logo.png'));
        $this->assertFalse(FileAccessService::isPrivatePath('uploads/avatars/user1.jpg'));

        $this->assertTrue(FileAccessService::isPrivatePath('hw/202611/abc.pdf'));
        $this->assertTrue(FileAccessService::isPrivatePath('uploads/hw/202611/abc.pdf'));
        $this->assertTrue(FileAccessService::isPrivatePath('feedback/202611/fb.pdf'));
        $this->assertTrue(FileAccessService::isPrivatePath('test/202611/test.pdf'));
        $this->assertTrue(FileAccessService::isPrivatePath('test-graded/202611/graded.pdf'));
        $this->assertTrue(FileAccessService::isPrivatePath('lesson/202611/lecture.pdf'));
        $this->assertTrue(FileAccessService::isPrivatePath('library/doc.pdf'));
        $this->assertTrue(FileAccessService::isPrivatePath('chat/202611/attach.pdf'));
    }

    public function testPublicPathAllowsAnonymous()
    {
        $this->assertTrue($this->svc->canUserAccessFile(null, 'avatars/pic.jpg'));
        $this->assertTrue($this->svc->canUserAccessFile(array(), 'images/bg.jpg'));
    }

    public function testPrivatePathRejectsAnonymousAndInvalidPath()
    {
        // Chưa đăng nhập
        $this->assertFalse($this->svc->canUserAccessFile(null, 'hw/202611/hw.pdf'));
        $this->assertFalse($this->svc->canUserAccessFile(array('id' => 0), 'hw/202611/hw.pdf'));

        // Path traversal
        $this->assertFalse($this->svc->canUserAccessFile($this->adminUser, '../secret.env'));
        $this->assertFalse($this->svc->canUserAccessFile($this->adminUser, 'hw/../../wp-config.php'));
        $this->assertFalse($this->svc->canUserAccessFile($this->adminUser, "hw/202611/file\0.pdf"));
        $this->assertFalse($this->svc->canUserAccessFile($this->adminUser, ''));
    }

    public function testAdminCanAccessAllPrivateFiles()
    {
        $this->assertTrue($this->svc->canUserAccessFile($this->adminUser, 'hw/202611/file1.pdf'));
        $this->assertTrue($this->svc->canUserAccessFile($this->adminUser, 'feedback/202611/file2.pdf'));
        $this->assertTrue($this->svc->canUserAccessFile($this->adminUser, 'test/202611/file3.pdf'));
        $this->assertTrue($this->svc->canUserAccessFile($this->adminUser, 'test-graded/202611/file4.pdf'));
    }

    public function testTeacherAccessOnlyForTheirClassesAndSessions()
    {
        // Tạo lớp 1 do teacher 1 phụ trách
        $this->db->safeExec(
            "INSERT INTO db_lms_classes (class_code, program_id, subject_id, name, class_type, teacher_id, status) VALUES ('CLS_SEC01', ?, ?, 'Class Sec06', 'one_on_one', ?, 'active')",
            array($this->programId, $this->subjectId, $this->teacherUser1['id'])
        );
        $classId = (int) $this->db->insertId;

        // Tạo session do teacher 1 dạy có file BTVN đính kèm
        $hwFile = 'hw/202611/homework_class1.pdf';
        $subFile = 'hw/202611/student1_submission.pdf';
        $fbFile = 'feedback/202611/teacher1_feedback.pdf';
        $lessonFile = 'lesson/202611/lecture.pdf';

        $this->db->safeExec(
            "INSERT INTO db_lms_sessions (class_id, teacher_id, session_date, hw_attached_files, status)
             VALUES (?, ?, '2026-11-20', ?, 'completed')",
            array($classId, $this->teacherUser1['id'], json_encode(array($hwFile, $lessonFile)))
        );
        $sessionId = (int) $this->db->insertId;

        $this->db->safeExec(
            "INSERT INTO db_lms_session_students (session_id, student_id, hw_submission_files, teacher_feedback_files)
             VALUES (?, ?, ?, ?)",
            array($sessionId, $this->studentUser1['id'], json_encode(array($subFile)), json_encode(array($fbFile)))
        );

        // Teacher 1 truy cập tệp bài giảng của mình -> Được
        $this->assertTrue($this->svc->canUserAccessFile($this->teacherUser1, $hwFile));
        $this->assertTrue($this->svc->canUserAccessFile($this->teacherUser1, $subFile));
        $this->assertTrue($this->svc->canUserAccessFile($this->teacherUser1, $fbFile));
        $this->assertTrue($this->svc->canUserAccessFile($this->teacherUser1, $lessonFile));

        // Teacher 2 không phụ trách lớp này -> Bị chặn toàn bộ (kể cả lesson)
        $this->assertFalse($this->svc->canUserAccessFile($this->teacherUser2, $hwFile));
        $this->assertFalse($this->svc->canUserAccessFile($this->teacherUser2, $subFile));
        $this->assertFalse($this->svc->canUserAccessFile($this->teacherUser2, $fbFile));
        $this->assertFalse($this->svc->canUserAccessFile($this->teacherUser2, $lessonFile));
    }

    public function testStudentAccessOnlyForTheirEnrollmentAndSubmissions()
    {
        // Tạo lớp & session
        $this->db->safeExec(
            "INSERT INTO db_lms_classes (class_code, program_id, subject_id, name, class_type, teacher_id, status) VALUES ('CLS_SEC02', ?, ?, 'Student Class', 'one_on_one', ?, 'active')",
            array($this->programId, $this->subjectId, $this->teacherUser1['id'])
        );
        $classId = (int) $this->db->insertId;

        // Tạo cycle 1
        $this->db->safeExec(
            "INSERT INTO db_lms_course_cycles (class_id, cycle_no, name, teacher_id, status) VALUES (?, 1, 'Cycle 1', ?, 'active')",
            array($classId, $this->teacherUser1['id'])
        );
        $cycleId = (int) $this->db->insertId;

        // Enroll Student 1 vào cycle
        $this->db->safeExec(
            "INSERT INTO db_lms_cycle_students (cycle_id, student_id, status) VALUES (?, ?, 'active')",
            array($cycleId, $this->studentUser1['id'])
        );

        $hwAttached = 'hw/202611/assignment_for_class.pdf';
        $student1Sub = 'hw/202611/s1_homework_done.pdf';
        $student1Fb = 'feedback/202611/s1_feedback_good.pdf';

        $this->db->safeExec(
            "INSERT INTO db_lms_sessions (class_id, cycle_id, teacher_id, session_date, hw_attached_files, status)
             VALUES (?, ?, ?, '2026-11-20', ?, 'upcoming')",
            array($classId, $cycleId, $this->teacherUser1['id'], json_encode(array($hwAttached)))
        );
        $sessId = (int) $this->db->insertId;

        $this->db->safeExec(
            "INSERT INTO db_lms_session_students (session_id, student_id, hw_submission_files, teacher_feedback_files)
             VALUES (?, ?, ?, ?)",
            array($sessId, $this->studentUser1['id'], json_encode(array($student1Sub)), json_encode(array($student1Fb)))
        );

        // Student 1 được tải đề BTVN được giao, bài nộp của chính mình, feedback nhận được
        $this->assertTrue($this->svc->canUserAccessFile($this->studentUser1, $hwAttached));
        $this->assertTrue($this->svc->canUserAccessFile($this->studentUser1, $student1Sub));
        $this->assertTrue($this->svc->canUserAccessFile($this->studentUser1, $student1Fb));

        // Student 2 (không thuộc lớp) không được tải bài nộp hoặc feedback của Student 1
        $this->assertFalse($this->svc->canUserAccessFile($this->studentUser2, $student1Sub));
        $this->assertFalse($this->svc->canUserAccessFile($this->studentUser2, $student1Fb));
        $this->assertFalse($this->svc->canUserAccessFile($this->studentUser2, $hwAttached));
    }

    public function testHmacTokenGenerationAndVerification()
    {
        $filePath = 'hw/202611/homework_signed.pdf';
        $userId = $this->studentUser1['id'];

        $sig = lms_sign_file_path($filePath, $userId, 3600);
        $this->assertNotEmpty($sig);
        $this->assertStringContainsString('.', $sig);

        // Xác thực đúng user và đúng file -> true
        $this->assertTrue(lms_verify_file_signature($filePath, $userId, $sig));

        // Khác file -> false
        $this->assertFalse(lms_verify_file_signature('hw/202611/other.pdf', $userId, $sig));

        // Khác user -> false
        $this->assertFalse(lms_verify_file_signature($filePath, $this->studentUser2['id'], $sig));

        // Token hết hạn (-10s) -> false
        $expiredSig = lms_sign_file_path($filePath, $userId, -10);
        $this->assertFalse(lms_verify_file_signature($filePath, $userId, $expiredSig));

        // Malformed signature
        $this->assertFalse(lms_verify_file_signature($filePath, $userId, 'invalidtoken'));
    }

    public function testUploadUrlHelperRoutesPrivatesCorrectly()
    {
        // Avatar -> public direct asset URL
        $avatarUrl = lms_upload_url('avatars/teacher1.jpg');
        $this->assertStringContainsString('/public/uploads/avatars/teacher1.jpg', $avatarUrl);

        // Private homework -> secure file.php route
        $hwUrl = lms_upload_url('hw/202611/sample.pdf');
        $this->assertStringContainsString('/file.php?f=hw%2F202611%2Fsample.pdf', $hwUrl);

        // External URL -> giữ nguyên
        $extUrl = lms_upload_url('https://cdn.example.com/file.pdf');
        $this->assertEquals('https://cdn.example.com/file.pdf', $extUrl);
    }

    public function testExactPathMatchingPreventsBasenameCollision()
    {
        // Tạo lớp cho Teacher 1 và Teacher 2
        $this->db->safeExec(
            "INSERT INTO db_lms_classes (class_code, program_id, subject_id, name, class_type, teacher_id, status) VALUES ('CLS_COLL1', ?, ?, 'Class 1', 'one_on_one', ?, 'active')",
            array($this->programId, $this->subjectId, $this->teacherUser1['id'])
        );
        $cls1Id = (int) $this->db->insertId;

        $this->db->safeExec(
            "INSERT INTO db_lms_classes (class_code, program_id, subject_id, name, class_type, teacher_id, status) VALUES ('CLS_COLL2', ?, ?, 'Class 2', 'one_on_one', ?, 'active')",
            array($this->programId, $this->subjectId, $this->teacherUser2['id'])
        );
        $cls2Id = (int) $this->db->insertId;

        // Cả 2 lớp đều có file tên là 'handout.pdf' nhưng ở 2 thư mục khác nhau
        $file1 = 'lesson/202611_cls1/handout.pdf';
        $file2 = 'lesson/202611_cls2/handout.pdf';

        $this->db->safeExec(
            "INSERT INTO db_lms_sessions (class_id, teacher_id, session_date, hw_attached_files, status) VALUES (?, ?, '2026-11-20', ?, 'upcoming')",
            array($cls1Id, $this->teacherUser1['id'], json_encode(array($file1)))
        );
        $this->db->safeExec(
            "INSERT INTO db_lms_sessions (class_id, teacher_id, session_date, hw_attached_files, status) VALUES (?, ?, '2026-11-20', ?, 'upcoming')",
            array($cls2Id, $this->teacherUser2['id'], json_encode(array($file2)))
        );

        // Teacher 1 truy cập file lớp mình -> Được; truy cập file lớp 2 trùng tên -> Bị chặn
        $this->assertTrue($this->svc->canUserAccessFile($this->teacherUser1, $file1));
        $this->assertFalse($this->svc->canUserAccessFile($this->teacherUser1, $file2));

        // Teacher 2 truy cập file lớp mình -> Được; truy cập file lớp 1 trùng tên -> Bị chặn
        $this->assertTrue($this->svc->canUserAccessFile($this->teacherUser2, $file2));
        $this->assertFalse($this->svc->canUserAccessFile($this->teacherUser2, $file1));
    }

    public function testFileHmacSignatureAndTamperProtection()
    {
        $userId = (int) $this->studentUser1['id'];
        $path = 'hw/202611_cls1/homework_1.pdf';

        // 1. Secret key tồn tại và chuẩn 64 ký tự hex (256-bit)
        $key = lms_file_secret_key();
        $this->assertNotEmpty($key);
        $this->assertSame(64, strlen($key));
        $this->assertMatchesRegularExpression('/^[0-9a-fA-F]{64}$/', $key);

        // 2. Ký tệp hợp lệ
        $sig = lms_sign_file_path($path, $userId, 3600);
        $this->assertNotEmpty($sig);
        $this->assertTrue(lms_verify_file_signature($path, $userId, $sig));

        // 3. Giả mạo user khác -> fail
        $otherUserId = (int) $this->studentUser2['id'];
        $this->assertFalse(lms_verify_file_signature($path, $otherUserId, $sig));

        // 4. Giả mạo file khác -> fail
        $otherPath = 'hw/202611_cls1/homework_2.pdf';
        $this->assertFalse(lms_verify_file_signature($otherPath, $userId, $sig));

        // 5. Chữ ký bị can thiệp hash -> fail
        $tamperedSig = substr($sig, 0, -5) . 'aaaaa';
        $this->assertFalse(lms_verify_file_signature($path, $userId, $tamperedSig));

        // 6. Chữ ký hết hạn (ttl = -10s) -> fail
        $expiredSig = lms_sign_file_path($path, $userId, -10);
        $this->assertFalse(lms_verify_file_signature($path, $userId, $expiredSig));
    }

    public function testSubstringPathDoesNotMatchLongerPathInJsonOrScalar()
    {
        $this->db->safeExec(
            "INSERT INTO db_lms_classes (class_code, program_id, subject_id, name, class_type, teacher_id, status) VALUES ('CLS_SUBSTR', ?, ?, 'Class Substring', 'one_on_one', ?, 'active')",
            array($this->programId, $this->subjectId, $this->teacherUser1['id'])
        );
        $clsId = (int) $this->db->insertId;

        $this->db->safeExec(
            "INSERT INTO db_lms_course_cycles (class_id, cycle_no, name, teacher_id, status) VALUES (?, 1, 'Cycle Substring', ?, 'active')",
            array($clsId, $this->teacherUser1['id'])
        );
        $cycleId = (int) $this->db->insertId;

        $this->db->safeExec(
            "INSERT INTO db_lms_cycle_students (cycle_id, student_id, status) VALUES (?, ?, 'active')",
            array($cycleId, $this->studentUser1['id'])
        );

        // Lưu path dài hơn chứa substring 'hw/202611/abc.pdf'
        $realPath1 = 'hw/202611/not-abc.pdf';
        $realPath2 = 'hw/202611/abc.pdf.secret.pdf';
        $substringPath = 'hw/202611/abc.pdf';

        $this->db->safeExec(
            "INSERT INTO db_lms_sessions (class_id, cycle_id, teacher_id, session_date, hw_attached_files, status) VALUES (?, ?, ?, '2026-11-20', ?, 'upcoming')",
            array($clsId, $cycleId, $this->teacherUser1['id'], json_encode(array($realPath1, $realPath2)))
        );

        // Truy cập đúng path thật -> true
        $this->assertTrue($this->svc->canUserAccessFile($this->teacherUser1, $realPath1));
        $this->assertTrue($this->svc->canUserAccessFile($this->teacherUser1, $realPath2));
        $this->assertTrue($this->svc->canUserAccessFile($this->studentUser1, $realPath1));

        // Truy cập substring path 'hw/202611/abc.pdf' -> phải bị từ chối (false)
        $this->assertFalse($this->svc->canUserAccessFile($this->teacherUser1, $substringPath));
        $this->assertFalse($this->svc->canUserAccessFile($this->studentUser1, $substringPath));
    }

    public function testTeacherSubjectMembershipAloneDoesNotGrantTopicTestFileAccess()
    {
        $topicTestFile = 'test/202611/topic_secret_exam.pdf';
        $this->db->safeExec(
            "INSERT INTO db_lms_topics (subject_id, name, order_index, test_file_url) VALUES (?, 'Topic Exam', 1, ?)",
            array($this->subjectId, $topicTestFile)
        );
        $topicId = (int) $this->db->insertId;

        // Lớp của Teacher 1 gắn với topic này
        $this->db->safeExec(
            "INSERT INTO db_lms_classes (class_code, program_id, subject_id, name, class_type, teacher_id, status) VALUES ('CLS_TOP_T1', ?, ?, 'Class T1', 'one_on_one', ?, 'active')",
            array($this->programId, $this->subjectId, $this->teacherUser1['id'])
        );
        $cls1Id = (int) $this->db->insertId;
        $this->db->safeExec(
            "INSERT INTO db_lms_class_topics (class_id, topic_id, order_index) VALUES (?, ?, 1)",
            array($cls1Id, $topicId)
        );

        // Teacher 2 có teachable_subjects cùng môn học và dạy 1 lớp khác cùng môn nhưng KHÔNG được phân công lớp/cycle có topic này
        $this->db->safeExec(
            "UPDATE db_lms_teachers SET teachable_subjects = ? WHERE user_id = ?",
            array(json_encode(array($this->subjectId)), $this->teacherUser2['id'])
        );
        $this->db->safeExec(
            "INSERT INTO db_lms_classes (class_code, program_id, subject_id, name, class_type, teacher_id, status) VALUES ('CLS_TOP_T2', ?, ?, 'Class T2 Same Subject', 'one_on_one', ?, 'active')",
            array($this->programId, $this->subjectId, $this->teacherUser2['id'])
        );

        $this->assertTrue($this->svc->canUserAccessFile($this->teacherUser1, $topicTestFile));
        $this->assertFalse($this->svc->canUserAccessFile($this->teacherUser2, $topicTestFile));
    }

    /**
     * BTVN-09 (Phase 3): Tệp đính kèm lưu trong db_lms_homework_entries.files
     * (bài sửa đợt 2+ hoặc lượt nhận xét lịch sử không còn ở cột latest của session_students)
     * vẫn phải được kiểm soát quyền truy cập chặt chẽ theo đúng chủ sở hữu.
     */
    public function testHomeworkEntriesFileAccessControl()
    {
        $this->db->safeExec(
            "INSERT INTO db_lms_classes (class_code, program_id, subject_id, name, class_type, teacher_id, status) VALUES ('CLS_HWE', ?, ?, 'Class HW Entries', 'one_on_one', ?, 'active')",
            array($this->programId, $this->subjectId, $this->teacherUser1['id'])
        );
        $clsId = (int) $this->db->insertId;

        $this->db->safeExec(
            "INSERT INTO db_lms_sessions (class_id, teacher_id, session_date, status) VALUES (?, ?, '2026-12-05', 'finished')",
            array($clsId, $this->teacherUser1['id'])
        );
        $sessionId = (int) $this->db->insertId;

        $this->db->safeExec(
            "INSERT INTO db_lms_session_students (session_id, student_id, status) VALUES (?, ?, 'graded')",
            array($sessionId, $this->studentUser1['id'])
        );
        $ssId = (int) $this->db->insertId;

        $revSubPath = 'hw/202612/revision_round2_secret.pdf';
        $revFbPath  = 'feedback/202612/feedback_round2_secret.pdf';

        // Chỉ lưu trong db_lms_homework_entries (không lưu trên db_lms_session_students)
        $this->db->insert('db_lms_homework_entries', array(
            'session_student_id' => $ssId,
            'session_id'         => $sessionId,
            'student_id'         => $this->studentUser1['id'],
            'author_user_id'     => $this->studentUser1['id'],
            'author_role'        => 'student',
            'entry_type'         => 'submission',
            'round_no'           => 2,
            'content'            => 'Bài sửa đợt 2',
            'files'              => json_encode(array($revSubPath)),
        ));
        $this->db->insert('db_lms_homework_entries', array(
            'session_student_id' => $ssId,
            'session_id'         => $sessionId,
            'student_id'         => $this->studentUser1['id'],
            'author_user_id'     => $this->teacherUser1['id'],
            'author_role'        => 'teacher',
            'entry_type'         => 'feedback',
            'round_no'           => 2,
            'content'            => 'Nhận xét đợt 2',
            'files'              => json_encode(array($revFbPath)),
        ));

        // Đúng chủ sở hữu (Student 1, Teacher 1, Admin) -> được phép
        $this->assertTrue($this->svc->canUserAccessFile($this->studentUser1, $revSubPath));
        $this->assertTrue($this->svc->canUserAccessFile($this->studentUser1, $revFbPath));
        $this->assertTrue($this->svc->canUserAccessFile($this->teacherUser1, $revSubPath));
        $this->assertTrue($this->svc->canUserAccessFile($this->teacherUser1, $revFbPath));
        $this->assertTrue($this->svc->canUserAccessFile($this->adminUser, $revSubPath));
        $this->assertTrue($this->svc->canUserAccessFile($this->adminUser, $revFbPath));

        // Người khác (Student 2, Teacher 2, khách) -> bị chặn 100%
        $this->assertFalse($this->svc->canUserAccessFile($this->studentUser2, $revSubPath));
        $this->assertFalse($this->svc->canUserAccessFile($this->studentUser2, $revFbPath));
        $this->assertFalse($this->svc->canUserAccessFile($this->teacherUser2, $revSubPath));
        $this->assertFalse($this->svc->canUserAccessFile($this->teacherUser2, $revFbPath));
        $this->assertFalse($this->svc->canUserAccessFile(null, $revSubPath));
        $this->assertFalse($this->svc->canUserAccessFile(null, $revFbPath));
    }
}
