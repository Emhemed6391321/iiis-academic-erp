{{-- The year-end results sheet of a round (owner sample 2026-12-22): one table per section and system, students grouped by result,
     each subject split into its columns then its total, then the statistics of the round. Values only: everything comes from
     OperationalSheetService::termMarks (YearResultsSheet). --}}
@extends('documents._sheet_layout')
@section('context')
<style>
    /* A3 landscape (owner 2026-12-22): light greys, one dark rule at the start of each subject, the student's total stands out */
    @page { size: A3 landscape; margin: 8mm 8mm; }
    .rule { border-top-color: #94a3b8; }
    .rule-thin { border-top-color: #cbd5e1; }
    .title span { color: #1e293b; border-bottom-color: #94a3b8; }
    .ctx { background: #f8fafc; border-color: #e2e8f0; border-right-color: #94a3b8; }
    .ctx strong { color: #1e293b; }
    .yr td, .yr th { font-size: 7.5pt; padding: 1px 1px; line-height: 1.4; border: 0.6px solid #d4d4d8; }
    .yr thead th { background: #f4f4f5 !important; color: #27272a !important; border-color: #a1a1aa !important; font-weight: 600; }
    .yr thead th.v { writing-mode: vertical-rl; transform: rotate(180deg); white-space: nowrap; height: 74px; font-weight: 500; font-size: 7pt; }
    .yr tbody tr:nth-child(even) td { background: #fafafa; }
    .yr .edge { border-right: 1.6px solid #52525b !important; }
    .yr td.sub-total { background: #f4f4f5; font-weight: 600; }
    .yr td.name { text-align: right; white-space: nowrap; padding: 1px 4px; }
    .yr td.grand { background: #fff7d6 !important; font-weight: 800; font-size: 9.5pt; color: #111827; border-left: 1.2px solid #a16207 !important; border-right: 1.6px solid #52525b !important; }
    .yr td.fail { background: #fee2e2 !important; color: #b91c1c; font-weight: 700; }
    .yr td.resit { background: #fef9c3 !important; font-weight: 700; }
    .yr tr.band td { font-size: 10pt; font-weight: 700; text-align: center; padding: 3px; }
    .yr tr.band-passed td { background: #f0fdf4 !important; color: #166534; }
    .yr tr.band-second td, .yr tr.band-special td, .yr tr.band-supplementary td { background: #fefce8 !important; color: #854d0e; }
    .yr tr.band-failed td { background: #fef2f2 !important; color: #991b1b; }
    .yr tr.band-pending td { background: #f4f4f5 !important; color: #3f3f46; }
    .yr tr.next td { font-size: 8pt; color: #854d0e; text-align: center; background: #fffdf2 !important; }
    .part + .part { page-break-before: always; }
    .yr thead { display: table-header-group; }
    .yr tr { page-break-inside: avoid; }
    .stats { page-break-inside: avoid; margin-top: 12px; }
    .stats td, .stats th { text-align: center; font-size: 9pt; border: 0.6px solid #d4d4d8; }
    .stats thead th { background: #f4f4f5 !important; color: #27272a !important; border-color: #a1a1aa !important; }
</style>

@endsection
@section('body')
@forelse ($p['parts'] as $part)
<div class="part">
    <table class="ctx">
        <tr>
            <td>العام الدراسي: <strong>{{ $p['context']['year'] }}</strong></td>
            <td>السنة الدراسية: <strong>{{ $p['context']['level'] }}</strong></td>
            <td>الشعبة: <strong>{{ $part['department'] }}</strong></td>
            <td>الفرع: <strong>{{ $p['context']['branch'] }}</strong></td>
            <td>النظام: <strong>{{ $part['system'] }}</strong></td>
        </tr>
    </table>
    <table class="grid yr">
        <thead>
            <tr>
                <th rowspan="3" style="width: 18px;">م</th>
                <th rowspan="3">اسم الطالب ورقم القيد</th>
                @foreach ($part['subjects'] as $subject)
                    <th class="edge" colspan="{{ $subject['span'] }}">{{ $subject['name'] }}</th>
                @endforeach
                <th class="edge" colspan="4">النتيجة النهائية</th>
            </tr>
            <tr>
                @foreach ($part['subjects'] as $subject)
                    @foreach ($subject['cols'] as $col)
                        <th class="num {{ $col['class'] }}">{{ $col['max'] }}</th>
                    @endforeach
                @endforeach
                <th class="edge" rowspan="2">المجموع</th>
                <th rowspan="2">النسبة</th>
                <th rowspan="2">التقدير</th>
                <th rowspan="2">الحالة</th>
            </tr>
            <tr>
                @foreach ($part['subjects'] as $subject)
                    @foreach ($subject['cols'] as $col)
                        <th class="v {{ $col['class'] }}">{{ $col['label'] }}</th>
                    @endforeach
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($part['groups'] as $group)
                <tr class="band band-{{ $group['key'] }}"><td colspan="{{ $part['columns'] }}">{{ $group['title'] }}</td></tr>
                @foreach ($group['rows'] as $row)
                    <tr data-row="student">
                        <td class="num" rowspan="{{ $row['span'] }}">{{ $row['index'] }}</td>
                        <td class="name" rowspan="{{ $row['span'] }}">{{ $row['name'] }}<div class="num">({{ $row['number'] }})</div></td>
                        @foreach ($row['cells'] as $cell)
                            <td class="num {{ $cell['class'] }}">{{ $cell['value'] }}</td>
                        @endforeach
                        <td class="num grand">{{ $row['mark'] }}</td>
                        <td class="num">{{ $row['percentage'] }}</td>
                        <td style="white-space: nowrap;">{{ $row['grade'] }}</td>
                        <td style="white-space: nowrap;">{{ $row['result'] }}</td>
                    </tr>
                    @if ($row['span'] === 2)
                        <tr class="next"><td colspan="{{ $part['next_colspan'] }}">{{ $row['next'] }}</td></tr>
                    @endif
                @endforeach
            @endforeach
            @if ($part['groups'] === [])
                <tr><td colspan="{{ $part['columns'] }}" class="center">لا يوجد طلبة.</td></tr>
            @endif
        </tbody>
    </table>
    <p class="muted" style="margin: 4px 0 0;">
        «غ»: غائب. الخلية الحمراء: مقرر لم يجتزه الطالب.
        @if ($p['round'] !== 'FIRST') الخلية الصفراء: درجة امتحان الدور الثاني. @endif
        تظهر النتائج المعتمدة مركزياً فقط.
    </p>

    <table class="grid stats">
        <thead>
            <tr><th colspan="{{ $part['stats_span'] }}">الإحصائية العامة {{ $p['round'] === 'FIRST' ? 'للدور الأول' : 'للدور الثاني' }}</th></tr>
            <tr>
                @foreach ($part['stats'] as [$label, $value])
                    <th>{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            <tr>
                @foreach ($part['stats'] as [$label, $value])
                    <td class="num">{{ $value }}</td>
                @endforeach
            </tr>
        </tbody>
    </table>
</div>
@empty
<p class="center">{{ $p['round'] === 'FIRST' ? 'لا يوجد طلبة لهذه المرحلة.' : 'لا يوجد طلبة محالون إلى الدور الثاني في هذه المرحلة.' }}</p>
@endforelse
@endsection
