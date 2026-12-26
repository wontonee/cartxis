<?php

declare(strict_types=1);

use Cartxis\Customer\Services\CustomerLoginService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(CustomerLoginService::class)->backfillMissingCustomers();
    }

    public function down(): void
    {
        // Existing customer profiles created from registered users are retained.
    }
};
