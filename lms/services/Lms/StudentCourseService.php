<?php
/**
 * StudentCourseService — portal Student: khoá học + nộp BTVN/Test (STU-01/02/03).
 *
 * Row-level mọi nơi qua db_lms_class_students (status = 'active') — HV chỉ thấy
 * lớp đang học, session + topic của lớp đó (guide §3.5). Dựa trên enrolment
 * (không phải session_students) để HV enrol giữa khoá vẫn thấy đủ buổi đã học.
 *
 * PHP 7.3 compatible.
 */

namespace Lms;

class StudentCourseService extends LmsService
{
    /** Trạng thái nộp BTVN (db_lms_session_students.hw_submission_status) — SSOT từ \LmsEnum. */
    const HW_SUBMISSION_STATUS = \LmsEnum::HW_SUBMISSION_STATUSES;

    /** Trạng thái nộp test (db_lms_test_submissions.submission_status) — SSOT từ \LmsEnum. */
    const TEST_SUBMISSION_STATUS = \LmsEnum::TEST_SUBMISSION_STATUSES;

    /** Trạng thái bài test (db_lms_tests.status) — SSOT từ \LmsEnum. */
    const TEST_STATUS = \LmsEnum::TEST_STATUSES;

    /** Số file nộp tối đa (mở rộng lên 50 file). */
    const MAX_FILES = 50;

    /**
     * Danh sách lớp HV đang học (kèm % hoàn thành).
     *
     * @param int $studentId
     * @return array rows: id, name, class_code, class_type, subject_name,
     *               teacher_name, total_sessions, remaining_sessions, progress_percent
     */
    public function listMyClasses($studentId)
    {
        $studentId = (int) $studentId;
        if ($studentId <= 0) {
            return array();
        }

        $rows = $this->db->safeFetch(
            'select c.id, c.name, c.class_code, c.class_type, c.subject_id,'
            . ' coalesce(cc.id, 0) as cycle_id, cc.status as cycle_status,'
            . ' coalesce(cc.total_sessions, c.total_sessions) as total_sessions,'
            . ' coalesce(cc.remaining_sessions, c.remaining_sessions) as remaining_sessions,'
            . ' coalesce(cc.start_date, c.start_date) as start_date,'
            . ' sub.name as subject_name,'
            . ' t.full_name as teacher_name'
            . ' from db_lms_course_cycles cc'
            . ' join db_lms_cycle_students cs on cs.cycle_id = cc.id and cs.status = ?'
            . ' join db_lms_class_students legacy_cs on legacy_cs.class_id = cc.class_id'
            . ' and legacy_cs.student_id = cs.student_id and legacy_cs.status = ?'
            . ' join db_lms_classes c on c.id = cc.class_id and c.deleted_at is null'
            . ' left join db_lms_subjects sub on sub.id = c.subject_id'
            . ' left join db_lms_teachers t on t.user_id = cc.teacher_id'
            . ' where cs.student_id = ? and c.status = ?'
            . ' and cc.id = ('
            . '   select cc2.id from db_lms_course_cycles cc2'
            . '   where cc2.class_id = c.id and cc2.status in (?, ?)'
            . '   order by case when cc2.status = ? then 0 else 1 end, cc2.cycle_no desc, cc2.id desc'
            . '   limit 1'
            . ' )'
            . ' order by sub.name, c.name',
            array('active', 'active', $studentId, 'active', 'active', 'completed', 'active')
        );

        foreach ($rows as $i => $row) {
            $total = (int) $row['total_sessions'];
            $remaining = (int) $row['remaining_sessions'];
            $done = $total - $remaining;
            $rows[$i]['done_sessions'] = $done < 0 ? 0 : $done;
            $rows[$i]['progress_percent'] = $total > 0
                ? min(100, max(0, (int) round($done / $total * 100)))
                : 0;
        }
        return $rows;
    }

    /**
     * Chi tiết 1 lớp (row-level: HV phải đang active trong lớp).
     *
     * @param int $classId
     * @param int $studentId
     * @return array|null
     */
    public function getClassForStudent($classId, $studentId)
    {
        $classId = (int) $classId;
        $studentId = (int) $studentId;
        if ($classId <= 0 || $studentId <= 0) {
            return null;
        }

        $row = $this->db->safeFetchOne(
            'select c.id, c.name, c.class_code, c.class_type, c.subject_id,'
            . ' cc.teacher_id, cc.id as cycle_id, cc.status as cycle_status,'
            . ' coalesce(cc.total_sessions, c.total_sessions) as total_sessions,'
            . ' coalesce(cc.remaining_sessions, c.remaining_sessions) as remaining_sessions,'
            . ' cc.hw_deadline_time, cc.hw_check_hours,'
            . ' sub.name as subject_name,'
            . ' t.full_name as teacher_name'
            . ' from db_lms_course_cycles cc'
            . ' join db_lms_cycle_students cs on cs.cycle_id = cc.id and cs.status = ?'
            . ' join db_lms_class_students legacy_cs on legacy_cs.class_id = cc.class_id'
            . ' and legacy_cs.student_id = cs.student_id and legacy_cs.status = ?'
            . ' join db_lms_classes c on c.id = cc.class_id and c.deleted_at is null'
            . ' left join db_lms_subjects sub on sub.id = c.subject_id'
            . ' left join db_lms_teachers t on t.user_id = cc.teacher_id'
            . ' where cc.class_id = ? and cs.student_id = ? and cc.status in (?, ?)'
            . ' order by case when cc.status = ? then 0 else 1 end, cc.cycle_no desc, cc.id desc'
            . ' limit 1',
            array('active', 'active', $classId, $studentId, 'active', 'completed', 'active')
        );
        if (empty($row) || !is_array($row)) {
            return null;
        }

        $total = (int) $row['total_sessions'];
        $done = $total - (int) $row['remaining_sessions'];
        $row['done_sessions'] = $done < 0 ? 0 : $done;
        $row['progress_percent'] = $total > 0
            ? min(100, max(0, (int) round($done / $total * 100)))
            : 0;

        $row['schedules'] = $this->db->safeFetch(
            'select day_of_week, start_time, end_time from db_lms_cycle_schedules'
            . ' where cycle_id = ? order by day_of_week, start_time',
            array((int) $row['cycle_id'])
        );
        return $row;
    }

    /**
     * Lộ trình chuyên đề của 1 lớp (row-level) + điểm test/minitest + tiến độ.
     *
     * @param int $classId
     * @param int $studentId
     * @return array array('topics' => array, 'tests' => array) — rỗng khi không có quyền
     */
    public function listTopicsForClass($classId, $studentId)
    {
        $classId = (int) $classId;
        $studentId = (int) $studentId;
        if ($classId <= 0 || $studentId <= 0) {
            return array('topics' => array(), 'tests' => array());
        }
        if ($this->getClassForStudent($classId, $studentId) === null) {
            return array('topics' => array(), 'tests' => array());
        }

        $cycleId = $this->resolveViewableCycleId($classId);
        if ($cycleId > 0) {
            $topics = $this->db->safeFetch(
                'select t.id, t.subject_id, t.name, t.content, t.test_file_url, t.minitest_file_url,'
                . ' sub.name as subject_name, ct.has_test, ct.has_minitest,'
                . ' ct.max_sessions, ct.order_index, t.report_template, cst.status as unlock_status'
                . ' from db_lms_cycle_topics ct join db_lms_topics t on t.id = ct.topic_id'
                . ' left join db_lms_subjects sub on sub.id = t.subject_id'
                . ' join db_lms_cycle_student_topics cst on cst.cycle_id = ct.cycle_id'
                . ' and cst.topic_id = ct.topic_id and cst.student_id = ?'
                . ' where ct.cycle_id = ? order by ct.order_index, ct.id',
                array($studentId, $cycleId)
            );
        } else {
            $topics = $this->db->safeFetch(
                'select t.id, t.subject_id, t.name, t.content, t.test_file_url, t.minitest_file_url,'
                . ' sub.name as subject_name, t.has_test, t.has_minitest,'
                . ' t.max_sessions, ct.order_index, t.report_template'
                . ' from db_lms_class_topics ct join db_lms_topics t on t.id = ct.topic_id'
                . ' left join db_lms_subjects sub on sub.id = t.subject_id'
                . ' where ct.class_id = ? order by ct.order_index, t.id',
                array($classId)
            );
            if (empty($topics)) {
                // Lớp cũ chưa được gán chuyên đề: giữ fallback theo môn học.
                $topics = $this->db->safeFetch(
                    'select t.id, t.subject_id, t.name, t.content, t.test_file_url, t.minitest_file_url,'
                    . ' sub.name as subject_name, t.has_test, t.has_minitest,'
                    . ' t.max_sessions, t.order_index, t.report_template'
                    . ' from db_lms_topics t'
                    . ' left join db_lms_subjects sub on sub.id = t.subject_id'
                    . ' where t.subject_id = (select subject_id from db_lms_classes where id = ?)'
                    . ' order by t.order_index, t.name',
                    array($classId)
                );
            }
        }

        if (empty($topics)) {
            return array('topics' => array(), 'tests' => array());
        }

        // ---- Số buổi đã dạy theo chuyên đề (1 query, group PHP) ----
        $today = date('Y-m-d');
        $sessions = $this->db->safeFetch(
            'select id, topic_id, topic_ids, session_date, status'
            . ' from db_lms_sessions'
            . ' where class_id = ? and session_date <= ? and status = ?'
            . ($cycleId > 0 ? ' and (cycle_id = ? or cycle_id is null)' : ''),
            $cycleId > 0 ? array($classId, $today, 'finished', $cycleId) : array($classId, $today, 'finished')
        );
        $doneCount = array();
        foreach ($sessions as $s) {
            $topicIds = \Lms\UserService::decodeJsonArray(isset($s['topic_ids']) ? $s['topic_ids'] : array());
            if (!in_array((int) $s['topic_id'], $topicIds, true) && !empty($s['topic_id'])) {
                $topicIds[] = (int) $s['topic_id'];
            }
            foreach ($topicIds as $tid) {
                $tid = (int) $tid;
                if ($tid <= 0) {
                    continue;
                }
                if (!isset($doneCount[$tid])) {
                    $doneCount[$tid] = 0;
                }
                $doneCount[$tid]++;
            }
        }

        // ---- Bài test/minitest + điểm gần nhất của HV (1 query) ----
        $tests = $this->db->safeFetch(
            'select te.id, te.topic_id, te.test_type, te.title, te.test_file_url,'
            . ' te.deadline, te.status, te.max_score,'
            . ' ts.id as submission_id, ts.submitted_at, ts.submission_status,'
            . ' ts.score_x, ts.score_y_percent, ts.graded_at'
            . ' from db_lms_tests te'
            . ' left join db_lms_test_submissions ts'
            . ' on ts.test_id = te.id and ts.student_id = ?'
            . ' where te.class_id = ?'
            . ($cycleId > 0 ? ' and (te.cycle_id = ? or te.cycle_id is null)' : '')
            . ' order by te.test_type, te.deadline, te.id',
            $cycleId > 0 ? array($studentId, $classId, $cycleId) : array($studentId, $classId)
        );

        $testsByTopicType = array();
        foreach ($tests as $te) {
            $topicId = (int) $te['topic_id'];
            $type = (string) $te['test_type'];
            $testsByTopicType[$topicId][$type][] = $te;
        }

        foreach ($topics as $i => $topic) {
            $tid = (int) $topic['id'];
            $done = isset($doneCount[$tid]) ? $doneCount[$tid] : 0;
            $max = $topic['max_sessions'] === null ? null : (int) $topic['max_sessions'];
            $topics[$i]['done_sessions'] = $done;
            $topics[$i]['max_sessions'] = $max;

            $testRows = isset($testsByTopicType[$tid]['test']) ? $testsByTopicType[$tid]['test'] : array();
            $miniRows = isset($testsByTopicType[$tid]['minitest']) ? $testsByTopicType[$tid]['minitest'] : array();

            $testPublished = false;
            $testScore = null;
            $testCompleted = false;
            foreach ($testRows as $tr) {
                if ((string) $tr['status'] === 'published') {
                    $testPublished = true;
                }
                if (!empty($tr['graded_at'])) {
                    $testCompleted = true;
                    if ($tr['score_y_percent'] !== null) {
                        $scoreVal = (float) $tr['score_y_percent'];
                        if ($testScore === null || $scoreVal > $testScore) {
                            $testScore = $scoreVal;
                        }
                    }
                }
            }

            $miniPublished = false;
            $miniScore = null;
            $miniCompleted = false;
            foreach ($miniRows as $mr) {
                if ((string) $mr['status'] === 'published') {
                    $miniPublished = true;
                }
                if (!empty($mr['graded_at'])) {
                    $miniCompleted = true;
                    if ($mr['score_y_percent'] !== null) {
                        $scoreVal = (float) $mr['score_y_percent'];
                        if ($miniScore === null || $scoreVal > $miniScore) {
                            $miniScore = $scoreVal;
                        }
                    }
                }
            }

            $topics[$i]['test_ready'] = $testPublished;
            $topics[$i]['minitest_ready'] = $miniPublished;
            $topics[$i]['best_test_score'] = $testScore;
            $topics[$i]['best_minitest_score'] = $miniScore;
            $topics[$i]['test_completed'] = $testCompleted;
            $topics[$i]['minitest_completed'] = $miniCompleted;
            $topics[$i]['has_published_test'] = $testPublished;
            $topics[$i]['has_published_minitest'] = $miniPublished;
            $topics[$i]['has_pending_test'] = (!empty($testRows) && !$testPublished);

            $hasTest = !empty($topic['has_test']);
            $hasMini = !empty($topic['has_minitest']);
            if ($hasTest && $hasMini) {
                if ($miniPublished) {
                    // Admin đã BẬT Minitest (do Test không đạt) -> cần hoàn thành Minitest
                    $topics[$i]['is_completed'] = $miniCompleted;
                } else {
                    // Minitest chưa bật / không bật -> Chỉ cần hoàn thành Test chính
                    $topics[$i]['is_completed'] = $testCompleted;
                }
            } elseif ($hasTest) {
                $topics[$i]['is_completed'] = $testCompleted;
            } elseif ($hasMini) {
                $topics[$i]['is_completed'] = $miniCompleted;
            } else {
                $topics[$i]['is_completed'] = ($max !== null && $done >= $max);
            }
        }

        return array('topics' => $topics, 'tests' => $tests);
    }

    /**
     * Test + bài nộp của HV cho 1 chuyên đề (dùng cho section Test/Minitest §6/§8).
     *
     * @param int $classId
     * @param int $topicId
     * @param int $studentId
     * @return array
     */
    public function listTestsForTopic($classId, $topicId, $studentId)
    {
        $classId = (int) $classId;
        $topicId = (int) $topicId;
        $studentId = (int) $studentId;
        if ($classId <= 0 || $topicId <= 0 || $studentId <= 0) {
            return array();
        }
        if ($this->getClassForStudent($classId, $studentId) === null) {
            return array();
        }
        $topicProgress = $this->getTopicProgressForClass($classId, $topicId, $studentId);
        if ($topicProgress === null) {
            return array();
        }

        $cycleId = $this->resolveViewableCycleId($classId);
        $rows = $this->db->safeFetch(
            'select te.id, te.topic_id, te.test_type, te.title, te.test_file_url,'
            . ' te.deadline, te.status, te.max_score,'
            . ' ts.id as submission_id, ts.submission_files, ts.submitted_at,'
            . ' ts.submission_status, ts.score_x, ts.score_y_percent, ts.graded_at,'
            . ' ts.teacher_feedback_files,'
            . ' t.test_file_url as topic_test_file_url, t.minitest_file_url as topic_minitest_file_url'
            . ' from db_lms_tests te'
            . ' join db_lms_topics t on t.id = te.topic_id'
            . ' left join db_lms_test_submissions ts'
            . ' on ts.test_id = te.id and ts.student_id = ?'
            . ' where te.class_id = ? and te.topic_id = ?'
            . ($cycleId > 0 ? ' and (te.cycle_id = ? or te.cycle_id is null)' : '')
            . ' order by te.test_type, te.deadline, te.id',
            $cycleId > 0
                ? array($studentId, $classId, $topicId, $cycleId)
                : array($studentId, $classId, $topicId)
        );

        foreach ($rows as $i => $row) {
            if (empty($row['test_file_url'])) {
                $rows[$i]['test_file_url'] = (string) $row['test_type'] === 'minitest'
                    ? (isset($row['topic_minitest_file_url']) ? $row['topic_minitest_file_url'] : '')
                    : (isset($row['topic_test_file_url']) ? $row['topic_test_file_url'] : '');
            }
            $rows[$i]['test_ready'] = $topicProgress['max_sessions'] === null
                || $topicProgress['done_sessions'] >= $topicProgress['max_sessions'];
            $rows[$i]['submission_files'] = \Lms\UserService::decodeJsonArray(
                isset($row['submission_files']) ? $row['submission_files'] : array()
            );
            $rows[$i]['teacher_feedback_files'] = \Lms\UserService::decodeJsonArray(
                isset($row['teacher_feedback_files']) ? $row['teacher_feedback_files'] : array()
            );
        }
        return $rows;
    }

    /**
     * Danh sách buổi học của 1 chuyên đề (row-level qua enrolment).
     *
     * @param int $classId
     * @param int $topicId
     * @param int $studentId
     * @return array
     */
    public function listSessionsForTopic($classId, $topicId, $studentId)
    {
        $classId = (int) $classId;
        $topicId = (int) $topicId;
        $studentId = (int) $studentId;
        if ($classId <= 0 || $topicId <= 0 || $studentId <= 0) {
            return array();
        }
        if ($this->getClassForStudent($classId, $studentId) === null) {
            return array();
        }
        if ($this->getTopicProgressForClass($classId, $topicId, $studentId) === null) {
            return array();
        }

        $cycleId = $this->resolveViewableCycleId($classId);
        $rows = $this->db->safeFetch(
            'select s.id, s.class_id, s.session_date, s.start_time, s.end_time,'
            . ' s.lesson_summary, s.hw_content, s.hw_deadline, s.hw_attached_files,'
            . ' s.status, s.topic_ids, s.topic_id,'
            . ' ss.id as ss_id, ss.hw_submission_files, ss.hw_submitted_at,'
            . ' ss.hw_submission_status, ss.teacher_feedback_text,'
            . ' ss.teacher_feedback_files, ss.hw_graded_at, ss.grade, ss.status as ss_status'
            . ' from db_lms_sessions s'
            . ' left join db_lms_session_students ss'
            . ' on ss.session_id = s.id and ss.student_id = ?'
            . ' where s.class_id = ?'
            . ' and ((case when s.topic_ids is not null and s.topic_ids != \'\' and json_valid(s.topic_ids) then json_contains(s.topic_ids, cast(? as char)) else 0 end = 1) or s.topic_id = ?)'
            . ($cycleId > 0 ? ' and (s.cycle_id = ? or s.cycle_id is null)' : '')
            . ' order by s.session_date, s.start_time',
            $cycleId > 0
                ? array($studentId, $classId, (string) $topicId, $topicId, $cycleId)
                : array($studentId, $classId, (string) $topicId, $topicId)
        );

        foreach ($rows as $i => $row) {
            $rows[$i]['hw_attached_files'] = \Lms\UserService::decodeJsonArray(
                isset($row['hw_attached_files']) ? $row['hw_attached_files'] : array()
            );
            $rows[$i]['hw_submission_files'] = \Lms\UserService::decodeJsonArray(
                isset($row['hw_submission_files']) ? $row['hw_submission_files'] : array()
            );
            $rows[$i]['teacher_feedback_files'] = \Lms\UserService::decodeJsonArray(
                isset($row['teacher_feedback_files']) ? $row['teacher_feedback_files'] : array()
            );
            $rows[$i]['topic_ids'] = \Lms\UserService::decodeJsonArray(
                isset($row['topic_ids']) ? $row['topic_ids'] : array()
            );
        }
        return $rows;
    }

    /**
     * Danh sách tất cả buổi học của lớp cho HV (theo cycle active).
     *
     * @param int $classId
     * @param int $studentId
     * @return array
     */
    public function listSessionsForClass($classId, $studentId)
    {
        $classId = (int) $classId;
        $studentId = (int) $studentId;
        if ($classId <= 0 || $studentId <= 0) {
            return array();
        }
        if ($this->getClassForStudent($classId, $studentId) === null) {
            return array();
        }

        $cycleId = $this->resolveViewableCycleId($classId);

        $sessions = $this->db->safeFetch(
            'select s.id, s.class_id, s.session_date, s.start_time, s.end_time,'
            . ' s.lesson_summary, s.hw_content, s.hw_deadline, s.hw_attached_files,'
            . ' s.status, s.topic_ids, s.topic_id,'
            . ' ss.id as ss_id, ss.hw_submission_files, ss.hw_submitted_at,'
            . ' ss.hw_submission_status, ss.teacher_feedback_text,'
            . ' ss.teacher_feedback_files, ss.hw_graded_at, ss.grade, ss.status as ss_status'
            . ' from db_lms_sessions s'
            . ' left join db_lms_session_students ss'
            . '   on ss.session_id = s.id and ss.student_id = ?'
            . ' where s.class_id = ? and s.status <> ?'
            . ($cycleId > 0 ? ' and (s.cycle_id = ? or s.cycle_id is null)' : '')
            . ' order by s.session_date asc, s.start_time asc',
            $cycleId > 0
                ? array($studentId, $classId, 'cancelled', $cycleId)
                : array($studentId, $classId, 'cancelled')
        );

        $topicRows = $this->db->safeFetch(
            'select t.id, t.name from db_lms_topics t'
            . ' join db_lms_classes c on c.subject_id = t.subject_id'
            . ' where c.id = ?',
            array($classId)
        );
        $topicNameMap = array();
        foreach ($topicRows as $tr) {
            $topicNameMap[(int) $tr['id']] = (string) $tr['name'];
        }

        foreach ($sessions as $i => $row) {
            $sessions[$i]['hw_attached_files'] = \Lms\UserService::decodeJsonArray(
                isset($row['hw_attached_files']) ? $row['hw_attached_files'] : array()
            );
            $sessions[$i]['hw_submission_files'] = \Lms\UserService::decodeJsonArray(
                isset($row['hw_submission_files']) ? $row['hw_submission_files'] : array()
            );
            $sessions[$i]['teacher_feedback_files'] = \Lms\UserService::decodeJsonArray(
                isset($row['teacher_feedback_files']) ? $row['teacher_feedback_files'] : array()
            );
            $tids = \Lms\UserService::decodeJsonArray(
                isset($row['topic_ids']) ? $row['topic_ids'] : array()
            );
            if (!empty($row['topic_id']) && !in_array((int) $row['topic_id'], $tids, true)) {
                $tids[] = (int) $row['topic_id'];
            }
            $sessions[$i]['topic_ids'] = $tids;

            $tnames = array();
            foreach ($tids as $tid) {
                if (isset($topicNameMap[(int) $tid])) {
                    $tnames[] = $topicNameMap[(int) $tid];
                }
            }
            $sessions[$i]['topic_names'] = $tnames;
        }

        return $sessions;
    }

    /**
     * Chi tiết 1 buổi học cho HV (row-level qua enrolment lớp).
     *
     * @param int $sessionId
     * @param int $studentId
     * @return array|null
     */
    public function getSessionForStudent($sessionId, $studentId)
    {
        $sessionId = (int) $sessionId;
        $studentId = (int) $studentId;
        if ($sessionId <= 0 || $studentId <= 0) {
            return null;
        }

        $row = $this->db->safeFetchOne(
            'select s.id, s.class_id, s.teacher_id, s.session_date, s.start_time, s.end_time,'
            . ' s.lesson_summary, s.hw_content, s.hw_deadline, s.hw_attached_files,'
            . ' s.status, s.topic_ids, s.topic_id,'
            . ' c.name as class_name, c.class_code, c.subject_id,'
            . ' cc.id as cycle_id, cc.hw_deadline_time, cc.hw_check_hours,'
            . ' t.full_name as teacher_name,'
            . ' ss.id as ss_id, ss.hw_submission_files, ss.hw_submitted_at,'
            . ' ss.hw_submission_status, ss.teacher_feedback_text,'
            . ' ss.teacher_feedback_files, ss.hw_graded_at, ss.grade, ss.status as ss_status'
            . ' from db_lms_sessions s'
            . ' join db_lms_classes c on c.id = s.class_id and c.deleted_at is null'
            . ' join db_lms_course_cycles cc on cc.class_id = c.id and cc.status in (?, ?)'
            . ' join db_lms_cycle_students cs'
            . ' on cs.cycle_id = cc.id and cs.student_id = ? and cs.status = ?'
            . ' left join db_lms_teachers t on t.user_id = cc.teacher_id'
            . ' left join db_lms_session_students ss'
            . ' on ss.session_id = s.id and ss.student_id = ?'
            . ' where s.id = ? and (s.cycle_id = cc.id or s.cycle_id is null)'
            . ' order by case when s.cycle_id = cc.id then 0 else 1 end,'
            . '          case when cc.status = ? then 0 else 1 end, cc.cycle_no desc, cc.id desc'
            . ' limit 1',
            array('active', 'completed', $studentId, 'active', $studentId, $sessionId, 'active')
        );
        if (empty($row) || !is_array($row)) {
            return null;
        }

        $rowCycleId = isset($row['cycle_id']) ? (int) $row['cycle_id'] : 0;
        $assignedTopicRows = array();
        if ($rowCycleId > 0) {
            $assignedTopicRows = $this->db->safeFetch(
                'select topic_id from db_lms_cycle_topics where cycle_id = ?',
                array($rowCycleId)
            );
        }
        if (empty($assignedTopicRows)) {
            $assignedTopicRows = $this->db->safeFetch(
                'select topic_id from db_lms_class_topics where class_id = ?',
                array((int) $row['class_id'])
            );
        }
        if (!empty($assignedTopicRows)) {
            $sessionTopicIds = UserService::decodeJsonArray(
                isset($row['topic_ids']) ? $row['topic_ids'] : array()
            );
            if (!empty($row['topic_id'])
                && !in_array((int) $row['topic_id'], array_map('intval', $sessionTopicIds), true)) {
                $sessionTopicIds[] = (int) $row['topic_id'];
            }
            if ($sessionTopicIds !== array()) {
                $assignedTopicIds = array_map('intval', array_column($assignedTopicRows, 'topic_id'));
                if (array_intersect(array_map('intval', $sessionTopicIds), $assignedTopicIds) === array()) {
                    return null;
                }
            }
        }

        $row['hw_attached_files'] = \Lms\UserService::decodeJsonArray(
            isset($row['hw_attached_files']) ? $row['hw_attached_files'] : array()
        );
        $row['hw_submission_files'] = \Lms\UserService::decodeJsonArray(
            isset($row['hw_submission_files']) ? $row['hw_submission_files'] : array()
        );
        $row['teacher_feedback_files'] = \Lms\UserService::decodeJsonArray(
            isset($row['teacher_feedback_files']) ? $row['teacher_feedback_files'] : array()
        );
        $row['topic_ids'] = \Lms\UserService::decodeJsonArray(
            isset($row['topic_ids']) ? $row['topic_ids'] : array()
        );
        $ids = $row['topic_ids'];
        if (empty($ids) && !empty($row['topic_id'])) {
            $ids = array((int) $row['topic_id']);
        }
        $row['topic_names'] = array();
        if (!empty($ids)) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            if ($ids !== array()) {
                $topicRows = $this->db->safeFetch(
                    'select id, name from db_lms_topics where id in (' . implode(',', array_fill(0, count($ids), '?')) . ')',
                    $ids
                );
                $topicMap = array();
                foreach ($topicRows as $tr) {
                    $topicMap[(int) $tr['id']] = (string) $tr['name'];
                }
                foreach ($ids as $tid) {
                    if (isset($topicMap[$tid])) {
                        $row['topic_names'][] = $topicMap[$tid];
                    }
                }
            }
        }
        return $row;
    }

    /**
     * Chi tiết 1 bài test cho HV (row-level: test thuộc lớp HV đang học).
     *
     * @param int $testId
     * @param int $studentId
     * @return array|null
     */
    public function getTestForStudent($testId, $studentId)
    {
        $testId = (int) $testId;
        $studentId = (int) $studentId;
        if ($testId <= 0 || $studentId <= 0) {
            return null;
        }

        $row = $this->db->safeFetchOne(
            'select te.id, te.class_id, te.topic_id, te.test_type, te.title,'
            . ' te.test_file_url, te.deadline, te.status, te.max_score,'
            . ' c.name as class_name, c.subject_id,'
            . ' ts.id as submission_id, ts.submitted_at, ts.submission_status,'
            . ' ts.score_x, ts.score_y_percent, ts.graded_at'
            . ' from db_lms_tests te'
            . ' join db_lms_classes c on c.id = te.class_id and c.deleted_at is null'
            . ' join db_lms_course_cycles cc on cc.class_id = c.id and cc.status in (?, ?)'
            . ' join db_lms_cycle_students cs'
            . ' on cs.cycle_id = cc.id and cs.student_id = ? and cs.status = ?'
            . ' left join db_lms_test_submissions ts'
            . ' on ts.test_id = te.id and ts.student_id = ?'
            . ' where te.id = ? and (te.cycle_id = cc.id or te.cycle_id is null)'
            . ' order by case when te.cycle_id = cc.id then 0 else 1 end,'
            . '          case when cc.status = ? then 0 else 1 end, cc.cycle_no desc, cc.id desc'
            . ' limit 1',
            array('active', 'completed', $studentId, 'active', $studentId, $testId, 'active')
        );
        if (empty($row) || !is_array($row)) {
            return null;
        }
        if ($this->getTopicProgressForClass((int) $row['class_id'], (int) $row['topic_id'], $studentId) === null) {
            return null;
        }
        return $row;
    }

    /**
     * Return topic progress for a class, or null when the topic is not in the
     * class syllabus. Classes without assignment rows retain legacy behavior.
     *
     * @param int $classId
     * @param int $topicId
     * @return array|null
     */
    private function getTopicProgressForClass($classId, $topicId, $studentId = 0)
    {
        $classId = (int) $classId;
        $topicId = (int) $topicId;
        if ($classId <= 0 || $topicId <= 0) {
            return null;
        }

        $cycleId = $this->resolveViewableCycleId($classId);
        if ($cycleId > 0) {
            $sql = 'select ct.topic_id as id, ct.max_sessions from db_lms_cycle_topics ct'
                . ' join db_lms_cycle_student_topics cst'
                . ' on cst.cycle_id = ct.cycle_id and cst.topic_id = ct.topic_id'
                . ' where ct.cycle_id = ? and ct.topic_id = ?';
            $params = array($cycleId, $topicId);
            if ((int) $studentId > 0) {
                $sql .= ' and cst.student_id = ? and cst.status = ?';
                $params[] = (int) $studentId;
                $params[] = 'unlocked';
            }
            $sql .= ' limit 1';
            $topic = $this->db->safeFetchOne($sql, $params);
        } else {
            $topic = $this->db->safeFetchOne(
            'select t.id, t.max_sessions'
            . ' from db_lms_topics t'
            . ' join db_lms_classes c on c.subject_id = t.subject_id and c.id = ?'
            . ' where t.id = ?'
            . ' and (not exists (select 1 from db_lms_class_topics ct0 where ct0.class_id = c.id)'
            . '      or exists (select 1 from db_lms_class_topics ct1'
            . '                 where ct1.class_id = c.id and ct1.topic_id = t.id))'
            . ' limit 1',
                array($classId, $topicId)
            );
        }
        if (empty($topic)) {
            return null;
        }

        $sessions = $this->db->safeFetch(
            'select topic_id, topic_ids from db_lms_sessions'
            . ' where class_id = ? and session_date <= ? and status = ?'
            . ($cycleId > 0 ? ' and (cycle_id = ? or cycle_id is null)' : ''),
            $cycleId > 0
                ? array($classId, date('Y-m-d'), 'finished', $cycleId)
                : array($classId, date('Y-m-d'), 'finished')
        );
        $done = 0;
        foreach ($sessions as $session) {
            $topicIds = UserService::decodeJsonArray(
                isset($session['topic_ids']) ? $session['topic_ids'] : array()
            );
            if (!in_array((int) $session['topic_id'], $topicIds, true)
                && !empty($session['topic_id'])) {
                $topicIds[] = (int) $session['topic_id'];
            }
            if (in_array($topicId, array_map('intval', $topicIds), true)) {
                $done++;
            }
        }

        return array(
            'max_sessions' => $topic['max_sessions'] === null ? null : (int) $topic['max_sessions'],
            'done_sessions' => $done,
        );
    }

    private function resolveActiveCycleId($classId)
    {
        $row = $this->db->safeFetchOne(
            'select id from db_lms_course_cycles where class_id = ? and status = ? order by cycle_no desc limit 1',
            array((int) $classId, 'active')
        );
        return empty($row) ? 0 : (int) $row['id'];
    }

    /**
     * Trả về chu kỳ hiện hành để HV xem (ưu tiên active mới nhất, fallback completed mới nhất).
     * Không trả về chu kỳ cancelled.
     *
     * @param int $classId
     * @return int
     */
    private function resolveViewableCycleId($classId)
    {
        $row = $this->db->safeFetchOne(
            'select id from db_lms_course_cycles'
            . ' where class_id = ? and status in (?, ?)'
            . ' order by case when status = ? then 0 else 1 end, cycle_no desc, id desc limit 1',
            array((int) $classId, 'active', 'completed', 'active')
        );
        return empty($row) ? 0 : (int) $row['id'];
    }

    /**
     * Hạn nộp BTVN hiệu lực: hw_deadline nếu GV đã giao, ngược lại tính mặc định
     * (session_date + 1 ngày + classes.hw_deadline_time).
     *
     * @param array $session row từ getSessionForStudent()
     * @return string|null 'Y-m-d H:i:s'
     */
    public function hwDeadline(array $session)
    {
        if (!empty($session['hw_deadline'])) {
            return (string) $session['hw_deadline'];
        }
        $time = isset($session['hw_deadline_time']) ? $session['hw_deadline_time'] : null;
        $ts = strtotime((string) $session['session_date'] . ' +1 day');
        if ($ts === false) {
            return null;
        }
        $time = ($time === null || $time === '') ? '12:00' : substr((string) $time, 0, 5);
        if ($time === '') {
            $time = '12:00';
        }
        return date('Y-m-d', $ts) . ' ' . $time . ':00';
    }

    /**
     * Text đếm ngược hạn nộp (tĩnh tại lúc load — mockup §13).
     *
     * @param string|null $deadline 'Y-m-d H:i:s'
     * @return array array('text' => string, 'overdue' => bool)
     */
    public function deadlineCountdown($deadline)
    {
        if ($deadline === null || $deadline === '') {
            return array('text' => '', 'overdue' => false);
        }
        $ts = strtotime((string) $deadline);
        if ($ts === false) {
            return array('text' => '', 'overdue' => false);
        }
        $diff = $ts - time();
        if ($diff < 0) {
            $mins = (int) round(abs($diff) / 60);
            if ($mins < 60) {
                return array('text' => 'Hạn nộp: bạn đã nộp trễ ' . $mins . ' phút', 'overdue' => true);
            }
            return array(
                'text' => 'Hạn nộp: bạn đã nộp trễ ' . (int) round($mins / 60) . ' giờ',
                'overdue' => true,
            );
        }
        $mins = (int) round($diff / 60);
        if ($mins < 60) {
            return array('text' => 'Hạn nộp: bạn còn ' . $mins . ' phút để nộp', 'overdue' => false);
        }
        $hours = (int) round($mins / 60);
        if ($hours < 48) {
            return array('text' => 'Hạn nộp: bạn còn ' . $hours . ' giờ để nộp', 'overdue' => false);
        }
        return array(
            'text' => 'Hạn nộp: bạn còn ' . (int) round($hours / 24) . ' ngày để nộp',
            'overdue' => false,
        );
    }

    /**
     * Đếm số file hợp lệ trong cấu trúc $_FILES (bỏ qua ô trống).
     *
     * @param array|null $files
     * @return int
     */
    private function countUploadedFiles($files)
    {
        if (!is_array($files) || empty($files)) {
            return 0;
        }
        $count = 0;
        if (isset($files['name']) && is_array($files['name'])) {
            foreach (array_keys($files['name']) as $i) {
                $name = isset($files['name'][$i]) ? (string) $files['name'][$i] : '';
                $err = isset($files['error'][$i]) ? (int) $files['error'][$i] : UPLOAD_ERR_NO_FILE;
                if ($name !== '' && $err !== UPLOAD_ERR_NO_FILE) {
                    $count++;
                }
            }
            return $count;
        }
        $name = isset($files['name']) ? (string) $files['name'] : '';
        $err = isset($files['error']) ? (int) $files['error'] : UPLOAD_ERR_NO_FILE;
        return ($name !== '' && $err !== UPLOAD_ERR_NO_FILE) ? 1 : 0;
    }

    /**
     * HV nộp BTVN của 1 buổi (STU-03).
     *
     * Row-level qua getSessionForStudent; chỉ nộp được khi session_date <= hôm nay
     * (mockup §13: ô buổi chỉ mở khi tới ngày học). Nộp trễ vẫn được (label đỏ).
     *
     * @param int         $sessionId
     * @param int         $studentId
     * @param array|null  $files   $_FILES['hw_files']
     * @param bool        $replaceFiles true → thay file cũ, false → gộp (tối đa 4)
     * @param array       $opts    'cli' (bỏ qua is_uploaded_file khi smoke test)
     * @return bool
     */
    public function submitHomework($sessionId, $studentId, $files, $replaceFiles = false, array $opts = array())
    {
        $this->clearErrors();

        $sessionId = (int) $sessionId;
        $studentId = (int) $studentId;
        if ($sessionId <= 0 || $studentId <= 0) {
            $this->addError('system', 'Dữ liệu không hợp lệ.');
            return false;
        }

        $session = $this->getSessionForStudent($sessionId, $studentId);
        if ($session === null) {
            $this->addError('session_id', 'Buổi học không tồn tại hoặc không thuộc lớp của bạn.');
            return false;
        }

        // Chỉ nộp được khi tới ngày học (mockup §13 L248)
        if (strcmp((string) $session['session_date'], date('Y-m-d')) > 0) {
            $this->addError('session_id', 'Buổi học chưa diễn ra. Bạn chỉ nộp được bài vào ngày học trở đi.');
            return false;
        }

        // BTVN-09 (Phase 3): Mở khóa nộp lại bài sửa nhiều đợt sau khi GV đã chấm lượt đầu.
        // - Trước khi GV chấm lượt đầu (hw_graded_at IS NULL): cho cập nhật/gộp/xoá file lượt 1 như cũ.
        // - Sau khi GV đã chấm lượt đầu (hw_graded_at IS NOT NULL): tạo đợt bài sửa mới (round_no >= 2),
        //   giữ nguyên lịch sử đợt cũ và KHÔNG thay đổi hw_submitted_at / hw_submission_status / hw_graded_at.
        $isRevisionAfterGraded = !empty($session['hw_graded_at']);
        $submissionText = isset($opts['submission_text'])
            ? trim((string) $opts['submission_text'])
            : (isset($opts['content']) ? trim((string) $opts['content']) : '');

        $removeList = isset($opts['remove_files']) && is_array($opts['remove_files'])
            ? $opts['remove_files']
            : array();

        $currentFiles = isset($session['hw_submission_files']) && is_array($session['hw_submission_files'])
            ? $session['hw_submission_files']
            : array();

        if ($isRevisionAfterGraded) {
            // Bài sửa đợt mới: không xoá tệp thuộc các lượt lịch sử cũ
            $existing = array();
            $toRemove = array();
        } elseif ($replaceFiles) {
            $existing = array();
            $toRemove = $currentFiles;
        } else {
            $existing = array();
            $toRemove = array();
            foreach ($currentFiles as $f) {
                if (in_array($f, $removeList, true)) {
                    $toRemove[] = $f;
                } else {
                    $existing[] = $f;
                }
            }
        }

        // Đếm file mới hợp lệ để check trước khi lưu (tránh file mồ côi)
        $newCount = ($files !== null && is_array($files)) ? $this->countUploadedFiles($files) : 0;

        if (count($existing) + $newCount === 0 && $submissionText === '') {
            $this->addError('hw_files', 'Vui lòng chọn ít nhất 1 file bài làm.');
            return false;
        }

        if (count($existing) + $newCount > self::MAX_FILES) {
            $this->addError(
                'hw_files',
                'Tổng số file nộp không quá ' . self::MAX_FILES
                . ' (đã có ' . count($existing) . ' file).'
            );
            return false;
        }

        $newPaths = array();
        if ($newCount > 0) {
            $month = date('Ym', strtotime((string) $session['session_date']));
            $saveOpts = array(
                'maxFiles' => self::MAX_FILES,
                'maxSize'  => 50 * 1024 * 1024,
            );
            if (!empty($opts['cli'])) {
                $saveOpts['cli'] = true;
            }
            $res = lms_save_files($files, 'hw/' . $month, $saveOpts);
            if (empty($res['ok'])) {
                $this->addError('hw_files', $res['error'] !== '' ? $res['error'] : 'Không lưu được file bài làm.');
                return false;
            }
            if ($res['paths'] === array() && count($existing) === 0 && $submissionText === '') {
                $this->addError('hw_files', 'Vui lòng chọn ít nhất 1 file bài làm.');
                return false;
            }
            $newPaths = $res['paths'];
        }

        $all = array_merge($existing, $newPaths);
        $now = $this->now();
        $deadline = $this->hwDeadline($session);
        $ssId = isset($session['ss_id']) ? (int) $session['ss_id'] : 0;
        $before = null;
        $roundNo = 1;

        $ownsTx = !$this->db->inTransaction();
        if ($ownsTx) {
            $this->db->beginTransaction();
        }
        try {
            // Đảm bảo có row session_students
            if ($ssId <= 0) {
                $okIns = $this->db->insert('db_lms_session_students', array(
                    'session_id' => $sessionId,
                    'student_id' => $studentId,
                    'status'     => 'not_submitted',
                ));
                if (!$okIns) {
                    throw new \RuntimeException('Không thể khởi tạo bản ghi bài nộp.');
                }
                $ssId = (int) $this->db->insertId;
            }

            $before = $this->db->safeFetchOne(
                'select * from db_lms_session_students where id = ? limit 1',
                array($ssId)
            );
            if (empty($before)) {
                throw new \RuntimeException('Không tìm thấy bản ghi bài nộp.');
            }

            if ($isRevisionAfterGraded) {
                // Đảm bảo lượt 1 lịch sử đã có trong db_lms_homework_entries trước khi chèn đợt bài sửa
                $this->seedLegacyEntriesIfMissing($before, $session);

                $maxRow = $this->db->safeFetchOne(
                    'select max(round_no) as max_round from db_lms_homework_entries'
                    . ' where session_student_id = ? and entry_type = ?',
                    array($ssId, 'submission')
                );
                $maxRound = isset($maxRow['max_round']) ? (int) $maxRow['max_round'] : 1;
                $roundNo = max(1, $maxRound) + 1;

                $entryOk = $this->db->insert('db_lms_homework_entries', array(
                    'session_student_id' => $ssId,
                    'session_id'         => $sessionId,
                    'student_id'         => $studentId,
                    'author_user_id'     => $studentId,
                    'author_role'        => 'student',
                    'entry_type'         => 'submission',
                    'round_no'           => $roundNo,
                    'content'            => $submissionText !== '' ? $submissionText : null,
                    'files'              => $newPaths !== array() ? json_encode($newPaths, JSON_UNESCAPED_UNICODE) : null,
                    'created_at'         => $now,
                ));
                if (!$entryOk) {
                    throw new \RuntimeException('Không thể lưu lượt bài sửa.');
                }

                // Giữ nguyên hw_submitted_at, hw_submission_status, hw_graded_at, is_graded_late của lượt đầu
                $updateData = array('status' => 'submitted');
                if ($newPaths !== array()) {
                    $updateData['hw_submission_files'] = json_encode($newPaths, JSON_UNESCAPED_UNICODE);
                }
                $okUp = $this->db->update('db_lms_session_students', $updateData, 'id = ?', array($ssId));
                if (!$okUp) {
                    throw new \RuntimeException('Không thể cập nhật trạng thái bài sửa.');
                }
            } else {
                $status = ($deadline !== null && strcmp($now, $deadline) <= 0)
                    ? 'submitted_on_time'
                    : 'submitted_late';

                $okUp = $this->db->update('db_lms_session_students', array(
                    'hw_submission_files'  => $all !== array() ? json_encode($all, JSON_UNESCAPED_UNICODE) : null,
                    'hw_submitted_at'      => $now,
                    'hw_submission_status' => $status,
                    'status'               => 'submitted',
                ), 'id = ?', array($ssId));
                if (!$okUp) {
                    throw new \RuntimeException('Không thể ghi nhận bài nộp.');
                }

                // Đồng bộ lượt 1 vào db_lms_homework_entries
                $existingEntry = $this->db->safeFetchOne(
                    'select id, content from db_lms_homework_entries'
                    . ' where session_student_id = ? and entry_type = ? and round_no = 1'
                    . ' order by id desc limit 1',
                    array($ssId, 'submission')
                );
                if (!empty($existingEntry)) {
                    $entryData = array(
                        'files'      => $all !== array() ? json_encode($all, JSON_UNESCAPED_UNICODE) : null,
                        'updated_at' => $now,
                    );
                    if (array_key_exists('submission_text', $opts) || array_key_exists('content', $opts)) {
                        $entryData['content'] = $submissionText !== '' ? $submissionText : null;
                    }
                    $eOk = $this->db->update('db_lms_homework_entries', $entryData, 'id = ?', array((int) $existingEntry['id']));
                    if (!$eOk) {
                        throw new \RuntimeException('Không thể cập nhật lượt bài nộp đầu tiên.');
                    }
                } else {
                    $eOk = $this->db->insert('db_lms_homework_entries', array(
                        'session_student_id' => $ssId,
                        'session_id'         => $sessionId,
                        'student_id'         => $studentId,
                        'author_user_id'     => $studentId,
                        'author_role'        => 'student',
                        'entry_type'         => 'submission',
                        'round_no'           => 1,
                        'content'            => $submissionText !== '' ? $submissionText : null,
                        'files'              => $all !== array() ? json_encode($all, JSON_UNESCAPED_UNICODE) : null,
                        'created_at'         => $now,
                    ));
                    if (!$eOk) {
                        throw new \RuntimeException('Không thể lưu lượt bài nộp đầu tiên.');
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
            lms_delete_uploaded_files($newPaths);
            error_log('[LMS submitHomework] session=' . $sessionId . ': ' . $e->getMessage());
            $this->addError('system', 'Không thể ghi nhận bài nộp. Vui lòng thử lại.');
            return false;
        }

        // Chỉ xoá tệp cũ bị đánh dấu xoá SAU khi DB commit thành công
        if (!empty($toRemove)) {
            $safeToRemove = array();
            foreach ($toRemove as $item) {
                $itemStr = (string) $item;
                if (strpos($itemStr, '..') === false && strpos($itemStr, 'hw/') === 0) {
                    $safeToRemove[] = $itemStr;
                }
            }
            if (!empty($safeToRemove)) {
                lms_delete_uploaded_files($safeToRemove);
            }
        }

        $after = $this->db->safeFetchOne(
            'select * from db_lms_session_students where id = ? limit 1',
            array($ssId)
        );
        $this->audit(
            $isRevisionAfterGraded ? 'submit_homework_revision' : 'submit_homework',
            'session_students',
            $ssId,
            $before,
            $after,
            'student'
        );

        // Gửi thông báo chuông cho giáo viên phụ trách
        $teacherId = isset($session['teacher_id']) && (int) $session['teacher_id'] > 0
            ? (int) $session['teacher_id']
            : 0;
        if ($teacherId <= 0) {
            $sessRow = $this->db->safeFetchOne('select teacher_id from db_lms_sessions where id = ? limit 1', array($sessionId));
            $teacherId = !empty($sessRow['teacher_id']) ? (int) $sessRow['teacher_id'] : 0;
        }
        if ($teacherId > 0) {
            $stRow = $this->db->safeFetchOne('select full_name from db_lms_students where user_id = ? limit 1', array($studentId));
            $studentName = !empty($stRow['full_name']) ? (string) $stRow['full_name'] : 'Học viên';
            $classCode = isset($session['class_code']) ? (string) $session['class_code'] : '';
            $sessDate = date('d/m/Y', strtotime((string) $session['session_date']));
            if ($isRevisionAfterGraded) {
                $title = 'Học viên nộp bài sửa BTVN (Lần ' . $roundNo . '): ' . $classCode . ' - ' . $studentName;
                $msg   = 'Học viên ' . $studentName . ' đã nộp bài sửa BTVN (Lần ' . $roundNo . ') buổi học ngày ' . $sessDate . '.';
            } else {
                $isUpdate = !empty($before['hw_submitted_at']);
                $actionText = $isUpdate ? 'cập nhật' : 'nộp';
                $title = 'Học viên ' . $actionText . ' BTVN: ' . $classCode . ' - ' . $studentName;
                $msg   = 'Học viên ' . $studentName . ' đã ' . $actionText . ' bài tập về nhà buổi học ngày ' . $sessDate . '.';
            }
            $linkUrl = function_exists('lms_url_to')
                ? lms_url_to('teacher', 'lms-lich-day', 'buoi', array('id' => $sessionId))
                : '/lms/teacher/lms-lich-day/buoi?id=' . $sessionId;

            try {
                (new NotificationService($this->db))->notify($teacherId, 'homework_submitted', $title, $msg, $linkUrl);
            } catch (\Throwable $e) {
                error_log('[LMS notif submitHomework] session=' . $sessionId . ': ' . $e->getMessage());
            }
        }

        return true;
    }

    /**
     * Đảm bảo lượt 1 (submission / feedback) đã tồn tại trong db_lms_homework_entries
     * đối với dữ liệu cũ hoặc bản ghi được tạo trực tiếp trên db_lms_session_students.
     *
     * @param array $ssRow
     * @param array $session
     * @return void
     */
    protected function seedLegacyEntriesIfMissing(array $ssRow, array $session)
    {
        $ssId = (int) $ssRow['id'];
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
            $teacherId = isset($session['teacher_id']) ? (int) $session['teacher_id'] : 0;
            if ($teacherId <= 0) {
                $sRow = $this->db->safeFetchOne('select teacher_id from db_lms_sessions where id = ? limit 1', array((int) $ssRow['session_id']));
                $teacherId = !empty($sRow['teacher_id']) ? (int) $sRow['teacher_id'] : (int) $ssRow['student_id'];
            }
            $this->db->insert('db_lms_homework_entries', array(
                'session_student_id' => $ssId,
                'session_id'         => (int) $ssRow['session_id'],
                'student_id'         => (int) $ssRow['student_id'],
                'author_user_id'     => $teacherId,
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
     * Lấy danh sách luồng trao đổi BTVN (Thread) của học viên trong 1 buổi học (BTVN-09).
     * Row-level: chỉ trả dữ liệu nếu buổi thuộc lớp học viên đang học.
     *
     * @param int $sessionId
     * @param int $studentId
     * @return array
     */
    public function listHomeworkEntries($sessionId, $studentId)
    {
        $session = $this->getSessionForStudent($sessionId, $studentId);
        if ($session === null) {
            return array();
        }
        return (new SessionService($this->db))->listHomeworkEntries((int) $sessionId, (int) $studentId);
    }

    /**
     * HV nộp bài test/minitest (STU-03).
     *
     * Row-level: test thuộc lớp HV đang active; tests.status phải 'published'
     * (minitest draft → "chưa được admin duyệt", mockup §13 L245). Nộp trễ vẫn
     * được (label đỏ). Đã chấm thì không nộp lại được.
     *
     * @param int         $testId
     * @param int         $studentId
     * @param array|null  $files $_FILES['test_files']
     * @param array       $opts  'cli'
     * @return bool
     */
    public function submitTest($testId, $studentId, $files, array $opts = array())
    {
        $this->clearErrors();

        $testId = (int) $testId;
        $studentId = (int) $studentId;
        if ($testId <= 0 || $studentId <= 0) {
            $this->addError('system', 'Dữ liệu không hợp lệ.');
            return false;
        }

        $test = $this->getTestForStudent($testId, $studentId);
        if ($test === null) {
            $this->addError('test_id', 'Bài test không tồn tại hoặc không thuộc lớp của bạn.');
            return false;
        }

        $testType = (string) $test['test_type'];
        $status = (string) $test['status'];
        $typeLabel = $testType === 'minitest' ? 'minitest' : 'test';
        if ($status === 'draft') {
            $this->addError(
                'test_id',
                $testType === 'minitest'
                    ? 'Bài minitest chưa được admin duyệt nên bạn chưa nộp được.'
                    : 'Bài ' . $typeLabel . ' chưa được admin duyệt nên bạn chưa nộp được.'
            );
            return false;
        }
        if ($status === 'closed') {
            $this->addError('test_id', 'Bài ' . $typeLabel . ' đã đóng, không thể nộp.');
            return false;
        }

        // Đã chấm → không nộp lại
        if (!empty($test['graded_at'])) {
            $this->addError('test_id', 'Bài đã được chấm, không thể nộp lại.');
            return false;
        }

        $progress = $this->getTopicProgressForClass((int) $test['class_id'], (int) $test['topic_id'], $studentId);
        if ($progress === null) {
            $this->addError('test_id', 'Bài test không thuộc lộ trình của lớp.');
            return false;
        }
        if ($progress['max_sessions'] !== null && $progress['done_sessions'] < $progress['max_sessions']) {
            $this->addError('test_id', 'Chưa học đủ số buổi của chuyên đề để làm bài test.');
            return false;
        }


        $newCount = $this->countUploadedFiles($files);
        if ($newCount === 0) {
            $this->addError('test_files', 'Vui lòng chọn ít nhất 1 file bài làm.');
            return false;
        }
        if ($newCount > self::MAX_FILES) {
            $this->addError('test_files', 'Chỉ được nộp tối đa ' . self::MAX_FILES . ' file.');
            return false;
        }

        $month = date('Ym', strtotime((string) $test['deadline']));
        $saveOpts = array(
            'maxFiles' => self::MAX_FILES,
            'maxSize'  => 50 * 1024 * 1024,
        );
        if (!empty($opts['cli'])) {
            $saveOpts['cli'] = true;
        }
        $res = lms_save_files($files, 'test/' . $month, $saveOpts);
        if (empty($res['ok'])) {
            $this->addError('test_files', $res['error'] !== '' ? $res['error'] : 'Không lưu được file bài làm.');
            return false;
        }
        if ($res['paths'] === array()) {
            $this->addError('test_files', 'Vui lòng chọn ít nhất 1 file bài làm.');
            return false;
        }

        $now = $this->now();
        $deadline = (string) $test['deadline'];
        $subStatus = strcmp($now, $deadline) <= 0 ? 'submitted_on_time' : 'submitted_late';

        $data = array(
            'submission_files'  => json_encode($res['paths'], JSON_UNESCAPED_UNICODE),
            'submitted_at'      => $now,
            'submission_status' => $subStatus,
        );

        $subId = isset($test['submission_id']) ? (int) $test['submission_id'] : 0;
        $before = null;
        if ($subId > 0) {
            $before = $this->db->safeFetchOne(
                'select * from db_lms_test_submissions where id = ? limit 1',
                array($subId)
            );
            $ok = $this->db->update('db_lms_test_submissions', $data, 'id = ?', array($subId));
        } else {
            $data['test_id'] = $testId;
            $data['student_id'] = $studentId;
            $ok = $this->db->insert('db_lms_test_submissions', $data);
            $subId = (int) $this->db->insertId;
        }
        if (!$ok) {
            $this->addError('system', 'Không thể ghi nhận bài nộp. Vui lòng thử lại.');
            return false;
        }

        $after = $this->db->safeFetchOne(
            'select * from db_lms_test_submissions where id = ? limit 1',
            array($subId)
        );
        $this->audit('submit_test', 'test_submissions', $subId, $before, $after, 'student');

        try {
            $classTeacher = $this->db->safeFetchOne(
                'select c.teacher_id, c.name as class_name, c.class_code, s.full_name as student_name'
                . ' from db_lms_classes c cross join db_lms_students s'
                . ' where c.id = ? and s.user_id = ? limit 1',
                array((int) $test['class_id'], $studentId)
            );
            if (!empty($classTeacher) && !empty($classTeacher['teacher_id'])) {
                $teacherId = (int) $classTeacher['teacher_id'];
                $testTitle = !empty($test['title']) ? (string) $test['title'] : 'Bài kiểm tra';
                $studentName = !empty($classTeacher['student_name']) ? (string) $classTeacher['student_name'] : 'Học viên';
                $className = !empty($classTeacher['class_name']) ? (string) $classTeacher['class_name'] : '';
                $this->notif->notify(
                    $teacherId,
                    'test_submitted',
                    'Học viên đã nộp bài test',
                    'Học viên ' . $studentName . ' (' . $className . ') đã nộp ' . $testTitle . '. Vui lòng chấm bài.',
                    function_exists('lms_url_to') ? lms_url_to('teacher', 'lms-hoc-vien-cua-toi') : 'lms/teacher/lms-hoc-vien-cua-toi'
                );
            }
        } catch (\Throwable $e) {
            error_log('[LMS notif submitTest] ' . $e->getMessage());
        }

        return true;
    }

    /**
     * Nhãn & badge class cho trạng thái nộp bài (SSOT từ \LmsEnum).
     *
     * @param string $type 'hw' | 'test'
     * @param string $status
     * @return array array(label, badge class)
     */
    public function submissionLabel($type, $status)
    {
        $group = $type === 'test' ? 'test_submission_statuses' : 'hw_submission_statuses';
        $def = \LmsEnum::definition($group, $status);
        if ($def === null) {
            return array('Không xác định', 'lms-badge-secondary');
        }
        return array($def['label'], $def['badge']);
    }

    /**
     * Lấy metadata định nghĩa trạng thái nộp bài SSOT từ \LmsEnum::definition().
     *
     * @param string $type 'hw' | 'test'
     * @param string $status
     * @return array|null
     */
    public function submissionDefinition($type, $status)
    {
        $group = $type === 'test' ? 'test_submission_statuses' : 'hw_submission_statuses';
        return \LmsEnum::definition($group, $status);
    }

    /**
     * Chuẩn bị deadline + trạng thái hiển thị cho danh sách buổi học (BASE-ARCH-02).
     *
     * @param array $sessions
     * @return void
     */
    public function prepareSessionsForView(array &$sessions)
    {
        $today = date('Y-m-d');
        foreach ($sessions as $i => $s) {
            $future = strcmp((string) $s['session_date'], $today) > 0;
            $deadline = $this->hwDeadline($s);
            $cd = $this->deadlineCountdown($deadline);

            $sessions[$i]['is_future'] = $future;
            $sessions[$i]['is_open'] = !$future;
            $sessions[$i]['deadline'] = $deadline;
            $sessions[$i]['deadline_label'] = $deadline !== null
                ? date('H:i d/m/Y', strtotime($deadline))
                : '';
            $sessions[$i]['deadline_text'] = $cd['text'];
            $sessions[$i]['deadline_overdue'] = $cd['overdue'];
            $hwStatus = isset($s['hw_submission_status']) ? (string) $s['hw_submission_status'] : 'not_submitted';
            $sessions[$i]['hw_label'] = $this->submissionLabel('hw', $hwStatus);
            $sessions[$i]['graded'] = !empty($s['hw_graded_at']);
        }
    }
}
