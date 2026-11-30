<?php

namespace Tests\Unit;

use App\Services\NombreEnLettres;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le pluriel de `cent` et `quatre-vingt`, et le cas du millésime.
 *
 * Né d'un défaut mesuré le 2026-11-30 : l'article 7 des statuts sortait « CENT (100) parts
 * sociales de UN MILLION CINQ **CENTS** MILLE (1.500.000) FRANCS GUINEENS ». Six valeurs
 * nominales de parts en base le déclenchaient. La règle est à trois branches, et chacune a ici
 * son exemple — c'est ce qui empêche de « corriger » l'une en cassant l'autre :
 *
 *   1. en **fin** de nombre, `cent` et `quatre-vingt` prennent le `s` (« deux cents ») ;
 *   2. devant `mille`, **invariable**, ils le perdent (« deux cent mille ») ;
 *   3. devant `millions` / `milliards`, qui sont des **noms**, ils le gardent
 *      (« deux cents millions »).
 *
 * Le millésime (§`millesime()`) est une quatrième position : une année est invariable, quel que
 * soit ce qui la précède.
 */
class NombreEnLettresTest extends TestCase
{
    public static function nombres(): array
    {
        return [
            // 1. fin de nombre : le pluriel
            'deux cents'            => [200, 'DEUX CENTS'],
            'trois cents'           => [300, 'TROIS CENTS'],
            'quatre-vingts'         => [80, 'QUATRE-VINGTS'],

            // 2. devant « mille » : pas de pluriel
            'deux cent mille'       => [200000, 'DEUX CENT MILLE'],
            'cinq cent mille'       => [500000, 'CINQ CENT MILLE'],
            'quatre-vingt mille'    => [80000, 'QUATRE-VINGT MILLE'],
            'un million cinq cent mille' => [1500000, 'UN MILLION CINQ CENT MILLE'],

            // 3. devant « millions » : pluriel conservé
            'deux cents millions'   => [200000000, 'DEUX CENTS MILLIONS'],
            'trois cents milliards' => [300000000000, 'TROIS CENTS MILLIARDS'],

            // Invariables en toute position
            'cent mille'            => [100000, 'CENT MILLE'],
            'capital courant'       => [10000000, 'DIX MILLIONS'],
        ];
    }

    #[DataProvider('nombres')]
    public function test_le_pluriel_de_cent_et_quatre_vingt(int $nombre, string $attendu): void
    {
        $this->assertSame($attendu, NombreEnLettres::convertir((float) $nombre, ''));
    }

    /**
     * Un **millésime** est invariable : « mille neuf cent quatre-vingt », et non
     * « quatre-vingts » comme le même nombre employé en quantité.
     *
     * La règle ne vivait qu'à un des six endroits qui écrivent une année en lettres : une
     * naissance en 1980 sortait « quatre-vingt » dans la comparution et « QUATRE-VINGTS » dans
     * la variante `_lettres` du **même** acte.
     */
    public function test_un_millesime_est_invariable(): void
    {
        $this->assertSame('MILLE NEUF CENT QUATRE-VINGT', NombreEnLettres::millesime(1980));
        $this->assertSame('MILLE HUIT CENT', NombreEnLettres::millesime(1800));
        $this->assertSame('DEUX MILLE VINGT-SIX', NombreEnLettres::millesime(2026));

        // La même année en quantité garde son pluriel : les deux formes doivent différer,
        // sinon `millesime()` ne sert plus à rien.
        $this->assertSame('MILLE NEUF CENT QUATRE-VINGTS', NombreEnLettres::convertir(1980.0, ''));
    }

    /** Le premier du mois se dit « PREMIER », jamais « UN » — convention notariale. */
    public function test_le_premier_du_mois(): void
    {
        $this->assertSame('PREMIER FÉVRIER', NombreEnLettres::dateJourMois(new \DateTimeImmutable('2026-02-01')));
        $this->assertSame('DEUX FÉVRIER', NombreEnLettres::dateJourMois(new \DateTimeImmutable('2026-02-02')));
    }

    /** La date complète passe par le millésime, pas par `convertir()`. */
    public function test_la_date_complete_emploie_le_millesime(): void
    {
        $this->assertSame(
            'QUINZE FÉVRIER MILLE NEUF CENT QUATRE-VINGT',
            NombreEnLettres::dateComplete(new \DateTimeImmutable('1980-02-15')),
        );
    }
}
