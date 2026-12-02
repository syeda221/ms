<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
@php
    $rawCustomerName = $sale->customer_relation?->customer_name ?? ($sale->walkin_name ?? 'Walking Customer');
    $cleanCustomerName = trim(preg_replace('/[\/\\:*?"<>|]/', ' ', $rawCustomerName));
    $cleanCustomerName = preg_replace('/\s+/', ' ', $cleanCustomerName);
    if (empty($cleanCustomerName)) {
        $cleanCustomerName = 'Customer';
    }
    $pageTitle = $cleanCustomerName . ' - Delivery Challan - ' . ($sale->invoice_no ?? $sale->id);
@endphp
    <title>{{ $pageTitle }}</title>
    <style>
        /* Base Print Styles */
        @media print {
            body {
                width: 100%;
                margin: 0;
                padding: 0;
            }
            .no-print {
                display: none;
            }
            .receipt-container {
                box-shadow: none !important;
                border: none !important;
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
            }
        }

        body {
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
            background: #f1f5f9;
            margin: 0;
            padding: 20px 0;
            color: #000;
        }

        .receipt-container {
            width: 80mm; /* Standard 80mm thermal paper width */
            max-width: 100%;
            margin: 0 auto;
            background: #fff;
            padding: 15px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.1);
            position: relative;
        }

        /* Typography */
        h1, h2, h3, p {
            margin: 0;
            padding: 0;
        }

        .company-name {
            font-size: 18px;
            font-weight: 800;
            text-align: center;
            text-transform: uppercase;
            letter-spacing: 1px;
            margin-bottom: 4px;
        }
        
        .dc-title {
            font-size: 14px;
            font-weight: bold;
            text-align: center;
            text-transform: uppercase;
            margin: 5px 0;
            border: 1px solid #000;
            padding: 2px;
            border-radius: 3px;
        }

        .company-info {
            font-size: 11px;
            text-align: center;
            color: #333;
            line-height: 1.4;
        }

        .divider {
            border-top: 1px dashed #000;
            margin: 10px 0;
        }
        
        .divider-thick {
            border-top: 2px solid #000;
            margin: 10px 0;
        }

        /* Header Details */
        .meta-info {
            font-size: 11px;
            margin-bottom: 2px;
            display: flex;
            justify-content: space-between;
        }

        /* Items Table */
        .items-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }

        .items-table th {
            border-bottom: 1px dashed #000;
            border-top: 1px dashed #000;
            padding: 4px 0;
            text-align: left;
            font-weight: bold;
        }

        .items-table td {
            padding: 4px 0;
            vertical-align: top;
            border-bottom: 1px dotted #ccc;
        }

        .item-name {
            font-weight: bold;
            font-size: 11px;
            padding-bottom: 2px;
        }

        .item-meta {
            font-size: 10px;
            color: #444;
        }

        .text-end { text-align: right !important; }
        .text-center { text-align: center !important; }

        /* Footer */
        .footer {
            text-align: center;
            padding: 15px 10px;
            font-size: 14px;
            color: #555;
            border-top: 1px solid #ddd;
            margin-top: 20px;
        }

        .footer p {
            font-size: 11px;
            margin: 5px 0;    
        }
        
        .footer strong {
            color: #000;
        }

        /* Controls */
        .print-controls {
            width: 80mm;
            margin: 0 auto 15px auto;
            display: flex;
            gap: 10px;
        }

        .btn {
            flex: 1;
            padding: 10px;
            text-align: center;
            font-size: 12px;
            font-weight: bold;
            text-transform: uppercase;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            text-decoration: none;
        }

        .btn-primary { background: #000; color: #fff; }
        .btn-secondary { background: #e2e8f0; color: #334155; }
        
        .remarks-box {
            font-size: 11px;
            font-style: italic;
            text-align: left;
            margin: 5px 0;
        }
        
        .sign-box {
            display: flex;
            justify-content: space-between;
            margin-top: 30px;
            font-size: 10px;
            text-align: center;
        }
        .sign-line {
            border-top: 1px solid #000;
            width: 100px;
            padding-top: 2px;
        }
    </style>
</head>

<body>

    <div class="print-controls no-print" style="width: 80mm; margin: 0 auto 15px auto; display: flex; gap: 6px;">
        <a href="javascript:window.print()" class="btn btn-primary" style="flex: 1; padding: 7px 4px; font-size: 11px; border-radius: 5px; text-decoration: none; text-align: center; background: #000; color: #fff; font-weight: 600;">🖨️ Thermal Print</a>
        <a href="{{ route('sales.dc', $sale->id) }}" class="btn btn-success" style="flex: 1; padding: 7px 4px; font-size: 11px; border-radius: 5px; text-decoration: none; text-align: center; background: #16a34a; color: #fff; font-weight: 600;">📄 A4 DC</a>
        <a href="javascript:void(0)" onclick="handleGoBack()" class="btn btn-secondary" style="flex: 1; padding: 7px 4px; font-size: 11px; border-radius: 5px; text-decoration: none; text-align: center; background: #2563eb; color: #fff; font-weight: 600;">Back</a>
    </div>

    <div class="receipt-container">
        <!-- Header -->
        <div class="company-name">{{ \App\Models\Setting::get('company_name', 'prowave technogies') }}</div>
        <div class="company-info">
            <div>{{ \App\Models\Setting::get('company_address', 'Hyderabad') }}</div>
            <div>Ph: {{ \App\Models\Setting::get('company_phone', '0327-9226901') }}</div>
        </div>

        <div class="dc-title">DELIVERY CHALLAN</div>
        <div class="divider"></div>

        <!-- Meta -->
        <div class="meta-info">
            <span><strong>DC #:</strong> {{ $sale->invoice_no }}</span>
            <span>{{ $sale->created_at->format('d/m/Y h:i A') }}</span>
        </div>
        <div class="meta-info">
            <span><strong>Deliver To:</strong> {{ Str::limit($sale->walkin_name ?? ($sale->customer_relation->customer_name ?? 'Walking Customer'), 20) }}</span>
        </div>
        @if($sale->customer_relation?->address)
        <div class="meta-info text-muted">
            <span>{{ Str::limit($sale->customer_relation->address, 30) }}</span>
        </div>
        @endif

        
        <!-- Remarks/Ref -->
        @if($sale->reference)
        <div class="remarks-box">
            Remarks: {{ $sale->reference }}
        </div>
        @endif
        
        @if ($sale->return_note)
        <div class="remarks-box" style="background:#f9f9f9; padding:3px; font-weight:bold;">
            Note: {{ $sale->return_note }}
        </div>
        @endif

        <div class="divider"></div>

        <!-- Items Table -->
        <table class="items-table">
            <thead>
                <tr>
                    <th style="width: 70%;">Item Description</th>
                    <th style="width: 30%;" class="text-end">Qty/Boxes</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($saleItems as $item)
                    @php
                        // Size mode logic for display
                        $sizeMode = $item['size_mode'] ?? 'std';
                        $piecesPerBox = (int)($item['pieces_per_box'] ?? 1);
                        if ($piecesPerBox <= 0) $piecesPerBox = 1;
                        $totalPieces = (int) ($item['total_pieces'] ?? ($piecesPerBox > 1 ? round(($item['qty_box'] ?? $item['qty'] ?? 0) * $piecesPerBox) : ($item['qty'] ?? 0)));

                        $boxes = floor($totalPieces / $piecesPerBox);
                        $loosePieces = $totalPieces % $piecesPerBox;

                        $qtyStr = "";
                        $variantUnitRaw = trim((string)($item['variant_unit'] ?? ''));
                        $isPieceVariant = in_array(strtolower($variantUnitRaw), ['pcs', 'piece', 'pieces']);
                        $productUnitRaw = trim((string)($item['unit'] ?? ''));
                        $cStr = ($variantUnitRaw !== '' && !$isPieceVariant)
                            ? $variantUnitRaw
                            : ($productUnitRaw !== '' && !in_array(strtolower($productUnitRaw), ['pcs', 'piece', 'pieces'])
                                ? $productUnitRaw
                                : (($sizeMode === 'by_bandal') ? 'Bndl' : 'Ctn'));
                        if ($sizeMode == 'by_pieces' || $isPieceVariant) {
                            $qtyStr = "{$totalPieces} Pcs";
                        } elseif (\App\Models\Product::isCartonMode($sizeMode) || $piecesPerBox > 1) {
                            if ($boxes > 0 && $loosePieces > 0) {
                                $qtyStr = "{$boxes} {$cStr} + {$loosePieces} Pcs";
                            } elseif ($boxes > 0) {
                                $qtyStr = "{$boxes} {$cStr}";
                            } else {
                                $qtyStr = "{$loosePieces} Pcs";
                            }
                        } elseif (in_array($sizeMode, ['by_kg', 'by_gm', 'by_feet', 'by_meter'])) {
                            $uomLabel = match($sizeMode) {
                                'by_kg' => 'Kg',
                                'by_gm' => 'Gm',
                                'by_feet' => 'Ft',
                                'by_meter' => 'Mtr',
                                default => '',
                            };
                            $qVal = (float)($item['qty_box'] ?? $item['qty'] ?? $totalPieces);
                            $qtyStr = ($qVal == (int)$qVal ? (int)$qVal : number_format($qVal, 2)) . ' ' . $uomLabel;
                        } else {
                            $qtyStr = "{$totalPieces} Pcs";
                        }

                        $sizeStr = '';
                        if (!empty($item['size_val']) && $item['size_val'] !== '-') {
                            $sizeStr = $item['size_val'];
                        } elseif (($sizeMode == 'by_size' || ($item['size_mode'] ?? '') == 'by_size') && ($item['height'] ?? 0) > 0 && ($item['width'] ?? 0) > 0) {
                            $sizeStr = number_format($item['width'], 0) . 'x' . number_format($item['height'], 0);
                        } elseif (!empty($item['height']) && !empty($item['width']) && $item['height'] != '-' && $item['width'] != '-') {
                            $sizeStr = $item['height'] . 'x' . $item['width'];
                        }

                        $colorStr = '';
                        if (!empty($item['color_val']) && $item['color_val'] !== '-') {
                            $colorStr = $item['color_val'];
                        }
                        $variantStr = implode(' | ', array_filter([$sizeStr, $colorStr]));
                    @endphp
                    <tr>
                        <td class="item-name">
                            {{ \Illuminate\Support\Str::limit($item['item_name'], 30) }}
                            @if (!empty($variantStr))
                                <div class="item-meta mt-1">
                                    {{ $variantStr }}
                                </div>
                            @elseif (!empty($sizeStr))
                                <div class="item-meta mt-1">
                                    {{ $sizeStr }}
                                </div>
                            @endif

                            @php
                                $dctBatchNo = $item['batch_no'] ?? null;
                                $dctSerialsRaw = $item['serials'] ?? null;
                                $dctSerialsList = [];
                                if (!empty($dctSerialsRaw)) {
                                    if (is_array($dctSerialsRaw)) {
                                        $dctSerialsList = $dctSerialsRaw;
                                    } elseif (is_string($dctSerialsRaw)) {
                                        $decodedDct = json_decode($dctSerialsRaw, true);
                                        if (is_array($decodedDct)) {
                                            $dctSerialsList = $decodedDct;
                                        } else {
                                            $dctSerialsList = array_filter(array_map('trim', explode(',', $dctSerialsRaw)));
                                        }
                                    }
                                }
                            @endphp

                            @if(!empty($dctBatchNo))
                                <div class="item-meta mt-1" style="font-weight: 600; color: #000;">
                                    Batch: {{ $dctBatchNo }}
                                </div>
                            @endif
                            @if(!empty($dctSerialsList))
                                <div class="item-meta mt-1" style="font-weight: 600; color: #000; word-break: break-all;">
                                    S/N: {{ implode(', ', $dctSerialsList) }}
                                </div>
                            @endif
                        </td>
                        <td class="text-end font-weight-bold" style="vertical-align: middle;">
                            {{ $qtyStr }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <!-- Signatures (for delivery) -->
        <div class="sign-box">
            <div>
                <div class="sign-line">Auth. Signature</div>
            </div>
            <div>
                <div class="sign-line">Receiver</div>
            </div>
        </div>

        <!-- Footer -->
        <div class="footer">
            <p>Please check items upon delivery.</p>
            <p>Powered by <strong>Prowave Technologies</strong></p>
            <p>📞 +92 317 3836 223</p>
        </div>
    </div>

    <script>
        window.addEventListener('beforeprint', function() {
            document.title = "{{ addslashes($pageTitle) }}";
        });
        function handleGoBack() {
            const urlParams = new URLSearchParams(window.location.search);
            if (urlParams.get('from') === 'pos' || (document.referrer && document.referrer.indexOf('/pos') !== -1)) {
                window.location.href = "{{ route('pos.index') }}";
                return;
            }

            if (window.opener && !window.opener.closed) {
                window.close();
                setTimeout(function() {
                    window.location.href = "{{ route('sale.index') }}";
                }, 150);
                return;
            }

            if (window.history.length > 1 && document.referrer && document.referrer.indexOf(window.location.host) !== -1 && !document.referrer.includes('/sales/store')) {
                window.history.back();
                return;
            }

            window.location.href = "{{ route('sale.index') }}";
        }
    </script>
</body>

</html>
