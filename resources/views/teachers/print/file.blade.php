{{-- 010: the printed file of a teacher. Notes and documents are not printed. --}}
@extends('documents._print_layout')

@section('body')
@php
    $t = $p['file']['teacher'];
    $quals = collect($p['file']['qualifications'])->whereNull('cancelled_at');
    $facts = [
        'رقم الملف' => $t['file_number'], 'الاسم الكامل' => $t['full_name'],
        'رقم الهوية' => $t['identity_number'], 'الجنسية' => $t['nationality'],
        'الجنس' => $t['gender_label'], 'تاريخ الميلاد' => $t['birth_date'],
        'الهاتف' => $t['phone'], 'العنوان' => $t['address'],
        'المسمى الوظيفي' => $t['job_title_label'], 'نوع التعاقد' => $t['contract_type_label'],
        'التخصص' => $t['specialization'], 'تاريخ التعيين' => $t['appointment_date'],
        'تاريخ المباشرة' => $t['service_start_date'], 'سنوات الخدمة' => $t['service_years'],
        'الحالة' => $t['status_label'], 'التوثيق' => $t['is_verified'] ? 'موثق' : 'غير موثق',
    ];
    if ($t['status'] === 'ENDED') {
        $facts += ['تاريخ انتهاء الخدمة' => $t['ended_on'], 'سبب انتهاء الخدمة' => $t['end_reason_label']];
    }
    // numbers and dates read left to right inside the Arabic sheet
    $dir = fn ($value) => preg_match('/\p{Arabic}/u', (string) $value) ? 'rtl' : 'ltr';
@endphp
<style>.facts th { width: 19%; text-align: right; } .facts td { width: 31%; } .grid td, .grid th { padding: 4px 8px; }</style>
<h2>البيانات الأساسية</h2>
<table class="grid facts">
    @foreach (array_chunk($facts, 2, true) as $pair)
        <tr>
            @foreach ($pair as $label => $value)
                <th>{{ $label }}</th><td><span dir="{{ $dir($value) }}">{{ $value ?? '-' }}</span></td>
            @endforeach
            @if (count($pair) === 1)<th></th><td></td>@endif
        </tr>
    @endforeach
</table>

<h2>العمل في الفروع</h2>
<table class="grid">
    <thead><tr><th>الفرع</th><th>الصفة</th><th>المسمى</th><th>من</th><th>إلى</th></tr></thead>
    <tbody>
        @foreach ($p['file']['postings'] as $posting)
            <tr>
                <td>{{ $posting['branch_name'] }}</td>
                <td class="center">{{ $posting['is_primary'] ? 'أساسي' : 'إضافي' }}</td>
                <td>{{ $posting['job_title_label'] }}</td>
                <td class="num"><span dir="ltr">{{ $posting['start_date'] }}</span></td>
                <td class="num"><span dir="ltr">{{ $posting['end_date'] ?? '-' }}</span></td>
            </tr>
        @endforeach
    </tbody>
</table>

@if ($quals->isNotEmpty())
    <h2>المؤهلات والدورات</h2>
    <table class="grid">
        <thead><tr><th>النوع</th><th>المسمى</th><th>الجهة</th><th>التخصص</th><th>السنة</th><th>الساعات</th></tr></thead>
        <tbody>
            @foreach ($quals as $q)
                <tr>
                    <td>{{ $q['kind'] === 'DEGREE' ? $q['degree_level_label'] : 'دورة' }}</td>
                    <td>{{ $q['title'] }}</td>
                    <td>{{ $q['institution'] ?? '-' }}</td>
                    <td>{{ $q['major'] ?? '-' }}</td>
                    <td class="num"><span dir="ltr">{{ $q['year'] ?? '-' }}</span></td>
                    <td class="num"><span dir="ltr">{{ $q['hours'] ?? '-' }}</span></td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

@if ($p['file']['assignments'])
    <h2>الإسناد في العام الدراسي {{ $p['file']['year_name'] }}</h2>
    <table class="grid">
        <thead><tr><th>المقرر</th><th>الفصل</th><th>الفرع</th><th>الحصص الأسبوعية</th></tr></thead>
        <tbody>
            @foreach ($p['file']['assignments'] as $a)
                <tr><td>{{ $a['course'] }}</td><td>{{ $a['class'] }}</td><td>{{ $a['branch_name'] }}</td><td class="num"><span dir="ltr">{{ $a['weekly_periods'] }}</span></td></tr>
            @endforeach
        </tbody>
    </table>
@endif
@endsection
