@extends('documents._print_layout')

@section('body')
<table class="ctx"><tr><td><strong>الفرع:</strong> {{ $p['branch'] }}</td><td><strong>العام الدراسي:</strong> <span dir="auto">{{ $p['year'] }}</span></td></tr></table>
<table class="grid">
    <thead>
        <tr>
            <th>الحصة</th>
            @foreach ($p['weekdays'] as $day)
                <th>{{ $day['label'] }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @forelse ($p['periods'] as $period)
            <tr>
                <th>الحصة {{ $period->period_no }}<br><span class="num" dir="ltr">{{ $period->start_time }} - {{ $period->end_time }}</span></th>
                @foreach ($p['weekdays'] as $day)
                    <td class="center">
                        @foreach ($p['items']->where('weekday', $day['n'])->where('period_id', $period->id) as $item)
                            <div>{{ $item['teacher']['full_name'] }}</div>
                        @endforeach
                    </td>
                @endforeach
            </tr>
        @empty
            <tr><td class="center" colspan="{{ count($p['weekdays']) + 1 }}">لم تُضبط أوقات الحصص لهذا الفرع.</td></tr>
        @endforelse
    </tbody>
</table>
@endsection
