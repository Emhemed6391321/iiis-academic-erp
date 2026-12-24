@extends('documents._print_layout')

@section('body')
<table class="ctx"><tr><td><strong>الفرع:</strong> {{ $branch->name }}</td><td><strong>السنة الدراسية:</strong> {{ $level->name }}</td><td><strong>العام الدراسي:</strong> <span dir="auto">{{ $year->name }}</span></td></tr></table>
<table class="grid" style="font-size: 8.5pt">
    <thead><tr><th>م</th><th>الطالب</th>@foreach ($books as $book)<th style="font-size: 7.5pt; padding: 1px 3px">{{ $book->title }}</th>@endforeach<th>العدد</th><th style="width: 30mm">التوقيع</th></tr></thead>
    <tbody>
        @forelse ($students as $enrollment)
            @php($has = $holdings[$enrollment->student_id] ?? [])
            <tr style="height: 7mm">
                <td class="num">{{ $loop->iteration }}</td><td>{{ $enrollment->student->full_name }}</td>
                @foreach ($books as $book)<td class="center">{{ isset($has[$book->id]) ? '✓' : '' }}</td>@endforeach
                <td class="num">{{ count(array_intersect_key($has, $books->keyBy('id')->all())) }}</td><td></td>
            </tr>
        @empty
            <tr><td class="center" colspan="{{ $books->count() + 4 }}">لا يوجد طلبة مقيدون في هذه السنة.</td></tr>
        @endforelse
    </tbody>
</table>
@endsection
