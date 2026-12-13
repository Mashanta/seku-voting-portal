<?php
session_start();

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: admin-login.php'); exit;
}
if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}
$adminCsrfToken = $_SESSION['admin_csrf'];

require_once 'db.php';
require_once 'applicant-packet-lib.php';
require_once 'data-quality-ml.php';
$db = getDB();
$dataQualityReview = runLocalDataQualityReview($db);
$academicImportStatus = getAcademicImportStatus($db);
$demoTranscriptStatus = $academicImportStatus['demo_transcripts'] ?? [];

$success = '';
$error   = '';
$unmatchedAcademicResultCount = (int)($academicImportStatus['unmatched_student_result_rows'] ?? 0);
$syntheticDemoResultCount = (int)($academicImportStatus['published_synthetic_demo_rows'] ?? 0);
$generatedDemoTranscriptRows = (int)($demoTranscriptStatus['rows_added'] ?? 0);
$demoTranscriptStudentsCovered = (int)($demoTranscriptStatus['students_covered'] ?? 0);
$demoTranscriptStudentsTotal = (int)($demoTranscriptStatus['students_total'] ?? 0);
$demoTranscriptTermsCovered = (int)($demoTranscriptStatus['terms_covered'] ?? 0);
$shouldNotifyApplicationOpen = false;
$applicationNoticeServiceInstalled = is_file(__DIR__ . '/application-notifications.php')
    && is_file(__DIR__ . '/vendor/autoload.php');
$applicationNoticeSmtpConfigured = trim((string)getenv('SMTP_USER')) !== ''
    && trim((string)getenv('SMTP_PASS')) !== '';
$applicationNoticeAvailable = $applicationNoticeServiceInstalled && $applicationNoticeSmtpConfigured;
$applicationNoticeUnavailableMessage = !$applicationNoticeServiceInstalled
    ? 'The PHPMailer service or Composer dependencies are missing.'
    : (!$applicationNoticeSmtpConfigured
        ? 'Add SMTP_USER and SMTP_PASS to Replit Secrets to enable student email notices.'
        : '');

// ── Auto-close / auto-open sessions based on scheduled times ─────────────────
$autoChanges = checkAndAutoCloseSessions($db);
if (in_array('applications_opened', $autoChanges, true)) {
    $shouldNotifyApplicationOpen = false;
    $success = "Application window was automatically opened as scheduled. Review it below, then confirm and sign the separate notice action before sending student emails.";
}
if (in_array('applications_closed', $autoChanges)) $success = "Application window was automatically closed as scheduled. No further applications will be accepted.";
if (in_array('session1_opened', $autoChanges)) $success = "Session 1 was automatically opened as scheduled.";
if (in_array('session1_closed', $autoChanges)) $success = "Session 1 was automatically closed as scheduled. Winning delegates have been computed.";
if (in_array('session2_opened', $autoChanges)) $success = "Session 2 was automatically opened as scheduled. Notify winning delegates below.";
if (in_array('session2_closed', $autoChanges)) $success = "Session 2 was automatically closed as scheduled. Results remain private until announced.";
if (in_array('applications_blocked_missing_constitution', $autoChanges, true)
    || in_array('session1_blocked_missing_constitution', $autoChanges, true)
    || in_array('session2_blocked_missing_constitution', $autoChanges, true)) {
    $error = 'A scheduled opening was blocked because the current election year constitution has not been uploaded.';
}
if (in_array('session2_blocked_session1_unannounced', $autoChanges, true)) {
    $error = 'Session 2 is scheduled but remains closed until Session 1 results are announced publicly.';
}

// ── Load active election ──────────────────────────────────────────────────────
$election    = $db->query("SELECT * FROM elections WHERE is_active=1 LIMIT 1")->fetch();
$electionId  = $election ? (int)$election['election_id'] : 0;
$voteSession = $election ? ($election['vote_session'] ?? 'none') : 'none';
$session1ResultsPublished = $election && (int)($election['session1_results_published'] ?? 0) === 1;
$session2ResultsPublished = $election && (int)($election['session2_results_published'] ?? 0) === 1;
$currentElectionYear = getElectionAcademicYear($db, $election);
$semesterSchedule = $electionId ? getElectionSemesterSchedule($db, $electionId) : null;
$semesterRanges = getElectionSemesterDateRanges($semesterSchedule);
$firstSemesterWindowOpen = isWithinFirstSemesterElectionWindow($semesterSchedule);
$semesterReminder = getWeekElevenElectionReminder($db, $election);
$electionTimeline = getConstitutionElectionTimeline($db, $election);
$constitutionYears = array_map('strval', $db->query("SELECT DISTINCT academic_year FROM academic_terms ORDER BY academic_year DESC")->fetchAll(PDO::FETCH_COLUMN));
if (!in_array($currentElectionYear, $constitutionYears, true)) $constitutionYears[] = $currentElectionYear;
foreach ($db->query("SELECT election_name FROM elections")->fetchAll(PDO::FETCH_COLUMN) as $knownElectionName) {
    if (preg_match('~\b(20\d{2}\s*[/–-]\s*20\d{2})\b~u', (string)$knownElectionName, $yearMatch)) {
        $yearLabel = preg_replace('/\s+/', '', str_replace(['–', '-'], '/', $yearMatch[1]));
        if (!in_array($yearLabel, $constitutionYears, true)) $constitutionYears[] = $yearLabel;
    }
}
rsort($constitutionYears, SORT_NATURAL);
$electionConstitutionReady = hasCurrentElectionConstitution($db, $election);
$constitutionVersions = getConstitutionVersions($db);
$adminActivityLogs = $db->query("SELECT admin_username, signer_name, action, outcome, target_ref,
    activity_confirmed, signed_at, signature_hmac IS NOT NULL AS integrity_signed
    FROM admin_activity_log ORDER BY signed_at DESC, activity_id DESC LIMIT 20")->fetchAll();

// ── POST handlers ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Scheduled status notices should not prevent an explicitly submitted admin action.
    $success = '';
    $error = '';
    $action = trim((string)($_POST['action'] ?? ''));
    $requestedAdminAction = $action;
    $activitySignerName = trim((string)($_POST['activity_signature'] ?? ''));
    $activityConfirmed = (string)($_POST['activity_confirmed'] ?? '') === '1';
    if ($action !== '' && (
        empty($_SESSION['admin_csrf']) ||
        !hash_equals($_SESSION['admin_csrf'], (string)($_POST['csrf_token'] ?? ''))
    )) {
        $error = 'Session verification failed. Refresh the page and try again.';
        $action = '';
    }
    if ($action !== '' && (!$activityConfirmed || mb_strlen($activitySignerName) < 2 || mb_strlen($activitySignerName) > 120)) {
        $error = 'Confirm the Chief Registrar activity checkbox and enter your signature name before submitting.';
        $action = '';
    }
    if ($action !== '' && !isAdminActivitySigningConfigured()) {
        $error = 'Signed admin activity records are unavailable because the server signing secret is not configured. Contact the system administrator.';
        $action = '';
    }

    if ($action === 'upload_constitution') {
        $uploadYear = trim((string)($_POST['academic_year'] ?? ''));
        $upload = $_FILES['constitution_file'] ?? null;
        if (!preg_match('/^20\d{2}\/20\d{2}$/', $uploadYear) || !in_array($uploadYear, $constitutionYears, true)) {
            $error = 'Choose a valid academic year from the list.';
        } elseif (!$upload || (int)$upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$upload['tmp_name'])) {
            $uploadError = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
            $error = $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                ? 'The PDF exceeds the server upload limit. The limit is 20 MB.'
                : 'Select a PDF constitution file and try again.';
        } elseif ((int)$upload['size'] < 1 || (int)$upload['size'] > 20 * 1024 * 1024) {
            $error = 'The constitution PDF must be smaller than 20 MB.';
        } else {
            $tmpPath = (string)$upload['tmp_name'];
            $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath);
            $header = file_get_contents($tmpPath, false, null, 0, 5);
            $fileBytes = file_get_contents($tmpPath);
            if ($mimeType !== 'application/pdf' || $header !== '%PDF-' || $fileBytes === false) {
                $error = 'The uploaded file is not a valid PDF.';
            } else {
                try {
                    $safeFilename = preg_replace('/[\x00-\x1F\x7F]/u', '', basename((string)$upload['name']));
                    $safeFilename = mb_substr($safeFilename ?: 'constitution.pdf', 0, 255);
                    $db->beginTransaction();
                    $versionStmt = $db->prepare("SELECT COALESCE(MAX(version_number),0)+1
                        FROM constitutions WHERE academic_year=?");
                    $versionStmt->execute([$uploadYear]);
                    $versionNumber = (int)$versionStmt->fetchColumn();
                    $db->prepare("UPDATE constitutions SET is_current=0 WHERE academic_year=? AND is_current=1")
                        ->execute([$uploadYear]);
                    $insert = $db->prepare("INSERT INTO constitutions
                        (academic_year, version_number, original_filename, mime_type, file_size, sha256,
                         file_content, uploaded_by, signer_name, is_current)
                        VALUES (:academic_year, :version_number, :original_filename, 'application/pdf', :file_size,
                                :sha256, :file_content, :uploaded_by, :signer_name, 1)");
                    $insert->bindValue(':academic_year', $uploadYear);
                    $insert->bindValue(':version_number', $versionNumber, PDO::PARAM_INT);
                    $insert->bindValue(':original_filename', $safeFilename);
                    $insert->bindValue(':file_size', strlen($fileBytes), PDO::PARAM_INT);
                    $insert->bindValue(':sha256', hash('sha256', $fileBytes));
                    $insert->bindValue(':file_content', $fileBytes, PDO::PARAM_LOB);
                    $insert->bindValue(':uploaded_by', (string)($_SESSION['admin_username'] ?? 'Chief Registrar'));
                    $insert->bindValue(':signer_name', $activitySignerName);
                    $insert->execute();
                    $db->commit();
                    $success = "The {$uploadYear} constitution was uploaded as version {$versionNumber} and is now available to students.";
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    error_log('Constitution upload failed: ' . $e->getMessage());
                    $error = 'The constitution could not be saved. Please try again.';
                }
            }
        }
    }

    if ($action === 'delete_constitution') {
        $constitutionId = (int)($_POST['constitution_id'] ?? 0);
        $constitutionStmt = $db->prepare("SELECT academic_year, version_number, is_current
            FROM constitutions WHERE constitution_id=?");
        $constitutionStmt->execute([$constitutionId]);
        $constitutionToDelete = $constitutionStmt->fetch();
        if (!$constitutionToDelete) {
            $error = 'That constitution version was not found. Refresh the page and try again.';
        } else {
            try {
                $db->beginTransaction();
                $delete = $db->prepare("DELETE FROM constitutions WHERE constitution_id=?");
                $delete->execute([$constitutionId]);
                if ($delete->rowCount() !== 1) {
                    throw new RuntimeException('The constitution version could not be removed.');
                }
                ensureActiveElectionConstitutionGate($db);
                $db->commit();
                $success = $constitutionToDelete['academic_year'] . ' Constitution version '
                    . (int)$constitutionToDelete['version_number'] . ' was removed from the system.';
                if ((int)$constitutionToDelete['is_current'] === 1
                    && $constitutionToDelete['academic_year'] === getElectionAcademicYear($db, $election)) {
                    $success .= ' Upload a replacement before opening applications or the next voting session.';
                }
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                error_log('Constitution deletion failed: ' . $e->getMessage());
                if ($error === '') $error = 'The constitution version could not be removed. Please try again.';
            }
        }
    }

    // The system approves eligible applicants automatically. After that, the
    // Chief Registrar can confirm the application or reject it with a reason.
    if ($action === 'review_candidate') {
        $candidateId = (int)($_POST['candidate_id'] ?? 0);
        $decision = strtolower(trim((string)($_POST['decision'] ?? '')));
        $reviewReason = trim((string)($_POST['review_reason'] ?? ''));
        $adminUser = (string)($_SESSION['admin_username'] ?? 'Chief Registrar');

        if (!$electionId) {
            $error = 'There is no active election to review.';
        } elseif (!in_array($decision, ['approve', 'reject'], true)) {
            $error = 'Choose whether to confirm or reject this applicant.';
        } elseif ($voteSession !== 'none') {
            $error = 'Applicant review is closed because voting has already started.';
        } elseif (mb_strlen($reviewReason) < 10 || mb_strlen($reviewReason) > 500) {
            $error = 'Enter a valid reason between 10 and 500 characters. The reason is saved in the signed activity record.';
        } else {
            $candidateStmt = $db->prepare("
                SELECT c.candidate_id, c.application_status, c.registrar_review_status,
                       p.position_name, p.position_type,
                       (s.first_name || ' ' || s.surname) AS full_name
                FROM candidates c
                JOIN positions p ON p.position_id = c.position_id
                JOIN students s ON s.student_id = c.student_id
                WHERE c.candidate_id = ? AND p.election_id = ?
                LIMIT 1
            ");
            $candidateStmt->execute([$candidateId, $electionId]);
            $candidateToReview = $candidateStmt->fetch();

            if (!$candidateToReview) {
                $error = 'That applicant was not found in the active election.';
            } elseif ($candidateToReview['application_status'] !== 'Approved') {
                $error = 'Only an applicant approved by the system can be reviewed.';
            } else {
                try {
                    $db->beginTransaction();
                    if ($decision === 'reject') {
                        $update = $db->prepare("UPDATE candidates
                            SET application_status = 'Rejected',
                                rejection_reason = ?,
                                registrar_review_status = 'Rejected',
                                registrar_review_reason = ?,
                                registrar_reviewed_at = datetime('now'),
                                registrar_reviewed_by = ?,
                                is_winner = 0
                            WHERE candidate_id = ? AND application_status = 'Approved'");
                        $update->execute([$reviewReason, $reviewReason, $adminUser, $candidateId]);
                        if ($update->rowCount() !== 1) {
                            throw new RuntimeException('The applicant could not be rejected.');
                        }
                        // Remove any ballot entries so a rejected applicant cannot receive votes.
                        $db->prepare("DELETE FROM candidate_ballot_positions
                            WHERE candidate_id = ? AND election_id = ?")
                           ->execute([$candidateId, $electionId]);
                        $success = $candidateToReview['full_name'] . ' was rejected. The reason was saved, and the applicant was removed from the ballot.';
                    } else {
                        $update = $db->prepare("UPDATE candidates
                            SET application_status = 'Approved',
                                rejection_reason = NULL,
                                registrar_review_status = 'Confirmed',
                                registrar_review_reason = ?,
                                registrar_reviewed_at = datetime('now'),
                                registrar_reviewed_by = ?
                            WHERE candidate_id = ? AND application_status = 'Approved'");
                        $update->execute([$reviewReason, $adminUser, $candidateId]);
                        if ($update->rowCount() !== 1) {
                            throw new RuntimeException('The applicant could not be confirmed.');
                        }
                        $success = $candidateToReview['full_name'] . ' was approved and confirmed. The election continues normally.';
                    }
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    error_log('Chief Registrar applicant review failed: ' . $e->getMessage());
                    $error = 'The applicant review could not be saved. Please try again.';
                }
            }
        }
    }

    if ($action === 'sign_applicant_packet' && $electionId) {
        $packetType = (string)($_POST['packet_type'] ?? '');
        if (!in_array($packetType, ['sgc', 'delegates'], true)) {
            $error = 'Choose a valid SGC or delegate applicant list.';
        } elseif ((string)($_POST['packet_review_confirmed'] ?? '') !== '1') {
            $error = 'Review the draft PDF and confirm it before signing.';
        } else {
            try {
                $packetId = createSignedApplicantPacket(
                    $db,
                    $electionId,
                    $packetType,
                    $activitySignerName,
                    (string)($_SESSION['admin_username'] ?? 'Chief Registrar')
                );
                $packetConfig = applicantPacketConfig($packetType);
                $success = $packetConfig['title'] . ' signed and saved. Download the signed PDF below for submission to the Academic Registrar.';
            } catch (Throwable $e) {
                error_log('Applicant packet signing failed: ' . $e->getMessage());
                $error = $e instanceof ApplicantPacketException
                    ? $e->getMessage()
                    : 'The applicant PDF could not be signed and saved. Please try again.';
            }
        }
    }

    if ($electionId) {
        // ── Semester dates and Constitution-based election timeline ──────────
        if ($action === 'save_first_semester_schedule') {
            $scheduleYear = trim((string)($_POST['academic_year'] ?? ''));
            $semesterStartText = trim((string)($_POST['semester_start_date'] ?? ''));
            $secondSemesterStartText = trim((string)($_POST['second_semester_start_date'] ?? ''));
            $collegeResultsText = trim((string)($_POST['electoral_college_results_announced_at'] ?? ''));
            $yearParts = [];
            $validYear = preg_match('/^(20\d{2})\/(20\d{2})$/', $scheduleYear, $yearParts)
                && (int)$yearParts[2] === (int)$yearParts[1] + 1
                && $scheduleYear === $currentElectionYear;
            $timezone = new DateTimeZone('Africa/Nairobi');
            $parseDate = static function (string $value) use ($timezone): ?DateTimeImmutable {
                if ($value === '') return null;
                $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
                $errors = DateTimeImmutable::getLastErrors();
                return $parsed
                    && $parsed->format('Y-m-d') === $value
                    && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                    ? $parsed
                    : null;
            };
            $parseDateTime = static function (string $value) use ($timezone): ?DateTimeImmutable {
                if ($value === '') return null;
                $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $timezone);
                $errors = DateTimeImmutable::getLastErrors();
                return $parsed
                    && $parsed->format('Y-m-d\TH:i') === $value
                    && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                    ? $parsed
                    : null;
            };
            $semesterStart = $parseDate($semesterStartText);
            $secondSemesterStart = $parseDate($secondSemesterStartText);
            $collegeResultsAt = $parseDateTime($collegeResultsText);
            $validAcademicYearDate = static function (?DateTimeImmutable $date) use (&$yearParts, $validYear): bool {
                return $date !== null
                    && $validYear
                    && in_array($date->format('Y'), [$yearParts[1], $yearParts[2]], true);
            };
            $validDate = $semesterStart
                && $validYear
                && $semesterStart->format('Y') === $yearParts[1];
            $expectedSecondSemesterStart = $semesterStart
                ? addCalendarMonthsClamped($semesterStart, 4)
                : null;
            $validSecondSemester = $validAcademicYearDate($secondSemesterStart)
                && $expectedSecondSemesterStart !== null
                && $secondSemesterStart->format('Y-m-d') === $expectedSecondSemesterStart->format('Y-m-d');
            $semesterRanges = $semesterStart
                ? getElectionSemesterDateRanges(['semester_start_date' => $semesterStart->format('Y-m-d')])
                : null;
            $firstSemesterEnd = $semesterRanges['first_end'] ?? null;
            $finalResultsAnnouncementAt = $collegeResultsAt?->modify('+12 days');
            $validCollegeResults = $collegeResultsText === ''
                || (
                    $validAcademicYearDate($collegeResultsAt)
                    && $semesterStart !== null
                    && $collegeResultsAt >= $semesterStart->setTime(0, 0)->modify('+49 days')
                    && $firstSemesterEnd !== null
                    && $finalResultsAnnouncementAt <= $firstSemesterEnd
                );

            if (!$validYear) {
                $error = "Enter the active election academic year ({$currentElectionYear}) using the YYYY/YYYY format.";
            } elseif (!$validDate) {
                $error = 'Enter a valid first-semester start date in the first year of the academic year.';
            } elseif (!$validSecondSemester) {
                $error = 'The second semester must begin exactly four calendar months after the first-semester start date.';
            } elseif (!$validCollegeResults) {
                $error = 'Schedule Electoral College results after the Week 8 election and early enough for SGC campaigning, election, and results to finish in Semester 1.';
            } else {
                $db->prepare("INSERT INTO election_semester_schedules
                    (election_id, academic_year, semester_number, semester_start_date,
                     second_semester_start_date, electoral_college_results_announced_at,
                     sgc_campaign_opened_at, updated_by, updated_at)
                    VALUES (?, ?, 1, ?, ?, ?, ?, ?, datetime('now'))
                    ON CONFLICT(election_id) DO UPDATE SET
                        academic_year=excluded.academic_year,
                        semester_number=1,
                        semester_start_date=excluded.semester_start_date,
                        second_semester_start_date=excluded.second_semester_start_date,
                        electoral_college_results_announced_at=excluded.electoral_college_results_announced_at,
                        sgc_campaign_opened_at=excluded.sgc_campaign_opened_at,
                        updated_by=excluded.updated_by,
                        updated_at=datetime('now')")
                    ->execute([
                        $electionId,
                        $scheduleYear,
                        $semesterStartText,
                        $expectedSecondSemesterStart->format('Y-m-d'),
                        $collegeResultsAt ? $collegeResultsAt->format('Y-m-d H:i:s') : null,
                        $collegeResultsAt ? $collegeResultsAt->modify('+12 hours')->format('Y-m-d H:i:s') : null,
                        (string)($_SESSION['admin_username'] ?? 'Chief Registrar'),
                    ]);
                $success = "Election calendar saved for {$scheduleYear}. Both semesters are four calendar months; the SGC campaign, election, and results are scheduled in Semester 1.";
            }
        }

        // ── Manual session controls ───────────────────────────────────────────
        if ($action === 'open_session1') {
            if (!isWithinFirstSemesterElectionWindow($semesterSchedule)) {
                $error = 'Save the semester calendar and open Session 1 during Semester 1.';
            } elseif (!hasCurrentElectionConstitution($db, $election)) {
                $error = "Upload the current election year constitution ({$currentElectionYear}) before opening Vote Session 1.";
            } else {
                $stmt = $db->prepare("UPDATE elections
                    SET vote_session='session1', session1_opened_at=datetime('now'), applications_open=0
                    WHERE election_id=? AND vote_session='none'");
                $stmt->execute([$electionId]);
                if ($stmt->rowCount() === 1) {
                    $voteSession = 'session1';
                    $appOpen = 0;
                    $success = "Vote Session 1 is now OPEN. Applications have been closed and all students can vote for department delegates.";
                } else {
                    $error = "Vote Session 1 cannot be opened because the election has already moved past the application stage.";
                }
            }
        }
        if ($action === 'close_session1') {
            if ($voteSession !== 'session1') {
                $error = 'Session 1 can only be closed while it is open.';
            } else {
                $close = $db->prepare("UPDATE elections
                    SET vote_session='session1_closed', session1_closed_at=datetime('now')
                    WHERE election_id=? AND vote_session='session1'");
                $close->execute([$electionId]);
                if ($close->rowCount() === 1) {
                    computeWinningDelegates($db, $electionId);
                    $voteSession = 'session1_closed';
                    $success = "Session 1 closed and winners computed. Review and announce the results before opening Session 2.";
                } else {
                    $error = 'Session 1 could not be closed. Refresh the dashboard and try again.';
                }
            }
        }
        if ($action === 'open_session2') {
            if (!isWithinFirstSemesterElectionWindow($semesterSchedule)) {
                $error = 'Session 2 can only open during Semester 1 after the semester calendar is saved.';
            } elseif ($voteSession !== 'session1_closed') {
                $error = 'Session 2 can only open after Session 1 has closed.';
            } elseif (!hasCurrentElectionConstitution($db, $election)) {
                $error = "Upload the current election year constitution ({$currentElectionYear}) before opening Vote Session 2.";
            } elseif ((int)($election['session1_results_published'] ?? 0) !== 1) {
                $error = 'Announce Session 1 results publicly before opening Vote Session 2.';
            } else {
                $open = $db->prepare("UPDATE elections
                    SET vote_session='session2', session2_opened_at=datetime('now')
                    WHERE election_id=? AND vote_session='session1_closed' AND session1_results_published=1");
                $open->execute([$electionId]);
                if ($open->rowCount() === 1) {
                    $voteSession = 'session2';
                    $success = "Vote Session 2 is now OPEN. Winning delegates can vote for the Big Six.";
                } else {
                    $error = 'Session 2 could not be opened. Refresh the dashboard and try again.';
                }
            }
        }
        if ($action === 'close_session2') {
            if ($voteSession !== 'session2' || (int)($election['session1_results_published'] ?? 0) !== 1) {
                $error = 'Session 2 can only close after it has opened following the Session 1 announcement.';
            } else {
                $close = $db->prepare("UPDATE elections
                    SET vote_session='session2_closed', session2_closed_at=datetime('now')
                    WHERE election_id=? AND vote_session='session2' AND session1_results_published=1");
                $close->execute([$electionId]);
                if ($close->rowCount() === 1) {
                    $voteSession = 'session2_closed';
                    $success = "Session 2 closed. The results are private until you announce them below.";
                } else {
                    $error = 'Session 2 could not be closed. Refresh the dashboard and try again.';
                }
            }
        }
        if ($action === 'publish_session1_results') {
            if (!isWithinFirstSemesterElectionWindow($semesterSchedule)) {
                $error = 'Session 1 results can only be announced during Semester 1.';
            } elseif (!$electionId || !in_array($voteSession, ['session1_closed', 'session2', 'session2_closed'], true)) {
                $error = 'Close Session 1 before announcing its results.';
            } elseif ((int)($election['session1_results_published'] ?? 0) === 1) {
                $success = 'Session 1 results have already been announced publicly.';
            } else {
                $publish = $db->prepare("UPDATE elections
                    SET session1_results_published=1, session1_results_published_at=datetime('now')
                    WHERE election_id=? AND session1_results_published=0
                      AND vote_session IN ('session1_closed','session2','session2_closed')");
                $publish->execute([$electionId]);
                if ($publish->rowCount() === 1) {
                    $success = 'Session 1 results are now public on the results board.';
                } else {
                    $error = 'Session 1 results could not be announced. Refresh the dashboard and try again.';
                }
            }
        }
        if ($action === 'publish_session2_results') {
            if (!isWithinFirstSemesterElectionWindow($semesterSchedule)) {
                $error = 'Session 2 results can only be announced during Semester 1.';
            } elseif (!$electionId || $voteSession !== 'session2_closed') {
                $error = 'Close Session 2 before announcing its results.';
            } elseif ((int)($election['session1_results_published'] ?? 0) !== 1) {
                $error = 'Announce Session 1 results before announcing Session 2 results.';
            } elseif ((int)($election['session2_results_published'] ?? 0) === 1) {
                $success = 'Session 2 results have already been announced publicly.';
            } else {
                $publish = $db->prepare("UPDATE elections
                    SET session2_results_published=1, session2_results_published_at=datetime('now')
                    WHERE election_id=? AND session2_results_published=0
                      AND session1_results_published=1 AND vote_session='session2_closed'");
                $publish->execute([$electionId]);
                if ($publish->rowCount() === 1) {
                    $success = 'Session 2 results are now public on the results board.';
                } else {
                    $error = 'Session 2 results could not be announced. Refresh the dashboard and try again.';
                }
            }
        }

        // ── Schedule session 1 ────────────────────────────────────────────────
        if ($action === 'save_session1_schedule') {
            $s1s = trim($_POST['session1_start'] ?? '');
            $s1e = trim($_POST['session1_end']   ?? '');
            if (!isDateTimeWithinFirstSemester($s1s, $semesterSchedule)
                || !isDateTimeWithinFirstSemester($s1e, $semesterSchedule)
                || ($s1s !== '' && $s1e !== '' && strtotime($s1e) <= strtotime($s1s))) {
                $error = 'Session 1 opening and closing times must be valid and fall within Semester 1.';
            } else {
                $db->prepare("UPDATE elections SET session1_start_time=?, session1_end_time=? WHERE election_id=?")
                   ->execute([$s1s ?: null, $s1e ?: null, $electionId]);
                $success = "Session 1 schedule saved."
                    . ($s1s ? " Auto-opens at: $s1s." : "")
                    . ($s1e ? " Auto-closes at: $s1e." : "");
            }
        }

        // ── Schedule session 2 ────────────────────────────────────────────────
        if ($action === 'save_session2_schedule') {
            $s2s = trim($_POST['session2_start'] ?? '');
            $s2e = trim($_POST['session2_end']   ?? '');
            if (!isDateTimeWithinFirstSemester($s2s, $semesterSchedule)
                || !isDateTimeWithinFirstSemester($s2e, $semesterSchedule)
                || ($s2s !== '' && $s2e !== '' && strtotime($s2e) <= strtotime($s2s))) {
                $error = 'Session 2 opening and closing times must be valid and fall within Semester 1.';
            } else {
                $db->prepare("UPDATE elections SET session2_start_time=?, session2_end_time=? WHERE election_id=?")
                   ->execute([$s2s ?: null, $s2e ?: null, $electionId]);
                $success = "Session 2 schedule saved."
                    . ($s2s ? " Auto-opens at: $s2s." : "")
                    . ($s2e ? " Auto-closes at: $s2e." : "");
            }
        }

        // ── Open / Close candidate applications ───────────────────────────────
        if ($action === 'open_applications') {
            $currentElection = $db->prepare("SELECT applications_open, applications_ever_opened,
                    applications_blocked_by_constitution, vote_session
                FROM elections WHERE election_id=?");
            $currentElection->execute([$electionId]);
            $currentElection = $currentElection->fetch();
            if (!isWithinFirstSemesterElectionWindow($semesterSchedule)) {
                $error = 'Save the semester calendar and open applications during Semester 1.';
            } elseif (!hasCurrentElectionConstitution($db, $election)) {
                $error = "Upload the current election year constitution ({$currentElectionYear}) before opening applications.";
            } elseif (
                $currentElection &&
                (int)($currentElection['applications_blocked_by_constitution'] ?? 0) === 1 &&
                $currentElection['vote_session'] === 'none' &&
                !(int)$currentElection['applications_open']
            ) {
                $stmt = $db->prepare("UPDATE elections
                    SET applications_open=1, applications_ever_opened=1, applications_blocked_by_constitution=0
                    WHERE election_id=? AND vote_session='none' AND applications_open=0
                      AND applications_blocked_by_constitution=1");
                $stmt->execute([$electionId]);
                if ($stmt->rowCount() === 1) {
                    $shouldNotifyApplicationOpen = $applicationNoticeAvailable;
                    $success = $applicationNoticeAvailable
                        ? "The constitution is published and applications are now OPEN. The opening email is being sent."
                        : "The constitution is published and applications are now OPEN. No opening notice was sent. {$applicationNoticeUnavailableMessage}";
                } else {
                    $error = "Applications could not be opened because the election phase changed. Refresh the dashboard.";
                }
            } elseif ($currentElection && $currentElection['vote_session'] === 'none'
                && !(int)$currentElection['applications_open']
                && !(int)$currentElection['applications_ever_opened']) {
                $stmt = $db->prepare("UPDATE elections SET applications_open=1, applications_ever_opened=1
                    WHERE election_id=? AND vote_session='none' AND applications_open=0 AND applications_ever_opened=0");
                $stmt->execute([$electionId]);
                if ($stmt->rowCount() === 1) {
                    $shouldNotifyApplicationOpen = $applicationNoticeAvailable;
                    $success = $applicationNoticeAvailable
                        ? "Applications are now OPEN. Students can submit applications; the opening email is being sent."
                        : "Applications are now OPEN. No opening notice was sent. {$applicationNoticeUnavailableMessage}";
                } else {
                    $error = "Applications could not be opened because the election phase changed. Refresh the dashboard.";
                }
            } elseif ($currentElection && (int)$currentElection['applications_open']) {
                $success = "Applications are already open. Use the email notice control to retry any undelivered messages.";
            } elseif ($currentElection && $currentElection['vote_session'] !== 'none') {
                $error = "Applications cannot be opened after Vote Session 1 has started.";
            } else {
                $error = "This application window has already been opened. Use the emergency reopen control and record a reason.";
            }
        }
        if ($action === 'emergency_reopen_applications') {
            $reason = trim((string)($_POST['emergency_reason'] ?? ''));
            if (!isWithinFirstSemesterElectionWindow($semesterSchedule)) {
                $error = 'Applications can only be reopened during Semester 1 after the semester calendar is saved.';
            } elseif (!hasCurrentElectionConstitution($db, $election)) {
                $error = "Upload the current election year constitution ({$currentElectionYear}) before reopening applications.";
            } elseif (strlen($reason) < 10 || strlen($reason) > 500) {
                $error = "Enter an emergency reason between 10 and 500 characters.";
            } else {
                try {
                    $db->beginTransaction();
                    $reopen = $db->prepare("UPDATE elections
                        SET applications_open=1
                        WHERE election_id=? AND vote_session='none'
                          AND applications_open=0 AND applications_ever_opened=1");
                    $reopen->execute([$electionId]);
                    if ($reopen->rowCount() !== 1) {
                        $db->rollBack();
                        $error = "Emergency reopening is only allowed while applications are closed and before Vote Session 1 opens.";
                    } else {
                        $log = $db->prepare("INSERT INTO application_reopen_log
                            (election_id, admin_name, reason) VALUES (?, ?, ?)");
                        $log->execute([
                            $electionId,
                            (string)($_SESSION['admin_username'] ?? 'Chief Registrar'),
                            $reason,
                        ]);
                        $db->commit();
                        $shouldNotifyApplicationOpen = $applicationNoticeAvailable;
                        $appOpen = 1;
                        $success = $applicationNoticeAvailable
                            ? "Applications were emergency-reopened. The reason was recorded and the opening email is being sent."
                            : "Applications were emergency-reopened and the reason was recorded. No notice was sent. {$applicationNoticeUnavailableMessage}";
                    }
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    error_log('Emergency application reopening failed: ' . $e->getMessage());
                    $error = "The application window could not be reopened. Please try again.";
                }
            }
        }
        if ($action === 'close_applications') {
            $db->prepare("UPDATE elections SET applications_open=0 WHERE election_id=?")
               ->execute([$electionId]);
            $appOpen = 0;
            $success = "Applications are now CLOSED. No further candidate applications will be accepted.";
        }

        // ── Schedule application window ───────────────────────────────────────
        if ($action === 'save_app_schedule') {
            $aps = trim($_POST['app_open_start'] ?? '');
            $ape = trim($_POST['app_open_end']   ?? '');
            if (!isDateTimeWithinFirstSemester($aps, $semesterSchedule)
                || !isDateTimeWithinFirstSemester($ape, $semesterSchedule)
                || ($aps !== '' && $ape !== '' && strtotime($ape) <= strtotime($aps))) {
                $error = 'Application opening and closing times must be valid and fall within Semester 1.';
            } else {
                $db->prepare("UPDATE elections SET app_open_start=?, app_open_end=? WHERE election_id=?")
                   ->execute([$aps ?: null, $ape ?: null, $electionId]);
                $success = "Application window schedule saved."
                    . ($aps ? " Opens: $aps." : "")
                    . ($ape ? " Closes (auto-locks): $ape." : "");
            }
        }

        // ── Notify winning delegates (email) ──────────────────────────────────
        if ($action === 'notify_delegates') {
            $delegates = getWinningDelegateEmails($db, $electionId);
            $sent = $failed = 0;
            $mailer = null;
            $mailerError = '';
            try {
                require_once 'emailer.php';
                $mailer = new Emailer();
            } catch (Throwable $e) {
                $mailerError = $e->getMessage();
                error_log('Delegate notification email setup failed: ' . $mailerError);
            }
            foreach ($delegates as $d) {
                $to   = $d['email'];
                $name = $d['first_name'] . ' ' . $d['surname'];
                $adm  = $d['admission_number'];
                $subj = "SEKU Elections — Session 2 Voting Now Open!";
                $body = "<div style='font-family:Arial,sans-serif;max-width:600px;margin:0 auto'>"
                    . "<div style='background:linear-gradient(135deg,#0b2a4a,#174a7c);padding:24px;text-align:center'>"
                    . "<h1 style='color:#f4b400;margin:0'>SEKU Voting Portal</h1></div>"
                    . "<div style='padding:24px;background:#f9fafb'>"
                    . "<h2 style='color:#0b2a4a'>Congratulations, $name!</h2>"
                    . "<p style='color:#374151;font-size:15px;line-height:1.7'>You have been elected as a <strong>Department Delegate</strong> in Session 1.</p>"
                    . "<div style='background:#d1fae5;border-left:4px solid #059669;padding:14px;border-radius:6px;margin:16px 0'>"
                    . "<strong style='color:#065f46'>✅ Vote Session 2 is now OPEN.</strong><br>"
                    . "<span style='color:#065f46;font-size:13px'>You may now vote for the SGC student council positions.</span></div>"
                    . "<p style='color:#374151;font-size:14px'>Log in with admission number <strong>$adm</strong> and click <em>Session 2 — SGC</em>.</p>"
                    . "<div style='text-align:center;margin:24px 0'>"
                    . "<a href='https://seku.ac.ke/big-six-vote.php' style='background:#0b2a4a;color:#fff;padding:12px 28px;text-decoration:none;border-radius:8px;font-weight:600'>Vote for the SGC →</a>"
                    . "</div></div>"
                    . "<div style='background:#f3f4f6;padding:14px;text-align:center;font-size:12px;color:#6b7280'>SEKU Electoral Commission · Kitui, Kenya</div></div>";
                $hdrs = "From: SEKU Electoral Commission <elections@seku.ac.ke>\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8";
                $text = "Dear $name,\n\nCongratulations! You have been elected as a Department Delegate in Session 1 of the SEKU Students Council Elections.\n\nVote Session 2 is now OPEN. Log in with admission number $adm and vote for the SGC positions.\n\nSEKU Electoral Commission";
                if ($mailer && !empty($mailer->sendHtmlEmail($to, $name, $subj, $body, $text)['success'])) {
                    $sent++;
                } else {
                    $failed++;
                }
            }
            if ($mailer) $mailer->close();
            $db->prepare("INSERT INTO notification_logs (election_id, type, sent_to) VALUES (?,?,?)")
               ->execute([$electionId, 'session2_delegates', $sent]);
            $mailNote = $mailerError !== '' ? (' Email is not configured: ' . $mailerError) : '';
            $success = "Notifications sent to {$sent} winning delegate(s). {$failed} failed. Total delegates: " . count($delegates) . "." . $mailNote;
        }

        // ── New Election Year ─────────────────────────────────────────────────
        if ($action === 'new_election_year') {
            $confirmText = trim($_POST['confirm_text'] ?? '');
            if ($confirmText === 'NEW ELECTION') {
                try {
                    $newEid     = startNewElectionYear($db);
                    $election   = $db->query("SELECT * FROM elections WHERE is_active=1 LIMIT 1")->fetch();
                    $electionId = $newEid;
                    $voteSession = 'none';
                    $newElectionYear = getElectionAcademicYear($db, $election);
                    $success = "New election year {$newElectionYear} started. Students must report to school again before voting; upload its constitution before opening applications.";
                } catch (Throwable $e) {
                    error_log('Starting a new election year failed: ' . $e->getMessage());
                    $error = 'The new election year could not be started. No reset changes were kept; please try again.';
                }
            } else {
                $error = "Confirmation failed — you must type exactly NEW ELECTION (all capitals) to proceed.";
            }
        }
    }

    if ($requestedAdminAction !== '') {
        $activityOutcome = $error !== '' ? 'blocked' : ($success !== '' ? 'completed' : 'no_effect');
        if (
            $error === '' &&
            $shouldNotifyApplicationOpen &&
            in_array($requestedAdminAction, ['open_applications', 'emergency_reopen_applications'], true)
        ) {
            $_SESSION['admin_application_notice_activity'] = [
                'signature' => $activitySignerName,
                'expires_at' => time() + 1800,
            ];
        }
        $targetRef = match ($requestedAdminAction) {
            'review_candidate' => 'candidate:' . (int)($_POST['candidate_id'] ?? 0),
            'upload_constitution' => 'constitution:' . preg_replace('/[^0-9\/]/', '', (string)($_POST['academic_year'] ?? '')),
            'delete_constitution' => 'constitution:' . (int)($_POST['constitution_id'] ?? 0),
            'sign_applicant_packet' => 'applicant-packet:' . preg_replace('/[^a-z]/', '', (string)($_POST['packet_type'] ?? '')),
            default => $electionId > 0 ? 'election:' . $electionId : null,
        };
        try {
            recordAdminActivity(
                $db,
                $requestedAdminAction,
                $activityOutcome,
                $activitySignerName,
                $activityConfirmed,
                $targetRef
            );
        } catch (Throwable $e) {
            error_log('Admin activity log write failed: ' . $e->getMessage());
            if ($error === '') $error = 'The action was processed, but its signed activity record could not be saved. Contact the system administrator.';
        }
    }

    // Reload election after any POST change
    $election    = $db->query("SELECT * FROM elections WHERE is_active=1 LIMIT 1")->fetch();
    $electionId  = $election ? (int)$election['election_id'] : 0;
    $voteSession = $election ? ($election['vote_session'] ?? 'none') : 'none';
    $session1ResultsPublished = $election && (int)($election['session1_results_published'] ?? 0) === 1;
    $session2ResultsPublished = $election && (int)($election['session2_results_published'] ?? 0) === 1;
    $currentElectionYear = getElectionAcademicYear($db, $election);
    $semesterSchedule = $electionId ? getElectionSemesterSchedule($db, $electionId) : null;
    $semesterRanges = getElectionSemesterDateRanges($semesterSchedule);
    $firstSemesterWindowOpen = isWithinFirstSemesterElectionWindow($semesterSchedule);
    $semesterReminder = getWeekElevenElectionReminder($db, $election);
    $electionTimeline = getConstitutionElectionTimeline($db, $election);
    $electionConstitutionReady = hasCurrentElectionConstitution($db, $election);
    $constitutionVersions = getConstitutionVersions($db);
    $adminActivityLogs = $db->query("SELECT admin_username, signer_name, action, outcome, target_ref,
        activity_confirmed, signed_at, signature_hmac IS NOT NULL AS integrity_signed
        FROM admin_activity_log ORDER BY signed_at DESC, activity_id DESC LIMIT 20")->fetchAll();
}

// ── Load stats ────────────────────────────────────────────────────────────────
$rows = $db->prepare("
    SELECT c.candidate_id, c.application_status, c.campaign_statement,
           c.passport_photo, c.vice_chair_admission, c.vice_chair_name,
           c.is_winner, c.applied_at, c.rejection_reason,
           c.registrar_review_status, c.registrar_review_reason,
           c.registrar_reviewed_at, c.registrar_reviewed_by,
           (s.first_name || ' ' || s.surname) AS full_name,
            s.admission_number, s.gender, s.year_of_study, s.grade,
            a.published_unit_count, a.cumulative_average, a.average_grade,
            a.uses_letter_midpoints, a.uses_synthetic_demo,
           s.fee_status, s.nationality, s.tribe,
           sc.school_name, sc.school_code,
           d.dept_name, d.admission_prefix,
            p.position_name, p.position_type,
            (SELECT GROUP_CONCAT(winning_position.position_name, ', ')
             FROM candidate_ballot_positions ballot_winner
             JOIN positions winning_position ON winning_position.position_id=ballot_winner.position_id
             WHERE ballot_winner.candidate_id=c.candidate_id
               AND ballot_winner.election_id=p.election_id
               AND ballot_winner.is_winner=1) AS winning_departments
    FROM candidates c
    JOIN students   s  ON c.student_id  = s.student_id
    JOIN positions  p  ON c.position_id = p.position_id
    JOIN schools    sc ON s.school_id   = sc.school_id
    JOIN departments d ON s.dept_id     = d.dept_id
    LEFT JOIN student_academic_averages a ON a.student_id = s.student_id
    WHERE p.election_id = ?
    ORDER BY
        CASE p.position_type WHEN 'Big Six' THEN 0 ELSE 1 END,
        CASE c.application_status WHEN 'Pending' THEN 0 WHEN 'Approved' THEN 1 ELSE 2 END,
        c.applied_at DESC
");
$rows->execute([$electionId]);
$allCandidates = $rows->fetchAll();

$delegateGroups = [];
$bigSixGroups   = [];
foreach ($allCandidates as $c) {
    if ($c['position_type'] === 'Delegate') {
        $delegateGroups[$c['school_name'] . ' — ' . $c['dept_name']][] = $c;
    } else {
        $bigSixGroups[$c['position_name']][] = $c;
    }
}

$packetStates = [];
if ($electionId) {
    foreach (['sgc', 'delegates'] as $packetType) {
        $packetCandidates = getApplicantPacketCandidates($db, $electionId, $packetType);
        $latestPacket = getLatestApplicantPacket($db, $electionId, $packetType);
        $currentDigest = applicantPacketCandidateDigest($packetCandidates);
        $packetStates[$packetType] = [
            'count' => count($packetCandidates),
            'digest' => $currentDigest,
            'latest' => $latestPacket,
            'is_current' => $latestPacket !== null
                && hash_equals((string)$latestPacket['candidate_sha256'], $currentDigest),
        ];
    }
}

$pending  = count(array_filter($allCandidates, fn($c) => $c['application_status'] === 'Pending'));
$approved = count(array_filter($allCandidates, fn($c) => $c['application_status'] === 'Approved'));
$rejected = count(array_filter($allCandidates, fn($c) => $c['application_status'] === 'Rejected'));
$awaitingRegistrar = count(array_filter($allCandidates, fn($c) =>
    $c['application_status'] === 'Approved' && ($c['registrar_review_status'] ?? 'Pending') !== 'Confirmed'
));

$wstmt = $db->prepare("SELECT COUNT(*) as c FROM candidate_ballot_positions ballot_candidate
    JOIN positions p ON p.position_id=ballot_candidate.position_id
    WHERE p.election_id=? AND p.position_type='Delegate' AND ballot_candidate.is_winner=1");
$wstmt->execute([$electionId]);
$winnersCount = (int)$wstmt->fetch()['c'];
$uniqueWinnersStmt = $db->prepare("SELECT COUNT(DISTINCT c.student_id)
    FROM candidate_ballot_positions ballot_candidate
    JOIN candidates c ON c.candidate_id=ballot_candidate.candidate_id
    WHERE ballot_candidate.election_id=? AND ballot_candidate.is_winner=1");
$uniqueWinnersStmt->execute([$electionId]);
$uniqueWinningDelegateCount = (int)$uniqueWinnersStmt->fetchColumn();

$v1stmt = $db->prepare("SELECT COUNT(DISTINCT voter_id) as c FROM votes WHERE election_id=? AND vote_session='session1'");
$v1stmt->execute([$electionId]); $session1Voters = (int)$v1stmt->fetch()['c'];

$v2stmt = $db->prepare("SELECT COUNT(DISTINCT voter_id) as c FROM votes WHERE election_id=? AND vote_session='session2'");
$v2stmt->execute([$electionId]); $session2Voters = (int)$v2stmt->fetch()['c'];

$totalStudents = (int)$db->query("SELECT COUNT(*) FROM students")->fetchColumn();
$appNoticeSentCount = 0;
if ($electionId) {
    $appNoticeCountStmt = $db->prepare("
        SELECT COUNT(DISTINCT sent_to)
        FROM notification_logs
        WHERE election_id = ? AND type = 'application_open'
    ");
    $appNoticeCountStmt->execute([$electionId]);
    $appNoticeSentCount = (int)$appNoticeCountStmt->fetchColumn();
}

// Notification history
$notifStmt = $db->prepare("
    SELECT type, sent_to, sent_at
    FROM (
        SELECT type, sent_to, sent_at
        FROM notification_logs
        WHERE election_id = ? AND type <> 'application_open'
        UNION ALL
        SELECT type, COUNT(DISTINCT sent_to) AS sent_to, MAX(sent_at) AS sent_at
        FROM notification_logs
        WHERE election_id = ? AND type = 'application_open'
        GROUP BY type
    )
    ORDER BY sent_at DESC
    LIMIT 5
");
$notifStmt->execute([$electionId, $electionId]);
$notifHistory = $notifStmt->fetchAll();

$sessionLabels = [
    'none'            => ['label'=>'Applications Open',              'color'=>'#6b7280','icon'=>'file-text'],
    'session1'        => ['label'=>'Session 1 OPEN — Delegate Voting','color'=>'#16a34a','icon'=>'vote'],
    'session1_closed' => ['label'=>'Session 1 Closed — Winners Set', 'color'=>'#d97706','icon'=>'check-circle'],
    'session2'        => ['label'=>'Session 2 OPEN — Big Six Voting', 'color'=>'#2563eb','icon'=>'star'],
    'session2_closed' => ['label'=>'Elections Complete',              'color'=>'#7c3aed','icon'=>'award'],
];
$sLabel = $sessionLabels[$voteSession] ?? $sessionLabels['none'];

// Countdown target times
$s1EndTs  = ($election && $election['session1_end_time'])  ? strtotime($election['session1_end_time'])  : 0;
$s2EndTs  = ($election && $election['session2_end_time'])  ? strtotime($election['session2_end_time'])  : 0;
$s1StartTs = ($election && $election['session1_start_time']) ? strtotime($election['session1_start_time']) : 0;
$s2StartTs = ($election && $election['session2_start_time']) ? strtotime($election['session2_start_time']) : 0;

$storedApplicationsOpen = (int)($election['applications_open'] ?? 1);
$appOpen = $storedApplicationsOpen && $firstSemesterWindowOpen ? 1 : 0;
$applicationsEverOpened = (int)($election['applications_ever_opened'] ?? $storedApplicationsOpen);
$applicationsBlockedByConstitution = (int)($election['applications_blocked_by_constitution'] ?? 0);
$appOpenTs  = ($election && !empty($election['app_open_start'])) ? strtotime($election['app_open_start']) : 0;
$appCloseTs = ($election && !empty($election['app_open_end']))   ? strtotime($election['app_open_end'])   : 0;
$reopenLogs = [];
if ($electionId) {
    $reopenStmt = $db->prepare("SELECT admin_name, reason, reopened_at
        FROM application_reopen_log WHERE election_id=? ORDER BY reopened_at DESC, reopen_id DESC LIMIT 5");
    $reopenStmt->execute([$electionId]);
    $reopenLogs = $reopenStmt->fetchAll();
}

// Format datetime-local value
function dtLocal(?string $dbTime): string {
    if (!$dbTime) return '';
    return date('Y-m-d\TH:i', strtotime($dbTime));
}

// ── Spoilt / Blank Vote Summary ───────────────────────────────────────────────
$spoiltByDept = [];
$totalSpoilt  = 0;
$totalBlank   = 0;
$totalValid   = 0;
if ($electionId) {
    $spoiltStmt = $db->prepare("
        SELECT
            d.dept_name,
            sc.school_name,
            SUM(CASE WHEN vs.vote_type = 'valid'                              THEN 1 ELSE 0 END) AS valid_count,
            SUM(CASE WHEN vs.vote_type = 'spoilt' AND vs.selected_count = 0   THEN 1 ELSE 0 END) AS blank_count,
            SUM(CASE WHEN vs.vote_type = 'spoilt' AND vs.selected_count > 0   THEN 1 ELSE 0 END) AS partial_count,
            COUNT(*)                                                                               AS total_submissions
        FROM vote_submissions vs
        JOIN students    s  ON vs.voter_id   = s.student_id
        JOIN departments d  ON s.dept_id     = d.dept_id
        JOIN schools     sc ON s.school_id   = sc.school_id
        WHERE vs.election_id = ? AND vs.vote_session = 'session1'
        GROUP BY d.dept_id
        ORDER BY sc.school_name, d.dept_name
    ");
    $spoiltStmt->execute([$electionId]);
    $spoiltByDept = $spoiltStmt->fetchAll();
    foreach ($spoiltByDept as $row) {
        $totalValid  += (int)$row['valid_count'];
        $totalBlank  += (int)$row['blank_count'];
        $totalSpoilt += (int)$row['blank_count'] + (int)$row['partial_count'];
    }
}

// ── Current / next activity for the Chief Registrar ───────────────────────────
// The dashboard shows one highlighted step and takes the Registrar straight to it.
$currentActivity = null;
if (!$electionId) {
    $currentActivity = ['id' => 'new-election-year', 'title' => 'Start a new election year', 'detail' => 'No active election exists yet. Create the new cycle first.'];
} elseif (!$electionConstitutionReady) {
    $currentActivity = ['id' => 'constitution-management', 'title' => 'Publish the ' . $currentElectionYear . ' constitution', 'detail' => 'Applications stay blocked until the current-year constitution is uploaded.'];
} elseif (empty($semesterSchedule)) {
    $currentActivity = ['id' => 'semester-schedule', 'title' => 'Save the election calendar', 'detail' => 'Set the semester dates so the application and voting windows can run.'];
} elseif ($voteSession === 'none' && !$appOpen) {
    $currentActivity = ['id' => 'application-period', 'title' => 'Open applications', 'detail' => 'Students cannot apply yet. Open the application window when the constitution and calendar are ready.'];
} elseif ($voteSession === 'none' && $awaitingRegistrar > 0) {
    $currentActivity = ['id' => 'candidate-management', 'title' => 'Review ' . $awaitingRegistrar . ' applicant(s)', 'detail' => 'Confirm or reject each approved applicant with a reason before voting starts.'];
} elseif ($voteSession === 'none') {
    $currentActivity = ['id' => 'vote-session-control', 'title' => 'Open Vote Session 1', 'detail' => 'Applications are closed. Start delegate voting when the applicant review is complete.'];
} elseif ($voteSession === 'session1') {
    $currentActivity = ['id' => 'vote-session-control', 'title' => 'Close Vote Session 1', 'detail' => 'Delegate voting is open. Close the session when voting ends to set the winners.'];
} elseif ($voteSession === 'session1_closed') {
    $currentActivity = ['id' => 'vote-session-control', 'title' => 'Open Vote Session 2', 'detail' => 'Delegate winners are set. Announce Session 1 results, then open Big Six voting.'];
} elseif ($voteSession === 'session2') {
    $currentActivity = ['id' => 'vote-session-control', 'title' => 'Close Vote Session 2', 'detail' => 'Big Six voting is open. Close the session when voting ends to finalise the election.'];
} else {
    $currentActivity = ['id' => 'vote-session-control', 'title' => 'Announce the final results', 'detail' => 'Both sessions are closed. Publish the results and download the results report PDF.'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Chief Registrar Dashboard — SEKU Voting Portal</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<script src="https://unpkg.com/lucide@latest"></script>
<style>
*{margin:0;padding:0;box-sizing:border-box;font-family:'Inter',sans-serif}
body{display:flex;background:#f0f2f5;min-height:100vh}

/* ── Sidebar ─────────────────────────────────────────────────────────────── */
.sidebar{width:208px;min-height:100vh;background:linear-gradient(180deg,#0b2a4a,#081f36);color:#fff;padding:16px 12px;position:fixed;top:0;left:0;display:flex;flex-direction:column;z-index:100;box-shadow:4px 0 20px rgba(0,0,0,.15)}
.logo{display:flex;align-items:center;gap:10px;margin-bottom:24px}
.logo-box{width:34px;height:34px;background:linear-gradient(135deg,#f4b400,#ffcc33);border-radius:9px;display:flex;align-items:center;justify-content:center}
.logo-box i{color:#0b2a4a;width:18px;height:18px}
.logo-text{font-size:13px;font-weight:700}
.logo-text span{display:block;font-size:9px;font-weight:400;color:#9fb3c8;text-transform:uppercase;letter-spacing:1px}
.nav-section{margin-bottom:8px;font-size:9px;color:#9fb3c8;text-transform:uppercase;letter-spacing:1px;padding:0 6px}
.nav a{display:flex;align-items:center;gap:9px;padding:9px 10px;color:#cfd8e3;text-decoration:none;border-radius:8px;margin-bottom:2px;transition:.2s;font-size:12px;font-weight:500}
.nav a:hover,.nav a.active{background:rgba(255,255,255,.12);color:#fff}
.nav a i{width:16px;height:16px;flex-shrink:0}
.user-section{margin-top:auto;border-top:1px solid rgba(255,255,255,.1);padding-top:14px}
.user-card{display:flex;align-items:center;gap:10px;margin-bottom:10px}
.user-avatar{width:36px;height:36px;border-radius:50%;background:linear-gradient(135deg,#f4b400,#ffcc33);display:flex;align-items:center;justify-content:center;font-weight:700;color:#0b2a4a;font-size:13px;flex-shrink:0}
.user-name{font-size:12px;font-weight:600;color:#fff}
.user-role{font-size:10px;color:#10b981}
.logout-btn{width:100%;display:flex;align-items:center;gap:7px;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.15);color:#fff;padding:8px 12px;border-radius:7px;cursor:pointer;font-size:12px;transition:.2s}
.logout-btn:hover{background:rgba(220,38,38,.7);border-color:transparent}
.logout-btn i{width:14px;height:14px}

/* ── Main ────────────────────────────────────────────────────────────────── */
.main{margin-left:208px;width:calc(100% - 208px);padding:24px}

/* ── Phones and small tablets: sidebar becomes a compact top bar ────────────── */
@media(max-width:900px){
    body{display:block}
    .sidebar{position:sticky;width:100%;min-height:0;height:auto;padding:10px 12px;flex-direction:row;flex-wrap:wrap;align-items:center;gap:8px;box-shadow:0 2px 10px rgba(0,0,0,.18)}
    .logo{margin-bottom:0;min-width:0;flex:1 1 auto}
    .logo-box{width:28px;height:28px;border-radius:7px}
    .logo-box i{width:15px;height:15px}
    .logo-text{font-size:12px;line-height:1.2}
    .nav-section{display:none}
    .nav{order:4;width:100%;display:flex;gap:6px;overflow-x:auto;padding:2px 0 8px;-webkit-overflow-scrolling:touch;scrollbar-width:thin;scrollbar-color:rgba(255,255,255,.28) transparent}
    .nav::-webkit-scrollbar{height:4px}
    .nav::-webkit-scrollbar-thumb{background:rgba(255,255,255,.28);border-radius:99px}
    .nav::-webkit-scrollbar-track{background:transparent}
    .nav a{margin-bottom:0;flex:0 0 auto;white-space:nowrap;padding:7px 10px;font-size:11.5px;background:rgba(255,255,255,.07)}
    .user-section{margin:0;border:0;padding:0;display:flex;align-items:center;gap:8px;flex:0 0 auto;flex-direction:row}
    .user-card{margin-bottom:0;gap:8px}
    .user-avatar{width:28px;height:28px;font-size:11px}
    .user-name{font-size:11px;line-height:1.3}
    .user-role{display:none}
    .logout-btn{width:auto;padding:6px 9px;font-size:11px;gap:5px;white-space:nowrap}
    .main{margin-left:0;width:100%;padding:16px 12px}
    .page-header h1{font-size:19px}
}
@media(max-width:560px){
    .user-card>div:not(.user-avatar){display:none}
    .nav a{font-size:11px;padding:6px 9px}
    .main{padding:14px 10px}
}
.page-header{margin-bottom:20px;display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:8px}
.page-header h1{font-size:22px;font-weight:800;color:#0b2a4a;margin-bottom:3px}
.page-header p{font-size:13px;color:#6c7a89}

/* ── Alert ───────────────────────────────────────────────────────────────── */
.alert{padding:12px 16px;border-radius:10px;margin-bottom:18px;font-size:13px;display:flex;align-items:flex-start;gap:10px}
.alert i{width:16px;height:16px;flex-shrink:0;margin-top:1px}
.alert-success{background:#d1fae5;border:1px solid #10b981;color:#065f46}
.alert-error{background:#fee2e2;border:1px solid #ef4444;color:#991b1b}

/* ── Stats grid ──────────────────────────────────────────────────────────── */
.stats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:12px;margin-bottom:22px}
.stat-card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 2px 6px rgba(0,0,0,.05)}
.stat-card .n{font-size:26px;font-weight:800;color:#0b2a4a}
.stat-card .l{font-size:11px;color:#6c7a89;margin-top:3px}
.sc-pending{border-left:3px solid #f59e0b}
.sc-approved{border-left:3px solid #10b981}
.sc-rejected{border-left:3px solid #ef4444}
.sc-blue{border-left:3px solid #3b82f6}
.sc-purple{border-left:3px solid #7c3aed}
.sc-cyan{border-left:3px solid #0891b2}
.sc-green{border-left:3px solid #059669}

/* ── Section card ────────────────────────────────────────────────────────── */
.section-card{background:#fff;border-radius:14px;padding:20px;margin-bottom:20px;box-shadow:0 2px 8px rgba(0,0,0,.06)}
.section-card h2{font-size:15px;font-weight:700;color:#0b2a4a;display:flex;align-items:center;gap:8px;margin-bottom:4px}
.section-card h2 i{width:18px;height:18px}
.section-card > p{font-size:12px;color:#6c7a89;margin-bottom:16px}

/* ── Session steps ───────────────────────────────────────────────────────── */
.session-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
@media(max-width:900px){.session-grid{grid-template-columns:1fr}}
.session-step{border:2px solid #e5e7eb;border-radius:12px;padding:18px;transition:.2s}
.session-step.step-active{border-color:#16a34a;background:#f0fdf4}
.session-step.step-done{border-color:#d97706;background:#fffbeb}
.session-step.step-live2{border-color:#2563eb;background:#eff6ff}
.session-step.step-complete{border-color:#7c3aed;background:#f5f3ff}
.session-step h3{font-size:13px;font-weight:700;margin-bottom:4px;display:flex;align-items:center;gap:6px}
.session-step h3 i{width:16px;height:16px}
.session-step p.desc{font-size:11px;color:#6c7a89;margin-bottom:10px;line-height:1.5}
.step-meta{font-size:10px;color:#9ca3af;margin-bottom:10px;line-height:1.7}
.step-meta span{font-weight:600;color:#374151}
.btn-group{display:flex;gap:8px;flex-wrap:wrap;margin-top:8px}

/* ── Buttons ─────────────────────────────────────────────────────────────── */
.btn{display:inline-flex;align-items:center;gap:6px;padding:9px 16px;border:none;border-radius:8px;font-size:12px;font-weight:600;cursor:pointer;transition:.2s;text-decoration:none}
.btn i{width:14px;height:14px}
.btn-open{background:linear-gradient(135deg,#16a34a,#15803d);color:#fff}
.btn-open:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(22,163,74,.3)}
.btn-close{background:linear-gradient(135deg,#dc2626,#b91c1c);color:#fff}
.btn-close:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(220,38,38,.3)}
.btn-blue{background:linear-gradient(135deg,#2563eb,#1d4ed8);color:#fff}
.btn-blue:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(37,99,235,.3)}
.btn-gold{background:linear-gradient(135deg,#d97706,#b45309);color:#fff}
.btn-gold:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(217,119,6,.3)}
.btn-purple{background:linear-gradient(135deg,#7c3aed,#5b21b6);color:#fff}
.btn-purple:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(124,58,237,.3)}
.btn-danger{background:linear-gradient(135deg,#b91c1c,#991b1b);color:#fff}
.btn-danger:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(185,28,28,.3)}
.btn-outline{background:#fff;border:1.5px solid #d1d5db;color:#374151}
.btn-outline:hover{border-color:#0b2a4a;color:#0b2a4a}
.btn-disabled{background:#e5e7eb;color:#9ca3af;cursor:not-allowed}
.btn-sm{padding:6px 12px;font-size:11px}

/* ── Schedule sub-panel ──────────────────────────────────────────────────── */
.schedule-panel{margin-top:14px;border-top:1px solid #e5e7eb;padding-top:12px}
.schedule-panel summary{font-size:12px;font-weight:600;color:#0b2a4a;cursor:pointer;user-select:none;display:flex;align-items:center;gap:6px;list-style:none}
.schedule-panel summary::-webkit-details-marker{display:none}
.schedule-panel summary i{width:14px;height:14px}
.schedule-form{margin-top:12px;display:grid;grid-template-columns:1fr 1fr;gap:10px}
@media(max-width:600px){.schedule-form{grid-template-columns:1fr}}
.form-group label{font-size:11px;font-weight:600;color:#374151;display:block;margin-bottom:3px}
.form-group input[type=datetime-local]{width:100%;padding:8px 10px;border:1.5px solid #d1d5db;border-radius:7px;font-size:12px;color:#0b2a4a}
.form-group input:focus{outline:none;border-color:#2563eb}
.schedule-hint{font-size:10px;color:#9ca3af;margin-top:3px}
.countdown-badge{display:inline-flex;align-items:center;gap:4px;background:#fef3c7;color:#92400e;border:1px solid #fde68a;padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700;margin-top:8px}
.countdown-badge.live{background:#d1fae5;color:#065f46;border-color:#a7f3d0}
.countdown-badge.closed{background:#f3f4f6;color:#9ca3af;border-color:#e5e7eb}

/* ── Notify panel ────────────────────────────────────────────────────────── */
.notify-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.notify-history{margin-top:10px;font-size:11px;color:#6b7280}
.notify-history span{background:#eff6ff;color:#1e40af;padding:2px 8px;border-radius:12px;font-weight:600;margin-right:4px}

/* ── Reset panel ─────────────────────────────────────────────────────────── */
.reset-danger-box{border:2px solid #fca5a5;border-radius:12px;padding:18px;background:#fff5f5}
.reset-danger-box h3{color:#b91c1c;font-size:14px;font-weight:700;display:flex;align-items:center;gap:6px;margin-bottom:6px}
.reset-danger-box h3 i{width:16px;height:16px}
.reset-danger-box p{font-size:12px;color:#6b7280;margin-bottom:12px;line-height:1.6}
.reset-confirm-input{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.reset-confirm-input input{padding:8px 12px;border:1.5px solid #fca5a5;border-radius:7px;font-size:13px;font-weight:700;letter-spacing:1px;width:200px}
.reset-confirm-input input:focus{outline:none;border-color:#dc2626}
.reset-list{list-style:none;padding:0;margin:10px 0 14px}
.reset-list li{font-size:12px;color:#6b7280;padding:3px 0;display:flex;align-items:center;gap:6px}
.reset-list li::before{content:'⚠️';font-size:11px}

/* ── Tabs ────────────────────────────────────────────────────────────────── */
.tabs{display:flex;gap:6px;margin-bottom:18px;background:#fff;border-radius:10px;padding:6px;box-shadow:0 2px 6px rgba(0,0,0,.06);width:fit-content}
.tab-btn{padding:8px 20px;border:none;border-radius:7px;cursor:pointer;font-size:13px;font-weight:500;transition:.2s;background:transparent;color:#6c7a89;display:flex;align-items:center;gap:6px}
.tab-btn.active{background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;font-weight:700}
.tab-btn i{width:14px;height:14px}
.tab-panel{display:none}
.tab-panel.active{display:block}

/* ── Candidate groups ────────────────────────────────────────────────────── */
.group-section{background:#fff;border-radius:12px;margin-bottom:12px;overflow:hidden;box-shadow:0 2px 6px rgba(0,0,0,.05)}
.group-hdr{padding:12px 16px;font-size:13px;font-weight:700;display:flex;justify-content:space-between;align-items:center;cursor:pointer;user-select:none}
.group-hdr-delegate{background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff}
.group-hdr-bigsix{background:linear-gradient(135deg,#7c3aed,#5b21b6);color:#fff}
.group-count{background:rgba(255,255,255,.2);padding:3px 10px;border-radius:20px;font-size:11px}
.group-body{padding:14px;display:none}
.group-body.open{display:block}

.cand-item{display:flex;gap:12px;padding:12px;border:1px solid #e5e7eb;border-radius:10px;margin-bottom:8px;transition:.2s;align-items:flex-start}
.cand-item:hover{box-shadow:0 4px 12px rgba(0,0,0,.08)}
.cand-item:last-child{margin-bottom:0}
.cand-photo{width:52px;height:52px;border-radius:8px;object-fit:cover;flex-shrink:0}
.cand-avatar{width:52px;height:52px;border-radius:8px;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;display:flex;align-items:center;justify-content:center;font-size:18px;font-weight:700;flex-shrink:0}
.cand-info{flex:1;min-width:0}
.cand-name{font-size:13px;font-weight:700;color:#0b2a4a;display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:2px}
.cand-meta{font-size:11px;color:#6c7a89;margin-bottom:5px}
.cand-stmt{font-size:11px;color:#374151;background:#f8fafc;padding:7px 10px;border-radius:6px;font-style:italic;margin-bottom:6px;line-height:1.4}
.cand-vc{font-size:11px;color:#1e40af;background:#eff6ff;padding:4px 8px;border-radius:6px;margin-bottom:6px;display:flex;align-items:center;gap:4px}
.cand-vc i{width:12px;height:12px}
.winner-badge{background:#7c3aed;color:#fff;padding:2px 8px;border-radius:12px;font-size:10px;font-weight:700}
.badge{display:inline-block;padding:2px 8px;border-radius:20px;font-size:10px;font-weight:700}
.badge-pending{background:#fef3c7;color:#92400e}
.badge-approved{background:#d1fae5;color:#065f46}
.badge-rejected{background:#fee2e2;color:#991b1b}
.candidate-review{margin-top:8px;border:1px solid #e2e8f0;background:#f8fafc;border-radius:8px;padding:9px 11px}
.candidate-review.is-rejected{background:#fff7f7;border-color:#fecaca}
.candidate-review label{display:block;font-size:10px;font-weight:700;color:#475569;margin:7px 0 4px}
.candidate-review textarea{width:100%;min-height:52px;padding:8px 9px;border:1px solid #cbd5e1;border-radius:7px;font:inherit;font-size:11px;resize:vertical}
.review-state{display:inline-block;font-size:10px;font-weight:700;padding:2px 8px;border-radius:12px;text-transform:uppercase;letter-spacing:.3px}
.review-state.review-pending{background:#fef3c7;color:#92400e}
.review-state.review-confirmed{background:#d1fae5;color:#065f46}
.review-state.review-rejected{background:#fee2e2;color:#991b1b}
.review-note{font-size:10px;color:#64748b;margin-top:5px;line-height:1.45}
.review-buttons{display:flex;gap:7px;flex-wrap:wrap;margin-top:7px}
.auto-info{background:#eff6ff;border:1px solid #93c5fd;border-radius:8px;padding:10px 14px;font-size:12px;color:#1e40af;margin-bottom:16px;display:flex;align-items:flex-start;gap:8px}
.auto-info i{width:14px;height:14px;flex-shrink:0;margin-top:1px}
.empty{text-align:center;padding:30px;color:#9ca3af}
.empty i{width:40px;height:40px;margin-bottom:8px}
.empty p{font-size:13px}


/* ── Divider ─────────────────────────────────────────────────────────────── */
.section-divider{border:none;border-top:1px solid #e5e7eb;margin:22px 0}
        .section-signoff{background:#f5f8ff;border:1px solid #bfd3ee;border-radius:10px;padding:12px 14px;margin:14px 0 16px}
        .section-signoff label.signoff-confirm{display:flex;align-items:flex-start;gap:10px;font-size:13px;font-weight:700;color:#1e293b;margin-bottom:10px;cursor:pointer}
        .section-signoff label.signoff-confirm input{width:18px;height:18px;margin-top:1px;flex-shrink:0}
        .section-signoff .signoff-signature-label{display:block;font-size:11px;font-weight:700;color:#334155;margin-bottom:5px}
        .section-signoff .activity-signature{width:min(440px,100%);padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;font:inherit;font-size:13px}

/* ── Current / next activity banner ───────────────────────────────────────── */
.current-activity{display:flex;align-items:center;gap:14px;flex-wrap:wrap;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;border-radius:12px;padding:14px 18px;margin-bottom:18px;box-shadow:0 4px 14px rgba(11,42,74,.18)}
.current-activity .ca-tag{background:#f4b400;color:#0b2a4a;font-size:10px;font-weight:800;letter-spacing:.6px;text-transform:uppercase;padding:4px 9px;border-radius:20px;white-space:nowrap}
.current-activity .ca-text{flex:1;min-width:220px;line-height:1.45}
.current-activity .ca-text strong{display:block;font-size:14px;margin-bottom:2px}
.current-activity .ca-text span{font-size:12px;opacity:.85}
.current-activity a{background:#fff;color:#0b2a4a;font-weight:700;text-decoration:none;font-size:12px;padding:8px 14px;border-radius:8px;white-space:nowrap}
.current-activity a:hover{background:#f4b400}
.section-card.is-current-activity{outline:3px solid #f4b400;outline-offset:2px}

/* ── Spin animation (used for loading states) ─────────────────────────────── */
@keyframes spin{from{transform:rotate(0deg)}to{transform:rotate(360deg)}}
</style>
</head>
<body>

<!-- ── SIDEBAR ──────────────────────────────────────────────────────────────── -->
<div class="sidebar">
    <div class="logo">
        <div class="logo-box"><i data-lucide="shield-check"></i></div>
        <div class="logo-text">SEKU Elections <span>Chief Registrar</span></div>
    </div>
    <p class="nav-section">Management</p>
    <nav class="nav">
        <a href="admin-dashboard.php" class="active"><i data-lucide="layout-dashboard"></i> Dashboard</a>
        <a href="#semester-schedule"><i data-lucide="calendar-clock"></i> Election Calendar</a>
        <a href="#applicant-packets"><i data-lucide="file-signature"></i> Applicant PDFs</a>
        <a href="results.php" target="_blank"><i data-lucide="bar-chart-2"></i> Live Results</a>
        <a href="candidates-list.php" target="_blank"><i data-lucide="users"></i> View Candidates</a>
    </nav>
    <div class="user-section">
        <div class="user-card">
            <div class="user-avatar">CR</div>
            <div>
                <div class="user-name">Chief Registrar</div>
                <div class="user-role">Election Administration</div>
            </div>
        </div>
        <form method="post" action="admin_logout.php">
            <button type="submit" class="logout-btn"><i data-lucide="log-out"></i> Sign Out</button>
        </form>
    </div>
</div>

<!-- ── MAIN ─────────────────────────────────────────────────────────────────── -->
<div class="main">

    <div class="page-header">
        <div>
            <h1>Chief Registrar Dashboard</h1>
            <p><?= htmlspecialchars($election['election_name'] ?? 'No Active Election') ?> · <?= date('D, j M Y, g:i A') ?></p>
        </div>
        <a href="results.php" target="_blank" class="btn btn-blue btn-sm"><i data-lucide="bar-chart-2"></i> Live Results</a>
        <a href="public-results.php" target="_blank" class="btn btn-sm" style="background:linear-gradient(135deg,#f4b400,#d97706);color:#0b2a4a"><i data-lucide="tv-2"></i> Public Results Board</a>
        <a href="election-report.php" target="_blank" class="btn btn-sm" style="background:linear-gradient(135deg,#16a34a,#15803d);color:#fff"><i data-lucide="file-text"></i> Results Report PDF</a>
    </div>

    <?php if ($currentActivity): ?>
    <div class="current-activity" id="currentActivityBanner" data-target="<?= htmlspecialchars($currentActivity['id'], ENT_QUOTES) ?>" role="status">
        <span class="ca-tag">Current / next activity</span>
        <div class="ca-text">
            <strong><?= htmlspecialchars($currentActivity['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong>
            <span><?= htmlspecialchars($currentActivity['detail'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
        </div>
        <a href="#<?= htmlspecialchars($currentActivity['id'], ENT_QUOTES) ?>" onclick="document.getElementById('<?= htmlspecialchars($currentActivity['id'], ENT_QUOTES) ?>').scrollIntoView({behavior:'smooth',block:'start'});return false;">Go to this activity</a>
    </div>
    <?php endif; ?>

    <?php if ($success): ?>
    <div class="alert alert-success"><i data-lucide="check-circle"></i><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="alert alert-error"><i data-lucide="alert-circle"></i><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($semesterReminder && $semesterReminder['week_eleven_reached'] && $voteSession === 'none'): ?>
    <div class="alert" role="status" style="background:#eff6ff;border:1px solid #93c5fd;color:#1e40af;display:flex">
        <i data-lucide="calendar-clock"></i>
        <div>
            <strong>First-semester Week 11 has started.</strong>
            The <?= htmlspecialchars($semesterReminder['academic_year'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> election reminder began
            <?= htmlspecialchars(date('j M Y', strtotime($semesterReminder['week_eleven_start_date'])), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.
            Check the Constitution and schedule the election activities.
        </div>
    </div>
    <?php endif; ?>
    <?php if ($electionTimeline && $voteSession === 'none'): ?>
        <?php foreach ($electionTimeline['events'] as $calendarEvent): ?>
            <?php if ($calendarEvent['is_near'] && !$calendarEvent['extra_reminder']): ?>
            <div class="alert" role="status" style="background:#f0fdf4;border:1px solid #86efac;color:#166534;display:flex">
                <i data-lucide="calendar-check"></i>
                <div>
                    <strong>Constitution calendar<?= $calendarEvent['status'] === 'past' ? ' · date passed' : '' ?>: <?= htmlspecialchars($calendarEvent['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.</strong>
                    <?= htmlspecialchars($calendarEvent['display_date'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> ·
                    <?= htmlspecialchars($calendarEvent['article'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.
                    <?= htmlspecialchars($calendarEvent['description'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                </div>
            </div>
            <?php endif; ?>
        <?php endforeach; ?>
    <?php endif; ?>
    <?php if ($syntheticDemoResultCount > 0 || $unmatchedAcademicResultCount > 0): ?>
    <div class="alert" style="background:#fff7ed;border:1px solid #fdba74;color:#9a3412;display:block">
        <strong>Academic eligibility data needs review.</strong>
        <?php if ($syntheticDemoResultCount > 0): ?>
            <div><?= number_format($syntheticDemoResultCount) ?> published results are marked as synthetic demo data and are included in averages. Replace them with official results before using eligibility decisions in a real election.</div>
        <?php endif; ?>
        <?php if ($demoTranscriptStudentsTotal > 0): ?>
            <div>The autopilot generated <?= number_format($generatedDemoTranscriptRows) ?> additional demo unit results and covered <?= number_format($demoTranscriptStudentsCovered) ?> of <?= number_format($demoTranscriptStudentsTotal) ?> students across <?= number_format($demoTranscriptTermsCovered) ?> semesters.</div>
        <?php endif; ?>
        <?php if ($unmatchedAcademicResultCount > 0): ?>
            <div><?= number_format($unmatchedAcademicResultCount) ?> result rows could not be linked to a student in the imported roster and were not used in averages.</div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <section class="section-card" id="data-quality-review" style="border-left:4px solid #7c3aed">
        <h2><i data-lucide="scan-search"></i> Local ML Data Quality Review</h2>
        <p>This advisory model checks department-level completeness rates only. It does not read student names, IDs, grades, gender, ethnicity, fees, or voting records, and it never changes eligibility or election data.</p>
        <?php if (($dataQualityReview['status'] ?? '') === 'ok'): ?>
            <p class="desc" style="margin:10px 0">Reviewed <?= (int)($dataQualityReview['assessed_departments'] ?? 0) ?> departments locally. A flagged pattern needs a human check; it is not a confirmed error.</p>
            <?php if (!empty($dataQualityReview['anomalies'])): ?>
            <div style="display:grid;gap:8px;margin-top:12px">
                <?php foreach ($dataQualityReview['anomalies'] as $anomaly): ?>
                <div style="padding:12px 14px;border:1px solid #ddd6fe;background:#faf5ff;border-radius:9px">
                    <strong><?= htmlspecialchars((string)$anomaly['department_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong>
                    <span style="font-size:11px;color:#6b7280"> · <?= (int)$anomaly['student_count'] ?> records · review score <?= htmlspecialchars((string)$anomaly['score'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                    <ul style="margin:7px 0 0 18px;font-size:12px;color:#4b5563">
                        <?php foreach (($anomaly['reasons'] ?? []) as $reason): ?>
                        <li><?= htmlspecialchars((string)$reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <p class="desc" style="margin:10px 0">No unusual department-level pattern was flagged. This does not prove that every record is correct.</p>
            <?php endif; ?>
        <?php else: ?>
            <p class="desc" role="status" style="margin:10px 0"><?= htmlspecialchars((string)($dataQualityReview['message'] ?? 'The local model is unavailable.'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
        <?php endif; ?>
        <p style="font-size:11px;color:#64748b;margin-top:12px">Data remains on this server. The model uses department-level missing-contact, missing-results, and unknown-registration-status rates.</p>
    </section>

    <?php if (!$electionConstitutionReady): ?>
    <div class="alert" style="background:#fff7ed;border:1px solid #fdba74;color:#9a3412;display:block">
        <strong>Constitution required for <?= htmlspecialchars($currentElectionYear, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.</strong>
        Student application submissions and opening Vote Session 1 are blocked until the current-year constitution is uploaded below.
        <?php if ($appOpen): ?><div>The election is marked as open in its existing record, but new student submissions remain blocked until publication.</div><?php endif; ?>
    </div>
    <?php endif; ?>

    <?php
    /**
     * One confirmation checkbox and one signature box per activity section.
     * Each section's buttons stay blocked until its own box is ticked.
     */
    if (!function_exists('adminActivitySignoff')) {
        function adminActivitySignoff(string $sectionId, string $sectionTitle): void
        {
            $checkboxId  = 'activityConfirm_' . $sectionId;
            $signatureId = 'activitySignature_' . $sectionId;
            ?>
            <div class="section-signoff" data-activity-section="<?= htmlspecialchars($sectionId, ENT_QUOTES) ?>">
                <label class="signoff-confirm" for="<?= htmlspecialchars($checkboxId, ENT_QUOTES) ?>">
                    <input type="checkbox" id="<?= htmlspecialchars($checkboxId, ENT_QUOTES) ?>" class="activity-confirm">
                    <span>I confirm the <?= htmlspecialchars($sectionTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> action in this section and want it saved in my activity record.</span>
                </label>
                <label class="signoff-signature-label" for="<?= htmlspecialchars($signatureId, ENT_QUOTES) ?>">Type your name as your electronic signature</label>
                <input id="<?= htmlspecialchars($signatureId, ENT_QUOTES) ?>" class="activity-signature" type="text" maxlength="120" autocomplete="name" placeholder="Enter your full name">
                <p style="font-size:11px;color:#64748b;margin:8px 0 0">Tick this box and sign before you use the buttons in this section. This is an electronic acknowledgement and audit record; it is not a claim of legal identity verification.</p>
            </div>
            <?php
        }
    }
    if (!function_exists('adminCandidateReviewPanel')) {
        function adminCandidateReviewPanel(array $c, bool $reviewOpen): void
        {
            $applicationStatus = (string)($c['application_status'] ?? '');
            $reviewStatus = (string)($c['registrar_review_status'] ?? 'Pending');
            $reviewReason = trim((string)($c['registrar_review_reason'] ?? ''));
            $reviewedAt = trim((string)($c['registrar_reviewed_at'] ?? ''));
            $reviewedBy = trim((string)($c['registrar_reviewed_by'] ?? ''));
            $fullName = (string)($c['full_name'] ?? 'This applicant');

            if ($applicationStatus === 'Rejected') {
                $reason = $reviewReason !== '' ? $reviewReason : trim((string)($c['rejection_reason'] ?? ''));
                ?>
                <div class="candidate-review is-rejected">
                    <span class="review-state review-rejected">Rejected by the Chief Registrar</span>
                    <?php if ($reason !== ''): ?>
                    <div class="review-note"><strong>Reason:</strong> <?= htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                    <?php endif; ?>
                    <?php if ($reviewedAt !== ''): ?>
                    <div class="review-note">Recorded <?= htmlspecialchars($reviewedAt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> UTC<?= $reviewedBy !== '' ? ' by ' . htmlspecialchars($reviewedBy, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '' ?>.</div>
                    <?php endif; ?>
                </div>
                <?php
                return;
            }

            if ($applicationStatus !== 'Approved') return;
            $statusClass = in_array($reviewStatus, ['Confirmed', 'Rejected'], true) ? strtolower($reviewStatus) : 'pending';
            $statusLabel = $reviewStatus === 'Confirmed' ? 'Registrar confirmed' : 'Awaiting Registrar check';
            ?>
            <div class="candidate-review">
                <span class="review-state review-<?= htmlspecialchars($statusClass, ENT_QUOTES) ?>"><?= htmlspecialchars($statusLabel, ENT_QUOTES) ?></span>
                <?php if ($reviewStatus === 'Confirmed' && $reviewReason !== ''): ?>
                <div class="review-note"><strong>Registrar note:</strong> <?= htmlspecialchars($reviewReason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                <?php endif; ?>
                <?php if ($reviewOpen): ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($GLOBALS['adminCsrfToken'] ?? '', ENT_QUOTES) ?>">
                    <input type="hidden" name="action" value="review_candidate">
                    <input type="hidden" name="candidate_id" value="<?= (int)($c['candidate_id'] ?? 0) ?>">
                    <label for="reviewReason<?= (int)($c['candidate_id'] ?? 0) ?>">Reason / note for approval or rejection (required, at least 10 characters)</label>
                    <textarea id="reviewReason<?= (int)($c['candidate_id'] ?? 0) ?>" name="review_reason" minlength="10" maxlength="500" required placeholder="Example: Academic records and application details were checked and confirmed."></textarea>
                    <div class="review-buttons">
                        <button type="submit" name="decision" value="approve" class="btn btn-blue btn-sm"><i data-lucide="check-circle"></i> Confirm approval</button>
                        <button type="submit" name="decision" value="reject" class="btn btn-danger btn-sm" onclick="return confirm('Reject this applicant? The reason will be saved and the applicant will be removed from the ballot.')"><i data-lucide="x-circle"></i> Reject applicant</button>
                    </div>
                </form>
                <?php else: ?>
                <div class="review-note">Review is closed because voting has started.</div>
                <?php endif; ?>
            </div>
            <?php
        }
    }
    ?>

    <div class="section-card" id="signed-activity-record" style="border-left:4px solid #2563eb">
        <h2><i data-lucide="pen-line"></i> Signed Activity Record</h2>
        <p>Each activity section above has its own confirmation checkbox and signature box. The system records the signed-in account, typed signature, action, result, timestamp, and a server-generated integrity signature for every action.</p>
        <?php if ($adminActivityLogs): ?>
        <details style="margin-top:16px">
            <summary style="cursor:pointer;font-weight:700;color:#0b2a4a">Recent signed activity (<?= count($adminActivityLogs) ?>)</summary>
            <div style="overflow-x:auto;margin-top:10px">
                <table style="width:100%;border-collapse:collapse;font-size:12px">
                    <thead><tr style="text-align:left;background:#f8fafc">
                        <th style="padding:8px">Time (UTC)</th><th style="padding:8px">Chief Registrar / Signature</th><th style="padding:8px">Action</th><th style="padding:8px">Result</th><th style="padding:8px">Record</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($adminActivityLogs as $activity): ?>
                    <tr style="border-top:1px solid #e2e8f0">
                        <td style="padding:8px;white-space:nowrap"><?= htmlspecialchars($activity['signed_at'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                        <td style="padding:8px"><?= htmlspecialchars($activity['admin_username'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?><?= $activity['signer_name'] ? ' · ' . htmlspecialchars($activity['signer_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '' ?></td>
                        <td style="padding:8px"><?= htmlspecialchars($activity['action'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?><?= $activity['target_ref'] ? ' · ' . htmlspecialchars($activity['target_ref'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '' ?></td>
                        <td style="padding:8px"><?= htmlspecialchars($activity['outcome'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                        <td style="padding:8px"><?= (int)$activity['activity_confirmed'] && (int)$activity['integrity_signed'] ? 'Signed' : 'Unconfirmed' ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>
    </div>

    <div class="section-card" id="constitution-management" style="border-left:4px solid #0f766e">
        <h2><i data-lucide="book-open-check"></i> Annual SEKU Constitution</h2>
        <p>Upload a PDF for each election year. A new upload becomes the current version for that year; older versions remain available until the Chief Registrar removes them. Students and the Chief Registrar can view or download published copies.</p>
        <?php adminActivitySignoff('constitution', 'constitution'); ?>
        <form method="post" enctype="multipart/form-data" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px;align-items:end">
            <input type="hidden" name="action" value="upload_constitution">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($adminCsrfToken, ENT_QUOTES) ?>">
            <div>
                <label for="constitutionAcademicYear" style="display:block;font-size:12px;font-weight:700;margin-bottom:6px">Academic year</label>
                <select id="constitutionAcademicYear" name="academic_year" required style="width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff">
                    <?php foreach ($constitutionYears as $constitutionYear): ?>
                    <option value="<?= htmlspecialchars($constitutionYear, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" <?= $constitutionYear === $currentElectionYear ? 'selected' : '' ?>>
                        <?= htmlspecialchars($constitutionYear, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?><?= $constitutionYear === $currentElectionYear ? ' · current election' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="constitutionPdf" style="display:block;font-size:12px;font-weight:700;margin-bottom:6px">Constitution PDF (max 20 MB)</label>
                <input id="constitutionPdf" type="file" name="constitution_file" accept="application/pdf,.pdf" required>
            </div>
            <button type="submit" class="btn btn-blue"><i data-lucide="upload"></i> Upload Constitution</button>
        </form>
        <div style="margin-top:15px">
            <strong style="font-size:13px">Published versions</strong>
            <?php if (!$constitutionVersions): ?>
            <p class="desc" style="margin:6px 0 0">No constitutions uploaded yet.</p>
            <?php else: ?>
            <div style="display:grid;gap:7px;margin-top:8px">
                <?php foreach ($constitutionVersions as $constitution): ?>
                <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:9px 11px;border:1px solid #e2e8f0;border-radius:8px">
                    <span style="font-size:12px">
                        <strong><?= htmlspecialchars($constitution['academic_year'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> · v<?= (int)$constitution['version_number'] ?></strong>
                        <?= (int)$constitution['is_current'] ? ' · Current' : ' · Previous' ?>
                        · <?= htmlspecialchars($constitution['original_filename'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                        · <?= number_format((int)$constitution['file_size'] / 1024, 0) ?> KB
                    </span>
                    <a class="btn btn-outline btn-sm" href="constitution-file.php?id=<?= (int)$constitution['constitution_id'] ?>&amp;download=1">
                        <i data-lucide="download"></i> Download
                    </a>
                    <form method="post" onsubmit="return confirm('Permanently remove this constitution version? If it is the active election’s current constitution, applications and future voting sessions may be blocked until a replacement is uploaded.')">
                        <input type="hidden" name="action" value="delete_constitution">
                        <input type="hidden" name="constitution_id" value="<?= (int)$constitution['constitution_id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($adminCsrfToken, ENT_QUOTES) ?>">
                        <button type="submit" class="btn btn-danger btn-sm"><i data-lucide="trash-2"></i> Remove</button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($electionId): ?>
    <section class="section-card" id="semester-schedule" style="border-left:4px solid #2563eb">
        <h2><i data-lucide="calendar-clock"></i> Election Calendar</h2>
        <p>Each semester lasts four calendar months. Set the first-semester start date; the portal calculates both end dates and the second-semester start. Election nominations, campaigns, voting, and results are scheduled in Semester 1.</p>
        <?php adminActivitySignoff('calendar', 'election calendar'); ?>

        <div style="margin:12px 0;padding:12px 14px;background:#fff7ed;border:1px solid #fdba74;border-radius:9px;color:#9a3412">
            <strong>Constitution schedule note:</strong>
            The supplied August 2023 Constitution places SGC nominations and campaigns in Semester 2 (Article 42). This portal calendar follows the requested Semester 1 schedule; upload a formally amended Constitution before relying on it for an official election.
        </div>

        <?php if ($semesterReminder): ?>
        <div style="margin:12px 0;padding:12px 14px;background:<?= $semesterReminder['week_eleven_reached'] ? '#eff6ff' : '#f8fafc' ?>;border:1px solid <?= $semesterReminder['week_eleven_reached'] ? '#93c5fd' : '#e2e8f0' ?>;border-radius:9px;color:#334155">
            <strong><?= htmlspecialchars($semesterReminder['academic_year'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> · First semester</strong>
            <div style="font-size:12px;margin-top:5px">
                Started <?= htmlspecialchars(date('j M Y', strtotime($semesterReminder['semester_start_date'])), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.
                Week 11 begins <?= htmlspecialchars(date('j M Y', strtotime($semesterReminder['week_eleven_start_date'])), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.
                <?php if ($semesterReminder['week_eleven_reached']): ?>
                    <strong>Week 11 has started (currently Week <?= (int)$semesterReminder['current_semester_week'] ?>).</strong>
                <?php else: ?>
                    Week <?= (int)$semesterReminder['current_semester_week'] ?>; <?= (int)$semesterReminder['days_until_week_eleven'] ?> day(s) until the reminder.
                <?php endif; ?>
            </div>
        </div>
        <?php else: ?>
        <p class="desc" style="margin:8px 0 14px">Save the first-semester start date to generate the election calendar.</p>
        <?php endif; ?>

        <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;align-items:end">
            <input type="hidden" name="action" value="save_first_semester_schedule">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($adminCsrfToken, ENT_QUOTES) ?>">
            <div>
                <label for="semesterAcademicYear" style="display:block;font-size:12px;font-weight:700;margin-bottom:6px">Academic year</label>
                <input id="semesterAcademicYear" type="text" name="academic_year" required maxlength="9"
                    pattern="20[0-9]{2}/20[0-9]{2}" value="<?= htmlspecialchars($semesterSchedule['academic_year'] ?? $currentElectionYear, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                    style="width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px">
            </div>
            <div>
                <label for="semesterStartDate" style="display:block;font-size:12px;font-weight:700;margin-bottom:6px">First-semester start date</label>
                <input id="semesterStartDate" type="date" name="semester_start_date" required
                    value="<?= htmlspecialchars($semesterSchedule['semester_start_date'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                    style="width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px">
            </div>
            <div>
                <label for="firstSemesterEndDate" style="display:block;font-size:12px;font-weight:700;margin-bottom:6px">First-semester end date</label>
                <input id="firstSemesterEndDate" type="date" readonly
                    value="<?= $semesterRanges ? htmlspecialchars($semesterRanges['first_end']->format('Y-m-d'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '' ?>"
                    style="width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px">
            </div>
            <div>
                <label for="secondSemesterStartDate" style="display:block;font-size:12px;font-weight:700;margin-bottom:6px">Second-semester start date</label>
                <input id="secondSemesterStartDate" type="date" name="second_semester_start_date" readonly required
                    value="<?= $semesterRanges ? htmlspecialchars($semesterRanges['second_start']->format('Y-m-d'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '' ?>"
                    style="width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#f8fafc">
            </div>
            <div>
                <label for="secondSemesterEndDate" style="display:block;font-size:12px;font-weight:700;margin-bottom:6px">Second-semester end date</label>
                <input id="secondSemesterEndDate" type="date" readonly
                    value="<?= $semesterRanges ? htmlspecialchars($semesterRanges['second_end']->format('Y-m-d'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '' ?>"
                    style="width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#f8fafc">
            </div>
            <div>
                <label for="collegeResultsAnnouncedAt" style="display:block;font-size:12px;font-weight:700;margin-bottom:6px">Electoral College results announced</label>
                <input id="collegeResultsAnnouncedAt" type="datetime-local" name="electoral_college_results_announced_at"
                    value="<?= !empty($semesterSchedule['electoral_college_results_announced_at']) ? htmlspecialchars(date('Y-m-d\TH:i', strtotime($semesterSchedule['electoral_college_results_announced_at'])), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '' ?>"
                    style="width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px">
                <small style="display:block;margin-top:4px;color:#64748b">After the Week 8 representative vote. SGC campaigns start 12 hours later; the SGC election follows 11 days later, with results announced within 12 hours.</small>
            </div>
            <div>
                <div style="padding:10px 12px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px">
                    <strong style="font-size:12px">Semester length</strong>
                    <div style="font-size:12px;color:#64748b;margin-top:4px">Four calendar months each. The second semester starts immediately after the first.</div>
                </div>
            </div>
            <button type="submit" class="btn btn-blue"><i data-lucide="save"></i> Save Semester Dates</button>
        </form>

        <div style="margin-top:18px;padding:12px 14px;background:#fff7ed;border:1px solid #fdba74;border-radius:9px;color:#9a3412">
            <strong>Confirm the Electoral College grouping before publishing the ballot.</strong>
            Article 37 describes colleges through each School/Institute and satellite campus, while Article 41 refers to Departmental Electoral Colleges and three representative positions. The active ballot currently follows your instruction to elect three delegates per department.
            If the top two winners are the same gender, the third seat goes to the highest-ranked candidate of another gender; if none is available, that seat remains unfilled under the Constitution’s rule.
        </div>

        <div style="margin-top:18px">
            <h3 style="font-size:14px;margin:0 0 8px">Calculated activities</h3>
            <?php if (empty($electionTimeline['events'])): ?>
            <p class="desc">The calendar will appear after the first-semester start date is saved.</p>
            <?php else: ?>
            <div style="overflow-x:auto">
                <table style="width:100%;border-collapse:collapse;font-size:12px">
                    <thead><tr style="text-align:left;background:#f8fafc">
                        <th style="padding:9px">Date (Nairobi)</th>
                        <th style="padding:9px">Activity</th>
                        <th style="padding:9px">Constitution</th>
                        <th style="padding:9px">Status</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($electionTimeline['events'] as $calendarEvent): ?>
                    <?php
                        $eventStatusLabel = match ($calendarEvent['status']) {
                            'today' => 'Today',
                            'past' => 'Date passed',
                            default => 'Upcoming',
                        };
                        $eventStatusColor = match ($calendarEvent['status']) {
                            'today' => '#1d4ed8',
                            'past' => '#64748b',
                            default => '#15803d',
                        };
                    ?>
                    <tr style="border-top:1px solid #e2e8f0">
                        <td style="padding:9px;white-space:nowrap"><?= htmlspecialchars($calendarEvent['display_date'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                        <td style="padding:9px">
                            <strong><?= htmlspecialchars($calendarEvent['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong>
                            <div style="color:#64748b;margin-top:3px"><?= htmlspecialchars($calendarEvent['description'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                        </td>
                        <td style="padding:9px;white-space:nowrap"><?= htmlspecialchars($calendarEvent['article'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                        <td style="padding:9px;white-space:nowrap;color:<?= $eventStatusColor ?>;font-weight:700"><?= $eventStatusLabel ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <!-- APPLICATION PERIOD CONTROL                                            -->
    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <?php if ($electionId): ?>
    <div class="section-card" id="application-period" style="border-left:4px solid <?= $appOpen ? '#16a34a' : '#dc2626' ?>">
        <h2><i data-lucide="file-text"></i> Candidate Application Period</h2>
        <p>Control when students can submit candidacy applications (delegates and Big Six). Applications cannot be reopened once Vote Session 1 starts.</p>
        <?php adminActivitySignoff('applications', 'application period'); ?>

        <div style="background:<?= $appOpen ? '#f0fdf4' : '#fff1f2' ?>;border:2px solid <?= $appOpen ? '#16a34a40' : '#dc262640' ?>;border-radius:10px;padding:14px 18px;margin-bottom:18px;display:flex;align-items:center;gap:12px">
            <i data-lucide="<?= $appOpen ? 'unlock' : 'lock' ?>" style="width:22px;height:22px;color:<?= $appOpen ? '#16a34a' : '#dc2626' ?>;flex-shrink:0"></i>
            <div>
                <div style="font-size:14px;font-weight:700;color:<?= $appOpen ? '#16a34a' : '#dc2626' ?>">
                    Applications: <?= $appOpen
                        ? ($electionConstitutionReady ? 'OPEN — Students can submit candidacy applications' : 'RECORDED OPEN — student submissions blocked until the constitution is uploaded')
                        : ($applicationsBlockedByConstitution
                            ? ($electionConstitutionReady
                                ? 'CLOSED — Constitution published; admin must open applications'
                                : 'CLOSED — Upload the constitution before opening applications')
                            : 'CLOSED — No new applications accepted') ?>
                </div>
                <div style="font-size:12px;color:<?= $appOpen ? '#15803d' : '#991b1b' ?>;margin-top:3px">
                    <?php if ($election['app_open_start']): ?>Scheduled open: <strong><?= $election['app_open_start'] ?></strong> &nbsp;·&nbsp; <?php endif; ?>
                    <?php if ($election['app_open_end']): ?>Auto-closes: <strong><?= $election['app_open_end'] ?></strong><?php if ($appCloseTs && $appOpen): ?> &nbsp;·&nbsp; <span id="cdApp">Computing…</span><?php endif; ?>
                    <?php elseif ($appOpen): ?>No scheduled close — stays open until manually closed<?php endif; ?>
                </div>
            </div>
        </div>

        <div class="session-grid">
            <div class="session-step <?= $appOpen ? 'step-active' : '' ?>">
                <h3><i data-lucide="toggle-right" style="color:<?= $appOpen ? '#16a34a' : '#6b7280' ?>"></i> Manual Control</h3>
                <p class="desc">Open or close the application window immediately. Students will see a clear "Applications Closed" notice when the window is shut.</p>
                <div class="step-meta">
                    <?php if ($election['app_open_start']): ?>Sched. open: <span><?= $election['app_open_start'] ?></span><br><?php endif; ?>
                    <?php if ($election['app_open_end']): ?>Sched. close: <span><?= $election['app_open_end'] ?></span><br><?php endif; ?>
                    Status: <span><?= $appOpen ? 'OPEN' : 'CLOSED' ?></span>
                </div>
                <div class="btn-group">
                    <?php if ($voteSession === 'none' && !$electionConstitutionReady): ?>
                    <button class="btn btn-disabled" disabled title="Upload the current election year constitution first"><i data-lucide="book-open"></i> Upload the constitution first</button>
                    <?php elseif ($voteSession === 'none' && !$firstSemesterWindowOpen): ?>
                    <button class="btn btn-disabled" disabled title="The election calendar must be saved and the first semester must be active"><i data-lucide="calendar-clock"></i> Available during Semester 1</button>
                    <?php elseif ($voteSession === 'none' && !$appOpen && (!$applicationsEverOpened || $applicationsBlockedByConstitution)): ?>
                    <form method="post" onsubmit="return confirm('Open the application window now? This will immediately allow candidate submissions.')">
                        <input type="hidden" name="action" value="open_applications">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($adminCsrfToken, ENT_QUOTES) ?>">
                        <button class="btn btn-open"><i data-lucide="unlock"></i> Open Applications</button>
                    </form>
                    <?php elseif ($voteSession === 'none' && !$appOpen && $applicationsEverOpened): ?>
                    <form method="post" onsubmit="return confirm('Emergency only: reopen applications before Vote Session 1? This reason will be recorded<?= $applicationNoticeAvailable ? ' and an opening email will be sent.' : '.' ?>')">
                        <input type="hidden" name="action" value="emergency_reopen_applications">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($adminCsrfToken, ENT_QUOTES) ?>">
                        <label for="emergencyReason" style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:6px">Emergency reason (required)</label>
                        <textarea id="emergencyReason" name="emergency_reason" required minlength="10" maxlength="500"
                            placeholder="Explain why applications must be reopened (10–500 characters)"
                            style="display:block;width:min(440px,70vw);min-height:76px;padding:10px 12px;border:1px solid #d1d5db;border-radius:8px;font:inherit;font-size:12px;line-height:1.5;margin-bottom:9px"></textarea>
                        <button class="btn btn-gold"><i data-lucide="alert-triangle"></i> Emergency Reopen</button>
                    </form>
                    <?php elseif ($voteSession === 'none' && $appOpen): ?>
                    <form method="post" onsubmit="return confirm('Close applications now? Students will no longer be able to submit new applications.')">
                        <input type="hidden" name="action" value="close_applications">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($adminCsrfToken, ENT_QUOTES) ?>">
                        <button class="btn btn-close"><i data-lucide="lock"></i> Close Applications</button>
                    </form>
                    <?php else: ?>
                        <button class="btn btn-disabled" disabled><i data-lucide="lock"></i> Applications locked after Session 1 opens</button>
                    <?php endif; ?>
                </div>
                <?php if ($reopenLogs): ?>
                <div style="margin-top:14px;padding:12px 14px;border:1px solid #fcd34d;border-radius:9px;background:#fffbeb">
                    <div style="font-size:12px;font-weight:700;color:#78350f;margin-bottom:7px">Recent emergency reopenings</div>
                    <?php foreach ($reopenLogs as $reopenLog): ?>
                    <div style="font-size:11px;color:#78350f;line-height:1.55;margin-top:5px">
                        <strong><?= htmlspecialchars($reopenLog['admin_name']) ?></strong>
                        · <?= htmlspecialchars($reopenLog['reopened_at']) ?>
                        — <?= nl2br(htmlspecialchars($reopenLog['reason'])) ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php if ($appOpen): ?>
                <div style="margin-top:15px;padding:13px 14px;border:1px solid #dbeafe;border-radius:9px;background:#f8fbff">
                    <div style="font-size:13px;font-weight:700;color:#0b2a4a;margin-bottom:5px">Student opening email</div>
                    <?php if ($applicationNoticeAvailable): ?>
                    <p class="desc" style="margin:0 0 10px">
                        Sent individually to registered students. Successful deliveries are recorded and skipped on retry.
                        Previously delivered: <strong id="applicationNoticeSentCount"><?= $appNoticeSentCount ?></strong> of <?= $totalStudents ?> students.
                    </p>
                    <button type="button" class="btn btn-blue btn-sm" id="applicationNoticeBtn" data-signoff-action
                            onclick="startApplicationOpeningNotice(false)">
                        <i data-lucide="send"></i> Send or retry opening email
                    </button>
                    <?php else: ?>
                    <p class="desc" style="margin:0 0 10px;color:#9a3412">
                        Email notices are unavailable. <?= htmlspecialchars($applicationNoticeUnavailableMessage, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                    </p>
                    <button type="button" class="btn btn-disabled btn-sm" disabled>
                        <i data-lucide="mail-x"></i> Email service unavailable
                    </button>
                    <?php endif; ?>
                    <div id="applicationNoticeResult" role="status" aria-live="polite"
                         style="display:none;margin-top:10px;padding:10px 12px;border-radius:7px;font-size:12px;line-height:1.5"></div>
                </div>
                <?php endif; ?>
            </div>

            <div class="session-step">
                <h3><i data-lucide="calendar-clock" style="color:#2563eb"></i> Automatic Schedule</h3>
                <p class="desc">Set exact open and close date/times. The system will open and lock the application window automatically at those times.</p>
                <details class="schedule-panel" style="border-top:none;padding-top:0;margin-top:0">
                    <summary><i data-lucide="clock"></i> Set Application Window Schedule</summary>
                    <form method="post" class="schedule-form" style="margin-top:10px">
                        <input type="hidden" name="action" value="save_app_schedule">
                        <div class="form-group">
                            <label>Window Opens (auto-open)</label>
                            <input type="datetime-local" name="app_open_start"
                                value="<?= dtLocal($election['app_open_start'] ?? null) ?>">
                            <div class="schedule-hint">E.g., Monday 08:00 — leave blank for manual open</div>
                        </div>
                        <div class="form-group">
                            <label>Window Closes (auto-lock)</label>
                            <input type="datetime-local" name="app_open_end"
                                value="<?= dtLocal($election['app_open_end'] ?? null) ?>">
                            <div class="schedule-hint">E.g., Friday 20:00 — leave blank for manual close</div>
                        </div>
                        <div style="grid-column:1/-1;display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                            <button type="submit" class="btn btn-blue btn-sm"><i data-lucide="save"></i> Save Schedule</button>
                            <?php if ($election['app_open_end'] && $appOpen): ?>
                            <span class="countdown-badge live"><i data-lucide="timer" style="width:11px;height:11px"></i> <span id="appCountTxt">—</span> until applications close</span>
                            <?php elseif (!empty($election['app_open_start']) && !$appOpen): ?>
                            <span class="countdown-badge"><i data-lucide="timer" style="width:11px;height:11px"></i> <span id="appOpenCountTxt">—</span> until applications open</span>
                            <?php endif; ?>
                        </div>
                    </form>
                </details>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($electionId): ?>
    <section class="section-card" id="applicant-packets" style="border-left:4px solid #7c3aed">
        <h2><i data-lucide="file-signature"></i> Applicant PDFs for Registrar</h2>
        <p>After applications have been opened and closed, review and sign two separate PDFs: one for SGC (the existing Big Six positions) and one for department delegates. Each includes every applicant, their photo, name, school, department, position, and submitted agenda or manifesto, regardless of approval status.</p>
        <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;padding:11px 13px;margin:12px 0 16px;color:#475569;font-size:12px;line-height:1.6">
            The Chief Electoral Registrar approval is recorded with the existing admin signature and integrity log. The Academic Registrar has a signature and date/stamp space on the final page for signing the downloaded/printed PDF. The app's typed signature records an acknowledgement; it does not independently verify identity or create a cryptographic PDF signature.
        </div>
        <?php adminActivitySignoff('applicant-pdfs', 'applicant PDF'); ?>
        <?php
            $packetWindowClosed = $election
                && (int)($election['applications_open'] ?? 1) === 0
                && (int)($election['applications_ever_opened'] ?? 0) === 1;
            $packetLabels = [
                'sgc' => ['title' => 'SGC candidates', 'icon' => 'star'],
                'delegates' => ['title' => 'Department delegate candidates', 'icon' => 'users'],
            ];
        ?>
        <?php if (!$packetWindowClosed): ?>
        <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:12px;color:#854d0e;font-size:12px">
            These PDFs will be available after the application period has opened and is closed. Current status: <?= $appOpen ? 'applications are open' : 'the application period has not yet been opened' ?>.
        </div>
        <?php else: ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(270px,1fr));gap:14px">
            <?php foreach ($packetLabels as $packetType => $packetLabel):
                $packetState = $packetStates[$packetType];
                $latestPacket = $packetState['latest'];
            ?>
            <article style="border:1px solid #dbe3ec;border-radius:10px;padding:15px;background:#fff">
                <h3 style="display:flex;align-items:center;gap:8px;color:#0b2a4a;font-size:15px;margin:0 0 8px">
                    <i data-lucide="<?= $packetLabel['icon'] ?>" style="width:17px;height:17px;color:#7c3aed"></i>
                    <?= htmlspecialchars($packetLabel['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                </h3>
                <p style="font-size:12px;color:#64748b;margin:0 0 11px">
                    <?= (int)$packetState['count'] ?> applicant<?= (int)$packetState['count'] === 1 ? '' : 's' ?> · <?= $packetState['is_current'] ? 'signed version is current' : ($latestPacket ? 'applicant list changed since the previous signature' : 'not yet signed') ?>
                </p>
                <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                    <a class="btn btn-outline btn-sm"
                       href="applicant-packet.php?preview=<?= rawurlencode($packetType) ?>&amp;election_id=<?= $electionId ?>"
                       target="_blank" rel="noopener">
                        <i data-lucide="eye"></i> Review draft PDF
                    </a>
                    <?php if ($packetState['is_current'] && $latestPacket): ?>
                    <a class="btn btn-blue btn-sm"
                       href="applicant-packet.php?id=<?= (int)$latestPacket['packet_id'] ?>">
                        <i data-lucide="download"></i> Download signed PDF
                    </a>
                    <?php endif; ?>
                </div>
                <?php if ($latestPacket): ?>
                <div style="font-size:11px;color:#64748b;margin-top:9px">
                    Latest signature: <?= htmlspecialchars($latestPacket['signer_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                    · <?= htmlspecialchars($latestPacket['signed_at'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> UTC
                    · Version <?= (int)$latestPacket['version_number'] ?>
                    <?php if (!$packetState['is_current']): ?>
                    <br><a href="applicant-packet.php?id=<?= (int)$latestPacket['packet_id'] ?>">Download previous signed version</a>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if (!$packetState['is_current']): ?>
                <form method="post" style="margin-top:13px;padding-top:12px;border-top:1px solid #eef2f6"
                      onsubmit="return confirm('Sign and save this applicant list as the Chief Electoral Registrar? Review the draft first.')">
                    <input type="hidden" name="action" value="sign_applicant_packet">
                    <input type="hidden" name="packet_type" value="<?= htmlspecialchars($packetType, ENT_QUOTES) ?>">
                    <label style="display:flex;align-items:flex-start;gap:8px;font-size:11px;line-height:1.5;color:#334155;margin-bottom:10px">
                        <input type="checkbox" name="packet_review_confirmed" value="1" required style="margin-top:2px">
                        I reviewed the full draft and approve this applicant list as Chief Electoral Registrar.
                    </label>
                    <button type="submit" class="btn btn-blue btn-sm">
                        <i data-lucide="pen-line"></i> Sign &amp; prepare final PDF
                    </button>
                </form>
                <?php endif; ?>
            </article>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <!-- VOTE SESSION CONTROL                                                  -->
    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <?php if ($electionId): ?>
    <div class="section-card" id="vote-session-control">
        <h2><i data-lucide="settings"></i> Vote Session Control</h2>
        <p>Open, close, and schedule each voting session. You can set automatic open/close times or control them manually.</p>
        <?php adminActivitySignoff('vote-sessions', 'vote session'); ?>

        <!-- Current status banner -->
        <div style="background:<?= $sLabel['color'] ?>18;border:2px solid <?= $sLabel['color'] ?>40;border-radius:10px;padding:14px 18px;margin-bottom:18px;display:flex;align-items:center;gap:12px">
            <i data-lucide="<?= $sLabel['icon'] ?>" style="width:22px;height:22px;color:<?= $sLabel['color'] ?>;flex-shrink:0"></i>
            <div>
                <div style="font-size:14px;font-weight:700;color:<?= $sLabel['color'] ?>">Status: <?= $sLabel['label'] ?></div>
                <div style="font-size:12px;color:<?= $sLabel['color'] ?>;opacity:.8">
                    <?php if ($voteSession === 'session1'): ?>
                        Opened <?= $election['session1_opened_at'] ?? '' ?> &nbsp;·&nbsp; <?= $session1Voters ?> votes cast
                        <?php if ($s1EndTs): ?> &nbsp;·&nbsp; <span id="cdS1">Computing…</span><?php endif; ?>
                    <?php elseif ($voteSession === 'session2'): ?>
                        Opened <?= $election['session2_opened_at'] ?? '' ?> &nbsp;·&nbsp; <?= $session2Voters ?> delegates voted
                        <?php if ($s2EndTs): ?> &nbsp;·&nbsp; <span id="cdS2">Computing…</span><?php endif; ?>
                    <?php elseif ($voteSession === 'session1_closed'): ?>
                        Closed <?= $election['session1_closed_at'] ?? '' ?> &nbsp;·&nbsp; <?= $winnersCount ?> winning delegates
                    <?php elseif ($voteSession === 'session2_closed'): ?>
                        Completed <?= $election['session2_closed_at'] ?? '' ?> — Elections finalised.
                    <?php else: ?>
                        Awaiting first vote session to open.
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="session-grid">
            <!-- ── SESSION 1 ─────────────────────────────────────────────── -->
            <div class="session-step <?= $voteSession==='session1'?'step-active':($voteSession==='none'?'':'step-done') ?>">
                <h3><i data-lucide="vote" style="color:#16a34a"></i> Session 1 — Delegate Elections</h3>
                <p class="desc">All registered students vote for their department delegates. Winners are determined by top vote counts per department.</p>
                <div class="step-meta">
                    <?php if ($election['session1_opened_at']): ?>Opened: <span><?= $election['session1_opened_at'] ?></span><br><?php endif; ?>
                    <?php if ($election['session1_closed_at']): ?>Closed: <span><?= $election['session1_closed_at'] ?></span><br><?php endif; ?>
                    <?php if ($election['session1_start_time']): ?>Sched. open: <span><?= $election['session1_start_time'] ?></span><br><?php endif; ?>
                    <?php if ($election['session1_end_time']): ?>Sched. close: <span><?= $election['session1_end_time'] ?></span><br><?php endif; ?>
                    Voters: <span><?= $session1Voters ?></span>
                </div>
                <div class="btn-group">
                    <?php if ($voteSession === 'none' && !$electionConstitutionReady): ?>
                        <button class="btn btn-disabled" disabled title="Upload the current election year constitution first"><i data-lucide="book-open"></i> Constitution required before Session 1</button>
                    <?php elseif ($voteSession === 'none' && !$firstSemesterWindowOpen): ?>
                        <button class="btn btn-disabled" disabled title="The election calendar must be saved and the first semester must be active"><i data-lucide="calendar-clock"></i> Available during Semester 1</button>
                    <?php elseif ($voteSession === 'none'): ?>
                        <form method="post" onsubmit="return confirm('Open Vote Session 1 now? Students will immediately be able to vote.')">
                            <input type="hidden" name="action" value="open_session1">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($adminCsrfToken, ENT_QUOTES) ?>">
                            <button class="btn btn-open"><i data-lucide="play-circle"></i> Open Session 1</button>
                        </form>
                    <?php elseif ($voteSession === 'session1'): ?>
                        <form method="post" onsubmit="return confirm('Close Session 1 now? This computes winning delegates and cannot be undone.')">
                            <input type="hidden" name="action" value="close_session1">
                            <button class="btn btn-close"><i data-lucide="stop-circle"></i> Close &amp; Compute Winners</button>
                        </form>
                    <?php else: ?>
                        <button class="btn btn-disabled" disabled><i data-lucide="check-circle"></i> Session 1 <?= in_array($voteSession,['session1_closed','session2','session2_closed'])?'Closed':'Pending' ?></button>
                    <?php endif; ?>
                </div>
                <div style="margin-top:12px;padding-top:11px;border-top:1px solid #e5e7eb;font-size:12px;color:#475569">
                    <strong>Session 1 public results:</strong>
                    <?php if ($session1ResultsPublished): ?>
                        Announced <?= htmlspecialchars($election['session1_results_published_at'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.
                    <?php elseif (in_array($voteSession, ['session1_closed', 'session2', 'session2_closed'], true)): ?>
                        Private — students and the public cannot view results yet.
                        <form method="post" style="margin-top:8px" onsubmit="return confirm('Announce Session 1 winners and results to students and the public now?')">
                            <input type="hidden" name="action" value="publish_session1_results">
                            <button class="btn btn-open"><i data-lucide="megaphone"></i> Announce Session 1 Results</button>
                        </form>
                    <?php else: ?>
                        Available after Session 1 closes.
                    <?php endif; ?>
                </div>

                <!-- Schedule sub-panel -->
                <?php if (in_array($voteSession, ['none','session1'])): ?>
                <details class="schedule-panel">
                    <summary><i data-lucide="clock"></i> Set Auto-Schedule for Session 1</summary>
                    <form method="post" class="schedule-form" style="margin-top:10px">
                        <input type="hidden" name="action" value="save_session1_schedule">
                        <div class="form-group">
                            <label>Auto-Open Time</label>
                            <input type="datetime-local" name="session1_start"
                                value="<?= dtLocal($election['session1_start_time'] ?? null) ?>">
                            <div class="schedule-hint">Leave blank for manual open</div>
                        </div>
                        <div class="form-group">
                            <label>Auto-Close Time</label>
                            <input type="datetime-local" name="session1_end"
                                value="<?= dtLocal($election['session1_end_time'] ?? null) ?>">
                            <div class="schedule-hint">Leave blank for manual close</div>
                        </div>
                        <div style="grid-column:1/-1">
                            <button type="submit" class="btn btn-blue btn-sm"><i data-lucide="save"></i> Save Schedule</button>
                            <?php if ($election['session1_end_time']): ?>
                            <span class="countdown-badge live" id="s1CountBadge"><i data-lucide="timer" style="width:11px;height:11px"></i> <span id="s1CountTxt">—</span></span>
                            <?php endif; ?>
                        </div>
                    </form>
                </details>
                <?php endif; ?>
            </div>

            <!-- ── SESSION 2 ─────────────────────────────────────────────── -->
            <div class="session-step <?= $voteSession==='session2'?'step-live2':($voteSession==='session2_closed'?'step-complete':'') ?>">
                <h3><i data-lucide="star" style="color:#2563eb"></i> Session 2 — Big Six Elections</h3>
                <p class="desc">Winning delegates and approved Big Six candidates vote for the six student council positions. Only eligible persons can participate.</p>
                <div class="step-meta">
                    Winning delegates: <span><?= $winnersCount ?></span><br>
                    <?php if ($election['session2_opened_at']): ?>Opened: <span><?= $election['session2_opened_at'] ?></span><br><?php endif; ?>
                    <?php if ($election['session2_closed_at']): ?>Closed: <span><?= $election['session2_closed_at'] ?></span><br><?php endif; ?>
                    <?php if ($election['session2_start_time']): ?>Sched. open: <span><?= $election['session2_start_time'] ?></span><br><?php endif; ?>
                    <?php if ($election['session2_end_time']): ?>Sched. close: <span><?= $election['session2_end_time'] ?></span><br><?php endif; ?>
                    Voters: <span><?= $session2Voters ?></span>
                </div>
                <div class="btn-group">
                    <?php if ($voteSession === 'session1_closed' && !$electionConstitutionReady): ?>
                        <button class="btn btn-disabled" disabled title="Upload the current election year constitution first"><i data-lucide="book-open"></i> Constitution required before Session 2</button>
                    <?php elseif ($voteSession === 'session1_closed' && !$session1ResultsPublished): ?>
                        <button class="btn btn-disabled" disabled title="Announce Session 1 results before Session 2 opens"><i data-lucide="lock"></i> Announce Session 1 Results First</button>
                    <?php elseif ($voteSession === 'session1_closed' && !$firstSemesterWindowOpen): ?>
                        <button class="btn btn-disabled" disabled title="Session 2 must take place during Semester 1"><i data-lucide="calendar-clock"></i> Available during Semester 1</button>
                    <?php elseif ($voteSession === 'session1_closed'): ?>
                        <form method="post" onsubmit="return confirm('Open Vote Session 2? Winning delegates will be able to vote for the Big Six.')">
                            <input type="hidden" name="action" value="open_session2">
                            <button class="btn btn-open"><i data-lucide="play-circle"></i> Open Session 2</button>
                        </form>
                    <?php elseif ($voteSession === 'session2'): ?>
                        <form method="post" onsubmit="return confirm('Close Session 2? This will finalise all results. This cannot be undone.')">
                            <input type="hidden" name="action" value="close_session2">
                            <button class="btn btn-close"><i data-lucide="stop-circle"></i> Close &amp; Finalise Results</button>
                        </form>
                    <?php elseif ($voteSession === 'session2_closed'): ?>
                        <button class="btn btn-disabled" disabled><i data-lucide="award"></i> Elections Complete</button>
                    <?php else: ?>
                        <button class="btn btn-disabled" disabled><i data-lucide="lock"></i> Available after Session 1 closes</button>
                    <?php endif; ?>
                </div>
                <div style="margin-top:12px;padding-top:11px;border-top:1px solid #e5e7eb;font-size:12px;color:#475569">
                    <strong>Session 2 public results:</strong>
                    <?php if ($session2ResultsPublished): ?>
                        Announced <?= htmlspecialchars($election['session2_results_published_at'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.
                    <?php elseif ($voteSession === 'session2_closed' && $session1ResultsPublished): ?>
                        Private — students and the public cannot view results yet.
                        <form method="post" style="margin-top:8px" onsubmit="return confirm('Announce the Session 2 results to students and the public now?')">
                            <input type="hidden" name="action" value="publish_session2_results">
                            <button class="btn btn-open"><i data-lucide="megaphone"></i> Announce Session 2 Results</button>
                        </form>
                    <?php else: ?>
                        Available after Session 2 closes and Session 1 results have been announced.
                    <?php endif; ?>
                </div>

                <!-- Schedule sub-panel -->
                <?php if (in_array($voteSession, ['session1_closed','session2'])): ?>
                <details class="schedule-panel">
                    <summary><i data-lucide="clock"></i> Set Auto-Schedule for Session 2</summary>
                    <form method="post" class="schedule-form" style="margin-top:10px">
                        <input type="hidden" name="action" value="save_session2_schedule">
                        <div class="form-group">
                            <label>Auto-Open Time</label>
                            <input type="datetime-local" name="session2_start"
                                value="<?= dtLocal($election['session2_start_time'] ?? null) ?>">
                            <div class="schedule-hint">Leave blank for manual open</div>
                        </div>
                        <div class="form-group">
                            <label>Auto-Close Time</label>
                            <input type="datetime-local" name="session2_end"
                                value="<?= dtLocal($election['session2_end_time'] ?? null) ?>">
                            <div class="schedule-hint">Leave blank for manual close</div>
                        </div>
                        <div style="grid-column:1/-1">
                            <button type="submit" class="btn btn-blue btn-sm"><i data-lucide="save"></i> Save Schedule</button>
                            <?php if ($election['session2_end_time']): ?>
                            <span class="countdown-badge live" id="s2CountBadge"><i data-lucide="timer" style="width:11px;height:11px"></i> <span id="s2CountTxt">—</span></span>
                            <?php endif; ?>
                        </div>
                    </form>
                </details>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <!-- EMAIL NOTIFICATIONS TO DELEGATES                                      -->
    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <div class="section-card">
        <h2><i data-lucide="mail"></i> Email Notifications to Delegates</h2>
        <p>Send an email to all winning delegates informing them that Session 2 is open and they should log in to vote for the Big Six.</p>
        <?php adminActivitySignoff('emails', 'delegate email'); ?>
        <div class="notify-row">
            <?php if ($voteSession === 'session2'): ?>
            <form method="post" onsubmit="return confirm('Send email notifications to all '+<?= $uniqueWinningDelegateCount ?>+' winning delegates?')">
                <input type="hidden" name="action" value="notify_delegates">
                <button type="submit" class="btn btn-gold"><i data-lucide="send"></i> Notify <?= $uniqueWinningDelegateCount ?> Winning Delegate(s)</button>
            </form>
            <span style="font-size:12px;color:#6b7280">Emails will be sent once to each of <?= $uniqueWinningDelegateCount ?> winning students, even if a student wins in multiple department ballots.</span>
            <?php elseif ($voteSession === 'session2_closed'): ?>
            <span style="font-size:12px;color:#9ca3af">Session 2 is closed — notifications no longer needed.</span>
            <?php else: ?>
            <button class="btn btn-disabled" disabled><i data-lucide="send"></i> Notify Delegates</button>
            <span style="font-size:12px;color:#9ca3af">Available once Session 2 is open and winning delegates are confirmed.</span>
            <?php endif; ?>
        </div>
        <?php if (!empty($notifHistory)): ?>
        <div class="notify-history" style="margin-top:12px">
            <strong>Notification history:</strong>
            <?php foreach ($notifHistory as $n): ?>
            <span><?= htmlspecialchars($n['type'] === 'application_open' ? 'Application opening email' : $n['type']) ?> — <?= (int)$n['sent_to'] ?> sent on <?= date('M j, H:i', strtotime($n['sent_at'])) ?></span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <!-- NOTIFY ALL WINNERS — CERTIFICATE + QR CODE EMAIL                     -->
    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <?php
    // Count ALL winners (Delegates + Big Six)
    $allWinnersCount = 0;
    if ($electionId) {
        $awStmt = $db->prepare("SELECT
            (SELECT COUNT(*) FROM candidates c JOIN positions p ON c.position_id=p.position_id
             WHERE p.election_id=? AND p.position_type='Big Six' AND c.is_winner=1)
            +
            (SELECT COUNT(*) FROM candidate_ballot_positions ballot_candidate
             JOIN positions p ON p.position_id=ballot_candidate.position_id
             WHERE p.election_id=? AND p.position_type='Delegate' AND ballot_candidate.is_winner=1)");
        $awStmt->execute([$electionId, $electionId]);
        $allWinnersCount = (int)$awStmt->fetchColumn();
    }
    // Last winner notification
    $lastWinnerNotif = null;
    if ($electionId) {
        $lwStmt = $db->prepare("SELECT * FROM notification_logs WHERE election_id=? AND type='winner_certificates' ORDER BY sent_at DESC LIMIT 1");
        $lwStmt->execute([$electionId]);
        $lastWinnerNotif = $lwStmt->fetch();
    }
    ?>
    <div class="section-card" style="border-left:4px solid #f4b400">
        <h2><i data-lucide="award"></i> Notify All Winners — Certificate &amp; QR Code Email</h2>
        <p>Send a personalised congratulations email to <strong>every elected winner</strong> (Delegates and Big Six) with their official certificate link and unique QR code containing all their details.</p>
        <?php adminActivitySignoff('notify-winners', 'winner certificate email'); ?>

        <div style="background:linear-gradient(135deg,#fefce8,#fef9c3);border:1px solid #fde68a;border-radius:10px;padding:16px 18px;margin:16px 0;display:flex;align-items:flex-start;gap:12px">
            <span style="font-size:22px;flex-shrink:0">📧</span>
            <div style="font-size:13px;color:#713f12;line-height:1.7">
                Each winner receives an email with:
                <strong>their name, admission, school, department, position, year, gender, nationality</strong>,
                their personalised <strong>QR code image</strong> (unique to them), and a direct link to their certificate.
                The PDF download link only works when the winner logs in.
            </div>
        </div>

        <div class="notify-row" style="align-items:center;gap:14px">
            <?php if (!$session2ResultsPublished): ?>
            <button class="btn btn-disabled" disabled><i data-lucide="lock"></i> Winner Emails Locked</button>
            <span style="font-size:12px;color:#9ca3af">Available after both sessions' results have been announced publicly.</span>
            <?php elseif ($allWinnersCount > 0): ?>
            <button class="btn btn-gold" id="notifyWinnersBtn" data-signoff-action
                    onclick="sendWinnerNotifications(<?= $electionId ?>, <?= $allWinnersCount ?>)">
                <i data-lucide="send"></i> Notify <?= $allWinnersCount ?> Winner(s) — Send Certificates
            </button>
            <span style="font-size:12px;color:#6b7280">Sends personalised certificate emails to all <?= $allWinnersCount ?> elected winners.</span>
            <?php else: ?>
            <button class="btn btn-disabled" disabled><i data-lucide="send"></i> Notify Winners</button>
            <span style="font-size:12px;color:#9ca3af">No elected winners are available to notify.</span>
            <?php endif; ?>
        </div>

        <!-- Live feedback -->
        <div id="notifyWinnersResult" style="display:none;margin-top:14px;padding:14px 16px;border-radius:8px;font-size:13px"></div>

        <?php if ($lastWinnerNotif): ?>
        <div style="margin-top:12px;font-size:12px;color:#9ca3af">
            <i data-lucide="clock" style="width:12px;height:12px;vertical-align:middle"></i>
            Last winner notification sent on
            <strong><?= date('j M Y, g:i A', strtotime($lastWinnerNotif['sent_at'])) ?></strong>
            — <?= $lastWinnerNotif['sent_to'] ?> email(s) delivered.
        </div>
        <?php endif; ?>
    </div>

    <!-- Stats -->
    <div class="stats-grid">
        <div class="stat-card sc-blue"><div class="n"><?= $totalStudents ?></div><div class="l">Total Students</div></div>
        <div class="stat-card sc-pending"><div class="n"><?= $pending ?></div><div class="l">Pending Review</div></div>
        <div class="stat-card sc-approved"><div class="n"><?= $approved ?></div><div class="l">Approved</div></div>
        <div class="stat-card sc-rejected"><div class="n"><?= $rejected ?></div><div class="l">Rejected</div></div>
        <div class="stat-card sc-purple"><div class="n"><?= $winnersCount ?></div><div class="l">Winning Delegates</div></div>
        <div class="stat-card sc-cyan"><div class="n"><?= $session1Voters ?></div><div class="l">Session 1 Voters</div></div>
        <div class="stat-card sc-green"><div class="n"><?= $session2Voters ?></div><div class="l">Session 2 Voters</div></div>
        <div class="stat-card" style="border-left:3px solid #dc2626"><div class="n"><?= $totalSpoilt ?></div><div class="l">Spoilt / Blank Votes</div></div>
    </div>

    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <!-- SPOILT VOTE SUMMARY                                                   -->
    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <div class="section-card">
        <h2><i data-lucide="alert-triangle"></i> Spoilt &amp; Blank Vote Summary</h2>
        <p>Breakdown of valid, blank (no selection), and partial (incomplete) ballots cast during Session 1 — by department.</p>

        <?php if (empty($spoiltByDept)): ?>
        <div class="empty" style="padding:30px 0"><i data-lucide="inbox"></i><p>No vote submission records yet. Data appears here once Session 1 voting begins.</p></div>
        <?php else: ?>
        <div style="overflow-x:auto;margin-top:14px">
            <table style="width:100%;border-collapse:collapse;font-size:12px">
                <thead>
                    <tr style="background:#f8fafc;border-bottom:2px solid #e5e7eb">
                        <th style="text-align:left;padding:10px 12px;font-weight:700;color:#374151">School / Department</th>
                        <th style="text-align:center;padding:10px 12px;font-weight:700;color:#059669">✅ Valid</th>
                        <th style="text-align:center;padding:10px 12px;font-weight:700;color:#dc2626">⬜ Blank</th>
                        <th style="text-align:center;padding:10px 12px;font-weight:700;color:#d97706">⚠️ Partial</th>
                        <th style="text-align:center;padding:10px 12px;font-weight:700;color:#6b7280">Total</th>
                        <th style="text-align:center;padding:10px 12px;font-weight:700;color:#6b7280">Spoilt %</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($spoiltByDept as $row):
                    $spoiltCount = (int)$row['blank_count'] + (int)$row['partial_count'];
                    $total = (int)$row['total_submissions'];
                    $pct = $total > 0 ? round(($spoiltCount / $total) * 100, 1) : 0;
                ?>
                <tr style="border-bottom:1px solid #f3f4f6">
                    <td style="padding:9px 12px;color:#0b2a4a;font-weight:500">
                        <span style="color:#6b7280;font-size:11px"><?= htmlspecialchars($row['school_name']) ?></span><br>
                        <?= htmlspecialchars($row['dept_name']) ?>
                    </td>
                    <td style="text-align:center;padding:9px 12px;color:#059669;font-weight:700"><?= $row['valid_count'] ?></td>
                    <td style="text-align:center;padding:9px 12px;color:#dc2626;font-weight:700"><?= $row['blank_count'] ?></td>
                    <td style="text-align:center;padding:9px 12px;color:#d97706;font-weight:700"><?= $row['partial_count'] ?></td>
                    <td style="text-align:center;padding:9px 12px;color:#374151;font-weight:600"><?= $total ?></td>
                    <td style="text-align:center;padding:9px 12px">
                        <span style="background:<?= $pct > 20 ? '#fee2e2' : ($pct > 5 ? '#fef3c7' : '#d1fae5') ?>;color:<?= $pct > 20 ? '#991b1b' : ($pct > 5 ? '#92400e' : '#065f46') ?>;padding:2px 8px;border-radius:12px;font-weight:700;font-size:11px"><?= $pct ?>%</span>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr style="background:#f0f7ff;border-top:2px solid #bfdbfe">
                        <td style="padding:10px 12px;font-weight:700;color:#0b2a4a">TOTALS</td>
                        <td style="text-align:center;padding:10px 12px;font-weight:800;color:#059669"><?= $totalValid ?></td>
                        <td style="text-align:center;padding:10px 12px;font-weight:800;color:#dc2626"><?= $totalBlank ?></td>
                        <td style="text-align:center;padding:10px 12px;font-weight:800;color:#d97706"><?= $totalSpoilt - $totalBlank ?></td>
                        <td style="text-align:center;padding:10px 12px;font-weight:800;color:#374151"><?= $totalValid + $totalSpoilt ?></td>
                        <td style="text-align:center;padding:10px 12px;font-weight:800;color:#374151">
                            <?php $grandTotal = $totalValid + $totalSpoilt; ?>
                            <?= $grandTotal > 0 ? round(($totalSpoilt / $grandTotal) * 100, 1) : 0 ?>%
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <div style="margin-top:10px;font-size:11px;color:#9ca3af">
            <strong>Blank:</strong> No candidate was selected. &nbsp;|&nbsp;
            <strong>Partial:</strong> Ballot submitted with incomplete selection.
        </div>
        <?php endif; ?>
    </div>

    <?php endif; /* electionId */ ?>

    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <!-- NEW ELECTION YEAR RESET                                               -->
    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <div class="section-card" id="new-election-year">
        <h2><i data-lucide="refresh-ccw"></i> New Election Year</h2>
        <p>Start a fresh election cycle. Its year label is generated from the current Africa/Nairobi calendar year (for example, 2026/2027, then 2027/2028). The Chief Registrar must start the cycle; it does not reset automatically at year rollover because previous election participation and signed activity records are cleared, and every student must report to school again before voting.</p>
        <?php adminActivitySignoff('new-election-year', 'new election year'); ?>
        <div class="reset-danger-box">
            <h3><i data-lucide="alert-triangle"></i> Irreversible Action — Read Before Proceeding</h3>
            <p>Clicking the button below permanently clears the prior cycle's participation and operational history and starts a brand new election. This is intended to be done <strong>once per year</strong> when a new election cycle begins.</p>
            <ul class="reset-list">
                <li>All cast votes will be permanently deleted</li>
                <li>Vote submissions, voter activity logs, notification logs, and application-reopening records will be cleared</li>
                <li>All candidate applications will be removed</li>
                <li>Previous signed admin activity records will be cleared; the signed reset action will be recorded as the first action in the new cycle</li>
                <li>Every student will be set to Inactive and unregistered until they report to school again</li>
                <li>The new election starts in the pre-application state and remains closed until its constitution is published</li>
                <li>Student accounts, academic results, fee records, active suspensions, and constitution files remain intact</li>
                <li>Previous election-year metadata remains available; the old ballots and applications do not</li>
                <li>New ballot positions will be automatically created</li>
            </ul>
            <form method="post" onsubmit="return confirm('This permanently clears prior votes, applications, student report status, and admin activity history. Students must report again. Student, academic, fee, suspension, and constitution records remain. Continue?')">
                <input type="hidden" name="action" value="new_election_year">
                <div class="reset-confirm-input">
                    <input type="text" name="confirm_text" placeholder="Type: NEW ELECTION" autocomplete="off">
                    <button type="submit" class="btn btn-danger"><i data-lucide="trash-2"></i> Reset &amp; Start New Year</button>
                </div>
                <div style="font-size:11px;color:#9ca3af;margin-top:8px">You must type <strong>NEW ELECTION</strong> (exact, all caps), tick the confirmation box and type your signature in this section, and click the button.</div>
            </form>
        </div>
    </div>

    <?php if ($electionId): ?>
    <hr class="section-divider">

    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <!-- CANDIDATE MANAGEMENT                                                  -->
    <!-- ══════════════════════════════════════════════════════════════════════ -->
    <div class="section-card" id="candidate-management" style="border-left:4px solid #7c3aed">
        <h2><i data-lucide="user-check"></i> Applicant Review</h2>
        <p>The system checks eligibility and approves each applicant automatically. The Chief Registrar reviews each approved applicant before voting starts. Confirm the applicant, or reject with a valid reason. <strong><?= $awaitingRegistrar ?></strong> approved applicant(s) are awaiting the Registrar's check.</p>
        <?php adminActivitySignoff('applicant-review', 'applicant review'); ?>

        <div class="auto-info"><i data-lucide="info"></i>
            <div>
                <strong>System approval:</strong> Candidate eligibility is checked automatically when applications are submitted. The Chief Registrar can confirm an approved applicant or reject the applicant with a required reason before voting starts. If no rejection is made, the election continues normally.
                These are programmed eligibility rules, not machine learning. The student records do not currently contain every constitutional fact (including remaining units, geographical region, prior warnings or convictions, and previous committee service), so those checks are not yet automatically verifiable.
            </div>
        </div>

    <div class="tabs">
        <button class="tab-btn active" onclick="switchTab('bigsix',this)"><i data-lucide="star"></i> Big Six (<?= array_sum(array_map('count',$bigSixGroups)) ?>)</button>
        <button class="tab-btn" onclick="switchTab('delegates',this)"><i data-lucide="users"></i> Delegates (<?= count($allCandidates) - array_sum(array_map('count',$bigSixGroups)) ?>)</button>
    </div>

    <!-- BIG SIX -->
    <div id="tab-bigsix" class="tab-panel active">
        <?php if (empty($bigSixGroups)): ?>
        <div class="empty"><i data-lucide="inbox"></i><p>No Big Six applications yet.</p></div>
        <?php else: ?>
        <?php foreach ($bigSixGroups as $posName => $cands): ?>
        <div class="group-section">
            <div class="group-hdr group-hdr-bigsix" onclick="toggleGroup(this)">
                <span><?= htmlspecialchars($posName) ?></span>
                <span class="group-count"><?= count($cands) ?> applicant(s)</span>
            </div>
            <div class="group-body open">
                <?php foreach ($cands as $c):
                    $ini = strtoupper(substr(explode(' ',$c['full_name'])[0],0,1).substr(explode(' ',$c['full_name'],2)[1]??'',0,1));
                ?>
                <div class="cand-item">
                    <?php if ($c['passport_photo'] && file_exists($c['passport_photo'])): ?>
                        <img src="<?= htmlspecialchars($c['passport_photo']) ?>" class="cand-photo" alt="">
                    <?php else: ?>
                        <div class="cand-avatar"><?= htmlspecialchars($ini) ?></div>
                    <?php endif; ?>
                    <div class="cand-info">
                        <div class="cand-name">
                            <?= htmlspecialchars($c['full_name']) ?>
                            <span class="badge badge-<?= strtolower($c['application_status']) ?>"><?= $c['application_status'] ?></span>
                            <?php if ($c['is_winner']): ?><span class="winner-badge">Winner</span><?php endif; ?>
                        </div>
                        <div class="cand-meta">
                            <?= htmlspecialchars($c['admission_number']) ?> · Yr <?= $c['year_of_study'] ?> · Average <?= $c['cumulative_average'] !== null ? number_format((float)$c['cumulative_average'], 2).'%' : 'N/A' ?><?= $c['average_grade'] ? ' ('.htmlspecialchars($c['average_grade']).')' : '' ?><?= !empty($c['uses_letter_midpoints']) ? ' · estimated midpoint(s)' : '' ?><?= !empty($c['uses_synthetic_demo']) ? ' · synthetic demo marks' : '' ?> · <?= $c['gender'] ?> · Tribe: <?= htmlspecialchars($c['tribe']) ?>
                            &nbsp;|&nbsp; Applied: <?= date('M j, Y', strtotime($c['applied_at'])) ?>
                        </div>
                        <?php if ($c['vice_chair_name']): ?>
                        <div class="cand-vc"><i data-lucide="users"></i> Vice Chair: <strong><?= htmlspecialchars($c['vice_chair_name']) ?></strong> (<?= htmlspecialchars($c['vice_chair_admission']) ?>)</div>
                        <?php endif; ?>
                        <?php if ($c['campaign_statement']): ?>
                        <div class="cand-stmt">"<?= htmlspecialchars(substr($c['campaign_statement'],0,200)) ?><?= strlen($c['campaign_statement'])>200?'…':'' ?>"</div>
                        <?php endif; ?>
                        <?php adminCandidateReviewPanel($c, $voteSession === 'none'); ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <!-- DELEGATES -->
    <div id="tab-delegates" class="tab-panel">
        <?php if (empty($delegateGroups)): ?>
        <div class="empty"><i data-lucide="inbox"></i><p>No delegate applications yet.</p></div>
        <?php else: ?>
        <?php foreach ($delegateGroups as $grpName => $cands): ?>
        <div class="group-section">
            <div class="group-hdr group-hdr-delegate" onclick="toggleGroup(this)">
                <span><?= htmlspecialchars($grpName) ?></span>
                <span class="group-count"><?= count($cands) ?> applicant(s)</span>
            </div>
            <div class="group-body">
                <?php foreach ($cands as $c):
                    $ini = strtoupper(substr(explode(' ',$c['full_name'])[0],0,1).substr(explode(' ',$c['full_name'],2)[1]??'',0,1));
                ?>
                <div class="cand-item">
                    <?php if ($c['passport_photo'] && file_exists($c['passport_photo'])): ?>
                        <img src="<?= htmlspecialchars($c['passport_photo']) ?>" class="cand-photo" alt="">
                    <?php else: ?>
                        <div class="cand-avatar"><?= htmlspecialchars($ini) ?></div>
                    <?php endif; ?>
                    <div class="cand-info">
                        <div class="cand-name">
                            <?= htmlspecialchars($c['full_name']) ?>
                            <span class="badge badge-<?= strtolower($c['application_status']) ?>"><?= $c['application_status'] ?></span>
                            <?php if ($c['is_winner']): ?><span class="winner-badge">Winning Delegate<?= !empty($c['winning_departments']) ? ' · '.htmlspecialchars($c['winning_departments']) : '' ?></span><?php endif; ?>
                        </div>
                        <div class="cand-meta">
                            <?= htmlspecialchars($c['admission_number']) ?> · <?= htmlspecialchars($c['school_name']) ?> · Yr <?= $c['year_of_study'] ?> · Average <?= $c['cumulative_average'] !== null ? number_format((float)$c['cumulative_average'], 2).'%' : 'N/A' ?><?= $c['average_grade'] ? ' ('.htmlspecialchars($c['average_grade']).')' : '' ?><?= !empty($c['uses_letter_midpoints']) ? ' · estimated midpoint(s)' : '' ?><?= !empty($c['uses_synthetic_demo']) ? ' · synthetic demo marks' : '' ?> · <?= $c['gender'] ?>
                            &nbsp;|&nbsp; Applied: <?= date('M j, Y', strtotime($c['applied_at'])) ?>
                        </div>
                        <?php if ($c['campaign_statement']): ?>
                        <div class="cand-stmt">"<?= htmlspecialchars(substr($c['campaign_statement'],0,150)) ?><?= strlen($c['campaign_statement'])>150?'…':'' ?>"</div>
                        <?php endif; ?>
                        <?php adminCandidateReviewPanel($c, $voteSession === 'none'); ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    </div><!-- /candidate-management -->

    <?php endif; /* electionId */ ?>
</div>

<script>
lucide.createIcons();

const ADMIN_CSRF_TOKEN = <?= json_encode($adminCsrfToken, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

function addCalendarMonthsClampedIso(value, months) {
    if (!value) return '';
    const [year, month, day] = value.split('-').map(Number);
    const target = new Date(Date.UTC(year, month - 1 + months, 1));
    const lastDay = new Date(Date.UTC(target.getUTCFullYear(), target.getUTCMonth() + 1, 0)).getUTCDate();
    const targetDay = Math.min(day, lastDay);
    return `${target.getUTCFullYear()}-${String(target.getUTCMonth() + 1).padStart(2, '0')}-${String(targetDay).padStart(2, '0')}`;
}

function subtractOneDayIso(value) {
    if (!value) return '';
    const date = new Date(`${value}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() - 1);
    return date.toISOString().slice(0, 10);
}

function updateSemesterDatePreview() {
    const firstStart = document.getElementById('semesterStartDate');
    const firstEnd = document.getElementById('firstSemesterEndDate');
    const secondStart = document.getElementById('secondSemesterStartDate');
    const secondEnd = document.getElementById('secondSemesterEndDate');
    if (!firstStart || !firstEnd || !secondStart || !secondEnd) return;

    const calculatedSecondStart = addCalendarMonthsClampedIso(firstStart.value, 4);
    secondStart.value = calculatedSecondStart;
    firstEnd.value = subtractOneDayIso(calculatedSecondStart);
    secondEnd.value = subtractOneDayIso(addCalendarMonthsClampedIso(calculatedSecondStart, 4));
}

document.getElementById('semesterStartDate')?.addEventListener('input', updateSemesterDatePreview);
document.getElementById('semesterStartDate')?.addEventListener('change', updateSemesterDatePreview);
updateSemesterDatePreview();

function activitySignoffFor(element) {
    const card = element && element.closest ? element.closest('.section-card') : null;
    return (card && card.querySelector('.section-signoff')) || null;
}

function getAdminActivityPayload(anchorElement = null, useAutomaticContext = false) {
    const automatic = useAutomaticContext ? applicationNoticeConfig.autoActivity : null;
    if (automatic && automatic.confirmed === true && automatic.signature) {
        return { confirmed: '1', signature: automatic.signature };
    }
    const signoff = activitySignoffFor(anchorElement);
    const checkbox = signoff ? signoff.querySelector('.activity-confirm') : null;
    const signature = signoff ? signoff.querySelector('.activity-signature') : null;
    const signerName = signature ? signature.value.trim() : '';
    if (!checkbox || !checkbox.checked || signerName.length < 2 || signerName.length > 120) {
        alert('Tick the confirmation box in this activity section and type your signature name before you use its buttons.');
        if (checkbox && !checkbox.checked) checkbox.focus();
        else if (signature) signature.focus();
        return null;
    }
    return { confirmed: '1', signature: signerName };
}

// Each section stays locked until its own confirmation box is ticked.
function syncSectionLock(card) {
    const signoff = card.querySelector('.section-signoff');
    if (!signoff) return;
    const checkbox = signoff.querySelector('.activity-confirm');
    const ticked = !!(checkbox && checkbox.checked);
    signoff.dataset.ticked = ticked ? '1' : '0';
    card.querySelectorAll('button:not([type]), button[type="submit"], button[data-signoff-action]').forEach(btn => {
        if (btn.dataset.signoffBaseDisabled === undefined) {
            btn.dataset.signoffBaseDisabled = btn.disabled ? '1' : '0';
        }
        if (btn.dataset.signoffBaseDisabled === '1') return;
        btn.disabled = !ticked;
    });
}

document.querySelectorAll('.section-signoff').forEach(signoff => {
    const card = signoff.closest('.section-card');
    if (!card) return;
    signoff.querySelector('.activity-confirm')?.addEventListener('change', () => syncSectionLock(card));
    syncSectionLock(card);
});

document.querySelectorAll('form[method="post"], form[method="POST"]').forEach(form => {
    if ((form.getAttribute('action') || '').toLowerCase() === 'admin_logout.php') return;
    if (!form.querySelector('input[name="csrf_token"]')) {
        const csrf = document.createElement('input');
        csrf.type = 'hidden';
        csrf.name = 'csrf_token';
        csrf.value = ADMIN_CSRF_TOKEN;
        form.appendChild(csrf);
    }
    let confirmedField = form.querySelector('input[name="activity_confirmed"]');
    let signatureField = form.querySelector('input[name="activity_signature"]');
    if (!confirmedField) {
        confirmedField = document.createElement('input');
        confirmedField.type = 'hidden';
        confirmedField.name = 'activity_confirmed';
        form.appendChild(confirmedField);
    }
    if (!signatureField) {
        signatureField = document.createElement('input');
        signatureField.type = 'hidden';
        signatureField.name = 'activity_signature';
        form.appendChild(signatureField);
    }
    form.addEventListener('submit', event => {
        const activity = getAdminActivityPayload(form);
        if (!activity) {
            event.preventDefault();
            return;
        }
        confirmedField.value = activity.confirmed;
        signatureField.value = activity.signature;
    });
});

function switchTab(name, btn) {
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.getElementById('tab-' + name).classList.add('active');
    btn.classList.add('active');
    lucide.createIcons();
}
function toggleGroup(hdr) {
    const body = hdr.nextElementSibling;
    body.classList.toggle('open');
}
// ── Notify All Winners — AJAX ─────────────────────────────────────────────────
function sendWinnerNotifications(electionId, total) {
    if (!confirm(`Send personalised certificate emails to all ${total} winner(s)?\n\nEach winner will receive their unique QR code and certificate link. Continue?`)) return;
    const btn    = document.getElementById('notifyWinnersBtn');
    const activity = getAdminActivityPayload(btn);
    if (!activity) return;

    const result = document.getElementById('notifyWinnersResult');

    btn.disabled = true;
    btn.innerHTML = '<i data-lucide="loader" style="animation:spin 1s linear infinite"></i> Sending emails…';
    lucide.createIcons();
    result.style.display = 'none';

    const fd = new FormData();
    fd.append('election_id', electionId);
    fd.append('csrf_token', ADMIN_CSRF_TOKEN);
    fd.append('activity_confirmed', activity.confirmed);
    fd.append('activity_signature', activity.signature);

    fetch('notify-winners.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            btn.disabled = false;
            btn.innerHTML = '<i data-lucide="send"></i> Notify Winners — Send Certificates';
            lucide.createIcons();

            result.style.display = 'block';
            result.style.whiteSpace = 'pre-line';
            if (data.failed > 0) {
                const partial = data.sent > 0;
                result.style.background = partial ? '#fff7ed' : '#fee2e2';
                result.style.border     = partial ? '1px solid #f59e0b' : '1px solid #ef4444';
                result.style.color      = partial ? '#9a3412' : '#991b1b';
                const details = Array.isArray(data.errors) && data.errors.length
                    ? '\n' + data.errors.join('\n') +
                      (data.remainingErrors ? `\n…and ${data.remainingErrors} more error(s).` : '')
                    : '';
                result.textContent = `${data.message || 'Email delivery failed.'} Sent ${data.sent || 0} of ${data.total || total}; ${data.failed} failed.${details}`;
            } else if (data.success) {
                result.style.background = '#d1fae5';
                result.style.border     = '1px solid #10b981';
                result.style.color      = '#065f46';
                result.textContent = `Done! Certificate emails sent to ${data.sent} of ${data.total} winner(s).`;
            } else {
                result.style.background = '#fee2e2';
                result.style.border     = '1px solid #ef4444';
                result.style.color      = '#991b1b';
                result.textContent = `Error: ${data.message || 'Unknown error'}`;
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerHTML = '<i data-lucide="send"></i> Notify Winners — Send Certificates';
            lucide.createIcons();
            result.style.display    = 'block';
            result.style.background = '#fee2e2';
            result.style.border     = '1px solid #ef4444';
            result.style.color      = '#991b1b';
            result.textContent = `Network error: ${err.message}`;
        });
}

// ── Application opening email — resumable AJAX batches ───────────────────────
const applicationNoticeConfig = <?= json_encode([
    'electionId' => $electionId,
    'csrfToken' => $adminCsrfToken,
    'autoStart' => $shouldNotifyApplicationOpen,
    'autoActivity' => isset($_SESSION['admin_application_notice_activity'])
        && (int)($_SESSION['admin_application_notice_activity']['expires_at'] ?? 0) >= time()
        ? ['confirmed' => true, 'signature' => (string)($_SESSION['admin_application_notice_activity']['signature'] ?? '')]
        : null,
    'totalStudents' => $totalStudents,
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

async function startApplicationOpeningNotice(autoStart) {
    const button = document.getElementById('applicationNoticeBtn');
    const resultBox = document.getElementById('applicationNoticeResult');
    if (!button || !resultBox || button.dataset.running === 'true') return;
    if (!autoStart && !confirm(
        `Send the application-opening email to registered students who have not already received it? Successful deliveries will not be repeated.`
    )) return;
    const activity = getAdminActivityPayload(button, autoStart);
    if (!activity) return;

    button.dataset.running = 'true';
    button.disabled = true;
    button.innerHTML = '<i data-lucide="loader"></i> Sending email batches…';
    if (window.lucide) lucide.createIcons();
    resultBox.style.display = 'block';
    resultBox.style.background = '#eff6ff';
    resultBox.style.border = '1px solid #bfdbfe';
    resultBox.style.color = '#1e40af';

    let cursor = 0;
    let sent = 0;
    let failed = 0;
    let skipped = 0;
    let processed = 0;
    try {
        while (true) {
            const body = new FormData();
            body.append('election_id', applicationNoticeConfig.electionId);
            body.append('csrf_token', applicationNoticeConfig.csrfToken);
            body.append('activity_confirmed', activity.confirmed);
            body.append('activity_signature', activity.signature);
            body.append('cursor', cursor);
            const response = await fetch('notify-applications-open.php', { method: 'POST', body });
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Email batch could not be completed.');
            }

            sent += Number(data.sent || 0);
            failed += Number(data.failed || 0);
            skipped += Number(data.skipped || 0);
            processed += Number(data.processed || 0);
            resultBox.textContent = `Processed ${processed} of ${data.total_students || applicationNoticeConfig.totalStudents} registered students. ${sent} sent in this run, ${failed} failed, ${skipped} skipped (already sent or missing/invalid address).`;
            if (data.done) break;
            if (Number(data.cursor) <= cursor) {
                throw new Error('The email batch did not advance. Retry the announcement.');
            }
            cursor = Number(data.cursor);
        }

        const alreadySent = document.getElementById('applicationNoticeSentCount');
        if (alreadySent) alreadySent.textContent = Number(alreadySent.textContent || 0) + sent;
        resultBox.style.background = failed ? '#fff7ed' : '#d1fae5';
        resultBox.style.border = failed ? '1px solid #f59e0b' : '1px solid #10b981';
        resultBox.style.color = failed ? '#9a3412' : '#065f46';
        resultBox.textContent = failed
            ? `Finished this pass: ${sent} sent, ${failed} failed, ${skipped} skipped. Use retry to attempt the failed recipients again.`
            : `Finished: ${sent} new emails sent; ${skipped} skipped (already sent or missing/invalid address).`;
    } catch (error) {
        resultBox.style.background = '#fee2e2';
        resultBox.style.border = '1px solid #ef4444';
        resultBox.style.color = '#991b1b';
        resultBox.textContent = `${error.message || 'Email delivery stopped.'} Successful deliveries are saved; retry will continue without repeating them.`;
    } finally {
        button.dataset.running = 'false';
        button.disabled = false;
        button.innerHTML = '<i data-lucide="send"></i> Send or retry opening email';
        if (window.lucide) lucide.createIcons();
    }
}

if (applicationNoticeConfig.autoStart) {
    startApplicationOpeningNotice(true);
}

// ── Countdown timers ──────────────────────────────────────────────────────────
const S1_END    = <?= $s1EndTs ?>;
const S2_END    = <?= $s2EndTs ?>;
const S1_START  = <?= $s1StartTs ?>;
const S2_START  = <?= $s2StartTs ?>;
const APP_CLOSE = <?= $appCloseTs ?>;
const APP_OPEN  = <?= $appOpenTs ?>;

function formatCountdown(secs) {
    if (secs <= 0) return 'Time expired';
    const h = Math.floor(secs / 3600);
    const m = Math.floor((secs % 3600) / 60);
    const s = secs % 60;
    if (h > 0) return `${h}h ${m}m`;
    if (m > 0) return `${m}m ${s}s`;
    return `${s}s`;
}

function updateCountdowns() {
    const now = Math.floor(Date.now() / 1000);
    const s1El  = document.getElementById('cdS1');
    const s2El  = document.getElementById('cdS2');
    const s1b   = document.getElementById('s1CountTxt');
    const s2b   = document.getElementById('s2CountTxt');
    const appCl = document.getElementById('cdApp');
    const appCt = document.getElementById('appCountTxt');
    const appOt = document.getElementById('appOpenCountTxt');

    if (S1_END > 0 && s1El)   s1El.textContent  = 'Auto-closes in: ' + formatCountdown(S1_END - now);
    if (S2_END > 0 && s2El)   s2El.textContent  = 'Auto-closes in: ' + formatCountdown(S2_END - now);
    if (S1_END > 0 && s1b)    s1b.textContent   = formatCountdown(S1_END - now);
    if (S2_END > 0 && s2b)    s2b.textContent   = formatCountdown(S2_END - now);
    if (APP_CLOSE > 0 && appCl) appCl.textContent = 'Auto-closes in: ' + formatCountdown(APP_CLOSE - now);
    if (APP_CLOSE > 0 && appCt) appCt.textContent = formatCountdown(APP_CLOSE - now);
    if (APP_OPEN  > 0 && appOt) appOt.textContent = formatCountdown(APP_OPEN  - now);

    // Auto-reload when any timer expires so the page reflects new state
    const expired = [S1_END, S2_END, APP_CLOSE, APP_OPEN].some(t => t > 0 && t - now <= 0);
    if (expired) {
        setTimeout(() => location.reload(), 1500);
    }
}

if (S1_END > 0 || S2_END > 0 || APP_CLOSE > 0 || APP_OPEN > 0) {
    updateCountdowns();
    setInterval(updateCountdowns, 1000);
}

// Auto-refresh admin page every 30s when a session is live
<?php if (in_array($voteSession, ['session1','session2'])): ?>
setInterval(() => location.reload(), 30000);
<?php endif; ?>

// ── Take the Chief Registrar to the current / next activity ───────────────────
(function () {
    const banner = document.getElementById('currentActivityBanner');
    if (!banner) return;
    const targetId = banner.dataset.target || '';
    const target = document.getElementById(targetId);
    if (!target) return;
    target.classList.add('is-current-activity');
    if (window.location.hash) return;
    const key = 'sekuActivityFocus:' + targetId;
    try {
        if (window.sessionStorage.getItem(key)) return;
        window.sessionStorage.setItem(key, '1');
    } catch (e) { /* storage may be blocked; still scroll once */ }
    window.setTimeout(function () {
        target.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }, 600);
})();
</script>
</body>
</html>
