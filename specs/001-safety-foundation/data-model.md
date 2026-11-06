# Data Model: Safety Foundation (Phase 0)

Rules for every migration here: additive only; `Schema::hasTable` / `hasColumn` / `hasIndex` guards; idempotent; no enum/CHECK columns (statuses are strings validated in PHP); no new FK to existing tables (SQLite cannot add them without a rebuild; new relations use indexed plain integer columns, justified per column); `down()` is a no-op for security objects (matches existing precedent in `2026_10_27_000001_enforce_role_scopes.php`).

## 1. `system_audit_trails` (extended) — migration `2026_11_10_000001_extend_system_audit_trails_for_protected_ledger`

Existing columns (unchanged): `id, user_id, branch_id, event_type(50), description, ip_address(45), payload(json), previous_hash(64), record_hash(64), staging_offline_hash, canonical_ledger_hash, is_offline_staged, staged_at, client_uuid, created_at`.

| New column | Type | Null | Index | Purpose |
|---|---|---|---|---|
| `chain_version` | unsignedTinyInteger default 1 | no | - | 1 = legacy formula, 2 = ledger formula. Backfilled implicitly by the default (existing rows = 1). |
| `chain_seq` | unsignedBigInteger | yes | **UNIQUE** `uq_audit_chain_seq` | Monotonic sequence of v2 rows; legacy rows keep NULL. Fork guard. |
| `entity_type` | string(100) | yes | idx `(entity_type, entity_id)` | e.g. `student_grade`, `administrative_request`. |
| `entity_id` | string(64) | yes | (same index) | string so composite/UUID keys fit. |
| `old_values` | text (json string) | yes | - | exact JSON string that was hashed. |
| `new_values` | text (json string) | yes | - | idem. |
| `reason` | text | yes | - | mandatory for events listed in `config/audit.php`. |
| `request_no` | string(40) | yes | idx | administrative request / unlock request number. |
| `approver_id` | unsignedBigInteger | yes | idx | approving user. **No FK** on purpose: FK `SET NULL` would mutate a hashed column. |

`user_id`, `branch_id`, `created_at` (second precision, `Y-m-d H:i:s`) are the actor / timestamp fields of the seven (spec FR-016): **actor** `user_id`, **time** `created_at`, **old** `old_values`, **new** `new_values`, **reason** `reason`, **request number** `request_no`, **approver** `approver_id`; plus `event_type`, `entity_type`, `entity_id`.

Hash material v2 (`record_hash` = sha256 of `json_encode` of this ordered list):
`["v2", previous_hash, chain_seq, created_at, event_type, user_id, branch_id, entity_type, entity_id, old_values, new_values, reason, request_no, approver_id, description, ip_address, payload]` — all values the raw strings/ints exactly as stored.

Triggers (sqlite only, created at the end of the migration):
`trg_audit_no_delete` (BEFORE DELETE -> ABORT) and `trg_audit_no_update` (BEFORE UPDATE ... WHEN NOT staged->canonical promotion -> ABORT).

Notes: `payload` keeps the legacy packed keys (`model_type`, `model_id`, `old_values`, `new_values`, `severity`) for rows written by `SystemAuditTrail::log()`; the new writer also fills the columns so they are queryable.

## 2. `backups_ledger` (extended) — `2026_11_10_000002_add_kind_to_backups_ledger_table`

| Column | Type | Null | Index | Purpose |
|---|---|---|---|---|
| `kind` | string(20) | yes | idx | `PREDEPLOY` for deploy snapshots; NULL for scheduled/manual/emergency (existing rows). |

`type` (enum-check: scheduled/manual/emergency) and `status` (enum-check) are **not** altered. Deploy snapshots use `type='manual'`, `status='completed'`, `kind='PREDEPLOY'`, and `manifest_metadata` JSON: `{release, git_sha, db_file, db_sha256, db_size_bytes, files_dir, rows:{table:count}, integrity:'ok', foreign_key_violations:n, free_space_bytes}`. `file_path` points at the snapshot (absolute path allowed; `verifyIntegrity()` is taught to accept absolute paths).

## 3. `grade_logs` (extended) — `2026_11_10_000003_link_grade_logs_to_audit_ledger`

| Column | Type | Null | Index | Purpose |
|---|---|---|---|---|
| `audit_entry_id` | unsignedBigInteger | yes | idx | `system_audit_trails.id` of the mirrored ledger row (no FK; both tables are append-only). |

Existing FK cascades (`student_grade_id`, `student_id`) are left untouched; protection is by DeletionGuard + builder/trigger. Triggers `trg_gradelog_no_delete` / `trg_gradelog_no_update` (sqlite) added in this migration (no legitimate update path exists, so no `WHEN` exception).

## 4. Lookup indexes — `2026_11_10_000004_add_branch_lookup_indexes`

All guarded by `Schema::hasIndex`:

| Table | Index |
|---|---|
| `student_documents` | `(student_id)` |
| `enrollment_status_requests` | `(student_id)` |
| `study_type_change_requests` | `(student_id)` |
| `student_transfers` | `(from_branch_id)`, `(to_branch_id)` |
| `administrative_requests` | `(branch_id)` |

## 5. No new tables

Configuration is file-based and versioned with the code, because it describes safety behaviour (not academic rules, Principle II):

### `config/deletion_guard.php`
```
entities: students | academic_years | study_years | departments | courses | users | branches | branch_classes
  each: blockers[] = {table, fk, label, [where]} ; blocker_columns[] = {column,label} ; alternative = {action,label,endpoint?}
```
(Blockers listed per entity in research.md §5; later phases append rows.)

### `config/audit.php`
```
reason_required_events: [GRADE_EDIT_AFTER_APPROVAL, GRADE_UNLOCKED, CORE_DATA_CHANGED, RULESET_CHANGED, DOCUMENT_REVOKED, ...]
approver_required_events: [GRADE_UNLOCKED, CORE_DATA_CHANGED, ...]
request_no_required_events: [GRADE_UNLOCKED, ...]
min_reason_length: 5
```

### `config/backup.php`
```
predeploy: dir (env BACKUP_PREDEPLOY_DIR), keep (env BACKUP_PREDEPLOY_KEEP=10, min 5), require_files (true), min_free_ratio
rehearsal: dir (storage/app/rehearsal), expected_data_migrations: []   # table names allowed to change count
```

## 6. Entities (spec Key Entities -> storage)

| Spec entity | Storage |
|---|---|
| BackupLedgerEntry | `backups_ledger` + `kind='PREDEPLOY'` + sidecar manifest |
| AuditEntry | `system_audit_trails` (v2 columns) |
| GradeLog | `grade_logs` (+ `audit_entry_id`) |
| DeletionGuard | `config/deletion_guard.php` + `Services/Safety/DeletionGuard` |
| SensitiveFile | existing student columns now holding `secure_vault/...` paths; `storage/app/private/secure_vault/**` |
| MigrationRehearsalReport | `storage/app/rehearsal/<ts>/report.json` |

## 7. State rules

- Audit row: created once; never updated (except staged->canonical promotion); never deleted.
- `chain_seq`: strictly `max+1`; gaps are verification failures.
- Predeploy ledger row: `completed` only after integrity + checksum pass; otherwise the row is marked `failed` and the file removed.
