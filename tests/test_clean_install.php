<?php
declare(strict_types=1);

$databasePath = sys_get_temp_dir() . '/seku-portal-test-' . bin2hex(random_bytes(6)) . '.sqlite';
putenv('SEKU_SQLITE_PATH=' . $databasePath);
putenv('SEKU_INITIAL_DATA_SQL=');
putenv('SEKU_ENABLE_DEMO_TRANSCRIPTS=0');
putenv('SESSION_SECRET=local-test-key-only');
register_shutdown_function(static function () use ($databasePath): void {
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $path) {
        if (is_file($path)) unlink($path);
    }
});

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/data-quality-ml.php';

function expectTest(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$db = getDB();
$schoolCount = (int)$db->query("SELECT COUNT(*) FROM schools WHERE is_active=1")->fetchColumn();
$departmentCount = (int)$db->query("SELECT COUNT(*) FROM departments WHERE is_active=1")->fetchColumn();
$studentCount = (int)$db->query("SELECT COUNT(*) FROM students")->fetchColumn();
$electionCount = (int)$db->query("SELECT COUNT(*) FROM elections")->fetchColumn();
$scienceDepartment = $db->query("SELECT dept_id, school_id FROM departments
    WHERE dept_name='Department of Science and Computing' AND admission_prefix='G128' LIMIT 1")->fetch();

expectTest($schoolCount === 8, 'clean setup creates the eight active schools');
expectTest($departmentCount === 33, 'clean setup creates the full active department catalog');
expectTest($studentCount === 0, 'clean setup imports no student records by default');
expectTest($electionCount === 1, 'clean setup creates the starter election');
expectTest((bool)$scienceDepartment, 'clean setup includes Science and Computing at G128');
expectTest(
    runLocalDataQualityReview($db)['status'] === 'insufficient_data',
    'the ML panel reports insufficient data when the roster is empty'
);
expectTest(
    generateCertificateAccessToken(12, 3, 4) === generateCertificateAccessToken(12, 3, 4),
    'certificate links use a stable HMAC for the same scoped certificate'
);
expectTest(
    generateCertificateAccessToken(12, 3, 4) !== generateCertificateAccessToken(12, 3, 5),
    'certificate tokens are scoped to the specific position'
);

$deptId = (int)$scienceDepartment['dept_id'];
$schoolId = (int)$scienceDepartment['school_id'];
$admissionNumber = 'G126/0001/2024';
$studentInsert = $db->prepare("INSERT INTO students
    (admission_number, first_name, surname, gender, nationality, national_id, tribe, email, phone,
     school_id, dept_id, year_of_study, semester, grade, semester_fee, registration_date)
    VALUES (?, 'Demo', 'Student', 'X', 'Test', ?, 'Test', ?, '0700000000', ?, ?, 1, 1, 'A', 0, '2026-12-04')");
$studentInsert->execute([
    $admissionNumber,
    'TEST-ID-0001',
    'student-0001@example.test',
    $schoolId,
    $deptId,
]);

$db->prepare("UPDATE departments SET dept_name='Department of ICT', dept_code='G126',
    admission_prefix='G126' WHERE dept_id=?")->execute([$deptId]);
$db->prepare("UPDATE positions SET position_name='Department of ICT Delegate'
    WHERE dept_id=? AND position_type='Delegate'")->execute([$deptId]);
$db->exec("DELETE FROM schema_migrations
    WHERE migration_id IN ('seku-ict-admission-prefix-g128-v1', 'seku-ict-department-science-computing-v1')");
syncIctAdmissionPrefixG128($db);
syncScienceAndComputingDepartmentName($db);

$preserved = $db->prepare("SELECT s.admission_number, d.dept_id, d.dept_name, d.admission_prefix,
    p.position_name
    FROM students s
    JOIN departments d ON d.dept_id=s.dept_id
    JOIN positions p ON p.dept_id=d.dept_id AND p.position_type='Delegate'
    WHERE s.admission_number=? LIMIT 1");
$preserved->execute([$admissionNumber]);
$migratedRecord = $preserved->fetch();
expectTest((bool)$migratedRecord, 'department migration retains the student and delegate position');
expectTest($migratedRecord['admission_number'] === $admissionNumber, 'historical admission numbers remain unchanged');
expectTest((int)$migratedRecord['dept_id'] === $deptId, 'the existing department identity is retained');
expectTest($migratedRecord['dept_name'] === 'Department of Science and Computing', 'the department label is renamed');
expectTest($migratedRecord['admission_prefix'] === 'G128', 'the department catalog prefix remains G128');
expectTest(
    $migratedRecord['position_name'] === 'Department of Science and Computing Delegate',
    'delegate position labels follow the renamed department'
);

$departmentRows = $db->query("SELECT dept_id, school_id FROM departments
    WHERE is_active=1 ORDER BY sort_order, dept_name LIMIT 8")->fetchAll();
$fakeStudent = $db->prepare("INSERT INTO students
    (admission_number, first_name, surname, gender, nationality, national_id, tribe, email, phone,
     school_id, dept_id, year_of_study, semester, grade, semester_fee, registration_date)
    VALUES (?, 'Test', 'Record', 'X', 'Test', ?, 'Test', ?, ?, ?, ?, 1, 1, 'A', 0, '2026-12-04')");
$sequence = 2;
foreach ($departmentRows as $index => $departmentRow) {
    $deptIdForReview = (int)$departmentRow['dept_id'];
    $countStmt = $db->prepare("SELECT COUNT(*) FROM students WHERE dept_id=?");
    $countStmt->execute([$deptIdForReview]);
    $existingCount = (int)$countStmt->fetchColumn();
    while ($existingCount < 5) {
        $phone = $index === 7 ? '' : '070000' . str_pad((string)$sequence, 4, '0', STR_PAD_LEFT);
        $fakeStudent->execute([
            'TEST/' . str_pad((string)$sequence, 4, '0', STR_PAD_LEFT) . '/2026',
            'TEST-ID-' . str_pad((string)$sequence, 4, '0', STR_PAD_LEFT),
            'review-' . str_pad((string)$sequence, 4, '0', STR_PAD_LEFT) . '@example.test',
            $phone,
            (int)$departmentRow['school_id'],
            $deptIdForReview,
        ]);
        $existingCount++;
        $sequence++;
    }
}

$review = runLocalDataQualityReview($db);
expectTest(($review['status'] ?? '') === 'ok', 'local ML runs when at least eight departments have enough records');
expectTest((int)($review['assessed_departments'] ?? 0) >= 8, 'ML uses only departments meeting the minimum record count');
expectTest(is_array($review['anomalies'] ?? null), 'ML returns a structured advisory result');
foreach (($review['anomalies'] ?? []) as $anomaly) {
    expectTest(
        !array_key_exists('email', $anomaly)
        && !array_key_exists('phone', $anomaly)
        && !array_key_exists('admission_number', $anomaly)
        && !array_key_exists('student_name', $anomaly),
        'ML response contains no individual student information'
    );
}

fwrite(STDOUT, "PASS: clean install, department migration, certificate tokens, and local ML review\n");
