<?php

namespace App\Support;

/**
 * Les champs qu'un acte produit laisse vides, tels que « Actes & documents » les montre à côté de lui
 * (demande de l'utilisateur, 2026-12-24 : une DNSV en pointillés, sans rien pour dire ce qui manquait).
 *
 * L'historique du dossier les disait déjà, mais pas tous : une case du questionnaire vidée est une
 * **chaîne vide**, donc une valeur pour le moteur. L'acte portait un blanc que rien ne signalait.
 *
 * Retenus sur la **version** du document et non recalculés à l'affichage : c'est ce fichier-là qui a
 * des trous. Une version corrigée dans Word n'en porte plus la liste.
 */
final class ChampsVides
{
    /** Vides par nature : arrivent plus tard, se comptent seuls, ou n'existent pas pour tout le monde. */
    private const NORMAUX = '#^/|^(acte|retour|dossier|office)\.|(^|\.)(sigle\w*|comparution|repr_\w+|mention_liquidation)$#';

    private const NORMAUX_VENTE = '#^/|^(acte|dossier|office)\.|(^|\.)sigle\w*$#';

    /**
     * @param  array<int, string>  $residuelles  balises que rien n'a remplies, ou de pointillés composés
     * @param  array<int, string>  $blanches     balises remplies d'un blanc
     * @param  array<string, mixed>  $donnees    le questionnaire : une balise blanche n'est un manque que
     *                                           si le champ s'y saisit ; sinon c'est un accord masculin
     *                                           ou une mention sans objet, vides à dessein
     * @param  bool  $vente  les modèles de vente se choisissent selon la nature des parties : une balise
     *                       de représentant n'y figure que s'il en faut un, et son vide est un manque
     * @return array<int, string>
     */
    public static function retenir(array $residuelles, array $blanches = [], array $donnees = [], bool $vente = false): array
    {
        $saisis = [];
        foreach ($donnees as $cle => $valeur) {
            $saisis[self::champ((string) $cle)] = true;
            foreach (is_array($valeur) && array_is_list($valeur) ? $valeur : [] as $ligne) {
                foreach (is_array($ligne) ? array_keys($ligne) : [] as $sousCle) {
                    $saisis[(string) $sousCle] = true;
                }
            }
        }

        return array_values(array_unique(array_filter(
            [...$residuelles, ...array_filter($blanches, fn (string $b) => isset($saisis[self::champ($b)]))],
            fn (string $b) => ! preg_match($vente ? self::NORMAUX_VENTE : self::NORMAUX, preg_replace('/(#\d+)+$/', '', $b)),
        )));
    }

    private static function champ(string $balise): string
    {
        $sansRang = preg_replace('/(#\d+)+$/', '', $balise);

        return str_contains($sansRang, '.') ? substr($sansRang, strrpos($sansRang, '.') + 1) : $sansRang;
    }
}
