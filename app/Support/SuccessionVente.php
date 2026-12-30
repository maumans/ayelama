<?php

namespace App\Support;

use App\Enums\VarianteVente;
use App\Models\Dossier;
use App\Models\Partie;
use Illuminate\Support\Collection;

/**
 * La vente d'un immeuble par les héritiers de son propriétaire (2026-12-30).
 *
 * Le vendeur n'est plus une personne mais une liste : les héritiers directs, et les branches — les
 * héritiers d'un héritier lui-même décédé. Le questionnaire les range **à plat** (`succ.heritiers`,
 * chacun nommant sa branche) : un bloc ne s'imbrique pas dans un bloc à l'écran, et l'appariement
 * d'une ligne à sa partie se fait sur sa position. C'est l'acte qui les regroupe.
 */
final class SuccessionVente
{
    public const TYPES_ACTES = ['VTE-IMM', 'VTE-SAN'];

    /** Miroir de `NATURE_HERITIERS` (questionnaires.js). */
    public const NATURE = 'Héritiers (succession)';

    public const ROLE      = 'heritier';
    public const HERITIERS = 'succ.heritiers';
    public const BRANCHES  = 'succ.branches';

    /** Miroirs de `HERITIER_DIRECT`, `REPRESENTANT_HERITIER` et `LIENS_HERITIER`. */
    public const DIRECT = 'Héritier direct';
    public const REPRESENTANT_HERITIER = 'Un autre héritier';
    public const LIENS = ['Fils', 'Fille', 'Veuf', 'Veuve', 'Autre'];

    /** Miroir de `ORIGINES_PV_FAMILLE`. */
    public const CLE_PV    = 'pvf.origine';
    public const PV_ETUDE  = "Établi par l'étude";
    public const PV_FOURNI = 'Fourni par la famille';

    /** Valeur de `bien.origine_mode` dans une vente ordinaire. */
    public const ORIGINE_HERITAGE = 'Héritage';

    public static function concerne(?string $codeTypeActe, array $donnees): bool
    {
        return in_array($codeTypeActe, self::TYPES_ACTES, true) && self::vendeurEstUneSuccession($donnees);
    }

    public static function vendeurEstUneSuccession(array $donnees): bool
    {
        $nature = $donnees[VarianteVente::CLE_VENDEUR] ?? null;

        return is_string($nature) && trim($nature) === self::NATURE;
    }

    /** @return array<int, array<string, mixed>> les héritiers saisis, à leur position dans le bloc */
    public static function heritiers(array $donnees): array
    {
        return self::lignes($donnees, self::HERITIERS, 'prenom_nom');
    }

    /** @return array<int, array<string, mixed>> */
    public static function branches(array $donnees): array
    {
        return self::lignes($donnees, self::BRANCHES, 'nom');
    }

    /** Une ligne vide n'est personne ; les clés gardent la position, qui relie la ligne à sa partie. */
    private static function lignes(array $donnees, string $bloc, string $nom): array
    {
        $lignes = $donnees[$bloc] ?? null;

        return array_filter(is_array($lignes) ? $lignes : [], fn ($l) => is_array($l) && self::cleNom($l[$nom] ?? null) !== '');
    }

    /** Sans branche nommée, on est héritier direct. */
    public static function estDirect(array $heritier): bool
    {
        return in_array(self::cleNom($heritier['branche'] ?? null), ['', self::cleNom(self::DIRECT)], true);
    }

    /** @return array<int, array<string, mixed>> un seul élément dans une succession correcte */
    public static function administrateurs(array $donnees): array
    {
        return array_filter(self::heritiers($donnees), fn (array $h) => filter_var($h['administrateur'] ?? false, FILTER_VALIDATE_BOOLEAN));
    }

    /**
     * Les annexes du contrat propres à la succession : chaque jugement, puis le procès-verbal. Leur
     * désignation reprend ce qui a été saisi, sans phrase : c'est le modèle qui rédige.
     *
     * @return array<int, array{rang: string, libelle: string}>
     */
    public static function annexes(array $donnees): array
    {
        $jugement = fn (string $quoi, array $l) => $quoi
            . (filled($l['jugement_numero'] ?? null) ? " n° {$l['jugement_numero']}" : '')
            . (filled($l['jugement_tribunal'] ?? null) ? ", {$l['jugement_tribunal']}" : '')
            . (filled($l['jugement_date'] ?? null) ? ", {$l['jugement_date']}" : '');

        $libelles = [$jugement("Jugement d'hérédité", collect($donnees)->filter(fn ($v, $k) => str_starts_with((string) $k, 'succ.jugement_'))
            ->mapWithKeys(fn ($v, $k) => [substr($k, 5) => $v])->all())];
        foreach (self::branches($donnees) as $branche) {
            $libelles[] = $jugement("Jugement d'hérédité de la branche de " . self::feu($branche['civilite'] ?? null) . " {$branche['nom']}", $branche);
        }
        $libelles[] = 'Procès-verbal de conseil de famille' . (filled($donnees['pvf.date'] ?? null) ? ", {$donnees['pvf.date']}" : '');

        return array_map(fn (string $l, int $i) => ['rang' => (string) ($i + 1), 'libelle' => $l], $libelles, array_keys($libelles));
    }

    /** L'administrateur, ou `null` tant qu'il n'y en a pas exactement un. */
    public static function administrateur(array $donnees): ?array
    {
        $designes = self::administrateurs($donnees);

        return count($designes) === 1 ? reset($designes) : null;
    }

    /**
     * Les parties qui signent la vente pour la succession : l'administrateur seul. Faute de le
     * connaître, tous les héritiers — un signataire manquant se voit, un signataire oublié non.
     *
     * @return Collection<int, Partie>
     */
    public static function vendeurs(Dossier $dossier): Collection
    {
        $heritiers = $dossier->parties->where('role', self::ROLE);
        $designes  = array_keys(self::administrateurs($dossier->questionnaire?->donnees ?? []));
        $parties   = count($designes) === 1 ? $heritiers->where('donnees_index', $designes[0]) : collect();

        return ($parties->isEmpty() ? $heritiers : $parties)->values();
    }

    /** « feu » ou « feue ». */
    public static function feu(mixed $civilite): string
    {
        return in_array($civilite, ['Mme', 'Mlle', 'Madame', 'Mademoiselle'], true) ? 'feue' : 'feu';
    }

    /** Le vendeur en un nom : « Les héritiers de feu Mamadou BAH ». */
    public static function designation(array $donnees): ?string
    {
        $nom = trim((string) ($donnees['succ.defunt_nom'] ?? ''));

        return $nom === '' ? null : 'Les héritiers de ' . self::feu($donnees['succ.defunt_civilite'] ?? null) . ' ' . $nom;
    }

    /** À qui le prix est payé : l'administrateur, sauf réponse contraire. */
    public static function beneficiaire(array $donnees): ?string
    {
        return trim((string) ($donnees['prix.beneficiaire'] ?? '')) ?: (self::administrateur($donnees)['prenom_nom'] ?? null);
    }

    /** L'étude rédige le procès-verbal du conseil de famille et sa feuille de présence. */
    public static function pvParEtude(array $donnees): bool
    {
        return self::vendeurEstUneSuccession($donnees) && ($donnees[self::CLE_PV] ?? null) === self::PV_ETUDE;
    }

    /** Un nom tel qu'on le compare : ni casse ni espaces doubles. Miroir de `cleNom()`. */
    public static function cleNom(mixed $nom): string
    {
        return is_scalar($nom) ? trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $nom))) : '';
    }
}
