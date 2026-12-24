<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One row per remote backup, from the moment it starts, so the screen can follow it and look back. */
    public function up(): void
    {
        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_destination_id')->constrained()->cascadeOnDelete();
            $table->boolean('nightly')->default(false);
            $table->boolean('encrypted')->default(false);
            $table->string('step', 16);
            $table->unsignedBigInteger('bytes_done')->default(0);
            $table->unsignedBigInteger('bytes_total')->nullable();
            $table->text('error')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();
            $table->index(['backup_destination_id', 'started_at']);
        });
        // What lies at the destination, older backups included. Null until the first count.
        Schema::table('backup_destinations', function (Blueprint $table) {
            $table->unsignedInteger('stored_count')->nullable();
            $table->unsignedBigInteger('stored_bytes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('backup_destinations', function (Blueprint $table) {
            $table->dropColumn(['stored_count', 'stored_bytes']);
        });
        Schema::dropIfExists('backup_runs');
    }
};
