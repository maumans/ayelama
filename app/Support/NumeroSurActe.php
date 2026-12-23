<?php

namespace App\Support;

use ZipArchive;

/**
 * Pose (ou retire) le numéro de l'étude en haut à gauche de la première page d'un `.docx`.
 *
 * On écrit dans le **fichier de l'acte**, et non dans son modèle : à l'étape des Formalités, l'acte a
 * pu être corrigé à la main, et le régénérer depuis le modèle effacerait ces corrections (R10).
 *
 * Le numéro est un **cadre** Word (`w:framePr`), placé par rapport à la page : il est hors du flux du
 * texte et ne décale rien. Pourquoi pas l'en-tête : la moitié des gabarits n'en ont pas, et leur en
 * ajouter un pousserait le corps — le RCCM a 1 cm de marge haute, son en-tête commencerait à 1,25 cm.
 *
 * Un signet nomme le paragraphe : il se retrouve après un passage par Word, si bien qu'un acte
 * téléchargé, corrigé puis redéposé ne porte pas deux numéros.
 */
class NumeroSurActe
{
    private const SIGNET = 'ayelema_numero_etude';

    /** Vingtièmes de point : 1 cm du bord gauche, 5 mm du bord haut — au-dessus de toute marge. */
    private const X = 567;
    private const Y = 284;

    /**
     * Fait porter au fichier exactement ce numéro — ou aucun si `$numero` est nul.
     *
     * Le cas nul sert aux statuts mis à jour, tirés du fichier des statuts d'un autre dossier : sans
     * retrait, ils sortiraient sous le numéro d'un autre acte.
     *
     * @return bool le fichier porte ce numéro. Faux si ce n'est pas un `.docx` exploitable : il est
     *              alors laissé intact.
     */
    public static function accorder(string $chemin, ?string $numero): bool
    {
        if (strtolower(pathinfo($chemin, PATHINFO_EXTENSION)) !== 'docx' || ! is_file($chemin)) {
            return false;
        }

        $zip = new ZipArchive();
        if ($zip->open($chemin) !== true) {
            return false;
        }

        $xml = $zip->getFromName('word/document.xml');
        $nouveau = $xml === false ? null : self::reecrire($xml, $numero);

        if ($nouveau === null) {
            $zip->close();

            return false;
        }
        if ($nouveau !== $xml) {
            $zip->addFromString('word/document.xml', $nouveau);
        }

        return $zip->close() && $numero !== null;
    }

    /** Le XML portant ce numéro, ou null si le corps du document est introuvable. */
    private static function reecrire(string $xml, ?string $numero): ?string
    {
        $xml = self::sansNumero($xml);

        if ($numero === null) {
            return $xml;
        }
        if (! preg_match('/<w:body(?:\s[^>]*)?>/', $xml, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        return substr_replace($xml, self::paragraphe($numero), $m[0][1] + strlen($m[0][0]), 0);
    }

    private static function sansNumero(string $xml): string
    {
        while (($signet = strpos($xml, 'w:name="' . self::SIGNET . '"')) !== false) {
            $avant = substr($xml, 0, $signet);
            $debut = max((int) strrpos($avant, '<w:p>'), (int) strrpos($avant, '<w:p '));
            $fin   = strpos($xml, '</w:p>', $signet);
            $bloc  = $debut > 0 && $fin !== false ? substr($xml, $debut, $fin + 6 - $debut) : '';

            // Un signet qui a glissé hors de son cadre marque désormais du texte de l'acte : on ôte
            // le nom, jamais le texte.
            $xml = str_contains($bloc, '<w:framePr')
                ? substr_replace($xml, '', $debut, strlen($bloc))
                : substr_replace($xml, 'w:name="ancien_numero_etude"', $signet, strlen('w:name="' . self::SIGNET . '"'));
        }

        return $xml;
    }

    private static function paragraphe(string $numero): string
    {
        return '<w:p><w:pPr>'
            . '<w:framePr w:w="4536" w:h="200" w:hRule="exact" w:wrap="around" w:vAnchor="page" w:hAnchor="page" w:x="' . self::X . '" w:y="' . self::Y . '"/>'
            . '<w:widowControl w:val="0"/><w:spacing w:before="0" w:after="0" w:line="200" w:lineRule="exact"/>'
            . '<w:ind w:left="0" w:right="0" w:firstLine="0"/><w:jc w:val="left"/></w:pPr>'
            . '<w:bookmarkStart w:id="990197" w:name="' . self::SIGNET . '"/>'
            . '<w:r><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:cs="Arial"/><w:b/><w:color w:val="000000"/><w:sz w:val="16"/><w:szCs w:val="16"/></w:rPr>'
            . '<w:t>' . htmlspecialchars($numero, ENT_XML1) . '</w:t></w:r>'
            . '<w:bookmarkEnd w:id="990197"/></w:p>';
    }
}
