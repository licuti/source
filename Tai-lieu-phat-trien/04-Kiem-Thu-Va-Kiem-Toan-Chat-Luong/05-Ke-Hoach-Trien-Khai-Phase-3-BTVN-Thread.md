# Kế hoạch Triển khai Phase 3 — Luồng Nộp lại Bài sửa & Chấm bài Nhiều đợt dạng Thread (`BTVN-09`)

- **Dự án:** LMS MasterStudy — Trung tâm Ngoại ngữ AROMA
- **Tài liệu liên quan:** [04-Phan-Tich-Va-Ke-Hoach-Sua-Luong-Giao-Check-BTVN.md](file:///c:/laragon/www/source/Tai-lieu-phat-trien/04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/04-Phan-Tich-Va-Ke-Hoach-Sua-Luong-Giao-Check-BTVN.md) (Phase 1 & Phase 2 đã `COMPLETE`)
- **Nguồn nghiệp vụ:** Tài liệu *"MÔ TẢ LUỒNG GIAO – CHECK BÀI TẬP VỀ NHÀ"* (trang 5–6 PDF)
- **Ngày lập:** 2026-12-02 (Hoàn tất & Nghiệm thu: 2026-12-08)
- **Trạng thái:** `[x] PHASE 3 COMPLETE (P3-01 → P3-07 ĐÃ NGHIỆM THU 100%)`
- **Phương án UI đã chốt:** **Phương án A** (Thread phẳng kiểu Email/Ticket + Accordion full-width có bộ lọc nhanh cho lớp nhóm) + **Lựa chọn 1** (Thu gọn khung `+ Thêm nhận xét bổ sung` khi đã chấm xong).
- **Ảnh dẫn chứng nghiệm thu trình duyệt:** [evidence-btvn-phase3/](file:///c:/laragon/www/source/Tai-lieu-phat-trien/04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/evidence-btvn-phase3/)
  - [01-student-thread-revision.png](file:///c:/laragon/www/source/Tai-lieu-phat-trien/04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/evidence-btvn-phase3/01-student-thread-revision.png) — Học viên nộp bài sửa Lần 2
  - [02-teacher-thread-inline-edit-and-round2.png](file:///c:/laragon/www/source/Tai-lieu-phat-trien/04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/evidence-btvn-phase3/02-teacher-thread-inline-edit-and-round2.png) — Giáo viên sửa inline Lần 1 & chấm bài sửa Lần 2 + nút `+ Thêm nhận xét bổ sung`
  - [03-teacher-group-accordion-filter.png](file:///c:/laragon/www/source/Tai-lieu-phat-trien/04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/evidence-btvn-phase3/03-teacher-group-accordion-filter.png) — Lớp nhóm: Bộ lọc nhanh & Accordion ngang full-width
  - [04-admin-thread-monitor.png](file:///c:/laragon/www/source/Tai-lieu-phat-trien/04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/evidence-btvn-phase3/04-admin-thread-monitor.png) — Admin giám sát đủ 4 lượt trao đổi & nút hỗ trợ học vụ
- **Mockup UI mẫu tham khảo:**
  - [01-student-btvn-thread.png](file:///c:/laragon/www/source/Tai-lieu-phat-trien/04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/mockups-btvn-phase3/01-student-btvn-thread.png) — Portal Học viên
  - [02-teacher-btvn-thread-edit.png](file:///c:/laragon/www/source/Tai-lieu-phat-trien/04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/mockups-btvn-phase3/02-teacher-btvn-thread-edit.png) — Portal Giáo viên (kèm chỉnh sửa inline)
  - [03-admin-group-btvn-thread.png](file:///c:/laragon/www/source/Tai-lieu-phat-trien/04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/mockups-btvn-phase3/03-admin-group-btvn-thread.png) — Portal Admin / Lớp nhóm (Accordion từng HV)

---

## 1. Mục tiêu nghiệp vụ (`BTVN-09`)

Chuyển luồng **Học viên nộp BTVN ↔ Giáo viên chấm & nhận xét** từ mô hình **1 lượt duy nhất bị khóa cứng sau khi chấm** sang mô hình **luồng trao đổi nhiều đợt theo thứ tự thời gian (Thread như Email / Tin nhắn)**:

1. **Học viên (Student):**
   - Sau khi GV chấm bài xong, khung nộp bài **vẫn mở** để HV có thể nộp lại bài sửa nhiều đợt (đợt 1, đợt 2, đợt 3...).
   - Mỗi lần nộp có thể nhập **nội dung/ghi chú văn bản** (VD: *"Con nộp bài ạ"*, *"Con nộp bài sửa ạ"*) kèm tối đa **50 tệp** (ảnh, PDF, Word, audio...).
   - Xem đầy đủ lịch sử các lượt `HV nộp bài → GV nhận xét → HV nộp bài sửa → GV chấm bài sửa` theo thứ tự thời gian tăng dần.
2. **Giáo viên (Teacher):**
   - Xem toàn bộ lịch sử các lượt nộp/chấm của học viên ngay trong buổi học (cả lớp 1-1 và lớp nhóm).
   - Luôn có khung **Chấm bài / Nhận xét** ở cuối luồng để chấm tiếp các đợt bài sửa mới của HV (nhập nhận xét và đính kèm tối đa 50 tệp; **BTVN không có chấm điểm**).
   - Có nút **Chỉnh sửa** trên các lượt nhận xét/chấm bài GV đã gửi trước đó (sửa chữ, thêm/xoá tệp đính kèm, có lưu audit log).
3. **Admin (Học vụ):**
   - Xem đầy đủ toàn bộ thread trao đổi BTVN của từng học viên trong trang chi tiết buổi học để theo dõi và hỗ trợ khi cần.
4. **Không làm gãy các nghiệp vụ đã chốt ở Phase 1 & Phase 2:**
   - **Phí dịch vụ GV (`PayrollService`):** Buổi học đã được GV chấm lần đầu (`hw_graded_at IS NOT NULL`) **không** bị treo thanh toán lương nếu HV nộp thêm bài sửa ở đợt sau.
   - **Vi phạm chất lượng (`TickService`):** Chỉ tính hạn chấm phạt (`BTVN-08`) cho **lần nộp đầu tiên** (`hw_graded_at IS NULL`); các đợt nộp bài sửa sau đó không tạo tick oan.
   - **Bảo mật tệp (`FileAccessService`):** Mọi tệp trong thread đều đi qua `lms/file.php` với kiểm tra sở hữu (đúng HV / đúng GV lớp / Admin).

---

## 2. Những gì sẽ thay đổi (Chi tiết theo từng lớp hệ thống)

### 2.1. Cơ sở dữ liệu (Migration mới + Backfill)

- **File migration đã tạo & áp dụng:** [2026_12_07_lms_homework_entries.sql](file:///c:/laragon/www/source/database/migrations/2026_12_07_lms_homework_entries.sql) (đã chạy trên cả `phuongnamv_db` — backfill 17 dòng — và `phuongnamv_db_lms_test` — backfill 2 dòng).
- **Bảng mới `db_lms_homework_entries` (không có cột `grade` vì BTVN không chấm điểm):**

| Cột | Kiểu dữ liệu | Ý nghĩa |
|---|---|---|
| `id` | `BIGINT UNSIGNED AUTO_INCREMENT PK` | Khóa chính |
| `session_student_id` | `BIGINT UNSIGNED NOT NULL` (FK → `db_lms_session_students.id`) | Liên kết bản ghi bài tập của HV trong buổi |
| `session_id` | `BIGINT UNSIGNED NOT NULL` (FK → `db_lms_sessions.id`) | Buổi học (hỗ trợ query nhanh theo buổi) |
| `student_id` | `BIGINT UNSIGNED NOT NULL` (FK → `db_lms_users.id`) | Học viên sở hữu luồng bài tập |
| `author_user_id` | `BIGINT UNSIGNED NOT NULL` (FK → `db_lms_users.id`) | Người gửi lượt này (HV / GV / Admin) |
| `author_role` | `ENUM('student','teacher','admin') NOT NULL` | Vai trò người gửi |
| `entry_type` | `ENUM('submission','feedback') NOT NULL` | Loại lượt: bài nộp (`submission`) hoặc nhận xét chấm (`feedback`) |
| `round_no` | `SMALLINT UNSIGNED NOT NULL DEFAULT 1` | Số thứ tự đợt (`1`, `2`, `3`...) |
| `content` | `TEXT NULL` | Nội dung lời nhắn HV hoặc nhận xét GV |
| `files` | `LONGTEXT NULL` | JSON danh sách đường dẫn tệp tương đối (tối đa 50 tệp/lượt) |
| `created_at` | `DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP` | Thời điểm tạo lượt |
| `updated_at` | `DATETIME NULL ON UPDATE CURRENT_TIMESTAMP` | Thời điểm chỉnh sửa gần nhất (nếu có) |

- **Index đã tạo:**
  - `idx_hw_entries_ss_created (session_student_id, created_at, id)` — truy vấn timeline cho 1 HV.
  - `idx_hw_entries_session_student (session_id, student_id, created_at)` — truy vấn theo buổi + HV & ACL file.
- **Backfill dữ liệu hiện có (chạy idempotent trong migration):**
  - Với mọi dòng `db_lms_session_students` đã có `hw_submitted_at IS NOT NULL`: tạo 1 bản ghi `entry_type = 'submission'`, `round_no = 1`, `files = hw_submission_files`, `created_at = hw_submitted_at`.
  - Với mọi dòng `db_lms_session_students` đã có `hw_graded_at IS NOT NULL`: tạo 1 bản ghi `entry_type = 'feedback'`, `round_no = 1`, `content = teacher_feedback_text`, `files = teacher_feedback_files`, `created_at = hw_graded_at`.
- **Quy ước giữ nguyên cột tổng hợp trên `db_lms_session_students` (đảm bảo tương thích ngược 100%):**
  - `hw_submitted_at`: **giữ nguyên mốc lần nộp đầu tiên** (không ghi đè khi HV nộp bài sửa đợt 2, 3) để bảo toàn `hw_submission_status` (`submitted_on_time` / `submitted_late`).
  - `hw_graded_at`: **giữ nguyên mốc lần chấm đầu tiên** (không ghi đè khi GV chấm bài sửa đợt 2, 3) để bảo toàn `is_graded_late`, `TickService`, `PayrollService`.
  - `hw_submission_files`, `teacher_feedback_text`, `teacher_feedback_files`: đồng bộ phản ánh nội dung lượt mới nhất (giúp các báo cáo cũ không bị rỗng).
  - `status`: chuyển thành `'submitted'` khi HV nộp bài sửa mới (để GV nhận biết có bài sửa chờ xem) và chuyển lại `'graded'` (hoặc `'approved'`) khi GV gửi nhận xét đợt mới.

---

### 2.2. Service Layer

1. **[StudentCourseService.php](file:///c:/laragon/www/source/lms/services/Lms/StudentCourseService.php):**
   - `submitHomework($sessionId, $studentId, $files, $replaceFiles = false, array $opts = array())`:
     - Bỏ điều kiện chặn cứng `!empty($session['hw_graded_at'])` (dòng 900–903).
     - Tiếp nhận thêm `$opts['submission_text']` (ghi chú/nội dung HV gửi kèm). Cho phép nộp khi có ít nhất **1 tệp HOẶC nội dung văn bản không rỗng** (tránh bắt buộc đính tệp nếu HV chỉ bổ sung ghi chú/link, hoặc giữ yêu cầu tùy chọn khi duyệt).
     - Trong **transaction**:
       - Nếu chưa có dòng `db_lms_session_students`: tạo mới (`hw_submitted_at = now`, tính `hw_submission_status` theo `hw_deadline`).
       - Nếu đã có dòng `db_lms_session_students`: giữ nguyên `hw_submitted_at` & `hw_submission_status` lần đầu; cập nhật `status = 'submitted'` và đồng bộ `hw_submission_files`.
       - Thêm bản ghi mới vào `db_lms_homework_entries` (`entry_type = 'submission'`, `author_role = 'student'`, `round_no` tự tăng).
     - Cleanup tệp upload qua `lms_delete_uploaded_files()` nếu DB fail/rollback.
     - Gửi thông báo chuông cho GV phân biệt *"nộp BTVN"* (đợt 1) vs *"nộp bài sửa BTVN (đợt N)"*.
   - Thêm hàm đọc thread `listHomeworkEntries($sessionId, $studentId)` (kèm tên tác giả, vai trò, tệp đã decode JSON).

2. **[SessionService.php](file:///c:/laragon/www/source/lms/services/Lms/SessionService.php):**
   - `gradeHomework($sessionStudentId, $teacherId, array $in, $files = null, $sessionId = null)`:
     - Cho phép gọi nhiều lần trên cùng `session_student_id` để tạo lượt `entry_type = 'feedback'` mới trong `db_lms_homework_entries`.
     - Chỉ tính `is_graded_late` & gán `hw_graded_at` ở **lần chấm đầu tiên** (`empty($before['hw_graded_at'])`); các đợt chấm sửa sau giữ nguyên `hw_graded_at` và `is_graded_late` ban đầu.
     - Cập nhật `db_lms_session_students` (`status = 'graded'`, `grade`, `teacher_feedback_text`, `teacher_feedback_files`) trong cùng transaction, cleanup tệp nếu lỗi.
     - Gửi thông báo chuông cho HV mỗi lần GV gửi nhận xét đợt mới.
   - **Thêm hàm `updateHomeworkEntry($entryId, $teacherId, array $in, $files = null)`:**
     - Cho phép GV chỉnh sửa nội dung, điểm (nếu có) và thêm/xoá tệp (tối đa 50 tệp) của **chính lượt `feedback` do GV tạo** (kiểm tra row-level ownership qua `session -> class.teacher_id`).
     - Đồng bộ lại `db_lms_session_students` nếu lượt vừa sửa là lượt `feedback` mới nhất.
     - Ghi audit log (`update_homework_entry`) với `before_data` / `after_data` và cleanup tệp mồ côi khi lỗi.
   - **Thêm hàm `listHomeworkEntriesForSession($sessionId)`:** Gom toàn bộ entries của tất cả HV trong buổi học trong **1 query** (tránh N+1 cho lớp nhóm và Admin).

3. **[AdminReportService.php](file:///c:/laragon/www/source/lms/services/Lms/AdminReportService.php):**
   - `sessionDetail($sessionId)`: nạp thêm `homework_entries` cho từng học viên từ `SessionService::listHomeworkEntriesForSession()`.
   - `adminGradeHomework()`: ghi bổ sung 1 bản ghi `entry_type = 'feedback'`, `author_role = 'admin'` vào `db_lms_homework_entries` (vẫn giữ nguyên `hw_graded_at` lần đầu nếu đã tồn tại).

---

### 2.3. Bảo vệ Phí dịch vụ, Vi phạm & Bảo mật tệp

1. **[PayrollService.php](file:///c:/laragon/www/source/lms/services/Lms/PayrollService.php#L140-L143) & [PayrollService.php](file:///c:/laragon/www/source/lms/services/Lms/PayrollService.php#L918-L919):**
   - Đã cập nhật ở **cả 2 vị trí** (`closeMonth()` và `syncPayableSessionsForRange()`):
     - **Trước đây:** `not exists (select 1 from db_lms_session_students ss where ss.session_id = s.id and ss.status = 'submitted')`
     - **Đã sửa thành:** `not exists (select 1 from db_lms_session_students ss where ss.session_id = s.id and ss.status = 'submitted' and ss.hw_graded_at is null)`
   - **Ý nghĩa:** Buổi học đã được GV chấm lượt đầu (`hw_graded_at IS NOT NULL`) vẫn được tính phí dịch vụ bình thường ngay cả khi HV vừa nộp bài sửa đợt 2/đợt 3.
2. **[TickService.php](file:///c:/laragon/www/source/lms/services/Lms/TickService.php#L261-L276):**
   - Đã có điều kiện `ss.hw_graded_at is null` — xác minh và viết regression test đảm bảo HV nộp bài sửa đợt 2 (đổi `status = 'submitted'` nhưng `hw_graded_at` khác `NULL`) **không bao giờ** bị `scanLateHwGrading()` quét phạt lại.
3. **[FileAccessService.php](file:///c:/laragon/www/source/lms/services/Lms/FileAccessService.php):**
   - Mở rộng kiểm tra tệp riêng tư (`hw/`, `feedback/`) sang bảng `db_lms_homework_entries` (cột `files`):
     - **Student:** tải được tệp của mọi entry thuộc `(session_id, student_id)` của chính mình.
     - **Teacher:** tải được tệp của mọi entry thuộc các buổi học trong lớp GV phụ trách.
     - **Admin:** toàn quyền.

---

### 2.4. Giao diện & Controller trên cả 3 Portal

1. **Shared Component mới (đề xuất):**
   - `lms/app/admin/templates/components/homework_thread.php`: Component hiển thị danh sách lượt trao đổi theo thời gian (`created_at ASC`), dùng chung cho cả 3 portal:
     - Phân biệt rõ thẻ **Học viên nộp bài (Lần 1 / Bài sửa lần N)** vs thẻ **Giáo viên nhận xét (Lần 1 / Chấm bài sửa lần N)** (kèm thời gian gửi, nhãn *"Đã chỉnh sửa"* nếu có `updated_at`, điểm số, nội dung text và tệp đính kèm render bằng `file_grid`).
     - Hỗ trợ nút **"Chỉnh sửa"** inline/modal cho GV trên các lượt `feedback` của mình.
2. **Portal Học viên:**
   - [lms-lich-hoc.php](file:///c:/laragon/www/source/lms/app/student/sources/lms-lich-hoc.php) & [lms-khoa-hoc.php](file:///c:/laragon/www/source/lms/app/student/sources/lms-khoa-hoc.php): nạp `homework_entries`, nhận thêm `$_POST['submission_text']` trong action `nop-btvn`.
   - [buoi_tpl.php (Student)](file:///c:/laragon/www/source/lms/app/student/templates/lms-lich-hoc/buoi_tpl.php):
     - Bỏ khóa `$hwLocked = $isFuture || $isGraded;` → chỉ khóa khi `$isFuture` (buổi chưa diễn ra).
     - Render thread lịch sử bằng `homework_thread`.
     - Luôn hiện khung soạn nộp bài ở cuối luồng gồm ô **Ghi chú / Nội dung** + `form/file_upload` (`max_files = 50`, `max_size_mb = 50`) + nút **Nộp bài** (lần đầu) / **Nộp bài sửa** (sau khi GV đã chấm).
3. **Portal Giáo viên:**
   - [lms-lich-day.php](file:///c:/laragon/www/source/lms/app/teacher/sources/lms-lich-day.php) & [lms-hoc-vien-cua-toi.php](file:///c:/laragon/www/source/lms/app/teacher/sources/lms-hoc-vien-cua-toi.php):
     - Nạp `homework_entries` theo từng học viên (1 query gộp).
     - Bổ sung action `sua-cham-btvn` (POST + CSRF + permission `edit`) gọi `SessionService::updateHomeworkEntry()`.
   - [buoi_tpl.php (Teacher)](file:///c:/laragon/www/source/lms/app/teacher/templates/lms-lich-day/buoi_tpl.php) & [chitiet-lop_tpl.php (Teacher nhóm)](file:///c:/laragon/www/source/lms/app/teacher/templates/lms-hoc-vien-cua-toi/chitiet-lop_tpl.php):
     - Render thread lịch sử của từng HV bằng `homework_thread` (kèm nút **Chỉnh sửa** trên các lượt nhận xét GV đã gửi).
     - Luôn mở khung chấm/nhận xét mới ở cuối luồng khi HV đã từng nộp bài (không khóa nút Gửi sau lượt chấm đầu tiên).
4. **Portal Admin:**
   - [buoi_tpl.php (Admin)](file:///c:/laragon/www/source/lms/app/admin/templates/lms-lop/buoi_tpl.php): render toàn bộ thread BTVN của từng HV bằng `homework_thread` để học vụ theo dõi liền mạch.

---

## 3. Trạng thái chốt nghiệp vụ & giao diện

### Nhóm 1 — Nghiệp vụ cốt lõi (ĐÃ CHỐT)
1. **Phạt Tick vi phạm cho các đợt bài sửa (đợt 2, đợt 3...):** Chỉ tính hạn chấm và phạt tick cho **đợt nộp đầu tiên**, chỉ tick **1 lần duy nhất**; các đợt bài sửa sau không phát sinh tick.
2. **Tính Phí dịch vụ (Lương GV) khi HV nộp bài sửa:** Buổi đã chấm xong lượt đầu (`hw_graded_at IS NOT NULL`) vẫn được tính lương bình thường, **không** bị treo lương khi HV nộp bài sửa.
3. **Chấm điểm BTVN:** BTVN **không có chấm điểm** (bảng `db_lms_homework_entries` không có cột `grade`; vẫn giữ tương thích ngược ở tầng service cho legacy tests).

### Nhóm 2 — Chi tiết UX & chính sách mở (CHỜ CHỐT GIAO DIỆN FRONTEND)

| # | Câu hỏi thiết kế | Thiết kế mặc định hiện có ở Backend |
|---|---|---|
| 1 | HV có bắt buộc phải đính kèm tệp khi nộp bài sửa không, hay được phép chỉ gửi ghi chú văn bản? | Đã hỗ trợ nộp khi có **ít nhất 1 tệp HOẶC nội dung ghi chú** (có thể siết lại ở frontend/controller nếu cần). |
| 2 | HV có được sửa/xoá lượt bài nộp cũ sau khi GV đã chấm lượt đó không? | **Không** — lượt cũ đã chấm giữ bất biến làm lịch sử; HV nộp thêm lượt bài sửa mới (`round_no >= 2`). Trước khi chấm lượt 1 vẫn cho gộp/xoá tệp như cũ. |
| 3 | Khi GV bấm **Chỉnh sửa** một lượt nhận xét đã gửi, có giới hạn thời gian hay cho phép sửa bất kỳ lúc nào? | **Đã chốt:** GV chỉ được chỉnh sửa nhận xét đã gửi **trước khi học sinh nộp lại bài sửa** (cả Backend `SessionService::updateHomeworkEntry()` lẫn UI `homework_thread.php` đều khoá sửa khi đã có lượt `submission` nộp sau đó). |

---

## 4. Checklist công việc & Kiểm thử Phase 3

- [x] **P3-01 (DB):** Đã tạo & chạy migration [2026_12_07_lms_homework_entries.sql](file:///c:/laragon/www/source/database/migrations/2026_12_07_lms_homework_entries.sql) + backfill dữ liệu cũ trên cả `phuongnamv_db` (17 dòng) và `phuongnamv_db_lms_test` (2 dòng).
- [x] **P3-02 (Service — Student):** Đã cập nhật [StudentCourseService.php](file:///c:/laragon/www/source/lms/services/Lms/StudentCourseService.php) (`submitHomework()` mở nộp nhiều đợt + `submission_text` + giữ nguyên mốc lượt 1 + cleanup file khi lỗi + thông báo chuông phân biệt bài sửa; thêm `listHomeworkEntries()`).
- [x] **P3-03 (Service — Teacher & Admin):** Đã cập nhật [SessionService.php](file:///c:/laragon/www/source/lms/services/Lms/SessionService.php) (`gradeHomework()` nhiều đợt + `updateHomeworkEntry()` + `listHomeworkEntriesForSession()` + `listHomeworkEntries()` + gắn `homework_entries` vào `listSessionStudentsForGrading()`) và [AdminReportService.php](file:///c:/laragon/www/source/lms/services/Lms/AdminReportService.php) (`sessionDetail()` + `adminGradeHomework()`).
- [x] **P3-04 (Safety & ACL):** Đã cập nhật [PayrollService.php](file:///c:/laragon/www/source/lms/services/Lms/PayrollService.php) (cả `closeMonth()` và `syncPayableSessionsForRange()`), kiểm chứng [TickService.php](file:///c:/laragon/www/source/lms/services/Lms/TickService.php), và mở rộng [FileAccessService.php](file:///c:/laragon/www/source/lms/services/Lms/FileAccessService.php) cho `db_lms_homework_entries.files`.
- [x] **P3-05 (UI 3 Portal — Phương án A + Lựa chọn 1):** Đã tạo component dùng chung [homework_thread.php](file:///c:/laragon/www/source/lms/app/admin/templates/components/homework_thread.php), CSS/JS ([lms.css](file:///c:/laragon/www/source/lms/public/css/lms.css), [lms.js](file:///c:/laragon/www/source/lms/public/js/lms.js)), và cập nhật đầy đủ controller + UI cho Student ([lms-lich-hoc.php](file:///c:/laragon/www/source/lms/app/student/sources/lms-lich-hoc.php), [lms-khoa-hoc.php](file:///c:/laragon/www/source/lms/app/student/sources/lms-khoa-hoc.php), [buoi_tpl.php](file:///c:/laragon/www/source/lms/app/student/templates/lms-lich-hoc/buoi_tpl.php)), Teacher ([lms-lich-day.php](file:///c:/laragon/www/source/lms/app/teacher/sources/lms-lich-day.php) action `sua-cham-btvn`, [buoi_tpl.php](file:///c:/laragon/www/source/lms/app/teacher/templates/lms-lich-day/buoi_tpl.php), [chitiet-lop_tpl.php](file:///c:/laragon/www/source/lms/app/teacher/templates/lms-hoc-vien-cua-toi/chitiet-lop_tpl.php)) và Admin ([buoi_tpl.php](file:///c:/laragon/www/source/lms/app/admin/templates/lms-lop/buoi_tpl.php)).
- [x] **P3-06 (PHPUnit Backend):** Đã bổ sung & kiểm chứng 6 bộ test mới (`StudentCourseServiceTest`, `SessionServiceTest`, `PayrollServiceTest`, `TickServiceTest`, `FileAccessServiceTest`, `AdminReportServiceTest`) và chạy full PHPUnit suite **532/532 PASS** (đồng thời xử lý triệt để lỗi trùng giờ Thứ Hai trong `CrossPortalNotificationTest`).
- [x] **P3-07 (Browser QA & Nghiệm thu):** Đã kiểm chứng thực tế luồng 2 đợt đầy đủ trên `http://source.test/lms/` qua đủ 3 portal (`hv02` nộp bài sửa Lần 2 → `gv01` sửa inline Lần 1 & chấm bài sửa Lần 2 + kiểm thử lớp nhóm Accordion `id=152` → `admin` giám sát 4 lượt + kiểm tra mobile 375px không tràn ngang, 0 lỗi `console.error`), đã lưu 4 ảnh dẫn chứng vào [evidence-btvn-phase3/](file:///c:/laragon/www/source/Tai-lieu-phat-trien/04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/evidence-btvn-phase3/).
