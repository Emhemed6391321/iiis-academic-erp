@extends('teachers._layout', ['active' => 'usage', 'nav' => 'digital_books._nav'])
@section('title', $book ? 'من اطلع على: ' . $book->title : 'استخدام المكتبة')
@if ($book)@section('actions')<a class="btn sec sm" href="/digital-books/usage?days={{ $days }}">كل الوثائق</a>@endsection @endif

@section('content')
@if ($book)
    <div class="wrap">
        <table>
            <thead><tr><th>الوقت</th><th>الموظف</th><th>الفرع</th><th>العملية</th></tr></thead>
            <tbody>
                @forelse ($accesses as $a)
                    <tr><td><span class="ltr">{{ substr($a->created_at, 0, 16) }}</span></td><td>{{ $a->name }}</td><td>{{ $a->branch ?? 'الإدارة العامة' }}</td><td>{{ ['open' => 'قراءة', 'download' => 'تنزيل', 'review' => 'مراجعة قبل الاعتماد'][$a->action] }}</td></tr>
                @empty
                    <tr><td colspan="4" class="empty">لم يفتحها أحد بعد.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('videos._pager', ['rows' => $accesses])
@else
    <form class="card filters" method="get">
        <label>المدة <select name="days" onchange="this.form.submit()">@foreach ([30 => 'آخر 30 يوماً', 90 => 'آخر 90 يوماً', 365 => 'آخر سنة'] as $n => $label)<option value="{{ $n }}" @selected($n === $days)>{{ $label }}</option>@endforeach</select></label>
        <noscript><button class="btn">عرض</button></noscript>
    </form>
    <div class="figures">
        <div><b>{{ (int) $total->opens }}</b><span>قراءة</span></div>
        <div><b>{{ (int) $total->downloads }}</b><span>تنزيل</span></div>
        <div><b>{{ number_format($total->downloads / $days, 2) }}</b><span>معدل التنزيل في اليوم</span></div>
        <div><b>{{ (int) $total->readers }}</b><span>موظف استعمل المكتبة</span></div>
    </div>
    <h2>حسب الشهر</h2>
    <div class="wrap" style="margin-bottom: 16px"><table>
        <thead><tr><th>الشهر</th><th class="num">قراءة</th><th class="num">تنزيل</th><th class="num">موظفون</th></tr></thead>
        <tbody>@forelse ($months as $m)<tr><td><span class="ltr">{{ $m->month }}</span></td><td class="num">{{ $m->opens }}</td><td class="num">{{ $m->downloads }}</td><td class="num">{{ $m->readers }}</td></tr>@empty<tr><td colspan="4" class="empty">لا يوجد استخدام في هذه المدة.</td></tr>@endforelse</tbody>
    </table></div>
    <h2>أكثر الوثائق استعمالاً</h2>
    <div class="wrap"><table>
        <thead><tr><th>الوثيقة</th><th class="num">قراءة</th><th class="num">تنزيل</th><th class="num">موظفون</th></tr></thead>
        <tbody>@forelse ($top as $t)<tr><td><a href="/digital-books/usage?days={{ $days }}&book={{ $t->id }}">{{ $t->title }}</a></td><td class="num">{{ $t->opens }}</td><td class="num">{{ $t->downloads }}</td><td class="num">{{ $t->readers }}</td></tr>@empty<tr><td colspan="4" class="empty">لا يوجد استخدام في هذه المدة.</td></tr>@endforelse</tbody>
    </table></div>
@endif
@endsection
