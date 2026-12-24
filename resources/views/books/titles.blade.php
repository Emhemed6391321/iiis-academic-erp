@extends('teachers._layout', ['active' => 'titles', 'nav' => 'books._nav'])
@section('title', 'قائمة الكتب')

@section('content')
<div x-data="{ book: { id: null, title: '', subject_id: '', is_active: true }, edit(b) { this.book = b; this.$refs.form.showModal(); } }">
    @include('books._messages')
    <div class="bar">
        <p class="small">لكل كتاب عنوان ومقرر، والسنة الدراسية سنة المقرر.</p>
        <div class="actions">
            <form method="post" action="/books/titles/curriculum">@csrf<button class="btn sec">إضافة كتاب لكل مقرر ناقص</button></form>
            <button type="button" class="btn" @click="edit({ id: null, title: '', subject_id: '', is_active: true })">إضافة كتاب</button>
        </div>
    </div>
    <div class="wrap">
        <table>
            <thead><tr><th>عنوان الكتاب</th><th>المقرر</th><th>السنة</th><th>الحالة</th><th></th></tr></thead>
            <tbody>
                @forelse ($books as $book)
                    <tr>
                        <td>{{ $book->title }}</td><td>{{ $book->subject->default_name }}</td><td>{{ $book->subject->studyYear->name }}</td>
                        <td><span class="tag {{ $book->is_active ? 'ok' : '' }}">{{ $book->is_active ? 'مستعمل' : 'موقوف' }}</span></td>
                        <td><button type="button" class="btn sec sm" @click="edit(@js(['id' => $book->id, 'title' => $book->title, 'subject_id' => $book->subject_id, 'is_active' => $book->is_active]))" aria-label="تعديل {{ $book->title }}">تعديل</button></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="empty">القائمة فارغة. ابدأ بزر «إضافة كتاب لكل مقرر ناقص» ثم عدّل العناوين.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <dialog x-ref="form" aria-labelledby="book-form-title">
        <h2 id="book-form-title" x-text="book.id ? 'تعديل كتاب' : 'إضافة كتاب'"></h2>
        <form method="post" :action="'/books/titles' + (book.id ? '/' + book.id : '')">
            @csrf
            <div class="grid2">
                <label class="wide">عنوان الكتاب <input type="text" name="title" maxlength="150" required x-model="book.title"></label>
                <label class="wide">المقرر
                    <select name="subject_id" required x-model="book.subject_id">
                        <option value="">اختر المقرر</option>
                        @foreach ($subjects as $subject)
                            <option value="{{ $subject->id }}">{{ $subject->default_name }} - {{ $subject->studyYear->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="check wide" x-show="book.id"><input type="checkbox" name="is_active" value="1" x-model="book.is_active"> مستعمل. الكتاب الموقوف يبقى رصيده وحركاته ولا يُصرف ولا يُسلّم.</label>
            </div>
            <div class="foot"><button class="btn">حفظ</button><button type="button" class="btn sec" @click="$refs.form.close()">إغلاق</button></div>
        </form>
    </dialog>
</div>
@endsection
