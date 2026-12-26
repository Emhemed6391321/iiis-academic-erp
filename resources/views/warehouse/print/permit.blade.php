@extends('documents._print_layout')

@section('body')
<table class="ctx">
    <tr>
        <td><strong>رقم الإذن:</strong> <span class="num">{{ $permit->number }}</span></td>
        <td><strong>المخزن:</strong> {{ $permit->storeName() }}</td>
        <td><strong>{{ ['IN' => 'المورّد', 'OUT' => 'المستلم', 'TRANSFER' => 'إلى'][$permit->kind] }}:</strong> {{ $permit->targetName() }}</td>
        <td><strong>التاريخ:</strong> <span class="num">{{ $permit->created_at->format('Y-m-d') }}</span></td>
    </tr>
    @if ($permit->notes || $permit->status === 'CANCELLED')<tr><td colspan="4">@if ($permit->status === 'CANCELLED')<strong>إذن ملغى:</strong> {{ $permit->cancel_reason }} @endif {{ $permit->notes }}</td></tr>@endif
</table>
<table class="grid">
    <thead><tr><th>م</th><th>الصنف</th><th>الباركود</th><th>الكمية</th><th>الوحدة</th></tr></thead>
    <tbody>@foreach ($permit->lines as $line)<tr><td class="num">{{ $loop->iteration }}</td><td>{{ $line->item->name }}</td><td class="num">{{ $line->item->item_code }}</td><td class="num">{{ abs($line->quantity) }}</td><td>{{ $line->item->unit }}</td></tr>@endforeach</tbody>
</table>
@endsection
