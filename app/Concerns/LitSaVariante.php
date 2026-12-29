<?php

namespace App\Concerns;

/** Lecture ordinaire d'une variante : la première des clés du questionnaire qui est renseignée. */
trait LitSaVariante
{
    /** @return array<int, static> */
    public static function depuisQuestionnaire(array $donnees): array
    {
        foreach (static::clesQuestionnaire() as $cle) {
            if (filled($donnees[$cle] ?? null)) {
                return static::depuisDonnees($donnees[$cle]);
            }
        }

        return [];
    }
}
