<?php

namespace App\Support;

/**
 * Les dates du questionnaire, ramenées à la forme que les actes attendent : JJ/MM/AAAA.
 *
 * Le contrat est en tête de `resources/js/lib/dates.js` : `donnees` porte du français. Mais des
 * dossiers portent une date ISO, et le moteur ne la reconnaissait pas : l'acte sortait un blanc à la
 * place de la date en lettres. On accepte donc les deux **à la lecture**, sans réécrire le questionnaire.
 *
 * Seul `AAAA-MM-JJ` exact et existant au calendrier est converti. Un horodatage (`…T00:00:00Z`) n'est
 * pas une date saisie : il vient de la copie d'une fiche, que les actes n'écrivent pas.
 */
final class DatesDonnees
{
    public static function francaise(string $valeur): string
    {
        if (! preg_match('#^(\d{4})-(\d{2})-(\d{2})$#', trim($valeur), $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $valeur;
        }

        return "{$m[3]}/{$m[2]}/{$m[1]}";
    }

    /**
     * @param  array<string, mixed>  $donnees
     * @return array<string, mixed>
     */
    public static function normaliser(array $donnees): array
    {
        return array_map(fn (mixed $v) => match (true) {
            is_string($v) => self::francaise($v),
            is_array($v)  => self::normaliser($v),
            default       => $v,
        }, $donnees);
    }
}
