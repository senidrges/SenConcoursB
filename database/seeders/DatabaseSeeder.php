<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Crée le compte super admin de la plateforme à partir de l'environnement
     * (SUPER_ADMIN_EMAIL, SUPER_ADMIN_PASSWORD, SUPER_ADMIN_NAME).
     */
    public function run(): void
    {
        $email = env('SUPER_ADMIN_EMAIL');
        $password = env('SUPER_ADMIN_PASSWORD');

        if (! $email || ! $password) {
            $this->command?->warn('SUPER_ADMIN_EMAIL / SUPER_ADMIN_PASSWORD absents : aucun super admin créé.');

            return;
        }

        User::updateOrCreate(['email' => mb_strtolower($email)], [
            'full_name' => env('SUPER_ADMIN_NAME', 'Super Admin'),
            'phone' => '',
            'password' => $password,
            'role' => UserRole::SuperAdmin,
            'is_active' => true,
        ]);
    }
}
