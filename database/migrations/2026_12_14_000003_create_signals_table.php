<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Messages de mise en relation (description de session, candidats réseau) et discussion écrite.
        // Destinataire vide : tous les participants de la salle sauf l'expéditeur. Gardés quelques minutes.
        Schema::create('signals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_participant_id')->constrained('participants')->cascadeOnDelete();
            $table->foreignId('to_participant_id')->nullable()->constrained('participants')->cascadeOnDelete();
            $table->string('type', 20);
            $table->text('payload');
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['room_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signals');
    }
};
