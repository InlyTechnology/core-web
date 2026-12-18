<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The table Statamic's eloquent users keep passkeys in, which the `users` migration a Cloud site writes by hand lacks:
 * without it, adding a passkey answers 500. Loaded while `features.cloud` is on, it creates the table only where users
 * are eloquent and the table is missing (a site that ran `php please auth:migration` has it), and never drops it,
 * since it cannot tell its own table from the site's.
 */
return new class extends Migration
{
    public function up(): void
    {
        $repository = config('statamic.users.repository');

        if (config("statamic.users.repositories.{$repository}.driver") !== 'eloquent') {
            return;
        }

        $schema = Schema::connection(config('statamic.users.database'));
        $table = config('statamic.users.tables.webauthn', 'webauthn');

        if ($schema->hasTable($table)) {
            return;
        }

        // Statamic's own columns (its auth:migration stub), user_id a string as there: a Statamic user id is a uuid.
        $schema->create($table, function (Blueprint $blueprint): void {
            $blueprint->string('id')->primary();
            $blueprint->string('user_id')->index();
            $blueprint->string('name');
            $blueprint->json('credential')->nullable();
            $blueprint->dateTime('last_login')->nullable();
            $blueprint->timestamps();
        });
    }

    public function down(): void
    {
        //
    }
};
