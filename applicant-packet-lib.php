<?php
require_once __DIR__ . '/vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

class ApplicantPacketException extends RuntimeException {}

function applicantPacketConfig(string $packetType): array {
    return match ($packetType) {
        'sgc' => [
            'position_type' => 'Big Six',
            'title' => 'SGC Applicant List',
            'filename' => 'sgc-applicants',
        ],
        'delegates' => [
            'position_type' => 'Delegate',
            'title' => 'Department Delegates Applicant List',
            'filename' => 'delegate-applicants',
        ],
        default => throw new InvalidArgumentException('Choose either the SGC or delegate applicant list.'),
    };
}

function getApplicantPacketCandidates(PDO $pdo, int $electionId, string $packetType): array {
    $config = applicantPacketConfig($packetType);
    $stmt = $pdo->prepare("
        SELECT c.candidate_id, c.campaign_statement, c.passport_photo,
               s.first_name, s.surname,
               sc.school_name, d.dept_name, p.position_name
        FROM candidates c
        JOIN students s ON s.student_id = c.student_id
        JOIN positions p ON p.position_id = c.position_id
        JOIN schools sc ON sc.school_id = s.school_id
        JOIN departments d ON d.dept_id = s.dept_id
        WHERE p.election_id = ? AND p.position_type = ?
        ORDER BY p.position_name COLLATE NOCASE, s.surname COLLATE NOCASE,
                 s.first_name COLLATE NOCASE, c.candidate_id
    ");
    $stmt->execute([$electionId, $config['position_type']]);
    return $stmt->fetchAll();
}

function applicantPacketPhotoPath(?string $relativePath): ?string {
    if (!$relativePath || !preg_match('~^uploads/candidates/[A-Za-z0-9._-]+$~D', $relativePath)) {
        return null;
    }
    $directory = realpath(__DIR__ . '/uploads/candidates');
    $file = realpath(__DIR__ . '/' . $relativePath);
    if (!$directory || !$file || !str_starts_with($file, $directory . DIRECTORY_SEPARATOR) || !is_file($file)) {
        return null;
    }
    return $file;
}

function applicantPacketCandidateDigest(array $candidates): string {
    $snapshot = [];
    foreach ($candidates as $candidate) {
        $photoPath = applicantPacketPhotoPath($candidate['passport_photo'] ?? null);
        $snapshot[] = [
            'candidate_id' => (int)$candidate['candidate_id'],
            'full_name' => trim((string)$candidate['first_name'] . ' ' . (string)$candidate['surname']),
            'school_name' => (string)$candidate['school_name'],
            'dept_name' => (string)$candidate['dept_name'],
            'position_name' => (string)$candidate['position_name'],
            'campaign_statement' => (string)($candidate['campaign_statement'] ?? ''),
            'photo_sha256' => $photoPath ? hash_file('sha256', $photoPath) : null,
        ];
    }
    return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
}

function applicantPacketPhotoDataUri(?string $relativePath): ?string {
    $path = applicantPacketPhotoPath($relativePath);
    if (!$path) return null;
    $bytes = @file_get_contents($path);
    if ($bytes === false || $bytes === '') return null;

    // Resize with GD when it is available, so the PDF stays small.
    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')
        && function_exists('imagecreatetruecolor') && function_exists('imagecopyresampled')) {
        $source = @imagecreatefromstring($bytes);
        if ($source) {
            $width = imagesx($source);
            $height = imagesy($source);
            if ($width > 0 && $height > 0) {
                $scale = min(1, 360 / $width, 440 / $height);
                $targetWidth = max(1, (int)round($width * $scale));
                $targetHeight = max(1, (int)round($height * $scale));
                $target = imagecreatetruecolor($targetWidth, $targetHeight);
                $white = imagecolorallocate($target, 255, 255, 255);
                imagefill($target, 0, 0, $white);
                imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
                ob_start();
                imagejpeg($target, null, 78);
                $jpeg = ob_get_clean();
                imagedestroy($source);
                imagedestroy($target);
                if ($jpeg !== false && $jpeg !== '') {
                    return 'data:image/jpeg;base64,' . base64_encode($jpeg);
                }
            } else {
                imagedestroy($source);
            }
        }
    }

    // Fallback for hosts without GD: embed the original image directly.
    $mime = '';
    if (class_exists('finfo')) {
        $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($path);
    }
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
        $info = @getimagesize($path);
        $mime = match ($info[2] ?? 0) {
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_PNG  => 'image/png',
            IMAGETYPE_GIF  => 'image/gif',
            IMAGETYPE_WEBP => 'image/webp',
            default        => '',
        };
    }
    return $mime !== '' ? 'data:' . $mime . ';base64,' . base64_encode($bytes) : null;
}

function applicantPacketEscape(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function renderApplicantPacketPdf(
    array $election,
    string $packetType,
    array $candidates,
    ?array $signature = null
): string {
    $config = applicantPacketConfig($packetType);
    $electionName = applicantPacketEscape((string)($election['election_name'] ?? 'SEKU Student Elections'));
    $generatedAt = applicantPacketEscape(gmdate('j F Y, H:i') . ' UTC');
    $applicantCountLabel = count($candidates) . ' applicant' . (count($candidates) === 1 ? '' : 's');
    $draftBanner = $signature === null
        ? '<div class="draft-banner">DRAFT — REVIEW COPY — NOT SIGNED FOR SUBMISSION</div>'
        : '';

    $candidateRows = '';
    foreach ($candidates as $index => $candidate) {
        $photo = applicantPacketPhotoDataUri($candidate['passport_photo'] ?? null);
        $photoMarkup = $photo
            ? '<img class="photo" src="' . $photo . '" alt="Applicant photo">'
            : '<div class="photo missing-photo">PHOTO<br>NOT PROVIDED</div>';
        $fullName = applicantPacketEscape(trim((string)$candidate['first_name'] . ' ' . (string)$candidate['surname']));
        $school = applicantPacketEscape((string)$candidate['school_name']);
        $department = applicantPacketEscape((string)$candidate['dept_name']);
        $position = applicantPacketEscape((string)$candidate['position_name']);
        $statement = trim((string)($candidate['campaign_statement'] ?? ''));
        $statementMarkup = $statement === ''
            ? '<span class="no-statement">No campaign agenda or manifesto was submitted.</span>'
            : nl2br(applicantPacketEscape($statement), false);
        $candidateRows .= '
            <table class="candidate" role="presentation">
                <tr>
                    <td class="photo-cell">' . $photoMarkup . '</td>
                    <td class="details-cell">
                        <div class="candidate-number">APPLICANT ' . ($index + 1) . '</div>
                        <h2>' . $fullName . '</h2>
                        <div class="detail"><strong>Position applied for:</strong> ' . $position . '</div>
                        <div class="detail"><strong>School:</strong> ' . $school . '</div>
                        <div class="detail"><strong>Department:</strong> ' . $department . '</div>
                        <div class="manifesto-label">Agenda / Manifesto</div>
                        <div class="manifesto">' . $statementMarkup . '</div>
                    </td>
                </tr>
            </table>';
    }

    if ($candidateRows === '') {
        $candidateRows = '<div class="empty-state">No applicants were recorded for this list by the time applications closed.</div>';
    }

    $signoff = '';
    if ($signature !== null) {
        $signer = applicantPacketEscape((string)$signature['signer_name']);
        $signedAt = applicantPacketEscape((string)$signature['signed_at'] . ' UTC');
        $digest = applicantPacketEscape(substr((string)$signature['candidate_sha256'], 0, 24));
        $signoff = '
            <section class="signoff">
                <div class="signoff-kicker">OFFICIAL REVIEW &amp; SIGNATURES</div>
                <h2>Approval and Registrar submission</h2>
                <p class="signoff-intro">This packet contains ' . $applicantCountLabel . ' for ' . $electionName . '.</p>
                <div class="signature-box">
                    <div class="signature-role">Chief Electoral Registrar</div>
                    <div class="system-signature">Electronically approved by: <strong>' . $signer . '</strong></div>
                    <div class="signed-date">Recorded on ' . $signedAt . '</div>
                    <div class="signed-date">Applicant-list reference: SHA-256 ' . $digest . '…</div>
                    <div class="signature-disclaimer">The typed name is an acknowledgement recorded by the election system; it is not a cryptographic signature or independent identity check.</div>
                </div>
                <div class="registrar-box">
                    <div class="signature-role">Academic Registrar</div>
                    <div class="signature-line"></div>
                    <div class="line-label">Signature</div>
                    <div class="registrar-date-line"></div>
                    <div class="line-label">Date and official stamp</div>
                </div>
            </section>';
    }

    $html = '<!doctype html>
    <html lang="en"><head><meta charset="UTF-8"><style>
        @page { margin: 20mm 16mm 22mm; }
        body { font-family: "DejaVu Sans", sans-serif; color: #172b42; font-size: 10pt; line-height: 1.45; }
        .top-rule { height: 8px; background: #0b2a4a; margin: -20mm -16mm 18px; }
        .header { border-bottom: 2px solid #e4b93f; padding: 0 0 14px; margin-bottom: 18px; }
        .institution { color: #64748b; font-size: 8pt; letter-spacing: 1.2px; font-weight: bold; text-transform: uppercase; }
        h1 { margin: 5px 0 4px; color: #0b2a4a; font-size: 22pt; }
        .election { color: #526579; font-size: 10pt; }
        .summary { margin-top: 11px; color: #334155; font-size: 9pt; }
        .draft-banner { background: #fff4d6; border: 1px solid #e7bb43; color: #7b5200; padding: 8px 10px; font-size: 9pt; font-weight: bold; text-align: center; margin: 10px 0 14px; }
        .candidate { width: 100%; border-collapse: collapse; border-bottom: 1px solid #d7e0e8; margin: 0 0 14px; page-break-inside: avoid; }
        .photo-cell { width: 116px; vertical-align: top; padding: 10px 12px 13px 0; }
        .photo { width: 104px; height: 126px; object-fit: cover; border: 1px solid #cbd5e1; border-radius: 3px; }
        .missing-photo { background: #f1f5f9; color: #64748b; text-align: center; padding-top: 45px; height: 80px; font-size: 8pt; font-weight: bold; }
        .details-cell { vertical-align: top; padding: 9px 0 13px; }
        .candidate-number { color: #a27808; font-size: 7pt; font-weight: bold; letter-spacing: 1px; }
        h2 { color: #0b2a4a; margin: 3px 0 7px; font-size: 13pt; }
        .detail { margin: 2px 0; font-size: 9pt; }
        .manifesto-label { margin-top: 9px; color: #0b2a4a; font-size: 8pt; font-weight: bold; text-transform: uppercase; }
        .manifesto { margin-top: 3px; color: #334155; font-size: 9pt; white-space: normal; overflow-wrap: break-word; }
        .no-statement { color: #64748b; font-style: italic; }
        .empty-state { border: 1px solid #cbd5e1; background: #f8fafc; padding: 22px; color: #475569; text-align: center; margin: 20px 0; }
        .signoff { page-break-before: always; }
        .signoff-kicker { color: #a27808; font-size: 8pt; letter-spacing: 1.1px; font-weight: bold; }
        .signoff h2 { font-size: 17pt; margin: 7px 0; }
        .signoff-intro { color: #526579; margin-bottom: 24px; }
        .signature-box, .registrar-box { border: 1px solid #ccd6e0; padding: 16px; margin: 14px 0; page-break-inside: avoid; }
        .signature-role { color: #0b2a4a; font-size: 11pt; font-weight: bold; margin-bottom: 12px; }
        .system-signature { font-size: 10pt; }
        .signed-date { margin-top: 5px; color: #526579; font-size: 8pt; }
        .signature-disclaimer { border-top: 1px solid #e2e8f0; margin-top: 12px; padding-top: 8px; color: #64748b; font-size: 7pt; }
        .signature-line { height: 28px; border-bottom: 1px solid #334155; }
        .registrar-date-line { width: 48%; height: 24px; border-bottom: 1px solid #334155; margin-top: 17px; }
        .line-label { color: #64748b; font-size: 8pt; margin-top: 3px; }
    </style></head><body>
        <div class="top-rule"></div>
        <header class="header">
            <div class="institution">South Eastern Kenya University · Electoral Commission</div>
            <h1>' . applicantPacketEscape($config['title']) . '</h1>
            <div class="election">' . $electionName . '</div>
            <div class="summary">Applicants: <strong>' . count($candidates) . '</strong> &nbsp; · &nbsp; Prepared: ' . $generatedAt . '<br>
                This list includes all recorded applications, regardless of approval status.</div>
        </header>
        ' . $draftBanner . $candidateRows . $signoff . '
    </body></html>';

    $options = new Options();
    $options->set('defaultFont', 'DejaVu Sans');
    $options->set('isRemoteEnabled', false);
    $options->set('isPhpEnabled', false);
    $options->setChroot(__DIR__);
    $options->setTempDir(sys_get_temp_dir());
    $dompdf = new Dompdf($options);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->render();
    $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
    $dompdf->getCanvas()->page_text(470, 810, 'Page {PAGE_NUM} / {PAGE_COUNT}', $font, 7, [0.35, 0.41, 0.48]);
    return $dompdf->output();
}

function applicantPacketIntegrityFields(array $packet): array {
    return [
        'election_id' => (int)$packet['election_id'],
        'packet_type' => (string)$packet['packet_type'],
        'version_number' => (int)$packet['version_number'],
        'candidate_count' => (int)$packet['candidate_count'],
        'candidate_sha256' => (string)$packet['candidate_sha256'],
        'pdf_sha256' => (string)$packet['pdf_sha256'],
        'signer_name' => (string)$packet['signer_name'],
        'admin_username' => (string)$packet['admin_username'],
        'signed_at' => (string)$packet['signed_at'],
    ];
}

function getLatestApplicantPacket(PDO $pdo, int $electionId, string $packetType): ?array {
    applicantPacketConfig($packetType);
    $stmt = $pdo->prepare("SELECT packet_id, election_id, packet_type, version_number, candidate_count,
        candidate_sha256, pdf_sha256, integrity_hmac, signer_name, admin_username, signed_at
        FROM applicant_pdf_packets
        WHERE election_id=? AND packet_type=?
        ORDER BY version_number DESC LIMIT 1");
    $stmt->execute([$electionId, $packetType]);
    $packet = $stmt->fetch();
    return $packet ?: null;
}

function createSignedApplicantPacket(
    PDO $pdo,
    int $electionId,
    string $packetType,
    string $signerName,
    string $adminUsername
): int {
    applicantPacketConfig($packetType);
    $secret = trim((string)getenv('SESSION_SECRET'));
    if ($secret === '') {
        throw new ApplicantPacketException('The server signing secret is not configured.');
    }
    $electionStmt = $pdo->prepare("SELECT * FROM elections WHERE election_id=? AND is_active=1");
    $electionStmt->execute([$electionId]);
    $election = $electionStmt->fetch();
    if (!$election || (int)($election['applications_open'] ?? 1) !== 0
        || (int)($election['applications_ever_opened'] ?? 0) !== 1) {
        throw new ApplicantPacketException('Applicant PDFs are available only after an opened application period has closed.');
    }

    $candidates = getApplicantPacketCandidates($pdo, $electionId, $packetType);
    $candidateDigest = applicantPacketCandidateDigest($candidates);
    $latest = getLatestApplicantPacket($pdo, $electionId, $packetType);
    if ($latest && hash_equals((string)$latest['candidate_sha256'], $candidateDigest)) {
        throw new ApplicantPacketException('This applicant list is already signed. Download the existing signed PDF instead.');
    }

    $signedAt = gmdate('Y-m-d H:i:s');
    $versionQuery = $pdo->prepare("SELECT COALESCE(MAX(version_number), 0) + 1
        FROM applicant_pdf_packets WHERE election_id=? AND packet_type=?");
    $versionQuery->execute([$electionId, $packetType]);
    $version = (int)$versionQuery->fetchColumn();
    $packet = [
        'election_id' => $electionId,
        'packet_type' => $packetType,
        'version_number' => $version,
        'candidate_sha256' => $candidateDigest,
        'signer_name' => $signerName,
        'admin_username' => $adminUsername,
        'signed_at' => $signedAt,
    ];
    $pdfBytes = renderApplicantPacketPdf($election, $packetType, $candidates, $packet);
    $packet['pdf_sha256'] = hash('sha256', $pdfBytes);
    $packet['candidate_count'] = count($candidates);
    $integrityHmac = hash_hmac(
        'sha256',
        json_encode(applicantPacketIntegrityFields($packet), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        $secret
    );

    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare("INSERT INTO applicant_pdf_packets
            (election_id, packet_type, version_number, candidate_count, candidate_sha256, pdf_sha256,
             integrity_hmac, signer_name, admin_username, signed_at, pdf_content)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $insert->bindValue(1, $electionId, PDO::PARAM_INT);
        $insert->bindValue(2, $packetType);
        $insert->bindValue(3, $version, PDO::PARAM_INT);
        $insert->bindValue(4, count($candidates), PDO::PARAM_INT);
        $insert->bindValue(5, $candidateDigest);
        $insert->bindValue(6, $packet['pdf_sha256']);
        $insert->bindValue(7, $integrityHmac);
        $insert->bindValue(8, $signerName);
        $insert->bindValue(9, $adminUsername);
        $insert->bindValue(10, $signedAt);
        $insert->bindValue(11, $pdfBytes, PDO::PARAM_LOB);
        $insert->execute();
        $packetId = (int)$pdo->lastInsertId();
        $pdo->commit();
        return $packetId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
