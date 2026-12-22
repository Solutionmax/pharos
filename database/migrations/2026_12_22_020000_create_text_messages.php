<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Text messages: who gets them, what is waiting to go out, and how many went
 * this month. Tables of their own, so nothing about email and webhook
 * subscribers (their counts, exports and API) changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('text_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('status_page_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->timestamps();
            $table->unique(['status_page_id', 'name']);
        });

        Schema::create('text_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('status_page_id')->constrained()->restrictOnDelete();
            // Empty for someone who signed up on the status page.
            $table->foreignId('text_group_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name', 80)->nullable();
            // Encrypted. Found again by a keyed hash, recognised by its last four digits.
            $table->text('phone');
            $table->string('phone_key', 64);
            $table->string('last4', 4);
            $table->boolean('enabled')->default(true);
            $table->boolean('all_services')->default(true);
            // Texts about one whole service, components added to it later included.
            $table->foreignId('component_group_id')->nullable()->constrained()->nullOnDelete();
            // Twilio refused because they answered STOP.
            $table->timestamp('stopped_at')->nullable();
            $table->timestamps();
            $table->unique(['status_page_id', 'phone_key']);
        });

        Schema::create('component_text_recipient', function (Blueprint $table) {
            $table->foreignId('text_recipient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('component_id')->constrained()->cascadeOnDelete();
            $table->primary(['text_recipient_id', 'component_id']);
        });

        Schema::create('text_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('status_page_id')->constrained()->restrictOnDelete();
            $table->foreignId('text_recipient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('incident_id')->nullable()->constrained()->cascadeOnDelete();
            // reported, resolved or welcome.
            $table->string('kind', 16);
            // Set before the call to Twilio: a claimed text is never sent by another run.
            $table->timestamp('started_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('error', 255)->nullable();
            $table->timestamps();
            // Once per person per moment of an incident.
            $table->unique(['text_recipient_id', 'incident_id', 'kind']);
            $table->index(['started_at', 'status_page_id']);
        });

        Schema::create('text_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('status_page_id')->constrained()->restrictOnDelete();
            // A calendar month in UTC, as 2026-12.
            $table->string('month', 7);
            $table->unsignedInteger('used')->default(0);
            // When the limit first left someone out, when nothing was left for anyone, and when the administrators were told.
            $table->timestamp('reached_at')->nullable();
            $table->timestamp('full_at')->nullable();
            $table->timestamp('mailed_at')->nullable();
            $table->unique(['status_page_id', 'month']);
        });
    }

    public function down(): void
    {
        foreach (['text_usage', 'text_notifications', 'component_text_recipient', 'text_recipients', 'text_groups'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
