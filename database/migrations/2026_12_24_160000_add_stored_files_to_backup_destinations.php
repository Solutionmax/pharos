<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Name and size of every backup at a destination, for the history. The names hold the dates stored_dates had. */
    public function up(): void
    {
        Schema::table('backup_destinations', function (Blueprint $table) {
            $table->json('stored_files')->nullable();
            $table->dropColumn('stored_dates');
        });
    }

    public function down(): void
    {
        Schema::table('backup_destinations', function (Blueprint $table) {
            $table->json('stored_dates')->nullable();
            $table->dropColumn('stored_files');
        });
    }
};
