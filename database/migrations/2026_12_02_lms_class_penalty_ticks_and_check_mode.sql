-- Migration: BTVN-07 & BTVN-08 — Số tick vi phạm theo từng lớp & chế độ hạn chấm BTVN (00:00 trước buổi tiếp theo / X giờ sau khi HS nộp)
-- Ngày: 2026-12-02

ALTER TABLE `db_lms_classes`
    ADD COLUMN `hw_deadline_ticks` TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `hw_deadline_time`,
    ADD COLUMN `hw_check_mode`     VARCHAR(30)      NOT NULL DEFAULT 'hours_after_submit' AFTER `hw_check_hours`,
    ADD COLUMN `hw_check_time`     TIME             NULL     DEFAULT '00:00:00' AFTER `hw_check_mode`,
    ADD COLUMN `hw_check_ticks`    TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `hw_check_time`,
    ADD COLUMN `test_grace_ticks`  TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `test_grace_hours`;

ALTER TABLE `db_lms_course_cycles`
    ADD COLUMN `hw_deadline_ticks` TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `hw_deadline_time`,
    ADD COLUMN `hw_check_mode`     VARCHAR(30)      NOT NULL DEFAULT 'hours_after_submit' AFTER `hw_check_hours`,
    ADD COLUMN `hw_check_time`     TIME             NULL     DEFAULT '00:00:00' AFTER `hw_check_mode`,
    ADD COLUMN `hw_check_ticks`    TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `hw_check_time`,
    ADD COLUMN `test_grace_ticks`  TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `test_grace_hours`;

-- Chuyển toàn bộ các lớp 1-1 (và chu kỳ tương ứng) hiện có sang chế độ 00:00 trước buổi tiếp theo
UPDATE `db_lms_classes`
   SET `hw_check_mode` = 'before_next_session',
       `hw_check_time` = '00:00:00'
 WHERE `class_type` = 'one_on_one' AND `deleted_at` IS NULL;

UPDATE `db_lms_course_cycles` cc
  JOIN `db_lms_classes` c ON c.id = cc.class_id
   SET cc.`hw_check_mode` = 'before_next_session',
       cc.`hw_check_time` = '00:00:00'
 WHERE c.`class_type` = 'one_on_one' AND c.`deleted_at` IS NULL;
