<?php

namespace App\Console\Commands;

use App\Enums\PricingMode;
use App\Enums\UserRole;
use App\Models\CandidateInscription;
use App\Models\Concours;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Désigne le concours de préparation d'un centre et active les règles d'accès
 * annuelles. À la première activation seulement, les candidats déjà présents
 * sont inscrits au centre et reçoivent un accès offert.
 */
class SetupPreparation extends Command
{
    protected $signature = 'preparation:setup
        {concours : Identifiant du concours de préparation}
        {--price= : Prix annuel en FCFA (par défaut : prix actuel du concours)}
        {--ends-on= : Fin de la session, au format AAAA-MM-JJ}
        {--dry-run : Afficher ce qui serait fait sans rien écrire}';

    protected $description = 'Active la préparation annuelle d’un centre';

    public function handle(): int
    {
        $concours = Concours::with('company')->find($this->argument('concours'));

        if ($concours === null) {
            $this->error('Concours introuvable.');

            return self::FAILURE;
        }

        $values = [
            'montant' => $this->option('price') ?? $concours->montant,
            'session_ends_on' => $this->option('ends-on') ?? $concours->session_ends_on?->format('Y-m-d'),
        ];
        $validator = Validator::make($values, [
            'montant' => ['required', 'integer', 'min:1'],
            'session_ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);

        if ($validator->fails()) {
            $this->error(implode(' ', $validator->errors()->all()));

            return self::FAILURE;
        }

        $company = $concours->company;
        $isFirstSetup = $company->preparation_concours_id === null;
        $candidates = $isFirstSetup ? User::query()->where('role', UserRole::Candidat)->pluck('id') : collect();

        $this->line("Centre : {$company->name}");
        $this->line("Préparation : {$concours->name}, {$values['montant']} FCFA, fin de session : ".($values['session_ends_on'] ?? 'à fixer par l’admin'));
        $this->line("Candidats existants avec accès offert : {$candidates->count()}");

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        DB::transaction(function () use ($concours, $company, $values, $candidates): void {
            $concours->update([...$values, 'pricing_mode' => PricingMode::ParConcours, 'is_active' => true]);
            $company->update(['preparation_concours_id' => $concours->id]);
            User::query()->whereIn('id', $candidates)->update(['free_access' => true]);

            foreach ($candidates as $userId) {
                CandidateInscription::updateOrCreate(
                    ['user_id' => $userId, 'company_id' => $company->id],
                    ['is_active' => true],
                );
            }
        });

        $this->info('Préparation activée.');

        return self::SUCCESS;
    }
}
