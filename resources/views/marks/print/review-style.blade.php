        @page { size: A4 portrait; margin: 14mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: Cairo, Tahoma, Arial, sans-serif; color: #000; background: #fff; margin: 0; line-height: 1.5; font-size: 13px; }
        .sheet { max-width: 190mm; margin: 0 auto; padding: 8px; }
        .head { text-align: center; margin-bottom: 8px; }
        .head .l1 { font-size: 12px; }
        .head .l2 { font-size: 16px; font-weight: 700; }
        h1 { text-align: center; font-size: 18px; margin: 8px 0; border: 2px solid #000; padding: 4px; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .meta td { border: 1px solid #000; padding: 3px 8px; }
        .meta td.k { background: #eee; font-weight: 700; width: 16%; }
        .teacher { font-size: 14px; margin: 6px 0; }
        table.marks { width: 100%; border-collapse: collapse; }
        table.marks th, table.marks td { border: 1px solid #000; padding: 3px 6px; text-align: right; }
        table.marks th { background: #e5e5e5; }
        table.marks td.c { text-align: center; white-space: nowrap; }
        table.marks td.mark { text-align: center; font-weight: 700; font-size: 14px; }
        table.marks tr { page-break-inside: avoid; }
        thead { display: table-header-group; }
        .note { font-size: 11px; margin-top: 6px; }
        .signs { display: flex; justify-content: space-between; gap: 12px; margin-top: 26px; page-break-inside: avoid; }
        .sign { flex: 1; text-align: center; }
        .sign .line { border-bottom: 1px solid #000; height: 34px; margin: 4px 12px 2px; }
        .sign .t { font-weight: 700; }
        .sign .n { font-size: 12px; min-height: 18px; }
        .stamp { flex: 0 0 90px; height: 90px; border: 1px dashed #555; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 12px; color: #555; align-self: center; }
        .foot { margin-top: 14px; font-size: 11px; color: #333; display: flex; justify-content: space-between; }
        .toolbar { text-align: center; padding: 10px; background: #f1f5f9; border-bottom: 1px solid #cbd5e1; }
        .toolbar button { padding: 7px 18px; font-size: 14px; border-radius: 8px; border: 1px solid #14268d; background: #14268d; color: #fff; cursor: pointer; font-family: inherit; }
        @media print { .toolbar { display: none; } body { font-size: 12px; } }
