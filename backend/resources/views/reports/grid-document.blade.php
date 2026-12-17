@php
    $filterLines = collect(explode(' · ', (string) $filtersSummary))
        ->map(fn (string $line) => trim($line))
        ->filter()
        ->values();
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} — Full grid</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            font-size: 12px;
            color: #0f172a;
            background: #f1f5f9;
        }
        .doc-actions {
            position: sticky;
            top: 0;
            z-index: 10;
            display: flex;
            gap: 8px;
            justify-content: flex-end;
            padding: 10px 16px;
            background: rgba(255, 255, 255, 0.95);
            border-bottom: 1px solid #e2e8f0;
            backdrop-filter: blur(6px);
        }
        .doc-actions button, .doc-actions a {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 14px;
            border-radius: 8px;
            border: 1px solid #cbd5e1;
            background: #fff;
            color: #0f172a;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
        }
        .doc-actions .primary {
            background: #0f172a;
            border-color: #0f172a;
            color: #fff;
        }
        .sheet {
            max-width: 1120px;
            margin: 24px auto;
            padding: 30px 32px 24px;
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.08);
        }
        .letterhead { text-align: center; }
        .letterhead .company { font-size: 17px; font-weight: 700; }
        .letterhead .meta { margin-top: 2px; font-size: 9px; color: #334155; }
        .title-row {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            margin: 18px 0 12px;
        }
        .title-row h1 { margin: 0; font-size: 15px; }
        .title-row .subtitle { margin-top: 2px; font-size: 9px; color: #475569; }
        .title-row .generated { margin-top: 2px; font-size: 8px; color: #64748b; }
        .filters-box {
            width: 260px;
            max-width: 45%;
            flex-shrink: 0;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            background: #f8fafc;
            padding: 6px 8px;
        }
        .filters-box .filters-title {
            font-size: 7px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: #64748b;
        }
        .filters-box p { margin: 2px 0 0; font-size: 8px; }
        .filters-box .filters-empty { color: #94a3b8; }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }
        thead th {
            background: #0f172a;
            color: #fff;
            text-align: left;
            font-weight: 600;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            padding: 7px 9px;
            border: 1px solid #334155;
            white-space: nowrap;
        }
        tbody td {
            padding: 6px 9px;
            border: 1px solid #cbd5e1;
            vertical-align: top;
        }
        tbody tr:nth-child(even) td { background: #f8fafc; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        .empty {
            padding: 40px 0;
            text-align: center;
            color: #64748b;
        }
        .signatures { display: flex; gap: 24px; margin-top: 40px; }
        .signatures .box { flex: 1; text-align: center; }
        .signatures .line { border-top: 1px solid #64748b; margin-top: 34px; }
        .signatures .label { margin-top: 4px; font-size: 10px; color: #334155; }
        .sheet-foot {
            margin-top: 24px;
            padding-top: 8px;
            border-top: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            font-size: 9px;
            color: #64748b;
        }
        .print-footer { display: none; }
        @media print {
            body {
                background: #fff;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .doc-actions { display: none; }
            .sheet {
                margin: 0;
                border: 0;
                border-radius: 0;
                box-shadow: none;
                max-width: none;
                padding: 0;
            }
            .print-footer {
                display: flex;
                position: fixed;
                right: 0;
                bottom: 0;
                left: 0;
                justify-content: space-between;
                gap: 12px;
                border-top: 1px solid #e2e8f0;
                padding-top: 3px;
                font-size: 8px;
                color: #475569;
            }
            @page { size: A4 portrait; margin: 12mm 12mm 16mm 12mm; }
        }
    </style>
</head>
<body>
    <div class="doc-actions">
        <a href="{{ url()->previous() === url()->current() ? route('reports.hub') : url()->previous() }}">← Back to report</a>
        <button type="button" class="primary" onclick="window.print()">Print / Save as PDF</button>
    </div>

    <div class="sheet">
        <div class="letterhead">
            <div class="company">Attendance Automation</div>
            <div class="meta">Automated attendance and device management</div>
        </div>

        <div class="title-row">
            <div>
                @if ($subtitle !== '')
                    <div class="subtitle">{{ $subtitle }}</div>
                @endif
                <div class="generated">Rows: {{ $rows->count() }} of {{ $totalMatched }} matched · Generated {{ $generatedAt }}</div>
            </div>
            <div class="filters-box">
                <div class="filters-title">Applied Filters</div>
                @forelse ($filterLines as $line)
                    <p>{{ $line }}</p>
                @empty
                    <p class="filters-empty">No filters applied</p>
                @endforelse
            </div>
        </div>

        @if ($rows->isEmpty())
            <div class="empty">No rows match these filters.</div>
        @else
            <table>
                <thead>
                    <tr>
                        <th style="width: 2.5rem">#</th>
                        @foreach ($columns as $column)
                            <th>{{ $column }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $index => $row)
                        <tr>
                            <td>{{ $index + 1 }}</td>
                            @foreach ($row as $cell)
                                <td>{{ $cell === null || $cell === '' ? '—' : $cell }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        <div class="signatures">
            @foreach (['Prepared By', 'Reviewed By', 'Approved By'] as $label)
                <div class="box">
                    <div class="line"></div>
                    <div class="label">{{ $label }}</div>
                </div>
            @endforeach
        </div>

        <div class="sheet-foot">
            <span>{{ $title }} — generated {{ $generatedAt }} · Attendance Automation</span>
            <span>Rows capped at 5,000 per document</span>
        </div>

        <div class="print-footer">
            <span>Attendance Automation — {{ $title }}</span>
            <span>Printed by {{ $printedBy }} on {{ $printedAt }}</span>
        </div>
    </div>
</body>
</html>
