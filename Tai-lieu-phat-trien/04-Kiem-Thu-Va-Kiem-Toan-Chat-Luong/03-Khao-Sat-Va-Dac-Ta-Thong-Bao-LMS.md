# Đặc tả & Nghiệm thu hệ thống Notification LMS

- **Dự án:** LMS MasterStudy — Trung tâm Ngoại ngữ AROMA
- **Phạm vi:** Admin / Teacher / Student, service layer, cron và header notification bell.
- **Ngày cập nhật:** 2026-11-27
- **Trạng thái:** **HARDENED & VERIFIED — 23/23 active flows**
- **Luồng chưa triển khai:** `NOTIF-STU-03` — Student chưa có UI tạo Request; được ghi nhận là `N/A`, không tính vào active flows.

## 1. Kiến trúc

| Thành phần | Triển khai |
|---|---|
| Database | `db_lms_notifications`: user, type, title, message, link, read state, timestamps |
| Service | [NotificationService.php](file:///C:/laragon/www/source/lms/services/Lms/NotificationService.php): `notify`, `notifyMany`, `markRead`, `markAllRead`, `unreadCount`, `listForUser` |
| Base service | [LmsService.php](file:///C:/laragon/www/source/lms/services/Lms/LmsService.php): khởi tạo notification service an toàn, không đệ quy |
| Header | [lms_layout.php](file:///C:/laragon/www/source/lms/lib/lms_layout.php): badge, dropdown, endpoint URLs |
| AJAX/API | [lms_notif_page.php](file:///C:/laragon/www/source/lms/lib/lms_notif_page.php): list, mark one, mark all; POST có CSRF và ownership |
| Frontend | [lms-notif.js](file:///C:/laragon/www/source/lms/public/js/lms-notif.js): load, render escaped, mark read, navigation |

## 2. Ma trận active notification flows

### Admin → Teacher/Student

| Mã | Flow | Recipient | Type chính | Implementation |
|---|---|---|---|---|
| NOTIF-ADM-01 | Approve request | Teacher/Student | `request_approved` | RequestService |
| NOTIF-ADM-02 | Reject request | Teacher/Student | `request_rejected` | RequestService |
| NOTIF-ADM-03 | Admin grade homework | Student/Teacher | `homework_graded`, `homework_approved` | AdminReportService |
| NOTIF-ADM-04 | Assign/reassign class | Teacher | `class_assigned` | ClassService |
| NOTIF-ADM-05 | Enrol/transfer/remove student | Teacher/Student | `class_enrolled`, `class_student_joined/left` | EnrolmentService |
| NOTIF-ADM-06 | Approve schedule change | Active students | `schedule_changed` | RequestService |
| NOTIF-ADM-07 | Publish test | Teacher/Student | `test_published` | AdminRequestService |
| NOTIF-ADM-08 | Pay teacher | Teacher | `payment_received` | PayrollService |
| NOTIF-ADM-09 | Manual tick adjustment | Teacher | `violation_adjusted` | TickService |
| NOTIF-ADM-10 | Adjust class sessions | Teacher | `session_adjusted` | ClassService |

### Teacher → Student/Admin

| Mã | Flow | Recipient | Type chính | Implementation |
|---|---|---|---|---|
| NOTIF-TCH-01 | Assign homework | Active students | `homework_assigned` | SessionService |
| NOTIF-TCH-02 | Grade homework | Student | `homework_graded` | SessionService |
| NOTIF-TCH-03 | Grade test/minitest | Student | `test_graded` | CourseCycleService |
| NOTIF-TCH-04 | Unlock topic | Student | `topic_unlocked` | CourseCycleService |
| NOTIF-TCH-05 | Publish monthly review | Student | `monthly_review_published` | MonthlyReviewService |
| NOTIF-TCH-06 | Create request | Active admins | `request_created` | RequestService |

### Student → Teacher/Admin

| Mã | Flow | Recipient | Type chính | Implementation |
|---|---|---|---|---|
| NOTIF-STU-01 | Submit/update homework | Current teacher | `homework_submitted` | StudentCourseService |
| NOTIF-STU-02 | Submit test/minitest | Current teacher | `test_submitted` | StudentCourseService |
| NOTIF-STU-03 | Student creates request | Admin/Teacher | N/A — no Student request UI | Chưa triển khai |

### System/Cron

| Mã | Flow | Recipient | Type chính | Implementation |
|---|---|---|---|---|
| NOTIF-SYS-01 | Upcoming lesson reminder | Student | `session_reminder` | TickService |
| NOTIF-SYS-02 | Upcoming teaching reminder | Teacher | `teacher_session_reminder` | TickService |
| NOTIF-SYS-03 | Tick threshold warning | Teacher | `tick_warning` | TickService |
| NOTIF-SYS-04 | Late lesson summary tick | Teacher | `violation_tick_late_summary` | SessionService/TickService |
| NOTIF-SYS-05 | Late homework grading tick | Teacher | `violation_tick_late_grading` | TickService |

## 3. Hardening đã xác minh

### Ownership, CSRF và output

- `markRead()` giới hạn theo `notification_id + user_id` tại [NotificationService.php:121-153](file:///C:/laragon/www/source/lms/services/Lms/NotificationService.php#L121).
- `markAllRead()` chỉ update notification của user hiện tại.
- `mark_read` trả HTTP 400/404/200 đúng trạng thái tại [lms_notif_page.php:117-141](file:///C:/laragon/www/source/lms/lib/lms_notif_page.php#L117).
- POST notification endpoints kiểm tra CSRF tại [lms_notif_page.php:117-161](file:///C:/laragon/www/source/lms/lib/lms_notif_page.php#L117).
- JS escape title/message/date trước khi render tại [lms-notif.js:23-66](file:///C:/laragon/www/source/lms/public/js/lms-notif.js#L23).

### Atomicity và failure handling

- `notifyMany()` transaction-aware, rollback khi chunk fail, kiểm tra `safeExec()`, đếm bằng `affectedRows()` tại [NotificationService.php:77-111](file:///C:/laragon/www/source/lms/services/Lms/NotificationService.php#L77).
- Các notification call là non-blocking đối với nghiệp vụ chính nhưng failure được log.
- Payroll notification chỉ được gửi sau commit; rollback không gửi và retry không duplicate.
- Reminder teacher có lock session và idempotency check theo session ID tại [TickService.php:550-591](file:///C:/laragon/www/source/lms/services/Lms/TickService.php#L550).

### Notification tests

- Core service: [NotificationServiceTest.php](file:///C:/laragon/www/source/tests/Services/NotificationServiceTest.php)
  - notify/unread;
  - mark read/mark all;
  - ownership/HTTP status;
  - batch rollback khi chunk sau fail.
- Cross-portal: [CrossPortalNotificationTest.php](file:///C:/laragon/www/source/tests/Services/CrossPortalNotificationTest.php)
  - class/reassignment;
  - enrolment/transfer/remove;
  - request create/approve/reject/change schedule;
  - test publish/submit/grade/unlock;
  - homework lifecycle;
  - monthly review;
  - payroll commit/rollback/idempotency;
  - cron reminders/tick warnings;
  - non-blocking notification failure.

## 4. Kiểm thử nghiệm thu

### Full PHPUnit

**Môi trường:** PHP 8.2.33 CLI, PHPUnit 9.6.38, DB test `phuongnamv_db_lms_test`.

```text
php vendor/bin/phpunit --configuration phpunit.xml --do-not-cache-result

OK (510 tests, 2296 assertions)
Failures: 0
Errors: 0
```

### Notification-specific tests

Theo test report hiện tại:

- `NotificationServiceTest`: 7 tests, 70 assertions — PASS.
- `CrossPortalNotificationTest`: 12 tests, 124 assertions — PASS.
- `TickServiceTest`: 27 tests, 104 assertions — PASS.
- Full suite: 510 tests, 2296 assertions — PASS.

### Browser QA

Browser QA đã được ghi nhận trên `http://source.test/lms/` cho:

- Admin: badge, dropdown, API unread, mark/read-all, history page, logout.
- Teacher: dropdown, homework/test/reminder notifications, history page, logout.
- Student: unread badge, dropdown, mark-all-read, history page, logout.

**Giới hạn:** `NOTIF-STU-03` chưa có UI tạo request phía Student nên không có active E2E flow để nghiệm thu.

## 5. Kết luận

Hệ thống Notification LMS đã được harden và kiểm chứng cho **23/23 active flows**. Các điểm chính đã được xử lý:

- atomic batch notification;
- ownership-safe mark read;
- HTTP error handling;
- logging notification failures;
- payroll transaction boundary;
- test submission recipient boundary;
- cron reminder idempotency;
- cross-portal regression coverage.

**Trạng thái:** `HARDENED & VERIFIED — 23/23 ACTIVE FLOWS — 510/510 TESTS PASS`.

`NOTIF-STU-03` được ghi nhận `N/A` do Portal Student hiện chưa có chức năng tạo Request; không xem đây là lỗi của các flow đang active.
