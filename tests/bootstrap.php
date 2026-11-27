<?php
/**
 * Bootstrap cho PHPUnit: nạp composer autoload + LMS lib.
 *
 * Test DB mặc định là phuongnamv_db_lms_test (bản copy), KHÔNG đụng DB thật.
 * Override qua env LMS_TEST_DB (chỉ nên dùng DB test).
 */

if (!defined('_LMS_PORTAL')) {
    define('_LMS_PORTAL', 'admin');
}

if (!defined('_LMS_FILE_SECRET')) {
    define('_LMS_FILE_SECRET', 'c990c76cb3d4bfa5e6e584f93498e7bb0e972f09915383f986fb8a221f434df8');
}

$testDbName = getenv('LMS_TEST_DB') ?: 'phuongnamv_db_lms_test';
putenv('LMS_TEST_DB=' . $testDbName);
putenv('LMS_DB_NAME=' . $testDbName);
$_ENV['LMS_TEST_DB'] = $testDbName;
$_ENV['LMS_DB_NAME'] = $testDbName;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require $root . '/lms/lib/lms_bootstrap.php';
