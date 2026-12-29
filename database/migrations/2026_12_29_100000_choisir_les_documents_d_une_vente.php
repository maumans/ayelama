<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module Vente, lot 2 : les documents choisis d'un dossier, et le modèle d'un document produit.
 *
 * `documents_choisis` ne porte que les écarts à la présélection ({@see \App\Support\DocumentsVente}) :
 * vide sur tous les dossiers existants. `modele_acte_id` relie une quittance à son modèle, son nom
 * portant un rang ; vide sur les documents existants, retrouvés par leur nom comme avant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dossiers', fn (Blueprint $table) => $table->json('documents_choisis')->nullable());
        Schema::table('document_fichiers', function (Blueprint $table) {
            $table->foreignId('modele_acte_id')->nullable()->constrained('modeles_actes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('document_fichiers', fn (Blueprint $table) => $table->dropConstrainedForeignId('modele_acte_id'));
        Schema::table('dossiers', fn (Blueprint $table) => $table->dropColumn('documents_choisis'));
    }
};
