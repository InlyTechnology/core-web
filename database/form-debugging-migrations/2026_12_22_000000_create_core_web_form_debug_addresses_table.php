<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Inly\CoreWeb\Mail\FormDebugging;

/** The addresses Utilities > Form debugging lists, run by the site's own `migrate`, the deploy's included. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable(FormDebugging::TABLE)) {
            return;
        }

        Schema::create(FormDebugging::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->string('address')->unique();
            $table->string('added_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(FormDebugging::TABLE);
    }
};
