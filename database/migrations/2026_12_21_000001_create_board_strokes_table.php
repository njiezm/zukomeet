<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tableau blanc partagé : morceaux de traits (coordonnées 0 à 10000, relatives au tableau), pour que
        // les nouveaux arrivants retrouvent le dessin. Plafonné par salle (App\Services\Whiteboard),
        // effacé à la fin de la réunion et au plus tard après quelques heures (zukomeet:tableau).
        Schema::create('board_strokes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained()->cascadeOnDelete();
            $table->foreignId('participant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stroke_key', 24);
            $table->unsignedSmallInteger('part')->default(0);
            $table->string('kind', 10);
            $table->string('color', 7)->nullable();
            $table->unsignedTinyInteger('width');
            $table->text('points');
            $table->unsignedSmallInteger('point_count');
            $table->string('text', 200)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->unique(['room_id', 'stroke_key', 'part']);
            $table->index(['room_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('board_strokes');
    }
};
