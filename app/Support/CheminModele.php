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

    /**
     * Un modèle sans fichier Word ne s'active pas (2026-12-30) : les quatre modèles SAU 116 à 119,
     * activés ainsi, avaient mis quatre documents vierges au dossier.
     */
    public static function exigerPourActiver(bool $active, bool $fichierJoint, ?string $chemin): void
    {
        if ($active && ! $fichierJoint && ! self::existe($chemin)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'est_actif' => ["Ce modèle n'a pas de fichier Word : téléversez-le avant de l'activer."],
            ]);
        }
    }
}
