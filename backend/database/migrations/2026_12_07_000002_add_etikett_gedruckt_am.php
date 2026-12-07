<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wann zuletzt ein Etikett gedruckt wurde (gesetzt, sobald der Agent den Auftrag
 * als erledigt meldet). Leer = «Ohne Etikett»-Filter.
 */
return new class extends Migration
{
    private const TABELLEN = ['items', 'boxes', 'rooms'];

    public function up(): void
    {
        foreach (self::TABELLEN as $tabelle) {
            Schema::table($tabelle, function (Blueprint $table) {
                $table->timestamp('etikett_gedruckt_am')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABELLEN as $tabelle) {
            Schema::table($tabelle, function (Blueprint $table) {
                $table->dropColumn('etikett_gedruckt_am');
            });
        }
    }
};
