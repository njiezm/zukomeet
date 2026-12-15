<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Contrat ZUKO ↔ ZUKO Meet v2, § 1.
        Schema::table('rooms', function (Blueprint $table) {
            // Salle personnelle permanente, servie aussi à /p/{slug} (toujours avec salle d'attente).
            $table->string('slug', 40)->nullable()->unique();
            // appointment | event | personal | instant
            $table->string('kind', 12)->nullable();
            // Équipe ZUKO : droits d'organisateur, sans salle d'attente, à l'arrivée par connexion unique.
            $table->json('cohost_zuko_user_ids')->nullable();
            // Liens de l'organisateur (menu de la salle, écran de fin) : [{label, url, icon?, push?}].
            $table->json('actions')->nullable();
            // Où envoyer les évènements de cette salle (sinon ZUKO_URL/api/zukomeet/v1/events).
            $table->string('events_url', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->dropColumn(['slug', 'kind', 'cohost_zuko_user_ids', 'actions', 'events_url']);
        });
    }
};
