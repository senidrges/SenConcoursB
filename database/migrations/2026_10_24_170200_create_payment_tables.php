<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('candidate_inscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('company_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'company_id']);
        });

        Schema::create('company_mobile_money', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained()->cascadeOnDelete();
            $table->string('network', 32);
            $table->string('phone_number', 32);
            $table->string('account_name')->nullable();
            $table->string('ussd_code', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'network', 'phone_number']);
        });

        Schema::create('paiements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('company_id')->constrained()->cascadeOnDelete();
            $table->string('target_type', 32);
            $table->uuid('target_id');
            $table->string('network', 32);
            $table->string('phone_number', 32);
            $table->unsignedInteger('montant_requis');
            $table->unsignedInteger('montant_paye')->default(0);
            $table->string('numero_transaction')->nullable()->index();
            $table->string('statut', 16)->default('en_attente');
            $table->string('session_status', 32)->default('initiated');
            $table->string('provider', 32)->default('manual_momo');
            $table->string('provider_reference')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->json('auto_check_result')->nullable();
            $table->text('motif_rejet')->nullable();
            $table->foreignUuid('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->boolean('deleted_by_user')->default(false);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'target_type', 'target_id', 'session_status']);
            $table->index(['company_id', 'created_at']);
            $table->index(['session_status', 'expires_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('paiements');
        Schema::dropIfExists('company_mobile_money');
        Schema::dropIfExists('candidate_inscriptions');
    }
};
