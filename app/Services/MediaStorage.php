<?php

namespace App\Services;

use App\Models\Sujet;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Stockage des fichiers téléversés.
 *
 * Les images (logos, avatars, icônes, annonces) sont publiques. Les fichiers
 * des sujets sont privés et servis uniquement via une URL signée temporaire.
 */
class MediaStorage
{
    public const PUBLIC_DISK = 'public';

    public const PRIVATE_DISK = 'local';

    public function storePublic(UploadedFile $file, string $folder): string
    {
        return $file->store($folder, self::PUBLIC_DISK);
    }

    /**
     * Remplace un fichier public : supprime l'ancien puis enregistre le nouveau.
     */
    public function replacePublic(?string $oldPath, UploadedFile $file, string $folder): string
    {
        $this->deletePublic($oldPath);

        return $this->storePublic($file, $folder);
    }

    public function deletePublic(?string $path): void
    {
        if ($path !== null) {
            Storage::disk(self::PUBLIC_DISK)->delete($path);
        }
    }

    public function publicUrl(?string $path): ?string
    {
        return $path === null ? null : Storage::disk(self::PUBLIC_DISK)->url($path);
    }

    public function storePrivate(UploadedFile $file, string $folder): string
    {
        return $file->store($folder, self::PRIVATE_DISK);
    }

    public function deletePrivate(?string $path): void
    {
        if ($path !== null) {
            Storage::disk(self::PRIVATE_DISK)->delete($path);
        }
    }

    /**
     * URL signée et temporaire vers le fichier d'un sujet.
     */
    public function sujetFileUrl(Sujet $sujet): ?string
    {
        if ($sujet->file_path === null) {
            return null;
        }

        return URL::temporarySignedRoute(
            'sujets.file',
            now()->addMinutes(config('concours.sujet_file_url_ttl_minutes')),
            ['sujet' => $sujet->id],
        );
    }
}
