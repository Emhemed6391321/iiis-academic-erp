@extends('teachers._layout', ['active' => 'permits', 'nav' => 'warehouse._nav'])
@section('title', \App\Models\Warehouse\WarehousePermit::KINDS[$permit->kind] . ' ' . $permit->number)
@section('actions')
    <a class="btn sec" target="_blank" href="/warehouse/permits/{{ $permit->id }}/print">طباعة الإذن</a>
@endsection

@section('content')
<div x-data>
    @include('books._messages')
    <div class="card">
        <dl class="facts">
            <div><dt>المخزن</dt><dd>{{ $permit->storeName() }}</dd></div>
            <div><dt>{{ ['IN' => 'المورّد', 'OUT' => 'المستلم', 'TRANSFER' => 'إلى'][$permit->kind] }}</dt><dd>{{ $permit->targetName() }}</dd></div>
            <div><dt>الحالة</dt><dd>{{ \App\Models\Warehouse\WarehousePermit::STATUSES[$permit->status] }}</dd></div>
            <div><dt>سجّله</dt><dd>{{ $permit->creator?->name }}، <span class="ltr">{{ \App\Support\InstituteClock::show($permit->created_at) }}</span></dd></div>
            @if ($permit->received_at)<div><dt>أكد الاستلام</dt><dd>{{ $permit->receiver?->name }}، <span class="ltr">{{ \App\Support\InstituteClock::show($permit->received_at) }}</span></dd></div>@endif
            @if ($permit->notes)<div><dt>ملاحظات</dt><dd>{{ $permit->notes }}</dd></div>@endif
            @if ($permit->cancelled_at)<div><dt>سبب الإلغاء</dt><dd>{{ $permit->cancel_reason }}</dd></div>@endif
        </dl>
    </div>
    <div class="wrap">
        <table>
            <thead><tr><th>الصنف</th><th>الباركود</th><th class="num">الكمية</th><th>الوحدة</th></tr></thead>
            <tbody>@foreach ($permit->lines as $line)<tr><td>{{ $line->item->name }}</td><td><span class="ltr">{{ $line->item->item_code }}</span></td><td class="num">{{ abs($line->quantity) }}</td><td>{{ $line->item->unit }}</td></tr>@endforeach</tbody>
        </table>
    </div>
    @if ($canReceive)<p class="small">عُدّ ما وصل قبل التأكيد. إن نقص شيء فلا تؤكد، واطلب من المرسل إلغاء الإذن وكتابة إذن صحيح.</p>@endif
    <div class="row-actions" style="margin-top: 14px">
        @if ($canReceive)<form method="post" action="/warehouse/permits/{{ $permit->id }}/receive">@csrf<button class="btn">تأكيد الاستلام</button></form>@endif
        @if ($canCancel)<button type="button" class="btn bad" @click="$refs.cancel.showModal()">إلغاء الإذن</button>@endif
    </div>
    @if ($canCancel)
        <dialog x-ref="cancel" aria-labelledby="cancel-title">
            <h2 id="cancel-title">إلغاء الإذن</h2>
            <p>يعود الرصيد كما كان، ويبقى الإذن في السجل ملغى.</p>
            <form method="post" action="/warehouse/permits/{{ $permit->id }}/cancel">
                @csrf
                <label>السبب <input type="text" name="cancel_reason" minlength="5" maxlength="250" required></label>
                <div class="foot"><button class="btn bad">إلغاء الإذن</button><button type="button" class="btn sec" @click="$refs.cancel.close()">رجوع</button></div>
            </form>
        </dialog>
    @endif
</div>
@endsection
