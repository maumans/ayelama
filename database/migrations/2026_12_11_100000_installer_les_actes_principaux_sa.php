<?php

use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Installe les six actes principaux SA balisés sur le dossier final PETROSIM (plan
 * `docs/kit-modeles/10`, session 3, décision #178) : statuts, DNS, liste des souscripteurs,
 * insertion, RCCM Mo et Mo Bis.
 *
 * Avant (mesuré le 2026-12-11) : « Statuts de SA », « DNSV SA » et « RCCM SA » inactifs, sans
 * fichier ; aucune insertion SA en base bien que le seeder la déclare ; ni liste ni Mo Bis. Une
 * constitution de SA ne produisait **aucun** acte. Après : six.
 *
 * L'attestation de dépôt du capital (#31) et la déclaration sur l'honneur (#32) SA restent
 * inactives : l'étude n'en a pas fourni (question 7 du plan 10).
 *
 * ⚠️ **Bruyante**, comme celle de la SAS (`2026_12_10_130000_…`) : un gabarit source introuvable
 * fait échouer la migration plutôt que de laisser une SA sans acte en silence.
 *
 * Le **nom** d'un modèle existant n'est pas touché (« Statuts de SA ») : la régénération d'un
 * acte retrouve son gabarit par le nom. Idempotente. Sans effet sur une base neuve, que le seeder
 * garnit lui-même.
 */
return new class extends Migration
{
    private const SOURCE = 'Documents reçus/Modèles finaux 2026-12/SA';

    /** nom du modèle => [rôle, fichier] */
    private const MODELES = [
        'Statuts de SA'              => ['statuts', 'statuts-sa.docx'],
        'DNSV SA'                    => ['dnsv', 'dnsv-sa.docx'],
        'Liste des souscripteurs SA' => ['liste_souscripteurs', 'liste-souscripteurs-sa.docx'],
        'Insertion au JORG SA'       => ['insertion', 'insertion-sa.docx'],
        'RCCM SA'                    => ['rccm', 'rccm-sa.docx'],
        'RCCM Mo Bis SA'             => ['rccm', 'rccm-bis-sa.docx'],
    ];

    public function up(): void
    {
        $typeActe = TypeActe::where('code', 'SOC-SA')->first();
        if (! $typeActe) {
            return;
        }

        foreach (self::MODELES as $nom => [$role, $fichier]) {
            $source = base_path(self::SOURCE . "/{$fichier}");
            if (! is_file($source)) {
                throw new RuntimeException("Gabarit source introuvable : {$source}.");
            }

            $destination = "modeles/societe/{$fichier}";
            $this->archiverSiDifferent($destination, $source);
            Storage::disk('local')->put($destination, file_get_contents($source));

            // Le modèle qui sert déjà ce fichier d'abord (réconcilié avec ceux de l'étude par
            // `2026_12_10_140000_reconcilier_les_modeles_de_constitution`, décision #187) : son nom
            // reste celui de l'étude. Sinon par nom, sinon créé.
            $modele = ModeleActe::where('chemin_fichier', $destination)->orderBy('id')->first()
                ?? ModeleActe::firstOrNew(['nom' => $nom]);
            $modele->fill([
                'type_document'   => $role,
                'chemin_fichier'  => $destination,
                'version'         => '2.0',
                'est_actif'       => true,
                'applicable_tous' => false,
            ])->save();

            $modele->definirRoles([$role]);

            if (! $modele->rattachements()->where('type_acte_id', $typeActe->id)->exists()) {
                $modele->rattachements()->create(['type_acte_id' => $typeActe->id, 'variante' => null]);
            }
        }
    }

    private function archiverSiDifferent(string $destination, string $source): void
    {
        $disque = Storage::disk('local');

        if (! $disque->exists($destination) || $disque->get($destination) === file_get_contents($source)) {
            return;
        }

        $archive = 'modeles-archives/2026-12-11/' . basename($destination);
        if (! $disque->exists($archive)) {
            $disque->put($archive, $disque->get($destination));
        }
    }

    /** Pas de retour arrière automatique : rendre une SA sans acte n'est pas une restauration. */
    public function down(): void
    {
    }
};
