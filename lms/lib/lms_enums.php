<?php
/**
 * LMS Enums & Shared Dictionary — Quản lý tập trung các trạng thái, danh mục dùng chung.
 *
 * PHP 7.3 compatible.
 */

class LmsEnum
{
    /** Hạng giáo viên: green (Xanh), gold (Vàng), bronze (Đỏ) */
    const TEACHER_RANKS = array(
        'green'  => array(
            'label'   => 'Xanh',
            'badge'   => 'lms-badge-green',
            'color'   => '#10b981',
            'aliases' => array('green', 'Xanh', 'xanh'),
        ),
        'gold'   => array(
            'label'   => 'Vàng',
            'badge'   => 'lms-badge-gold',
            'color'   => '#f59e0b',
            'aliases' => array('gold', 'Vàng', 'vang'),
        ),
        'bronze' => array(
            'label'   => 'Đỏ',
            'badge'   => 'lms-badge-bronze',
            'color'   => '#ef4444',
            'aliases' => array('bronze', 'Đỏ', 'do', 'Đồng', 'dong'),
        ),
    );

    /** Trạng thái giáo viên */
    const TEACHER_STATUSES = array(
        'active' => array(
            'label'   => 'Đang dạy',
            'badge'   => 'lms-badge-success',
            'color'   => '#10b981',
            'aliases' => array('active', 'Đang dạy', 'dang_day', 'hoat_dong'),
        ),
        'paused' => array(
            'label'   => 'Tạm ngưng',
            'badge'   => 'lms-badge-warning',
            'color'   => '#f59e0b',
            'aliases' => array('paused', 'Tạm ngưng', 'tam_ngung'),
        ),
        'quit'   => array(
            'label'   => 'Đã nghỉ',
            'badge'   => 'lms-badge-danger',
            'color'   => '#ef4444',
            'aliases' => array('quit', 'Đã nghỉ', 'da_nghi'),
        ),
    );

    /** Trạng thái tài khoản người dùng (db_lms_users.status) */
    const USER_STATUSES = array(
        'active' => array(
            'label'   => 'Hoạt động',
            'badge'   => 'lms-badge-success',
            'color'   => '#10b981',
            'aliases' => array('active', 'Hoạt động', 'hoat_dong'),
        ),
        'locked' => array(
            'label'   => 'Đã khoá',
            'badge'   => 'lms-badge-danger',
            'color'   => '#ef4444',
            'aliases' => array('locked', 'Đã khoá', 'khoa'),
        ),
    );

    /** Trạng thái học viên */
    const STUDENT_STATUSES = array(
        'pending_arrange' => array(
            'label'   => 'Đang sắp xếp',
            'badge'   => 'lms-badge-warning',
            'color'   => '#f59e0b',
            'aliases' => array('pending_arrange', 'Chờ xếp lớp', 'cho_xep_lop', 'Đang sắp xếp', 'dang_sap_xep'),
        ),
        'waiting_fee'     => array(
            'label'   => 'Chờ học phí',
            'badge'   => 'lms-badge-info',
            'color'   => '#0ea5e9',
            'aliases' => array('waiting_fee', 'Chờ đóng phí', 'Chờ học phí', 'cho_hoc_phi'),
        ),
        'studying'        => array(
            'label'   => 'Đang học',
            'badge'   => 'lms-badge-success',
            'color'   => '#10b981',
            'aliases' => array('studying', 'Đang học', 'active'),
        ),
        'paused'          => array(
            'label'   => 'Tạm nghỉ',
            'badge'   => 'lms-badge-secondary',
            'color'   => '#64748b',
            'aliases' => array('paused', 'Tạm ngưng', 'Tạm nghỉ', 'tam_nghi'),
        ),
        'quit'            => array(
            'label'   => 'Nghỉ học',
            'badge'   => 'lms-badge-danger',
            'color'   => '#ef4444',
            'aliases' => array('quit', 'Đã nghỉ', 'Nghỉ học', 'nghi_hoc'),
        ),
    );

    /** Giới tính */
    const GENDERS = array(
        'male'   => array(
            'label'   => 'Nam',
            'aliases' => array('male', 'Nam', 'nam'),
        ),
        'female' => array(
            'label'   => 'Nữ',
            'aliases' => array('female', 'Nữ', 'nu'),
        ),
        'other'  => array(
            'label'   => 'Khác',
            'aliases' => array('other', 'Khác', 'khac'),
        ),
    );

    /** Lựa chọn Có / Không (Boolean 1 / 0) */
    const YES_NO = array(
        '1' => array(
            'label'   => 'Có',
            'aliases' => array('1', 1, true, 'Có', 'co', 'yes'),
        ),
        '0' => array(
            'label'   => 'Không',
            'aliases' => array('0', 0, false, 'Không', 'khong', 'no'),
        ),
    );

    /** Hình thức học */
    const LEARNING_TYPES = array(
        'online'  => array(
            'label'   => 'Online',
            'aliases' => array('online', 'Online', 'Trực tuyến', 'truc_tuyen'),
        ),
        'offline' => array(
            'label'   => 'Offline',
            'aliases' => array('offline', 'Offline', 'Trực tiếp', 'truc_tiep'),
        ),
    );

    /** Phân loại tiền tố tài liệu thư viện (ADM-12 / TCH-07) */
    const LIBRARY_CATEGORIES = array(
        'none'     => array(
            'label'   => '-- Không tiền tố --',
            'aliases' => array('none', ''),
        ),
        '[Sách]'   => array(
            'label'   => '[Sách] - Sách / Giáo trình / Link',
            'aliases' => array('[Sách]', 'sach', 'book', 'link'),
        ),
        '[Review]' => array(
            'label'   => '[Review] - Bài review / PDF',
            'aliases' => array('[Review]', 'review', 'pdf'),
        ),
        '[Test]'   => array(
            'label'   => '[Test] - Đề test / Word / Excel',
            'aliases' => array('[Test]', 'test', 'doc', 'xls'),
        ),
        '[Nội bộ]' => array(
            'label'   => '[Nội bộ] - Tài liệu nội bộ',
            'aliases' => array('[Nội bộ]', 'noi_bo', 'internal'),
        ),
    );

    /** Phân loại quyền tải xuống tài liệu thư viện */
    const LIBRARY_DOWNLOADABLE = array(
        '1' => array(
            'label'   => 'Cho phép tải xuống',
            'aliases' => array('1', 1, true, 'yes', 'co'),
        ),
        '0' => array(
            'label'   => 'Không cho phép tải xuống (Chỉ xem)',
            'aliases' => array('0', 0, false, 'no', 'khong'),
        ),
    );

    /** STATE-01: Trạng thái lớp học (db_lms_classes.status) */
    const CLASS_STATUSES = array(
        'arranging' => array(
            'label'   => 'Đang sắp xếp',
            'badge'   => 'lms-badge-warning',
            'color'   => '#f59e0b',
            'aliases' => array('arranging', 'Đang sắp xếp'),
        ),
        'active'    => array(
            'label'   => 'Đang hoạt động',
            'badge'   => 'lms-badge-success',
            'color'   => '#10b981',
            'aliases' => array('active', 'Đang hoạt động'),
        ),
        'paused'    => array(
            'label'   => 'Tạm dừng',
            'badge'   => 'lms-badge-secondary',
            'color'   => '#64748b',
            'aliases' => array('paused', 'Tạm dừng'),
        ),
        'finished'  => array(
            'label'   => 'Đã kết thúc',
            'badge'   => 'lms-badge-info',
            'color'   => '#0ea5e9',
            'aliases' => array('finished', 'Đã kết thúc'),
        ),
        'cancelled' => array(
            'label'   => 'Đã huỷ',
            'badge'   => 'lms-badge-danger',
            'color'   => '#ef4444',
            'aliases' => array('cancelled', 'Đã huỷ'),
        ),
    );

    /** STATE-02: Ma trận chuyển trạng thái hợp lệ cho lớp học */
    const CLASS_STATUS_TRANSITIONS = array(
        'arranging' => array('arranging', 'active', 'paused', 'cancelled'),
        'active'    => array('active', 'paused', 'finished', 'cancelled'),
        'paused'    => array('paused', 'active', 'finished', 'cancelled'),
        'finished'  => array(),
        'cancelled' => array(),
    );

    /** Trạng thái buổi học (db_lms_sessions.status) */
    const SESSION_STATUSES = array(
        'upcoming'       => array('label' => 'Sắp diễn ra',    'badge' => 'lms-badge-info',      'color' => '#0ea5e9'),
        'finished'       => array('label' => 'Đã hoàn thành',  'badge' => 'lms-badge-success',   'color' => '#10b981'),
        'cancelled'      => array('label' => 'Đã huỷ',         'badge' => 'lms-badge-secondary', 'color' => '#64748b'),
        'absent_teacher' => array('label' => 'GV nghỉ',        'badge' => 'lms-badge-danger',    'color' => '#ef4444'),
        'absent_student' => array('label' => 'HV nghỉ',        'badge' => 'lms-badge-warning',   'color' => '#f59e0b'),
    );

    /** Trạng thái khóa học / chu kỳ (db_lms_course_cycles.status) */
    const CYCLE_STATUSES = array(
        'active'    => array('label' => 'Đang học',      'badge' => 'lms-badge-success',   'color' => '#10b981'),
        'completed' => array('label' => 'Đã hoàn thành', 'badge' => 'lms-badge-info',      'color' => '#0ea5e9'),
        'cancelled' => array('label' => 'Đã huỷ',        'badge' => 'lms-badge-secondary', 'color' => '#64748b'),
    );

    /** Trạng thái giao dịch / phí dịch vụ (db_lms_transactions.status) */
    const PAYROLL_STATUSES = array(
        'draft'   => array('label' => 'Chờ duyệt',          'badge' => 'lms-badge-secondary', 'color' => '#64748b'),
        'pending' => array('label' => 'Chờ thanh toán',     'badge' => 'lms-badge-warning',   'color' => '#f59e0b'),
        'paid'    => array('label' => 'Đã thanh toán',      'badge' => 'lms-badge-success',   'color' => '#10b981'),
        'mixed'   => array('label' => 'Thanh toán 1 phần',  'badge' => 'lms-badge-info',      'color' => '#0ea5e9'),
    );

    /** Trạng thái phiên thanh toán (db_lms_payment_batches.status) */
    const PAYMENT_BATCH_STATUSES = array(
        'paid' => array('label' => 'Đã thanh toán', 'badge' => 'lms-badge-success',   'color' => '#10b981'),
        'void' => array('label' => 'Đã hoàn tác',   'badge' => 'lms-badge-secondary', 'color' => '#64748b'),
    );

    /** Trạng thái bài test (db_lms_tests.status) */
    const TEST_STATUSES = array(
        'draft'     => array('label' => 'Bản nháp', 'badge' => 'lms-badge-secondary', 'color' => '#64748b'),
        'published' => array('label' => 'Đã đăng',  'badge' => 'lms-badge-success',   'color' => '#10b981'),
        'closed'    => array('label' => 'Đã đóng',  'badge' => 'lms-badge-danger',    'color' => '#ef4444'),
    );

    /** Trạng thái nộp BTVN (db_lms_session_students.hw_submission_status) */
    const HW_SUBMISSION_STATUSES = array(
        'not_submitted'     => array('label' => 'Chưa nộp BTVN', 'badge' => 'lms-badge-danger',  'color' => '#ef4444'),
        'submitted_on_time' => array('label' => 'Đã nộp đúng hạn', 'badge' => 'lms-badge-success', 'color' => '#10b981'),
        'submitted_late'    => array('label' => 'Đã nộp trễ hạn',  'badge' => 'lms-badge-danger',  'color' => '#ef4444'),
    );

    /** Trạng thái nộp bài test (db_lms_test_submissions.submission_status) */
    const TEST_SUBMISSION_STATUSES = array(
        'not_submitted'     => array('label' => 'Chưa nộp bài',   'badge' => 'lms-badge-secondary', 'color' => '#64748b'),
        'submitted_on_time' => array('label' => 'Đã nộp đúng hạn', 'badge' => 'lms-badge-success',   'color' => '#10b981'),
        'submitted_late'    => array('label' => 'Đã nộp trễ hạn',  'badge' => 'lms-badge-warning',   'color' => '#f59e0b'),
    );

    /** Trạng thái bài nộp BTVN / test */
    const SUBMISSION_STATUSES = array(
        'not_submitted'     => array('label' => 'Chưa nộp',      'badge' => 'lms-badge-secondary', 'color' => '#64748b'),
        'submitted'         => array('label' => 'Đã nộp',        'badge' => 'lms-badge-info',      'color' => '#0ea5e9'),
        'submitted_on_time' => array('label' => 'Nộp đúng hạn',  'badge' => 'lms-badge-success',   'color' => '#10b981'),
        'submitted_late'    => array('label' => 'Nộp muộn',      'badge' => 'lms-badge-warning',   'color' => '#f59e0b'),
        'graded'            => array('label' => 'Đã chấm',       'badge' => 'lms-badge-info',      'color' => '#0ea5e9'),
        'approved'          => array('label' => 'Đã duyệt',      'badge' => 'lms-badge-success',   'color' => '#10b981'),
    );

    /** Trạng thái yêu cầu (db_lms_requests.status) */
    const REQUEST_STATUSES = array(
        'pending'   => array('label' => 'Chờ duyệt', 'badge' => 'lms-badge-warning',   'color' => '#f59e0b'),
        'approved'  => array('label' => 'Đã duyệt',  'badge' => 'lms-badge-success',   'color' => '#10b981'),
        'rejected'  => array('label' => 'Từ chối',   'badge' => 'lms-badge-danger',    'color' => '#ef4444'),
        'cancelled' => array('label' => 'Đã huỷ',    'badge' => 'lms-badge-secondary', 'color' => '#64748b'),
    );

    /**
     * Lấy toàn bộ danh sách định nghĩa theo tên Enum.
     *
     * @param string $enumName
     * @return array
     */
    public static function get($enumName)
    {
        switch ($enumName) {
            case 'teacher_ranks':
            case 'teacher_rank':
            case 'rank':
                return self::TEACHER_RANKS;

            case 'teacher_statuses':
            case 'teacher_status':
                return self::TEACHER_STATUSES;

            case 'student_statuses':
            case 'student_status':
                return self::STUDENT_STATUSES;

            case 'genders':
            case 'gender':
                return self::GENDERS;

            case 'yes_no':
            case 'boolean':
                return self::YES_NO;

            case 'learning_types':
            case 'learning_type':
                return self::LEARNING_TYPES;

            case 'library_categories':
            case 'library_category':
                return self::LIBRARY_CATEGORIES;

            case 'library_downloadable':
                return self::LIBRARY_DOWNLOADABLE;

            case 'class_statuses':
            case 'class_status':
                return self::CLASS_STATUSES;

            case 'session_statuses':
            case 'session_status':
                return self::SESSION_STATUSES;

            case 'cycle_statuses':
            case 'cycle_status':
                return self::CYCLE_STATUSES;

            case 'payroll_statuses':
            case 'payroll_status':
                return self::PAYROLL_STATUSES;

            case 'payment_batch_statuses':
            case 'payment_batch_status':
                return self::PAYMENT_BATCH_STATUSES;

            case 'test_statuses':
            case 'test_status':
                return self::TEST_STATUSES;

            case 'user_statuses':
            case 'user_status':
                return self::USER_STATUSES;

            case 'hw_submission_statuses':
            case 'hw_submission_status':
                return self::HW_SUBMISSION_STATUSES;

            case 'test_submission_statuses':
            case 'test_submission_status':
                return self::TEST_SUBMISSION_STATUSES;

            case 'submission_statuses':
            case 'submission_status':
                return self::SUBMISSION_STATUSES;

            case 'request_statuses':
            case 'request_status':
                return self::REQUEST_STATUSES;

            default:
                return array();
        }
    }

    /**
     * Lấy định nghĩa chi tiết (label, badge, color, aliases) của 1 giá trị.
     *
     * @param string $enumName
     * @param mixed  $key
     * @return array|null
     */
    public static function definition($enumName, $key)
    {
        $defs = self::get($enumName);
        if (empty($defs) || $key === null || $key === '') {
            return null;
        }
        $str = (string) $key;
        if (isset($defs[$str])) {
            return $defs[$str];
        }
        $normalized = self::normalize($enumName, $key, null);
        if ($normalized !== null && isset($defs[$normalized])) {
            return $defs[$normalized];
        }
        return null;
    }

    /**
     * Kiểm tra giá trị có thuộc domain enum không.
     *
     * @param string $enumName
     * @param mixed  $value
     * @return bool
     */
    public static function isValid($enumName, $value)
    {
        if (!is_string($value) && !is_int($value)) {
            return false;
        }
        $defs = self::get($enumName);
        return isset($defs[(string) $value]);
    }

    /**
     * Kiểm tra chuyển trạng thái lớp học theo transition matrix (STATE-02).
     *
     * @param string $from
     * @param string $to
     * @return bool
     */
    public static function canTransitionClassStatus($from, $to)
    {
        $from = (string) $from;
        $to   = (string) $to;
        if (!isset(self::CLASS_STATUS_TRANSITIONS[$from])) {
            return false;
        }
        return in_array($to, self::CLASS_STATUS_TRANSITIONS[$from], true);
    }

    /**
     * Lấy mảng key => label dùng cho dropdown select.
     *
     * @param string $enumName
     * @return array
     */
    public static function options($enumName)
    {
        $defs = self::get($enumName);
        $opts = array();
        foreach ($defs as $key => $meta) {
            $opts[$key] = isset($meta['label']) ? $meta['label'] : (string) $key;
        }
        return $opts;
    }

    /**
     * Lấy nhãn hiển thị của 1 giá trị.
     *
     * @param string $enumName
     * @param mixed  $key
     * @param string $default
     * @return string
     */
    public static function label($enumName, $key, $default = '')
    {
        $key = self::normalize($enumName, $key);
        $defs = self::get($enumName);
        if (isset($defs[$key]['label'])) {
            return $defs[$key]['label'];
        }
        return $default !== '' ? $default : (string) $key;
    }

    /**
     * Chuẩn hoá input về key chuẩn lưu database.
     *
     * @param string $enumName
     * @param mixed  $value
     * @param string $default
     * @return string
     */
    public static function normalize($enumName, $value, $default = '')
    {
        $defs = self::get($enumName);
        if (empty($defs) || $value === null || $value === '') {
            return $default;
        }

        $str = (string) $value;
        if (isset($defs[$str])) {
            return $str;
        }

        // Tìm qua aliases
        $lower = mb_strtolower(trim($str), 'UTF-8');
        foreach ($defs as $k => $meta) {
            if (isset($meta['aliases']) && is_array($meta['aliases'])) {
                foreach ($meta['aliases'] as $alias) {
                    if (mb_strtolower((string) $alias, 'UTF-8') === $lower) {
                        return (string) $k;
                    }
                }
            }
        }

        return $default !== '' ? $default : $str;
    }

    /**
     * Lấy mã màu của 1 giá trị enum.
     *
     * @param string $enumName
     * @param mixed  $key
     * @param string $default
     * @return string
     */
     public static function color($enumName, $key, $default = '#64748b')
     {
         $key = self::normalize($enumName, $key);
         $defs = self::get($enumName);
         if (isset($defs[$key]['color'])) {
             return $defs[$key]['color'];
         }
         return $default;
     }

    /**
     * Render badge HTML.
     *
     * @param string $enumName
     * @param mixed  $key
     * @return string
     */
    public static function badge($enumName, $key)
    {
        $key = self::normalize($enumName, $key);
        $defs = self::get($enumName);
        if (!isset($defs[$key])) {
            return '<span>' . htmlspecialchars((string) $key, ENT_QUOTES, 'UTF-8') . '</span>';
        }

        $meta = $defs[$key];
        $label = htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8');
        $badgeClass = isset($meta['badge']) ? $meta['badge'] : 'lms-badge-secondary';

        return '<span class="lms-badge ' . htmlspecialchars($badgeClass, ENT_QUOTES, 'UTF-8') . '">' . $label . '</span>';
    }
}

// Global helper wrappers
if (!function_exists('lms_enum_options')) {
    function lms_enum_options($enumName) {
        return LmsEnum::options($enumName);
    }
}
if (!function_exists('lms_enum_label')) {
    function lms_enum_label($enumName, $key, $default = '') {
        return LmsEnum::label($enumName, $key, $default);
    }
}
if (!function_exists('lms_enum_color')) {
    function lms_enum_color($enumName, $key, $default = '#64748b') {
        return LmsEnum::color($enumName, $key, $default);
    }
}
if (!function_exists('lms_enum_normalize')) {
    function lms_enum_normalize($enumName, $value, $default = '') {
        return LmsEnum::normalize($enumName, $value, $default);
    }
}
if (!function_exists('lms_enum_badge')) {
    function lms_enum_badge($enumName, $key) {
        return LmsEnum::badge($enumName, $key);
    }
}
