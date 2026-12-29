<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module Vente, lot 3 — les ventes ouvertes désormais exigent les pièces des personnes et du bien.
 *
 * Un drapeau par dossier et non une date : les ventes en cours gardent `false`, donc la règle sous
 * laquelle elles ont été ouvertes, et aucune ne se retrouve arrêtée par une pièce jamais demandée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            $table->boolean('pieces_vente_exigees')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            $table->dropColumn('pieces_vente_exigees');
        });
    }
};
