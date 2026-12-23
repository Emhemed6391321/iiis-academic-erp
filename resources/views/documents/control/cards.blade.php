<table class="cards">
    <tbody>
    @foreach (array_chunk($page['cards'], 2) as $pair)
        <tr>
            @foreach ($pair as $c)
                <td>
                    <div class="card" data-card="{{ $c['seat_number'] }}">
                        <table class="top">
                            <tr>
                                <td style="width: 12mm;"><div class="mini-logo"></div></td>
                                <td><b>{{ $p['header']['institute'] }}</b><div>بطاقة جلوس - {{ $p['context']['season'] }}</div><div>العام الدراسي: {{ $p['context']['year'] }}</div></td>
                            </tr>
                        </table>
                        <div class="who">{{ $c['name'] }}</div>
                        <table class="main">
                            <tr>
                                <td class="photo">@if ($c['photo'])<img src="{{ $c['photo'] }}" alt="صورة الطالب">@else<div class="no-photo">صورة الطالب</div>@endif</td>
                                <td class="mid">
                                    <table class="facts">
                                        <tr><td>رقم القيد</td><td><span class="num">{{ $c['academic_number'] }}</span></td></tr>
                                        <tr><td>السنة</td><td>{{ $c['level_name'] }}</td></tr>
                                        <tr><td>القاعة</td><td>{{ $c['hall'] }}</td></tr>
                                        <tr><td>المكان</td><td><span class="num">{{ $c['place'] }}</span></td></tr>
                                    </table>
                                    <div class="seat"><small>رقم الجلوس</small> <span class="num">{{ $c['seat_number'] }}</span></div>
                                </td>
                                <td class="qr">{!! $c['qr'] !!}</td>
                            </tr>
                        </table>
                    </div>
                </td>
            @endforeach
            @if (count($pair) === 1)<td></td>@endif
        </tr>
    @endforeach
    </tbody>
</table>
