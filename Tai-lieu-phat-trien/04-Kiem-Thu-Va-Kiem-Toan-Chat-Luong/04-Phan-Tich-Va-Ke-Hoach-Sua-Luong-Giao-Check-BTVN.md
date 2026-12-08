# Phân tích & Kế hoạch Sửa Luồng Giao – Check Bài tập về nhà (BTVN)

- **Dự án:** LMS MasterStudy — Trung tâm Ngoại ngữ AROMA
- **Nguồn nghiệp vụ đối chiếu:** Tài liệu *"MÔ TẢ LUỒNG GIAO – CHECK BÀI TẬP VỀ NHÀ"* (6 trang PDF)
- **Phạm vi:** Portal Admin / Teacher / Student, Service Layer (`SessionService`, `StudentCourseService`, `CourseCycleService`, `TickService`, `ClassService`, `AdminReportService`, `FileAccessService`), Helper (`lms_calendar.php`, `lms_upload.php`), Database & Cron.
- **Ngày lập:** 2026-12-02
- **Trạng thái tổng thể:** **PHASE 1 & PHASE 2 COMPLETE** (`BTVN-01` → `BTVN-08` đã triển khai, kiểm thử & nghiệm thu 100%) — Giới hạn còn lại: **Phase 3 (`BTVN-09` — luồng nộp bài sửa / chấm bài nhiều lượt dạng thread)**

## Kết quả nghiệm thu chính thức Phase 2 (2026-12-02)

Toàn bộ 8 hạng mục nghiệm thu trước khi chốt `PHASE 2 COMPLETE` đã đạt **100%**:

1. **[x] Chạy lại 5 bộ PHPUnit Phase 2 trong DB test sạch (`phuongnamv_db_lms_test`) + Full PHPUnit suite:**
   - **Môi trường:** `PHP 8.2.33 (cli)` · `PHPUnit 9.6.38` · DB test: `phuongnamv_db_lms_test`
   - **5 bộ Phase 2 — `156/156 tests PASS` (`712 assertions`):**
     - `ClassServiceTest`: `36/36` (`203 assertions`, `40.9s`)
     - `CourseCycleServiceTest`: `21/21` (`109 assertions`, `18.7s`)
     - `SessionServiceTest`: `38/38` (`179 assertions`, `37.4s`)
     - `TickServiceTest`: `30/30` (`129 assertions`, `27.0s`)
     - `StudentCourseServiceTest`: `31/31` (`92 assertions`, `40.9s`)
   - **Full PHPUnit suite:** `OK (527 tests, 2447 assertions)` (`08:58.591`, `0` lỗi, `0` skipped).
2. **[x] Xác nhận migration BTVN-07 & BTVN-08 đã apply trên cả 2 DB (`phuongnamv_db` & `phuongnamv_db_lms_test`):**
   - Migration [2026_12_02_lms_class_penalty_ticks_and_check_mode.sql](file:///c:/laragon/www/source/database/migrations/2026_12_02_lms_class_penalty_ticks_and_check_mode.sql) đã tạo đủ 5 cột (`hw_deadline_ticks`, `hw_check_ticks`, `test_grace_ticks`, `hw_check_mode`, `hw_check_time`) trên cả `db_lms_classes` và `db_lms_course_cycles`, đồng bộ xuyên suốt từ `form_tpl.php` → `ClassService` → `CourseCycleService` snapshot → `SessionService` & `TickService`.
3. **[x] BTVN-05 — Regression test & xác minh trình duyệt dấu "Thiếu BTVN" (`✗`):**
   - Unit test `testCalendarMissingHwKeepsRedCrossForLateSummary` & `testListWeekIncludesIsSummaryLateFlagForCalendar` PASS (buổi `finished` + `is_summary_late = 1` luôn giữ cờ thiếu BTVN; buổi đúng hạn không bị cờ).
   - Trình duyệt xác nhận dấu đỏ `✗` trên buổi `#315` (`30/11/2026`) ở **cả Lịch GV** ([01-btvn05](evidence-btvn-phase2/01-btvn05-lich-gv-giu-dau-do-x.png)) **và Lịch Admin** ([05-btvn05-admin](evidence-btvn-phase2/05-btvn05-lich-admin-giu-dau-do-x.png)).
4. **[x] BTVN-06 — Browser verification collapse theo tuần:**
   - **Student** (`lop?class_id=4`): 16 thẻ — chỉ 2 buổi tuần hiện tại mở full, 14 buổi tuần khác thu gọn ([02-btvn06](evidence-btvn-phase2/02-btvn06-student-thu-gon-tuan.png)).
   - **Teacher 1-1** (`chi-tiet?class_id=4&student_id=6`): 16 thẻ — chỉ 2 buổi tuần hiện tại mở, 14 thu gọn, heading `Buổi học Thứ x (dd/mm/yyyy)` kèm khung giờ cho ngày trùng buổi.
   - **Teacher Nhóm có buổi tuần hiện tại** (`chi-tiet-lop?class_id=34`): 9 thẻ — chỉ 1 buổi tuần hiện tại (`30/11/2026`) mở full, 8 thu gọn.
   - **Tuần hiện tại trống** (`chi-tiet-lop?class_id=35` + unit test): **0/9 thẻ mở mặc định** — thu gọn toàn bộ.
5. **[x] BTVN-07 — Kiểm thử tick riêng từng lớp & tính bất biến của cycle snapshot:**
   - Đã kiểm thử đủ cả 3 luồng: `late_lesson_summary` (service + cron), `late_hw_grading` (cron), và `late_test_grading` (`TickService::scanLateTestGrading()` tích hợp vào `runAll()`): ghi đúng `tick_amount` cấu hình (`2`/`3`) và bỏ qua không tạo violation khi tick = `0`.
   - `testCompletedCycleSnapshotRemainsImmutableWhenClassSettingsChange` PASS + `COALESCE(cc.*, c.*)` trong `SessionService` & `TickService` đảm bảo snapshot của chu kỳ đã đóng không đổi khi cấu hình lớp về sau bị sửa.
6. **[x] BTVN-08 — Kiểm thử deadline chấm theo mode:**
   - Lớp 1-1 (`before_next_session` tại `hw_check_time`), buổi cuối khóa (`+24 giờ`), lớp nhóm (`hours_after_submit`), `submitted_late` (không phạt chấm trễ), `disabled` (`null`) — đồng nhất 100% giữa cron (`scanLateHwGrading`), Teacher UI countdown (`formatGradingDueLabel` — hiển thị thực tế `trước 00:00 07/12/2026` trên buổi `#316`) và `gradeHomework()`.
7. **[x] Rà soát upload Phase 2:**
   - Teacher & Admin giao và chấm BTVN đều cấu hình `maxFiles = 50`, `maxSize = 50MB`; cấu hình PHP/Apache thực tế: `upload_max_filesize = 2G`, `post_max_size = 2G`, `max_file_uploads = 50`.
   - Đã bổ sung `lms_delete_uploaded_files()` trong [lms_upload.php](file:///c:/laragon/www/source/lms/lib/lms_upload.php) và cleanup tự động khi tổng file sau merge > 50, validation lỗi hoặc DB update thất bại trong [SessionService.php](file:///c:/laragon/www/source/lms/services/Lms/SessionService.php) & [AdminReportService.php](file:///c:/laragon/www/source/lms/services/Lms/AdminReportService.php) (đã xác minh bằng `testUploadOverflowAndDbFailureCleanUpOrphanFiles` PASS); đồng bộ hiển thị `file_grid` và sửa ẩn gọn `.lms-upload-zone` khi chạm trần `50/50` ([04-file-grid](evidence-btvn-phase2/04-file-grid-va-upload-limit.png)).
8. **[x] Cập nhật trạng thái tài liệu:** Đã chốt trạng thái `PHASE 1 & PHASE 2 COMPLETE`; giới hạn còn lại duy nhất là **Phase 3 (`BTVN-09` — luồng nộp lại bài sửa / chấm bài nhiều lượt dạng thread)** được mô tả chi tiết ở Mục 3.

---

## 1. Tóm tắt Phase 1 & Phase 2 đã hoàn thành (`BTVN-01` → `BTVN-08`)

### Phase 1 (`BTVN-01` → `BTVN-04`) — Hoàn thành 100% (`102/102` PHPUnit PASS, 6 ảnh tại `evidence-btvn-phase1/`)

| Mã | Nội dung đã fix | Vị trí chính | Dẫn chứng |
|---|---|---|---|
| **BTVN-01** | Giữ mốc `summary_submitted_at` lần nộp đầu; sửa sau deadline khi đã giao đúng hạn **không** bị tick vi phạm | [SessionService.php](file:///c:/laragon/www/source/lms/services/Lms/SessionService.php#L1235-L1249), [buoi_tpl.php (Teacher)](file:///c:/laragon/www/source/lms/app/teacher/templates/lms-lich-day/buoi_tpl.php#L158-L190) | [01-btvn01](evidence-btvn-phase1/01-btvn01-gv-sua-sau-han-khong-tick.png) |
| **BTVN-02** | Mở trần `maxFiles = 50, maxSize = 50MB` ở backend GV/Admin (đã xác minh upload 50/50 file qua Apache với `max_file_uploads=50`) | [SessionService.php](file:///c:/laragon/www/source/lms/services/Lms/SessionService.php#L1327-L1346), [AdminReportService.php](file:///c:/laragon/www/source/lms/services/Lms/AdminReportService.php#L185-L204) | [02-btvn02](evidence-btvn-phase1/02-btvn02-gv-cham-5-anh-thanh-cong.png), [06-50files](evidence-btvn-phase1/06-btvn02-upload-50-files-apache-ok.png) |
| **BTVN-03** | HV thấy ngay nhận xét & ảnh chấm BTVN của GV mà không cần Admin duyệt; flash GV *"Đã gửi nhận xét chấm bài."* | [lms-lich-hoc.php](file:///c:/laragon/www/source/lms/app/student/sources/lms-lich-hoc.php#L197-L205), [buoi_tpl.php (Student)](file:///c:/laragon/www/source/lms/app/student/templates/lms-lich-hoc/buoi_tpl.php#L218-L235) | [03-btvn03](evidence-btvn-phase1/03-btvn03-hv-xem-ngay-nhan-xet-gv.png) |
| **BTVN-04** | Admin xem bảng diff chi tiết (Chuyên đề, BTVN, Nhận xét, Tệp đính kèm cũ → mới) trong modal `#modalSessionHistory` | [AdminReportService.php](file:///c:/laragon/www/source/lms/services/Lms/AdminReportService.php#L168-L335), [buoi_tpl.php (Admin)](file:///c:/laragon/www/source/lms/app/admin/templates/lms-lop/buoi_tpl.php#L204-L270) | [04-btvn04](evidence-btvn-phase1/04-btvn04-admin-lich-su-chinh-sua.png), [05-diff](evidence-btvn-phase1/05-btvn04-admin-lich-su-diff-day-du.png) |

### Phase 2 (`BTVN-05` → `BTVN-08`) — Hoàn thành 100% (`156/156` PHPUnit Phase 2 & `527/527` Full Suite PASS, 5 ảnh tại `evidence-btvn-phase2/`)

| Mã | Nội dung đã fix | Vị trí chính | Dẫn chứng |
|---|---|---|---|
| **BTVN-05** | Giữ dấu đỏ `✗` (**Buổi học thiếu BTVN**) trên Lịch GV & Admin khi `status = finished` và `is_summary_late = 1` dù đã giao bổ sung sau hạn; Phí dịch vụ không đổi | [lms_calendar.php](file:///c:/laragon/www/source/lms/lib/lms_calendar.php#L58-L78), [SessionService.php](file:///c:/laragon/www/source/lms/services/Lms/SessionService.php#L1124-L1135) | [01-btvn05 (GV)](evidence-btvn-phase2/01-btvn05-lich-gv-giu-dau-do-x.png), [05-btvn05 (Admin)](evidence-btvn-phase2/05-btvn05-lich-admin-giu-dau-do-x.png) |
| **BTVN-06** | Mặc định chỉ mở full các buổi thuộc **tuần hiện tại** trên cả Student & Teacher (1-1 & Nhóm); nếu tuần hiện tại trống thì thu gọn toàn bộ; heading chuẩn `Buổi học Thứ x (dd/mm/yyyy)` (+ khung giờ khi trùng ngày) | [lms_calendar.php](file:///c:/laragon/www/source/lms/lib/lms_calendar.php#L80-L152), [lop_tpl.php](file:///c:/laragon/www/source/lms/app/student/templates/lms-khoa-hoc/lop_tpl.php#L171-L298), [CourseCycleService.php](file:///c:/laragon/www/source/lms/services/Lms/CourseCycleService.php#L1303-L1330), [chitiet_tpl.php](file:///c:/laragon/www/source/lms/app/teacher/templates/lms-hoc-vien-cua-toi/chitiet_tpl.php#L343-L370), [chitiet-lop_tpl.php](file:///c:/laragon/www/source/lms/app/teacher/templates/lms-hoc-vien-cua-toi/chitiet-lop_tpl.php#L216-L243) | [02-btvn06](evidence-btvn-phase2/02-btvn06-student-thu-gon-tuan.png) |
| **BTVN-07** | Migration + lưu & snapshot số tick phạt riêng từng lớp (`hw_deadline_ticks`, `hw_check_ticks`, `test_grace_ticks`) trong `db_lms_classes` & `db_lms_course_cycles`; áp dụng đúng `tick_amount` (bỏ qua nếu `0`) trong `SessionService` & `TickService` | [2026_12_02_lms_class_penalty_ticks_and_check_mode.sql](file:///c:/laragon/www/source/database/migrations/2026_12_02_lms_class_penalty_ticks_and_check_mode.sql), [ClassService.php](file:///c:/laragon/www/source/lms/services/Lms/ClassService.php), [TickService.php](file:///c:/laragon/www/source/lms/services/Lms/TickService.php), [form_tpl.php](file:///c:/laragon/www/source/lms/app/admin/templates/lms-lop/form_tpl.php) | [03-btvn07-08](evidence-btvn-phase2/03-btvn07-btvn08-admin-form-lop.png) |
| **BTVN-08** | Chuẩn hóa hạn chấm BTVN qua `SessionService::computeGradingDeadline()`: lớp 1-1 mặc định `00:00 trước buổi tiếp theo` (đã migrate toàn bộ lớp 1-1 cũ; buổi cuối khóa fallback `+24 giờ`), lớp nhóm `24 giờ kể từ khi HS nộp`; **chỉ phạt khi HS nộp đúng hạn** (`hw_submission_status <> 'submitted_late'`); đồng bộ 5 điểm dùng (Cron, `gradeHomework`, Teacher 1-1/Nhóm, Form lớp, Quy chế `lms-vi-pham`) | [SessionService.php](file:///c:/laragon/www/source/lms/services/Lms/SessionService.php#L1552-L1695), [TickService.php](file:///c:/laragon/www/source/lms/services/Lms/TickService.php#L241-L390), [lms-lich-day.php](file:///c:/laragon/www/source/lms/app/teacher/sources/lms-lich-day.php#L461-L465), [lms-vi-pham/hienthi_tpl.php](file:///c:/laragon/www/source/lms/app/admin/templates/lms-vi-pham/hienthi_tpl.php#L481-L595) | [03-btvn07-08](evidence-btvn-phase2/03-btvn07-btvn08-admin-form-lop.png) |
| **UI File (bổ sung)** | Đồng bộ hiển thị mục **Tệp đính kèm** bằng component chuẩn `file_grid` ở 5 view thẻ buổi học (GV 1-1/Nhóm/readonly, HV lớp/buổi); sửa `form/file_upload` & `lms.js` ẩn gọn `.lms-upload-zone` kèm thông báo khi chạm trần 50/50 tệp và chỉ chặn submit rỗng khi `required = true` | [file_upload.php](file:///c:/laragon/www/source/lms/app/admin/templates/components/form/file_upload.php#L67-L98), [lms.js](file:///c:/laragon/www/source/lms/public/js/lms.js#L381-L530), [chitiet_tpl.php](file:///c:/laragon/www/source/lms/app/teacher/templates/lms-hoc-vien-cua-toi/chitiet_tpl.php#L409-L420), [chitiet-lop_tpl.php](file:///c:/laragon/www/source/lms/app/teacher/templates/lms-hoc-vien-cua-toi/chitiet-lop_tpl.php#L282-L293), [lop_tpl.php](file:///c:/laragon/www/source/lms/app/student/templates/lms-khoa-hoc/lop_tpl.php#L272-L283) | [04-file-grid](evidence-btvn-phase2/04-file-grid-va-upload-limit.png) |

---

## 2. Danh mục trạng thái toàn bộ các hạng mục (`BTVN-05` → `BTVN-09`)

| Mã | Hạng mục nghiệp vụ (theo tài liệu) | Trạng thái hiện tại trong codebase | Nhóm / Độ phức tạp | Trạng thái sửa |
|---|---|---|---|---|
| **BTVN-05** | Đánh dấu **"Buổi học thiếu BTVN"** trên lịch ngay cả khi giao bổ sung sau deadline (phí dịch vụ vẫn cộng theo lịch) | **Đã đồng bộ** — `lms_cal_missing_hw()` kiểm tra `is_summary_late = 1`; `SessionService::listWeek()` đã SELECT `s.is_summary_late` | Phase 2 (Vừa) | `[x] Đã hoàn thành` |
| **BTVN-06** | Mặc định chỉ mở full các buổi của **tuần hiện tại**; các buổi tuần trước & tuần sau thu gọn chỉ hiện heading `Buổi học Thứ x (dd/mm/yyyy)` | **Đã triển khai** — dùng chung `lms_cal_compute_expanded_session_ids()` & `lms_cal_session_heading_date()` trên Student & Teacher (1-1, Nhóm) | Phase 2 (Vừa) | `[x] Đã hoàn thành` |
| **BTVN-07** | Lưu & áp dụng **số lượng tick vi phạm theo từng lớp** (hạn giao BTVN, hạn check BTVN, hạn chấm test) | **Đã triển khai** — lưu & snapshot 3 cột `*_ticks`, áp dụng đúng `tick_amount` tại `SessionService` & `TickService` | Phase 2 (Vừa) | `[x] Đã hoàn thành` |
| **BTVN-08** | Deadline chấm BTVN tính theo **`0h00 trước buổi học tiếp theo`** cho lớp 1-1 (chỉ áp dụng nếu HS nộp trước deadline GV giao) | **Đã triển khai** — `SessionService::computeGradingDeadline()` & `formatGradingDueLabel()` dùng chung ở Cron, chấm bài, UI GV & Admin | Phase 2 (Trung bình–Lớn) | `[x] Đã hoàn thành` |
| **BTVN-09** | Luồng **nộp bài sửa – nhận xét – chấm lại nhiều đợt** dạng thread theo thời gian (cho HV nộp lại & GV sửa/chấm tiếp) | **Chưa triển khai** — đang khóa cứng 1 lượt duy nhất; DB `db_lms_session_students` chỉ có 1 dòng / cặp `(session_id, student_id)` | Phase 3 (Kiến trúc lớn) | `[ ] Chưa sửa` |

---

## 3. Phân tích chi tiết hạng mục còn lại (Phase 3 — `BTVN-09`)

> **Kế hoạch triển khai chi tiết & checklist đầy đủ cho Phase 3** đã được tách riêng tại: [05-Ke-Hoach-Trien-Khai-Phase-3-BTVN-Thread.md](file:///c:/laragon/www/source/Tai-lieu-phat-trien/04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/05-Ke-Hoach-Trien-Khai-Phase-3-BTVN-Thread.md).

### BTVN-09: Luồng Nộp lại bài sửa & Chấm bài nhiều đợt dạng Thread (Email / Tin nhắn)
- **Yêu cầu tài liệu:**
  - Sau khi GV chấm bài xong:
    - Học viên **vẫn có khung nộp bài** để nộp lại bài sửa (kèm chữ/ghi chú + ảnh/file bài sửa).
    - Giáo viên **có thể xem bài sửa và tiếp tục gửi nhận xét chấm bài sửa**, đồng thời **có thể chỉnh sửa bài chấm** đã cập nhật.
    - Toàn bộ các đợt `HV nộp bài → GV nhận xét → HV nộp bài sửa → GV chấm bài sửa` của cùng 1 buổi học hiển thị **lần lượt theo thứ tự thời gian** như một luồng email/tin nhắn (xem ảnh minh họa trang 5–6 PDF).
- **Hiện trạng codebase:**
  - Bảng `db_lms_session_students` chỉ có 1 dòng duy nhất cho mỗi `(session_id, student_id)` chứa 1 bộ `hw_submission_files` và `teacher_feedback_text`/`teacher_feedback_files` — **không có bảng lưu nhiều lượt nộp/chấm**.
  - `StudentCourseService::submitHomework()` (`lms/services/Lms/StudentCourseService.php:900-903`) chặn cứng khi `!empty($session['hw_graded_at'])`.
  - `lms/app/student/templates/lms-lich-hoc/buoi_tpl.php:32` đặt `$hwLocked = $isFuture || $isGraded;` ẩn hoàn toàn form nộp bài sau khi GV chấm.
  - `lms/app/teacher/templates/lms-lich-day/buoi_tpl.php:212-253` và `lms/app/teacher/templates/lms-hoc-vien-cua-toi/chitiet-lop_tpl.php:365-372` khóa form chấm bài và disable nút `GỬI` sau khi đã chấm.
  - Khung nộp bài của HV hiện chưa có ô nhập nội dung/ghi chú văn bản (`note`/`content` như `"Con nộp bài ạ"`, `"Con nộp bài sửa ạ"` trong ảnh minh họa trang 5–6).
- **Thiết kế đề xuất & Việc cần sửa:**
  1. **Database (Migration mới):**
     - Tạo bảng mới `db_lms_homework_entries` (hoặc `db_lms_session_hw_messages`):
       - `id`, `session_student_id` (FK → `db_lms_session_students.id`), `session_id`, `student_id`, `author_user_id`, `author_role` (`'student'|'teacher'|'admin'`), `entry_type` (`'submission'|'feedback'`), `content` (`TEXT`), `files` (`LONGTEXT` JSON mảng tối đa 50 file), `round_no` (`INT`), `created_at`, `updated_at`.
     - **Backfill dữ liệu cũ:** Tự động chuyển các dòng `db_lms_session_students` hiện có `hw_submitted_at` / `hw_graded_at` thành bản ghi `entry_type = 'submission'` và `entry_type = 'feedback'` tương ứng để lịch sử cũ vẫn hiển thị mượt.
     - **Giữ nguyên các cột tổng hợp trên `db_lms_session_students`** (`hw_submitted_at` = lần nộp đầu tiên để tính đúng hạn/trễ hạn ban đầu, `hw_graded_at` = lần chấm đầu tiên cho tick vi phạm, `status` cập nhật theo trạng thái mới nhất: `submitted` khi HV vừa nộp bài sửa → `graded` khi GV chấm xong) để **không làm gãy** `TickService`, `PayrollService`, thống kê Dashboard và báo cáo hiện có!
  2. **Service Layer:**
     - `StudentCourseService::submitHomework()`: Bỏ chặn `!empty($session['hw_graded_at'])`; nhận thêm `submission_text` (ghi chú tùy chọn); tạo bản ghi `submission` mới trong `db_lms_homework_entries`; cập nhật `db_lms_session_students` (giữ `hw_submitted_at` đầu tiên cho deadline, cập nhật `status = 'submitted'` để GV biết có bài sửa chờ xem, gửi thông báo chuông cho GV).
     - `SessionService::gradeHomework()` (và action sửa bài chấm `updateHomeworkEntry()`): Cho phép GV gửi thêm lượt `feedback` mới bất cứ khi nào (hoặc chỉnh sửa lượt `feedback` của chính mình); gửi thông báo chuông cho HV mỗi lần GV phản hồi mới.
     - `FileAccessService.php`: Mở rộng kiểm tra quyền truy cập tệp trong `db_lms_homework_entries.files` cho cả HV (chính chủ buổi học), GV phụ trách lớp và Admin.
  3. **Giao diện (3 Portal):**
     - **Student (`lms/app/student/templates/lms-lich-hoc/buoi_tpl.php`):** Render timeline các đợt `submission` / `feedback` theo `created_at ASC`; luôn hiển thị khung soạn nộp bài (ô text + upload tối đa 50 file + nút Gửi/Nộp bài sửa) ở cuối luồng khi buổi đã mở (`!$isFuture`).
     - **Teacher (`lms/app/teacher/templates/lms-lich-day/buoi_tpl.php` & `chitiet-lop_tpl.php`):** Render đầy đủ timeline các đợt nộp & chấm của học viên; luôn mở khung nhập nhận xét + upload tối đa 50 file để chấm tiếp bài sửa, kèm nút **"Chỉnh sửa"** trên các nhận xét GV đã gửi trước đó.
     - **Admin (`lms/app/admin/templates/lms-lop/buoi_tpl.php`):** Render toàn bộ timeline trao đổi bài tập của buổi học để bộ phận học vụ giám sát/hỗ trợ khi cần.
- **Vị trí cần sửa:**
  - Migration mới trong `database/migrations/` (tạo bảng `db_lms_homework_entries` + backfill)
  - [StudentCourseService.php](file:///c:/laragon/www/source/lms/services/Lms/StudentCourseService.php#L882-L1060)
  - [SessionService.php](file:///c:/laragon/www/source/lms/services/Lms/SessionService.php#L1527-L1701)
  - [FileAccessService.php](file:///c:/laragon/www/source/lms/services/Lms/FileAccessService.php)
  - [lms-lich-hoc.php](file:///c:/laragon/www/source/lms/app/student/sources/lms-lich-hoc.php) & [buoi_tpl.php (Student)](file:///c:/laragon/www/source/lms/app/student/templates/lms-lich-hoc/buoi_tpl.php)
  - [lms-lich-day.php](file:///c:/laragon/www/source/lms/app/teacher/sources/lms-lich-day.php) & [buoi_tpl.php (Teacher)](file:///c:/laragon/www/source/lms/app/teacher/templates/lms-lich-day/buoi_tpl.php)
  - [lms-hoc-vien-cua-toi.php](file:///c:/laragon/www/source/lms/app/teacher/sources/lms-hoc-vien-cua-toi.php) & [chitiet-lop_tpl.php (Teacher)](file:///c:/laragon/www/source/lms/app/teacher/templates/lms-hoc-vien-cua-toi/chitiet-lop_tpl.php)
  - [AdminReportService.php](file:///c:/laragon/www/source/lms/services/Lms/AdminReportService.php) & [buoi_tpl.php (Admin)](file:///c:/laragon/www/source/lms/app/admin/templates/lms-lop/buoi_tpl.php)

---

## 4. Kế hoạch triển khai theo từng giai đoạn (Roadmap)

- **Phase 1 (`BTVN-01` → `BTVN-04`):** ✅ **Đã hoàn thành & nghiệm thu 100%** (2026-12-02) — xem Mục 1.
- **Phase 2 (`BTVN-05` → `BTVN-08`):** ✅ **COMPLETE & nghiệm thu 100%** (2026-12-02) — `156/156` Phase 2 tests & `527/527` Full PHPUnit suite PASS, 5 ảnh kiểm chứng thực tế tại `evidence-btvn-phase2/`.

### Phase 3 — Nâng cấp kiến trúc luồng Nộp bài sửa & Chấm bài dạng Thread
9. **BTVN-09:** Thiết kế bảng `db_lms_homework_entries`, backfill dữ liệu cũ, mở khóa nộp lại bài sửa / sửa bài chấm / hiển thị timeline ở cả 3 portal & cập nhật ACL tệp.

---

## 5. Checklist kiểm thử & Rủi ro cần kiểm soát khi thực hiện

- **Không ảnh hưởng `PayrollService`:** Kiểm tra lại dòng `not exists (select 1 from db_lms_session_students ss where ss.session_id = s.id and ss.status = 'submitted')` tại [PayrollService.php:918](file:///c:/laragon/www/source/lms/services/Lms/PayrollService.php#L918) — khi triển khai **BTVN-09** (HV nộp lại bài sửa đổi `status` về `'submitted'`), cần đảm bảo buổi học **đã chấm lần đầu (`hw_graded_at IS NOT NULL`)** không bị treo thanh toán lương chỉ vì HV nộp thêm bài sửa sau đó!
- **Không phát sinh tick oan khi HV nộp bài sửa:** Với **BTVN-08 + BTVN-09**, `TickService::scanLateHwGrading()` chỉ quét vi phạm dựa trên lượt nộp đầu tiên (`hw_graded_at IS NULL`), không phạt lại khi HV nộp bài sửa lần 2, lần 3.
- **Bảo mật tệp riêng tư (`FileAccessService`):** Mọi tệp mới trong `db_lms_homework_entries` vẫn đi qua `lms/file.php` với kiểm tra sở hữu (student đúng lớp, teacher đúng lớp, admin).
- **Kiểm thử PHPUnit:** Cập nhật & bổ sung test case tại `SessionServiceTest`, `StudentCourseServiceTest`, `TickServiceTest`, `FileAccessServiceTest`, `PayrollServiceTest`, `CourseCycleServiceTest` và chạy toàn bộ test suite đạt 100% PASS trước khi bàn giao.
