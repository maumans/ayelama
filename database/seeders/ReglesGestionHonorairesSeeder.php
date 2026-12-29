<?php

namespace Database\Seeders;

use App\Models\Bareme;
use App\Models\TypeActe;
use Illuminate\Database\Seeder;

/**
 * La grille de l'étude, relevée sur **ses propres notes de frais**.
 *
 * Source : les classeurs `FACTURE *.xls` du dossier « Documents reçus » remis par l'étude, un par
 * forme de société et un par type de vente ou de bail. Ce sont les notes que l'étude envoie
 * réellement à ses clients : elles font foi davantage qu'une estimation, et davantage que le
 * compte rendu d'atelier, qui ne chiffre pas tout.
 *
 * ⚠️ **Ce seeder corrige des montants que la plateforme facturait à tort.** Jusqu'au 2026-10-30,
 * `BaremeSeeder` posait **la même grille sur les sept formes** et la même sur les quatre types de
 * vente, parce qu'il bouclait sur la catégorie. Confronté aux notes de l'étude :
 *
 * | Ligne | Ce que la base appliquait | Ce que la note de l'étude porte |
 * |---|---|---|
 * | Honoraires de constitution | 4 500 000 partout | 4 500 000 en SARL et SARLU, **8 500 000** en SAS et SASU |
 * | Frais APIP et RCCM | 490 000 partout | **390 000** en SARL et SARLU, 490 000 en SAS et SASU |
 * | Timbres, rôles | un forfait de 50 000, ligne unique | **deux lignes**, à la page : 2 000 et 5 000 GNF |
 * | Enregistrement APIP sur une vente | 150 000 | **absent** de la note de vente |
 * | Mutation Conservation Foncière, vente sans titre | 2 % | **absente** — il n'y a pas de titre à muter |
 * | Honoraires de bail | aucun taux | **2 %** du montant des loyers |
 * | Taxe sur plus-value | aucun taux | **15 %** du montant de la plus-value |
 *
 * **Trois traitements, et la distinction est la règle de ce seeder :**
 *
 *  1. un montant que la note de l'étude donne → posé, `source` renseignée, `a_confirmer` faux ;
 *  2. un montant qu'**aucune** note ne donne et qu'aucune ne contredit → laissé en place, sa
 *     provenance notée (`source`). C'est le cas des trois formes sans note (SA, SNC, GIE), de
 *     l'hypothèque et du bail commercial. Ils étaient aussi marqués `a_confirmer`, mention
 *     retirée de la note à la demande de l'étude le 2026-12-17 ;
 *  3. un montant qu'une note de l'étude **contredit** → désactivé. On ne facture pas contre un
 *     document fourni par l'étude elle-même. Jamais supprimé : une facture émise le référence,
 *     et son montant doit rester explicable.
 *
 * **Idempotent et relançable** — c'est aussi ce que fera le bouton « Réinitialiser » de l'écran
 * Barèmes. Relancer efface les écarts et restaure la grille relevée.
 *
 * ⚠️ **Une divergence à trancher par l'étude, laissée visible plutôt que résolue en silence** :
 * l'addendum v1.2 § 7.3 annonce un forfait de **5 500 000 GNF** pour une création de SARL et dit
 * remplacer l'estimation antérieure ; la note de frais SARL de l'étude porte **4 500 000**. Deux
 * documents du même client se contredisent. La note l'emporte ici — c'est elle qui part au
 * client, et son total est cohérent (5 140 000 GNF). L'écart reste noté ici, sans mention sur la
 * note depuis le 2026-12-17.
 */
class ReglesGestionHonorairesSeeder extends Seeder
{
    /** Le prix d'un timbre fiscal et d'un rôle, à la page. */
    private const TIMBRE_PAR_PAGE = 2_000;
    private const ROLE_PAR_PAGE   = 5_000;

    /**
     * Les huit constitutions de société — celles dont les notes de frais portent le débours.
     */
    public const TYPES_CONSTITUTION = ['SOC-SARLU', 'SOC-SARL', 'SOC-SA', 'SOC-SAU', 'SOC-SAS', 'SOC-SASU', 'SOC-SNC', 'SOC-GIE'];

    /**
     * Le **débours** d'une constitution : une valeur par défaut, modifiable dans Paramètres →
     * Barèmes & Taux et sur la note, comme toute autre ligne (demandé par l'étude le 2026-12-17).
     *
     * Du 2026-11-23 au 2026-12-17, il suivait une grille par tranche de capital (moins de 100 M →
     * 500 000, dès 100 M → 1 000 000) marquée « à confirmer » : une lecture des deux seules notes
     * fournies (KOUMI, NEXIUM), que l'étude n'a pas voulue. 500 000 est le montant de KOUMI, et
     * celui de la plupart des capitaux en base.
     */
    public const DEBOURS_PAR_DEFAUT = 500_000;

    public const SOURCE_DEBOURS = "Notes de frais de l'étude KOUMI (325/MAB/2026) et NEXIUM (324/MAB/26) : "
        . '10 M de capital → 500 000, 100 M → 1 000 000. Tranches intermédiaires non communiquées : '
        . 'coupure à 100 000 000 à confirmer.';

    /**
     * La grille relevée, par type d'acte.
     *
     * `cle` identifie la ligne existante par son libellé en base. Les libellés suivent ceux des
     * notes de l'étude depuis le 2026-11-23 (migration `2026_11_23_100000`). Renommer un barème
     * ne touche aucune facture : la ligne de facture garde sa désignation, et son lien au barème
     * passe par `bareme_id`.
     */
    private const GRILLE = [
        // ── Constitutions : une note de frais par forme ──────────────────────
        'SOC-SARLU' => [
            ['cle' => 'Honoraires Forfaitaires',  'montant_fixe' => 4_500_000],
            ['cle' => 'Frais APIP et RCCM',       'montant_fixe' => 390_000],
            ['cle' => "Insertion dans un Journal d'Annonces Légales", 'montant_fixe' => 250_000],
            ['cle' => "Droits d'enregistrement des Statuts et de la DNSV", 'montant_fixe' => 0],
        ],
        'SOC-SARL' => [
            ['cle' => 'Honoraires Forfaitaires',  'montant_fixe' => 4_500_000],
            ['cle' => 'Frais APIP et RCCM',       'montant_fixe' => 390_000],
            ['cle' => "Insertion dans un Journal d'Annonces Légales", 'montant_fixe' => 250_000],
            ['cle' => "Droits d'enregistrement des Statuts et de la DNSV", 'montant_fixe' => 0],
        ],
        'SOC-SAS' => [
            ['cle' => 'Honoraires Forfaitaires',  'montant_fixe' => 8_500_000],
            ['cle' => 'Frais APIP et RCCM',       'montant_fixe' => 490_000],
            ['cle' => "Insertion dans un Journal d'Annonces Légales", 'montant_fixe' => 250_000],
            ['cle' => "Droits d'enregistrement des Statuts et de la DNSV", 'montant_fixe' => 0],
        ],
        'SOC-SASU' => [
            ['cle' => 'Honoraires Forfaitaires',  'montant_fixe' => 8_500_000],
            ['cle' => 'Frais APIP et RCCM',       'montant_fixe' => 490_000],
            ['cle' => "Insertion dans un Journal d'Annonces Légales", 'montant_fixe' => 250_000],
            ['cle' => "Droits d'enregistrement des Statuts et de la DNSV", 'montant_fixe' => 0],
        ],
        // SAU (2026-12-22) : note n° 288/24 remise avec ses actes. Une SAU avec Conseil dépose en
        // plus ses PV et ses statuts sous seing privé — la ligne propre à ce mode est posée par
        // `poserDroitsDepotSau()`. À confirmer par l'étude (question 8 du plan 11) : cette note de
        // 2024 précède la règle du débours, que la SAU reçoit comme les autres constitutions.
        'SOC-SAU' => [
            ['cle' => 'Honoraires Forfaitaires',  'montant_fixe' => 7_500_000],
            ['cle' => 'Frais APIP et RCCM',       'montant_fixe' => 550_000],
            ['cle' => "Insertion dans un Journal d'Annonces Légales", 'montant_fixe' => 250_000],
            ['cle' => "Droits d'enregistrement des Statuts et de la DNSV", 'montant_fixe' => 0],
        ],

        // ── Ventes : deux notes, avec et sans titre foncier ──────────────────
        'VTE-IMM' => [
            ['cle' => 'Honoraires du notaire',                      'taux' => 5],
            ['cle' => "Droits d'enregistrement",                    'taux' => 2],
            ['cle' => 'Frais de mutation Conservation Foncière',    'taux' => 2],
            ['cle' => 'Frais de virement',                          'montant_fixe' => 500_000],
            ['cle' => 'Taxe sur plus-value immobilière',            'taux' => 15],
        ],
        'VTE-SAN' => [
            ['cle' => 'Honoraires du notaire',   'taux' => 5],
            ['cle' => "Droits d'enregistrement", 'taux' => 2],
            ['cle' => 'Frais de virement',       'montant_fixe' => 500_000],
            ['cle' => 'Taxe sur plus-value immobilière', 'taux' => 15],
        ],

        // ── Baux : deux notes, habitation et construction ────────────────────
        'BAI-HAB' => [
            ['cle' => 'Honoraires du notaire',   'taux' => 2],
            ['cle' => "Droits d'enregistrement", 'taux' => 2],
        ],
        'BAI-CON' => [
            ['cle' => 'Honoraires du notaire',   'taux' => 2],
            ['cle' => "Droits d'enregistrement", 'taux' => 2],
        ],
    ];

    /**
     * Lignes que les notes de frais **contredisent** — désactivées, jamais supprimées.
     *
     * Chacune a sa raison, et aucune n'est une préférence de style : la note de vente de l'étude
     * compte six lignes et aucune n'est un enregistrement APIP ; la note « sans titre foncier »
     * n'a pas de ligne de mutation, parce qu'il n'y a pas de titre à muter ; la note de
     * constitution facture les timbres et les rôles **à la page**, en deux lignes, et jamais
     * en un forfait.
     */
    private const CONTREDITS = [
        [
            'types'   => ['VTE-IMM', 'VTE-SAN', 'VTE-FDS', 'VTE-VEH'],
            'libelle' => 'Enregistrement APIP',
            'motif'   => "Désactivé le 2026-10-30 : la note de frais de vente fournie par l'étude "
                . "ne porte aucun enregistrement APIP. Facturer 150 000 GNF qui ne figurent sur "
                . 'aucune de ses notes revenait à inventer un débours.',
        ],
        [
            'types'   => ['VTE-FDS', 'VTE-VEH'],
            'libelle' => 'Frais de mutation Conservation Foncière',
            'motif'   => "Désactivé le 2026-12-29 : un fonds de commerce ou un véhicule n'a pas de titre foncier à muter.",
        ],
        [
            'types'   => ['VTE-SAN'],
            'libelle' => 'Frais de mutation Conservation Foncière',
            'motif'   => "Désactivé le 2026-10-30 : la note « vente sans titre foncier » de l'étude "
                . "ne porte pas cette ligne — il n'y a pas de titre à muter. Elle venait d'une "
                . 'boucle sur la catégorie « vente », qui ne distinguait pas les deux cas.',
        ],
        [
            'types'   => ['SOC-SARLU', 'SOC-SARL', 'SOC-SA', 'SOC-SAU', 'SOC-SAS', 'SOC-SASU', 'SOC-SNC', 'SOC-GIE'],
            'libelle' => 'Timbres & rôles',
            'motif'   => "Désactivé le 2026-10-30 : les notes de l'étude facturent les timbres et "
                . 'les rôles séparément et **à la page** (2 000 et 5 000 GNF, relevés sur une note '
                . "de 76 pages). Le forfait de 50 000 GNF n'apparaît sur aucune note. Remplacé par "
                . 'les deux lignes à la page.',
        ],
        [
            'types'   => ['VTE-IMM', 'VTE-SAN', 'VTE-FDS', 'VTE-VEH'],
            'libelle' => 'Timbres fiscaux & rôles',
            'motif'   => "Désactivé le 2026-10-30 : même motif que pour les constitutions — les "
                . "notes de l'étude portent deux lignes distinctes, comptées à la page.",
        ],
        // Les trois suivants : notes réelles KOUMI (325/MAB/2026) et NEXIUM (324/MAB/26) du
        // 2026-11-20, retrait confirmé par l'étude le même jour. Ils étaient `a_confirmer` et
        // ajoutaient 250 000 GNF qu'aucune note ne porte.
        [
            'types'   => ['SOC-SARLU', 'SOC-SARL', 'SOC-SA', 'SOC-SAU', 'SOC-SAS', 'SOC-SASU', 'SOC-SNC', 'SOC-GIE'],
            'libelle' => 'Enregistrement fiscal acte',
            'motif'   => "Désactivé le 2026-11-20 à la demande de l'étude : absent de ses notes de "
                . 'constitution (KOUMI 325, NEXIUM 324). Sa formalité doublait celle des « Droits '
                . "d'enregistrement des Statuts et de la DNSV » (mêmes pièces, même impôt).",
        ],
        [
            'types'   => ['SOC-SARLU', 'SOC-SARL', 'SOC-SA', 'SOC-SAU', 'SOC-SAS', 'SOC-SASU', 'SOC-SNC', 'SOC-GIE'],
            'libelle' => 'Enregistrement au Tribunal de Commerce (RCCM)',
            'motif'   => "Désactivé le 2026-11-20 à la demande de l'étude : absent de ses notes de "
                . 'constitution (KOUMI 325, NEXIUM 324), qui ne facturent que « Frais APIP et RCCM ».',
        ],
        [
            'types'   => ['SOC-SUC'],
            'libelle' => 'Enregistrement au Tribunal de Commerce (RCCM)',
            'motif'   => "Absent de la note de frais succursale de l'étude (2026-12-24, décision #202) : "
                . "l'immatriculation y est comprise dans les frais de l'APIP.",
        ],
        // ⚠️ En modification, ce tarif **générait la démarche de greffe** (« Extrait RCCM
        // modifié »). L'étude a confirmé le retrait le 2026-11-23 en le sachant : une modification
        // ne porte plus de formalité de greffe générée d'office.
        [
            'types'   => ['SOC-MOD'],
            'libelle' => 'Enregistrement au Tribunal de Commerce (RCCM)',
            'motif'   => "Désactivé le 2026-11-23 à la demande de l'étude, comme pour les constitutions. "
                . 'Il générait aussi la démarche de greffe de la modification : elle ne s\'ouvre plus d\'office.',
        ],
    ];

    /**
     * Les deux lignes à la page, ajoutées là où la note de l'étude les porte.
     *
     * `quantite_defaut` à zéro, comme sur la note : le nombre de pages n'est connu qu'une fois
     * l'acte rédigé. Une quantité par défaut inventée ferait apparaître un montant faux sur
     * chaque proforma.
     */
    private const LIGNES_A_LA_PAGE = [
        [
            'organisme'       => 'Impots',
            'libelle'         => 'Timbres fiscaux',
            'montant_fixe'    => self::TIMBRE_PAR_PAGE,
            'quantite_defaut' => 0,
            'par_page'        => true, // quantité = pages de la facture (2026-11-20)
            'base_calcul'     => 'montant_fixe',
            'description'     => 'Timbre fiscal : 2 000 GNF par page. Saisir le nombre de pages.',
            'ordre'           => 20,
        ],
        [
            'organisme'       => 'Impots',
            'libelle'         => 'Rôles',
            'montant_fixe'    => self::ROLE_PAR_PAGE,
            'quantite_defaut' => 0,
            'par_page'        => true,
            'base_calcul'     => 'montant_fixe',
            'description'     => 'Rôle : 5 000 GNF par page. Saisir le nombre de pages.',
            'ordre'           => 21,
        ],
    ];

    /** Types d'acte dont la note de frais porte des timbres et des rôles. */
    private const TYPES_AVEC_PAGES = [
        'SOC-SARLU', 'SOC-SARL', 'SOC-SA', 'SOC-SAU', 'SOC-SAS', 'SOC-SASU', 'SOC-SNC', 'SOC-GIE',
        'SOC-SUC', 'VTE-IMM', 'VTE-SAN', 'BAI-HAB', 'BAI-CON',
    ];

    private const SOURCE = "Note de frais de l'étude (Documents reçus, 2026)";

    public function run(): void
    {
        $types = TypeActe::pluck('id', 'code');

        // 1. Les montants relevés sur les notes.
        foreach (self::GRILLE as $code => $lignes) {
            if (! isset($types[$code])) {
                continue;
            }

            foreach ($lignes as $ligne) {
                Bareme::where('type_acte_id', $types[$code])
                    ->where('libelle', $ligne['cle'])
                    ->update(array_filter([
                        'taux'         => $ligne['taux'] ?? null,
                        'montant_fixe' => $ligne['montant_fixe'] ?? null,
                        'source'       => self::SOURCE . ' — ' . $code,
                        'a_confirmer'  => false,
                    ], fn ($v) => $v !== null));
            }
        }

        // 2. Les lignes à la page, là où la note les porte.
        foreach (self::TYPES_AVEC_PAGES as $code) {
            if (! isset($types[$code])) {
                continue;
            }

            self::poserLignesALaPage($types[$code]);
        }

        // 3. Ce que les notes contredisent.
        foreach (self::CONTREDITS as $contredit) {
            $ids = collect($contredit['types'])->map(fn ($c) => $types[$c] ?? null)->filter();

            if ($ids->isEmpty()) {
                continue;
            }

            Bareme::whereIn('type_acte_id', $ids)
                ->where('libelle', $contredit['libelle'])
                ->where('actif', true)
                ->update(['actif' => false, 'source' => $contredit['motif'], 'a_confirmer' => false]);
        }

        // 4. Le débours des constitutions, par tranche de capital.
        foreach (self::TYPES_CONSTITUTION as $code) {
            if (isset($types[$code])) {
                self::poserDebours($types[$code]);
            }
        }

        // 4 bis. La SAU avec Conseil d'Administration dépose ses PV et ses statuts.
        if (isset($types['SOC-SAU'])) {
            self::poserDroitsDepotSau($types['SOC-SAU']);
        }

        // 5. Tout tarif actif que ce seeder n'a pas sourcé reste facturable, mais le dit.
        $this->marquerLeReste();
    }

    /** Timbres fiscaux et rôles. Partagée avec la grille de succursale (`BaremeSeeder`). */
    public static function poserLignesALaPage(int $typeActeId): void
    {
        foreach (self::LIGNES_A_LA_PAGE as $ligne) {
            Bareme::updateOrCreate(
                ['type_acte_id' => $typeActeId, 'libelle' => $ligne['libelle']],
                [...$ligne, 'actif' => true, 'source' => self::SOURCE, 'a_confirmer' => false],
            );
        }
    }

    /**
     * Pose la ligne « Débours » d'une constitution. Partagée avec la migration qui l'installe sur
     * une base existante — une seule définition de la ligne.
     *
     * Un débours : jamais remisable (l'étude reverse ce qu'elle facture), aucune formalité.
     */
    public static function poserDebours(int $typeActeId): Bareme
    {
        return Bareme::updateOrCreate(
            ['type_acte_id' => $typeActeId, 'libelle' => 'Débours'],
            [
                'organisme'        => 'Autre',
                'base_calcul'      => 'montant_fixe',
                'montant_fixe'     => self::DEBOURS_PAR_DEFAUT,
                'tranches'         => null,
                'quantite_defaut'  => 1,
                'remise_autorisee' => false,
                'genere_formalite' => false,
                'description'      => 'Débours (valeur par défaut, modifiable sur la note).',
                'source'           => self::SOURCE_DEBOURS,
                'a_confirmer'      => false,
                'actif'            => true,
                'ordre'            => 22,
            ],
        );
    }

    /**
     * Les montants relevés sur la note de frais d'un type — lus par la migration qui ouvre la SAU
     * sur une base existante, pour ne pas les écrire deux fois.
     *
     * @return array<string, int> libellé => montant fixe
     */
    public static function montantsReleves(string $code): array
    {
        return array_column(self::GRILLE[$code] ?? [], 'montant_fixe', 'cle');
    }

    /**
     * « Droits d'enregistrement de l'acte de dépôt et des PV : 3 × 100 000 » (note n° 288/24) :
     * seulement pour une SAU avec Conseil d'Administration. Avec un Administrateur Général, les
     * statuts sont notariés et rien n'est déposé au rang des minutes.
     */
    public static function poserDroitsDepotSau(int $typeActeId): Bareme
    {
        return Bareme::updateOrCreate(
            ['type_acte_id' => $typeActeId, 'libelle' => "Droits d'enregistrement de l'acte de dépôt et des PV"],
            [
                'organisme'              => 'Impots',
                'base_calcul'            => 'montant_fixe',
                'montant_fixe'           => 100_000,
                'quantite_defaut'        => 3,
                'condition_modification' => \App\Enums\VarianteSau::ConseilAdministration->value,
                'remise_autorisee'       => false,
                'genere_formalite'       => false,
                'description'            => "Acte de dépôt et procès-verbaux d'une SAU avec Conseil d'Administration.",
                'source'                 => self::SOURCE . ' — SOC-SAU, note n° 288/24',
                'a_confirmer'            => false,
                'actif'                  => true,
                'ordre'                  => 3,
            ],
        );
    }

    /**
     * Note la provenance de tout tarif actif dont aucune note de frais ne donne le montant.
     *
     * Ces tarifs étaient en plus marqués « à confirmer », mention affichée sur la note du client
     * (2026-10-30). L'étude l'a fait retirer le 2026-12-17 : un montant de barème est la valeur
     * par défaut, que l'on modifie sur la note comme toute ligne. Seule la provenance reste,
     * à l'écran Barèmes — c'est une information, pas un avertissement.
     */
    private function marquerLeReste(): void
    {
        Bareme::where('actif', true)
            ->whereNull('source')
            ->update([
                'source' => "Aucune note de frais de l'étude ne donne ce montant (constat du 2026-10-30).",
            ]);
    }
}
