{{-- Diploma pass statement (إفادة نجاح الدبلوم): textual, separate from the tabular DIPLOMA_PASS_FORM (Q-006a). --}}
@extends('documents._layout')
@section('body_class', 'letter')
@section('body')
    @include('documents._statement')
@endsection
