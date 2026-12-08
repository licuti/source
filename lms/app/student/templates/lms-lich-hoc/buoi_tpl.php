<?php
/**
 * Student — Chi tiết buổi học & Nộp BTVN.
 * Tham khảo thiết kế: Tai-lieu-phat-trien/student-ver2/Trang Chi tiết buổi học.png
 *
 * Data do source chuẩn bị: $session, $alias, $weekMonday.
 * Lưu ý:
 * - Card 1 (Lesson Summary & BTVN): chỉ hiển thị thông tin cho học viên (không có nút Cập nhật).
 * - Card 2 (Bài tập về nhà): học viên nộp BTVN; phần "Nhận xét của giáo viên" hiển thị
 *   ngay sau khi giáo viên gửi bài chấm (không cần Admin duyệt trước — BTVN-03).
 *
 * PHP 7.3 compatible.
 */
?>
<?php
$csrf = lms_csrf_token();
$isFuture = !empty($session['is_future']);
$hasSummary = !empty($session['lesson_summary']);
$hasHw = !empty($session['hw_content']);
$isGraded = !empty($session['graded']);
$isSubmitted = !empty($session['hw_submitted_at']);
$feedbackApproved = !empty($session['feedback_approved']);

$existingHwFiles = (!empty($session['hw_submission_files']) && is_array($session['hw_submission_files']))
    ? $session['hw_submission_files']
    : array();
$feedbackFiles = (!empty($session['teacher_feedback_files']) && is_array($session['teacher_feedback_files']))
    ? $session['teacher_feedback_files']
    : array();

$maxHwFiles = \Lms\StudentCourseService::MAX_FILES;
// BTVN-09 (Phase 3): Chỉ khoá khi buổi học chưa diễn ra; sau khi GV chấm vẫn mở khung nộp bài sửa
$hwLocked = $isFuture;
$hwEntries = isset($session['homework_entries']) && is_array($session['homework_entries'])
    ? $session['homework_entries']
    : array();
$hasRevisionPending = !empty($session['has_revision_pending']);
$hwSubStatus = isset($session['hw_submission_status']) ? (string) $session['hw_submission_status'] : '';

$subRoundCount = 0;
$round1Text = '';
foreach ($hwEntries as $he) {
    if (isset($he['entry_type']) && (string) $he['entry_type'] === 'submission') {
        $subRoundCount++;
        if ((int) $he['round_no'] === 1 && !empty($he['content'])) {
            $round1Text = (string) $he['content'];
        }
    }
}
$nextSubRound = max(1, $subRoundCount) + 1;
$classUrl = lms_url('lms-khoa-hoc', 'lop', array('class_id' => (int) $session['class_id']));
?>

<div class="lms-topic-detail-view">
    <!-- Header: Tên khóa học + Link Xem tất cả -->
    <div class="lms-page-head">
        <h1 class="lms-page-title mb-0">
            <a href="<?= e($classUrl) ?>">
                <?= e((string) $session['class_name']) ?>
            </a>
        </h1>
        <a href="<?= e($classUrl) ?>" class="lms-view-all-link">
            Xem tất cả <i class="fa-solid fa-chevron-right ms-1"></i>
        </a>
    </div>

    <!-- ===================== Section 1: Lesson Summary & BTVN ===================== -->
    <div class="lms-section-accordion mb-4">
        <div class="lms-section-header" data-bs-toggle="collapse" data-bs-target="#collapseStudentLessonSummary" aria-expanded="true">
            <h5 class="lms-section-title mb-0">
                <i class="fa-solid fa-chevron-up me-2 lms-toggle-arrow"></i>Lesson Summary &amp; BTVN
            </h5>
        </div>

        <div id="collapseStudentLessonSummary" class="collapse show mt-3">
            <div class="lms-session-card-v2">
                <div class="lms-session-card-header d-flex align-items-center justify-content-between"
                     role="button"
                     data-bs-toggle="collapse"
                     data-bs-target="#student-buoi-card-collapse"
                     aria-expanded="true"
                     aria-controls="student-buoi-card-collapse">
                    <div class="fw-bold">
                        <i class="fa-regular fa-calendar-days me-2"></i>Buổi học <?= e(lmlh_session_title($session)) ?>
                    </div>
                    <i class="fa-solid fa-chevron-up text-muted lms-toggle-arrow"></i>
                </div>

                <div id="student-buoi-card-collapse" class="collapse show">
                    <div class="lms-session-card-body mt-2">
                    <?php if ($isFuture && !$hasSummary && !$hasHw): ?>
                        <div class="lms-session-future-notice text-danger fst-italic py-4 text-center">
                            Chưa diễn ra
                        </div>
                    <?php else: ?>
                        <!-- Pill 1: Chuyên đề -->
                        <div class="lms-session-pill">
                            <i class="fa-regular fa-file-lines me-2 text-muted"></i>
                            <div>
                                <div class="lms-pill-label">Chọn các chuyên đề *</div>
                                <div class="lms-pill-value">
                                    <?= !empty($session['topic_names']) ? e(implode(', ', $session['topic_names'])) : 'Chưa chọn chuyên đề' ?>
                                </div>
                            </div>
                        </div>

                        <!-- Pill 2: BTVN -->
                        <div class="lms-session-pill">
                            <i class="fa-regular fa-file-lines me-2 text-muted"></i>
                            <div>
                                <div class="lms-pill-label">BTVN:</div>
                                <div class="lms-pill-value">
                                    <?= $hasHw ? nl2br(e((string) $session['hw_content'])) : 'Chưa có BTVN' ?>
                                </div>
                            </div>
                        </div>

                        <!-- Pill 3: Hạn nộp -->
                        <div class="lms-session-pill">
                            <i class="fa-regular fa-clock me-2 text-muted"></i>
                            <div>
                                <div class="lms-pill-label">Hạn nộp:</div>
                                <div class="lms-pill-value<?= !empty($session['deadline_overdue']) ? ' text-danger' : '' ?>">
                                    <?= !empty($session['deadline_label']) ? e($session['deadline_label']) : 'Chưa có hạn nộp' ?>
                                </div>
                            </div>
                        </div>

                        <!-- Pill 4: Nhận xét buổi học -->
                        <div class="lms-session-pill">
                            <i class="fa-regular fa-comment-dots me-2 text-muted"></i>
                            <div>
                                <div class="lms-pill-label">Nhận xét buổi học:</div>
                                <div class="lms-pill-value">
                                    <?= $hasSummary ? nl2br(e((string) $session['lesson_summary'])) : 'Chưa có nhận xét' ?>
                                </div>
                            </div>
                        </div>

                        <!-- Pill 5: Tệp đính kèm -->
                        <div class="lms-session-pill mb-0">
                            <i class="fa-solid fa-paperclip me-2 text-muted"></i>
                            <div class="flex-grow-1 min-w-0">
                                <div class="lms-pill-label mb-1">Tệp đính kèm:</div>
                                <div class="lms-pill-value">
                                    <?php lms_component('file_grid', array(
                                        'files' => !empty($session['hw_attached_files']) ? $session['hw_attached_files'] : array(),
                                        'empty' => 'Trống',
                                    )); ?>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ===================== Section 2: Bài tập về nhà ===================== -->
    <div class="lms-panel lms-test-section mb-4" id="btvn">
        <div class="lms-panel-head" data-bs-toggle="collapse" data-bs-target="#collapseStudentHw" aria-expanded="true">
            <div class="lms-panel-head-main">
                <i class="fa-solid fa-chevron-up lms-test-chevron"></i>
                <h5 class="lms-panel-title mb-0">Bài tập về nhà</h5>
                <?php if ($subRoundCount > 1): ?>
                    <span class="small text-muted ms-2">· <?= (int) $subRoundCount ?> đợt nộp</span>
                <?php endif; ?>
            </div>
            <div class="lms-test-header-status">
                <?php if ($hasRevisionPending): ?>
                    <span class="lms-badge lms-badge-warning">Chờ GV xem bài sửa</span>
                <?php elseif ($isGraded): ?>
                    <span class="lms-badge lms-badge-success">Đã chấm</span>
                <?php elseif ($isSubmitted): ?>
                    <span class="lms-badge lms-badge-info">Đã nộp bài</span>
                <?php endif; ?>
            </div>
        </div>

        <div id="collapseStudentHw" class="collapse show">
            <div class="lms-panel-body">
                <?php if ($hwLocked): ?>
                    <div class="text-danger fst-italic">Buổi học chưa diễn ra, chưa mở nộp bài tập về nhà.</div>
                <?php elseif (!$isGraded): ?>
                    <!-- Lượt 1 (chưa chấm): 1 form gọn chuẩn ver2 gồm lời nhắn + tệp đính kèm -->
                    <h6 class="fw-bold fs-5 mb-3">Bài nộp của học sinh</h6>
                    <form method="post" action="<?= e(lms_url('lms-khoa-hoc', 'nop-btvn')) ?>"
                          enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="session_id" value="<?= e((int) $session['id']) ?>">
                        <input type="hidden" name="back" value="buoi">

                        <div class="lms-hw-compose-box p-3">
                            <textarea class="form-control border-0 shadow-none p-0 mb-3"
                                      name="submission_text"
                                      rows="2"
                                      placeholder="Nhập nội dung lời nhắn cho giáo viên (VD: Con nộp bài ạ)..."><?= e($round1Text) ?></textarea>

                            <?php lms_component('form/file_upload', array(
                                'name'                  => 'hw_files[]',
                                'id'                    => 'hw_files_' . (int) $session['id'],
                                'existing'              => $existingHwFiles,
                                'max_files'             => max(0, $maxHwFiles - count($existingHwFiles)),
                                'max_total'             => $maxHwFiles,
                                'max_size_mb'           => 50,
                                'allow_remove_existing' => true,
                                'remove_name'           => 'remove_hw_files[]',
                                'required'              => false,
                                'replace_hint'          => !empty($existingHwFiles) ? 'Nhấn dấu × để bỏ tệp hoặc chọn thêm (tối đa ' . $maxHwFiles . ' tệp).' : '',
                                'browse_text'           => 'chọn tệp bài làm',
                            )); ?>
                        </div>

                        <div class="lms-form-footer mt-3">
                            <div class="lms-form-note">
                                <?php if (!empty($session['deadline_text'])): ?>
                                    <span class="text-danger fst-italic"><?= e($session['deadline_text']) ?></span>
                                <?php elseif (!empty($session['deadline_label'])): ?>
                                    <span class="text-danger fst-italic">Hạn nộp: <?= e($session['deadline_label']) ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="lms-test-action">
                                <?php lms_component('button', array(
                                    'type'    => 'submit',
                                    'label'   => $isSubmitted ? 'Cập nhật bài nộp' : 'Nộp bài',
                                    'variant' => 'primary',
                                    'size'    => 'md',
                                    'class'   => 'px-4',
                                )); ?>
                            </div>
                        </div>
                    </form>
                <?php else: ?>
                    <!-- Đã chấm lượt 1: Hiển thị luồng trao đổi (Thread) + khung Nộp bài sửa ở cuối -->
                    <?php lms_component('homework_thread', array(
                        'entries'              => $hwEntries,
                        'viewer_role'          => 'student',
                        'viewer_user_id'       => isset($studentId) ? (int) $studentId : 0,
                        'can_edit_entry'       => false,
                        'session_id'           => (int) $session['id'],
                        'hw_submission_status' => $hwSubStatus,
                        'empty_text'           => 'Chưa có bài nộp nào.',
                    )); ?>

                    <div class="mt-4 pt-3 border-top">
                        <div class="lms-hwt-compose-title">Nộp bài sửa (Lần <?= (int) $nextSubRound ?>)</div>
                        <form method="post" action="<?= e(lms_url('lms-khoa-hoc', 'nop-btvn')) ?>"
                              enctype="multipart/form-data">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="session_id" value="<?= e((int) $session['id']) ?>">
                            <input type="hidden" name="back" value="buoi">

                            <div class="lms-hw-compose-box p-3">
                                <textarea class="form-control border-0 shadow-none p-0 mb-3"
                                          name="submission_text"
                                          rows="2"
                                          placeholder="Nhập lời nhắn cho giáo viên (VD: Con nộp bài sửa ạ)..."></textarea>

                                <?php lms_component('form/file_upload', array(
                                    'name'                  => 'hw_files[]',
                                    'id'                    => 'hw_revision_files_' . (int) $session['id'],
                                    'existing'              => array(),
                                    'max_files'             => $maxHwFiles,
                                    'max_total'             => $maxHwFiles,
                                    'max_size_mb'           => 50,
                                    'allow_remove_existing' => false,
                                    'required'              => false,
                                    'browse_text'           => 'chọn tệp bài sửa',
                                )); ?>
                            </div>

                            <div class="lms-form-footer mt-3">
                                <div class="lms-form-note small text-muted fst-italic">
                                    <?php if (!empty($session['hw_submitted_at'])): ?>
                                        Lượt đầu đã nộp lúc <?= e(date('H:i d/m/Y', strtotime((string) $session['hw_submitted_at']))) ?>. Bạn có thể nộp thêm bài sửa bất kỳ lúc nào.
                                    <?php else: ?>
                                        Bạn có thể nộp thêm bài sửa bất kỳ lúc nào.
                                    <?php endif; ?>
                                </div>
                                <div class="lms-test-action">
                                    <?php lms_component('button', array(
                                        'type'    => 'submit',
                                        'label'   => 'GỬI BÀI SỬA',
                                        'variant' => 'primary',
                                        'size'    => 'md',
                                        'class'   => 'px-4',
                                    )); ?>
                                </div>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
