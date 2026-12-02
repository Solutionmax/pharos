<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * From 1.3 the credit is hidden by default with a Brand pack. Until now every save of
     * the Branding screen stored '0' whenever the box was not ticked, so a stored '0' says
     * nothing about a choice: drop it once and the new default applies. Unticking the box
     * again stores a fresh '0', which this never touches again.
     */
    public function up(): void
    {
        $pages = DB::table('status_page_settings')->where('key', 'brand.credit_hidden')->where('value', '0')->pluck('status_page_id');
        DB::table('status_page_settings')->where('key', 'brand.credit_hidden')->where('value', '0')->delete();
        foreach ($pages as $pageId) {
            Cache::memo()->forget("status_page.$pageId.setting.brand.credit_hidden");
        }
    }

    public function down(): void
    {
        // Nothing to restore: the rows held no choice.
    }
};
