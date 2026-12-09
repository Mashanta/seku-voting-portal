<?php
/**
 * Local ML review over aggregate department data-quality measures only.
 */

function runLocalDataQualityReview(PDO $pdo): array {
    try {
        $rows = $pdo->query("
            SELECT
                d.dept_id,
                d.dept_name,
                COUNT(s.student_id) AS student_count,
                SUM(CASE
                    WHEN s.student_id IS NOT NULL
                     AND (TRIM(COALESCE(s.email, '')) = '' OR TRIM(COALESCE(s.phone, '')) = '')
                    THEN 1 ELSE 0
                END) AS missing_contact_count,
                SUM(CASE
                    WHEN s.student_id IS NOT NULL
                     AND COALESCE(a.published_unit_count, 0) = 0
                    THEN 1 ELSE 0
                END) AS no_results_count,
                SUM(CASE
                    WHEN s.student_id IS NOT NULL
                     AND COALESCE(NULLIF(TRIM(s.academic_status), ''), 'Unknown') = 'Unknown'
                    THEN 1 ELSE 0
                END) AS unknown_status_count
            FROM departments d
            LEFT JOIN students s ON s.dept_id = d.dept_id
            LEFT JOIN student_academic_averages a ON a.student_id = s.student_id
            WHERE d.is_active = 1
            GROUP BY d.dept_id, d.dept_name
            ORDER BY d.sort_order, d.dept_name
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('Local data-quality summary failed: ' . $e->getMessage());
        return [
            'status' => 'error',
            'message' => 'Department data summaries are unavailable until the school data is loaded.',
            'assessed_departments' => 0,
            'anomalies' => [],
        ];
    }

    $departments = [];
    foreach ($rows as $row) {
        $studentCount = (int)$row['student_count'];
        $denominator = max(1, $studentCount);
        $departments[] = [
            'department_id' => (string)$row['dept_id'],
            'department_name' => (string)$row['dept_name'],
            'student_count' => $studentCount,
            'missing_contact_rate' => (int)$row['missing_contact_count'] / $denominator,
            'no_results_rate' => (int)$row['no_results_count'] / $denominator,
            'unknown_status_rate' => (int)$row['unknown_status_count'] / $denominator,
        ];
    }

    if (!function_exists('proc_open')) {
        return [
            'status' => 'unavailable',
            'message' => 'Local Python execution is not enabled on this server.',
            'assessed_departments' => 0,
            'anomalies' => [],
        ];
    }

    $script = __DIR__ . '/ml/anomaly_detector.py';
    $bundledPython = __DIR__ . '/.pythonlibs/bin/python';
    $python = trim((string)getenv('ML_PYTHON'));
    if ($python === '') {
        $python = is_executable($bundledPython) ? $bundledPython : 'python3';
    }

    $pipes = [];
    $process = @proc_open(
        [$python, $script],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        __DIR__
    );
    if (!is_resource($process)) {
        return [
            'status' => 'unavailable',
            'message' => 'The local model process could not start. Check Python and the installed dependencies.',
            'assessed_departments' => 0,
            'anomalies' => [],
        ];
    }

    $payload = json_encode(['departments' => $departments], JSON_THROW_ON_ERROR);
    fwrite($pipes[0], $payload);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $errorOutput = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    $result = is_string($output) ? json_decode($output, true) : null;
    if (!is_array($result) || $exitCode !== 0 && ($result['status'] ?? '') === 'error') {
        error_log('Local data-quality model failed: ' . trim((string)$errorOutput));
        return [
            'status' => 'unavailable',
            'message' => 'The local model could not run. Install the Python dependencies described in the setup guide.',
            'assessed_departments' => 0,
            'anomalies' => [],
        ];
    }

    return $result;
}
