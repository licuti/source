<?php
/**
 * SessionService — sinh + quản lý buổi học từ lịch cố định.
 *
 * - cron/session_generate.php gọi generateUpcoming() mỗi ngày để sinh trước
 *   4 tuần (plan §4.1).
 * - Sessions là bản snapshot của lịch tại ngày đó (nắm teacher/class/time).
 *
 * PHP 7.3 compatible.
 */

namespace Lms;

class SessionService extends LmsService
{
    const DEFAULT_LOOKAHEAD_WEEKS = 4;
    const MAX_ATTACHED_FILES = 50;

    /** @var bool Cờ đánh dấu lần cập nhật lesson summary gần nhất có bị trễ hay không. */
    protected $lastUpdateLate = false;

    /**
     * @return bool
     */
    public function isLastUpdateLate()
    {
        return $this->lastUpdateLate;
    }

    /**
     * Sinh sessions cho mọi lớp active trong $weeks tuần tới (idempotent:
     * UNIQUE(class_id, session_date, start_time) — xem migration core).
     *
     * @param int    $weeks
     * @param string $fromDate 'Y-m-d' (mặc định hôm nay)
     * @param bool   $dryRun   true → chỉ đếm session sẽ sinh, không ghi DB
     * @return int số session mới được sinh (hoặc sẽ sinh nếu dry-run)
     */
    public function generateUpcoming($weeks = self::DEFAULT_LOOKAHEAD_WEEKS, $fromDate = null, $dryRun = false)
    {
        $created = 0;
        $start = $fromDate === null ? date('Y-m-d') : (string) $fromDate;
        $endDate = date('Y-m-d', strtotime('+' . (int) $weeks . ' weeks', strtotime($start)));

        $classes = $this->db->safeFetch(
            'select c.id, cc.teacher_id, cc.id as cycle_id'
            . ' from db_lms_classes c'
            . ' join db_lms_course_cycles cc on cc.class_id = c.id and cc.status = ?'
            . ' where c.status = ? and c.deleted_at is null',
            array('active', 'active')
        );
        $classIdsWithCycles = array_map('intval', array_column($classes, 'id'));
        $legacyClasses = $this->db->safeFetch(
            'select c.id, c.teacher_id from db_lms_classes c where c.status = ? and c.deleted_at is null'
            . ' and not exists (select 1 from db_lms_course_cycles cc where cc.class_id = c.id)',
            array('active')
        );
        $classes = array_merge($classes, $legacyClasses);

        foreach ($classes as $class) {
            $created += $this->generateForClass(
                (int) $class['id'],
                (int) $class['teacher_id'],
                $start,
                $endDate,
                $dryRun
            );
        }

        return $created;
    }

    /**
     * Sinh sessions cho 1 lớp trong khoảng ngày (idempotent).
     *
     * @param int    $classId
     * @param int    $teacherId
     * @param string $startDate 'Y-m-d'
     * @param string $endDate   'Y-m-d'
     * @param bool   $dryRun    true → chỉ đếm, không ghi DB
     * @return int
     */
    /**
     * Sinh sessions cho lớp trong khoảng [startDate, endDate] theo schedule đã lưu.
     *
     * DATA-04: Đã bổ sung transaction wrapper cho legacy generation, đảm bảo tính toàn vẹn
     * dữ liệu tương đương với generateForCycle().
     *
     * @param int    $classId
     * @param int    $teacherId
     * @param string $startDate 'Y-m-d'
     * @param string $endDate   'Y-m-d'
     * @param bool   $dryRun
     * @return int
     */
    public function generateForClass($classId, $teacherId, $startDate, $endDate, $dryRun = false)
    {
        $classId   = (int) $classId;
        $teacherId = (int) $teacherId;
        $startDate = (string) $startDate;
        $endDate   = (string) $endDate;

        if ($classId <= 0 || $teacherId <= 0 || strcmp($endDate, $startDate) < 0) {
            return 0;
        }

        if ($dryRun) {
            return $this->generateForClassInternal($classId, $teacherId, $startDate, $endDate, true);
        }

        $nested = $this->db->transactionDepth() > 0;
        $this->db->beginTransaction();
        try {
            $created = $this->generateForClassInternal($classId, $teacherId, $startDate, $endDate, false);
            $this->db->commit();
            return $created;
        } catch (\Exception $e) {
            $this->db->rollBack();
            error_log('[LMS] generateForClass failed class=' . (int) $classId . ': ' . $e->getMessage());
            if ($nested) {
                throw $e;
            }
            $this->addError('system', 'Không sinh được buổi học cho lớp. Vui lòng thử lại.');
            return 0;
        }
    }

    private function generateForClassInternal($classId, $teacherId, $startDate, $endDate, $dryRun = false)
    {
        $activeCycle = $this->db->safeFetchOne(
            'select id, teacher_id from db_lms_course_cycles where class_id = ? and status = ? order by cycle_no desc limit 1',
            array($classId, 'active')
        );
        $cycleId = empty($activeCycle) ? 0 : (int) $activeCycle['id'];
        if ($cycleId > 0) {
            return $this->generateForCycle($classId, $cycleId, (int) $activeCycle['teacher_id'], $startDate, $endDate, $dryRun);
        }
        $hasCycleHistory = $this->db->safeFetchOne(
            'select id from db_lms_course_cycles where class_id = ? limit 1', array($classId)
        );
        if (!empty($hasCycleHistory)) {
            // A completed cycle must not fall back to the legacy unlimited schedule.
            return 0;
        }
        $schedules = $this->db->safeFetch(
            'select day_of_week, start_time, end_time, effective_from, effective_to'
            . ' from db_lms_schedules where class_id = ? order by day_of_week, start_time',
            array($classId)
        );
        if (empty($schedules)) {
            return 0;
        }

        // Map day_of_week -> sessions trong khoảng (PERF-01: preload slots 1 query/lớp)
        $feeSnap = $dryRun ? array('price_per_session' => null, 'teacher_percentage' => null) : $this->resolveSessionFeeSnapshot($classId, $cycleId, $teacherId);
        $existingSlots = $this->preloadExistingSlots($classId, $startDate, $endDate);
        $created = 0;
        $day = strtotime($startDate);
        $endTs = strtotime($endDate);
        while ($day <= $endTs) {
            $dateStr = date('Y-m-d', $day);
            $dow = (int) date('N', $day); // 1=Mon..7=Sun -> cần 2..8
            $dow = $dow + 1;
            if ($dow > 8) {
                $dow = 8; // không xảy ra (date('N') max 7 -> 8)
            }

            foreach ($schedules as $sch) {
                if ((int) $sch['day_of_week'] !== $dow) {
                    continue;
                }
                if (strcmp($dateStr, (string) $sch['effective_from']) < 0) {
                    continue;
                }
                if (!empty($sch['effective_to']) && strcmp($dateStr, (string) $sch['effective_to']) > 0) {
                    continue;
                }

                $slotKey = $dateStr . '|' . $this->normalizeSlotTime($sch['start_time']);
                if (isset($existingSlots[$slotKey])) {
                    continue;
                }

                if ($dryRun) {
                    $created++;
                    continue;
                }

                try {
                    $ok = $this->db->insert('db_lms_sessions', array(
                        'class_id'           => $classId,
                        'cycle_id'           => $cycleId > 0 ? $cycleId : null,
                        'teacher_id'         => $teacherId,
                        'session_date'       => $dateStr,
                        'start_time'         => $sch['start_time'],
                        'end_time'           => $sch['end_time'],
                        'price_per_session'  => $feeSnap['price_per_session'],
                        'teacher_percentage' => $feeSnap['teacher_percentage'],
                        'status'             => 'upcoming',
                    ));
                } catch (\PDOException $e) {
                    // Another cron process may have inserted the same fixed slot.
                    if (!$this->isDuplicateKeyException($e)) {
                        throw $e;
                    }
                    $ok = false;
                }
                if ($ok) {
                    $existingSlots[$slotKey] = true;
                    $created++;
                }
            }

            $day = strtotime('+1 day', $day);
        }

        return $created;
    }

    /**
     * Generate sessions using an explicit course-cycle snapshot.
     *
     * DATA-04: ghi nhiều dòng (cycle_schedules + sessions) nên chạy trong 1 transaction.
     * Gọi độc lập (cron) → tự mở/commit; gọi lồng trong transaction ngoài → tham gia transaction đó
     * và ném lại exception để transaction ngoài rollback. dryRun không ghi nên không cần transaction.
     */
    public function generateForCycle($classId, $cycleId, $teacherId, $startDate, $endDate, $dryRun = false)
    {
        if ($dryRun) {
            return $this->generateForCycleInternal($classId, $cycleId, $teacherId, $startDate, $endDate, true);
        }

        $nested = $this->db->transactionDepth() > 0;
        $this->db->beginTransaction();
        try {
            $created = $this->generateForCycleInternal($classId, $cycleId, $teacherId, $startDate, $endDate, false);
            $this->db->commit();
            return $created;
        } catch (\Exception $e) {
            $this->db->rollBack();
            error_log('[LMS] generateForCycle failed class=' . (int) $classId . ' cycle=' . (int) $cycleId . ': ' . $e->getMessage());
            if ($nested) {
                throw $e;
            }
            $this->addError('system', 'Không sinh được buổi học cho khóa. Vui lòng thử lại.');
            return 0;
        }
    }

    private function generateForCycleInternal($classId, $cycleId, $teacherId, $startDate, $endDate, $dryRun = false)
    {
        $cycle = $this->db->safeFetchOne(
            'select id, status, total_sessions from db_lms_course_cycles where id = ? and class_id = ? limit 1',
            array((int) $cycleId, (int) $classId)
        );
        if (empty($cycle) || (string) $cycle['status'] !== 'active') {
            return 0;
        }
        $alreadyScheduled = (int) $this->db->count(
            'db_lms_sessions',
            "cycle_id = ? and status not in ('cancelled', 'absent_teacher', 'absent_student')",
            array((int) $cycleId)
        );
        // Older active classes may have total_sessions=0 to mean unspecified;
        // newly created course cycles reject zero before reaching this method.
        $remainingCapacity = (int) $cycle['total_sessions'] > 0
            ? max(0, (int) $cycle['total_sessions'] - $alreadyScheduled)
            : 10000;
        if ($remainingCapacity === 0) {
            return 0;
        }
        $schedules = $this->db->safeFetch(
            'select day_of_week, start_time, end_time, effective_from, effective_to'
            . ' from db_lms_cycle_schedules where cycle_id = ? order by day_of_week, start_time',
            array((int) $cycleId)
        );
        if (empty($schedules)) {
            $schedules = $this->db->safeFetch(
                'select day_of_week, start_time, end_time, effective_from, effective_to'
                . ' from db_lms_schedules where class_id = ? order by day_of_week, start_time',
                array((int) $classId)
            );
            if (!$dryRun) {
                foreach ($schedules as $schedule) {
                    if (!$this->db->insert('db_lms_cycle_schedules', array(
                        'cycle_id' => (int) $cycleId,
                        'day_of_week' => (int) $schedule['day_of_week'],
                        'start_time' => $schedule['start_time'],
                        'end_time' => $schedule['end_time'],
                        'effective_from' => $schedule['effective_from'],
                        'effective_to' => $schedule['effective_to'],
                    ))) {
                        throw new \RuntimeException('Không sao chép được lịch cố định sang khóa.');
                    }
                }
            }
        }
        $feeSnap = $dryRun ? array('price_per_session' => null, 'teacher_percentage' => null) : $this->resolveSessionFeeSnapshot($classId, $cycleId, $teacherId);
        $created = 0;
        $day = strtotime((string) $startDate);
        $endTs = strtotime((string) $endDate);
        if ($day === false || $endTs === false || $endTs < $day) {
            return 0;
        }
        $existingSlots = $this->preloadExistingSlots($classId, $startDate, $endDate);
        while ($day <= $endTs) {
            $dateStr = date('Y-m-d', $day);
            $dow = (int) date('N', $day) + 1;
            foreach ($schedules as $schedule) {
                if ((int) $schedule['day_of_week'] !== $dow
                    || strcmp($dateStr, (string) $schedule['effective_from']) < 0
                    || (!empty($schedule['effective_to']) && strcmp($dateStr, (string) $schedule['effective_to']) > 0)) {
                    continue;
                }
                $slotKey = $dateStr . '|' . $this->normalizeSlotTime($schedule['start_time']);
                if (isset($existingSlots[$slotKey])) {
                    continue;
                }
                if ($dryRun) {
                    if ($created >= $remainingCapacity) {
                        return $created;
                    }
                    $created++;
                    continue;
                }
                try {
                    $ok = $this->db->insert('db_lms_sessions', array(
                        'class_id'           => (int) $classId,
                        'cycle_id'           => (int) $cycleId,
                        'teacher_id'         => (int) $teacherId,
                        'session_date'       => $dateStr,
                        'start_time'         => $schedule['start_time'],
                        'end_time'           => $schedule['end_time'],
                        'price_per_session'  => $feeSnap['price_per_session'],
                        'teacher_percentage' => $feeSnap['teacher_percentage'],
                        'status'             => 'upcoming',
                    ));
                } catch (\PDOException $e) {
                    if (!$this->isDuplicateKeyException($e)) {
                        throw $e;
                    }
                    $ok = false;
                }
                if ($ok) {
                    $existingSlots[$slotKey] = true;
                    $created++;
                }
                if ($created >= $remainingCapacity) {
                    return $created;
                }
            }
            $day = strtotime('+1 day', $day);
        }
        return $created;
    }

    /**
     * ARCH-01 & PERF-01: Sinh thêm buổi học hàng loạt theo lịch cố định cho danh sách lớp
     * trong khoảng ngày (dùng cho thao tác "Điều chỉnh -> Thêm buổi" ở Admin).
     *
     * @param array  $classIds
     * @param string $fromDate 'Y-m-d'
     * @param string $toDate   'Y-m-d'
     * @return array array('total_created' => int, 'classes_affected' => int, 'errors' => int)
     */
    public function bulkGenerateForClasses(array $classIds, $fromDate, $toDate)
    {
        $totalCreated = 0;
        $classesAffected = 0;
        $bulkErrors = 0;

        $fromDate = (string) $fromDate;
        $toDate = (string) $toDate;
        if ($fromDate === '' || $toDate === '' || strcmp($toDate, $fromDate) < 0) {
            return array('total_created' => 0, 'classes_affected' => 0, 'errors' => 0);
        }

        foreach (array_unique(array_filter(array_map('intval', $classIds))) as $classId) {
            $class = $this->db->safeFetchOne('select id, teacher_id, status from db_lms_classes where id = ?', array($classId));
            if (empty($class)) {
                continue;
            }

            $activeCycle = $this->db->safeFetchOne(
                'select id, teacher_id from db_lms_course_cycles where class_id = ? and status = ? order by cycle_no desc limit 1',
                array($classId, 'active')
            );

            $teacherId = !empty($activeCycle['teacher_id']) ? (int) $activeCycle['teacher_id'] : (int) ($class['teacher_id'] ?? 0);
            $cycleId   = !empty($activeCycle['id']) ? (int) $activeCycle['id'] : 0;

            if ($teacherId <= 0) {
                continue;
            }

            $schedules = array();
            if ($cycleId > 0) {
                $schedules = $this->db->safeFetch(
                    'select day_of_week, start_time, end_time, effective_from, effective_to'
                    . ' from db_lms_cycle_schedules where cycle_id = ? order by day_of_week, start_time',
                    array($cycleId)
                );
            }
            if (empty($schedules)) {
                $schedules = $this->db->safeFetch(
                    'select day_of_week, start_time, end_time, effective_from, effective_to'
                    . ' from db_lms_schedules where class_id = ? order by day_of_week, start_time',
                    array($classId)
                );
            }
            if (empty($schedules)) {
                continue;
            }

            $feeSnap = $this->resolveSessionFeeSnapshot($classId, $cycleId, $teacherId);
            $createdForClass = 0;
            $day = strtotime($fromDate);
            $endTs = strtotime($toDate);
            $existingSlots = $this->preloadExistingSlots($classId, $fromDate, $toDate);
            $slotsAddedInClass = array();

            $this->db->beginTransaction();
            try {
                while ($day <= $endTs) {
                    $dateStr = date('Y-m-d', $day);
                    $dow = (int) date('N', $day) + 1;

                    foreach ($schedules as $sch) {
                        if ((int) $sch['day_of_week'] !== $dow) {
                            continue;
                        }
                        if (!empty($sch['effective_from']) && strcmp($dateStr, (string) $sch['effective_from']) < 0) {
                            continue;
                        }
                        if (!empty($sch['effective_to']) && strcmp($dateStr, (string) $sch['effective_to']) > 0) {
                            continue;
                        }

                        $slotKey = $dateStr . '|' . $this->normalizeSlotTime($sch['start_time']);
                        if (isset($existingSlots[$slotKey]) || isset($slotsAddedInClass[$slotKey])) {
                            continue;
                        }

                        try {
                            $insertData = array(
                                'class_id'           => $classId,
                                'teacher_id'         => $teacherId,
                                'session_date'       => $dateStr,
                                'start_time'         => $sch['start_time'],
                                'end_time'           => $sch['end_time'],
                                'price_per_session'  => $feeSnap['price_per_session'],
                                'teacher_percentage' => $feeSnap['teacher_percentage'],
                                'status'             => 'upcoming',
                            );
                            if ($cycleId > 0) {
                                $insertData['cycle_id'] = $cycleId;
                            }
                            $ok = $this->db->insert('db_lms_sessions', $insertData);
                            if ($ok === false) {
                                throw new \RuntimeException("Insert session failed for class {$classId} on date {$dateStr}");
                            }
                            $createdForClass++;
                            $slotsAddedInClass[$slotKey] = true;
                        } catch (\PDOException $e) {
                            if ($this->isDuplicateKeyException($e)) {
                                continue;
                            }
                            throw $e;
                        }
                    }

                    $day = strtotime('+1 day', $day);
                }

                if ($createdForClass > 0) {
                    if ($cycleId > 0) {
                        $cycCountRow = $this->db->safeFetchOne('select count(*) as c from db_lms_sessions where cycle_id = ?', array($cycleId));
                        $cycCount = isset($cycCountRow['c']) ? (int) $cycCountRow['c'] : 0;
                        $uCyc = $this->db->safeExec('update db_lms_course_cycles set total_sessions = ? where id = ?', array($cycCount, $cycleId));
                        if ($uCyc === false) {
                            throw new \RuntimeException("Update cycle total_sessions failed for cycle {$cycleId}");
                        }
                    }

                    $uCls = $this->db->safeExec(
                        "update db_lms_classes set remaining_sessions = (select count(*) from db_lms_sessions where class_id = ? and status = 'upcoming') where id = ?",
                        array($classId, $classId)
                    );
                    if ($uCls === false) {
                        throw new \RuntimeException("Update class remaining_sessions failed for class {$classId}");
                    }
                }

                $this->db->commit();
                if ($createdForClass > 0) {
                    $totalCreated += $createdForClass;
                    $classesAffected++;
                }
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                error_log(sprintf('[LMS] bulk session insert failed class=%d: %s', $classId, $e->getMessage()));
                $bulkErrors++;
            }
        }

        if ($totalCreated > 0) {
            $weeks = max(4, (int) ceil((strtotime($toDate) - strtotime($fromDate)) / (7 * 86400)) + 4);
            $this->ensureUpcomingSessionStudents($fromDate, $weeks);
        }

        return array(
            'total_created'    => $totalCreated,
            'classes_affected' => $classesAffected,
            'errors'           => $bulkErrors,
        );
    }

    private function normalizeSlotTime($time)
    {
        $t = (string) $time;
        return strlen($t) === 5 ? $t . ':00' : $t;
    }

    private function preloadExistingSlots($classId, $startDate, $endDate)
    {
        $map = array();
        $rows = $this->db->safeFetch(
            'select session_date, start_time from db_lms_sessions where class_id = ? and session_date between ? and ?',
            array((int) $classId, (string) $startDate, (string) $endDate)
        );
        foreach ($rows as $r) {
            $map[(string) $r['session_date'] . '|' . $this->normalizeSlotTime($r['start_time'])] = true;
        }
        return $map;
    }

    private function preloadExistingSlotsForClasses(array $classIds, $startDate, $endDate)
    {
        $map = array();
        $classIds = array_values(array_unique(array_filter(array_map('intval', $classIds))));
        if (empty($classIds)) {
            return $map;
        }
        $ph = implode(',', array_fill(0, count($classIds), '?'));
        $params = array_merge($classIds, array((string) $startDate, (string) $endDate));
        $rows = $this->db->safeFetch(
            "select class_id, session_date, start_time from db_lms_sessions where class_id in ({$ph}) and session_date between ? and ?",
            $params
        );
        foreach ($rows as $r) {
            $key = (int) $r['class_id'] . '|' . (string) $r['session_date'] . '|' . $this->normalizeSlotTime($r['start_time']);
            $map[$key] = true;
        }
        return $map;
    }

    /**
     * Giải quyết snapshot học phí 1 buổi (price_per_session) và % phí GV nhận (teacher_percentage)
     * theo thứ tự ưu tiên: cycle -> class -> teacher.
     *
     * @param int $classId
     * @param int $cycleId
     * @param int $teacherId
     * @return array array('price_per_session' => float|null, 'teacher_percentage' => float|null)
     */
    public function resolveSessionFeeSnapshot($classId, $cycleId = 0, $teacherId = 0)
    {
        $classId   = (int) $classId;
        $cycleId   = (int) $cycleId;
        $teacherId = (int) $teacherId;

        $price = null;
        $pct   = null;

        if ($cycleId <= 0 && $classId > 0) {
            $activeCyc = $this->db->safeFetchOne(
                'select id from db_lms_course_cycles where class_id = ? and status = ? order by cycle_no desc limit 1',
                array($classId, 'active')
            );
            if (!empty($activeCyc['id'])) {
                $cycleId = (int) $activeCyc['id'];
            }
        }

        if ($cycleId > 0) {
            $cyc = $this->db->safeFetchOne(
                'select price_per_session, teacher_percentage, teacher_id from db_lms_course_cycles where id = ? limit 1',
                array($cycleId)
            );
            if (!empty($cyc)) {
                if ($cyc['price_per_session'] !== null) {
                    $price = (float) $cyc['price_per_session'];
                }
                if ($cyc['teacher_percentage'] !== null) {
                    $pct = (float) $cyc['teacher_percentage'];
                }
                if ($teacherId <= 0 && !empty($cyc['teacher_id'])) {
                    $teacherId = (int) $cyc['teacher_id'];
                }
            }
        }

        if ($classId > 0 && ($price === null || $pct === null || $teacherId <= 0)) {
            $cls = $this->db->safeFetchOne(
                'select price_per_session, teacher_percentage, teacher_id from db_lms_classes where id = ? limit 1',
                array($classId)
            );
            if (!empty($cls)) {
                if ($price === null && $cls['price_per_session'] !== null) {
                    $price = (float) $cls['price_per_session'];
                }
                if ($pct === null && $cls['teacher_percentage'] !== null) {
                    $pct = (float) $cls['teacher_percentage'];
                }
                if ($teacherId <= 0 && !empty($cls['teacher_id'])) {
                    $teacherId = (int) $cls['teacher_id'];
                }
            }
        }

        if ($pct === null && $teacherId > 0) {
            $t = $this->db->safeFetchOne(
                'select service_fee_percentage from db_lms_teachers where user_id = ? limit 1',
                array($teacherId)
            );
            if (!empty($t) && $t['service_fee_percentage'] !== null) {
                $pct = (float) $t['service_fee_percentage'];
            }
        }

        return array(
            'price_per_session'  => $price,
            'teacher_percentage' => $pct,
        );
    }

    /**
     * Đảm bảo session_students tồn tại cho mọi session upcoming trong khoảng,
     * cho mọi học viên active của lớp (idempotent).
     *
     * Dùng cho cron session_generate: HV nhập lớp giữa kỳ (EnrolmentService
     * đã sync từ hôm nay), hoặc session sinh ra trước khi enrol → row nộp bài
     * được đảm bảo, HV không phải chạm UI mới có row.
     *
     * @param string $fromDate 'Y-m-d' (mặc định hôm nay)
     * @param int    $weeks    khoảng tuần cần xử lý
     * @param bool   $dryRun   true → chỉ đếm, không ghi DB
     * @return int số row session_students mới (hoặc sẽ tạo nếu dry-run)
     */
    public function ensureUpcomingSessionStudents($fromDate = null, $weeks = self::DEFAULT_LOOKAHEAD_WEEKS, $dryRun = false)
    {
        $start = $fromDate === null ? date('Y-m-d') : (string) $fromDate;
        $end   = date('Y-m-d', strtotime('+' . (int) $weeks . ' weeks', strtotime($start)));

        $sessions = $this->db->safeFetch(
            'select s.id, s.class_id, s.cycle_id from db_lms_sessions s'
            . ' join db_lms_classes c on c.id = s.class_id and c.deleted_at is null'
            . ' where s.status = ? and s.session_date between ? and ?',
            array('upcoming', $start, $end)
        );

        $created = 0;
        if (empty($sessions)) {
            return $created;
        }

        // PERF-02: preload thay vì query theo từng session/cặp (S×N → vài query cố định).
        $cycleIds = array();
        $classIds = array();
        $sessionIds = array();
        foreach ($sessions as $sess) {
            $sessionIds[] = (int) $sess['id'];
            if (!empty($sess['cycle_id'])) {
                $cycleIds[(int) $sess['cycle_id']] = true;
            } else {
                $classIds[(int) $sess['class_id']] = true;
            }
        }

        $studentsByCycle = array();
        foreach (array_chunk(array_keys($cycleIds), 500) as $chunk) {
            $rows = $this->db->safeFetch(
                'select cycle_id, student_id from db_lms_cycle_students where status = ? and cycle_id in ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')',
                array_merge(array('active'), $chunk)
            );
            foreach ($rows as $r) {
                $studentsByCycle[(int) $r['cycle_id']][] = (int) $r['student_id'];
            }
        }
        $studentsByClass = array();
        foreach (array_chunk(array_keys($classIds), 500) as $chunk) {
            $rows = $this->db->safeFetch(
                'select class_id, student_id from db_lms_class_students where status = ? and class_id in ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')',
                array_merge(array('active'), $chunk)
            );
            foreach ($rows as $r) {
                $studentsByClass[(int) $r['class_id']][] = (int) $r['student_id'];
            }
        }

        $existingPairs = array();
        foreach (array_chunk($sessionIds, 500) as $chunk) {
            $rows = $this->db->safeFetch(
                'select session_id, student_id from db_lms_session_students where session_id in ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')',
                $chunk
            );
            foreach ($rows as $r) {
                $existingPairs[(int) $r['session_id'] . ':' . (int) $r['student_id']] = true;
            }
        }

        $toInsert = array();
        foreach ($sessions as $sess) {
            $sessionId = (int) $sess['id'];
            if (!empty($sess['cycle_id'])) {
                $studentIds = isset($studentsByCycle[(int) $sess['cycle_id']]) ? $studentsByCycle[(int) $sess['cycle_id']] : array();
            } else {
                $studentIds = isset($studentsByClass[(int) $sess['class_id']]) ? $studentsByClass[(int) $sess['class_id']] : array();
            }
            foreach ($studentIds as $studentId) {
                $pairKey = $sessionId . ':' . $studentId;
                if (isset($existingPairs[$pairKey])) {
                    continue;
                }
                if ($dryRun) {
                    $created++;
                    continue;
                }
                $toInsert[] = array($sessionId, $studentId, 'not_submitted');
                $existingPairs[$pairKey] = true;
            }
        }

        if ($dryRun || empty($toInsert)) {
            return $created;
        }

        // PERF-01: Multi-row insert theo lô 200 bản ghi/lần trong transaction và kiểm tra affectedRows
        $ownsTx = !$this->db->inTransaction();
        if ($ownsTx) {
            $this->db->beginTransaction();
        }
        try {
            foreach (array_chunk($toInsert, 200) as $chunk) {
                $rowPlaceholders = array_fill(0, count($chunk), '(?, ?, ?)');
                $flatParams = array();
                foreach ($chunk as $row) {
                    $flatParams[] = $row[0];
                    $flatParams[] = $row[1];
                    $flatParams[] = $row[2];
                }
                $sql = 'INSERT IGNORE INTO db_lms_session_students (session_id, student_id, status) VALUES '
                    . implode(', ', $rowPlaceholders);
                $ok = $this->db->safeExec($sql, $flatParams);
                if ($ok === false) {
                    throw new \RuntimeException('Không thể tạo hàng loạt session_students.');
                }
                $created += max(0, $this->db->affectedRows());
            }
            if ($ownsTx) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log('[LMS] bulk session_students creation failed: ' . $e->getMessage());
            throw $e;
        }

        return $created;
    }

    /**
     * Dry-run counterpart for session_students. It counts rows that would be
     * created for both existing upcoming sessions and virtual sessions that
     * generateUpcoming(--dry-run) would create in the same invocation.
     */
    public function estimateUpcomingSessionStudents($fromDate = null, $weeks = self::DEFAULT_LOOKAHEAD_WEEKS)
    {
        $start = $fromDate === null ? date('Y-m-d') : (string) $fromDate;
        $end = date('Y-m-d', strtotime('+' . (int) $weeks . ' weeks', strtotime($start)));
        // The write path syncs every existing upcoming session, even if its
        // class is paused or its original schedule has since changed.
        $existingRow = $this->db->safeFetchOne(
            'select count(*) as c from db_lms_sessions s'
            . ' join db_lms_classes c on c.id=s.class_id and c.deleted_at is null'
            . ' left join db_lms_cycle_students ccs on ccs.cycle_id=s.cycle_id and ccs.status=?'
            . ' left join db_lms_class_students cs on cs.class_id=c.id and cs.status=? and s.cycle_id is null'
            . ' left join db_lms_session_students ss on ss.session_id=s.id'
            . ' and ss.student_id=coalesce(ccs.student_id,cs.student_id)'
            . ' where s.status=? and s.session_date between ? and ?'
            . ' and coalesce(ccs.student_id,cs.student_id) is not null and ss.id is null',
            array('active', 'active', 'upcoming', $start, $end)
        );
        $count = isset($existingRow['c']) ? (int) $existingRow['c'] : 0;
        $cycles = $this->db->safeFetch(
            'select cc.id as cycle_id, cc.class_id, cc.total_sessions'
            . ' from db_lms_course_cycles cc join db_lms_classes c on c.id = cc.class_id'
            . ' where cc.status = ? and c.status = ? and c.deleted_at is null',
            array('active', 'active')
        );

        // Legacy active classes without cycle rows remain supported during rollout.
        $legacyClasses = $this->db->safeFetch(
            'select c.id from db_lms_classes c where c.status = ? and c.deleted_at is null'
            . ' and not exists (select 1 from db_lms_course_cycles cc where cc.class_id = c.id)',
            array('active')
        );

        $cycleIds = array_values(array_unique(array_filter(array_map('intval', array_column($cycles, 'cycle_id')))));
        $legacyClassIds = array_values(array_unique(array_filter(array_map('intval', array_column($legacyClasses, 'id')))));

        // Preload toàn bộ existing slots cho cả cycle classes và legacy classes (BASE-PERF-01/02)
        $allClassIds = array_values(array_unique(array_merge(
            array_map('intval', array_column($cycles, 'class_id')),
            $legacyClassIds
        )));
        $existingSlotsMap = $this->preloadExistingSlotsForClasses($allClassIds, $start, $end);

        // Preload toàn bộ students, schedules và scheduled count để triệt tiêu hoàn toàn N+1 query
        $cycleStudentsMap = array();
        $cycleSchedulesMap = array();
        $cycleSessionCountMap = array();
        if (!empty($cycleIds)) {
            $cycPh = implode(',', array_fill(0, count($cycleIds), '?'));

            $stuRows = $this->db->safeFetch(
                'select cycle_id, student_id from db_lms_cycle_students where cycle_id in (' . $cycPh . ') and status = ?',
                array_merge($cycleIds, array('active'))
            );
            foreach ($stuRows as $sr) {
                $cycleStudentsMap[(int) $sr['cycle_id']][] = (int) $sr['student_id'];
            }

            $schRows = $this->db->safeFetch(
                'select cycle_id, day_of_week, start_time, effective_from, effective_to from db_lms_cycle_schedules where cycle_id in (' . $cycPh . ')',
                $cycleIds
            );
            foreach ($schRows as $sr) {
                $cycleSchedulesMap[(int) $sr['cycle_id']][] = $sr;
            }

            $cntRows = $this->db->safeFetch(
                'select cycle_id, count(*) as c from db_lms_sessions where cycle_id in (' . $cycPh . ') group by cycle_id',
                $cycleIds
            );
            foreach ($cntRows as $cr) {
                $cycleSessionCountMap[(int) $cr['cycle_id']] = (int) $cr['c'];
            }
        }

        $classSchedulesMap = array();
        if (!empty($allClassIds)) {
            $clsPh = implode(',', array_fill(0, count($allClassIds), '?'));
            $clsSchRows = $this->db->safeFetch(
                'select class_id, day_of_week, start_time, effective_from, effective_to from db_lms_schedules where class_id in (' . $clsPh . ')',
                $allClassIds
            );
            foreach ($clsSchRows as $csr) {
                $classSchedulesMap[(int) $csr['class_id']][] = $csr;
            }
        }

        $legacyStudentsMap = array();
        if (!empty($legacyClassIds)) {
            $legPh = implode(',', array_fill(0, count($legacyClassIds), '?'));
            $legStuRows = $this->db->safeFetch(
                'select class_id, student_id from db_lms_class_students where class_id in (' . $legPh . ') and status = ?',
                array_merge($legacyClassIds, array('active'))
            );
            foreach ($legStuRows as $lsr) {
                $legacyStudentsMap[(int) $lsr['class_id']][] = (int) $lsr['student_id'];
            }
        }

        foreach ($cycles as $cycle) {
            $classId = (int) $cycle['class_id'];
            $cycleId = (int) $cycle['cycle_id'];
            $students = isset($cycleStudentsMap[$cycleId]) ? $cycleStudentsMap[$cycleId] : array();
            if (empty($students)) {
                continue;
            }
            $schedules = isset($cycleSchedulesMap[$cycleId]) ? $cycleSchedulesMap[$cycleId] : array();
            $scheduled = isset($cycleSessionCountMap[$cycleId]) ? $cycleSessionCountMap[$cycleId] : 0;
            $capacity = (int) $cycle['total_sessions'] > 0
                ? max(0, (int) $cycle['total_sessions'] - $scheduled)
                : 10000;
            if (empty($schedules)) {
                // Match generateForCycle's compatibility fallback for classes
                // whose legacy schedule was edited after cycle initialization.
                $schedules = isset($classSchedulesMap[$classId]) ? $classSchedulesMap[$classId] : array();
            }
            $wouldCreate = 0;
            $day = strtotime($start);
            $endTs = strtotime($end);
            while ($day <= $endTs) {
                $dateStr = date('Y-m-d', $day);
                $dow = (int) date('N', $day) + 1;
                foreach ($schedules as $schedule) {
                    if ((int) $schedule['day_of_week'] !== $dow
                        || strcmp($dateStr, (string) $schedule['effective_from']) < 0
                        || (!empty($schedule['effective_to']) && strcmp($dateStr, (string) $schedule['effective_to']) > 0)) {
                        continue;
                    }
                    $slotKey = $classId . '|' . $dateStr . '|' . $this->normalizeSlotTime($schedule['start_time']);
                    if (isset($existingSlotsMap[$slotKey])) {
                        // Existing rows were counted in the aggregate above.
                        continue;
                    }
                    $wouldCreate++;
                }
                $day = strtotime('+1 day', $day);
            }
            $count += min($wouldCreate, $capacity) * count($students);
        }

        foreach ($legacyClasses as $class) {
            $classId = (int) $class['id'];
            $students = isset($legacyStudentsMap[$classId]) ? $legacyStudentsMap[$classId] : array();
            $schedules = isset($classSchedulesMap[$classId]) ? $classSchedulesMap[$classId] : array();
            $day = strtotime($start);
            $endTs = strtotime($end);
            while ($day <= $endTs) {
                $dateStr = date('Y-m-d', $day);
                $dow = (int) date('N', $day) + 1;
                foreach ($schedules as $schedule) {
                    if ((int) $schedule['day_of_week'] !== $dow
                        || strcmp($dateStr, (string) $schedule['effective_from']) < 0
                        || (!empty($schedule['effective_to']) && strcmp($dateStr, (string) $schedule['effective_to']) > 0)) {
                        continue;
                    }
                    $slotKey = $classId . '|' . $dateStr . '|' . $this->normalizeSlotTime($schedule['start_time']);
                    if (!isset($existingSlotsMap[$slotKey])) {
                        $count += count($students);
                    }
                }
                $day = strtotime('+1 day', $day);
            }
        }
        return $count;
    }

    /**
     * Tính hạn nộp BTVN: session_date + 1 ngày + classes.hw_deadline_time.
     *
     * @param string $sessionDate 'Y-m-d'
     * @param string|null $deadlineTime 'HH:MM' từ classes.hw_deadline_time
     * @return string|null DATETIME
     */
    public function computeHwDeadline($sessionDate, $deadlineTime = null)
    {
        if ($deadlineTime === null || trim((string) $deadlineTime) === '') {
            return null;
        }
        $ts = strtotime((string) $sessionDate . ' +1 day');
        if ($ts === false) {
            return null;
        }
        // TIME column trả 'HH:MM:SS' → chỉ giữ 'HH:MM'
        $time = substr(trim((string) $deadlineTime), 0, 5);
        if ($time === '') {
            return null;
        }
        return date('Y-m-d', $ts) . ' ' . $time . ':00';
    }

    /**
     * Lấy (hoặc tạo) session_students cho các học viên active của lớp.
     *
     * @param int $sessionId
     * @return int số row được đảm bảo tồn tại
     */
    public function ensureSessionStudents($sessionId)    {
        $sessionId = (int) $sessionId;
        if ($sessionId <= 0) {
            return 0;
        }

        $session = $this->db->safeFetchOne(
            'select class_id, cycle_id from db_lms_sessions where id = ? limit 1',
            array($sessionId)
        );
        if (empty($session)) {
            return 0;
        }

        $students = !empty($session['cycle_id'])
            ? $this->db->safeFetch(
                'select student_id from db_lms_cycle_students where cycle_id = ? and status = ?',
                array((int) $session['cycle_id'], 'active')
            )
            : $this->db->safeFetch(
                'select student_id from db_lms_class_students where class_id = ? and status = ?',
                array((int) $session['class_id'], 'active')
            );

        $existing = $this->db->safeFetch(
            'select student_id from db_lms_session_students where session_id = ?',
            array($sessionId)
        );
        $existingMap = array();
        foreach ($existing as $eRow) {
            $existingMap[(int) $eRow['student_id']] = true;
        }

        $missingIds = array();
        foreach ($students as $row) {
            $stId = (int) $row['student_id'];
            if (!isset($existingMap[$stId])) {
                $missingIds[] = $stId;
            }
        }

        if (!empty($missingIds)) {
            $placeholders = array();
            $params = array();
            foreach ($missingIds as $stId) {
                $placeholders[] = '(?, ?, ?)';
                $params[] = $sessionId;
                $params[] = $stId;
                $params[] = 'not_submitted';
            }
            $sql = 'insert ignore into db_lms_session_students (session_id, student_id, status) values '
                . implode(', ', $placeholders);

            $ownsTx = !$this->db->inTransaction();
            if ($ownsTx) {
                $this->db->beginTransaction();
            }
            try {
                $ok = $this->db->safeExec($sql, $params);
                if ($ok === false) {
                    throw new \RuntimeException('Không thể tạo session_students.');
                }
                $inserted = $this->db->affectedRows();
                if ($ownsTx) {
                    $this->db->commit();
                }
                return count($existingMap) + max(0, $inserted);
            } catch (\Throwable $e) {
                if ($ownsTx && $this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                error_log('[LMS] ensureSessionStudents failed: ' . $e->getMessage());
                throw $e;
            }
        }

        return count($existingMap);
    }

    /** Detect MySQL duplicate-entry errors without hiding other DB failures. */
    private function isDuplicateKeyException(\PDOException $e)
    {
        return isset($e->errorInfo[1]) && (int) $e->errorInfo[1] === 1062;
    }

    /**
     * Check trùng lịch của GV tại một ngày cụ thể (BR-SCHED-01) — dùng cho
     * admin duyệt add_session / change_schedule (ADM-05).
     *
     * Khác ScheduleService::hasConflict() (lịch cố định theo day_of_week): đây
     * check các row db_lms_sessions cùng teacher + cùng session_date + overlap
     * thời gian, bỏ qua buổi đã cancelled.
     *
     * @param int    $teacherId
     * @param string $sessionDate     'Y-m-d'
     * @param string $startTime       'H:i'
     * @param string $endTime         'H:i'
     * @param int    $excludeSessionId id session cần bỏ qua khi tự sửa
     * @return bool
     */
    public function hasTeacherScheduleConflict($teacherId, $sessionDate, $startTime, $endTime, $excludeSessionId = null)
    {
        $teacherId = (int) $teacherId;
        if ($teacherId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $sessionDate)) {
            return false;
        }

        $sql = 'select id from db_lms_sessions'
            . ' where teacher_id = ? and session_date = ? and status <> ?'
            . ' and start_time < ? and end_time > ?';
        $params = array($teacherId, (string) $sessionDate, 'cancelled', (string) $endTime, (string) $startTime);

        $excludeSessionId = (int) $excludeSessionId;
        if ($excludeSessionId > 0) {
            $sql .= ' and id <> ?';
            $params[] = $excludeSessionId;
        }
        $sql .= ' limit 1';

        $row = $this->db->safeFetchOne($sql, $params);
        return !empty($row);
    }

    // ===================== TCH-01/02 — Quản lý lịch (portal Teacher) =====================

    /**
     * Danh sách buổi học của GV trong $weeks tuần từ thứ 2 $monday (1 query).
     * Trả map 'Y-m-d' => array(sessions) để calendar group mà không query per-cell.
     *
     * @param int    $teacherId
     * @param string $monday 'Y-m-d' (thứ 2)
     * @param int    $weeks
     * @return array map date => array(rows)
     */
    public function listWeek($teacherId, $monday, $weeks = 1)
    {
        $teacherId = (int) $teacherId;
        $weeks     = max(1, (int) $weeks);
        $startTs   = strtotime((string) $monday);
        if ($teacherId <= 0 || $startTs === false) {
            return array();
        }
        $start = date('Y-m-d', $startTs);
        $end   = date('Y-m-d', strtotime('+' . ($weeks * 7 - 1) . ' days', $startTs));

        $rows = $this->db->safeFetch(
            'select s.id, s.class_id, s.teacher_id, s.session_date, s.start_time, s.end_time, s.status,'
            . ' s.lesson_summary, s.hw_content, s.hw_deadline, s.hw_attached_files,'
            . ' s.topic_id, s.topic_ids, s.summary_submitted_at, s.is_summary_late,'
            . ' c.class_code, c.class_type, c.hw_deadline_time, c.hw_deadline_ticks, c.subject_id,'
            . ' c.name as class_name, c.hw_check_hours, c.hw_check_mode, c.hw_check_time, c.hw_check_ticks, c.test_grace_ticks'
            . ' from db_lms_sessions s'
            . ' join db_lms_classes c on c.id = s.class_id and c.deleted_at is null'
            . ' where s.teacher_id = ? and s.session_date between ? and ?'
            . ' order by s.session_date, s.start_time',
            array($teacherId, $start, $end)
        );

        $map = array();
        foreach ($rows as $row) {
            $date = (string) $row['session_date'];
            if (!isset($map[$date])) {
                $map[$date] = array();
            }
            $map[$date][] = $row;
        }
        return $map;
    }

    /**
     * Chi tiết 1 buổi cho GV (row-level: join classes, teacher_id phải khớp).
     * Bổ sung topics của subject để multi-select chuyên đề.
     *
     * @param int $sessionId
     * @param int $teacherId
     * @return array|null
     */
    public function getSessionForTeacher($sessionId, $teacherId)
    {
        $sessionId = (int) $sessionId;
        $teacherId = (int) $teacherId;
        if ($sessionId <= 0 || $teacherId <= 0) {
            return null;
        }

        $row = $this->db->safeFetchOne(
            'select s.id, s.class_id, s.cycle_id, s.session_date, s.start_time, s.end_time, s.status,'
            . ' s.lesson_summary, s.hw_content, s.hw_deadline, s.hw_attached_files,'
            . ' s.topic_id, s.topic_ids, s.summary_submitted_at, s.is_summary_late,'
            . ' c.class_code, c.class_type, c.subject_id, c.name as class_name,'
            . ' coalesce(cc.hw_deadline_time, c.hw_deadline_time) as hw_deadline_time,'
            . ' coalesce(cc.hw_deadline_ticks, c.hw_deadline_ticks) as hw_deadline_ticks,'
            . ' coalesce(cc.hw_check_hours, c.hw_check_hours) as hw_check_hours,'
            . ' coalesce(cc.hw_check_mode, c.hw_check_mode) as hw_check_mode,'
            . ' coalesce(cc.hw_check_time, c.hw_check_time) as hw_check_time,'
            . ' coalesce(cc.hw_check_ticks, c.hw_check_ticks) as hw_check_ticks,'
            . ' coalesce(cc.test_grace_ticks, c.test_grace_ticks) as test_grace_ticks'
            . ' from db_lms_sessions s'
            . ' join db_lms_classes c on c.id = s.class_id and c.deleted_at is null'
            . ' left join db_lms_course_cycles cc on cc.id = s.cycle_id'
            . ' where s.id = ? and s.teacher_id = ?'
            . ' limit 1',
            array($sessionId, $teacherId)
        );
        if (empty($row) || !is_array($row)) {
            return null;
        }

        $cycleId = isset($row['cycle_id']) ? (int) $row['cycle_id'] : 0;
        if ($cycleId > 0) {
            $row['topics'] = $this->db->safeFetch(
                'select t.id, t.name from db_lms_cycle_topics ct'
                . ' join db_lms_topics t on t.id = ct.topic_id'
                . ' where ct.cycle_id = ? order by ct.order_index, t.id',
                array($cycleId)
            );
        } else {
            $row['topics'] = $this->db->safeFetch(
                'select t.id, t.name from db_lms_class_topics ct'
                . ' join db_lms_topics t on t.id = ct.topic_id'
                . ' where ct.class_id = ? order by ct.order_index, t.id',
                array((int) $row['class_id'])
            );
            if (empty($row['topics'])) {
                // Lớp cũ chưa được gán chuyên đề: giữ fallback theo môn học.
                $row['topics'] = $this->db->safeFetch(
                    'select id, name from db_lms_topics where subject_id = ? order by order_index, name',
                    array((int) $row['subject_id'])
                );
            }
        }
        $row['topic_ids'] = \Lms\UserService::decodeJsonArray(isset($row['topic_ids']) ? $row['topic_ids'] : array());

        return $row;
    }

    /**
     * GV ghi lesson summary + giao BTVN (row-level + BR deadline 12h trưa hôm sau).
     *
     * @param int         $sessionId
     * @param int         $teacherId
     * @param array       $in     topic_ids[], lesson_summary, hw_content, hw_deadline,
     *                              replace_files
     * @param array|null  $files  $_FILES['hw_files'] (null → không upload)
     * @return bool
     */
    public function updateLessonSummary($sessionId, $teacherId, array $in, $files = null)
    {
        $this->clearErrors();

        $sessionId = (int) $sessionId;
        $teacherId = (int) $teacherId;
        if ($sessionId <= 0 || $teacherId <= 0) {
            $this->addError('session_id', 'Buổi học không hợp lệ.');
            return false;
        }

        $session = $this->getSessionForTeacher($sessionId, $teacherId);
        if ($session === null) {
            $this->addError('session_id', 'Buổi học không tồn tại hoặc không thuộc lớp của bạn.');
            return false;
        }

        // BR deadline: 12h trưa ngày kế tiếp buổi học.
        // - Nếu GV đã cập nhật Lesson Summary & BTVN TRƯỚC deadline, các lần chỉnh sửa
        //   sau deadline KHÔNG bị coi là giao trễ và KHÔNG ghi nhận tick vi phạm (BTVN-01).
        // - Nếu chưa từng nộp trước deadline mà sau deadline mới giao bổ sung: vẫn cho lưu
        //   nhưng đánh cờ is_summary_late và ghi nhận 1 tick vi phạm.
        $deadline = $this->computeHwDeadline(
            (string) $session['session_date'],
            isset($session['hw_deadline_time']) ? $session['hw_deadline_time'] : null
        );
        $alreadySubmittedOnTime = !empty($session['summary_submitted_at'])
            && empty($session['is_summary_late'])
            && ($deadline === null || strcmp((string) $session['summary_submitted_at'], $deadline) <= 0);
        $isLate = !$alreadySubmittedOnTime
            && ($deadline !== null && strcmp($this->now(), $deadline) > 0);
        $this->lastUpdateLate = $isLate;

        // topic_ids: phải thuộc lộ trình của lớp (cycle/class topics)
        $topicIds = array();
        $rawTopics = isset($in['topic_ids']) ? (array) $in['topic_ids'] : array();
        $validTopicIds = array();
        foreach ($session['topics'] as $t) {
            $validTopicIds[] = (int) $t['id'];
        }
        foreach ($rawTopics as $tid) {
            $tid = (int) $tid;
            if ($tid <= 0) {
                continue;
            }
            if (!in_array($tid, $validTopicIds, true)) {
                $this->addError('topic_ids', 'Chuyên đề được chọn không thuộc lộ trình của lớp.');
                return false;
            }
            $topicIds[] = $tid;
        }
        $topicIds = array_values(array_unique($topicIds));

        $lessonSummary = isset($in['lesson_summary']) ? trim((string) $in['lesson_summary']) : '';
        $hwContent     = isset($in['hw_content']) ? trim((string) $in['hw_content']) : '';

        // Hạn nộp BTVN: rỗng → mặc định computeHwDeadline; phải >= session_date
        $hwDeadline = null;
        if (isset($in['hw_deadline']) && trim((string) $in['hw_deadline']) !== '') {
            $hwDeadline = trim((string) $in['hw_deadline']);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $hwDeadline)) {
                $this->addError('hw_deadline', 'Hạn nộp BTVN sai định dạng.');
                return false;
            }
            $check = str_replace('T', ' ', $hwDeadline) . ':00';
            if (strcmp($check, (string) $session['session_date'] . ' 00:00:00') < 0) {
                $this->addError('hw_deadline', 'Hạn nộp BTVN phải từ ngày diễn ra buổi học trở đi.');
                return false;
            }
            $hwDeadline = str_replace('T', ' ', $hwDeadline) . ':00';
        }
        if ($hwDeadline === null) {
            if ($isLate) {
                // Nếu giáo viên giao bài trễ, gia hạn mặc định 3 ngày tính từ hôm nay lúc 23:59:59 để học sinh kịp làm
                $hwDeadline = date('Y-m-d 23:59:59', strtotime('+3 days'));
            } elseif ($deadline !== null) {
                $hwDeadline = $deadline;
            } else {
                // Nếu lớp không áp dụng hạn giao bài, mặc định gia hạn +3 ngày tính từ hôm nay lúc 23:59:59
                $hwDeadline = date('Y-m-d 23:59:59', strtotime('+3 days'));
            }
        }

        // File đính kèm: merge hoặc thay thế
        $replaceFiles = !empty($in['replace_files']);
        $attached = $replaceFiles
            ? array()
            : \Lms\UserService::decodeJsonArray(isset($session['hw_attached_files']) ? $session['hw_attached_files'] : array());

        // Loại bỏ các file cũ được đánh dấu xoá (chỉ unlink khỏi đĩa SAU khi DB commit thành công)
        $removeFiles = isset($in['remove_hw_files']) ? (array) $in['remove_hw_files'] : (isset($in['remove_files']) ? (array) $in['remove_files'] : array());
        $removedToUnlink = array();
        if (!empty($removeFiles) && !empty($attached)) {
            $filtered = array();
            foreach ($attached as $item) {
                $itemStr = (string) $item;
                if (!in_array($itemStr, $removeFiles, true)) {
                    $filtered[] = $item;
                } elseif (strpos($itemStr, '..') === false && strpos($itemStr, 'hw/') === 0) {
                    $removedToUnlink[] = $itemStr;
                }
            }
            $attached = $filtered;
        }

        $newUploadedPaths = array();
        if ($files !== null) {
            $month = date('Ym', strtotime((string) $session['session_date']));
            $saveOpts = array(
                'maxFiles' => self::MAX_ATTACHED_FILES,
                'maxSize'  => 50 * 1024 * 1024,
            );
            if (PHP_SAPI === 'cli') {
                $saveOpts['cli'] = true;
            }
            $res = lms_save_files($files, 'hw/' . $month, $saveOpts);
            if (empty($res['ok'])) {
                $this->addError('hw_files', $res['error'] !== '' ? $res['error'] : 'Không lưu được file đính kèm.');
                return false;
            }
            $newUploadedPaths = $res['paths'];
            $attached = array_merge($attached, $newUploadedPaths);
            if (count($attached) > self::MAX_ATTACHED_FILES) {
                lms_delete_uploaded_files($newUploadedPaths);
                $this->addError('hw_files', 'Tổng số file đính kèm không quá ' . self::MAX_ATTACHED_FILES . '.');
                return false;
            }
        }

        $before = $this->db->safeFetchOne(
            'select * from db_lms_sessions where id = ? limit 1',
            array($sessionId)
        );

        // Giữ nguyên mốc summary_submitted_at của lần nộp đầu tiên (BTVN-01)
        $submittedAt = !empty($session['summary_submitted_at'])
            ? (string) $session['summary_submitted_at']
            : $this->now();

        $data = array(
            'lesson_summary'       => $lessonSummary !== '' ? $lessonSummary : null,
            'hw_content'           => $hwContent !== '' ? $hwContent : null,
            'hw_deadline'          => $hwDeadline,
            'hw_attached_files'    => $attached !== array() ? json_encode($attached, JSON_UNESCAPED_UNICODE) : null,
            'topic_ids'            => $topicIds !== array() ? json_encode($topicIds, JSON_UNESCAPED_UNICODE) : null,
            'topic_id'             => $topicIds !== array() ? $topicIds[0] : null,
            'summary_submitted_at' => $submittedAt,
        );

        if ($isLate || !empty($session['is_summary_late'])) {
            $data['is_summary_late'] = 1;
        }

        // REMAIN-LOGIC-01: Chỉ chuyển sang finished khi đã qua thời điểm kết thúc buổi học (session_date + end_time)
        $endTimeStr = !empty($session['end_time']) ? (string) $session['end_time'] : '00:00:00';
        $sessionEnd = strtotime((string) $session['session_date'] . ' ' . $endTimeStr);
        if ($sessionEnd !== false && time() >= $sessionEnd) {
            $data['status'] = 'finished';
        }

        $ownsTx = !$this->db->inTransaction();
        if ($ownsTx) {
            $this->db->beginTransaction();
        }
        try {
            $ok = $this->db->update('db_lms_sessions', $data, 'id = ?', array($sessionId));
            if (!$ok) {
                throw new \RuntimeException('Không thể lưu lesson summary. Vui lòng thử lại.');
            }
            if (isset($data['status']) && $data['status'] === 'finished'
                && (string) $session['status'] !== 'finished') {
                $recRes = (new CourseCycleService($this->db))->recordFinishedSessions(array($sessionId));
                if ($recRes === false) {
                    throw new \RuntimeException('Không thể ghi nhận tiến độ hoàn thành buổi học.');
                }
            }
            if ($ownsTx) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            lms_delete_uploaded_files($newUploadedPaths);
            $this->addError('system', 'Không thể lưu lesson summary. Vui lòng thử lại.');
            return false;
        }
        if (!empty($removedToUnlink)) {
            lms_delete_uploaded_files($removedToUnlink);
        }

        $after = $this->db->safeFetchOne(
            'select * from db_lms_sessions where id = ? limit 1',
            array($sessionId)
        );
        $this->audit('update_lesson_summary', 'sessions', $sessionId, $before, $after, 'teacher');

        // Giao bài trễ: Tự động ghi nhận số tick vi phạm theo cấu hình lớp (BTVN-07; idempotent, không ghi đè nếu cron đã tạo)
        if ($isLate) {
            $violationDate = date('Y-m-d', strtotime((string) $session['session_date'] . ' +1 day'));
            $tickAmount = isset($session['hw_deadline_ticks']) ? (int) $session['hw_deadline_ticks'] : 1;
            $this->recordLateLessonSummaryViolation(
                $teacherId,
                (int) $session['class_id'],
                $sessionId,
                $violationDate,
                $tickAmount
            );
        }

        // Gửi thông báo chuông cho toàn bộ học sinh active trong lớp khi có BTVN
        if ($hwContent !== '' || !empty($attached)) {
            $classId = (int) $session['class_id'];
            $students = $this->db->safeFetch(
                'select student_id from db_lms_class_students where class_id = ? and status = ?',
                array($classId, 'active')
            );
            if (!empty($students)) {
                $studentIds = array();
                foreach ($students as $st) {
                    $studentIds[] = (int) $st['student_id'];
                }
                $classCode = isset($session['class_code']) ? (string) $session['class_code'] : '';
                $sessDate = date('d/m', strtotime((string) $session['session_date']));
                $title = 'Bài tập về nhà mới: ' . $classCode . ' - Buổi ' . $sessDate;
                $msg = 'Giáo viên đã giao bài tập về nhà.';
                if ($hwDeadline !== null) {
                    $msg .= ' Hạn nộp: ' . date('H:i d/m/Y', strtotime($hwDeadline)) . '.';
                }
                $linkUrl = function_exists('lms_url_to')
                    ? lms_url_to('student', 'lms-lich-hoc', 'buoi', array('id' => $sessionId))
                    : '/lms/student/lms-lich-hoc/buoi?id=' . $sessionId;

                try {
                    (new NotificationService($this->db))->notifyMany($studentIds, 'homework_assigned', $title, $msg, $linkUrl);
                } catch (\Throwable $e) {
                    error_log('[LMS notif saveLessonSummary] session=' . $sessionId . ': ' . $e->getMessage());
                }
            }
        }

        return true;
    }

    /**
     * Ghi nhận tick vi phạm giao bài trễ (late_lesson_summary) cho giáo viên (idempotent, BTVN-07).
     *
     * @param int    $teacherId
     * @param int    $classId
     * @param int    $sessionId
     * @param string $violationDate Y-m-d
     * @param int    $tickAmount    số tick phạt cấu hình theo lớp (<= 0 → không ghi nhận)
     * @return bool
     */
    protected function recordLateLessonSummaryViolation($teacherId, $classId, $sessionId, $violationDate, $tickAmount = 1)
    {
        $teacherId = (int) $teacherId;
        $classId = (int) $classId;
        $sessionId = (int) $sessionId;
        $violationDate = trim((string) $violationDate);
        $tickAmount = (int) $tickAmount;

        if ($teacherId <= 0 || $sessionId <= 0 || $violationDate === '') {
            return false;
        }
        if ($tickAmount <= 0) {
            return true;
        }

        // Idempotency: Kiểm tra xem đã có tick cho buổi học này chưa
        $exists = $this->db->safeFetchOne(
            'select id from db_lms_violations'
            . ' where teacher_id = ? and session_id = ? and reason = ? and violation_date = ? limit 1',
            array($teacherId, $sessionId, TickService::REASON_LESSON_SUMMARY, $violationDate)
        );
        if (!empty($exists)) {
            return true;
        }

        $ok = $this->db->insert('db_lms_violations', array(
            'teacher_id'     => $teacherId,
            'class_id'       => $classId > 0 ? $classId : null,
            'session_id'     => $sessionId,
            'tick_amount'    => $tickAmount,
            'reason'         => TickService::REASON_LESSON_SUMMARY,
            'note'           => 'Giáo viên cập nhật tóm tắt bài học trễ hạn',
            'auto_generated' => 1,
            'violation_date' => $violationDate,
            'created_by'     => null,
        ));

        if ($ok) {
            $violationId = (int) $this->db->insertId;
            $this->audit(
                'tick_late_lesson_summary_manual_submit',
                'violations',
                $violationId,
                null,
                array(
                    'session_id'     => $sessionId,
                    'teacher_id'     => $teacherId,
                    'tick_amount'    => $tickAmount,
                    'violation_date' => $violationDate,
                ),
                'teacher'
            );

            // Gửi thông báo cho giáo viên
            $title = 'Ghi nhận ' . $tickAmount . ' tick vi phạm: Giao bài trễ hạn';
            $msg   = 'Bạn đã cập nhật tóm tắt buổi học trễ hơn thời hạn quy định. Hệ thống đã tự động ghi nhận ' . $tickAmount . ' tick vi phạm.';
            $link  = function_exists('lms_url_to')
                ? lms_url_to('teacher', 'lms-lich-day', 'buoi', array('id' => $sessionId))
                : '/lms/teacher/lms-lich-day/buoi?id=' . $sessionId;

            try {
                (new NotificationService($this->db))->notify(
                    $teacherId,
                    'violation_tick_late_summary',
                    $title,
                    $msg,
                    $link
                );
            } catch (\Throwable $e) {
                error_log('[LMS notif recordLateLessonSummaryViolation] session=' . $sessionId . ': ' . $e->getMessage());
            }
            return true;
        }

        return false;
    }

    /**
     * Single Source of Truth tính hạn chấm BTVN của giáo viên (BTVN-08).
     *
     * Quy tắc:
     *  - Chưa có hw_submitted_at → null.
     *  - Học sinh nộp trễ hạn (hw_submission_status === 'submitted_late') → null (không áp dụng phạt chấm trễ).
     *  - hw_check_mode === 'disabled' → null.
     *  - hw_check_mode === 'before_next_session' (mặc định lớp 1-1):
     *      mốc hw_check_time (mặc định 00:00:00) của ngày diễn ra buổi kế tiếp không bị hủy
     *      trong cùng lớp (và cùng cycle nếu có). Nếu là buổi cuối khóa không còn buổi kế tiếp →
     *      fallback sang hw_submitted_at + 24 giờ.
     *  - hw_check_mode === 'hours_after_submit' (mặc định lớp nhóm):
     *      hw_submitted_at + hw_check_hours giờ (null nếu hw_check_hours <= 0).
     *
     * @param array $row
     * @return string|null 'Y-m-d H:i:s' hoặc null nếu không áp dụng hạn chấm phạt
     */
    public function computeGradingDeadline(array $row)
    {
        if (empty($row['hw_submitted_at'])) {
            return null;
        }
        if (isset($row['hw_submission_status']) && (string) $row['hw_submission_status'] === 'submitted_late') {
            return null;
        }

        $mode = !empty($row['hw_check_mode']) ? (string) $row['hw_check_mode'] : 'hours_after_submit';
        if ($mode === 'disabled') {
            return null;
        }

        if ($mode === 'before_next_session') {
            $classId     = isset($row['class_id']) ? (int) $row['class_id'] : 0;
            $cycleId     = isset($row['cycle_id']) ? (int) $row['cycle_id'] : 0;
            $sessionDate = isset($row['session_date']) ? trim((string) $row['session_date']) : '';

            $nextDate = null;
            if ($classId > 0 && $sessionDate !== '') {
                $sql = 'select min(session_date) as next_date from db_lms_sessions'
                    . ' where class_id = ? and status <> ? and session_date > ?';
                $params = array($classId, 'cancelled', $sessionDate);
                if ($cycleId > 0) {
                    $sql .= ' and cycle_id = ?';
                    $params[] = $cycleId;
                }
                $nextRow = $this->db->safeFetchOne($sql, $params);
                if (!empty($nextRow['next_date'])) {
                    $nextDate = (string) $nextRow['next_date'];
                }
            }

            if ($nextDate !== null) {
                $checkTime = !empty($row['hw_check_time']) ? trim((string) $row['hw_check_time']) : '00:00:00';
                if (preg_match('/^\d{2}:\d{2}$/', $checkTime)) {
                    $checkTime .= ':00';
                } elseif (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $checkTime)) {
                    $checkTime = '00:00:00';
                }
                return $nextDate . ' ' . $checkTime;
            }

            // Buổi cuối khóa (không có buổi tiếp theo) → fallback hw_submitted_at + 24 giờ
            $fallbackTs = strtotime((string) $row['hw_submitted_at'] . ' +24 hours');
            return $fallbackTs !== false ? date('Y-m-d H:i:s', $fallbackTs) : null;
        }

        // hours_after_submit
        $checkHours = isset($row['hw_check_hours']) ? (int) $row['hw_check_hours'] : 24;
        if ($checkHours <= 0) {
            return null;
        }
        $dueTs = strtotime((string) $row['hw_submitted_at'] . ' +' . $checkHours . ' hours');
        return $dueTs !== false ? date('Y-m-d H:i:s', $dueTs) : null;
    }

    /**
     * Nhãn đếm ngược hạn chấm BTVN cho UI Giáo viên (dùng chung 1-1 và nhóm).
     *
     * @param array    $row
     * @param int|null $nowTs
     * @return array array('label' => string, 'overdue' => bool, 'deadline' => string|null)
     */
    public function formatGradingDueLabel(array $row, $nowTs = null)
    {
        if (empty($row['hw_submitted_at'])) {
            return array('label' => 'Học sinh chưa nộp bài', 'overdue' => false, 'deadline' => null);
        }
        if (isset($row['hw_submission_status']) && (string) $row['hw_submission_status'] === 'submitted_late') {
            return array(
                'label'    => 'HS nộp trễ hạn — không áp dụng hạn chấm phạt',
                'overdue'  => false,
                'deadline' => null,
            );
        }

        $deadline = $this->computeGradingDeadline($row);
        if ($deadline === null) {
            return array(
                'label'    => 'Không áp dụng hạn chấm phạt',
                'overdue'  => false,
                'deadline' => null,
            );
        }

        $dueTs = strtotime($deadline);
        if ($dueTs === false) {
            return array('label' => 'Không áp dụng hạn chấm phạt', 'overdue' => false, 'deadline' => null);
        }

        $now  = $nowTs !== null ? (int) $nowTs : time();
        $diff = $dueTs - $now;
        $dueDisplay = date('H:i d/m/Y', $dueTs);

        if ($diff < 0) {
            $mins = max(1, (int) round(abs($diff) / 60));
            $label = $mins >= 60
                ? 'Hạn chấm: bạn đã chấm trễ ' . (int) round($mins / 60) . ' giờ (hạn ' . $dueDisplay . ')'
                : 'Hạn chấm: bạn đã chấm trễ ' . $mins . ' phút (hạn ' . $dueDisplay . ')';
            return array('label' => $label, 'overdue' => true, 'deadline' => $deadline);
        }

        $hours = (int) round($diff / 3600);
        $label = $hours >= 1
            ? 'Hạn chấm: bạn còn ' . $hours . ' giờ để chấm (trước ' . $dueDisplay . ')'
            : 'Hạn chấm: bạn còn ' . max(1, (int) round($diff / 60)) . ' phút để chấm (trước ' . $dueDisplay . ')';
        return array('label' => $label, 'overdue' => false, 'deadline' => $deadline);
    }

    /**
     * Danh sách học viên của buổi học để chấm BTVN (row-level qua session→class).
     *
     * @param int $sessionId
     * @param int $teacherId
     * @return array
     */
    public function listSessionStudentsForGrading($sessionId, $teacherId)
    {
        $sessionId = (int) $sessionId;
        $teacherId = (int) $teacherId;
        if ($sessionId <= 0 || $teacherId <= 0) {
            return array();
        }

        $rows = $this->db->safeFetch(
            'select ss.id, ss.student_id, ss.hw_submission_files, ss.hw_submitted_at,'
            . ' ss.hw_submission_status, ss.teacher_feedback_text, ss.teacher_feedback_files,'
            . ' ss.hw_graded_at, ss.is_graded_late, ss.grade, ss.status,'
            . ' s.student_code, s.full_name, s.grade as student_grade,'
            . ' u.username, u.email, u.phone,'
            . ' ses.class_id, ses.cycle_id, ses.session_date, ses.start_time, ses.end_time,'
            . ' c.class_type, c.class_code, c.name as class_name,'
            . ' coalesce(cc.hw_check_hours, c.hw_check_hours) as hw_check_hours,'
            . ' coalesce(cc.hw_check_mode, c.hw_check_mode) as hw_check_mode,'
            . ' coalesce(cc.hw_check_time, c.hw_check_time) as hw_check_time,'
            . ' coalesce(cc.hw_check_ticks, c.hw_check_ticks) as hw_check_ticks'
            . ' from db_lms_session_students ss'
            . ' join db_lms_sessions ses on ses.id = ss.session_id'
            . ' join db_lms_classes c on c.id = ses.class_id and c.deleted_at is null'
            . ' left join db_lms_course_cycles cc on cc.id = ses.cycle_id'
            . ' join db_lms_students s on s.user_id = ss.student_id'
            . ' left join db_lms_users u on u.id = ss.student_id'
            . ' where ss.session_id = ? and ses.teacher_id = ?'
            . ' order by s.full_name, ss.id',
            array($sessionId, $teacherId)
        );

        if (!empty($rows)) {
            $entriesByStudent = $this->listHomeworkEntriesForSession($sessionId);
            foreach ($rows as $i => $r) {
                $stId = (int) $r['student_id'];
                $rows[$i]['homework_entries'] = isset($entriesByStudent[$stId]) ? $entriesByStudent[$stId] : array();
            }
        }

        return $rows;
    }

    /**
     * GV chấm BTVN cho 1 học viên (row-level qua session→class).
     *
     * BTVN-09 (Phase 3): Hỗ trợ chấm bài nhiều đợt dạng Thread:
     *  - Lượt chấm đầu tiên (hw_graded_at IS NULL): tính hạn chấm & is_graded_late,
     *    set hw_graded_at = now(), ghi lượt feedback round_no = 1 vào db_lms_homework_entries.
     *  - Lượt chấm bài sửa (hw_graded_at IS NOT NULL và status === 'submitted' hoặc in['new_entry']):
     *    tạo lượt feedback mới (round_no >= 2) với ngân sách 50 tệp độc lập, GIỮ NGUYÊN
     *    hw_graded_at và is_graded_late của lượt đầu (không phát sinh phạt tick lại).
     *  - Gọi lại trên cùng lượt đã chấm (status !== 'submitted' và không đặt new_entry):
     *    cập nhật lượt feedback mới nhất (tương thích ngược).
     *
     * @param int         $sessionStudentId
     * @param int         $teacherId
     * @param array       $in grade (legacy optional), teacher_feedback_text, content, session_id, new_entry
     * @param array|null  $files $_FILES['teacher_feedback_files']
     * @param int|null    $sessionId ID buổi học để ràng buộc chặt chẽ (BASE-SEC-05)
     * @return bool
     */
    public function gradeHomework($sessionStudentId, $teacherId, array $in, $files = null, $sessionId = null)
    {
        $this->clearErrors();

        $sessionStudentId = (int) $sessionStudentId;
        $teacherId        = (int) $teacherId;
        if ($sessionStudentId <= 0 || $teacherId <= 0) {
            $this->addError('system', 'Dữ liệu không hợp lệ.');
            return false;
        }

        $expectedSessionId = 0;
        if ($sessionId !== null && (int) $sessionId > 0) {
            $expectedSessionId = (int) $sessionId;
        } elseif (isset($in['session_id']) && (int) $in['session_id'] > 0) {
            $expectedSessionId = (int) $in['session_id'];
        }

        $row = $this->db->safeFetchOne(
            'select ss.id, ss.student_id, ss.hw_submitted_at, ss.hw_submission_status, ss.teacher_feedback_files,'
            . ' ss.hw_graded_at, ss.is_graded_late, ss.status, ss.grade,'
            . ' ses.session_date, ses.id as session_id, ses.class_id, ses.cycle_id,'
            . ' c.class_type, c.teacher_id,'
            . ' coalesce(cc.hw_check_hours, c.hw_check_hours) as hw_check_hours,'
            . ' coalesce(cc.hw_check_mode, c.hw_check_mode) as hw_check_mode,'
            . ' coalesce(cc.hw_check_time, c.hw_check_time) as hw_check_time,'
            . ' coalesce(cc.hw_check_ticks, c.hw_check_ticks) as hw_check_ticks'
            . ' from db_lms_session_students ss'
            . ' join db_lms_sessions ses on ses.id = ss.session_id'
            . ' join db_lms_classes c on c.id = ses.class_id and c.deleted_at is null'
            . ' left join db_lms_course_cycles cc on cc.id = ses.cycle_id'
            . ' where ss.id = ? and c.teacher_id = ?'
            . ($expectedSessionId > 0 ? ' and ses.id = ' . (int) $expectedSessionId : '')
            . ' limit 1',
            array($sessionStudentId, $teacherId)
        );
        if (empty($row) || !is_array($row)) {
            $this->addError('system', 'Bài tập về nhà không tồn tại, không thuộc buổi học hoặc không thuộc lớp của bạn.');
            return false;
        }

        $before = $this->db->safeFetchOne(
            'select * from db_lms_session_students where id = ? limit 1',
            array($sessionStudentId)
        );
        if (empty($before) || !is_array($before)) {
            $this->addError('system', 'Bài tập về nhà không tồn tại.');
            return false;
        }

        $isFirstGrading     = empty($before['hw_graded_at']);
        $isNewFeedbackRound = !$isFirstGrading && ((string) $before['status'] === 'submitted' || !empty($in['new_entry']));

        // Điểm 0..20 hoặc rỗng (giữ tương thích ngược; BTVN chuẩn không bắt buộc điểm)
        $grade = isset($before['grade']) && $before['grade'] !== null ? (float) $before['grade'] : null;
        if (array_key_exists('grade', $in)) {
            if ((string) $in['grade'] === '') {
                $grade = null;
            } elseif (!is_numeric($in['grade']) || (float) $in['grade'] < 0 || (float) $in['grade'] > 20) {
                $this->addError('grade', 'Điểm phải từ 0 đến 20.');
                return false;
            } else {
                $grade = (float) $in['grade'];
            }
        }

        $feedback = isset($in['teacher_feedback_text'])
            ? trim((string) $in['teacher_feedback_text'])
            : (isset($in['content']) ? trim((string) $in['content']) : '');

        $removedToUnlink = array();
        if ($isNewFeedbackRound) {
            // Đợt chấm bài sửa mới: ngân sách 50 tệp độc lập, không đụng tệp các đợt cũ
            $attached = array();
        } else {
            $attached = \Lms\UserService::decodeJsonArray(
                isset($row['teacher_feedback_files']) ? $row['teacher_feedback_files'] : array()
            );

            // Loại bỏ các file chấm cũ được đánh dấu xoá (chỉ unlink khỏi đĩa SAU khi DB update thành công)
            $removeFiles = isset($in['remove_teacher_feedback_files'])
                ? (array) $in['remove_teacher_feedback_files']
                : (isset($in['remove_feedback_files'])
                    ? (array) $in['remove_feedback_files']
                    : (isset($in['remove_files']) ? (array) $in['remove_files'] : array()));
            if (!empty($removeFiles) && !empty($attached)) {
                $filtered = array();
                foreach ($attached as $item) {
                    $itemStr = (string) $item;
                    if (!in_array($itemStr, $removeFiles, true)) {
                        $filtered[] = $item;
                    } elseif (strpos($itemStr, '..') === false && strpos($itemStr, 'feedback/') === 0) {
                        $removedToUnlink[] = $itemStr;
                    }
                }
                $attached = $filtered;
            }
        }

        $newUploadedPaths = array();
        if ($files !== null) {
            $month = date('Ym', strtotime((string) $row['session_date']));
            $saveOpts = array(
                'maxFiles' => self::MAX_ATTACHED_FILES,
                'maxSize'  => 50 * 1024 * 1024,
            );
            if (PHP_SAPI === 'cli') {
                $saveOpts['cli'] = true;
            }
            $res = lms_save_files($files, 'feedback/' . $month, $saveOpts);
            if (empty($res['ok'])) {
                $this->addError('teacher_feedback_files', $res['error'] !== '' ? $res['error'] : 'Không lưu được file đính kèm.');
                return false;
            }
            $newUploadedPaths = $res['paths'];
            $attached = array_merge($attached, $newUploadedPaths);
            if (count($attached) > self::MAX_ATTACHED_FILES) {
                lms_delete_uploaded_files($newUploadedPaths);
                $this->addError('teacher_feedback_files', 'Tổng số file đính kèm không quá ' . self::MAX_ATTACHED_FILES . '.');
                return false;
            }
        }

        $now = $this->now();
        // BR-TICK-02 / BTVN-08 / BTVN-09:
        // Chỉ tính hạn chấm & is_graded_late ở lượt chấm ĐẦU TIÊN (hw_graded_at IS NULL).
        // Các đợt chấm bài sửa sau giữ nguyên hw_graded_at và is_graded_late của lượt đầu.
        if ($isFirstGrading) {
            $isLate = 0;
            $gradingDeadline = $this->computeGradingDeadline($row);
            if ($gradingDeadline !== null && strcmp($now, $gradingDeadline) > 0) {
                $isLate = 1;
            }
            $hwGradedAt = $now;
        } else {
            $hwGradedAt = (string) $before['hw_graded_at'];
            $isLate     = isset($before['is_graded_late']) ? (int) $before['is_graded_late'] : 0;
        }

        $filesJson       = $attached !== array() ? json_encode($attached, JSON_UNESCAPED_UNICODE) : null;
        $feedbackRoundNo = 1;

        $data = array(
            'grade'                  => $grade,
            'teacher_feedback_text'  => $feedback !== '' ? $feedback : null,
            'teacher_feedback_files' => $filesJson,
            'hw_graded_at'           => $hwGradedAt,
            'is_graded_late'         => $isLate,
            'status'                 => 'graded',
        );

        $ownsTx = !$this->db->inTransaction();
        if ($ownsTx) {
            $this->db->beginTransaction();
        }
        try {
            // Đảm bảo dữ liệu lượt 1 cũ (nếu có từ legacy) đã tồn tại trong db_lms_homework_entries
            $this->seedLegacyHomeworkEntries($before, $teacherId);

            $ok = $this->db->update('db_lms_session_students', $data, 'id = ?', array($sessionStudentId));
            if (!$ok) {
                throw new \RuntimeException('Không thể cập nhật kết quả chấm bài.');
            }

            if ($isFirstGrading) {
                $feedbackRoundNo = 1;
                $insOk = $this->db->insert('db_lms_homework_entries', array(
                    'session_student_id' => $sessionStudentId,
                    'session_id'         => (int) $row['session_id'],
                    'student_id'         => (int) $row['student_id'],
                    'author_user_id'     => $teacherId,
                    'author_role'        => 'teacher',
                    'entry_type'         => 'feedback',
                    'round_no'           => 1,
                    'content'            => $feedback !== '' ? $feedback : null,
                    'files'              => $filesJson,
                    'created_at'         => $now,
                ));
                if (!$insOk) {
                    throw new \RuntimeException('Không thể lưu lượt nhận xét đầu tiên.');
                }
            } elseif ($isNewFeedbackRound) {
                $maxRow = $this->db->safeFetchOne(
                    'select max(round_no) as max_round from db_lms_homework_entries'
                    . ' where session_student_id = ? and entry_type = ?',
                    array($sessionStudentId, 'feedback')
                );
                $maxRound = isset($maxRow['max_round']) ? (int) $maxRow['max_round'] : 1;
                $feedbackRoundNo = max(1, $maxRound) + 1;

                $insOk = $this->db->insert('db_lms_homework_entries', array(
                    'session_student_id' => $sessionStudentId,
                    'session_id'         => (int) $row['session_id'],
                    'student_id'         => (int) $row['student_id'],
                    'author_user_id'     => $teacherId,
                    'author_role'        => 'teacher',
                    'entry_type'         => 'feedback',
                    'round_no'           => $feedbackRoundNo,
                    'content'            => $feedback !== '' ? $feedback : null,
                    'files'              => $filesJson,
                    'created_at'         => $now,
                ));
                if (!$insOk) {
                    throw new \RuntimeException('Không thể lưu lượt nhận xét bài sửa.');
                }
            } else {
                // Gọi lại trên cùng lượt đã chấm -> cập nhật entry feedback mới nhất
                $latestFb = $this->db->safeFetchOne(
                    'select id, round_no from db_lms_homework_entries'
                    . ' where session_student_id = ? and entry_type = ?'
                    . ' order by round_no desc, id desc limit 1',
                    array($sessionStudentId, 'feedback')
                );
                if (!empty($latestFb)) {
                    $feedbackRoundNo = (int) $latestFb['round_no'];
                    $upEntryOk = $this->db->update('db_lms_homework_entries', array(
                        'content'    => $feedback !== '' ? $feedback : null,
                        'files'      => $filesJson,
                        'updated_at' => $now,
                    ), 'id = ?', array((int) $latestFb['id']));
                    if (!$upEntryOk) {
                        throw new \RuntimeException('Không thể cập nhật lượt nhận xét.');
                    }
                } else {
                    $feedbackRoundNo = 1;
                    $insOk = $this->db->insert('db_lms_homework_entries', array(
                        'session_student_id' => $sessionStudentId,
                        'session_id'         => (int) $row['session_id'],
                        'student_id'         => (int) $row['student_id'],
                        'author_user_id'     => $teacherId,
                        'author_role'        => 'teacher',
                        'entry_type'         => 'feedback',
                        'round_no'           => 1,
                        'content'            => $feedback !== '' ? $feedback : null,
                        'files'              => $filesJson,
                        'created_at'         => $now,
                    ));
                    if (!$insOk) {
                        throw new \RuntimeException('Không thể lưu lượt nhận xét.');
                    }
                }
            }

            if ($ownsTx) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            lms_delete_uploaded_files($newUploadedPaths);
            error_log('[LMS gradeHomework] ss=' . $sessionStudentId . ': ' . $e->getMessage());
            $this->addError('system', 'Không thể chấm bài. Vui lòng thử lại.');
            return false;
        }

        if (!empty($removedToUnlink)) {
            lms_delete_uploaded_files($removedToUnlink);
        }

        $after = $this->db->safeFetchOne(
            'select * from db_lms_session_students where id = ? limit 1',
            array($sessionStudentId)
        );
        $this->audit('grade_homework', 'session_students', $sessionStudentId, $before, $after, 'teacher');

        try {
            $studentId = (int) $row['student_id'];
            $sessionDate = (string) $row['session_date'];
            $gradeText = ($grade !== null) ? ('Điểm: ' . $grade . '/20. ') : '';
            $notifTitle = $feedbackRoundNo > 1
                ? 'Kết quả chấm bài sửa BTVN (Lần ' . $feedbackRoundNo . ')'
                : 'Kết quả chấm bài tập về nhà';
            $notifMsg = $feedbackRoundNo > 1
                ? 'Giáo viên đã chấm bài sửa BTVN (Lần ' . $feedbackRoundNo . ') buổi ngày ' . date('d/m/Y', strtotime($sessionDate)) . '. ' . $gradeText
                : 'Giáo viên đã chấm bài tập buổi ngày ' . date('d/m/Y', strtotime($sessionDate)) . '. ' . $gradeText;

            $this->notif->notify(
                $studentId,
                'homework_graded',
                $notifTitle,
                $notifMsg,
                function_exists('lms_url_to') ? lms_url_to('student', 'lms-lich-hoc', 'buoi', array('id' => (int) $row['session_id'])) : 'lms/student/lms-lich-hoc/buoi?id=' . (int) $row['session_id']
            );
        } catch (\Throwable $e) {
            error_log('[LMS notif gradeHomework] ' . $e->getMessage());
        }

        return true;
    }

    /**
     * GV chỉnh sửa nội dung / tệp đính kèm của một lượt chấm BTVN (feedback) của chính mình (BTVN-09).
     *
     * Kiểm tra quyền sở hữu chặt: entry thuộc buổi học của lớp GV phụ trách,
     * entry_type = 'feedback', author_role = 'teacher', author_user_id = $teacherId.
     * Nếu entry đang sửa là lượt feedback mới nhất của session_student_id, đồng bộ
     * lại db_lms_session_students.teacher_feedback_text & teacher_feedback_files.
     *
     * @param int        $entryId
     * @param int        $teacherId
     * @param array      $in    content (hoặc teacher_feedback_text), remove_files
     * @param array|null $files $_FILES
     * @return bool
     */
    public function updateHomeworkEntry($entryId, $teacherId, array $in, $files = null)
    {
        $this->clearErrors();

        $entryId   = (int) $entryId;
        $teacherId = (int) $teacherId;
        if ($entryId <= 0 || $teacherId <= 0) {
            $this->addError('system', 'Dữ liệu không hợp lệ.');
            return false;
        }

        $entry = $this->db->safeFetchOne(
            'select he.*, ses.session_date, ses.teacher_id as session_teacher_id, c.teacher_id as class_teacher_id'
            . ' from db_lms_homework_entries he'
            . ' join db_lms_sessions ses on ses.id = he.session_id'
            . ' join db_lms_classes c on c.id = ses.class_id and c.deleted_at is null'
            . ' where he.id = ? limit 1',
            array($entryId)
        );
        if (empty($entry) || !is_array($entry)) {
            $this->addError('entry_id', 'Lượt chấm bài không tồn tại.');
            return false;
        }

        $ownsSession = ((int) $entry['class_teacher_id'] === $teacherId || (int) $entry['session_teacher_id'] === $teacherId);
        if ((string) $entry['entry_type'] !== 'feedback'
            || (string) $entry['author_role'] !== 'teacher'
            || (int) $entry['author_user_id'] !== $teacherId
            || !$ownsSession
        ) {
            $this->addError('entry_id', 'Bạn không có quyền chỉnh sửa lượt nhận xét này.');
            return false;
        }

        // BTVN-09: GV chỉ được chỉnh sửa nhận xét đã gửi TRƯỚC KHI học sinh nộp lại bài sửa.
        // Nếu đã có bài nộp (submission) của học sinh sau lượt nhận xét này -> khoá chỉnh sửa.
        $laterSubmission = $this->db->safeFetchOne(
            'select id from db_lms_homework_entries'
            . ' where session_student_id = ? and entry_type = ?'
            . ' and (created_at > ? or (created_at = ? and id > ?))'
            . ' limit 1',
            array(
                (int) $entry['session_student_id'],
                'submission',
                (string) $entry['created_at'],
                (string) $entry['created_at'],
                $entryId,
            )
        );
        if (!empty($laterSubmission)) {
            $this->addError('entry_id', 'Không thể chỉnh sửa nhận xét này vì học sinh đã nộp lại bài sửa. Vui lòng thêm nhận xét mới.');
            return false;
        }

        if (array_key_exists('content', $in)) {
            $content = trim((string) $in['content']);
        } elseif (array_key_exists('teacher_feedback_text', $in)) {
            $content = trim((string) $in['teacher_feedback_text']);
        } else {
            $content = isset($entry['content']) ? trim((string) $entry['content']) : '';
        }

        $attached = \Lms\UserService::decodeJsonArray(isset($entry['files']) ? $entry['files'] : array());
        $removeFiles = isset($in['remove_files'])
            ? (array) $in['remove_files']
            : (isset($in['remove_teacher_feedback_files'])
                ? (array) $in['remove_teacher_feedback_files']
                : (isset($in['remove_feedback_files']) ? (array) $in['remove_feedback_files'] : array()));

        $removedToUnlink = array();
        if (!empty($removeFiles) && !empty($attached)) {
            $filtered = array();
            foreach ($attached as $item) {
                $itemStr = (string) $item;
                if (!in_array($itemStr, $removeFiles, true)) {
                    $filtered[] = $item;
                } elseif (strpos($itemStr, '..') === false && strpos($itemStr, 'feedback/') === 0) {
                    $removedToUnlink[] = $itemStr;
                }
            }
            $attached = $filtered;
        }

        $newUploadedPaths = array();
        if ($files !== null) {
            $month = date('Ym', strtotime((string) $entry['session_date']));
            $saveOpts = array(
                'maxFiles' => self::MAX_ATTACHED_FILES,
                'maxSize'  => 50 * 1024 * 1024,
            );
            if (PHP_SAPI === 'cli') {
                $saveOpts['cli'] = true;
            }
            $res = lms_save_files($files, 'feedback/' . $month, $saveOpts);
            if (empty($res['ok'])) {
                $this->addError('teacher_feedback_files', $res['error'] !== '' ? $res['error'] : 'Không lưu được file đính kèm.');
                return false;
            }
            $newUploadedPaths = $res['paths'];
            $attached = array_merge($attached, $newUploadedPaths);
            if (count($attached) > self::MAX_ATTACHED_FILES) {
                lms_delete_uploaded_files($newUploadedPaths);
                $this->addError('teacher_feedback_files', 'Tổng số file đính kèm không quá ' . self::MAX_ATTACHED_FILES . '.');
                return false;
            }
        }

        if ($content === '' && empty($attached)) {
            lms_delete_uploaded_files($newUploadedPaths);
            $this->addError('content', 'Vui lòng nhập nhận xét hoặc đính kèm ít nhất 1 tệp.');
            return false;
        }

        $beforeEntry = $this->db->safeFetchOne(
            'select * from db_lms_homework_entries where id = ? limit 1',
            array($entryId)
        );
        $now       = $this->now();
        $filesJson = $attached !== array() ? json_encode($attached, JSON_UNESCAPED_UNICODE) : null;
        $ssId      = (int) $entry['session_student_id'];

        $ownsTx = !$this->db->inTransaction();
        if ($ownsTx) {
            $this->db->beginTransaction();
        }
        try {
            $ok = $this->db->update('db_lms_homework_entries', array(
                'content'    => $content !== '' ? $content : null,
                'files'      => $filesJson,
                'updated_at' => $now,
            ), 'id = ?', array($entryId));
            if (!$ok) {
                throw new \RuntimeException('Không thể cập nhật lượt nhận xét.');
            }

            // Nếu đây là lượt feedback mới nhất → đồng bộ lại cột mới nhất trên db_lms_session_students
            $latestFb = $this->db->safeFetchOne(
                'select id from db_lms_homework_entries'
                . ' where session_student_id = ? and entry_type = ?'
                . ' order by round_no desc, id desc limit 1',
                array($ssId, 'feedback')
            );
            if (!empty($latestFb) && (int) $latestFb['id'] === $entryId) {
                $syncOk = $this->db->update('db_lms_session_students', array(
                    'teacher_feedback_text'  => $content !== '' ? $content : null,
                    'teacher_feedback_files' => $filesJson,
                ), 'id = ?', array($ssId));
                if (!$syncOk) {
                    throw new \RuntimeException('Không thể đồng bộ nhận xét mới nhất.');
                }
            }

            if ($ownsTx) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            lms_delete_uploaded_files($newUploadedPaths);
            error_log('[LMS updateHomeworkEntry] entry=' . $entryId . ': ' . $e->getMessage());
            $this->addError('system', 'Không thể cập nhật lượt nhận xét. Vui lòng thử lại.');
            return false;
        }

        if (!empty($removedToUnlink)) {
            lms_delete_uploaded_files($removedToUnlink);
        }

        $afterEntry = $this->db->safeFetchOne(
            'select * from db_lms_homework_entries where id = ? limit 1',
            array($entryId)
        );
        $this->audit('update_homework_entry', 'homework_entries', $entryId, $beforeEntry, $afterEntry, 'teacher');

        return true;
    }

    /**
     * Đảm bảo lượt 1 lịch sử (submission / feedback) từ db_lms_session_students đã được ghi vào
     * db_lms_homework_entries trước khi chèn thêm lượt bài sửa / chấm mới (idempotent).
     *
     * @param array $ssRow
     * @param int   $teacherId
     * @return void
     */
    public function seedLegacyHomeworkEntries(array $ssRow, $teacherId = 0)
    {
        $ssId = isset($ssRow['id']) ? (int) $ssRow['id'] : 0;
        if ($ssId <= 0) {
            return;
        }

        $hasSub = (int) $this->db->count(
            'db_lms_homework_entries',
            'session_student_id = ? and entry_type = ?',
            array($ssId, 'submission')
        );
        if ($hasSub === 0 && !empty($ssRow['hw_submitted_at'])) {
            $this->db->insert('db_lms_homework_entries', array(
                'session_student_id' => $ssId,
                'session_id'         => (int) $ssRow['session_id'],
                'student_id'         => (int) $ssRow['student_id'],
                'author_user_id'     => (int) $ssRow['student_id'],
                'author_role'        => 'student',
                'entry_type'         => 'submission',
                'round_no'           => 1,
                'content'            => null,
                'files'              => !empty($ssRow['hw_submission_files']) ? (string) $ssRow['hw_submission_files'] : null,
                'created_at'         => (string) $ssRow['hw_submitted_at'],
            ));
        }

        $hasFb = (int) $this->db->count(
            'db_lms_homework_entries',
            'session_student_id = ? and entry_type = ?',
            array($ssId, 'feedback')
        );
        if ($hasFb === 0 && !empty($ssRow['hw_graded_at'])) {
            $authorId = (int) $teacherId;
            if ($authorId <= 0) {
                $sRow = $this->db->safeFetchOne(
                    'select teacher_id from db_lms_sessions where id = ? limit 1',
                    array((int) $ssRow['session_id'])
                );
                $authorId = !empty($sRow['teacher_id']) ? (int) $sRow['teacher_id'] : (int) $ssRow['student_id'];
            }
            $this->db->insert('db_lms_homework_entries', array(
                'session_student_id' => $ssId,
                'session_id'         => (int) $ssRow['session_id'],
                'student_id'         => (int) $ssRow['student_id'],
                'author_user_id'     => $authorId,
                'author_role'        => 'teacher',
                'entry_type'         => 'feedback',
                'round_no'           => 1,
                'content'            => isset($ssRow['teacher_feedback_text']) ? $ssRow['teacher_feedback_text'] : null,
                'files'              => !empty($ssRow['teacher_feedback_files']) ? (string) $ssRow['teacher_feedback_files'] : null,
                'created_at'         => (string) $ssRow['hw_graded_at'],
            ));
        }
    }

    /**
     * Lấy toàn bộ luồng trao đổi BTVN (Thread) của tất cả học viên trong 1 buổi học (1 query gộp).
     * Fallback tổng hợp lượt 1 từ db_lms_session_students nếu chưa có dòng trong db_lms_homework_entries.
     *
     * @param int $sessionId
     * @return array map student_id => array(entries)
     */
    public function listHomeworkEntriesForSession($sessionId)
    {
        $sessionId = (int) $sessionId;
        if ($sessionId <= 0) {
            return array();
        }

        $rows = $this->db->safeFetch(
            'select he.id, he.session_student_id, he.session_id, he.student_id,'
            . ' he.author_user_id, he.author_role, he.entry_type, he.round_no,'
            . ' he.content, he.files, he.created_at, he.updated_at,'
            . ' coalesce(st.full_name, t.full_name, a.full_name, u.username, he.author_role) as author_name'
            . ' from db_lms_homework_entries he'
            . ' left join db_lms_users u on u.id = he.author_user_id'
            . ' left join db_lms_students st on st.user_id = he.author_user_id'
            . ' left join db_lms_teachers t on t.user_id = he.author_user_id'
            . ' left join db_lms_admins a on a.user_id = he.author_user_id'
            . ' where he.session_id = ?'
            . ' order by he.created_at asc, he.id asc',
            array($sessionId)
        );

        $map = array();
        foreach ($rows as $r) {
            $stId = (int) $r['student_id'];
            $entry = array(
                'id'                 => (int) $r['id'],
                'session_student_id' => (int) $r['session_student_id'],
                'session_id'         => (int) $r['session_id'],
                'student_id'         => $stId,
                'author_user_id'     => (int) $r['author_user_id'],
                'author_role'        => (string) $r['author_role'],
                'author_name'        => (string) $r['author_name'],
                'entry_type'         => (string) $r['entry_type'],
                'round_no'           => (int) $r['round_no'],
                'content'            => $r['content'] !== null ? (string) $r['content'] : null,
                'files'              => \Lms\UserService::decodeJsonArray($r['files']),
                'created_at'         => (string) $r['created_at'],
                'updated_at'         => $r['updated_at'] !== null ? (string) $r['updated_at'] : null,
            );
            $map[$stId][] = $entry;
        }

        // Fallback cho dữ liệu cũ / fixture chưa ghi vào db_lms_homework_entries
        $legacyRows = $this->db->safeFetch(
            'select ss.id, ss.session_id, ss.student_id, ss.hw_submission_files, ss.hw_submitted_at,'
            . ' ss.teacher_feedback_text, ss.teacher_feedback_files, ss.hw_graded_at,'
            . ' ses.teacher_id,'
            . ' coalesce(st.full_name, u_st.username, "Học viên") as student_name,'
            . ' coalesce(t.full_name, u_t.username, "Giáo viên") as teacher_name'
            . ' from db_lms_session_students ss'
            . ' join db_lms_sessions ses on ses.id = ss.session_id'
            . ' left join db_lms_students st on st.user_id = ss.student_id'
            . ' left join db_lms_users u_st on u_st.id = ss.student_id'
            . ' left join db_lms_teachers t on t.user_id = ses.teacher_id'
            . ' left join db_lms_users u_t on u_t.id = ses.teacher_id'
            . ' where ss.session_id = ? and (ss.hw_submitted_at is not null or ss.hw_graded_at is not null)',
            array($sessionId)
        );

        foreach ($legacyRows as $lr) {
            $stId = (int) $lr['student_id'];
            if (!empty($map[$stId])) {
                continue;
            }
            $entries = array();
            if (!empty($lr['hw_submitted_at'])) {
                $entries[] = array(
                    'id'                 => 0,
                    'session_student_id' => (int) $lr['id'],
                    'session_id'         => (int) $lr['session_id'],
                    'student_id'         => $stId,
                    'author_user_id'     => $stId,
                    'author_role'        => 'student',
                    'author_name'        => (string) $lr['student_name'],
                    'entry_type'         => 'submission',
                    'round_no'           => 1,
                    'content'            => null,
                    'files'              => \Lms\UserService::decodeJsonArray($lr['hw_submission_files']),
                    'created_at'         => (string) $lr['hw_submitted_at'],
                    'updated_at'         => null,
                    'is_legacy_fallback' => true,
                );
            }
            if (!empty($lr['hw_graded_at'])) {
                $entries[] = array(
                    'id'                 => 0,
                    'session_student_id' => (int) $lr['id'],
                    'session_id'         => (int) $lr['session_id'],
                    'student_id'         => $stId,
                    'author_user_id'     => (int) $lr['teacher_id'],
                    'author_role'        => 'teacher',
                    'author_name'        => (string) $lr['teacher_name'],
                    'entry_type'         => 'feedback',
                    'round_no'           => 1,
                    'content'            => $lr['teacher_feedback_text'] !== null ? (string) $lr['teacher_feedback_text'] : null,
                    'files'              => \Lms\UserService::decodeJsonArray($lr['teacher_feedback_files']),
                    'created_at'         => (string) $lr['hw_graded_at'],
                    'updated_at'         => null,
                    'is_legacy_fallback' => true,
                );
            }
            if (!empty($entries)) {
                $map[$stId] = $entries;
            }
        }

        return $map;
    }

    /**
     * Lấy danh sách lượt trao đổi BTVN (Thread) của 1 buổi học (hoặc lọc riêng 1 học viên).
     *
     * @param int      $sessionId
     * @param int|null $studentId nếu truyền -> trả danh sách phẳng cho HV đó; nếu null -> map theo student_id
     * @return array
     */
    public function listHomeworkEntries($sessionId, $studentId = null)
    {
        $map = $this->listHomeworkEntriesForSession($sessionId);
        if ($studentId === null) {
            return $map;
        }
        $stId = (int) $studentId;
        return isset($map[$stId]) ? $map[$stId] : array();
    }

    // ===================== STU-01/02/03/04 — Portal Student =====================

    /**
     * Danh sách buổi học của HV trong $weeks tuần từ thứ 2 $monday (1 query).
     * Row-level qua db_lms_class_students (status active) — HV thấy mọi buổi của
     * lớp đang học, kể cả khi chưa có row session_students.
     * Trả map 'Y-m-d' => array(sessions) để calendar group mà không query per-cell.
     *
     * @param int    $studentId
     * @param string $monday 'Y-m-d' (thứ 2)
     * @param int    $weeks
     * @return array map date => array(rows)
     */
    public function listWeekForStudent($studentId, $monday, $weeks = 1)
    {
        $studentId = (int) $studentId;
        $weeks = max(1, (int) $weeks);
        $startTs = strtotime((string) $monday);
        if ($studentId <= 0 || $startTs === false) {
            return array();
        }
        $start = date('Y-m-d', $startTs);
        $end = date('Y-m-d', strtotime('+' . ($weeks * 7 - 1) . ' days', $startTs));

        $rows = $this->db->safeFetch(
            'select s.id, s.class_id, s.session_date, s.start_time, s.end_time, s.status,'
            . ' s.summary_submitted_at,'
            . ' c.class_code, c.class_type, c.subject_id, c.name as class_name,'
            . ' t.full_name as teacher_name'
            . ' from db_lms_sessions s'
            . ' join db_lms_classes c on c.id = s.class_id and c.deleted_at is null'
            . ' join db_lms_class_students cs'
            . ' on cs.class_id = c.id and cs.student_id = ? and cs.status = ?'
            . ' left join db_lms_teachers t on t.user_id = c.teacher_id'
            . ' where s.session_date between ? and ?'
            . ' order by s.session_date, s.start_time',
            array($studentId, 'active', $start, $end)
        );

        $map = array();
        foreach ($rows as $row) {
            $date = (string) $row['session_date'];
            if (!isset($map[$date])) {
                $map[$date] = array();
            }
            $map[$date][] = $row;
        }
        return $map;
    }

    /**
     * Buổi học sắp tới của HV + trạng thái nộp BTVN (tổng hợp từ session_students).
     *
     * @param int $studentId
     * @param int $limit
     * @return array
     */
    public function listUpcomingForStudent($studentId, $limit = 10)
    {
        $studentId = (int) $studentId;
        $limit = max(1, min(50, (int) $limit));
        if ($studentId <= 0) {
            return array();
        }

        return $this->db->safeFetch(
            'select s.id, s.session_date, s.start_time, s.end_time, s.status,'
            . ' c.id as class_id, c.name as class_name, c.class_code,'
            . ' coalesce(ss.status, ?) as hw_status,'
            . ' ss.hw_submission_status, ss.hw_graded_at, ss.grade,'
            . ' s.hw_deadline, s.hw_content'
            . ' from db_lms_sessions s'
            . ' join db_lms_classes c on c.id = s.class_id and c.deleted_at is null'
            . ' join db_lms_class_students cs'
            . ' on cs.class_id = c.id and cs.student_id = ? and cs.status = ?'
            . ' left join db_lms_session_students ss'
            . ' on ss.session_id = s.id and ss.student_id = ?'
            . ' where s.session_date >= ?'
            . ' order by s.session_date, s.start_time limit ' . $limit,
            array('not_submitted', $studentId, 'active', $studentId, date('Y-m-d'))
        );
    }
}
