<?php

namespace App\Support;

use App\Enums\FormeSociete;
use App\Services\NombreEnLettres;

/**
 * Ce que les actes d'une **succursale** écrivent sans que personne le saisisse (décision #202,
 * relevé sur `docs/ACTES/SUCCURSALE/` et les notes de l'étude du 2026-12-24).
 *
 * La succursale n'a pas d'associés : c'est la **société mère** qui décide, et son procès-verbal
 * s'accorde à sa forme.
 *
 * | Société mère | Qui décide | Ce qu'il prend |
 * |---|---|---|
 * | SAU | l'actionnaire unique | des décisions |
 * | SA | les actionnaires | des résolutions |
 * | SARLU, SASU | l'associé unique | des décisions |
 * | SARL, SAS | les associés | des résolutions |
 *
 * La forme décide, jamais le nombre de lignes saisies. Une forme étrangère (« Limited Company »)
 * n'est pas dans ce tableau : le questionnaire demande alors s'il y a un ou plusieurs associés.
 *
 * Balises : `mere.*` (la société mère rédigée), `pv.*` (l'auteur du PV et ses accords),
 * `soc.siege_succursale*`, `ger.domicile_*`, et les blocs `mere_associes_physiques` / `_morales`.
 * Une donnée absente rend des pointillés, comme pour la SAU ({@see RedactionSau}).
 *
 * ⚠️ Miroir assumé dans `tools/generer-balises-resolvables.mjs`.
 */
final class RedactionSuccursale
{
    public const TYPE_ACTE = 'SOC-SUC';

    /** Miroir de `FORMES_SOCIETE_MERE` (questionnaires.js), verrouillé par `SuccursaleTest`. */
    public const FORMES = [
        FormeSociete::SA, FormeSociete::SAU, FormeSociete::SARL,
        FormeSociete::SARLU, FormeSociete::SAS, FormeSociete::SASU,
    ];

    public const AUTRE_FORME = 'Autre forme';

    public const ASSOCIE_SEUL = 'Un seul';

    public const ASSOCIES_PLUSIEURS = 'Plusieurs';

    private const POINTILLES = RedactionSau::POINTILLES;

    /** @return list<string> les choix du questionnaire */
    public static function libellesFormes(): array
    {
        return [...array_map(fn (FormeSociete $f) => $f->libelleLong(), self::FORMES), self::AUTRE_FORME];
    }

    /**
     * Les ajouts, à poser **par-dessus** les données.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, mixed>
     */
    public static function ajouts(array $donnees): array
    {
        $ajouts = self::mere($donnees) + self::procesVerbal($donnees);

        foreach (self::siege($donnees) as $cle => $morceaux) {
            $ajouts[$cle] = implode('', array_column($morceaux, 0));
        }

        // Le représentant légal est à plat (`ger.*`) : même rédaction du domicile qu'une ligne SAU.
        $representant = [];
        foreach ($donnees as $cle => $valeur) {
            if (str_starts_with($cle, 'ger.')) {
                $representant[substr($cle, 4)] = $valeur;
            }
        }
        foreach (self::personne($representant) as $cle => $valeur) {
            $ajouts["ger.{$cle}"] = $valeur;
        }

        $physiques = $morales = [];
        foreach (is_array($donnees['mere_associes'] ?? null) ? $donnees['mere_associes'] : [] as $ligne) {
            if (! is_array($ligne)) {
                continue;
            }
            $ligne += self::personne($ligne);
            $comparant = RedactionSau::comparant($ligne);
            if (RedactionSau::estMorale($ligne)) {
                $qualite = self::texte($comparant['qualite'] ?? null);
                $morales[] = $ligne + ['representant' => $comparant['designation'] . ($qualite === null ? '' : ", {$qualite}")];
            } else {
                $physiques[] = $comparant;
            }
        }
        $ajouts['mere_associes_physiques'] = $physiques;
        $ajouts['mere_associes_morales'] = $morales;

        return $ajouts;
    }

    /**
     * Domicile et pièce d'identité. Hors de Guinée, `RedactionSau` écrirait « République de Mali » et
     * une commune en pointillés : on compose avec ce qui est saisi, sans rien ajouter.
     *
     * @param  array<string, mixed>  $l
     * @return array<string, string>
     */
    private static function personne(array $l): array
    {
        $t = fn (string $cle) => self::texte($l[$cle] ?? null);
        $pays = $t('pays');

        if ($t('adresse_etrangere') === null && $pays !== null && ! in_array($pays, ['Guinée', 'République de Guinée'], true)) {
            $l['adresse_etrangere'] = 'à ' . implode(', ', array_filter([
                $t('demeurant_ville') ?? self::POINTILLES,
                $t('quartier') === null ? null : "quartier {$t('quartier')}",
                $t('commune') === null ? null : "Commune de {$t('commune')}",
            ])) . " ({$pays})";
        }

        // « titulaire du passeport … délivré », « de la Carte d'identité CEDEAO … délivrée ».
        $type = $t('piece_type');
        [$titre, $accord] = match (true) {
            $type === null                                       => ['de ' . self::POINTILLES, ''],
            (bool) preg_match('/^(cni|carte .*identit)/iu', $type) => ['de la Carte d’identité CEDEAO', 'e'],
            (bool) preg_match('/^carte/iu', $type)               => ["de la {$type}", 'e'],
            (bool) preg_match('/^[aeiouyéè]/iu', $type)          => ["de l’{$type}", ''],
            default                                              => ["du {$type}", ''],
        };

        return RedactionSau::personne($l, []) + ['piece_titre' => $titre, 'piece_accord' => $accord];
    }

    /**
     * Le siège de la succursale, en morceaux (texte, exposant) : « fixé à Almamya, Commune de
     * Kaloum, Conakry (République de Guinée), BP.1234 » dans les actes, en capitales au RCCM ; ou
     * chez l'office, aux mots de l'étude, avec le « ème » en exposant.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, list<array{0: string, 1: bool}>>
     */
    public static function siege(array $donnees): array
    {
        if (filter_var($donnees['soc.siege_chez_office'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return [
                'soc.siege_succursale' => [
                    ['fixé provisoirement à l’étude de Maître Ayelama BAH, Notaire, titulaire de la charge n° 21, avec résidence à Ratoma, (R. Guinée), Nongo, 3', false],
                    ['ème', true],
                    [' Etage, Immeuble Vista Bank, Commune de Ratoma', false],
                ],
                'soc.siege_succursale_rccm' => VariantesRedaction::siegeVariantes($donnees)['soc.siege_texte'],
            ];
        }

        $p = fn (string $cle) => self::texte($donnees[$cle] ?? null) ?? self::POINTILLES;
        $bp = self::texte($donnees['soc.siege_bp'] ?? null);
        $adresse = "{$p('soc.siege_quartier')}, Commune de {$p('soc.siege_commune')}, {$p('soc.siege_ville')} (République de Guinée)"
            . ($bp === null ? '' : ', BP.' . trim(preg_replace('/^B\.?\s*P\.?\s*:?\s*/iu', '', $bp)));

        return [
            'soc.siege_succursale'      => [["fixé à {$adresse}", false]],
            // « REPUBLIQUE DE GUINEE » sans accents, comme l'étude remplit ce formulaire.
            'soc.siege_succursale_rccm' => [[str_replace('RÉPUBLIQUE DE GUINÉE', 'REPUBLIQUE DE GUINEE', self::capitales($adresse)), false]],
        ];
    }

    /**
     * La société mère telle que ses actes la nomment : « KORA NEGOCE SAU », « au capital social de
     * 10.000.000 Francs CFA ».
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    private static function mere(array $donnees): array
    {
        $t = fn (string $cle) => self::texte($donnees[$cle] ?? null);
        $forme = self::forme($donnees);
        $libelle = $forme?->libelleLong()
            ?? $t('mere.forme_autre')
            ?? ($t('mere.forme_juridique') === self::AUTRE_FORME ? null : $t('mere.forme_juridique'))
            ?? self::POINTILLES;

        // La dénomination saisie avec sa forme (« KORA NEGOCE SAU ») ne la prend pas deux fois.
        $nom = self::capitales($t('mere.denomination') ?? self::POINTILLES);
        if ($forme !== null && ! preg_match('/\b' . $forme->value . '$/u', $nom)) {
            $nom .= " {$forme->value}";
        }

        $montant = VariantesRedaction::nombre($donnees['mere.capital_chiffres'] ?? null);
        $montant = $montant === null ? self::POINTILLES : FormatNombre::milliers($montant);
        $devise = $t('mere.capital_devise') ?? self::POINTILLES;
        $de = preg_match('/^[aeiouyéèêh]/iu', $devise) ? "D’" : 'DE ';

        $date = $t('mere.rccm_date');

        return [
            'mere.nom_complet'       => $nom,
            'mere.forme_redigee'     => $libelle,
            'mere.forme_capitales'   => self::capitales($libelle),
            'mere.capital_en_tete'   => "{$montant} {$de}" . self::capitales($devise),
            'mere.capital_redige'    => "{$montant} {$devise}",
            // `mere.siege` et `mere.pays` sortent en capitales (cases du RCCM) ; ici, la saisie.
            'mere.siege_redige'      => ($t('mere.siege') ?? self::POINTILLES) . ' (' . ($t('mere.pays') ?? self::POINTILLES) . ')',
            'mere.rccm_date_mention' => $date === null ? '' : ' en date du ' . (VariantesRedaction::dateCourte($date) ?? $date),
        ];
    }

    /**
     * L'auteur du procès-verbal et ce qui s'accorde avec lui. `POINTILLES` quand on ignore si la
     * société mère a un ou plusieurs associés : un accord deviné serait faux une fois sur deux.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    private static function procesVerbal(array $donnees): array
    {
        $forme = self::forme($donnees);
        $terme = $forme?->estSocieteAnonyme() ? 'actionnaire' : 'associé';
        $unique = $forme?->exigeAssocieUnique() ?? match ($donnees['mere.associes_nombre'] ?? null) {
            self::ASSOCIE_SEUL       => true,
            self::ASSOCIES_PLUSIEURS => false,
            default                  => null,
        };

        $s = fn (string $seul, string $plusieurs) => match ($unique) {
            true => $seul, false => $plusieurs, null => self::POINTILLES,
        };
        $titre = self::majuscule($terme);
        $pages = VariantesRedaction::nombre($donnees['pv.pages'] ?? null);
        $date = self::texte($donnees['pv.date'] ?? null);
        $court = $date === null ? null : VariantesRedaction::dateCourte($date);
        $annee = $court === null ? null : (int) substr($date, 6);
        $jour = $court === null ? null : \Illuminate\Support\Carbon::createFromFormat('d/m/Y', $date);

        return [
            'pv.auteur'              => $s("{$titre} Unique", "{$titre}s"),
            'pv.auteur_sujet'        => $s("L’{$terme} unique", "Les {$terme}s"),
            'pv.auteur_minuscule'    => $s("l’{$terme} unique", "les {$terme}s"),
            'pv.de_auteur_capitales' => self::capitales($s("de l’{$terme} unique", "des {$terme}s")),
            'pv.decide'              => $s('décide', 'décident'),
            'pv.donne'               => $s('donne', 'donnent'),
            'pv.a_pris'              => $s('a pris', 'ont pris'),
            'pv.decision_capitales'  => $s('DECISION', 'RESOLUTION'),
            'pv.decisions'           => $s('décisions', 'résolutions'),
            'pv.decisions_capitales' => $s('DECISIONS', 'RESOLUTIONS'),
            'pv.signataires'         => $s('de la personne qui y est nommée', 'des personnes qui y sont nommées'),
            'pv.annee_capitales'     => $annee === null ? self::POINTILLES : NombreEnLettres::millesime($annee),
            'pv.jour_capitales'      => $jour === null ? self::POINTILLES : NombreEnLettres::dateJourMois($jour),
            'pv.date_capitales'      => $court === null ? self::POINTILLES : self::capitales($court),
            'pv.pages_texte'         => $pages === null ? '………… (……)' : NombreEnLettres::convertir($pages, '') . sprintf(' (%02d)', $pages),
            'pv.heure_capitales'     => self::capitales(Heure::enLettres($donnees['pv.heure'] ?? null) ?? self::POINTILLES),
        ];
    }

    /**
     * La forme de la société mère, si c'en est une que l'étude a réglée. Accepte le libellé du
     * questionnaire et le sigle : le champ était un texte libre jusqu'au 2026-12-24.
     *
     * @param  array<string, mixed>  $donnees
     */
    private static function forme(array $donnees): ?FormeSociete
    {
        $saisie = mb_strtolower(self::texte($donnees['mere.forme_juridique'] ?? null) ?? '', 'UTF-8');

        foreach (self::FORMES as $forme) {
            if (in_array($saisie, [mb_strtolower($forme->libelleLong(), 'UTF-8'), mb_strtolower($forme->value)], true)) {
                return $forme;
            }
        }

        return null;
    }

    private static function capitales(string $texte): string
    {
        return mb_strtoupper($texte, 'UTF-8');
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
