{{-- Good-conduct certificate: prose only, for an actively enrolled student (no result involved). --}}
@extends('documents._layout')
@section('body')
<p style="line-height: 2;">
    {{ $p['header']['institute'] }} تشهد بأن {{ $p['doc']['gender_forms']['student'] }} <strong>{{ $p['student']['full_name'] }}</strong>
    {{ $p['doc']['gender_forms']['son_of'] }} <strong>{{ $p['student']['mother_name'] }}</strong>،
    رقم القيد <span class="num">{{ $p['student']['academic_number'] }}</span>،
    {{ $p['doc']['gender_forms']['enrolled'] }} بالمعهد في {{ $p['enrollment']['level'] }} للعام الدراسي
    <span class="num">{{ $p['enrollment']['year_hijri'] }}</span> هـ / <span class="num">{{ $p['enrollment']['year_gregorian'] }}</span> م،
    وقد كان {{ $p['doc']['gender_forms']['he_she'] }} حسن السيرة والسلوك خلال فترة دراسته بالمعهد.
</p>
<p style="line-height: 2;">وأُعطيت له هذه الشهادة بناءً على طلبه لتقديمها لمن يهمه الأمر.</p>
@endsection
