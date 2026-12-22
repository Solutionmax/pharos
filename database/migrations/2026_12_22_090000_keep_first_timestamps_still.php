<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An install that began on MariaDB before 10.10 got these two with "ON UPDATE
 * CURRENT_TIMESTAMP", so an incident seemed to begin at its last change. New
 * installs get them right from the first migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        Schema::table('incidents', fn (Blueprint $table) => $table->timestamp('occurred_at')->useCurrent()->change());
        Schema::table('check_results', fn (Blueprint $table) => $table->timestamp('checked_at')->useCurrent()->change());
    }

    public function down(): void {}
};
