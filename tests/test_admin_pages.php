<?php
declare(strict_types=1);

$route = $argv[1] ?? '';
if (!in_array($route, ['dashboard', 'candidates'], true)) {
    fwrite(STDERR, "Usage: php tests/test_admin_pages.php dashboard|candidates\n");
    exit(2);
}

$databasePath = sys_get_temp_dir() . '/seku-admin-test-' . bin2hex(random_bytes(6)) . '.sqlite';
putenv('SEKU_SQLITE_PATH=' . $databasePath);
putenv('SEKU_INITIAL_DATA_SQL=');
putenv('SEKU_ENABLE_DEMO_TRANSCRIPTS=0');
putenv('SESSION_SECRET=local-test-key-only');
register_shutdown_function(static function () use ($databasePath): void {
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $path) {
        if (is_file($path)) unlink($path);
    }
});

session_id(bin2hex(random_bytes(16)));
session_start();
$_SESSION['admin_logged_in'] = true;
$_SESSION['admin_username'] = 'test-admin';
session_write_close();
$_SERVER['REQUEST_METHOD'] = 'GET';

ob_start();
include dirname(__DIR__) . ($route === 'dashboard' ? '/admin-dashboard.php' : '/candidates-list.php');
$html = (string)ob_get_clean();

$expected = $route === 'dashboard' ? 'Local ML Data Quality Review' : 'Candidates';
if (!str_contains($html, $expected)) {
    fwrite(STDERR, "FAIL: {$route} page did not render its expected section\n");
    exit(1);
}
if (http_response_code() >= 500) {
    fwrite(STDERR, "FAIL: {$route} page returned an error response\n");
    exit(1);
}

session_destroy();
fwrite(STDOUT, "PASS: {$route} page renders for an administrator on a clean install\n");
