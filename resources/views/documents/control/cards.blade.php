<table class="cards">
    <tbody>
    @foreach (array_chunk($page['cards'], 2) as $pair)
        <tr>
            @foreach ($pair as $c)
                <td>
                    <div class="card" data-card="{{ $c['seat_number'] }}">
                        <div class="top"><b>{{ $p['header']['institute'] }}</b><br>بطاقة جلوس - {{ $p['context']['season'] }} - <span style="white-space: nowrap;">{{ $p['context']['year'] }}</span></div>
                        <table>
                            <tr>
                                <td style="padding: 0; vertical-align: top;">
                                    <div class="who">{{ $c['name'] }}</div>
                                    <table class="facts">
                                        <tr><td>رقم الجلوس</td><td class="seat"><span class="num">{{ $c['seat_number'] }}</span></td></tr>
                                        <tr><td>رقم القيد</td><td><span class="num">{{ $c['academic_number'] }}</span></td></tr>
                                        <tr><td>السنة الدراسية</td><td>{{ $c['level_name'] }}</td></tr>
                                        <tr><td>القاعة</td><td><b>{{ $c['hall'] }}</b></td></tr>
                                        <tr><td>رقم المكان</td><td><b class="num">{{ $c['place'] }}</b></td></tr>
                                    </table>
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
