<?php

use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Installe le RCCM Mo SA rebalisé sur le **nouveau modèle de l'étude** (2026-12-22, décision #192,
 * version 2.2).
 *
 * L'étude a remplacé `docs/ACTES/SA/RCCM MO.docx` : la date de début d'activité laissée en blanc
 * (« Le ………… 2026 »), l'adresse des dirigeants rédigée « Quartier, Commune de …, Ville (République
 * de Guinée) » au lieu de « Quartier, C/…, Ville (Rép. Guinée) », les trois cases d'une constitution
 * cochées dans son propre fichier. Le gabarit écrit la date saisie, sinon la forme de l'étude avec
 * l'année du jour (`soc.date_debut_activite_rccm`).
 *
 * Remplace le fichier de tout modèle qui sert `modeles/societe/rccm-sa.docx` (l'ancien archivé dans
 * `modeles-archives/2026-12-22/`). Bruyante, idempotente, sans effet sur une base neuve.
 */
return new class extends Migration
{
    private const SOURCE = 'Documents reçus/Modèles finaux 2026-12/SA/rccm-sa.docx';

    private const DESTINATION = 'modeles/societe/rccm-sa.docx';

    public function up(): void
    {
        if (! TypeActe::where('code', 'SOC-SA')->exists()) {
            return;
        }

        $modeles = ModeleActe::where('chemin_fichier', self::DESTINATION)->get();
        if ($modeles->isEmpty()) {
            throw new RuntimeException('Aucun modèle ne sert ' . self::DESTINATION . ' : la base n’est pas celle attendue.');
        }

        $source = base_path(self::SOURCE);
        if (! is_file($source)) {
            throw new RuntimeException("Gabarit source introuvable : {$source}.");
        }

        $disque = Storage::disk('local');
        $contenu = file_get_contents($source);
        if ($disque->exists(self::DESTINATION) && $disque->get(self::DESTINATION) !== $contenu) {
            $archive = 'modeles-archives/2026-12-22/rccm-sa.docx';
            if (! $disque->exists($archive)) {
                $disque->put($archive, $disque->get(self::DESTINATION));
            }
        }
        $disque->put(self::DESTINATION, $contenu);

        foreach ($modeles as $modele) {
            $modele->forceFill(['version' => '2.2'])->save();
        }
    }

    public function down(): void
    {
    }
};
