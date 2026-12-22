<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('status_page_id')->constrained()->cascadeOnDelete();
            // What every new window of the series starts with.
            $table->string('title');
            $table->text('message')->nullable();
            $table->unsignedInteger('announce_minutes')->default(1440);
            // The rule. The first window is wall clock time in the zone of the series, not
            // UTC: 02:00 stays 02:00 when summer time starts or ends.
            $table->string('frequency', 10);
            $table->unsignedTinyInteger('every')->default(1);
            $table->string('month_day', 10)->nullable();
            $table->string('timezone', 64);
            $table->dateTime('first_start');
            $table->dateTime('first_end');
            $table->date('until')->nullable();
            $table->json('skipped')->nullable();
            // The day of the last window that was made. It only moves on, so a window that
            // is over, skipped or deleted is not made a second time.
            $table->date('planned_on')->nullable();
            $table->timestamps();
        });

        Schema::create('component_maintenance_series', function (Blueprint $table) {
            $table->foreignId('maintenance_series_id')->constrained('maintenance_series')->cascadeOnDelete();
            $table->foreignId('component_id')->constrained()->cascadeOnDelete();
            $table->primary(['maintenance_series_id', 'component_id']);
        });

        // No foreign key: SQLite would rebuild the table with every window in it to add one.
        Schema::table('maintenances', function (Blueprint $table) {
            $table->unsignedBigInteger('maintenance_series_id')->nullable()->index();
            $table->date('occurrence_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('maintenances', function (Blueprint $table) {
            $table->dropIndex(['maintenance_series_id']);
        });
        Schema::table('maintenances', function (Blueprint $table) {
            $table->dropColumn(['maintenance_series_id', 'occurrence_on']);
        });
        Schema::dropIfExists('component_maintenance_series');
        Schema::dropIfExists('maintenance_series');
    }
};
