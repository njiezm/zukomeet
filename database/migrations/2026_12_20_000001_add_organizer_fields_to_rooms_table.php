<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Contrat ZUKO ↔ ZUKO Meet, § 9 : salle à l'image du client, fiche client, suites de la réunion.
        // Ajouts simples seulement (jamais ->change() : refusé par le PostgreSQL d'o2switch).
        Schema::table('rooms', function (Blueprint $table) {
            // Fin prévue (minuteur, agenda) ; sans elle, l'agenda compte une heure.
            $table->timestamp('ends_at')->nullable();
            // À l'image du client : {company, logo_url, welcome} (salle d'attente, aperçu avant d'entrer).
            $table->json('branding')->nullable();
            // Fiche client, montrée aux organisateurs seulement : {title, lines: [{label, value}], url}.
            $table->json('context')->nullable();
            // « Prendre le prochain rendez-vous » : montré aux invités à la fin.
            $table->string('next_booking_url', 500)->nullable();
            // Demander une note aux invités à la fin.
            $table->boolean('feedback')->default(false);
            // Langue par défaut du message d'invitation : fr | en.
            $table->string('locale', 2)->default('fr');
            // Réunion verrouillée : plus personne de nouveau n'entre (les organisateurs, si).
            $table->boolean('locked')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropColumn(['ends_at', 'branding', 'context', 'next_booking_url', 'feedback', 'locale', 'locked']);
        });
    }
};
