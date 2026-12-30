<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PhpOffice\PhpWord\TemplateProcessor;

/**
 * Le gabarit Word d'un acte, avec ce que `TemplateProcessor` ne sait pas faire : **mettre une
 * balise en gras sans toucher au reste de sa ligne** (retour R15, 2026-11-16 — « Dénomination
 * GRAS, Siège GRAS, Sigle GRAS » dans les actes de constitution).
 *
 * Pourquoi ici et non dans les fichiers `.docx` : mesuré sur les onze gabarits actifs de
 * constitution, le gras était incohérent — la DNSV et l'attestation de capital SARL/SAS/SASU
 * l'avaient, les statuts SARLU à moitié, le RCCM et l'attestation SARLU pas du tout. Corriger les
 * fichiers un à un aurait laissé le défaut revenir à chaque nouveau gabarit, déposé ou hérité.
 *
 * Pourquoi pas `setComplexValue()` : il remplace le run par un élément PhpWord neuf, qui perd la
 * police et la taille du gabarit — la dénomination en 22 pts d'une page de garde retomberait au
 * corps par défaut. Ici, on **clone les propriétés du run** et on n'y ajoute que `<w:b/>`.
 */
class GabaritWord extends TemplateProcessor
{
    /** @var array<string, int> Balises du gabarit d'origine, avant remplissage. */
    private array $balises = [];

    /** @var array<string, true> */
    private array $blanches = [];

    /** @var array<string, true> */
    private array $pointillees = [];

    /** @var array<string, list<list<string>>> Pour chaque balise, les blocs qui entourent chacune de ses occurrences. */
    private array $blocsAutour = [];

    /** @var array<string, true> Les blocs retirés de l'acte. */
    private array $blocsRetires = [];

    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * Un texte qui porte une balise garde ses espaces de bord. Sans `xml:space="preserve"`, Word
     * supprime l'espace qui commence ou finit un `<w:t>` : une valeur « pour une durée de »
     * collait à la balise suivante (« durée decinq (05) ans », vu au rendu le 2026-12-10, quand
     * `mandat_texte` a été scindé en `mandat_debut` + `mandat_duree`). Une balise seule dans son
     * run n'a pas d'espace à elle ; c'est sa valeur qui en apporte.
     */
    public function __construct($documentTemplate)
    {
        parent::__construct($documentTemplate);

        $preserver = fn (string $xml) => preg_replace('/<w:t>(?=[^<]*\$\{)/', '<w:t xml:space="preserve">', $xml) ?? $xml;
        $this->tempDocumentMainPart = $preserver($this->tempDocumentMainPart);
        foreach ($this->tempDocumentHeaders as $i => $xml) {
            $this->tempDocumentHeaders[$i] = $preserver($xml);
        }
        foreach ($this->tempDocumentFooters as $i => $xml) {
            $this->tempDocumentFooters[$i] = $preserver($xml);
        }

        $this->retirerDonneesCachees();
        $this->balises = array_flip($this->getVariables());
        $this->releverBlocs();
    }

    /**
     * Retient les balises du gabarit remplies d'un **blanc** ou de pointillés composés
     * ({@see RedactionSau::personne()}) : pour le moteur elles sont remplies, pour l'étude non.
     */
    public function setValue($search, $replace, $limit = self::MAXIMUM_REPLACEMENTS_DEFAULT): void
    {
        if (is_string($search) && is_scalar($replace) && isset($this->balises[preg_replace('/(#\d+)+$/', '', $search)])) {
            if (str_contains((string) $replace, RedactionSau::POINTILLES)) {
                $this->pointillees[$search] = true;
            } elseif (trim((string) $replace) === '') {
                $this->blanches[$search] = true;
            }
        }

        parent::setValue($search, $replace, $limit);
    }

    /** @return array<int, string> */
    public function balisesBlanches(): array
    {
        return $this->encorePresentes($this->blanches);
    }

    /** @return array<int, string> */
    public function balisesPointillees(): array
    {
        return $this->encorePresentes($this->pointillees);
    }

    /**
     * Sans les balises dont tous les passages ont été retirés : le bulletin d'une société réclamait le
     * domicile de l'actionnaire **personne**, dont le paragraphe n'est plus dans l'acte (2026-12-29).
     * Les balises racine sont remplies avant que les blocs ne partent : le tri ne peut se faire qu'après.
     *
     * @param  array<string, true>  $balises
     * @return array<int, string>
     */
    private function encorePresentes(array $balises): array
    {
        return array_values(array_filter(array_keys($balises), function (string $balise): bool {
            foreach ($this->blocsAutour[preg_replace('/(#\d+)+$/', '', $balise)] ?? [[]] as $autour) {
                if (array_intersect($autour, array_keys($this->blocsRetires)) === []) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function releverBlocs(): void
    {
        foreach ([$this->tempDocumentMainPart, ...$this->tempDocumentHeaders, ...$this->tempDocumentFooters] as $xml) {
            preg_match_all('/\$\{([^}]+)\}/', strip_tags($xml), $trouvees);
            $fermes  = array_flip(array_filter($trouvees[1], fn (string $b) => $b[0] === '/'));
            $ouverts = [];
            foreach ($trouvees[1] as $balise) {
                if ($balise[0] === '/') {
                    $ouverts = array_values(array_diff($ouverts, [substr($balise, 1)]));
                } elseif (isset($fermes['/' . $balise])) {
                    $ouverts[] = $balise;
                } else {
                    $this->blocsAutour[$balise][] = $ouverts;
                }
            }
        }
    }

    /**
     * Aucun acte ne doit emporter ce que son gabarit cache. Les modèles de l'étude descendent de
     * fichiers d'autres études : 31 fichiers du magasin portaient des variables de document
     * (`w:docVars`) avec noms, téléphones et e-mails de tiers, et tous leur auteur dans `docProps/`.
     * Rien ne s'en voit à l'écran (trouvé le 2026-12-23). Les fichiers ont été nettoyés
     * (`tools/nettoyer-donnees-cachees.py`) ; ceci couvre ceux que l'étude déposera ensuite.
     */
    private function retirerDonneesCachees(): void
    {
        $this->tempDocumentSettingsPart = preg_replace('#<w:docVars>.*?</w:docVars>|<w:docVars/>#s', '', $this->tempDocumentSettingsPart)
            ?? $this->tempDocumentSettingsPart;

        // La miniature d'aperçu est une image de l'acte dont le gabarit est tiré : le nom du client
        // y reste lisible (trouvé le 2026-12-24). La relation part avec elle, sinon Word répare.
        $relations = $this->zipClass->getFromName('_rels/.rels');
        if ($relations !== false && preg_match_all('#<Relationship [^>]*Target="/?(docProps/thumbnail[^"]*)"[^>]*/>#', $relations, $miniatures)) {
            $this->zipClass->addFromString('_rels/.rels', str_replace($miniatures[0], '', $relations));
            foreach ($miniatures[1] as $miniature) {
                $this->zipClass->deleteName($miniature);
            }
        }

        foreach (['docProps/core.xml', 'docProps/app.xml'] as $partie) {
            $xml = $this->zipClass->getFromName($partie);
            if ($xml === false) {
                continue;
            }
            $propre = preg_replace(
                '#(<(?:dc:(?:creator|title|subject|description)|cp:(?:lastModifiedBy|keywords|category|contentStatus)|Company|Manager|HyperlinkBase|Template)(?: [^>]*)?>)[^<]*(</)#',
                '$1$2',
                $xml,
            );
            if ($propre !== null && $propre !== $xml) {
                $this->zipClass->addFromString($partie, $propre);
            }
        }
    }

    /**
     * `cloneBlock()` de PhpWord, **sans échec silencieux**.
     *
     * Son expression régulière commence par un `.*` gourmand sur tout le document : sur les statuts
     * SA de l'étude (31 pages, 2026-12-11) elle dépassait `pcre.backtrack_limit` (1 000 000).
     * `preg_match()` rendait alors `false`, le bloc n'était pas cloné, et `effacerMacrosResiduelles()`
     * vidait ensuite ses balises : la comparution des actionnaires sortait « °) La société , , au
     * capital de GNF , … », sans une ligne au journal. La limite est relevée le temps de l'appel,
     * et une erreur PCRE restante lève une exception plutôt que de produire un acte troué.
     */
    public function cloneBlock($blockname, $clones = 1, $replace = true, $indexVariables = false, $variableReplacements = null)
    {
        $limite = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '100000000');

        try {
            $bloc = parent::cloneBlock($blockname, $clones, $replace, $indexVariables, $variableReplacements);
            if (preg_last_error() !== PREG_NO_ERROR) {
                throw new \RuntimeException("Bloc « {$blockname} » : le gabarit n'a pas pu être lu (" . preg_last_error_msg() . ').');
            }

            if ($clones === 0) {
                $this->blocsRetires[$blockname] = true;
            }

            return $bloc;
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limite);
        }
    }

    /**
     * La balise `${variable}` se trouve-t-elle **à l'intérieur** d'une ligne de tableau ?
     *
     * `cloneRow()` de PhpWord cherche le début de ligne en arrière depuis la balise, sans vérifier
     * que la ligne trouvée la contient : pour une balise de paragraphe placée après un tableau, il
     * dupliquait — ou, à zéro copie, supprimait — tout ce qui sépare la dernière ligne du tableau
     * de la balise. Garde posée le 2026-12-10, avec le retrait des blocs vides.
     */
    /**
     * Longueur du XML que couvre le bloc `${bloc}` … `${/bloc}` (sa dernière occurrence ouvrante
     * avant sa dernière fermante), ou null s'il n'a pas de marqueurs — bloc de ligne de tableau,
     * ou absent du gabarit. Sert à remplir les blocs **du plus étroit au plus large** : voir
     * `ActesGeneratorService::remplirBlocs()`.
     */
    public function etendueDuBloc(string $bloc): ?int
    {
        $fin = strrpos($this->tempDocumentMainPart, '${/' . $bloc . '}');
        if ($fin === false) {
            return null;
        }
        $debut = strrpos(substr($this->tempDocumentMainPart, 0, $fin), '${' . $bloc . '}');

        return $debut === false ? null : $fin - $debut;
    }

    /**
     * Ôte le « saut de page avant » du **premier** paragraphe du document, après le remplissage.
     *
     * Pourquoi (2026-12-21, signalé par l'étude sur le bulletin de souscription SA) : un gabarit qui
     * répète tout le document dans un bloc — un bulletin par souscripteur — fait commencer chaque
     * copie sur sa page par ce saut, posé sur le premier paragraphe du bloc. La première copie le
     * porte donc aussi. Word l'ignore en tête de document ; l'aperçu de l'application
     * (`docx-preview`) le prend à la lettre et affiche une **page blanche** avant le premier
     * bulletin. En tête de document, ce saut ne sépare rien : l'ôter ne change pas l'acte imprimé.
     */
    public function oterSautDePageInitial(): void
    {
        $xml = $this->tempDocumentMainPart;
        $corps = strpos($xml, '<w:body>');
        if ($corps === false || ! preg_match('/<w:p[ >]/', $xml, $m, PREG_OFFSET_CAPTURE, $corps)) {
            return;
        }
        $debut = $m[0][1];
        $fin = strpos($xml, '</w:p>', $debut);
        if ($fin === false) {
            return;
        }
        $paragraphe = substr($xml, $debut, $fin - $debut);
        $sans = preg_replace('#<w:pageBreakBefore(?:\s+w:val="(?:1|true|on)")?\s*/>#', '', $paragraphe, 1);
        if ($sans !== null && $sans !== $paragraphe) {
            $this->tempDocumentMainPart = substr($xml, 0, $debut) . $sans . substr($xml, $fin);
        }
    }

    public function estDansUneLigneDeTableau(string $variable): bool
    {
        $position = strpos($this->tempDocumentMainPart, '${' . $variable . '}');
        if ($position === false) {
            return false;
        }

        $avant = substr($this->tempDocumentMainPart, 0, $position);
        $ouverture = max((int) strrpos($avant, '<w:tr '), (int) strrpos($avant, '<w:tr>'));

        return $ouverture > 0 && strrpos($avant, '</w:tr>') < $ouverture;
    }

    /**
     * Met en gras chaque occurrence de ces balises, dans le corps, les en-têtes et les pieds.
     * À appeler **avant** le remplissage : on repère les balises `${…}` elles-mêmes.
     *
     * @param array<int, string> $balises noms sans `${}` (`soc.denomination`…)
     */
    public function mettreEnGras(array $balises): void
    {
        $this->tempDocumentMainPart = $this->engraisser($this->tempDocumentMainPart, $balises);

        foreach ($this->tempDocumentHeaders as $i => $xml) {
            $this->tempDocumentHeaders[$i] = $this->engraisser($xml, $balises);
        }
        foreach ($this->tempDocumentFooters as $i => $xml) {
            $this->tempDocumentFooters[$i] = $this->engraisser($xml, $balises);
        }
    }

    /**
     * Remplace `${variable}` par un texte dont certains morceaux sont en **exposant** — « 3ème »
     * de l'adresse de l'office, que l'étude écrit « ème » surélevé dans les douze actes finaux où
     * il figure (mesuré le 2026-12-10, `tools/fidelite/`). `setValue()` rendait un texte brut.
     *
     * Même principe que la mise en gras : chaque morceau est un **clone du run** de la balise
     * (police, taille, gras du gabarit conservés), l'exposant n'y ajoute que `<w:vertAlign>`.
     * Une occurrence logée dans un run composite (texte + tabulation…) reçoit le texte sans
     * exposant, par `setValue()` — le texte reste juste, seule la forme manque.
     *
     * @param array<int, array{0: string, 1: bool}> $morceaux [texte, en exposant ?]
     */
    public function remplacerAvecExposants(string $variable, array $morceaux): void
    {
        $this->tempDocumentMainPart = $this->exposer($this->tempDocumentMainPart, $variable, $morceaux);
        foreach ($this->tempDocumentHeaders as $i => $xml) {
            $this->tempDocumentHeaders[$i] = $this->exposer($xml, $variable, $morceaux);
        }
        foreach ($this->tempDocumentFooters as $i => $xml) {
            $this->tempDocumentFooters[$i] = $this->exposer($xml, $variable, $morceaux);
        }

        $this->setValue($variable, htmlspecialchars(implode('', array_column($morceaux, 0)), ENT_XML1 | ENT_COMPAT, 'UTF-8'));
    }

    private function exposer(string $xml, string $variable, array $morceaux): string
    {
        $balise = '${' . $variable . '}';
        if (! str_contains($xml, $balise)) {
            return $xml;
        }

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = true;
        if (! @$dom->loadXML($xml)) {
            return $xml; // XML inattendu : setValue() posera le texte, sans exposant.
        }
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', self::W);

        foreach (iterator_to_array($xp->query('//w:r[w:t]')) as $run) {
            /** @var DOMElement $run */
            $textes = $xp->query('w:t', $run);
            $simple = $textes->length === 1 && $xp->query('*[not(self::w:rPr) and not(self::w:t)]', $run)->length === 0;
            $contenu = $textes->item(0)->textContent;
            if (! $simple || ! str_contains($contenu, $balise)) {
                continue;
            }

            $pieces = [];
            foreach (explode($balise, $contenu) as $k => $avant) {
                if ($k > 0) {
                    array_push($pieces, ...$morceaux);
                }
                if ($avant !== '') {
                    $pieces[] = [$avant, false];
                }
            }
            foreach ($pieces as [$texte, $exposant]) {
                $nouveau = $run->cloneNode(true);
                $t = $xp->query('w:t', $nouveau)->item(0);
                $t->textContent = $texte;
                $t->setAttribute('xml:space', 'preserve');
                if ($exposant) {
                    $this->mettreEnExposant($dom, $nouveau);
                }
                $run->parentNode->insertBefore($nouveau, $run);
            }
            $run->parentNode->removeChild($run);
        }

        return $this->avecEntete($xml, $dom);
    }

    // ── Retouches d'un modèle avant remplissage (ventes, 2026-12-29) ─────────
    //
    // Elles ôtent, recopient ou accordent ce que le modèle contient ; aucune n'écrit de paragraphe.
    // Le corps n'est réécrit que s'il a changé : un modèle qui n'en a pas besoin reste identique.

    /**
     * @param  callable(DOMXPath, list<DOMElement>): bool  $retouche  reçoit les paragraphes du corps
     */
    private function retoucher(callable $retouche): bool
    {
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = true;
        if (! @$dom->loadXML($this->tempDocumentMainPart)) {
            throw new \RuntimeException("Le contenu du modèle n'a pas pu être lu.");
        }
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', self::W);

        if (! $retouche($xp, iterator_to_array($xp->query('//w:body//w:p'), false))) {
            return false;
        }
        $this->tempDocumentMainPart = $this->avecEntete($this->tempDocumentMainPart, $dom);

        return true;
    }

    private function texteDe(DOMXPath $xp, DOMElement $paragraphe): string
    {
        return implode('', array_map(fn ($t) => $t->textContent, iterator_to_array($xp->query('.//w:t', $paragraphe), false)));
    }

    /** Remplace `$longueur` octets du paragraphe à partir de `$debut`, même répartis sur plusieurs runs. */
    private function remplacerTexte(DOMXPath $xp, DOMElement $paragraphe, int $debut, int $longueur, string $nouveau): void
    {
        $position = 0;
        $ecrit = false;
        foreach ($xp->query('.//w:t', $paragraphe) as $t) {
            /** @var DOMElement $t */
            $texte = $t->textContent;
            $de = $position;
            $a = $position += strlen($texte);
            // Une insertion pure (longueur nulle) se colle au texte qui la précède.
            $touche = $longueur === 0 ? ($debut > $de && $debut <= $a) : ($a > $debut && $de < $debut + $longueur);
            if (! $touche || ($ecrit && $longueur === 0)) {
                continue;
            }
            $t->textContent = substr($texte, 0, max(0, $debut - $de))
                . ($ecrit ? '' : $nouveau)
                . ($a > $debut + $longueur ? substr($texte, $debut + $longueur - $de) : '');
            $t->setAttribute('xml:space', 'preserve');
            $ecrit = true;
        }
    }

    /**
     * Accorde des mots du modèle : le **groupe 1** du motif, lu sur le texte d'un paragraphe, prend la
     * forme donnée. Motif et non simple recherche : « vend » ne s'accorde que là où la partie est sujet.
     *
     * @param  array<string, string>  $accords
     */
    public function accorder(array $accords): void
    {
        if ($accords === []) {
            return;
        }
        $this->retoucher(function (DOMXPath $xp, array $paragraphes) use ($accords): bool {
            $change = false;
            foreach ($paragraphes as $p) {
                foreach ($accords as $motif => $mot) {
                    if (preg_match_all($motif, $this->texteDe($xp, $p), $trouves, PREG_OFFSET_CAPTURE)) {
                        foreach (array_reverse($trouves[1]) as [$ancien, $debut]) {
                            $this->remplacerTexte($xp, $p, $debut, strlen($ancien), $mot);
                            $change = true;
                        }
                    }
                }
            }

            return $change;
        });
    }

    /**
     * Surligne en jaune les passages qui répondent au motif, sans changer ni leur texte ni leur
     * mise en forme : un signal pour qui relit, à retirer avec la correction.
     */
    public function surligner(string $motif): bool
    {
        return $this->retoucher(function (DOMXPath $xp, array $paragraphes) use ($motif): bool {
            $change = false;
            foreach ($paragraphes as $p) {
                if (! preg_match_all($motif, $this->texteDe($xp, $p), $trouves, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                foreach ($trouves[0] as [$passage, $debut]) {
                    $fin = $debut + strlen($passage);
                    $position = 0;
                    foreach (iterator_to_array($xp->query('.//w:t', $p), false) as $t) {
                        $de = $position;
                        $a = $position += strlen($t->textContent);
                        if ($a <= $debut || $de >= $fin || $t->parentNode->localName !== 'r') {
                            continue;
                        }
                        $this->poserSurlignage($this->isoler($t, max(0, $debut - $de), min($a, $fin) - $de));
                        $change = true;
                    }
                }
            }

            return $change;
        });
    }

    /** Coupe le run de `$t` pour que les octets `$de` à `$a` de ce texte soient seuls dans le leur. */
    private function isoler(DOMElement $t, int $de, int $a): DOMElement
    {
        $texte = $t->textContent;
        $run = $t->parentNode;
        $proprietes = null;
        foreach ($run->childNodes as $enfant) {
            $proprietes ??= $enfant instanceof DOMElement && $enfant->localName === 'rPr' ? $enfant : null;
        }
        $neuf = function () use ($run, $proprietes): DOMElement {
            $r = $run->ownerDocument->createElementNS(self::W, 'w:r');
            if ($proprietes) {
                $r->appendChild($proprietes->cloneNode(true));
            }

            return $r;
        };
        $morceau = function (string $contenu) use ($run): DOMElement {
            $e = $run->ownerDocument->createElementNS(self::W, 'w:t');
            $e->appendChild($run->ownerDocument->createTextNode($contenu));
            $e->setAttribute('xml:space', 'preserve');

            return $e;
        };

        // Ce qui suit le passage (texte, tabulations, sauts) part dans un run à lui, juste après.
        $suite = [];
        for ($n = $t->nextSibling; $n; $n = $n->nextSibling) {
            $suite[] = $n;
        }
        $passage = $neuf();
        $passage->appendChild($morceau(substr($texte, $de, $a - $de)));
        $run->parentNode->insertBefore($passage, $run->nextSibling);
        if ($a < strlen($texte) || $suite !== []) {
            $apres = $neuf();
            if ($a < strlen($texte)) {
                $apres->appendChild($morceau(substr($texte, $a)));
            }
            foreach ($suite as $n) {
                $apres->appendChild($n);
            }
            $run->parentNode->insertBefore($apres, $passage->nextSibling);
        }
        if ($de > 0) {
            $run->replaceChild($morceau(substr($texte, 0, $de)), $t);
        } else {
            $run->removeChild($t);
        }

        return $passage;
    }

    private function poserSurlignage(DOMElement $run): void
    {
        $dom = $run->ownerDocument;
        $rPr = $run->firstChild instanceof DOMElement && $run->firstChild->localName === 'rPr'
            ? $run->firstChild : $run->insertBefore($dom->createElementNS(self::W, 'w:rPr'), $run->firstChild);
        // L'ordre des propriétés est imposé par Word : le surlignage précède celles-ci.
        $suivants = ['u', 'effect', 'bdr', 'shd', 'fitText', 'vertAlign', 'rtl', 'cs', 'em', 'lang', 'eastAsianLayout', 'specVanish', 'oMath', 'rPrChange'];
        $avant = null;
        foreach (iterator_to_array($rPr->childNodes, false) as $enfant) {
            if (! $enfant instanceof DOMElement) {
                continue;
            }
            if ($enfant->localName === 'highlight') {
                $rPr->removeChild($enfant);
            } elseif ($avant === null && in_array($enfant->localName, $suivants, true)) {
                $avant = $enfant;
            }
        }
        $surlignage = $dom->createElementNS(self::W, 'w:highlight');
        $surlignage->setAttributeNS(self::W, 'w:val', 'yellow');
        $rPr->insertBefore($surlignage, $avant);
    }

    /**
     * Ôte les paragraphes du premier qui répond à `$debut` jusqu'au premier, au plus huit plus loin,
     * qui répond à `$fin` (le même par défaut), et la ligne vide qui suit. Rend `false` sans rien
     * toucher si le modèle ne les porte pas, ou si l'un d'eux porte la mise en page d'une section.
     */
    public function oterParagraphes(string $debut, ?string $fin = null): bool
    {
        return $this->retoucher(function (DOMXPath $xp, array $paragraphes) use ($debut, $fin): bool {
            foreach ($paragraphes as $i => $p) {
                if (! preg_match($debut, $this->texteDe($xp, $p))) {
                    continue;
                }
                $j = $i;
                while ($fin !== null && $j < $i + 9 && isset($paragraphes[$j]) && ! preg_match($fin, $this->texteDe($xp, $paragraphes[$j]))) {
                    $j++;
                }
                if ($j === $i + 9 || ! isset($paragraphes[$j])) {
                    return false;
                }
                if (isset($paragraphes[$j + 1]) && $this->estVide($xp, $paragraphes[$j + 1])) {
                    $j++;
                }
                $aOter = array_slice($paragraphes, $i, $j - $i + 1);
                foreach ($aOter as $x) {
                    if ($xp->query('.//w:sectPr', $x)->length > 0) {
                        return false;
                    }
                }
                foreach ($aOter as $x) {
                    $x->parentNode->removeChild($x);
                }

                return true;
            }

            return false;
        });
    }

    private function estVide(DOMXPath $xp, DOMElement $p): bool
    {
        return trim($this->texteDe($xp, $p)) === '' && $xp->query('.//w:drawing | .//w:pict | .//w:br | .//w:sectPr', $p)->length === 0;
    }

    /**
     * Recopie les paragraphes qui présentent une partie, une fois par personne ajoutée, à la suite et
     * avec leur mise en forme. Les balises de la copie lisent la ligne du bloc (`co_vendeurs.ne_a#1`).
     *
     * @param  list<int>  $rangs     rangs des lignes du bloc à présenter
     * @param  int        $decalage  personnes déjà ajoutées avant celle-ci : « 2°) » devient « 3°) »
     * @return bool le modèle présente-t-il cette partie dans des paragraphes à elle ?
     */
    public function repeterComparution(string $partie, string $bloc, array $rangs, int $decalage = 0): bool
    {
        if ($rangs === [] && $decalage === 0) {
            return true;
        }

        return $this->retoucher(function (DOMXPath $xp, array $paragraphes) use ($partie, $bloc, $rangs, $decalage): bool {
            $balise = '${' . $partie . '.';
            $debut = '/^\s*(?:(\d+)°\)\s*)?(?:LA SOCIETE |L’ENTREPRISE )?\$\{' . $partie . '\.(?:civilite_longue|denomination)\}.*(?:demeurant|domicili|capital|siège)/u';
            $trouve = false;

            for ($i = 0; $i < count($paragraphes); $i++) {
                $texte = $this->texteDe($xp, $paragraphes[$i]);
                if (! preg_match($debut, $texte, $m, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                $j = $i;
                for ($k = $i + 1; $k < count($paragraphes); $k++) {
                    $suite = $this->texteDe($xp, $paragraphes[$k]);
                    if (trim($suite) === '' && $k <= $j + 2) {
                        continue;
                    }
                    if (! str_contains($suite, $balise) || preg_match('/^\s*(Ci-après|LEQUEL|LAQUELLE|\$\{' . $partie . '\.lequel)/u', $suite)) {
                        break;
                    }
                    $j = $k;
                }

                $rang = isset($m[1]) && $m[1][0] !== '' ? (int) $m[1][0] : null;
                if ($rang !== null && $decalage > 0) {
                    $this->remplacerTexte($xp, $paragraphes[$i], $m[1][1], strlen($m[1][0]), (string) ($rang + $decalage));
                }

                $modele = array_slice($paragraphes, $i, $j - $i + 1);
                $apres = $paragraphes[$j]->nextSibling;
                $parent = $paragraphes[$j]->parentNode;
                foreach ($rangs as $n => $ligne) {
                    foreach ($modele as $x => $p) {
                        $copie = $p->cloneNode(true);
                        // Identifiants uniques dans un document Word : la copie n'en a pas.
                        foreach (iterator_to_array($copie->attributes) as $attribut) {
                            if (in_array($attribut->localName, ['paraId', 'textId'], true)) {
                                $copie->removeAttributeNode($attribut);
                            }
                        }
                        foreach (iterator_to_array($xp->query('.//w:bookmarkStart | .//w:bookmarkEnd', $copie)) as $signet) {
                            $signet->parentNode->removeChild($signet);
                        }
                        if ($x === 0 && $rang !== null) {
                            $ici = (string) ($rang + $decalage);
                            $this->remplacerTexte($xp, $copie, strpos($this->texteDe($xp, $copie), $ici), strlen($ici), (string) ($rang + $decalage + $n + 1));
                        }
                        foreach ($xp->query('.//w:t', $copie) as $t) {
                            $t->textContent = preg_replace_callback(
                                '/\$\{' . $partie . '\.([^}]+)\}/',
                                function (array $b) use ($bloc, $ligne): string {
                                    $this->balises["{$bloc}.{$b[1]}"] = 1;

                                    return '${' . "{$bloc}.{$b[1]}#{$ligne}" . '}';
                                },
                                $t->textContent,
                            );
                        }
                        $parent->insertBefore($copie, $apres);
                    }
                }
                $trouve = true;
                $i = $j;
            }

            return $trouve;
        });
    }

    /**
     * Là où le modèle **cite** une partie sans la présenter (« Monsieur X, vend … à Madame Y »), pose
     * la balise `${partie.$champ}` à la suite de son nom — après son représentant pour une société.
     */
    public function ajouterApresLeNom(string $partie, string $champ): void
    {
        $this->retoucher(function (DOMXPath $xp, array $paragraphes) use ($partie, $champ): bool {
            $change = false;
            foreach ($paragraphes as $p) {
                $texte = $this->texteDe($xp, $p);
                // Suivi de l'adresse ou du siège, le nom ouvre une présentation : une autre personne n'y a pas sa place.
                $noms = str_contains($texte, '${' . "{$partie}.repr_prenom_nom" . '}') ? 'repr_prenom_nom' : '(?:prenom_nom|denomination)';
                $motif = '/\$\{' . $partie . '\.' . $noms . '\}(?!\s*,?\s*(?:demeurant|domicili|au capital|ayant son siège|\$\{\w+\.(?:domicilie|repr_domicilie|forme)\}))/u';
                if (! preg_match_all($motif, $texte, $trouves, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                foreach (array_reverse($trouves[0]) as [$nom, $debut]) {
                    $this->remplacerTexte($xp, $p, $debut + strlen($nom), 0, '${' . "{$partie}.{$champ}" . '}');
                    $change = true;
                }
            }

            return $change;
        });
    }

    private function mettreEnExposant(DOMDocument $dom, DOMElement $run): void
    {
        $rPr = null;
        foreach ($run->childNodes as $enfant) {
            if ($enfant instanceof DOMElement && $enfant->localName === 'rPr') {
                $rPr = $enfant;
                break;
            }
        }
        if (! $rPr) {
            $rPr = $dom->createElementNS(self::W, 'w:rPr');
            $run->insertBefore($rPr, $run->firstChild);
        }
        foreach (iterator_to_array($rPr->getElementsByTagNameNS(self::W, 'vertAlign')) as $existant) {
            $rPr->removeChild($existant);
        }
        // Ordre du schéma : `vertAlign` précède rtl, cs, em, lang… — Word refuse un rPr désordonné.
        $apres = null;
        foreach ($rPr->childNodes as $enfant) {
            if ($enfant instanceof DOMElement && in_array($enfant->localName, ['rtl', 'cs', 'em', 'lang', 'eastAsianLayout', 'specVanish', 'oMath'], true)) {
                $apres = $enfant;
                break;
            }
        }
        $va = $dom->createElementNS(self::W, 'w:vertAlign');
        $va->setAttributeNS(self::W, 'w:val', 'superscript');
        $rPr->insertBefore($va, $apres);
    }

    private function engraisser(string $xml, array $balises): string
    {
        $motif = '/(\$\{(?:' . implode('|', array_map(fn ($b) => preg_quote($b, '/'), $balises)) . ')\})/';

        if (! preg_match($motif, $xml)) {
            return $xml;
        }

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = true;
        if (! @$dom->loadXML($xml)) {
            return $xml; // XML inattendu : ne rien abîmer, le texte reste correct, seul le gras manque.
        }
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', self::W);

        foreach (iterator_to_array($xp->query('//w:r[w:t]')) as $run) {
            /** @var DOMElement $run */
            $textes = $xp->query('w:t', $run);
            // Run à un seul texte (le cas des balises après `fixBrokenMacros`) : on le découpe.
            // Run composite (texte + tabulation…) : on le met en gras en entier plutôt que de
            // risquer d'en déplacer les éléments.
            $simple = $textes->length === 1 && $xp->query('*[not(self::w:rPr) and not(self::w:t)]', $run)->length === 0;
            $contenu = '';
            foreach ($textes as $t) $contenu .= $t->textContent;

            if (! preg_match($motif, $contenu)) {
                continue;
            }

            if (! $simple) {
                $this->ajouterGras($dom, $run);
                continue;
            }

            $morceaux = preg_split($motif, $contenu, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            foreach ($morceaux as $morceau) {
                $nouveau = $run->cloneNode(true);
                $t = $xp->query('w:t', $nouveau)->item(0);
                $t->textContent = $morceau;
                $t->setAttribute('xml:space', 'preserve');
                if (preg_match($motif, $morceau)) {
                    $this->ajouterGras($dom, $nouveau);
                }
                $run->parentNode->insertBefore($nouveau, $run);
            }
            $run->parentNode->removeChild($run);
        }

        return $dom->saveXML($dom->documentElement) === false ? $xml : $this->avecEntete($xml, $dom);
    }

    private function ajouterGras(DOMDocument $dom, DOMElement $run): void
    {
        $rPr = null;
        foreach ($run->childNodes as $enfant) {
            if ($enfant instanceof DOMElement && $enfant->localName === 'rPr') {
                $rPr = $enfant;
                break;
            }
        }
        if (! $rPr) {
            $rPr = $dom->createElementNS(self::W, 'w:rPr');
            $run->insertBefore($rPr, $run->firstChild);
        }

        // Retirer un gras explicitement désactivé, puis poser le nôtre en tête (l'ordre des
        // propriétés compte pour Word : `w:b` vient avant la police et la taille).
        foreach (['b', 'bCs'] as $nom) {
            foreach (iterator_to_array($rPr->getElementsByTagNameNS(self::W, $nom)) as $existant) {
                $rPr->removeChild($existant);
            }
        }
        $apres = null;
        foreach ($rPr->childNodes as $enfant) {
            if ($enfant instanceof DOMElement && ! in_array($enfant->localName, ['rStyle', 'rFonts'], true)) {
                $apres = $enfant;
                break;
            }
        }
        $rPr->insertBefore($dom->createElementNS(self::W, 'w:bCs'), $apres);
        $rPr->insertBefore($dom->createElementNS(self::W, 'w:b'), $rPr->getElementsByTagNameNS(self::W, 'bCs')->item(0));
    }

    /** Conserve la déclaration XML d'origine : Word la lit, `saveXML($element)` ne la rend pas. */
    private function avecEntete(string $origine, DOMDocument $dom): string
    {
        $entete = preg_match('/^<\?xml[^>]*\?>\s*/', $origine, $m) ? $m[0] : '';

        return $entete . $dom->saveXML($dom->documentElement);
    }
}
