# Analysis — 001 Safety Foundation (speckit-analyze, 2026-11-06)

Saved by coordinator from the tasks agent report.

**Tasks**: 104 — Phase 0 HOTFIX 10, Setup 7, Foundational 15, US1 7, US2 13, US3 4, US4 10, US6 8, US5 7, US7 7, US8 6, Polish 10.
**MVP**: HOTFIX first (ships alone as 2.5.9, no migrations). Then Foundational + US1. Release-blocking set for 2.6.0: Foundational, US1, US2, US4, US6, US8. US5 (QR) and US7 (vault) may follow as 2.6.x.
**Coverage**: all 33 FR and 9 SC; no constitution violations.

## Findings (0 critical, 2 high, 6 medium, 3 low)
| Severity | Finding | Resolution |
|---|---|---|
| HIGH | Vault backup bug planned only inside 2.6.0 and only for 1 of 3 sites | Phase 0 hotfix covering EnterpriseBackupService.php:286, CreateEnterpriseBackup.php:63, SystemHealthController.php:76 |
| HIGH | Hotfix lacked its own changelog/SOP | T008 + T095 (SOP-SAF-01) |
| MEDIUM | QR service signature in research §7 differed from INTEGRATION | Patched |
| MEDIUM | deploy.ps1 edited twice | T037 leaves hook, T093 adds call |
| MEDIUM | Grade-entry load test belongs to 004 | Accepted; 001 benchmarks audit writes (T066) |
| MEDIUM | Plan scopes StudyTypeChangeRequest not named in FR-025 | Accepted; covered |
| MEDIUM | Legacy-vault migration pass + `--finalize` deferred | Accepted per FR-029 wording |
| LOW ×3 | Informational | — |

## Remaining
- Confirm hotfix version 2.5.9 (or fold into 2.6.0 by dropping T008/T010).
- `bacon/bacon-qr-code` on PHP 8.5.12 proven only by T100 with the production binary.
- Serialize edits to shared files: deploy.ps1, StudentController.php, config/admin_requests.php, routes/api.php, three UI files.
