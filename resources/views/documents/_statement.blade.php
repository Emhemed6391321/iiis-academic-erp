{{-- Body of the textual pass statements (diploma, grade 3): prose with the values of the approved result; no subject table. --}}
<p class="prose">
    {{ $p['header']['institute'] }}@if ($p['header']['city'] !== '') - {{ $p['header']['city'] }}@endif
    تشهد بأن {{ $p['doc']['gender_forms']['student'] }} <strong>{{ $p['student']['full_name'] }}</strong>
    {{ $p['doc']['gender_forms']['son_of'] }} <strong>{{ $p['student']['mother_name'] }}</strong>،
    {{ $p['doc']['gender_forms']['born'] }} بتاريخ <span class="num">{{ $p['student']['birth_date'] }}</span>،
    الرقم الوطني / جواز السفر <span class="num">{{ $p['student']['national_or_passport'] }}</span>،
    {{ $p['doc']['gender_forms']['enrolled'] }} بالقسم <strong>{{ $p['enrollment']['section'] }}</strong>،
    رقم الجلوس <span class="num">{{ $p['student']['seat_no'] }}</span>،
    قد {{ $p['doc']['gender_forms']['passed'] }} في امتحانات {{ $p['doc']['round_label'] }}
    للعام الدراسي <span class="num">{{ $p['enrollment']['year_hijri'] }}</span> هـ / <span class="num">{{ $p['enrollment']['year_gregorian'] }}</span> م،
    بنسبة مئوية قدرها <span class="num">{{ $p['totals']['percentage'] }}</span> % وبتقدير <strong>{{ $p['totals']['band'] }}</strong>.
</p>
<p class="prose">وقد أُعطيت {{ $p['doc']['gender_forms']['to'] }} هذه الإفادة بناءً على {{ $p['doc']['gender_forms']['request'] }} لتقديمها لمن يهمه الأمر.</p>
