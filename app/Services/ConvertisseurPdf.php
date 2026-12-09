<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Convertit un document bureautique en PDF, par LibreOffice.
 *
 * ⚠️ **Extrait de {@see CompteurPagesActes} le 2026-12-09**, quand l'aperçu à l'écran a eu besoin
 * de la même conversion. Deux copies auraient divergé sur ce qui compte vraiment ici : les
 * options passées à LibreOffice, notamment le profil utilisateur jetable sans lequel la
 * conversion échoue sous l'utilisateur du serveur web (voir `convertir()`).
 *
 * Rend `null` plutôt qu'une exception : l'appelant a toujours un repli — la quantité saisie à la
 * main pour le comptage, l'aperçu du `.docx` dans le navigateur pour l'écran. Une panne de
 * conversion ne doit jamais devenir une panne de l'application.
 */
class ConvertisseurPdf
{
    /** Le convertisseur est-il configuré ? Sans lui, aucun appelant ne tente quoi que ce soit. */
    public function disponible(): bool
    {
        return trim((string) config('actes.conversion_pdf.binaire')) !== '';
    }

    /**
     * Convertit `$source` en PDF dans `$dossierSortie`, et rend le chemin du PDF produit.
     *
     * @return string|null `null` si la conversion échoue — la raison part dans les journaux.
     */
    public function convertir(string $source, string $dossierSortie): ?string
    {
        if (! $this->disponible() || ! is_file($source)) {
            return null;
        }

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
         * conversion. Il part avec le reste (voir `nettoyer()`).
         *
         * `--norestore` et `--nolockcheck` : deux conversions simultanées ne doivent ni se
         * bloquer l'une l'autre, ni tenter de « récupérer » un document d'une session morte.
         */
        $profil = $dossierSortie . DIRECTORY_SEPARATOR . 'profil';

        $process = new Process([
            config('actes.conversion_pdf.binaire'),
            '-env:UserInstallation=file://' . str_replace(DIRECTORY_SEPARATOR, '/', $profil),
            '--headless',
            '--norestore',
            '--nolockcheck',
            '--convert-to', 'pdf',
            '--outdir', $dossierSortie,
            $source,
        ]);

        $process->setTimeout((float) config('actes.conversion_pdf.timeout'));

        try {
            $process->mustRun();
        } catch (\Throwable $e) {
            // Signalé, jamais tu : sans cette trace, un serveur sans LibreOffice laisserait
            // l'aperçu et le comptage muets sans que personne sache pourquoi.
            Log::warning('Conversion en PDF impossible', [
                'fichier' => basename($source),
                'erreur'  => mb_substr($e->getMessage(), 0, 300),
            ]);

            return null;
        }

        $produits = glob($dossierSortie . DIRECTORY_SEPARATOR . '*.pdf') ?: [];

        return $produits[0] ?? null;
    }

    /**
     * Où se garde le PDF d'une version de document.
     *
     * ⚠️ **Déclaré ici, et nulle part ailleurs.** Deux appelants s'en servent : l'aperçu à
     * l'écran, qui le produit et le lit, et le comptage des pages, qui convertit **déjà** l'acte
     * à l'entrée en Édition et jetait son PDF. Il le dépose désormais ici : la première ouverture
     * de l'aperçu est immédiate au lieu d'attendre une conversion que l'on venait de payer.
     *
     * Indexé par **version** et non par document : une version ne change plus une fois produite,
     * donc une nouvelle version donne naturellement un nouveau fichier, sans invalidation à
     * écrire. Le dossier est ignoré par git (`storage/app/.gitignore`).
     */
    public function cheminCache(int $versionId): string
    {
        return storage_path('app' . DIRECTORY_SEPARATOR . 'apercus' . DIRECTORY_SEPARATOR . $versionId . '.pdf');
    }

    /** Dépose un PDF produit dans le cache d'aperçu. Sans effet si le dossier n'est pas créable. */
    public function deposerAuCache(string $pdf, int $versionId): void
    {
        $cible = $this->cheminCache($versionId);
        $dossier = dirname($cible);

        if (! is_dir($dossier) && ! @mkdir($dossier, 0755, true) && ! is_dir($dossier)) {
            return;
        }

        @copy($pdf, $cible);
    }

    /** Un dossier de travail jetable, à nettoyer par l'appelant. */
    public function dossierDeTravail(): ?string
    {
        $chemin = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ayelama-pdf-' . bin2hex(random_bytes(6));

        return (@mkdir($chemin, 0700, true) || is_dir($chemin)) ? $chemin : null;
    }

    /**
     * Efface un dossier et tout ce qu'il contient.
     *
     * Récursif parce que le profil LibreOffice est une arborescence, et non deux fichiers : un
     * `unlink` à plat laissait le dossier derrière lui à chaque conversion.
     */
    public function nettoyer(string $chemin): void
    {
        foreach (glob($chemin . DIRECTORY_SEPARATOR . '*') ?: [] as $reste) {
            is_dir($reste) ? $this->nettoyer($reste) : @unlink($reste);
        }

        @rmdir($chemin);
    }
}
