{{-- Signatories (from the SERVER payload), space for the live signature and stamp, then the footer with the serial and the QR. --}}
<table class="sign" style="margin-top: 16px;">
    <tr>
        @foreach ($p['signatories'] as $signatory)
            <td class="center" data-signature="{{ $signatory['slot_key'] }}">
                @if ($signatory['show_title'])
                    <div class="who">{{ $signatory['title'] }}</div>
                @endif
                @if ($signatory['show_name'])
                    <div class="name">{{ $signatory['name'] }}</div>
                @endif
                <div class="line"></div>
                @if (! empty($signatory['stamp']))
                    <div class="stamp"></div>
                    <div class="stamp-label">الختم</div>
                @endif
            </td>
        @endforeach
    </tr>
</table>

<table class="doc-foot">
    <tr>
        <td class="muted">
            <div>الرقم التسلسلي: <span class="num">{{ $p['doc']['serial'] }}</span> &nbsp;|&nbsp; تاريخ الإصدار: <span class="num">{{ $p['doc']['issued_hijri'] }}</span> هـ / <span class="num">{{ $p['doc']['issued_gregorian'] }}</span> م</div>
            <div>للتحقق من صحة الوثيقة امسح الرمز.</div>
            @if (($p['footer']['text'] ?? '') !== '')
                <div>{{ $p['footer']['text'] }}</div>
            @endif
        </td>
        <td class="qr" data-qr="verify">{!! $p['doc']['qr_svg'] !!}</td>
    </tr>
</table>
