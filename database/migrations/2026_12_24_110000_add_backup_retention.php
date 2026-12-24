<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** How long backups stay at a destination. Null keeps everything, so an update never starts removing by itself. */
    public function up(): void
    {
        Schema::table('backup_destinations', function (Blueprint $table) {
            $table->unsignedSmallInteger('keep_days')->nullable();
            // From here on a backup only goes when it is on record as ours; before it, only when somebody said so.
            $table->dateTime('keep_since')->nullable();
            $table->boolean('keep_older')->default(false);
            // When the backups there were made, for "9 of these 19 are older".
            $table->json('stored_dates')->nullable();
        });
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->string('file', 80)->nullable();
            $table->dateTime('removed_at')->nullable();
            $table->unsignedInteger('removed')->default(0);
            $table->unsignedInteger('not_removed')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->dropColumn(['file', 'removed_at', 'removed', 'not_removed']);
        });
        Schema::table('backup_destinations', function (Blueprint $table) {
            $table->dropColumn(['keep_days', 'keep_since', 'keep_older', 'stored_dates']);
        });
    }
};
