<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the Pharos at this location says it can do. Empty: a release from before 1.6, which says nothing.
        Schema::table('probe_locations', fn (Blueprint $t) => $t->string('features', 100)->nullable());
    }

    public function down(): void
    {
        Schema::table('probe_locations', fn (Blueprint $t) => $t->dropColumn('features'));
    }
};
