{{-- The department's tabs, each shown to holders of its page's permission. --}}
@php
    $tUser = auth()->user();
    $tTabs = array_filter([
        ['home', '/teachers', 'الرئيسية', null],
        ['list', '/teachers/list', 'المعلمون', 'teachers.view'],
        ['movements', '/teachers/movements', 'النقل والتكليف', 'teachers.transfers.request|teachers.transfers.decide'],
        ['classes', '/teachers/classes', 'الفصول والإسناد', 'teachers.timetable.view'],
        ['timetable', '/teachers/timetable', 'جداول الحصص', 'teachers.timetable.view'],
        ['attendance', '/teachers/attendance', 'الحضور', 'teachers.attendance'],
        ['substitutions', '/teachers/substitutions', 'حصص الاحتياط', 'teachers.attendance'],
        ['reserves', '/teachers/reserves', 'جدول الاحتياط', 'teachers.timetable.view'],
        ['visits', '/teachers/visits', 'التوجيه', 'teachers.visits|teachers.reports'],
        ['reports', '/teachers/reports', 'التقارير', 'teachers.reports'],
        ['settings', '/teachers/settings', 'الإعدادات', 'teachers.settings|teachers.timetable.manage'],
    ], fn ($tab) => $tab[3] === null || $tUser->hasPermission($tab[3]));
@endphp
<nav class="t-nav" aria-label="قسم شؤون المعلمين">
    @foreach ($tTabs as [$tKey, $tHref, $tLabel])
        <a href="{{ $tHref }}" @if (($active ?? '') === $tKey) aria-current="page" @endif>{{ $tLabel }}</a>
    @endforeach
</nav>
