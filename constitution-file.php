<?php
if (session_status() === PHP_SESSION_NONE) session_start();

$isStudent = !empty($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;
$isAdmin = !empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
if (!$isStudent && !$isAdmin) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db.php';
$db = getDB();
$constitutionId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$constitutionId || $constitutionId < 1) {
    http_response_code(404);
    exit('Constitution not found.');
}

$stmt = $db->prepare("SELECT academic_year, version_number, original_filename, file_content, sha256
    FROM constitutions WHERE constitution_id=? LIMIT 1");
$stmt->execute([$constitutionId]);
$constitution = $stmt->fetch();
if (!$constitution) {
    http_response_code(404);
    exit('Constitution not found.');
}

$contents = $constitution['file_content'];
if (is_resource($contents)) $contents = stream_get_contents($contents);
if (!is_string($contents) || $contents === '' || !hash_equals((string)$constitution['sha256'], hash('sha256', $contents))) {
    http_response_code(500);
    exit('The stored constitution failed its integrity check.');
}

$filenameYear = str_replace('/', '-', preg_replace('/[^0-9\/]/', '', (string)$constitution['academic_year']));
$filename = 'SEKU-Constitution-' . $filenameYear
    . '-v' . (int)$constitution['version_number'] . '.pdf';
$disposition = isset($_GET['download']) && (string)$_GET['download'] === '1' ? 'attachment' : 'inline';
header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($contents));
header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
echo $contents;
exit;
