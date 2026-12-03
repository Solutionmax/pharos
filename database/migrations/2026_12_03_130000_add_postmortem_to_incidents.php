<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('incidents', function (Blueprint $t) {
            // Three parts, each optional: an empty one is left out where it is shown.
            $t->text('postmortem_happened')->nullable();
            $t->text('postmortem_cause')->nullable();
            $t->text('postmortem_changes')->nullable();
            // Empty means a draft: only the admin sees it.
            $t->timestamp('postmortem_published_at')->nullable();
            // Set when the mail to subscribers was queued, so it goes out once.
            $t->timestamp('postmortem_mailed_at')->nullable();
        });

        // One row per subscriber per incident: the outbox pharos:notify works through.
        Schema::create('postmortem_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('status_page_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscriber_id')->constrained()->cascadeOnDelete();
            $table->foreignId('incident_id')->constrained()->cascadeOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamps();
            $table->unique(['subscriber_id', 'incident_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('postmortem_notifications');
        Schema::table('incidents', function (Blueprint $t) {
            $t->dropColumn(['postmortem_happened', 'postmortem_cause', 'postmortem_changes', 'postmortem_published_at', 'postmortem_mailed_at']);
        });
    }
};
