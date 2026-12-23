@php($questions = $p['doc'] === 'envelope_questions')
<table class="cover">
    <tr><td>الامتحان</td><td>{{ $p['context']['season'] }}</td></tr>
    <tr><td>العام الدراسي</td><td>{{ $p['context']['year'] }}</td></tr>
    <tr><td>الفرع</td><td>{{ $p['context']['branch'] }}</td></tr>
    <tr><td>المقرر</td><td>{{ $page['subject'] }}</td></tr>
    <tr><td>السنة الدراسية</td><td>{{ $page['level'] }}</td></tr>
    <tr><td>القاعة</td><td>{{ $page['hall'] }}</td></tr>
    <tr><td>التاريخ والوقت</td><td>@if ($page['date'])<span class="num">{{ $page['date'] }}</span>@else<span class="fill"></span>@endif &nbsp; @if ($page['time'])<span class="num">{{ $page['time'] }}</span>@else<span class="fill"></span>@endif</td></tr>
    <tr><td>عدد الطلبة</td><td>{{ $page['count'] }}</td></tr>
    @if ($questions)
        <tr><td>عدد أوراق الأسئلة</td><td><span class="fill"></span></td></tr>
    @else
        <tr><td>عدد الحاضرين</td><td><span class="fill"></span></td></tr>
        <tr><td>عدد الغائبين</td><td><span class="fill"></span></td></tr>
        <tr><td>عدد الكراسات</td><td><span class="fill"></span></td></tr>
    @endif
</table>
<p class="prose center"><strong>{{ $questions ? 'لا يُفتح هذا الظرف إلا في وقت الامتحان، وبحضور رئيس اللجنة وملاحظين اثنين.' : 'يُغلق هذا الظرف بحضور رئيس اللجنة والملاحظين، ويُسلَّم إلى لجنة التصحيح مغلقاً.' }}</strong></p>
<table class="sign">
    <tr>
        <td class="center"><div class="who">{{ $questions ? 'أغلقه' : 'رئيس اللجنة' }}</div><div class="name">{{ $questions ? '' : $page['head'] }}&nbsp;</div><div class="line"></div></td>
        <td class="center"><div class="who">{{ $questions ? 'استلمه رئيس اللجنة' : 'الملاحظ' }}</div><div class="name">{{ $questions ? $page['head'] : ($page['observers'][0] ?? '') }}&nbsp;</div><div class="line"></div></td>
        <td class="center"><div class="who">الختم</div></td>
    </tr>
</table>
