<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voucher_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('voucher_id');
            // Denormalizované kvôli tenant-scoped reportingu bez joinu; zhodu s poukážkou drží kompozitný FK nižšie.
            $table->unsignedBigInteger('shop_id');
            $table->string('type', 16);
            $table->bigInteger('amount_cents');
            $table->bigInteger('balance_after_cents');
            $table->string('order_number', 64)->nullable();
            // Pri redeem: suma objednávky, ktorú pokladňa poslala (audit + idempotentné opakovanie).
            $table->bigInteger('order_amount_cents')->nullable();
            // Pri refund: voliteľný idempotentný kľúč od pokladne (retry čiastočného vrátenia).
            $table->string('reference', 64)->nullable();
            $table->string('note')->nullable();
            $table->timestampTz('created_at')->default(DB::raw('clock_timestamp()'));

            // Poradie histórie = id (monotónne vďaka zámku na poukážke); index pokrýva aj FK voucher_id.
            $table->index(['voucher_id', 'id'], 'vt_voucher_history');
            $table->index(['shop_id', 'order_number'], 'vt_shop_order');
        });

        DB::statement('ALTER TABLE voucher_transactions ADD CONSTRAINT vt_shop_fk FOREIGN KEY (shop_id) REFERENCES shops (id) ON DELETE RESTRICT');
        // Ledger záznam nemôže patriť inému obchodu než jeho poukážka.
        DB::statement('ALTER TABLE voucher_transactions ADD CONSTRAINT vt_voucher_shop_fk FOREIGN KEY (voucher_id, shop_id) REFERENCES vouchers (id, shop_id) ON DELETE RESTRICT');

        // Index pre súčet redeem/refund jednej objednávky (RefundVoucherAction).
        DB::statement('CREATE INDEX vt_voucher_order_type ON voucher_transactions (voucher_id, order_number, type) INCLUDE (amount_cents)');

        DB::statement("ALTER TABLE voucher_transactions ADD CONSTRAINT vt_type_valid CHECK (type IN ('issue', 'redeem', 'refund'))");
        DB::statement('ALTER TABLE voucher_transactions ADD CONSTRAINT vt_amount_positive CHECK (amount_cents > 0)');
        DB::statement('ALTER TABLE voucher_transactions ADD CONSTRAINT vt_balance_non_negative CHECK (balance_after_cents >= 0)');
        DB::statement("ALTER TABLE voucher_transactions ADD CONSTRAINT vt_issue_shape CHECK (type <> 'issue' OR (order_number IS NULL AND balance_after_cents = amount_cents))");
        DB::statement("ALTER TABLE voucher_transactions ADD CONSTRAINT vt_redeem_shape CHECK (type <> 'redeem' OR (order_number IS NOT NULL AND order_amount_cents IS NOT NULL AND amount_cents <= order_amount_cents))");
        DB::statement("ALTER TABLE voucher_transactions ADD CONSTRAINT vt_refund_shape CHECK (type <> 'refund' OR order_number IS NOT NULL)");

        DB::statement("CREATE UNIQUE INDEX vt_one_issue_per_voucher ON voucher_transactions (voucher_id) WHERE type = 'issue'");
        // Jedna objednávka = najviac jedno uplatnenie danej poukážky (ochrana proti dvojitému stiahnutiu pri retry).
        DB::statement("CREATE UNIQUE INDEX vt_one_redeem_per_order ON voucher_transactions (voucher_id, order_number) WHERE type = 'redeem'");
        DB::statement("CREATE UNIQUE INDEX vt_refund_reference ON voucher_transactions (voucher_id, reference) WHERE type = 'refund' AND reference IS NOT NULL");

        // Ledger je append-only: UPDATE, DELETE aj TRUNCATE zakáže priamo databáza.
        // (Proti kompromitovanej aplikácii by bola potrebná samostatná DB rola s GRANT SELECT, INSERT – viď README.)
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION voucher_transactions_immutable() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'voucher_transactions is append-only (% not allowed)', TG_OP
                    USING ERRCODE = 'restrict_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER voucher_transactions_no_update_delete
                BEFORE UPDATE OR DELETE ON voucher_transactions
                FOR EACH ROW EXECUTE FUNCTION voucher_transactions_immutable();

            CREATE TRIGGER voucher_transactions_no_truncate
                BEFORE TRUNCATE ON voucher_transactions
                FOR EACH STATEMENT EXECUTE FUNCTION voucher_transactions_immutable();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_transactions');
        DB::unprepared('DROP FUNCTION IF EXISTS voucher_transactions_immutable()');
    }
};
