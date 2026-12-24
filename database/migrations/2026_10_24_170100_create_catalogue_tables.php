<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Référentiels d'une entreprise : types de concours, ministères, niveaux,
 * concours, matières, sujets et formations (packs de concours).
 *
 * Les suppressions d'un parent référencé (type, ministère, concours) sont
 * bloquées (restrict) : supprimer un concours rendrait sinon ses matières
 * « universelles », donc gratuites.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('types_concours', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('icon_name')->default('file-document');
            $table->string('icon_color', 16)->default('#1565C0');
            $table->boolean('is_active')->default(true);
            $table->integer('display_order')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ministeres', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('display_order')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('niveaux', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('icon_name')->default('school');
            $table->string('icon_color', 16)->default('#1565C0');
            $table->boolean('is_active')->default(true);
            $table->integer('display_order')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('concours', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('type_concours_id')->constrained('types_concours')->restrictOnDelete();
            $table->foreignUuid('ministere_id')->constrained('ministeres')->restrictOnDelete();
            $table->foreignUuid('niveau_id')->nullable()->constrained('niveaux')->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('pricing_mode', 32)->default('gratuit');
            $table->unsignedInteger('montant')->default(0);
            $table->boolean('inscriptions_ouvertes')->default(true);
            $table->boolean('is_active')->default(true);
            $table->integer('display_order')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('matieres', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('concours_id')->nullable()->constrained('concours')->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('icon_name')->default('book-open-variant');
            $table->string('icon_color', 16)->default('#1565C0');
            $table->string('icon_path')->nullable();
            $table->unsignedInteger('montant')->default(0);
            $table->string('couleur1', 16)->nullable();
            $table->string('couleur2', 16)->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('display_order')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('sujets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('matiere_id')->constrained('matieres')->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('type', 32)->default('simple');
            $table->longText('content')->nullable();
            $table->json('questions_reponses')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_type')->nullable();
            $table->string('file_name')->nullable();
            $table->unsignedInteger('montant')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('formations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('niveau_id')->nullable()->constrained('niveaux')->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('icon_name')->default('school');
            $table->string('icon_color', 16)->default('#6A1B9A');
            $table->unsignedInteger('montant')->default(0);
            $table->boolean('is_active')->default(true);
            $table->integer('display_order')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'name']);
        });

        Schema::create('formation_concours', function (Blueprint $table) {
            $table->foreignUuid('formation_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('concours_id')->constrained('concours')->cascadeOnDelete();
            $table->primary(['formation_id', 'concours_id']);
            $table->index('concours_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('formation_concours');
        Schema::dropIfExists('formations');
        Schema::dropIfExists('sujets');
        Schema::dropIfExists('matieres');
        Schema::dropIfExists('concours');
        Schema::dropIfExists('niveaux');
        Schema::dropIfExists('ministeres');
        Schema::dropIfExists('types_concours');
    }
};
