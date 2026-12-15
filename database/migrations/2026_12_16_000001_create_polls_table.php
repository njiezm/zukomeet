<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sondage rapide posé pendant la réunion par l'organisateur (ou un co-organisateur) : une question,
        // 2 à 5 réponses, un vote par participant. Effacé à la fin de la réunion.
        Schema::create('polls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained()->cascadeOnDelete();
            $table->foreignId('participant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('author', 80);
            $table->string('question', 200);
            $table->json('options');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['room_id', 'id']);
        });

        Schema::create('poll_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('poll_id')->constrained()->cascadeOnDelete();
            $table->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('choice');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['poll_id', 'participant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('poll_votes');
        Schema::dropIfExists('polls');
    }
};
