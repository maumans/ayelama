<?php

namespace App\Support;

use App\Enums\EtapeDossier;
use App\Enums\VarianteVente;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Models\Partie;

/**
 * Les documents d'une vente se choisissent dossier par dossier (module Vente, lot 2).
 *
 * Avant, un modèle actif était produit dans **toutes** les ventes du type : l'étude laissait donc
 * inactifs sa procuration, son préavis et ses quittances. Chaque document porte désormais une
 * présélection, lue dans les réponses du dossier, que l'étude peut cocher ou décocher.
 *
 * Seul l'**écart** à la présélection est enregistré (`dossiers.documents_choisis`) : tant que
 * personne n'a tranché, une réponse corrigée change la présélection.
 *
 * Les ventes de fonds de commerce et de véhicule sont hors du module : rien ne change pour elles.
 */
final class DocumentsVente
{
    public const TYPES_ACTES = ['VTE-IMM', 'VTE-SAN', 'VTE-MEU'];

    /** Produite à la demande, une par versement : jamais avec les autres documents. */
    public const QUITTANCE = 'quittance';

    public const CLE_PROCURATION = 'procuration.par_etude';
    public const CLE_OCCUPE      = 'bien.occupe';
    public const CLE_ISSUE       = 'bien.occupation_issue';

    /** Ce que devient un bien occupé ⇒ document. Miroir de `ISSUES_OCCUPATION` (questionnaires.js). */
    public const ISSUES = [
        'preavis'                => 'Le locataire part',
        'notification_locataire' => 'Le bail continue',
        'engagement_liberation'  => 'Le vendeur libère les lieux',
    ];

    /** Réponses dont dépendent les documents. Miroir de `CHAMPS_CHOIX_VENTE` (questionnaires.js). */
    public const CLES = [
        VarianteVente::CLE_VENDEUR, VarianteVente::CLE_ACQUEREUR,
        self::CLE_PROCURATION, self::CLE_OCCUPE, self::CLE_ISSUE, SuccessionVente::CLE_PV,
    ];

    /** Seule origine que le texte de l'étude sait raconter. Miroir de `ORIGINES_BIEN` (questionnaires.js). */
    public const ORIGINE_ACHAT = 'Achat';

    /** Cas de faveur de l'article 534 du CGI. Miroir de `REGIMES_FISCAUX_VENTE` (questionnaires.js). */
    public const TARIF_NORMAL = 'Tarif normal';
    public const FAVEURS = [
        'Bâtiment à démolir pour reconstruire',
        "Terrain destiné à des maisons exclusivement d'habitation",
        'Achat par une entreprise industrielle pour son exploitation',
    ];

    /** Le cas de faveur que la clause du contrat décrit, par type d'acte. */
    public const FAVEUR_DU_CONTRAT = ['VTE-SAN' => self::FAVEURS[0], 'VTE-IMM' => self::FAVEURS[1]];

    /** Documents facultatifs, dans l'ordre d'affichage. Tout autre type est présélectionné toujours. */
    public const FACULTATIFS = [
        'bordereau', 'procuration', 'pv_societe', 'pv_conseil_famille', 'feuille_presence', 'preavis', 'notification_locataire', 'engagement_liberation',
    ];

    /** La vente relève d'un cas de faveur de l'article 534 : droits d'enregistrement au taux réduit. */
    public static function enFaveur(\App\Models\Dossier $dossier): bool
    {
        return self::concerne($dossier->typeActe?->code)
            && in_array($dossier->questionnaire?->donnees['fiscalite.regime'] ?? null, self::FAVEURS, true);
    }

    public static function concerne(?string $codeTypeActe): bool
    {
        return in_array($codeTypeActe, self::TYPES_ACTES, true);
    }

    /** @return array{0: bool, 1: string} présélectionné, et la règle qui le dit */
    public static function preselection(string $type, array $donnees, EtapeDossier $etape): array
    {
        if (isset(self::ISSUES[$type])) {
            return [
                self::estVrai($donnees[self::CLE_OCCUPE] ?? null) && ($donnees[self::CLE_ISSUE] ?? null) === self::ISSUES[$type],
                'Bien occupé : ' . mb_strtolower(self::ISSUES[$type]),
            ];
        }

        return match ($type) {
            'bordereau'     => [$etape->ordre() >= EtapeDossier::Formalites->ordre(), "À l'étape Formalités"],
            'procuration'   => [self::estVrai($donnees[self::CLE_PROCURATION] ?? null), "Une partie est représentée et l'étude rédige la procuration"],
            // Le texte de l'étude autorise un **achat** : il ne convient pas à une société qui vend.
            'pv_societe'    => [VarianteVente::estSociete($donnees[VarianteVente::CLE_ACQUEREUR] ?? null), "L'acheteur est une société"],
            'pv_conseil_famille', 'feuille_presence' => [SuccessionVente::pvParEtude($donnees), "Des héritiers vendent et l'étude établit le procès-verbal"],
            self::QUITTANCE => [false, 'À la demande, une par versement'],
            default         => [true, 'Toujours'],
        };
    }

    /** Les types que le module connaît : un seul document de chaque par vente. */
    private static function typesConnus(): array
    {
        return ['acte_principal', 'page_garde', ...self::FACULTATIFS];
    }

    /** Un document de ce type est-il déjà au dossier, produit par un modèle (même remplacé depuis) ? */
    public static function dejaAuDossier(Dossier $dossier, string $type): bool
    {
        if (! in_array($type, self::typesConnus(), true)) {
            return false;
        }
        $duType = $dossier->documents->where('categorie', $type);

        // `modele_acte_id` n'existe pas sur les plus anciens : leur nom est alors celui du modèle.
        return $duType->contains(fn ($d) => $d->modele_acte_id !== null)
            // Le conseil de famille ne se tient qu'une fois : déposé sous n'importe quel nom, il est là.
            || ($type === 'pv_conseil_famille' && $duType->isNotEmpty())
            || ($duType->isNotEmpty() && ModeleActe::pourTypeActe($dossier->type_acte_id)
                ->where('type_document', $type)->whereIn('nom', $duType->pluck('nom'))->exists());
    }

    /** Un acompte ne se refait pas avec le modèle du solde. */
    public static function memeQuittance(string $a, string $b): bool
    {
        $nature = fn (string $nom) => preg_match('/solde|acompte/iu', $nom, $m) ? mb_strtolower($m[0]) : null;

        return $nature($a) === $nature($b) || $nature($a) === null || $nature($b) === null;
    }

    public static function estRetenu(string $type, array $donnees, EtapeDossier $etape, ?array $choix = null): bool
    {
        if ($type === self::QUITTANCE) {
            return false;
        }

        return (bool) ($choix[$type] ?? self::preselection($type, $donnees, $etape)[0]);
    }

    /**
     * Ne garder, parmi les actes prévus par les modèles, que ceux que le dossier demande.
     *
     * @param  array<int, array{type_document: string}> $prevus
     * @return array<int, array{type_document: string}>
     */
    public static function retenir(?string $codeTypeActe, array $prevus, array $donnees, EtapeDossier $etape, ?array $choix = null): array
    {
        if (! self::concerne($codeTypeActe)) {
            return $prevus;
        }

        return array_values(array_filter(
            $prevus,
            fn (array $p) => self::estRetenu($p['type_document'], $donnees, $etape, $choix),
        ));
    }

    /** @return \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, ModeleActe>> */
    private static function modeles(Dossier $dossier): \Illuminate\Support\Collection
    {
        $variante = VariantesTypeActe::valeursDuDossier($dossier)[0] ?? null;

        return ModeleActe::pourTypeActe($dossier->type_acte_id)->with('rattachements')->orderBy('id')->get()
            ->filter(fn (ModeleActe $m) => $m->applicablePour($dossier->typeActe, $variante))
            ->groupBy('type_document');
    }

    /** @return array<int, array{id: int, nom: string}> les modèles de quittance actifs pour ce dossier */
    public static function quittances(Dossier $dossier, ?\Illuminate\Support\Collection $modeles = null): array
    {
        return ($modeles ?? self::modeles($dossier))->get(self::QUITTANCE, collect())->where('est_actif', true)
            ->map(fn (ModeleActe $m) => ['id' => $m->id, 'nom' => $m->nom, 'modele_absent' => ! CheminModele::existe($m->chemin_fichier)])->values()->all();
    }

    /**
     * Ce que la fiche du dossier affiche : les documents, les quittances possibles, les manques.
     *
     * @param  array<int, string>|null $productibles types ouverts à l'utilisateur ; `null` = tous
     * @return array{documents: array<int, array<string, mixed>>, quittances: array<int, array{id: int, nom: string}>, avertissements: array<int, string>}|null
     */
    public static function pourDossier(Dossier $dossier, ?array $productibles = null): ?array
    {
        if (! self::concerne($dossier->typeActe?->code)) {
            return null;
        }

        $donnees  = $dossier->questionnaire?->donnees ?? [];
        $modeles  = self::modeles($dossier);
        // Un acte resté sans fichier attend son modèle : il n'est pas « présent ».
        $presents = $dossier->documents->reject->attendSonModele()->pluck('nom')->all();
        $types    = collect(['acte_principal', 'page_garde', ...self::FACULTATIFS, ...$modeles->keys()])
            ->unique()->reject(self::QUITTANCE);

        $documents = [];
        foreach ($types as $type) {
            $duType  = $modeles->get($type, collect());
            $actifs  = $duType->where('est_actif', true);
            [$preselectionne, $regle] = self::preselection($type, $donnees, $dossier->etape);
            $coche   = self::estRetenu($type, $donnees, $dossier->etape, $dossier->documents_choisis);
            // Un modèle inactif d'un type inconnu du module (essai, annexe mise de côté) ne se propose
            // pas d'office : rien ne dit que l'étude le veut dans cette vente.
            if ($actifs->isEmpty() && ! in_array($type, self::typesConnus(), true)) {
                [$preselectionne, $regle] = [false, 'Modèle inactif : à cocher au besoin'];
                $coche = (bool) ($dossier->documents_choisis[$type] ?? false);
            }
            // Sans modèle en service, un document déposé à la main avec ce type fait l'affaire.
            $present = $actifs->isNotEmpty()
                ? $actifs->every(fn (ModeleActe $m) => in_array($m->nom, $presents, true)) || (self::dejaAuDossier($dossier, $type)
                    && $dossier->documents->where('categorie', $type)->reject->attendSonModele()->isNotEmpty())
                : $dossier->documents->contains('categorie', $type);

            // Ni modèle ni besoin : la ligne n'apprendrait rien. Le bordereau est propre au titre foncier.
            if ($duType->isEmpty() && (! $coche || ($type === 'bordereau' && $dossier->typeActe->code !== 'VTE-IMM'))) {
                continue;
            }

            $documents[] = [
                'a_deposer'      => $coche && ! $present && $actifs->isEmpty(),
                'type'           => $type,
                'label'          => $type === 'acte_principal' ? 'Contrat de vente' : (ModeleActe::TYPES_DOCUMENT[$type] ?? $type),
                'coche'          => $coche,
                'preselectionne' => $preselectionne,
                'modifiable'     => $productibles === null || in_array($type, $productibles, true),
                'regle'          => $regle,
                'etat'           => match (true) {
                    $present              => 'present',
                    $actifs->isNotEmpty() && ! $actifs->contains(fn (ModeleActe $m) => CheminModele::existe($m->chemin_fichier)) => 'modele_absent',
                    $actifs->isNotEmpty() => 'a_produire',
                    $duType->isNotEmpty() => 'inactif',
                    default               => 'sans_modele',
                },
            ];
        }

        return [
            'documents'      => $documents,
            'quittances'     => self::quittances($dossier, $modeles),
            'annexes'        => SuccessionVente::concerne($dossier->typeActe->code, $donnees) ? array_column(SuccessionVente::annexes($donnees), 'libelle') : [],
            'avertissements' => [
                ...self::avertissements($dossier->typeActe->code, $donnees),
                ...self::piecesEnAlerte($dossier),
            ],
        ];
    }

    /** @return array<int, string> ce que les textes de l'étude ne couvrent pas */
    private static function avertissements(string $codeTypeActe, array $donnees): array
    {
        $vendeur   = VarianteVente::estSociete($donnees[VarianteVente::CLE_VENDEUR] ?? null);

        $succession = SuccessionVente::concerne($codeTypeActe, $donnees);

        $origine = $donnees['bien.origine_mode'] ?? null;
        $regime  = $donnees['fiscalite.regime'] ?? null;
        $clause  = self::FAVEUR_DU_CONTRAT[$codeTypeActe] ?? null;

        return array_values(array_filter([
            RedactionVente::natureMelangee($donnees)
                ? "Une personne et une société sont du même côté : l'acte cite les deux, mais ne présente en détail que celles de la même nature que la première. Ajoutez l'autre présentation."
                : null,
            ! $succession && RedactionVente::plusieurs($donnees, 'pp') || RedactionVente::plusieurs($donnees, 'acq')
                ? "Plusieurs vendeurs ou acquéreurs : la suite des textes reste écrite pour « LE VENDEUR » et « L'ACQUEREUR ». Relisez les accords."
                : null,
            $codeTypeActe === 'VTE-IMM' && RedactionVente::plusieurs($donnees, 'acq')
                ? 'Plusieurs acquéreurs : la quittance avec titre foncier ne présente que le premier. Ajoutez les autres.'
                : null,
            self::estVrai($donnees[self::CLE_PROCURATION] ?? null) && ! self::estVrai($donnees['pp.est_represente'] ?? null)
                ? "Le modèle de procuration ne sert qu'au premier vendeur : il ne convient pas à une autre partie représentée."
                : null,
            // Des héritiers ont leur propre modèle : le texte « acheté par le vendeur » n'y est pas.
            ! $succession && filled($origine) && $origine !== self::ORIGINE_ACHAT
                ? "Le vendeur n'a pas acheté le bien ({$origine}) : le texte sur l'origine de propriété ne convient pas, l'étude doit fournir la rédaction."
                : null,
            $clause && in_array($regime, self::FAVEURS, true) && $regime !== $clause
                ? "Le cas de faveur choisi n'est pas celui que décrit la clause du contrat (article 534) : elle n'est pas écrite dans l'acte, l'étude doit fournir le texte."
                : null,
            $codeTypeActe === 'VTE-IMM' && ! empty($donnees['echeancier'])
                && (collect($donnees['echeancier'])->where('nature', 'Acompte')->isEmpty() || collect($donnees['echeancier'])->where('nature', 'Solde')->count() > 1)
                ? 'Le contrat avec titre foncier prévoit un ou plusieurs acomptes, puis un solde : votre échéancier est différent, complétez le prix dans l’acte.'
                : null,
            $codeTypeActe === 'VTE-SAN' && collect($donnees['echeancier'] ?? [])->contains(fn ($v) => ($v['nature'] ?? null) === 'Acompte')
                ? 'Un acompte est prévu, mais le contrat sans titre foncier dit que le prix entier est déjà payé : relisez-le.'
                : null,
            RedactionVente::bailContinue($donnees)
                ? "Le bail continue, mais le contrat dit l'immeuble « libre de tout locataire ou occupant » : le passage est surligné dans l'acte, l'étude doit fournir la rédaction."
                : null,
            $codeTypeActe === 'VTE-IMM' && VarianteVente::estSociete($donnees[VarianteVente::CLE_ACQUEREUR] ?? null) && RedactionVente::parActions($donnees['acq.forme'] ?? null)
                ? "L'acheteur est une société par actions : le procès-verbal écrit la qualité saisie et « actions », mais garde « les Associés » et « la gérance ». Rédaction à valider par l'étude."
                : null,
            $vendeur ? "Le vendeur est une société : l'étude n'a pas fourni de modèle pour le procès-verbal qui autorise la vente. Déposez-le vous-même." : null,
        ]));
    }

    /** @return array<int, string> pièces demandées qui manquent sans empêcher d'avancer */
    private static function piecesEnAlerte(Dossier $dossier): array
    {
        if (! $dossier->pieces_vente_exigees) {
            return [];
        }

        $manques = $dossier->parties
            ->flatMap(fn (Partie $p) => $p->piecesChecklist())
            ->filter(fn (array $piece) => ! $piece['est_fourni'] && in_array($piece['categorie'], Partie::PIECES_FACULTATIVES, true))
            ->map(fn (array $piece) => str_replace(' (facultatif)', '', $piece['label']))
            ->unique();

        return $manques->isEmpty() ? [] : ['Pièces non fournies, sans blocage : ' . $manques->implode(', ') . '.'];
    }

    /** Une case cochée arrive en booléen du formulaire, en texte de l'adresse d'un aperçu. */
    private static function estVrai(mixed $valeur): bool
    {
        return filter_var($valeur, FILTER_VALIDATE_BOOLEAN);
    }
}
