<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-station maintenance mode (toggle on each station list).
 * While maintenance is on, the ingest services drop that station's readings
 * instead of saving them, and the API reports "maintenance": true.
 */
return new class extends Migration
{
    private const TABLES = [
        ['aq', 'stations'],
        ['water_level', 'stations'],
        [null, 'seismic_stations'],
    ];

    public function up(): void
    {
        foreach (self::TABLES as [$conn, $table]) {
            if (! Schema::connection($conn)->hasColumn($table, 'maintenance')) {
                Schema::connection($conn)->table($table, fn (Blueprint $t) => $t->boolean('maintenance')->default(false));
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as [$conn, $table]) {
            if (Schema::connection($conn)->hasColumn($table, 'maintenance')) {
                Schema::connection($conn)->table($table, fn (Blueprint $t) => $t->dropColumn('maintenance'));
            }
        }
    }
};
