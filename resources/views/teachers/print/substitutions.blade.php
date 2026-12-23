@extends('documents._print_layout')

@section('body')
<table class="ctx"><tr><td><strong>الفرع:</strong> {{ $p['branch'] }}</td><td><strong>التاريخ:</strong> <span dir="ltr">{{ $p['date'] }}</span></td><td><strong>حصص الغائبين:</strong> {{ $p['summary']['total'] }}</td><td><strong>دون بديل:</strong> {{ $p['summary']['uncovered'] }}</td></tr></table>
<table class="grid">
    <thead><tr><th>الحصة</th><th>الوقت</th><th>الفصل</th><th>المقرر</th><th>المعلم الغائب</th><th>حالته</th><th>المعلم البديل</th><th>ملاحظات</th><th>توقيع البديل</th></tr></thead>
    <tbody>
        @forelse ($p['lessons'] as $lesson)
            <tr>
                <td class="center">{{ $lesson['period']['no'] }}</td>
                <td class="num"><span dir="ltr">{{ $lesson['period']['start'] }} - {{ $lesson['period']['end'] }}</span></td>
                <td>{{ $lesson['class']['name'] }}</td>
                <td>{{ $lesson['course']['name'] }}</td>
                <td>{{ $lesson['absent_teacher']['full_name'] }}</td>
                <td>{{ $lesson['absence_status_label'] }}</td>
                <td>{{ $lesson['substitution']['teacher']['full_name'] ?? '' }}</td>
                <td>{{ $lesson['substitution']['notes'] ?? '' }}</td>
                <td style="width: 28mm; height: 8mm;"></td>
            </tr>
        @empty
            <tr><td class="center" colspan="9">لا توجد حصص تحتاج إلى بديل في هذا اليوم.</td></tr>
        @endforelse
    </tbody>
</table>
@endsection
