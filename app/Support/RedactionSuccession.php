<?php

namespace App\Support;

use App\Services\NombreEnLettres;
use Illuminate\Support\Carbon;

/**
 * Ce que les actes d'une vente par des héritiers écrivent sans que personne le saisisse (2026-12-30) :
 * l'administrateur, les listes numérotées, les branches et leurs membres, la présence, les signatures.
 *
 * Aucune phrase juridique n'est composée ici : seulement les mots que les actes de vente de l'étude
 * emploient déjà pour une personne (« né à … », « délivré le … », « A ce, représenté par … »).
 *
 * Tout part d'une seule source, le questionnaire : l'administrateur, le bien, l'acquéreur et le prix ne
 * peuvent donc pas différer d'un acte à l'autre.
 *
 * ⚠️ Miroir assumé dans `tools/generer-balises-resolvables.mjs`.
 */
final class RedactionSuccession
{
    private const P = RedactionSau::POINTILLES;

    /** Les personnes dont l'état civil peut être incomplet, écrites à la racine ⇒ leur préfixe. */
    private const RACINES = ['adm', 'acq'];

    /**
     * @param  array<string, mixed>  $donnees  déjà passées par `sansVides()`
     * @return array<string, mixed>
     */
    public static function ajouts(array $donnees): array
    {
        $heritiers = array_values(array_map(fn (array $h) => self::personne($h, $donnees), SuccessionVente::heritiers($donnees)));
        $cles      = array_map(fn (array $b) => SuccessionVente::cleNom($b['nom']), SuccessionVente::branches($donnees));
        $rattache  = fn (array $h) => ! SuccessionVente::estDirect($h) && in_array(SuccessionVente::cleNom($h['branche']), $cles, true);

        // Rattaché à une branche disparue : écrit parmi les directs plutôt qu'oublié. La certification l'arrête.
        $directs  = array_values(array_filter($heritiers, fn (array $h) => ! $rattache($h)));
        $branches = [];
        foreach (array_values(SuccessionVente::branches($donnees)) as $i => $branche) {
            $membres = array_values(array_filter($heritiers, fn (array $h) => $rattache($h) && SuccessionVente::cleNom($h['branche']) === SuccessionVente::cleNom($branche['nom'])));
            $feu = SuccessionVente::feu($branche['civilite'] ?? null);
            $branches[] = [
                'rang'        => (string) (count($directs) + $i + 1),
                'feu'         => $feu,
                'designation' => "Les héritiers de {$feu} {$branche['nom']}",
                'nb_membres'  => (string) count($membres),
                'membres'     => VariantesRedaction::bloc(self::numeroter($membres), []),
            ] + $branche;
        }
        $directs = self::numeroter($directs);

        // Dans l'ordre de l'acte : les directs, puis chaque branche.
        $tous     = [...$directs, ...array_merge([], ...array_column($branches, 'membres'))];
        $suivant  = count($directs) + count($branches) + 1;
        $ajouts   = [
            'heritiers' => $directs,
            'branches'  => $branches,
            'presence'  => array_map(fn (array $h, int $i) => [
                'rang' => (string) ($i + 1), 'nom' => $h['nom_complet'], 'mandataire' => $h['mandataire'],
            ], $tous, array_keys($tous)),
            'signatures_heritiers' => array_map(fn (array $h, int $i) => [
                'rang' => (string) ($i + 1), 'nom' => $h['signataire'], 'heritier' => $h['nom_complet'],
            ], $tous, array_keys($tous)),
            'annexes'                  => SuccessionVente::annexes($donnees),
            'succ.designation'         => SuccessionVente::designation($donnees) ?? self::P,
            'succ.defunt_feu'          => SuccessionVente::feu($donnees['succ.defunt_civilite'] ?? null),
            'succ.nb_heritiers'        => (string) count($tous),
            'succ.nb_heritiers_lettres' => NombreEnLettres::convertir((float) count($tous), ''),
            'acq.rang'                 => (string) $suivant,
        ];
        if ($longue = VariantesRedaction::personne((string) ($donnees['succ.defunt_civilite'] ?? ''))['civilite_longue'] ?? null) {
            $ajouts['succ.defunt_civilite_longue'] = $longue;
        }

        $administrateur = SuccessionVente::administrateur($donnees);
        foreach ($administrateur ? self::personne($administrateur, $donnees) : [] as $cle => $valeur) {
            if (is_scalar($valeur)) {
                $ajouts["adm.{$cle}"] = $valeur;
            }
        }
        if (($beneficiaire = SuccessionVente::beneficiaire($donnees)) !== null) {
            $ajouts['prix.beneficiaire'] = $beneficiaire;
        }
        // Au milieu d'une phrase : « par virement ».
        if (filled($donnees['prix.mode'] ?? null)) {
            $ajouts['prix.mode'] = mb_strtolower((string) $donnees['prix.mode'], 'UTF-8');
        }

        return $ajouts;
    }

    /**
     * Un héritier tel que l'acte le présente. `accords_modele` n'est pas une balise : ce qu'il faut ôter
     * du modèle pour cette personne-là ({@see accordsIdentite()}).
     *
     * @param  array<string, mixed>  $h
     * @return array<string, mixed>
     */
    private static function personne(array $h, array $donnees): array
    {
        $represente = filter_var($h['est_represente'] ?? false, FILTER_VALIDATE_BOOLEAN);
        // Désigné parmi les héritiers : son identité vient de sa propre ligne, jamais d'une saisie.
        if ($represente && ($h['repr_qui'] ?? null) === SuccessionVente::REPRESENTANT_HERITIER) {
            foreach (SuccessionVente::heritiers($donnees) as $autre) {
                if (SuccessionVente::cleNom($autre['prenom_nom']) === SuccessionVente::cleNom($h['repr_heritier'] ?? null)) {
                    foreach (['civilite', 'prenom_nom', 'prenoms', 'nom_famille'] as $champ) {
                        $h["repr_{$champ}"] = $autre[$champ] ?? null;
                    }
                }
            }
        }
        $h = array_filter($h, fn ($v) => $v !== null && $v !== '');

        $ajouts     = RedactionVente::identite($h);
        $mandataire = $represente ? RedactionVente::nomComplet(self::representant($h)) : '';
        $mandataire = $represente && $mandataire === '' ? self::P : $mandataire;
        $present    = filter_var($h['present'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $represente && ! $present) {
            // Ni l'un ni l'autre n'a été dit : l'acte ne l'affirme pas.
            $ajouts['comparution'] = 'A ce, ' . self::P;
        }

        $age = ControlesSuccession::age($h, SuiviPrixVente::date($donnees[RedactionVente::CLE_DATE] ?? null) ?? Carbon::today());

        return [
            'nom_complet' => RedactionVente::nomComplet($h),
            'mandataire'  => $mandataire,
            // Un mineur ne signe pas : sans représentant désigné, la case attend.
            'signataire'  => $represente ? $mandataire : ($age !== null && $age < ControlesSuccession::MAJORITE ? self::P : RedactionVente::nomComplet($h)),
            'lien'        => self::lien($h),
            'representation_phrase' => $represente ? ', ' . preg_replace('/^A ce, /u', '', $ajouts['comparution']) : '',
            'naissance_texte' => self::naissance($h),
            'piece_phrase'    => self::piece($h, $ajouts),
        ] + self::anneeSeule($h) + $ajouts + ['accords_modele' => self::etatCivilIncomplet($h)];
    }

    /** @return array<string, mixed> */
    private static function representant(array $h): array
    {
        $identite = [];
        foreach ($h as $cle => $valeur) {
            if (str_starts_with((string) $cle, 'repr_')) {
                $identite[substr($cle, 5)] = $valeur;
            }
        }

        return $identite;
    }

    /** « fils », « fille » d'après la personne, même si l'étude a coché l'autre. */
    private static function lien(array $h): string
    {
        $femme = SuccessionVente::feu($h['civilite'] ?? null) === 'feue';

        return match ($h['lien'] ?? null) {
            'Fils', 'Fille' => filled($h['civilite'] ?? null) ? ($femme ? 'fille' : 'fils') : mb_strtolower($h['lien']),
            'Veuf', 'Veuve' => filled($h['civilite'] ?? null) ? ($femme ? 'veuve' : 'veuf') : mb_strtolower($h['lien']),
            default         => trim((string) ($h['lien_precision'] ?? '')) ?: self::P,
        };
    }

    /** « le quinze mars mille neuf cent quatre-vingt-cinq », ou « en mille neuf cent soixante ». */
    private static function naissance(array $h): string
    {
        $date = VariantesRedaction::dateRedigee((string) ($h['date_naissance'] ?? ''));

        return $date !== null ? "le {$date}" : (($annee = self::annee($h)) !== null ? 'en ' . self::millesime($annee) : 'le ' . self::P);
    }

    /** « du passeport numéro …, délivré le … à … et expirant le … » : une date absente n'est pas écrite. */
    private static function piece(array $h, array $ajouts): string
    {
        $delivree = VariantesRedaction::dateRedigee((string) ($h['piece_delivree_le'] ?? ''));
        $expire   = VariantesRedaction::dateRedigee((string) ($h['piece_expire_le'] ?? ''));
        $lieu     = $h['piece_delivree_a'] ?? null;

        return ($ajouts['piece_type_du'] ?? self::P) . ' numéro ' . ($h['piece_numero'] ?? self::P)
            . ($delivree || $lieu ? ', ' . ($ajouts['piece_delivre'] ?? 'délivré') . ($delivree ? " le {$delivree}" : '') . ($lieu ? " à {$lieu}" : '') : '')
            . ($expire ? " et expirant le {$expire}" : '');
    }

    // ── Naissance par année seule, pièce sans date ───────────────────────────

    /** L'année, quand elle seule est connue. */
    private static function annee(array $l, string $repr = ''): ?int
    {
        $annee = trim((string) (is_scalar($l["{$repr}annee_naissance"] ?? null) ? $l["{$repr}annee_naissance"] : ''));

        return blank($l["{$repr}date_naissance"] ?? null) && preg_match('/^\d{4}$/', $annee) ? (int) $annee : null;
    }

    private static function millesime(int $annee): string
    {
        return mb_strtolower(NombreEnLettres::millesime($annee), 'UTF-8');
    }

    /**
     * Les balises de la date de naissance, remplies de l'année. « le » devient « en » dans le modèle.
     *
     * @return array<string, string>
     */
    public static function anneeSeule(array $l): array
    {
        $ajouts = [];
        foreach (['', 'repr_'] as $repr) {
            if (($annee = self::annee($l, $repr)) !== null) {
                $ajouts += [
                    "{$repr}date_naissance"         => (string) $annee,
                    "{$repr}date_naissance_jma"     => (string) $annee,
                    "{$repr}date_naissance_court"   => (string) $annee,
                    "{$repr}date_naissance_texte"   => self::millesime($annee),
                    "{$repr}date_naissance_lettres" => NombreEnLettres::millesime($annee),
                ];
            }
        }

        return $ajouts;
    }

    /** @return array<int, string> ce qui manque, à ôter du modèle pour cette personne */
    private static function etatCivilIncomplet(array $l, bool $pieces = true): array
    {
        // Une société n'a pas de pièce d'identité ; son représentant, si.
        $societe = \App\Enums\VarianteVente::estSociete($l['type_personne'] ?? null);
        $manques = [];
        foreach (['', 'repr_'] as $repr) {
            if (self::annee($l, $repr) !== null) {
                $manques[] = "{$repr}annee";
            }
            if (! $pieces || ($repr === '' && $societe) || ($repr !== '' && ! filter_var($l['est_represente'] ?? false, FILTER_VALIDATE_BOOLEAN))) {
                continue;
            }
            if (blank($l["{$repr}piece_delivree_le"] ?? null)) {
                $manques[] = $repr . (blank($l["{$repr}piece_delivree_a"] ?? null) ? 'delivrance' : 'delivree_le');
            }
            if (blank($l["{$repr}piece_expire_le"] ?? null)) {
                $manques[] = "{$repr}expire";
            }
        }

        return $manques;
    }

    /**
     * Les mêmes manques, en retouches du modèle : « le ${…date_naissance_texte} » devient « en ${…} », et
     * « , délivré le … » ou « et expirant le … » s'en va avec sa date.
     *
     * @param  array<int, string>  $manques
     * @return array<string, string>  voir `GabaritWord::accorder()`
     */
    public static function accordsIdentite(string $bloc, string $suffixe, array $manques): array
    {
        $accords = [];
        foreach ($manques as $manque) {
            $repr   = str_starts_with($manque, 'repr_') ? 'repr_' : '';
            $balise = fn (string $champ, string $formes = '') => '\$\{' . preg_quote("{$bloc}.{$repr}{$champ}", '/') . $formes . preg_quote($suffixe, '/') . '\}';
            $dates  = '(?:_texte|_jma|_court|_lettres)?';
            $accords += match (substr($manque, strlen($repr))) {
                'annee'       => ['/(?<!\p{L})(le)\s' . $balise('date_naissance', $dates) . '/iu' => 'en'],
                'delivree_le' => ['/(\sle\s' . $balise('piece_delivree_le', $dates) . ')/u' => ''],
                'delivrance'  => ['/(,?\s(?:délivrée?|' . $balise('piece_delivre') . ')\sle\s' . $balise('piece_delivree_le', $dates) . '(?:\sà\s' . $balise('piece_delivree_a') . ')?)/u' => ''],
                'expire'      => ['/((?:,?\s+et|,)?\s+expirant\sle\s' . $balise('piece_expire_le', $dates) . ')/u' => ''],
            };
        }

        return $accords;
    }

    /**
     * Les retouches des personnes écrites à la racine, et des co-acquéreurs déjà recopiés. L'année seule
     * vaut pour toutes les ventes ; une pièce sans date, pour celle par des héritiers : les autres gardent
     * les pointillés d'aujourd'hui.
     *
     * @param  array<string, mixed>  $donnees  enrichies
     * @return array<string, string>
     */
    public static function retouches(array $donnees): array
    {
        $succession = SuccessionVente::vendeurEstUneSuccession($donnees);
        $accords    = [];

        foreach ($succession ? self::RACINES : array_keys(RedactionVente::BLOCS) as $prefixe) {
            $personne = [];
            foreach ($donnees as $cle => $valeur) {
                if (str_starts_with((string) $cle, "{$prefixe}.")) {
                    $personne[substr($cle, strlen($prefixe) + 1)] = $valeur;
                }
            }
            if ($personne !== []) {
                $accords += self::accordsIdentite($prefixe, '', self::manquesDe($personne, $succession));
            }
        }
        foreach (RedactionVente::BLOCS as $bloc) {
            foreach (array_values(is_array($donnees[$bloc] ?? null) ? $donnees[$bloc] : []) as $i => $ligne) {
                $accords += is_array($ligne) ? self::accordsIdentite($bloc, '#' . ($i + 1), self::manquesDe($ligne, $succession)) : [];
            }
        }
        // Facultative : sans elle, ni pointillés ni virgule en l'air.
        if ($succession && blank($donnees['succ.deces_cause'] ?? null)) {
            $accords['/(,?\s*\$\{succ\.deces_cause\})/u'] = '';
        }

        return $accords;
    }

    /** `anneeSeule()` a déjà rempli la date : c'est l'année saisie qui dit qu'elle est seule. */
    private static function manquesDe(array $l, bool $pieces): array
    {
        if (preg_match('/^\d{4}$/', (string) ($l['date_naissance'] ?? ''))) {
            unset($l['date_naissance']);
        }
        if (preg_match('/^\d{4}$/', (string) ($l['repr_date_naissance'] ?? ''))) {
            unset($l['repr_date_naissance']);
        }

        return self::etatCivilIncomplet($l, $pieces);
    }

    /** @param array<int, array<string, mixed>> $lignes */
    private static function numeroter(array $lignes): array
    {
        return array_map(fn (array $l, int $i) => ['rang' => (string) ($i + 1)] + $l, $lignes, array_keys($lignes));
    }
}
