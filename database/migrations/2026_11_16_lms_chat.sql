-- ---------------------------------------------------------------------------
-- Migration: 2026_11_16_lms_chat.sql
-- Hệ thống Chat nội bộ (#lms-chat-fab) cho 3 portal: admin, teacher, student.
--
-- Bảng:
--   1. db_lms_chat_rooms        — Phòng hội thoại (direct GV-HV | support User-Ban Giáo vụ)
--   2. db_lms_chat_participants — Thành viên phòng + con trỏ last_read_message_id
--   3. db_lms_chat_messages     — Tin nhắn (text / image / file) + client_msg_id chống trùng
-- Module ẩn:
--   - lms-chat (hien_thi = 0) cho cả 3 portal (admin, teacher, student)
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

-- 1. db_lms_chat_rooms ------------------------------------------------------
CREATE TABLE IF NOT EXISTS `db_lms_chat_rooms` (
    `id`                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `room_type`             VARCHAR(30)  NOT NULL DEFAULT 'direct'
                            COMMENT 'direct | support',
    `room_key`              VARCHAR(64)  NOT NULL
                            COMMENT 'direct:{min}:{max} | support:{user_id} (chống trùng phòng)',
    `class_id`              BIGINT UNSIGNED NULL
                            COMMENT 'lớp gần nhất làm ngữ cảnh (direct)',
    `last_message_id`       BIGINT UNSIGNED NULL,
    `last_message_at`       DATETIME        NULL,
    `staff_last_read_id`    BIGINT UNSIGNED NULL
                            COMMENT 'con trỏ đã đọc chung của Ban Giáo vụ (chỉ support)',
    `created_at`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_chat_room_key` (`room_key`),
    KEY `idx_chat_room_last` (`last_message_at`),
    KEY `idx_chat_room_class` (`class_id`),
    CONSTRAINT `fk_chat_room_class` FOREIGN KEY (`class_id`)
        REFERENCES `db_lms_classes` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. db_lms_chat_participants -----------------------------------------------
CREATE TABLE IF NOT EXISTS `db_lms_chat_participants` (
    `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `room_id`              BIGINT UNSIGNED NOT NULL,
    `user_id`              BIGINT UNSIGNED NOT NULL,
    `last_read_message_id` BIGINT UNSIGNED NULL,
    `last_read_at`         DATETIME        NULL,
    `created_at`           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_chat_room_user` (`room_id`, `user_id`),
    KEY `idx_chat_part_user` (`user_id`, `last_read_message_id`),
    CONSTRAINT `fk_chat_part_room` FOREIGN KEY (`room_id`)
        REFERENCES `db_lms_chat_rooms` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_chat_part_user` FOREIGN KEY (`user_id`)
        REFERENCES `db_lms_users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. db_lms_chat_messages ---------------------------------------------------
CREATE TABLE IF NOT EXISTS `db_lms_chat_messages` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `room_id`       BIGINT UNSIGNED NOT NULL,
    `sender_id`     BIGINT UNSIGNED NOT NULL,
    `client_msg_id` VARCHAR(64)     NOT NULL
                    COMMENT 'UUID/idempotency key do client sinh: chống gửi trùng khi retry',
    `message_type`  VARCHAR(30)     NOT NULL DEFAULT 'text'
                    COMMENT 'text | image | file',
    `body`          TEXT            NULL,
    `attachments`   TEXT            NULL
                    COMMENT 'JSON [{name,path,mime,size}]',
    `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `deleted_at`    DATETIME        NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_chat_client_msg` (`sender_id`, `client_msg_id`),
    KEY `idx_chat_msg_room_id` (`room_id`, `id`),
    KEY `idx_chat_msg_sender` (`sender_id`, `created_at`),
    CONSTRAINT `fk_chat_msg_room` FOREIGN KEY (`room_id`)
        REFERENCES `db_lms_chat_rooms` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_chat_msg_sender` FOREIGN KEY (`sender_id`)
        REFERENCES `db_lms_users` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Đăng ký module ẩn lms-chat cho 3 portal --------------------------------
INSERT INTO `db_lms_modules` (`parent`, `name`, `alias`, `portal`, `icon`, `so_thu_tu`, `hien_thi`)
SELECT 0, 'Trò chuyện', 'lms-chat', 'admin', 'fa-solid fa-comments', 99, 0
WHERE NOT EXISTS (
    SELECT 1 FROM `db_lms_modules` WHERE `alias` = 'lms-chat' AND `portal` = 'admin'
);

INSERT INTO `db_lms_modules` (`parent`, `name`, `alias`, `portal`, `icon`, `so_thu_tu`, `hien_thi`)
SELECT 0, 'Trò chuyện', 'lms-chat', 'teacher', 'fa-solid fa-comments', 99, 0
WHERE NOT EXISTS (
    SELECT 1 FROM `db_lms_modules` WHERE `alias` = 'lms-chat' AND `portal` = 'teacher'
);

INSERT INTO `db_lms_modules` (`parent`, `name`, `alias`, `portal`, `icon`, `so_thu_tu`, `hien_thi`)
SELECT 0, 'Trò chuyện', 'lms-chat', 'student', 'fa-solid fa-comments', 99, 0
WHERE NOT EXISTS (
    SELECT 1 FROM `db_lms_modules` WHERE `alias` = 'lms-chat' AND `portal` = 'student'
);

-- 5. Cấp quyền cho 3 role trên module ẩn lms-chat ---------------------------
INSERT INTO `db_lms_role_permissions` (`id_module`, `role`, `can_view`, `can_edit`, `can_delete`)
SELECT m.id, m.portal, 1, 1, 0
FROM `db_lms_modules` m
WHERE m.alias = 'lms-chat'
  AND NOT EXISTS (
      SELECT 1 FROM `db_lms_role_permissions` p
      WHERE p.id_module = m.id AND p.role = m.portal
  );
