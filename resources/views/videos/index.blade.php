@extends('teachers._layout', ['active' => 'home', 'nav' => 'videos._nav'])
@section('title', 'الفيديوهات')

@section('content')
    <form class="card filters" method="get" action="/videos">
        <label style="flex: 1 1 240px">بحث في العنوان والوصف <input type="search" name="q" maxlength="100" value="{{ $q }}"></label>
        <label>التصنيف
            <select name="class" onchange="this.form.submit()">
                <option value="">الكل</option>
                <option value="training" @selected($class === 'training')>تدريب للموظفين</option>
                @foreach ($years as $yearId => $subjects)
                    <optgroup label="{{ $subjects->first()->studyYear->name }}">
                        <option value="y{{ $yearId }}" @selected($class === "y{$yearId}")>كل مقررات {{ $subjects->first()->studyYear->name }}</option>
                        @foreach ($subjects as $subject)
                            <option value="s{{ $subject->id }}" @selected($class === "s{$subject->id}")>{{ $subject->default_name }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
        </label>
        <button class="btn">بحث</button>
    </form>

    @if ($videos->isEmpty())
        <p class="card empty">{{ $q !== '' || $class !== '' ? 'لا توجد فيديوهات بهذا البحث.' : 'لم يُنشر أي فيديو بعد.' }}</p>
    @endif
    <div class="v-list">
        @foreach ($videos as $v)
            @include('videos._card', ['v' => $v, 'percent' => $percent[$v->id] ?? 0])
        @endforeach
    </div>
    @include('videos._pager', ['rows' => $videos])
@endsection
