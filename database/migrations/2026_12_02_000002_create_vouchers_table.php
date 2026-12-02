<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->restrictOnDelete();
            $table->string('code', 32);
            $table->bigInteger('initial_amount_cents');
            $table->bigInteger('balance_cents');
            $table->string('status', 16)->default('active');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('blocked_at')->nullable();
            $table->string('blocked_reason')->nullable();
            $table->timestampsTz();

            // Kód je unikátny v rámci obchodu – dva obchody môžu mať rovnaký kód.
            $table->unique(['shop_id', 'code']);
            // Cieľ kompozitného FK z ledgeru (záznam musí patriť rovnakému obchodu ako poukážka).
            $table->unique(['id', 'shop_id']);
        });

        // Invarianty zostatku drží aj databáza, nielen aplikácia.
        DB::statement('ALTER TABLE vouchers ADD CONSTRAINT vouchers_initial_positive CHECK (initial_amount_cents > 0)');
        DB::statement('ALTER TABLE vouchers ADD CONSTRAINT vouchers_balance_range CHECK (balance_cents >= 0 AND balance_cents <= initial_amount_cents)');
        DB::statement("ALTER TABLE vouchers ADD CONSTRAINT vouchers_status_valid CHECK (status IN ('active', 'blocked'))");
        DB::statement("ALTER TABLE vouchers ADD CONSTRAINT vouchers_blocked_consistent CHECK ((status = 'blocked') = (blocked_at IS NOT NULL))");
        // Normalizácia kódu je v aplikácii; DB zaručí, že sa nikdy neuloží malými písmenami.
        DB::statement("ALTER TABLE vouchers ADD CONSTRAINT vouchers_code_format CHECK (code = upper(code) AND code ~ '^[A-Z0-9][A-Z0-9-]{6,30}[A-Z0-9]$')");
    }

    public function down(): void
    {
        Schema::dropIfExists('vouchers');
    }
};
