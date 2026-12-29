<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherPosting;
use App\Models\User;
use App\Services\AdminSettingsService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Qr\LocalQrService;
use App\Services\SecureFileVaultService;
use App\Services\Teachers\TeacherAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

/** Identity cards of teachers (from their file) and employees (from their account): the printed card, its photo, and the page its QR opens. */
class StaffCardController extends Controller
{
    public function __construct(private readonly SecureFileVaultService $vault, private readonly LocalQrService $qr, private readonly AuditLedger $audit) {}

    public function teacher(Request $request, int $id): View
    {
        return $this->card($request, Teacher::query()->findOrFail($id));
    }

    public function employee(Request $request, int $id): View
    {
        return $this->card($request, $this->findEmployee($request->user(), $id));
    }

    public function teacherPhoto(Request $request, int $id): RedirectResponse
    {
        return $this->savePhoto($request, Teacher::query()->findOrFail($id));
    }

    public function employeePhoto(Request $request, int $id): RedirectResponse
    {
        return $this->savePhoto($request, $this->findEmployee($request->user(), $id));
    }

    /** What the QR opens, without a login: only a signed link is answered, and never with the national number. */
    public function check(Request $request, string $kind, int $id): Response
    {
        $owner = match (true) {
            ! $request->hasValidSignature(false) => null,
            $kind === 'teacher' => Teacher::withoutGlobalScopes()->find($id),
            default => User::query()->find($id),
        };
        $card = null;
        if ($owner && $this->isWorking($owner)) {
            $data = $this->data($owner);
            $card = ['الاسم' => $data['name']] + $data['facts'] + ['جهة العمل' => $data['workplace']];
        }

        return response()->view('card_check', [
            'title' => 'التحقق من بطاقة هوية', 'card' => $card, 'instituteName' => AdminSettingsService::getInstituteProfile()['institute_name'],
            'match' => 'طابق الاسم والوظيفة مع المكتوب في البطاقة.', 'refused' => 'راجع إدارة المعهد للتأكد من صاحب البطاقة.',
        ], $card ? 200 : 404)->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function card(Request $request, Teacher|User $owner): View
    {
        abort_unless($this->isWorking($owner), 403, 'صاحب الملف ليس على رأس العمل، فلا تُطبع له بطاقة.');
        $kind = $owner instanceof Teacher ? 'teacher' : 'employee';
        try { // relative signature, so it does not depend on the host or the proxy
            $qr = $this->qr->dataUri(url(URL::signedRoute('staff-card.check', ['kind' => $kind, 'id' => $owner->id], null, false)), 240, 'L');
        } catch (RuntimeException) {
            $qr = null;
        }

        return view('staff_card', $this->data($owner) + [
            'letterhead' => AdminSettingsService::letterhead(),
            'photo' => $this->vault->thumbnail($owner->photo_path, 500),
            'qr' => $qr,
            'photoUrl' => $this->canChangePhoto($request->user(), $owner) ? $request->url() . '/photo' : null,
        ]);
    }

    private function savePhoto(Request $request, Teacher|User $owner): RedirectResponse
    {
        abort_unless($this->canChangePhoto($request->user(), $owner), 403, 'لا تملك صلاحية تغيير هذه الصورة.');
        // the page sends a reduced copy (staff_card.blade.php); a full camera picture would need more memory than the server gives one request
        $request->validate(['photo' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:2048', 'dimensions:max_width=2000,max_height=2000']], [
            'photo.required' => 'اختر الصورة.', 'photo.dimensions' => 'أبعاد الصورة أكبر من 2000 نقطة.', 'photo.max' => 'حجم الصورة أكبر من 2 ميغابايت.', 'photo.*' => 'الملف ليس صورة JPG أو PNG.',
        ]);
        $isTeacher = $owner instanceof Teacher;
        $stored = $this->vault->storeSecure($request->file('photo'), $isTeacher ? 'teachers/photos' : 'users/photos', $owner->branch_id);
        if (! $stored['success']) {
            throw ValidationException::withMessages(['photo' => $stored['error']]);
        }
        try {
            DB::transaction(function () use ($owner, $isTeacher, $stored) {
                $owner->forceFill(['photo_path' => $stored['path']])->save();
                $this->audit->record(new AuditRecord(
                    eventType: 'STAFF_PHOTO_CHANGED', entityType: $isTeacher ? 'teacher' : 'user', entityId: $owner->id, branchId: $owner->branch_id,
                    description: 'تغيير صورة بطاقة الهوية: ' . ($isTeacher ? $owner->file_number : $owner->name),
                ));
            });
        } catch (\Throwable $e) {
            $this->vault->discard([$stored['path']]);
            throw $e;
        }

        return back();
    }

    /** A branch user sees the accounts of their own branch only; the teachers' model already does the same for the files. */
    private function findEmployee(User $viewer, int $id): User
    {
        return User::query()->when(! $viewer->hasGlobalAccessScope(), fn ($q) => $q->where('branch_id', $viewer->branch_id ?? -1))->findOrFail($id);
    }

    private function canChangePhoto(User $viewer, Teacher|User $owner): bool
    {
        return $owner instanceof Teacher ? TeacherAccess::canEdit($viewer, $owner)
            : $viewer->hasPermission('users.manage') && ($viewer->isSuperAdmin() || ! $owner->isSuperAdmin());
    }

    private function isWorking(Teacher|User $owner): bool
    {
        return $owner instanceof Teacher ? $owner->isActive() : $owner->is_active;
    }

    /** @return array{title: string, name: string, identity: ?string, workplace: string, facts: array<string, ?string>} */
    private function data(Teacher|User $owner): array
    {
        // the QR may be opened by a signed-in user of another branch, so the scopes are left out here
        $workplace = Branch::withoutGlobalScopes()->find($owner->branch_id)?->name ?? 'الإدارة العامة';
        if ($owner instanceof User) {
            return ['title' => 'بطاقة موظف', 'name' => $owner->name, 'identity' => $owner->national_id, 'workplace' => $workplace,
                'facts' => ['الوظيفة' => $owner->currentPlacement?->jobPosition?->title ?? $owner->role?->display_name]];
        }
        $job = TeacherPosting::withoutGlobalScopes()->where('teacher_id', $owner->id)->where('branch_id', $owner->branch_id)->latest('id')->value('job_title');

        return ['title' => in_array($job, ['TEACHER', 'SENIOR_TEACHER'], true) ? 'بطاقة معلم' : 'بطاقة موظف', 'name' => $owner->full_name,
            'identity' => $owner->identity_number, 'workplace' => $workplace,
            'facts' => ['رقم الملف' => $owner->file_number, 'الوظيفة' => config("teachers.job_titles.{$job}"), 'التخصص' => $owner->specialization]];
    }
}
