<?php

namespace App\Console\Commands;

use App\Models\Dossier;
use App\Models\DocumentFichier;
use App\Services\CompteurPagesActes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Le convertisseur PDF est-il en place, et compte-t-il juste ?
 *
 * Les timbres et les rôles se facturent à la page, et la page ne se connaît qu'en convertissant
 * l'acte en PDF (voir {@see CompteurPagesActes}). La conversion demande LibreOffice sur le
 * serveur : sans lui, rien ne casse, mais la quantité reste saisie à la main — **en silence**,
 * puisque le comptage s'abstient plutôt que de deviner.
 *
 * D'où cette commande : elle dit en trois lignes si l'installation est bonne, sans qu'il faille
 * créer un dossier ni faire avancer une étape pour s'en assurer. Écrite le 2026-12-08, quand
 * l'étude s'est chargée d'installer LibreOffice et qu'il fallait pouvoir le vérifier.
 *
 *   php artisan actes:verifier-conversion
 *   php artisan actes:verifier-conversion SOC-2026-0005
 */
class VerifierConversionPdf extends Command
{
    protected $signature = 'actes:verifier-conversion
                            {dossier? : Référence d\'un dossier à compter en entier}';

    protected $description = "Vérifie que les actes peuvent être convertis en PDF et leurs pages comptées";

    public function handle(CompteurPagesActes $compteur): int
    {
        $binaire = (string) config('actes.conversion_pdf.binaire');

        $this->line('');
        $this->line("  Convertisseur configuré : <options=bold>" . ($binaire !== '' ? $binaire : '(aucun)') . '</>');

        if ($binaire === '') {
            $this->warn('  Aucun convertisseur : la quantité des timbres et des rôles restera saisie à la main.');
            $this->line("  Renseignez LIBREOFFICE_BIN dans le .env (libreoffice, en général).");

            return self::FAILURE;
        }

        if (! $this->repond($binaire)) {
            $this->error("  « {$binaire} » ne répond pas.");
            $this->line('  Sur un serveur Debian ou Ubuntu : sudo apt install libreoffice-writer');
            $this->line("  Puis vérifiez que l'utilisateur du serveur web peut l'exécuter.");

            return self::FAILURE;
        }

        $this->info('  Le convertisseur répond.');

        return $this->argument('dossier')
            ? $this->compterUnDossier($compteur, (string) $this->argument('dossier'))
            : $this->compterUnActe($compteur);
    }

    /** Le binaire existe-t-il et s'exécute-t-il ? */
    private function repond(string $binaire): bool
    {
        $process = new Process([$binaire, '--version']);
        $process->setTimeout(30);
        $process->run();

        return $process->isSuccessful();
    }

    /** Convertit un acte quelconque, pour prouver que la chaîne entière fonctionne. */
    private function compterUnActe(CompteurPagesActes $compteur): int
    {
        $acte = DocumentFichier::whereIn('categorie', CompteurPagesActes::CATEGORIES_TIMBREES)
            ->with('versionActuelle')
            ->latest('id')
            ->get()
            ->first(fn (DocumentFichier $d) => $d->versionActuelle?->chemin_fichier
                && is_file(Storage::disk('public')->path($d->versionActuelle->chemin_fichier)));

        if (! $acte) {
            $this->warn('  Aucun acte timbré à convertir : rien de plus à vérifier ici.');

            return self::SUCCESS;
        }

        if (! $acte->documentable instanceof Dossier) {
            $this->warn("  L'acte trouvé n'appartient à aucun dossier : rien à compter.");

            return self::SUCCESS;
        }

        $this->line('');
        $this->line("  Essai sur le dossier de : <options=bold>{$acte->nom}</>");

        return $this->conclure($compteur->pourDossier($acte->documentable));
    }

    private function compterUnDossier(CompteurPagesActes $compteur, string $reference): int
    {
        $dossier = Dossier::where('reference', $reference)->first();

        if (! $dossier) {
            $this->error("  Dossier « {$reference} » introuvable.");

            return self::FAILURE;
        }

        $this->line('');
        $this->line("  Dossier : <options=bold>{$dossier->reference}</>");

        return $this->conclure($compteur->pourDossier($dossier));
    }

    /** @param null|array{total: int, detail: array<string, int>} $comptage */
    private function conclure(?array $comptage): int
    {
        if ($comptage === null) {
            $this->error('  Le comptage n\'a rien rendu.');
            $this->line('  La conversion a échoué sur au moins un acte — voir storage/logs.');

            return self::FAILURE;
        }

        foreach ($comptage['detail'] as $nom => $pages) {
            $this->line(sprintf('    %-44s %d page(s)', mb_substr($nom, 0, 44), $pages));
        }

        $this->line('');
        $this->info("  Total : {$comptage['total']} page(s) — c'est la quantité des timbres et des rôles.");

        return self::SUCCESS;
    }
}
