<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            // Zoznam poukážok obchodu (GET /merchant/vouchers): WHERE shop_id = ? ORDER BY id DESC.
            $table->index(['shop_id', 'id'], 'vouchers_shop_listing');
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropIndex('vouchers_shop_listing');
        });
    }
};
