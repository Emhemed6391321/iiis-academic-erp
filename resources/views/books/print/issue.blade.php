@extends('documents._print_layout')

@section('body')
<table class="ctx">
    <tr>
        <td><strong>رقم الإذن:</strong> <span class="num">{{ $issue->number }}</span></td>
        <td><strong>إلى:</strong> {{ $issue->branch->name }}</td>
        <td><strong>التاريخ:</strong> <span class="num">{{ $issue->created_at->format('Y-m-d') }}</span></td>
    </tr>
    @if ($issue->notes || $issue->status === 'CANCELLED')
        <tr><td colspan="3">@if ($issue->status === 'CANCELLED')<strong>إذن ملغى:</strong> {{ $issue->cancel_reason }} @endif {{ $issue->notes }}</td></tr>
    @endif
</table>
<table class="grid">
    <thead><tr><th>م</th><th>الكتاب</th><th>السنة الدراسية</th><th>العدد المصروف</th><th>العدد المستلم</th><th>ملاحظات</th></tr></thead>
    <tbody>
        @foreach ($issue->items as $item)
            <tr>
                <td class="num">{{ $loop->iteration }}</td><td>{{ $item->book->title }}</td><td>{{ $item->book->subject->studyYear->name }}</td>
                <td class="num">{{ $item->quantity }}</td><td class="num">{{ $item->received_quantity }}</td><td>{{ $item->difference_reason }}</td>
            </tr>
        @endforeach
        <tr class="result"><th colspan="3">المجموع</th><td class="num">{{ $issue->items->sum('quantity') }}</td><td class="num">{{ $issue->received_at ? $issue->items->sum('received_quantity') : '' }}</td><td></td></tr>
    </tbody>
</table>
@endsection
