        @page { size: A4 portrait; margin: 20mm; }
        * { box-sizing: border-box; }
        body { font-family: 'IBM Plex Sans Arabic', Cairo, Tahoma, Arial, sans-serif; color: #0f172a; -webkit-print-color-adjust: exact; print-color-adjust: exact; background: #fff; margin: 0; line-height: 1.5; font-size: 13px; }
        .sheet { max-width: 190mm; margin: 0 auto; padding: 8px; }
        .head { width: 100%; border-collapse: collapse; margin-bottom: 4px; border-bottom: 2.5px solid #0ea5e9; }
        .head td { text-align: center; vertical-align: middle; padding: 0 0 6px; }
        .head img { width: 22mm; height: 22mm; }
        .head .l1 { font-size: 12px; font-weight: 600; color: #0c4a6e; line-height: 1.8; }
        .head .l2 { font-size: 15px; font-weight: 700; color: #075985; }
        h1 { text-align: center; font-size: 19px; color: #075985; margin: 12px auto 10px; padding: 3px 20px; border-bottom: 2.5px solid #0ea5e9; width: fit-content; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .meta td { border: 1px solid #bae6fd; padding: 4px 8px; }
        .meta td.k { background: #e0f2fe; color: #0c4a6e; font-weight: 600; width: 16%; }
        .teacher { font-size: 14px; margin: 6px 0; }
        h2.section { font-size: 14px; color: #075985; margin: 10px 0 4px; }
        table.marks { width: 100%; border-collapse: collapse; }
        table.marks th, table.marks td { border: 1px solid #bae6fd; padding: 4px 6px; text-align: right; }
        table.marks th { background: #0284c7; color: #fff; border-color: #0284c7; text-align: center; }
        table.marks tbody tr:nth-child(even) td { background: #f0f9ff; }
        table.marks td.c { text-align: center; white-space: nowrap; }
        table.marks td.mark { text-align: center; font-weight: 700; font-size: 14px; color: #075985; }
        table.marks tr { page-break-inside: avoid; }
        thead { display: table-header-group; }
        .note { font-size: 11px; margin-top: 6px; }
        .signs { display: flex; justify-content: space-between; gap: 12px; margin-top: 26px; page-break-inside: avoid; }
        .sign { flex: 1; text-align: center; }
        .sign .line { border-bottom: 1px dotted #64748b; height: 34px; margin: 4px 12px 2px; }
        .sign .t { font-weight: 600; color: #0c4a6e; }
        .sign .n { font-size: 12px; min-height: 18px; }
        .stamp { flex: 0 0 90px; height: 90px; border: 1px dashed #38bdf8; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 12px; color: #94a3b8; align-self: center; }
        .foot { margin-top: 14px; padding-top: 6px; border-top: 0.8px solid #7dd3fc; font-size: 11px; color: #64748b; display: flex; justify-content: space-between; }
        .toolbar { text-align: center; padding: 10px; background: #f1f5f9; border-bottom: 1px solid #cbd5e1; }
        .toolbar button { padding: 7px 18px; font-size: 14px; border-radius: 8px; border: 1px solid #0284c7; background: #0284c7; color: #fff; cursor: pointer; font-family: inherit; }
        @media print { .toolbar { display: none; } body { font-size: 12px; } }
