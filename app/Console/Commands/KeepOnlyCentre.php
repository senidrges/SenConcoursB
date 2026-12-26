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
 * Garde un seul centre et supprime les autres avec leur contenu et leurs
 * paiements. Les données du centre gardé et tous les comptes utilisateurs sont
 * conservés.
 */
class KeepOnlyCentre extends Command
{
    protected $signature = 'centre:garder
        {company : Identifiant du centre à garder}
        {--avec-sujets : Autoriser la suppression des sujets des autres centres}
        {--confirm : Supprimer réellement (sans cette option : simulation)}';

    protected $description = 'Supprime les autres centres, leur contenu et leurs paiements';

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
            $this->info('Simulation : rien n’a été supprimé. Ajoutez --confirm pour exécuter.');

            return self::SUCCESS;
        }

        $otherIds = $others->modelKeys();
        $privateFiles = Sujet::query()->whereIn('company_id', $otherIds)->pluck('file_path');
        $publicFiles = $others->pluck('logo_path')
            ->concat(Matiere::query()->whereIn('company_id', $otherIds)->pluck('icon_path'))
            ->concat(Announcement::query()->whereIn('company_id', $otherIds)->pluck('image_path'));

        // Sujets, annonces, inscriptions et paiements suivent leur centre (cascade).
        DB::transaction(function () use ($others): void {
            foreach ($others as $company) {
                Matiere::query()->where('company_id', $company->id)->delete();
                Concours::query()->where('company_id', $company->id)->delete();
                $company->delete();
            }
        });

        $privateFiles->filter()->each(fn (string $path) => $storage->deletePrivate($path));
        $publicFiles->filter()->each(fn (string $path) => $storage->deletePublic($path));
        $this->info('Nettoyage terminé.');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $otherIds
     */
    private function refusal(Company $kept, array $otherIds): ?string
    {
        return match (true) {
            Company::query()->whereKey($otherIds)->whereNotNull('preparation_concours_id')->exists() => 'Refusé : la préparation est active dans un centre à supprimer.',
            ! $this->option('avec-sujets') && Sujet::query()->whereIn('company_id', $otherIds)->exists() => 'Refusé : un centre à supprimer contient des sujets. Ajoutez --avec-sujets pour les supprimer aussi.',
            Concours::query()->where('company_id', $kept->id)->doesntExist() => 'Refusé : le centre à garder n’a aucun concours.',
            default => null,
        };
    }
}
