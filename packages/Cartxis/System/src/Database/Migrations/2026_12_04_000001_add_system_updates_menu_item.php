<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('menu_items')) {
            return;
        }

        $exists = DB::table('menu_items')->where('key', 'system-updates')->exists();
        if ($exists) {
            return;
        }

        $systemId = DB::table('menu_items')->where('key', 'system')->value('id');
        if (! $systemId) {
            return;
        }

        $now = now();

        DB::table('menu_items')->insert([
            'key' => 'system-updates',
            'title' => 'Updates',
            'icon' => 'download',
            'route' => 'admin.system.updates.index',
            'parent_id' => $systemId,
            'order' => 0,
            'location' => 'admin',
            'active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('menu_items')) {
            return;
        }

        DB::table('menu_items')->where('key', 'system-updates')->delete();
    }
};
