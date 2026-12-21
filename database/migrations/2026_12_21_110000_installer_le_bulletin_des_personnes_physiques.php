<?php

use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Installe le bulletin de souscription SA qui sert aussi les actionnaires **personnes physiques**
 * (décision #189, version 2.1).
 *
 * Avant : le bulletin ne se répétait que pour les sociétés souscriptrices — l'étude n'avait fourni
 * que des bulletins de sociétés. Constaté en production le 2026-12-21 sur SOC-2026-0012, dont les
 * deux actionnaires sont des personnes physiques : bulletin produit **vide**. Après : un bulletin par
 * société, puis un par personne, chacun sur sa page.
 *
 * Remplace le fichier de tout modèle qui sert `modeles/societe/bulletin-sa.docx` (l'ancien est
 * archivé dans `modeles-archives/2026-12-21/`) et passe sa version à 2.1. Bruyante : un modèle SA
 * sans ce fichier fait échouer. Idempotente. Sans effet sur une base neuve, que le seeder garnit.
 * Les bulletins déjà produits ne sont pas touchés : on supprime le bulletin du dossier, puis
 * « Produire les actes manquants ».
 */
return new class extends Migration
{
    private const SOURCE = 'Documents reçus/Modèles finaux 2026-12/SA/bulletin-sa.docx';

    private const DESTINATION = 'modeles/societe/bulletin-sa.docx';

    public function up(): void
    {
        if (! TypeActe::where('code', 'SOC-SA')->exists()) {
            return;
        }

        $modeles = ModeleActe::where('chemin_fichier', self::DESTINATION)->get();
        if ($modeles->isEmpty()) {
            throw new RuntimeException('Aucun modèle ne sert ' . self::DESTINATION . ' : installer d’abord les actes secondaires SA.');
        }

        $source = base_path(self::SOURCE);
        if (! is_file($source)) {
            throw new RuntimeException("Gabarit source introuvable : {$source}.");
        }

        $disque = Storage::disk('local');
        $contenu = file_get_contents($source);
        if ($disque->exists(self::DESTINATION) && $disque->get(self::DESTINATION) !== $contenu) {
            $archive = 'modeles-archives/2026-12-21/bulletin-sa.docx';
            if (! $disque->exists($archive)) {
                $disque->put($archive, $disque->get(self::DESTINATION));
            }
        }
        $disque->put(self::DESTINATION, $contenu);

        foreach ($modeles as $modele) {
            $modele->forceFill(['version' => '2.1'])->save();
        }
    }

    public function down(): void
    {
    }
};
