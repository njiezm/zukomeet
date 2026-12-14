<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Salle de visio : meet.zuko.fr/{code}.
        Schema::create('rooms', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('title', 160)->nullable();
            // Organisateur venu de ZUKO (connexion unique) ; sans lui, la salle n'a pas d'organisateur.
            $table->unsignedBigInteger('host_zuko_user_id')->nullable()->index();
            $table->string('host_name', 120)->nullable();
            // Salle d'attente : les invités attendent que l'organisateur les fasse entrer.
            $table->boolean('lobby')->default(false);
            $table->unsignedTinyInteger('max_participants')->nullable();
            $table->timestamp('starts_at')->nullable();
            // Référence côté ZUKO (rendez-vous), pour retrouver la salle d'un rendez-vous.
            $table->string('external_ref', 64)->nullable()->index();
            $table->string('created_via', 10)->default('web');
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rooms');
    }
};
