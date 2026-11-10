// Student lookup for the appeal and enrollment-change forms. The user types a name or an academic number and picks a student;
// the hidden field then holds that student's enrollment id for the chosen year (never shown).
(function () {
    function el(tag, text) { const e = document.createElement(tag); if (text) e.textContent = text; return e; }

    window.studentLookup = function (box, onChange) {
        const input = box.querySelector('.sl-input');
        const hidden = box.querySelector('.sl-value');
        const list = box.querySelector('.sl-list');
        const note = box.querySelector('.sl-note');
        const year = box.dataset.year || '';
        let timer = null, seq = 0;

        function clear() { hidden.value = ''; if (onChange) onChange(''); }
        function say(text) { note.textContent = text || ''; }

        function pick(row) {
            hidden.value = row.enrollment_id;
            input.value = row.student_name + ' - ' + row.academic_number;
            list.innerHTML = '';
            say('الطالب المختار: ' + row.student_name + ' - ' + (row.branch_name || '') + ' - ' + (row.level_name || '') + ' - ' + (row.year_name || ''));
            if (onChange) onChange(String(row.enrollment_id));
        }

        async function search() {
            const q = input.value.trim();
            const mine = ++seq;
            list.innerHTML = '';
            if (q.length < 2) { say(q.length ? 'اكتب حرفين على الأقل.' : ''); return; }
            try {
                const res = await fetch('/api/v1/enrollment-lookup?q=' + encodeURIComponent(q) + (year ? '&year_id=' + encodeURIComponent(year) : ''), { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                const json = await res.json().catch(function () { return {}; });
                if (mine !== seq) return;
                if (!res.ok) { say(json.message || 'تعذر البحث عن الطالب.'); return; }
                const rows = json.data || [];
                if (!rows.length) { say('لا يوجد طالب مطابق في هذا العام.'); return; }
                say(json.meta && json.meta.total > rows.length ? 'عرض ' + rows.length + ' من ' + json.meta.total + '، اكتب أكثر لتضييق البحث.' : '');
                rows.forEach(function (row) {
                    const b = el('button', row.student_name + ' - ' + row.academic_number + ' - ' + (row.branch_name || '') + ' - ' + (row.level_name || '') + ' - ' + (row.year_name || ''));
                    b.type = 'button';
                    b.className = 'sl-item';
                    b.addEventListener('click', function () { pick(row); });
                    list.appendChild(b);
                });
            } catch (e) { if (mine === seq) say('تعذر الاتصال بالخادم.'); }
        }

        input.addEventListener('input', function () { clear(); clearTimeout(timer); timer = setTimeout(search, 300); });
    };

    document.querySelectorAll('.student-lookup').forEach(function (box) { window.studentLookup(box, box.onLookupChange); });
})();
