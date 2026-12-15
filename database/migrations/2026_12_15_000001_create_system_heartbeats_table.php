<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Battements des tâches de fond (App\Services\Health\Heartbeat) : dernier passage du planificateur,
        // dernière sauvegarde réussie ou en échec. En base plutôt qu'en cache : un cache vidé au déploiement
        // donnerait une fausse alerte. Même table que ZUKO.
        Schema::create('system_heartbeats', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique();
            $table->timestamp('beat_at')->nullable();
            $table->json('data')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_heartbeats');
    }
};
