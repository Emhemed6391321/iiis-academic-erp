{{-- 2.25.0: one look for the studies-and-exams screens inside the dashboard (the department page, reports, documents).
     Same values as partials/service-page.blade.php, which styles the standalone service pages: one colour for the main action,
     thin lines instead of shadows, the page title on a double rule like the head of an official form.
     A screen opts in with class="se"; dark mode follows the dashboard's .dark class, so no :class="darkMode ? ..." is needed. --}}
<style data-studies-style>
    .se {
        --se-ink: #111827; --se-ink2: #4b5565; --se-ink3: #6b7487;
        --se-line: #e3e8ef; --se-line2: #cbd5e1; --se-rule: #c9d1dc;
        --se-surface: #ffffff; --se-raised: #f1f4f8; --se-hover: #f5f7fa;
        --se-accent: var(--primary-dark); --se-btn: var(--primary-dark); --se-btn-hover: var(--primary-hover); --se-btn-ink: #ffffff;
        --se-ok: #166534; --se-ok-bg: #f0fdf4; --se-ok-line: #bbe5c8;
        --se-warn: #8a4b08; --se-warn-bg: #fffaeb; --se-warn-line: #f2d58a;
        --se-bad: #b42318; --se-bad-bg: #fef3f2; --se-bad-line: #f3c4be;
        color: var(--se-ink); font-size: calc(14px * var(--ui-scale, 1)); line-height: 1.6;
    }
    .dark .se {
        --se-ink: #eef0f5; --se-ink2: #a3a9b8; --se-ink3: #7a8296;
        --se-line: #232b3b; --se-line2: #36405a; --se-rule: #36405a;
        --se-surface: #0f172a; --se-raised: #1a2234; --se-hover: #151d30;
        --se-accent: #9db4ff; --se-btn: #eef0f5; --se-btn-hover: #ffffff; --se-btn-ink: #0f172a;
        --se-ok: #7ddba3; --se-ok-bg: #0f2a1c; --se-ok-line: #1f5236;
        --se-warn: #f2c66d; --se-warn-bg: #2a2110; --se-warn-line: #5c4717;
        --se-bad: #ff9a90; --se-bad-bg: #2d1513; --se-bad-line: #6b2620;
    }

    /* page head */
    .se-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 12px 24px; padding-bottom: 12px; border-bottom: 3px double var(--se-rule); }
    .se-head h2 { margin: 0; font-size: calc(24px * var(--ui-scale, 1)); font-weight: 600; line-height: 1.4; color: var(--se-ink); }
    .se-head p { margin: 4px 0 0; max-width: 68ch; font-size: calc(14px * var(--ui-scale, 1)); color: var(--se-ink2); }
    .se-head-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }

    /* surfaces */
    .se-panel { background: var(--se-surface); border: 1px solid var(--se-line); border-radius: 12px; }
    .se-panel-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 8px 16px; padding: 16px 20px; border-bottom: 1px solid var(--se-line); }
    .se-panel-body { padding: 20px; }
    .se h3 { margin: 0; font-size: calc(16px * var(--ui-scale, 1)); font-weight: 600; line-height: 1.5; color: var(--se-ink); }
    .se h4 { margin: 0; font-size: calc(14px * var(--ui-scale, 1)); font-weight: 600; color: var(--se-ink); }
    .se-sub { margin: 4px 0 0; font-size: calc(13px * var(--ui-scale, 1)); color: var(--se-ink2); }
    .se-muted { color: var(--se-ink3); font-size: calc(13px * var(--ui-scale, 1)); }
    .se-well { background: var(--se-hover); border: 1px solid var(--se-line); border-radius: 8px; padding: 16px; }

    /* controls */
    .se-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 36px; padding: 0 16px; border: 1px solid var(--se-line2); border-radius: 8px;
        background: var(--se-surface); color: var(--se-ink); font-size: calc(14px * var(--ui-scale, 1)); font-weight: 500; white-space: nowrap; cursor: pointer;
        transition: background-color .15s ease, border-color .15s ease, color .15s ease; }
    .se-btn:hover:not(:disabled) { background: var(--se-raised); }
    .se-btn:active:not(:disabled) { transform: scale(.98); }
    .se-btn:disabled { opacity: .5; cursor: not-allowed; }
    .se-btn:focus-visible, .se-tab:focus-visible, .se-link:focus-visible { outline: 2px solid var(--se-accent); outline-offset: 2px; }
    .se-btn--primary { background: var(--se-btn); border-color: var(--se-btn); color: var(--se-btn-ink); font-weight: 600; }
    .se-btn--primary:hover:not(:disabled) { background: var(--se-btn-hover); border-color: var(--se-btn-hover); }
    .se-btn--danger { color: var(--se-bad); border-color: var(--se-bad-line); }
    .se-btn--danger:hover:not(:disabled) { background: var(--se-bad-bg); }
    .se-btn--sm { min-height: 32px; padding: 0 12px; font-size: calc(13px * var(--ui-scale, 1)); }
    .se-link { color: var(--se-accent); font-size: calc(13px * var(--ui-scale, 1)); font-weight: 500; background: none; border: 0; padding: 0; cursor: pointer; }
    .se-link:hover { text-decoration: underline; }
    .se-field { display: flex; flex-direction: column; gap: 4px; font-size: calc(13px * var(--ui-scale, 1)); font-weight: 500; color: var(--se-ink2); }
    .se-input { min-height: 36px; padding: 0 12px; border: 1px solid var(--se-line2); border-radius: 8px; background: var(--se-surface); color: var(--se-ink); font-size: calc(14px * var(--ui-scale, 1)); font-weight: 400;
        transition: border-color .15s ease, box-shadow .15s ease; }
    textarea.se-input { padding: 8px 12px; }
    .se-input:focus { outline: none; border-color: var(--se-accent); box-shadow: 0 0 0 3px color-mix(in srgb, var(--se-accent) 16%, transparent); }
    .se-check { display: inline-flex; align-items: center; gap: 8px; min-height: 36px; font-size: calc(14px * var(--ui-scale, 1)); color: var(--se-ink); }

    /* tables */
    .se-table-wrap { border: 1px solid var(--se-line); border-radius: 10px; overflow: auto; }
    .se-table { width: 100%; border-collapse: collapse; font-size: calc(14px * var(--ui-scale, 1)); }
    .se-table th { padding: 8px 12px; text-align: start; font-size: calc(13px * var(--ui-scale, 1)); font-weight: 600; white-space: nowrap; color: var(--se-ink2); background: var(--se-raised); }
    .se-table td { padding: 8px 12px; border-top: 1px solid var(--se-line); font-variant-numeric: tabular-nums; }
    .se-table tbody tr:hover > td { background: var(--se-hover); }
    .se-table tfoot td { font-weight: 600; background: var(--se-raised); }
    .se-num { font-variant-numeric: tabular-nums; direction: ltr; unicode-bidi: isolate; }

    /* notes and tags: colour carries meaning only */
    .se-note { padding: 8px 12px; border: 1px solid var(--se-line); border-radius: 8px; background: var(--se-hover); font-size: calc(13.5px * var(--ui-scale, 1)); color: var(--se-ink); }
    .se-note--ok { color: var(--se-ok); background: var(--se-ok-bg); border-color: var(--se-ok-line); }
    .se-note--warn { color: var(--se-warn); background: var(--se-warn-bg); border-color: var(--se-warn-line); }
    .se-note--bad { color: var(--se-bad); background: var(--se-bad-bg); border-color: var(--se-bad-line); }
    .se-tag { display: inline-flex; align-items: center; min-height: 22px; padding: 0 8px; border: 1px solid var(--se-line); border-radius: 6px; background: var(--se-raised); font-size: calc(12px * var(--ui-scale, 1)); font-weight: 500; color: var(--se-ink2); white-space: nowrap; }
    .se-tag--ok { color: var(--se-ok); background: var(--se-ok-bg); border-color: var(--se-ok-line); }
    .se-tag--warn { color: var(--se-warn); background: var(--se-warn-bg); border-color: var(--se-warn-line); }
    .se-tag--bad { color: var(--se-bad); background: var(--se-bad-bg); border-color: var(--se-bad-line); }

    /* tabs: a line under the chosen one, not filled buttons */
    .se-tabs { display: flex; gap: 4px 24px; overflow-x: auto; border-bottom: 1px solid var(--se-line); }
    .se-tab { display: inline-flex; align-items: center; gap: 8px; min-height: 40px; margin-bottom: -1px; padding: 0 2px; border: 0; border-bottom: 2px solid transparent; background: none;
        font-size: calc(14px * var(--ui-scale, 1)); font-weight: 500; white-space: nowrap; color: var(--se-ink2); cursor: pointer; transition: color .15s ease, border-color .15s ease; }
    .se-tab:hover { color: var(--se-ink); }
    .se-tab[aria-selected="true"] { color: var(--se-ink); font-weight: 600; border-bottom-color: var(--se-accent); }
</style>
