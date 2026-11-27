<?php
/**
 * Concurrency worker script cho test race condition.
 * Chạy độc lập qua CLI process và BẮT BUỘC chỉ trỏ tới database test (_test).
 */
$teacherId = isset($argv[1]) ? (int) $argv[1] : 0;
$envTestDb = getenv('LMS_TEST_DB');
$testDbName = isset($argv[2]) && trim((string) $argv[2]) !== ''
    ? trim((string) $argv[2])
    : (is_string($envTestDb) ? trim($envTestDb) : '');

// Safety check (fail-closed): Bắt buộc phải truyền rõ tên DB test kết thúc bằng _test, không fallback ngầm
if ($testDbName === '' || !preg_match('/_test$/i', $testDbName)) {
    fwrite(STDERR, "SAFETY VIOLATION: worker_payroll_race requires an explicit test database ending with _test! Attempted: '{$testDbName}'\n");
    exit(2);
}

putenv('LMS_TEST_DB=' . $testDbName);
putenv('LMS_DB_NAME=' . $testDbName);
$_ENV['LMS_TEST_DB'] = $testDbName;
$_ENV['LMS_DB_NAME'] = $testDbName;

require __DIR__ . '/bootstrap.php';

$cfg = lms_db_config();
$cfg['name'] = $testDbName;
$db = new \LmsDb($cfg);

$connectedDbRow = $db->safeFetchOne('SELECT DATABASE() AS db_name');
$connectedDb = isset($connectedDbRow['db_name']) ? (string) $connectedDbRow['db_name'] : '';
if (strpos($connectedDb, '_test') === false || $connectedDb !== $testDbName) {
    fwrite(STDERR, "SAFETY VIOLATION: Connected database '{$connectedDb}' does not match test database '{$testDbName}'!\n");
    exit(2);
}

$svc = new \Lms\PayrollService($db);
$result = $svc->syncPayableSessionsForRange(array($teacherId), '2026-10-01', '2026-10-31');
if (is_array($result)) {
    $result['db_name'] = $connectedDb;
}
echo json_encode($result);
