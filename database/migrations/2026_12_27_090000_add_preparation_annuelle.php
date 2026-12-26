<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Préparation annuelle : un concours unique par centre, payé pour une session,
 * et des sujets vendus à part. Migration additive : tant qu'aucun concours de
 * préparation n'est désigné (`preparation:setup`), les anciennes règles restent
 * en vigueur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('concours', function (Blueprint $table) {
            $table->date('session_ends_on')->nullable();
        });

        Schema::table('companies', function (Blueprint $table) {
            // restrict : sans son concours, la préparation deviendrait gratuite.
            $table->foreignUuid('preparation_concours_id')->nullable()->constrained('concours')->restrictOnDelete();
        });

        Schema::table('sujets', function (Blueprint $table) {
            $table->boolean('is_preparation')->default(true);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('free_access')->default(false);
        });

        Schema::table('paiements', function (Blueprint $table) {
            $table->timestamp('access_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('paiements', fn (Blueprint $table) => $table->dropColumn('access_until'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('free_access'));
        Schema::table('sujets', fn (Blueprint $table) => $table->dropColumn('is_preparation'));
        Schema::table('companies', function (Blueprint $table) {
            $table->dropForeign(['preparation_concours_id']);
            $table->dropColumn('preparation_concours_id');
        });
        Schema::table('concours', fn (Blueprint $table) => $table->dropColumn('session_ends_on'));
    }
};
