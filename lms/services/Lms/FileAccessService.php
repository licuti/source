<?php
/**
 * FileAccessService — Kiểm tra quyền truy cập tệp upload riêng tư (SEC-06).
 *
 * Đảm bảo:
 *  - Tệp công khai (avatars, images): mọi người đều truy cập được.
 *  - Tệp riêng tư (hw, feedback, test, test-graded, lesson, library, chat):
 *    - Khách chưa đăng nhập: chặn 100%.
 *    - Admin: toàn quyền.
 *    - Giáo viên: chỉ tải tệp bài giảng, tài liệu, lớp/buổi/test mình phụ trách hoặc chấm.
 *    - Học viên: chỉ tải đề bài lớp mình học, bài nộp của chính mình, và feedback dành cho mình.
 *
 * PHP 7.3 compatible.
 */

namespace Lms;

class FileAccessService extends LmsService
{
    /**
     * Danh sách thư mục tệp riêng tư cần bảo vệ quyền truy cập.
     */
    const PRIVATE_DIRS = array('hw', 'feedback', 'test', 'test-graded', 'lesson', 'library', 'chat');

    /**
     * Kiểm tra đường dẫn có thuộc thư mục riêng tư không.
     *
     * @param string $relativePath
     * @return bool
     */
    public static function isPrivatePath($relativePath)
    {
        $clean = preg_replace('#^(public/)?uploads/#i', '', ltrim((string) $relativePath, '/'));
        $parts = explode('/', $clean);
        $topDir = strtolower($parts[0]);
        return in_array($topDir, self::PRIVATE_DIRS, true);
    }

    /**
     * Chuẩn hóa relative path dưới uploads/ (bỏ leading slash, 'public/uploads/', 'uploads/').
     *
     * @param string $path
     * @return string
     */
    protected function normalizeRelativePath($path)
    {
        $clean = str_replace('\\', '/', trim((string) $path));
        $clean = ltrim($clean, '/');
        $clean = preg_replace('#^(public/)?uploads/#i', '', $clean);
        return ltrim($clean, '/');
    }

    /**
     * Kiểm tra chính xác (exact match) xem một giá trị cột (scalar path hoặc JSON array)
     * có chứa đúng relativePath được yêu cầu hay không (tuyệt đối không match substring).
     *
     * @param mixed  $columnValue
     * @param string $targetPath
     * @return bool
     */
    protected function columnContainsExactPath($columnValue, $targetPath)
    {
        $target = $this->normalizeRelativePath($targetPath);
        if ($target === '' || $columnValue === null || $columnValue === '') {
            return false;
        }
        if (is_string($columnValue)) {
            $trimmed = trim($columnValue);
            if ($trimmed === '') {
                return false;
            }
            if ($this->normalizeRelativePath($trimmed) === $target) {
                return true;
            }
            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $this->arrayContainsExactPath($decoded, $target);
            }
            return false;
        }
        if (is_array($columnValue)) {
            return $this->arrayContainsExactPath($columnValue, $target);
        }
        return false;
    }

    /**
     * Kiểm tra đệ quy mảng JSON xem có phần tử path nào khớp chính xác với target không.
     *
     * @param array  $items
     * @param string $target
     * @return bool
     */
    protected function arrayContainsExactPath(array $items, $target)
    {
        foreach ($items as $item) {
            if (is_string($item)) {
                if ($this->normalizeRelativePath($item) === $target) {
                    return true;
                }
            } elseif (is_array($item)) {
                foreach (array('path', 'url', 'file_url', 'file_path', 'src') as $k) {
                    if (isset($item[$k]) && is_string($item[$k]) && $this->normalizeRelativePath($item[$k]) === $target) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Kiểm tra danh sách rows từ DB có row nào chứa chính xác targetPath ở các cột chỉ định không.
     *
     * @param array  $rows
     * @param array  $columns
     * @param string $targetPath
     * @return bool
     */
    protected function rowsContainExactPath(array $rows, array $columns, $targetPath)
    {
        foreach ($rows as $row) {
            foreach ($columns as $col) {
                if (isset($row[$col]) && $this->columnContainsExactPath($row[$col], $targetPath)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Lấy các LIKE pattern an toàn để lọc sơ bộ ứng viên từ DB trước khi kiểm tra exact match.
     *
     * @param string $path
     * @return array
     */
    protected function getFilePatterns($path)
    {
        $clean = $this->normalizeRelativePath($path);
        if ($clean === '' || strlen($clean) < 3) {
            return array();
        }
        // SEC-06: Escape wildcard characters '%' và '_' để tránh match nhầm ký tự bất kỳ
        $escapedWildcards = str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $clean);
        $escapedSlash = str_replace('/', '\\\\/', $escapedWildcards);
        if ($escapedSlash !== $escapedWildcards) {
            return array('%' . $escapedWildcards . '%', '%' . $escapedSlash . '%');
        }
        return array('%' . $escapedWildcards . '%');
    }

    /**
     * Backward-compatible alias cho single pattern.
     *
     * @param string $path
     * @return string|null
     */
    protected function getFilePattern($path)
    {
        $patterns = $this->getFilePatterns($path);
        return !empty($patterns) ? $patterns[0] : null;
    }

    /**
     * Kiểm tra người dùng hiện tại có quyền truy cập tệp upload hay không.
     *
     * @param array|null $user
     * @param string     $relativePath relative path dưới uploads/ (VD: 'hw/202611/abc.pdf')
     * @return bool
     */
    public function canUserAccessFile($user, $relativePath)
    {
        $relativePath = trim((string) $relativePath);
        $relativePath = preg_replace('#^(public/)?uploads/#i', '', ltrim($relativePath, '/'));

        if ($relativePath === '' || strpos($relativePath, '..') !== false || strpos($relativePath, "\0") !== false) {
            return false;
        }

        // 1. Tệp công khai (avatars, system images)
        if (!self::isPrivatePath($relativePath)) {
            return true;
        }

        // 2. Phải đăng nhập
        if (!is_array($user) || empty($user['id']) || empty($user['role'])) {
            return false;
        }

        $role   = (string) $user['role'];
        $userId = (int) $user['id'];

        // 3. Admin có toàn quyền truy cập tất cả tệp
        if ($role === 'admin') {
            return true;
        }

        // 4. Phân loại theo thư mục
        $parts = explode('/', $relativePath);
        $topDir = strtolower($parts[0]);

        if ($role === 'teacher') {
            return $this->canTeacherAccess($userId, $topDir, $relativePath);
        }

        if ($role === 'student') {
            return $this->canStudentAccess($userId, $topDir, $relativePath);
        }

        return false;
    }

    /**
     * Quyền của giáo viên
     *
     * @param int    $teacherId
     * @param string $topDir
     * @param string $relativePath
     * @return bool
     */
    protected function canTeacherAccess($teacherId, $topDir, $relativePath)
    {
        $patterns = $this->getFilePatterns($relativePath);
        if (empty($patterns)) {
            return false;
        }
        $p1 = $patterns[0];
        $p2 = isset($patterns[1]) ? $patterns[1] : $p1;

        // SEC-06: Bài học (lesson): Chỉ cho phép GV phụ trách lớp / buổi học hoặc bài test có gắn lesson file
        if ($topDir === 'lesson') {
            $sessions = $this->db->safeFetch(
                'SELECT s.id, s.hw_attached_files, s.lesson_summary FROM db_lms_sessions s
                 LEFT JOIN db_lms_classes c ON c.id = s.class_id
                 LEFT JOIN db_lms_course_cycles cc ON cc.id = s.cycle_id
                 WHERE (s.teacher_id = ? OR c.teacher_id = ? OR cc.teacher_id = ?)
                   AND (s.hw_attached_files LIKE ? OR s.hw_attached_files LIKE ?
                        OR s.lesson_summary LIKE ? OR s.lesson_summary LIKE ?)',
                array($teacherId, $teacherId, $teacherId, $p1, $p2, $p1, $p2)
            );
            if ($this->rowsContainExactPath($sessions, array('hw_attached_files', 'lesson_summary'), $relativePath)) {
                return true;
            }

            $tests = $this->db->safeFetch(
                'SELECT t.id, t.lesson_summary_url, t.test_file_url FROM db_lms_tests t
                 LEFT JOIN db_lms_classes c ON c.id = t.class_id
                 LEFT JOIN db_lms_course_cycles cc ON cc.id = t.cycle_id
                 WHERE (t.created_by = ? OR c.teacher_id = ? OR cc.teacher_id = ?)
                   AND (t.lesson_summary_url LIKE ? OR t.lesson_summary_url LIKE ?
                        OR t.test_file_url LIKE ? OR t.test_file_url LIKE ?)',
                array($teacherId, $teacherId, $teacherId, $p1, $p2, $p1, $p2)
            );
            if ($this->rowsContainExactPath($tests, array('lesson_summary_url', 'test_file_url'), $relativePath)) {
                return true;
            }
            return false;
        }

        // Thư viện tài liệu
        if ($topDir === 'library') {
            $libSvc = new LibraryService($this->db);
            $rows = $this->db->safeFetch(
                'SELECT id, file_url FROM db_lms_library_files WHERE file_url LIKE ? OR file_url LIKE ?',
                array($p1, $p2)
            );
            foreach ($rows as $row) {
                if ($this->columnContainsExactPath(isset($row['file_url']) ? $row['file_url'] : '', $relativePath)) {
                    if ($libSvc->canTeacherDownloadFile((int) $row['id'], $teacherId)) {
                        return true;
                    }
                }
            }
            return false;
        }

        // Chat
        if ($topDir === 'chat') {
            $chatSvc = new ChatService($this->db);
            $rows = $this->db->safeFetch(
                'SELECT room_id, attachments FROM db_lms_chat_messages WHERE (attachments LIKE ? OR attachments LIKE ?) AND deleted_at IS NULL',
                array($p1, $p2)
            );
            foreach ($rows as $row) {
                if ($this->columnContainsExactPath(isset($row['attachments']) ? $row['attachments'] : '', $relativePath)) {
                    if ($chatSvc->getAccessibleRoom((int) $row['room_id'], $teacherId) !== null) {
                        return true;
                    }
                }
            }
            return false;
        }

        // SEC-06 / REMAIN-SEC-02: Topic test/minitest files: Chỉ cho phép GV được phân công phụ trách lớp/chu kỳ đang hoạt động của topic
        if ($topDir === 'test') {
            $topics = $this->db->safeFetch(
                'SELECT t.id, t.test_file_url, t.minitest_file_url FROM db_lms_topics t
                 WHERE (t.test_file_url LIKE ? OR t.test_file_url LIKE ? OR t.minitest_file_url LIKE ? OR t.minitest_file_url LIKE ?)
                   AND (
                       EXISTS (
                           SELECT 1 FROM db_lms_classes c
                           JOIN db_lms_class_topics ct ON ct.class_id = c.id
                           WHERE ct.topic_id = t.id AND c.teacher_id = ? AND c.deleted_at IS NULL
                       )
                       OR EXISTS (
                           SELECT 1 FROM db_lms_course_cycles cc
                           JOIN db_lms_cycle_topics cyt ON cyt.cycle_id = cc.id
                           WHERE cyt.topic_id = t.id AND cc.teacher_id = ? AND cc.status = ?
                       )
                   )',
                array($p1, $p2, $p1, $p2, $teacherId, $teacherId, 'active')
            );
            if ($this->rowsContainExactPath($topics, array('test_file_url', 'minitest_file_url'), $relativePath)) {
                return true;
            }
        }

        // BTVN & Feedback (hw, feedback)
        if ($topDir === 'hw' || $topDir === 'feedback') {
            $sessions = $this->db->safeFetch(
                'SELECT s.id, s.hw_attached_files FROM db_lms_sessions s
                 LEFT JOIN db_lms_classes c ON c.id = s.class_id
                 WHERE (s.teacher_id = ? OR c.teacher_id = ?)
                   AND (s.hw_attached_files LIKE ? OR s.hw_attached_files LIKE ?)',
                array($teacherId, $teacherId, $p1, $p2)
            );
            if ($this->rowsContainExactPath($sessions, array('hw_attached_files'), $relativePath)) {
                return true;
            }

            $subs = $this->db->safeFetch(
                'SELECT ss.id, ss.hw_submission_files, ss.teacher_feedback_files
                 FROM db_lms_session_students ss
                 JOIN db_lms_sessions s ON s.id = ss.session_id
                 LEFT JOIN db_lms_classes c ON c.id = s.class_id
                 WHERE (s.teacher_id = ? OR c.teacher_id = ?)
                   AND (ss.hw_submission_files LIKE ? OR ss.hw_submission_files LIKE ?
                        OR ss.teacher_feedback_files LIKE ? OR ss.teacher_feedback_files LIKE ?)',
                array($teacherId, $teacherId, $p1, $p2, $p1, $p2)
            );
            if ($this->rowsContainExactPath($subs, array('hw_submission_files', 'teacher_feedback_files'), $relativePath)) {
                return true;
            }

            // BTVN-09 (Phase 3): Tệp đính kèm nằm trong lịch sử luồng bài nộp/chấm nhiều đợt
            $entries = $this->db->safeFetch(
                'SELECT he.id, he.files
                 FROM db_lms_homework_entries he
                 JOIN db_lms_sessions s ON s.id = he.session_id
                 LEFT JOIN db_lms_classes c ON c.id = s.class_id
                 WHERE (s.teacher_id = ? OR c.teacher_id = ?)
                   AND (he.files LIKE ? OR he.files LIKE ?)',
                array($teacherId, $teacherId, $p1, $p2)
            );
            if ($this->rowsContainExactPath($entries, array('files'), $relativePath)) {
                return true;
            }
        }

        // Bài test & chấm test (test, test-graded)
        if ($topDir === 'test' || $topDir === 'test-graded') {
            $tests = $this->db->safeFetch(
                'SELECT t.id, t.test_file_url FROM db_lms_tests t
                 LEFT JOIN db_lms_classes c ON c.id = t.class_id
                 LEFT JOIN db_lms_course_cycles cc ON cc.id = t.cycle_id
                 WHERE (t.created_by = ? OR c.teacher_id = ? OR cc.teacher_id = ?)
                   AND (t.test_file_url LIKE ? OR t.test_file_url LIKE ?)',
                array($teacherId, $teacherId, $teacherId, $p1, $p2)
            );
            if ($this->rowsContainExactPath($tests, array('test_file_url'), $relativePath)) {
                return true;
            }

            $testSubs = $this->db->safeFetch(
                'SELECT ts.id, ts.submission_files, ts.teacher_feedback_files
                 FROM db_lms_test_submissions ts
                 JOIN db_lms_tests t ON t.id = ts.test_id
                 LEFT JOIN db_lms_classes c ON c.id = t.class_id
                 LEFT JOIN db_lms_course_cycles cc ON cc.id = t.cycle_id
                 WHERE (t.created_by = ? OR c.teacher_id = ? OR cc.teacher_id = ?)
                   AND (ts.submission_files LIKE ? OR ts.submission_files LIKE ?
                        OR ts.teacher_feedback_files LIKE ? OR ts.teacher_feedback_files LIKE ?)',
                array($teacherId, $teacherId, $teacherId, $p1, $p2, $p1, $p2)
            );
            if ($this->rowsContainExactPath($testSubs, array('submission_files', 'teacher_feedback_files'), $relativePath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Quyền của học sinh
     *
     * @param int    $studentId
     * @param string $topDir
     * @param string $relativePath
     * @return bool
     */
    protected function canStudentAccess($studentId, $topDir, $relativePath)
    {
        $patterns = $this->getFilePatterns($relativePath);
        if (empty($patterns)) {
            return false;
        }
        $p1 = $patterns[0];
        $p2 = isset($patterns[1]) ? $patterns[1] : $p1;

        // Chat
        if ($topDir === 'chat') {
            $chatSvc = new ChatService($this->db);
            $rows = $this->db->safeFetch(
                'SELECT room_id, attachments FROM db_lms_chat_messages WHERE (attachments LIKE ? OR attachments LIKE ?) AND deleted_at IS NULL',
                array($p1, $p2)
            );
            foreach ($rows as $row) {
                if ($this->columnContainsExactPath(isset($row['attachments']) ? $row['attachments'] : '', $relativePath)) {
                    if ($chatSvc->getAccessibleRoom((int) $row['room_id'], $studentId) !== null) {
                        return true;
                    }
                }
            }
            return false;
        }

        // BTVN & Feedback (hw, feedback)
        if ($topDir === 'hw' || $topDir === 'feedback') {
            // 1. File bài nộp của chính học sinh hoặc nhận xét của GV cho học sinh đó
            $ssRows = $this->db->safeFetch(
                'SELECT id, hw_submission_files, teacher_feedback_files FROM db_lms_session_students
                 WHERE student_id = ?
                   AND (hw_submission_files LIKE ? OR hw_submission_files LIKE ?
                        OR teacher_feedback_files LIKE ? OR teacher_feedback_files LIKE ?)',
                array($studentId, $p1, $p2, $p1, $p2)
            );
            if ($this->rowsContainExactPath($ssRows, array('hw_submission_files', 'teacher_feedback_files'), $relativePath)) {
                return true;
            }

            // 1b. BTVN-09 (Phase 3): Tệp bài nộp / nhận xét nhiều đợt thuộc chính học sinh đó
            $entryRows = $this->db->safeFetch(
                'SELECT id, files FROM db_lms_homework_entries
                 WHERE student_id = ?
                   AND (files LIKE ? OR files LIKE ?)',
                array($studentId, $p1, $p2)
            );
            if ($this->rowsContainExactPath($entryRows, array('files'), $relativePath)) {
                return true;
            }

            // 2. File BTVN đính kèm của buổi học thuộc lớp/cycle học sinh tham gia
            $sessHwRows = $this->db->safeFetch(
                'SELECT s.id, s.hw_attached_files FROM db_lms_sessions s
                 WHERE (s.hw_attached_files LIKE ? OR s.hw_attached_files LIKE ?)
                   AND (
                       EXISTS (SELECT 1 FROM db_lms_session_students ss WHERE ss.session_id = s.id AND ss.student_id = ?)
                       OR EXISTS (
                           SELECT 1 FROM db_lms_cycle_students cs
                           LEFT JOIN db_lms_course_cycles cc ON cc.id = cs.cycle_id
                           WHERE (cs.cycle_id = s.cycle_id OR cc.class_id = s.class_id)
                             AND cs.student_id = ?
                             AND cs.status = "active"
                       )
                   )',
                array($p1, $p2, $studentId, $studentId)
            );
            if ($this->rowsContainExactPath($sessHwRows, array('hw_attached_files'), $relativePath)) {
                return true;
            }
        }

        // Bài test & chấm test (test, test-graded)
        if ($topDir === 'test' || $topDir === 'test-graded') {
            // 1. File nộp bài test của học sinh hoặc bài chấm trả về cho học sinh đó
            $subRows = $this->db->safeFetch(
                'SELECT id, submission_files, teacher_feedback_files FROM db_lms_test_submissions
                 WHERE student_id = ?
                   AND (submission_files LIKE ? OR submission_files LIKE ?
                        OR teacher_feedback_files LIKE ? OR teacher_feedback_files LIKE ?)',
                array($studentId, $p1, $p2, $p1, $p2)
            );
            if ($this->rowsContainExactPath($subRows, array('submission_files', 'teacher_feedback_files'), $relativePath)) {
                return true;
            }

            // 2. File đề bài test của lớp/cycle mà học sinh đang học
            $testFiles = $this->db->safeFetch(
                'SELECT t.id, t.test_file_url FROM db_lms_tests t
                 WHERE (t.test_file_url LIKE ? OR t.test_file_url LIKE ?)
                   AND EXISTS (
                       SELECT 1 FROM db_lms_cycle_students cs
                       LEFT JOIN db_lms_course_cycles cc ON cc.id = cs.cycle_id
                       WHERE (cs.cycle_id = t.cycle_id OR cc.class_id = t.class_id)
                         AND cs.student_id = ?
                         AND cs.status = "active"
                   )',
                array($p1, $p2, $studentId)
            );
            if ($this->rowsContainExactPath($testFiles, array('test_file_url'), $relativePath)) {
                return true;
            }

            // 3. File đề topic test nếu lớp học của HS có topic này
            $topicTests = $this->db->safeFetch(
                'SELECT top.id, top.test_file_url, top.minitest_file_url FROM db_lms_topics top
                 JOIN db_lms_class_topics ct ON ct.topic_id = top.id
                 JOIN db_lms_course_cycles cc ON cc.class_id = ct.class_id
                 JOIN db_lms_cycle_students cs ON cs.cycle_id = cc.id
                 WHERE (top.test_file_url LIKE ? OR top.test_file_url LIKE ?
                        OR top.minitest_file_url LIKE ? OR top.minitest_file_url LIKE ?)
                   AND cs.student_id = ?
                   AND cs.status = "active"',
                array($p1, $p2, $p1, $p2, $studentId)
            );
            if ($this->rowsContainExactPath($topicTests, array('test_file_url', 'minitest_file_url'), $relativePath)) {
                return true;
            }
        }

        // Bài học (lesson)
        if ($topDir === 'lesson') {
            $sessRows = $this->db->safeFetch(
                'SELECT s.id, s.hw_attached_files, s.lesson_summary FROM db_lms_sessions s
                 WHERE (s.hw_attached_files LIKE ? OR s.hw_attached_files LIKE ?
                        OR s.lesson_summary LIKE ? OR s.lesson_summary LIKE ?)
                   AND (
                       EXISTS (SELECT 1 FROM db_lms_session_students ss WHERE ss.session_id = s.id AND ss.student_id = ?)
                       OR EXISTS (
                           SELECT 1 FROM db_lms_cycle_students cs
                           LEFT JOIN db_lms_course_cycles cc ON cc.id = cs.cycle_id
                           WHERE (cs.cycle_id = s.cycle_id OR cc.class_id = s.class_id)
                             AND cs.student_id = ?
                             AND cs.status = "active"
                       )
                   )',
                array($p1, $p2, $p1, $p2, $studentId, $studentId)
            );
            if ($this->rowsContainExactPath($sessRows, array('hw_attached_files', 'lesson_summary'), $relativePath)) {
                return true;
            }
        }

        return false;
    }
}
