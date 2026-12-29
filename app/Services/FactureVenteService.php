<?php

namespace App\Services;

use App\Models\Facture;
use App\Models\LigneFacture;
use App\Support\DocumentsVente;
use App\Support\FormatNombre;
use App\Support\RedactionVente;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use ZipArchive;

/**
 * La note de frais d'une vente, dans **le fichier Excel de l'étude** (module Vente, lot 6).
 *
 * On ne fait que remplir : styles, largeurs, bordures et cadres viennent du fichier. Le XML de la
 * feuille est donc retouché cellule par cellule, sans bibliothèque qui le réécrirait. Une ligne de
 * frais est une copie de la rangée qui la porte dans le modèle, à défaut de « Frais de virement ».
 *
 * Les montants sont écrits comme des nombres, le total comme la somme des lignes.
 */
class FactureVenteService
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const FEUILLE = 'xl/worksheets/sheet1.xml';
    private const POINTILLES = '…………';

    /** Sans titre foncier, chaque frais a sa rangée ; `*` sert aux lignes ajoutées par l'étude. */
    private const RANGEES_SANS_TITRE = [
        'honoraires' => 16, 'enregistrement' => 18, 'virement' => 19, 'enquete' => 20, 'timbres' => 21,
        'consentement' => 22, 'roles' => 23, 'debours' => 25, '*' => 19,
    ];

    /** Rangées de frais du modèle, séparateurs masqués compris : première et dernière. */
    private const BLOC_SANS_TITRE = [16, 25];
    private const BLOC_COMMUN     = [16, 16];

    /** Frais dont l'étude laisse la quantité vide, tant qu'il n'y en a qu'un. */
    private const SANS_QUANTITE = ['enquete', 'consentement', 'debours'];

    /** Longueur de la fin de ligne 1, après « … à la somme de : ». Au-delà, le total déborde du cadre. */
    private const LETTRES_LIGNE_1 = 28;

    public function __construct(private CompteurPagesActes $convertisseur) {}

    public static function concerne(Facture $facture): bool
    {
        return DocumentsVente::concerne($facture->dossier?->typeActe?->code);
    }

    /** Le classeur rempli, en mémoire. */
    public function classeur(Facture $facture): string
    {
        return $this->avecFichier($facture, fn (string $chemin) => file_get_contents($chemin));
    }

    /**
     * Le même, en PDF ; `null` si LibreOffice manque ou échoue.
     *
     * Une conversion prend plusieurs secondes : on garde le résultat une journée, sous l'empreinte du
     * contenu. Toute modification de la facture change l'empreinte, rien de périmé n'est donc servi.
     */
    public function pdf(Facture $facture): ?string
    {
        $cle = 'facture_vente_pdf_' . sha1($this->feuille($facture) . $this->modele($facture));
        if ($garde = Cache::get($cle)) {
            return base64_decode($garde);
        }
        $pdf = $this->avecFichier($facture, fn (string $chemin) => $this->convertisseur->classeurEnPdf($chemin));
        if ($pdf === null) {
            Cache::put(self::cleEchec($facture), true, now()->addDays(30));

            return null;
        }
        Cache::put($cle, base64_encode($pdf), now()->addDay());
        Cache::forget(self::cleEchec($facture));

        return $pdf;
    }

    /** Le dernier PDF n'a pas pu suivre le modèle de l'étude : l'écran le dit. */
    public static function dernierPdfEnEchec(Facture $facture): bool
    {
        return (bool) Cache::get(self::cleEchec($facture));
    }

    private static function cleEchec(Facture $facture): string
    {
        return "facture_vente_pdf_echec_{$facture->id}";
    }

    private function modele(Facture $facture): string
    {
        return resource_path('factures/' . ($this->sansTitre($facture) ? 'vente-sans-titre-foncier.xlsx' : 'vente.xlsx'));
    }

    private function sansTitre(Facture $facture): bool
    {
        return $facture->dossier->typeActe->code === 'VTE-SAN';
    }

    private function avecFichier(Facture $facture, callable $suite): mixed
    {
        $dossier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ayelama-facture-' . bin2hex(random_bytes(6));
        $chemin  = $dossier . DIRECTORY_SEPARATOR . 'facture.xlsx';
        if (! mkdir($dossier, 0700) || ! copy($this->modele($facture), $chemin)) {
            throw new RuntimeException('Impossible de préparer la note de frais.');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($chemin) !== true
                || ! $zip->addFromString(self::FEUILLE, $this->feuille($facture))
                || ! $zip->addFromString('xl/workbook.xml', $this->zoneImprimee($zip->getFromName('xl/workbook.xml'), $facture))
                || ! $zip->close()) {
                throw new RuntimeException('Impossible de remplir la note de frais.');
            }

            return $suite($chemin);
        } finally {
            @unlink($chemin);
            @rmdir($dossier);
        }
    }

    /** Le XML de la feuille, rempli. */
    private function feuille(Facture $facture): string
    {
        $facture->loadMissing(['lignes', 'dossier.typeActe', 'dossier.questionnaire', 'dossier.parties']);
        $zip = new ZipArchive;
        if ($zip->open($this->modele($facture)) !== true) {
            throw new RuntimeException('Modèle de note de frais illisible : ' . basename($this->modele($facture)));
        }
        $xml = $zip->getFromName(self::FEUILLE);
        $zip->close();

        $dom = new DOMDocument;
        $dom->preserveWhiteSpace = true;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('x', self::NS);

        [$premiere, $derniere] = $this->ecrireLignes($xpath, $facture);
        $this->ecrireTotal($xpath, $facture, $premiere, $derniere);
        $this->remplacerBalises($xpath, $this->valeurs($facture));
        // Une seule page : la formule finale passait seule sur une seconde. Le modèle porte déjà le
        // réglage « une page sur une », sans l'activer ; il ne réduit que ce qui déborde.
        foreach ($xpath->query('//x:pageSetUpPr') as $reglage) {
            $reglage->setAttribute('fitToPage', '1');
        }

        return $dom->saveXML();
    }

    /** @return array{0: int, 1: int} première et dernière rangées de frais */
    private function ecrireLignes(DOMXPath $xpath, Facture $facture): array
    {
        [$debut, $fin] = $this->bloc($facture);
        $modeles = [];
        for ($r = $debut; $r <= $fin; $r++) {
            $modeles[$r] = $this->rangee($xpath, $r);
        }
        $suivante = $this->rangee($xpath, $fin + 1);
        $parent   = $suivante->parentNode;

        $this->decaler($xpath, $fin + 1, $facture->lignes->count() - ($fin - $debut + 1));

        $numero = $debut;
        foreach ($facture->lignes->values() as $i => $ligne) {
            $source = $this->sansTitre($facture)
                ? self::RANGEES_SANS_TITRE[$ligne->cle] ?? self::RANGEES_SANS_TITRE['*']
                : $debut;
            $rangee = $modeles[$source]->cloneNode(true);
            $parent->insertBefore($rangee, $suivante);
            $this->numeroter($rangee, $numero++);
            $this->ecrireLigne($xpath, $rangee, $ligne, $i + 1, $this->sansTitre($facture));
        }
        foreach ($modeles as $modele) {
            $parent->removeChild($modele);
        }

        return [$debut, $numero - 1];
    }

    private function ecrireLigne(DOMXPath $xpath, DOMElement $rangee, LigneFacture $ligne, int $rang, bool $sansTitre): void
    {
        $this->nombre($xpath, $rangee, 'A', $rang);

        // Le modèle aligne « = 5% » avec des espaces : on garde les siens tant que le libellé n'a pas changé.
        $gabarit = $sansTitre ? $this->texte($xpath, $rangee, 'B') : '';
        $avant   = trim((string) strstr($gabarit, '=', true));
        $this->ecrire($xpath, $rangee, 'B', $ligne->taux !== null && $avant !== '' && $avant === $ligne->designation
            ? preg_replace('/\$\{[^}]+\}/', $ligne->tauxAffiche(), $gabarit)
            : $ligne->designation . ($ligne->taux !== null ? "  = {$ligne->tauxAffiche()}%" : ''));

        $parPage = in_array($ligne->cle, ['timbres', 'roles'], true);
        match (true) {
            // Le nombre de pages n'est pas encore connu : des pointillés, et non un zéro.
            $parPage && ! $ligne->quantite => $this->ecrire($xpath, $rangee, 'C', self::POINTILLES),
            in_array($ligne->cle, self::SANS_QUANTITE, true) && $ligne->quantite === 1 => $this->vider($xpath, $rangee, 'C'),
            default => $this->nombre($xpath, $rangee, 'C', $ligne->quantite),
        };
        $this->nombre($xpath, $rangee, 'D', $ligne->total());
    }

    private function ecrireTotal(DOMXPath $xpath, Facture $facture, int $premiere, int $derniere): void
    {
        foreach ($xpath->query('//x:c[contains(., "${facture.total_chiffres} GNF")]') as $cellule) {
            $this->nombre($xpath, $cellule->parentNode, 'D', (float) $facture->total_chiffres);
            if ($derniere >= $premiere) {
                $cellule->insertBefore($xpath->document->createElementNS(self::NS, 'f', "SUM(D{$premiere}:D{$derniere})"), $cellule->firstChild);
            }
        }
    }

    /** @return array<string, string> */
    private function valeurs(Facture $facture): array
    {
        $donnees  = $facture->dossier->questionnaire?->donnees ?? [];
        $vendeur  = $this->noms($facture, $donnees, 'pp', ['vendeur', 'co_vendeur']);
        $acheteur = $this->noms($facture, $donnees, 'acq', ['acheteur', 'co_acheteur']);
        $date     = $facture->note_date ?? now();
        $bien     = $facture->dossier->typeActe->code === 'VTE-MEU' ? 'de biens meubles' : "d'un bien Immeuble";
        [$ligne1, $ligne2] = $this->totalEnLettres((float) $facture->total_chiffres);

        return [
            'facture.numero'               => filled($facture->note_numero) ? explode('/', $facture->note_numero)[0] : self::POINTILLES,
            'facture.annee_court'          => preg_match('#/(\d{2})$#', (string) $facture->note_numero, $m) ? $m[1] : $date->format('y'),
            'facture.compte_numero'        => $facture->compte_numero ?: self::POINTILLES,
            'facture.banque'               => $facture->banque ?: self::POINTILLES,
            'facture.vendeur'              => $vendeur,
            'facture.acheteur'             => $acheteur,
            'facture.objet_ligne1'         => "Actes de vente {$bien} par {$vendeur} au profit de",
            'facture.objet_ligne2'         => $acheteur,
            'facture.mention'              => "Honoraires, Frais d'enregistrement…....",
            'facture.date_court'           => $date->format('j') . ' ' . mb_convert_case($date->translatedFormat('F'), MB_CASE_TITLE, 'UTF-8') . $date->format(' Y'),
            'facture.assiette_chiffres'    => (float) $facture->assiette_chiffres > 0
                ? str_replace('.', ' ', FormatNombre::milliers(round((float) $facture->assiette_chiffres))) : self::POINTILLES,
            'facture.total_chiffres'       => FormatNombre::milliers(round((float) $facture->total_chiffres)),
            'facture.total_lettres_ligne1' => $ligne1,
            'facture.total_lettres_ligne2' => $ligne2,
        ];
    }

    private function noms(Facture $facture, array $donnees, string $prefixe, array $roles): string
    {
        return RedactionVente::noms($donnees, $prefixe)
            ?? ($facture->dossier->parties->whereIn('role', $roles)->sortBy('id')->pluck('nom')->filter()->implode(' et ') ?: self::POINTILLES);
    }

    /** Coupé entre deux mots, et sans jamais laisser la seconde ligne vide. @return array{0: string, 1: string} */
    private function totalEnLettres(float $total): array
    {
        $mots = preg_split('/\s+/u', trim(NombreEnLettres::convertir(round($total), '')));
        $ligne = array_shift($mots);
        while (count($mots) > 1 && mb_strlen("{$ligne} {$mots[0]}") <= self::LETTRES_LIGNE_1) {
            $ligne .= ' ' . array_shift($mots);
        }

        return [$ligne, implode(' ', $mots)];
    }

    /** @param array<string, string> $valeurs */
    private function remplacerBalises(DOMXPath $xpath, array $valeurs): void
    {
        foreach ($xpath->query('//x:t[contains(., "${")]') as $t) {
            $texte = preg_replace_callback('/\$\{([^}]+)\}/', fn (array $m) => $valeurs[$m[1]] ?? self::POINTILLES, $t->textContent);
            $t->nodeValue = '';
            $t->appendChild($xpath->document->createTextNode($texte));
        }
    }

    // ── Rangées et cellules ──────────────────────────────────────────────────

    /** @return array{0: int, 1: int} */
    private function bloc(Facture $facture): array
    {
        return $this->sansTitre($facture) ? self::BLOC_SANS_TITRE : self::BLOC_COMMUN;
    }

    private function rangee(DOMXPath $xpath, int $numero): DOMElement
    {
        return $xpath->query("//x:sheetData/x:row[@r='{$numero}']")->item(0)
            ?? throw new RuntimeException("Modèle de note de frais inattendu : rangée {$numero} absente.");
    }

    private function numeroter(DOMElement $rangee, int $numero): void
    {
        $rangee->setAttribute('r', (string) $numero);
        foreach ($rangee->childNodes as $cellule) {
            if ($cellule instanceof DOMElement) {
                $cellule->setAttribute('r', preg_replace('/\d+$/', (string) $numero, $cellule->getAttribute('r')));
            }
        }
    }

    /** Décale tout ce qui suit les frais : rangées, cellules fusionnées, étendue de la feuille. */
    private function decaler(DOMXPath $xpath, int $depuis, int $de): void
    {
        if ($de === 0) {
            return;
        }
        foreach ($xpath->query('//x:sheetData/x:row') as $rangee) {
            if (($r = (int) $rangee->getAttribute('r')) >= $depuis) {
                $this->numeroter($rangee, $r + $de);
            }
        }
        foreach ($xpath->query('//x:mergeCell | //x:dimension') as $plage) {
            $plage->setAttribute('ref', self::decalerPlage($plage->getAttribute('ref'), $depuis, $de));
        }
    }

    private static function decalerPlage(string $plage, int $depuis, int $de): string
    {
        return preg_replace_callback('/(\$?[A-Z]+\$?)(\d+)/', fn (array $m) => $m[1] . ((int) $m[2] >= $depuis ? $m[2] + $de : $m[2]), $plage);
    }

    /** La zone d'impression suit le tableau : sinon la formule finale sortirait de la page. */
    private function zoneImprimee(string $classeur, Facture $facture): string
    {
        [$debut, $fin] = $this->bloc($facture);
        $de = $facture->lignes->count() - ($fin - $debut + 1);

        return preg_replace_callback(
            '#(<definedName[^>]*Print_Area[^>]*>)([^<]+)(</definedName>)#',
            fn (array $m) => $m[1] . preg_replace_callback('/(!)(.+)$/', fn (array $p) => $p[1] . self::decalerPlage($p[2], $fin + 1, $de), $m[2]) . $m[3],
            $classeur,
        );
    }

    private function cellule(DOMXPath $xpath, DOMElement $rangee, string $colonne): DOMElement
    {
        return $xpath->query("x:c[starts-with(@r, '{$colonne}')]", $rangee)->item(0)
            ?? throw new RuntimeException("Modèle de note de frais inattendu : colonne {$colonne} absente.");
    }

    private function texte(DOMXPath $xpath, DOMElement $rangee, string $colonne): string
    {
        return $this->cellule($xpath, $rangee, $colonne)->textContent;
    }

    private function vider(DOMXPath $xpath, DOMElement $rangee, string $colonne): DOMElement
    {
        $cellule = $this->cellule($xpath, $rangee, $colonne);
        while ($cellule->firstChild) {
            $cellule->removeChild($cellule->firstChild);
        }
        $cellule->setAttribute('t', 'n');

        return $cellule;
    }

    private function nombre(DOMXPath $xpath, DOMElement $rangee, string $colonne, float|int $valeur): void
    {
        $this->vider($xpath, $rangee, $colonne)
            ->appendChild($xpath->document->createElementNS(self::NS, 'v', (string) round($valeur, 2)));
    }

    private function ecrire(DOMXPath $xpath, DOMElement $rangee, string $colonne, string $texte): void
    {
        $cellule = $this->vider($xpath, $rangee, $colonne);
        $cellule->setAttribute('t', 'inlineStr');
        $t = $xpath->document->createElementNS(self::NS, 't');
        $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        $t->appendChild($xpath->document->createTextNode($texte));
        $cellule->appendChild($xpath->document->createElementNS(self::NS, 'is'))->appendChild($t);
    }
}
