{{-- A short "how to use this page" box at the top of a studies-and-exams page. Folds; the page remembers whether the user folded it.
     @include('partials.page-guide', ['key' => 'marks.sheets', 'steps' => ['...', '...'], 'tips' => ['...']])
     steps: what to do, in order (3-6 short lines). tips: optional short notes (shortcuts, what a colour means). Plain Arabic, no English.
     It starts folded on every page; open: true starts it open. It opens with one click and the user's choice is remembered. --}}
<details class="page-guide" data-guide="{{ $key }}" @if (! empty($open)) open @endif>
    <summary>طريقة الاستعمال</summary>
    <ol>
        @foreach ($steps as $step)
            <li>{{ $step }}</li>
        @endforeach
    </ol>
    @if (! empty($tips))
        <ul class="page-guide-tips">
            @foreach ($tips as $tip)
                <li>{{ $tip }}</li>
            @endforeach
        </ul>
    @endif
</details>
@once
<style>
    .page-guide { background: #f0f9ff; border: 1px solid #bae6fd; border-right: 4px solid #0ea5e9; border-radius: 12px; padding: 8px 14px; margin: 0 0 12px; font-size: 13.5px; color: #0c4a6e; }
    .page-guide summary { cursor: pointer; font-weight: 700; color: #0369a1; list-style: none; display: flex; align-items: center; gap: 6px; }
    .page-guide summary::-webkit-details-marker { display: none; }
    .page-guide summary::before { content: '؟'; display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; border-radius: 50%; background: #0ea5e9; color: #fff; font-size: 13px; }
    .page-guide summary::after { content: 'إخفاء'; margin-inline-start: auto; font-size: 12px; font-weight: 600; color: #0284c7; }
    .page-guide:not([open]) summary::after { content: 'عرض'; }
    .page-guide ol { margin: 8px 0 2px; padding-inline-start: 22px; line-height: 1.9; }
    .page-guide-tips { margin: 6px 0 2px; padding-inline-start: 18px; color: #334155; font-size: 12.5px; line-height: 1.8; }
    @media print { .page-guide { display: none; } }
</style>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('details.page-guide[data-guide]').forEach(function (box) {
            var key = 'guide.closed.' + box.getAttribute('data-guide');
            try {
                var saved = localStorage.getItem(key);
                if (saved === '1') { box.removeAttribute('open'); }
                if (saved === '0') { box.setAttribute('open', ''); }
            } catch (e) {}
            box.addEventListener('toggle', function () {
                try { localStorage.setItem(key, box.open ? '0' : '1'); } catch (e) {}
            });
        });
    });
</script>
@endonce
