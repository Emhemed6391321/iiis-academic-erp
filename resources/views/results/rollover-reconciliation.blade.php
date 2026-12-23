@extends('documents._print_layout')

@section('body')
<style>.grid tr.result td { font-size: 10pt; } .grid + p { margin: 10px 0; }</style>
<table class="ctx">
    <tr>
        <td>الفرع: <strong>{{ $branchName }}</strong></td>
        <td>من عام: <strong>{{ $fromName }}</strong></td>
        <td>إلى عام: <strong>{{ $toName }}</strong></td>
    </tr>
    <tr>
        <td colspan="2">حالة الترحيل: <strong>{{ \App\Services\Rollover\RolloverLabels::runStatus($run->status) }}</strong>@if (! $stored) (معاينة حية: لم يكتمل الترحيل بعد)@endif</td>
        <td>وقت إعداد التقرير: <span class="num">{{ \Illuminate\Support\Carbon::parse($report['generated_at'])->format('Y-m-d H:i') }}</span></td>
    </tr>
</table>

<table class="grid">
    <thead><tr><th>البند</th><th>العدد</th></tr></thead>
    <tbody>
    @foreach($labels as $key => $label)
        <tr><td>{{ $label }}</td><td class="num" style="width: 32mm;">{{ $report['counts'][$key] ?? 0 }}</td></tr>
    @endforeach
    @if(($report['pending'] ?? 0) > 0)
        <tr><td>بانتظار التنفيذ</td><td class="num" style="width: 32mm;">{{ $report['pending'] }}</td></tr>
    @endif
    <tr class="result"><td>مجموع البنود</td><td class="num" style="width: 32mm;">{{ $report['sum'] }}</td></tr>
    <tr class="result"><td>إجمالي قيود عام المصدر</td><td class="num" style="width: 32mm;">{{ $report['source_total'] }}</td></tr>
    </tbody>
</table>

<p>
    الميزان:
    @if($report['balanced'] && count($report['discrepancies']) === 0 && $report['errors'] === 0)
        <span style="color: #166534; font-weight: 700;">متوازن</span>
    @else
        <span style="color: #991b1b; font-weight: 700;">غير متوازن أو به أخطاء</span>
    @endif
    - القيود الجديدة المتوقعة {{ $report['targets_expected'] }}، والمنشأة فعلاً {{ $report['targets_actual'] }}.
</p>

@if(! empty($report['blocked_by_reason']))
    <h2>المحجوبون حسب السبب</h2>
    <table class="grid">
        <thead><tr><th>السبب</th><th>العدد</th></tr></thead>
        <tbody>
        @foreach($report['blocked_by_reason'] as $reason => $count)
            <tr><td>{{ \App\Services\Rollover\RolloverLabels::block($reason) }}</td><td class="num" style="width: 32mm;">{{ $count }}</td></tr>
        @endforeach
        </tbody>
    </table>
@endif

@if(count($report['discrepancies']) > 0)
    <h2>فروقات تحتاج إلى مراجعة</h2>
    <table class="grid">
        <thead><tr><th>الفرق</th><th>العدد</th></tr></thead>
        <tbody>
        @foreach($report['discrepancies'] as $d)
            <tr><td style="color: #991b1b;">{{ $d['message'] }}</td><td class="num" style="width: 32mm;">{{ $d['count'] }}</td></tr>
        @endforeach
        </tbody>
    </table>
@endif
@endsection
