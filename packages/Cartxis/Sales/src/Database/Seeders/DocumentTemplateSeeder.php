<?php

namespace Cartxis\Sales\Database\Seeders;

use Cartxis\Sales\Models\DocumentTemplate;
use Illuminate\Database\Seeder;

class DocumentTemplateSeeder extends Seeder
{
    public function run(): void
    {
        DocumentTemplate::query()->updateOrCreate(
            ['code' => 'invoice_pdf'],
            [
                'name' => 'Invoice PDF',
                'description' => 'HTML template used when generating downloadable invoice PDFs',
                'body_html' => $this->defaultInvoiceBody(),
                'css' => null,
                'variables' => [
                    'store_name', 'store_logo', 'store_address', 'store_contact',
                    'tax_label', 'vat_number', 'tax_id_block',
                    'invoice_number', 'order_number', 'issue_date', 'due_date',
                    'bill_to', 'items_table', 'subtotal', 'tax', 'tax_breakdown',
                    'shipping', 'grand_total', 'notes', 'footer',
                ],
                'is_active' => true,
                'is_system' => true,
            ]
        );
    }

    protected function defaultInvoiceBody(): string
    {
        return <<<'HTML'
<div style="text-align:center;margin-bottom:24px;padding-bottom:16px;border-bottom:2px solid #e2e8f0;">
  {store_logo}
  <div style="font-size:22px;font-weight:bold;">{store_name}</div>
  <div style="font-size:11px;color:#64748b;margin-top:6px;">{tax_id_block}</div>
  <div style="font-size:11px;color:#64748b;">{store_address}</div>
  <div style="font-size:11px;color:#64748b;">{store_contact}</div>
  <div style="font-size:16px;letter-spacing:2px;color:#64748b;margin-top:10px;">INVOICE</div>
</div>

<table style="width:100%;margin-bottom:20px;">
  <tr>
    <td style="width:50%;vertical-align:top;">
      <div style="font-size:10px;color:#94a3b8;text-transform:uppercase;">Invoice Number</div>
      <div><strong>{invoice_number}</strong></div>
      <div style="font-size:10px;color:#94a3b8;text-transform:uppercase;margin-top:12px;">Order Number</div>
      <div>{order_number}</div>
    </td>
    <td style="width:50%;vertical-align:top;">
      <div style="font-size:10px;color:#94a3b8;text-transform:uppercase;">Issue Date</div>
      <div>{issue_date}</div>
      <div style="font-size:10px;color:#94a3b8;text-transform:uppercase;margin-top:12px;">Due Date</div>
      <div>{due_date}</div>
    </td>
  </tr>
</table>

<div style="margin-bottom:20px;">
  <div style="font-size:10px;color:#94a3b8;text-transform:uppercase;">Bill To</div>
  <div>{bill_to}</div>
</div>

{items_table}

<table style="width:280px;margin-left:auto;margin-top:16px;">
  <tr><td>Subtotal:</td><td style="text-align:right;">{subtotal}</td></tr>
  <tr><td>{tax_label}:</td><td style="text-align:right;">{tax}</td></tr>
  <tr><td>Shipping:</td><td style="text-align:right;">{shipping}</td></tr>
  <tr><td><strong>Total:</strong></td><td style="text-align:right;"><strong>{grand_total}</strong></td></tr>
</table>

<div style="margin-top:30px;">{notes}</div>
<div style="margin-top:40px;text-align:center;color:#94a3b8;font-size:10px;">{footer}</div>
HTML;
    }
}
