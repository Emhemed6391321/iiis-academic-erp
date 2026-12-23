{{-- Good-conduct certificate: prose only, for an actively enrolled student (no result involved). --}}
@extends('documents._layout')
@section('body_class', 'letter')
@section('body')
<p class="prose">
    {{ $p['header']['institute'] }} يشهد بأن {{ $p['doc']['gender_forms']['student'] }} <strong>{{ $p['student']['full_name'] }}</strong>
    {{ $p['doc']['gender_forms']['son_of'] }} <strong>{{ $p['student']['mother_name'] }}</strong>،
    رقم القيد <span class="num">{{ $p['student']['academic_number'] }}</span>،
    {{ $p['doc']['gender_forms']['enrolled'] }} بالمعهد في {{ $p['enrollment']['level'] }} للعام الدراسي
    <span class="num">{{ $p['enrollment']['year_hijri'] }}</span> هـ / <span class="num">{{ $p['enrollment']['year_gregorian'] }}</span> م،
    وقد {{ $p['doc']['gender_forms']['conduct'] }} بالمعهد.
</p>
<p class="prose">وأُعطيت {{ $p['doc']['gender_forms']['to'] }} هذه الشهادة بناءً على {{ $p['doc']['gender_forms']['request'] }} لتقديمها لمن يهمه الأمر.</p>
@endsection
