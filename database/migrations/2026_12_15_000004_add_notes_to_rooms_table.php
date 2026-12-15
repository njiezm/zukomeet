<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Notes de l'organisateur et des co-organisateurs (une seule note par salle, enregistrée automatiquement),
        // envoyées à ZUKO (« notes.saved ») à la fermeture du panneau, au départ, et à la fin si modifiées.
        Schema::table('rooms', function (Blueprint $table) {
            $table->text('notes')->nullable();
            $table->string('notes_author', 120)->nullable();
            $table->timestamp('notes_updated_at')->nullable();
            // Empreinte des dernières notes envoyées à ZUKO : rien n'est renvoyé si rien n'a changé.
            $table->string('notes_sent_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropColumn(['notes', 'notes_author', 'notes_updated_at', 'notes_sent_hash']);
        });
    }
};
