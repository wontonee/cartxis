<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Invoice {{ $invoice->invoice_number }}</title>
    <style>
        body { font-family: Arial, sans-serif; font-size: 12px; color: #333; line-height: 1.5; }
        .header { text-align: center; margin-bottom: 30px; padding-bottom: 20px; border-bottom: 2px solid #e2e8f0; }
        .company-name { font-size: 24px; font-weight: bold; color: #1e293b; margin-bottom: 5px; }
        .company-meta { font-size: 11px; color: #64748b; margin-top: 8px; }
        .invoice-title { font-size: 18px; color: #64748b; letter-spacing: 2px; margin-top: 10px; }
        .info-section { margin-bottom: 25px; }
        .info-label { font-size: 10px; color: #94a3b8; text-transform: uppercase; margin-bottom: 4px; }
        .info-value { font-size: 12px; color: #1e293b; }
        .status-badge { display: inline-block; padding: 3px 8px; border-radius: 4px; font-size: 10px; font-weight: bold; }
        .status-pending { background: #fef3c7; color: #92400e; }
        .status-sent { background: #dbeafe; color: #1e40af; }
        .status-paid { background: #d1fae5; color: #065f46; }
        .status-cancelled { background: #fee2e2; color: #991b1b; }
        table { width: 100%; border-collapse: collapse; margin: 20px 0; }
        th { background: #f1f5f9; padding: 10px; text-align: left; font-size: 10px; text-transform: uppercase; color: #64748b; border-bottom: 1px solid #e2e8f0; }
        td { padding: 10px; border-bottom: 1px solid #e2e8f0; }
        .text-right { text-align: right; }
        .totals { width: 280px; float: right; margin-top: 10px; }
        .total-row { display: flex; justify-content: space-between; padding: 6px 0; }
        .total-label { color: #64748b; }
        .total-value { font-weight: 600; }
        .total-row.grand { border-top: 2px solid #e2e8f0; margin-top: 8px; padding-top: 10px; font-size: 14px; font-weight: bold; }
        .notes-section { margin-top: 40px; padding: 15px; background: #f8fafc; border-radius: 4px; clear: both; }
        .notes-title { font-weight: bold; margin-bottom: 5px; color: #475569; }
        .footer { margin-top: 50px; padding-top: 20px; border-top: 1px solid #e2e8f0; text-align: center; color: #94a3b8; font-size: 10px; clear: both; }
        .seller-block { margin-bottom: 8px; }
    </style>
</head>
<body>
    <div class="header">
        @if(!empty($branding['logo_path']))
            <div style="margin-bottom:10px;">
                <img src="{{ $branding['logo_path'] }}" alt="{{ $branding['store_name'] }}" style="max-height:60px;max-width:200px;" />
            </div>
        @endif
        <div class="company-name">{{ $branding['store_name'] }}</div>
        @if(!empty($branding['tax_id_block']))
            <div class="company-meta">{!! $branding['tax_id_block'] !!}</div>
        @endif
        @if(!empty($branding['address_lines']))
            <div class="company-meta">
                @foreach($branding['address_lines'] as $line)
                    {{ $line }}@if(!$loop->last)<br>@endif
                @endforeach
            </div>
        @endif
        @if(!empty($branding['store_email']) || !empty($branding['store_phone']))
            <div class="company-meta">
                @if(!empty($branding['store_email'])){{ $branding['store_email'] }}@endif
                @if(!empty($branding['store_email']) && !empty($branding['store_phone'])) · @endif
                @if(!empty($branding['store_phone'])){{ $branding['store_phone'] }}@endif
            </div>
        @endif
        <div class="invoice-title">INVOICE</div>
    </div>

    <div class="info-section">
        <table style="border: none; margin: 0;">
            <tr>
                <td style="width: 50%; border: none; padding: 0; vertical-align: top;">
                    <div class="info-label">Invoice Number</div>
                    <div class="info-value">{{ $invoice->invoice_number }}</div>
                    <div class="info-label" style="margin-top: 15px;">Order Number</div>
                    <div class="info-value">{{ $order->order_number }}</div>
                    <div class="info-label" style="margin-top: 15px;">Status</div>
                    <div class="status-badge status-{{ $invoice->status }}">{{ strtoupper($invoice->status) }}</div>
                </td>
                <td style="width: 50%; border: none; padding: 0; vertical-align: top;">
                    <div class="info-label">Issue Date</div>
                    <div class="info-value">{{ $invoice->issue_date->format('F d, Y') }}</div>
                    <div class="info-label" style="margin-top: 15px;">Due Date</div>
                    <div class="info-value">{{ $invoice->due_date->format('F d, Y') }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="info-section">
        <div class="info-label">Bill To</div>
        <div class="info-value">
            <strong>{{ $order->customer_name ?? 'Guest' }}</strong><br>
            {{ $order->customer_email }}
            @if(!empty($branding['customer_tax_id']))
                <br>{{ $branding['tax_label'] }} ID: {{ $branding['customer_tax_id'] }}
            @endif
            @if($billingAddressHtml)
                <br>{!! $billingAddressHtml !!}
            @endif
        </div>
    </div>

    {!! $itemsTableHtml !!}

    <div class="totals">
        <div class="total-row">
            <span class="total-label">Subtotal:</span>
            <span class="total-value">{{ $formatted['subtotal'] }}</span>
        </div>
        <div class="total-row">
            <span class="total-label">{{ $branding['tax_label'] }}:</span>
            <span class="total-value">{{ $formatted['tax'] }}</span>
        </div>
        <div class="total-row">
            <span class="total-label">Shipping:</span>
            <span class="total-value">{{ $formatted['shipping'] }}</span>
        </div>
        <div class="total-row grand">
            <span>Total Amount:</span>
            <span>{{ $formatted['total'] }}</span>
        </div>
    </div>

    <div style="clear: both;"></div>

    @if($invoice->notes)
        <div class="notes-section">
            <div class="notes-title">Notes</div>
            <div>{{ $invoice->notes }}</div>
        </div>
    @endif

    <div class="footer">
        Thank you for your business!<br>
        This is a computer-generated invoice and does not require a signature.
    </div>
</body>
</html>
