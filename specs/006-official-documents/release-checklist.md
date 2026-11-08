# Release checklist: 006 official documents (changelog 2.11.0)

Items that need the PRODUCTION server or the client. Nothing here was run by the development agent. The module `official_documents` ships CLOSED (the old `documents.use_new_issuance` flag no longer exists, K-3); it is opened only by an explicit, separate decision per release.

## Before deploy (blocking)

1. **mPDF spike R14 (T001/T002) including `ext-gd`.** On the production binary (FrankenPHP v1.13.3 `-gnu`, PHP 8.5.12) run `/usr/local/bin/frankenphp php-cli -m` and confirm `mbstring`, `gd`, `zlib`, `intl`. **`composer install` FAILS without `ext-gd` once `mpdf/mpdf` is in `composer.lock`**, so this check must happen BEFORE the deploy that carries the lock file. If `gd` is missing, either add it to the build or do not deploy this release. Record the result in `research.md` section "R14 Spike result" (`documents.renderer = mpdf` only if every criterion passes, otherwise `html`).
2. **Fonts (T004) and decision V-5.** DejaVu (bundled inside mpdf) is accepted as the Arabic PDF font; Cairo/OFL under `resources/fonts/` stays optional and is not required. No font folder has to ship.
3. **`DOCUMENT_SIGNATURE_KEY`** must exist in the server `.env` before the first issue (a long random value). **Never rotate it afterwards**: every issued document is HMAC-signed with it and would stop verifying.
4. **Backup** of the database and of `storage/app/private/issued_documents` (the archive folder is covered by the 001 backup; confirm it is included). Rollback = restore the backup, not `migrate:rollback`.
5. **Migrations 2026_12_20_000001 to 000008** (all additive, guarded, idempotent; `down()` refuses once data exists). T074: rehearse them on a restored production copy with `iiis:rehearse-migration` (each < 30 s, `document_verifications` count unchanged, existing `official_document_signatories` rows untouched) and record the result in `quickstart.md`.
6. Scheduler: the server must already run `schedule:run` every minute (needed by `documents:process-batch`, `documents:verify-archive`; no queue worker is required).

## After deploy

7. Seed the changelog (`deploy.ps1` seeds `SystemChangelogSeeder`); confirm the sidebar shows v2.11.0.
8. Run `php artisan documents:verify-archive` once (expects zero documents, exit 0).
9. Super admin opens the module `official_documents` ONLY after step 10, with a written reason, for ONE pilot branch first.
10. **Signatory names must be entered or issuing is blocked.** In the signatories settings screen, for every document code enter the title and the printed name of each required slot (the field «الاسم المطبوع» is for people who are not system users, e.g. the minister). An empty required name returns `SIGNATORY_MISSING` and no serial is consumed. Header texts and slot titles are placeholders (decision V-3) the client edits.
11. Client visual sign-off of one PDF/HTML sample per document type (C-19) before the module is opened to all branches.
12. Decision K-3: there is no separate flag. The moment `official_documents` is opened, the conduct certificate and student ID letter buttons use the new issuance (serial, QR, archive); while the module is closed the legacy behaviour is unchanged. Get the client's visual sign-off of those two samples (step 11) BEFORE opening the module.

## Decisions left at their defaults (client may change)

- A reprint carries no «reprint» watermark: the archived bytes are streamed unchanged (SC-004).
- K-10: the FIRST print of a document needs no reason; every later reprint requires a written reason (min 5 characters), audited.
- A `PENDING_CENTRAL` document is not printable until centrally approved.
- Seeded signature slots are `prepared_by` / `approved_by` (and `central_approved_by` for the transfer transcript). FR-003 lists three signatories for some types (minister + general director + exams director for the diploma transcript, etc.): K-12: a third slot `third_signatory` is seeded for the diploma transcript, the diploma statement and the other three-signature types; the client fills its title and name in the signatories settings.
- K-1: `SEAT_NUMBERS_LIST` and `MARK_SHEET` are print-only operational sheets: no archive row, no serial, one audit entry per print (`/api/v1/documents/sheets/...`).
- Hijri day offset +1 (V-4), public page shows the full name (V-1), per-subject «الحالة» column kept (V-2).
