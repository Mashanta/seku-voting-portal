<?php
/**
 * SEKU Voting Portal — Shared SQLite Database Connection
 * Auto-initialises schema + data on first run.
 */

define('SQLITE_PATH', getenv('SEKU_SQLITE_PATH') ?: __DIR__ . '/seku_voting.sqlite');
$configuredSeedPath = getenv('SEKU_INITIAL_DATA_SQL');
define(
    'SQL_DUMP',
    $configuredSeedPath === false ? '' : trim((string)$configuredSeedPath)
);

// ── Central config: school colours (keys = actual school_code from DB) ───────
function getSchoolColorMap(): array {
    return [
        'ENG' => '#2563eb',
        'EDU' => '#059669',
        'HUM' => '#7c3aed',
        'SCC' => '#0891b2',
        'AEM' => '#16a34a',
        'LAW' => '#475569',
        'HLT' => '#dc2626',
        'BUS' => '#d97706',
    ];
}

// ── Satellite campus dept prefixes (allowed to vote for Satellite Rep) ────────
function getSatellitePrefixes(): array {
    return ['D115', 'W121', 'W122', 'W115'];
}

// ── Shared DB connection ──────────────────────────────────────────────────────
function getDB(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $isNew = !file_exists(SQLITE_PATH);

    try {
        $pdo = new PDO('sqlite:' . SQLITE_PATH, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA synchronous = NORMAL');

        $configuredSeedPath = getenv('SEKU_INITIAL_DATA_SQL');
        if ($configuredSeedPath !== false && trim((string)$configuredSeedPath) !== '' && !is_readable(SQL_DUMP)) {
            throw new RuntimeException('The configured school data source is not readable.');
        }

        if ($isNew) {
            initSchema($pdo);
            applySchemaUpgrades($pdo);
            if (is_readable(SQL_DUMP)) {
                importData($pdo);
                importAcademicData($pdo);
                applyConfigUpdates($pdo);
            }
        } else {
            applySchemaUpgrades($pdo);
            if (is_readable(SQL_DUMP)) {
                importAcademicData($pdo);
            }
        }
        if (getenv('SEKU_ENABLE_DEMO_TRANSCRIPTS') === '1') {
            generateDemoTranscripts($pdo);
        }
        syncSekuSchoolDepartmentCatalog($pdo);
        syncIctAdmissionPrefixG128($pdo);
        syncScienceAndComputingDepartmentName($pdo);
        seedElection($pdo);
        ensureSchoolwideSessionOneBallotSchema($pdo);
        ensureActiveElectionConstitutionGate($pdo);
        ensureCandidateApplicationLimit($pdo);
    } catch (Throwable $e) {
        error_log('Database initialization failed: ' . $e->getMessage());
        http_response_code(500);
        die(json_encode([
            'success' => false,
            'message' => 'Database initialization failed. Check the SQLite setup and configured school data source.',
        ]));
    }

    return $pdo;
}

function generateCertificateAccessToken(int $candidateId, int $electionId, ?int $positionId = null): string {
    $signingKey = trim((string)getenv('SESSION_SECRET'));
    if ($signingKey === '') return '';
    $positionScope = $positionId !== null ? '|' . $positionId : '';
    $payload = $candidateId . '|' . $electionId . $positionScope . '|cert';
    return substr(hash_hmac('sha256', $payload, $signingKey), 0, 40);
}

// ── Schema upgrades for existing databases ────────────────────────────────────
function applySchemaUpgrades(PDO $pdo): void {
    $cols = array_column($pdo->query("PRAGMA table_info(candidates)")->fetchAll(), 'name');
    if (!in_array('vice_chair_admission', $cols)) {
        $pdo->exec("ALTER TABLE candidates ADD COLUMN vice_chair_admission TEXT DEFAULT NULL");
    }
    if (!in_array('vice_chair_name', $cols)) {
        $pdo->exec("ALTER TABLE candidates ADD COLUMN vice_chair_name TEXT DEFAULT NULL");
    }
    if (!in_array('is_winner', $cols)) {
        $pdo->exec("ALTER TABLE candidates ADD COLUMN is_winner INTEGER DEFAULT 0");
    }
    foreach ([
        'registrar_review_status' => "TEXT DEFAULT 'Pending'",
        'registrar_review_reason' => 'TEXT',
        'registrar_reviewed_at'   => 'TEXT',
        'registrar_reviewed_by'   => 'TEXT',
    ] as $column => $definition) {
        if (!in_array($column, $cols, true)) {
            $pdo->exec("ALTER TABLE candidates ADD COLUMN {$column} {$definition}");
        }
    }

    // Elections: add vote session columns
    $ecols = array_column($pdo->query("PRAGMA table_info(elections)")->fetchAll(), 'name');
    if (!in_array('vote_session', $ecols)) {
        $pdo->exec("ALTER TABLE elections ADD COLUMN vote_session TEXT DEFAULT 'none'");
    }
    if (!in_array('session1_opened_at', $ecols)) {
        $pdo->exec("ALTER TABLE elections ADD COLUMN session1_opened_at TEXT DEFAULT NULL");
    }
    if (!in_array('session1_closed_at', $ecols)) {
        $pdo->exec("ALTER TABLE elections ADD COLUMN session1_closed_at TEXT DEFAULT NULL");
    }
    if (!in_array('session2_opened_at', $ecols)) {
        $pdo->exec("ALTER TABLE elections ADD COLUMN session2_opened_at TEXT DEFAULT NULL");
    }
    if (!in_array('session2_closed_at', $ecols)) {
        $pdo->exec("ALTER TABLE elections ADD COLUMN session2_closed_at TEXT DEFAULT NULL");
    }
    foreach ([
        'session1_results_published' => 'INTEGER NOT NULL DEFAULT 0',
        'session1_results_published_at' => 'TEXT DEFAULT NULL',
        'session2_results_published' => 'INTEGER NOT NULL DEFAULT 0',
        'session2_results_published_at' => 'TEXT DEFAULT NULL',
    ] as $column => $definition) {
        if (!in_array($column, $ecols, true)) {
            $pdo->exec("ALTER TABLE elections ADD COLUMN {$column} {$definition}");
        }
    }

    // Students: track big six voting separately
    $scols = array_column($pdo->query("PRAGMA table_info(students)")->fetchAll(), 'name');
    if (!in_array('big_six_voted', $scols)) {
        $pdo->exec("ALTER TABLE students ADD COLUMN big_six_voted INTEGER DEFAULT 0");
    }

    // Votes: track session type
    $vcols = array_column($pdo->query("PRAGMA table_info(votes)")->fetchAll(), 'name');
    if (!in_array('vote_session', $vcols)) {
        $pdo->exec("ALTER TABLE votes ADD COLUMN vote_session TEXT DEFAULT 'session1'");
    }

    // Elections: session time scheduling (auto-open / auto-close)
    $ecols2 = array_column($pdo->query("PRAGMA table_info(elections)")->fetchAll(), 'name');
    foreach (['session1_start_time','session1_end_time','session2_start_time','session2_end_time'] as $col) {
        if (!in_array($col, $ecols2)) {
            $pdo->exec("ALTER TABLE elections ADD COLUMN {$col} TEXT DEFAULT NULL");
        }
    }

    // Notification logs table
    $pdo->exec("CREATE TABLE IF NOT EXISTS notification_logs (
        log_id      INTEGER PRIMARY KEY AUTOINCREMENT,
        election_id INTEGER NOT NULL,
        type        TEXT NOT NULL,
        sent_to     INTEGER NOT NULL DEFAULT 0,
        sent_at     TEXT DEFAULT CURRENT_TIMESTAMP
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS application_reopen_log (
        reopen_id   INTEGER PRIMARY KEY AUTOINCREMENT,
        election_id INTEGER NOT NULL,
        admin_name  TEXT NOT NULL,
        reason      TEXT NOT NULL,
        reopened_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (election_id) REFERENCES elections(election_id)
    )");

    // Application period: open/close control + scheduling
    $ecols3 = array_column($pdo->query("PRAGMA table_info(elections)")->fetchAll(), 'name');
    foreach (['applications_open','app_open_start','app_open_end','applications_ever_opened','applications_blocked_by_constitution'] as $col) {
        if (!in_array($col, $ecols3)) {
            $def = $col === 'applications_open'
                ? 'INTEGER DEFAULT 1'
                : (in_array($col, ['applications_ever_opened','applications_blocked_by_constitution'], true)
                    ? 'INTEGER DEFAULT 0'
                    : 'TEXT DEFAULT NULL');
            $pdo->exec("ALTER TABLE elections ADD COLUMN {$col} {$def}");
        }
    }
    // Ensure existing active election has applications_open defaulted to 1
    $pdo->exec("UPDATE elections SET applications_open=1 WHERE applications_open IS NULL AND is_active=1");
    $pdo->exec("
        UPDATE elections
        SET applications_ever_opened=1
        WHERE applications_ever_opened=0
          AND (
              applications_open=1
              OR EXISTS (
                  SELECT 1 FROM candidates c
                  JOIN positions p ON p.position_id=c.position_id
                  WHERE p.election_id=elections.election_id
              )
              OR EXISTS (
                  SELECT 1 FROM notification_logs n
                  WHERE n.election_id=elections.election_id AND n.type='application_open'
              )
          )
    ");

    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        migration_id TEXT PRIMARY KEY,
        applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        details TEXT
    )");

    foreach ([
        'schools' => [
            'is_active' => 'INTEGER NOT NULL DEFAULT 1',
            'sort_order' => 'INTEGER NOT NULL DEFAULT 100',
        ],
        'departments' => [
            'is_active' => 'INTEGER NOT NULL DEFAULT 1',
            'sort_order' => 'INTEGER NOT NULL DEFAULT 100',
        ],
    ] as $table => $columns) {
        $existingColumns = array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(), 'name');
        foreach ($columns as $column => $definition) {
            if (!in_array($column, $existingColumns, true)) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
            }
        }
    }

    // Current enrollment state is set by the student's explicit school report,
    // not inferred from historic grades or fee records.
    $scols = array_column($pdo->query("PRAGMA table_info(students)")->fetchAll(), 'name');
    if (!in_array('academic_status', $scols)) {
        $pdo->exec("ALTER TABLE students ADD COLUMN academic_status TEXT NOT NULL DEFAULT 'Unknown'");
    }
    if (!in_array('registered_current_semester', $scols)) {
        $pdo->exec("ALTER TABLE students ADD COLUMN registered_current_semester INTEGER NOT NULL DEFAULT 0");
    }
    if (!in_array('reported_to_school', $scols)) {
        $pdo->exec("ALTER TABLE students ADD COLUMN reported_to_school INTEGER NOT NULL DEFAULT 0");
    }
    if (!in_array('reported_to_school_at', $scols)) {
        $pdo->exec("ALTER TABLE students ADD COLUMN reported_to_school_at TEXT DEFAULT NULL");
    }

    ensureAcademicResultsSchema($pdo);
    ensureGovernanceSchema($pdo);
    ensureElectionSemesterScheduleSchema($pdo);
}

function ensureGovernanceSchema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS constitutions (
        constitution_id INTEGER PRIMARY KEY AUTOINCREMENT,
        academic_year TEXT NOT NULL,
        version_number INTEGER NOT NULL,
        original_filename TEXT NOT NULL,
        mime_type TEXT NOT NULL DEFAULT 'application/pdf',
        file_size INTEGER NOT NULL,
        sha256 TEXT NOT NULL,
        file_content BLOB NOT NULL,
        uploaded_by TEXT NOT NULL,
        signer_name TEXT NOT NULL,
        uploaded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        is_current INTEGER NOT NULL DEFAULT 1,
        UNIQUE (academic_year, version_number),
        CHECK (version_number > 0),
        CHECK (file_size > 0),
        CHECK (is_current IN (0,1))
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_constitutions_year_current
        ON constitutions(academic_year, is_current, version_number)");

    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_activity_log (
        activity_id INTEGER PRIMARY KEY AUTOINCREMENT,
        admin_username TEXT NOT NULL,
        signer_name TEXT NOT NULL DEFAULT '',
        action TEXT NOT NULL,
        outcome TEXT NOT NULL,
        target_ref TEXT,
        activity_confirmed INTEGER NOT NULL DEFAULT 0,
        signed_at TEXT NOT NULL,
        signature_hmac TEXT,
        CHECK (activity_confirmed IN (0,1))
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_admin_activity_signed_at
        ON admin_activity_log(signed_at DESC, activity_id DESC)");

    $pdo->exec("CREATE TABLE IF NOT EXISTS applicant_pdf_packets (
        packet_id INTEGER PRIMARY KEY AUTOINCREMENT,
        election_id INTEGER NOT NULL,
        packet_type TEXT NOT NULL CHECK (packet_type IN ('sgc','delegates')),
        version_number INTEGER NOT NULL,
        candidate_count INTEGER NOT NULL,
        candidate_sha256 TEXT NOT NULL,
        pdf_sha256 TEXT NOT NULL,
        integrity_hmac TEXT NOT NULL,
        signer_name TEXT NOT NULL,
        admin_username TEXT NOT NULL,
        signed_at TEXT NOT NULL,
        pdf_content BLOB NOT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (election_id, packet_type, version_number),
        FOREIGN KEY (election_id) REFERENCES elections(election_id),
        CHECK (version_number > 0),
        CHECK (candidate_count >= 0)
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_applicant_pdf_packets_latest
        ON applicant_pdf_packets(election_id, packet_type, version_number DESC)");
}

function ensureElectionSemesterScheduleSchema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS election_semester_schedules (
        schedule_id INTEGER PRIMARY KEY AUTOINCREMENT,
        election_id INTEGER NOT NULL UNIQUE,
        academic_year TEXT NOT NULL,
        semester_number INTEGER NOT NULL DEFAULT 1,
        semester_start_date TEXT NOT NULL,
        second_semester_start_date TEXT DEFAULT NULL,
        electoral_college_results_announced_at TEXT DEFAULT NULL,
        sgc_campaign_opened_at TEXT DEFAULT NULL,
        updated_by TEXT NOT NULL DEFAULT '',
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (election_id) REFERENCES elections(election_id),
        CHECK (semester_number = 1)
    )");
    $existing = array_column($pdo->query("PRAGMA table_info(election_semester_schedules)")->fetchAll(), 'name');
    foreach ([
        'second_semester_start_date' => 'TEXT DEFAULT NULL',
        'electoral_college_results_announced_at' => 'TEXT DEFAULT NULL',
        'sgc_campaign_opened_at' => 'TEXT DEFAULT NULL',
    ] as $column => $definition) {
        if (!in_array($column, $existing, true)) {
            $pdo->exec("ALTER TABLE election_semester_schedules ADD COLUMN {$column} {$definition}");
        }
    }
}

function isAdminActivitySigningConfigured(): bool {
    return trim((string)getenv('SESSION_SECRET')) !== '';
}

function recordAdminActivity(
    PDO $pdo,
    string $action,
    string $outcome,
    string $signerName = '',
    bool $confirmed = false,
    ?string $targetRef = null
): void {
    $adminUsername = (string)($_SESSION['admin_username'] ?? 'Chief Registrar');
    $signedAt = gmdate('Y-m-d H:i:s');
    $fields = [
        'admin_username' => $adminUsername,
        'signer_name' => $signerName,
        'action' => substr($action, 0, 120),
        'outcome' => substr($outcome, 0, 40),
        'target_ref' => $targetRef !== null ? substr($targetRef, 0, 200) : null,
        'activity_confirmed' => $confirmed ? 1 : 0,
        'signed_at' => $signedAt,
    ];
    $key = trim((string)getenv('SESSION_SECRET'));
    $signatureHmac = $key !== ''
        ? hash_hmac('sha256', json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $key)
        : null;

    $stmt = $pdo->prepare("INSERT INTO admin_activity_log
        (admin_username, signer_name, action, outcome, target_ref, activity_confirmed, signed_at, signature_hmac)
        VALUES (:admin_username, :signer_name, :action, :outcome, :target_ref, :activity_confirmed, :signed_at, :signature_hmac)");
    $stmt->execute($fields + ['signature_hmac' => $signatureHmac]);
}

function getCurrentElectionAcademicYear(?DateTimeInterface $now = null): string {
    $timezone = new DateTimeZone('Africa/Nairobi');
    $date = $now
        ? DateTimeImmutable::createFromInterface($now)->setTimezone($timezone)
        : new DateTimeImmutable('now', $timezone);
    $startYear = (int)$date->format('Y');
    return $startYear . '/' . ($startYear + 1);
}

function getElectionSemesterSchedule(PDO $pdo, int $electionId): ?array {
    if ($electionId <= 0) return null;
    $stmt = $pdo->prepare("SELECT *
        FROM election_semester_schedules WHERE election_id=? LIMIT 1");
    $stmt->execute([$electionId]);
    $schedule = $stmt->fetch();
    return $schedule ?: null;
}

function addCalendarMonthsClamped(DateTimeImmutable $date, int $months): DateTimeImmutable {
    $day = (int)$date->format('j');
    $firstOfMonth = $date->setDate((int)$date->format('Y'), (int)$date->format('n'), 1);
    $targetMonth = $firstOfMonth->modify(($months >= 0 ? '+' : '') . $months . ' months');
    $targetDay = min($day, (int)$targetMonth->format('t'));
    return $targetMonth->setDate(
        (int)$targetMonth->format('Y'),
        (int)$targetMonth->format('n'),
        $targetDay
    );
}

function getElectionSemesterDateRanges(?array $schedule): ?array {
    if (!$schedule) return null;
    $timezone = new DateTimeZone('Africa/Nairobi');
    $startText = trim((string)($schedule['semester_start_date'] ?? ''));
    $firstStart = DateTimeImmutable::createFromFormat('!Y-m-d', $startText, $timezone);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (
        !$firstStart ||
        $firstStart->format('Y-m-d') !== $startText ||
        ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
    ) {
        return null;
    }

    $firstStart = $firstStart->setTime(0, 0, 0);
    $secondStart = addCalendarMonthsClamped($firstStart, 4)->setTime(0, 0, 0);
    $secondEndExclusive = addCalendarMonthsClamped($secondStart, 4)->setTime(0, 0, 0);

    return [
        'first_start' => $firstStart,
        'first_end' => $secondStart->modify('-1 day')->setTime(23, 59, 59),
        'second_start' => $secondStart,
        'second_end' => $secondEndExclusive->modify('-1 day')->setTime(23, 59, 59),
    ];
}

function isWithinFirstSemesterElectionWindow(
    ?array $schedule,
    ?DateTimeInterface $instant = null
): bool {
    $ranges = getElectionSemesterDateRanges($schedule);
    if (!$ranges) return false;
    $timezone = new DateTimeZone('Africa/Nairobi');
    $now = $instant
        ? DateTimeImmutable::createFromInterface($instant)->setTimezone($timezone)
        : new DateTimeImmutable('now', $timezone);
    return $now >= $ranges['first_start'] && $now <= $ranges['first_end'];
}

function isDateTimeWithinFirstSemester(
    string $dateTime,
    ?array $schedule
): bool {
    if (trim($dateTime) === '') return true;
    $ranges = getElectionSemesterDateRanges($schedule);
    if (!$ranges) return false;
    $timezone = new DateTimeZone('Africa/Nairobi');
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dateTime, $timezone);
    $errors = DateTimeImmutable::getLastErrors();
    if (
        !$parsed ||
        $parsed->format('Y-m-d\TH:i') !== $dateTime ||
        ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
    ) {
        return false;
    }
    return $parsed >= $ranges['first_start'] && $parsed <= $ranges['first_end'];
}

function getWeekElevenElectionReminder(
    PDO $pdo,
    ?array $election,
    ?DateTimeInterface $now = null
): ?array {
    if (!$election || empty($election['election_id'])) return null;
    $schedule = getElectionSemesterSchedule($pdo, (int)$election['election_id']);
    if (!$schedule) return null;

    $timezone = new DateTimeZone('Africa/Nairobi');
    $startText = (string)$schedule['semester_start_date'];
    $semesterStart = DateTimeImmutable::createFromFormat('!Y-m-d', $startText, $timezone);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (
        !$semesterStart ||
        $semesterStart->format('Y-m-d') !== $startText ||
        ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
    ) {
        return null;
    }

    $today = $now
        ? DateTimeImmutable::createFromInterface($now)->setTimezone($timezone)->setTime(0, 0)
        : new DateTimeImmutable('today', $timezone);
    $semesterStart = $semesterStart->setTime(0, 0);
    $weekElevenStart = $semesterStart->modify('+70 days');
    $daysUntil = (int)$today->diff($weekElevenStart)->format('%r%a');
    $elapsedDays = $semesterStart <= $today
        ? (int)$semesterStart->diff($today)->days
        : -1;

    return $schedule + [
        'semester_start_date' => $semesterStart->format('Y-m-d'),
        'week_eleven_start_date' => $weekElevenStart->format('Y-m-d'),
        'week_eleven_reached' => $today >= $weekElevenStart,
        'days_until_week_eleven' => $daysUntil,
        'current_semester_week' => $elapsedDays < 0 ? 0 : intdiv($elapsedDays, 7) + 1,
    ];
}

function getConstitutionElectionTimeline(
    PDO $pdo,
    ?array $election,
    ?DateTimeInterface $now = null
): ?array {
    if (!$election || empty($election['election_id'])) return null;

    $schedule = getElectionSemesterSchedule($pdo, (int)$election['election_id']);
    if (!$schedule) {
        return [
            'academic_year' => getElectionAcademicYear($pdo, $election),
            'schedule' => null,
            'events' => [],
            'next_event' => null,
        ];
    }

    $timezone = new DateTimeZone('Africa/Nairobi');
    $today = $now
        ? DateTimeImmutable::createFromInterface($now)->setTimezone($timezone)->setTime(0, 0)
        : new DateTimeImmutable('today', $timezone);
    $nowLocal = $now
        ? DateTimeImmutable::createFromInterface($now)->setTimezone($timezone)
        : new DateTimeImmutable('now', $timezone);

    $parseDate = static function (?string $value) use ($timezone): ?DateTimeImmutable {
        $value = trim((string)$value);
        if ($value === '') return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            !$date ||
            $date->format('Y-m-d') !== $value ||
            ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        ) {
            return null;
        }
        return $date->setTime(9, 0);
    };
    $parseDateTime = static function (?string $value) use ($timezone): ?DateTimeImmutable {
        $value = trim((string)$value);
        if ($value === '') return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            !$date ||
            $date->format('Y-m-d H:i:s') !== $value ||
            ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        ) {
            return null;
        }
        return $date;
    };
    $parseRecordedTimestamp = static function (?string $value) use ($timezone): ?DateTimeImmutable {
        $value = trim((string)$value);
        if ($value === '') return null;
        $utc = new DateTimeZone('UTC');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $utc);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            !$date ||
            $date->format('Y-m-d H:i:s') !== $value ||
            ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        ) {
            return null;
        }
        return $date->setTimezone($timezone);
    };

    $events = [];
    $addEvent = static function (
        string $key,
        string $title,
        DateTimeImmutable $date,
        string $article,
        string $description,
        bool $extraReminder = false,
        bool $showTime = false
    ) use (&$events, $today, $nowLocal): void {
        $eventDay = $date->setTime(0, 0);
        $daysUntil = (int)$today->diff($eventDay)->format('%r%a');
        $events[] = [
            'key' => $key,
            'title' => $title,
            'date_time' => $date->format('Y-m-d H:i:s'),
            'display_date' => $date->format($showTime ? 'j M Y, g:i A' : 'j M Y'),
            'article' => $article,
            'description' => $description,
            'days_until' => $daysUntil,
            'status' => $daysUntil < 0 ? 'past' : ($daysUntil === 0 ? 'today' : 'upcoming'),
            'extra_reminder' => $extraReminder,
            'is_near' => $daysUntil >= -3 && $daysUntil <= 7,
            'is_future' => $date >= $nowLocal,
        ];
    };

    $firstSemesterStart = $parseDate((string)($schedule['semester_start_date'] ?? ''));
    if ($firstSemesterStart) {
        $addEvent(
            'electoral_committee_appointment',
            'Week 3: appoint interim Electoral Committee',
            $firstSemesterStart->modify('+14 days'),
            'Article 38(5)',
            'Interim members are appointed in the third week of the first semester.'
        );
        $addEvent(
            'electoral_college_nominations',
            'Week 6: announce Electoral Colleges and open nominations',
            $firstSemesterStart->modify('+35 days'),
            'Article 41(1)',
            'Announce the colleges, open three representative positions per college, invite nominations, and publish the eligible-applicant list.'
        );
        $addEvent(
            'sgc_nominations_first_semester',
            'Week 6: open SGC nominations',
            $firstSemesterStart->modify('+35 days'),
            'Portal schedule · requested Semester 1 plan',
            'SGC positions and nominations are scheduled in Semester 1 so that the full election, campaigns, and results fit within the first semester.'
        );
        $addEvent(
            'electoral_college_election',
            'Week 8: elect Electoral College representatives',
            $firstSemesterStart->modify('+49 days'),
            'Article 41(2)',
            'Electoral College representatives are elected in the eighth week of the first semester.'
        );
        $addEvent(
            'requested_week_eleven_checkin',
            'Additional Week 11 portal reminder',
            $firstSemesterStart->modify('+70 days'),
            'Additional administrator-requested reminder',
            'This is an additional first-semester check-in; the main representative election is scheduled in Week 8.',
            true
        );
    }

    $collegeResultsAnnounced = $parseDateTime(
        (string)($schedule['electoral_college_results_announced_at'] ?? '')
    );
    if ($collegeResultsAnnounced) {
        $addEvent(
            'electoral_college_results_announced',
            'Electoral College results announced',
            $collegeResultsAnnounced,
            'Article 41(5)',
            'This is the recorded public-results announcement time; the next campaign milestone is calculated twelve hours later.',
            false,
            true
        );
        $collegeCampaignStart = $collegeResultsAnnounced->modify('+12 hours');
        $addEvent(
            'sgc_campaign_after_college_results',
            'SGC candidates begin individual campaigns',
            $collegeCampaignStart,
            'Article 41(6)',
            'Campaigns begin twelve hours after Electoral College results are announced.',
            false,
            true
        );
        $sgcElection = $collegeCampaignStart->modify('+11 days');
        $addEvent(
            'sgc_election_after_college_campaign',
            'Elect SGC through the Electoral Colleges',
            $sgcElection,
            'Article 41(8)',
            'The Electoral College representatives elect the SGC on the eleventh day after campaigns open.',
            false,
            true
        );
        $addEvent(
            'sgc_results_announced_after_election',
            'Announce SGC election results',
            $sgcElection->modify('+12 hours'),
            'Article 42(10)',
            'The SGC election results are scheduled for announcement within twelve hours of the election.',
            false,
            true
        );
    }

    foreach ([
        ['session1_results_published_at', 'Session 1 results announced publicly', 'Session 1 results became public after the Chief Registrar announced them.'],
        ['session2_results_published_at', 'Session 2 results announced publicly', 'Session 2 results became public after the Chief Registrar announced them.'],
    ] as [$field, $title, $description]) {
        $publishedAt = $parseRecordedTimestamp($election[$field] ?? null);
        if ($publishedAt) {
            $addEvent(
                $field,
                $title,
                $publishedAt,
                'Portal announcement record',
                $description,
                false,
                true
            );
        }
    }

    usort($events, static fn(array $a, array $b): int => strcmp($a['date_time'], $b['date_time']));
    $nextEvent = null;
    foreach ($events as $event) {
        if ($event['is_future']) {
            $nextEvent = $event;
            break;
        }
    }

    return [
        'academic_year' => (string)$schedule['academic_year'],
        'schedule' => $schedule,
        'events' => $events,
        'next_event' => $nextEvent,
    ];
}

function getElectionAcademicYear(PDO $pdo, ?array $election): string {
    if (!$election) {
        return getCurrentElectionAcademicYear();
    }

    if (preg_match('~\b(20\d{2})\s*[/–-]\s*(20\d{2})\b~u', (string)($election['election_name'] ?? ''), $match)) {
        return $match[1] . '/' . $match[2];
    }

    foreach (['app_open_start', 'session1_start_time', 'start_date'] as $dateField) {
        $date = trim((string)($election[$dateField] ?? ''));
        if ($date === '') continue;
        $term = $pdo->prepare("SELECT academic_year FROM academic_terms WHERE starts_on <= date(?) AND ends_on >= date(?) ORDER BY starts_on DESC LIMIT 1");
        $term->execute([$date, $date]);
        $year = $term->fetchColumn();
        if ($year !== false) return (string)$year;
    }

    $startDate = trim((string)($election['start_date'] ?? ''));
    $startYear = $startDate !== '' ? (int)date('Y', strtotime($startDate)) : (int)date('Y');
    return $startYear . '/' . ($startYear + 1);
}

// The portal must always work on the newest active election. If an older row
// was left active by an earlier cycle, the newest row wins, so old applicants
// and old results never come back.
function getActiveElection(PDO $pdo): ?array {
    $election = $pdo->query("SELECT * FROM elections WHERE is_active=1 ORDER BY election_id DESC LIMIT 1")->fetch();
    return $election ?: null;
}

function hasCurrentElectionConstitution(PDO $pdo, ?array $election): bool {
    if (!$election) return false;
    $stmt = $pdo->prepare("SELECT 1 FROM constitutions WHERE academic_year=? AND is_current=1 LIMIT 1");
    $stmt->execute([getElectionAcademicYear($pdo, $election)]);
    return (bool)$stmt->fetchColumn();
}

function ensureActiveElectionConstitutionGate(PDO $pdo): void {
    $election = getActiveElection($pdo);
    if (
        !$election ||
        (int)($election['applications_open'] ?? 0) !== 1 ||
        ($election['vote_session'] ?? 'none') !== 'none' ||
        hasCurrentElectionConstitution($pdo, $election)
    ) {
        return;
    }

    $stmt = $pdo->prepare("UPDATE elections
        SET applications_open=0, applications_blocked_by_constitution=1
        WHERE election_id=? AND applications_open=1 AND vote_session='none'");
    $stmt->execute([(int)$election['election_id']]);
}

function getConstitutionVersions(PDO $pdo): array {
    return $pdo->query("SELECT constitution_id, academic_year, version_number, original_filename,
        file_size, sha256, uploaded_by, signer_name, uploaded_at, is_current
        FROM constitutions ORDER BY academic_year DESC, version_number DESC")->fetchAll();
}

function replaceBigSixDisplayName(string $output): string {
    return str_replace('Big Six', 'SGC', $output);
}

// Preserve the database's historical position type while presenting its current name.
$outputScriptName = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
if (ob_get_level() === 0 && !in_array($outputScriptName, [
    'constitution-file.php',
    'winner-certificate.php',
], true)) {
    ob_start('replaceBigSixDisplayName');
}

function ensureAcademicResultsSchema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS grade_scale (
        grade_letter TEXT PRIMARY KEY,
        min_mark REAL NOT NULL,
        max_mark REAL NOT NULL,
        midpoint_mark REAL NOT NULL,
        CHECK (min_mark >= 0 AND max_mark <= 100 AND min_mark <= midpoint_mark AND midpoint_mark <= max_mark)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS academic_terms (
        term_id INTEGER PRIMARY KEY,
        academic_year TEXT NOT NULL,
        semester_number INTEGER NOT NULL,
        starts_on TEXT NOT NULL,
        ends_on TEXT NOT NULL,
        results_released INTEGER NOT NULL DEFAULT 0,
        UNIQUE (academic_year, semester_number),
        CHECK (semester_number BETWEEN 1 AND 3),
        CHECK (ends_on >= starts_on)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS course_units (
        course_unit_id INTEGER PRIMARY KEY,
        dept_id INTEGER NOT NULL,
        study_year INTEGER NOT NULL,
        semester_number INTEGER NOT NULL,
        unit_code TEXT NOT NULL UNIQUE,
        unit_title TEXT NOT NULL,
        credit_hours REAL NOT NULL DEFAULT 3,
        FOREIGN KEY (dept_id) REFERENCES departments(dept_id),
        UNIQUE (dept_id, study_year, semester_number, unit_code),
        CHECK (credit_hours > 0)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS student_unit_results (
        result_id INTEGER PRIMARY KEY,
        student_id INTEGER NOT NULL,
        term_id INTEGER NOT NULL,
        course_unit_id INTEGER NOT NULL,
        letter_grade TEXT NOT NULL CHECK (letter_grade IN ('A','B','C','D','F')),
        mark_percent REAL NULL,
        mark_source TEXT NOT NULL CHECK (mark_source IN ('OfficialMark','LetterOnly','SyntheticDemo')),
        result_status TEXT NOT NULL DEFAULT 'Draft' CHECK (result_status IN ('Draft','Published','Voided')),
        published_at TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (student_id) REFERENCES students(student_id),
        FOREIGN KEY (term_id) REFERENCES academic_terms(term_id),
        FOREIGN KEY (course_unit_id) REFERENCES course_units(course_unit_id),
        UNIQUE (student_id, term_id, course_unit_id),
        CHECK (mark_percent IS NULL OR mark_percent BETWEEN 0 AND 100),
        CHECK ((mark_source = 'LetterOnly' AND mark_percent IS NULL) OR
               (mark_source IN ('OfficialMark','SyntheticDemo') AND mark_percent IS NOT NULL))
    )");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_unit_results_student_status
        ON student_unit_results(student_id, result_status)");

    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        migration_id TEXT PRIMARY KEY,
        applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        details TEXT
    )");

    $migrationColumns = array_column(
        $pdo->query("PRAGMA table_info(schema_migrations)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
    if (!in_array('details', $migrationColumns, true)) {
        $pdo->exec("ALTER TABLE schema_migrations ADD COLUMN details TEXT");
    }

    $averageViewColumns = array_column(
        $pdo->query("PRAGMA table_info(student_academic_averages)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
    if (!empty($averageViewColumns) && !in_array('uses_synthetic_demo', $averageViewColumns, true)) {
        $pdo->exec("DROP VIEW student_academic_averages");
    }

    $pdo->exec("CREATE VIEW IF NOT EXISTS student_academic_averages AS
        WITH weighted AS (
            SELECT
                s.student_id,
                COUNT(r.result_id) AS published_unit_count,
                SUM(CASE WHEN r.result_id IS NOT NULL
                         THEN COALESCE(r.mark_percent, gs.midpoint_mark) * cu.credit_hours
                         ELSE 0 END) AS weighted_mark_total,
                SUM(CASE WHEN r.result_id IS NOT NULL THEN cu.credit_hours ELSE 0 END) AS total_credits,
                SUM(CASE WHEN r.result_id IS NOT NULL
                              AND r.mark_percent IS NULL
                              AND gs.midpoint_mark IS NULL
                         THEN 1 ELSE 0 END) AS missing_midpoint_count,
                MAX(CASE WHEN r.mark_source = 'LetterOnly' THEN 1 ELSE 0 END) AS uses_letter_midpoints,
                MAX(CASE WHEN r.mark_source = 'SyntheticDemo' THEN 1 ELSE 0 END) AS uses_synthetic_demo
            FROM students s
            LEFT JOIN student_unit_results r
                   ON r.student_id = s.student_id AND r.result_status = 'Published'
            LEFT JOIN course_units cu ON cu.course_unit_id = r.course_unit_id
            LEFT JOIN grade_scale gs ON gs.grade_letter = r.letter_grade
            GROUP BY s.student_id
        ),
        averages AS (
            SELECT
                student_id,
                published_unit_count,
                total_credits,
                missing_midpoint_count,
                uses_letter_midpoints,
                uses_synthetic_demo,
                CASE
                    WHEN published_unit_count = 0 OR missing_midpoint_count > 0 OR total_credits <= 0 THEN NULL
                    ELSE ROUND(weighted_mark_total / total_credits, 2)
                END AS cumulative_average
            FROM weighted
        )
        SELECT
            student_id,
            published_unit_count,
            total_credits,
            missing_midpoint_count,
            cumulative_average,
            CASE
                WHEN cumulative_average IS NULL THEN NULL
                WHEN cumulative_average >= 70 THEN 'A'
                WHEN cumulative_average >= 60 THEN 'B'
                WHEN cumulative_average >= 50 THEN 'C'
                WHEN cumulative_average >= 40 THEN 'D'
                ELSE 'F'
            END AS average_grade,
            COALESCE(uses_letter_midpoints, 0) AS uses_letter_midpoints,
            COALESCE(uses_synthetic_demo, 0) AS uses_synthetic_demo
        FROM averages");
}

// Keep the one-candidacy-per-student rule in SQLite as well as in the form
// handler, so alternate/direct POSTs cannot create a second active-election seat.
function ensureCandidateApplicationLimit(PDO $pdo): void {
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS candidates_one_active_election_application_insert
        BEFORE INSERT ON candidates
        FOR EACH ROW
        WHEN EXISTS (
            SELECT 1
            FROM candidates existing
            JOIN positions existing_position ON existing_position.position_id = existing.position_id
            JOIN positions incoming_position ON incoming_position.position_id = NEW.position_id
            JOIN elections active_election ON active_election.election_id = incoming_position.election_id
            WHERE existing.student_id = NEW.student_id
              AND existing_position.election_id = incoming_position.election_id
              AND active_election.is_active = 1
        )
        BEGIN
            SELECT RAISE(ABORT, 'A student may submit only one application per active election.');
        END");

    $pdo->exec("CREATE TRIGGER IF NOT EXISTS candidates_one_active_election_application_update
        BEFORE UPDATE OF student_id, position_id ON candidates
        FOR EACH ROW
        WHEN EXISTS (
            SELECT 1
            FROM candidates existing
            JOIN positions existing_position ON existing_position.position_id = existing.position_id
            JOIN positions incoming_position ON incoming_position.position_id = NEW.position_id
            JOIN elections active_election ON active_election.election_id = incoming_position.election_id
            WHERE existing.student_id = NEW.student_id
              AND existing.candidate_id <> NEW.candidate_id
              AND existing_position.election_id = incoming_position.election_id
              AND active_election.is_active = 1
        )
        BEGIN
            SELECT RAISE(ABORT, 'A student may submit only one application per active election.');
        END");

    $pdo->exec("CREATE TRIGGER IF NOT EXISTS candidates_one_active_candidacy_insert
        BEFORE INSERT ON candidates
        FOR EACH ROW
        WHEN EXISTS (
            SELECT 1
            FROM candidates existing
            JOIN positions existing_position ON existing_position.position_id = existing.position_id
            JOIN positions incoming_position ON incoming_position.position_id = NEW.position_id
            JOIN elections active_election ON active_election.election_id = incoming_position.election_id
            WHERE existing.student_id = NEW.student_id
              AND existing_position.election_id = incoming_position.election_id
              AND active_election.is_active = 1
        )
        OR EXISTS (
            SELECT 1
            FROM candidates existing_nomination
            JOIN positions nomination_position ON nomination_position.position_id = existing_nomination.position_id
            JOIN positions incoming_position ON incoming_position.position_id = NEW.position_id
            JOIN elections active_election ON active_election.election_id = incoming_position.election_id
            JOIN students incoming_student ON incoming_student.student_id = NEW.student_id
            WHERE UPPER(TRIM(existing_nomination.vice_chair_admission)) = UPPER(TRIM(incoming_student.admission_number))
              AND nomination_position.election_id = incoming_position.election_id
              AND active_election.is_active = 1
        )
        OR (
            NEW.vice_chair_admission IS NOT NULL
            AND EXISTS (
                SELECT 1
                FROM students nominee
                JOIN candidates nominee_application ON nominee_application.student_id = nominee.student_id
                JOIN positions nominee_position ON nominee_position.position_id = nominee_application.position_id
                JOIN positions incoming_position ON incoming_position.position_id = NEW.position_id
                JOIN elections active_election ON active_election.election_id = incoming_position.election_id
                WHERE UPPER(TRIM(nominee.admission_number)) = UPPER(TRIM(NEW.vice_chair_admission))
                  AND nominee_position.election_id = incoming_position.election_id
                  AND active_election.is_active = 1
            )
        )
        OR (
            NEW.vice_chair_admission IS NOT NULL
            AND EXISTS (
                SELECT 1
                FROM candidates existing_nomination
                JOIN positions nomination_position ON nomination_position.position_id = existing_nomination.position_id
                JOIN positions incoming_position ON incoming_position.position_id = NEW.position_id
                JOIN elections active_election ON active_election.election_id = incoming_position.election_id
                WHERE UPPER(TRIM(existing_nomination.vice_chair_admission)) = UPPER(TRIM(NEW.vice_chair_admission))
                  AND nomination_position.election_id = incoming_position.election_id
                  AND active_election.is_active = 1
            )
        )
        BEGIN
            SELECT RAISE(ABORT, 'A student may be linked to only one candidacy per active election.');
        END");

    $pdo->exec("CREATE TRIGGER IF NOT EXISTS candidates_one_active_candidacy_update
        BEFORE UPDATE OF student_id, position_id, vice_chair_admission ON candidates
        FOR EACH ROW
        WHEN EXISTS (
            SELECT 1
            FROM candidates existing
            JOIN positions existing_position ON existing_position.position_id = existing.position_id
            JOIN positions incoming_position ON incoming_position.position_id = NEW.position_id
            JOIN elections active_election ON active_election.election_id = incoming_position.election_id
            WHERE existing.student_id = NEW.student_id
              AND existing.candidate_id <> NEW.candidate_id
              AND existing_position.election_id = incoming_position.election_id
              AND active_election.is_active = 1
        )
        OR EXISTS (
            SELECT 1
            FROM candidates existing_nomination
            JOIN positions nomination_position ON nomination_position.position_id = existing_nomination.position_id
            JOIN positions incoming_position ON incoming_position.position_id = NEW.position_id
            JOIN elections active_election ON active_election.election_id = incoming_position.election_id
            JOIN students incoming_student ON incoming_student.student_id = NEW.student_id
            WHERE existing_nomination.candidate_id <> NEW.candidate_id
              AND UPPER(TRIM(existing_nomination.vice_chair_admission)) = UPPER(TRIM(incoming_student.admission_number))
              AND nomination_position.election_id = incoming_position.election_id
              AND active_election.is_active = 1
        )
        OR (
            NEW.vice_chair_admission IS NOT NULL
            AND EXISTS (
                SELECT 1
                FROM students nominee
                JOIN candidates nominee_application ON nominee_application.student_id = nominee.student_id
                JOIN positions nominee_position ON nominee_position.position_id = nominee_application.position_id
                JOIN positions incoming_position ON incoming_position.position_id = NEW.position_id
                JOIN elections active_election ON active_election.election_id = incoming_position.election_id
                WHERE UPPER(TRIM(nominee.admission_number)) = UPPER(TRIM(NEW.vice_chair_admission))
                  AND nominee_position.election_id = incoming_position.election_id
                  AND active_election.is_active = 1
            )
        )
        OR (
            NEW.vice_chair_admission IS NOT NULL
            AND EXISTS (
                SELECT 1
                FROM candidates existing_nomination
                JOIN positions nomination_position ON nomination_position.position_id = existing_nomination.position_id
                JOIN positions incoming_position ON incoming_position.position_id = NEW.position_id
                JOIN elections active_election ON active_election.election_id = incoming_position.election_id
                WHERE existing_nomination.candidate_id <> NEW.candidate_id
                  AND UPPER(TRIM(existing_nomination.vice_chair_admission)) = UPPER(TRIM(NEW.vice_chair_admission))
                  AND nomination_position.election_id = incoming_position.election_id
                  AND active_election.is_active = 1
            )
        )
        BEGIN
            SELECT RAISE(ABORT, 'A student may be linked to only one candidacy per active election.');
        END");
}

// ── Schema ────────────────────────────────────────────────────────────────────
function initSchema(PDO $pdo): void {
    $pdo->exec('BEGIN');

    $pdo->exec("CREATE TABLE IF NOT EXISTS schools (
        school_id      INTEGER PRIMARY KEY AUTOINCREMENT,
        school_name    TEXT NOT NULL,
        school_code    TEXT NOT NULL UNIQUE,
        short_name     TEXT NOT NULL DEFAULT '',
        color          TEXT NOT NULL DEFAULT '#0b2a4a',
        duration_years INTEGER DEFAULT 4,
        description    TEXT,
        created_at     TEXT DEFAULT CURRENT_TIMESTAMP
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS departments (
        dept_id          INTEGER PRIMARY KEY AUTOINCREMENT,
        school_id        INTEGER NOT NULL,
        dept_name        TEXT NOT NULL,
        dept_code        TEXT NOT NULL DEFAULT '',
        admission_prefix TEXT NOT NULL UNIQUE,
        winners_count    INTEGER DEFAULT 3,
        tri_semester     INTEGER DEFAULT 0,
        FOREIGN KEY (school_id) REFERENCES schools(school_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS students (
        student_id        INTEGER PRIMARY KEY AUTOINCREMENT,
        admission_number  TEXT NOT NULL UNIQUE,
        first_name        TEXT NOT NULL,
        surname           TEXT NOT NULL,
        gender            TEXT NOT NULL,
        nationality       TEXT NOT NULL,
        national_id       TEXT NOT NULL UNIQUE,
        tribe             TEXT NOT NULL,
        email             TEXT NOT NULL UNIQUE,
        phone             TEXT NOT NULL,
        school_id         INTEGER NOT NULL,
        dept_id           INTEGER NOT NULL,
        year_of_study     INTEGER NOT NULL,
        semester          INTEGER DEFAULT 1,
        grade             TEXT NOT NULL,
        semester_fee      REAL NOT NULL,
        fee_status        TEXT NOT NULL DEFAULT 'Not Cleared',
        academic_status   TEXT NOT NULL DEFAULT 'Unknown',
        registered_current_semester INTEGER NOT NULL DEFAULT 0,
        reported_to_school INTEGER NOT NULL DEFAULT 0,
        reported_to_school_at TEXT DEFAULT NULL,
        disability        INTEGER DEFAULT 0,
        disability_type   TEXT,
        password_hash     TEXT,
        voted             INTEGER DEFAULT 0,
        big_six_voted     INTEGER DEFAULT 0,
        registration_date TEXT NOT NULL,
        created_at        TEXT DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (school_id) REFERENCES schools(school_id),
        FOREIGN KEY (dept_id)   REFERENCES departments(dept_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS elections (
        election_id         INTEGER PRIMARY KEY AUTOINCREMENT,
        election_name       TEXT NOT NULL,
        election_type       TEXT DEFAULT 'General',
        start_date          TEXT NOT NULL,
        end_date            TEXT NOT NULL,
        status              TEXT DEFAULT 'Upcoming',
        is_active           INTEGER DEFAULT 1,
        vote_session        TEXT DEFAULT 'none',
        applications_ever_opened INTEGER DEFAULT 0,
        session1_opened_at  TEXT DEFAULT NULL,
        session1_closed_at  TEXT DEFAULT NULL,
        session2_opened_at  TEXT DEFAULT NULL,
        session2_closed_at  TEXT DEFAULT NULL,
        created_at          TEXT DEFAULT CURRENT_TIMESTAMP
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS application_reopen_log (
        reopen_id   INTEGER PRIMARY KEY AUTOINCREMENT,
        election_id INTEGER NOT NULL,
        admin_name  TEXT NOT NULL,
        reason      TEXT NOT NULL,
        reopened_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (election_id) REFERENCES elections(election_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS positions (
        position_id         INTEGER PRIMARY KEY AUTOINCREMENT,
        election_id         INTEGER NOT NULL,
        position_name       TEXT NOT NULL,
        position_type       TEXT NOT NULL,
        school_id           INTEGER,
        dept_id             INTEGER,
        max_winners         INTEGER DEFAULT 1,
        min_year_required   INTEGER DEFAULT 2,
        min_grade_required  TEXT DEFAULT 'C',
        fee_cleared_required INTEGER DEFAULT 1,
        description         TEXT,
        FOREIGN KEY (election_id) REFERENCES elections(election_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS candidates (
        candidate_id         INTEGER PRIMARY KEY AUTOINCREMENT,
        student_id           INTEGER NOT NULL,
        position_id          INTEGER NOT NULL,
        campaign_statement   TEXT,
        passport_photo       TEXT,
        application_status   TEXT DEFAULT 'Pending',
        rejection_reason     TEXT,
        registrar_review_status TEXT DEFAULT 'Pending',
        registrar_review_reason TEXT,
        registrar_reviewed_at   TEXT,
        registrar_reviewed_by   TEXT,
        vice_chair_admission TEXT DEFAULT NULL,
        vice_chair_name      TEXT DEFAULT NULL,
        is_winner            INTEGER DEFAULT 0,
        applied_at           TEXT DEFAULT CURRENT_TIMESTAMP,
        approved_at          TEXT,
        FOREIGN KEY (student_id)  REFERENCES students(student_id),
        FOREIGN KEY (position_id) REFERENCES positions(position_id),
        UNIQUE (student_id, position_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS votes (
        vote_id      INTEGER PRIMARY KEY AUTOINCREMENT,
        voter_id     INTEGER NOT NULL,
        candidate_id INTEGER NOT NULL,
        position_id  INTEGER NOT NULL,
        election_id  INTEGER NOT NULL,
        vote_hash    TEXT NOT NULL,
        vote_session TEXT DEFAULT 'session1',
        is_spoilt    INTEGER DEFAULT 0,
        voted_at     TEXT DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (voter_id)    REFERENCES students(student_id),
        FOREIGN KEY (candidate_id) REFERENCES candidates(candidate_id),
        UNIQUE (voter_id, candidate_id)
    )");

    // vote_submissions tracks every ballot submission (valid or spoilt, including blank)
    $pdo->exec("CREATE TABLE IF NOT EXISTS vote_submissions (
        submission_id  INTEGER PRIMARY KEY AUTOINCREMENT,
        voter_id       INTEGER NOT NULL,
        position_id    INTEGER NOT NULL,
        election_id    INTEGER NOT NULL,
        vote_session   TEXT DEFAULT 'session1',
        vote_type      TEXT NOT NULL DEFAULT 'spoilt',
        selected_count INTEGER NOT NULL DEFAULT 0,
        voted_at       TEXT DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (voter_id)    REFERENCES students(student_id),
        UNIQUE (voter_id, position_id, election_id)
    )");

    // Add is_spoilt column to votes if it does not exist (migration for existing DBs)
    try { $pdo->exec("ALTER TABLE votes ADD COLUMN is_spoilt INTEGER DEFAULT 0"); } catch (Exception $e) {}

    $pdo->exec("CREATE TABLE IF NOT EXISTS vote_logs (
        log_id     INTEGER PRIMARY KEY AUTOINCREMENT,
        voter_id   INTEGER NOT NULL,
        action     TEXT NOT NULL,
        details    TEXT,
        ip_address TEXT,
        logged_at  TEXT DEFAULT CURRENT_TIMESTAMP
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS student_suspensions (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        admission_number TEXT NOT NULL,
        reason           TEXT,
        suspended_at     TEXT DEFAULT CURRENT_TIMESTAMP,
        lifted_at        TEXT NULL
    )");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_student_admission ON students(admission_number)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_student_school    ON students(school_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_student_dept      ON students(dept_id)");
    $pdo->exec('COMMIT');
}

// ── Data import ───────────────────────────────────────────────────────────────
function importData(PDO $pdo): void {
    if (!file_exists(SQL_DUMP)) return;
    $sql = file_get_contents(SQL_DUMP);
    foreach (['schools', 'departments', 'students'] as $table) {
        runInserts($pdo, $sql, $table);
    }
}

function runInserts(PDO $pdo, string $sql, string $table): void {
    $pattern = '/INSERT\s+INTO\s+`?' . preg_quote($table, '/') . '`?\s*\([^)]+\)\s*VALUES\s*([\s\S]*?);/i';
    preg_match_all($pattern, $sql, $matches);
    if (empty($matches[0])) return;
    $pdo->exec('BEGIN');
    foreach ($matches[0] as $insert) {
        $insert = str_replace('`', '', $insert);
        $insert = preg_replace('/^INSERT\s+INTO/i', 'INSERT OR IGNORE INTO', $insert, 1);
        try {
            $pdo->exec($insert);
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), 'UNIQUE constraint') === false) {
                error_log("Insert error ($table): " . $e->getMessage());
            }
        }
    }
    $pdo->exec('COMMIT');
}

function importSourceTable(PDO $pdo, string $sql, string $table): int {
    $pattern = '/INSERT\s+INTO\s+`?' . preg_quote($table, '/') . '`?\s*\([^)]+\)\s*VALUES\s*[\s\S]*?;/i';
    preg_match_all($pattern, $sql, $matches);
    if (empty($matches[0])) {
        throw new RuntimeException("No seed rows found for table {$table}.");
    }
    foreach ($matches[0] as $insert) {
        $insert = str_replace('`', '', $insert);
        $insert = preg_replace('/^INSERT\s+INTO/i', 'INSERT OR IGNORE INTO', $insert, 1);
        $pdo->exec($insert);
    }
    return count($matches[0]);
}

function extractSqlInsertBatches(string $sql, string $table): array {
    $pattern = '/INSERT\s+INTO\s+`?' . preg_quote($table, '/') . '`?\s*\(([^)]+)\)\s*VALUES\s*/i';
    preg_match_all($pattern, $sql, $matches, PREG_OFFSET_CAPTURE);
    $batches = [];

    foreach ($matches[0] as $index => $match) {
        $columns = trim($matches[1][$index][0]);
        $offset = $match[1] + strlen($match[0]);
        $rows = [];
        $depth = 0;
        $quote = null;
        $escaped = false;
        $rowStart = null;

        for ($i = $offset, $length = strlen($sql); $i < $length; $i++) {
            $char = $sql[$i];
            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === $quote) {
                    if ($quote === "'" && $i + 1 < $length && $sql[$i + 1] === "'") {
                        $i++;
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }

            if ($char === "'" || $char === '"') {
                $quote = $char;
            } elseif ($char === '(') {
                if ($depth === 0) $rowStart = $i;
                $depth++;
            } elseif ($char === ')') {
                $depth--;
                if ($depth === 0 && $rowStart !== null) {
                    $rows[] = substr($sql, $rowStart, $i - $rowStart + 1);
                    $rowStart = null;
                }
            } elseif ($char === ';' && $depth === 0) {
                break;
            }
        }

        if ($rows) {
            $batches[] = ['columns' => $columns, 'rows' => $rows];
        }
    }
    return $batches;
}

function splitSqlValueTuple(string $tuple): array {
    $tuple = trim($tuple);
    if (strlen($tuple) < 2 || $tuple[0] !== '(' || substr($tuple, -1) !== ')') {
        throw new RuntimeException('An academic result row has an invalid SQL value tuple.');
    }

    $body = substr($tuple, 1, -1);
    $values = [];
    $depth = 0;
    $quote = null;
    $escaped = false;
    $valueStart = 0;
    $length = strlen($body);

    for ($i = 0; $i < $length; $i++) {
        $char = $body[$i];
        if ($quote !== null) {
            if ($escaped) {
                $escaped = false;
            } elseif ($char === '\\') {
                $escaped = true;
            } elseif ($char === $quote) {
                if ($quote === "'" && $i + 1 < $length && $body[$i + 1] === "'") {
                    $i++;
                } else {
                    $quote = null;
                }
            }
            continue;
        }

        if ($char === "'" || $char === '"') {
            $quote = $char;
        } elseif ($char === '(') {
            $depth++;
        } elseif ($char === ')') {
            $depth--;
        } elseif ($char === ',' && $depth === 0) {
            $values[] = trim(substr($body, $valueStart, $i - $valueStart));
            $valueStart = $i + 1;
        }
    }
    $values[] = trim(substr($body, $valueStart));
    return $values;
}

function importAcademicData(PDO $pdo): void {
    $migrationId = 'academic-results-example-v1';
    $check = $pdo->prepare("SELECT 1 FROM schema_migrations WHERE migration_id = ?");
    $check->execute([$migrationId]);
    if ($check->fetchColumn()) return;

    if (!is_readable(SQL_DUMP)) {
        throw new RuntimeException('The configured academic data source is not readable.');
    }
    $sql = file_get_contents(SQL_DUMP);
    if ($sql === false) {
        throw new RuntimeException('Could not read the configured academic data source.');
    }

    $pdo->beginTransaction();
    try {
        $studentsBeforeImport = (int)$pdo->query("SELECT COUNT(*) FROM students")->fetchColumn();
        foreach (['schools', 'departments', 'students', 'grade_scale', 'academic_terms', 'course_units'] as $table) {
            importSourceTable($pdo, $sql, $table);
        }

        $resultBatches = extractSqlInsertBatches($sql, 'student_unit_results');
        if (!$resultBatches) {
            throw new RuntimeException('No seed rows found for academic table student_unit_results.');
        }

        $resultRowsImported = 0;
        $unmatchedStudentResults = 0;
        $studentExists = $pdo->prepare("SELECT 1 FROM students WHERE student_id = ? LIMIT 1");
        $termExists = $pdo->prepare("SELECT 1 FROM academic_terms WHERE term_id = ? LIMIT 1");
        $unitExists = $pdo->prepare("SELECT 1 FROM course_units WHERE course_unit_id = ? LIMIT 1");

        foreach ($resultBatches as $batch) {
            $columnNames = array_map(
                static fn(string $column): string => strtolower(trim($column, " `\t\n\r")),
                explode(',', $batch['columns'])
            );
            $columnList = str_replace('`', '', $batch['columns']);
            if (!preg_match('/^[a-zA-Z0-9_,\s]+$/', $columnList)) {
                throw new RuntimeException('The academic results source has an invalid column list.');
            }
            $studentIndex = array_search('student_id', $columnNames, true);
            $termIndex = array_search('term_id', $columnNames, true);
            $unitIndex = array_search('course_unit_id', $columnNames, true);
            if ($studentIndex === false || $termIndex === false || $unitIndex === false) {
                throw new RuntimeException('The academic results source is missing a required relationship column.');
            }

            foreach ($batch['rows'] as $tuple) {
                $values = splitSqlValueTuple($tuple);
                if (count($values) !== count($columnNames)) {
                    throw new RuntimeException('An academic result row does not match its source column count.');
                }
                $studentId = filter_var(trim($values[$studentIndex], "'\""), FILTER_VALIDATE_INT);
                $termId = filter_var(trim($values[$termIndex], "'\""), FILTER_VALIDATE_INT);
                $unitId = filter_var(trim($values[$unitIndex], "'\""), FILTER_VALIDATE_INT);
                if ($studentId === false || $termId === false || $unitId === false) {
                    throw new RuntimeException('An academic result row has an invalid relationship ID.');
                }

                $studentExists->execute([$studentId]);
                if (!$studentExists->fetchColumn()) {
                    $unmatchedStudentResults++;
                    continue;
                }
                $termExists->execute([$termId]);
                $unitExists->execute([$unitId]);
                if (!$termExists->fetchColumn() || !$unitExists->fetchColumn()) {
                    throw new RuntimeException('An academic result references a missing term or course unit.');
                }

                $resultRowsImported += $pdo->exec(
                    "INSERT OR IGNORE INTO student_unit_results ({$columnList}) VALUES {$tuple}"
                );
            }
        }

        if ((int)$pdo->query("SELECT COUNT(*) FROM student_unit_results WHERE result_status='Published'")->fetchColumn() === 0) {
            throw new RuntimeException('The academic source contained no unit results.');
        }

        $details = [
            'students_added' => max(0, (int)$pdo->query("SELECT COUNT(*) FROM students")->fetchColumn() - $studentsBeforeImport),
            'unit_result_rows_imported' => $resultRowsImported,
            'unmatched_student_result_rows' => $unmatchedStudentResults,
            'published_synthetic_demo_rows' => (int)$pdo->query("SELECT COUNT(*) FROM student_unit_results WHERE result_status='Published' AND mark_source='SyntheticDemo'")->fetchColumn(),
            'published_letter_only_rows' => (int)$pdo->query("SELECT COUNT(*) FROM student_unit_results WHERE result_status='Published' AND mark_source='LetterOnly'")->fetchColumn(),
        ];
        $mark = $pdo->prepare("INSERT INTO schema_migrations (migration_id, details) VALUES (?, ?)");
        $mark->execute([$migrationId, json_encode($details, JSON_THROW_ON_ERROR)]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function getAcademicImportStatus(PDO $pdo): array {
    $stmt = $pdo->prepare("SELECT details FROM schema_migrations WHERE migration_id = ? LIMIT 1");
    $stmt->execute(['academic-results-example-v1']);
    $details = $stmt->fetchColumn();
    $decoded = is_string($details) ? json_decode($details, true) : null;
    $decoded = is_array($decoded) ? $decoded : [];

    $demoStmt = $pdo->prepare("SELECT details FROM schema_migrations WHERE migration_id = ? LIMIT 1");
    $demoStmt->execute(['demo-transcripts-v1']);
    $demoDetails = $demoStmt->fetchColumn();
    $demoDecoded = is_string($demoDetails) ? json_decode($demoDetails, true) : null;

    $decoded['demo_transcripts'] = is_array($demoDecoded) ? $demoDecoded : [];
    $decoded['published_synthetic_demo_rows'] = (int)$pdo->query("
        SELECT COUNT(*) FROM student_unit_results
        WHERE result_status='Published' AND mark_source='SyntheticDemo'
    ")->fetchColumn();
    $decoded['students_without_published_results'] = (int)$pdo->query("
        SELECT COUNT(*) FROM student_academic_averages
        WHERE published_unit_count=0
    ")->fetchColumn();
    return $decoded;
}

function generateDemoTranscripts(PDO $pdo): void {
    $migrationId = 'demo-transcripts-v1';
    $check = $pdo->prepare("SELECT 1 FROM schema_migrations WHERE migration_id = ? LIMIT 1");
    $check->execute([$migrationId]);
    if ($check->fetchColumn()) return;

    $terms = $pdo->query("
        SELECT t.term_id, t.academic_year, t.semester_number, t.starts_on, t.ends_on,
               COUNT(r.result_id) AS published_result_count
        FROM academic_terms t
        LEFT JOIN student_unit_results r
               ON r.term_id=t.term_id AND r.result_status='Published'
        GROUP BY t.term_id
        ORDER BY t.starts_on, t.semester_number, t.term_id
    ")->fetchAll(PDO::FETCH_ASSOC);
    if (!$terms) {
        throw new RuntimeException('Cannot generate demo transcripts without academic terms.');
    }

    $yearIndexes = [];
    $maxSemestersByYear = [];
    $currentYearIndex = -1;
    $currentSemester = 0;
    foreach ($terms as $term) {
        $year = (string)$term['academic_year'];
        if (!array_key_exists($year, $yearIndexes)) {
            $yearIndexes[$year] = count($yearIndexes);
        }
        $maxSemestersByYear[$year] = max(
            $maxSemestersByYear[$year] ?? 0,
            (int)$term['semester_number']
        );
        if ((int)$term['published_result_count'] > 0) {
            $yearIndex = $yearIndexes[$year];
            if ($yearIndex > $currentYearIndex) {
                $currentYearIndex = $yearIndex;
                $currentSemester = (int)$term['semester_number'];
            } elseif ($yearIndex === $currentYearIndex) {
                $currentSemester = max($currentSemester, (int)$term['semester_number']);
            }
        }
    }

    if ($currentYearIndex < 0) {
        $today = date('Y-m-d');
        foreach ($terms as $term) {
            if ($term['starts_on'] <= $today) {
                $currentYearIndex = $yearIndexes[(string)$term['academic_year']];
                $currentSemester = max($currentSemester, (int)$term['semester_number']);
            }
        }
    }
    if ($currentYearIndex < 0) {
        throw new RuntimeException('Cannot determine the current academic year for demo transcript generation.');
    }

    $students = $pdo->query("
        SELECT student_id, dept_id, year_of_study, semester
        FROM students
        ORDER BY student_id
    ")->fetchAll(PDO::FETCH_ASSOC);
    if (!$students) {
        throw new RuntimeException('Cannot generate demo transcripts without students.');
    }

    $unitStmt = $pdo->prepare("
        SELECT course_unit_id
        FROM course_units
        WHERE dept_id = ? AND study_year = ? AND semester_number = ?
        ORDER BY course_unit_id
    ");
    $insert = $pdo->prepare("
        INSERT OR IGNORE INTO student_unit_results
            (student_id, term_id, course_unit_id, letter_grade, mark_percent,
             mark_source, result_status, published_at)
        VALUES (?, ?, ?, ?, ?, 'SyntheticDemo', 'Published', ?)
    ");

    $rowsAdded = 0;
    $coveredTerms = [];
    $coveredStudents = [];
    $pdo->beginTransaction();
    try {
        foreach ($students as $student) {
            $studentId = (int)$student['student_id'];
            $departmentId = (int)$student['dept_id'];
            $currentStudyYear = max(1, (int)$student['year_of_study']);
            $studentSemesterLimit = max(1, min(
                $currentSemester,
                (int)($student['semester'] ?: $currentSemester)
            ));
            $abilityHash = hexdec(substr(hash('sha256', 'demo-student:' . $studentId), 0, 8));
            $studentAbility = 30 + ($abilityHash % 6001) / 100;

            foreach ($terms as $term) {
                $academicYear = (string)$term['academic_year'];
                $yearIndex = $yearIndexes[$academicYear];
                if ($yearIndex > $currentYearIndex) continue;

                $studyYear = $currentStudyYear - ($currentYearIndex - $yearIndex);
                if ($studyYear < 1 || $studyYear > $currentStudyYear) continue;

                $semester = (int)$term['semester_number'];
                $semesterLimit = $yearIndex === $currentYearIndex
                    ? $studentSemesterLimit
                    : $maxSemestersByYear[$academicYear];
                if ($semester > $semesterLimit) continue;

                $unitStmt->execute([$departmentId, $studyYear, $semester]);
                $units = $unitStmt->fetchAll(PDO::FETCH_COLUMN);
                if (!$units) continue;

                $coveredTerms[(int)$term['term_id']] = true;
                $coveredStudents[$studentId] = true;
                $publishedAt = (string)$term['ends_on'] . ' 23:59:59';
                foreach ($units as $unitId) {
                    $unitHash = hexdec(substr(
                        hash('sha256', "demo-score:{$studentId}:{$term['term_id']}:{$unitId}"),
                        0,
                        8
                    ));
                    $variation = ($unitHash % 2401) / 100 - 12;
                    $mark = round(max(0, min(100, $studentAbility + $variation)), 2);
                    $grade = $mark >= 70 ? 'A'
                        : ($mark >= 60 ? 'B'
                        : ($mark >= 50 ? 'C'
                        : ($mark >= 40 ? 'D' : 'F')));
                    $insert->execute([
                        $studentId,
                        (int)$term['term_id'],
                        (int)$unitId,
                        $grade,
                        $mark,
                        $publishedAt,
                    ]);
                    $rowsAdded += $insert->rowCount();
                }
            }
        }

        $studentsWithoutResults = (int)$pdo->query("
            SELECT COUNT(*) FROM student_academic_averages
            WHERE published_unit_count=0
        ")->fetchColumn();
        if ($studentsWithoutResults > 0) {
            throw new RuntimeException(
                "Demo transcript generation left {$studentsWithoutResults} students without published unit results."
            );
        }

        $currentAcademicYear = array_search($currentYearIndex, $yearIndexes, true);
        $details = [
            'rows_added' => $rowsAdded,
            'students_covered' => count($coveredStudents),
            'students_total' => count($students),
            'terms_covered' => count($coveredTerms),
            'current_academic_year' => $currentAcademicYear === false ? null : $currentAcademicYear,
            'current_semester' => $currentSemester,
        ];
        $mark = $pdo->prepare("INSERT INTO schema_migrations (migration_id, details) VALUES (?, ?)");
        $mark->execute([$migrationId, json_encode($details, JSON_THROW_ON_ERROR)]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// ── Post-import config updates ────────────────────────────────────────────────
function applyConfigUpdates(PDO $pdo): void {
    $colors    = getSchoolColorMap();

    $shortNames = [
        'ENG' => 'Engineering & Technology',
        'EDU' => 'Education',
        'HUM' => 'Humanities & Social Sciences',
        'SCC' => 'Science & Computing',
        'AEM' => 'Agriculture & Natural Resources',
        'LAW' => 'Law',
        'HLT' => 'Health Sciences',
        'BUS' => 'Business & Economics',
    ];

    $pdo->exec('BEGIN');
    foreach ($colors as $code => $color) {
        $sn = $shortNames[$code] ?? $code;
        $pdo->exec("UPDATE schools SET color = '$color', short_name = '$sn' WHERE school_code = '$code'");
    }
    $pdo->exec('COMMIT');

    seedElection($pdo);
}

function syncSekuSchoolDepartmentCatalog(PDO $pdo): void {
    $migrationId = 'seku-school-department-catalog-2026-v1';
    $migrationCheck = $pdo->prepare("SELECT 1 FROM schema_migrations WHERE migration_id=? LIMIT 1");
    $migrationCheck->execute([$migrationId]);
    if ($migrationCheck->fetchColumn()) return;

    $schoolPlan = [
        'BUS' => [
            'name' => 'School of Business and Economics',
            'short' => 'Business & Economics',
            'color' => '#d97706',
            'duration' => 4,
            'order' => 1,
            'source_codes' => ['BUS'],
        ],
        'HUM' => [
            'name' => 'School of Humanities and Social Sciences',
            'short' => 'Humanities & Social Sciences',
            'color' => '#7c3aed',
            'duration' => 4,
            'order' => 2,
            'source_codes' => ['HUM', 'SOC'],
        ],
        'EDU' => [
            'name' => 'School of Education',
            'short' => 'Education',
            'color' => '#059669',
            'duration' => 4,
            'order' => 3,
            'source_codes' => ['EDU'],
        ],
        'SCC' => [
            'name' => 'School of Science and Computing',
            'short' => 'Science & Computing',
            'color' => '#0891b2',
            'duration' => 4,
            'order' => 4,
            'source_codes' => ['SCC', 'ACT', 'CIT', 'PHY'],
        ],
        'AEM' => [
            'name' => 'School of Agriculture, Environment, Water and Natural Resource Management',
            'short' => 'Agriculture & Natural Resources',
            'color' => '#16a34a',
            'duration' => 4,
            'order' => 5,
            'source_codes' => ['AEM', 'AGR', 'ENV'],
        ],
        'ENG' => [
            'name' => 'School of Engineering and Technology',
            'short' => 'Engineering & Technology',
            'color' => '#2563eb',
            'duration' => 5,
            'order' => 6,
            'source_codes' => ['ENG'],
        ],
        'HLT' => [
            'name' => 'School of Health Sciences',
            'short' => 'Health Sciences',
            'color' => '#dc2626',
            'duration' => 4,
            'order' => 7,
            'source_codes' => ['HLT'],
        ],
        'LAW' => [
            'name' => 'School of Law',
            'short' => 'Law',
            'color' => '#475569',
            'duration' => 5,
            'order' => 8,
            'source_codes' => ['LAW'],
        ],
    ];

    $departmentPlan = [
        ['prefix' => 'D117', 'school' => 'BUS', 'name' => 'Department of Economics and Statistics', 'sort' => 10],
        ['prefix' => 'D119', 'school' => 'BUS', 'name' => 'Department of Management Science', 'sort' => 20],
        ['prefix' => 'D120', 'school' => 'BUS', 'name' => 'Department of Business and Entrepreneurship', 'sort' => 30],
        ['prefix' => 'D115', 'school' => 'BUS', 'name' => 'Department of Kitui Campus', 'sort' => 90],
        ['prefix' => 'W115', 'school' => 'BUS', 'name' => 'Department of Business Studies (WOTE)', 'sort' => 91],

        ['prefix' => 'C113', 'school' => 'HUM', 'name' => 'Department of Sociology, Anthropology and Community Development', 'sort' => 10],
        ['prefix' => 'C111', 'school' => 'HUM', 'name' => 'Department of Linguistics, Languages and Literature', 'sort' => 20],
        ['prefix' => 'C115', 'school' => 'HUM', 'name' => 'Department of History and Religious Studies', 'sort' => 30],

        ['prefix' => 'E121', 'school' => 'EDU', 'name' => 'Department of Education Administration and Planning', 'sort' => 10],
        ['prefix' => 'E122', 'school' => 'EDU', 'name' => 'Department of Education Psychology', 'sort' => 20],
        ['prefix' => 'E123', 'school' => 'EDU', 'name' => 'Department of Education Foundations', 'sort' => 30],
        ['prefix' => 'E124', 'school' => 'EDU', 'name' => 'Department of Education Communication and Technology', 'sort' => 40],
        ['prefix' => 'W121', 'school' => 'EDU', 'name' => 'Department of Education Arts (WOTE)', 'sort' => 90],
        ['prefix' => 'W122', 'school' => 'EDU', 'name' => 'Department of Education Science (WOTE)', 'sort' => 91],

        ['prefix' => 'I113', 'school' => 'SCC', 'name' => 'Department of Life Sciences', 'sort' => 10],
        ['prefix' => 'I112', 'school' => 'SCC', 'name' => 'Department of Mathematics and Actuarial Sciences', 'sort' => 20],
        ['prefix' => 'I130', 'school' => 'SCC', 'name' => 'Department of Physical Sciences', 'sort' => 30],
        ['prefix' => 'G128', 'school' => 'SCC', 'name' => 'Department of Science and Computing', 'sort' => 40],

        ['prefix' => 'C106', 'school' => 'AEM', 'name' => 'Department of Hydrology and Aquatic Science', 'sort' => 10],
        ['prefix' => 'B109', 'school' => 'AEM', 'name' => 'Department of Environmental Science and Land Resource Management', 'sort' => 20],
        ['prefix' => 'D108', 'school' => 'AEM', 'name' => 'Department of Geology and Meteorology', 'sort' => 30],
        ['prefix' => 'A107', 'school' => 'AEM', 'name' => 'Department of Agricultural Sciences', 'sort' => 40],

        ['prefix' => 'K151', 'school' => 'ENG', 'name' => 'Department of Clothing and Textile Engineering', 'sort' => 10],
        ['prefix' => 'K155', 'school' => 'ENG', 'name' => 'Department of Agricultural and Biosystems Engineering', 'sort' => 20],
        ['prefix' => 'K153', 'school' => 'ENG', 'name' => 'Department of Electrical, Electronics and Information Engineering', 'sort' => 30],
        ['prefix' => 'K152', 'school' => 'ENG', 'name' => 'Department of Civil, Construction and Environmental Engineering', 'sort' => 40],
        ['prefix' => 'K154', 'school' => 'ENG', 'name' => 'Department of Mechanical and Manufacturing Engineering', 'sort' => 50],

        ['prefix' => 'H144', 'school' => 'HLT', 'name' => 'Department of Nursing Sciences', 'sort' => 10, 'tri_semester' => 1],
        ['prefix' => 'H103', 'school' => 'HLT', 'name' => 'Department of Food Science, Nutrition and Technology', 'sort' => 20],
        ['prefix' => 'H128', 'school' => 'HLT', 'name' => 'Department of Public Health', 'sort' => 30],
        ['prefix' => 'H148', 'school' => 'HLT', 'name' => 'Department of Medical Laboratory Sciences', 'sort' => 40],
        ['prefix' => 'H152', 'school' => 'HLT', 'name' => 'Department of Health Records', 'sort' => 50],

        ['prefix' => 'L161', 'school' => 'LAW', 'name' => 'Department of Commercial Law', 'sort' => 10],
    ];

    $sourceSchools = [];
    foreach ($pdo->query("SELECT school_id, school_code FROM schools")->fetchAll() as $row) {
        $sourceSchools[(string)$row['school_code']] = (int)$row['school_id'];
    }
    if (!$sourceSchools) {
        $insertSchool = $pdo->prepare("INSERT INTO schools
            (school_name, school_code, short_name, color, duration_years, description, is_active, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, 1, ?)");
        foreach ($schoolPlan as $code => $config) {
            $insertSchool->execute([
                $config['name'],
                $code,
                $config['short'],
                $config['color'],
                $config['duration'],
                'SEKU ' . $config['name'],
                $config['order'],
            ]);
            $sourceSchools[$code] = (int)$pdo->lastInsertId();
        }
    }
    $schoolIds = [];
    foreach ($schoolPlan as $newCode => $config) {
        foreach ($config['source_codes'] as $sourceCode) {
            if (isset($sourceSchools[$sourceCode])) {
                $schoolIds[$newCode] = $sourceSchools[$sourceCode];
                break;
            }
        }
        if (!isset($schoolIds[$newCode])) {
            throw new RuntimeException("Cannot find an existing school row for {$newCode}; catalog migration was not applied.");
        }
    }

    $departmentIds = [];
    foreach ($pdo->query("SELECT dept_id, admission_prefix FROM departments")->fetchAll() as $row) {
        $departmentIds[(string)$row['admission_prefix']] = (int)$row['dept_id'];
    }
    // Preserve the existing ICT department row when its official prefix changes.
    if (!isset($departmentIds['G128']) && isset($departmentIds['G126'])) {
        $departmentIds['G128'] = $departmentIds['G126'];
    }
    $mergePrefixes = [
        'C112' => 'C113',
        'C114' => 'C113',
        'I114' => 'I112',
        'G126' => 'G128',
        'G127' => 'G128',
        'C076' => 'B109',
    ];
    $mergeIds = [];
    foreach ($mergePrefixes as $sourcePrefix => $targetPrefix) {
        if (
            isset($departmentIds[$sourcePrefix], $departmentIds[$targetPrefix]) &&
            $departmentIds[$sourcePrefix] !== $departmentIds[$targetPrefix]
        ) {
            $mergeIds[$departmentIds[$sourcePrefix]] = $departmentIds[$targetPrefix];
        }
    }

    if ($mergeIds) {
        $placeholders = implode(',', array_fill(0, count($mergeIds), '?'));
        $sourceIds = array_keys($mergeIds);
        foreach ([
            'candidates' => "SELECT COUNT(*) FROM candidates c JOIN positions p ON p.position_id=c.position_id WHERE p.dept_id IN ({$placeholders})",
            'votes' => "SELECT COUNT(*) FROM votes v JOIN positions p ON p.position_id=v.position_id WHERE p.dept_id IN ({$placeholders})",
            'vote_submissions' => "SELECT COUNT(*) FROM vote_submissions vs JOIN positions p ON p.position_id=vs.position_id WHERE p.dept_id IN ({$placeholders})",
        ] as $table => $query) {
            $usage = $pdo->prepare($query);
            $usage->execute($sourceIds);
            if ((int)$usage->fetchColumn() > 0) {
                throw new RuntimeException("Cannot merge legacy departments while {$table} records reference them. No catalog changes were made.");
            }
        }
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE schools SET is_active=0");
        $pdo->exec("UPDATE departments SET is_active=0");

        $updateSchool = $pdo->prepare("UPDATE schools
            SET school_name=?, school_code=?, short_name=?, color=?, duration_years=?,
                description=?, is_active=1, sort_order=?
            WHERE school_id=?");
        foreach ($schoolPlan as $code => $config) {
            $updateSchool->execute([
                $config['name'],
                $code,
                $config['short'],
                $config['color'],
                $config['duration'],
                'SEKU ' . $config['name'],
                $config['order'],
                $schoolIds[$code],
            ]);
        }

        $updateDepartment = $pdo->prepare("UPDATE departments
            SET school_id=?, dept_name=?, dept_code=?, winners_count=3, tri_semester=?,
                is_active=1, sort_order=?
            WHERE dept_id=?");
        $insertDepartment = $pdo->prepare("INSERT INTO departments
            (school_id, dept_name, dept_code, admission_prefix, winners_count, tri_semester, is_active, sort_order)
            VALUES (?, ?, ?, ?, 3, ?, 1, ?)");

        foreach ($departmentPlan as $department) {
            $prefix = $department['prefix'];
            $schoolId = $schoolIds[$department['school']];
            $triSemester = (int)($department['tri_semester'] ?? 0);
            if (isset($departmentIds[$prefix])) {
                $deptId = $departmentIds[$prefix];
                $updateDepartment->execute([
                    $schoolId,
                    $department['name'],
                    $prefix,
                    $triSemester,
                    $department['sort'],
                    $deptId,
                ]);
            } else {
                $insertDepartment->execute([
                    $schoolId,
                    $department['name'],
                    $prefix,
                    $prefix,
                    $triSemester,
                    $department['sort'],
                ]);
                $deptId = (int)$pdo->lastInsertId();
                $departmentIds[$prefix] = $deptId;
            }
        }

        $mergeDepartment = $pdo->prepare("UPDATE students SET dept_id=? WHERE dept_id=?");
        $mergeCourseUnits = $pdo->prepare("UPDATE course_units SET dept_id=? WHERE dept_id=?");
        $updateLegacySchool = $pdo->prepare("UPDATE departments SET school_id=? WHERE dept_id=?");
        foreach ($mergeIds as $sourceId => $targetId) {
            $mergeDepartment->execute([$targetId, $sourceId]);
            $mergeCourseUnits->execute([$targetId, $sourceId]);
            $targetSchool = $pdo->prepare("SELECT school_id FROM departments WHERE dept_id=?");
            $targetSchool->execute([$targetId]);
            $updateLegacySchool->execute([(int)$targetSchool->fetchColumn(), $sourceId]);
        }

        $inactiveStudents = (int)$pdo->query("SELECT COUNT(*) FROM students s
            JOIN departments d ON d.dept_id=s.dept_id
            WHERE d.is_active=0")->fetchColumn();
        if ($inactiveStudents > 0) {
            throw new RuntimeException("Catalog migration found {$inactiveStudents} students still linked to a department outside the approved list. No catalog changes were committed.");
        }

        $pdo->exec("UPDATE students
            SET school_id=(SELECT d.school_id FROM departments d WHERE d.dept_id=students.dept_id)
            WHERE EXISTS (SELECT 1 FROM departments d WHERE d.dept_id=students.dept_id AND d.is_active=1)");

        $inactivePositions = $pdo->query("SELECT p.position_id
            FROM positions p
            JOIN departments d ON d.dept_id=p.dept_id
            WHERE p.position_type='Delegate' AND d.is_active=0")->fetchAll(PDO::FETCH_COLUMN);
        if ($inactivePositions) {
            $placeholders = implode(',', array_fill(0, count($inactivePositions), '?'));
            foreach ([
                "SELECT COUNT(*) FROM candidates WHERE position_id IN ({$placeholders})",
                "SELECT COUNT(*) FROM votes WHERE position_id IN ({$placeholders})",
                "SELECT COUNT(*) FROM vote_submissions WHERE position_id IN ({$placeholders})",
            ] as $query) {
                $references = $pdo->prepare($query);
                $references->execute($inactivePositions);
                if ((int)$references->fetchColumn() > 0) {
                    throw new RuntimeException('Legacy delegate positions have election records and cannot be removed safely. No catalog changes were committed.');
                }
            }
            $deletePositions = $pdo->prepare("DELETE FROM positions WHERE position_id IN ({$placeholders})");
            $deletePositions->execute($inactivePositions);
        }

        $activeDepartments = $pdo->query("SELECT dept_id, school_id, dept_name, winners_count
            FROM departments WHERE is_active=1 ORDER BY school_id, sort_order")->fetchAll();
        $elections = $pdo->query("SELECT election_id FROM elections ORDER BY election_id")->fetchAll(PDO::FETCH_COLUMN);
        $findPosition = $pdo->prepare("SELECT position_id FROM positions
            WHERE election_id=? AND position_type='Delegate' AND dept_id=? ORDER BY position_id LIMIT 1");
        $updatePosition = $pdo->prepare("UPDATE positions
            SET position_name=?, school_id=?, max_winners=3
            WHERE election_id=? AND position_type='Delegate' AND dept_id=?");
        $insertPosition = $pdo->prepare("INSERT INTO positions
            (election_id, position_name, position_type, school_id, dept_id, max_winners, min_year_required, min_grade_required)
            VALUES (?, ?, 'Delegate', ?, ?, 3, 2, 'C')");
        foreach ($elections as $electionId) {
            foreach ($activeDepartments as $department) {
                $positionName = $department['dept_name'] . ' Delegate';
                $updatePosition->execute([
                    $positionName,
                    $department['school_id'],
                    $electionId,
                    $department['dept_id'],
                ]);
                if ($updatePosition->rowCount() === 0) {
                    $findPosition->execute([$electionId, $department['dept_id']]);
                    if (!$findPosition->fetchColumn()) {
                        $insertPosition->execute([
                            $electionId,
                            $positionName,
                            $department['school_id'],
                            $department['dept_id'],
                        ]);
                    }
                }
            }
        }

        $pdo->prepare("INSERT INTO schema_migrations (migration_id, details)
            VALUES (?, ?)")
            ->execute([
                $migrationId,
                json_encode([
                    'active_schools' => 8,
                    'active_departments' => count($departmentPlan),
                    'winning_delegates_per_department' => 3,
                    'campus_departments_included' => ['Kitui', 'WOTE'],
                ], JSON_UNESCAPED_SLASHES),
            ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// ── Keep ICT's official catalog prefix current without rewriting student IDs ──
function syncIctAdmissionPrefixG128(PDO $pdo): void {
    $migrationId = 'seku-ict-admission-prefix-g128-v1';
    $check = $pdo->prepare("SELECT 1 FROM schema_migrations WHERE migration_id=?");
    $check->execute([$migrationId]);
    if ($check->fetchColumn()) return;

    $legacyStmt = $pdo->prepare("SELECT dept_id, dept_name FROM departments WHERE admission_prefix='G126' LIMIT 1");
    $legacyStmt->execute();
    $legacy = $legacyStmt->fetch();
    $targetStmt = $pdo->prepare("SELECT dept_id, dept_name FROM departments WHERE admission_prefix='G128' LIMIT 1");
    $targetStmt->execute();
    $target = $targetStmt->fetch();

    $acceptedIctNames = ['Department of ICT', 'Department of Science and Computing'];
    if ($legacy && !in_array(trim((string)$legacy['dept_name']), $acceptedIctNames, true)) {
        throw new RuntimeException('G126 is not the expected computing department; refusing to change an unrelated department prefix.');
    }
    if ($target && !in_array(trim((string)$target['dept_name']), $acceptedIctNames, true)) {
        throw new RuntimeException('G128 is already assigned to a different department; refusing to overwrite it.');
    }
    if ($legacy && $target && (int)$legacy['dept_id'] !== (int)$target['dept_id']) {
        throw new RuntimeException('Both G126 and G128 ICT records exist. Resolve the duplicate department records before changing the prefix.');
    }
    if (!$legacy && !$target) {
        // An empty/unseeded database has no catalog row to migrate yet.
        return;
    }

    $pdo->beginTransaction();
    try {
        if ($legacy && !$target) {
            $update = $pdo->prepare("UPDATE departments SET admission_prefix='G128', dept_code='G128' WHERE dept_id=?");
            $update->execute([(int)$legacy['dept_id']]);
        }
        $pdo->prepare("INSERT INTO schema_migrations (migration_id, details) VALUES (?, ?)")
            ->execute([
                $migrationId,
                json_encode([
                    'department' => 'Department of Science and Computing',
                    'catalog_prefix' => 'G128',
                    'existing_admission_numbers_preserved' => true,
                ], JSON_UNESCAPED_SLASHES),
            ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function syncScienceAndComputingDepartmentName(PDO $pdo): void {
    $migrationId = 'seku-ict-department-science-computing-v1';
    $check = $pdo->prepare("SELECT 1 FROM schema_migrations WHERE migration_id=? LIMIT 1");
    $check->execute([$migrationId]);
    if ($check->fetchColumn()) return;

    $departmentStmt = $pdo->prepare("SELECT dept_id FROM departments
        WHERE admission_prefix='G128' OR dept_code='G128'
        ORDER BY CASE WHEN admission_prefix='G128' THEN 0 ELSE 1 END
        LIMIT 1");
    $departmentStmt->execute();
    $departmentId = (int)$departmentStmt->fetchColumn();
    if ($departmentId <= 0) return;

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE departments
            SET dept_name='Department of Science and Computing', dept_code='G128'
            WHERE dept_id=?")
            ->execute([$departmentId]);
        $pdo->prepare("UPDATE positions
            SET position_name='Department of Science and Computing Delegate'
            WHERE dept_id=? AND position_type='Delegate'")
            ->execute([$departmentId]);
        $pdo->prepare("INSERT INTO schema_migrations (migration_id, details) VALUES (?, ?)")
            ->execute([
                $migrationId,
                json_encode([
                    'department' => 'Department of Science and Computing',
                    'catalog_prefix' => 'G128',
                    'historical_admission_numbers_preserved' => true,
                ], JSON_UNESCAPED_SLASHES),
            ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// ── Session 1 delegate ballots: each candidate appears on their own department ballot only ──
function ensureSchoolwideSessionOneBallotSchema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS candidate_ballot_positions (
        candidate_id INTEGER NOT NULL,
        position_id INTEGER NOT NULL,
        election_id INTEGER NOT NULL,
        is_winner INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (candidate_id, position_id),
        FOREIGN KEY (candidate_id) REFERENCES candidates(candidate_id) ON DELETE CASCADE,
        FOREIGN KEY (position_id) REFERENCES positions(position_id) ON DELETE CASCADE,
        FOREIGN KEY (election_id) REFERENCES elections(election_id) ON DELETE CASCADE
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_candidate_ballot_position
        ON candidate_ballot_positions(position_id, is_winner)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_candidate_ballot_election
        ON candidate_ballot_positions(election_id, candidate_id)");

    $migrations = [
        'schoolwide-session1-delegate-ballots-v1' => ['scope' => 'same-school Session 1 delegate positions'],
        'department-only-session1-delegate-ballots-v2' => ['scope' => 'home-department Session 1 delegate position only'],
    ];
    $check = $pdo->prepare("SELECT 1 FROM schema_migrations WHERE migration_id=?");
    foreach ($migrations as $migrationId => $details) {
        $check->execute([$migrationId]);
        if ($check->fetchColumn()) continue;

        $pdo->beginTransaction();
        try {
            syncCandidateBallotPositions($pdo);
            $pdo->prepare("INSERT INTO schema_migrations (migration_id, details) VALUES (?, ?)")
                ->execute([$migrationId, json_encode($details, JSON_UNESCAPED_SLASHES)]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

function syncCandidateBallotPositions(PDO $pdo, ?int $candidateId = null): void {
    $candidateFilter = $candidateId !== null ? 'AND c.candidate_id = ?' : '';

    // A delegate belongs to their own department ballot only. Remove any entry
    // that placed them on another department's ballot.
    $cleanup = $pdo->prepare("
        DELETE FROM candidate_ballot_positions
        WHERE EXISTS (
            SELECT 1
            FROM candidates c
            JOIN positions home_position ON home_position.position_id = c.position_id
            WHERE c.candidate_id = candidate_ballot_positions.candidate_id
              AND home_position.position_type = 'Delegate'
              AND candidate_ballot_positions.position_id <> c.position_id
              {$candidateFilter}
        )
    ");
    $cleanup->execute($candidateId !== null ? [$candidateId] : []);

    $stmt = $pdo->prepare("
        INSERT OR IGNORE INTO candidate_ballot_positions (candidate_id, position_id, election_id)
        SELECT c.candidate_id, home_position.position_id, home_position.election_id
        FROM candidates c
        JOIN positions home_position
          ON home_position.position_id = c.position_id
         AND home_position.position_type = 'Delegate'
        JOIN departments home_department
          ON home_department.dept_id = home_position.dept_id
         AND home_department.is_active = 1
        WHERE 1=1 {$candidateFilter}
    ");
    $stmt->execute($candidateId !== null ? [$candidateId] : []);
}

// ── Seed active election + per-dept delegate positions ────────────────────────
function seedElection(PDO $pdo): void {
    if ((int)$pdo->query("SELECT COUNT(*) FROM elections")->fetchColumn() > 0) return;

    $academicYear = getCurrentElectionAcademicYear();
    $insert = $pdo->prepare("INSERT INTO elections
        (election_name, election_type, start_date, end_date, status, is_active, vote_session, applications_open, applications_ever_opened)
        VALUES (?, 'General', datetime('now', '-2 days'), datetime('now', '+30 days'), 'Active', 1, 'none', 1, 1)");
    $insert->execute(["SEKU Students Council Elections {$academicYear}"]);
    $eid = (int)$pdo->lastInsertId();

    $bigSix = [
        'Chairperson', 'Secretary General',
        'Treasurer / Finance Secretary', 'Academic Secretary',
        'Social Welfare Secretary', 'Satellite Representative',
    ];
    $bs = $pdo->prepare("INSERT INTO positions
        (election_id,position_name,position_type,school_id,dept_id,max_winners,min_year_required,min_grade_required)
        VALUES (?,?,'Big Six',NULL,NULL,1,2,'C')");
    foreach ($bigSix as $name) { $bs->execute([$eid, $name]); }

    $depts = $pdo->query("SELECT dept_id, school_id, dept_name, winners_count FROM departments
        WHERE is_active=1 ORDER BY sort_order, dept_name")->fetchAll();
    $dp = $pdo->prepare("INSERT INTO positions
        (election_id,position_name,position_type,school_id,dept_id,max_winners,min_year_required,min_grade_required)
        VALUES (?,?,'Delegate',?,?,?,2,'C')");
    foreach ($depts as $d) {
        $max = (int)($d['winners_count'] ?: 3);
        $dp->execute([$eid, $d['dept_name'] . ' Delegate', $d['school_id'], $d['dept_id'], $max]);
    }
}

// ── Compute winning delegates when Session 1 closes ──────────────────────────
function computeWinningDelegates(PDO $pdo, int $electionId): void {
    syncCandidateBallotPositions($pdo);

    $resetCandidates = $pdo->prepare("
        UPDATE candidates SET is_winner = 0
        WHERE candidate_id IN (
            SELECT c.candidate_id FROM candidates c
            JOIN positions home_position ON home_position.position_id=c.position_id
            WHERE home_position.election_id=? AND home_position.position_type='Delegate'
        )
    ");
    $resetCandidates->execute([$electionId]);
    $resetBallotWinners = $pdo->prepare("
        UPDATE candidate_ballot_positions SET is_winner=0 WHERE election_id=?
    ");
    $resetBallotWinners->execute([$electionId]);

    $positions = $pdo->prepare("SELECT position_id, max_winners FROM positions
        WHERE election_id = ? AND position_type = 'Delegate'");
    $positions->execute([$electionId]);

    $candVotes = $pdo->prepare("
        SELECT c.candidate_id, s.gender, COUNT(v.vote_id) AS vote_count
        FROM candidate_ballot_positions ballot_candidate
        JOIN candidates c ON c.candidate_id = ballot_candidate.candidate_id
        JOIN students s ON s.student_id = c.student_id
        LEFT JOIN votes v ON v.candidate_id = c.candidate_id
            AND v.position_id = ballot_candidate.position_id
            AND v.election_id = ballot_candidate.election_id
            AND v.vote_session = 'session1'
            AND (v.is_spoilt IS NULL OR v.is_spoilt = 0)
        WHERE ballot_candidate.position_id = ?
          AND ballot_candidate.election_id = ?
          AND c.application_status = 'Approved'
        GROUP BY c.candidate_id
        ORDER BY vote_count DESC, c.candidate_id ASC
    ");

    $markWinner = $pdo->prepare("
        UPDATE candidate_ballot_positions SET is_winner=1
        WHERE candidate_id=? AND position_id=? AND election_id=?
    ");

    $pdo->exec('BEGIN');
    try {
        foreach ($positions->fetchAll() as $pos) {
            $candVotes->execute([(int)$pos['position_id'], $electionId]);
            $ranked = $candVotes->fetchAll();
            $maxW   = (int)$pos['max_winners'];

            // Apply the existing third-seat gender rule independently to each
            // department ballot. Each ballot holds only its own home-department candidates.
            $selected = array_slice($ranked, 0, max(0, $maxW));
            if ($maxW >= 3 && count($selected) >= 3) {
                $firstGender = mb_strtolower(trim((string)($selected[0]['gender'] ?? '')));
                $secondGender = mb_strtolower(trim((string)($selected[1]['gender'] ?? '')));
                if ($firstGender !== '' && $firstGender === $secondGender) {
                    $alternate = null;
                    foreach (array_slice($ranked, 2) as $candidate) {
                        $candidateGender = mb_strtolower(trim((string)($candidate['gender'] ?? '')));
                        if ($candidateGender !== '' && $candidateGender !== $firstGender) {
                            $alternate = $candidate;
                            break;
                        }
                    }
                    if ($alternate) {
                        $selected[2] = $alternate;
                    } else {
                        $selected = array_slice($selected, 0, 2);
                    }
                }
            }
            foreach ($selected as $candidate) {
                $markWinner->execute([
                    (int)$candidate['candidate_id'],
                    (int)$pos['position_id'],
                    $electionId,
                ]);
            }
        }
        $aggregateWinners = $pdo->prepare("
            UPDATE candidates SET is_winner=1
            WHERE candidate_id IN (
                SELECT candidate_id FROM candidate_ballot_positions
                WHERE election_id=? AND is_winner=1
            )
        ");
        $aggregateWinners->execute([$electionId]);
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// ── Compute winning Big Six candidates when Session 2 closes ─────────────────
function computeWinningBigSix(PDO $pdo, int $electionId): void {
    $reset = $pdo->prepare("
        UPDATE candidates SET is_winner = 0
        WHERE candidate_id IN (
            SELECT c.candidate_id FROM candidates c
            JOIN positions p ON p.position_id = c.position_id
            WHERE p.election_id = ? AND p.position_type = 'Big Six'
        )
    ");
    $reset->execute([$electionId]);

    $positions = $pdo->prepare("
        SELECT position_id, max_winners FROM positions
        WHERE election_id = ? AND position_type = 'Big Six'
    ");
    $positions->execute([$electionId]);

    $ranked = $pdo->prepare("
        SELECT c.candidate_id, COUNT(v.vote_id) AS vote_count
        FROM candidates c
        LEFT JOIN votes v ON v.candidate_id = c.candidate_id
            AND v.election_id = ?
            AND v.vote_session = 'session2'
            AND (v.is_spoilt IS NULL OR v.is_spoilt = 0)
        WHERE c.position_id = ? AND c.application_status = 'Approved'
        GROUP BY c.candidate_id
        ORDER BY vote_count DESC, c.candidate_id ASC
    ");
    $mark = $pdo->prepare("UPDATE candidates SET is_winner = 1 WHERE candidate_id = ?");

    $pdo->exec('BEGIN');
    try {
        foreach ($positions->fetchAll() as $position) {
            $ranked->execute([$electionId, (int)$position['position_id']]);
            $seats = max(0, (int)$position['max_winners']);
            foreach (array_slice($ranked->fetchAll(), 0, $seats) as $candidate) {
                $mark->execute([(int)$candidate['candidate_id']]);
            }
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// ── Get current vote session state ────────────────────────────────────────────
function getVoteSession(PDO $pdo): array {
    $election = getActiveElection($pdo);
    if (!$election) return ['session' => 'none', 'election' => null];

    // Repair older elections that were announced before SGC winners were saved.
    if (($election['vote_session'] ?? '') === 'session2_closed'
        && (int)($election['session2_results_published'] ?? 0) === 1) {
        $electionId = (int)$election['election_id'];
        $missing = $pdo->prepare("
            SELECT COUNT(*) FROM positions p
            WHERE p.election_id = ? AND p.position_type = 'Big Six'
              AND EXISTS (SELECT 1 FROM candidates c WHERE c.position_id = p.position_id AND c.application_status = 'Approved')
              AND NOT EXISTS (SELECT 1 FROM candidates c WHERE c.position_id = p.position_id AND c.is_winner = 1)
        ");
        $missing->execute([$electionId]);
        if ((int)$missing->fetchColumn() > 0) {
            computeWinningBigSix($pdo, $electionId);
        }
    }

    return [
        'session'    => $election['vote_session'] ?? 'none',
        'election'   => $election,
        'election_id'=> (int)$election['election_id'],
    ];
}

// ── Check if student is a winning delegate ────────────────────────────────────
function isWinningDelegate(PDO $pdo, int $studentId, int $electionId): bool {
    $stmt = $pdo->prepare("
        SELECT c.candidate_id FROM candidates c
        JOIN candidate_ballot_positions ballot_candidate ON ballot_candidate.candidate_id=c.candidate_id
        JOIN positions p ON ballot_candidate.position_id = p.position_id
        WHERE c.student_id = ? AND p.election_id = ?
          AND p.position_type = 'Delegate'
          AND c.application_status = 'Approved'
          AND ballot_candidate.is_winner = 1
        LIMIT 1
    ");
    $stmt->execute([$studentId, $electionId]);
    return (bool)$stmt->fetch();
}

// ── Check if student is an approved Big Six candidate ────────────────────────
function isApprovedBigSixCandidate(PDO $pdo, int $studentId, int $electionId): bool {
    $stmt = $pdo->prepare("
        SELECT c.candidate_id FROM candidates c
        JOIN positions p ON c.position_id = p.position_id
        WHERE c.student_id = ? AND p.election_id = ?
          AND p.position_type = 'Big Six'
          AND c.application_status = 'Approved'
        LIMIT 1
    ");
    $stmt->execute([$studentId, $electionId]);
    return (bool)$stmt->fetch();
}

// ── Check if student is eligible to vote in Session 2 ────────────────────────
function canVoteBigSix(PDO $pdo, int $studentId, int $electionId): bool {
    return isWinningDelegate($pdo, $studentId, $electionId)
        || isApprovedBigSixCandidate($pdo, $studentId, $electionId);
}

function getStudentAcademicAverage(PDO $pdo, int $studentId): array {
    $stmt = $pdo->prepare("
        SELECT published_unit_count, total_credits, missing_midpoint_count,
               cumulative_average, average_grade, uses_letter_midpoints, uses_synthetic_demo
        FROM student_academic_averages
        WHERE student_id = ?
        LIMIT 1
    ");
    $stmt->execute([$studentId]);
    $row = $stmt->fetch();

    if (!$row) {
        return [
            'published_unit_count' => 0,
            'total_credits' => 0.0,
            'missing_midpoint_count' => 0,
            'average_percent' => null,
            'average_grade' => null,
            'uses_letter_midpoints' => false,
            'uses_synthetic_demo' => false,
        ];
    }

    return [
        'published_unit_count' => (int)$row['published_unit_count'],
        'total_credits' => (float)($row['total_credits'] ?? 0),
        'missing_midpoint_count' => (int)($row['missing_midpoint_count'] ?? 0),
        'average_percent' => $row['cumulative_average'] === null ? null : (float)$row['cumulative_average'],
        'average_grade' => $row['average_grade'],
        'uses_letter_midpoints' => (bool)$row['uses_letter_midpoints'],
        'uses_synthetic_demo' => (bool)$row['uses_synthetic_demo'],
    ];
}

function getAcademicAverageEligibilityMessage(array $average, string $label = 'Cumulative average'): ?string {
    if (($average['published_unit_count'] ?? 0) < 1) {
        return "No published unit results are available to calculate the {$label}.";
    }
    if ($average['average_percent'] === null) {
        if (($average['missing_midpoint_count'] ?? 0) > 0) {
            return "The {$label} could not be calculated because a letter-only result has no configured midpoint.";
        }
        return "The {$label} could not be calculated from the published results and credit values.";
    }
    if ($average['average_percent'] < 50) {
        return sprintf(
            '%s is %.2f%% (%s), below the minimum C average of 50%%.',
            ucfirst($label),
            $average['average_percent'],
            $average['average_grade']
        );
    }
    return null;
}

function getCandidateApprovalCoreEligibilityIssues(PDO $pdo, int $candidateId): array {
    $stmt = $pdo->prepare("
        SELECT c.student_id, p.position_type, s.admission_number, s.year_of_study,
               s.fee_status, sc.school_code
        FROM candidates c
        JOIN positions p ON p.position_id = c.position_id
        JOIN students s ON s.student_id = c.student_id
        JOIN schools sc ON sc.school_id = s.school_id
        WHERE c.candidate_id = ?
        LIMIT 1
    ");
    $stmt->execute([$candidateId]);
    $candidate = $stmt->fetch();
    if (!$candidate) {
        return ['Candidate application was not found.'];
    }

    $issues = [];
    $averageFailure = getAcademicAverageEligibilityMessage(
        getStudentAcademicAverage($pdo, (int)$candidate['student_id'])
    );
    if ($averageFailure !== null) $issues[] = $averageFailure;

    if ((int)$candidate['year_of_study'] <= 1) {
        $issues[] = 'First-year students cannot apply for candidacy.';
    }
    if ($candidate['position_type'] === 'Big Six') {
        $finalYear = in_array($candidate['school_code'], ['ENG', 'LAW'], true) ? 5 : 4;
        if ((int)$candidate['year_of_study'] >= $finalYear) {
            $issues[] = 'Final-year students cannot apply for Big Six positions.';
        }
    }
    if ($candidate['fee_status'] !== 'Cleared') {
        $issues[] = 'Fees must be fully cleared before a candidate can be approved.';
    }

    $suspension = $pdo->prepare("
        SELECT 1 FROM student_suspensions
        WHERE admission_number = ? AND lifted_at IS NULL
        LIMIT 1
    ");
    $suspension->execute([$candidate['admission_number']]);
    if ($suspension->fetchColumn()) {
        $issues[] = 'A student with an active disciplinary suspension cannot be approved.';
    }
    return $issues;
}

function checkVoterEligibility(PDO $pdo, int $studentId): array {
    $stmt = $pdo->prepare("
        SELECT admission_number, academic_status, registered_current_semester, reported_to_school
        FROM students
        WHERE student_id = ?
        LIMIT 1
    ");
    $stmt->execute([$studentId]);
    $student = $stmt->fetch();
    if (!$student) {
        return ['eligible' => false, 'fail' => ['Student registration record was not found.']];
    }

    $fail = [];
    if (!(bool)$student['reported_to_school']) {
        $fail[] = 'Please use Report to School in the student menu before voting.';
    }
    if ($student['academic_status'] !== 'Active') {
        $fail[] = 'Your academic status is not marked Active.';
    }
    if (!(bool)$student['registered_current_semester']) {
        $fail[] = 'You are not marked as registered for the current semester.';
    }

    $suspension = $pdo->prepare("
        SELECT 1
        FROM student_suspensions
        WHERE admission_number = ? AND lifted_at IS NULL
        LIMIT 1
    ");
    $suspension->execute([$student['admission_number']]);
    if ($suspension->fetchColumn()) {
        $fail[] = 'You are under an active disciplinary suspension.';
    }

    return ['eligible' => empty($fail), 'fail' => $fail];
}

// ── Grade comparison helper ───────────────────────────────────────────────────
function gradePoints(string $g): int {
    $map = ['A'=>12,'A-'=>11,'B+'=>10,'B'=>9,'B-'=>8,'C+'=>7,'C'=>6,'C-'=>5,'D+'=>4,'D'=>3,'D-'=>2,'E'=>1];
    return $map[strtoupper(trim($g))] ?? 0;
}

function gradeAtLeast(string $studentGrade, string $minGrade): bool {
    return gradePoints($studentGrade) >= gradePoints($minGrade);
}

// ── Big Six seat rules (single source of truth) ───────────────────────────────
function getBigSixSeatRules(): array {
    return [
        'Chairperson' => [
            'icon'            => 'crown',
            'color'           => '#0b2a4a',
            'description'     => 'University-wide president. Must be Kenyan and appoint a Vice Chairperson who meets the constitutional pairing rules.',
            'nationality'     => 'Kenyan',
            'gender_required' => null,
            'disability_req'  => false,
            'needs_vice_chair'=> true,
            'requires_photo'  => true,
            'rules'           => [
                'Must be a Kenyan citizen',
                'Vice Chairperson must be of a different gender, academic program, ethnic group, and geographical region',
                'Vice Chairperson must meet all general Big Six eligibility requirements',
                'Passport photo required',
            ],
        ],
        'Secretary General' => [
            'icon'            => 'pen-tool',
            'color'           => '#1d4ed8',
            'description'     => 'Handles official communications and records of the student body.',
            'nationality'     => null,
            'gender_required' => null,
            'disability_req'  => false,
            'needs_vice_chair'=> false,
            'requires_photo'  => true,
            'rules'           => [
                'Open to all genders',
                'No additional restrictions beyond general eligibility',
                'Passport photo required',
            ],
        ],
        'Treasurer / Finance Secretary' => [
            'icon'            => 'coins',
            'color'           => '#c2410c',
            'description'     => 'Manages student organisation funds and financial records.',
            'nationality'     => null,
            'gender_required' => 'Female',
            'disability_req'  => false,
            'needs_vice_chair'=> false,
            'requires_photo'  => true,
            'rules'           => [
                'Reserved for female students only (SEKU Student Constitution)',
                'Passport photo required',
            ],
        ],
        'Academic Secretary' => [
            'icon'            => 'book-open',
            'color'           => '#047857',
            'description'     => 'Advocates for academic welfare and liaises with academic departments.',
            'nationality'     => null,
            'gender_required' => null,
            'disability_req'  => false,
            'needs_vice_chair'=> false,
            'requires_photo'  => true,
            'rules'           => [
                'Open to all genders',
                'No additional restrictions beyond general eligibility',
                'Passport photo required',
            ],
        ],
        'Social Welfare Secretary' => [
            'icon'            => 'heart-handshake',
            'color'           => '#7c3aed',
            'description'     => 'Champions student welfare, disability inclusion, and social support services.',
            'nationality'     => null,
            'gender_required' => 'Female',
            'disability_req'  => false,
            'needs_vice_chair'=> false,
            'requires_photo'  => true,
            'rules'           => [
                'Reserved for female students only (SEKU Student Constitution)',
                'Passport photo required',
            ],
        ],
        'Satellite Representative' => [
            'icon'            => 'map-pin',
            'color'           => '#0f766e',
            'description'     => 'Represents Kitui Town Campus and Wote Campus students. Elected only by satellite campus delegates.',
            'nationality'     => null,
            'gender_required' => null,
            'disability_req'  => false,
            'needs_vice_chair'=> false,
            'requires_photo'  => true,
            'rules'           => [
                'Elected only by delegates from Kitui Campus and Wote Campus',
                'Open to all genders',
                'Passport photo required',
            ],
        ],
    ];
}

// ── Auto-open / auto-close sessions based on scheduled times ─────────────────
function checkAndAutoCloseSessions(PDO $pdo): array {
    $changes  = [];
    $election = getActiveElection($pdo);
    if (!$election) return $changes;

    $eid = (int)$election['election_id'];
    $vs  = $election['vote_session'] ?? 'none';
    $now = time();
    $constitutionReady = hasCurrentElectionConstitution($pdo, $election);
    $semesterSchedule = getElectionSemesterSchedule($pdo, $eid);
    $scheduleInputDateTime = static function (string $value): string {
        return str_replace(' ', 'T', substr(trim($value), 0, 16));
    };

    // Auto-open the initial application window only once, and never after
    // Session 1 has moved the election out of the application phase.
    $appOpen = (int)($election['applications_open'] ?? 1);
    $applicationsEverOpened = (int)($election['applications_ever_opened'] ?? 0);
    if ($appOpen === 0 && $applicationsEverOpened === 0 && $vs === 'none'
        && (empty($election['session1_start_time']) || strtotime($election['session1_start_time']) > $now)
        && !empty($election['app_open_start'])) {
        if (strtotime($election['app_open_start']) <= $now) {
            if (!isWithinFirstSemesterElectionWindow($semesterSchedule)
                || !isDateTimeWithinFirstSemester(
                $scheduleInputDateTime((string)$election['app_open_start']),
                $semesterSchedule
            )) {
                $changes[] = 'applications_blocked_outside_first_semester';
            } elseif ($constitutionReady) {
                $stmt = $pdo->prepare("UPDATE elections
                    SET applications_open=1, applications_ever_opened=1,
                        applications_blocked_by_constitution=0
                    WHERE election_id=? AND vote_session='none'
                      AND applications_open=0 AND applications_ever_opened=0");
                $stmt->execute([$eid]);
                if ($stmt->rowCount() === 1) {
                    $appOpen = 1;
                    $changes[] = 'applications_opened';
                }
            } else {
                $changes[] = 'applications_blocked_missing_constitution';
            }
        }
    }

    // An active voting phase always takes precedence over application settings.
    $applicationDeadlinePassed = !empty($election['app_open_end'])
        && strtotime($election['app_open_end']) <= $now;
    if ($appOpen === 1 && ($vs !== 'none' || $applicationDeadlinePassed)) {
        $stmt = $pdo->prepare("UPDATE elections SET applications_open=0 WHERE election_id=? AND applications_open=1");
        $stmt->execute([$eid]);
        if ($stmt->rowCount() === 1) {
            $appOpen = 0;
            $changes[] = 'applications_closed';
        }
    }

    // Auto-open session 1
    if ($vs === 'none' && !empty($election['session1_start_time'])) {
        if (strtotime($election['session1_start_time']) <= $now) {
            if (!isWithinFirstSemesterElectionWindow($semesterSchedule)
                || !isDateTimeWithinFirstSemester(
                $scheduleInputDateTime((string)$election['session1_start_time']),
                $semesterSchedule
            )) {
                $changes[] = 'session1_blocked_outside_first_semester';
            } elseif ($constitutionReady) {
                $stmt = $pdo->prepare("UPDATE elections
                    SET vote_session='session1', session1_opened_at=datetime('now'), applications_open=0
                    WHERE election_id=? AND vote_session='none'");
                $stmt->execute([$eid]);
                if ($stmt->rowCount() === 1) {
                    $changes[] = 'session1_opened';
                    $vs = 'session1';
                    $appOpen = 0;
                }
            } else {
                $changes[] = 'session1_blocked_missing_constitution';
            }
        }
    }

    // Auto-close session 1
    if ($vs === 'session1' && !empty($election['session1_end_time'])) {
        if (strtotime($election['session1_end_time']) <= $now) {
            $pdo->prepare("UPDATE elections SET vote_session='session1_closed', session1_closed_at=datetime('now') WHERE election_id=?")
                ->execute([$eid]);
            computeWinningDelegates($pdo, $eid);
            $changes[] = 'session1_closed';
            $vs = 'session1_closed';
        }
    }

    // Session 2 cannot expose winning-delegate eligibility until the
    // administrator has publicly announced the Session 1 results.
    if ($vs === 'session1_closed' && !empty($election['session2_start_time'])) {
        if (strtotime($election['session2_start_time']) <= $now) {
            if (!(int)($election['session1_results_published'] ?? 0)) {
                $changes[] = 'session2_blocked_session1_unannounced';
            } elseif (!isWithinFirstSemesterElectionWindow($semesterSchedule)
                || !isDateTimeWithinFirstSemester(
                $scheduleInputDateTime((string)$election['session2_start_time']),
                $semesterSchedule
            )) {
                $changes[] = 'session2_blocked_outside_first_semester';
            } elseif ($constitutionReady) {
                $stmt = $pdo->prepare("UPDATE elections SET vote_session='session2', session2_opened_at=datetime('now') WHERE election_id=?");
                $stmt->execute([$eid]);
                if ($stmt->rowCount() === 1) {
                    $changes[] = 'session2_opened';
                    $vs = 'session2';
                }
            } else {
                $changes[] = 'session2_blocked_missing_constitution';
            }
        }
    }

    // Auto-close session 2
    if ($vs === 'session2' && !empty($election['session2_end_time'])) {
        if (strtotime($election['session2_end_time']) <= $now) {
            $pdo->prepare("UPDATE elections SET vote_session='session2_closed', session2_closed_at=datetime('now') WHERE election_id=?")
                ->execute([$eid]);
            computeWinningBigSix($pdo, $eid);
            $changes[] = 'session2_closed';
        }
    }

    return $changes;
}

// ── Get winning delegates with email for notifications ────────────────────────
function getWinningDelegateEmails(PDO $pdo, int $electionId): array {
    $stmt = $pdo->prepare("
        SELECT DISTINCT s.email, s.first_name, s.surname, s.admission_number
        FROM candidates c
        JOIN students   s ON c.student_id  = s.student_id
        JOIN candidate_ballot_positions ballot_candidate ON ballot_candidate.candidate_id=c.candidate_id
        JOIN positions p ON p.position_id=ballot_candidate.position_id
        WHERE ballot_candidate.election_id = ? AND p.position_type = 'Delegate'
          AND c.application_status = 'Approved' AND ballot_candidate.is_winner = 1
    ");
    $stmt->execute([$electionId]);
    return $stmt->fetchAll();
}

// ── Resolve a candidate photo for display and printing ───────────────────────
if (!function_exists('candidatePhotoDataUri')) {
    /**
     * Return an inline image source for a stored candidate photo.
     * Inline data keeps the photo visible in printed pages and PDF output,
     * even when the page is opened from a different address.
     */
    function candidatePhotoDataUri(?string $storedPath): ?string {
        $storedPath = trim((string)$storedPath);
        if ($storedPath === '') return null;

        $candidates = [];
        if (preg_match('~^uploads/candidates/[A-Za-z0-9._-]+$~D', $storedPath)) {
            $candidates[] = __DIR__ . '/' . $storedPath;
        } else {
            // Older records may hold an absolute path or a path with extra folders.
            $name = basename(str_replace('\\', '/', $storedPath));
            if ($name !== '' && preg_match('~^[A-Za-z0-9._-]+$~D', $name)) {
                $candidates[] = __DIR__ . '/uploads/candidates/' . $name;
            }
        }

        foreach ($candidates as $file) {
            if (!is_file($file) || !is_readable($file)) continue;
            $mime = function_exists('mime_content_type') ? (string)@mime_content_type($file) : '';
            if (!preg_match('~^image/(jpeg|png|webp|gif)$~', $mime)) {
                $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                $fallback = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
                if (!isset($fallback[$ext])) continue;
                $mime = $fallback[$ext];
            }
            $data = @file_get_contents($file);
            if ($data === false || $data === '') continue;
            return 'data:' . $mime . ';base64,' . base64_encode($data);
        }

        return null;
    }
}

// ── Reset / start a new election year ────────────────────────────────────────
function startNewElectionYear(PDO $pdo): int {
    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE elections SET is_active=0");
        $pdo->exec("
            UPDATE students
            SET voted=0,
                big_six_voted=0,
                reported_to_school=0,
                reported_to_school_at=NULL,
                academic_status='Inactive',
                registered_current_semester=0
        ");

        // Clear all prior-cycle participation and operational activity.
        // Election metadata, student records, academic results, fee records,
        // disciplinary suspensions, and constitution versions are retained.
        $pdo->exec("DELETE FROM votes");
        $pdo->exec("DELETE FROM vote_submissions");
        $pdo->exec("DELETE FROM vote_logs");
        // Remove every link to the old applicants, including ballot seats and
        // signed applicant PDFs, so no previous candidate can appear again.
        $pdo->exec("DELETE FROM candidate_ballot_positions");
        $pdo->exec("DELETE FROM applicant_pdf_packets");
        $pdo->exec("DELETE FROM candidates");
        $pdo->exec("DELETE FROM notification_logs");
        $pdo->exec("DELETE FROM application_reopen_log");
        $pdo->exec("DELETE FROM admin_activity_log");

        $academicYear = getCurrentElectionAcademicYear();
        $name = "SEKU Students Council Elections {$academicYear}";

        $pdo->prepare("INSERT INTO elections
            (election_name, election_type, start_date, end_date, status, is_active, vote_session, applications_open, applications_ever_opened)
            VALUES (?, 'General', datetime('now'), datetime('now','+60 days'), 'Active', 1, 'none', 0, 0)")
            ->execute([$name]);
        $newEid = (int)$pdo->lastInsertId();

        $bigSix = [
            'Chairperson', 'Secretary General', 'Treasurer / Finance Secretary',
            'Academic Secretary', 'Social Welfare Secretary', 'Satellite Representative',
        ];
        foreach ($bigSix as $pos) {
            $pdo->prepare("INSERT INTO positions
                (election_id, position_name, position_type, max_winners, min_year_required, min_grade_required)
                VALUES (?, ?, 'Big Six', 1, 2, 'C')")
                ->execute([$newEid, $pos]);
        }

        $depts = $pdo->query("SELECT dept_id, school_id, dept_name, winners_count FROM departments
            WHERE is_active=1 ORDER BY sort_order, dept_name")->fetchAll();
        foreach ($depts as $d) {
            $max = (int)($d['winners_count'] ?: 3);
            $pdo->prepare("INSERT INTO positions
                (election_id, position_name, position_type, school_id, dept_id, max_winners, min_year_required, min_grade_required)
                VALUES (?, ?, 'Delegate', ?, ?, ?, 2, 'C')")
                ->execute([$newEid, $d['dept_name'] . ' Delegate', $d['school_id'], $d['dept_id'], $max]);
        }

        $pdo->commit();
        return $newEid;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
