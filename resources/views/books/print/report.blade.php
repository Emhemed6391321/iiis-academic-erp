@extends('documents._print_layout')

@section('body')
<table class="ctx"><tr>
    @if ($key !== 'branches')<td><strong>الفرع:</strong> {{ $branch?->name ?? 'كل الفروع' }}</td>@endif
    <td><strong>العام الدراسي:</strong> <span dir="auto">{{ $year->name }}</span></td>
</tr></table>
@include('books._report_table', ['class' => 'grid'])
@endsection
