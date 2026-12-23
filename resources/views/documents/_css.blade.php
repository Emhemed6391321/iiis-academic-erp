{{-- The rules of _style, without the tags: also printed by the dashboard (partials/head and printCustomHtmlElement). --}}
@page { size: A4; margin: 12mm 15mm; }
* { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
body { font-family: 'IBM Plex Sans Arabic', {{ config('documents.font_family') }}, 'Segoe UI', Tahoma, sans-serif; font-size: 10pt; line-height: 1.55; color: #0f172a; direction: rtl; text-align: right; margin: 0; }
table { width: 100%; border-collapse: collapse; }
td, th { padding: 2px 6px; vertical-align: middle; }
.center { text-align: center; }
.muted { color: #64748b; font-size: 8.5pt; }
.num { direction: ltr; unicode-bidi: isolate; white-space: nowrap; }
td.num, th.num { text-align: center; }

/* header */
.doc-head td { padding: 0; }
.doc-head .gov { font-size: 9.5pt; font-weight: 600; color: #0c4a6e; line-height: 1.7; }
.doc-head .inst { font-size: 11pt; font-weight: 700; color: #075985; line-height: 1.5; }
.doc-head .meta { font-size: 8.5pt; color: #334155; line-height: 1.8; }
.doc-head .meta b { color: #0369a1; font-weight: 600; }
.doc-head img { width: 22mm; height: 22mm; }
.rule { border-top: 2.5px solid #0ea5e9; margin: 5px 0 0; }
.rule-thin { border-top: 0.8px solid #7dd3fc; margin: 2px 0 8px; }

/* title */
.title { text-align: center; margin: 2px 0 8px; }
.title span { display: inline-block; font-size: 13pt; font-weight: 700; color: #075985; padding: 3px 12px; border-bottom: 2.5px solid #0ea5e9; }

/* tables */
.grid { margin-top: 6px; }
.grid td, .grid th { border: 0.8px solid #bae6fd; padding: 1px 6px; }
.grid th { background: #e0f2fe; color: #0c4a6e; font-weight: 600; }
.grid thead th { background: #0284c7; color: #ffffff; border-color: #0284c7; text-align: center; }
.grid tbody tr:nth-child(even) td { background: #f0f9ff; }
.grid .result th { background: #0284c7; color: #ffffff; border-color: #0284c7; }
.grid .result td { background: #e0f2fe; color: #075985; font-weight: 700; font-size: 11pt; }

/* signatures */
.sign td { padding: 0 6px; vertical-align: top; }
.sign .who { font-weight: 600; color: #0c4a6e; }
.sign .name { color: #0f172a; }
.sign .line { border-bottom: 0.8px dotted #64748b; height: 24px; margin: 0 18% 0; }
.sign .stamp { border: 1px dashed #38bdf8; border-radius: 50%; width: 20mm; height: 20mm; margin: 4px auto 0; }
.sign .stamp-label { color: #94a3b8; font-size: 7.5pt; margin-top: 2px; }

.tail .stamp { width: 16mm; height: 16mm; }
.tail .line { height: 18px; }

/* footer */
.doc-foot { margin-top: 10px; border-top: 0.8px solid #7dd3fc; }
.sign, .doc-foot, .tail, .grid tr { page-break-inside: avoid; }
.doc-foot td { padding-top: 6px; vertical-align: middle; }
.doc-foot .qr { width: 24mm; text-align: left; }
.doc-foot .qr svg { width: 20mm; height: 20mm; }

/* a letter (statement, certificate): few words, so they are set lower and larger to fill the page */
.letter .title { margin: 12mm 0 14mm; }
.letter .title span { font-size: 19pt; padding: 3px 18px; }
.letter .prose { font-size: 15.5pt; line-height: 2.6; margin: 0 4mm 9mm; }
.letter .sign { margin-top: 16mm !important; font-size: 11.5pt; }
.letter .sign .line { height: 13mm; }
.letter .sign .stamp { width: 26mm; height: 26mm; }
@media print { .letter .doc-foot { position: fixed; bottom: 0; right: 0; } }

/* prose documents and the context box of the sheets */
.prose { font-size: 12.5pt; line-height: 2.3; text-align: justify; margin: 14px 6px; }
.prose strong { color: #075985; }
.ctx { background: #f0f9ff; border: 0.8px solid #bae6fd; border-right: 3px solid #0ea5e9; margin-bottom: 6px; }
.ctx td { padding: 4px 8px; }
.ctx strong { color: #075985; }

.watermark { position: fixed; top: 50%; left: 50%; width: 120mm; height: 120mm; margin: -60mm 0 0 -60mm; opacity: 0.045; z-index: -1; }
