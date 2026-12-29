@extends('documents._print_layout')
@php
    use App\Support\AcademicLabels as L;
@endphp

@section('body')
<style>.grid.rules td, .grid.rules th { font-size: 8.5pt; }</style>
<table class="ctx">
    <tr>
        <td>العام الدراسي: <strong>{{ $year->name }}</strong></td>
        <td>رقم الإصدار: <strong>{{ $version->version_no }}</strong></td>
        <td>الحالة: <strong>{{ L::status($version->status) }}</strong></td>
        <td>تاريخ النشر: <strong><span class="num">{{ \App\Support\InstituteClock::show($version->published_at) ?? '-' }}</span></strong></td>
    </tr>
    @if ($version->change_reason)
        <tr><td colspan="4">سبب الإصدار: {{ $version->change_reason }}</td></tr>
    @endif
    <tr><td colspan="4" class="muted">رمز المطابقة: <span dir="ltr">{{ $version->content_hash ?? 'غير منشور بعد' }}</span></td></tr>
</table>

@if (count($validation['errors']) > 0)
    <div class="ctx" style="border-color: #f59e0b; background: #fffbeb; padding: 4px 8px;"><strong>تنبيه:</strong> هذا الإصدار به {{ count($validation['errors']) }} خطأ يمنع نشره.</div>
@endif

<h2>سياسة العام</h2>

<h3>فئات التقدير</h3>
<table class="grid">
    <thead><tr><th>التقدير</th><th>من</th><th>إلى</th></tr></thead>
    <tbody>
        @foreach ($bands as $band)
            <tr><td>{{ $band['label'] }}</td><td class="num">{{ $band['from'] }}</td><td class="num">{{ $band['to'] }}</td></tr>
        @endforeach
    </tbody>
</table>

@if (count($expectedTotals) > 0)
    <h3>مجموع الدرجات العظمى لكل سنة</h3>
    <table class="grid">
        <tbody>
            @foreach ($expectedTotals as [$label, $value])
                <tr><td>{{ $label }}</td><td class="num">{{ $value }}</td></tr>
            @endforeach
        </tbody>
    </table>
@endif

@foreach ($policySections as $title => $rows)
    <h3>{{ $title }}</h3>
    <table class="grid">
        <tbody>
            @foreach ($rows as [$label, $value])
                <tr><th style="width: 55%; text-align: right; font-weight: 400;">{{ $label }}</th><td>{{ $value }}</td></tr>
            @endforeach
        </tbody>
    </table>
@endforeach

@foreach ($levels as $level => $rules)
    <h2>قواعد المقررات - السنة {{ [1 => 'الأولى', 2 => 'الثانية', 3 => 'الثالثة'][$level] ?? $level }}</h2>
    @if (count($rules) === 0)
        <p>لا توجد قواعد مقررات لهذا المستوى في هذا الإصدار.</p>
    @else
        @foreach (['REGULAR', 'INTISAB'] as $type)
            @php($typeRules = array_values(array_filter($rules, fn ($r) => $r['enrollment_type'] === $type)))
            @if (count($typeRules) > 0)
                <h3>صفة القيد: {{ L::type($type) }}</h3>
                <table class="grid">
                    <thead>
                        <tr>
                            <th>المقرر</th><th>الرمز</th><th>الدرجة العظمى</th><th>الدرجة الصغرى</th><th>أعمال السنة</th><th>الامتحان</th>
                            <th>حد الامتحان</th><th>الرفع</th><th>الفترات</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($typeRules as $rule)
                            <tr>
                                <td>{{ $rule['name'] }}</td>
                                <td class="num">{{ $rule['official_code'] ?? '—' }}</td>
                                <td class="num">{{ L::mark($rule['max_mark']) }}</td>
                                <td class="num">{{ L::mark($rule['min_mark']) }}</td>
                                <td class="num">{{ L::mark($rule['max_coursework']) }}</td>
                                <td class="num">{{ L::mark($rule['max_exam']) }}</td>
                                <td>{{ L::examMin($rule) }}</td>
                                <td>{{ L::raise($rule) }}</td>
                                <td>
                                    @foreach ($rule['terms'] as $term)
                                        {{ $term['label'] ?? '' ?: L::pick(L::TERM_KIND, $term['kind'] ?? null) }}@if (! $loop->last)، @endif
                                    @endforeach
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endforeach
    @endif
@endforeach
@endsection
