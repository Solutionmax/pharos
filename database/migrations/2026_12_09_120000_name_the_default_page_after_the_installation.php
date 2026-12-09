<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The installer used to store the name it asks for as the brand only, so the
     * default page kept the placeholder the first migration gave it, and the feed,
     * the widget, incident pages and reports said "Status page". The default page
     * takes its brand name, but only while it still has the placeholder: a name
     * someone chose stays.
     */
    public function up(): void
    {
        $pageId = DB::table('settings')->where('key', 'status_page.default_id')->value('value');
        if (! $pageId) {
            return;
        }

        $brand = trim((string) DB::table('status_page_settings')
            ->where('status_page_id', $pageId)->where('key', 'brand.name')->value('value'));
        if ($brand === '') {
            return;
        }

        DB::table('status_pages')->where('id', $pageId)->where('name', 'Status page')
            ->update(['name' => mb_substr($brand, 0, 255), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Nothing to undo: the placeholder was never a name anyone chose.
    }
};
