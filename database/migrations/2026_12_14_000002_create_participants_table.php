<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained()->cascadeOnDelete();
            // Identifiant public (vu des autres navigateurs) et jeton secret, gardé haché.
            $table->uuid('public_id')->unique();
            $table->string('token_hash', 64);
            $table->string('name', 80);
            $table->string('role', 10)->default('guest');        // host | guest
            $table->string('status', 10)->default('admitted');   // waiting | admitted | refused | left
            $table->boolean('audio_only')->default(false);
            // Micro, caméra, partage d'écran, main levée : vus de tous, envoyés à chaque échange.
            $table->json('media')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamp('admitted_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->timestamps();
            $table->index(['room_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('participants');
    }
};
