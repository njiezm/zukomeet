<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Échanges envoyés par le serveur lui-même (lien que ZUKO propose pendant la réunion) : pas d'expéditeur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signals', function (Blueprint $table) {
            $table->unsignedBigInteger('from_participant_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('signals')->whereNull('from_participant_id')->delete();
        Schema::table('signals', function (Blueprint $table) {
            $table->unsignedBigInteger('from_participant_id')->nullable(false)->change();
        });
    }
};
