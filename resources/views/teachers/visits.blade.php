@extends('teachers._layout', ['active' => 'visits'])
@section('title', $teacher ? 'زيارات التوجيه: ' . $teacher->full_name : 'التوجيه الفني والميداني')
@section('actions')@if (auth()->user()->hasPermission('teachers.visits'))<a class="btn sm" href="/teachers/visits/new{{ $teacher ? '?' . http_build_query(['branch_id' => $teacher->branch_id, 'teacher_id' => $teacher->id]) : '' }}">تقرير جديد</a>@endif @endsection

@section('content')
    @include('books._messages')
    @if ($teacher)
        <p class="small"><a href="/teachers/{{ $teacher->id }}">ملف المعلم</a> · <a href="/teachers/visits">كل التقارير</a></p>
    @else
        <form class="card filters" method="get" action="/teachers/visits">
            @if ($branches->isNotEmpty())
                <label>الفرع
                    <select name="branch_id"><option value="">كل الفروع</option>
                        @foreach ($branches as $b)<option value="{{ $b->id }}" @selected((int) ($filters['branch_id'] ?? 0) === $b->id)>{{ $b->name }}</option>@endforeach
                    </select>
                </label>
            @endif
            <label>النوع
                <select name="kind"><option value="">الكل</option>
                    @foreach (config('teachers.visit_kinds') as $key => $label)<option value="{{ $key }}" @selected(($filters['kind'] ?? '') === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
            <button class="btn">عرض</button>
        </form>
    @endif
    <div class="wrap">
        <table>
            <thead><tr><th>التاريخ</th><th>النوع</th><th>الفرع</th><th>المعلم</th><th>الموجه</th><th>التقدير</th><th></th></tr></thead>
            <tbody>
                @forelse ($visits as $v)
                    <tr>
                        <td><a class="ltr" href="/teachers/visits/{{ $v->id }}">{{ $v->visit_date->format('Y-m-d') }}</a></td><td>{{ $v->kindLabel() }}</td><td>{{ $v->branch->name }}</td>
                        <td>{{ $v->teacher?->full_name ?? '-' }}</td><td>{{ $v->supervisor_name }}</td><td>{{ $v->ratingLabel() }}</td>
                        <td>@if ($v->cancelled_at)<span class="tag bad">ملغى</span>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="empty">لا توجد تقارير.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('videos._pager', ['rows' => $visits])
@endsection
