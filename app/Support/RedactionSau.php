<?php

namespace App\Support;

use App\Models\Partie;
use App\Services\NombreEnLettres;

/**
 * Ce que les actes d'une **SAU** écrivent et que ceux d'une SA n'écrivent pas (décision #195,
 * plan `docs/kit-modeles/11`, relevé sur `docs/ACTES/SAU/`).
 *
 * Complète {@see VariantesRedaction::organesSa()}, qui sert les deux sociétés anonymes :
 * - `comparant.*`, à plat : la personne physique qui comparaît pour l'actionnaire unique — le
 *   représentant de la société, ou l'actionnaire lui-même. Les statuts lui donnent son état civil
 *   complet ; à plat, parce qu'il n'y a qu'un actionnaire ;
 * - `administrateur_general.*`, à plat : nommé au milieu d'une phrase des statuts (article 15) ;
 * - le domicile rédigé, avec ou sans adresse étrangère, et la profession d'un administrateur ;
 * - les actes sous seing privé que l'acte de dépôt cite (`depot.*`) ;
 * - le sigle, qui disparaît avec sa mention quand la société n'en a pas.
 *
 * **Une donnée absente rend des pointillés, jamais un blanc** : ceux composés ici le portent dans
 * leur texte ; les autres balises restées sans valeur les reçoivent du générateur
 * ({@see \App\Services\ActesGeneratorService::effacerMacrosResiduelles()}). Encore faut-il qu'une
 * case laissée vide **soit** sans valeur : d'où {@see sansVides()}.
 *
 * `personne()`, `comparant()` et `estMorale()` servent aussi {@see RedactionSuccursale}.
 *
 * ⚠️ Miroir assumé dans `tools/generer-balises-resolvables.mjs`.
 */
final class RedactionSau
{
    public const POINTILLES = '…………………';

    /**
     * Les données sans leurs cases vides, à la racine comme dans les lignes : une chaîne vide
     * écrivait un blanc, que rien ne signalait ni dans l'acte ni au journal du dossier.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, mixed>
     */
    public static function sansVides(array $donnees): array
    {
        $garder = fn ($v) => $v !== null && ! (is_string($v) && trim($v) === '');

        foreach ($donnees as $cle => $valeur) {
            if (is_array($valeur) && array_is_list($valeur)) {
                $donnees[$cle] = array_map(fn ($l) => is_array($l) ? array_filter($l, $garder) : $l, $valeur);
            }
        }

        return array_filter($donnees, $garder);
    }

    /**
     * Les ajouts, à poser **par-dessus** les données : les lignes y reviennent enrichies.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, mixed>
     */
    public static function ajouts(array $donnees): array
    {
        $lignes = fn (string $bloc) => array_values(array_filter(
            is_array($donnees[$bloc] ?? null) ? $donnees[$bloc] : [],
            'is_array',
        ));

        $ajouts = [];

        foreach (['administrateurs', 'dirigeants', 'administrateurs_generaux', 'actionnaires'] as $bloc) {
            if ($lignes($bloc) !== []) {
                $ajouts[$bloc] = array_map(fn (array $l) => $l + self::personne($l, $donnees), $lignes($bloc));
            }
        }

        $sigle = self::texte($donnees['soc.sigle'] ?? null);
        // Deux espaces insécables, comme partout ailleurs (`sigle_mention` d'un actionnaire).
        $ajouts['soc.sigle_mention'] = $sigle === null ? '' : " en abrégé «\u{00A0}{$sigle}\u{00A0}»";
        $ajouts['soc.sigle_rccm'] = $sigle ?? '';
        // La ligne « EN ABREGE « TEMSG » » des en-têtes : un bloc d'une ligne, ou vide.
        $ajouts['sigle_ligne'] = $sigle === null ? [] : [['sigle' => $sigle]];

        // Le requérant est à plat, et ses gabarits écrivent « demeurant à Conakry (${requerant.pays}) »
        // sans passer par `personne()` : même pays, sinon des pointillés dès qu'aucune fiche n'est liée.
        if (self::texte($donnees['requerant.demeurant_ville'] ?? null) !== null) {
            $ajouts['requerant.pays'] = self::pays($donnees['requerant.pays'] ?? null);
        }

        $ajouts += self::siege($donnees);
        $ajouts += self::liberation($donnees);
        $ajouts += self::depot($donnees, $lignes('dirigeants'));

        if (($unique = $ajouts['actionnaires'][0] ?? null) !== null) {
            $ajouts += self::prefixer('comparant', self::comparant($unique));
        }

        $generaux = array_values(array_filter(
            $ajouts['administrateurs_generaux'] ?? [],
            fn ($l) => ($l['fonction'] ?? null) === Partie::FONCTION_ADMINISTRATEUR_GENERAL,
        ));
        if ($generaux !== []) {
            $ajouts += self::prefixer('administrateur_general', $generaux[0] + self::mandat($generaux[0]['mandat_annees'] ?? null));
        }

        return $ajouts;
    }

    /**
     * Le pays tel que ces actes l'écrivent entre parenthèses : « Guinée ».
     *
     * Deux formes arrivent, constatées sur le premier dossier créé à l'écran (2026-12-23). La
     * **fiche client** donne « République de Guinée », qui composait « République de République de
     * Guinée » ; la **saisie sans fiche** ne donne rien, car le champ « Pays de résidence » est en
     * lecture seule et seule une fiche le remplit. La Guinée est alors le repli : une résidence à
     * l'étranger se saisit dans `adresse_etrangere`, et l'emporte.
     */
    private static function pays(mixed $pays): string
    {
        $pays = self::texte($pays) ?? 'Guinée';

        return $pays === 'République de Guinée' ? 'Guinée' : $pays;
    }

    /**
     * Domicile, profession et fonctions d'une personne, telles que ces actes les écrivent.
     *
     * | Balise | Guinée | Étranger |
     * |---|---|---|
     * | `domicile` (dépôt, Mo Bis) | demeurant au quartier Donka, Commune de Dixinn | demeurant au 2 Cairnhill Circle… |
     * | `domicile_comparution` (DNSV, statuts) | demeurant à Conakry (Guinée) quartier Nongo, Commune de Ratoma | idem |
     * | `domicile_rccm` (Mo) | Quartier Donka, Commune de Dixinn, Conakry, (République de Guinée) | 2 Cairnhill Circle… |
     *
     * @param  array<string, mixed>  $l
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    public static function personne(array $l, array $donnees): array
    {
        $t = fn (string $cle) => self::texte($l[$cle] ?? null);
        $p = fn (string $cle) => $t($cle) ?? self::POINTILLES;

        $etranger = $t('adresse_etrangere');
        $pays = self::pays($l['pays'] ?? null);
        if ($etranger === null && $pays !== 'Guinée' && $t('quartier') === null && $t('commune') === null) {
            // Ni quartier ni commune hors de Guinée : la ville et le pays, sans rien d'inventé.
            $etranger = 'à ' . $p('demeurant_ville') . " ({$pays})";
        }

        $ajouts = $etranger !== null
            ? [
                'domicile'             => "demeurant {$etranger}",
                'domicile_comparution' => "demeurant {$etranger}",
                'domicile_rccm'        => self::majuscule(preg_replace('/^(au|à|en)\s+/u', '', $etranger)),
                'siege_redige'         => $etranger,
            ]
            : [
                'domicile'             => "demeurant au quartier {$p('quartier')}, Commune de {$p('commune')}",
                'domicile_comparution' => "demeurant à {$p('demeurant_ville')} ({$pays}) quartier {$p('quartier')}, Commune de {$p('commune')}",
                'domicile_rccm'        => "Quartier {$p('quartier')}, Commune de {$p('commune')}, {$p('demeurant_ville')}, (République de {$pays})",
                'siege_redige'         => "à {$p('quartier')}, Commune de {$p('commune')}, {$p('demeurant_ville')}, République de {$pays}",
            ];

        $profession = $t('profession');
        $ajouts['profession_mention'] = $profession === null ? '' : ", {$profession}";

        // « délivré le … à Singapour » : le dépôt ne dit pas toujours où la pièce fut délivrée.
        $lieu = $t('piece_delivree_a');
        $ajouts['piece_lieu_mention'] = $lieu === null ? '' : " à {$lieu}";

        $ajouts['registre_texte'] = $t('registre') ?? 'Registre de Commerce et du Crédit Mobilier';

        if (in_array($t('fonction'), Partie::FONCTIONS_ADMINISTRATEUR, true)) {
            $ajouts['fonction_cumulee'] = self::fonctionCumulee($l, $donnees);
        }

        return $ajouts;
    }

    /**
     * La colonne FONCTION du Mo Bis d'une SAU : « ADMINISTRATEUR ET PRESIDENT DU CONSEIL
     * D'ADMINISTRATION », « ADMINISTRATEUR ET DIRECTEUR GENERAL », « ADMINISTRATRICE ».
     *
     * ⚠️ La SA écrit « ADMINISTRATEUR – DIRECTEUR GÉNÉRAL », à la demande de l'étude (#191). Les
     * deux rédactions coexistent tant qu'elle n'a pas tranché (question 9 du plan 11).
     *
     * @param  array<string, mixed>  $l
     * @param  array<string, mixed>  $donnees
     */
    private static function fonctionCumulee(array $l, array $donnees): string
    {
        $femme = (VariantesRedaction::personne((string) ($l['civilite'] ?? ''))['accord'] ?? '') === 'e';
        $titre = $femme ? 'ADMINISTRATRICE' : 'ADMINISTRATEUR';

        return match (true) {
            $l['fonction'] === Partie::FONCTION_PCA                          => $titre . ' ET ' . ($femme ? 'PRESIDENTE' : 'PRESIDENT') . ' DU CONSEIL D’ADMINISTRATION',
            VariantesRedaction::estAussiDirecteurGeneral($l, $donnees)       => $titre . ' ET DIRECTEUR GENERAL',
            default                                                          => $titre,
        };
    }

    /**
     * Qui comparaît pour l'actionnaire unique. Une société : son représentant — l'état civil du
     * bloc représentation (`repr_*`) s'il est saisi, sinon le seul nom du représentant légal, le
     * reste en pointillés. Une personne : elle-même.
     *
     * @param  array<string, mixed>  $l
     * @return array<string, mixed>
     */
    public static function comparant(array $l): array
    {
        $morale = self::estMorale($l);

        if (! $morale) {
            $personne = $l;
            $personne['prenom_nom'] = $l['nom'] ?? null;
            $personne['piece_numero'] = $l['cni'] ?? null;
        } else {
            $personne = [];
            foreach ($l as $cle => $valeur) {
                if (str_starts_with($cle, 'repr_')) {
                    $personne[substr($cle, 5)] = $valeur;
                }
            }
            $personne['prenom_nom'] ??= $l['representant_legal'] ?? null;
            $personne['qualite'] ??= $l['representant_qualite'] ?? null;
            $personne = array_filter($personne, fn ($v) => self::texte($v) !== null);
            $personne += self::personne($personne, []);
        }

        $accords = VariantesRedaction::personne((string) ($personne['civilite'] ?? ''));
        $nom = VariantesRedaction::nomNotarial($personne['prenoms'] ?? null, $personne['nom_famille'] ?? null)
            ?? self::texte($personne['prenom_nom'] ?? null) ?? self::POINTILLES;

        $personne['designation'] = trim(($accords['civilite_longue'] ?? '') . ' ' . $nom);
        // « Né à … » : sans civilité, l'accord est inconnu — la forme double, plutôt qu'un choix.
        $personne['ne'] = $accords['ne'] ?? 'Né(e)';
        $personne['accord'] = $accords['accord'] ?? '';
        // « Ci-après dénommée « L’ACTIONNAIRE UNIQUE » » : la société, ou la personne.
        $personne['actionnaire_accord'] = $morale ? 'e' : ($accords['accord'] ?? '');

        return $personne;
    }

    /**
     * Le siège « Centre de Formation, …, quartier Bellevue, Commune de Dixinn, Conakry, République de
     * Guinée » du bulletin et de l'acte de dépôt, en casse de saisie. En capitales :
     * {@see VariantesRedaction::siegeVariantes()}, qui reprend le même complément d'adresse.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    private static function siege(array $donnees): array
    {
        $p = fn (string $cle) => self::texte($donnees[$cle] ?? null) ?? self::POINTILLES;
        $complement = self::texte($donnees['soc.siege_complement'] ?? null);
        $adresse = "Commune de {$p('soc.siege_commune')}, {$p('soc.siege_ville')}, République de Guinée";

        return [
            'soc.siege_redige'   => ($complement === null ? 'Quartier' : "{$complement}, quartier") . " {$p('soc.siege_quartier')}, {$adresse}",
            'soc.siege_quartier_redige' => "Quartier {$p('soc.siege_quartier')}, {$adresse}",
        ];
    }

    /**
     * « la totalité » ou « vingt-cinq pourcent (25,00%) » : la DNSV et les statuts remis libèrent
     * tout le capital, le questionnaire admet le quart. L'attestation dit « la libération totale »,
     * qui serait faux pour une libération partielle.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    private static function liberation(array $donnees): array
    {
        $capital = VariantesRedaction::nombre($donnees['soc.capital_chiffres'] ?? null);
        $libere = VariantesRedaction::nombre($donnees['soc.capital_libere_chiffres'] ?? null);
        if ($capital === null || $libere === null || $capital <= 0) {
            return [];
        }

        $part = VariantesRedaction::pourcentage('p', $libere / $capital * 100);

        return [
            'soc.liberation_part'         => $libere < $capital ? "{$part['p_lettres']} pourcent ({$part['p']}%)" : 'la totalité',
            'soc.liberation_qualificatif' => $libere < $capital ? 'partielle' : 'totale',
        ];
    }

    /**
     * Les trois actes sous seing privé déposés au rang des minutes : dates et nombre de pages.
     *
     * @param  array<string, mixed>  $donnees
     * @param  list<array<string, mixed>>  $dirigeants
     * @return array<string, mixed>
     */
    private static function depot(array $donnees, array $dirigeants): array
    {
        $date = fn (string $cle) => VariantesRedaction::dateCourte((string) ($donnees[$cle] ?? '')) ?? self::POINTILLES;
        $pages = function (string $cle) use ($donnees) {
            $n = VariantesRedaction::nombre($donnees[$cle] ?? null);

            return $n === null ? '………… (……)' : self::lettres($n) . sprintf(' (%02d)', $n);
        };
        $adjoint = array_filter($dirigeants, fn ($l) => ($l['fonction'] ?? null) === 'Directeur Général Adjoint');

        return [
            'depot.decisions_le'     => $date('soc.date_decisions_constitutives'),
            'depot.statuts_le'       => $date('soc.date_statuts_ssp'),
            'depot.conseil_le'       => $date('soc.ca_date'),
            'depot.pages_decisions'  => $pages('soc.depot_pages_decisions'),
            'depot.pages_statuts'    => $pages('soc.depot_pages_statuts'),
            'depot.pages_conseil'    => $pages('soc.depot_pages_conseil'),
            // « Nomination du Directeur Général Adjoint… » à l'ordre du jour : seulement s'il y en a
            // un. L'acte remis l'annonçait sans nommer personne.
            'ordre_du_jour_dga'      => $adjoint === [] ? [] : [['libelle' => 'Directeur Général Adjoint']],
        ];
    }

    /** @param  array<string, mixed>  $l */
    public static function estMorale(array $l): bool
    {
        return ($l['type_personne'] ?? null) === 'Personne morale' || ($l['civilite'] ?? null) === 'Société';
    }

    /** « deux (02) années » — la durée du premier mandat de l'Administrateur Général. */
    private static function mandat(mixed $annees): array
    {
        $n = VariantesRedaction::nombre($annees);

        return ['mandat_texte' => $n === null || $n <= 0
            ? '………… (……) années'
            : ($n == 1 ? 'une' : self::lettres($n)) . sprintf(' (%02d) ', $n) . ($n > 1 ? 'années' : 'année')];
    }

    /** @return array<string, scalar> */
    private static function prefixer(string $prefixe, array $ligne): array
    {
        $plat = [];
        foreach ($ligne as $cle => $valeur) {
            if (is_scalar($valeur)) {
                $plat["{$prefixe}.{$cle}"] = $valeur;
            }
        }

        return $plat;
    }

    private static function lettres(float $n): string
    {
        return mb_strtolower(NombreEnLettres::convertir($n, ''), 'UTF-8');
    }

    private static function majuscule(string $texte): string
    {
        return mb_strtoupper(mb_substr($texte, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($texte, 1, null, 'UTF-8');
    }

    private static function texte(mixed $v): ?string
    {
        return is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null;
    }
}
