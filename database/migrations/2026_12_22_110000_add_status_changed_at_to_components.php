<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Since when a component has the status it has. Null, not a guess, until the next change of one that was there already. */
    public function up(): void
    {
        Schema::table('components', function (Blueprint $table) {
            $table->dateTime('status_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('components', function (Blueprint $table) {
            $table->dropColumn('status_changed_at');
        });
    }
};
