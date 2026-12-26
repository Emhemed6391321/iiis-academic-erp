@extends('documents._print_layout')

@section('body')
<table class="ctx"><tr>
    <td><strong>المخزن:</strong> {{ $count->storeName() }}</td>
    <td><strong>رقم الجرد:</strong> <span class="num">{{ $count->id }}</span></td>
    <td><strong>تاريخ الاعتماد:</strong> <span class="num">{{ $count->closed_at->format('Y-m-d') }}</span></td>
</tr></table>
@include('warehouse._count_table', ['class' => 'grid'])
@endsection
