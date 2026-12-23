<table class="grid tall session" style="margin-top: 8px;">
    <tbody>
        <tr><th>عدد الطلبة المسجلين</th><td class="center"><strong>{{ $page['count'] }}</strong></td><th>بدأ الامتحان الساعة</th><td style="width: 20%;"></td></tr>
        <tr><th>عدد الحاضرين</th><td style="width: 20%;"></td><th>انتهى الامتحان الساعة</th><td></td></tr>
        <tr><th>عدد الغائبين</th><td></td><th>عدد الكراسات المستلمة</th><td></td></tr>
    </tbody>
</table>
@foreach (['الغائبون' => 5, 'حالات الغش والمخالفات' => 3] as $heading => $blank)
    <h3>{{ $heading }}</h3>
    <table class="grid tall session">
        <thead><tr><th style="width: 40px;">م</th><th style="width: 22%;">رقم الجلوس</th><th>اسم الطالب</th><th style="width: 30%;">{{ $loop->first ? 'ملاحظات' : 'المخالفة والإجراء' }}</th></tr></thead>
        <tbody>@for ($i = 1; $i <= $blank; $i++)<tr><td class="num">{{ $i }}</td><td></td><td></td><td></td></tr>@endfor</tbody>
    </table>
@endforeach
@include('documents.control._signers')
