@extends('documents._print_layout')

@section('body')
@php $m = $p['row']; @endphp
<table class="ctx">
    <tr>
        <td>رقم الطلب: <strong class="num"><span dir="ltr">{{ $m['number'] }}</span></strong></td>
        <td>تاريخ الطلب: <strong class="num"><span dir="ltr">{{ $m['requested_at'] }}</span></strong></td>
        <td>الحالة: <strong>{{ $m['status_label'] }}</strong></td>
    </tr>
</table>

<table class="grid">
    <tbody>
        <tr><th style="width: 30%;">المعلم</th><td>{{ $m['teacher']['full_name'] }}</td></tr>
        <tr><th>رقم الملف</th><td><span class="num" dir="ltr">{{ $m['teacher']['file_number'] ?: '-' }}</span></td></tr>
        <tr><th>التخصص</th><td>{{ $p['specialization'] ?: '-' }}</td></tr>
        <tr><th>من فرع</th><td>{{ $m['from_branch'] }}</td></tr>
        <tr><th>إلى فرع</th><td>{{ $m['to_branch'] }}</td></tr>
        <tr><th>سبب الطلب</th><td>{{ $m['reason'] }}</td></tr>
        <tr><th>قدمه</th><td>{{ $m['requested_by'] }}</td></tr>
        <tr><th>تاريخ التنفيذ</th><td><span class="num" dir="ltr">{{ $m['effective_on'] ?: '-' }}</span></td></tr>
    </tbody>
</table>

<h2>القرارات</h2>
<table class="grid">
    <thead><tr><th>الجهة</th><th>القرار</th><th>بواسطة</th><th>التاريخ</th><th>الملاحظات</th></tr></thead>
    <tbody>
        @if ($m['central_at'])
            <tr>
                <td>الإدارة العامة</td>
                <td>{{ $m['is_direct'] ? 'تنفيذ مباشر' : ($m['status'] === 'REJECTED_CENTRAL' ? 'رفض' : 'اعتماد') }}</td>
                <td>{{ $m['central_by'] }}</td><td class="num"><span dir="ltr">{{ $m['central_at'] }}</span></td><td>{{ $m['central_notes'] }}</td>
            </tr>
        @endif
        @if ($m['receiver_at'])
            <tr>
                <td>الفرع المستقبل</td>
                <td>{{ $m['status'] === 'REJECTED_RECEIVER' ? 'رفض' : 'قبول' }}</td>
                <td>{{ $m['receiver_by'] }}</td><td class="num"><span dir="ltr">{{ $m['receiver_at'] }}</span></td><td>{{ $m['receiver_notes'] }}</td>
            </tr>
        @endif
        @if ($m['cancelled_at'])
            <tr>
                <td>إلغاء الطلب</td><td>ملغى</td>
                <td>{{ $m['cancelled_by'] }}</td><td class="num"><span dir="ltr">{{ $m['cancelled_at'] }}</span></td><td>{{ $m['cancel_reason'] }}</td>
            </tr>
        @endif
        @if (! $m['central_at'] && ! $m['cancelled_at'])
            <tr><td colspan="5" class="center">لم يصدر قرار بعد.</td></tr>
        @endif
    </tbody>
</table>
@endsection
