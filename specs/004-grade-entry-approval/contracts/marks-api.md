> **Aligned with INTEGRATION.md** (2026-11-06) - prefix `/api/v1/marks`; period gate `PeriodAvailabilityService::isOpen`; audit `AuditLedger::recordMany`; envelope carries both `success` and `status`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Contract — 004 HTTP API (JSON, prefix `/api/v1/marks`, session auth like existing `/api`)

Middleware for all: `auth`, `module.closed:marks_entry`, `permission:<p>`. Branch users are restricted by `BranchScope`; a foreign-branch id returns 404 (no existence leak). Error envelope `{success:false, code, message, errors?}`. Codes: 401, 403 `forbidden`, 404, 409 `version_conflict`, 422 `validation|period_closed|incomplete_sheet|limit_exceeded|derived_field_rejected`, 423 `locked` (approved; hint to unlock), 503 `retry_later`.

| Method & path | Permission | Purpose | Notes |
|---|---|---|---|
| GET `/sheets?year=&level=&subject=&period=&round=&status=` | marks.view | list | own branch; HQ with `branch_id` filter |
| POST `/sheets` | marks.enter | open/create sheet (idempotent on natural key) + roster sync | 201 or 200; 422 `period_closed` |
| GET `/sheets/{id}` | marks.view | sheet + marks + derived preview (engine) + per-cell `editable` | read-only; `?blind=1` needs confidential_manage |
| POST `/sheets/{id}/marks` | marks.enter (diploma: marks.enter_diploma) | save batch (by-subject and group modes) | payload below |
| POST `/marks/by-student` | marks.enter | save cells across sheets for one enrollment | all-or-nothing |
| POST `/sheets/{id}/sync-roster` | marks.enter | add late enrollments; exits become `EXCLUDED` | idempotent |
| POST `/sheets/{id}/approve-branch` | marks.approve_branch | lock sheet | `{version}`; 422 `incomplete_sheet` with `missing:[{enrollment_id,name}]` |
| POST `/sheets/{id}/reapprove` | marks.approve_branch | relock after unlock cycle | |
| GET `/sheets/{id}/review-print` | marks.view | printable review sheet | signatories from server payload |
| GET `/central/queue` | marks.approve_central | branch_approved ∧ requires_central | HQ only |
| POST `/central/sheets/{id}/approve` | marks.approve_central | → central_approved | `{version}` |
| POST `/central/sheets/{id}/return` | marks.approve_central | → returned | `reason` required |
| POST `/unlock-requests` | marks.unlock_request | create | `{mark_id, requested_value\|requested_status, reason}`; 422 if an open request exists for the cell |
| GET `/unlock-requests` | marks.unlock_request or marks.unlock_decide | branch: own; director: all | |
| POST `/unlock-requests/{id}/decide` | marks.unlock_decide | approve/reject | `{outcome, notes}`; reject needs notes; returns `decision_number` |
| POST `/unlock-requests/{id}/cancel` | marks.unlock_request | requester cancels while PENDING | |
| POST `/seats/generate` | marks.seats_branch | `{year, level}` own branch | idempotent; returns counts |
| POST `/seats/generate-central` | marks.seats_central | diploma, whole year | |
| POST `/seats/send-central` | marks.seats_central | mark sent to branches | |
| GET/PUT `/seats/pattern?year=&scope=` | marks.seats_central (branch pattern read: marks.seats_branch) | read/set | PUT 422 when `locked_at` set |
| PUT `/confidential/{enrollment}`, GET `/confidential` | marks.confidential_manage | enter/list | 422 duplicate code; never returned to others |
| GET `/audit?enrollment=&subject=&sheet=` | marks.audit_view | cell history | |
| GET `/legacy/years`, `/legacy/grades?year=&branch=` | marks.view | LEGACY years read-only | |

No bulk-file upload endpoint exists (Q-004b).

## Save payload (POST `/sheets/{id}/marks`)
```json
{ "batch_uuid": "uuid-v4", "reason": null,
  "cells": [ {"mark_id": 1, "value": 37.5, "status": "VALUE", "expected_version": 4},
             {"mark_id": 2, "status": "ABSENT_UNEXCUSED", "expected_version": 1} ] }
```
Server order: (1) permission + scope; (2) period gate `PeriodAvailabilityService::isOpen` (super-admin override is audited); (3) shape + limits (`max_value/min_value`, ≥ 0, 2 dp; no derived keys); (4) per-cell editability; (5) IMMEDIATE tx: version-checked updates, `AuditLedger::recordMany`, sheet touch.
Responses: 200 `{saved:n, cells:[{mark_id, version}]}`; 409 `{conflicts:[{mark_id, server_value, server_status, server_version, updated_by, updated_at}]}` (nothing saved); 422 per-cell errors (nothing saved); 503 after retries (nothing saved).

## Branch-isolation test matrix
Every row is exercised with (a) own-branch user with permission (allowed), (b) other-branch user (404, no mutation, no audit row), (c) user lacking the permission (403). HQ-only rows are also exercised with branch roles (403).
