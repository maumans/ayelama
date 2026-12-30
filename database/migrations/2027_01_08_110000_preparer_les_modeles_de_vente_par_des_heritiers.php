<?php

use App\Models\DocumentFichier;
use App\Models\ModeleActe;
use App\Support\CheminModele;
use Database\Seeders\ModelesVenteSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Vente par des héritiers (2026-12-30) : l'emplacement des modèles que l'étude téléversera. Aucun
 * modèle existant ne change.
 */
return new class extends Migration
{
    public function up(): void
    {
        ModelesVenteSeeder::preparerHeritiers();
    }

    /** Un modèle qui a servi ou reçu son fichier est éteint, jamais supprimé. */
    public function down(): void
    {
        foreach (ModeleActe::whereIn('nom', array_column(ModelesVenteSeeder::heritiers(), 'nom'))->get() as $modele) {
            CheminModele::existe($modele->chemin_fichier) || DocumentFichier::where('modele_acte_id', $modele->id)->exists()
                ? $modele->update(['est_actif' => false])
                : $modele->delete();
        }
    }
};
