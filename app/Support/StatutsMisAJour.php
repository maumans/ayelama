<?php

namespace App\Support;

use App\Enums\TypeModificationStatutaire;
use App\Models\Dossier;
use DOMDocument;
use DOMXPath;
use ZipArchive;

/**
 * Ce qu'une modification change dans les statuts d'une société (2026-12-30).
 *
 * Les « statuts mis à jour » se produisaient depuis les statuts en vigueur, **sans** les nouvelles
 * valeurs : SOC-2026-0021 à 0023 ont reçu une copie des statuts déposés, et seule une ligne d'historique
 * le disait. Deux réponses, selon ce que l'application sait écrire :
 *
 *   - le siège, la dénomination, le sigle et l'objet sont des balises des statuts de constitution : on
 *     les reproduit avec les nouvelles valeurs ({@see valeurs()}) ;
 *   - le capital, une cession, la forme, un dirigeant nommé aux statuts réécrivent des articles entiers,
 *     et des statuts déposés ou retouchés n'ont plus de balise. Aucun texte n'est inventé : les articles
 *     sont **énumérés**, et la certification attend que l'étude les ait repris.
 *
 * Le partage ne se suppose pas : {@see aReprendre()} relit le fichier produit et cherche la nouvelle
 * valeur **dans l'article** concerné.
 */
final class StatutsMisAJour
{
    /**
     * Les réponses de la constitution, telles que la modification les laisse.
     *
     * @param  array<int, TypeModificationStatutaire> $types
     * @param  array<string, mixed>                   $donnees le questionnaire de la modification
     * @return array<string, mixed>
     */
    public static function valeurs(array $types, array $donnees): array
    {
        $valeurs = [];
        $lire    = fn (string $cle) => is_string($donnees[$cle] ?? null) && trim($donnees[$cle]) !== '' ? trim($donnees[$cle]) : null;

        foreach ($types as $type) {
            $valeurs = [...$valeurs, ...match ($type) {
                TypeModificationStatutaire::DenominationSociale => array_filter([
                    'soc.denomination' => $lire('modif.denomination_nouvelle'),
                    'soc.sigle'        => $lire('modif.sigle_nouveau'),
                ]),
                TypeModificationStatutaire::ObjetSocial => array_filter([
                    'soc.objet_social' => $lire('modif.objet_nouveau'),
                ]),
                // L'ancienne adresse part entière : un complément ou un siège chez le notaire restés
                // là s'ajouteraient à la nouvelle.
                TypeModificationStatutaire::SiegeSocial => $lire('modif.siege_nouveau_commune') === null ? [] : [
                    'soc.siege_quartier'    => $lire('modif.siege_nouveau_quartier'),
                    'soc.siege_commune'     => $lire('modif.siege_nouveau_commune'),
                    'soc.siege_ville'       => $lire('modif.siege_nouveau_ville'),
                    'soc.siege_chez_office' => false,
                    'soc.siege_complement'  => null,
                    'soc.siege_bp'          => null,
                ],
                default => [],
            }];
        }

        return $valeurs;
    }

    /**
     * Les articles que l'étude doit reprendre à la main dans ce fichier.
     *
     * @param  array<int, Dossier> $modifications de la plus ancienne à celle du dossier en cours
     * @return array<int, array{article: string, modification: string, valeur: ?string}>
     */
    public static function aReprendre(array $modifications, string $docx): array
    {
        $articles = self::articles($docx);
        $attendues = [];
        foreach ($modifications as $dossier) {
            $attendues = [...$attendues, ...self::valeurs(self::types($dossier), $dossier->questionnaire?->donnees ?? [])];
        }

        $liste = [];
        foreach ($modifications as $dossier) {
            $donnees = $dossier->questionnaire?->donnees ?? [];

            foreach (self::types($dossier) as $type) {
                foreach ($type->articlesTouches() as ['article' => $nom, 'motif' => $motif]) {
                    $trouves = array_values(array_filter(
                        $articles,
                        fn (array $a) => preg_match('/' . $motif . '/u', self::capitales($a['titre'])) === 1,
                    ));

                    if (self::estAJour($type, $attendues, $trouves)) {
                        continue;
                    }

                    $liste[] = [
                        'article'      => $trouves === [] ? $nom : $trouves[0]['titre'],
                        'modification' => $type->label(),
                        'valeur'       => self::nouvelleValeur($type, $donnees),
                    ];
                }
            }
        }

        return array_values(array_unique($liste, SORT_REGULAR));
    }

    /** @return array<int, TypeModificationStatutaire> */
    public static function types(Dossier $dossier): array
    {
        return array_values(array_filter(
            VariantesTypeActe::duDossier($dossier),
            fn ($v) => $v instanceof TypeModificationStatutaire,
        ));
    }

    /**
     * L'article porte-t-il déjà la nouvelle valeur ? Un article introuvable n'est jamais réputé à jour :
     * dans le doute, on demande de vérifier.
     *
     * @param array<int, array{titre: string, texte: string}> $articles
     */
    private static function estAJour(TypeModificationStatutaire $type, array $attendues, array $articles): bool
    {
        $cles = match ($type) {
            TypeModificationStatutaire::DenominationSociale => ['soc.denomination', 'soc.sigle'],
            TypeModificationStatutaire::ObjetSocial         => ['soc.objet_social'],
            TypeModificationStatutaire::SiegeSocial         => ['soc.siege_quartier', 'soc.siege_commune'],
            default                                         => [],
        };

        $fragments = [];
        foreach ($cles as $cle) {
            foreach (preg_split('/\R/u', (string) ($attendues[$cle] ?? '')) as $ligne) {
                // Le générateur ôte tiret et ponctuation finale d'une activité.
                $ligne = self::capitales(trim($ligne, " \t-–•;.,"));
                if ($ligne !== '') {
                    $fragments[] = $ligne;
                }
            }
        }

        if ($fragments === [] || $articles === []) {
            return false;
        }

        foreach ($articles as $article) {
            $texte = self::capitales($article['texte']);
            if (array_filter($fragments, fn (string $f) => ! str_contains($texte, $f)) === []) {
                return true;
            }
        }

        return false;
    }

    /** Ce qu'il faut écrire, quand la modification le dit en peu de mots. */
    private static function nouvelleValeur(TypeModificationStatutaire $type, array $donnees): ?string
    {
        $montant = fn (string $cle) => is_numeric($donnees[$cle] ?? null)
            ? FormatNombre::milliers($donnees[$cle]) . ' GNF'
            : null;

        $valeur = match ($type) {
            TypeModificationStatutaire::DenominationSociale => implode(' — ', array_filter([$donnees['modif.denomination_nouvelle'] ?? null, $donnees['modif.sigle_nouveau'] ?? null])),
            TypeModificationStatutaire::FormeJuridique      => $donnees['modif.forme_nouvelle'] ?? null,
            TypeModificationStatutaire::SiegeSocial         => implode(', ', array_filter([
                $donnees['modif.siege_nouveau_quartier'] ?? null, $donnees['modif.siege_nouveau_commune'] ?? null, $donnees['modif.siege_nouveau_ville'] ?? null,
            ])),
            TypeModificationStatutaire::ObjetSocial         => $donnees['modif.objet_nouveau'] ?? null,
            TypeModificationStatutaire::CapitalAugmentation => $montant('modif.augmentation_capital_apres'),
            TypeModificationStatutaire::CapitalDiminution   => $montant('modif.diminution_capital_apres'),
            TypeModificationStatutaire::GerantStatutaire,
            TypeModificationStatutaire::AdministrateurGeneral => $donnees['gerant_entrant.prenom_nom'] ?? null,
            default                                         => null,
        };

        return is_string($valeur) && trim($valeur) !== '' ? trim($valeur) : null;
    }

    /**
     * Les articles d'un fichier Word : leur titre, et le texte jusqu'au suivant.
     *
     * @return array<int, array{titre: string, texte: string}>
     */
    public static function articles(string $docx): array
    {
        $articles = [];

        foreach (self::paragraphes($docx) as $texte) {
            if (preg_match('/^ARTICLE\s+(\d+|PREMIER|[IVXL]+)\b/iu', $texte) && mb_strlen($texte) < 160) {
                $articles[] = ['titre' => $texte, 'texte' => ''];
            } elseif ($articles !== [] && $texte !== '') {
                $articles[array_key_last($articles)]['texte'] .= $texte . "\n";
            }
        }

        return $articles;
    }

    /** @return array<int, string> */
    private static function paragraphes(string $docx): array
    {
        $zip = new ZipArchive();
        if (! is_file($docx) || $zip->open($docx) !== true) {
            return [];
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $dom = new DOMDocument();
        if ($xml === false || ! @$dom->loadXML($xml)) {
            return [];
        }

        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $textes = [];
        foreach ($xp->query('//w:p') as $p) {
            $t = '';
            foreach ($xp->query('.//w:t|.//w:tab|.//w:br', $p) as $n) {
                $t .= $n->localName === 't' ? $n->textContent : ' ';
            }
            $textes[] = trim(preg_replace('/\s+/u', ' ', $t));
        }

        return $textes;
    }

    /** Capitales sans accents, espaces simples : les statuts écrivent « SIEGE » comme « Siège ». */
    private static function capitales(string $texte): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', Normalisation::comparable(str_replace('’', "'", $texte))), 'UTF-8');
    }
}
