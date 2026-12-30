<?php

namespace App\Support;

/**
 * Le vocabulaire d'une société selon sa forme : une SA a des actions et des actionnaires, une SARL des
 * parts et des associés (2026-12-30).
 *
 * Miroir de `resources/js/lib/vocabulaireSociete.js`, où se trouve l'explication ;
 * `ModificationSaSauSuccursaleTest` compare les listes.
 */
final class VocabulaireSociete
{
    public const FORMES_PAR_ACTIONS = ['SA', 'SAU', 'SAS', 'SASU'];
    public const FORMES_A_ACTIONNAIRES = ['SA', 'SAU'];

    public const ACTIONS = [
        ['de parts sociales', 'd’actions'],
        ['parts sociales', 'actions'],
        ['de parts', 'd’actions'],
        ['Parts', 'Actions'],
        ['parts', 'actions'],
        ['part', 'action'],
    ];

    public const PV_ASSEMBLEE = "/Procès-verbal (?:de l'|d')assemblée(?: générale(?: (?:extraordinaire|ordinaire))?)?/u";

    public const ACTIONNAIRES = [
        ['associés', 'actionnaires'],
        ['associé', 'actionnaire'],
        ['Associés', 'Actionnaires'],
        ['Associé', 'Actionnaire'],
    ];

    public static function selonForme(string $texte, ?string $forme): string
    {
        $regles = [
            ...(in_array($forme, self::FORMES_PAR_ACTIONS, true) ? self::ACTIONS : []),
            ...(in_array($forme, self::FORMES_A_ACTIONNAIRES, true) ? self::ACTIONNAIRES : []),
        ];

        foreach ($regles as [$de, $vers]) {
            $texte = preg_replace('/(?<!\p{L})' . preg_quote($de, '/') . '(?!\p{L})/u', str_replace('’', "'", $vers), $texte);
        }

        return self::nomActe($texte, $forme);
    }

    /** Une SAU n'a pas d'assemblée : son actionnaire unique décide. Les autres noms d'actes ne bougent pas. */
    public static function nomActe(string $nom, ?string $forme): string
    {
        return $forme === 'SAU' ? preg_replace(self::PV_ASSEMBLEE, "Décision de l'actionnaire unique", $nom) : $nom;
    }
}
