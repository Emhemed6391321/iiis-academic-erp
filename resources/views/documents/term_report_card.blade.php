{{-- Report card of the first semester (years 1-2) or the first period (year 3). Branch document; values only, no pass or fail. --}}
@extends('documents._layout')
@section('body')
<table class="grid">
    <tr><th>الاسم</th><td>{{ $p['student']['full_name'] }}</td><th>رقم القيد</th><td><span class="num">{{ $p['student']['academic_number'] }}</span></td></tr>
    <tr><th>السنة الدراسية</th><td>{{ $p['enrollment']['level'] }}</td><th>العام الدراسي</th><td><span class="num">{{ $p['enrollment']['year_hijri'] }}</span> هـ / <span class="num">{{ $p['enrollment']['year_gregorian'] }}</span> م</td></tr>
    <tr><th>القسم</th><td>{{ $p['enrollment']['section'] }}</td><th>رقم الجلوس</th><td><span class="num">{{ $p['student']['seat_no'] }}</span></td></tr>
</table>

<table class="grid" style="margin-top: 6px;">
    <thead>
        <tr>
            <th>م</th><th>المقرر</th>
            @if ($p['card']['show_coursework'])<th>{{ $p['card']['coursework_label'] }}</th>@endif
            @if ($p['card']['show_exam'])<th>{{ $p['card']['exam_label'] }}</th>@endif
            @if ($p['card']['show_total'] ?? true)<th>المجموع</th>@endif<th>الدرجة العظمى</th><th>التقدير</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($p['rows'] as $row)
            <tr data-row="subject">
                <td class="num">{{ $row['no'] }}</td><td>{{ $row['subject'] }}</td>
                @if ($p['card']['show_coursework'])<td class="num">{{ $row['coursework'] }}</td>@endif
                @if ($p['card']['show_exam'])<td class="num">{{ $row['exam'] }}</td>@endif
                @if ($p['card']['show_total'] ?? true)<td class="num">{{ $row['total'] }}</td>@endif<td class="num">{{ $row['max'] }}</td><td class="center">{{ $row['grade'] }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="grid" style="margin-top: 6px;">
    <tr>
        <th>المجموع</th><td class="num">{{ $p['totals']['mark'] }}</td>
        <th>الدرجة العظمى</th><td class="num">{{ $p['totals']['max'] }}</td>
        <th>النسبة المئوية</th><td class="num">{{ $p['totals']['percentage'] }} %</td>
    </tr>
</table>

<p class="muted" style="margin: 8px 2px 0;" data-card-note>{{ $p['card']['note'] }}</p>
@endsection
