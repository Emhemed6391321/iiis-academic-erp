@extends('teachers._layout', ['nav' => 'digital_books._nav'])
@section('title', $book === null ? 'إضافة كتاب أو مذكرة' : 'تعديل ' . \App\Models\DigitalBook::KINDS[$book->kind])
@section('actions')<a class="btn sec sm" href="/digital-books">القائمة</a>@endsection

@section('content')
    @include('books._messages')
    @if ($book?->status === 'approved')
        <div class="msg warn">هذا الملف معتمد. بعد الحفظ يختفي عن الموظفين حتى يُعتمد من جديد.</div>
    @endif
    <form class="card" method="post" enctype="multipart/form-data" action="/digital-books{{ $book === null ? '' : '/' . $book->id }}">
        @csrf
        <div class="grid2">
            <label><span>النوع <span class="req">*</span></span>
                <select name="kind" required>
                    @foreach (\App\Models\DigitalBook::KINDS as $key => $label)<option value="{{ $key }}" @selected($book?->kind === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
            <label><span>المقرر <span class="req">*</span></span>
                <select name="subject_id" required>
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
            <label class="wide"><span>العنوان <span class="req">*</span></span> <input type="text" name="title" maxlength="150" required value="{{ $book?->title }}"></label>
            <label>المؤلف <input type="text" name="author" maxlength="150" value="{{ $book?->author }}"></label>
            <label><span>الملف (PDF) @if ($book === null)<span class="req">*</span>@endif</span> <input type="file" name="file" accept="application/pdf,.pdf" @required($book === null)>
                <span class="small">الحد 10 ميغابايت.{{ $book === null ? '' : ' اتركه فارغاً ليبقى الملف الحالي.' }}</span></label>
        </div>
        <button class="btn" style="margin-top: 14px">حفظ</button>
    </form>
@endsection
