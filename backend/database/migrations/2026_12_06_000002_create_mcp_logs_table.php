<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MCP-Protokoll: jeder Werkzeugaufruf über Claude und jeder Upload über einen Upload-Link.
 * Einträge älter als 180 Tage löscht der Scheduler (mcp-logs:prune).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('username')->nullable();
            $table->string('werkzeug', 64)->index();
            $table->boolean('aendernd')->default(false);
            $table->string('status', 16); // ok | abgelehnt | fehler
            $table->string('objekte', 500)->nullable(); // «I57 B3»
            $table->string('zusammenfassung', 500)->nullable();
            $table->text('eingaben')->nullable(); // JSON, gekürzt
            $table->string('client', 100)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->index();

            $table->index(['user_id', 'created_at']);
            $table->index(['aendernd', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_logs');
    }
};
