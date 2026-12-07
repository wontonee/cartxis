<?php

namespace Cartxis\Cashfree\Providers;

use Cartxis\Cashfree\Services\CashfreeGateway;
use Cartxis\Core\Models\Extension;
use Cartxis\Core\Models\PaymentMethod;
use Cartxis\Core\Services\PaymentGatewayManager;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class CashfreeServiceProvider extends ServiceProvider
{
    protected const EXTENSION_CODE = 'cartxis-cashfree';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/cashfree.php', 'cashfree');
    }

    public function boot(): void
    {
        // Ensure the payment method row exists even if the extension is disabled.
        $this->seedPaymentMethod();

        if (! $this->isExtensionActive()) {
            return;
        }

        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'cashfree');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        $this->loadRoutesFrom(__DIR__.'/../Routes/admin.php');

        $this->app->make(PaymentGatewayManager::class)->register(new CashfreeGateway);
    }

    /**
     * Mirrors the other bundled gateways: if the extensions table is unavailable,
     * boot normally; if the row is missing, create it installed + active.
     */
    protected function isExtensionActive(): bool
    {
        try {
            if (! Schema::hasTable('extensions')) {
                return true;
            }

            $extension = Extension::firstOrCreate(
                ['code' => self::EXTENSION_CODE],
                [
                    'name' => 'Cashfree Payment Gateway',
                    'description' => 'Accept payments via Cashfree Payments',
                    'version' => '1.0.0',
                    'author' => 'Cartxis Team',
                    'requires' => [],
                    'config' => [],
                    'installed' => true,
                    'active' => true,
                    'installed_at' => now(),
                ]
            );

            if (! $extension->installed) {
                $extension->update(['installed' => true, 'installed_at' => now()]);
            }

            return (bool) $extension->active;
        } catch (\Throwable $e) {
            return true;
        }
    }

    protected function seedPaymentMethod(): void
    {
        try {
            if (PaymentMethod::where('code', 'cashfree')->exists()) {
                return;
            }

            PaymentMethod::create([
                'code' => 'cashfree',
                'name' => 'Cashfree',
                'type' => 'other', // 'cashfree' is not in the payment_methods.type enum
                'description' => 'Pay securely with Cashfree - UPI, Cards, Netbanking, Wallets, Pay Later',
                'is_active' => false, // Disabled until credentials are configured
                'configuration' => [
                    'mode' => 'test',
                    'test_app_id' => '',
                    'test_secret_key' => '',
                    'app_id' => '',
                    'secret_key' => '',
                    'currency' => 'INR',
                ],
                'sort_order' => 40,
            ]);
        } catch (\Throwable $e) {
            // Table may not exist yet (during migrations); seeded on a later boot.
        }
    }
}
