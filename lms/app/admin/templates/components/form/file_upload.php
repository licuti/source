<?php
/**
 * LMS Form Component: form/file_upload
 * Khu vực tải lên nhiều tệp (kéo thả hoặc chọn), kèm danh sách tệp đã nộp.
 * Hành vi JS nằm trong lms/public/js/lms.js (LMS.initFileUploads).
 *
 * Props:
 * @var string $name          Tên input (VD: 'test_files[]')
 * @var string $id            ID input (tự sinh nếu không truyền)
 * @var string $label         Nhãn phía trên khu vực tải lên
 * @var string $accept        Định dạng chấp nhận (VD: '.pdf,.jpg')
 * @var int    $max_files     Số tệp tối đa của lần nộp (mặc định: 5)
 * @var int    $max_size_mb   Dung lượng tối đa mỗi tệp, MB (mặc định: 20)
 * @var array  $existing      Danh sách tệp đã nộp trước đó
 * @var string $existing_label Nhãn danh sách tệp đã nộp (mặc định: 'Đã nộp')
 * @var string $replace_hint  Ghi chú thêm cạnh nhãn tệp đã nộp
 * @var string $empty_existing Nội dung khi chưa có tệp nào
 * @var string $hint          Dòng gợi ý dưới vùng tải lên
 * @var bool   $required      Bắt buộc chọn ít nhất 1 tệp mới
 * @var bool   $disabled      Ẩn vùng tải lên, chỉ hiển thị tệp đã nộp
 * @var bool   $show_zone     Hiển thị vùng tải lên (mặc định: true)
 * @var string $browse_text   Chữ trên liên kết chọn tệp (mặc định: 'chọn tệp')
 * @var bool   $allow_remove_existing Cho phép xoá từng tệp cũ (mặc định: false)
 * @var string $remove_name   Tên input ẩn gửi lên khi xoá tệp cũ (mặc định: 'remove_files[]')
 * @var int    $max_total     Tổng số lượng tệp tối đa (cũ + mới)
 *
 * PHP 7.3 compatible.
 */

$name                = isset($name) ? (string) $name : 'files[]';
$label               = isset($label) ? (string) $label : '';
$accept              = isset($accept) && $accept !== ''
    ? (string) $accept
    : '.pdf,.jpg,.jpeg,.png,.gif,.webp,.docx,.doc,.xlsx,.xls,.pptx,.ppt,.txt,.mp3,.mp4,.m4a,.wav,.zip,.rar';
$maxFiles            = isset($max_files) ? max(0, (int) $max_files) : 50;
$maxSizeMb           = isset($max_size_mb) ? max(1, (int) $max_size_mb) : 50;
$existing            = isset($existing) && is_array($existing) ? $existing : array();
$existingLabel       = isset($existing_label) ? (string) $existing_label : 'Đã nộp';
$replaceHint         = isset($replace_hint) ? (string) $replace_hint : '';
$emptyExisting       = isset($empty_existing) ? (string) $empty_existing : '';
$hint                = isset($hint) ? (string) $hint : '';
$required            = !empty($required);
$disabled            = !empty($disabled);
$showZone            = !isset($show_zone) || !empty($show_zone);
$browseText          = isset($browse_text) && $browse_text !== '' ? (string) $browse_text : 'chọn tệp';
$allowRemoveExisting = !empty($allow_remove_existing);
$removeName          = isset($remove_name) && $remove_name !== '' ? (string) $remove_name : 'remove_files[]';
$maxTotal            = isset($max_total) ? (int) $max_total : 0;
$id                  = isset($id) && $id !== ''
    ? (string) $id
    : 'fld-' . str_replace(array('[', ']', '_'), array('-', '', '-'), $name);
$multiple            = $maxFiles > 1 || $maxTotal > 1;

if ($hint === '') {
    $hint = 'Kéo thả hoặc chọn tối đa ' . ($maxFiles > 0 ? $maxFiles : ($maxTotal > 0 ? $maxTotal : 50)) . ' tệp · ≤ ' . $maxSizeMb . 'MB/tệp';
}
?>
<div class="lms-upload-field" data-lms-upload
     data-max-files="<?= (int) $maxFiles ?>"
     data-max-size="<?= (int) ($maxSizeMb * 1024 * 1024) ?>"
     data-max-total="<?= (int) $maxTotal ?>"
     data-upload-required="<?= $required ? '1' : '0' ?>">
    <?php if ($label !== ''): ?>
        <div class="lms-upload-field-label"><?= e($label) ?></div>
    <?php endif; ?>

    <?php if ($showZone && !$disabled): ?>
        <?php $isAtLimit = ($maxTotal > 0 && $maxFiles <= 0); ?>
        <div class="lms-upload-zone" data-upload-zone<?= $isAtLimit ? ' hidden' : '' ?>>
            <input type="file"
                   name="<?= e($name) ?>"
                   id="<?= e($id) ?>"
                   class="d-none"
                   accept="<?= e($accept) ?>"
                   data-upload-input
                   <?= $multiple ? 'multiple' : '' ?>>

            <button type="button" class="lms-upload-trigger" data-upload-trigger<?= $isAtLimit ? ' hidden' : '' ?>>
                <i class="fa-solid fa-cloud-arrow-up lms-upload-trigger-icon"></i>
                <span class="lms-upload-trigger-title">
                    Kéo thả tệp vào đây hoặc <span class="lms-upload-trigger-link"><?= e($browseText) ?></span>
                </span>
                <span class="lms-upload-trigger-hint"><?= e($hint) ?></span>
            </button>

            <ul class="lms-upload-selected" data-upload-list hidden></ul>

            <button type="button" class="lms-upload-add" data-upload-add hidden>
                <i class="fa-solid fa-plus me-1"></i>Chọn thêm tệp
            </button>
        </div>
        <?php if ($maxTotal > 0): ?>
            <div class="lms-upload-limit-note text-muted small fst-italic mt-1" data-upload-limit-note<?= $isAtLimit ? '' : ' hidden' ?>>
                <i class="fa-solid fa-circle-info me-1"></i>Đã đạt giới hạn tối đa <?= (int) $maxTotal ?>/<?= (int) $maxTotal ?> tệp. <?= $allowRemoveExisting ? 'Bấm dấu × để xoá bớt tệp cũ nếu muốn tải thêm.' : '' ?>
            </div>
        <?php endif; ?>
        <div class="lms-upload-error text-danger small mt-1" data-upload-error hidden></div>
    <?php endif; ?>

    <?php if (!empty($existing)): ?>
        <div class="lms-upload-existing">
            <div class="lms-upload-existing-label">
                <?= e($existingLabel) ?> (<span data-existing-count><?= count($existing) ?></span>)
                <?php if ($replaceHint !== ''): ?>
                    <span class="lms-upload-existing-note"><?= e($replaceHint) ?></span>
                <?php endif; ?>
            </div>
            <?php lms_component('file_grid', array(
                'files' => $existing,
                'removable' => $allowRemoveExisting,
                'remove_name' => $removeName,
            )); ?>
        </div>
    <?php elseif ($emptyExisting !== ''): ?>
        <div class="lms-file-grid-empty text-muted small"><?= e($emptyExisting) ?></div>
    <?php endif; ?>
</div>
