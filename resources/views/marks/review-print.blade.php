<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>كشف رصد الدرجات للمراجعة - {{ $print['sheet']['subject_name'] }}</title>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
@include('marks.print.review-style')
    </style>
</head>
<body>
<div class="toolbar">
    <button type="button" onclick="window.print()">طباعة الكشف</button>
</div>
@include('marks.print.review-body', ['print' => $print])
</body>
</html>
