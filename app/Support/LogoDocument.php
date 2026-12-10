<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Le logo de l'étude, prêt à être embarqué dans un PDF.
 *
 * ## ⚠️ Pourquoi cette classe existe : huit secondes par document
 *
 * Le logo téléversé par l'étude fait **2520 × 1976 px** et s'affiche à 66 px de haut — trente fois
 * trop grand. dompdf ne s'en plaint pas : il décompose le canal alpha **pixel par pixel, en PHP**.
 * Cinq millions de pixels plus tard, la note de frais met neuf secondes à sortir, dont **8,3 pour
 * la seule image** (mesuré le 2026-12-10 : 8,99 s avec le logo, 0,66 s sans). L'étude voyait un
 * téléchargement interminable et croyait l'application en panne.
 *
 * On embarque donc une copie **réduite et sans transparence**, fabriquée une fois puis gardée. Sans
 * alpha, dompdf prend le chemin rapide ; réduite, il y a trente fois moins à parcourir.
 *
 * ## Ce qui est délibéré
 *
 * - **Aplatie sur blanc** et non détourée : le papier est blanc, et c'est la transparence seule qui
 *   déclenche le chemin lent. PNG et non JPEG — un logo a des bords nets, que JPEG salit.
 * - **Jamais bloquant** : si GD manque, si l'image est illisible, on rend l'original. Un document
 *   lent vaut mieux qu'un document sans en-tête.
 * - Le cache est indexé sur la **date et la taille** du fichier source : remplacer le logo dans les
 *   paramètres produit naturellement une nouvelle vignette, sans rien à purger.
 */
final class LogoDocument
{
    /**
     * Hauteur de la copie embarquée, en pixels.
     *
     * Le logo s'affiche à 66 px dans les gabarits. 200 px tient l'impression à 300 dpi
     * (66 px ≈ 0,69 pouce ≈ 207 px) sans embarquer davantage.
     */
    private const HAUTEUR = 200;

    /**
     * Chemin absolu du logo à passer à `<img src>`, ou `null` s'il n'y en a pas d'exploitable.
     *
     * dompdf ne rastérise pas un SVG : on l'écarte plutôt que de produire un bloc vide.
     */
    public static function pourPdf(): ?string
    {
        $relatif = Setting::get('logo_path');

        if (! $relatif) {
            return null;
        }

        $source = storage_path('app/public/' . $relatif);

        if (! is_file($source) || str_ends_with(strtolower($source), '.svg')) {
            return null;
        }

        return self::vignette($source) ?? $source;
    }

    /** La copie réduite, fabriquée au besoin. `null` si elle n'a pas pu l'être. */
    private static function vignette(string $source): ?string
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $dimensions = @getimagesize($source);

        if ($dimensions === false) {
            return null;
        }

        [$largeur, $hauteur] = $dimensions;

        if ($hauteur <= 0 || $largeur <= 0) {
            return null;
        }

        $dossier = storage_path('app/logos-pdf');
        $cle     = substr(sha1($source . '|' . filemtime($source) . '|' . filesize($source)), 0, 16);
        $cible   = $dossier . DIRECTORY_SEPARATOR . $cle . '.png';

        if (is_file($cible)) {
            return $cible;
        }

        if (! is_dir($dossier) && ! @mkdir($dossier, 0775, true) && ! is_dir($dossier)) {
            return null;
        }

        $origine = @imagecreatefromstring((string) @file_get_contents($source));

        if ($origine === false) {
            return null;
        }

        // Une image déjà petite ET sans transparence ne gagne rien à être recopiée.
        $echelle  = min(1.0, self::HAUTEUR / $hauteur);
        $nouvelleH = max(1, (int) round($hauteur * $echelle));
        $nouvelleL = max(1, (int) round($largeur * $echelle));

        $reduite = imagecreatetruecolor($nouvelleL, $nouvelleH);

        if ($reduite === false) {
            imagedestroy($origine);

            return null;
        }

        // Le fond blanc **est** l'aplatissement : sans lui, le canal alpha survit à la copie et
        // dompdf reprend son chemin lent, réduction ou pas.
        $blanc = imagecolorallocate($reduite, 255, 255, 255);
        imagefilledrectangle($reduite, 0, 0, $nouvelleL, $nouvelleH, $blanc);
        imagecopyresampled($reduite, $origine, 0, 0, 0, 0, $nouvelleL, $nouvelleH, $largeur, $hauteur);

        $ecrit = @imagepng($reduite, $cible, 6);

        imagedestroy($reduite);
        imagedestroy($origine);

        return $ecrit && is_file($cible) ? $cible : null;
    }
}
