<table class="ctx">
    <tr>
        <td>القاعة: <strong>{{ $page['hall'] }}</strong></td>
        <td>عدد الطلبة: <strong>{{ count($page['rows']) }}</strong></td>
        <td>التاريخ: <span class="fill"></span></td>
    </tr>
    <tr>
        <td>رئيس اللجنة: <strong>{{ $page['head'] ?? '' }}</strong></td>
        <td colspan="2">الملاحظون: <strong>{{ implode('، ', $page['observers']) }}</strong></td>
    </tr>
</table>
<table class="grid" style="margin-top: 8px;">
    <thead><tr><th style="width: 44px;">المكان</th><th>رقم الجلوس</th><th>اسم الطالب</th><th>رقم القيد</th><th>السنة الدراسية</th><th style="width: 100px;">توقيع الطالب</th></tr></thead>
    <tbody>
        @foreach ($page['rows'] as $row)
            <tr><td class="num">{{ $row['place'] }}</td><td class="num">{{ $row['seat_number'] }}</td><td>{{ $row['name'] }}</td><td class="num">{{ $row['academic_number'] }}</td><td style="white-space: nowrap;">{{ $row['level_name'] }}</td><td></td></tr>
        @endforeach
    </tbody>
</table>
<p style="margin-top: 6px;">الحاضرون: ........ &nbsp; الغائبون: ........</p>
