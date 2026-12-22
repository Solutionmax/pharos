<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['request_method', 'request_headers', 'request_body', 'request_content_type', 'accepted_codes'];

    public function up(): void
    {
        Schema::table('checks', function (Blueprint $t) {
            // All empty is a plain GET that counts any 2xx as up, which is what every check did before.
            $t->string('request_method', 8)->nullable();
            // Encrypted with APP_KEY, which makes a value of 4 KB about 7 KB: ten of them do not fit in a TEXT.
            $t->mediumText('request_headers')->nullable();
            $t->mediumText('request_body')->nullable();
            $t->string('request_content_type', 60)->nullable();
            $t->string('accepted_codes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('checks', fn (Blueprint $t) => $t->dropColumn(self::COLUMNS));
    }
};
