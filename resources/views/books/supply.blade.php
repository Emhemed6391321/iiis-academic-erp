@extends('teachers._layout', ['active' => 'supply', 'nav' => 'books._nav'])
@section('title', 'توريد كتب إلى المخزن المركزي')

@section('content')
    @include('books._messages')
    <form method="post" action="/books/supply">
        @csrf
        <div class="card form-row">
            <label style="flex: 1 1 320px">المورّد ورقم الإيصال <input type="text" name="note" maxlength="300" required value="{{ old('note') }}"></label>
            <button class="btn">تسجيل التوريد</button>
        </div>
        <p class="small">اكتب العدد أمام الكتب التي وصلت واترك الباقي فارغاً. الخطأ في عدد مسجل يُصحح من «الجرد».</p>
        @include('books._quantities')
    </form>
@endsection
