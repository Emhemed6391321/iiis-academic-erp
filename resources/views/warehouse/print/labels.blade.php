<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ملصقات الباركود</title>
<style>
    @page { size: A4; margin: 10mm; }
    body { margin: 0; font: 9pt 'IBM Plex Sans Arabic', Tahoma, sans-serif; color: #000; }
    .labels { display: grid; grid-template-columns: repeat(3, 60mm); gap: 3mm; justify-content: center; }
    .label { border: 1px dashed #bbb; padding: 2mm; text-align: center; break-inside: avoid; height: 30mm; box-sizing: border-box; overflow: hidden; }
    .label b { display: block; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .label svg { width: 45.2mm; height: 14mm; margin-top: 1mm; } /* 113 modules of 0.4 mm */
    .label span { display: block; direction: ltr; letter-spacing: 1px; }
    .noprint { text-align: center; margin: 10px; }
    .noprint button { font: inherit; padding: 5px 20px; }
    @media print { .noprint { display: none; } }
</style>
</head>
<body>
<div class="noprint">
    <button type="button" onclick="window.print()">طباعة</button>
    <p>{{ $items->isEmpty() ? 'لا توجد أصناف لها رقم من 13 خانة.' : 'اطبع بالحجم الفعلي (100%). الأصناف التي لها باركود آخر من المصنع لا تحتاج إلى ملصق.' }}</p>
</div>
<div class="labels">
    @foreach ($items as $item)
        @for ($i = 0; $i < $copies; $i++)
            <div class="label"><b>{{ $item->name }}</b>{!! \App\Services\Warehouse\Ean13::svg($item->item_code) !!}<span>{{ $item->item_code }}</span></div>
        @endfor
    @endforeach
</div>
</body>
</html>
