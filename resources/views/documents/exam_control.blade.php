{{-- Feature 011: every exam-control print (App\Services\Marks\ExamControlSheets), one <section> per page. Operational sheets: no serial, no archive.
     The logo is one CSS background, not an image per page: a level's envelopes can be a hundred pages. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<title>{{ $p['title'] }}</title>
@include('documents._style')
<style>
    .page { break-after: page; }
    .page:last-child { break-after: auto; }
    .logo { width: 22mm; height: 22mm; margin: 0 auto; background: url("{{ \App\Support\DocumentLogo::dataUri() }}") center / contain no-repeat; }
    .fill { border-bottom: 0.8px dotted #64748b; display: inline-block; min-width: 32mm; }
    .grid.tall td { height: 9mm; }
    .grid.session td { height: 7mm; padding-top: 0; padding-bottom: 0; }
    .sign { table-layout: fixed; }
    .prose { margin: 10px 4px; line-height: 2; }
    h3 { font-size: 11.5pt; color: #0c4a6e; margin: 12px 0 2px; }
    .sheet-foot { break-inside: avoid; }

    .cards { table-layout: fixed; border-collapse: separate; border-spacing: 3mm; }
    .cards > tbody > tr { break-inside: avoid; }
    .cards > tbody > tr > td { width: 50%; height: 64mm; padding: 0; vertical-align: top; }
    .card { border: 1px solid #0284c7; border-radius: 3mm; height: 64mm; padding: 2.5mm 4mm; box-sizing: border-box; }
    .card .top { border-bottom: 1px solid #bae6fd; padding-bottom: 1mm; margin-bottom: 1mm; font-size: 8.5pt; color: #0c4a6e; line-height: 1.5; }
    .card .top b { font-size: 9.5pt; }
    .card .who { font-size: 11pt; font-weight: 700; line-height: 1.4; }
    .card .facts { font-size: 9pt; line-height: 1.55; }
    .card .facts td { padding: 0; }
    .card .seat { font-size: 15pt; font-weight: 700; color: #075985; }
    .card td.qr { width: 27mm; text-align: center; vertical-align: middle; }
    .card .qr svg { width: 26mm; height: 26mm; display: block; }

    .cover { border: 2px solid #0284c7; border-radius: 4mm; padding: 6mm; margin-top: 6mm; }
    .cover td { font-size: 15pt; padding: 3.2mm 2mm; border-bottom: 0.8px solid #bae6fd; }
    .cover tr:last-child td { border-bottom: 0; }
    .cover td:first-child { width: 34%; color: #0c4a6e; }
    .cover td:last-child { font-weight: 700; }
</style>
</head>
<body>
@foreach ($p['pages'] as $page)
<section class="page">
    @if ($p['doc'] !== 'cards')
        <table class="doc-head">
            <tr>
                <td style="width: 38%;" class="center">
                    <div class="gov">{{ $p['header']['gov'] }}</div>
                    <div class="gov">{{ $p['header']['ministry'] }}</div>
                    <div class="gov">{{ $p['header']['department'] }}</div>
                </td>
                <td style="width: 24%;"><div class="logo"></div></td>
                <td style="width: 38%;" class="center"><div class="inst">{{ $p['header']['institute'] }}</div></td>
            </tr>
        </table>
        <div class="rule"></div>
        <div class="rule-thin"></div>
        <div class="title"><span>{{ $p['title'] }}</span></div>
        @unless (str_starts_with($p['doc'], 'envelope'))
            <table class="ctx">
                <tr>
                    <td>الامتحان: <strong>{{ $p['context']['season'] }}</strong></td>
                    <td>العام الدراسي: <strong>{{ $p['context']['year'] }}</strong></td>
                    <td>الفرع: <strong>{{ $p['context']['branch'] }}</strong></td>
                </tr>
                @isset($page['subject'])
                    <tr>
                        <td>المقرر: <strong>{{ $page['subject'] }}</strong></td>
                        <td>السنة الدراسية: <strong>{{ $page['level'] }}</strong></td>
                        <td>@isset($page['hall'])القاعة: <strong>{{ $page['hall'] }}</strong>@endisset</td>
                    </tr>
                    <tr>
                        <td>التاريخ: @if ($page['date'])<strong class="num">{{ $page['date'] }}</strong>@else<span class="fill"></span>@endif</td>
                        <td>وقت الامتحان: @if ($page['time'])<strong class="num">{{ $page['time'] }}</strong>@else<span class="fill"></span>@endif</td>
                        <td>@isset($page['committee'])اللجنة: <strong>{{ $page['committee'] }}</strong>@endisset</td>
                    </tr>
                @endisset
            </table>
        @endunless
    @endif

    @include('documents.control.' . (str_starts_with($p['doc'], 'envelope') ? 'envelope' : $p['doc']))

    @unless ($p['doc'] === 'cards' || str_starts_with($p['doc'], 'envelope'))
        <div class="sheet-foot">
            <table class="sign" style="margin-top: 14px;">
                <tr>
                    @foreach ($p['signatories'] as $signatory)
                        <td class="center" data-signature="1">
                            <div class="who">{{ $signatory['title'] }}</div>
                            <div class="name">{{ $signatory['name'] }}</div>
                            <div class="line"></div>
                            <div class="stamp-label">الختم</div>
                        </td>
                    @endforeach
                </tr>
            </table>
            <div class="muted doc-foot" style="padding-top: 6px;">طُبعت بواسطة: {{ $p['printed_by'] }} - {{ $p['printed_at'] }}</div>
        </div>
    @endunless
</section>
@endforeach
</body>
</html>
