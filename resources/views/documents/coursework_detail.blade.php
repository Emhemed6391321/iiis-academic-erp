@extends('documents._sheet_layout')
@section('context')
<table class="ctx">
    <tr>
        <td>المادة: <strong>{{ $p['context']['subject'] }}</strong></td>
        <td>المرحلة الدراسية: <strong>{{ $p['context']['level'] }}</strong></td>
        <td>العام الدراسي: <strong>{{ $p['context']['year'] }}</strong></td>
    </tr>
    <tr>
        <td>الفرع: {{ $p['context']['branch'] }}</td>
        <td>{{ $p['context']['period'] }}</td>
        <td>مدرس المادة: {{ $p['context']['teacher'] }}</td>
    </tr>
</table>
<p style="margin-top: 6px;">يملأ المدرس هذا الكشف، ثم يُرصد مجموع الأعمال وحده في المنظومة.</p>
@endsection
@section('body')
<table class="grid" style="margin-top: 8px;">
    <thead><tr><th style="width: 40px;">م</th><th>اسم الطالب</th><th>الرقم الأكاديمي</th><th style="width: 80px;">الكراسات</th><th style="width: 80px;">الواجبات</th><th style="width: 80px;">الامتحان الجزئي</th><th style="width: 80px;">المجموع</th></tr></thead>
    <tbody>
        @forelse ($p['rows'] as $row)
            <tr><td class="num">{{ $row['index'] }}</td><td>{{ $row['name'] }}</td><td class="num">{{ $row['academic_number'] }}</td><td></td><td></td><td></td><td></td></tr>
        @empty
            <tr><td colspan="7" class="center">لا يوجد طلبة في هذا الكشف.</td></tr>
        @endforelse
    </tbody>
</table>
@endsection
