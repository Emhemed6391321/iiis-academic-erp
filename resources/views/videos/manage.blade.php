@extends('teachers._layout', ['active' => 'manage', 'nav' => 'videos._nav'])
@section('title', 'إدارة الفيديوهات')
@section('actions')<a class="btn sm" href="/videos/new">فيديو جديد</a>@endsection

@section('content')
    @php($quota = config('videos.quota_gb') * 1024 ** 3)
    <div class="figures">
        <div><b>{{ $videos->total() }}</b><span>فيديو</span></div>
        <div><b>{{ $plays }}</b><span>مشاهدة</span></div>
        <div><b>{{ $viewers }}</b><span>موظف شاهد</span></div>
        <div><b class="ltr">{{ $completion }}%</b><span>متوسط ما شوهد من الفيديو</span></div>
        <div><b class="ltr">{{ round($used / $quota * 100) }}%</b><span>المستعمل: {{ number_format($used / 1048576) }} من {{ number_format($quota / 1048576) }} ميغابايت</span></div>
    </div>
    <div class="wrap">
        <table>
            <thead><tr><th>الفيديو</th><th>التصنيف</th><th class="num">المشاهدات</th><th class="num">المشاهدون</th><th class="num">نسبة الإكمال</th><th class="num">الإعجاب</th><th class="num">التعليقات</th><th class="num">الحجم (م.ب)</th><th>الحالة</th><th></th></tr></thead>
            <tbody>
                @forelse ($videos as $v)
                    <tr>
                        <td><a href="/videos/{{ $v->id }}">{{ $v->title }}</a></td><td>{{ $v->classLabel() }}</td>
                        <td class="num">{{ (int) $v->plays }}</td><td class="num">{{ $v->viewers }}</td><td class="num">{{ $v->completion === null ? '-' : round($v->completion) . '%' }}</td>
                        <td class="num">{{ $v->likes_count }}</td><td class="num">{{ $v->comments_count }}</td><td class="num">{{ number_format($v->file_size / 1048576, 1) }}</td>
                        <td>@if ($v->ready_at === null)<span class="tag warn">لم يكتمل رفعه</span>@elseif ($v->is_active)<span class="tag ok">معروض</span>@else<span class="tag">موقوف</span>@endif</td>
                        <td><a class="btn sec sm" href="/videos/{{ $v->id }}/edit" aria-label="{{ $v->ready_at === null ? 'إكمال رفع' : 'تعديل' }} {{ $v->title }}">{{ $v->ready_at === null ? 'إكمال الرفع' : 'تعديل' }}</a></td>
                    </tr>
                @empty
                    <tr><td colspan="10" class="empty">لا توجد فيديوهات. ابدأ بزر «فيديو جديد».</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="small">مرتبة من الأكثر مشاهدة. نسبة الإكمال متوسط ما شاهده كل موظف فعلاً من الفيديو. لا يُحذف الفيديو، ويبقى الموقوف محسوباً في المساحة.</p>
    @include('videos._pager', ['rows' => $videos])
@endsection
