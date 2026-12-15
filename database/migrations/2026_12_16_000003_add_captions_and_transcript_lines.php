<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // « Sous-titres et compte rendu », activés par l'organisateur (désactivés par défaut, remis à zéro à la fin).
        Schema::table('rooms', function (Blueprint $table) {
            $table->boolean('captions_enabled')->default(false);
        });

        // Accord de chaque participant : null = pas encore répondu, false = refus (sa voix n'est jamais transcrite).
        Schema::table('participants', function (Blueprint $table) {
            $table->boolean('captions_consent')->nullable();
            $table->timestamp('captions_consent_at')->nullable();
        });

        // Lignes transcrites des participants qui ont accepté, gardées jusqu'à l'envoi à ZUKO (« transcript.saved »)
        // à la fin de la réunion, 7 jours au plus.
        Schema::create('transcript_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained()->cascadeOnDelete();
            $table->foreignId('participant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('speaker', 80);
            $table->string('role', 10);
            $table->unsignedBigInteger('zuko_user_id')->nullable();
            $table->text('text');
            $table->timestamp('spoken_at');
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['room_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transcript_lines');
        Schema::table('participants', function (Blueprint $table) {
            $table->dropColumn(['captions_consent', 'captions_consent_at']);
        });
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropColumn('captions_enabled');
        });
    }
};
