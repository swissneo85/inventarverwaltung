<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Herkunft eines Fotos: «eigenes» (selbst fotografiert/hochgeladen) oder
 * «produktbild» (über MCP foto-von-url-hinzufuegen aus dem Internet geladen).
 * Nur neue Spalten; bestehende Fotos gelten als «eigenes».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_images', function (Blueprint $table) {
            $table->string('herkunft', 20)->default('eigenes');
            $table->string('quelle', 200)->nullable();
            $table->text('quelle_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('item_images', function (Blueprint $table) {
            $table->dropColumn(['herkunft', 'quelle', 'quelle_url']);
        });
    }
};
