<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The last Test of a destination, shown under its name: when, how long, and why it failed. */
    public function up(): void
    {
        Schema::table('backup_destinations', function (Blueprint $table) {
            $table->timestamp('tested_at')->nullable();
            $table->unsignedInteger('test_ms')->nullable();
            $table->text('test_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('backup_destinations', function (Blueprint $table) {
            $table->dropColumn(['tested_at', 'test_ms', 'test_error']);
        });
    }
};
