@extends('documents._print_layout')

@section('body')
    @forelse ($p['sheets'] as $sheet)
        <div @class(['page-break' => ! $loop->first])>
            <table class="ctx">
                <tr>
                    <td><strong>{{ $sheet['label'] }}</strong></td>
                    <td>الفرع: {{ $p['branch'] }}</td>
                    <td>العام الدراسي: <span dir="auto">{{ $p['year'] }}</span></td>
                    @if ($p['date'])
                        <td>الجدول بتاريخ: <span class="num" dir="ltr">{{ $p['date'] }}</span></td>
                    @endif
                </tr>
            </table>
            @php $cells = collect($sheet['entries'])->groupBy(fn ($e) => $e['weekday'] . ':' . $e['period_id']); @endphp
            <table class="grid">
                <thead>
                    <tr>
                        <th>اليوم</th>
                        @foreach ($sheet['periods'] as $period)
                            <th>
                                الحصة {{ $period['period_no'] }}<br><span class="num" dir="ltr">{{ $period['start_time'] }} - {{ $period['end_time'] }}</span>
                                @if (collect($sheet['periods'])->pluck('branch_id')->unique()->count() > 1)
                                    <br>{{ $period['branch_name'] }}
                                @endif
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($sheet['weekdays'] as $day)
                        <tr>
                            <td>{{ $day['label'] }}</td>
                            @foreach ($sheet['periods'] as $period)
                                <td class="center">
                                    @foreach ($cells->get($day['n'] . ':' . $period['id'], []) as $lesson)
                                        <div><strong>{{ $p['view'] === 'teacher' ? $lesson['class'] : $lesson['course'] }}</strong></div>
                                        <div>{{ $p['view'] === 'teacher' ? $lesson['course'] : $lesson['teacher'] }}</div>
                                    @endforeach
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @empty
        <p class="center">لا توجد فصول مفعلة في هذا الفرع.</p>
    @endforelse
@endsection
