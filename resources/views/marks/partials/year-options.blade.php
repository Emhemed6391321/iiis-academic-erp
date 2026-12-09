{{-- Year <option>s grouped as in the other academic screens: the working year, the years to come, the past years (SheetsListPageController::yearsGrouped). --}}
@foreach ($years->groupBy('group_label') as $label => $group)
    <optgroup label="{{ $label }}">
        @foreach ($group as $year)
            <option value="{{ $year->id }}">{{ $year->name }}</option>
        @endforeach
    </optgroup>
@endforeach
