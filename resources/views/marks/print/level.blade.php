<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>كشوف الرصد للمراجعة</title>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
@include('marks.print.review-style')
        .level-sheet { page-break-after: always; break-after: page; }
        .level-sheet:last-of-type { page-break-after: auto; break-after: auto; }
    </style>
</head>
<body>
<div class="toolbar">
    <button type="button" onclick="window.print()">طباعة الكشوف</button>
</div>
@forelse ($prints as $print)
    <div class="level-sheet">
        @include('marks.print.review-body', ['print' => $print])
    </div>
@empty
    <div class="sheet"><p>لا توجد كشوف مطابقة.</p></div>
@endforelse
</body>
</html>
