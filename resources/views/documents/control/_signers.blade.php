{{-- The committee of the hall signs by name; missing names stay blank to be written by hand. --}}
@php($observers = array_pad($page['observers'], 2, ''))
<table class="grid tall {{ $p['doc'] === 'minutes_session' ? 'session' : '' }}" style="margin-top: 10px;">
    <thead><tr><th>الاسم</th><th style="width: 26%;">الصفة</th><th style="width: 26%;">التوقيع</th></tr></thead>
    <tbody>
        <tr><td>{{ $page['head'] ?? '' }}</td><td>رئيس اللجنة</td><td></td></tr>
        @foreach ($observers as $name)
            <tr><td>{{ $name }}</td><td>ملاحظ</td><td></td></tr>
        @endforeach
    </tbody>
</table>
