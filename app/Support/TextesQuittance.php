<?php

namespace App\Support;

use App\Enums\MoyenPaiement;
use App\Models\Setting;

/**
 * Comment une quittance dit le paiement, moyen par moyen. Les textes sont ceux de l'étude, saisis dans
 * Paramètres > Ventes : l'application n'en propose aucun (2026-12-30).
 */
final class TextesQuittance
{
    /** Ce que l'étude écrit entre crochets ⇒ la balise du versement. */
    private const REPERES = ['numero' => 'cheque_numero', 'banque' => 'banque', 'beneficiaire' => 'beneficiaire'];

    /** @return array<string, string> clé du réglage ⇒ texte, vide tant que l'étude ne l'a pas donné */
    public static function reglages(): array
    {
        return collect(MoyenPaiement::cases())
            ->mapWithKeys(fn (MoyenPaiement $m) => [self::cle($m->value) => (string) Setting::get(self::cle($m->value), '')])->all();
    }

    /** Le texte prêt à poser dans le modèle, balises comprises ; `null` s'il n'y en a pas. */
    public static function pour(string $moyen): ?string
    {
        $texte = rtrim(trim((string) Setting::get(self::cle($moyen), '')), ' .');

        return $texte === '' ? null : preg_replace_callback(
            '/\[(num[ée]ro|banque|b[ée]n[ée]ficiaire)\]/iu',
            fn (array $m) => '${versement.' . self::REPERES[strtr(mb_strtolower($m[1]), ['é' => 'e'])] . '}',
            $texte,
        );
    }

    private static function cle(string $moyen): string
    {
        return "vente_quittance_{$moyen}";
    }
}
