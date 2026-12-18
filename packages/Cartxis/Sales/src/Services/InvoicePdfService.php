<?php

namespace Cartxis\Sales\Services;

use Cartxis\Core\Models\Currency;
use Cartxis\Sales\Models\DocumentTemplate;
use Cartxis\Sales\Models\Invoice;
use Mpdf\Mpdf;
use Mpdf\MpdfException;

class InvoicePdfService
{
    public function __construct(
        protected StoreInvoiceBranding $branding
    ) {}

    /**
     * @throws MpdfException
     */
    public function generate(Invoice $invoice): string
    {
        $mpdf = $this->makeMpdf();
        $mpdf->WriteHTML($this->generateHtml($invoice));

        $filename = storage_path('app/invoices/'.$invoice->invoice_number.'.pdf');
        if (! file_exists(dirname($filename))) {
            mkdir(dirname($filename), 0755, true);
        }

        $mpdf->Output($filename, 'F');

        return $filename;
    }

    /**
     * @throws MpdfException
     */
    public function download(Invoice $invoice, bool $inline = false): void
    {
        $mpdf = $this->makeMpdf();
        $mpdf->WriteHTML($this->generateHtml($invoice));
        $mpdf->Output($invoice->invoice_number.'.pdf', $inline ? 'I' : 'D');
    }

    /**
     * Public for tests / preview.
     */
    public function generateHtml(Invoice $invoice): string
    {
        $invoice->loadMissing(['order.items', 'order.customer', 'order.addresses']);
        $order = $invoice->order;
        $data = $this->buildViewData($invoice);

        $template = DocumentTemplate::findByCode('invoice_pdf');
        if ($template && filled($template->body_html)) {
            return $this->wrapDocumentHtml(
                $template->renderBody($this->placeholderMap($invoice, $data)),
                $template->css
            );
        }

        return view('sales::pdf.invoice', $data)->render();
    }

    public function defaultBladeHtml(Invoice $invoice): string
    {
        return view('sales::pdf.invoice', $this->buildViewData($invoice))->render();
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildViewData(Invoice $invoice): array
    {
        $order = $invoice->order;
        $branding = $this->branding->toArray($order);
        $items = $order->items ?? collect();
        $showTaxColumn = $items->contains(fn ($item) => (float) ($item->tax_amount ?? 0) > 0);

        return [
            'invoice' => $invoice,
            'order' => $order,
            'branding' => $branding,
            'showTaxColumn' => $showTaxColumn,
            'itemsTableHtml' => $this->renderItemsTable($items, $showTaxColumn, $branding['tax_label']),
            'billingAddressHtml' => $this->billingAddressHtml($order),
            'formatted' => [
                'subtotal' => $this->formatCurrency((float) $invoice->subtotal),
                'tax' => $this->formatCurrency((float) $invoice->tax),
                'shipping' => $this->formatCurrency((float) ($order->shipping_cost ?? 0)),
                'total' => $this->formatCurrency((float) $invoice->total),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function placeholderMap(Invoice $invoice, array $data): array
    {
        $branding = $data['branding'];
        $order = $data['order'];

        return [
            'store_name' => e($branding['store_name']),
            'store_logo' => $branding['store_logo'] ?: '',
            'store_address' => $branding['store_address'] ?: '',
            'store_contact' => $branding['store_contact'] ?: '',
            'tax_label' => e($branding['tax_label']),
            'vat_number' => e($branding['vat_number']),
            'tax_id_block' => $branding['tax_id_block'] ?: '',
            'invoice_number' => e($invoice->invoice_number),
            'order_number' => e($order->order_number),
            'issue_date' => e($invoice->issue_date->format('F d, Y')),
            'due_date' => e($invoice->due_date->format('F d, Y')),
            'bill_to' => $this->billToHtml($order, $branding),
            'items_table' => $data['itemsTableHtml'],
            'subtotal' => $data['formatted']['subtotal'],
            'tax' => $data['formatted']['tax'],
            'tax_breakdown' => $data['formatted']['tax'],
            'shipping' => $data['formatted']['shipping'],
            'grand_total' => $data['formatted']['total'],
            'notes' => e((string) ($invoice->notes ?? '')),
            'footer' => 'Thank you for your business!',
        ];
    }

    protected function wrapDocumentHtml(string $body, ?string $css = null): string
    {
        $styles = $css ?: 'body{font-family:Arial,sans-serif;font-size:12px;color:#333;} table{width:100%;border-collapse:collapse;} th,td{padding:8px;border-bottom:1px solid #e2e8f0;} .text-right{text-align:right;}';

        return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'.$styles.'</style></head><body>'.$body.'</body></html>';
    }

    protected function renderItemsTable($items, bool $showTaxColumn, string $taxLabel): string
    {
        $html = '<table><thead><tr>';
        $html .= '<th>Item</th><th class="text-right">Quantity</th><th class="text-right">Price</th>';
        if ($showTaxColumn) {
            $html .= '<th class="text-right">'.e($taxLabel).'</th>';
        }
        $html .= '<th class="text-right">Total</th></tr></thead><tbody>';

        foreach ($items as $item) {
            $html .= '<tr>';
            $html .= '<td>'.e($item->product_name).'</td>';
            $html .= '<td class="text-right">'.number_format((float) $item->quantity).'</td>';
            $html .= '<td class="text-right">'.$this->formatCurrency((float) $item->price).'</td>';
            if ($showTaxColumn) {
                $html .= '<td class="text-right">'.$this->formatCurrency((float) ($item->tax_amount ?? 0)).'</td>';
            }
            $html .= '<td class="text-right">'.$this->formatCurrency((float) $item->quantity * (float) $item->price).'</td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table>';

        return $html;
    }

    protected function billToHtml($order, array $branding): string
    {
        $parts = [
            '<strong>'.e($order->customer_name ?? 'Guest').'</strong>',
            e((string) $order->customer_email),
        ];

        if (! empty($branding['customer_tax_id'])) {
            $parts[] = e($branding['tax_label']).' ID: '.e($branding['customer_tax_id']);
        }

        $billing = $this->billingAddressHtml($order);
        if ($billing) {
            $parts[] = $billing;
        }

        return implode('<br>', $parts);
    }

    protected function billingAddressHtml($order): string
    {
        $address = $order->addresses?->firstWhere('type', 'billing')
            ?? $order->addresses?->first();

        if (! $address) {
            return '';
        }

        $lines = array_filter([
            trim(($address->first_name ?? '').' '.($address->last_name ?? '')),
            $address->company ?? null,
            $address->address_1 ?? $address->street ?? null,
            $address->address_2 ?? null,
            trim(implode(', ', array_filter([
                $address->city ?? null,
                $address->state ?? null,
                $address->postal_code ?? $address->zip ?? null,
            ]))),
            $address->country ?? null,
            $address->phone ?? null,
        ]);

        return implode('<br>', array_map('e', $lines));
    }

    protected function makeMpdf(): Mpdf
    {
        return new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_top' => 10,
            'margin_bottom' => 10,
            'margin_left' => 10,
            'margin_right' => 10,
        ]);
    }

    protected function formatCurrency(?float $amount): string
    {
        $amount = $amount ?? 0.0;
        $currency = Currency::getDefault();

        return $currency
            ? $currency->format($amount)
            : '$'.number_format($amount, 2);
    }
}
