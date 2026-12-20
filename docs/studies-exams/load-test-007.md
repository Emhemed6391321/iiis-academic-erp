# Import load test 007 (T060)

Every run of `tests/Load/ImportLoadTest.php` appends a block. Laptop numbers are informational; the release gate G7 is the run on the reference server (T061).

## Run 2026-12-20T18:00:16+00:00

```json
{
    "students": 50000,
    "marks": 500000,
    "php": "8.2.12",
    "os": "WINNT",
    "date": "2026-12-20T18:00:16+00:00",
    "staging": [
        {
            "file": "students.csv",
            "type": "students",
            "batch": 1,
            "rows": 50000,
            "stage_seconds": 32.14,
            "rows_per_second": 1556
        },
        {
            "file": "enrollments.csv",
            "type": "enrollments",
            "batch": 2,
            "rows": 49000,
            "stage_seconds": 48.25,
            "rows_per_second": 1016
        },
        {
            "file": "marks-001.csv",
            "type": "marks",
            "batch": 3,
            "rows": 100000,
            "stage_seconds": 55.71,
            "rows_per_second": 1795
        },
        {
            "file": "marks-002.csv",
            "type": "marks",
            "batch": 4,
            "rows": 100000,
            "stage_seconds": 55.42,
            "rows_per_second": 1805
        },
        {
            "file": "marks-003.csv",
            "type": "marks",
            "batch": 5,
            "rows": 100000,
            "stage_seconds": 54.26,
            "rows_per_second": 1843
        },
        {
            "file": "marks-004.csv",
            "type": "marks",
            "batch": 6,
            "rows": 100000,
            "stage_seconds": 53.91,
            "rows_per_second": 1855
        },
        {
            "file": "marks-005.csv",
            "type": "marks",
            "batch": 7,
            "rows": 100000,
            "stage_seconds": 53.51,
            "rows_per_second": 1869
        }
    ],
    "execute": [
        {
            "batch": 1,
            "committed_rows": 49000,
            "seconds": 24.67,
            "rows_per_second": 1987,
            "status": "executed",
            "wal_bytes": 16018592
        },
        {
            "batch": 2,
            "committed_rows": 49000,
            "seconds": 109.26,
            "rows_per_second": 448,
            "status": "executed",
            "wal_bytes": 16018592
        },
        {
            "batch": 3,
            "committed_rows": 79595,
            "seconds": 151.35,
            "rows_per_second": 526,
            "status": "executed",
            "wal_bytes": 16018592
        },
        {
            "batch": 4,
            "committed_rows": 79595,
            "seconds": 150.58,
            "rows_per_second": 529,
            "status": "executed",
            "wal_bytes": 16018592
        },
        {
            "batch": 5,
            "committed_rows": 79587,
            "seconds": 137.87,
            "rows_per_second": 577,
            "status": "executed",
            "wal_bytes": 16018592
        },
        {
            "batch": 6,
            "committed_rows": 79592,
            "seconds": 154.22,
            "rows_per_second": 516,
            "status": "executed",
            "wal_bytes": 16018592
        },
        {
            "batch": 7,
            "committed_rows": 79595,
            "seconds": 153.99,
            "rows_per_second": 517,
            "status": "executed",
            "wal_bytes": 16018592
        }
    ],
    "execute_total_rows_per_second": 562,
    "rollback_rows_per_second": 8924,
    "peak_memory_mb": 76,
    "targets_rows_per_second": {
        "convert": 3000,
        "validate": 1500,
        "execute": 300,
        "rollback": 600
    },
    "gate": "غير ملزمة: قياس محلي. بوابة G7 تُسجَّل على الخادم المرجعي (T061)."
}
```
