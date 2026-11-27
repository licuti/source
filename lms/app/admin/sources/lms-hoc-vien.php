<?php
/**
 * Admin LMS — Quản lý học viên (Redirect shim sang module lms-tai-khoan).
 *
 * SEC-02: Toàn bộ thao tác quản lý học viên đã được chuyển sang module tập trung
 * lms-tai-khoan sử dụng chuẩn POST + CSRF token. File này đóng vai trò redirect shim
 * để đảm bảo tương thích ngược các liên kết cũ, loại bỏ hoàn toàn các handler GET.
 *
 * PHP 7.3 compatible.
 */

if (!defined('_source')) {
    die('Error');
}

$tabAction = (isset($a) && $a === 'them') ? 'them-hoc-vien' : ((isset($a) && $a === 'sua') ? 'sua-hoc-vien' : 'man');
$redirectParams = array('tab' => 'hoc-vien');
if (isset($_GET['id'])) {
    $redirectParams['id'] = (int) $_GET['id'];
}
header('Location: ' . lms_url('lms-tai-khoan', $tabAction, $redirectParams));
exit;
