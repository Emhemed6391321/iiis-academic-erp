{{-- Marks card of the transfer years (بطاقة تقدير الدرجات, years 1-2): tabular, prints the approved result exactly as ResultsReadModel gave it.
     A dark blue, bluer than the term card (owner 2026-12-23). --}}
@extends('documents._layout')
@section('body')
<style>
    .doc-head .gov, .doc-head .inst, .doc-head .meta b, .title span, .sign .who { color: #123f8f; }
    .rule, .title span { border-color: #123f8f; }
    .rule-thin, .doc-foot { border-color: #8fa9d6; }
    .grid td, .grid th { border-color: #b8c7e0; }
    .grid th { background: #e3ebf8; color: #123f8f; }
    .grid thead th { background: #123f8f; border-color: #123f8f; }
    .grid tbody tr:nth-child(even) td { background: #f3f7fd; }
</style>
    @include('documents._pass_form')
@endsection
