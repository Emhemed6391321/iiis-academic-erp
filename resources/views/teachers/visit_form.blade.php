@extends('teachers._layout', ['active' => 'visits'])
@section('title', 'تقرير توجيه جديد')
@section('actions')<a class="btn sec sm" href="/teachers/visits">القائمة</a>@endsection

@section('content')
    @include('books._messages')
    @if ($branches->count() > 1)
        <form class="card filters" method="get" action="/teachers/visits/new">
            <label>الفرع
                <select name="branch_id" onchange="this.form.submit()"><option value="">اختر الفرع</option>
                    @foreach ($branches as $b)<option value="{{ $b->id }}" @selected($branchId === $b->id)>{{ $b->name }}</option>@endforeach
                </select>
            </label>
        </form>
    @endif
    @if ($branchId)
    <form class="card" method="post" enctype="multipart/form-data" action="/teachers/visits" x-data="{ kind: 'TECHNICAL' }">
        @csrf
        <input type="hidden" name="branch_id" value="{{ $branchId }}">
        <div class="grid2">
            <label><span>النوع <span class="req">*</span></span>
                <select name="kind" x-model="kind" required>
                    @foreach (config('teachers.visit_kinds') as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                </select>
            </label>
            <label><span>تاريخ الزيارة <span class="req">*</span></span> <input type="date" name="visit_date" required max="{{ now()->toDateString() }}" value="{{ now()->toDateString() }}"></label>
            <label><span>اسم الموجه <span class="req">*</span></span> <input type="text" name="supervisor_name" maxlength="150" required></label>
            <label x-show="kind === 'TECHNICAL'"><span>المعلم <span class="req">*</span></span>
                <select name="teacher_id" :required="kind === 'TECHNICAL'" :disabled="kind !== 'TECHNICAL'"><option value="">اختر المعلم</option>
                    @foreach ($teachers as $t)<option value="{{ $t->id }}" @selected($teacherId === $t->id)>{{ $t->full_name }} ({{ $t->file_number }})</option>@endforeach
                </select>
                @if ($teachers->isEmpty())<span class="small">لا معلمين مسجلين في هذا الفرع.</span>@endif
            </label>
            <label x-show="kind === 'TECHNICAL'"><span>التقدير <span class="req">*</span></span>
                <select name="rating" :required="kind === 'TECHNICAL'" :disabled="kind !== 'TECHNICAL'"><option value="">اختر التقدير</option>
                    @foreach (config('teachers.visit_ratings') as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                </select>
            </label>
            <label><span x-text="kind === 'TECHNICAL' ? 'المقرر أو موضوع الدرس' : 'غرض الزيارة'"></span> <input type="text" name="topic" maxlength="200"></label>
            <label class="wide"><span>الملاحظات <span class="req">*</span></span> <textarea name="findings" maxlength="5000" required></textarea></label>
            <label class="wide">التوصيات <textarea name="recommendations" maxlength="5000"></textarea></label>
            <label>التقرير الموقّع (PDF أو صورة) <input type="file" name="file" accept="application/pdf,image/jpeg,image/png"><span class="small">اختياري. الحد 10 ميغابايت.</span></label>
        </div>
        <p class="small">لا يُعدَّل التقرير بعد حفظه. إن وُجد خطأ يُلغى بسبب مكتوب ويُسجَّل غيره.</p>
        <button class="btn">حفظ</button>
    </form>
    @endif
@endsection
