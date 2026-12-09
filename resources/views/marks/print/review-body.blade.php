<div class="sheet">
    <table class="head">
        <tr>
            <td style="width: 38%;"><div class="l1">{{ $print['institute']['supervising_body'] }}</div><div class="l1">{{ $print['institute']['department_body'] }}</div></td>
            <td style="width: 24%;">@include('documents._logo')</td>
            <td style="width: 38%;"><div class="l2">{{ $print['institute']['name'] }}</div></td>
        </tr>
    </table>
    <h1>كشف رصد الدرجات للمراجعة</h1>

    <table class="meta">
        <tr>
            <td class="k">المقرر</td><td>{{ $print['sheet']['subject_name'] }}</td>
            <td class="k">الدور</td><td>{{ $print['sheet']['round_label'] }}</td>
        </tr>
        <tr>
            <td class="k">فترة الرصد</td><td>{{ $print['sheet']['period_label'] }} ({{ $print['sheet']['component_label'] }})</td>
            <td class="k">العام الدراسي</td><td>{{ $print['sheet']['academic_year_name'] }}</td>
        </tr>
        <tr>
            <td class="k">الفرع</td><td>{{ $print['sheet']['branch_name'] }}</td>
            <td class="k">المرحلة</td><td>{{ $print['sheet']['level_name'] }}</td>
        </tr>
    </table>
    <div class="teacher"><b>اسم المدرس:</b> {{ $print['sheet']['teacher_name'] ?: '........................................' }}</div>

    @php
        $sections = $print['sections'] ?? [];
        if ($sections === []) {
            $sections = [['type' => '', 'label' => '', 'students' => $print['students']]];
        }
        $split = count($sections) > 1;
    @endphp
    @foreach ($sections as $section)
    @if ($split)
    <h2 class="section">{{ $section['label'] }} ({{ count($section['students']) }})</h2>
    @endif
    <table class="marks">
        <thead>
            <tr>
                <th style="width:36px">م</th>
                <th>اسم الطالب</th>
                <th style="width:90px">الرقم الأكاديمي</th>
                <th style="width:70px">الدرجة</th>
                <th style="width:60px">الحد الأعلى</th>
                <th style="width:90px">ملاحظات</th>
            </tr>
        </thead>
        <tbody>
        @forelse ($section['students'] as $row)
            <tr>
                <td class="c">{{ $row['index'] }}</td>
                <td>{{ $row['name'] }}</td>
                <td class="c">{{ $row['academic_number'] }}</td>
                <td class="mark">{{ $row['mark'] }}</td>
                <td class="c">{{ $row['max_value'] ?? '-' }}</td>
                <td>{{ $row['note'] }}@if (! $row['is_required']) غير مطلوب @endif</td>
            </tr>
        @empty
            <tr><td colspan="6" class="c">لا يوجد طلاب في هذا الكشف.</td></tr>
        @endforelse
        </tbody>
    </table>
    @endforeach
    <div class="note">عدد الطلبة: {{ $print['summary']['students'] }}@if ($split) ({{ collect($sections)->map(fn ($x) => $x['label'] . ' ' . count($x['students']))->implode('، ') }})@endif. «غ» تعني غائب، و«غش» تعني حالة غش (تُحتسب صفراً). تُطبع الدرجات كما أُدخلت دون أي حساب.</div>

    <div class="signs">
        <div class="sign">
            <div class="t">{{ $print['signatures']['teacher']['label'] }}</div>
            <div class="n">{{ $print['signatures']['teacher']['name'] }}</div>
            <div class="line"></div>
        </div>
        <div class="sign">
            <div class="t">{{ $print['signatures']['branch_director']['label'] }}</div>
            <div class="n">{{ $print['signatures']['branch_director']['title'] }} {{ $print['signatures']['branch_director']['name'] }}</div>
            <div class="line"></div>
        </div>
        <div class="stamp" data-stamp="1">{{ $print['signatures']['stamp']['label'] }}</div>
    </div>

    <div class="foot">
        <span>حالة الكشف: {{ $print['sheet']['status_label'] }}</span>
        <span>طُبع بتاريخ {{ $print['printed_at'] }} بواسطة {{ $print['printed_by'] }}</span>
    </div>
</div>
