<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fichiers envoyés pendant une réunion (contenu sur le disque « meet-files », jamais dans public).
        // Effacés à la fin de la réunion, et au plus tard après 24 h (zukomeet:fichiers).
        Schema::create('room_files', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('room_id')->constrained()->cascadeOnDelete();
            $table->foreignId('participant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('uploader', 80);
            $table->string('name', 160);
            $table->string('path', 120);
            $table->unsignedBigInteger('size');
            $table->string('mime', 120);
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['room_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_files');
    }
};
