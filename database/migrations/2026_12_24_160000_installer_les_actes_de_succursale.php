<?php

use App\Models\Bareme;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use Database\Seeders\BaremeSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Installe les cinq actes de succursale de l'étude et sa grille de frais (décision #202).
 *
 * Remplace les deux gabarits du 2026-11-30, dérivés de la SARLU faute d'exemple : le RCCM change de
 * fichier (l'ancien plaçait la société mère sous DENOMINATION), la déclaration sur l'honneur est
 * **détachée** du type — l'étude n'en met pas dans ses dossiers. Détachée et non seulement
 * désactivée : un modèle inactif rattaché serait annoncé « sans modèle » à la création.
 *
 * Un modèle posé par l'étude l'emporte, un fichier déjà en place n'est jamais écrasé. Idempotente.
 */
return new class extends Migration
{
    private const SOURCE = 'Documents reçus/Modèles succursale 2026-12-24';

    private const ANCIEN_RCCM = 'modeles/societe/rccm-succursale.docx';

    private const DECLARATION = 'modeles/societe/declaration-honneur-succursale.docx';

    /** nom, rôle, fichier source, destination, variante, version */
    private const MODELES = [
        ["PV d'ouverture de succursale", 'pv_succursale', 'pv-succursale.docx', 'modeles/societe/pv-succursale.docx', 'pv_etude', '1.0'],
        ['Acte de dépôt Succursale', 'depot_actes', 'depot-actes-succursale.docx', 'modeles/societe/depot-actes-succursale.docx', null, '1.0'],
        ['Page de garde Succursale', 'page_garde', 'page-garde-succursale.docx', 'modeles/societe/page-garde-succursale.docx', null, '1.0'],
        ['RCCM Succursale', 'rccm', 'rccm-succursale.docx', 'modeles/societe/rccm-succursale-2026-12.docx', null, '2.0'],
        ['Insertion au JORG Succursale', 'insertion', 'insertion-succursale.docx', 'modeles/societe/insertion-succursale.docx', null, '1.0'],
    ];

    public function up(): void
    {
        $type = TypeActe::where('code', 'SOC-SUC')->first();
        // Pas d'exception pour une base neuve : la migration du 2026-11-30 y installe déjà les deux
        // anciens modèles, et le seeder (`firstOrCreate` par nom) ne les corrigerait pas.
        if (! $type) {
            return;
        }

        foreach (self::MODELES as [, , $fichier]) {
            if (! is_file(base_path(self::SOURCE . "/{$fichier}"))) {
                throw new RuntimeException('Gabarit source introuvable : ' . self::SOURCE . "/{$fichier}.");
            }
        }

        foreach (self::MODELES as [$nom, $role, $fichier, $destination, $variante, $version]) {
            $duType = ModeleActe::where('type_document', $role)
                ->whereHas('rattachements', fn ($q) => $q->where('type_acte_id', $type->id))->get();
            $notres = [$destination, self::ANCIEN_RCCM];

            if ($deLEtude = $duType->first(fn (ModeleActe $m) => $m->est_actif && ! in_array($m->chemin_fichier, $notres, true))) {
                Log::info("Modèles succursale : « {$deLEtude->nom} » (#{$deLEtude->id}) sert déjà, {$fichier} n'est pas installé.");
                continue;
            }

            $modele = $duType->first(fn (ModeleActe $m) => in_array($m->chemin_fichier, $notres, true))
                ?? ModeleActe::where('nom', $nom)->first()
                ?? new ModeleActe(['nom' => $nom]);

            if (! Storage::disk('local')->exists($destination)) {
                Storage::disk('local')->put($destination, file_get_contents(base_path(self::SOURCE . "/{$fichier}")));
            }
            $modele->fill([
                'type_document'   => $role,
                'chemin_fichier'  => $destination,
                'version'         => $version,
                'est_actif'       => true,
                'applicable_tous' => false,
            ])->save();
            $modele->definirRoles([$role]);
            $modele->rattachements()->updateOrCreate(['type_acte_id' => $type->id], ['variante' => $variante]);
        }

        if ($declaration = ModeleActe::where('chemin_fichier', self::DECLARATION)->first()) {
            $declaration->rattachements()->where('type_acte_id', $type->id)->delete();
            if ($declaration->rattachements()->doesntExist()) {
                $declaration->update(['est_actif' => false]);
            }
        }

        BaremeSeeder::poserGrilleSuccursale($type->id);
        // Posé sur tous les types « société » par `ReglesGestionBaremeSeeder`, absent de la note de
        // frais succursale : l'immatriculation y est comprise dans les frais de l'APIP.
        Bareme::where('type_acte_id', $type->id)
            ->where('libelle', 'Enregistrement au Tribunal de Commerce (RCCM)')->where('actif', true)
            ->update(['actif' => false]);
    }

    /** Désactivés, pas supprimés : un acte produit s'y retrouve par son nom. */
    public function down(): void
    {
        ModeleActe::whereIn('chemin_fichier', array_column(self::MODELES, 3))->update(['est_actif' => false]);
    }
};
