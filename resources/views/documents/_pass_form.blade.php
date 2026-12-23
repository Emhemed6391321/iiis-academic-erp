{{-- Body of the pass forms: student block, subject table driven by `columns`, totals as decided by feature 005. --}}
<table class="grid">
    <tr><th>الاسم</th><td>{{ $p['student']['full_name'] }}</td><th>اسم الأم</th><td>{{ $p['student']['mother_name'] }}</td></tr>
    <tr><th>الجنسية</th><td>{{ $p['student']['nationality'] }}</td><th>تاريخ الميلاد</th><td><span class="num">{{ $p['student']['birth_date'] }}</span></td></tr>
    <tr><th>الرقم الوطني / جواز السفر</th><td><span class="num">{{ $p['student']['national_or_passport'] }}</span></td><th>رقم القيد</th><td><span class="num">{{ $p['student']['academic_number'] }}</span></td></tr>
    <tr><th>السنة الدراسية</th><td>{{ $p['enrollment']['level'] }}</td><th>العام الدراسي</th><td><span class="num">{{ $p['enrollment']['year_hijri'] }}</span> هـ / <span class="num">{{ $p['enrollment']['year_gregorian'] }}</span> م</td></tr>
    <tr><th>{{ ($p['unit_word'] ?? '') !== '' ? $p['unit_word'] : 'القسم' }}</th><td>{{ $p['enrollment']['section'] }}</td><th>رقم الجلوس</th><td><span class="num">{{ $p['student']['seat_no'] }}</span></td></tr>
    @if (($p['doc']['round_label'] ?? '') !== '')
        <tr><th>الدور</th><td colspan="3">{{ $p['doc']['round_label'] }}</td></tr>
    @endif
</table>

@if (($p['doc']['term'] ?? 'YEAR') === 'S1')
<table class="grid" style="margin-top: 6px;">
    <thead>
        <tr><th>م</th><th>المقرر</th><th>أعمال الفصل</th><th>الامتحان</th><th>المجموع</th><th>الدرجة العظمى للفصل</th><th>الحالة</th></tr>
    </thead>
    <tbody>
        @foreach ($p['rows'] as $row)
            <tr data-row="subject">
                <td class="num">{{ $row['no'] }}</td><td>{{ $row['subject'] }}</td><td class="num">{{ $row['coursework'] }}</td><td class="num">{{ $row['exam'] }}</td>
                <td class="num">{{ $row['total'] }}</td><td class="num">{{ $row['max'] }}</td><td class="center">{{ $row['status'] }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
@if ($p['totals']['result'] !== '')
<table class="grid" style="margin-top: 6px;"><tr class="result"><th style="width: 20%;">النتيجة</th><td><strong>{{ $p['totals']['result'] }}</strong></td></tr></table>
@endif
@else
<table class="grid" style="margin-top: 6px;">
    <thead>
        <tr>
            @foreach ($p['columns'] as $column)
                @if ($column === 'no')<th>م</th>
                @elseif ($column === 'subject')<th style="width: 27%;">المقرر</th>
                @elseif ($column === 'max')<th>الدرجة العظمى</th>
                @elseif ($column === 'min')<th>الدرجة الصغرى</th>
                @elseif ($column === 'coursework')<th>أعمال السنة</th>
                @elseif ($column === 'round1')<th>الدور الأول</th>
                @elseif ($column === 'round2')<th>الدور الثاني</th>
                @elseif ($column === 'total')<th>المجموع</th>
                @endif
            @endforeach
            <th>الحالة</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($p['rows'] as $row)
            <tr data-row="subject">
                @foreach ($p['columns'] as $column)
                    @if ($column === 'subject')
                        <td>{{ $row['subject'] }}</td>
                    @elseif ($column === 'round1' && $row['round1_excluded'])
                        <td class="center" style="white-space: nowrap;"><span class="num">{{ $row['round1'] }}</span> (مستبعد)</td>
                    @elseif (isset($row[$column]))
                        <td class="num">{{ $row[$column] }}</td>
                    @endif
                @endforeach
                <td class="center">{{ $row['status'] }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="grid" style="margin-top: 6px;">
    <tr>
        <th>الإجمالي (الدرجة العظمى)</th><td class="num">{{ $p['totals']['max'] }}</td>
        <th>الإجمالي (المجموع)</th><td class="num" colspan="3">{{ $p['totals']['mark'] }}</td>
    </tr>
    <tr>
        <th>النسبة المئوية</th><td class="num">{{ $p['totals']['percentage'] }} %</td>
        <th>التقدير</th><td>{{ $p['totals']['band'] }}</td>
        <th>النتيجة العامة</th><td><strong>{{ $p['totals']['result'] }}</strong></td>
    </tr>
</table>
@endif
