<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checks', function (Blueprint $t) {
            // Empty means no limit: an answer is an answer, however long it took.
            $t->unsignedInteger('slow_ms')->nullable();
            $t->unsignedTinyInteger('slow_runs')->default(3);
            // A ComponentStatus value: 2 degraded performance, 3 partial outage.
            $t->unsignedTinyInteger('slow_status')->default(2);
        });
    }

    public function down(): void
    {
        Schema::table('checks', function (Blueprint $t) {
            $t->dropColumn(['slow_ms', 'slow_runs', 'slow_status']);
        });
    }
};
