<?php

namespace Inly\CoreWeb\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Support\Facades\Schema;
use Inly\CoreWeb\StaffSignIn\StaffAccounts;
use Inly\CoreWeb\Tests\TestCase;

class StaffSignInMigrationTest extends TestCase
{
    protected array $features = ['staff_sign_in'];

    private function migration(): object
    {
        return require __DIR__.'/../../database/staff-sign-in-migrations/2026_12_16_000000_add_core_web_staff_columns_to_users_table.php';
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'testing',
            'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'auth.providers.users.model' => AuthUser::class,
        ]);
    }

    public function test_the_feature_runs_its_migration_with_the_sites_own(): void
    {
        $this->assertContains(realpath(__DIR__.'/../../database/staff-sign-in-migrations'), array_map('realpath', app('migrator')->paths()));
    }

    public function test_it_adds_the_columns_the_users_table_lacks_and_leaves_one_it_has(): void
    {
        Schema::create('users', function (Blueprint $blueprint): void {
            $blueprint->uuid('id');
            $blueprint->string('email');
            $blueprint->string(StaffAccounts::MARKER)->nullable();
        });

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumns('users', [StaffAccounts::MARKER, StaffAccounts::SIGNED_IN_AT]));

        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('users', StaffAccounts::MARKER));
        $this->assertFalse(Schema::hasColumn('users', StaffAccounts::SIGNED_IN_AT));
    }

    public function test_it_does_nothing_without_a_users_table(): void
    {
        $this->migration()->up();

        $this->assertFalse(Schema::hasTable('users'));
    }

    public function test_without_the_feature_it_is_not_loaded(): void
    {
        $this->refreshApplicationWithout('staff_sign_in');

        $this->assertNotContains(realpath(__DIR__.'/../../database/staff-sign-in-migrations'), array_map('realpath', app('migrator')->paths()));
    }

    private function refreshApplicationWithout(string $feature): void
    {
        $this->features = array_values(array_diff($this->features, [$feature]));
        $this->refreshApplication();
    }
}
