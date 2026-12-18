<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Inly\CoreWeb\StaffSignIn\StaffAccounts;

/**
 * The columns staff sign-in stores on an account, which Statamic's eloquent users write as columns. Loaded while
 * `features.staff_sign_in` is on, it adds to the table of the CP guard's user model, whenever that table exists, only
 * the columns it lacks: on a site whose users are files the two columns sit unused.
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
                $blueprint->string(StaffAccounts::MARKER)->nullable();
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
