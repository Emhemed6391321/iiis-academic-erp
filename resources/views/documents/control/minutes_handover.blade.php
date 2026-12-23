<p class="prose">سُلّمت أظرف كراسات الإجابة المبينة أدناه مغلقة إلى لجنة التصحيح{{ $page['grading_name'] ? ' «' . $page['grading_name'] . '»' : '' }}، بعد مطابقة عدد الكراسات بعدد الحاضرين.</p>
<table class="grid tall">
    <thead><tr><th>القاعة</th><th>المسجلون</th><th>الحاضرون</th><th>الغائبون</th><th>عدد الكراسات</th><th style="width: 24%;">ملاحظات</th></tr></thead>
    <tbody>
        @foreach ($page['halls'] as $h)
            <tr><td>{{ $h['name'] }}</td><td class="num">{{ $h['count'] }}</td><td></td><td></td><td></td><td></td></tr>
        @endforeach
        <tr class="result"><th>المجموع</th><td class="num">{{ $page['total'] }}</td><td></td><td></td><td></td><td></td></tr>
    </tbody>
</table>
<table class="sign" style="margin-top: 14px;">
    <tr>
        <td class="center"><div class="who">سلّمها</div><div class="name">&nbsp;</div><div class="line"></div></td>
        <td class="center"><div class="who">استلمها رئيس لجنة التصحيح</div><div class="name">{{ $page['grading_head'] ?? '' }}&nbsp;</div><div class="line"></div></td>
        <td class="center"><div class="who">تاريخ التسليم ووقته</div><div class="name">&nbsp;</div><div class="line"></div></td>
    </tr>
</table>
