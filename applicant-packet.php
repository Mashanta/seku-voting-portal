<?php
session_start();
if (empty($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: admin-login.php');
    exit;
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/applicant-packet-lib.php';

try {
    $pdo = getDB();
    $packetId = (int)($_GET['id'] ?? 0);
    if ($packetId > 0) {
        $stmt = $pdo->prepare("SELECT ap.*, e.election_name
            FROM applicant_pdf_packets ap
            JOIN elections e ON e.election_id=ap.election_id
            WHERE ap.packet_id=?");
        $stmt->execute([$packetId]);
        $packet = $stmt->fetch();
        $secret = trim((string)getenv('SESSION_SECRET'));
        if (!$packet || $secret === '') {
            http_response_code($packet ? 503 : 404);
            exit('The signed applicant PDF is unavailable.');
        }
        $pdfBytes = (string)$packet['pdf_content'];
        $validPdfHash = hash_equals((string)$packet['pdf_sha256'], hash('sha256', $pdfBytes));
        $expectedHmac = hash_hmac(
            'sha256',
            json_encode(applicantPacketIntegrityFields($packet), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            $secret
        );
        if (!$validPdfHash || !hash_equals((string)$packet['integrity_hmac'], $expectedHmac)) {
            http_response_code(409);
            exit('The saved applicant PDF did not pass its integrity check. Contact the system administrator.');
        }
        $config = applicantPacketConfig((string)$packet['packet_type']);
        $filename = $config['filename'] . '-' . preg_replace('/[^0-9A-Za-z_-]/', '-', (string)$packet['election_name'])
            . '-v' . (int)$packet['version_number'] . '.pdf';
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        header('Cache-Control: private, no-store, max-age=0');
        echo $pdfBytes;
        exit;
    }

    $packetType = (string)($_GET['preview'] ?? '');
    $config = applicantPacketConfig($packetType);
    $electionId = (int)($_GET['election_id'] ?? 0);
    $electionStmt = $pdo->prepare("SELECT * FROM elections
        WHERE election_id=? AND is_active=1");
    $electionStmt->execute([$electionId]);
    $election = $electionStmt->fetch();
    if (!$election || (int)($election['applications_open'] ?? 1) !== 0
        || (int)($election['applications_ever_opened'] ?? 0) !== 1) {
        http_response_code(403);
        exit('Draft applicant PDFs are available only after the application period has closed.');
    }
    $candidates = getApplicantPacketCandidates($pdo, $electionId, $packetType);
    $pdfBytes = renderApplicantPacketPdf($election, $packetType, $candidates);
    $filename = $config['filename'] . '-draft.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdfBytes));
    header('Cache-Control: private, no-store, max-age=0');
    echo $pdfBytes;
} catch (Throwable $e) {
    error_log('Applicant packet request failed: ' . $e->getMessage());
    http_response_code(500);
    exit('The applicant PDF could not be prepared. Please try again or contact the system administrator.');
}
