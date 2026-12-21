<?php

use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Installe les six actes secondaires SA balisés le 2026-12-18 (décision #186, plan
 * `docs/kit-modeles/10`, session 4) : bulletin de souscription, attestation de dépôt du capital,
 * feuilles de présence de l'AG constitutive et du CA, PV de l'AG constitutive et du CA.
 *
 * Avant (mesuré le 2026-12-18) : « Attestation de dépôt du capital SA » inactive sans fichier ;
 * aucun des cinq autres. Après : une constitution de SA produit douze actes au lieu de six.
 *
 * ⚠️ L'attestation est celle de la SAS, la forme seule changée : elle atteste la **libération
 * totale** du capital, ce qui est faux pour une SA libérée en partie. Installée à la demande de
 * l'étude (2026-12-18) ; la question 7 du plan 10 reste ouverte.
 *
 * ⚠️ **Bruyante**, comme celle des actes principaux (`2026_12_11_100000_…`) : un gabarit source
 * introuvable fait échouer la migration. Le **nom** d'un modèle existant n'est pas touché.
 * Idempotente. Sans effet sur une base neuve, que le seeder garnit lui-même.
 */
return new class extends Migration
{
    private const SOURCE = 'Documents reçus/Modèles finaux 2026-12/SA';

    /** nom du modèle => [rôle, fichier] */
    private const MODELES = [
        'Bulletin de souscription SA'                  => ['bulletin', 'bulletin-sa.docx'],
        'Attestation de dépôt du capital SA'           => ['attestation', 'attestation-capital-sa.docx'],
        "Feuille de présence de l'AG constitutive SA"  => ['feuille_presence', 'feuille-presence-ag-sa.docx'],
        'Feuille de présence du CA SA'                 => ['feuille_presence', 'feuille-presence-ca-sa.docx'],
        "PV de l'AG constitutive SA"                   => ['pv_constitutif', 'pv-ag-sa.docx'],
        "PV du conseil d'administration SA"            => ['pv_ca', 'pv-ca-sa.docx'],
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

        $archive = 'modeles-archives/2026-12-18/' . basename($destination);
        if (! $disque->exists($archive)) {
            $disque->put($archive, $disque->get($destination));
        }
    }

    /** Pas de retour arrière automatique : rendre une SA sans ses actes n'est pas une restauration. */
    public function down(): void
    {
    }
};
