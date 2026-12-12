<?php
/**
 * Teacher — Chi tiết buổi học (Lesson Summary & BTVN + Chấm bài tập về nhà).
 * Tham khảo thiết kế: Tai-lieu-phat-trien/teacher-ver2/Trang Chi tiết buổi học.png
 *
 * Data do source chuẩn bị: $session, $students, $summaryLocked, $deadlineLabel,
 * $weekMonday, $canEdit, $headerTitle, $backUrl.
 *
 * PHP 7.3 compatible.
 */
?>
<?php
$csrf = lms_csrf_token();
$attachedFiles = \Lms\UserService::decodeJsonArray(
    isset($session['hw_attached_files']) ? $session['hw_attached_files'] : array()
);
$dl = isset($session['hw_deadline']) ? (string) $session['hw_deadline'] : '';
$dlValue = $dl !== '' ? date('Y-m-d\TH:i', strtotime($dl)) : '';
$summaryLate = isset($summaryLate) ? (bool) $summaryLate : false;
$submittedOnTime = isset($submittedOnTime) ? (bool) $submittedOnTime : false;
$readonlySummary = !$canEdit;
$hasHwDeadlineRule = isset($session['hw_deadline_time']) && trim((string) $session['hw_deadline_time']) !== '';
$hwTimeRaw = $hasHwDeadlineRule ? substr((string) $session['hw_deadline_time'], 0, 5) : '12:00';
$hwTimeDisplay = ($hwTimeRaw === '12:00') ? '12:00 trưa' : $hwTimeRaw;
$selectedTopicIds = isset($session['topic_ids']) && is_array($session['topic_ids'])
    ? array_map('intval', $session['topic_ids'])
    : array();
if (empty($selectedTopicIds) && !empty($session['topic_id'])) {
    $selectedTopicIds = array((int) $session['topic_id']);
}
?>

<div class="lms-topic-detail-view">
    <!-- Header: Tên học sinh / lớp + Link Xem tất cả -->
    <div class="lms-page-head">
        <h1 class="lms-page-title mb-0">
            <a href="<?= e($backUrl) ?>">
                <?= e($headerTitle) ?>
            </a>
        </h1>
        <a href="<?= e($backUrl) ?>" class="lms-view-all-link">
            Xem tất cả <i class="fa-solid fa-chevron-right ms-1"></i>
        </a>
    </div>

    <!-- ===================== Section 1: Lesson Summary & BTVN ===================== -->
    <div class="lms-section-accordion mb-4">
        <div class="lms-section-header" data-bs-toggle="collapse" data-bs-target="#collapseTeacherSummary" aria-expanded="true">
            <h5 class="lms-section-title mb-0">
                <i class="fa-solid fa-chevron-up me-2 lms-toggle-arrow"></i>Lesson Summary &amp; BTVN
            </h5>
        </div>

        <div id="collapseTeacherSummary" class="collapse show mt-3">
            <div class="lms-session-card-v2">
                <div class="lms-session-card-header d-flex align-items-center justify-content-between"
                     role="button"
                     data-bs-toggle="collapse"
                     data-bs-target="#teacher-buoi-card-collapse"
                     aria-expanded="true"
                     aria-controls="teacher-buoi-card-collapse">
                    <div class="fw-bold d-flex align-items-center">
                        <i class="fa-regular fa-calendar-days me-2"></i>Buổi học <?= e(lmld_session_title($session)) ?>
                        <?php if (!empty($session['is_summary_late'])): ?>
                            <span class="badge bg-warning text-dark ms-2"><i class="fa-solid fa-triangle-exclamation me-1"></i>Đã giao bài trễ</span>
                        <?php endif; ?>
                    </div>
                    <i class="fa-solid fa-chevron-up text-muted lms-toggle-arrow"></i>
                </div>

                <div id="teacher-buoi-card-collapse" class="collapse show">
                    <div class="lms-session-card-body mt-2">
                    <form method="post" action="<?= e(lms_url($alias, 'luu-buoi', array('id' => (int) $session['id'], 'week' => $weekMonday, 'from' => (isset($from) ? $from : '')))) ?>"
                          enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="session_id" value="<?= e((int) $session['id']) ?>">
                        <input type="hidden" name="from" value="<?= e(isset($from) ? $from : '') ?>">

                        <!-- Pill 1: Chọn các chuyên đề * -->
                        <div class="lms-session-pill">
                            <i class="fa-regular fa-file-lines me-2 text-muted"></i>
                            <div class="flex-grow-1 min-w-0">
                                <div class="lms-pill-label">Chọn các chuyên đề *</div>
                                <select class="form-select select2-multiple lms-pill-input" name="topic_ids[]" multiple
                                        data-placeholder="Chọn các chuyên đề *" <?= $readonlySummary ? 'disabled' : '' ?>>
                                    <?php foreach ($session['topics'] as $t): ?>
                                        <option value="<?= e((int) $t['id']) ?>"<?= lms_in_selected((int) $t['id'], $selectedTopicIds) ?>>
                                            <?= e((string) $t['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <!-- Pill 2: BTVN -->
                        <div class="lms-session-pill">
                            <i class="fa-regular fa-file-lines me-2 text-muted"></i>
                            <div class="flex-grow-1 min-w-0">
                                <div class="lms-pill-label">BTVN:</div>
                                <textarea class="form-control lms-pill-input" name="hw_content" rows="2"
                                          placeholder="Nhập nội dung BTVN..." <?= $readonlySummary ? 'readonly' : '' ?>><?= e((string) (isset($session['hw_content']) ? $session['hw_content'] : '')) ?></textarea>
                            </div>
                        </div>

                        <!-- Pill 3: Hạn nộp -->
                        <div class="lms-session-pill">
                            <i class="fa-regular fa-clock me-2 text-muted"></i>
                            <div class="flex-grow-1 min-w-0">
                                <div class="lms-pill-label">Hạn nộp:</div>
                                <input type="datetime-local" class="form-control lms-pill-input" name="hw_deadline"
                                       value="<?= e($dlValue) ?>" <?= $readonlySummary ? 'readonly' : '' ?>>
                            </div>
                        </div>

                        <!-- Pill 4: Nhận xét buổi học -->
                        <div class="lms-session-pill">
                            <i class="fa-regular fa-comment-dots me-2 text-muted"></i>
                            <div class="flex-grow-1 min-w-0">
                                <div class="lms-pill-label">Nhận xét buổi học:</div>
                                <textarea class="form-control lms-pill-input" name="lesson_summary" rows="3"
                                          placeholder="Nhập nhận xét buổi học..." <?= $readonlySummary ? 'readonly' : '' ?>><?= e((string) (isset($session['lesson_summary']) ? $session['lesson_summary'] : '')) ?></textarea>
                            </div>
                        </div>

                        <!-- Pill 5: Tệp đính kèm -->
                        <div class="lms-session-pill mb-0">
                            <i class="fa-solid fa-paperclip me-2 text-muted"></i>
                            <div class="flex-grow-1 min-w-0">
                                <div class="lms-pill-label mb-1">Tệp đính kèm:</div>
                                <?php if ($readonlySummary): ?>
                                    <div class="lms-pill-value">
                                        <?php lms_component('file_grid', array(
                                            'files' => $attachedFiles,
                                            'empty' => 'Trống',
                                        )); ?>
                                    </div>
                                <?php else: ?>
                                    <?php lms_component('form/file_upload', array(
                                        'name' => 'hw_files[]',
                                        'id' => 'lmld-hw-files',
                                        'existing' => $attachedFiles,
                                        'max_files' => max(0, 50 - count($attachedFiles)),
                                        'max_total' => 50,
                                        'max_size_mb' => 50,
                                        'allow_remove_existing' => true,
                                        'remove_name' => 'remove_hw_files[]',
                                        'browse_text' => 'chọn tệp đính kèm',
                                    )); ?>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="lms-form-footer mt-3">
                            <?php if (!empty($session['is_summary_late'])): ?>
                                <div class="lms-form-note text-warning d-flex align-items-center mb-2">
                                    <i class="fa-solid fa-triangle-exclamation me-2"></i>
                                    <span><strong>Buổi học đã giao bài trễ:</strong> Buổi học này đã được giao bài sau thời hạn quy định (sau <?= e($hwTimeDisplay) ?> ngày kế tiếp) và hệ thống đã ghi nhận 1 tick vi phạm. Bạn vẫn có thể chỉnh sửa nội dung bài học/BTVN khi cần.</span>
                                </div>
                            <?php elseif ($submittedOnTime): ?>
                                <div class="lms-form-note text-success d-flex align-items-center mb-2">
                                    <i class="fa-regular fa-circle-check me-2"></i>
                                    <span><strong>Đã giao bài đúng hạn</strong> (lúc <?= e(date('H:i d/m/Y', strtotime((string) $session['summary_submitted_at']))) ?>). Bạn có thể chỉnh sửa hoặc bổ sung nội dung bài học/BTVN khi cần mà không bị ghi nhận vi phạm.</span>
                                </div>
                            <?php elseif (!$hasHwDeadlineRule): ?>
                                <div class="lms-form-note text-muted fst-italic mb-2">
                                    <i class="fa-regular fa-circle-check me-1 text-success"></i>Lớp học này không áp dụng hạn giao bài bắt buộc. Bạn có thể cập nhật nội dung bài học và giao BTVN bất cứ lúc nào mà không bị phạt vi phạm.
                                </div>
                            <?php elseif ($summaryLate): ?>
                                <div class="lms-form-note text-warning d-flex align-items-center mb-2">
                                    <i class="fa-solid fa-triangle-exclamation me-2"></i>
                                    <span><strong>Đã quá hạn giao bài (sau <?= e($hwTimeDisplay) ?> ngày kế tiếp):</strong> Bạn vẫn có thể giao bài để học sinh có tài liệu học, hệ thống sẽ tự động ghi nhận 1 tick vi phạm giao bài trễ.</span>
                                </div>
                            <?php else: ?>
                                <div class="lms-form-note text-muted fst-italic mb-2">
                                    <i class="fa-regular fa-clock me-1"></i>Hạn giao bài chuẩn: trước <?= e($hwTimeDisplay) ?> ngày kế tiếp buổi học<?= $deadlineLabel !== '' ? ' (' . e($deadlineLabel) . ')' : '' ?>. Sau thời gian này, hệ thống sẽ tự động ghi nhận 1 tick vi phạm giao bài trễ.
                                </div>
                            <?php endif; ?>
                            <?php if ($canEdit): ?>
                                <div class="lms-test-action">
                                    <?php lms_component('button', array(
                                        'type' => 'submit',
                                        'label' => 'Cập nhật',
                                        'variant' => ($summaryLate || !empty($session['is_summary_late'])) ? 'warning' : 'primary',
                                        'size' => 'md',
                                        'class' => 'px-4',
                                    )); ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ===================== Section 2: Bài tập về nhà (BTVN-09 Thread) ===================== -->
    <?php
    $isGroupStudents = count($students) > 1;
    $gradeActionUrl = lms_url($alias, 'cham-btvn', array(
        'id'   => (int) $session['id'],
        'week' => $weekMonday,
        'from' => (isset($from) ? $from : ''),
    ));
    $editEntryActionUrl = lms_url($alias, 'sua-cham-btvn', array(
        'id'   => (int) $session['id'],
        'week' => $weekMonday,
        'from' => (isset($from) ? $from : ''),
    ));
    $viewerTeacherId = isset($teacherId) ? (int) $teacherId : 0;

    // Phân loại trạng thái từng học viên cho bộ lọc lớp nhóm & chọn mặc định mở
    $cntPending = 0;
    $cntGraded  = 0;
    $cntNotSub  = 0;
    $firstOpenStudentIdx = 0;
    $foundFirstPending = false;
    foreach ($students as $sIdx => $stItem) {
        $stSubmitted = !empty($stItem['hw_submitted_at']);
        $stGradedOnce = !empty($stItem['hw_graded_at']);
        $stStatus = isset($stItem['status']) ? (string) $stItem['status'] : '';
        $stNeedsGrade = ($stSubmitted && !$stGradedOnce) || ($stGradedOnce && $stStatus === 'submitted');
        if ($stNeedsGrade) {
            $cntPending++;
            if (!$foundFirstPending) {
                $firstOpenStudentIdx = $sIdx;
                $foundFirstPending = true;
            }
        } elseif ($stGradedOnce) {
            $cntGraded++;
        } else {
            $cntNotSub++;
        }
    }
    ?>
    <div class="lms-panel lms-test-section mb-4" id="btvn" data-hwt-group-root>
        <div class="lms-panel-head" data-bs-toggle="collapse" data-bs-target="#collapseTeacherHw" aria-expanded="true">
            <div class="lms-panel-head-main">
                <i class="fa-solid fa-chevron-up lms-test-chevron"></i>
                <h5 class="lms-panel-title mb-0">Bài tập về nhà</h5>
                <?php if ($isGroupStudents): ?>
                    <span class="small text-muted ms-2">· <?= count($students) ?> học viên</span>
                <?php endif; ?>
            </div>
            <?php if (!$isGroupStudents && !empty($students[0])): ?>
                <?php
                $st0 = $students[0];
                $st0Sub = !empty($st0['hw_submitted_at']);
                $st0GradedOnce = !empty($st0['hw_graded_at']);
                $st0Status = isset($st0['status']) ? (string) $st0['status'] : '';
                ?>
                <div class="lms-test-header-status">
                    <?php if ($st0GradedOnce && $st0Status === 'submitted'): ?>
                        <span class="lms-badge lms-badge-warning">Có bài sửa mới</span>
                    <?php elseif ($st0GradedOnce): ?>
                        <span class="lms-badge lms-badge-success">Đã chấm</span>
                    <?php elseif ($st0Sub): ?>
                        <span class="lms-badge lms-badge-info">Chờ chấm bài</span>
                    <?php else: ?>
                        <span class="lms-badge lms-badge-secondary">Chưa nộp</span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <div id="collapseTeacherHw" class="collapse show">
            <div class="lms-panel-body">
                <?php if (empty($students)): ?>
                    <p class="text-muted mb-0">Chưa có học viên trong buổi học này.</p>
                <?php else: ?>
                    <?php if ($isGroupStudents): ?>
                        <div class="lms-hwt-group-filters">
                            <button type="button" class="lms-hwt-filter-btn is-active" data-hwt-filter="all">
                                Tất cả (<?= count($students) ?>)
                            </button>
                            <button type="button" class="lms-hwt-filter-btn" data-hwt-filter="pending">
                                Cần chấm / Bài sửa (<?= (int) $cntPending ?>)
                            </button>
                            <button type="button" class="lms-hwt-filter-btn" data-hwt-filter="graded">
                                Đã chấm (<?= (int) $cntGraded ?>)
                            </button>
                            <button type="button" class="lms-hwt-filter-btn" data-hwt-filter="not_submitted">
                                Chưa nộp (<?= (int) $cntNotSub ?>)
                            </button>
                        </div>
                        <div class="lms-hwt-group-accordion">
                    <?php endif; ?>

                    <?php foreach ($students as $idx => $st): ?>
                        <?php
                        $stSubmitted   = !empty($st['hw_submitted_at']);
                        $stGradedOnce  = !empty($st['hw_graded_at']);
                        $stStatus      = isset($st['status']) ? (string) $st['status'] : '';
                        $hasNewRev     = ($stGradedOnce && $stStatus === 'submitted');
                        $needsGrading  = ($stSubmitted && !$stGradedOnce) || $hasNewRev;
                        $stEntries     = isset($st['homework_entries']) && is_array($st['homework_entries']) ? $st['homework_entries'] : array();
                        $stSubStatus   = isset($st['hw_submission_status']) ? (string) $st['hw_submission_status'] : '';

                        $fbCount = 0;
                        $subCount = 0;
                        foreach ($stEntries as $en) {
                            if (isset($en['entry_type']) && (string) $en['entry_type'] === 'feedback') {
                                $fbCount++;
                            } else {
                                $subCount++;
                            }
                        }
                        $nextFbRound = $fbCount + 1;

                        if ($hasNewRev) {
                            $stFilterState = 'pending';
                            $stBadgeLabel  = 'Có bài sửa mới';
                            $stBadgeClass  = 'lms-badge-warning';
                        } elseif ($stSubmitted && !$stGradedOnce) {
                            $stFilterState = 'pending';
                            $stBadgeLabel  = 'Chờ chấm bài';
                            $stBadgeClass  = 'lms-badge-info';
                        } elseif ($stGradedOnce) {
                            $stFilterState = 'graded';
                            $stBadgeLabel  = 'Đã chấm';
                            $stBadgeClass  = 'lms-badge-success';
                        } else {
                            $stFilterState = 'not_submitted';
                            $stBadgeLabel  = 'Chưa nộp bài';
                            $stBadgeClass  = 'lms-badge-danger';
                        }

                        $accCollapseId = 'teacher-hw-student-' . (int) $st['student_id'];
                        $isAccOpen = ($idx === $firstOpenStudentIdx);
                        $composeWrapId = 'teacher-hw-compose-' . (int) $st['id'];
                        $addBarId = 'teacher-hw-addbar-' . (int) $st['id'];
                        ?>

                        <?php if ($isGroupStudents): ?>
                            <div class="lms-hwt-student-item" id="student-<?= (int) $st['student_id'] ?>" data-hwt-student-state="<?= e($stFilterState) ?>">
                                <button type="button"
                                        class="lms-hwt-student-head<?= $isAccOpen ? '' : ' collapsed' ?>"
                                        data-bs-toggle="collapse"
                                        data-bs-target="#<?= e($accCollapseId) ?>"
                                        aria-expanded="<?= $isAccOpen ? 'true' : 'false' ?>"
                                        aria-controls="<?= e($accCollapseId) ?>">
                                    <div class="d-flex align-items-center flex-wrap gap-2">
                                        <span class="fw-bold text-dark">BTVN - <?= e((string) $st['full_name']) ?></span>
                                        <?php if (!empty($st['student_code'])): ?>
                                            <span class="small text-muted"><?= e((string) $st['student_code']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="d-flex align-items-center gap-2 ms-auto">
                                        <?php if ($subCount > 1): ?>
                                            <span class="small text-muted"><?= (int) $subCount ?> đợt</span>
                                        <?php endif; ?>
                                        <span class="lms-badge <?= e($stBadgeClass) ?>"><?= e($stBadgeLabel) ?></span>
                                        <i class="fa-solid fa-chevron-down lms-hwt-acc-chevron"></i>
                                    </div>
                                </button>
                                <div id="<?= e($accCollapseId) ?>" class="collapse<?= $isAccOpen ? ' show' : '' ?>">
                                    <div class="lms-hwt-student-body">
                        <?php else: ?>
                            <div id="student-<?= (int) $st['student_id'] ?>">
                        <?php endif; ?>

                                    <?php if (!$stSubmitted && empty($stEntries)): ?>
                                        <div class="lms-hwt-empty text-muted fst-italic">Học sinh chưa nộp bài tập về nhà.</div>
                                    <?php else: ?>
                                        <!-- Luồng trao đổi BTVN nhiều đợt -->
                                        <?php lms_component('homework_thread', array(
                                            'entries'              => $stEntries,
                                            'viewer_role'          => 'teacher',
                                            'viewer_user_id'       => $viewerTeacherId,
                                            'can_edit_entry'       => $canEdit,
                                            'edit_action_url'      => $editEntryActionUrl,
                                            'csrf'                 => $csrf,
                                            'session_id'           => (int) $session['id'],
                                            'from'                 => isset($from) ? (string) $from : '',
                                            'hw_submission_status' => $stSubStatus,
                                            'empty_text'           => 'Học sinh chưa nộp bài.',
                                        )); ?>

                                        <?php if ($canEdit): ?>
                                            <?php if ($needsGrading): ?>
                                                <!-- Bung sẵn khung chấm khi chờ chấm lượt 1 hoặc có bài sửa mới -->
                                                <div class="mt-4 pt-3 border-top">
                                                    <div class="lms-hwt-compose-title">
                                                        <?= $stGradedOnce ? ('Chấm bài sửa / Nhận xét (Lần ' . (int) $nextFbRound . ')') : 'Chấm bài / Nhận xét (Lần 1)' ?>
                                                    </div>
                                                    <form method="post" action="<?= e($gradeActionUrl) ?>" enctype="multipart/form-data">
                                                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                                        <input type="hidden" name="session_id" value="<?= e((int) $session['id']) ?>">
                                                        <input type="hidden" name="session_student_id" value="<?= e((int) $st['id']) ?>">
                                                        <input type="hidden" name="from" value="<?= e(isset($from) ? $from : '') ?>">

                                                        <div class="lms-hw-compose-box p-3 bg-white">
                                                            <textarea class="form-control border-0 shadow-none p-0 mb-3"
                                                                      name="teacher_feedback_text"
                                                                      rows="3"
                                                                      placeholder="Nhập nội dung nhận xét cho học sinh..."></textarea>

                                                            <?php lms_component('form/file_upload', array(
                                                                'name'                  => 'teacher_feedback_files[]',
                                                                'id'                    => 'lmld-feedback-files-' . (int) $st['id'],
                                                                'existing'              => array(),
                                                                'max_files'             => 50,
                                                                'max_total'             => 50,
                                                                'max_size_mb'           => 50,
                                                                'allow_remove_existing' => false,
                                                                'browse_text'           => 'chọn tệp nhận xét',
                                                            )); ?>
                                                        </div>

                                                        <div class="lms-form-footer mt-3">
                                                            <?php if ($stGradedOnce): ?>
                                                                <div class="lms-form-note small text-success">
                                                                    <i class="fa-regular fa-circle-check me-1"></i>Đã hoàn thành chấm lượt đầu lúc <?= e(date('H:i d/m/Y', strtotime((string) $st['hw_graded_at']))) ?> (đợt bài sửa không tính hạn phạt tick).
                                                                </div>
                                                            <?php else: ?>
                                                                <div class="lms-form-note text-danger fst-italic">
                                                                    <?= e($st['grade_due_label']) ?>
                                                                </div>
                                                            <?php endif; ?>
                                                            <div class="lms-test-action">
                                                                <?php lms_component('button', array(
                                                                    'type'    => 'submit',
                                                                    'label'   => 'GỬI NHẬN XÉT',
                                                                    'variant' => 'primary',
                                                                    'size'    => 'md',
                                                                    'class'   => 'px-4',
                                                                )); ?>
                                                            </div>
                                                        </div>
                                                    </form>
                                                </div>
                                            <?php elseif ($stGradedOnce): ?>
                                                <!-- Lựa chọn 1: Đã chấm xong -> thu gọn thành nút "+ Thêm nhận xét bổ sung" -->
                                                <div id="<?= e($addBarId) ?>" class="lms-hwt-add-feedback-bar mt-3">
                                                    <span class="small text-success fw-medium">
                                                        <i class="fa-regular fa-circle-check me-1"></i>Đã hoàn thành nhận xét (<?= (int) max(1, $fbCount) ?> lượt). Bạn có thể bấm "Chỉnh sửa" trên nhận xét gần nhất trước khi học sinh nộp bài sửa mới.
                                                    </span>
                                                    <button type="button"
                                                            class="btn btn-sm btn-outline-secondary"
                                                            data-hwt-open-compose="#<?= e($composeWrapId) ?>">
                                                        <i class="fa-solid fa-plus me-1"></i>Thêm nhận xét bổ sung
                                                    </button>
                                                </div>

                                                <div id="<?= e($composeWrapId) ?>" class="d-none mt-3 pt-3 border-top">
                                                    <div class="lms-hwt-compose-title">Thêm nhận xét bổ sung (Lần <?= (int) $nextFbRound ?>)</div>
                                                    <form method="post" action="<?= e($gradeActionUrl) ?>" enctype="multipart/form-data">
                                                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                                        <input type="hidden" name="session_id" value="<?= e((int) $session['id']) ?>">
                                                        <input type="hidden" name="session_student_id" value="<?= e((int) $st['id']) ?>">
                                                        <input type="hidden" name="from" value="<?= e(isset($from) ? $from : '') ?>">
                                                        <input type="hidden" name="new_entry" value="1">

                                                        <div class="lms-hw-compose-box p-3 bg-white">
                                                            <textarea class="form-control border-0 shadow-none p-0 mb-3"
                                                                      name="teacher_feedback_text"
                                                                      rows="3"
                                                                      placeholder="Nhập nhận xét bổ sung cho học sinh..."></textarea>

                                                            <?php lms_component('form/file_upload', array(
                                                                'name'                  => 'teacher_feedback_files[]',
                                                                'id'                    => 'lmld-extra-feedback-files-' . (int) $st['id'],
                                                                'existing'              => array(),
                                                                'max_files'             => 50,
                                                                'max_total'             => 50,
                                                                'max_size_mb'           => 50,
                                                                'allow_remove_existing' => false,
                                                                'browse_text'           => 'chọn tệp nhận xét',
                                                            )); ?>
                                                        </div>

                                                        <div class="lms-form-footer mt-3">
                                                            <div class="lms-form-note small text-muted fst-italic">
                                                                Nhận xét mới sẽ được thêm vào cuối luồng trao đổi.
                                                            </div>
                                                            <div class="d-flex align-items-center gap-2">
                                                                <button type="button"
                                                                        class="btn btn-outline-secondary px-3"
                                                                        data-hwt-cancel-compose="#<?= e($composeWrapId) ?>"
                                                                        data-hwt-bar="#<?= e($addBarId) ?>">
                                                                    Huỷ
                                                                </button>
                                                                <?php lms_component('button', array(
                                                                    'type'    => 'submit',
                                                                    'label'   => 'GỬI NHẬN XÉT',
                                                                    'variant' => 'primary',
                                                                    'size'    => 'md',
                                                                    'class'   => 'px-4',
                                                                )); ?>
                                                            </div>
                                                        </div>
                                                    </form>
                                                </div>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    <?php endif; ?>

                        <?php if ($isGroupStudents): ?>
                                    </div>
                                </div>
                            </div>
                        <?php else: ?>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>

                    <?php if ($isGroupStudents): ?>
                        </div>
                        <div class="text-muted small fst-italic text-center py-3 d-none" data-hwt-filter-empty>
                            Không có học viên nào thuộc trạng thái đang lọc.
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
