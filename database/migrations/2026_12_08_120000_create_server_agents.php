<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The server agent: one row per server component with its key and limits, one row per
 * report for the chart, and the containers the agent last saw on that server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_agents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('component_id')->unique()->constrained()->cascadeOnDelete();
            // sha256 of the key to find it, and the key encrypted with APP_KEY to show the install line again.
            $t->string('key_hash', 64)->unique();
            $t->text('key_encrypted');
            // Limits in percent (temperature in °C); empty means only show the number.
            $t->unsignedTinyInteger('cpu_degraded')->nullable()->default(85);
            $t->unsignedTinyInteger('cpu_outage')->nullable()->default(98);
            $t->unsignedTinyInteger('ram_degraded')->nullable()->default(90);
            $t->unsignedTinyInteger('ram_outage')->nullable()->default(97);
            $t->unsignedTinyInteger('disk_degraded')->nullable()->default(90);
            $t->unsignedTinyInteger('disk_outage')->nullable()->default(98);
            $t->unsignedSmallInteger('temp_degraded')->nullable()->default(80);
            $t->unsignedSmallInteger('temp_outage')->nullable()->default(90);
            $t->unsignedSmallInteger('too_high_minutes')->default(5);
            $t->boolean('too_high_incident')->default(true);
            $t->unsignedSmallInteger('silent_minutes')->default(3);
            $t->boolean('show_numbers')->default(false);
            // Null: the fullest disk counts.
            $t->string('disk_mount')->nullable();
            $t->foreignId('container_group_id')->nullable()->constrained('component_groups')->nullOnDelete();
            $t->unsignedSmallInteger('restart_limit')->default(3);
            $t->unsignedTinyInteger('stopped_status')->default(4);
            $t->timestamp('reported_at')->nullable();
            $t->json('last')->nullable();
            $t->json('above_since')->nullable();
            $t->timestamps();
        });

        // One row per report, not one per measure: tenths of a percent and of a degree.
        Schema::create('server_samples', function (Blueprint $t) {
            $t->id();
            $t->foreignId('component_id')->constrained()->cascadeOnDelete();
            $t->timestamp('reported_at');
            $t->unsignedSmallInteger('cpu')->nullable();
            $t->unsignedSmallInteger('ram')->nullable();
            $t->unsignedSmallInteger('disk')->nullable();
            $t->smallInteger('temp')->nullable();
            $t->index(['component_id', 'reported_at']);
        });

        Schema::create('server_containers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('server_agent_id')->constrained()->cascadeOnDelete();
            // The component this container became when someone ticked it; never set by a report.
            $t->foreignId('component_id')->nullable()->unique()->constrained()->nullOnDelete();
            $t->string('name', 128);
            $t->string('image');
            $t->string('state', 16);
            // When the agent first saw the container in this state.
            $t->timestamp('state_since')->nullable();
            $t->string('health', 16);
            $t->unsignedInteger('restarts')->default(0);
            // Unix times of the restarts seen in the last day, for "restarts per hour".
            $t->json('restart_marks')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->unsignedInteger('cpu')->nullable();
            $t->unsignedBigInteger('mem_kib')->nullable();
            $t->unsignedBigInteger('mem_limit_kib')->nullable();
            $t->timestamp('seen_at');
            $t->timestamps();
            $t->unique(['server_agent_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_containers');
        Schema::dropIfExists('server_samples');
        Schema::dropIfExists('server_agents');
    }
};
