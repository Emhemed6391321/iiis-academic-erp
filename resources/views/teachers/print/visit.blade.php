@extends('documents._print_layout')

@section('body')
@php $v = $p['visit']; @endphp
@if ($v->cancelled_at)<p class="center"><strong>تقرير ملغى: {{ $v->cancel_reason }}</strong></p>@endif
<table class="grid">
    <tbody>
        <tr><th style="width: 30%;">الفرع</th><td>{{ $v->branch->name }}</td></tr>
        <tr><th>تاريخ الزيارة</th><td><span class="num" dir="ltr">{{ $v->visit_date->format('Y-m-d') }}</span></td></tr>
        <tr><th>الموجه</th><td>{{ $v->supervisor_name }}</td></tr>
        @if ($v->teacher)
            <tr><th>المعلم</th><td>{{ $v->teacher->full_name }}</td></tr>
            <tr><th>التقدير</th><td>{{ $v->ratingLabel() }}</td></tr>
        @endif
        <tr><th>{{ $v->teacher ? 'المقرر أو موضوع الدرس' : 'غرض الزيارة' }}</th><td>{{ $v->topic ?: '-' }}</td></tr>
        <tr><th>الملاحظات</th><td style="white-space: pre-line">{{ $v->findings }}</td></tr>
        <tr><th>التوصيات</th><td style="white-space: pre-line">{{ $v->recommendations ?: '-' }}</td></tr>
    </tbody>
</table>
@endsection
