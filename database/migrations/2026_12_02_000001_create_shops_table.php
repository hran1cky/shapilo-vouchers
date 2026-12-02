<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shops', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug', 64)->unique();
            // SHA-256 hash celého kľúča; plaintext sa nikdy neukladá.
            $table->char('api_key_hash', 64)->unique();
            // Prvých pár znakov kľúča na identifikáciu v logoch/administrácii.
            $table->string('api_key_prefix', 16);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shops');
    }
};
