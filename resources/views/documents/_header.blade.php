{{-- Official header: state, ministry and department on the right, the logo in the middle, the institute (branch) with the serial and the
     issue date on the left. A sheet without a serial (operational sheets) shows the institute only. --}}
<table class="doc-head">
    <tr>
        <td style="width: 38%;" class="center">
            <div class="gov">{{ $p['header']['gov'] }}</div>
            <div class="gov">{{ $p['header']['ministry'] }}</div>
            <div class="gov">{{ $p['header']['department'] }}</div>
        </td>
        <td style="width: 24%;" class="center">@include('documents._logo')</td>
        <td style="width: 38%;" class="center">
            <div class="inst">{{ $p['header']['institute'] }}</div>
            @if (($p['doc']['serial'] ?? '') !== '')
                <div class="meta"><b>الرقم التسلسلي:</b> <span class="num">{{ $p['doc']['serial'] }}</span></div>
            @endif
            @if (($p['doc']['issued_gregorian'] ?? '') !== '')
                <div class="meta"><b>التاريخ:</b> <span class="num">{{ $p['doc']['issued_hijri'] }}</span> هـ الموافق <span class="num">{{ $p['doc']['issued_gregorian'] }}</span> م</div>
            @endif
        </td>
    </tr>
</table>
<div class="rule"></div>
<div class="rule-thin"></div>
