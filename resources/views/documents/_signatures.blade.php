{{-- Signatories (from the SERVER payload), space for the live signature and stamp, issue date, serial and the QR slot. --}}
<table style="margin-top: 14px;">
    <tr>
        @foreach ($p['signatories'] as $signatory)
            <td class="center" data-signature="{{ $signatory['slot_key'] }}">
                @if ($signatory['show_title'])
                    <div>{{ $signatory['title'] }}</div>
                @endif
                @if ($signatory['show_name'])
                    <div>{{ $signatory['name'] }}</div>
                @endif
                <div style="height: 38px;"></div>
                @if (! empty($signatory['stamp']))
                    <div style="border: 1px dashed #777; width: 70px; height: 70px; margin: 4px auto 0;"></div>
                @endif
            </td>
        @endforeach
    </tr>
</table>

<table style="margin-top: 10px;">
    <tr>
        <td class="muted">
            <div>الرقم التسلسلي: <span class="num">{{ $p['doc']['serial'] }}</span></div>
            <div>تاريخ الإصدار: {{ $p['doc']['issued_hijri'] }} هـ / {{ $p['doc']['issued_gregorian'] }} م</div>
            <div>{{ $p['footer']['text'] }}</div>
        </td>
        <td style="width: 100px;" data-qr="verify">{!! $p['doc']['qr_svg'] !!}</td>
    </tr>
</table>
