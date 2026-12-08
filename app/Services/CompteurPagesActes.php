<?php

namespace App\Services;

use App\Models\Dossier;
use App\Models\DocumentFichier;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

/**
 * Combien de pages comptent les actes soumis au timbre ?
 *
 * Les timbres fiscaux et les rôles se facturent **à la page** : la quantité de ces deux lignes
 * est le nombre de pages des actes concernés. Elle était saisie à la main — « 52 » tapé dans
 * l'en-tête de la note — alors qu'elle se déduit des actes une fois qu'ils sont produits.
 *
 * ⚠️ **Le nombre de pages ne se lit pas dans le `.docx`.** Mesuré le 2026-12-08 : PhpWord recopie
 * `docProps/app.xml` du gabarit sans jamais le recalculer. L'acte rempli de SOC-2026-0005
 * annonçait 8 pages, 3 118 mots et 17 152 caractères — **les chiffres exacts de son modèle**, au
 * caractère près. D'autres actes portaient 9 pages et 1 029 mots : ceux d'une version antérieure
 * du même gabarit. Lire cette propriété donnerait donc un nombre constant et faux, qui aurait
 * l'air juste ; c'est pire que pas de nombre.
 *
 * On convertit donc en PDF, où la pagination est arrêtée, et on compte. Vérifié le même jour :
 * la conversion d'un acte réel donne 8 pages selon le traitement de texte, et `PdfReader` en
 * trouve 8. Aucune dépendance nouvelle — FPDI est déjà au projet.
 *
 * ⚠️ **Sans convertisseur, aucun nombre inventé** : la méthode rend `null`, la quantité reste
 * saisie à la main, et rien ne change. Un comptage approximatif serait plus nuisible que son
 * absence, puisqu'il se présenterait comme un fait.
 */
class CompteurPagesActes
{
    /**
     * Les actes soumis au timbre, par leur `type_document` (que le document recopie dans sa
     * `categorie` à la génération).
     *
     * ⚠️ **`a_verifier` — l'étude doit confirmer cette liste.** Elle vient de ce qu'elle a dit le
     * 2026-12-08 pour une **constitution** : « le nombre de pages du statut plus la DNSV ». Le
     * reste est une extension prudente par analogie, et le droit guinéen n'est pas une chose qui
     * se devine : les statuts mis à jour et le procès-verbal d'une modification sont ici pour
     * qu'une modification ne compte pas zéro page, non parce que quelqu'un l'a confirmé.
     * Corrigeable en une ligne, et à un seul endroit.
     *
     * Ce qui en est **délibérément absent** : l'insertion au JORG (`insertion`), que l'étude n'a
     * pas citée ; le RCCM, l'attestation de dépôt et les déclarations, qui sont des formulaires
     * d'organisme ; l'accord client, qui n'est pas un acte.
     *
     * ⚠️ Une ride dans les données existantes, mesurée le 2026-12-08 : les **4** documents
     * « Insertion au JORG » déjà en base portent `acte_principal` et non `insertion`, parce que
     * leur gabarit a changé de `type_document` après leur génération. Ils seraient donc comptés
     * à tort — jusqu'à ce que leurs actes soient régénérés.
     *
     * @var list<string>
     */
    public const CATEGORIES_TIMBREES = [
        'acte_principal',
        'dnsv',
        'statuts_maj',
        'pv_modification',
    ];

    /**
     * Le nombre de pages des actes timbrés d'un dossier, et le détail qui l'explique.
     *
     * @return null|array{total: int, detail: array<string, int>}
     *         `null` quand rien ne peut être compté — pas de convertisseur, aucun acte, ou une
     *         conversion qui échoue. L'appelant laisse alors la quantité telle qu'elle est.
     */
    public function pourDossier(Dossier $dossier): ?array
    {
        $actes = $dossier->documents()
            ->whereIn('categorie', self::CATEGORIES_TIMBREES)
            ->get()
            ->filter(fn (DocumentFichier $d) => $d->versionActuelle?->chemin_fichier);

        if ($actes->isEmpty() || ! $this->convertisseurDisponible()) {
            return null;
        }

        $detail = [];

        foreach ($actes as $acte) {
            $pages = $this->pagesDuDocument($acte);

            // Un acte qu'on n'a pas su compter rend tout le total faux : on préfère ne rien
            // dire. Mieux vaut la saisie à la main qu'un total amputé d'un acte.
            if ($pages === null) {
                return null;
            }

            $detail[$acte->nom] = $pages;
        }

        return ['total' => array_sum($detail), 'detail' => $detail];
    }

    /** Le convertisseur est-il configuré ? Sans lui, on ne compte pas. */
    public function convertisseurDisponible(): bool
    {
        return trim((string) config('actes.conversion_pdf.binaire')) !== '';
    }

    /**
     * Le nombre de pages d'un PDF, par son chemin absolu.
     *
     * Séparé de la conversion pour être éprouvable sans convertisseur : c'est la moitié du
     * mécanisme qu'une suite de tests peut tenir.
     */
    public function compterPdf(string $chemin): ?int
    {
        try {
            $lecteur = new PdfReader(new PdfParser(new StreamReader(fopen($chemin, 'rb'))));

            return $lecteur->getPageCount();
        } catch (\Throwable $e) {
            Log::warning('Comptage de pages impossible', ['pdf' => $chemin, 'erreur' => $e->getMessage()]);

            return null;
        }
    }

    /** Convertit l'acte en PDF dans un dossier temporaire, puis le compte. */
    private function pagesDuDocument(DocumentFichier $acte): ?int
    {
        $source = Storage::disk('public')->path($acte->versionActuelle->chemin_fichier);

        if (! is_file($source)) {
            return null;
        }

        $sortie = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ayelama-pages-' . bin2hex(random_bytes(6));

        if (! @mkdir($sortie, 0700, true) && ! is_dir($sortie)) {
            return null;
        }

        try {
            $pdf = $this->convertir($source, $sortie);

            return $pdf === null ? null : $this->compterPdf($pdf);
        } finally {
            foreach (glob($sortie . DIRECTORY_SEPARATOR . '*') ?: [] as $reste) {
                @unlink($reste);
            }
            @rmdir($sortie);
        }
    }

    /** @return string|null le chemin du PDF produit */
    private function convertir(string $source, string $sortie): ?string
    {
        $process = new Process([
            config('actes.conversion_pdf.binaire'),
            '--headless',
            '--convert-to', 'pdf',
            '--outdir', $sortie,
            $source,
        ]);

        $process->setTimeout((float) config('actes.conversion_pdf.timeout'));

        try {
            $process->mustRun();
        } catch (ProcessFailedException|\Throwable $e) {
            // Signalé, jamais tu : sans cette trace, un serveur sans LibreOffice laisserait la
            // quantité à la main sans que personne sache pourquoi.
            Log::warning('Conversion en PDF impossible', [
                'acte'   => basename($source),
                'erreur' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return null;
        }

        $produits = glob($sortie . DIRECTORY_SEPARATOR . '*.pdf') ?: [];

        return $produits[0] ?? null;
    }
}
