@extends('teachers._layout', ['active' => 'reports'])
@section('title', 'تقارير المعلمين')

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.reports', 'steps' => [
        'اختر التقرير.',
        'حدد الفرع أو الفترة ثم اعرض.',
        'اطبع التقرير أو صدره إلى Excel.',
    ]])

    <div class="card">
        <div class="wrap">
            <table>
                <thead><tr><th>التقرير</th><th>ما يعرضه</th></tr></thead>
                <tbody>
                    @foreach ($reports as $key => $report)
                        <tr>
                            <td><a href="/teachers/reports/{{ $key }}">{{ $report['title'] }}</a></td>
                            <td>{{ $report['line'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    window.pageFn = function () { return { ...teachersPage() }; };
</script>
@endpush
