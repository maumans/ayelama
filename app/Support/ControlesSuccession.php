<?php

namespace App\Support;

use App\Models\Dossier;
use App\Models\Partie;
use Illuminate\Support\Carbon;

/**
 * Ce qui empêche de certifier une vente par des héritiers (2026-12-30), et la décision du notaire sur
 * les mineurs.
 *
 * ⚠️ La règle exacte du mineur (tuteur, conseil de famille, homologation) reste à confirmer par
 * l'étude : on exige ici un représentant et la pièce qui justifie ses pouvoirs, rien de plus, et le
 * notaire peut passer outre avec un motif. Tout tient dans `mineurs()`.
 */
final class ControlesSuccession
{
    public const MAJORITE = 18;

    public const AVERTISSEMENT_MINEUR = 'Héritier mineur : autorisation à vérifier par le notaire';

    /** Miroirs des raisons de `anomaliesSuccession()` (successionVente.js) et des règles du bloc. */
    public const RAISONS = [
        'branche_double'   => 'Deux branches portent ce nom : ajoutez de quoi les distinguer',
        'heritier_double'  => 'Deux héritiers portent ce nom : ajoutez de quoi les distinguer',
        'branche_vide'     => 'Aucun héritier n’est rattaché à cette branche',
        'branche_inconnue' => 'Cette branche n’existe pas ou plus : choisissez-la de nouveau',
        'representant_inconnu'    => 'Cet héritier n’est pas ou plus dans la liste : choisissez-le de nouveau',
        'soi_meme'                => 'Une personne ne peut pas se représenter elle-même',
        'representant_represente' => 'Cet héritier est lui-même représenté : désignez une personne présente',
    ];

    /** @return array<int, array{cle: string, texte: string}> */
    public static function blocages(Dossier $dossier): array
    {
        if (! in_array($dossier->typeActe?->code, SuccessionVente::TYPES_ACTES, true)) {
            return [];
        }
        $dossier->loadMissing('questionnaire', 'parties.pieces');
        $donnees = $dossier->questionnaire?->donnees ?? [];

        if (! SuccessionVente::vendeurEstUneSuccession($donnees)) {
            $manque = ($donnees['bien.origine_mode'] ?? null) === SuccessionVente::ORIGINE_HERITAGE ? self::jugementIncomplet($donnees, 'succ.jugement_') : null;

            return $manque ? [self::blocage("Le vendeur tient le bien d'un héritage : renseignez le jugement d'hérédité ({$manque}).")] : [];
        }

        $textes = [];
        if ($manque = self::jugementIncomplet($donnees, 'succ.jugement_')) {
            $textes[] = "Jugement d'hérédité incomplet : {$manque}.";
        }
        foreach (SuccessionVente::branches($donnees) as $branche) {
            if ($manque = self::jugementIncomplet($branche, 'jugement_')) {
                $textes[] = "Jugement d'hérédité de la branche « {$branche['nom']} » incomplet : {$manque}.";
            }
        }

        $designes = count(SuccessionVente::administrateurs($donnees));
        if ($designes !== 1) {
            $textes[] = $designes === 0 ? "Désignez l'administrateur de la succession parmi les héritiers." : "Une succession n'a qu'un administrateur : {$designes} sont désignés.";
        }

        $textes = [...$textes, ...self::liens($donnees), ...self::absents($dossier, $donnees)];

        $acte = self::dateActe($dossier, $donnees);
        $pv   = SuiviPrixVente::date($donnees['pvf.date'] ?? null);
        if ($pv && $acte && $pv->gt($acte)) {
            $textes[] = "Le procès-verbal du conseil de famille ({$pv->format('d/m/Y')}) est postérieur au contrat ({$acte->format('d/m/Y')}).";
        }

        return [
            ...array_map(self::blocage(...), $textes),
            ...array_values(array_map(
                fn (array $m) => ['cle' => 'heritier_mineur', 'texte' => "{$m['nom']} : {$m['manque']}. " . self::AVERTISSEMENT_MINEUR . '.'],
                array_filter(self::mineurs($dossier), fn (array $m) => $m['manque'] !== null && ! $m['leve']),
            )),
        ];
    }

    /**
     * Les héritiers mineurs à la date de l'acte, et ceux dont l'âge est inconnu : un âge qu'on ne sait
     * pas ne vaut pas majorité.
     *
     * @return array<int, array{nom: string, age: ?int, manque: ?string, leve: bool}>
     */
    public static function mineurs(Dossier $dossier): array
    {
        $donnees = $dossier->questionnaire?->donnees ?? [];
        if (! SuccessionVente::concerne($dossier->typeActe?->code, $donnees)) {
            return [];
        }
        $le      = self::dateActe($dossier, $donnees) ?? Carbon::today();
        $leves   = $dossier->mineurs_autorises['personnes'] ?? [];
        $mineurs = [];

        foreach (SuccessionVente::heritiers($donnees) as $i => $heritier) {
            $age = self::age($heritier, $le);
            if ($age !== null && $age >= self::MAJORITE) {
                continue;
            }
            $mineurs[] = [
                'nom'    => trim($heritier['prenom_nom']),
                'age'    => $age,
                'manque' => $age === null ? 'âge inconnu, saisissez sa date ou son année de naissance' : self::pouvoirManquant(self::partie($dossier, $i)),
                'leve'   => in_array(SuccessionVente::cleNom($heritier['prenom_nom']), $leves, true),
            ];
        }

        return $mineurs;
    }

    /** @return array<string, mixed>|null */
    public static function pourEcran(Dossier $dossier): ?array
    {
        $mineurs = self::mineurs($dossier);

        return $mineurs === [] ? null : [
            'avertissement' => self::AVERTISSEMENT_MINEUR,
            'mineurs'       => $mineurs,
            'a_lever'       => array_filter($mineurs, fn (array $m) => $m['manque'] !== null && ! $m['leve']) !== [],
            'decision'      => $dossier->mineurs_autorises,
            'peut_lever'    => (bool) auth()->user()?->can('autoriserMineurs', $dossier),
        ];
    }

    /**
     * La date de l'acte : la dernière signature, sinon celle du questionnaire. Lue aussi pour l'âge.
     *
     * @param array<string, mixed> $donnees
     */
    public static function dateActe(Dossier $dossier, array $donnees): ?Carbon
    {
        return $dossier->derniereSignature()?->copy()->startOfDay() ?? SuiviPrixVente::date($donnees['vente.date_acte'] ?? null);
    }

    /** L'année seule est jugée au 31 décembre : on ne tient pas pour majeur quelqu'un qui ne l'est peut-être pas. */
    private static function age(array $heritier, Carbon $le): ?int
    {
        $naissance = SuiviPrixVente::date($heritier['date_naissance'] ?? null);
        $annee     = $heritier['annee_naissance'] ?? null;
        if (! $naissance && is_scalar($annee) && preg_match('/^\d{4}$/', trim((string) $annee))) {
            $naissance = Carbon::create((int) $annee, 12, 31);
        }

        return $naissance ? max(0, (int) $naissance->diffInYears($le, false)) : null;
    }

    private static function partie(Dossier $dossier, int $index): ?Partie
    {
        return $dossier->parties->where('role', SuccessionVente::ROLE)->firstWhere('donnees_index', $index);
    }

    private static function pouvoirManquant(?Partie $partie): ?string
    {
        if (! $partie?->represente_par_partie_id) {
            return 'mineur sans représentant';
        }
        $titre   = $partie->representation_motif?->jeuDePiecesDuTitre();
        $pieces  = $titre ? array_keys(Partie::jeuDePieces($titre)) : [];
        $fournie = $partie->pieces->whereIn('categorie', $pieces)->contains('est_fourni', true);

        return $fournie ? null : 'mineur, la pièce qui justifie les pouvoirs de son représentant manque';
    }

    /** Chaque majeur est là, ou quelqu'un l'est pour lui. @return array<int, string> */
    private static function absents(Dossier $dossier, array $donnees): array
    {
        $mineurs = array_map(SuccessionVente::cleNom(...), array_column(self::mineurs($dossier), 'nom'));
        $textes  = [];
        foreach (SuccessionVente::heritiers($donnees) as $i => $heritier) {
            if (in_array(SuccessionVente::cleNom($heritier['prenom_nom']), $mineurs, true)
                || filter_var($heritier['present'] ?? false, FILTER_VALIDATE_BOOLEAN) || self::partie($dossier, $i)?->represente_par_partie_id) {
                continue;
            }
            $textes[] = "{$heritier['prenom_nom']} n'est ni présent ni représenté.";
        }

        return $textes;
    }

    /** Une branche ou un représentant désigné par un nom que plus personne ne porte. @return array<int, string> */
    private static function liens(array $donnees): array
    {
        $heritiers = SuccessionVente::heritiers($donnees);
        $branches  = SuccessionVente::branches($donnees);
        $textes    = [];
        $dire      = function (string $nom, string $raison) use (&$textes) {
            $textes[] = trim($nom) . ' : ' . self::RAISONS[$raison] . '.';
        };
        $doublons = function (array $lignes, string $champ, string $raison) use ($dire) {
            $vus = [];
            foreach ($lignes as $l) {
                $cle = SuccessionVente::cleNom($l[$champ]);
                isset($vus[$cle]) ? $dire($l[$champ], $raison) : $vus[$cle] = true;
            }
        };
        $doublons($branches, 'nom', 'branche_double');
        $doublons($heritiers, 'prenom_nom', 'heritier_double');

        $cles   = array_map(fn (array $b) => SuccessionVente::cleNom($b['nom']), $branches);
        $places = array_map(fn (array $h) => SuccessionVente::cleNom($h['branche'] ?? null), $heritiers);
        foreach ($branches as $branche) {
            if (! in_array(SuccessionVente::cleNom($branche['nom']), $places, true)) {
                $dire($branche['nom'], 'branche_vide');
            }
        }

        $parNom = [];
        foreach ($heritiers as $h) {
            $parNom[SuccessionVente::cleNom($h['prenom_nom'])] = $h;
        }
        $represente = fn (array $h) => filter_var($h['est_represente'] ?? false, FILTER_VALIDATE_BOOLEAN);
        foreach ($heritiers as $i => $h) {
            if (! SuccessionVente::estDirect($h) && ! in_array($places[$i], $cles, true)) {
                $dire($h['prenom_nom'], 'branche_inconnue');
            }
            $qui = SuccessionVente::cleNom($h['repr_heritier'] ?? null);
            if (! $represente($h) || ($h['repr_qui'] ?? null) !== SuccessionVente::REPRESENTANT_HERITIER || $qui === '') {
                continue;
            }
            $raison = match (true) {
                ! isset($parNom[$qui])                              => 'representant_inconnu',
                $qui === SuccessionVente::cleNom($h['prenom_nom'])  => 'soi_meme',
                $represente($parNom[$qui])                          => 'representant_represente',
                default                                             => null,
            };
            if ($raison) {
                $dire($h['prenom_nom'], $raison);
            }
        }

        return $textes;
    }

    /** Ce qui manque à un jugement, en clair ; `null` s'il est complet. */
    private static function jugementIncomplet(array $source, string $prefixe): ?string
    {
        $manque = array_filter(
            ['numero' => 'numéro', 'tribunal' => 'tribunal', 'date' => "date d'audience"],
            fn (string $champ) => blank($source["{$prefixe}{$champ}"] ?? null), ARRAY_FILTER_USE_KEY,
        );

        return $manque ? implode(', ', $manque) . ' à compléter' : null;
    }

    /** @return array{cle: string, texte: string} */
    private static function blocage(string $texte): array
    {
        return ['cle' => 'succession', 'texte' => $texte];
    }
}
