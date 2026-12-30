<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Où se trouve le fichier Word d'un modèle, et s'il est bien là.
 *
 * `chemin_fichier` est enregistré avec ou sans le préfixe « modeles/ ». La règle était recopiée dans le
 * générateur, l'écran des modèles et le contrôle des actes requis.
 */
final class CheminModele
{
    public static function relatif(?string $chemin): string
    {
        return str_starts_with((string) $chemin, 'modeles/') ? (string) $chemin : 'modeles/' . $chemin;
    }

    public static function existe(?string $chemin): bool
    {
        return filled($chemin) && Storage::disk('local')->exists(self::relatif($chemin));
    }
}
