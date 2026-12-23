{{-- The look of the printed documents, kept inside .house-sheet so it changes nothing else on the page. Used by the sheets previewed on a
     screen (dashboard, results release); printCustomHtmlElement and the decision print copy this same element by its id. --}}
<style id="house-sheet-css">
.house-sheet {
background: #ffffff; color: #0f172a; font-family: 'IBM Plex Sans Arabic', 'Segoe UI', Tahoma, sans-serif; font-size: 10pt; line-height: 1.55; direction: rtl; text-align: right;
@include('documents._css')
/* the class names of these rules that Tailwind also uses */
table.grid { display: table; }
.doc-head img { display: inline-block; object-fit: contain; }
h2 { font-size: 11pt; font-weight: 700; color: #075985; margin: 12px 0 3px; padding-right: 6px; border-right: 3px solid #0ea5e9; line-height: 1.4; break-after: avoid; }
thead { display: table-header-group; }
.facts th { width: 17%; text-align: right; }
.facts td { width: 33%; }
.small td, .small th { font-size: 8.5pt; }
.small { white-space: nowrap; }
.small td.wrap { white-space: normal; }
.tiny td, .tiny th { font-size: 7.5pt; padding-left: 3px; padding-right: 3px; }
}
.house-sheet.id-card {
width: 105mm; height: 148mm; box-sizing: border-box; margin: 0 auto; padding: 4mm; border: 0; position: relative; overflow: hidden;
.id-frame { border: 1.2px solid #0284c7; border-radius: 3mm; height: 140mm; box-sizing: border-box; overflow: hidden; position: relative; }
.id-head { background: #e0f2fe; border-bottom: 2px solid #0284c7; }
.id-head td { padding: 2.5mm 3mm; }
.id-head img { width: 17mm; height: 17mm; object-fit: contain; display: block; }
.id-head div { font-size: 8pt; line-height: 1.6; color: #0c4a6e; }
.id-head .inst { font-size: 10pt; font-weight: 700; color: #075985; }
.id-title { background: #0284c7; color: #ffffff; text-align: center; font-size: 12pt; font-weight: 700; padding: 1mm; }
.id-name { text-align: center; font-size: 14pt; font-weight: 700; color: #0c4a6e; line-height: 1.4; padding: 3mm 3mm 2mm; }
.id-photo { width: 36mm; padding: 0 3mm; vertical-align: top; }
.id-photo img, .id-photo .none { width: 33mm; height: 43mm; object-fit: cover; border: 1px solid #0284c7; border-radius: 1.5mm; display: block; box-sizing: border-box; }
.id-photo .none { text-align: center; line-height: 42mm; color: #94a3b8; font-size: 9pt; }
.id-facts td { border-bottom: 0.8px solid #bae6fd; padding: 1mm 1mm; font-size: 9pt; }
.id-facts td:first-child { color: #64748b; font-size: 8pt; width: 17mm; white-space: nowrap; }
.id-facts td:last-child { font-weight: 700; }
.id-foot { position: absolute; bottom: 0; left: 0; right: 0; }
.id-foot td { text-align: center; vertical-align: top; font-size: 8pt; color: #0c4a6e; padding: 0 2mm; }
.id-foot .qr img { width: 21mm; height: 21mm; display: block; margin: 0 auto; }
.id-foot .hand { height: 14mm; border-bottom: 0.8px dotted #64748b; margin: 0 2mm; }
.id-foot .hand img { height: 13mm; max-width: 100%; margin: 0 auto; object-fit: contain; display: block; }
.id-note { background: #f0f9ff; border-top: 0.8px solid #bae6fd; margin: 2mm 0 0; padding: 1.5mm 3mm; font-size: 7.5pt; line-height: 1.6; text-align: center; color: #334155; }
}
</style>
