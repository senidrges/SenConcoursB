<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paiement automatique par la page hébergée SebPay : un compte marchand par
 * centre. Migration additive, sans effet sur le paiement manuel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_payment_credentials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('public_key');
            // Chiffrés avec APP_KEY.
            $table->text('secret_key');
            $table->text('webhook_secret');
            $table->timestamps();

            $table->unique(['company_id', 'provider']);
        });

        Schema::table('paiements', function (Blueprint $table) {
            $table->text('checkout_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('paiements', fn (Blueprint $table) => $table->dropColumn('checkout_url'));
        Schema::dropIfExists('company_payment_credentials');
    }
};
