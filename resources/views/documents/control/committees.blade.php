@foreach ($page['committees'] as $c)
    <h3>{{ $c['name'] }} ({{ $c['kind'] }})@if ($c['subject']) - {{ $c['subject'] }}@endif</h3>
    <table class="grid">
        <thead><tr><th style="width: 40px;">م</th><th>الاسم</th><th style="width: 24%;">الصفة</th>@if ($c['invigilation'])<th style="width: 20%;">القاعة</th>@endif<th style="width: 110px;">التوقيع</th></tr></thead>
        <tbody>
            @foreach ($c['members'] as $i => $m)
                <tr><td class="num">{{ $i + 1 }}</td><td>{{ $m['name'] }}</td><td>{{ $m['role'] }}</td>@if ($c['invigilation'])<td>{{ $m['hall'] }}</td>@endif<td></td></tr>
            @endforeach
        </tbody>
    </table>
@endforeach
