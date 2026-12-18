<?php

namespace Cartxis\Sales\Services;

use Cartxis\Core\Services\SettingService;
use Cartxis\Shop\Models\Order;

class StoreInvoiceBranding
{
    public function __construct(
        protected SettingService $settings
    ) {}

    public function storeName(): string
    {
        $name = (string) $this->settings->get(
            'store_name',
            $this->settings->get('site_name', config('app.name', 'Store'))
        );

        return $name !== '' ? $name : (string) config('app.name', 'Store');
    }

    public function taxLabel(): string
    {
        $label = (string) $this->settings->get('tax_label', 'Tax');

        return in_array($label, ['Tax', 'VAT', 'GST', 'Sales Tax'], true) ? $label : 'Tax';
    }

    public function vatNumber(): string
    {
        return (string) $this->settings->get('vat_number', '');
    }

    public function logoPath(): ?string
    {
        $logo = (string) $this->settings->get('site_logo', '');
        if ($logo === '') {
            return null;
        }

        if (filter_var($logo, FILTER_VALIDATE_URL)) {
            return $logo;
        }

        $relative = ltrim($logo, '/');
        if (str_starts_with($relative, 'storage/')) {
            $relative = substr($relative, strlen('storage/'));
        }

        $absolute = storage_path('app/public/'.$relative);

        return file_exists($absolute) ? $absolute : null;
    }

    public function logoHtml(): string
    {
        $path = $this->logoPath();
        if (! $path) {
            return '';
        }

        $src = filter_var($path, FILTER_VALIDATE_URL) ? $path : $path;

        return '<img src="'.e($src).'" alt="'.e($this->storeName()).'" style="max-height:60px;max-width:200px;" />';
    }

    public function storeAddressLines(): array
    {
        $lines = array_filter([
            (string) $this->settings->get('store_address_1', ''),
            (string) $this->settings->get('store_address_2', ''),
            trim(implode(', ', array_filter([
                (string) $this->settings->get('store_city', ''),
                (string) $this->settings->get('store_state', ''),
                (string) $this->settings->get('store_postal_code', ''),
            ]))),
            (string) $this->settings->get('store_country', ''),
        ]);

        return array_values($lines);
    }

    public function storeAddressHtml(): string
    {
        return implode('<br>', array_map('e', $this->storeAddressLines()));
    }

    public function storeContactHtml(): string
    {
        $parts = array_filter([
            (string) $this->settings->get('store_email', ''),
            (string) $this->settings->get('store_phone', ''),
        ]);

        return implode('<br>', array_map('e', $parts));
    }

    public function taxIdBlockHtml(): string
    {
        $vat = $this->vatNumber();
        if ($vat === '') {
            return '';
        }

        return e($this->taxLabel()).' No: '.e($vat);
    }

    public function customerTaxId(?Order $order): string
    {
        if (! $order) {
            return '';
        }

        $order->loadMissing('customer');

        return (string) ($order->customer?->tax_id ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(?Order $order = null): array
    {
        return [
            'store_name' => $this->storeName(),
            'tax_label' => $this->taxLabel(),
            'vat_number' => $this->vatNumber(),
            'tax_id_block' => $this->taxIdBlockHtml(),
            'store_logo' => $this->logoHtml(),
            'store_address' => $this->storeAddressHtml(),
            'store_contact' => $this->storeContactHtml(),
            'store_email' => (string) $this->settings->get('store_email', ''),
            'store_phone' => (string) $this->settings->get('store_phone', ''),
            'customer_tax_id' => $this->customerTaxId($order),
            'logo_path' => $this->logoPath(),
            'address_lines' => $this->storeAddressLines(),
        ];
    }
}
