<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('status_pages', function (Blueprint $t) {
            // Off for every page that exists: nothing closes until someone decides.
            $t->boolean('is_private')->default(false);
            // A hash, never the password itself.
            $t->string('private_password')->nullable();
            // How long a visitor who typed it stays in: 30d, 1d or session.
            $t->string('private_remember', 16)->default('30d');
            // The key for the feed, badges and the widget, encrypted with APP_KEY.
            $t->text('private_key')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('status_pages', function (Blueprint $t) {
            $t->dropColumn(['is_private', 'private_password', 'private_remember', 'private_key']);
        });
    }
};
