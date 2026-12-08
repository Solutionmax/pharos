<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A subscriber is an email address or, from 1.5, a webhook: an https address
 * of the subscriber's own system. Existing rows are email subscribers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscribers', function (Blueprint $table) {
            $table->string('channel', 16)->default('email');
            // Encrypted: an address can carry its own token.
            $table->text('webhook_url')->nullable();
            // A keyed hash of the address, to find it again without decrypting every row.
            $table->string('webhook_key', 64)->nullable();
            // Encrypted. Signs every call; handed over once, in the test call.
            $table->text('webhook_secret')->nullable();
            // Failed calls in a row: test calls while pending, deliveries once confirmed.
            $table->unsignedSmallInteger('webhook_failures')->default(0);
            $table->string('webhook_error', 255)->nullable();
            // When the next test call is due; empty when none is owed.
            $table->timestamp('confirm_due_at')->nullable();
            // Set after too many failed deliveries in a row; an admin resumes it.
            $table->timestamp('paused_at')->nullable();
            $table->unique(['status_page_id', 'webhook_key']);
        });

        Schema::table('subscribers', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Rows without an address do not fit the old table.
        DB::table('subscribers')->whereNull('email')->delete();

        Schema::table('subscribers', function (Blueprint $table) {
            $table->string('email')->nullable(false)->change();
        });

        Schema::table('subscribers', function (Blueprint $table) {
            $table->dropUnique(['status_page_id', 'webhook_key']);
            $table->dropColumn(['channel', 'webhook_url', 'webhook_key', 'webhook_secret', 'webhook_failures', 'webhook_error', 'confirm_due_at', 'paused_at']);
        });
    }
};
