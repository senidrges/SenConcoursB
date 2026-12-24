<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Sujet;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportFromSupabaseTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY_ID = '11111111-1111-4111-8111-111111111111';

    private const USER_ID = '22222222-2222-4222-8222-222222222222';

    private const STORAGE = 'https://demo.supabase.co/storage/v1/object/public';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.supabase' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('supabase');

        $source = DB::connection('supabase');
        $source->statement("ATTACH DATABASE ':memory:' AS auth");
        $schema = $source->getSchemaBuilder();

        $schema->create('companies', function (Blueprint $table): void {
            $table->uuid('id');
            $table->string('name');
            $table->string('email');
            $table->string('logo_url')->nullable();
            $table->string('responsible_name');
            $table->string('responsible_phone');
            $table->boolean('policy_accepted');
            $table->boolean('is_active');
            $table->string('created_at');
            $table->string('updated_at');
        });

        $schema->create('users', function (Blueprint $table): void {
            $table->uuid('id');
            $table->uuid('company_id')->nullable();
            $table->string('full_name')->nullable();
            $table->string('email');
            $table->string('phone')->nullable();
            $table->string('avatar_url')->nullable();
            $table->string('role');
            $table->string('pin_hash')->nullable();
            $table->boolean('biometric_enabled');
            $table->boolean('is_active');
            $table->string('created_at');
            $table->string('updated_at');
        });

        $source->statement('CREATE TABLE auth.users (id TEXT, encrypted_password TEXT, email_confirmed_at TEXT)');

        $source->table('companies')->insert([
            'id' => self::COMPANY_ID,
            'name' => 'Prépa Excellence',
            'email' => 'contact@prepa.sn',
            'logo_url' => self::STORAGE.'/company-logos/logo.png',
            'responsible_name' => 'Fatou Sall',
            'responsible_phone' => '771234567',
            'policy_accepted' => true,
            'is_active' => true,
            'created_at' => '2025-09-01 10:00:00.123456+00',
            'updated_at' => '2025-09-01 10:00:00.123456+00',
        ]);

        $source->table('users')->insert([
            'id' => self::USER_ID,
            'company_id' => self::COMPANY_ID,
            'full_name' => 'Fatou Sall',
            'email' => 'Fatou@Prepa.sn',
            'phone' => null,
            'avatar_url' => null,
            'role' => 'super_admin_entreprise',
            'pin_hash' => null,
            'biometric_enabled' => false,
            'is_active' => true,
            'created_at' => '2025-09-01 10:00:00+00',
            'updated_at' => '2025-09-01 10:00:00+00',
        ]);

        // Hash bcrypt au format GoTrue ($2a$) du mot de passe « ancien-mdp ».
        $source->table('auth.users')->insert([
            'id' => self::USER_ID,
            'encrypted_password' => '$2a$'.substr(password_hash('ancien-mdp', PASSWORD_BCRYPT), 4),
            'email_confirmed_at' => '2025-09-01 10:05:00+00',
        ]);
    }

    public function test_users_keep_their_id_and_can_login_with_their_current_password(): void
    {
        Storage::fake('public');
        Http::fake([self::STORAGE.'/*' => Http::response('png-bytes')]);

        $this->artisan('supabase:import')->assertSuccessful();

        $company = Company::findOrFail(self::COMPANY_ID);
        $this->assertSame('company-logos/logo.png', $company->logo_path);
        Storage::disk('public')->assertExists('company-logos/logo.png');

        $user = User::findOrFail(self::USER_ID);
        $this->assertSame('fatou@prepa.sn', $user->email);
        $this->assertSame('', $user->phone);
        $this->assertSame(self::COMPANY_ID, $user->company_id);

        $this->postJson('/api/v1/auth/login', ['email' => 'fatou@prepa.sn', 'password' => 'ancien-mdp'])
            ->assertOk()
            ->assertJsonPath('user.role', 'super_admin_entreprise');
    }

    public function test_import_can_be_run_twice_without_duplicates(): void
    {
        $this->artisan('supabase:import', ['--skip-files' => true])->assertSuccessful();
        $this->artisan('supabase:import', ['--skip-files' => true])->assertSuccessful();

        $this->assertSame(1, User::count());
        $this->assertSame(1, Company::count());
        $this->assertSame(0, Sujet::count());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('supabase:import', ['--dry-run' => true, '--only' => 'companies,users'])
            ->assertSuccessful();

        $this->assertSame(0, User::count());
    }
}
