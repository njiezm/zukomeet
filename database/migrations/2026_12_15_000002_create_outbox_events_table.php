<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Évènements envoyés à ZUKO (contrat, § 2). Envoyés tout de suite ; en cas d'échec, renvoyés par le
        // planificateur (zukomeet:evenements), 10 essais au plus, délai croissant.
        Schema::create('outbox_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('room_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event', 40);
            $table->string('url', 255);
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
            $table->index(['sent_at', 'failed_at', 'next_attempt_at']);
        });

        // Réunion en cours : début de la séance (fin envoyée à ZUKO quand plus personne depuis 2 minutes).
        Schema::table('rooms', function (Blueprint $table) {
            $table->timestamp('session_started_at')->nullable()->index();
        });

        Schema::table('participants', function (Blueprint $table) {
            // Personne venue de ZUKO (connexion unique) ; vide pour un invité.
            $table->unsignedBigInteger('zuko_user_id')->nullable();
            // « participant.left » déjà envoyé (départ, refus, ou présence expirée constatée par le planificateur).
            $table->timestamp('left_event_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('participants', function (Blueprint $table) {
            $table->dropColumn(['zuko_user_id', 'left_event_at']);
        });
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropIndex(['session_started_at']);
            $table->dropColumn('session_started_at');
        });
        Schema::dropIfExists('outbox_events');
    }
};
