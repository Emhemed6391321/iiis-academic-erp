<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Exceptions\DeletionBlockedException;
use App\Http\Concerns\RespondsToBlockedDeletion;
use App\Services\Safety\DeletionGuard;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\User;
use App\Models\Role;
use App\Models\Branch;
use App\Models\JobPosition;
use App\Models\EmployeePlacement;
use App\Models\Permission;
use App\Models\SystemAuditTrail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

class UserController extends Controller
{
    use RespondsToBlockedDeletion;

    /**
     * Privilege-escalation guard: only a super admin may touch super admin accounts,
     * and only global-scope actors may hand out a global-scope role.
     */
    private function denyEscalation(?User $actor, ?User $target = null, ?int $roleId = null): ?JsonResponse
    {
        if (!$actor || $actor->isSuperAdmin()) {
            return null;
        }

        $role = $roleId ? Role::find($roleId) : null;
        $assignsPrivilegedRole = $role && ($role->name === 'super_admin'
            || ($role->scope_type === 'GLOBAL_SCOPE' && !$actor->hasGlobalAccessScope()));

        if (($target && $target->isSuperAdmin()) || $assignsPrivilegedRole) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: لا يمكنك إدارة حسابات المدير العام أو منح أدوار ذات صلاحيات أعلى من نطاقك.',
            ], 403);
        }

        return null;
    }

    /**
     * استعراض قائمة المستخدمين مع التصفية والبحث والإحصائيات وعزل الفروع
     */
    public function index(Request $request): JsonResponse
    {
        $currentUser = Auth::user();
        $query = User::with([
            'role.permissions',
            'branch',
            'currentPlacement.jobPosition',
            'currentPlacement.organizationalUnit',
            'directPermissions',
            'sections:departments.id',
        ]);

        // 1. تطبيق عزل الفروع: مستخدمو الفروع يشاهدون فقط مستخدمي فرعهم
        if ($currentUser && !$currentUser->hasGlobalAccessScope() && !empty($currentUser->branch_id)) {
            $query->where('branch_id', $currentUser->branch_id);
        } elseif ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        // 2. تصفية الدور الوظيفي
        if ($request->filled('role_id')) {
            $query->where('role_id', $request->role_id);
        }

        // 3. تصفية الحالة (نشط / غير نشط)
        if ($request->filled('status')) {
            if ($request->status === 'active') {
                $query->where('is_active', true);
            } elseif ($request->status === 'inactive') {
                $query->where('is_active', false);
            }
        }

        // 4. البحث النصي الذكي
        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                  ->orWhere('email', 'like', "%{$s}%")
                  ->orWhere('national_id', 'like', "%{$s}%")
                  ->orWhere('phone', 'like', "%{$s}%");
            });
        }

        $users = $query->orderBy('id', 'desc')->get();

        // 5. حساب إحصائيات لوحة IAM
        $statsBase = User::query();
        if ($currentUser && !$currentUser->hasGlobalAccessScope() && !empty($currentUser->branch_id)) {
            $statsBase->where('branch_id', $currentUser->branch_id);
        }

        $stats = [
            'total_users'       => (clone $statsBase)->count(),
            'active_users'      => (clone $statsBase)->where('is_active', true)->count(),
            'inactive_users'    => (clone $statsBase)->where('is_active', false)->count(),
            'branches_count'    => Branch::where('is_active', true)->count(),
        ];

        return response()->json([
            'success'       => true,
            'users'         => $users,
            'data'          => $users, // للتوافق التام مع أي نداء واجهة
            'roles'         => Role::with('permissions')->get(),
            'branches'      => Branch::all(['id', 'code', 'name', 'city']),
            'job_positions' => JobPosition::where('is_active', true)->get(['id', 'code', 'title', 'organizational_unit_id']),
            // sections can be handed out by the general administration only
            'sections'      => ($currentUser && $currentUser->hasGlobalAccessScope()) ? \App\Models\Department::where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            'stats'         => $stats,
        ]);
    }

    /**
     * إنشاء حساب مستخدم جديد
     */
    /** Arabic messages for the account form (the application has no Arabic validation language file). */
    private const ACCOUNT_MESSAGES = [
        'name.required' => 'الاسم الكامل مطلوب.',
        'email.required' => 'البريد الإلكتروني مطلوب.',
        'email.email' => 'صيغة البريد الإلكتروني غير صحيحة.',
        'email.unique' => 'هذا البريد الإلكتروني مستخدم في حساب آخر.',
        'national_id.size' => 'الرقم الوطني يجب أن يكون 12 خانة بالضبط، أو اترك الحقل فارغاً.',
        'national_id.unique' => 'هذا الرقم الوطني مسجل في حساب آخر.',
        'password.required' => 'كلمة المرور مطلوبة.',
        'password.min' => 'كلمة المرور يجب ألا تقل عن 8 خانات.',
        'role_id.required' => 'الدور الوظيفي مطلوب.',
        'role_id.exists' => 'الدور الوظيفي المختار غير موجود.',
        'branch_id.exists' => 'الفرع المختار غير موجود.',
        'job_position_id.exists' => 'المسمى الوظيفي المختار غير موجود أو غير مفعّل.',
    ];

    /**
     * Position rule on edit: an active position, or the one the user already holds
     * (it may have been deactivated since; keeping it must not block other edits).
     */
    private function editablePositionRule(User $user): \Closure
    {
        $currentId = $user->currentPlacement?->job_position_id;

        return function ($attribute, $value, $fail) use ($currentId) {
            if ($value === null || $value === '') {
                return;
            }
            if ($currentId && (int) $value === (int) $currentId && JobPosition::whereKey($value)->exists()) {
                return;
            }
            if (!JobPosition::whereKey($value)->where('is_active', true)->exists()) {
                $fail(self::ACCOUNT_MESSAGES['job_position_id.exists']);
            }
        };
    }

    /** End every open session of an account (database session driver only). */
    private function endSessions(User $user): void
    {
        if (config('session.driver') === 'database' && \Illuminate\Support\Facades\Schema::hasTable('sessions')) {
            \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)->delete();
        }
    }

    /**
     * Sections (شعب) of an account: only the general administration may set them. A branch manager's value is ignored,
     * the same way the branch field is forced for them. Returns an error response, or null when nothing is wrong.
     */
    private function checkSections(Request $request, ?User $actor): ?JsonResponse
    {
        if (!$actor || !$actor->hasGlobalAccessScope() || !$request->has('section_ids')) {
            return null;
        }
        $ids = array_values(array_unique(array_map('intval', (array) $request->input('section_ids', []))));
        if ($ids !== [] && \App\Models\Department::whereIn('id', $ids)->where('is_active', true)->count() !== count($ids)) {
            return response()->json(['success' => false, 'message' => 'إحدى الشعب المختارة غير موجودة أو غير مفعّلة.', 'errors' => ['section_ids' => ['إحدى الشعب المختارة غير موجودة أو غير مفعّلة.']]], 422);
        }

        return null;
    }

    private function syncSections(Request $request, ?User $actor, User $user, bool $isNew): void
    {
        if (!$actor || !$actor->hasGlobalAccessScope() || !$request->has('section_ids')) {
            return;
        }
        $ids = array_values(array_unique(array_map('intval', (array) $request->input('section_ids', []))));
        $old = $user->sections()->pluck('departments.id')->map(fn ($i) => (int) $i)->sort()->values()->all();
        $new = collect($ids)->sort()->values()->all();
        if ($old === $new) {
            return;
        }
        $user->sections()->sync($ids);
        $user->forgetSectionIds();
        $this->logAudit(
            'USER_SECTIONS_CHANGED',
            "تغيير شعب المستخدم: {$user->name} ({$user->email})",
            $user->branch_id,
            ['user_id' => $user->id, 'old_section_ids' => $old, 'new_section_ids' => $new]
        );
    }

    public function store(Request $request): JsonResponse
    {
        $currentUser = Auth::user();

        $validated = $request->validate([
            'name'               => 'required|string|max:150',
            'email'              => 'required|email|max:150|unique:users,email',
            'phone'              => 'nullable|string|max:30',
            'national_id'        => 'nullable|string|size:12|unique:users,national_id',
            'password'           => ['required', 'string', 'min:8'],
            'role_id'            => 'required|exists:roles,id',
            'branch_id'          => 'nullable|exists:branches,id',
            // Only active, approved positions can be assigned; a deactivated position keeps its history but is not assignable.
            'job_position_id'    => ['nullable', Rule::exists('job_positions', 'id')->where('is_active', true)],
            'is_active'          => 'boolean',
        ], self::ACCOUNT_MESSAGES);

        if ($denied = $this->denyEscalation($currentUser, null, (int) $validated['role_id'])) {
            return $denied;
        }

        // إلزام مستخدم الفرع بإنشاء المستخدم ضمن فرعه فقط
        if ($currentUser && !$currentUser->hasGlobalAccessScope()) {
            $validated['branch_id'] = $currentUser->branch_id;
        }

        $validated['password'] = Hash::make($validated['password']);
        $validated['is_active'] = $request->boolean('is_active', true);

        $jobPositionId = $validated['job_position_id'] ?? null;
        unset($validated['job_position_id']);

        if ($bad = $this->checkSections($request, $currentUser)) {
            return $bad;
        }

        $user = User::create($validated);
        $this->syncSections($request, $currentUser, $user, true);

        // ربط التسكين الإداري للموظف إن وجد
        if ($jobPositionId) {
            $jobPos = JobPosition::find($jobPositionId);
            EmployeePlacement::create([
                'user_id'                => $user->id,
                'job_position_id'        => $jobPositionId,
                'organizational_unit_id' => $jobPos ? $jobPos->organizational_unit_id : null,
                'branch_id'              => $user->branch_id,
                'start_date'             => Carbon::now(),
                'is_current'             => true,
                'status'                 => 'active',
                'notes'                  => 'تسكين وظيفي تلقائي عند إنشاء الحساب',
            ]);
        }

        // تسجيل العملية في سجل التدقيق الجنائي
        $this->logAudit(
            'USER_CREATED',
            "إنشاء حساب مستخدم جديد: {$user->name} ({$user->email}) وتعيين الدور: " . ($user->role ? $user->role->display_name : 'غير محدد'),
            $user->branch_id,
            [
                'created_user_id' => $user->id,
                'role_id'         => $user->role_id,
                'branch_id'       => $user->branch_id,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'تم إنشاء حساب المستخدم بنجاح وتعيين الصلاحيات المقررة.',
            'user'    => $user->load(['role', 'branch', 'currentPlacement.jobPosition']),
        ], 201);
    }

    /**
     * تعديل بيانات المستخدم
     */
    public function update(Request $request, User $user): JsonResponse
    {
        $currentUser = Auth::user();

        // حظر التعديل عبر الفروع لغير مسؤولي الإدارة العامة
        if ($currentUser && !$currentUser->hasGlobalAccessScope() && $user->branch_id != $currentUser->branch_id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بتعديل بيانات مستخدم يتبع فرعاً آخر.',
            ], 403);
        }

        $validated = $request->validate([
            'name'               => 'required|string|max:150',
            'email'              => 'required|email|max:150|unique:users,email,' . $user->id,
            'phone'              => 'nullable|string|max:30',
            'national_id'        => 'nullable|string|size:12|unique:users,national_id,' . $user->id,
            'role_id'            => 'required|exists:roles,id',
            'branch_id'          => 'nullable|exists:branches,id',
            // Only active, approved positions can be assigned; a deactivated position keeps its history but is not assignable.
            'job_position_id'    => ['nullable', $this->editablePositionRule($user)],
            'is_active'          => 'boolean',
            'password'           => ['nullable', 'string', 'min:8'],
        ], self::ACCOUNT_MESSAGES);

        if ($denied = $this->denyEscalation($currentUser, $user, (int) $validated['role_id'])) {
            return $denied;
        }

        if ($currentUser && !$currentUser->hasGlobalAccessScope()) {
            $validated['branch_id'] = $currentUser->branch_id;
        }

        $editingSelf = $currentUser && $currentUser->id === $user->id;
        $willBeActive = $request->has('is_active') ? $request->boolean('is_active') : (bool) $user->is_active;

        if ($editingSelf && !$willBeActive) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكنك تعطيل أو إيقاف حسابك الشخصي النشط.',
            ], 422);
        }

        if ($user->isSuperAdmin() && $user->is_active) {
            $newRole = Role::find((int) $validated['role_id']);
            $staysSuperAdmin = $newRole && $newRole->name === 'super_admin' && $willBeActive;
            if (!$staysSuperAdmin) {
                $activeSuperAdmins = User::whereHas('role', fn ($q) => $q->where('name', 'super_admin'))
                    ->where('is_active', true)->count();
                if ($activeSuperAdmins <= 1) {
                    return response()->json([
                        'success' => false,
                        'message' => 'لا يمكن إيقاف أو تغيير دور المدير العام الوحيد الفعال في المنظومة.',
                    ], 422);
                }
            }
        }

        $passwordChanged = !empty($validated['password']);
        if ($passwordChanged) {
            $validated['password'] = Hash::make($validated['password']);
            if (!$editingSelf) {
                $validated['must_change_password'] = true;
            }
        } else {
            unset($validated['password']);
        }

        $jobPositionId = $validated['job_position_id'] ?? null;
        unset($validated['job_position_id']);

        if ($bad = $this->checkSections($request, $currentUser)) {
            return $bad;
        }

        $user->update($validated);
        $this->syncSections($request, $currentUser, $user, false);

        if (($passwordChanged && !$editingSelf) || !$user->is_active) {
            $user->setRememberToken(\Illuminate\Support\Str::random(60));
            $user->save();
            $this->endSessions($user);
        }

        // تحديث أو إنشاء التسكين الوظيفي
        if ($jobPositionId) {
            $jobPos = JobPosition::find($jobPositionId);
            $currentPlacement = $user->currentPlacement;
            if ($currentPlacement) {
                $currentPlacement->update([
                    'job_position_id'        => $jobPositionId,
                    'organizational_unit_id' => $jobPos ? $jobPos->organizational_unit_id : $currentPlacement->organizational_unit_id,
                    'branch_id'              => $user->branch_id,
                ]);
            } else {
                EmployeePlacement::create([
                    'user_id'                => $user->id,
                    'job_position_id'        => $jobPositionId,
                    'organizational_unit_id' => $jobPos ? $jobPos->organizational_unit_id : null,
                    'branch_id'              => $user->branch_id,
                    'start_date'             => Carbon::now(),
                    'is_current'             => true,
                    'status'                 => 'active',
                ]);
            }
        }

        $this->logAudit(
            'USER_UPDATED',
            "تعديل بيانات الحساب للمستخدم: {$user->name} ({$user->email})",
            $user->branch_id,
            ['user_id' => $user->id]
        );

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث بيانات المستخدم بنجاح.',
            'user'    => $user->fresh(['role', 'branch', 'currentPlacement.jobPosition', 'directPermissions', 'sections:departments.id']),
        ]);
    }

    /**
     * تفعيل أو إيقاف حساب المستخدم
     */
    public function toggleStatus(Request $request, User $user): JsonResponse
    {
        $currentUser = Auth::user();

        if ($denied = $this->denyEscalation($currentUser, $user)) {
            return $denied;
        }

        // 1. لا يمكن للمستخدم إيقاف حسابه الشخصي
        if ($currentUser && $currentUser->id === $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكنك تعطيل أو إيقاف حسابك الشخصي النشط.',
            ], 422);
        }

        // 2. حماية المدير العام: لا يمكن إيقاف المدير العام إذا كان الحساب الوحيد النشط
        if ($user->isSuperAdmin() && $user->is_active) {
            $superAdminsCount = User::whereHas('role', function($q) {
                $q->where('name', 'super_admin');
            })->where('is_active', true)->count();

            if ($superAdminsCount <= 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'لا يمكن إيقاف حساب المدير العام الوحيد الفعال في المنظومة.',
                ], 422);
            }
        }

        // 3. عزل الفروع
        if ($currentUser && !$currentUser->hasGlobalAccessScope() && $user->branch_id != $currentUser->branch_id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بتعديل حالة مستخدم يتبع فرعاً آخر.',
            ], 403);
        }

        $user->is_active = !$user->is_active;
        $user->save();

        if (!$user->is_active) {
            $this->endSessions($user);
        }

        $actionText = $user->is_active ? 'تفعيل' : 'إيقاف وتعطيل';
        $this->logAudit(
            'USER_STATUS_TOGGLED',
            "{$actionText} حساب المستخدم: {$user->name} ({$user->email})",
            $user->branch_id,
            ['user_id' => $user->id, 'new_status' => $user->is_active]
        );

        return response()->json([
            'success'   => true,
            'is_active' => $user->is_active,
            'message'   => "تم {$actionText} حساب المستخدم بنجاح.",
            'user'      => $user->fresh(['role', 'branch', 'currentPlacement.jobPosition']),
        ]);
    }

    /**
     * حذف حساب مستخدم نهائياً — للمدير العام وحده.
     * يُشترط تأكيد كلمة مرور المدير العام، ولا يُحذف حسابه الشخصي ولا آخر مدير عام.
     * الحساب المرتبط بسجلات لا تقبل حذفه (دفعات درجات، طلبات نقل، مستندات...) يُرفض حذفه ويُعطَّل بدلاً من ذلك.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        $actor = Auth::user();

        if (!$actor || !$actor->isSuperAdmin()) {
            SystemAuditTrail::log(
                'UNAUTHORIZED_ACCESS_ATTEMPT',
                'محاولة حذف حساب مستخدم من غير المدير العام: ' . $user->email,
                ['target_user_id' => $user->id, 'path' => $request->path()],
                $actor?->id,
                $actor?->branch_id,
                null, null, [], [], 'WARNING', $request
            );

            return response()->json([
                'success' => false,
                'message' => 'حذف الحسابات محصور بالمدير العام.',
            ], 403);
        }

        $validated = $request->validate(['password' => 'required|string']);

        if (!Hash::check($validated['password'], $actor->password)) {
            return response()->json([
                'success' => false,
                'message' => 'كلمة مرور المدير العام غير صحيحة، فلم يُحذف الحساب.',
            ], 422);
        }

        if ($actor->id === $user->id) {
            return response()->json(['success' => false, 'message' => 'لا يمكنك حذف حسابك الشخصي.'], 422);
        }

        if ($user->isSuperAdmin()) {
            $superAdmins = User::whereHas('role', fn ($q) => $q->where('name', 'super_admin'))->count();
            if ($superAdmins <= 1) {
                return response()->json(['success' => false, 'message' => 'لا يمكن حذف آخر حساب مدير عام في المنظومة.'], 422);
            }
        }

        $snapshot = [
            'user_id'   => $user->id,
            'name'      => $user->name,
            'email'     => $user->email,
            'role'      => $user->role?->name,
            'branch_id' => $user->branch_id,
        ];

        $guard = app(DeletionGuard::class);
        try {
            // The append-only audit ledger forbids the FK SET NULL: refuse before the database is touched.
            $guard->assertDeletable('users', $user->id, $user->name);

            \Illuminate\Support\Facades\DB::transaction(function () use ($user, $guard) {
                $guard->assertDeletable('users', $user->id, $user->name);
                $user->directPermissions()->detach();
                EmployeePlacement::where('user_id', $user->id)->delete();
                \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)->delete();
                $user->delete();
            });
        } catch (DeletionBlockedException $e) {
            return $this->blockedDeletionResponse($e);
        } catch (\Illuminate\Database\QueryException $e) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن حذف هذا الحساب لارتباطه بسجلات في النظام (مثل الدرجات أو طلبات النقل أو المستندات). عطّل الحساب بدلاً من حذفه.',
            ], 422);
        }

        $this->logAudit(
            'USER_DELETED',
            "حذف حساب المستخدم نهائياً: {$snapshot['name']} ({$snapshot['email']})",
            $snapshot['branch_id'],
            $snapshot
        );

        return response()->json([
            'success' => true,
            'message' => 'تم حذف الحساب نهائياً.',
        ]);
    }

    /**
     * إعادة ضبط كلمة المرور للمستخدم
     */
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $currentUser = Auth::user();

        if ($denied = $this->denyEscalation($currentUser, $user)) {
            return $denied;
        }

        if ($currentUser && !$currentUser->hasGlobalAccessScope() && $user->branch_id != $currentUser->branch_id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بإعادة ضبط كلمة مرور مستخدم يتبع فرعاً آخر.',
            ], 403);
        }

        $request->validate([
            'password'              => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => 'required|string',
        ], [
            'password.required'  => 'يرجى إدخال كلمة المرور الجديدة.',
            'password.min'       => 'يجب ألا تقل كلمة المرور عن 8 خانات.',
            'password.confirmed' => 'تأكيد كلمة المرور غير متطابق.',
        ]);

        $resettingSelf = $currentUser && $currentUser->id === $user->id;

        $user->password = Hash::make($request->password);
        if (!$resettingSelf) {
            // The admin now knows this password: the owner must choose their own at next login,
            // and any session opened with the old password is ended.
            $user->must_change_password = true;
            $user->setRememberToken(\Illuminate\Support\Str::random(60));
        }
        $user->save();

        if (!$resettingSelf && config('session.driver') === 'database' && \Illuminate\Support\Facades\Schema::hasTable('sessions')) {
            \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        $this->logAudit(
            'USER_PASSWORD_RESET',
            "إعادة ضبط كلمة المرور الرسمية لحساب المستخدم: {$user->name} ({$user->email})",
            $user->branch_id,
            ['user_id' => $user->id]
        );

        return response()->json([
            'success' => true,
            'message' => 'تمت إعادة ضبط كلمة المرور للمستخدم بنجاح.',
        ]);
    }

    /**
     * جلب كافة الصلاحيات للمستخدم مع توضيح: الموروث من الدور، والممنوح/المحجوب استثنائياً
     */
    public function getUserPermissions(User $user): JsonResponse
    {
        $actor = Auth::user();
        if ($denied = $this->denyEscalation($actor, $user)) {
            return $denied;
        }
        if ($actor && !$actor->hasGlobalAccessScope() && $user->branch_id != $actor->branch_id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بعرض صلاحيات مستخدم يتبع فرعاً آخر.',
            ], 403);
        }

        $allPermissions = Permission::all();
        $rolePermissions = $user->role ? $user->role->permissions->pluck('id')->toArray() : [];
        $directPermissions = $user->directPermissions()->get();

        $permissionsDetailed = $allPermissions->map(function ($perm) use ($user, $rolePermissions, $directPermissions) {
            $isInherited = in_array($perm->id, $rolePermissions);
            $direct = $directPermissions->firstWhere('id', $perm->id);
            
            $overrideType = null; // null | 'granted' | 'revoked'
            if ($direct !== null) {
                $overrideType = (bool)$direct->pivot->is_granted ? 'granted' : 'revoked';
            }

            $effective = $user->hasPermission($perm->code);

            return [
                'id'             => $perm->id,
                'code'           => $perm->code,
                'module'         => $perm->module,
                'display_name'   => $perm->display_name,
                'is_inherited'   => $isInherited,
                'override_type'  => $overrideType, // 'granted', 'revoked', or null
                'effective'      => $effective,
            ];
        })->groupBy('module');

        return response()->json([
            'success'     => true,
            'user'        => $user->only(['id', 'name', 'email', 'role_id']),
            'role'        => $user->role,
            'permissions' => $permissionsDetailed,
        ]);
    }

    /**
     * حفظ التخصيصات والصلاحيات الخاصة للمستخدم (منح أو حجب استثنائي)
     */
    public function updateUserPermissions(Request $request, User $user): JsonResponse
    {
        $currentUser = Auth::user();

        // CRIT-3: منع رفع الصلاحيات الذاتي (Self Privilege Escalation)
        if (!$currentUser || $currentUser->id === $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكنك تعديل صلاحياتك الخاصة بنفسك.',
            ], 403);
        }

        // CRIT-3: Only users with MANAGE_USER_PERMISSIONS can override permissions
        if (!$currentUser->hasPermission('MANAGE_USER_PERMISSIONS')) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: إدارة الصلاحيات الاستثنائية للمستخدمين تتطلب صلاحية خاصة.',
            ], 403);
        }


        $request->validate([
            'overrides'                 => 'present|array',
            'overrides.*.permission_id' => 'required|exists:permissions,id',
            'overrides.*.override_type' => 'nullable|in:granted,revoked,none',
        ]);

        if ($denied = $this->denyEscalation($currentUser, $user)) {
            return $denied;
        }

        if (!$currentUser->hasGlobalAccessScope() && $user->branch_id != $currentUser->branch_id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بتعديل صلاحيات مستخدم يتبع فرعاً آخر.',
            ], 403);
        }

        // غير المدير العام لا يمنح صلاحية لا يملكها (الاستثناءات الممنوحة سابقاً تبقى كما هي)
        if (!$currentUser->isSuperAdmin()) {
            $alreadyGranted = $user->directPermissions()->wherePivot('is_granted', true)
                ->pluck('permissions.id')->map(fn ($id) => (int) $id)->all();
            $newlyGranted = collect($request->overrides)
                ->filter(fn ($item) => ($item['override_type'] ?? 'none') === 'granted')
                ->pluck('permission_id')->map(fn ($id) => (int) $id)
                ->reject(fn ($id) => in_array($id, $alreadyGranted, true))
                ->all();
            foreach (Permission::whereIn('id', $newlyGranted)->get() as $perm) {
                if (!$currentUser->hasPermission($perm->code)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'لا يمكنك منح صلاحية لا تملكها: ' . $perm->display_name,
                    ], 403);
                }
            }
        }

        // نقوم بإعداد مصفوفة المزامنة
        $syncData = [];
        foreach ($request->overrides as $item) {
            $type = $item['override_type'] ?? 'none';
            if ($type === 'granted') {
                $syncData[$item['permission_id']] = ['is_granted' => true];
            } elseif ($type === 'revoked') {
                $syncData[$item['permission_id']] = ['is_granted' => false];
            }
            // إذا كان none لا نضيفه للمزامنة وبالتالي يتم حذفه من الاستثناءات والعودة للدور
        }

        $user->directPermissions()->sync($syncData);

        $this->logAudit(
            'USER_PERMISSIONS_OVERRIDE',
            "تحديث الصلاحيات الاستثنائية الخاصة للمستخدم: {$user->name} ({$user->email})",
            $user->branch_id,
            ['user_id' => $user->id, 'overrides_count' => count($syncData)]
        );

        return response()->json([
            'success' => true,
            'message' => 'تم حفظ الصلاحيات الخاصة وتحديث صلاحيات المستخدم فورياً.',
            'user'    => $user->fresh(['role', 'directPermissions']),
        ]);
    }

    /**
     * تسجيل العملية في سجل التدقيق الجنائي
     */
    protected function logAudit(string $eventType, string $description, ?int $branchId, array $payload = []): void
    {
        try {
            SystemAuditTrail::create([
                'user_id'     => Auth::id(),
                'branch_id'   => $branchId ?? (Auth::user() ? Auth::user()->branch_id : null),
                'event_type'  => $eventType,
                'description' => $description,
                'ip_address'  => request()->ip(),
                'payload'     => array_merge($payload, [
                    'executor_id' => Auth::id(),
                    'user_agent'  => substr((string)request()->userAgent(), 0, 255),
                    'timestamp'   => Carbon::now()->toIso8601String(),
                ]),
                'created_at'  => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            // تجاهل لتجنب تعطيل العملية في حال وجود اختلافات حقول
        }
    }
}
