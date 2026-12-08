<?php
/**
 * Teacher LMS — Phí dịch vụ: giao dịch của mình (TCH-05, mockup Phí dịch vụ.png).
 * Data do source chuẩn bị: $dateFrom, $dateTo, $studentId, $students,
 * $transactions, $summary, $tickSummary, $demoteWarning, $alias.
 */
$fmtMoney = function ($v) {
    return lpdv_money($v);
};
?>
<?php if ($demoteWarning !== ''): ?>
    <div class="lms-alert lms-alert-warning" role="alert">
        <i class="fa-solid fa-triangle-exclamation me-2"></i>
        <strong>Cảnh báo vi phạm:</strong> <?= e($demoteWarning) ?>
        <a href="<?= e(lms_url('lms-vi-pham')) ?>" class="alert-link ms-1">Xem chi tiết</a>
    </div>
<?php endif; ?>

<form method="get" action="<?= e(lms_url($alias)) ?>" class="lms-pdv-form">
    <div class="lms-pdv-row">
        <label class="lms-pdv-label" for="lmld-pdv-total">Tổng tiền:</label>
        <div class="lms-pdv-control">
            <?php lms_component('form/addon_input', array(
                'name'     => '',
                'id'       => 'lmld-pdv-total',
                'value'    => $fmtMoney($summary['thuc_nhan']),
                'suffix'   => 'VND',
                'readonly' => true,
                'bare'     => true,
            )); ?>
        </div>
    </div>

    <div class="lms-pdv-row">
        <label class="lms-pdv-label" for="lmld-pdv-student">Chọn học viên</label>
        <div class="lms-pdv-control">
            <?php
            $studentOptions = array('' => 'Tất cả học viên');
            foreach ($students as $st) {
                $studentOptions[(string) (int) $st['user_id']] = (string) $st['full_name'];
            }
            lms_component('form/select', array(
                'name'    => 'student_id',
                'id'      => 'lmld-pdv-student',
                'options' => $studentOptions,
                'value'   => (string) $studentId,
                'bare'    => true,
                'class'   => 'form-select',
                'attrs'   => array('aria-label' => 'Chọn học viên'),
            ));
            ?>
        </div>
    </div>

    <div class="lms-pdv-row">
        <label class="lms-pdv-label">Chọn khoảng thời gian</label>
        <div class="lms-pdv-control">
            <div class="lms-pdv-dates">
                <?php lms_component('form/date_picker', array(
                    'name'     => 'date_from',
                    'id'       => 'lmld-pdv-from',
                    'value'    => $dateFrom,
                    'required' => true,
                    'bare'     => true,
                )); ?>
                <span class="lms-pdv-date-sep">-</span>
                <?php lms_component('form/date_picker', array(
                    'name'     => 'date_to',
                    'id'       => 'lmld-pdv-to',
                    'value'    => $dateTo,
                    'required' => true,
                    'bare'     => true,
                )); ?>
            </div>
        </div>
    </div>

    <div class="lms-pdv-actions">
        <?php lms_component('button', array(
            'label'   => 'Tìm kiếm',
            'type'    => 'submit',
            'variant' => 'primary',
            'icon'    => 'fa-solid fa-magnifying-glass',
        )); ?>
    </div>
</form>

<div class="table-responsive mt-4">
    <table class="table table-bordered align-middle text-center lms-table mb-0">
        <thead class="table-light">
            <tr>
                <th style="width: 20%;">Ngày</th>
                <th style="width: 20%;">Mã lớp</th>
                <th style="width: 18%;">Số tiền</th>
                <th>Nội dung</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($transactions)): ?>
                <tr>
                    <td colspan="4" class="text-center py-4 text-muted">
                        Chưa có giao dịch nào trong khoảng thời gian đã chọn.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($transactions as $t): ?>
                    <?php
                    $amount   = (float) $t['amount'];
                    ?>
                    <tr>
                        <td class="text-nowrap"><?= e(lpdv_time_label($t)) ?></td>
                        <td class="text-nowrap"><?= e(lpdv_class_code_label($t)) ?></td>
                        <td class="text-nowrap fw-semibold">
                            <?= $amount < 0 ? '- ' : '+' ?><?= e($fmtMoney(abs($amount))) ?>
                        </td>
                        <td class="text-wrap"><?= e(lpdv_description($t)) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php lms_component('pagination', array(
    'base_url'    => lms_url($alias),
    'page'        => $page,
    'total_pages' => $totalPages,
    'params'      => array(
        'student_id' => $studentId > 0 ? (string) $studentId : '',
        'date_from'  => $dateFrom,
        'date_to'    => $dateTo,
    ),
)); ?>
