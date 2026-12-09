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
        $this->line('');

        /*
         * ⚠️ **Deux causes, deux remèdes — et elles se ressemblaient.**
         *
         * Une clé de configuration absente se lit `null`, qui vaut `''` une fois converti : la
         * commande disait donc « aucun convertisseur, renseignez LIBREOFFICE_BIN » alors que le
         * `.env` était bon et que c'était `config/actes.php` qui n'était pas chargé. Constaté le
         * 2026-12-09 sur le serveur de l'étude, qui a suivi le mauvais conseil.
         *
         * Le fichier est **neuf** : un serveur dont la configuration a été mise en cache avant
         * son arrivée ne le voit pas, et aucun réglage du `.env` n'y changera quoi que ce soit.
         */
        if (config('actes.conversion_pdf') === null) {
            $this->error("  La configuration des actes n'est pas chargée.");
            $this->line("  `config/actes.php` est récent : un cache antérieur à son ajout l'ignore.");
            $this->line('');
            $this->line('    php artisan config:clear');
            $this->line('');
            $this->line("  Puis relancez cette commande. Le .env n'est pas en cause.");

            return self::FAILURE;
        }

        $binaire = (string) config('actes.conversion_pdf.binaire');

        $this->line("  Convertisseur configuré : <options=bold>" . ($binaire !== '' ? $binaire : '(aucun)') . '</>');

        if ($binaire === '') {
            $this->warn('  Aucun convertisseur : la quantité des timbres et des rôles restera saisie à la main.');
            $this->line('  LIBREOFFICE_BIN est vide dans le .env — donnez-lui une valeur (libreoffice, en général).');

            return self::FAILURE;
        }

        if (! $this->repond($binaire)) {
            $this->error("  « {$binaire} » ne répond pas.");

            // Installé ailleurs, plutôt qu'absent : sur un hébergement mutualisé, LibreOffice
            // n'est pas toujours sur le PATH, et il suffit alors de donner son chemin complet.
            $trouves = array_values(array_filter([
                '/usr/bin/libreoffice',
                '/usr/bin/soffice',
                '/usr/lib/libreoffice/program/soffice',
                '/opt/libreoffice/program/soffice',
            ], 'is_file'));

            if ($trouves !== []) {
                $this->line('');
                $this->warn('  Mais il existe ici : ' . implode(', ', $trouves));
                $this->line("  Mettez ce chemin dans LIBREOFFICE_BIN, puis php artisan config:clear.");

                return self::FAILURE;
            }

            $this->line('');
            $this->line('  Sur un serveur Debian ou Ubuntu :');
            $this->line('    sudo apt install libreoffice-writer');
            $this->line('');
            $this->line("  Sans droits d'administration, demandez-le à votre hébergeur : la");
            $this->line('  conversion est le seul moyen de connaître le nombre de pages.');

            return self::FAILURE;
        }

        $this->info('  Le convertisseur répond.');

        /*
         * ⚠️ **Cette commande teste sous l'utilisateur du terminal.** La conversion réelle, elle,
         * tourne pendant une requête — sous l'utilisateur du serveur web, qui n'a pas forcément
         * le même `HOME` ni les mêmes droits. C'est la panne classique : tout marche au shell,
         * rien ne marche depuis l'application.
         *
         * Le service s'en protège en donnant à LibreOffice un profil jetable
         * (`-env:UserInstallation`, voir CompteurPagesActes) ; on le dit quand même, parce qu'un
         * droit d'exécution refusé, lui, ne se contourne pas.
         */
        $utilisateur = function_exists('posix_getpwuid') && function_exists('posix_geteuid')
            ? (posix_getpwuid(posix_geteuid())['name'] ?? get_current_user())
            : get_current_user();

        $this->line("  (testé sous l'utilisateur <options=bold>{$utilisateur}</> ; "
            . "l'application convertira sous celui du serveur web)");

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
