{{-- Generic official document (feature 006, stub until the family templates of US1/US4/US5). It prints values; it never computes any. --}}
@extends('documents._layout')
@section('body')
@if (($p['doc']['intro'] ?? '') !== '')
    <p class="prose">{{ $p['doc']['intro'] ?? '' }}</p>
@endif

<table class="grid">
    <tr><th>الاسم</th><td>{{ $p['student']['full_name'] }}</td><th>اسم الأم</th><td>{{ $p['student']['mother_name'] }}</td></tr>
    <tr><th>الجنسية</th><td>{{ $p['student']['nationality'] }}</td><th>تاريخ الميلاد</th><td><span class="num">{{ $p['student']['birth_date'] }}</span></td></tr>
    <tr><th>الرقم الوطني / جواز السفر</th><td><span class="num">{{ $p['student']['national_or_passport'] }}</span></td><th>رقم القيد</th><td><span class="num">{{ $p['student']['academic_number'] ?? '' }}</span></td></tr>
    <tr><th>السنة الدراسية</th><td>{{ $p['enrollment']['level'] }}</td><th>العام الدراسي</th><td><span class="num">{{ $p['enrollment']['year_hijri'] }}</span> هـ / <span class="num">{{ $p['enrollment']['year_gregorian'] }}</span> م</td></tr>
</table>

@if (count($p['rows']) > 0)
<table class="grid">
    @foreach ($p['rows'] as $row)
        <tr>
            <td class="num">{{ $row['no'] ?? '' }}</td>
            <td>{{ $row['subject'] ?? '' }}</td>
            <td class="num">{{ $row['total'] ?? '' }}</td>
        </tr>
    @endforeach
</table>
@endif
@endsection
