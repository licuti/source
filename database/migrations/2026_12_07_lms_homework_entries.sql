-- Migration: BTVN-09 (Phase 3 Backend) — Luồng nộp bài sửa & nhận xét BTVN nhiều đợt dạng Thread
-- Ngày: 2026-12-07
-- Lưu ý: BTVN không có điểm số (chỉ gồm nội dung text và danh sách tệp đính kèm).

CREATE TABLE IF NOT EXISTS `db_lms_homework_entries` (
    `id`                 BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `session_student_id` BIGINT(20) UNSIGNED NOT NULL,
    `session_id`         BIGINT(20) UNSIGNED NOT NULL,
    `student_id`         BIGINT(20) UNSIGNED NOT NULL,
    `author_user_id`     BIGINT(20) UNSIGNED NOT NULL,
    `author_role`        ENUM('student', 'teacher', 'admin') NOT NULL,
    `entry_type`         ENUM('submission', 'feedback') NOT NULL,
    `round_no`           SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `content`            TEXT COLLATE utf8mb4_unicode_ci NULL,
    `files`              LONGTEXT COLLATE utf8mb4_unicode_ci NULL,
    `created_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`         DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_hw_entries_ss_created` (`session_student_id`, `created_at`, `id`),
    KEY `idx_hw_entries_session_student` (`session_id`, `student_id`, `created_at`),
    KEY `idx_hw_entries_author` (`author_user_id`, `author_role`),
    CONSTRAINT `fk_hw_entries_session_student`
        FOREIGN KEY (`session_student_id`) REFERENCES `db_lms_session_students` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_hw_entries_session`
        FOREIGN KEY (`session_id`) REFERENCES `db_lms_sessions` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_hw_entries_student`
        FOREIGN KEY (`student_id`) REFERENCES `db_lms_users` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_hw_entries_author`
        FOREIGN KEY (`author_user_id`) REFERENCES `db_lms_users` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Backfill lượt nộp đầu tiên (submission, round_no = 1) từ db_lms_session_students hiện có
INSERT INTO `db_lms_homework_entries`
    (`session_student_id`, `session_id`, `student_id`, `author_user_id`, `author_role`, `entry_type`, `round_no`, `content`, `files`, `created_at`)
SELECT
    ss.id,
    ss.session_id,
    ss.student_id,
    ss.student_id,
    'student',
    'submission',
    1,
    NULL,
    ss.hw_submission_files,
    ss.hw_submitted_at
FROM `db_lms_session_students` ss
WHERE ss.hw_submitted_at IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM `db_lms_homework_entries` he
      WHERE he.session_student_id = ss.id AND he.entry_type = 'submission' AND he.round_no = 1
  );

-- Backfill lượt nhận xét đầu tiên (feedback, round_no = 1) từ db_lms_session_students hiện có
INSERT INTO `db_lms_homework_entries`
    (`session_student_id`, `session_id`, `student_id`, `author_user_id`, `author_role`, `entry_type`, `round_no`, `content`, `files`, `created_at`)
SELECT
    ss.id,
    ss.session_id,
    ss.student_id,
    COALESCE(s.teacher_id, c.teacher_id),
    'teacher',
    'feedback',
    1,
    ss.teacher_feedback_text,
    ss.teacher_feedback_files,
    ss.hw_graded_at
FROM `db_lms_session_students` ss
JOIN `db_lms_sessions` s ON s.id = ss.session_id
LEFT JOIN `db_lms_classes` c ON c.id = s.class_id
WHERE ss.hw_graded_at IS NOT NULL
  AND COALESCE(s.teacher_id, c.teacher_id) IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM `db_lms_homework_entries` he
      WHERE he.session_student_id = ss.id AND he.entry_type = 'feedback' AND he.round_no = 1
  );
