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
    .page-guide { background: #f1f4f8; border: 1px solid #e3e8ef; border-radius: 8px; padding: 8px 12px; margin: 0 0 12px; font-size: 13.5px; color: #111827; }
    .page-guide summary { cursor: pointer; font-weight: 500; color: #4b5565; list-style: none; display: flex; align-items: center; gap: 8px; }
    .page-guide summary::-webkit-details-marker { display: none; }
    .page-guide summary::before { content: '؟'; display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; border-radius: 50%; border: 1px solid #9aa5b5; color: #4b5565; font-size: 12px; }
    .page-guide summary::after { content: 'إخفاء'; margin-inline-start: auto; font-size: 13px; font-weight: 400; color: var(--primary-dark); }
    .page-guide:not([open]) summary::after { content: 'عرض'; }
    .page-guide ol { margin: 8px 0 4px; padding-inline-start: 24px; line-height: 1.8; }
    .page-guide-tips { margin: 4px 0; padding-inline-start: 20px; color: #4b5565; font-size: 13px; line-height: 1.8; }
    .dark .page-guide { background: #1a1e28; border-color: #2a3040; color: #eef0f5; }
    .dark .page-guide summary, .dark .page-guide-tips { color: #a3a9b8; }
    .dark .page-guide summary::before { border-color: #7a8296; color: #a3a9b8; }
    .dark .page-guide summary::after { color: #9db4ff; }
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
