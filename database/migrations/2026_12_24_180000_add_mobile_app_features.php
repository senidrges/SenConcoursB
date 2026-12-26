<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fonctionnalités ajoutées à l'application après le premier import Supabase :
 * coordonnées et validation des centres, modes de paiement par centre, QCM et
 * gestes secrets de l'écran de connexion.
 *
 * Migration additive : les lignes existantes restent valides (centres déjà
 * présents = validés, créés par l'administration).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('name')->nullable()->change();
            $table->string('email')->nullable()->change();
            $table->string('phone', 32)->nullable();
            $table->double('latitude')->nullable();
            $table->double('longitude')->nullable();
            $table->string('join_code', 16)->nullable()->unique();
            $table->string('validation_status', 16)->default('validated')->index();
            $table->string('created_via', 16)->default('admin');
            $table->timestamp('validated_at')->nullable();
            $table->foreignUuid('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('enabled_payment_providers')->nullable();
        });

        Schema::table('sujets', function (Blueprint $table) {
            $table->json('qcm_questions')->nullable();
        });

        Schema::create('security_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('company_gesture_mode', 16)->default('taps');
            $table->unsignedSmallInteger('company_gesture_taps')->default(7);
            $table->string('super_admin_gesture_mode', 16)->default('taps');
            $table->unsignedSmallInteger('super_admin_gesture_taps')->default(11);
            $table->string('company_gesture_phrase_hash')->nullable();
            $table->string('super_admin_gesture_phrase_hash')->nullable();
            $table->string('super_admin_registration_secret_hash')->nullable();
            $table->timestamps();
        });

        DB::table('security_settings')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * `name` et `email` restent facultatifs : les rendre à nouveau obligatoires
     * échouerait dès qu'un centre sans nom existe.
     */
    public function down(): void
    {
        Schema::dropIfExists('security_settings');

        Schema::table('sujets', function (Blueprint $table) {
            $table->dropColumn('qcm_questions');
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropForeign(['validated_by']);
            $table->dropUnique(['join_code']);
            $table->dropIndex(['validation_status']);
            $table->dropColumn([
                'phone', 'latitude', 'longitude', 'join_code', 'validation_status', 'created_via',
                'validated_at', 'validated_by', 'enabled_payment_providers',
            ]);
        });
    }
};
