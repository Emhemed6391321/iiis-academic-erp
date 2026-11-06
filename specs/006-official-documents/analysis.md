# Analysis — 006 Official Documents (speckit-analyze, 2026-11-06)
Saved by coordinator from the tasks agent report.

**Tasks**: 76 — Setup 6, Foundational 23, US1 9, US2 6, US3 8, US4 4, US5 5, US6 4, US7 3, Polish 8.
**MVP**: US1 + US2; US3 (reprint/revoke) required before opening the module. T001 = mPDF spike on prod binary; decision recorded in T002.
**Findings**: 0 critical.

| Severity | Finding | Resolution |
|---|---|---|
| HIGH | Immutability app-level only; INTEGRATION assigns append-only DDL to 001 `AppendOnlyGuard` | T018 |
| HIGH | Quickstart required bacon-qr-code (001 owns) | T003 adds mpdf only |
| HIGH | Batch issuing relied on queue worker | `documents:process-batch` on scheduler (T069) |
| HIGH | No DeletionGuard registry rows / audit event types | T019 |
| MEDIUM | Stuck ISSUING rows | Voided by `documents:verify-archive` |
| MEDIUM | TAMPERED status; "قسم" vs "وحدة" naming | Covered |
| Spec | Obsolete `DocumentSerialCounter` entity | Replaced |

**Remaining** (resolved 2026-11-06, INTEGRATION §11): N-3 `documents.reprint` now also granted to `hq_documents_unit_head` for central documents (T015, T045, http-api, research); C-18 signatories naming editable in UI; C-19 PDF visual sign-off by client at the T001/T002 spike. plan/research/quickstart keep stale wording — tasks.md authoritative.
