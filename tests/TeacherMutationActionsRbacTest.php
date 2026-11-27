<?php
/**
 * Integration & Regression tests cho AUDIT-SEC-H01 / REMAIN-TEST-01:
 * Teacher mutation actions `can_edit` RBAC.
 *
 * Thực hiện dispatch POST thật qua controller `lms/app/teacher/sources/lms-hoc-vien-cua-toi.php`
 * cho toàn bộ 6 mutation actions:
 * 1. luu-cham-test
 * 2. mo-chuyen-de
 * 3. gui-test
 * 4. them-buoi
 * 5. them-buoi-lop
 * 6. cham-btvn-lop
 *
 * Với CSRF hợp lệ, IDs hợp lệ, chứng minh khi `can_edit = 0` controller chặn ngay tại guard
 * và database không xảy ra bất kỳ mutation nào.
 */

namespace Tests;

use Lms\UserService;
use Tests\LmsTestCase;

class TeacherMutationActionsRbacTest extends LmsTestCase
{
    private $teacherUser;
    private $teacherId;
    private $studentId;
    private $classId;
    private $groupClassId;
    private $cycleId;
    private $groupCycleId;
    private $topicId;
    private $topicId2;
    private $sessionId;
    private $groupSessionId;
    private $testId;
    private $moduleId;

    protected function setUp(): void
    {
        parent::setUp();

        $userSvc = new UserService($this->db);
        $this->teacherId = $userSvc->createUser('gv_rbac_test', 'Matkhau123@', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $this->teacherId,
            'teacher_code' => 'TEA_RBAC',
            'full_name'    => 'GV RBAC Test',
            'status'       => 'active',
        ));

        $this->studentId = $userSvc->createUser('hv_rbac_test', 'Matkhau123@', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id'      => $this->studentId,
            'student_code' => 'ST_RBAC',
            'full_name'    => 'HV RBAC Test',
            'status'       => 'studying',
        ));

        $this->teacherUser = array(
            'id'       => $this->teacherId,
            'username' => 'gv_rbac_test',
            'role'     => 'teacher',
        );

        $this->db->insert('db_lms_modules', array(
            'parent'    => 0,
            'name'      => 'Học viên của tôi',
            'alias'     => 'lms-hoc-vien-cua-toi',
            'portal'    => 'teacher',
            'icon'      => 'fa-solid fa-users',
            'so_thu_tu' => 1,
            'hien_thi'  => 1,
        ));
        $this->moduleId = (int) $this->db->insertId;

        $this->db->insert('db_lms_programs', array('name' => 'Program RBAC'));
        $programId = (int) $this->db->insertId;

        $this->db->insert('db_lms_subjects', array('program_id' => $programId, 'name' => 'Subject RBAC'));
        $subjectId = (int) $this->db->insertId;

        $this->db->insert('db_lms_topics', array(
            'subject_id'  => $subjectId,
            'name'        => 'Topic RBAC 1',
            'order_index' => 1,
            'max_sessions' => 1,
            'has_test'    => 1,
        ));
        $this->topicId = (int) $this->db->insertId;

        $this->db->insert('db_lms_topics', array(
            'subject_id'  => $subjectId,
            'name'        => 'Topic RBAC 2',
            'order_index' => 2,
            'max_sessions' => 1,
            'has_test'    => 1,
        ));
        $this->topicId2 = (int) $this->db->insertId;

        // Lớp 1-1
        $this->db->insert('db_lms_classes', array(
            'class_code' => 'CLS_RBAC_11',
            'class_type' => 'one_on_one',
            'program_id' => $programId,
            'subject_id' => $subjectId,
            'teacher_id' => $this->teacherId,
            'name'       => 'Class RBAC 1-1',
            'status'     => 'active',
        ));
        $this->classId = (int) $this->db->insertId;

        $this->db->insert('db_lms_class_students', array(
            'class_id'   => $this->classId,
            'student_id' => $this->studentId,
            'status'     => 'active',
        ));

        $this->db->insert('db_lms_course_cycles', array(
            'class_id'   => $this->classId,
            'cycle_no'   => 1,
            'name'       => 'Cycle 1',
            'teacher_id' => $this->teacherId,
            'status'     => 'active',
        ));
        $this->cycleId = (int) $this->db->insertId;

        $this->db->insert('db_lms_cycle_students', array(
            'cycle_id'   => $this->cycleId,
            'student_id' => $this->studentId,
            'status'     => 'active',
        ));

        $this->db->insert('db_lms_cycle_topics', array(
            'cycle_id'     => $this->cycleId,
            'topic_id'     => $this->topicId,
            'order_index'  => 1,
            'max_sessions' => 1,
            'has_test'     => 1,
            'has_minitest' => 0,
        ));
        $this->db->insert('db_lms_cycle_topics', array(
            'cycle_id'     => $this->cycleId,
            'topic_id'     => $this->topicId2,
            'order_index'  => 2,
            'max_sessions' => 1,
            'has_test'     => 1,
            'has_minitest' => 0,
        ));

        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'cycle_id'     => $this->cycleId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('-1 day')),
            'start_time'   => '18:00',
            'end_time'     => '19:30',
            'topic_id'     => $this->topicId,
            'topic_ids'    => json_encode(array($this->topicId)),
            'status'       => 'finished',
        ));
        $this->sessionId = (int) $this->db->insertId;

        // Lớp nhóm (group) cho them-buoi-lop và cham-btvn-lop
        $this->db->insert('db_lms_classes', array(
            'class_code' => 'CLS_RBAC_GRP',
            'class_type' => 'group',
            'program_id' => $programId,
            'subject_id' => $subjectId,
            'teacher_id' => $this->teacherId,
            'name'       => 'Class RBAC Group',
            'status'     => 'active',
        ));
        $this->groupClassId = (int) $this->db->insertId;

        $this->db->insert('db_lms_class_students', array(
            'class_id'   => $this->groupClassId,
            'student_id' => $this->studentId,
            'status'     => 'active',
        ));

        $this->db->insert('db_lms_course_cycles', array(
            'class_id'   => $this->groupClassId,
            'cycle_no'   => 1,
            'name'       => 'Group Cycle 1',
            'teacher_id' => $this->teacherId,
            'status'     => 'active',
        ));
        $this->groupCycleId = (int) $this->db->insertId;

        $this->db->insert('db_lms_cycle_students', array(
            'cycle_id'   => $this->groupCycleId,
            'student_id' => $this->studentId,
            'status'     => 'active',
        ));

        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->groupClassId,
            'cycle_id'     => $this->groupCycleId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('-1 day')),
            'start_time'   => '18:00',
            'end_time'     => '19:30',
            'status'       => 'finished',
        ));
        $this->groupSessionId = (int) $this->db->insertId;

        $this->db->insert('db_lms_tests', array(
            'class_id'  => $this->classId,
            'cycle_id'  => $this->cycleId,
            'topic_id'  => $this->topicId,
            'test_type' => 'test',
            'title'     => 'Test RBAC',
            'max_score' => 20,
            'deadline'  => date('Y-m-d H:i:s', strtotime('+7 days')),
            'status'    => 'published',
        ));
        $this->testId = (int) $this->db->insertId;
    }

    private function setTeacherCanEdit($canEdit)
    {
        $this->db->safeExec(
            'delete from db_lms_role_permissions where id_module = ? and role = ?',
            array($this->moduleId, 'teacher')
        );
        $this->db->insert('db_lms_role_permissions', array(
            'id_module'   => $this->moduleId,
            'role'        => 'teacher',
            'can_view'    => 1,
            'can_edit'    => (int) $canEdit,
            'can_delete'  => 0,
        ));
    }

    /**
     * Dispatch POST thật qua controller `lms/app/teacher/sources/lms-hoc-vien-cua-toi.php`
     * bằng subprocess độc lập với CSRF token hợp lệ và teacher session.
     *
     * @param string $action
     * @param array  $postData
     * @return array
     */
    private function dispatchControllerPost($action, array $postData)
    {
        $testDbName = getenv('LMS_TEST_DB') ?: 'phuongnamv_db_lms_test';
        $payloadJson = base64_encode(json_encode(array(
            'test_db'      => $testDbName,
            'teacher_user' => $this->teacherUser,
            'action'       => (string) $action,
            'post'         => $postData,
        )));

        $inlineCode = '$data = json_decode(base64_decode(' . var_export($payloadJson, true) . '), true);' . "\n" . <<<'PHP'
$testDb = $data['test_db'];
if (strpos($testDb, '_test') === false) {
    fwrite(STDERR, "SAFETY VIOLATION: Must use _test DB\n");
    exit(2);
}
putenv('LMS_TEST_DB=' . $testDb);
putenv('LMS_DB_NAME=' . $testDb);
$_ENV['LMS_TEST_DB'] = $testDb;
$_ENV['LMS_DB_NAME'] = $testDb;

define('_LMS_PORTAL', 'teacher');

$root = getcwd();
require $root . '/vendor/autoload.php';
require $root . '/lms/lib/lms_bootstrap.php';

lms_session_ensure();
$_SESSION['lms_user'] = $data['teacher_user'];
$csrf = lms_csrf_token(true);

$_SERVER['REQUEST_METHOD'] = 'POST';
$_GET = array('lms_route' => 'lms-hoc-vien-cua-toi/' . $data['action']);
$_POST = $data['post'];
$_POST['csrf_token'] = $csrf;

register_shutdown_function(function () {
    $flashes = isset($_SESSION['lms_flash']) ? $_SESSION['lms_flash'] : array();
    echo json_encode(array(
        'flashes' => $flashes,
    ), JSON_UNESCAPED_UNICODE);
});

require $root . '/lms/lib/lms_router.php';
PHP;

        $descriptors = array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        );
        $cmd = PHP_BINARY . ' -r "eval(base64_decode(stream_get_contents(STDIN)));"';
        $proc = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__));
        $this->assertIsResource($proc);
        fwrite($pipes[0], base64_encode($inlineCode));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $this->assertSame(0, $exitCode, 'Controller dispatch failed: ' . $err . ' | out: ' . $out);
        $decoded = json_decode((string) $out, true);
        $this->assertIsArray($decoded, 'Invalid JSON from controller dispatch: ' . $out);
        return $decoded;
    }

    private function assertDeniedByControllerGuard(array $dispatchResult)
    {
        $json = json_encode($dispatchResult, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Bạn không có quyền chỉnh sửa mục này.', (string) $json);
    }

    /**
     * 1. Integration test action `luu-cham-test`: dispatch POST thật qua controller khi can_edit = 0.
     */
    public function testActionLuuChamTestDeniedViaControllerWhenCanEditZero()
    {
        $this->setTeacherCanEdit(0);

        $this->db->insert('db_lms_test_submissions', array(
            'test_id'           => $this->testId,
            'student_id'        => $this->studentId,
            'score_x'           => 10.0,
            'score_y_percent'   => 50.0,
            'submission_status' => 'submitted_on_time',
            'submitted_at'      => date('Y-m-d H:i:s'),
        ));
        $subId = (int) $this->db->insertId;

        $res = $this->dispatchControllerPost('luu-cham-test', array(
            'class_id'   => $this->classId,
            'student_id' => $this->studentId,
            'topic_id'   => $this->topicId,
            'test_id'    => $this->testId,
            'score_x'    => '19/20',
        ));
        $this->assertDeniedByControllerGuard($res);

        // Assert (can_edit = 0): Dữ liệu submission không bị thay đổi (no mutation)
        $sub = $this->db->safeFetchOne('select * from db_lms_test_submissions where id = ?', array($subId));
        $this->assertEquals(10.0, (float) $sub['score_x']);
        $this->assertEquals(50.0, (float) $sub['score_y_percent']);
        $this->assertSame('submitted_on_time', $sub['submission_status']);
        $this->assertNull($sub['graded_at']);

        // Positive control (can_edit = 1): Cùng request đi qua router thật phải cập nhật điểm thành công
        $this->setTeacherCanEdit(1);
        $this->dispatchControllerPost('luu-cham-test', array(
            'class_id'   => $this->classId,
            'student_id' => $this->studentId,
            'topic_id'   => $this->topicId,
            'test_id'    => $this->testId,
            'score_x'    => '19/20',
        ));
        $subAfter = $this->db->safeFetchOne('select * from db_lms_test_submissions where id = ?', array($subId));
        $this->assertEquals(19.0, (float) $subAfter['score_x']);
        $this->assertSame('graded', $subAfter['submission_status']);
        $this->assertNotNull($subAfter['graded_at']);
    }

    /**
     * 2. Integration test action `mo-chuyen-de`: dispatch POST thật qua router/controller khi can_edit = 0 vs 1.
     */
    public function testActionMoChuyenDeDeniedViaControllerWhenCanEditZero()
    {
        $this->setTeacherCanEdit(0);

        $this->db->insert('db_lms_cycle_student_topics', array(
            'cycle_id'    => $this->cycleId,
            'student_id'  => $this->studentId,
            'topic_id'    => $this->topicId,
            'status'      => 'unlocked',
            'unlocked_at' => date('Y-m-d H:i:s'),
        ));
        $this->db->insert('db_lms_cycle_student_topics', array(
            'cycle_id'   => $this->cycleId,
            'student_id' => $this->studentId,
            'topic_id'   => $this->topicId2,
            'status'     => 'locked',
        ));
        $cst2Id = (int) $this->db->insertId;

        $res = $this->dispatchControllerPost('mo-chuyen-de', array(
            'class_id'   => $this->classId,
            'cycle_id'   => $this->cycleId,
            'student_id' => $this->studentId,
        ));
        $this->assertDeniedByControllerGuard($res);

        // Assert (can_edit = 0): Chuyên đề 2 vẫn giữ nguyên status locked
        $cst = $this->db->safeFetchOne('select * from db_lms_cycle_student_topics where id = ?', array($cst2Id));
        $this->assertSame('locked', $cst['status']);
        $this->assertNull($cst['unlocked_at']);

        // Positive control (can_edit = 1): Cùng request đi qua router thật phải mở khóa chuyên đề 2
        $this->setTeacherCanEdit(1);
        $this->dispatchControllerPost('mo-chuyen-de', array(
            'class_id'   => $this->classId,
            'cycle_id'   => $this->cycleId,
            'student_id' => $this->studentId,
        ));
        $cstAfter = $this->db->safeFetchOne('select * from db_lms_cycle_student_topics where id = ?', array($cst2Id));
        $this->assertSame('unlocked', $cstAfter['status']);
        $this->assertNotNull($cstAfter['unlocked_at']);
    }

    /**
     * 3. Integration test action `gui-test`: dispatch POST thật qua router/controller khi can_edit = 0 vs 1.
     */
    public function testActionGuiTestDeniedViaControllerWhenCanEditZero()
    {
        $this->setTeacherCanEdit(0);

        $this->db->insert('db_lms_cycle_student_topics', array(
            'cycle_id'    => $this->cycleId,
            'student_id'  => $this->studentId,
            'topic_id'    => $this->topicId2,
            'status'      => 'unlocked',
            'unlocked_at' => date('Y-m-d H:i:s'),
        ));

        $initialTestCount = (int) $this->db->count('db_lms_tests');

        $payload = array(
            'class_id'   => $this->classId,
            'cycle_id'   => $this->cycleId,
            'student_id' => $this->studentId,
            'topic_id'   => $this->topicId2,
            'deadline'   => date('Y-m-d\TH:i', strtotime('+5 days')),
        );
        $res = $this->dispatchControllerPost('gui-test', $payload);
        $this->assertDeniedByControllerGuard($res);

        // Assert (can_edit = 0): Không có test mới nào được insert
        $finalTestCount = (int) $this->db->count('db_lms_tests');
        $this->assertSame($initialTestCount, $finalTestCount);

        // Positive control (can_edit = 1): Cùng request đi qua router thật phải tạo test mới
        $this->setTeacherCanEdit(1);
        $this->dispatchControllerPost('gui-test', $payload);
        $this->assertSame($initialTestCount + 1, (int) $this->db->count('db_lms_tests'));
    }

    /**
     * 4. Integration test action `them-buoi`: dispatch POST thật qua router/controller khi can_edit = 0 vs 1.
     */
    public function testActionThemBuoiDeniedViaControllerWhenCanEditZero()
    {
        $this->setTeacherCanEdit(0);

        $initialReqCount = (int) $this->db->count('db_lms_requests');

        $payload = array(
            'class_id'     => $this->classId,
            'cycle_id'     => $this->cycleId,
            'student_id'   => $this->studentId,
            'session_date' => date('Y-m-d', strtotime('+3 days')),
            'start_time'   => '19:00',
            'end_time'     => '20:30',
            'note'         => 'Thêm buổi ôn tập',
        );
        $res = $this->dispatchControllerPost('them-buoi', $payload);
        $this->assertDeniedByControllerGuard($res);

        // Assert (can_edit = 0): Không có request nào được insert
        $finalReqCount = (int) $this->db->count('db_lms_requests');
        $this->assertSame($initialReqCount, $finalReqCount);

        // Positive control (can_edit = 1): Cùng request đi qua router thật phải tạo request thêm buổi
        $this->setTeacherCanEdit(1);
        $this->dispatchControllerPost('them-buoi', $payload);
        $this->assertSame($initialReqCount + 1, (int) $this->db->count('db_lms_requests'));
    }

    /**
     * 5. Integration test action `them-buoi-lop`: dispatch POST thật qua router/controller khi can_edit = 0 vs 1.
     */
    public function testActionThemBuoiLopDeniedViaControllerWhenCanEditZero()
    {
        $this->setTeacherCanEdit(0);

        $initialReqCount = (int) $this->db->count('db_lms_requests');
        $initialSessionCount = (int) $this->db->count('db_lms_sessions');

        $payload = array(
            'class_id'     => $this->groupClassId,
            'session_date' => date('Y-m-d', strtotime('+4 days')),
            'start_time'   => '19:00',
            'end_time'     => '20:30',
            'note'         => 'Thêm buổi cho lớp nhóm',
        );
        $res = $this->dispatchControllerPost('them-buoi-lop', $payload);
        $this->assertDeniedByControllerGuard($res);

        // Assert (can_edit = 0): Không có request hay session mới nào được tạo
        $this->assertSame($initialReqCount, (int) $this->db->count('db_lms_requests'));
        $this->assertSame($initialSessionCount, (int) $this->db->count('db_lms_sessions'));

        // Positive control (can_edit = 1): Cùng request đi qua router thật phải tạo request thêm buổi cho lớp nhóm
        $this->setTeacherCanEdit(1);
        $this->dispatchControllerPost('them-buoi-lop', $payload);
        $this->assertSame($initialReqCount + 1, (int) $this->db->count('db_lms_requests'));
    }

    /**
     * 6. Integration test action `cham-btvn-lop`: dispatch POST thật qua router/controller khi can_edit = 0 vs 1.
     */
    public function testActionChamBtvnLopDeniedViaControllerWhenCanEditZero()
    {
        $this->setTeacherCanEdit(0);

        $this->db->insert('db_lms_session_students', array(
            'session_id'           => $this->groupSessionId,
            'student_id'           => $this->studentId,
            'status'               => 'not_submitted',
            'hw_submission_status' => 'submitted_on_time',
            'hw_submitted_at'      => date('Y-m-d H:i:s'),
            'grade'                => null,
        ));
        $ssId = (int) $this->db->insertId;

        $payload = array(
            'class_id'              => $this->groupClassId,
            'session_id'            => $this->groupSessionId,
            'session_student_id'    => $ssId,
            'grade'                 => '9.5',
            'teacher_feedback_text' => 'Làm tốt',
        );
        $res = $this->dispatchControllerPost('cham-btvn-lop', $payload);
        $this->assertDeniedByControllerGuard($res);

        // Assert (can_edit = 0): Bản ghi session student không bị update điểm
        $ss = $this->db->safeFetchOne('select * from db_lms_session_students where id = ?', array($ssId));
        $this->assertNull($ss['grade']);
        $this->assertNull($ss['hw_graded_at']);
        $this->assertSame('submitted_on_time', $ss['hw_submission_status']);

        // Positive control (can_edit = 1): Cùng request đi qua router thật phải lưu điểm BTVN thành công
        $this->setTeacherCanEdit(1);
        $this->dispatchControllerPost('cham-btvn-lop', $payload);
        $ssAfter = $this->db->safeFetchOne('select * from db_lms_session_students where id = ?', array($ssId));
        $this->assertEquals(9.5, (float) $ssAfter['grade']);
        $this->assertNotNull($ssAfter['hw_graded_at']);
    }
}
