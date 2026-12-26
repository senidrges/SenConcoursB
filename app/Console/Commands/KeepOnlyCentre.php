<?php

namespace App\Console\Commands;

use App\Models\Announcement;
use App\Models\Company;
use App\Models\Concours;
use App\Models\Matiere;
use App\Models\Paiement;
use App\Models\Sujet;
use App\Services\MediaStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Nettoyage avant ouverture : garde un seul centre et efface les paiements
 * d'essai. À lancer avant `preparation:setup` ; refusé ensuite, pour ne jamais
 * effacer de vrais paiements. Les comptes utilisateurs sont tous conservés.
 */
class KeepOnlyCentre extends Command
{
    protected $signature = 'centre:garder
        {company : Identifiant du centre à garder}
        {--confirm : Supprimer réellement (sans cette option : simulation)}';

    protected $description = 'Supprime les autres centres et tous les paiements d’essai';

    public function handle(MediaStorage $storage): int
    {
        $kept = Company::find($this->argument('company'));

        if ($kept === null) {
            $this->error('Centre introuvable.');

            return self::FAILURE;
        }

        $others = Company::query()->whereKeyNot($kept->id)->get();

        $this->table(
            ['Centre', 'Action', 'Sujets', 'Matières', 'Concours', 'Annonces', 'Équipe', 'Paiements'],
            $others->prepend($kept)->map(fn (Company $company): array => [
                $company->name,
                $company->is($kept) ? 'gardé' : 'SUPPRIMÉ',
                Sujet::query()->where('company_id', $company->id)->count(),
                Matiere::query()->where('company_id', $company->id)->count(),
                Concours::query()->where('company_id', $company->id)->pluck('name')->implode(', ') ?: '-',
                Announcement::query()->where('company_id', $company->id)->count(),
                $company->users()->count(),
                Paiement::query()->where('company_id', $company->id)->count(),
            ])->all(),
        );
        $others = $others->reject(fn (Company $company): bool => $company->is($kept));

        foreach (Concours::query()->where('company_id', $kept->id)->get() as $concours) {
            $this->line("Concours du centre gardé : {$concours->name} → {$concours->id}");
        }

        if ($reason = $this->refusal($kept, $others->modelKeys())) {
            $this->error($reason);

            return self::FAILURE;
        }

        if (! $this->option('confirm')) {
            $this->info('Simulation : rien n’a été supprimé. Tous les paiements seraient effacés. Ajoutez --confirm pour exécuter.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($others): void {
            // Requête directe : le modèle interdit de supprimer un paiement validé.
            DB::table('paiements')->delete();

            foreach ($others as $company) {
                Matiere::query()->where('company_id', $company->id)->delete();
                Concours::query()->where('company_id', $company->id)->delete();
                $company->delete();
            }
        });

        $others->each(fn (Company $company) => $storage->deletePublic($company->logo_path));
        $this->info('Nettoyage terminé.');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $otherIds
     */
    private function refusal(Company $kept, array $otherIds): ?string
    {
        return match (true) {
            Company::query()->whereNotNull('preparation_concours_id')->exists() => 'Refusé : la préparation est déjà active, les paiements peuvent être réels.',
            Sujet::query()->whereIn('company_id', $otherIds)->exists() => 'Refusé : un centre à supprimer contient des sujets.',
            Concours::query()->where('company_id', $kept->id)->doesntExist() => 'Refusé : le centre à garder n’a aucun concours.',
            default => null,
        };
    }
}
