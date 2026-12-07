<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kopplung des Druck-Agents: Jeder Agent hat ein eigenes Token (nur der SHA-256-Hash
 * wird gespeichert) und muss von einem Admin zugelassen werden. Mehrere PCs mit demselben
 * Namen sind möglich (Name nicht mehr eindeutig). bandbreite_eingestellt: in der Web-App
 * gesetztes Band, falls der Treiber das eingelegte Band nicht meldet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('print_agents', function (Blueprint $table) {
            $table->dropUnique(['name']);
        });

        Schema::table('print_agents', function (Blueprint $table) {
            $table->string('token_hash', 64)->nullable()->unique();
            $table->string('drucker')->nullable();
            $table->integer('bandbreite_eingestellt')->nullable();
            $table->timestamp('zugelassen_am')->nullable();
            $table->foreignId('zugelassen_von')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('abgelehnt_am')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('print_agents', function (Blueprint $table) {
            $table->dropForeign(['zugelassen_von']);
            $table->dropUnique(['token_hash']);
            $table->dropColumn(['token_hash', 'drucker', 'bandbreite_eingestellt', 'zugelassen_am', 'zugelassen_von', 'abgelehnt_am']);
        });

        // Name wieder eindeutig: doppelte Namen (nur durch Kopplung möglich) zuerst entfernen
        $doppelt = DB::table('print_agents')->select('name')->groupBy('name')->havingRaw('count(*) > 1')->pluck('name');
        foreach ($doppelt as $name) {
            $behalten = DB::table('print_agents')->where('name', $name)->max('id');
            DB::table('print_agents')->where('name', $name)->where('id', '<', $behalten)->delete();
        }

        Schema::table('print_agents', function (Blueprint $table) {
            $table->unique('name');
        });
    }
};
