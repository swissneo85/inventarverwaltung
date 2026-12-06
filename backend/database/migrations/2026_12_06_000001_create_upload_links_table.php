<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Upload-Links: Claude erzeugt einen Link, über den Peter am Handy Fotos und
 * Dokumente zu einem Gegenstand hochlädt (MCP-Plan Abschnitt 3.1). Nur neue Tabelle.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('upload_links', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique(); // SHA-256, das Token selbst wird nicht gespeichert
            $table->foreignId('item_id')->constrained('items')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('expires_at')->index();
            $table->unsignedSmallInteger('max_files')->default(10);
            $table->unsignedSmallInteger('files_uploaded')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upload_links');
    }
};
