import unittest
from unittest.mock import patch

from ml import anomaly_detector


def department_rows(count=8):
    return [
        {
            "department_id": str(index),
            "department_name": f"Department {index}",
            "student_count": 10,
            "missing_contact_rate": 0.1,
            "no_results_rate": 0.2,
            "unknown_status_rate": 0.0,
            "student_name": "must-not-be-returned",
            "email": "must-not-be-returned@example.test",
        }
        for index in range(count)
    ]


class AnomalyDetectorTests(unittest.TestCase):
    def test_reports_insufficient_data_below_minimum_department_count(self):
        result = anomaly_detector.score_department_profiles(department_rows(7))
        self.assertEqual(result["status"], "insufficient_data")
        self.assertEqual(result["assessed_departments"], 7)

    def test_excludes_departments_with_too_few_students(self):
        rows = department_rows(8)
        rows[0]["student_count"] = 4
        result = anomaly_detector.score_department_profiles(rows)
        self.assertEqual(result["status"], "insufficient_data")
        self.assertEqual(result["assessed_departments"], 7)

    def test_returns_only_aggregate_review_fields(self):
        result = anomaly_detector.score_department_profiles(department_rows())
        self.assertEqual(result["status"], "ok")
        self.assertEqual(result["assessed_departments"], 8)
        for anomaly in result["anomalies"]:
            self.assertNotIn("email", anomaly)
            self.assertNotIn("phone", anomaly)
            self.assertNotIn("student_name", anomaly)
            self.assertIn("reasons", anomaly)

    def test_explains_when_dependency_is_missing(self):
        with patch.object(anomaly_detector, "IsolationForest", None):
            result = anomaly_detector.score_department_profiles(department_rows())
        self.assertEqual(result["status"], "unavailable")
        self.assertEqual(result["anomalies"], [])

    def test_ignores_invalid_and_out_of_range_profiles(self):
        rows = department_rows()
        rows[0]["missing_contact_rate"] = 4
        rows[1]["no_results_rate"] = float("nan")
        result = anomaly_detector.score_department_profiles(rows)
        self.assertEqual(result["status"], "insufficient_data")
        self.assertEqual(result["assessed_departments"], 6)


if __name__ == "__main__":
    unittest.main()
