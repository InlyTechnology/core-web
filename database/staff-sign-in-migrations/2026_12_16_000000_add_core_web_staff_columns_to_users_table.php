<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Inly\CoreWeb\StaffSignIn\StaffAccounts;

/**
 * The columns staff sign-in stores on an account, for users kept in the database (Statamic's eloquent users write each
 * data key as a column). Loaded while `features.staff_sign_in` is on; it adds only the columns the CP's users table
 * lacks, and nothing where there is no such table yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        $model = StaffAccounts::userModel();

        if ($model === null || ! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
            return;
        }

        $schema = $model->getConnection()->getSchemaBuilder();
        $table = $model->getTable();
        $missing = fn (string $column): bool => ! $schema->hasColumn($table, $column);

        $schema->table($table, function (Blueprint $blueprint) use ($missing): void {
            if ($missing(StaffAccounts::MARKER)) {
                $blueprint->string(StaffAccounts::MARKER)->nullable()->index();
            }

            if ($missing(StaffAccounts::SIGNED_IN_AT)) {
                $blueprint->bigInteger(StaffAccounts::SIGNED_IN_AT)->nullable();
            }
        });
    }

    public function down(): void
    {
        $model = StaffAccounts::userModel();

        if ($model === null || ! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
            return;
        }

        $schema = $model->getConnection()->getSchemaBuilder();
        $table = $model->getTable();

        foreach ([StaffAccounts::MARKER, StaffAccounts::SIGNED_IN_AT] as $column) {
            if ($schema->hasColumn($table, $column)) {
                $schema->table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($column));
            }
        }
    }
};
