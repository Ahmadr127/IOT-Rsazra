<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// "Nama perangkat" is unique, compared trimmed and case-insensitive. The form
// checks it; this index is the backstop. If two devices already share a name,
// the index is skipped (and the names are listed) so the deploy still runs:
// rename one of them via Ubah and run `php artisan migrate` again after
// rolling this migration back.
return new class extends Migration
{
    private const INDEX = 'devices_name_lower_unique';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        $duplicates = DB::table('devices')
            ->selectRaw('lower(btrim(name)) as name_key, string_agg(identifier, \', \') as identifiers')
            ->groupByRaw('lower(btrim(name))')
            ->havingRaw('count(*) > 1')
            ->get();
        if ($duplicates->isNotEmpty()) {
            $list = $duplicates->map(fn ($d) => "\"{$d->name_key}\" ({$d->identifiers})")->implode('; ');
            fwrite(STDERR, "Indeks nama unik dilewati: nama perangkat ganda {$list}. Ganti salah satu nama lewat Ubah.\n");

            return;
        }
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS '.self::INDEX.' ON devices (lower(btrim(name)))');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS '.self::INDEX);
        }
    }
};
