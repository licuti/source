# TÀI LIỆU PHÁT TRIỂN & VẬN HÀNH HỆ THỐNG LMS MASTERSTUDY

> **Dự án:** LMS MasterStudy — Trung tâm Ngoại ngữ AROMA  
> **Trạng thái hệ thống:** **PRODUCTION SIGN-OFF APPROVED** (100% Remediation Complete)  
> **Ngày cập nhật:** 25/11/2026  
> **Test Suite:** **494 test cases / 2.050+ assertions (100% PASS)**

---

## 1. Giới thiệu Tổng quan

Hệ thống LMS MasterStudy là nền tảng quản lý đào tạo, phân bổ lịch học, quản lý bài tập về nhà, chấm kiểm tra và quyết toán thù lao giáo viên chuyên biệt cho mô hình dạy học 1-1 và lớp nhóm. Hệ thống được tích hợp mở rộng trên nền tảng nguồn hiện tại, nằm độc lập trong thư mục `lms/` với **3 Portal đối xứng** (`admin`, `teacher`, `student`) và cơ sở dữ liệu phân vùng riêng mang tiền tố `db_lms_*`, hoàn toàn không ảnh hưởng đến nghiệp vụ e-commerce cũ.

---

## 2. Cấu trúc Thư mục Tài liệu (`Tai-lieu-phat-trien/`)

Bộ tài liệu được tổ chức theo mô hình phân tầng chuẩn 4 nhóm chức năng kèm kho lưu trữ hình ảnh mockup giao diện:

```
Tai-lieu-phat-trien/
│
├── 01-Tong-Quan-Va-Quy-Trinh/             # Báo cáo tổng thể, quy trình phát triển và hiện trạng
│   ├── 01-Quy_Trinh_Phat_Trien.md          # Quy trình SDLC chuẩn (Hybrid Agile/Waterfall)
│   ├── 02-Danh-Gia-Hien-Trang-LMS.md       # Báo cáo đánh giá hiện trạng & nghiệm thu toàn diện
│   └── mermaid-diagram.svg                 # Sơ đồ kiến trúc tổng thể hệ thống
│
├── 02-Dac-Ta-Yeu-Cau-Nghiep-Vu/           # Đặc tả yêu cầu phần mềm và chi tiết từng phân hệ
│   ├── 01-SRS_MasterStudy.md               # Tài liệu Đặc tả Yêu cầu Phần mềm (SRS v2.1)
│   ├── 02-Giao-Dien-Admin.md               # Đặc tả chi tiết 14 module giao diện Admin LMS
│   ├── 03-Giao-Dien-Teacher.md             # Đặc tả chi tiết 8 module giao diện Giáo viên LMS
│   ├── 04-Giao-Dien-Student.md             # Đặc tả chi tiết 6 module giao diện Học viên LMS
│   ├── 05-Phan-Tich-Nghiep-Vu-Phi-Dich-Vu.md # Phân tích chuyên sâu thù lao giáo viên & Payment Batches
│   ├── 06-Phan-Tich-Module-Chi-Tiet-Hoc-Vien-Teacher.md # Phân tích màn hình lộ trình học viên của GV
│   └── 07-Tai-lieu-phan-tich-Chat-MasterStudy.md # Đặc tả hệ thống Chat nội bộ thời gian thực
│
├── 03-Kien-Truc-Va-Co-So-Du-Lieu/         # Thiết kế kỹ thuật và cơ sở dữ liệu
│   ├── 01-ERD_MasterStudy.md               # Sơ đồ & Đặc tả CSDL ERD v3.0 (Course Cycles, Chat, Batches)
│   └── 02-Huong-Dan-Phat-Trien-Page.md      # Quy chuẩn code Router, Controller, Guard can_edit & ACL
│
├── 04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/   # Kế hoạch test, kết quả kiểm toán và nghiệm thu
│   ├── 01-Test_Plan_MasterStudy.md         # Kế hoạch kiểm thử tự động 494 PHPUnit test cases
│   ├── 02-LMS-Code-Audit-Report.md         # Báo cáo kiểm toán mã nguồn & Phê duyệt Production Sign-off
│   ├── 03-Khao-Sat-Va-Dac-Ta-Thong-Bao-LMS.md # Đặc tả & Nghiệm thu hệ thống thông báo 3 portal
│   └── 04-Phan-Tich-Va-Ke-Hoach-Sua-Luong-Giao-Check-BTVN.md # Phân tích & Kế hoạch sửa luồng Giao – Check BTVN
│
├── README.md                               # Trang mục lục điều hướng trung tâm (Tài liệu này)
│
└── mockups/                                # Kho lưu trữ hình ảnh giao diện & mockup Figma
    ├── admin/                              # Mockup giao diện Quản trị viên (phiên bản chuẩn hóa)
    ├── admin-ver2/                         # Mockup giao diện Quản trị viên (phiên bản cập nhật v2)
    ├── teacher/                            # Mockup giao diện Giáo viên (phiên bản chuẩn hóa)
    ├── teacher-ver2/                       # Mockup giao diện Giáo viên (phiên bản cập nhật v2)
    ├── student/                            # Mockup giao diện Học viên (phiên bản chuẩn hóa)
    ├── student-ver2/                       # Mockup giao diện Học viên (phiên bản cập nhật v2)
    ├── login/                              # Mockup giao diện Đăng nhập & Chọn vai trò
    └── raw-archives/                       # Lưu trữ tệp nén gốc LMS - Admin.zip (7.7 MB)
```

---

## 3. Bản đồ Tra cứu Tài liệu (Document Sitemap)

| STT | Tên tài liệu | Nhóm | Nội dung cốt lõi |
|:---:|---|---|---|
| **1** | [01-Quy_Trinh_Phat_Trien.md](01-Tong-Quan-Va-Quy-Trinh/01-Quy_Trinh_Phat_Trien.md) | Tổng quan | Quy trình phát triển 5 bước (SDLC), phân công RACI, tiêu chuẩn chất lượng. |
| **2** | [02-Danh-Gia-Hien-Trang-LMS.md](01-Tong-Quan-Va-Quy-Trinh/02-Danh-Gia-Hien-Trang-LMS.md) | Tổng quan | Báo cáo đối chiếu hiện trạng, ma trận kiểm thử 3 portal, chứng nhận nghiệm thu. |
| **3** | [01-SRS_MasterStudy.md](02-Dac-Ta-Yeu-Cau-Nghiep-Vu/01-SRS_MasterStudy.md) | Nghiệp vụ | Đặc tả FR/NFR, Business Rules (Tick, Payroll, Lịch học, RBAC Matrix). |
| **4** | [02-Giao-Dien-Admin.md](02-Dac-Ta-Yeu-Cau-Nghiep-Vu/02-Giao-Dien-Admin.md) | Giao diện | Chi tiết từng màn hình Admin: Dashboard, Lớp học, Ghép lớp, Vi phạm, Quyết toán. |
| **5** | [03-Giao-Dien-Teacher.md](02-Dac-Ta-Yeu-Cau-Nghiep-Vu/03-Giao-Dien-Teacher.md) | Giao diện | Màn hình Giáo viên: Lịch tuần 5 màu, Học viên của tôi, Chấm test, Thù lao, Vi phạm. |
| **6** | [04-Giao-Dien-Student.md](02-Dac-Ta-Yeu-Cau-Nghiep-Vu/04-Giao-Dien-Student.md) | Giao diện | Màn hình Học viên: Khóa học, Lịch tuần, Nộp bài tập, Nhận xét tháng, Nội quy. |
| **7** | [05-Phan-Tich-Nghiep-Vu-Phi-Dich-Vu.md](02-Dac-Ta-Yeu-Cau-Nghiep-Vu/05-Phan-Tich-Nghiep-Vu-Phi-Dich-Vu.md) | Nghiệp vụ | Chi tiết nghiệp vụ tính thù lao, thuế TNCN Cam kết 08, Payment Batches. |
| **8** | [06-Phan-Tich-Module-Chi-Tiet-Hoc-Vien-Teacher.md](02-Dac-Ta-Yeu-Cau-Nghiep-Vu/06-Phan-Tich-Module-Chi-Tiet-Hoc-Vien-Teacher.md) | Nghiệp vụ | Phân tích lộ trình học viên, cơ chế gửi duyệt test và mở khóa chuyên đề. |
| **9** | [07-Tai-lieu-phan-tich-Chat-MasterStudy.md](02-Dac-Ta-Yeu-Cau-Nghiep-Vu/07-Tai-lieu-phan-tich-Chat-MasterStudy.md) | Nghiệp vụ | Kiến trúc Chat WebSocket (Workerman), phân quyền chat 1-1 và Ban Giáo vụ. |
| **10** | [01-ERD_MasterStudy.md](03-Kien-Truc-Va-Co-So-Du-Lieu/01-ERD_MasterStudy.md) | CSDL | Thiết kế CSDL v3.0: 30+ bảng `db_lms_*`, Course Cycles, Batches, Chat, Index. |
| **11** | [02-Huong-Dan-Phat-Trien-Page.md](03-Kien-Truc-Va-Co-So-Du-Lieu/02-Huong-Dan-Phat-Trien-Page.md) | Kỹ thuật | Quy chuẩn lập trình Router, Guard `can_edit`, Private File ACL, chống XSS/CSRF. |
| **12** | [01-Test_Plan_MasterStudy.md](04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/01-Test_Plan_MasterStudy.md) | Kiểm thử | Kế hoạch & Danh mục kiểm thử 494 PHPUnit test cases, coverage và failure paths. |
| **13** | [02-LMS-Code-Audit-Report.md](04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/02-LMS-Code-Audit-Report.md) | Kiểm toán | Báo cáo kiểm toán mã nguồn, kết quả xử lý các lỗi và chứng nhận Sign-off. |
| **14** | [03-Khao-Sat-Va-Dac-Ta-Thong-Bao-LMS.md](04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/03-Khao-Sat-Va-Dac-Ta-Thong-Bao-LMS.md) | Kiểm toán | Khảo sát, đặc tả và nghiệm thu hệ thống thông báo chuông trên 3 portal. |
| **15** | [04-Phan-Tich-Va-Ke-Hoach-Sua-Luong-Giao-Check-BTVN.md](04-Kiem-Thu-Va-Kiem-Toan-Chat-Luong/04-Phan-Tich-Va-Ke-Hoach-Sua-Luong-Giao-Check-BTVN.md) | Phân tích | Đối chiếu nghiệp vụ Giao – Check BTVN, chi tiết 9 hạng mục cần sửa & vị trí file. |

---

## 4. Hướng dẫn Dành cho Lập trình viên & Vận hành

### 4.1. Môi trường yêu cầu
- **PHP:** `7.3` (tương thích tối đa với core source hiện tại).
- **Web Server:** Apache 2.4 (hỗ trợ `mod_rewrite` cho clean URL `/lms/<portal>/<alias>/<action>`).
- **Database:** MySQL 5.7+ hoặc 8.0, charset `utf8mb4_unicode_ci`.
- **Database Test:** `phuongnamv_db_lms_test` (dùng riêng cho PHPUnit runner, tự động truncate cô lập).

### 4.2. Chạy Kiểm thử Tự động (PHPUnit)
```powershell
# Chạy toàn bộ test suite (494 test cases)
vendor\bin\phpunit

# Chạy kiểm tra phân quyền Router & Guard can_edit (6 test cases, 65 assertions)
vendor\bin\phpunit tests\TeacherMutationActionsRbacTest.php

# Chạy kiểm tra tính toàn vẹn chu kỳ khóa học Course Cycles (19 test cases)
vendor\bin\phpunit tests\Services\CourseCycleServiceTest.php

# Chạy kiểm tra bảo mật tệp riêng tư ACL (12 test cases)
vendor\bin\phpunit tests\Services\FileAccessServiceTest.php

# Chạy kiểm tra quyết toán thù lao & Concurrency Worker (30 test cases)
vendor\bin\phpunit tests\Services\PayrollServiceTest.php
```

### 4.3. Chạy Tác vụ Định kỳ (Cronjobs)
Hệ thống cung cấp 3 tác vụ tự động tại `database/cron/`:
1. `lms_tick_cron.php`: Chạy mỗi 15 phút (quét phạt trễ nộp báo cáo buổi dạy, trễ chấm bài, nhắc học trước 1 giờ).
2. `lms_session_generate.php`: Chạy hàng ngày lúc 01:00 (tự động sinh buổi học cho 4 tuần tới theo chu kỳ).
3. `lms_payroll_cron.php`: Chạy ngày 1 hàng tháng lúc 00:15 (tổng hợp thù lao, trừ phạt vi phạm, tính thuế TNCN).

---

## 5. Kết luận Nghiệm thu
Hệ thống LMS MasterStudy đã hoàn tất 100% các hạng mục kiểm toán mã nguồn, khắc phục triệt để các rủi ro về tính toàn vẹn dữ liệu, kiểm soát bảo mật tệp tải lên và phân quyền thao tác. Toàn bộ tài liệu kỹ thuật đã được đồng bộ hóa hoàn toàn với mã nguồn thực tế và sẵn sàng cho công tác bàn giao, vận hành môi trường Production.
