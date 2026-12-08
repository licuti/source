<?php
/**
 * Admin — Chi tiết buổi học & Duyệt bài tập về nhà.
 * Tham khảo thiết kế: Tai-lieu-phat-trien/admin-ver2/chi tiết buổi học.png
 *
 * Data: $detail ('session', 'students', 'topics', 'audit_logs').
 * PHP 7.3 compatible.
 */
?>
<?php
$session = $detail['session'];
$csrf = lms_csrf_token();
$attachedFiles = isset($session['hw_attached_files']) && is_array($session['hw_attached_files'])
    ? $session['hw_attached_files']
    : array();
$selectedTopicIds = isset($session['topic_ids']) && is_array($session['topic_ids'])
    ? array_map('intval', $session['topic_ids'])
    : array();
if (empty($selectedTopicIds) && !empty($session['topic_id'])) {
    $selectedTopicIds = array((int) $session['topic_id']);
}
$dl = isset($session['hw_deadline']) ? (string) $session['hw_deadline'] : '';
$dlValue = $dl !== '' ? date('Y-m-d\TH:i', strtotime($dl)) : '';

$ts = strtotime((string) $session['session_date']);
$dow = $ts !== false ? ((int) date('N', $ts) + 1) : 0;
$wd = isset(\Lms\UserService::WEEKDAYS[$dow]) ? \Lms\UserService::WEEKDAYS[$dow] : '';
$sessionTitle = $ts !== false ? ($wd . ' ' . (int) date('j', $ts) . '/' . (int) date('n', $ts)) : (string) $session['session_date'];
$auditLogs = isset($detail['audit_logs']) && is_array($detail['audit_logs']) ? $detail['audit_logs'] : array();
?>

<div class="lms-topic-detail-view">
    <!-- ===================== Card 1: Thông tin buổi học ===================== -->
    <div class="lms-session-card-v2 mb-4">
        <div class="lms-session-card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
            <div class="fw-bold">
                <i class="fa-regular fa-calendar-days me-2"></i>Buổi học <?= e($sessionTitle) ?>
            </div>
            <div class="fw-bold">
                <?= e((string) $session['class_code']) ?> [<?= e((string) $session['class_name']) ?>]
            </div>
            <div class="fw-bold d-flex align-items-center gap-2">
                <span><?= e((string) $session['teacher_code']) ?> [<?= e((string) $session['teacher_name']) ?>]</span>
                <i class="fa-solid fa-chevron-up text-muted"></i>
            </div>
        </div>

        <div class="lms-session-card-body mt-2">
            <form method="post" action="<?= e(lms_url('lms-lop', 'cap-nhat-buoi')) ?>" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="session_id" value="<?= e((int) $session['id']) ?>">

                <!-- Pill 1: Chọn các chuyên đề * -->
                <div class="lms-session-pill">
                    <i class="fa-regular fa-file-lines me-2 text-muted"></i>
                    <div class="flex-grow-1 min-w-0">
                        <div class="lms-pill-label">Chọn các chuyên đề *</div>
                        <select name="topic_ids[]" class="form-select select2-multiple lms-pill-input" multiple data-placeholder="Chọn các chuyên đề *">
                            <?php foreach ($detail['topics'] as $topic): ?>
                                <option value="<?= e((int) $topic['id']) ?>"<?= lms_in_selected((int) $topic['id'], $selectedTopicIds) ?>>
                                    <?= e((string) $topic['name']) ?>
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
                        <textarea name="hw_content" class="form-control lms-pill-input" rows="2" placeholder="Nhập nội dung BTVN..."><?= e((string) $session['hw_content']) ?></textarea>
                    </div>
                </div>

                <!-- Pill 3: Hạn nộp -->
                <div class="lms-session-pill">
                    <i class="fa-regular fa-clock me-2 text-muted"></i>
                    <div class="flex-grow-1 min-w-0">
                        <div class="lms-pill-label">Hạn nộp:</div>
                        <input type="datetime-local" name="hw_deadline" class="form-control lms-pill-input" value="<?= e($dlValue) ?>">
                    </div>
                </div>

                <!-- Pill 4: Nhận xét buổi học -->
                <div class="lms-session-pill">
                    <i class="fa-regular fa-comment-dots me-2 text-muted"></i>
                    <div class="flex-grow-1 min-w-0">
                        <div class="lms-pill-label">Nhận xét buổi học:</div>
                        <textarea name="lesson_summary" class="form-control lms-pill-input" rows="3" placeholder="Nhập nhận xét buổi học..."><?= e((string) $session['lesson_summary']) ?></textarea>
                    </div>
                </div>

                <!-- Pill 5: Tệp đính kèm -->
                <div class="lms-session-pill mb-0">
                    <i class="fa-solid fa-paperclip me-2 text-muted"></i>
                    <div class="flex-grow-1 min-w-0">
                        <div class="lms-pill-label mb-1">Tệp đính kèm:</div>
                        <?php lms_component('form/file_upload', array(
                            'name' => 'hw_files[]',
                            'id' => 'admin-hw-files-' . (int) $session['id'],
                            'existing' => $attachedFiles,
                            'max_files' => max(0, 50 - count($attachedFiles)),
                            'max_total' => 50,
                            'max_size_mb' => 50,
                            'allow_remove_existing' => true,
                            'remove_name' => 'remove_hw_files[]',
                            'browse_text' => 'chọn tệp đính kèm',
                        )); ?>
                    </div>
                </div>

                <div class="d-flex justify-content-end gap-2 mt-3">
                    <?php lms_component('button', array(
                        'type' => 'submit',
                        'label' => 'Cập nhật',
                        'variant' => 'primary',
                        'size' => 'md',
                        'class' => 'px-4',
                    )); ?>
                    <button type="button" class="btn btn-lms px-4" data-bs-toggle="modal" data-bs-target="#modalSessionHistory">
                        Lịch sử chỉnh sửa
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- ===================== Card 2: Bài tập về nhà (BTVN-09 Thread) ===================== -->
    <?php
    $adminStudents = isset($detail['students']) && is_array($detail['students']) ? $detail['students'] : array();
    $isAdminGroup = count($adminStudents) > 1;
    $admCntPending = 0;
    $admCntGraded  = 0;
    $admCntNotSub  = 0;
    $admFirstOpenIdx = 0;
    $admFoundPending = false;
    foreach ($adminStudents as $aIdx => $aSt) {
        $aSub = !empty($aSt['hw_submitted_at']);
        $aGradedOnce = !empty($aSt['hw_graded_at']);
        $aStatus = isset($aSt['status']) ? (string) $aSt['status'] : '';
        $aNeeds = ($aSub && !$aGradedOnce) || ($aGradedOnce && $aStatus === 'submitted');
        if ($aNeeds) {
            $admCntPending++;
            if (!$admFoundPending) {
                $admFirstOpenIdx = $aIdx;
                $admFoundPending = true;
            }
        } elseif ($aGradedOnce) {
            $admCntGraded++;
        } else {
            $admCntNotSub++;
        }
    }
    ?>
    <div class="lms-panel lms-test-section mb-4" id="btvn" data-hwt-group-root>
        <div class="lms-panel-head" data-bs-toggle="collapse" data-bs-target="#collapseAdminHw" aria-expanded="true">
            <div class="lms-panel-head-main">
                <i class="fa-solid fa-chevron-up lms-test-chevron"></i>
                <h5 class="lms-panel-title mb-0">Bài tập về nhà</h5>
                <?php if ($isAdminGroup): ?>
                    <span class="small text-muted ms-2">· <?= count($adminStudents) ?> học viên</span>
                <?php endif; ?>
            </div>
        </div>

        <div id="collapseAdminHw" class="collapse show">
            <div class="lms-panel-body">
                <?php if (empty($adminStudents)): ?>
                    <p class="text-muted mb-0">Chưa có học viên trong buổi học này.</p>
                <?php else: ?>
                    <?php if ($isAdminGroup): ?>
                        <div class="lms-hwt-group-filters">
                            <button type="button" class="lms-hwt-filter-btn is-active" data-hwt-filter="all">
                                Tất cả (<?= count($adminStudents) ?>)
                            </button>
                            <button type="button" class="lms-hwt-filter-btn" data-hwt-filter="pending">
                                Cần chấm / Bài sửa (<?= (int) $admCntPending ?>)
                            </button>
                            <button type="button" class="lms-hwt-filter-btn" data-hwt-filter="graded">
                                Đã chấm (<?= (int) $admCntGraded ?>)
                            </button>
                            <button type="button" class="lms-hwt-filter-btn" data-hwt-filter="not_submitted">
                                Chưa nộp (<?= (int) $admCntNotSub ?>)
                            </button>
                        </div>
                        <div class="lms-hwt-group-accordion">
                    <?php endif; ?>

                    <?php foreach ($adminStudents as $idx => $student): ?>
                        <?php
                        $stSub        = !empty($student['hw_submitted_at']);
                        $stGradedOnce = !empty($student['hw_graded_at']);
                        $stStatus     = isset($student['status']) ? (string) $student['status'] : '';
                        $stHasNewRev  = ($stGradedOnce && $stStatus === 'submitted');
                        $stEntries    = isset($student['homework_entries']) && is_array($student['homework_entries']) ? $student['homework_entries'] : array();
                        $stSubStatus  = isset($student['hw_submission_status']) ? (string) $student['hw_submission_status'] : '';

                        $subCount = 0;
                        foreach ($stEntries as $en) {
                            if (isset($en['entry_type']) && (string) $en['entry_type'] === 'submission') {
                                $subCount++;
                            }
                        }

                        if ($stHasNewRev) {
                            $stFilterState = 'pending';
                            $stBadgeLabel  = 'Có bài sửa mới';
                            $stBadgeClass  = 'lms-badge-warning';
                        } elseif ($stSub && !$stGradedOnce) {
                            $stFilterState = 'pending';
                            $stBadgeLabel  = 'Chờ GV chấm';
                            $stBadgeClass  = 'lms-badge-info';
                        } elseif ($stGradedOnce) {
                            $stFilterState = 'graded';
                            $stBadgeLabel  = ($stStatus === 'approved') ? 'Admin đã hỗ trợ' : 'Đã chấm';
                            $stBadgeClass  = 'lms-badge-success';
                        } else {
                            $stFilterState = 'not_submitted';
                            $stBadgeLabel  = 'Chưa nộp bài';
                            $stBadgeClass  = 'lms-badge-danger';
                        }

                        $accId = 'admin-hw-student-' . (int) $student['student_id'];
                        $isAccOpen = ($idx === $admFirstOpenIdx);
                        $admComposeId = 'admin-hw-compose-' . (int) $student['id'];
                        $admBarId = 'admin-hw-bar-' . (int) $student['id'];
                        ?>

                        <?php if ($isAdminGroup): ?>
                            <div class="lms-hwt-student-item" id="student-<?= (int) $student['student_id'] ?>" data-hwt-student-state="<?= e($stFilterState) ?>">
                                <button type="button"
                                        class="lms-hwt-student-head<?= $isAccOpen ? '' : ' collapsed' ?>"
                                        data-bs-toggle="collapse"
                                        data-bs-target="#<?= e($accId) ?>"
                                        aria-expanded="<?= $isAccOpen ? 'true' : 'false' ?>"
                                        aria-controls="<?= e($accId) ?>">
                                    <div class="d-flex align-items-center flex-wrap gap-2">
                                        <span class="fw-bold text-dark">BTVN - <?= e((string) $student['full_name']) ?></span>
                                        <?php if (!empty($student['student_code'])): ?>
                                            <span class="small text-muted"><?= e((string) $student['student_code']) ?></span>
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
                                <div id="<?= e($accId) ?>" class="collapse<?= $isAccOpen ? ' show' : '' ?>">
                                    <div class="lms-hwt-student-body">
                        <?php else: ?>
                            <div id="student-<?= (int) $student['student_id'] ?>">
                                <div class="d-flex align-items-center justify-content-between mb-3">
                                    <div class="fw-semibold text-dark">
                                        <?= e((string) $student['full_name']) ?>
                                        <?php if (!empty($student['student_code'])): ?>
                                            <span class="small text-muted ms-1">(<?= e((string) $student['student_code']) ?>)</span>
                                        <?php endif; ?>
                                    </div>
                                    <span class="lms-badge <?= e($stBadgeClass) ?>"><?= e($stBadgeLabel) ?></span>
                                </div>
                        <?php endif; ?>

                                    <?php lms_component('homework_thread', array(
                                        'entries'              => $stEntries,
                                        'viewer_role'          => 'admin',
                                        'viewer_user_id'       => 0,
                                        'can_edit_entry'       => false,
                                        'session_id'           => (int) $session['id'],
                                        'hw_submission_status' => $stSubStatus,
                                        'empty_text'           => 'Học sinh chưa nộp bài tập về nhà.',
                                    )); ?>

                                    <!-- Admin: Thu gọn form hỗ trợ học vụ (Lựa chọn 1) -->
                                    <div id="<?= e($admBarId) ?>" class="lms-hwt-add-feedback-bar mt-3">
                                        <span class="small text-muted">
                                            <?php if ($stGradedOnce): ?>
                                                Đã chấm lượt đầu lúc <?= e(date('H:i d/m/Y', strtotime((string) $student['hw_graded_at']))) ?>.
                                            <?php elseif ($stSub): ?>
                                                Học sinh đã nộp bài lúc <?= e(date('H:i d/m/Y', strtotime((string) $student['hw_submitted_at']))) ?> (chờ GV chấm).
                                            <?php else: ?>
                                                Học sinh chưa nộp bài.
                                            <?php endif; ?>
                                        </span>
                                        <button type="button"
                                                class="btn btn-sm btn-outline-secondary"
                                                data-hwt-open-compose="#<?= e($admComposeId) ?>">
                                            <i class="fa-solid fa-plus me-1"></i>Thêm nhận xét hỗ trợ (Admin)
                                        </button>
                                    </div>

                                    <div id="<?= e($admComposeId) ?>" class="d-none mt-3 pt-3 border-top">
                                        <div class="lms-hwt-compose-title">Nhận xét hỗ trợ của Học vụ (Admin)</div>
                                        <form method="post" action="<?= e(lms_url('lms-lop', 'cham-btvn')) ?>" enctype="multipart/form-data">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="session_id" value="<?= e((int) $session['id']) ?>">
                                            <input type="hidden" name="session_student_id" value="<?= e((int) $student['id']) ?>">
                                            <input type="hidden" name="reason" value="Admin bổ sung nhận xét hỗ trợ học vụ">

                                            <div class="lms-hw-compose-box p-3 bg-white">
                                                <textarea class="form-control border-0 shadow-none p-0 mb-3"
                                                          name="teacher_feedback_text"
                                                          rows="3"
                                                          placeholder="Nhập nội dung nhận xét hỗ trợ..."></textarea>

                                                <?php lms_component('form/file_upload', array(
                                                    'name'        => 'teacher_feedback_files[]',
                                                    'id'          => 'admin-feedback-files-' . (int) $student['id'],
                                                    'existing'    => array(),
                                                    'max_files'   => 50,
                                                    'max_total'   => 50,
                                                    'max_size_mb' => 50,
                                                    'browse_text' => 'chọn tệp nhận xét',
                                                )); ?>
                                            </div>

                                            <div class="lms-form-footer mt-3">
                                                <div class="lms-form-note small text-muted fst-italic">
                                                    Nhận xét của Admin sẽ được thêm vào luồng trao đổi (không ghi đè mốc chấm lượt đầu của GV).
                                                </div>
                                                <div class="d-flex align-items-center gap-2">
                                                    <button type="button"
                                                            class="btn btn-outline-secondary px-3"
                                                            data-hwt-cancel-compose="#<?= e($admComposeId) ?>"
                                                            data-hwt-bar="#<?= e($admBarId) ?>">
                                                        Huỷ
                                                    </button>
                                                    <?php lms_component('button', array(
                                                        'type'    => 'submit',
                                                        'label'   => 'GỬI',
                                                        'variant' => 'primary',
                                                        'size'    => 'md',
                                                        'class'   => 'px-4',
                                                    )); ?>
                                                </div>
                                            </div>
                                        </form>
                                    </div>

                        <?php if ($isAdminGroup): ?>
                                    </div>
                                </div>
                            </div>
                        <?php else: ?>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>

                    <?php if ($isAdminGroup): ?>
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

<!-- Modal Lịch sử chỉnh sửa (BTVN-04) -->
<div class="modal fade" id="modalSessionHistory" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Lịch sử chỉnh sửa buổi học</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <?php if (empty($auditLogs)): ?>
                    <p class="text-muted mb-0">Chưa có lịch sử chỉnh sửa cho buổi học này.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($auditLogs as $log): ?>
                            <?php
                            $actorLabel = !empty($log['actor_name'])
                                ? (string) $log['actor_name']
                                : (!empty($log['username']) ? (string) $log['username'] : (string) $log['actor_type']);
                            if (!empty($log['username']) && $actorLabel !== (string) $log['username']) {
                                $actorLabel .= ' (' . (string) $log['username'] . ')';
                            }
                            $actionLabel = !empty($log['action_label']) ? (string) $log['action_label'] : (string) $log['action'];
                            $changes = isset($log['changes']) && is_array($log['changes']) ? $log['changes'] : array();
                            $createdLabel = !empty($log['created_at']) ? date('H:i:s d/m/Y', strtotime((string) $log['created_at'])) : '—';
                            ?>
                            <div class="border rounded-3 p-3 bg-light-subtle">
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                                    <div class="fw-semibold text-dark">
                                        <i class="fa-regular fa-clock me-1 text-muted"></i><?= e($createdLabel) ?>
                                        <span class="mx-2 text-muted">•</span>
                                        <i class="fa-regular fa-user me-1 text-muted"></i><?= e($actorLabel) ?>
                                    </div>
                                    <span class="lms-badge lms-badge-info"><?= e($actionLabel) ?></span>
                                </div>

                                <?php if (empty($changes)): ?>
                                    <div class="small text-muted fst-italic">Không có trường nội dung nào thay đổi.</div>
                                <?php else: ?>
                                    <div class="table-responsive">
                                        <table class="table table-sm table-bordered align-middle mb-0 bg-white">
                                            <thead class="table-light">
                                                <tr>
                                                    <th style="width: 20%;">Trường thông tin</th>
                                                    <th style="width: 40%;">Nội dung trước đó</th>
                                                    <th style="width: 40%;">Nội dung sau cập nhật</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($changes as $ch): ?>
                                                    <tr>
                                                        <td class="fw-semibold"><?= e((string) $ch['label']) ?></td>
                                                        <td class="text-muted text-wrap"><?= nl2br(e((string) $ch['before'])) ?></td>
                                                        <td class="text-dark text-wrap"><?= nl2br(e((string) $ch['after'])) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
