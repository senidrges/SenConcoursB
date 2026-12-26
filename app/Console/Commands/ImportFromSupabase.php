<?php

namespace App\Console\Commands;

use App\Services\MediaStorage;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Importe les données de l'ancienne base Supabase dans la base Laravel.
 *
 * - Les identifiants (UUID) sont conservés : les liens entre tables restent valides.
 * - Les mots de passe sont repris tels quels (bcrypt), les utilisateurs
 *   se connectent avec leur mot de passe habituel.
 * - Les fichiers des buckets Supabase Storage sont téléchargés vers les
 *   disques Laravel (public pour les images, privé pour les sujets).
 * - Idempotent : chaque ligne est insérée ou mise à jour selon son id.
 */
class ImportFromSupabase extends Command
{
    protected $signature = 'supabase:import
        {--only= : Tables à importer, séparées par des virgules (par défaut : toutes)}
        {--skip-files : Ne pas télécharger les fichiers du Storage}
        {--dry-run : Compter les lignes sans rien écrire}';

    protected $description = 'Importe les utilisateurs, le catalogue, les paiements et les fichiers depuis Supabase';

    /**
     * Tables dans l'ordre d'import, et colonnes « URL Supabase » à convertir
     * en chemin de fichier local : [colonne source, colonne cible, dossier, disque].
     *
     * @var array<string, list<array{0: string, 1: string, 2: string, 3: string}>>
     */
    private const TABLES = [
        'companies' => [['logo_url', 'logo_path', 'company-logos', MediaStorage::PUBLIC_DISK]],
        'users' => [['avatar_url', 'avatar_path', 'user-avatars', MediaStorage::PUBLIC_DISK]],
        'types_concours' => [],
        'ministeres' => [],
        'niveaux' => [],
        'concours' => [],
        'matieres' => [['icon_url', 'icon_path', 'matiere-icons', MediaStorage::PUBLIC_DISK]],
        'sujets' => [['file_url', 'file_path', 'sujets', MediaStorage::PRIVATE_DISK]],
        'formations' => [],
        'formation_concours' => [],
        'candidate_inscriptions' => [],
        'company_mobile_money' => [],
        'paiements' => [],
        'announcements' => [['image_url', 'image_path', 'announcement-images', MediaStorage::PUBLIC_DISK]],
        'announcement_likes' => [],
        'announcement_comments' => [],
        'comment_likes' => [],
        'push_tokens' => [],
        'notifications' => [],
    ];

    private Connection $source;

    public function handle(): int
    {
        $connection = config('database.connections.supabase');

        if ($connection['driver'] === 'pgsql' && empty($connection['url'])) {
            $this->error('SUPABASE_DB_URL est vide dans le fichier .env.');

            return self::FAILURE;
        }

        $this->source = DB::connection('supabase');

        $tables = $this->selectedTables();
        if ($tables === null) {
            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->table(['Table', 'Lignes Supabase'], collect($tables)->map(fn (string $table) => [
                $table,
                $this->source->table($table)->count(),
            ]));

            return self::SUCCESS;
        }

        Schema::disableForeignKeyConstraints();

        try {
            foreach ($tables as $table) {
                $this->importTable($table);
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        $this->newLine();
        $this->info('Import terminé.');

        return self::SUCCESS;
    }

    /**
     * @return list<string>|null
     */
    private function selectedTables(): ?array
    {
        $all = array_keys(self::TABLES);

        if (! $this->option('only')) {
            return $all;
        }

        $requested = array_map('trim', explode(',', $this->option('only')));
        $unknown = array_diff($requested, $all);

        if ($unknown !== []) {
            $this->error('Tables inconnues : '.implode(', ', $unknown));

            return null;
        }

        return array_values(array_intersect($all, $requested));
    }

    private function importTable(string $table): void
    {
        if (! $this->source->getSchemaBuilder()->hasTable($table)) {
            $this->line("   {$table} : absente de Supabase, ignorée");

            return;
        }

        $targetColumns = collect(Schema::getColumns($table))->keyBy('name');
        $rows = $table === 'users' ? $this->sourceUsers() : $this->source->table($table)->get();

        $imported = 0;
        $failures = [];
        $bar = $this->output->createProgressBar($rows->count());
        $bar->setFormat(" {$table} : %current%/%max% [%bar%]");

        foreach ($rows as $row) {
            $source = (array) $row;

            try {
                $record = $this->mapRow($table, $source, $targetColumns->all());

                isset($record['id'])
                    ? DB::table($table)->upsert([$record], ['id'])
                    : DB::table($table)->insertOrIgnore([$record]);

                $imported++;
            } catch (Throwable $exception) {
                $failures[] = sprintf('%s : %s', $source['id'] ?? '?', Str::limit($exception->getMessage(), 160));
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->line("   → {$imported} ligne(s) importée(s)".($failures ? ', '.count($failures).' en erreur' : ''));

        foreach (array_slice($failures, 0, 10) as $failure) {
            $this->warn("     {$failure}");
        }
    }

    /**
     * Profils publics joints aux comptes d'authentification Supabase
     * (mot de passe bcrypt, date de confirmation de l'email).
     *
     * @return Collection<int, object>
     */
    private function sourceUsers(): Collection
    {
        return $this->source->table('users as u')
            ->leftJoin('auth.users as a', 'a.id', '=', 'u.id')
            ->select('u.*', 'a.encrypted_password as password', 'a.email_confirmed_at as email_verified_at')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, array<string, mixed>>  $targetColumns
     * @return array<string, mixed>
     */
    private function mapRow(string $table, array $source, array $targetColumns): array
    {
        foreach (self::TABLES[$table] as [$urlColumn, $pathColumn, $folder, $disk]) {
            $source[$pathColumn] = $this->importFile($source[$urlColumn] ?? null, $folder, $disk);
        }

        if ($table === 'users') {
            $source = $this->prepareUser($source);
        }

        // text[] Postgres (« {manual_momo,sebpay} ») vers JSON.
        if (is_string($providers = $source['enabled_payment_providers'] ?? null) && str_starts_with($providers, '{')) {
            $source['enabled_payment_providers'] = json_encode(array_values(array_filter(explode(',', trim($providers, '{}')))));
        }

        $record = [];

        foreach ($targetColumns as $name => $column) {
            if (! array_key_exists($name, $source)) {
                continue;
            }

            $value = $this->convertValue($name, $source[$name]);

            // Valeur absente sur une colonne obligatoire : on laisse le défaut de la base.
            if ($value === null && ! $column['nullable']) {
                continue;
            }

            $record[$name] = $value;
        }

        return $record;
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>
     */
    private function prepareUser(array $source): array
    {
        $source['email'] = mb_strtolower(trim((string) $source['email']));
        $source['full_name'] ??= '';
        $source['phone'] ??= '';

        // Supabase (GoTrue) produit des hash bcrypt « $2a$ », identiques à « $2y$ » pour PHP.
        $password = $source['password'] ?? null;
        $source['password'] = is_string($password) && str_starts_with($password, '$2a$')
            ? '$2y$'.substr($password, 4)
            : ($password ?: bcrypt(Str::password(32)));

        return $source;
    }

    private function convertValue(string $column, mixed $value): mixed
    {
        if ($value !== null && str_ends_with($column, '_at')) {
            return Carbon::parse($value)->utc()->format('Y-m-d H:i:s');
        }

        return $value;
    }

    /**
     * Télécharge un fichier public du Storage Supabase et renvoie son chemin
     * local (même arborescence que dans le bucket, sous le dossier donné).
     */
    private function importFile(?string $url, string $folder, string $disk): ?string
    {
        if (! $url || ! preg_match('#/storage/v1/object/public/[^/]+/(.+)$#', $url, $matches)) {
            return null;
        }

        $path = $folder.'/'.rawurldecode(strtok($matches[1], '?'));

        if ($this->option('skip-files') || Storage::disk($disk)->exists($path)) {
            return $path;
        }

        try {
            $response = Http::timeout(60)->retry(2, 1000)->get($url)->throw();

            // Un objet absent du bucket peut renvoyer un message texte au lieu du fichier.
            if (str_starts_with((string) $response->header('Content-Type'), 'text/')) {
                throw new \RuntimeException('le Storage Supabase a renvoyé « '.Str::limit($response->body(), 60).' »');
            }

            Storage::disk($disk)->put($path, $response->body());

            return $path;
        } catch (Throwable $exception) {
            $this->warn("   Fichier non récupéré ({$url}) : ".Str::limit($exception->getMessage(), 100));

            return null;
        }
    }
}
