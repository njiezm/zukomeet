<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Enregistrement en cours (fait dans le navigateur de l'organisateur, rien n'arrive au serveur) :
        // qui enregistre et depuis quand, pour afficher le bandeau à tous, nouveaux arrivants compris.
        Schema::table('rooms', function (Blueprint $table) {
            $table->unsignedBigInteger('recording_participant_id')->nullable();
            $table->string('recording_by', 80)->nullable();
            $table->timestamp('recording_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropColumn(['recording_participant_id', 'recording_by', 'recording_started_at']);
        });
    }
};
