<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Les réponses du questionnaire au moment où une version d'acte est entrée au dossier (2026-12-30).
 *
 * Un acte déposé à la main n'est plus refait : il faut donc savoir dire que le questionnaire a changé
 * depuis. Seules des empreintes sont gardées, pas les réponses ({@see \App\Support\EmpreinteDonnees}).
 * `null` : version d'avant cette colonne ; elle se remplit au prochain changement du questionnaire.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_versions', fn (Blueprint $table) => $table->json('empreinte_donnees')->nullable());
    }

    public function down(): void
    {
        Schema::table('document_versions', fn (Blueprint $table) => $table->dropColumn('empreinte_donnees'));
    }
};
