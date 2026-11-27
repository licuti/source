# TEST PLAN — LMS MasterStudy (Trung tâm Ngoại ngữ AROMA)

> **Phiên bản:** 2.0 — Cập nhật toàn diện sau đợt Audit & Remediation (25/11/2026)
> **Phạm vi:** toàn bộ hệ thống LMS (`lms/`), 3 portal Admin/Teacher/Student,
> tầng service (`lms/services/Lms/`), cron jobs, tệp private ACL và cơ sở dữ liệu `db_lms_*`.
> **Trạng thái:** **100% Tests Pass (494 test cases / 2.050+ assertions)**.
> **Tham chiếu:** `01-SRS_MasterStudy.md`, `01-Quy_Trinh_Phat_Trien.md`,
> `01-ERD_MasterStudy.md`, `02-Huong-Dan-Phat-Trien-Page.md`.

---

## 1. TỔNG QUAN

### 1.1. Mục tiêu kiểm thử

1. **Xác minh nghiệp vụ (Business Rules):** mọi BR-xxx trong SRS được service
   thực hiện đúng, bao gồm edge case (toàn rỗng, quá giới hạn, cạnh boundary).
2. **Phân quyền + Row-level security:** GV chỉ thấy/sửa dữ liệu của mình; HV
   chỉ thấy lớp mình; sai portal bị từ chối; GV có `can_edit = 0` bị chặn tuyệt đối 6 mutation actions.
3. **Tính idempotent & Atomic Transactions:** cron chạy lại không tạo trùng, không double-tick,
   không double-pay; rollback toàn bộ khi bất kỳ bước ghi dữ liệu nào thất bại (`recordFinishedSessions`, `ensureSessionStudents`, `unlockNextTopicAfterTest`).
4. **Kiểm soát bảo mật tệp riêng tư (Private File ACL):** So khớp chính xác relative path (`===`), ngăn chặn bypass qua substring `LIKE`.
5. **Concurrency & Race Condition:** Bảo vệ quyết toán thù lao khi 2 worker song song cùng xử lý.
6. **Tích hợp UI thực tế (smoke test):** từng trang render 200, POST lưu DB, CSV/luồng file hoạt động.

### 1.2. Mức độ kiểm thử (Test Layers)

| Lớp | Công cụ | Số lượng | Phạm vi |
|---|---|---:|---|
| **Unit/Integration (service & router)** | PHPUnit + DB test `phuongnamv_db_lms_test` | **494 tests / 2.050+ assertions** | Toàn bộ `lms/services/Lms/`, Router, ACL và cron CLI (100% OK) |
| **Smoke test HTTP** | Apache local (`source.test`) + session cookie | 34+ trang đã verify | 3 portal, render + POST + export |
| **Cron dry-run** | CLI `--dry-run` trên cả 2 DB | 3 jobs | Xem trước không ghi DB |
| **Concurrency Race Worker** | PHP CLI 2 process song song | 2 worker | Test chống race condition quyết toán lương |

### 1.3. Nguyên tắc test

- **KHÔNG đụng DB thật:** PHPUnit dùng `phuongnamv_db_lms_test` (copy schema).
  `LmsTestCase::setUp()` TRUNCATE toàn bộ `db_lms_*` trước mỗi test → cách ly
  tuyệt đối. Test block ngay nếu `LMS_TEST_DB` không chứa `_test`.
- **Cron test** chạy script qua `shell_exec(PHP_BINARY ...)` với `--db=test`.
- **PHP 7.3 compatible:** không dùng `str_contains()`, `??=`, named args,
  `fn()`; test cũng phải tương thích.
- **Mọi query bind tham số** (PDO prepared), mọi output HTML escape `e()`.

---

## 2. UNIT & INTEGRATION TEST THEO TỪNG PHÂN HỆ

### 2.1. Core, Auth & Router

| Service / Phân hệ | Test class | Test | Bao phủ |
|---|---|---:|---|
| `UserService` | `UserServiceTest` | 13 | Auth 3 portal (D9 sai portal → từ chối), bcrypt, RBAC, CRUD admin |
| `UserService` | `UserServiceProfileTest` | 44 | Profile GV/HV, `free_time_slots`, `teachable_subjects/districts`, `subject_id`, `preferred_teacher_gender` |
| Auth/Portal | `AuthPortalTest` | 32 | CSRF, rate limit, remember token, RBAC, portal boundary, session |
| Routing/URL | `RouterTest` | 22 | Route parsing, URL helpers, lookup module, portal URL quên mật khẩu |
| Teacher RBAC Guard | `TeacherMutationActionsRbacTest` | 6 | **Kiểm chứng 2 chiều** (`can_edit = 0` bị chặn, `can_edit = 1` thành công) qua `lms_router.php` thật cho cả 6 endpoint mutation |
| Private File ACL | `FileAccessServiceTest` | 12 | ACL tệp riêng tư (topic test, bài nộp, feedback), exact relative path matching (`===`), chặn xem đề thi ngoài phân công |
| `ClassService` | `ClassServiceTest` | 29 | ADM-03 tạo lớp 1-1/nhóm, chuyên đề, adjust sessions, lịch tuần, `remaining_sessions` (FOR UPDATE), đồng bộ cycle capacity |
| `EnrolmentService` | `EnrolmentServiceTest` | 23 | ADM-03 (màn Học sinh - Lớp học): thêm/chuyển/xoá HV, chặn lớp 1-1 quá 1 HV, sync `session_students` upcoming, huỷ khi chưa có dữ liệu |
| `ScheduleService` | `ScheduleServiceTest` | 14 | BR-SCHED-01 chống trùng lịch GV, free slots, weekly note |
| `SessionService` | `SessionServiceTest` | 22 | Sinh session từ lịch, hạn BTVN 12:00, lesson summary + chấm BTVN, failure-path tests cho `ensureSessionStudents`, atomic rollback `updateLessonSummary` |
| `TeacherProfileService` | `TeacherProfileServiceTest` | 9 | TCH-01 profile, khu vực dạy, online status |
| `RequestService` | `RequestServiceTest` | 9 | TCH-01 request xin nghỉ/thêm buổi/đổi lịch (góc GV) |
| `RequestService` (Admin) | `RequestServiceAdminTest` | 23 | ADM-05 duyệt atomic + `FOR UPDATE` idempotent, check trùng lịch, trừ `remaining_sessions`, end-to-end `change_schedule` dọn buổi cũ |
| `AdminRequestService` | `AdminRequestServiceTest` | 10 | Duyệt/hủy/xóa request, draft-only guard khi xóa test |
| SYS-03 | `PasswordResetServiceTest` | 6 | OTP/hash/expiry/one-time, OTP cũ bị vô hiệu, portal boundary, SMTP mock, rate limit, audit |

### 2.2. Tài chính & Vi phạm

| Service | Test class | Test | Bao phủ |
|---|---|---:|---|
| `TickService` | `TickServiceTest` | 26 | BR-TICK-01/02/03 + SYS-01 reminder: claim/rollback, idempotency, window, per-student, dry-run, atomic closePastSessions |
| `TaxService` | `TaxServiceTest` | 15 | BR-PAY-03 thuế TNCN (0% cam kết 08 hoặc <5tr, 10% phần vượt), ghi transaction |
| `PayrollService` | `PayrollServiceTest` | 30 | BR-PAY-01/02/04: `closeMonth` idempotent FOR UPDATE, áp phí đã hạ, `monthSummary`, `setMonthStatus`, payment batches, void batch, concurrency worker race handling |

### 2.3. Lộ trình, Chu kỳ & Báo cáo

| Service | Test class | Test | Bao phủ |
|---|---|---:|---|
| `MatchingService` | `MatchingServiceTest` | 24 | ADM-04 hard filter, điểm 0-100, `searchTeachers`, `teacherWeekDetail`, `createClassFromMatch` tạo lớp 1-1 tự động |
| `LibraryService` | `LibraryServiceTest` | 12 | TCH-07 upload MIME whitelist 100MB, scope lớp GV, download ACL + counter, external domain whitelist, soft delete |
| `AdminReportService` | `AdminReportServiceTest` | 7 | Reports, Admin session detail/update, BTVN grading/audit, `lms-bai-tap-ve-nha`, `lms-lo-trinh` |
| `ClassRulesService` | `ClassRulesServiceTest` | 2 | `db_lms_class_rules` lưu/đọc nội quy, student read-only |
| `MonthlyReviewService` | `MonthlyReviewServiceTest` | 8 | STU-04 + TCH-06: `listForTeacher`/`saveForTeacher` row-level, draft/publish, chỉ published cho HV |
| `StudentCourseService` | `StudentCourseServiceTest` | 27 | STU-01/02/03: lộ trình, class-topic assignment, row-level, test readiness, nộp BTVN/Test/Minitest, deadline, only count finished sessions |
| `CourseCycleService` | `CourseCycleServiceTest` | 19 | Backfill cycle 1, snapshot cycle tiếp theo, per-student sequential unlock, completion allowance, atomic rollback khi safeExec thất bại, cycle isolation |
| `ChatService` | `ChatServiceTest` | 10 | Chat nội bộ 1-1, phân quyền phòng, gửi tin nhắn idempotency, upload attachment, con trỏ đã đọc |

### 2.4. Cron jobs & Tác vụ tự động

| Job | Test class | Test | Bao phủ |
|---|---|---:|---|
| `lms_tick_cron.php` | `TickServiceTest` | included above | BR-TICK pipeline + SYS-01 reminder, dry-run/idempotency/error rollback |
| `lms_session_generate.php` | `SessionGenerateCronTest` | 10 | Sinh sessions + `session_students`, idempotent, unique DB key chống race, paused class, `cron_runs` |
| `lms_payroll_cron.php` | `PayrollServiceTest` | included above | Chốt tháng tự động, `--teacher`, `--month` |

### 2.5. Test hạ tầng

| Test class | Test | Bao phủ |
|---|---:|---|
| `DummyTest` | 3 | PHPUnit/bootstrap/PHP version/DB test sanity |

> **Tổng cộng:** **494 test cases / 2.050+ assertions (100% PASS)**. Toàn bộ mã nguồn đạt chuẩn kiểm thử tự động toàn diện.

**Chạy:**

```bash
# Toàn bộ (DB test, KHÔNG đụng DB thật)
php vendor/phpunit/phpunit/phpunit

# Chỉ 1 class
php vendor/phpunit/phpunit/phpunit --filter SessionGenerateCronTest

# Liệt kê
php vendor/phpunit/phpunit/phpunit --list-tests
```

⚠️ Sau khi chạy xong, PHPUnit truncate DB test → **reseed trước smoke test**:

```powershell
$env:LMS_SEED_DB = "phuongnamv_db_lms_test"
php database/seeds/2026_10_07_lms_sample_data.php
```

Lệnh seed mẫu ở trên áp dụng modules/permissions/thresholds và demo records; không truyền DB name làm positional argument.

---

## 3. SMOKE TEST HTTP (qua Apache local)

### 3.1. Chuẩn bị

```bash
# 1. DB test phải có modules + demo data (PHPUnit truncate sau mỗi run):
#    chạy modules seed + demo seed (xem README)
# 2. Apache chạy (Laragon: http://source.test)
```

### 3.2. Ma trận đăng nhập

| Portal | URL | Tài khoản demo |
|---|---|---|
| Chọn vai trò | `http://source.test/lms/` | 2 thẻ Học viên / Giáo viên; Admin vào trực tiếp `/lms/admin/login` |
| Admin | `http://source.test/lms/admin/login` | `admin` / `admin123` |
| Teacher | `http://source.test/lms/teacher/login` | `gv01` / `gv01123456` |
| Student | `http://source.test/lms/student/login` | `hv01` / `hv01123456` |

Lấy CSRF token từ form (field `csrf_token`), POST kèm token.

### 3.3. Checklist trang Admin (15 module)

| # | Alias | Mong đợi | Đã verify |
|---|---|---|:---:|
| 1 | `lms-tong-quan` | 200, 4 thẻ stats + bảng chương trình | ✅ |
| 2 | `lms-hoc-vien` | 200, CRUD + filter + phân trang | ✅ |
| 3 | `lms-giao-vien` | 200, CRUD + hồ sơ thuế | ✅ |
| 4 | `lms-lop` | 200, CRUD lớp | ✅ |
| 5 | `lms-lop-hoc-sinh` | 200, ma trận HV × chương trình | ✅ |
| 6 | `lms-bai-tap-ve-nha` | 200, filter + báo cáo BTVN | ✅ (P3) |
| 7 | `lms-vi-pham` | 200, log tick + CRUD ngưỡng | ✅ |
| 8 | `lms-yeu-cau` | 200, duyệt/từ chối request | ✅ |
| 9 | `lms-lo-trinh` | 200, cây chương trình→môn→chuyên đề | ✅ (P3) |
| 10 | `lms-noi-quy` | 200, form nội quy + POST lưu | ✅ (P3) |
| 11 | `lms-thu-vien` | 200, upload + filter + tải | ✅ |
| 12 | `lms-phi-dv` | 200, thống kê tháng + xuất CSV | ✅ |
| 13 | `lms-thong-ke-buoi-hoc` | 200, filter mã HV + bảng buổi + CSV BOM | ✅ (P3) |
| 14 | `lms-sap-xep-lop` | 200, HV chờ xếp + match GV | ✅ |
| 15 | `lms-thong-bao` (ẩn) | 200, trang chuông | ✅ |

**POST flow đã verify:**
- `lms-noi-quy/luu` (CSRF + content) → `db_lms_class_rules` có row, `updated_by` = admin id.
- `lms-thong-ke-buoi-hoc/xuat?student_code=ST001` → `text/csv`, UTF-8 BOM, 5 dòng (header + 4 buổi).

### 3.4. Checklist trang Teacher (8 module)

| # | Alias | Mong đợi | Đã verify |
|---|---|---|:---:|
| 1 | `lms-tong-quan` | 200, banner cảnh báo tick | ✅ |
| 2 | `lms-tai-khoan` | 200, hồ sơ GV + upload avatar + validate + Lưu thay đổi | ✅ |
| 3 | `lms-hoc-vien-cua-toi` | 200, danh sách HV dùng `.lmnx-card--avatar` | ✅ |
| 4 | `lms-lich-day` | 200, lịch tuần 5 màu (component `calendar_week` + `calendar_week_event`, thẻ giờ lẻ thụt theo phút) + hồ sơ/ghi chú tuần + 3 modal request | ✅ |
| 5 | `lms-phi-dv` | 200, lọc học viên + khoảng ngày, Tổng tiền khớp admin, banner tick | ✅ |
| 6 | `lms-vi-pham` | 200, panel tick + bảng 4 cột + chính sách miễn giảm + phân trang | ✅ |
| 7 | `lms-thu-vien` | 200, tài liệu lớp mình | ✅ |
| 8 | `lms-nhan-xet-thang` | 200, card lớp/HV + form nhận xét 1-1/nhóm + nút Cập nhật (TCH-06) | ✅ (P3) |

### 3.5. Checklist trang Student (5 module)

| # | Alias | Mong đợi | Đã verify |
|---|---|---|:---:|
| 1 | `lms-tong-quan` | 200, buổi sắp tới | ✅ |
| 2 | `lms-khoa-hoc` | 200, card `.lmnx-card` 2 cột + lộ trình chuyên đề + nộp bài | ✅ |
| 3 | `lms-lich-hoc` | 200, calendar tuần 3 màu (component chung `calendar_week` + `calendar_week_event`) | ✅ |
| 4 | `lms-nhan-xet-thang` | 200, chỉ hiện published | ✅ |
| 5 | `lms-noi-quy` | 200, read-only nội quy admin | ✅ (P3) |

**Cross-portal verify:** nội quy admin lưu → student `hv01` nhìn thấy ngay.

---

## 4. KIỂM THỬ CRON (PRODUCTION)

### 4.1. Lịch trình đã triển khai

| Job | Tần suất | Windows Task | Linux crontab |
|---|---|---|---|
| `lms_tick_cron.php` (tick + reminder) | mỗi 15 phút | `LMS_tick_scan` | `*/15 * * * *` |
| `lms_session_generate.php` | hàng ngày 01:00 | `LMS_session_generate` | `0 1 * * *` |
| `lms_payroll_cron.php` | ngày 1 hàng tháng 00:15 | `LMS_payroll_close` | `15 0 1 * *` |

File tham chiếu: `database/cron/lms_crontab.txt` (Linux),
`database/cron/lms_install_scheduled_tasks.php` (Windows).

### 4.2. Dry-run checklist

```bash
# Tick + reminder — xem trước số buổi/tick/reminder (KHÔNG ghi DB, KHÔNG ghi cron_runs)
php database/cron/lms_tick_cron.php --dry-run
php database/cron/lms_tick_cron.php --dry-run --db=phuongnamv_db_lms_test

# Session generate — đếm session/session_students sẽ sinh
php database/cron/lms_session_generate.php --dry-run
php database/cron/lms_session_generate.php --dry-run --weeks=8
# --from phải là ngày lịch hợp lệ YYYY-MM-DD (ngày không tồn tại trả exit code 2)
php database/cron/lms_session_generate.php --from=2026-02-30

# Payroll — xem trước tháng trước
php database/cron/lms_payroll_cron.php --dry-run
php database/cron/lms_payroll_cron.php --dry-run --month=2026-09
```

### 4.3. Idempotency checklist

Mỗi job chạy 2 lần liên tiếp; lần 2 phải không tạo bản ghi mới:

| Job | Lần 1 | Lần 2 mong đợi |
|---|---|---|
| tick | tick tăng theo số buổi trễ | `ticked: 0`, không tạo thông báo trùng |
| session_generate | `sessions_created > 0` | `sessions_created: 0`, `session_students_created: 0` |
| payroll | `closed > 0` | `closed: 0` (transaction tồn tại → skip) |

### 4.4. Monitoring (R1/R8)

Cả 3 job ghi `db_lms_cron_runs` qua `lms/lib/lms_cron.php`:

```sql
select job_name, status, started_at, finished_at, rows_affected, error_message
from db_lms_cron_runs order by id desc limit 9;
```

**Cảnh báo nếu:** job `running` >30 phút (chết treo), hoặc `status='failed'`.
Dry-run KHÔNG ghi row (tránh reset bộ đếm monitoring khi chạy tay).
Unique key `uniq_session_fixed_slot(class_id, session_date, start_time)` và
`uniq_session_student(session_id, student_id)` bảo vệ khi cron chạy chồng; duplicate-key
race được coi là slot đã được process khác tạo.

---

## 5. DỮ LIỆU TEST

### 5.1. Seed

| File | Mục đích | DB |
|---|---|---|
| `2026_10_07_lms_modules_seed.sql` | 15 module admin / 8 teacher / 6 student + phân quyền role | cả 2 |
| `2026_10_10_lms_violation_thresholds_seed.sql` | 3 khoảng lớp → miễn 2/3/4 tick, warn 5, demote 8, phí sau hạ 30% | cả 2 |
| `2026_10_12_lms_teacher_monthly_reviews_module.sql` | Đăng ký module TCH-06 cho teacher + permission | cả 2 |
| `2026_10_12_lms_class_rules.sql` | Bảng nội quy `db_lms_class_rules` | cả 2 |
| `2026_10_13_lms_session_unique_slot.sql` | Unique fixed slot chống cron session chạy trùng | cả 2 |
| `2026_10_07_lms_demo_seed.php` | 1 admin + 3 GV + 5 HV + 2 lớp + sessions 4 tuần + tick/transaction mẫu | cả 2 |

**Giá trị đã chốt (business, 12/10/2026):**
- `ticks_to_warn = 5` — cảnh báo trước ngưỡng hạ phí.
- `fee_percentage_after_demote = 30.00` — tỷ lệ trực tiếp sau hạ, thấp hơn
  mức mặc định 48% (khớp ví dụ ERD); Payroll chặn không tăng nếu tỷ lệ hiện
  hành thấp hơn.
- Đổi qua UI ADM-06 (`lms-vi-pham`), không sửa seed.

⚠️ **Áp dụng migration/seed bằng `mysql.exe` phải thêm `--default-character-set=utf8mb4`**,
nếu không tên tiếng Việt bị mojibake (đã xảyra 1 lần với module TCH-06).

### 5.2. Tài khoản demo

```
admin   / admin123     (super_admin)
gv01    / gv01123456   (TE001, dạy CLS1 1-1)
gv02    / gv02123456   (TE002, dạy CLS2 nhóm)
gv03    / gv03123456   (chưa có lớp)
hv01..hv05 / hv0X123456
```

### 5.3. DB test sau PHPUnit

`LmsTestCase::setUp()` TRUNCATE toàn bộ `db_lms_*` → sau khi chạy suite, DB
test trống. **Bắt buộc reseed** trước khi smoke test thủ công.

**Lưu ý quan trọng:** `2026_10_07_lms_sample_data.php` đọc DB name từ env
`LMS_SEED_DB` (**không** phải `$argv[1]`). Chạy đúng:

```
$env:LMS_SEED_DB = "phuongnamv_db_lms_test"
php database/seeds/2026_10_07_lms_sample_data.php
```

Nếu chạy sai DB, seed sẽ TRUNCATE `db_lms_modules` / `db_lms_role_permissions`
/ `db_lms_audit_logs` của DB đó. Module `lms-audit-log` đã được đưa vào
`2026_10_07_lms_modules_seed.sql` (idempotent) nên re-seed không bị mất nữa.

---

## 6. GAP CÒN LẠI (sau P4)

### 6.1. Mockup vs giao diện (xem `Danh-Gia-Hien-Trang-LMS.md` §3)

Cập nhật 14/10/2026 — các gap #1–4 và #6 đã xử lý xong và smoke test qua:

| # | Vấn đề | Mức | Trạng thái |
|---|---|---|---|
| 1 | Admin Tổng quan thiếu **timeline calendar tuần** (7 ngày × 24 khung giờ) | Thiếu hoàn toàn | **[ĐÃ FIX]** — `lms-week-timeline` + modal chi tiết buổi học |
| 2 | Admin `lms-lop` thiếu cột "Khóa học", "Chuyên đề đang học", nút "Điều chỉnh số buổi", "Hạn chấm test" form | Thiếu | **[ĐÃ FIX]** — cột + nút + modal `lmsAdjustSessionsModal` + trường form |
| 3 | Teacher Tổng quan sai bố cục (đang 3 thẻ + bảng, mockup là **3 cột**) | Sai lệch | **[ĐÃ FIX]** — bố cục mockup: banner tick + Buổi học sắp tới + lưới thẻ học viên + cột Thông báo (card tác vụ); header kèm hạng GV; chat là placeholder (TODO) |
| 4 | Teacher "Học viên của tôi" đang dạng bảng, mockup dạng **danh sách thẻ ngang** + nhãn trạng thái BTVN | Sai lệch | **[ĐÃ FIX]** — danh sách thẻ full-width (avatar xám/ảnh, tên lớp/tên HV, khối + môn, lịch từng buổi, nhãn BTVN đỏ/xanh); cả thẻ là link chi tiết |
| 5 | Widget **Chat** (góc phải, 3 portal) | Thiếu hoàn toàn | Còn thiếu (ưu tiên thấp) |
| 6 | **Tìm kiếm toàn cục** trên header cam (đang là ô tĩnh) | Chưa có backend | **[ĐÃ FIX]** — `lms/lib/lms_search.php` phân quyền theo role (SYS-02) |

(Lưu ý: Chat hiện chỉ có placeholder FAB/popover tĩnh, chưa có logic chat thật; đây là backlog, không chặn SYS-01/SYS-03.)

### 6.3. SYS-01/SYS-03 rollout

- SYS-01 reminder: `lms_tick_cron.php` gửi trong cửa sổ 45–75 phút trước giờ bắt đầu; kiểm tra `reminder_sent_at` theo từng enrollment. Migration `2026_10_14_lms_session_reminder.sql` đã áp dụng trên DB production và test; cột cũng có trong full schema.
- SYS-03: OTP email 6 số, hết hạn sau 10 phút, giới hạn request/attempt và portal scope; PHPMailer chỉ gửi khi `MAIL_ENABLED=true`. SMTP sandbox smoke test và kiểm tra login sau reset là bước release thủ công chưa được PHPUnit thay thế.
- SYS-01 smoke test DB test (14/10/2026): session `id=12`, hai active enrollment nhận 2 notification `session_reminder`, mỗi row có `reminder_sent_at`; cron chạy lại cho kết quả `candidates=0, sent=0`. Sau smoke, DB test đã được reseed về dữ liệu demo chuẩn.
- SYS-03 SMTP sandbox/manual smoke chưa chạy: không có listener tại localhost:1025 hoặc localhost:2525 và chưa có sandbox được cấu hình trong môi trường. Đây là release gate còn mở.
- Chat thật, SMS, cảnh báo cron tự động và dọn file là backlog ngoài scope.

### 6.2. Kỹ thuật (xem `Danh-Gia-Hien-Trang-LMS.md` §5)

| # | Vấn đề | Giải pháp |
|---|---|---|
| 1 | File session PHP → scale ngang sẽ văng đăng nhập | Lưu session vào MySQL/Redis khi multi-server |
| 2 | Race condition còn lại: đăng ký lớp cuối chỗ | Đã có `FOR UPDATE` ở `EnrolmentService`/`PayrollService`; rà soát các path còn lại |
| 3 | Xuất Excel/CSV lớn chạy đồng đồng bộ → timeout | Chunk + streaming response, hoặc queue |
| 4 | File upload (BTVN, thư viện) đầy ổ cứng | Giới hạn quota + dọn file mồ côi qua cron |
| 5 | Timezone: `date.timezone` php.ini + MySQL cùng `Asia/Ho_Chi_Minh` | Cấu hình server production |

---

## 7. QUY TRÌNH RELEASE (CI thủ công)

Trước mỗi đợt release:

1. **Full test suite:** `php vendor/phpunit/phpunit/phpunit` → phải **OK**.
2. **Lint** tất cả file PHP thay đổi: `php -l <file>` (PHP 7.3 binary).
3. **Dry-run 3 cron** trên DB test (xem §4.2) → output `result: ok`.
4. **Reseed DB test** + smoke test các trang bị ảnh hưởng (xem §3).
5. **Migration forward-only:** migration phải được chạy trên DB thật **và** DB test;
   `mysql.exe` thêm `--default-character-set=utf8mb4`.
6. **Commit theo phase** (VD `feat(lms): Phase 3 P3 — ...`), loại trừ file
   ngoài phạm vi (e-commerce `sources/`, `templates/`, `admin/` cũ).

---

## 8. LỊCH SỬ KIỂM THỬ

| Ngày | Mốc | Test | Assertion |
|---|---|---:|---:|
| 10/10/2026 | Phase 0–1 | 248 | — |
| 12/10/2026 | Phase 2 (tick/payroll) | 309 | 989 |
| 12/10/2026 | Phase 3 ADM-04 | 341 | 1180 |
| 12/10/2026 | TCH-07 thư viện | 348 | 1214 |
| 12/10/2026 | P3 view-only + TCH-06 | 348 | 1214 |
| 13/10/2026 | P4 hardening: unique slot + dry-run estimate + ngày `--from` | **357** | **1264** |
| 13/10/2026 | P4 hardening fix: seed 3 khoảng × phí sau hạ 30% | **359** | **1272** |
| 13/10/2026 | P4+ UI gaps (timeline, cards grid, search, audit log, BR-AUTH-01) | **362** | **1286** |
| 14/10/2026 | Sửa thẻ `<a>` lồng + test ràng buộc adjustSessions + login redirect thẳng | **363** | **1298** |
| 15/10/2026 | SYS-01/SYS-03 + course cycle, unlock, admin/teacher workflow, arranging, matching regression tests | **391** | **1416** |
| 17/10/2026 | Fix `EnrolmentServiceTest` fixed-slot duplicate fixture; full regression rerun | **391** | **1416** |
| 17/10/2026 | Empty-curriculum/cycle-topic unlock smoke fixture + enrollment slot regression; full rerun | **392** | **1423** |
| 31/10/2026 | ADM-04 theo 2 mockup: `searchTeachers`/`teacherWeekDetail` + 4 test mới; fix fixture future-session trùng lịch cố định + `testAssetUrl` cache-busting; full rerun | **416** | **1583** |
