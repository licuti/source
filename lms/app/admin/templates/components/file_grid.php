<?php
/**
 * LMS Shared Component: file_grid
 * Hiển thị danh sách tệp đã lưu dưới dạng chip tải xuống.
 *
 * Props:
 * @var array  $files       Danh sách đường dẫn tương đối (VD: test/202610/abc.pdf)
 * @var string $empty       Nội dung khi không có tệp
 * @var string $class       Class CSS bổ sung cho lưới
 * @var bool   $removable   Cho phép đánh dấu xoá tệp cũ
 * @var string $remove_name Tên input khi xoá (mặc định: remove_files[])
 *
 * PHP 7.3 compatible.
 */

$files      = isset($files) && is_array($files) ? $files : array();
$empty      = isset($empty) ? (string) $empty : '';
$extra      = isset($class) ? (string) $class : '';
$removable  = !empty($removable);
$removeName = isset($remove_name) && $remove_name !== '' ? (string) $remove_name : 'remove_files[]';

if (empty($files)) {
    if ($empty !== '') {
        echo '<div class="lms-file-grid-empty text-muted small">' . e($empty) . '</div>';
    }
    return;
}

$iconFor = function ($path) {
    $ext = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));
    if ($ext === 'pdf') {
        return 'fa-solid fa-file-pdf text-danger';
    }
    if (in_array($ext, array('doc', 'docx'), true)) {
        return 'fa-solid fa-file-word text-primary';
    }
    if (in_array($ext, array('xls', 'xlsx'), true)) {
        return 'fa-solid fa-file-excel text-success';
    }
    if (in_array($ext, array('ppt', 'pptx'), true)) {
        return 'fa-solid fa-file-powerpoint text-warning';
    }
    if (in_array($ext, array('jpg', 'jpeg', 'png', 'gif', 'webp'), true)) {
        return 'fa-solid fa-file-image text-info';
    }
    if ($ext === 'zip') {
        return 'fa-solid fa-file-zipper text-secondary';
    }
    return 'fa-solid fa-file text-secondary';
};
?>
<div class="lms-file-grid<?= $extra !== '' ? ' ' . e($extra) : '' ?>">
    <?php foreach ($files as $file): ?>
        <?php $path = (string) $file; $name = basename($path); ?>
        <?php if ($removable): ?>
            <div class="lms-file-chip is-removable" data-existing-file="<?= e($path) ?>">
                <i class="<?= e($iconFor($path)) ?> lms-file-chip-icon"></i>
                <a href="<?= e(lms_upload_url($path)) ?>" target="_blank" rel="noopener"
                   class="lms-file-chip-name text-decoration-none text-reset" title="<?= e($name) ?>">
                    <?= e($name) ?>
                </a>
                <a href="<?= e(lms_upload_url($path)) ?>" target="_blank" rel="noopener"
                   class="lms-file-chip-action text-muted" title="Tải xuống">
                    <i class="fa-solid fa-download"></i>
                </a>
                <button type="button" class="lms-file-chip-remove" data-remove-existing-btn
                        title="Bỏ tệp này" aria-label="Bỏ tệp <?= e($name) ?>">
                    <i class="fa-solid fa-xmark"></i>
                </button>
                <input type="hidden" name="<?= e($removeName) ?>" value="<?= e($path) ?>" disabled data-remove-existing-input>
            </div>
        <?php else: ?>
            <a href="<?= e(lms_upload_url($path)) ?>" target="_blank" rel="noopener"
               class="lms-file-chip" title="<?= e($name) ?>">
                <i class="<?= e($iconFor($path)) ?> lms-file-chip-icon"></i>
                <span class="lms-file-chip-name"><?= e($name) ?></span>
                <i class="fa-solid fa-download lms-file-chip-action"></i>
            </a>
        <?php endif; ?>
    <?php endforeach; ?>
</div>
