<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'must_change_password',
        'password_changed_at',
        'branch_id',
        'role_id',
        'national_id',
        'phone',
        'is_active',
        'last_login_at',
        'last_login_ip',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'photo_path',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * الصلاحيات الخاصة والاستثنائية للمستخدم (منح أو حجب خاص).
     */
    public function directPermissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'user_permissions')
                    ->withPivot('is_granted')
                    ->withTimestamps();
    }

    /**
     * سجل التسكينات الإدارية والوظيفية للمستخدم.
     */
    public function placements(): HasMany
    {
        return $this->hasMany(EmployeePlacement::class);
    }

    /**
     * التسكين الوظيفي الإداري الحالي الفعال للمستخدم.
     */
    public function currentPlacement(): HasOne
    {
        return $this->hasOne(EmployeePlacement::class)->where('is_current', true)->latestOfMany();
    }

    public function isSuperAdmin(): bool
    {
        if ($this->role) {
            return in_array(strtolower($this->role->name), ['super_admin']);
        }
        return false;
    }

    public function isHQ(): bool
    {
        return $this->isSuperAdmin() || ($this->role && $this->role->isGlobal());
    }

    public function hasGlobalAccessScope(): bool
    {
        return $this->isHQ();
    }

    public function sections(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Department::class, 'user_sections', 'user_id', 'department_id')->withTimestamps();
    }

    /** @var int[]|null */
    private ?array $sectionIdsCache = null;

    /**
     * The sections this user is limited to. An empty list means unrestricted (the whole branch);
     * a global-scope user is never restricted, even if rows exist.
     *
     * @return int[]
     */
    public function sectionIds(): array
    {
        if ($this->sectionIdsCache !== null) {
            return $this->sectionIdsCache;
        }
        if ($this->hasGlobalAccessScope() || ! \Illuminate\Support\Facades\Schema::hasTable('user_sections')) {
            return $this->sectionIdsCache = [];
        }

        return $this->sectionIdsCache = \Illuminate\Support\Facades\DB::table('user_sections')
            ->where('user_id', $this->id)->pluck('department_id')->map(fn ($i) => (int) $i)->all();
    }

    public function forgetSectionIds(): void
    {
        $this->sectionIdsCache = null;
    }

    public function isSectionRestricted(): bool
    {
        return $this->sectionIds() !== [];
    }

    /** True when the user may see/enter this enrollment (unrestricted, or its section is one of theirs). */
    public function canSeeEnrollmentSection(?int $departmentId): bool
    {
        $ids = $this->sectionIds();

        return $ids === [] || ($departmentId !== null && in_array($departmentId, $ids, true));
    }

    /**
     * فحص الصلاحية مع احترام الترتيب الأمني:
     * 1. المدير العام يمتلك كافة الصلاحيات حكماً.
     * 2. الصلاحية الخاصة للمستخدم (إذا تم منحها أو حجبها استثنائياً).
     * 3. الصلاحية الموروثة من الدور الوظيفي.
     * يدعم فحص عدة صلاحيات مفصولة برمز '|' (يكفي امتلاك إحداها).
     */
    public function hasPermission(string $permissionCode): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        // دعم فحص عدة صلاحيات OR عبر رمز '|' أو ','
        if (str_contains($permissionCode, '|') || str_contains($permissionCode, ',')) {
            $codes = preg_split('/[|,]/', $permissionCode, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($codes as $code) {
                if ($this->hasSinglePermission(trim($code))) {
                    return true;
                }
            }
            return false;
        }

        return $this->hasSinglePermission($permissionCode);
    }

    /**
     * فحص صلاحية فردية واحدة.
     */
    protected function hasSinglePermission(string $code): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        // 1. فحص الصلاحية الخاصة المباشرة للمستخدم (Direct Override)
        $direct = $this->directPermissions->firstWhere('code', $code);
        if ($direct !== null) {
            return (bool) $direct->pivot->is_granted;
        }

        // 2. فحص الصلاحية الموروثة من الدور
        if (!$this->role) {
            return false;
        }

        return $this->role->permissions->contains('code', $code);
    }

    /**
     * الحصول على القائمة الكاملة لكافة أكواد الصلاحيات الممنوحة للمستخدم.
     */
    public function getAllPermissionsList(): array
    {
        if ($this->isSuperAdmin()) {
            return Permission::pluck('code')->all();
        }

        $rolePermissions = $this->role ? $this->role->permissions->pluck('code')->all() : [];

        // Direct granted permissions
        $grantedDirect = $this->directPermissions()
            ->wherePivot('is_granted', true)
            ->pluck('code')
            ->all();

        // Direct revoked permissions
        $revokedDirect = $this->directPermissions()
            ->wherePivot('is_granted', false)
            ->pluck('code')
            ->all();

        $all = array_unique(array_merge($rolePermissions, $grantedDirect));
        return array_values(array_diff($all, $revokedDirect));
    }
}
