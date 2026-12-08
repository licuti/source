<?php
/**
 * Tests cho TickService — BR-TICK-01/02/03 + admin (ADM-06).
 *
 * Service tiền bạc: mọi case phải pass 100% (plan Stage B, R2).
 */

namespace Tests\Services;

use Lms\TickService;
use Lms\UserService;
use Tests\LmsTestCase;

class TickServiceTest extends LmsTestCase
{
    /** @var TickService */
    private $svc;

    /** @var int */
    private $teacherId;

    /** @var int */
    private $classId;

    /** @var int */
    private $studentId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->svc = new TickService($this->db);

        $this->db->insert('db_lms_programs', array('name' => 'CT tick'));
        $programId = (int) $this->db->insertId;
        $this->db->insert('db_lms_subjects', array('program_id' => $programId, 'name' => 'Môn tick'));
        $subjectId = (int) $this->db->insertId;

        $userSvc = new UserService($this->db);
        $this->teacherId = $userSvc->createUser('gv_tick', 'matkhau123', 'teacher');
        $this->db->insert('db_lms_teachers', array(
            'user_id'      => $this->teacherId,
            'teacher_code' => 'TT001',
            'full_name'    => 'GV Tick',
            'status'       => 'active',
            'max_classes'  => 10,
        ));

        $this->studentId = $this->createStudent('hv_tick', 'TS001');

        $this->db->insert('db_lms_classes', array(
            'class_code'  => 'TICK01',
            'program_id'  => $programId,
            'subject_id'  => $subjectId,
            'teacher_id'  => $this->teacherId,
            'class_type'  => 'one_on_one',
            'name'        => 'Lớp tick test',
            'hw_deadline_time' => '12:00',
            'hw_check_hours'   => 24,
            'status'      => 'active',
        ));
        $this->classId = (int) $this->db->insertId;

        // Seed threshold: 1-3 lớp → miễn 2, warn 5, demote 8, phí sau hạ 30%
        $this->db->insert('db_lms_violation_thresholds', array(
            'min_classes'              => 1,
            'max_classes'              => 3,
            'ticks_to_warn'            => 5,
            'ticks_to_demote_fee'      => 8,
            'fee_percentage_after_demote' => 30.00,
            'ticks_exempted'           => 2,
            'effective_from'           => date('Y-m-01'),
            'effective_to'             => null,
        ));
    }

    // ===================== Helpers =====================

    private function createStudent($username, $code)
    {
        $userSvc = new UserService($this->db);
        $id = $userSvc->createUser($username, 'matkhau123', 'student');
        $this->db->insert('db_lms_students', array(
            'user_id'      => $id,
            'student_code' => $code,
            'full_name'    => 'HV ' . $code,
            'status'       => 'studying',
        ));
        return $id;
    }

    private function createSession($date, $status = 'upcoming', array $extra = array())
    {
        $data = array_merge(array(
            'class_id'     => $this->classId,
            'teacher_id'   => $this->teacherId,
            'session_date' => $date,
            'start_time'   => '17:30',
            'end_time'     => '19:00',
            'status'       => $status,
        ), $extra);
        $this->db->insert('db_lms_sessions', $data);
        return (int) $this->db->insertId;
    }

    private function submitHw($sessionId, $studentId, $submittedAt, $status = 'submitted')
    {
        $this->db->insert('db_lms_session_students', array(
            'session_id'           => $sessionId,
            'student_id'           => $studentId,
            'hw_submitted_at'      => $submittedAt,
            'hw_submission_status' => 'submitted_on_time',
            'status'               => $status,
        ));
        return (int) $this->db->insertId;
    }

    private function enrollForReminder($sessionId, $studentId)
    {
        $classEnrollment = $this->db->safeFetchOne(
            'select id from db_lms_class_students where class_id = ? and student_id = ?',
            array($this->classId, $studentId)
        );
        if (empty($classEnrollment)) {
            $this->db->insert('db_lms_class_students', array(
                'class_id' => $this->classId,
                'student_id' => $studentId,
                'status' => 'active',
            ));
        }
        $this->db->insert('db_lms_session_students', array(
            'session_id' => $sessionId,
            'student_id' => $studentId,
            'status' => 'not_submitted',
        ));
        return (int) $this->db->insertId;
    }

    private function createReminderSession($minutesAhead, $status = 'upcoming')
    {
        $start = $this->db->safeFetchOne(
            'select date_add(now(), interval ? minute) as starts_at',
            array((int) $minutesAhead)
        );
        $startTs = strtotime((string) $start['starts_at']);
        return $this->createSession(date('Y-m-d', $startTs), $status, array(
            'start_time' => date('H:i:s', $startTs),
        ));
    }

    private function insertTicks($n, $reason = 'late_lesson_summary')
    {
        for ($i = 0; $i < $n; $i++) {
            $this->db->insert('db_lms_violations', array(
                'teacher_id'     => $this->teacherId,
                'class_id'       => null,
                'session_id'     => null,
                'tick_amount'    => 1,
                'reason'         => $reason,
                'auto_generated' => 1,
                'violation_date' => date('Y-m-d', strtotime('-' . $i . ' days')),
            ));
        }
    }

    private function countViolations($reason = null)
    {
        if ($reason === null) {
            return $this->db->count('db_lms_violations', '1=1');
        }
        return $this->db->count('db_lms_violations', 'reason = ?', array($reason));
    }

    // ===================== closePastSessions =====================

    public function testClosePastSessionsClosesPastUpcoming()
    {
        $pastId   = $this->createSession(date('Y-m-d', strtotime('-3 days')));
        $futureId = $this->createSession(date('Y-m-d', strtotime('+3 days')));

        $stats = $this->svc->closePastSessions();

        $this->assertSame(1, $stats['closed']);

        $past = $this->db->safeFetchOne('select status from db_lms_sessions where id = ?', array($pastId));
        $this->assertSame('finished', (string) $past['status']);

        $future = $this->db->safeFetchOne('select status from db_lms_sessions where id = ?', array($futureId));
        $this->assertSame('upcoming', (string) $future['status']);
    }

    public function testClosePastSessionsSkipsCancelledAndFinished()
    {
        $this->createSession(date('Y-m-d', strtotime('-3 days')), 'cancelled');
        $this->createSession(
            date('Y-m-d', strtotime('-3 days')),
            'finished',
            array(
                'start_time' => '19:00',
                'summary_submitted_at' => date('Y-m-d H:i:s'),
            )
        );

        $stats = $this->svc->closePastSessions();

        $this->assertSame(0, $stats['closed']);
    }

    public function testClosePastSessionsDryRunDoesNotModify()
    {
        $pastId = $this->createSession(date('Y-m-d', strtotime('-3 days')));

        $stats = $this->svc->closePastSessions(true);

        $this->assertTrue($stats['dry_run']);
        $this->assertSame(1, $stats['closed']);
        $row = $this->db->safeFetchOne('select status from db_lms_sessions where id = ?', array($pastId));
        $this->assertSame('upcoming', (string) $row['status']);
    }

    public function testSessionReminderSendsOncePerActiveEnrollment()
    {
        $sessionId = $this->createReminderSession(60);
        $enrollmentId = $this->enrollForReminder($sessionId, $this->studentId);

        $stats = $this->svc->sendUpcomingSessionReminders();
        $this->assertSame(1, $stats['sent']);
        $this->assertSame(0, $stats['errors']);

        $notice = $this->db->safeFetchOne(
            'select * from db_lms_notifications where user_id = ? and type = ?',
            array($this->studentId, 'session_reminder')
        );
        $this->assertNotEmpty($notice);
        $this->assertStringContainsString('Lớp tick test', (string) $notice['message']);
        $this->assertStringContainsString('lms/student/lms-lich-hoc/buoi?id=' . $sessionId, (string) $notice['link_url']);
        $row = $this->db->safeFetchOne('select reminder_sent_at from db_lms_session_students where id = ?', array($enrollmentId));
        $this->assertNotEmpty($row['reminder_sent_at']);

        $again = $this->svc->sendUpcomingSessionReminders();
        $this->assertSame(0, $again['candidates']);
        $this->assertSame(1, $this->db->count('db_lms_notifications', 'type = ?', array('session_reminder')));
    }

    public function testSessionReminderSkipsOutsideWindowAndInactiveEnrollment()
    {
        $outside = $this->createReminderSession(90);
        $this->enrollForReminder($outside, $this->studentId);
        $inactiveStudent = $this->createStudent('hv_tick_inactive', 'TSINAC');
        $inactiveSession = $this->createReminderSession(62);
        $this->db->insert('db_lms_class_students', array(
            'class_id' => $this->classId,
            'student_id' => $inactiveStudent,
            'status' => 'transferred_out',
        ));
        $this->db->insert('db_lms_session_students', array(
            'session_id' => $inactiveSession,
            'student_id' => $inactiveStudent,
            'status' => 'not_submitted',
        ));
        $cancelled = $this->createReminderSession(64, 'cancelled');
        $this->enrollForReminder($cancelled, $this->studentId);

        $stats = $this->svc->sendUpcomingSessionReminders();
        $this->assertSame(0, $stats['sent']);
        $this->assertSame(0, $stats['candidates']);
        $this->assertSame(0, $this->db->count('db_lms_notifications', 'type = ?', array('session_reminder')));
    }

    public function testSessionReminderDryRunDoesNotClaimOrNotify()
    {
        $sessionId = $this->createReminderSession(60);
        $enrollmentId = $this->enrollForReminder($sessionId, $this->studentId);

        $stats = $this->svc->sendUpcomingSessionReminders(true);
        $this->assertTrue($stats['dry_run']);
        $this->assertSame(1, $stats['candidates']);
        $this->assertSame(0, $stats['sent']);
        $this->assertSame(0, $this->db->count('db_lms_notifications', 'type = ?', array('session_reminder')));
        $row = $this->db->safeFetchOne('select reminder_sent_at from db_lms_session_students where id = ?', array($enrollmentId));
        $this->assertNull($row['reminder_sent_at']);
    }

    public function testSessionReminderIsIndependentForEachStudent()
    {
        $student2 = $this->createStudent('hv_tick_reminder2', 'TSREM2');
        $sessionId = $this->createReminderSession(60);
        $this->enrollForReminder($sessionId, $this->studentId);
        $this->enrollForReminder($sessionId, $student2);

        $stats = $this->svc->sendUpcomingSessionReminders();
        $this->assertSame(2, $stats['sent']);
        $this->assertSame(2, $this->db->count('db_lms_notifications', 'type = ?', array('session_reminder')));
    }

    public function testEnrollmentAddedAfterAnotherStudentWasRemindedGetsItsOwnReminder()
    {
        $sessionId = $this->createReminderSession(60);
        $this->enrollForReminder($sessionId, $this->studentId);
        $first = $this->svc->sendUpcomingSessionReminders();
        $this->assertSame(1, $first['sent']);

        $student2 = $this->createStudent('hv_tick_late_enrol', 'TSLATE');
        $this->enrollForReminder($sessionId, $student2);
        $second = $this->svc->sendUpcomingSessionReminders();
        $this->assertSame(1, $second['sent']);
        $this->assertSame(2, $this->db->count('db_lms_notifications', 'type = ?', array('session_reminder')));
        // Giáo viên chỉ nhận đúng 1 thông báo nhắc lịch dạy dù cron chạy lại cho học viên mới vào lớp
        $this->assertSame(1, $this->db->count('db_lms_notifications', 'user_id = ? and type = ?', array($this->teacherId, 'teacher_session_reminder')));
    }

    public function testReminderInsertFailureRollsBackClaimAndReportsError()
    {
        $sessionId = $this->createReminderSession(60);
        $enrollmentId = $this->enrollForReminder($sessionId, $this->studentId);
        $failingService = new class($this->db) extends TickService {
            protected function createSessionReminderNotification($studentId, $message, $link)
            {
                return null;
            }
        };

        $stats = $failingService->sendUpcomingSessionReminders();
        $this->assertSame(1, $stats['errors']);
        $this->assertSame(0, $stats['sent']);
        $row = $this->db->safeFetchOne('select reminder_sent_at from db_lms_session_students where id = ?', array($enrollmentId));
        $this->assertNull($row['reminder_sent_at']);
        $this->assertSame(0, $this->db->count('db_lms_notifications', 'type = ?', array('session_reminder')));
    }

    // ===================== BR-TICK-01: giao bài trễ =====================

    public function testScanLateLessonSummaryTicks()
    {
        $sessionId = $this->createSession(date('Y-m-d', strtotime('-3 days')), 'finished');

        $stats = $this->svc->scanLateLessonSummary();

        $this->assertSame(1, $stats['candidates']);
        $this->assertSame(1, $stats['ticked']);
        $this->assertSame(1, $this->countViolations('late_lesson_summary'));

        $session = $this->db->safeFetchOne('select is_summary_late from db_lms_sessions where id = ?', array($sessionId));
        $this->assertSame(1, (int) $session['is_summary_late']);

        $v = $this->db->safeFetchOne('select * from db_lms_violations where reason = ?', array('late_lesson_summary'));
        $this->assertSame((string) $this->teacherId, (string) $v['teacher_id']);
        $this->assertSame((string) $sessionId, (string) $v['session_id']);
        $this->assertSame(1, (int) $v['tick_amount']);
        $this->assertSame(1, (int) $v['auto_generated']);
        // violation_date = session_date + 1 ngày (deterministic → idempotent)
        $this->assertSame(date('Y-m-d', strtotime('-2 days')), (string) $v['violation_date']);
    }

    public function testScanLateLessonSummaryIsIdempotent()
    {
        $this->createSession(date('Y-m-d', strtotime('-3 days')), 'finished');

        $this->svc->scanLateLessonSummary();
        $stats = $this->svc->scanLateLessonSummary();

        $this->assertSame(0, $stats['candidates'], 'is_summary_late=1 → không quét lại');
        $this->assertSame(0, $stats['ticked']);
        $this->assertSame(1, $this->countViolations('late_lesson_summary'));
    }

    public function testScanLateLessonSummarySkipsNotYetDueAndHasSummary()
    {
        // Chưa tới hạn: session_date ngày mai → hạn giao bài là ngày kia 12:00
        $this->createSession(date('Y-m-d', strtotime('+1 day')), 'finished');
        // Đã giao bài rồi
        $this->createSession(
            date('Y-m-d', strtotime('-3 days')),
            'finished',
            array('summary_submitted_at' => date('Y-m-d H:i:s'))
        );

        $stats = $this->svc->scanLateLessonSummary();

        $this->assertSame(0, $stats['candidates']);
        $this->assertSame(0, $this->countViolations());
    }

    public function testScanLateLessonSummaryDryRun()
    {
        $this->createSession(date('Y-m-d', strtotime('-3 days')), 'finished');

        $stats = $this->svc->scanLateLessonSummary(true);

        $this->assertTrue($stats['dry_run']);
        $this->assertSame(1, $stats['candidates']);
        $this->assertSame(0, $stats['ticked']);
        $this->assertSame(0, $this->countViolations());
    }

    public function testScanLateLessonSummarySkipsWhenClassDeadlineDisabled()
    {
        // Khi lớp tắt Hạn giao BTVN: hw_deadline_time = null
        $this->db->update('db_lms_classes', array('hw_deadline_time' => null), 'id = ?', array($this->classId));
        $this->createSession(date('Y-m-d', strtotime('-3 days')), 'finished');

        $stats = $this->svc->scanLateLessonSummary();

        $this->assertSame(0, $stats['candidates'], 'Bỏ qua không quét khi lớp tắt hạn giao BTVN');
        $this->assertSame(0, $stats['ticked']);
        $this->assertSame(0, $this->countViolations());
    }

    // ===================== BR-TICK-02: chấm BTVN trễ =====================

    public function testScanLateHwGradingTicks()
    {
        $sessionId = $this->createSession(date('Y-m-d', strtotime('-3 days')), 'finished');
        $this->submitHw($sessionId, $this->studentId, date('Y-m-d H:i:s', strtotime('-48 hours')));

        $stats = $this->svc->scanLateHwGrading();

        $this->assertSame(1, $stats['candidates']);
        $this->assertSame(1, $stats['ticked']);
        $this->assertSame(1, $this->countViolations('late_hw_grading'));

        $ss = $this->db->safeFetchOne(
            'select is_graded_late from db_lms_session_students where session_id = ?',
            array($sessionId)
        );
        $this->assertSame(1, (int) $ss['is_graded_late']);
    }

    public function testScanLateHwGradingOneTickPerSession()
    {
        $sessionId = $this->createSession(date('Y-m-d', strtotime('-3 days')), 'finished');
        $student2  = $this->createStudent('hv_tick2', 'TS002');
        $this->submitHw($sessionId, $this->studentId, date('Y-m-d H:i:s', strtotime('-48 hours')));
        $this->submitHw($sessionId, $student2, date('Y-m-d H:i:s', strtotime('-30 hours')));

        $stats = $this->svc->scanLateHwGrading();

        $this->assertSame(1, $stats['candidates']);
        $this->assertSame(1, $stats['ticked'], 'Nhiều HV cùng buổi → chỉ 1 tick/session');
        $this->assertSame(1, $this->countViolations('late_hw_grading'));

        // Cả 2 row đều được đánh dấu trễ
        $late = $this->db->count(
            'db_lms_session_students',
            'session_id = ? and is_graded_late = 1',
            array($sessionId)
        );
        $this->assertSame(2, $late);
    }

    public function testScanLateHwGradingSkipsNotYetDue()
    {
        $sessionId = $this->createSession(date('Y-m-d', strtotime('-3 days')), 'finished');
        // Nộp 12h trước, hạn chấm 24h → chưa tới hạn
        $this->submitHw($sessionId, $this->studentId, date('Y-m-d H:i:s', strtotime('-12 hours')));

        $stats = $this->svc->scanLateHwGrading();

        $this->assertSame(0, $stats['candidates']);
        $this->assertSame(0, $this->countViolations());
    }

    // ===================== BR-TICK-03: warn / demote =====================

    public function testEvaluateTickPenaltyNoWarnBelowThreshold()
    {
        // 3 tick, miễn 2 → 1 thực tế < warn(5) → không notify
        $this->insertTicks(3);

        $stats = $this->svc->evaluateTickPenalty();

        $this->assertSame(1, $stats['evaluated']);
        $this->assertSame(0, $stats['warned']);
        $this->assertSame(0, $this->db->count('db_lms_notifications', 'type = ?', array('tick_warning')));
    }

    public function testEvaluateTickPenaltyWarnsAtThreshold()
    {
        // 7 tick, miễn 2 → 5 thực tế = warn(5) → notify
        $this->insertTicks(7);

        $stats = $this->svc->evaluateTickPenalty();

        $this->assertSame(1, $stats['warned']);

        $notifs = $this->db->safeFetch('select * from db_lms_notifications where type = ?', array('tick_warning'));
        $this->assertCount(1, $notifs);
        $this->assertSame((string) $this->teacherId, (string) $notifs[0]['user_id']);
        $this->assertStringContainsString('5 tick', (string) $notifs[0]['message']);
    }

    public function testEvaluateTickPenaltyIsIdempotentPerMonth()
    {
        $this->insertTicks(7);

        $this->svc->evaluateTickPenalty();
        $stats = $this->svc->evaluateTickPenalty();

        $this->assertSame(0, $stats['warned'], 'Đã cảnh báo trong tháng → không gửi lại');
        $this->assertSame(1, $this->db->count('db_lms_notifications', 'type = ?', array('tick_warning')));
    }

    public function testEvaluateTickPenaltyDemoteFee()
    {
        // 10 tick, miễn 2 → 8 thực tế = demote(8)
        $this->insertTicks(10);

        $stats = $this->svc->evaluateTickPenalty();

        $this->assertSame(1, $stats['warned']);
        $this->assertSame(1, $stats['demote_reached']);
        $audit = $this->db->count('db_lms_audit_logs', 'action = ?', array('tick_demote_fee_reached'));
        $this->assertSame(1, $audit);
    }

    public function testEvaluateTickPenaltyDryRun()
    {
        $this->insertTicks(7);

        $stats = $this->svc->evaluateTickPenalty(true);

        $this->assertTrue($stats['dry_run']);
        $this->assertSame(1, $stats['warned']);
        $this->assertSame(0, $this->db->count('db_lms_notifications', 'type = ?', array('tick_warning')));
    }

    // ===================== Admin (ADM-06) =====================

    public function testAddManualTickAndListViolations()
    {
        $ok = $this->svc->addManualTick($this->teacherId, 'manual_penalty', 1, 'Test phạt', 0);
        $this->assertTrue($ok);
        $this->assertSame(1, $this->countViolations('manual_penalty'));

        // Sai dấu tick so với lý do → lỗi, không insert
        $ok = $this->svc->addManualTick($this->teacherId, 'manual_penalty', -1, '', 0);
        $this->assertFalse($ok);
        $this->assertSame(1, $this->countViolations('manual_penalty'));

        // Miễn giảm -1
        $ok = $this->svc->addManualTick($this->teacherId, 'manual_exempt', -1, 'Bù trừ', 0);
        $this->assertTrue($ok);

        // GV không tồn tại
        $ok = $this->svc->addManualTick(999999, 'manual_penalty', 1, '', 0);
        $this->assertFalse($ok);

        $res = $this->svc->listViolations(array('reason' => 'manual_penalty'));
        $this->assertSame(1, (int) $res['total']);
        $this->assertCount(1, $res['items']);

        $res = $this->svc->listViolations(array('teacher_id' => $this->teacherId));
        $this->assertSame(2, (int) $res['total']);

        $res = $this->svc->listViolations(array('month' => date('Y-m')));
        $this->assertSame(2, (int) $res['total']);

        $res = $this->svc->listViolations(array('auto' => '0'));
        $this->assertSame(2, (int) $res['total']);
    }

    public function testManualExemptClampsRealTicksToZero()
    {
        // 2 tick tự sinh + miễn 2 → 0 thực tế
        $this->insertTicks(2);
        $this->assertSame(0, $this->svc->teacherRealTicks($this->teacherId, 2));

        // Thêm 1 miễn giảm → tổng âm nhưng clamp 0
        $this->svc->addManualTick($this->teacherId, 'manual_exempt', -1, '', 0);
        $this->assertSame(0, $this->svc->teacherRealTicks($this->teacherId, 2));
    }

    public function testDeleteTickBlocksAutoGenerated()
    {
        $this->insertTicks(1);
        $autoId = (int) $this->db->insertId;

        $ok = $this->svc->deleteTick($autoId);
        $this->assertFalse($ok, 'Không xoá tick do cron tạo');
        $this->assertSame(1, $this->countViolations());

        // Manual tick thì xoá được
        $this->svc->addManualTick($this->teacherId, 'manual_penalty', 1, '', 0);
        // Không dùng $this->db->insertId: addManualTick đã ghi audit → insertId
        // là id của audit log, không phải violation.
        $row = $this->db->safeFetchOne(
            "select id from db_lms_violations where reason = ? order by id desc limit 1",
            array('manual_penalty')
        );
        $manualId = (int) $row['id'];
        $ok = $this->svc->deleteTick($manualId);
        $this->assertTrue($ok);
        $this->assertSame(1, $this->countViolations());
    }

    public function testSaveThresholdValidatesAndCreates()
    {
        // demote < warn → lỗi
        $ok = $this->svc->saveThreshold(array(
            'min_classes'              => 4,
            'max_classes'              => 7,
            'ticks_to_warn'            => 5,
            'ticks_to_demote_fee'      => 3,
            'fee_percentage_after_demote' => 50,
            'ticks_exempted'           => 3,
            'effective_from'           => date('Y-m-01'),
        ));
        $this->assertFalse($ok);
        $this->assertTrue($this->svc->hasErrors());

        // Trùng khoảng 1-3 đang hiệu lực → lỗi
        $ok = $this->svc->saveThreshold(array(
            'min_classes'              => 2,
            'max_classes'              => 5,
            'ticks_to_warn'            => 5,
            'ticks_to_demote_fee'      => 8,
            'fee_percentage_after_demote' => 50,
            'ticks_exempted'           => 3,
            'effective_from'           => date('Y-m-01'),
        ));
        $this->assertFalse($ok);

        // Hợp lệ (khoảng mới) → tạo
        $ok = $this->svc->saveThreshold(array(
            'min_classes'              => 4,
            'max_classes'              => 7,
            'ticks_to_warn'            => 5,
            'ticks_to_demote_fee'      => 8,
            'fee_percentage_after_demote' => 50,
            'ticks_exempted'           => 3,
            'effective_from'           => date('Y-m-01'),
        ));
        $this->assertTrue($ok);
        $this->assertCount(2, $this->svc->listThresholds());
    }

    public function testFindThresholdMatchesClassCount()
    {
        // 1-3 lớp (GV này có 1 lớp active)
        $t = $this->svc->findThreshold(1);
        $this->assertSame(1, (int) $t['min_classes']);
        $this->assertSame(2, (int) $t['ticks_exempted']);
        $this->assertSame(1, (int) $this->svc->countActiveClasses($this->teacherId));
    }

    public function testScanLateLessonSummaryUsesCustomClassTicksAndSkipsZeroTicks()
    {
        // BTVN-07: Lớp phạt 3 tick giao bài trễ
        $this->db->update('db_lms_classes', array('hw_deadline_ticks' => 3), 'id = ?', array($this->classId));
        $sessionId = $this->createSession(date('Y-m-d', strtotime('-3 days')), 'finished');

        $stats = $this->svc->scanLateLessonSummary();
        $this->assertSame(1, $stats['candidates']);
        $this->assertSame(1, $stats['ticked']);

        $v = $this->db->safeFetchOne('select tick_amount from db_lms_violations where session_id = ?', array($sessionId));
        $this->assertNotEmpty($v);
        $this->assertSame(3, (int) $v['tick_amount']);

        // Lớp cấu hình 0 tick -> không tạo candidate/violation
        $this->db->update('db_lms_classes', array('hw_deadline_ticks' => 0), 'id = ?', array($this->classId));
        $sessionZero = $this->createSession(date('Y-m-d', strtotime('-4 days')), 'finished');
        $statsZero = $this->svc->scanLateLessonSummary();
        $this->assertSame(0, $statsZero['candidates']);
        $this->assertSame(0, (int) $this->db->count('db_lms_violations', 'session_id = ?', array($sessionZero)));
    }

    public function testScanLateHwGradingBeforeNextSessionSkipsSubmittedLateAndUsesCustomTicks()
    {
        // BTVN-07 & BTVN-08: Lớp 1-1 chế độ before_next_session (00:00 trước buổi tiếp theo), phạt 2 tick
        $this->db->update(
            'db_lms_classes',
            array(
                'hw_check_mode'  => 'before_next_session',
                'hw_check_time'  => '00:00:00',
                'hw_check_ticks' => 2,
            ),
            'id = ?',
            array($this->classId)
        );

        // Case 1: Buổi -3 ngày, buổi kế tiếp là -1 ngày -> hạn chấm là (-1 ngày) 00:00:00 (đã quá hạn)
        $sPast = $this->createSession(date('Y-m-d', strtotime('-3 days')), 'finished');
        $nextPastDate = date('Y-m-d', strtotime('-1 day'));
        $sNextPast = $this->createSession($nextPastDate, 'finished');
        $this->submitHw($sPast, $this->studentId, date('Y-m-d H:i:s', strtotime('-50 hours')));

        // Case 2: Buổi sNextPast (-1 ngày), buổi kế tiếp là +2 ngày -> hạn chấm (+2 ngày) 00:00:00 (CHƯA quá hạn dù đã nộp 30 giờ!)
        $this->createSession(date('Y-m-d', strtotime('+2 days')), 'upcoming');
        $this->submitHw($sNextPast, $this->studentId, date('Y-m-d H:i:s', strtotime('-30 hours')));

        $stats = $this->svc->scanLateHwGrading();
        $this->assertSame(1, $stats['candidates'], 'Chỉ buổi sPast quá hạn 00:00 trước buổi kế tiếp');
        $this->assertSame(1, $stats['ticked']);

        $v = $this->db->safeFetchOne(
            'select tick_amount, violation_date from db_lms_violations where session_id = ? and reason = ?',
            array($sPast, TickService::REASON_HW_GRADING)
        );
        $this->assertNotEmpty($v);
        $this->assertSame(2, (int) $v['tick_amount']);
        $this->assertSame($nextPastDate, (string) $v['violation_date']);

        // Case 3: Học sinh nộp trễ hạn (submitted_late) -> KHÔNG phạt GV
        $sLateSub = $this->createSession(date('Y-m-d', strtotime('-5 days')), 'finished');
        $this->db->insert('db_lms_session_students', array(
            'session_id'           => $sLateSub,
            'student_id'           => $this->studentId,
            'hw_submitted_at'      => date('Y-m-d H:i:s', strtotime('-96 hours')),
            'hw_submission_status' => 'submitted_late',
            'status'               => 'submitted',
        ));

        $statsLateSub = $this->svc->scanLateHwGrading();
        $this->assertSame(0, $statsLateSub['candidates'], 'Bài HS nộp trễ hạn không được tính vào phạt chấm trễ');
        $this->assertSame(0, (int) $this->db->count('db_lms_violations', 'session_id = ?', array($sLateSub)));

        // Kiểm tra saveScanRules lưu hw_check_mode & hw_check_time cho lớp 1-1
        $saved = $this->svc->saveScanRules('one_on_one', array(
            'hw_deadline_enabled' => 1,
            'hw_deadline_time'    => '12:00',
            'hw_deadline_ticks'   => 2,
            'hw_check_enabled'    => 1,
            'hw_check_mode'       => 'before_next_session',
            'hw_check_time'       => '00:00',
            'hw_check_ticks'      => 2,
            'test_grace_enabled'  => 1,
            'test_grace_hours'    => 72,
            'test_grace_ticks'    => 1,
        ));
        $this->assertTrue($saved);
        $rules = $this->svc->getScanRules();
        $this->assertSame('before_next_session', (string) $rules['one_on_one']['hw_check_mode']);
        $this->assertSame('00:00', (string) $rules['one_on_one']['hw_check_time']);
        $this->assertSame(2, (int) $rules['one_on_one']['hw_check_ticks']);
    }

    public function testScanLateTestGradingUsesCustomTicksSkipsZeroAndIsIdempotent()
    {
        // BTVN-07: Quét quá hạn chấm test dùng test_grace_ticks riêng của lớp
        $this->db->update(
            'db_lms_classes',
            array('test_grace_hours' => 24, 'test_grace_ticks' => 3),
            'id = ?',
            array($this->classId)
        );
        $clsRow = $this->db->safeFetchOne('select subject_id from db_lms_classes where id = ?', array($this->classId));
        $this->db->insert('db_lms_topics', array(
            'subject_id' => (int) $clsRow['subject_id'],
            'name'       => 'Chuyên đề Test Tick',
        ));
        $topicId = (int) $this->db->insertId;

        $this->db->insert('db_lms_tests', array(
            'class_id'   => $this->classId,
            'topic_id'   => $topicId,
            'test_type'  => 'test',
            'title'      => 'Bài kiểm tra cuối chuyên đề',
            'deadline'   => date('Y-m-d H:i:s', strtotime('-40 hours')),
            'status'     => 'published',
            'created_by' => $this->teacherId,
        ));
        $testId = (int) $this->db->insertId;

        // Bài nộp đúng hạn quá 48h (vượt 24h) -> phạt 3 tick
        $this->db->insert('db_lms_test_submissions', array(
            'test_id'           => $testId,
            'student_id'        => $this->studentId,
            'submitted_at'      => date('Y-m-d H:i:s', strtotime('-48 hours')),
            'submission_status' => 'submitted_on_time',
            'is_graded_late'    => 0,
        ));

        $stats = $this->svc->scanLateTestGrading();
        $this->assertSame(1, $stats['candidates']);
        $this->assertSame(1, $stats['ticked']);

        $v = $this->db->safeFetchOne(
            'select tick_amount, reason from db_lms_violations where class_id = ? and reason = ?',
            array($this->classId, TickService::REASON_TEST_GRADING)
        );
        $this->assertNotEmpty($v);
        $this->assertSame(3, (int) $v['tick_amount']);

        // Chạy lại -> idempotent, không tạo thêm tick
        $stats2 = $this->svc->scanLateTestGrading();
        $this->assertSame(0, $stats2['candidates']);
        $this->assertSame(0, $stats2['ticked']);

        // Lớp có test_grace_ticks = 0 -> bỏ qua không tạo vi phạm
        $this->db->update('db_lms_classes', array('test_grace_ticks' => 0), 'id = ?', array($this->classId));
        $this->db->insert('db_lms_tests', array(
            'class_id'   => $this->classId,
            'topic_id'   => $topicId,
            'test_type'  => 'minitest',
            'title'      => 'Minitest 0 tick',
            'deadline'   => date('Y-m-d H:i:s', strtotime('-40 hours')),
            'status'     => 'published',
            'created_by' => $this->teacherId,
        ));
        $testZeroId = (int) $this->db->insertId;
        $this->db->insert('db_lms_test_submissions', array(
            'test_id'           => $testZeroId,
            'student_id'        => $this->studentId,
            'submitted_at'      => date('Y-m-d H:i:s', strtotime('-48 hours')),
            'submission_status' => 'submitted_on_time',
            'is_graded_late'    => 0,
        ));

        $statsZero = $this->svc->scanLateTestGrading();
        $this->assertSame(0, $statsZero['candidates']);
        $this->assertSame(1, (int) $this->db->count('db_lms_violations', 'class_id = ? and reason = ?', array($this->classId, TickService::REASON_TEST_GRADING)));
    }

    /**
     * BTVN-09 (Phase 3): Phạt tick chấm trễ BTVN chỉ áp dụng cho lượt nộp ĐẦU TIÊN.
     * Khi HV đã được chấm lượt 1 (hw_graded_at IS NOT NULL) rồi nộp bài sửa đợt 2
     * (status quay về 'submitted'), scanLateHwGrading() KHÔNG được quét phạt lại.
     */
    public function testScanLateHwGradingDoesNotPenalizeRevisionAfterFirstGrading()
    {
        $this->db->update(
            'db_lms_classes',
            array('hw_check_mode' => 'hours_after_submit', 'hw_check_hours' => 24, 'hw_check_ticks' => 1),
            'id = ?',
            array($this->classId)
        );

        $this->db->insert('db_lms_sessions', array(
            'class_id'     => $this->classId,
            'teacher_id'   => $this->teacherId,
            'session_date' => date('Y-m-d', strtotime('-5 days')),
            'start_time'   => '18:00',
            'end_time'     => '19:30',
            'status'       => 'finished',
        ));
        $sessionId = (int) $this->db->insertId;

        // Đã chấm lượt 1 đúng hạn, sau đó HV nộp bài sửa đợt 2 -> status = 'submitted', hw_graded_at IS NOT NULL
        $this->db->insert('db_lms_session_students', array(
            'session_id'           => $sessionId,
            'student_id'           => $this->studentId,
            'hw_submitted_at'      => date('Y-m-d H:i:s', strtotime('-4 days')),
            'hw_submission_status' => 'submitted_on_time',
            'hw_graded_at'         => date('Y-m-d H:i:s', strtotime('-3 days')),
            'is_graded_late'       => 0,
            'status'               => 'submitted',
        ));

        $stats = $this->svc->scanLateHwGrading();
        $this->assertSame(0, $stats['candidates']);
        $this->assertSame(0, $stats['ticked']);
        $this->assertSame(0, (int) $this->db->count('db_lms_violations', 'session_id = ? and reason = ?', array($sessionId, TickService::REASON_HW_GRADING)));
    }
}
