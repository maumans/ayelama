<?php

use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Installe les statuts SAS où la durée du mandat des dirigeants est en gras, comme dans l'acte de
 * l'étude : « pour une durée de **cinq (05) ans** : ».
 *
 * `${….mandat_texte}` rendait la phrase entière d'une seule forme. La variante est désormais
 * rendue aussi en deux morceaux (`mandat_debut`, `mandat_duree` — `VariantesRedaction::mandat()`),
 * et le gabarit porte le gras sur la durée seule (`tools/baliser-word/specs/sas/statuts.json`).
 * Les autres actes (insertion SAS, actes SASU) écrivent la même valeur en maigre et gardent
 * `mandat_texte`. Décision #176.
 *
 * Même conduite que `installer_les_gabarits_de_constitution_fideles` : bruyante sur une base
 * réelle, sans effet sur une base neuve, ancien fichier archivé, idempotente.
 */
return new class extends Migration
{
    private const FICHIER = 'statuts-sas.docx';

    public function up(): void
    {
        if (! TypeActe::where('code', 'SOC-SAS')->exists()) {
            return;
        }

        $source = base_path('Documents reçus/Modèles finaux 2026-12/SAS/' . self::FICHIER);
        $destination = 'modeles/societe/' . self::FICHIER;
        if (! is_file($source)) {
            throw new RuntimeException("Gabarit source introuvable : {$source}.");
        }
        $modeles = ModeleActe::where('chemin_fichier', $destination)->get();
        if ($modeles->isEmpty()) {
            throw new RuntimeException("Aucun modèle d'acte ne sert {$destination}.");
        }

        $disque = Storage::disk('local');
        $contenu = file_get_contents($source);
        if ($disque->exists($destination) && $disque->get($destination) !== $contenu) {
            $archive = 'modeles-archives/2026-12-10-mandat/' . self::FICHIER;
            if (! $disque->exists($archive)) {
                $disque->put($archive, $disque->get($destination));
            }
        }
        $disque->put($destination, $contenu);

        foreach ($modeles as $modele) {
            $modele->forceFill(['version' => '2.2'])->save();
        }
    }

    /** Pas de retour : la version 2.1 est dans `modeles-archives/2026-12-10-mandat/`. */
    public function down(): void
    {
    }
};
