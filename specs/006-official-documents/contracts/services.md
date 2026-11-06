> **Aligned with INTEGRATION.md** (2026-11-06) - `SerialNumberAllocator` -> `DocumentSerialAssigner` (calls 001 `issueInt`); `ResultsReader` -> 005 `ResultsReadModel` + `ResultGate`; `Enrollment` -> `StudentEnrollment`; QR via `LocalQrService`; PDF via `PdfRenderer`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Internal Service Contracts — 006

```php
interface DocumentRenderer {
    /** @return RenderedDocument {bytes:string, mime:string, ext:'pdf'|'html', renderer:string, version:string} */
    public function render(string $view, array $payload, array $templateConfig): RenderedDocument;
}
// MpdfRenderer (افتراضي) | HtmlSnapshotRenderer (احتياطي، يخزّن HTML ويطبعه المتصفح)

final class DocumentSerialAssigner {   // wraps App\Services\Safety\SerialNumberAllocator::issueInt
    /** معاملة IMMEDIATE قصيرة: max+1 ثم insert لصف ISSUING؛ يعيد المحاولة على UniqueConstraintViolation (≤5). */
    public function allocate(DocumentType $type, int $serialYear, array $rowAttributes): IssuedDocument;
}

final class IssuanceGate {
    /** @throws IssuanceBlocked(code, message_ar) */
    public function check(DocumentType $t, Student $s, ?StudentEnrollment $e, ?string $round, User $actor): GateResult;
}

// ResultsReader retired: inject App\Contracts\Results\ResultsReadModel (005) and call ResultGate::assert('OFFICIAL_DOCUMENTS', ...) from IssuanceGate
interface ResultsReadModel {   // owned by 005; shown here for reference only
    public function centralApproved(int $enrollmentId, string $round): bool;
    public function forDocument(int $enrollmentId, string $round): ResultView; // أسطر، مجاميع، نسبة، تقدير، نتيجة عامة
}

final class DocumentIssuanceService {
    public function issue(IssueRequest $r, User $actor): IssuedDocument;       // البوابة→تخصيص رقم→بناء الحمولة→توليد→حفظ ملف+لقطة→HMAC→تدقيق
    public function reprint(IssuedDocument $d, User $actor): StreamedResponse; // يتحقق sha256 ثم يبث
    public function reissue(IssuedDocument $d, string $reason, User $actor): IssuedDocument;
    public function revoke(IssuedDocument $d, string $reason, User $actor): void;
    public function approveCentral(IssuedDocument $d, User $actor): void;
}
```
**ترتيب الإصدار (لا يُغيَّر)**: ① Gate ② تخصيص الرقم (معاملة 1، حالة ISSUING) ③ PayloadBuilder (يقرأ الموقّعين من الخادم) ④ Render + QR (خارج المعاملة) ⑤ كتابة الملف على القرص الخاص ⑥ معاملة 2: حفظ اللقطة + sha256 + HMAC + الحالة (VALID أو PENDING_CENTRAL) + حدث + إدخال تدقيق ⑦ عند أي فشل في ④–⑥: الحالة VOID + سبب + حذف الملف الناقص فقط إن لم يُسجَّل (ملف غير مرجعي). فشل التدقيق في ⑥ يُرجع المعاملة 2 ويُسجَّل VOID.

**Template payload keys (ثابتة)**: `header{gov,ministry,department,institute,city,logos}`, `doc{title,serial,qr_svg,issued_hijri,issued_gregorian,gender_forms}`, `student{full_name,mother_name,gender,nationality,birth_date,national_or_passport,academic_number?,seat_no}`, `enrollment{type,level,section,year_hijri,year_gregorian,branch}`, `rows[]{no,subject,max,min,coursework?,round1?,round2?,total}`, `totals{student_total,max_total,percentage,band,general_result}`, `signatories[]{slot_key,title,name,show_name,show_title}`, `footer{text}`.

**ثوابت الاختبار**: القالب لا يحسب شيئاً؛ يمنع أي `@php` حسابي (اختبار static يبحث عن عمليات حسابية في Blade الوثائق).
