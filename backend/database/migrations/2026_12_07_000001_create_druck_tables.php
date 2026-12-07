<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etikettendruck: Druckliste pro Benutzer, Aufträge mit gerenderten Etiketten
 * und der Druck-Agent auf dem Windows-PC (siehe CLAUDE.md «Etikettendruck»).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_agents', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedTinyInteger('bandbreite')->nullable(); // gemeldetes Band in mm
            $table->string('druckerstatus', 255)->nullable();
            $table->string('version', 32)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
        });

        Schema::create('print_list_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('art', 8); // item | box | room
            $table->unsignedBigInteger('ziel_id');
            $table->string('override_text', 120)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'art', 'ziel_id']);
        });

        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('status', 16)->default('pending'); // pending | printing | done | failed
            $table->string('quelle', 8); // web | mcp
            $table->unsignedTinyInteger('bandbreite');
            $table->string('vorlage', 16);
            $table->string('schnitt', 8)->default('kette'); // kette | einzeln
            $table->text('fehler')->nullable();
            $table->unsignedTinyInteger('versuche')->default(0);
            $table->foreignId('print_agent_id')->nullable()->constrained('print_agents')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('print_job_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('print_job_id')->constrained('print_jobs')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('art', 8)->nullable(); // null bei Teststreifen
            $table->unsignedBigInteger('ziel_id')->nullable();
            $table->string('kennung', 16);
            $table->string('override_text', 120)->nullable();
            $table->unsignedSmallInteger('breite_px');
            $table->unsignedSmallInteger('hoehe_px');
            $table->longText('png_base64'); // base64, damit SQLite/PDO nichts am Binärwert verändert
            $table->timestamps();

            $table->index(['print_job_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_job_items');
        Schema::dropIfExists('print_jobs');
        Schema::dropIfExists('print_list_items');
        Schema::dropIfExists('print_agents');
    }
};
