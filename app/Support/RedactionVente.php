<?php

namespace App\Support;

use App\Enums\MoyenPaiement;
use App\Enums\VarianteVente;
use App\Models\Dossier;
use App\Models\VersementPrix;
use App\Services\NombreEnLettres;
use Illuminate\Support\Carbon;

/**
 * Ce que les actes d'une vente écrivent sans que personne le saisisse (module Vente, lot 4) :
 * accords, pièce d'identité rédigée, régime matrimonial, comparution, prix, date de l'acte.
 *
 * Même place que {@see RedactionSau} et {@see RedactionSuccursale}, et même règle : une donnée
 * absente rend des **pointillés**, jamais un blanc. D'où `sansVides()` avant tout calcul, et les
 * clés simplement omises quand on ne sait pas — le générateur y met les pointillés.
 *
 * Plusieurs vendeurs ou acquéreurs : les modèles de l'étude n'en présentent qu'un de chaque côté.
 * {@see preparer()} recopie les paragraphes de comparution **du modèle**, avec leur mise en forme,
 * et accorde les quelques mots dont ces personnes sont le sujet. « LE VENDEUR » et « L'ACQUEREUR »
 * restent au singulier : ce sont les termes que l'acte définit pour l'ensemble d'un côté.
 *
 * ⚠️ Miroir assumé dans `tools/generer-balises-resolvables.mjs`.
 */
final class RedactionVente
{
    /** Partie principale ⇒ bloc des personnes ajoutées. Miroir de `BLOCS_VENTE` (questionnaires.js). */
    public const BLOCS = ['pp' => 'co_vendeurs', 'acq' => 'co_acquereurs'];

    /** Date de l'acte, quand elle est fixée avant la signature. */
    public const CLE_DATE = 'vente.date_acte';

    private const P = RedactionSau::POINTILLES;

    /** « à usage … ». Miroir de `USAGES_BIEN` (questionnaires.js) ; un autre texte est repris tel quel. */
    private const USAGES = ['Habitation' => 'd’habitation', 'Commercial' => 'de commerce'];

    /** « sous le régime de la … » : la forme de l'étude pour la séparation, « des biens ». */
    private const REGIMES = ['Séparation de biens' => 'séparation des biens'];

    /**
     * Les ajouts, à poser **par-dessus** les données (déjà passées par `sansVides()`).
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, mixed>
     */
    public static function ajouts(array $donnees, ?string $nomActe = null, ?string $typeDocument = null): array
    {
        $ajouts = [];

        foreach (self::BLOCS as $prefixe => $bloc) {
            $principale = [];
            foreach ($donnees as $cle => $valeur) {
                if (str_starts_with($cle, "{$prefixe}.")) {
                    $principale[substr($cle, strlen($prefixe) + 1)] = $valeur;
                }
            }
            $autres = self::lignes($donnees, $bloc);
            foreach (RedactionSuccession::anneeSeule($principale) + self::partie($principale) as $cle => $valeur) {
                $ajouts["{$prefixe}.{$cle}"] = $valeur;
            }
            // La procuration n'est donnée que par une personne : elle reste au singulier.
            if ($autres !== [] && $typeDocument !== 'procuration') {
                $ajouts[$bloc] = array_map(fn (array $l) => RedactionSuccession::anneeSeule($l) + self::partie($l) + $l, $autres);
                $ajouts = array_merge($ajouts, self::pluriel($prefixe, [$principale, ...$autres]));
                $ajouts["{$prefixe}.autres"] = self::enumerer(array_map(self::nom(...), $autres));
            }
        }

        $prix = VariantesRedaction::nombre($donnees['bien.prix_vente_chiffres'] ?? null);
        if ($prix !== null && $prix > 0) {
            $ajouts['bien.prix_elision'] = self::elision($prix);
        }
        if (($usage = self::texte($donnees['bien.usage'] ?? null)) !== null) {
            $ajouts['bien.usage_de'] = self::USAGES[$usage] ?? mb_strtolower($usage, 'UTF-8');
        }
        if (($articles = self::articles($donnees)) !== null) {
            $ajouts['bien.articles_phrase'] = $articles;
        }

        if (SuccessionVente::vendeurEstUneSuccession($donnees)) {
            $ajouts = array_merge($ajouts, RedactionSuccession::ajouts($donnees));
            // Les acquéreurs suivent le dernier vendeur, chacun à son rang.
            foreach ($ajouts[self::BLOCS['acq']] ?? [] as $i => $ligne) {
                $ajouts[self::BLOCS['acq']][$i]['rang'] = (string) ((int) $ajouts['acq.rang'] + $i + 1);
            }
        }

        return $ajouts + self::montants($donnees, $prix, $nomActe) + self::procesVerbal($donnees);
    }

    /**
     * La date que porte l'acte, `null` tant qu'elle n'est pas fixée — jamais celle de la génération.
     *
     * Une procuration est datée d'avant la vente : par sa propre date. Une quittance l'est du
     * versement qu'elle constate ; produite sans versement, elle garde des pointillés.
     */
    public static function dateActe(Dossier $dossier, ?string $typeDocument, ?VersementPrix $versement = null): ?Carbon
    {
        $donnees = $dossier->questionnaire?->donnees ?? [];
        $lire = function (string $cle) use ($donnees): ?Carbon {
            $valeur = DatesDonnees::normaliser([$cle => $donnees[$cle] ?? null])[$cle];

            return is_string($valeur) && preg_match('#^\d{2}/\d{2}/\d{4}$#', $valeur)
                ? Carbon::createFromFormat('d/m/Y', $valeur)->startOfDay() : null;
        };

        return match ($typeDocument) {
            DocumentsVente::QUITTANCE => $versement?->date_versement,
            'procuration'             => $lire('pp.repr_titre_date'),
            // Le conseil de famille précède la vente : ses actes portent sa date, jamais celle du contrat.
            'pv_conseil_famille', 'feuille_presence' => $lire('pvf.date'),
            default                   => $dossier->derniereSignature() ?? $lire(self::CLE_DATE),
        };
    }

    /**
     * Ce qui ne vient pas du questionnaire (lot 5) : le versement que constate une quittance, et les
     * numéros du dépôt à la Conservation foncière. À poser par-dessus {@see ajouts()}.
     *
     * @return array<string, string>
     */
    public static function suivi(Dossier $dossier, ?VersementPrix $versement): array
    {
        return array_filter([
            'versement.montant_chiffres' => $versement ? (string) round((float) $versement->montant) : null,
            'versement.cheque_numero'    => $versement?->cheque_numero,
            'versement.banque'           => $versement?->banque,
            'versement.beneficiaire'     => $versement?->beneficiaire,
            // Pas une balise : ce qui choisit le texte du paiement (`retouchesQuittance()`).
            'versement.moyen'            => $versement ? ($versement->moyen?->value ?? 'inconnu') : null,
            'versement.nature_acte'      => $versement?->nature,
            'versement.elision'          => self::elision($versement ? (float) $versement->montant : null),
            'bien.bordereau_numero'      => $dossier->bordereau_numero,
            'bien.registre_numero'       => $dossier->registre_numero,
            'bien.registre_date_court'   => $dossier->registre_date ? VariantesRedaction::dateCourte($dossier->registre_date) : null,
        ], filled(...));
    }

    /**
     * Les balises de date d'une vente. Sans date : l'année en cours, et des pointillés pour le jour,
     * comme dans les originaux de l'étude.
     *
     * @return array<string, string>
     */
    public static function balisesDate(?Carbon $date): array
    {
        return [
            'date_acte_jma'             => $date?->format('d/m/Y') ?? self::P,
            'annee_lettres'             => NombreEnLettres::millesime(($date ?? now())->year),
            'date_acte_lettres'         => $date ? NombreEnLettres::dateJourMois($date) : self::P,
            'date_acte_lettres_complete' => ($date ? NombreEnLettres::dateJourMois($date) : self::P) . ' ' . NombreEnLettres::millesime(($date ?? now())->year),
            'date_acte_court'           => $date ? (VariantesRedaction::dateCourte($date) ?? self::P) : self::P,
        ];
    }

    /**
     * Ce qui se fait sur le modèle **avant** de le remplir. Rien n'est touché dans une vente entre
     * deux personnes au tarif de faveur du contrat : le texte est alors celui du fichier.
     *
     * @param  array<string, mixed>  $donnees  déjà enrichies par `ajouts()`
     * @return array<int, string>  ce qui était à retirer et n'a pas été trouvé dans le modèle
     */
    public static function preparer(GabaritWord $gabarit, array $donnees, ?string $codeTypeActe, ?string $typeDocument): array
    {
        $introuvables = [];
        $contrat = $typeDocument === 'acte_principal';

        // La procuration est celle d'une seule personne : les autres vendeurs ne la donnent pas.
        if ($typeDocument !== 'procuration') {
            $decalage = 0;
            foreach (self::BLOCS as $prefixe => $bloc) {
                $lignes = self::lignes($donnees, $bloc);
                $semblables = array_keys(array_filter(
                    $lignes,
                    fn (array $l) => self::estSociete($l) === VarianteVente::estSociete($donnees["{$prefixe}.type_personne"] ?? null),
                ));
                $gabarit->repeterComparution($prefixe, $bloc, array_map(fn (int $i) => $i + 1, $semblables), $decalage);
                $decalage += count($semblables);
                if ($lignes !== []) {
                    $gabarit->ajouterApresLeNom($prefixe, 'autres');
                    $gabarit->accorder(self::accordsPluriel($prefixe, self::genre([self::sousEspace($donnees, $prefixe), ...$lignes])));
                }
            }
        }

        // « représentée par son Gérant », « par sa Directrice Générale ».
        $feminins = [];
        foreach (self::BLOCS as $prefixe => $bloc) {
            if (self::demandeSa($donnees["{$prefixe}.repr_qualite"] ?? null)) {
                $feminins['/par (son) \$\{' . $prefixe . '\.repr_qualite\}/u'] = 'sa';
            }
            foreach (self::lignes($donnees, $bloc) as $i => $ligne) {
                if (self::demandeSa($ligne['repr_qualite'] ?? null)) {
                    $feminins['/par (son) \$\{' . $bloc . '\.repr_qualite#' . ($i + 1) . '\}/u'] = 'sa';
                }
            }
        }
        $gabarit->accorder($feminins);
        $gabarit->accorder(self::accordsSinguliers($donnees));
        $gabarit->accorder(RedactionSuccession::retouches($donnees));

        // Le texte de l'étude ne connaît que l'achat. En attendant sa rédaction pour un héritage ou une
        // donation, il reste, surligné : l'avertissement à l'écran ne suit pas l'acte imprimé.
        if ($contrat && ! SuccessionVente::vendeurEstUneSuccession($donnees) && filled($donnees['bien.origine_mode'] ?? null) && $donnees['bien.origine_mode'] !== DocumentsVente::ORIGINE_ACHAT) {
            $gabarit->surligner('/pour l.avoir acquis de \$\{[^}]+\}(?: \$\{[^}]+\})?/u');
        }

        // Ce que le texte de l'étude fixe et que le dossier contredit (contrôle du 2026-12-29). Fait ici et
        // non dans les fichiers : les modèles déjà installés, ou retouchés depuis, en profitent aussi.
        $gabarit->accorder(match ($typeDocument) {
            'acte_principal'           => self::retouchesContrat($donnees),
            DocumentsVente::QUITTANCE  => self::retouchesQuittance($donnees),
            'pv_societe'               => self::retouchesProcesVerbal($donnees),
            default                    => [],
        });
        // Sans délai, « Passé ce délai … déguerpissement forcé » n'a plus d'objet : le contrat sans titre
        // foncier, qui s'arrête à « occupant », ne l'écrit pas non plus.
        if ($contrat && $codeTypeActe === 'VTE-IMM' && self::sansDelai($donnees)) {
            $gabarit->oterParagraphes('/^\s*Passé ce délai et sans mise à disposition du bien/u');
        }
        if ($contrat && self::bailContinue($donnees)) {
            $gabarit->surligner('/libre de tout locataire ou occupant/u');
        }

        if ($contrat && self::clauseARetirer($codeTypeActe, $donnees)
            && ! $gabarit->oterParagraphes('/ARTICLE 534 DU CODE/u', '/tarif de faveur/u')) {
            $introuvables[] = "la clause de faveur de l'article 534";
        }
        if ($contrat && $codeTypeActe === 'VTE-MEU' && self::sansAccessoires($donnees)
            && ! $gabarit->oterParagraphes('/^\s*ET LEURS ACCESSOIRES\.?\s*$/u')) {
            $introuvables[] = 'la ligne « ET LEURS ACCESSOIRES »';
        }

        return $introuvables;
    }

    /** « d’UN MILLIARD », mais « de DEUX MILLIARDS » ; « de » devant des pointillés. */
    private static function elision(?float $montant): string
    {
        return $montant !== null && preg_match('/^UN\b/u', NombreEnLettres::convertir($montant, '')) ? 'd’' : 'de ';
    }

    /**
     * Contrat : l'origine des fonds saisie à la place de « fonds propres », et un délai de libération
     * seulement s'il y a quelqu'un à faire partir. La durée du modèle est celle du préavis du
     * locataire : quand c'est le vendeur qui part, c'est son délai, ou à défaut la seule date.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    private static function retouchesContrat(array $donnees): array
    {
        $accords = [
            '/ce qui est (acceptée) par lui/u'         => 'accepté',
            '/acquisition au moyen de (fonds propres)/u' => '${acq.origine_fonds}',
        ];
        // « d’un prêt », « d’une vente », « d’économies ».
        if (preg_match('/^[aeiouyéèê]/iu', (string) self::texte($donnees['acq.origine_fonds'] ?? null))) {
            $accords['/acquisition au moyen (de )\$\{acq\.origine_fonds\}/u'] = 'd’';
        }
        $libre = 'libre de tout locataire ou occupant';
        $duree = '\$\{bien\.preavis_duree_chiffres\}';
        if (self::sansDelai($donnees)) {
            return $accords + ['/' . $libre . '(\s+dans un délai de ' . $duree . '.*?\$\{bien\.liberation_date_texte\})/u' => ''];
        }
        if (($donnees[DocumentsVente::CLE_ISSUE] ?? null) === DocumentsVente::ISSUES['engagement_liberation']) {
            return $accords + (self::texte($donnees['bien.liberation_delai_chiffres'] ?? null) === null
                ? ["/{$libre}(\s+dans un délai de {$duree} mois à partir de la signature des présentes)(?=,)/u" => '']
                : ["/{$libre} dans un délai de ({$duree}) mois/u" => '${bien.liberation_delai_chiffres}']);
        }

        return $accords;
    }

    /** Personne à faire partir : bien libre, ou locataire qui reste. */
    private static function sansDelai(array $donnees): bool
    {
        $occupe = $donnees[DocumentsVente::CLE_OCCUPE] ?? null;
        // Un dossier d'avant la question « Le bien est occupé » garde le délai qu'il porte.
        $anterieur = $occupe === null && array_filter([$donnees['bien.preavis_duree_chiffres'] ?? null, $donnees['bien.liberation_date'] ?? null], filled(...)) !== [];

        return self::bailContinue($donnees) || (! filter_var($occupe, FILTER_VALIDATE_BOOLEAN) && ! $anterieur);
    }

    /** Le locataire reste : « libre de tout locataire ou occupant » est alors faux. */
    public static function bailContinue(array $donnees): bool
    {
        return filter_var($donnees[DocumentsVente::CLE_OCCUPE] ?? null, FILTER_VALIDATE_BOOLEAN)
            && ($donnees[DocumentsVente::CLE_ISSUE] ?? null) === DocumentsVente::ISSUES['notification_locataire'];
    }

    /**
     * La quittance sans titre foncier attestait le **prix entier** et son solde, quel que soit l'argent
     * reçu. Elle n'atteste plus que le versement enregistré ; sans lui, des pointillés. Pour un
     * acompte, les mots sont ceux de la quittance d'acompte de l'étude (avec titre foncier).
     *
     * Deux autres affirmations du modèle (2026-12-30) : le vendeur comparaîtrait toujours lui-même —
     * représenté, il l'est par la mention du contrat — et le paiement serait toujours un chèque de
     * l'office. Pour un autre moyen, le texte est celui des réglages ({@see TextesQuittance}) ; sans
     * texte, des pointillés signalés, jamais un chèque qui n'existe pas.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    private static function retouchesQuittance(array $donnees): array
    {
        $nature = $donnees['versement.nature_acte'] ?? null;

        $accords = [];
        foreach (['pp', self::BLOCS['pp']] as $qui) {
            $lignes = $qui === 'pp' ? ['' => self::sousEspace($donnees, 'pp') + ['comparution' => $donnees['pp.comparution'] ?? null]]
                : collect(self::lignes($donnees, $qui))->keyBy(fn ($l, int $i) => '#' . ($i + 1))->all();
            foreach ($lignes as $rang => $ligne) {
                if (! self::estSociete($ligne) && str_starts_with((string) ($ligne['comparution'] ?? ''), 'A ce, représenté')) {
                    $accords['/\$\{' . $qui . '\.regime_phrase' . $rang . '\} sous sa seule responsabilité(\.)/u'] = '. ${' . $qui . '.comparution' . $rang . '}.';
                }
            }
        }
        if (($moyen = $donnees['versement.moyen'] ?? null) !== null) {
            $texte = TextesQuittance::pour($moyen);
            if ($texte !== null || $moyen !== MoyenPaiement::Cheque->value) {
                $accords['/Francs Guinéens (par chèque numéro .+?)\.?\s*$/u'] = $texte ?? '${versement.mode_paiement}';
            }
            if ($texte !== null) {
                $accords['/DE FRANCS GUINEENS()\s*, de\s*:/u'] = ' ' . $texte;
            }
        }

        return $accords + [
            '/(\$\{bien\.prix_elision\})/u'         => '${versement.elision}',
            '/(\$\{bien\.prix_vente_lettres\})/u'   => '${versement.montant_lettres}',
            '/(\$\{bien\.prix_vente_chiffres\})/u'  => '${versement.montant_chiffres}',
        ] + match ($nature) {
            'Solde'   => [],
            'Acompte' => ['/représente (le solde) sur le prix de vente/u' => 'l’acompte', '/vaut (solde du) prix de vente/u' => 'acompte sur le'],
            default   => ['/représente (le solde) sur le prix de vente/u' => '${versement.nature_acte}', '/vaut (solde du) prix de vente/u' => '${versement.nature_acte} sur le'],
        };
    }

    /**
     * Procès-verbal d'achat : les pourcentages, et pour une société par actions la qualité saisie et
     * « actions ». Le reste du texte (« les Associés », « la gérance ») est celui de l'étude, qui doit
     * valider la rédaction : `DocumentsVente` le signale à l'écran.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    private static function retouchesProcesVerbal(array $donnees): array
    {
        $accords = [
            '/représentant ([….]+)\s*% du capital/u' => '${acq.pv_associes.parts_pourcentage}',
            '/soit ([….]+)\s*% des parts/u'          => '${acq.pv_total_pourcentage}',
        ];

        return $accords + (self::parActions($donnees['acq.forme'] ?? null) ? [
            '/\}, (Associé-gérant) de la Société, préside/u'  => '${acq.repr_qualite}',
            '/autorisent (le gérant )\$\{acq\.repr_/u'         => '',
            '/en qualité de (Gérant) de la société/u'         => '${acq.repr_qualite}',
            '/(parts sociales)/u'                             => 'actions',
            '/des (parts) composant le capital/u'             => 'actions',
        ] : []);
    }

    /** SA, SAU, SAS, SASU, en sigle ou en toutes lettres : le capital est en actions. */
    public static function parActions(mixed $forme): bool
    {
        $forme = (string) self::texte($forme);

        return ! preg_match('/responsabilit/iu', $forme)
            && (preg_match('/anonyme|par actions/iu', $forme) || preg_match('/^SA(U|S|SU)?$/iu', preg_replace('/[\s.]/u', '', $forme)));
    }

    /**
     * La clause du contrat décrit un seul cas de faveur. Au tarif normal elle est fausse, et pour un
     * autre motif aussi : elle ferait déclarer à l'acquéreur ce qu'il n'a pas dit. Sans réponse
     * (dossiers d'avant le lot 3), le texte reste.
     *
     * @param  array<string, mixed>  $donnees
     */
    public static function clauseARetirer(?string $codeTypeActe, array $donnees): bool
    {
        $clause = DocumentsVente::FAVEUR_DU_CONTRAT[$codeTypeActe] ?? null;
        $regime = $donnees['fiscalite.regime'] ?? null;

        return $clause !== null && filled($regime) && $regime !== $clause;
    }

    /**
     * L'adresse du siège, « ème », « er », « ère » en exposant après un chiffre (« 7ème Avenue »).
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, list<array{0: string, 1: bool}>>
     */
    public static function exposants(array $donnees): array
    {
        $adresses = [];
        foreach (self::BLOCS as $prefixe => $bloc) {
            $adresses["{$prefixe}.siege_adresse"] = $donnees["{$prefixe}.siege_adresse"] ?? null;
            foreach (self::lignes($donnees, $bloc) as $i => $ligne) {
                $adresses["{$bloc}.siege_adresse#" . ($i + 1)] = $ligne['siege_adresse'] ?? null;
            }
        }

        $exposants = [];
        foreach ($adresses as $cle => $adresse) {
            if (($texte = self::texte($adresse)) === null) {
                continue;
            }
            $morceaux = preg_split('/(?<=\d)(ème|ère|er)(?![\p{L}\d])/u', $texte, -1, PREG_SPLIT_DELIM_CAPTURE);
            if (count($morceaux) > 1) {
                $exposants[$cle] = array_values(array_filter(
                    array_map(fn (string $m, int $i) => [$m, $i % 2 === 1], $morceaux, array_keys($morceaux)),
                    fn (array $m) => $m[0] !== '',
                ));
            }
        }

        return $exposants;
    }

    /** Tous les noms d'un côté, comme dans l'acte : « Monsieur A et LA SOCIETE B ». `null` si rien n'est saisi. */
    public static function noms(array $donnees, string $prefixe): ?string
    {
        if ($prefixe === 'pp' && SuccessionVente::vendeurEstUneSuccession($donnees)) {
            return SuccessionVente::designation($donnees);
        }
        $principal = [];
        foreach ($donnees as $cle => $valeur) {
            if (is_string($cle) && str_starts_with($cle, "{$prefixe}.")) {
                $principal[substr($cle, strlen($prefixe) + 1)] = $valeur;
            }
        }
        if (self::texte($principal[self::estSociete($principal) ? 'denomination' : 'prenom_nom'] ?? null) === null) {
            return null;
        }
        $autres = array_map(fn (array $l) => self::nom($l), self::lignes($donnees, self::BLOCS[$prefixe]));

        return self::nom($principal) . ($autres ? self::enumerer($autres) : '');
    }

    /** @param array<string, mixed> $donnees */
    public static function plusieurs(array $donnees, string $prefixe): bool
    {
        return self::lignes($donnees, self::BLOCS[$prefixe]) !== [];
    }

    /** Une personne et une société du même côté : le modèle n'a les paragraphes que de l'une. */
    public static function natureMelangee(array $donnees): bool
    {
        foreach (self::BLOCS as $prefixe => $bloc) {
            foreach (self::lignes($donnees, $bloc) as $ligne) {
                if (self::estSociete($ligne) !== VarianteVente::estSociete($donnees["{$prefixe}.type_personne"] ?? null)) {
                    return true;
                }
            }
        }

        return false;
    }

    // ── Une partie ───────────────────────────────────────────────────────────

    /**
     * Les mentions d'une partie, clés à plat, et celles de son représentant sous `repr_`.
     *
     * @param  array<string, mixed>  $l
     * @return array<string, string>
     */
    private static function partie(array $l): array
    {
        $ajouts = self::personne($l);

        $representant = [];
        foreach ($l as $cle => $valeur) {
            if (is_string($cle) && str_starts_with($cle, 'repr_')) {
                $representant[substr($cle, 5)] = $valeur;
            }
        }
        foreach (self::personne($representant) as $cle => $valeur) {
            $ajouts["repr_{$cle}"] = $valeur;
        }

        if (($regime = self::regime($l)) !== null) {
            $ajouts['regime_phrase'] = $regime;
        }
        // L'ancien texte « Célibataire, [régime], ainsi déclaré » : rien à compléter pour qui n'est pas marié.
        if (filled($l['situation_matrimoniale'] ?? null) && ! self::estMarie($l)) {
            $ajouts['regime_matrimonial'] = '';
        }
        $ajouts['comparution'] = self::comparution($l, $representant);

        // Une société citée sans être présentée (préavis, notification, procès-verbal) : un seul modèle
        // sert les deux natures, et son « Monsieur X » devient « LA SOCIETE X ».
        if (self::estSociete($l) && ($denomination = self::texte($l['denomination'] ?? null)) !== null) {
            $ajouts = ['civilite_longue' => 'LA SOCIETE', 'prenom_nom' => $denomination, 'denomme' => 'dénommée',
                'lequel' => 'Laquelle', 'lequel_capitales' => 'LAQUELLE'] + $ajouts;
        }

        return $ajouts;
    }

    /** Une personne et ses mentions, pour un acte qui la présente hors des deux côtés ci-dessus. */
    public static function identite(array $l): array
    {
        return self::partie($l) + $l;
    }

    /** « Monsieur Zz NOM » ; vide si rien n'est saisi. */
    public static function nomComplet(array $l): string
    {
        return self::texte($l['prenom_nom'] ?? null) === null ? '' : self::nom($l);
    }

    /** @return array<string, string> */
    private static function personne(array $l): array
    {
        $ajouts = [];
        $genre = self::genreDe($l['civilite'] ?? null);

        if ($genre !== null) {
            $e = ['m' => '', 'f' => 'e', 'p' => 's'][$genre];
            $ajouts = [
                'ne'               => "Né{$e}",
                'denomme'          => "dénommé{$e}",
                'domicilie'        => "domicilié{$e}",
                'lequel'           => ['m' => 'Lequel', 'f' => 'Laquelle', 'p' => 'Lesquels'][$genre],
                'lequel_capitales' => ['m' => 'LEQUEL', 'f' => 'LAQUELLE', 'p' => 'LESQUELS'][$genre],
            ];
            $longue = $genre === 'p' ? 'Monsieur et Madame' : (VariantesRedaction::personne((string) $l['civilite'])['civilite_longue'] ?? null);
            if ($longue !== null) {
                $ajouts['civilite_longue'] = $longue;
            }
            // Un couple n'a pas les mêmes parents : pointillés.
            if ($genre !== 'p') {
                $ajouts['fils'] = $genre === 'f' ? 'Fille' : 'Fils';
            }
        }

        if (($type = self::texte($l['piece_type'] ?? null)) !== null) {
            [$ajouts['piece_type_du'], $ajouts['piece_delivre']] = self::piece($type);
        }

        return $ajouts;
    }

    /** « du passeport … délivré », « de la carte d’identité CEDEAO … délivrée ». @return array{0: string, 1: string} */
    private static function piece(string $type): array
    {
        $minuscule = mb_strtolower(mb_substr($type, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($type, 1, null, 'UTF-8');

        return match (true) {
            (bool) preg_match('/^(cni|carte .*identit)/iu', $type) => ['de la carte d’identité CEDEAO', 'délivrée'],
            (bool) preg_match('/^carte/iu', $type)                 => ['de la ' . mb_strtolower($type, 'UTF-8'), 'délivrée'],
            (bool) preg_match('/^[aeiouyéèh]/iu', $type)           => ["de l’{$minuscule}", 'délivré'],
            default                                                => ["du {$minuscule}", 'délivré'],
        };
    }

    /** « Marié sous le régime de la séparation des biens, ainsi déclaré » ; « Célibataire, ainsi déclaré ». */
    private static function regime(array $l): ?string
    {
        $situation = self::texte($l['situation_matrimoniale'] ?? null);
        $genre = self::genreDe($l['civilite'] ?? null);
        if ($situation === null || $genre === null) {
            return null;
        }
        $e = ['m' => '', 'f' => 'e', 'p' => 's'][$genre];

        $mot = match (true) {
            (bool) preg_match('/^mari/iu', $situation)   => "Marié{$e}",
            (bool) preg_match('/^divorc/iu', $situation) => "Divorcé{$e}",
            (bool) preg_match('/^veu/iu', $situation)    => ['m' => 'Veuf', 'f' => 'Veuve', 'p' => 'Veufs'][$genre],
            (bool) preg_match('/^c[ée]lib/iu', $situation) => $genre === 'p' ? 'Célibataires' : 'Célibataire',
            default                                      => $situation,
        };
        if (self::estMarie($l)) {
            $regime = self::texte($l['regime_matrimonial'] ?? null);
            $regime = $regime === null ? self::P : (self::REGIMES[$regime] ?? mb_strtolower($regime, 'UTF-8'));
            $mot .= " sous le régime de la {$regime}";
        }

        return "{$mot}, ainsi déclaré{$e}";
    }

    private static function estMarie(array $l): bool
    {
        return (bool) preg_match('/^mari/iu', (string) self::texte($l['situation_matrimoniale'] ?? null));
    }

    /**
     * « A ce, présent », « présente », ou « A ce, représentée par … en vertu d'une procuration … ».
     *
     * Une société est décrite dans le modèle avec son représentant (« Représentée par son Gérant … ») :
     * la mention dit seulement qu'il est là, et s'accorde avec lui. Pour une personne, la phrase de
     * `MentionComparutionService` est gardée — elle seule nomme le mandataire —, avec la tournure
     * de l'étude et sans son point : le modèle ponctue lui-même.
     */
    private static function comparution(array $l, array $representant): string
    {
        $present = fn (mixed $civilite) => match (self::genreDe($civilite)) {
            'm' => 'A ce, présent', 'f' => 'A ce, présente', 'p' => 'A ce, présents',
            default => 'A ce, ' . self::P,
        };
        if (self::estSociete($l)) {
            return $present($representant['civilite'] ?? null);
        }

        $phrase = rtrim((string) self::texte($l['comparution'] ?? null), '. ');
        if (str_starts_with($phrase, 'ici représenté')) {
            // La mention s'accorde sur la fiche ; sans fiche, sur la civilité du questionnaire.
            $e = ['m' => '', 'f' => 'e', 'p' => 's'][self::genreDe($l['civilite'] ?? null) ?? ''] ?? null;

            return 'A ce, ' . ($e === null ? substr($phrase, 4) : preg_replace('/^ici représentée?/u', "représenté{$e}", $phrase));
        }
        if (filter_var($l['est_represente'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $e = ['m' => '', 'f' => 'e', 'p' => 's'][self::genreDe($l['civilite'] ?? null) ?? ''] ?? '(e)';

            return "A ce, représenté{$e} par " . (self::texte($representant['prenom_nom'] ?? null) === null ? self::P : self::nom($representant));
        }

        return $present($l['civilite'] ?? null);
    }

    // ── Plusieurs parties ────────────────────────────────────────────────────

    /** @return array<string, string> les mentions qui parlent de tout un côté */
    private static function pluriel(string $prefixe, array $parties): array
    {
        $f = self::genre($parties) === 'f';

        return [
            "{$prefixe}.denomme"          => $f ? 'dénommées' : 'dénommés',
            "{$prefixe}.lequel"           => $f ? 'Lesquelles' : 'Lesquels',
            "{$prefixe}.lequel_capitales" => $f ? 'LESQUELLES' : 'LESQUELS',
        ];
    }

    /** @return array<string, string> motif (le groupe 1 est le mot à remplacer) ⇒ mot accordé */
    private static function accordsPluriel(string $prefixe, string $genre): array
    {
        $f = $genre === 'f';
        $terme = self::terme($prefixe);
        $noms = '\$\{' . $prefixe . '\.autres\}';
        $accords = ['/^\s*Ci-après (dénommée?)\b.*' . $terme . '/u' => $f ? 'dénommées' : 'dénommés'];

        return $accords + ($prefixe === 'pp' ? [
            "/{$noms}[,\\s]*(vend) en s/u"   => 'vendent',
            '/^\s*(A) [Vv]endu en s/u'       => 'Ont',
            '/^\s*(?:LEQUEL|LAQUELLE|\$\{pp\.lequel(?:_capitales)?\}) (reconna[iî]t)\b/u' => 'reconnaissent',
            '/^\s*(LEQUEL|LAQUELLE)\b/u'     => $f ? 'LESQUELLES' : 'LESQUELS',
        ] : [
            "/{$noms}\\s*qui (interviendra)\\b/u" => 'interviendront',
        ]);
    }

    /**
     * Les mots que les modèles écrivent au masculin quelle que soit la partie : « Ci-après dénommé »
     * des ventes de meubles, « dûment habilité » du représentant ; et « LAQUELLE » en capitales dans la
     * quittance sans titre foncier, comme dans celle avec titre.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    private static function accordsSinguliers(array $donnees): array
    {
        $accords = ['/^\s*\$\{pp\.(lequel)\}/u' => 'lequel_capitales'];
        $habilite = fn (string $balise, mixed $civilite) => self::genreDe($civilite) === 'f'
            ? ['/\$\{' . $balise . '\}, dûment (habilité)(?!\p{L})/u' => 'habilitée'] : [];

        foreach (self::BLOCS as $prefixe => $bloc) {
            $accords += $habilite("{$prefixe}\.repr_prenom_nom", $donnees["{$prefixe}.repr_civilite"] ?? null);
            foreach (self::lignes($donnees, $bloc) as $i => $ligne) {
                $accords += $habilite("{$bloc}\.repr_prenom_nom#" . ($i + 1), $ligne['repr_civilite'] ?? null);
            }
            $genre = self::estSociete(self::sousEspace($donnees, $prefixe)) ? 'f' : self::genreDe($donnees["{$prefixe}.civilite"] ?? null);
            if (! self::plusieurs($donnees, $prefixe) && in_array($genre, ['f', 'p'], true)) {
                $accords['/^\s*Ci-après (dénommé)(?!\p{L}).*' . self::terme($prefixe) . '/u'] = $genre === 'f' ? 'dénommée' : 'dénommés';
            }
        }

        return $accords;
    }

    private static function terme(string $prefixe): string
    {
        return $prefixe === 'pp' ? 'VENDEUR' : '(?:ACQUEREUR|CLIENT)';
    }

    /** @return 'f'|'m' féminin seulement si toutes les parties le sont ; une société l'est */
    private static function genre(array $parties): string
    {
        foreach ($parties as $partie) {
            if (! self::estSociete($partie) && self::genreDe($partie['civilite'] ?? null) !== 'f') {
                return 'm';
            }
        }

        return 'f';
    }

    /** @return 'm'|'f'|'p'|null */
    private static function genreDe(mixed $civilite): ?string
    {
        return match (self::texte($civilite)) {
            'M.', 'M', 'Monsieur'                          => 'm',
            'Mme', 'Madame', 'Mlle', 'Mademoiselle'        => 'f',
            'M. et Mme', 'Monsieur et Madame'              => 'p',
            default                                        => null,
        };
    }

    /** @param array<string, mixed> $l */
    private static function nom(array $l): string
    {
        if (self::estSociete($l)) {
            return 'LA SOCIETE ' . self::texte($l['denomination'] ?? null);
        }
        $civilite = self::personne($l)['civilite_longue'] ?? '';
        $nom = VariantesRedaction::nomNotarial($l['prenoms'] ?? null, $l['nom_famille'] ?? null) ?? self::texte($l['prenom_nom'] ?? null);

        return trim("{$civilite} {$nom}");
    }

    /** « et Madame B », « , Monsieur B et Madame C » : la suite d'un nom déjà écrit. */
    private static function enumerer(array $noms): string
    {
        $dernier = array_pop($noms);

        return implode('', array_map(fn (string $n) => ", {$n}", $noms)) . " et {$dernier}";
    }

    /**
     * Les personnes ajoutées d'un côté, à leur rang. Une ligne sans nom ne compte pas.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function lignes(array $donnees, string $bloc): array
    {
        $lignes = array_values(array_filter(is_array($donnees[$bloc] ?? null) ? $donnees[$bloc] : [], 'is_array'));

        return array_values(array_filter(
            $lignes,
            fn (array $l) => self::texte($l[self::estSociete($l) ? 'denomination' : 'prenom_nom'] ?? null) !== null,
        ));
    }

    /** @return array<string, mixed> */
    private static function sousEspace(array $donnees, string $prefixe): array
    {
        return ['type_personne' => $donnees["{$prefixe}.type_personne"] ?? null, 'civilite' => $donnees["{$prefixe}.civilite"] ?? null];
    }

    private static function estSociete(array $l): bool
    {
        return VarianteVente::estSociete($l['type_personne'] ?? null);
    }

    /** « sa Gérante », « sa Directrice Générale », mais « son Administratrice » devant une voyelle. */
    private static function demandeSa(mixed $qualite): bool
    {
        $texte = (string) self::texte($qualite);

        return (bool) preg_match('/^(?![aeiouyéèêh])\p{L}*(trice|ante|ente|ée)\b/iu', $texte);
    }

    // ── Bien, prix, procès-verbal ────────────────────────────────────────────

    /** « Une scie circulaire, une raboteuse et leurs accessoires », sans point final. */
    private static function articles(array $donnees): ?string
    {
        $articles = [];
        foreach (is_array($donnees['articles'] ?? null) ? $donnees['articles'] : [] as $article) {
            $designation = is_array($article) ? self::texte($article['designation'] ?? null) : null;
            if ($designation === null) {
                continue;
            }
            // Saisie en capitales pour la liste de l'acte ; un sigle isolé d'une saisie normale est gardé.
            if ($designation === mb_strtoupper($designation, 'UTF-8')) {
                $designation = mb_strtolower($designation, 'UTF-8');
            }
            $quantite = self::texte($article['quantite_lettres'] ?? null);
            $articles[] = ($quantite === null ? self::P : mb_strtolower($quantite, 'UTF-8')) . " {$designation}";
        }
        if ($articles === []) {
            return null;
        }
        $fin = self::sansAccessoires($donnees) ? (count($articles) > 1 ? array_pop($articles) : null) : 'leurs accessoires';
        $phrase = implode(', ', $articles) . ($fin === null ? '' : " et {$fin}");

        return mb_strtoupper(mb_substr($phrase, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($phrase, 1, null, 'UTF-8');
    }

    /** Seule une case **décochée** retire la mention : sans réponse, le texte de l'étude reste. */
    private static function sansAccessoires(array $donnees): bool
    {
        return isset($donnees['bien.accessoires']) && ! filter_var($donnees['bien.accessoires'], FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Chaque versement du contrat, et le montant d'une quittance, lus dans l'échéancier.
     *
     * Le contrat avec titre foncier écrit le premier acompte, celui dont il donne quittance, répète
     * une ligne pour chacun des suivants, puis le solde. Un échéancier sans acompte laisse des
     * pointillés (`DocumentsVente` le signale).
     *
     * @return array<string, mixed>
     */
    private static function montants(array $donnees, ?float $prix, ?string $nomActe): array
    {
        $versements = array_filter(is_array($donnees['echeancier'] ?? null) ? $donnees['echeancier'] : [], 'is_array');
        $unique = function (string $nature) use ($versements): ?float {
            $trouves = array_values(array_filter($versements, fn (array $v) => ($v['nature'] ?? null) === $nature));

            return count($trouves) === 1 ? VariantesRedaction::nombre($trouves[0]['montant_chiffres'] ?? null) : null;
        };
        $acomptes = array_values(array_filter($versements, fn (array $v) => ($v['nature'] ?? null) === 'Acompte'));
        $soldes = array_values(array_filter($versements, fn (array $v) => ($v['nature'] ?? null) === 'Solde'));
        $montant = fn (array $v) => VariantesRedaction::nombre($v['montant_chiffres'] ?? null);
        $acompte = $unique('Acompte');
        $verses = array_map($montant, $acomptes);
        $solde = $unique('Solde')
            ?? ($soldes === [] && $verses !== [] && $prix !== null && ! in_array(null, $verses, true) ? $prix - array_sum($verses) : null);
        $quittance = match (true) {
            (bool) preg_match('/solde/iu', (string) $nomActe)   => $solde,
            (bool) preg_match('/acompte/iu', (string) $nomActe) => $acompte,
            default                                             => null,
        };

        $suivants = [];
        foreach (array_slice($acomptes, 1) as $i => $versement) {
            $m = $montant($versement);
            $suivants[] = ['rang' => (string) ($i + 2), 'echeance' => self::echeance($versement) ?? self::P]
                + ($m === null ? [] : ['montant_chiffres' => (string) round($m)]);
        }

        // « à la signature des présentes » et « à la libération effective du bien » sont les mots de
        // l'étude : ils restent tant que l'échéancier ne dit pas autre chose.
        $premier = $acomptes[0] ?? [];
        $limite = self::texte($premier['date_limite'] ?? null);
        $textes = [
            'versements_suivants'    => $suivants,
            'vente.acompte_echeance' => self::echeance(['condition' => self::texte($premier['condition'] ?? null) ?? 'à la signature des présentes',
                'date_limite' => $limite === self::texte($donnees[self::CLE_DATE] ?? null) ? null : $limite]),
            'vente.solde_rang'       => (string) (max(1, count($acomptes)) + 1),
            'vente.solde_echeance'   => self::texte($soldes[0]['condition'] ?? null) ?? 'à la libération effective du bien',
            'vente.solde_date'       => self::texte($soldes[0]['date_limite'] ?? null) ?? self::texte($donnees['bien.liberation_date'] ?? null),
        ];

        return array_filter($textes, fn (mixed $t) => $t !== null) + array_map(
            fn (float $m) => (string) round($m),
            array_filter([
                'vente.acompte_chiffres'     => $verses[0] ?? null,
                'vente.solde_chiffres'       => $solde,
                'versement.montant_chiffres' => $quittance,
            ], fn (?float $m) => $m !== null && $m > 0),
        );
    }

    /** « à la livraison, au plus tard le trois mars … ». `null` si l'échéancier ne dit rien. */
    private static function echeance(array $versement): ?string
    {
        $date = self::texte($versement['date_limite'] ?? null);
        $morceaux = array_filter([
            self::texte($versement['condition'] ?? null),
            $date === null ? null : 'au plus tard le ' . (VariantesRedaction::dateRedigee($date) ?? $date),
        ]);

        return $morceaux === [] ? null : implode(', ', $morceaux);
    }

    /**
     * Le procès-verbal d'une société qui achète : sa date, les associés présents et leurs parts. Le
     * total et les pourcentages ne s'écrivent que si toutes les parts sont connues. Les pourcentages se
     * calculent sur le nombre de parts de la société, ou à défaut sur le total saisi (2026-12-29) : le
     * champ facultatif sert quand un associé est absent. Un total qui le dépasse est une erreur de
     * saisie : pointillés.
     *
     * @return array<string, mixed>
     */
    private static function procesVerbal(array $donnees): array
    {
        $ajouts = [];
        $date = self::texte($donnees['acq.pv_date'] ?? null);
        if ($date !== null && preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $date, $m)) {
            $ajouts['acq.pv_an'] = mb_strtolower(NombreEnLettres::millesime((int) $m[3]), 'UTF-8');
            $ajouts['acq.pv_jour'] = trim(str_replace($m[3], '', (string) VariantesRedaction::dateCourte($date)));
        }
        if (($heure = Heure::normaliser($donnees['acq.pv_heure'] ?? null)) !== null) {
            // Le modèle écrit « à … heures ».
            $ajouts['acq.pv_heures'] = preg_replace('/:00$/', '', $heure);
        }

        $associes = array_values(array_filter(is_array($donnees['acq.pv_associes'] ?? null) ? $donnees['acq.pv_associes'] : [], 'is_array'));
        if ($associes === []) {
            // Une ligne en pointillés plutôt qu'un bloc vide, que le moteur retirerait.
            return $ajouts + ['acq.pv_associes' => [['rang' => '1']]];
        }
        $parts = array_map(fn (array $a) => VariantesRedaction::nombre($a['parts'] ?? null), $associes);
        $total = in_array(null, $parts, true) ? null : array_sum($parts);

        $capital = VariantesRedaction::nombre($donnees['acq.pv_parts_capital'] ?? null) ?? $total;
        $pourcentage = fn (float $n): ?string => $total && $capital >= $total
            ? preg_replace('/,00$/', '', number_format($n * 100 / $capital, 2, ',', '')) : null;

        foreach ($associes as $i => $associe) {
            if ($parts[$i] !== null && ($part = $pourcentage($parts[$i])) !== null) {
                $associes[$i]['parts_pourcentage'] = $part;
            }
            if ($parts[$i] !== null) {
                $associes[$i]['parts_lettres'] = mb_strtolower(NombreEnLettres::convertir($parts[$i], ''), 'UTF-8');
            }
        }

        return $ajouts + ['acq.pv_associes' => $associes]
            + ($total ? ['acq.pv_total_parts' => FormatNombre::milliers($total)] : [])
            + ($total && $pourcentage($total) !== null ? ['acq.pv_total_pourcentage' => $pourcentage($total)] : [])
            + ['acq.pv_signataires' => implode('                                ', array_filter(array_map(fn (array $a) => self::texte($a['nom'] ?? null), $associes)))];
    }

    private static function texte(mixed $valeur): ?string
    {
        return is_scalar($valeur) && trim((string) $valeur) !== '' ? trim((string) $valeur) : null;
    }
}
