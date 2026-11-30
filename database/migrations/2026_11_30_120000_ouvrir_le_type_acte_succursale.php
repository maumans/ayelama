<?php

use App\Enums\CategorieActe;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Ouvre le type d'acte « Ouverture de succursale » (`SOC-SUC`) et installe ses deux gabarits.
 *
 * L'étude a remis le 2026-11-30 son `QUESTIONNAIRE SUCCURSALE` (`docs/ACTES/`). Il spécifie
 * complètement la saisie — dénomination, siège, email, objet social « en accord avec les activités
 * de la société mère », représentant légal, publication obligatoire au JAL — ainsi que les pièces
 * exigées et les honoraires (5 500 000 GNF + débours). Rien de tout cela n'existait : aucune
 * occurrence de « succursale » dans le dépôt avant cette date.
 *
 * ⚠️ **Une succursale n'est pas une forme de société.** Pas de capital, pas d'associés, pas de
 * statuts : c'est l'établissement en Guinée d'une personne morale étrangère.
 * `FormeSociete::depuisCodeTypeActe()` rend donc `null` pour ce code, comme pour `SOC-MOD` et
 * `SOC-DIS`, et aucun cas n'est ajouté à l'enum des formes.
 *
 * ⚠️ **Deux gabarits seulement.** Ce sont les deux que les documents fournis permettent de
 * produire sans inventer de texte d'acte : la déclaration sur l'honneur (copie conforme de celle
 * de la SARLU, dont le corps ne parle que de la personne) et le formulaire RCCM (le même
 * imprimé officiel, qui prévoit lui-même « - OU D'OUVERTURE D'UNE SUCCURSALE D'UNE PERSONNE
 * MORALE ETRANGERE »). L'acte principal, la page de garde et l'insertion au JAL **manquent** :
 * l'étude n'a fourni aucun acte de succursale et leur rédaction relève du droit guinéen.
 * Détail et points à trancher : `docs/kit-modeles/08-SUCCURSALE-2026-11-30.md`.
 *
 * Idempotente. Sans effet là où les fichiers sources sont absents (base de test).
 */
return new class extends Migration
{
    private const SOURCE = 'Documents reçus/Modèles succursale 2026-11-30';

    /** nom du modèle => [fichier source, type_document]. Destination : `modeles/societe/{fichier}`. */
    private const MODELES = [
        "Déclaration sur l'honneur Succursale" => ['declaration-honneur-succursale.docx', 'declaration_honneur'],
        'RCCM Succursale'                      => ['rccm-succursale.docx', 'rccm'],
    ];

    public function up(): void
    {
        $type = TypeActe::updateOrCreate(
            ['code' => 'SOC-SUC'],
            [
                'categorie'          => CategorieActe::Societe,
                'label'              => 'Ouverture de succursale',
                'prefixe_reference'  => 'SOC',
                'delai_jours'        => 30,
                'description'        => "Ouverture en Guinée d'une succursale d'une société étrangère (immatriculation RCCM, insertion au JAL)",
                'actif'              => true,
            ],
        );

        // Le tarif annoncé au client par le questionnaire de l'étude : 5 500 000 GNF + débours
        // « à déterminer ». Une seule ligne, `a_confirmer`, et un libellé qui n'est **pas**
        // « Honoraires Forfaitaires » — voir le commentaire de `BaremeSeeder`, qui porte la même
        // déclaration : ce libellé-là serait éteint aussitôt par
        // `desactiverGrilleConstitutionHorsPerimetre()`.
        \App\Models\Bareme::firstOrCreate(
            [
                'type_acte_id' => $type->id,
                'organisme'    => 'Notaire',
                'libelle'      => "Frais et honoraires d'ouverture de succursale",
            ],
            [
                'montant_fixe' => 5500000.00,
                'base_calcul'  => 'montant_fixe',
                'source'       => "Questionnaire succursale de l'étude, 2026-11-30",
                'a_confirmer'  => true,
                'actif'        => true,
                'description'  => 'Montant global annoncé au client (5 500 000 GNF + débours à '
                    . "déterminer). La répartition entre honoraires, frais APIP/RCCM et insertion "
                    . "au JAL n'a pas été communiquée : à ventiler quand l'étude l'aura tranchée.",
                'ordre'        => 1,
            ],
        );

        foreach (self::MODELES as $nom => [$fichier, $typeDocument]) {
            $source = base_path(self::SOURCE . "/{$fichier}");

            // Pas de fichier, pas d'activation : un gabarit actif sans fichier produirait un
            // document vierge en se croyant configuré (même règle qu'au 2026-11-20).
            if (! is_file($source)) {
                continue;
            }

            $destination = "modeles/societe/{$fichier}";
            Storage::disk('local')->put($destination, file_get_contents($source));

            $modele = ModeleActe::updateOrCreate(
                ['nom' => $nom],
                [
                    'type_document'  => $typeDocument,
                    'chemin_fichier' => $destination,
                    'version'        => '1.0',
                    'est_actif'      => true,
                ],
            );

            $modele->rattachements()->firstOrCreate(['type_acte_id' => $type->id, 'variante' => null]);
        }
    }

    /**
     * Le type d'acte est **désactivé**, pas supprimé : un dossier peut déjà le porter, et une
     * suppression emporterait sa référence. Les gabarits restent sur le disque.
     */
    public function down(): void
    {
        TypeActe::where('code', 'SOC-SUC')->update(['actif' => false]);
        ModeleActe::whereIn('nom', array_keys(self::MODELES))->update(['est_actif' => false]);
    }
};
