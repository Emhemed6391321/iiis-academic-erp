@extends('teachers._layout', ['active' => 'reports'])
@section('title', $report['title'])

@php
    $choices = [
        'status' => ['الحالة', $key === 'movements' ? config('teachers.movement_statuses') : config('teachers.statuses') + ['ALL' => 'الجميع']],
        'type' => ['نوع الطلب', config('teachers.movement_types')],
        'job_title' => ['المسمى الوظيفي', config('teachers.job_titles')],
        'contract_type' => ['نوع التعاقد', config('teachers.contract_types')],
        'gender' => ['الجنس', config('teachers.genders')],
        'degree_level' => ['أعلى مؤهل', config('teachers.degree_levels') + ['NONE' => 'بلا مؤهل مسجل']],
    ];
@endphp

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.report', 'steps' => [
        'حدد ما تريد من الخيارات ثم اضغط «عرض».',
        'راجع الأعداد في أعلى الجدول.',
        'اطبع التقرير أو صدره إلى Excel.',
    ]])
    <p class="small">{{ $report['line'] }} <a href="/teachers/reports">كل التقارير</a></p>

    <form class="card filters" @submit.prevent="load()">
        @foreach ($report['filters'] as $name)
            @if ($name === 'branch_id' && $branches->isNotEmpty())
                <label>الفرع
                    <select x-model="filters.branch_id">
                        <option value="">كل الفروع</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </label>
            @elseif ($name === 'year_id')
                <label>العام الدراسي
                    <select x-model="filters.year_id">
                        <option value="">العام الحالي</option>
                        @foreach ($years as $year)
                            <option value="{{ $year->id }}">{{ $year->name }}</option>
                        @endforeach
                    </select>
                </label>
            @elseif ($name === 'month')
                <label>الشهر <input type="month" x-model="filters.month"></label>
            @elseif ($name === 'from')
                <label>من تاريخ <input type="date" x-model="filters.from"></label>
            @elseif ($name === 'to')
                <label>إلى تاريخ <input type="date" x-model="filters.to"></label>
            @elseif (isset($choices[$name]))
                <label>{{ $choices[$name][0] }}
                    <select x-model="filters.{{ $name }}">
                        @if (! ($name === 'status' && $key === 'teachers'))
                            <option value="">الكل</option>
                        @endif
                        @foreach ($choices[$name][1] as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
        @endforeach
        <button type="submit" class="btn" :disabled="busy">عرض</button>
        <template x-if="report">
            <span class="row-actions">
                <a class="btn sec" :href="'/api/v1/teachers/reports/' + key + '/export' + applied">تصدير Excel</a>
                <a class="btn sec" :href="'/teachers/reports/' + key + '/print' + applied" target="_blank" rel="noopener">طباعة</a>
            </span>
        </template>
    </form>

    <div class="empty" x-show="busy">جارٍ التحميل…</div>

    <template x-if="report">
        <div>
            <div class="figures" x-show="report.summary.length">
                <template x-for="item in report.summary" :key="item.label">
                    <div><b x-text="item.value"></b><span x-text="item.label"></span></div>
                </template>
            </div>
            <div class="card">
                <div class="wrap" x-show="report.rows.length">
                    <table>
                        <thead>
                            <tr>
                                <template x-for="column in report.columns" :key="column.key">
                                    <th :class="column.num ? 'num' : ''" x-text="column.label"></th>
                                </template>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="(row, i) in report.rows" :key="i">
                                <tr>
                                    <template x-for="column in report.columns" :key="column.key">
                                        <td :class="column.num ? 'num' : ''" x-text="row[column.key] ?? ''"></td>
                                    </template>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
                <div class="empty" x-show="! report.rows.length">لا توجد بيانات بهذه الخيارات.</div>
                <template x-for="note in report.notes" :key="note">
                    <p class="small" x-text="TeachersApi.isolate(note)"></p>
                </template>
            </div>
        </div>
    </template>
</div>
@endsection

@push('scripts')
<script>
    window.pageFn = function () {
        return {
            ...teachersPage(),
            key: @js($key),
            filters: {{ Js::from((object) $filters) }},
            report: null,
            applied: '',
            init() { this.load(); },
            load() {
                return this.run(async () => {
                    const used = { ...this.filters };
                    this.report = null;
                    this.report = await TeachersApi.get('/reports/' + this.key, used);
                    this.applied = TeachersApi.query(used);
                }, false);
            },
        };
    };
</script>
@endpush
