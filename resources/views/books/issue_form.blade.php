@extends('teachers._layout', ['active' => 'issues', 'nav' => 'books._nav'])
@section('title', 'إذن صرف جديد')

@section('content')
    @include('books._messages')
    <form method="post" action="/books/issues">
        @csrf
        <div class="card form-row">
            <label style="min-width: 220px">الفرع
                <select name="branch_id" required>
                    <option value="">اختر الفرع</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}" @selected((int) old('branch_id') === $branch->id)>{{ $branch->name }}</option>
                    @endforeach
                </select>
            </label>
            <label style="flex: 1 1 260px">ملاحظات <input type="text" name="notes" maxlength="300" value="{{ old('notes') }}"></label>
            <button class="btn">تسجيل الإذن</button>
        </div>
        <p class="small">يخرج العدد من المخزن المركزي عند التسجيل، ويدخل رصيد الفرع بعد أن يؤكد استلامه.</p>
        @include('books._quantities')
    </form>
@endsection
