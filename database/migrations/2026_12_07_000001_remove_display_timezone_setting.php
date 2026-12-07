<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Pages now show times in each viewer's browser timezone, so the timezone
// picker on the Settings page and its stored value are gone.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->where('key', 'display_timezone')->delete();
    }

    public function down(): void
    {
        // Nothing to restore: without the row the old code used its default (WIB).
    }
};
