#!/usr/bin/env python3
"""Local, department-level data-quality anomaly review for the voting portal."""

from __future__ import annotations

import json
import math
import statistics
import sys
from typing import Any

try:
    from sklearn.ensemble import IsolationForest
except Exception:  # Keep the admin page informative when the optional package is absent.
    IsolationForest = None


FEATURES = {
    "missing_contact_rate": "missing contact details",
    "no_results_rate": "students without published academic results",
    "unknown_status_rate": "students with an unknown registration status",
}
MIN_STUDENTS_PER_DEPARTMENT = 5
MIN_DEPARTMENTS = 8


def _validated_departments(rows: Any) -> list[dict[str, Any]]:
    if not isinstance(rows, list):
        raise ValueError("Department summaries must be a list.")

    validated = []
    for row in rows:
        if not isinstance(row, dict):
            continue
        try:
            student_count = int(row.get("student_count", 0))
            features = {key: float(row[key]) for key in FEATURES}
        except (KeyError, TypeError, ValueError):
            continue
        if student_count < MIN_STUDENTS_PER_DEPARTMENT:
            continue
        if any(not math.isfinite(value) or value < 0 or value > 1 for value in features.values()):
            continue
        validated.append(
            {
                "department_id": str(row.get("department_id", "")),
                "department_name": str(row.get("department_name", "Department")),
                "student_count": student_count,
                **features,
            }
        )
    return validated


def _feature_reasons(row: dict[str, Any], departments: list[dict[str, Any]]) -> list[str]:
    reasons = []
    for feature, description in FEATURES.items():
        values = [float(item[feature]) for item in departments]
        median = statistics.median(values)
        deviations = [abs(value - median) for value in values]
        mad = statistics.median(deviations)
        if mad > 0:
            scale = 1.4826 * mad
        else:
            quartiles = statistics.quantiles(values, n=4, method="inclusive") if len(values) > 1 else [0, 0, 0]
            scale = max((quartiles[2] - quartiles[0]) / 1.349, 0.05)
        robust_deviation = abs(float(row[feature]) - median) / scale
        if robust_deviation >= 2.5:
            direction = "higher" if float(row[feature]) > median else "lower"
            reasons.append(f"{description} are {direction} than most departments.")
    return reasons or ["The combination of data-completeness rates differs from peer departments."]


def score_department_profiles(rows: Any) -> dict[str, Any]:
    departments = _validated_departments(rows)
    if IsolationForest is None:
        return {
            "status": "unavailable",
            "message": "Install the local Python dependencies to enable anomaly review.",
            "assessed_departments": 0,
            "anomalies": [],
        }
    if len(departments) < MIN_DEPARTMENTS:
        return {
            "status": "insufficient_data",
            "message": f"At least {MIN_DEPARTMENTS} departments with {MIN_STUDENTS_PER_DEPARTMENT} or more students are needed.",
            "assessed_departments": len(departments),
            "anomalies": [],
        }

    feature_matrix = [[float(row[name]) for name in FEATURES] for row in departments]
    model = IsolationForest(
        n_estimators=160,
        contamination="auto",
        random_state=42,
    )
    predictions = model.fit_predict(feature_matrix)
    anomaly_scores = model.decision_function(feature_matrix)

    anomalies = []
    for index, prediction in enumerate(predictions):
        if int(prediction) != -1:
            continue
        row = departments[index]
        anomalies.append(
            {
                "department_id": row["department_id"],
                "department_name": row["department_name"],
                "student_count": row["student_count"],
                "score": round(float(-anomaly_scores[index]), 4),
                "reasons": _feature_reasons(row, departments),
            }
        )
    anomalies.sort(key=lambda row: row["score"], reverse=True)
    return {
        "status": "ok",
        "message": "These are review suggestions, not confirmed data errors.",
        "assessed_departments": len(departments),
        "anomaly_count": len(anomalies),
        "anomalies": anomalies,
    }


def main() -> int:
    try:
        payload = json.load(sys.stdin)
        departments = payload.get("departments", []) if isinstance(payload, dict) else []
        result = score_department_profiles(departments)
        print(json.dumps(result, allow_nan=False))
        return 0 if result["status"] in {"ok", "insufficient_data", "unavailable"} else 1
    except Exception:
        print(
            json.dumps(
                {
                    "status": "error",
                    "message": "The local model could not analyze the department summaries.",
                    "assessed_departments": 0,
                    "anomalies": [],
                }
            )
        )
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
