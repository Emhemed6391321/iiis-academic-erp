{{-- The dashboard script (about 560 KB) has no Blade code, so the browser keeps it as a separate file.
     Everything that differs per user or per request is passed in dashBoot below. --}}
@php
    $scriptsPath = resource_path('views/dashboard/modals/scripts.blade.php');
    $scriptsView = file_get_contents($scriptsPath);
    $bootUser = auth()->user();
    $bootYear = $currentAcademicYear ?? null;
    $dashBoot = [
        'initialSection'     => $initialSection ?? null,
        'initialCourseId'    => isset($initialCourseId) ? (int) $initialCourseId : null,
        'initialSettingsTab' => $initialSettingsTab ?? null,
        'initialAction'      => $initialAction ?? null,
        'yearId'             => (string) ($bootYear ? $bootYear->id : 1),
        'yearName'           => $bootYear ? $bootYear->name : '2026-2027',
        'yearOptions'        => $allAcademicYears->map(fn ($y) => ['id' => $y->id, 'name' => $y->name])->values(),
        'years'              => $allAcademicYears,
        'activeYear'         => $bootYear,
        'studyYears'         => \App\Models\StudyYear::orderBy('level_order')->get(['id', 'name']),
        'authUserName'       => $bootUser->name ?? '',
        'user'               => [
            'id'          => (int) ($bootUser->id ?? 1),
            'name'        => $bootUser->name ?? 'المدير العام للمعهد التخصصي',
            'email'       => $bootUser->email ?? 'admin@iiis.sch.ly',
            'phone'       => $bootUser->phone ?? '091-0000000',
            'national_id' => $bootUser->national_id ?? '119000000000',
            'role_name'   => $bootUser->role->display_name ?? 'المدير العام',
            'scope_type'  => $bootUser->role->scope_type ?? 'GLOBAL_SCOPE',
            'branch_name' => $bootUser->branch->name ?? 'الإدارة المركزية العامة',
            'created_at'  => ($bootUser->created_at ?? null) ? $bootUser->created_at->format('Y-m-d') : '2026-01-01',
        ],
        'isSuperAdmin'       => (bool) ($bootUser && $bootUser->isSuperAdmin()),
        'userScope'          => ($bootUser && $bootUser->hasGlobalAccessScope()) ? 'HQ' : 'BRANCH',
        'userBranchId'       => ($bootUser->branch_id ?? null) === null ? null : (int) $bootUser->branch_id,
        'userPermissions'    => $bootUser ? $bootUser->getAllPermissionsList() : [],
        'profile'            => $instituteProfile ?? \App\Services\AdminSettingsService::getInstituteProfile(),
        'appearance'         => [
            'current' => \App\Services\AppearanceService::current(),
            'options' => \Illuminate\Support\Arr::only(config('appearance'), ['default', 'colors', 'fonts', 'sizes']),
        ],
        'minReason'          => (int) config('audit.min_reason_length', 5),
    ];
@endphp
    <script>window.dashBoot = {{ \Illuminate\Support\Js::from($dashBoot) }};</script>
    <script src="{{ route('dashboard-scripts.js', ['v' => filemtime($scriptsPath)]) }}"></script>
{!! substr($scriptsView, strpos($scriptsView, '</script>') + 9) !!}
