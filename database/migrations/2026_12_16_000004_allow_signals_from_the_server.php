<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Échanges envoyés par le serveur lui-même (lien que ZUKO propose pendant la réunion) : pas d'expéditeur.
 *
 * Sur PostgreSQL, SQL direct : le « ->change() » de Laravel ajoute « drop identity if exists »,
 * que les anciennes versions de PostgreSQL (o2switch) refusent. Seule la contrainte NOT NULL change.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE signals ALTER COLUMN from_participant_id DROP NOT NULL');

            return;
        }

        Schema::table('signals', function (Blueprint $table) {
            $table->unsignedBigInteger('from_participant_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('signals')->whereNull('from_participant_id')->delete();

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE signals ALTER COLUMN from_participant_id SET NOT NULL');

            return;
        }

        Schema::table('signals', function (Blueprint $table) {
            $table->unsignedBigInteger('from_participant_id')->nullable(false)->change();
        });
    }
};
