<?php

use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Installe les 24 gabarits de constitution (SARLU, SARL, SAS, SASU) rebalisés pour être fidèles,
 * dans leur mise en forme, aux actes de l'étude dont ils sont tirés.
 *
 * L'étude a constaté le 2026-12-10 que la comparution des associés des statuts SARL sortait
 * entièrement en gras, alors que seul « 1°) Monsieur … DIALLO, » l'est dans son acte. Mesuré par
 * `tools/fidelite/verifier-fidelite.py` : 816 écarts sur les 24 gabarits, dont ~700 de gras dans
 * les douze SARLU/SARL du 2026-11-20 — leur balisage remplaçait des phrases entières, et chaque
 * phrase prenait la forme de son premier caractère. Les douze SAS/SASU (outil `tools/baliser-word/`,
 * qui ne remplace que les mots qui changent) avaient des écarts plus rares : la dénomination de
 * l'attestation sans son gras, et deux associés collés là où l'étude met une ligne vide.
 * Le texte balisé n'a pas changé, sauf les espaces insécables que l'ancien balisage avait perdues.
 *
 * Les fichiers remplacés sont archivés dans `modeles-archives/2026-12-10-fidelite/` — et non
 * `2026-12-10/`, qui garde déjà les gabarits de juillet remplacés le matin même par
 * `importer_modeles_finaux_sas_sasu` sous les mêmes noms.
 *
 * ⚠️ **Bruyante** : sur une base réelle, une source ou une ligne de modèle introuvable fait
 * échouer la migration (celle du 2026-11-20 sautait en silence ce qu'elle ne trouvait pas).
 *
 * Le nom des modèles n'est pas touché (`regenererDocument()` retrouve un gabarit par son nom) ;
 * seule la version passe à 2.1. Idempotente. Sans effet sur une base neuve, que le seeder garnit
 * avec les mêmes fichiers.
 */
return new class extends Migration
{
    /** forme => dossier source (sous `Documents reçus/`) */
    private const SOURCES = [
        'SARLU' => 'Modèles finaux 2026-11/SARLU',
        'SARL'  => 'Modèles finaux 2026-11/SARL',
        'SAS'   => 'Modèles finaux 2026-12/SAS',
        'SASU'  => 'Modèles finaux 2026-12/SASU',
    ];

    private const ACTES = ['statuts', 'attestation-capital', 'declaration-honneur', 'dnsv', 'insertion', 'rccm'];

    public function up(): void
    {
        // Base neuve : ni types d'acte ni modèles encore semés ; le seeder posera la version 2.1.
        if (! TypeActe::whereIn('code', ['SOC-SARLU', 'SOC-SARL', 'SOC-SAS', 'SOC-SASU'])->exists()) {
            return;
        }

        $disque = Storage::disk('local');

        foreach (self::SOURCES as $forme => $dossier) {
            foreach (self::ACTES as $acte) {
                $fichier = $acte . '-' . strtolower($forme) . '.docx';
                $source = base_path("Documents reçus/{$dossier}/{$fichier}");
                $destination = "modeles/societe/{$fichier}";

                if (! is_file($source)) {
                    throw new RuntimeException("Gabarit source introuvable : {$source}.");
                }

                $modeles = ModeleActe::where('chemin_fichier', $destination)->get();
                if ($modeles->isEmpty()) {
                    throw new RuntimeException("Aucun modèle d'acte ne sert {$destination} : la base n'est pas celle attendue.");
                }

                $contenu = file_get_contents($source);
                if ($disque->exists($destination) && $disque->get($destination) !== $contenu) {
                    $archive = 'modeles-archives/2026-12-10-fidelite/' . $fichier;
                    if (! $disque->exists($archive)) {
                        $disque->put($archive, $disque->get($destination));
                    }
                }
                $disque->put($destination, $contenu);

                foreach ($modeles as $modele) {
                    $modele->forceFill(['version' => '2.1'])->save();
                }
            }
        }
    }

    /**
     * Pas de retour arrière automatique : rebrancher les versions 2.0 rendrait la mise en forme
     * fautive que l'étude a signalée. Les fichiers remplacés sont dans
     * `modeles-archives/2026-12-10-fidelite/`.
     */
    public function down(): void
    {
    }
};
