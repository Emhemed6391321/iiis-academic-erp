{{-- Letterhead of what the dashboard prints from its own screens: on paper only. $title is the printed title.
     The date is read again whenever a section or the attendance record opens, because the page can stay open for days. --}}
<div class="hidden print:block house-sheet" data-print-header>
    @include('dashboard.partials.sheet_head', ['title' => "'{$title}'", 'branch' => null,
        'meta' => ['التاريخ' => "[currentSection, attendance.studentHistory.open] && new Date().toLocaleDateString('en-CA')"]])
</div>
