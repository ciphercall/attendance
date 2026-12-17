@php
    $party = $visit->party ?? null;
    $market = $visit->market ?? ($party?->market ?? null);
    $products = $visit->products ?? [];
    if (is_string($products)) { $products = json_decode($products, true) ?: []; }
    $products = collect($products);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dealer Visit Report</title>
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
        .kv td { border: 1px solid #cbd5e1; padding: 4px 8px; vertical-align: top; }
        .kv td:first-child { background: #f8fafc; font-weight: 600; width: 34%; }
        .section { margin-top: 14px; }
        .section-title {
            margin: 10px 0 4px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #0f172a;
            border-bottom: 2px solid #0f172a;
            padding-bottom: 2px;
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
        <a href="javascript:history.back()">← Back to report</a>
        <button type="button" class="primary" onclick="window.print()">Print / Save as PDF</button>
    </div>

    <div class="sheet">
        <div class="letterhead">
            <div class="company">Attendance Automation</div>
            <div class="meta">Automated attendance and device management</div>
        </div>

        <div class="title-row">
            <div>
                <div class="subtitle">Dealer Visit Report</div>
                <div class="generated">Generated {{ $generatedAt ?? '—' }}</div>
            </div>
            <div class="filters-box">
                <div class="filters-title">Applied Filters</div>
                <p>Visit no: {{ $visit->visit_no ?? '—' }}</p>
                <p>Party code: {{ $party?->code ?? '—' }}</p>
                <p>Visit date: {{ $visit->visit_date ? $visit->visit_date->format('d-m-Y') : '—' }}</p>
                <p>Status: {{ $visit->status ?? '—' }}</p>
            </div>
        </div>

        <div class="section">
            <div class="section-title">Identity</div>
            <table class="kv">
                <tbody>
                    <tr><td>Party name</td><td>{{ ($party?->trade_name ?: $party?->name) ?? '—' }}</td></tr>
                    <tr><td>Code</td><td>{{ $party?->code ?? '—' }}</td></tr>
                    <tr><td>Market</td><td>{{ $market?->name ?? '—' }}</td></tr>
                    <tr><td>Company</td><td>{{ $party?->company_name ?? $visit->company_name ?? '—' }}</td></tr>
                    <tr><td>Zone</td><td>{{ $party?->zone_name ?? $visit->zone_name ?? '—' }}</td></tr>
                    <tr><td>Phone</td><td>{{ $party?->phone ?? '—' }}</td></tr>
                </tbody>
            </table>
        </div>

        <div class="section">
            <div class="section-title">Visit</div>
            <table class="kv">
                <tbody>
                    <tr><td>Visit no</td><td>{{ $visit->visit_no ?? '—' }}</td></tr>
                    <tr><td>Date</td><td>{{ $visit->visit_date ? $visit->visit_date->format('d-m-Y') : '—' }}</td></tr>
                    <tr><td>Type</td><td>{{ $visit->visit_type ?? '—' }}</td></tr>
                    <tr><td>Objective / Purpose</td><td>{{ $visit->objective ?? $visit->purpose ?? '—' }}</td></tr>
                    <tr><td>Findings</td><td>{{ $visit->findings ?? '—' }}</td></tr>
                    <tr><td>Feed findings</td><td>{{ $visit->feed_findings ?? '—' }}</td></tr>
                    <tr><td>Chicks findings</td><td>{{ $visit->chicks_findings ?? '—' }}</td></tr>
                    <tr><td>Result / Outcome</td><td>{{ $visit->result ?? $visit->outcome ?? '—' }}</td></tr>
                    <tr><td>Next plan</td><td>{{ $visit->next_plan ?? '—' }}</td></tr>
                    <tr><td>Next visit date</td><td>{{ $visit->next_visit_date ? $visit->next_visit_date->format('d-m-Y') : '—' }}</td></tr>
                    <tr><td>Order amount</td><td>{{ $visit->order_amount ?? '—' }}</td></tr>
                    <tr><td>Collection amount</td><td>{{ $visit->collection_amount ?? '—' }}</td></tr>
                    <tr><td>Status</td><td>{{ $visit->status ?? '—' }}</td></tr>
                    <tr><td>Notes</td><td>{{ $visit->notes ?? '—' }}</td></tr>
                </tbody>
            </table>
        </div>

        <div class="section">
            <div class="section-title">Check-in / Check-out</div>
            <table class="kv">
                <tbody>
                    <tr><td>Check-in at</td><td>{{ $visit->check_in_at ? $visit->check_in_at->format('d-m-Y H:i') : '—' }}</td></tr>
                    <tr><td>Check-out at</td><td>{{ $visit->check_out_at ? $visit->check_out_at->format('d-m-Y H:i') : '—' }}</td></tr>
                    <tr><td>Check-in GPS</td><td>{{ $visit->check_in_lat ?? '—' }}, {{ $visit->check_in_lng ?? '—' }}</td></tr>
                    <tr><td>Check-out GPS</td><td>{{ $visit->check_out_lat ?? '—' }}, {{ $visit->check_out_lng ?? '—' }}</td></tr>
                    <tr><td>Geo verified</td><td>{{ $visit->geo_verified === null ? '—' : ($visit->geo_verified ? 'Yes' : 'No') }}</td></tr>
                </tbody>
            </table>
        </div>

        <div class="section">
            <div class="section-title">Product Observations</div>
            @if ($products->isEmpty())
                <p>—</p>
            @else
                <table>
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>Product</th>
                            <th>Brand</th>
                            <th>Competitor</th>
                            <th>Qty</th>
                            <th>Demand</th>
                            <th>Stock</th>
                            <th>Order</th>
                            <th>Unit price</th>
                            <th>Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($products as $p)
                            <tr>
                                <td>{{ $p['observation_type'] ?? '—' }}</td>
                                <td>{{ $p['product_name'] ?? $p['product'] ?? '—' }}</td>
                                <td>{{ $p['brand_name'] ?? $p['brand'] ?? '—' }}</td>
                                <td>{{ $p['competitor_company'] ?? $p['competitor'] ?? '—' }}</td>
                                <td>{{ $p['quantity'] ?? '—' }}</td>
                                <td>{{ $p['demand_quantity'] ?? '—' }}</td>
                                <td>{{ $p['stock_quantity'] ?? $p['observed_stock'] ?? '—' }}</td>
                                <td>{{ $p['order_qty'] ?? '—' }}</td>
                                <td>{{ $p['unit_price'] ?? $p['price'] ?? '—' }}</td>
                                <td>{{ $p['amount'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>

        <div class="section">
            <div class="section-title">Photos</div>
            @php
                $atts = $visit->attachments ?? [];
                if (is_string($atts)) { $atts = json_decode($atts, true) ?: []; }
                $photos = collect($atts);
            @endphp
            @if ($photos->isEmpty())
                <p>—</p>
            @else
                <div>
                    @foreach ($photos as $photo)
                        <img src="{{ $photo['url'] ?? $photo['path'] ?? '' }}" alt="photo" style="width:120px;height:120px;object-fit:cover;border:1px solid #cbd5e1;margin:4px;" />
                    @endforeach
                </div>
            @endif
        </div>

        <div class="signatures">
            @foreach (['Prepared By', 'Reviewed By', 'Approved By'] as $label)
                <div class="box">
                    <div class="line"></div>
                    <div class="label">{{ $label }}</div>
                </div>
            @endforeach
        </div>

        <div class="sheet-foot">
            <span>Dealer Visit Report — generated {{ $generatedAt ?? '—' }} · Attendance Automation</span>
            <span>Single record document</span>
        </div>

        <div class="print-footer">
            <span>Attendance Automation — Dealer Visit Report</span>
            <span>Printed by {{ $printedBy ?? 'System' }} on {{ $printedAt ?? '—' }}</span>
        </div>
    </div>
</body>
</html>