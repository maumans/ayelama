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
     * ⚠️ **Dit par l'étude, non déduit** (2026-12-08) : « on doit compter le nombre de pages du
     * statut et le nombre de pages de la DNSV, faire la somme ». Puis on multiplie — 3 000 pour
     * les timbres fiscaux, 5 000 pour les rôles —, ce que les barèmes font déjà, chacun portant
     * son montant à la page.
     *
     * `statuts_maj` accompagne `statuts` parce que c'est le même document, refait : une
     * modification n'a pas de statuts de constitution, elle a ceux qu'elle produit. Sans lui,
     * une modification ne compterait que sa DNSV.
     *
     * ⚠️ **`statuts` n'existait pas avant ce jour**, et c'est ce qui rendait la règle
     * inapplicable : les statuts étaient rangés sous `acte_principal`, qui couvre aussi un acte
     * de vente, un bail, une procuration et un procès-verbal. On ne pouvait pas désigner « le
     * statut » sans désigner tout le reste. Le type a donc été créé (voir
     * {@see \App\Concerns\HasTypeDocumentLabel}), et une migration a rangé l'existant.
     *
     * Ce qui en est **délibérément absent** : l'insertion au JORG, le RCCM, l'attestation de
     * dépôt et les déclarations — des formulaires d'organisme, que l'étude n'a pas nommés ; et
     * l'accord client, qui n'est pas un acte.
     *
     * @var list<string>
     */
    public const CATEGORIES_TIMBREES = [
        'statuts',
        'statuts_maj',
        'dnsv',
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
            $this->effacer($sortie);
        }
    }

    /**
     * Efface un dossier et tout ce qu'il contient.
     *
     * Récursif parce que le profil LibreOffice est une arborescence, et non deux fichiers : un
     * `unlink` à plat laissait le dossier derrière lui à chaque conversion.
     */
    private function effacer(string $chemin): void
    {
        foreach (glob($chemin . DIRECTORY_SEPARATOR . '*') ?: [] as $reste) {
            is_dir($reste) ? $this->effacer($reste) : @unlink($reste);
        }

        @rmdir($chemin);
    }

    /** @return string|null le chemin du PDF produit */
    private function convertir(string $source, string $sortie): ?string
    {
        /*
         * ⚠️ **`-env:UserInstallation` n'est pas une précaution de confort.**
         *
         * LibreOffice veut un profil utilisateur inscriptible. En ligne de commande il le crée
         * sous le `HOME` de celui qui tape ; mais ici la conversion tourne pendant une requête,
         * **sous l'utilisateur du serveur web**, dont le `HOME` est souvent absent ou en lecture
         * seule. Le programme échoue alors sans rien écrire d'utile, et la panne ne se voit que
         * sur le serveur — jamais depuis un terminal, où tout marche.
         *
         * On lui donne donc un profil jetable dans le dossier de travail, propre à chaque
         * conversion. Il part avec le reste (voir le `finally` de l'appelant).
         *
         * `--norestore` et `--nolockcheck` : deux conversions simultanées ne doivent ni se
         * bloquer l'une l'autre, ni tenter de « récupérer » un document d'une session morte.
         */
        $profil = $sortie . DIRECTORY_SEPARATOR . 'profil';

        $process = new Process([
            config('actes.conversion_pdf.binaire'),
            '-env:UserInstallation=file://' . str_replace(DIRECTORY_SEPARATOR, '/', $profil),
            '--headless',
            '--norestore',
            '--nolockcheck',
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
