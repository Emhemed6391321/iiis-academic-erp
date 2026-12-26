@extends('teachers._layout', ['nav' => 'digital_books._nav'])
@section('title', $book === null ? 'إضافة وثيقة' : 'تعديل ' . \App\Models\DigitalBook::KINDS[$book->kind])
@section('actions')<a class="btn sec sm" href="/digital-books">القائمة</a>@endsection

@section('content')
    @include('books._messages')
    @if ($book?->status === 'approved')
        <div class="msg warn">هذا الملف معتمد. بعد الحفظ يختفي عن الموظفين حتى يُعتمد من جديد.</div>
    @endif
    <form class="card" method="post" enctype="multipart/form-data" action="/digital-books{{ $book === null ? '' : '/' . $book->id }}"
          x-data="{ kind: @js($book?->kind ?? 'book'), get ofSubject() { return @js(\App\Models\DigitalBook::OF_SUBJECT).includes(this.kind); } }">
        @csrf
        <div class="grid2">
            <label><span>النوع <span class="req">*</span></span>
                <select name="kind" required x-model="kind">
                    @foreach (\App\Models\DigitalBook::KINDS as $key => $label)<option value="{{ $key }}" @selected($book?->kind === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
            <label><span>التصنيف <span class="req">*</span></span>
                <select name="category_id" required>
                    <option value="">اختر التصنيف</option>
                    @foreach ($tree as $c)<option value="{{ $c->id }}" @selected($book?->category_id === $c->id)>{{ $c->path }}</option>@endforeach
                </select>
            </label>
            <label class="wide"><span>العنوان <span class="req">*</span></span> <input type="text" name="title" maxlength="150" required value="{{ $book?->title }}"></label>
            <label><span x-text="ofSubject ? 'المؤلف' : 'الجهة التي أصدرته'">المؤلف</span> <input type="text" name="author" maxlength="150" value="{{ $book?->author }}"></label>
            <label x-show="ofSubject"><span>المقرر <span class="req">*</span></span>
                <select name="subject_id" :required="ofSubject" :disabled="!ofSubject">
                    <option value="">اختر المقرر</option>
                    @foreach ($years as $subjects)
                        <optgroup label="{{ $subjects->first()->studyYear->name }}">
                            @foreach ($subjects as $subject)
                                <option value="{{ $subject->id }}" @selected($book?->subject_id === $subject->id)>{{ $subject->default_name }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
            </label>
            <label x-show="!ofSubject">السنة الدراسية
                <select name="study_year_id" :disabled="ofSubject">
                    <option value="">كل السنوات</option>
                    @foreach ($years as $yearId => $subjects)<option value="{{ $yearId }}" @selected($book?->study_year_id === $yearId)>{{ $subjects->first()->studyYear->name }}</option>@endforeach
                </select>
            </label>
            <label>رقم الوثيقة <input type="text" name="reference_no" maxlength="60" value="{{ $book?->reference_no }}"></label>
            <label>تاريخ الإصدار <input type="date" name="issued_on" max="{{ now()->format('Y-m-d') }}" value="{{ $book?->issued_on?->format('Y-m-d') }}"></label>
            <label class="wide">الوصف <textarea name="description" maxlength="1000">{{ $book?->description }}</textarea></label>
            <label><span>الملف (PDF) @if ($book === null)<span class="req">*</span>@endif</span> <input type="file" name="file" accept="application/pdf,.pdf" @required($book === null)>
                <span class="small">الحد 10 ميغابايت.{{ $book === null ? '' : ' اتركه فارغاً ليبقى الملف الحالي.' }}</span></label>
            <label class="check wide"><input type="checkbox" name="hq_only" value="1" @checked($book?->hq_only)> للإدارة العامة فقط. لا تظهر الوثيقة لموظفي الفروع.</label>
        </div>
        <button class="btn" style="margin-top: 14px">حفظ</button>
    </form>
@endsection
