<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How many of the texts of a month were sign up codes, which have a ceiling of their own. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('text_usage', function (Blueprint $table) {
            $table->unsignedInteger('codes')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('text_usage', function (Blueprint $table) {
            $table->dropColumn('codes');
        });
    }
};
