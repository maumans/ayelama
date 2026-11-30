<?php

namespace App\Services;

class NombreEnLettres
{
    private static $unites = [
        0 => 'zéro', 1 => 'un', 2 => 'deux', 3 => 'trois', 4 => 'quatre',
        5 => 'cinq', 6 => 'six', 7 => 'sept', 8 => 'huit', 9 => 'neuf',
        10 => 'dix', 11 => 'onze', 12 => 'douze', 13 => 'treize',
        14 => 'quatorze', 15 => 'quinze', 16 => 'seize', 17 => 'dix-sept',
        18 => 'dix-huit', 19 => 'dix-neuf'
    ];

    private static $dizaines = [
        20 => 'vingt', 30 => 'trente', 40 => 'quarante', 50 => 'cinquante',
        60 => 'soixante', 70 => 'soixante-dix', 80 => 'quatre-vingt', 90 => 'quatre-vingt-dix'
    ];

    public static function convertir(float $montant, string $devise = 'Francs Guinéens'): string
    {
        if ($montant < 0) {
            return 'moins ' . self::convertir(abs($montant), $devise);
        }
        
        $entier = (int) floor($montant);
        $decimal = (int) round(($montant - $entier) * 100);
        
        $resultat = self::convertirEntier($entier);
        
        if ($devise !== '') {
            $resultat .= ' ' . $devise;
        }

        if ($decimal > 0) {
            $resultat .= ' et ' . self::convertirEntier($decimal) . ' centimes'; // A ajuster selon devise (FG n'a pas de centimes en général)
        }

        return mb_strtoupper($resultat, 'UTF-8');
    }

    private static function convertirEntier(int $n): string
    {
        if ($n < 20) {
            return self::$unites[$n];
        }
        
        if ($n < 100) {
            $d = (int) floor($n / 10) * 10;
            $u = $n % 10;
            
            if ($d == 70 || $d == 90) {
                $d -= 10;
                $u += 10;
            }
            
            $res = self::$dizaines[$d];
            if ($u > 0) {
                $liaison = ($u == 1 || $u == 11) ? ' et ' : '-';
                if ($d == 80) $liaison = '-'; // quatre-vingt-un
                $res .= $liaison . self::$unites[$u];
            } else if ($d == 80) {
                $res .= 's'; // quatre-vingts
            }
            return $res;
        }
        
        if ($n < 1000) {
            $c = (int) floor($n / 100);
            $r = $n % 100;
            $res = ($c == 1) ? 'cent' : self::$unites[$c] . ' cent';
            if ($r == 0 && $c > 1) $res .= 's';
            if ($r > 0) $res .= ' ' . self::convertirEntier($r);
            return $res;
        }
        
        if ($n < 1000000) {
            $m = (int) floor($n / 1000);
            $r = $n % 1000;
            // « cinq cent mille », jamais « cinq cents mille » : `cent` et `quatre-vingt` ne
            // prennent le pluriel que **en fin de nombre**, et `mille` est invariable — il ne
            // compte donc pas comme le nom qui le sauverait (« deux cents millions », lui,
            // garde son « s »). Le `s` ne peut se trouver qu'en fin du rendu de $m.
            // Mesuré le 2026-11-30 sur la base : six valeurs nominales de parts en base le
            // déclenchaient, dont « UN MILLION CINQ CENTS MILLE » à l'article 7 des statuts.
            $res = ($m == 1) ? 'mille' : self::sansPluriel(self::convertirEntier($m)) . ' mille';
            if ($r > 0) $res .= ' ' . self::convertirEntier($r);
            return $res;
        }
        
        if ($n < 1000000000) {
            $m = (int) floor($n / 1000000);
            $r = $n % 1000000;
            $res = self::convertirEntier($m) . ' million';
            if ($m > 1) $res .= 's';
            if ($r > 0) $res .= ' ' . self::convertirEntier($r);
            return $res;
        }

        if ($n < 1000000000000) {
            $m = (int) floor($n / 1000000000);
            $r = $n % 1000000000;
            $res = self::convertirEntier($m) . ' milliard';
            if ($m > 1) $res .= 's';
            if ($r > 0) $res .= ' ' . self::convertirEntier($r);
            return $res;
        }
        
        return (string) $n; // Fallback pour très grands nombres
    }

    /**
     * Retire le pluriel de `cent` / `quatre-vingt` **en fin de nombre**, pour les positions où la
     * grammaire l'interdit : devant `mille` (invariable) et dans un millésime.
     */
    private static function sansPluriel(string $lettres): string
    {
        // Insensible à la casse : `convertirEntier()` l'appelle sur du texte en minuscules,
        // `millesime()` sur la sortie de `convertir()`, qui est déjà en capitales.
        return preg_replace('/(vingt|cent)s$/ui', '$1', $lettres);
    }

    /**
     * Un **millésime** en lettres capitales — « MILLE NEUF CENT QUATRE-VINGT », jamais
     * « …QUATRE-VINGTS ».
     *
     * Une année est invariable : `cent` et `quatre-vingt` y perdent leur `s`, à la différence du
     * même nombre employé comme quantité (« quatre-vingts parts »). La règle vivait à **un seul**
     * des six endroits qui écrivent une année en lettres (`VariantesRedaction::dateRedigee`) :
     * une naissance en 1980 sortait « mille neuf cent quatre-vingt » dans la comparution des
     * statuts et « MILLE NEUF CENT QUATRE-VINGTS » dans la variante `_lettres` du même acte.
     * Déclarée ici, elle vaut pour les six.
     */
    public static function millesime(int|string|float $annee): string
    {
        return self::sansPluriel(self::convertir((float) $annee, ''));
    }

    /**
     * Jour + mois en lettres majuscules, **sans l'année** — « VINGT-QUATRE SEPTEMBRE ».
     *
     * Forme attendue par la formule notariale « L'AN ${annee_lettres} ; LE … », où l'année est
     * déjà posée sur sa propre ligne et ne doit pas être répétée.
     *
     * Le 1er du mois se dit **PREMIER**, jamais « UN » : convention notariale.
     *
     * Vivait en privé dans ActesGeneratorService. Remontée ici le 2026-09-24 parce que
     * MentionComparutionService en a besoin pour viser une procuration « en date du … », et
     * qu'une seconde implémentation aurait fini par diverger sur le cas du premier du mois.
     */
    public static function dateJourMois(\DateTimeInterface $date): string
    {
        $mois = [
            1 => 'JANVIER',   2 => 'FÉVRIER',  3 => 'MARS',      4 => 'AVRIL',
            5 => 'MAI',       6 => 'JUIN',      7 => 'JUILLET',   8 => 'AOÛT',
            9 => 'SEPTEMBRE', 10 => 'OCTOBRE', 11 => 'NOVEMBRE', 12 => 'DÉCEMBRE',
        ];

        $jour = (int) $date->format('j');

        return ($jour === 1 ? 'PREMIER' : self::convertir((float) $jour, ''))
            . ' ' . $mois[(int) $date->format('n')];
    }

    /** Date complète en lettres — « VINGT-QUATRE SEPTEMBRE DEUX MILLE VINGT-SIX ». */
    public static function dateComplete(\DateTimeInterface $date): string
    {
        return self::dateJourMois($date) . ' ' . self::millesime($date->format('Y'));
    }
}
