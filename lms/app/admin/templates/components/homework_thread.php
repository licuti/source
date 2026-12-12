<?php
/**
 * LMS Shared Component: homework_thread (BTVN-09 / Phase 3)
 * Hiển thị luồng trao đổi BTVN nhiều đợt theo thứ tự thời gian (Phương án A: Flat Email/Ticket).
 *
 * Props:
 * @var array  $entries               Danh sách lượt từ SessionService::listHomeworkEntries()
 * @var string $viewer_role           'student' | 'teacher' | 'admin'
 * @var int    $viewer_user_id        User ID người đang xem
 * @var bool   $can_edit_entry        Cho phép GV chỉnh sửa inline lượt feedback của mình
 * @var string $edit_action_url       URL POST cho action sua-cham-btvn
 * @var string $csrf                  CSRF token
 * @var int    $session_id            ID buổi học
 * @var string $from                  Ngữ cảnh điều hướng (VD: 'hoc-vien')
 * @var string $hw_submission_status  'submitted_on_time' | 'submitted_late' | ''
 * @var string $empty_text            Nội dung hiển thị khi chưa có lượt nào
 * @var int    $max_visible_files     Số tệp hiển thị trước khi thu gọn (mặc định 6)
 *
 * PHP 7.3 compatible.
 */

$entries            = isset($entries) && is_array($entries) ? $entries : array();
$viewerRole         = isset($viewer_role) ? (string) $viewer_role : 'student';
$viewerUserId       = isset($viewer_user_id) ? (int) $viewer_user_id : 0;
$canEditEntry       = !empty($can_edit_entry);
$editActionUrl      = isset($edit_action_url) ? (string) $edit_action_url : '';
$csrfToken          = isset($csrf) ? (string) $csrf : (function_exists('lms_csrf_token') ? lms_csrf_token() : '');
$sessionIdVal       = isset($session_id) ? (int) $session_id : 0;
$fromVal            = isset($from) ? (string) $from : '';
$hwSubmissionStatus = isset($hw_submission_status) ? (string) $hw_submission_status : '';
$emptyText          = isset($empty_text) ? (string) $empty_text : 'Chưa có bài nộp nào.';
$maxVisibleFiles    = isset($max_visible_files) && (int) $max_visible_files > 0 ? (int) $max_visible_files : 6;

if (empty($entries)) {
    if ($emptyText !== '') {
        echo '<div class="lms-hwt-empty text-muted fst-italic">' . e($emptyText) . '</div>';
    }
    return;
}

$totalEntries = count($entries);
// Thu gọn các lượt cũ nếu có >= 5 lượt (từ 3 đợt trở lên), luôn mở sẵn 2 lượt gần nhất
$collapseOlderCount = ($totalEntries >= 5) ? ($totalEntries - 2) : 0;
$olderGroupId = 'lms-hwt-older-' . $sessionIdVal . '-' . (int) (isset($entries[0]['student_id']) ? $entries[0]['student_id'] : 0);

$formatTs = function ($dt) {
    $dt = trim((string) $dt);
    if ($dt === '') {
        return '';
    }
    $ts = strtotime($dt);
    return $ts !== false ? date('H:i · d/m/Y', $ts) : $dt;
};

$formatShortTs = function ($dt) {
    $dt = trim((string) $dt);
    if ($dt === '') {
        return '';
    }
    $ts = strtotime($dt);
    return $ts !== false ? date('H:i d/m', $ts) : $dt;
};
?>
<div class="lms-hwt-list" data-hwt-list>
    <?php if ($collapseOlderCount > 0): ?>
        <button type="button"
                class="lms-hwt-older-toggle"
                data-hwt-toggle-older="#<?= e($olderGroupId) ?>"
                aria-expanded="false"
                aria-controls="<?= e($olderGroupId) ?>">
            <i class="fa-solid fa-clock-rotate-left me-2"></i>
            <span data-hwt-older-label>Xem <?= (int) $collapseOlderCount ?> lượt trao đổi trước đó</span>
            <i class="fa-solid fa-chevron-down ms-auto lms-hwt-older-chevron"></i>
        </button>
        <div id="<?= e($olderGroupId) ?>" class="lms-hwt-older-wrap d-none">
    <?php endif; ?>

    <?php foreach ($entries as $idx => $entry): ?>
        <?php
        if ($collapseOlderCount > 0 && $idx === $collapseOlderCount) {
            echo '</div>';
        }

        $entryId    = isset($entry['id']) ? (int) $entry['id'] : 0;
        $entryType  = isset($entry['entry_type']) ? (string) $entry['entry_type'] : 'submission';
        $authorRole = isset($entry['author_role']) ? (string) $entry['author_role'] : 'student';
        $authorName = isset($entry['author_name']) ? trim((string) $entry['author_name']) : '';
        $authorId   = isset($entry['author_user_id']) ? (int) $entry['author_user_id'] : 0;
        $roundNo    = isset($entry['round_no']) ? max(1, (int) $entry['round_no']) : 1;
        $content    = isset($entry['content']) ? trim((string) $entry['content']) : '';
        $files      = isset($entry['files']) && is_array($entry['files']) ? $entry['files'] : array();
        $createdAt  = isset($entry['created_at']) ? (string) $entry['created_at'] : '';
        $updatedAt  = isset($entry['updated_at']) ? (string) $entry['updated_at'] : '';
        $isEdited   = ($updatedAt !== '' && $updatedAt !== $createdAt);

        $isSubmission = ($entryType === 'submission');
        $isAdminEntry = (!$isSubmission && $authorRole === 'admin');
        $isTeacherEntry = (!$isSubmission && !$isAdminEntry);

        $cardClass = $isSubmission ? 'is-student' : ($isAdminEntry ? 'is-admin' : 'is-teacher');

        if ($isSubmission) {
            $entryTitle = ($roundNo === 1) ? 'Bài nộp lần 1' : ('Bài sửa lần ' . $roundNo);
            $entryIcon  = 'fa-regular fa-file-lines';
        } elseif ($isAdminEntry) {
            $entryTitle = 'Học vụ (Admin) · Hỗ trợ nhận xét';
            $entryIcon  = 'fa-solid fa-user-shield';
        } else {
            $entryTitle = ($roundNo === 1) ? 'Nhận xét của giáo viên · Lần 1' : ('Nhận xét bài sửa · Lần ' . $roundNo);
            $entryIcon  = 'fa-regular fa-comment-dots';
        }

        // BTVN-09: GV chỉ được chỉnh sửa nhận xét đã gửi TRƯỚC KHI học sinh nộp lại bài sửa.
        // Vì $entries đã sắp theo (created_at ASC, id ASC), nếu phía sau có bất kỳ lượt submission nào -> khoá sửa.
        $hasLaterSubmission = false;
        if ($isTeacherEntry) {
            for ($j = $idx + 1; $j < $totalEntries; $j++) {
                if (isset($entries[$j]['entry_type']) && (string) $entries[$j]['entry_type'] === 'submission') {
                    $hasLaterSubmission = true;
                    break;
                }
            }
        }

        // Chỉ cho phép GV chỉnh sửa inline đúng lượt feedback do mình tạo (id > 0) và chưa có bài sửa nộp sau đó
        $canEditThis = ($canEditEntry
            && $viewerRole === 'teacher'
            && $isTeacherEntry
            && !$hasLaterSubmission
            && $entryId > 0
            && $viewerUserId > 0
            && $authorId === $viewerUserId
            && $editActionUrl !== '');

        $fileCount = count($files);
        $hasExtraFiles = ($fileCount > $maxVisibleFiles);
        $visibleFiles = $hasExtraFiles ? array_slice($files, 0, $maxVisibleFiles) : $files;
        $hiddenFiles  = $hasExtraFiles ? array_slice($files, $maxVisibleFiles) : array();
        ?>
        <div class="lms-hwt-card <?= e($cardClass) ?>" data-hwt-entry-id="<?= (int) $entryId ?>">
            <div class="lms-hwt-head">
                <div class="lms-hwt-head-left">
                    <span class="lms-hwt-role-icon" aria-hidden="true">
                        <i class="<?= e($entryIcon) ?>"></i>
                    </span>
                    <span class="lms-hwt-title"><?= e($entryTitle) ?></span>
                    <?php if ($authorName !== ''): ?>
                        <span class="lms-hwt-author">· <?= e($authorName) ?></span>
                    <?php endif; ?>
                    <?php if ($isSubmission && $roundNo === 1 && $hwSubmissionStatus === 'submitted_on_time'): ?>
                        <span class="lms-badge lms-badge-success lms-hwt-status-pill">Đúng hạn</span>
                    <?php elseif ($isSubmission && $roundNo === 1 && $hwSubmissionStatus === 'submitted_late'): ?>
                        <span class="lms-badge lms-badge-danger lms-hwt-status-pill">Nộp trễ</span>
                    <?php endif; ?>
                    <?php if ($isEdited): ?>
                        <span class="lms-hwt-edited-note" title="Chỉnh sửa lúc <?= e($formatTs($updatedAt)) ?>">
                            (Đã chỉnh sửa <?= e($formatShortTs($updatedAt)) ?>)
                        </span>
                    <?php endif; ?>
                </div>
                <div class="lms-hwt-head-right">
                    <?php if ($createdAt !== ''): ?>
                        <time class="lms-hwt-time" datetime="<?= e($createdAt) ?>" title="<?= e($formatTs($createdAt)) ?>">
                            <?= e($formatTs($createdAt)) ?>
                        </time>
                    <?php endif; ?>
                    <?php if ($canEditThis): ?>
                        <button type="button"
                                class="lms-hwt-edit-btn"
                                data-hwt-edit-open
                                title="Chỉnh sửa lượt nhận xét này">
                            <i class="fa-regular fa-pen-to-square me-1"></i>Chỉnh sửa
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Chế độ xem -->
            <div class="lms-hwt-view-mode" data-hwt-view>
                <?php if ($content !== ''): ?>
                    <div class="lms-hwt-content"><?= nl2br(e($content)) ?></div>
                <?php endif; ?>

                <?php if ($fileCount > 0): ?>
                    <div class="lms-hwt-files<?= $content !== '' ? ' mt-2' : '' ?>">
                        <?php lms_component('file_grid', array('files' => $visibleFiles)); ?>
                        <?php if ($hasExtraFiles): ?>
                            <div class="lms-hwt-extra-files d-none mt-2" data-hwt-extra-files>
                                <?php lms_component('file_grid', array('files' => $hiddenFiles)); ?>
                            </div>
                            <button type="button"
                                    class="lms-hwt-more-files-btn mt-2"
                                    data-hwt-toggle-files
                                    data-more-count="<?= count($hiddenFiles) ?>"
                                    aria-expanded="false">
                                <i class="fa-solid fa-paperclip me-1"></i>
                                <span>Xem thêm <?= count($hiddenFiles) ?> tệp</span>
                            </button>
                        <?php endif; ?>
                    </div>
                <?php elseif ($content === ''): ?>
                    <div class="text-muted small fst-italic">Không có nội dung hoặc tệp đính kèm.</div>
                <?php endif; ?>
            </div>

            <!-- Chế độ chỉnh sửa inline cho Giáo viên -->
            <?php if ($canEditThis): ?>
                <div class="lms-hwt-edit-mode d-none mt-2" data-hwt-edit>
                    <form method="post" action="<?= e($editActionUrl) ?>" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="entry_id" value="<?= (int) $entryId ?>">
                        <input type="hidden" name="session_id" value="<?= (int) $sessionIdVal ?>">
                        <?php if ($fromVal !== ''): ?>
                            <input type="hidden" name="from" value="<?= e($fromVal) ?>">
                        <?php endif; ?>

                        <div class="lms-hw-compose-box p-3 bg-white">
                            <textarea class="form-control border-0 shadow-none p-0 mb-3"
                                      name="content"
                                      rows="3"
                                      placeholder="Nhập nội dung nhận xét..."><?= e($content) ?></textarea>

                            <?php lms_component('form/file_upload', array(
                                'name'                  => 'teacher_feedback_files[]',
                                'id'                    => 'hwt-edit-files-' . (int) $entryId,
                                'existing'              => $files,
                                'max_files'             => max(0, 50 - count($files)),
                                'max_total'             => 50,
                                'max_size_mb'           => 50,
                                'allow_remove_existing' => true,
                                'remove_name'           => 'remove_files[]',
                                'browse_text'           => 'chọn thêm tệp nhận xét',
                            )); ?>
                        </div>

                        <div class="lms-hwt-edit-footer mt-2">
                            <span class="small text-muted fst-italic">
                                <i class="fa-solid fa-clock-rotate-left me-1"></i>Thay đổi sẽ được ghi vào lịch sử hệ thống.
                            </span>
                            <div class="d-flex align-items-center gap-2">
                                <button type="button" class="btn btn-sm btn-outline-secondary px-3" data-hwt-edit-cancel>
                                    Huỷ
                                </button>
                                <button type="submit" class="btn btn-sm btn-lms px-3">
                                    Lưu thay đổi
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
