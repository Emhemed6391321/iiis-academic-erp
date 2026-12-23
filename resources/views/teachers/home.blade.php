@extends('teachers._layout', ['active' => 'home'])
@section('title', 'شؤون المعلمين')

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.home', 'steps' => [
        'راجع الأرقام في أعلى الصفحة.',
        'افتح ما ينتظرك من القائمة وأنجزه.',
        'اختر من الأبواب في الأعلى ما تريد العمل عليه.',
    ]])

    @if ($branches->isNotEmpty())
        <form method="get" action="/teachers" class="card filters">
            <label>الفرع
                <select name="branch_id" @change="$el.form.submit()">
                    <option value="">كل الفروع</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}" @selected($branchId === (int) $branch->id)>{{ $branch->name }}</option>
                    @endforeach
                </select>
            </label>
        </form>
    @endif

    @if ($overview['figures'])
        <div class="figures">
            @foreach ($overview['figures'] as $figure)
                <a href="{{ $figure['href'] }}"><b>{{ $figure['value'] }}</b><span>{{ $figure['label'] }}</span></a>
            @endforeach
        </div>
    @endif

    @if ($overview['today'])
        <p class="small">
            {{ $overview['today']['day'] }} <span class="ltr">{{ $overview['today']['date'] }}</span>:
            @if ($overview['today']['working'])
                حصص اليوم في الجدول: {{ $overview['today']['lessons'] }}.
            @else
                ليس يوم دراسة.
            @endif
        </p>
    @endif

    <div class="card">
        <h2>ما ينتظرك</h2>
        @if ($overview['todo'])
            <div class="wrap">
                <table>
                    <tbody>
                        @foreach ($overview['todo'] as $item)
                            <tr>
                                <td>{{ $item['label'] }}</td>
                                <td class="num">{{ $item['count'] }}</td>
                                <td><a href="{{ $item['href'] }}" class="btn sec sm">فتح</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="empty">لا يوجد ما ينتظرك الآن.</div>
        @endif
    </div>

    @if ($table && $table['columns'])
        <div class="card">
            <h2>الفروع</h2>
            <div class="wrap">
                <table>
                    <thead>
                        <tr>
                            <th>الفرع</th>
                            @foreach ($table['columns'] as $label)
                                <th class="num">{{ $label }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($table['rows'] as $row)
                            <tr>
                                <td><a href="/teachers?branch_id={{ $row['id'] }}">{{ $row['name'] }}</a></td>
                                @foreach (array_keys($table['columns']) as $column)
                                    <td class="num">{{ $row[$column] }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
@endsection

@push('scripts')
<script>
    window.pageFn = function () { return { ...teachersPage() }; };
</script>
@endpush
