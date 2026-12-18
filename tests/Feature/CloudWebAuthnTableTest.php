<?php

namespace Inly\CoreWeb\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Inly\CoreWeb\Tests\TestCase;
use Statamic\Auth\Eloquent\WebAuthnModel;

class CloudWebAuthnTableTest extends TestCase
{
    protected array $features = ['cloud'];

    private function migration(): object
    {
        return require __DIR__.'/../../database/cloud-users-migrations/2026_12_18_000000_create_core_web_webauthn_table.php';
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'testing',
            'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'statamic.users.database' => 'testing',
            'statamic.users.repository' => 'eloquent',
        ]);
    }

    public function test_the_feature_runs_its_migration_with_the_sites_own(): void
    {
        $this->assertContains(realpath(__DIR__.'/../../database/cloud-users-migrations'), array_map('realpath', app('migrator')->paths()));
    }

    public function test_without_the_feature_it_is_not_run(): void
    {
        $this->features = [];
        $this->refreshApplication();

        $this->assertNotContains(realpath(__DIR__.'/../../database/cloud-users-migrations'), array_map('realpath', app('migrator')->paths()));
    }

    public function test_it_creates_the_table_eloquent_users_keep_passkeys_in(): void
    {
        $this->migration()->up();

        $this->assertTrue(Schema::hasColumns('webauthn', ['id', 'user_id', 'name', 'credential', 'last_login', 'created_at', 'updated_at']));

        (new WebAuthnModel)->forceFill([
            'id' => 'credential-id',
            'user_id' => '0b6a4c9e-6d0e-4f61-9d8a-1d2f3c4b5a69',
            'name' => 'MacBook',
            'credential' => ['publicKey' => 'abc'],
        ])->save();

        $this->assertSame(['publicKey' => 'abc'], WebAuthnModel::query()->where('user_id', '0b6a4c9e-6d0e-4f61-9d8a-1d2f3c4b5a69')->first()->credential);
    }

    public function test_it_leaves_a_table_the_site_already_has(): void
    {
        Schema::create('webauthn', function (Blueprint $blueprint): void {
            $blueprint->string('id')->primary();
            $blueprint->string('site_column');
        });

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame(['id', 'site_column'], Schema::getColumnListing('webauthn'));
    }

    public function test_it_follows_the_configured_table_name(): void
    {
        config(['statamic.users.tables.webauthn' => 'passkeys']);

        $this->migration()->up();

        $this->assertTrue(Schema::hasTable('passkeys'));
        $this->assertFalse(Schema::hasTable('webauthn'));
    }

    public function test_users_kept_as_files_get_no_table(): void
    {
        config(['statamic.users.repository' => 'file']);

        $this->migration()->up();

        $this->assertFalse(Schema::hasTable('webauthn'));
    }
}
