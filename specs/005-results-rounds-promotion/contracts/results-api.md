> **Aligned with INTEGRATION.md** (2026-11-06) - prefix `/api/v1`; year close lives under `/rollover/years/{id}/close|reopen` and delegates to 003's lifecycle service; `rollover.override`; `NEXT_YEAR_TYPE_CHANGE`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Contract — 005 HTTP API (JSON, `/api/v1`, session auth)

All routes: `auth`, `module.closed:results_rollover`, `permission:<p>`, `BranchScope` (foreign-branch id → 404). Error codes: 403, 404, 409 `state_conflict`, 422 `validation|gate_denied|incomplete_results|deadline_passed|limit_exceeded|not_failed_subject|blocked`, 503 `retry_later`. `gate_denied` carries `{capability, release_state, required_state}`.

## Results & rounds
| Method path | Permission | Notes |
|---|---|---|
| POST `/results/compute` `{branch?, year, round}` | results.compute | chunked, idempotent; returns counts + `incomplete:[{enrollment_id, missing_subjects}]` |
| GET `/results?year=&round=&level=&outcome=` | results.view | adds `consecutive_fails` flag (UI color) |
| GET `/results/enrollments/{id}` | results.view | per-subject detail, rule version, applied raise |
| GET `/rounds/assignments?year=&round=` , POST `/rounds/assignments/confirm` | results.compute | confirm proposed assignments |
| (no endpoint accepts a result value) | | Principle V |

## Release & gates
| POST `/releases/request` `{year, round}` | results.request_release | branch → BRANCH_READY (needs sheets approved) |
| GET `/releases/general-sheet?year=&round=` | results.view + gate GENERAL_SHEET | ≥ BRANCH_READY |
| GET `/releases/lists`, `/releases/success-sheets` | results.view + gate PASS_FAIL_LISTS / SUCCESS_SHEETS | ≥ CENTRAL_APPROVED |
| POST `/releases/{id}/approve-central` | results.approve_release | closes observations, freezes version, issues `AD-…` |
| POST `/releases/{id}/announce` | results.announce + gate | branch manager; sets `announced_at`, `appeal_deadline_at` |
| GET `/releases/central-board` | results.approve_release | HQ list across branches |

## Appeals
| POST `/appeals` `{enrollment_id, round, subject_ids[]}` | appeals.file + gate APPEAL_FILING | 422 `deadline_passed|limit_exceeded|not_failed_subject` |
| PUT `/appeals/{id}/review` | appeals.review | three-way comparison per subject |
| POST `/appeals/{id}/submit-report` | appeals.review | multipart report (content-validated, secure vault) |
| POST `/appeals/{id}/decide` | appeals.decide | `CONFIRMED|CORRECTION`; CORRECTION creates 004 unlock request |

## Enrollment changes
| POST `/enrollment-changes` `{type, enrollment_id, payload}` | enrollment_changes.request | 422 if previous-year rollover incomplete (RolloverGate), duplicate open request, second suspension, outside window |
| POST `/enrollment-changes/{id}/decide` | enrollment_changes.decide | → `AD-…`; no effect yet |
| POST `/enrollment-changes/{id}/apply` | system or enrollment_changes.apply_suspension | creates next enrollment / status change; consumes approval |
| GET `/enrollment-changes?…` , GET `/enrollment-changes/suggested` | view | auto suggestions (two fails etc.) |

## Rollover & closing
| POST `/rollover/runs` `{branch, from_year, to_year, window_start, deadline}` | rollover.plan | creates PLANNED run + dry-run items; branch-wide |
| GET `/rollover/runs/{id}` , `/rollover/runs/{id}/items?status=` | rollover.plan | blocked list with reasons, progress |
| POST `/rollover/runs/{id}/start` | rollover.run | checks gate + backup ≤ 24 h; 422 `blocked` otherwise |
| POST `/rollover/runs/{id}/advance` | rollover.run | processes ≤ 4 s of chunks; idempotent; returns progress |
| POST `/rollover/runs/{id}/pause` , `/cancel` | rollover.run | cancel only before any DONE |
| POST `/rollover/items/{id}/retry` , `/rollover/items/{id}/exceptional` | rollover.run | per-student handling (FR-039) |
| GET `/rollover/runs/{id}/reconciliation` | rollover.plan | JSON + printable |
| POST `/rollover/runs/{id}/revert` | rollover.override | only before activity in target year |
| GET `/rollover/overdue` | rollover.plan | HQ dashboard list |
| POST `/rollover/years/{id}/close` , `/reopen` | year.close | decision + reason; delegates the lifecycle write to 003 `AcademicYearLifecycleService` (binds `YearCloseGuard`) |
| POST `/recompute-runs` (preview), `/recompute-runs/{id}/approve`, `/apply` | results.recompute_request / _approve | Q-003b |

CLI: `rollover:run {run}`, `rollover:warn-overdue`, `results:recompute {run}`.

## Gate matrix tests (SC-003)
For each capability (GENERAL_SHEET, PASS_FAIL_LISTS, SUCCESS_SHEETS, OFFICIAL_DOCUMENTS, ROLLOVER, APPEAL_FILING) × release state (NONE, BRANCH_READY, CENTRAL_APPROVED, ANNOUNCED) assert allow/deny; plus foreign-branch 404 and missing-permission 403 for every route.
