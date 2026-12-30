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
     * `depot_actes` depuis le 2026-12-30 : une succursale n'a que lui, et ses timbres restaient à 0 ;
     * une SAU avec conseil ne comptait que sa DNSV (3 pages) sans les 5 de son dépôt.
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
        'depot_actes',
    ];

    /**
     * Pour une vente : les pages de l'acte lui-même, sans la page de garde (étude, 2026-12-29).
     * Séparé de la liste ci-dessus, car `acte_principal` désigne aussi un bail ou une procuration,
     * dont l'étude n'a rien dit.
     */
    public const CATEGORIES_TIMBREES_VENTE = ['acte_principal'];

    /**
     * Le nombre de pages des actes timbrés d'un dossier, et le détail qui l'explique.
     *
     * @return null|array{total: int, detail: array<string, int>}
     *         `null` quand rien ne peut être compté — pas de convertisseur, aucun acte, ou une
     *         conversion qui échoue. L'appelant laisse alors la quantité telle qu'elle est.
     */
    public function pourDossier(Dossier $dossier): ?array
    {
        $actes = $this->actesTimbres($dossier);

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

    /**
     * Pourquoi aucune page n'a été comptée pour cette note, si c'est le cas — lu par l'en-tête de
     * la note. Gardé en cache : la raison tient à la machine (LibreOffice absent), pas au dossier,
     * et la recalculer à chaque affichage lancerait une conversion.
     */
    public static function raisonPourLaNote(int $factureId): ?string
    {
        return \Illuminate\Support\Facades\Cache::get(self::cleRaison($factureId));
    }

    private static function cleRaison(int $factureId): string
    {
        return "pages-non-comptees:{$factureId}";
    }

    /**
     * Compte les pages des actes timbrés et les porte sur la note du dossier ; dit ce qui s'est
     * passé. Appelée à l'entrée en Édition et à chaque « Recalculer la note » (2026-12-17).
     *
     * ⚠️ **Un échec se dit.** Jusqu'au 2026-12-17, une conversion impossible rendait `null` et
     * l'appelant se taisait : sur un poste sans LibreOffice, les timbres et les rôles restaient à
     * 0 sans qu'aucune ligne de l'historique ni de la note ne dise pourquoi — l'étude l'a demandé.
     * Et le comptage n'avait lieu **qu'une fois**, à l'entrée en Édition : installer LibreOffice
     * ensuite, ou retoucher un acte, ne changeait plus rien.
     *
     * ⚠️ **Ne touche qu'une proforma sans paiement** : une note émise porte un numéro légal, et
     * rien ne bouge sous un encaissement. Le champ reste modifiable à la main : le comptage
     * propose, le clerc tranche.
     *
     * @return string|null le message à montrer, `null` quand il n'y a rien à dire
     */
    public function reporterSurLaNote(Dossier $dossier, ?\App\Models\User $user = null, bool $dOffice = false): ?string
    {
        $note = $dossier->factures()->principales()->latest('id')->first();

        // Pas de note, ou pas encore d'acte timbré (statuts, DNSV, acte de vente) : rien à compter, rien à dire.
        if (! $note || $this->actesTimbres($dossier)->isEmpty()) {
            return null;
        }

        $comptage = $this->pourDossier($dossier);

        if ($comptage === null) {
            // Deux phrases : celle de la note, pour l'étude, en clair ; celle de l'historique, qui
            // ajoute de quoi diagnostiquer. « php artisan … » sous l'en-tête d'une facture ne
            // parlait à personne (signalé le 2026-12-17).
            $raison = $this->convertisseurRepond()
                ? "Pages non comptées automatiquement : la conversion d'un acte en PDF a échoué. "
                    . "Indiquez le nombre de pages dans « En-tête »."
                : "Pages non comptées automatiquement : LibreOffice n'est pas installé sur ce poste. "
                    . "Indiquez le nombre de pages dans « En-tête ».";

            // D'office, la même raison ne se redit pas à chaque enregistrement.
            $dejaDite = $dOffice && self::raisonPourLaNote($note->id) === $raison;
            \Illuminate\Support\Facades\Cache::put(self::cleRaison($note->id), $raison, now()->addDays(30));
            if ($dejaDite) {
                return null;
            }
            \App\Models\JournalActivite::enregistrer(
                $dossier,
                $raison . ' (Diagnostic : php artisan actes:verifier-conversion — réglage LIBREOFFICE_BIN.)',
                'facturation',
                ['facture_id' => $note->id],
                $user,
            );

            return '⚠ ' . $raison;
        }

        \Illuminate\Support\Facades\Cache::forget(self::cleRaison($note->id));

        if (! $note->estProforma() || $note->paiements()->exists()) {
            return null;
        }

        // D'office, un nombre corrigé à la main par le clerc tient tant que les actes gardent leurs pages.
        $cleComptage = "pages-comptees:{$dossier->id}";
        $dejaCompte  = \Illuminate\Support\Facades\Cache::get($cleComptage) === $comptage['total'];
        \Illuminate\Support\Facades\Cache::forever($cleComptage, $comptage['total']);
        if ($dOffice && $dejaCompte && $note->nb_pages !== null) {
            return null;
        }

        /*
         * ⚠️ **Compter sans rien pouvoir appliquer est un silence, pas un succès.** `definirPages()`
         * ne touche que les lignes dont le barème est « à la page ». Si aucune ne l'est, la quantité
         * reste celle du barème et rien n'explique pourquoi (constaté sur SOC-2026-0006).
         */
        if (! $note->comptePages()) {
            $message = "{$comptage['total']} page(s) comptée(s) sur les actes, mais aucune ligne de la note "
                . "n'est facturée à la page : les timbres et les rôles gardent la quantité de leur "
                . 'barème. Cochez « Quantité = nombre de pages des actes » sur ces barèmes.';
            \App\Models\JournalActivite::enregistrer($dossier, $message, 'facturation', ['facture_id' => $note->id], $user);

            return '⚠ ' . $message;
        }

        if ((int) $note->nb_pages === $comptage['total']) {
            return null;
        }

        $note->definirPages($comptage['total']);

        $detail = collect($comptage['detail'])
            ->map(fn (int $pages, string $nom) => "{$nom} : {$pages}")
            ->implode(', ');

        $message = "Timbres et rôles : {$comptage['total']} page(s) comptée(s) sur les actes ({$detail}).";
        \App\Models\JournalActivite::enregistrer($dossier, rtrim($message, '.'), 'facturation', ['facture_id' => $note->id], $user);

        return $message;
    }

    /**
     * Un acte vient d'être déposé, rappelé ou retiré : ses pages se recomptent, s'il est timbré.
     *
     * Le comptage n'avait lieu qu'à l'entrée en Édition et sur « Recalculer » : l'acte de dépôt d'une
     * succursale déposé ensuite laissait les timbres et les rôles à 0 (2026-12-30).
     */
    public function suivreLActe(DocumentFichier $acte): ?string
    {
        $dossier = $acte->documentable_type === Dossier::class ? Dossier::find($acte->documentable_id) : null;

        return $dossier && in_array($acte->categorie, $this->categoriesTimbrees($dossier), true)
            ? $this->reporterSurLaNote($dossier, auth()->user(), dOffice: true)
            : null;
    }

    /** @return list<string> */
    private function categoriesTimbrees(Dossier $dossier): array
    {
        return \App\Support\DocumentsVente::concerne($dossier->typeActe?->code)
            ? self::CATEGORIES_TIMBREES_VENTE
            : self::CATEGORIES_TIMBREES;
    }

    /** @return \Illuminate\Support\Collection<int, DocumentFichier> */
    private function actesTimbres(Dossier $dossier)
    {
        return $dossier->documents()
            ->whereIn('categorie', $this->categoriesTimbrees($dossier))
            ->get()
            ->filter(fn (DocumentFichier $d) => $d->versionActuelle?->chemin_fichier);
    }

    /**
     * Le convertisseur configuré répond-il ? Une seule règle, lue par la note et par
     * `actes:verifier-conversion`.
     */
    public function convertisseurRepond(): bool
    {
        $binaire = trim((string) config('actes.conversion_pdf.binaire'));

        if ($binaire === '') {
            return false;
        }

        try {
            $process = $this->processus([$binaire, '--version']);
            $process->setTimeout(30);
            $process->run();

            return $process->isSuccessful();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Un processus LibreOffice, avec **tout** l'environnement du processus PHP.
     *
     * ⚠️ Sans `setEnv(getenv())`, Symfony Process ne transmet sous Windows que les variables de
     * `getenv()` dont le nom figure aussi dans `$_SERVER`. En console, `$_SERVER` contient tout
     * l'environnement : rien ne se perd, et `actes:verifier-conversion` réussit. Sous le serveur
     * web, une fois Laravel démarré, `$_SERVER` porte les variables du `.env` mais ni
     * `SystemRoot`, ni `TEMP`, ni `USERPROFILE` : LibreOffice partait sans elles, tournait
     * quarante secondes et sortait en code 1, sans un mot (2026-12-17). La commande de
     * vérification ne pouvait donc pas voir la panne — elle ne se produit que dans une requête.
     */
    private function processus(array $commande): Process
    {
        return new Process($commande, null, getenv());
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
        $chemin = Storage::disk('public')->path($acte->versionActuelle->chemin_fichier);

        // Un acte déposé en PDF se compte tel quel : le convertir échouait, et ôtait le total entier.
        return strtolower(pathinfo($chemin, PATHINFO_EXTENSION)) === 'pdf'
            ? (is_file($chemin) ? $this->compterPdf($chemin) : null)
            : $this->pagesDuFichier($chemin);
    }

    /**
     * Pages déjà comptées, par empreinte du fichier, le temps du processus.
     *
     * La génération compte les statuts et la DNSV pour écrire « SUR … PAGES » (décision #190) ;
     * l'entrée en Édition les recompte ensuite pour la note, dans la même requête. Une conversion
     * coûte 20 à 48 s : la seconde ne doit pas la refaire.
     *
     * @var array<string, int>
     */
    private static array $dejaComptes = [];

    /** Retient le nombre de pages d'un fichier que l'on vient d'écrire en le connaissant. */
    public function memoriser(string $chemin, int $pages): void
    {
        if (is_file($chemin)) {
            self::$dejaComptes[sha1_file($chemin)] = $pages;
        }
    }

    /** Le nombre de pages d'un .docx, par son chemin absolu — null si la conversion échoue. */
    public function pagesDuFichier(string $source): ?int
    {
        if (! is_file($source) || ! $this->convertisseurDisponible()) {
            return null;
        }

        $empreinte = sha1_file($source);
        // Gardé aussi d'une requête à l'autre : recompter après chaque dépôt ne doit convertir que
        // l'acte qui a changé.
        $retenu = self::$dejaComptes[$empreinte] ?? \Illuminate\Support\Facades\Cache::get("pages-acte:{$empreinte}");
        if ($retenu !== null) {
            return self::$dejaComptes[$empreinte] = (int) $retenu;
        }

        $sortie = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ayelama-pages-' . bin2hex(random_bytes(6));

        if (! @mkdir($sortie, 0700, true) && ! is_dir($sortie)) {
            return null;
        }

        try {
            $pdf = $this->sousVerrou(fn () => $this->convertirAvecProfil($source, $sortie));
            $pages = $pdf === null ? null : $this->compterPdf($pdf);
            if ($pages !== null) {
                self::$dejaComptes[$empreinte] = $pages;
                \Illuminate\Support\Facades\Cache::put("pages-acte:{$empreinte}", $pages, now()->addDays(90));
            }

            return $pages;
        } finally {
            $this->effacer($sortie);
        }
    }

    /**
     * Le PDF d'un classeur, en mémoire ; `null` si la conversion échoue.
     *
     * Dans un profil **à part**, réglé en français : les cellules de l'étude s'écrivent « 57 500 000 »
     * en français et « 57,500,000 » en anglais, selon la langue de LibreOffice — celle du serveur, donc.
     * Le profil des actes n'est pas touché : sa pagination a été vérifiée.
     */
    public function classeurEnPdf(string $source): ?string
    {
        if (! is_file($source) || ! $this->convertisseurDisponible()) {
            return null;
        }
        $sortie = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ayelama-classeur-' . bin2hex(random_bytes(6));
        if (! @mkdir($sortie, 0700, true) && ! is_dir($sortie)) {
            return null;
        }

        try {
            $profil = $this->dossierProfil() . '-fr';
            $pdf = $this->sousVerrou(function () use ($source, $sortie, $profil) {
                $this->preparerProfilFrancais($profil);
                $pdf = $this->convertir($source, $sortie, $profil);
                if ($pdf === null && is_dir($profil)) {
                    $this->effacer($profil);
                    $this->preparerProfilFrancais($profil);
                    $pdf = $this->convertir($source, $sortie, $profil);
                }

                return $pdf;
            });

            return $pdf === null ? null : (file_get_contents($pdf) ?: null);
        } finally {
            $this->effacer($sortie);
        }
    }

    private function preparerProfilFrancais(string $profil): void
    {
        $fichier = "{$profil}/user/registrymodifications.xcu";
        if (is_file($fichier) || (! @mkdir(dirname($fichier), 0700, true) && ! is_dir(dirname($fichier)))) {
            return;
        }
        file_put_contents($fichier, '<?xml version="1.0" encoding="UTF-8"?>'
            . '<oor:items xmlns:oor="http://openoffice.org/2001/registry" xmlns:xs="http://www.w3.org/2001/XMLSchema" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<item oor:path="/org.openoffice.Setup/L10N"><prop oor:name="ooSetupSystemLocale" oor:op="fuse"><value>fr-FR</value></prop></item>'
            . '</oor:items>');
    }

    /**
     * Le profil LibreOffice **partagé**, qui survit d'une conversion à l'autre (décision #184).
     *
     * Jusqu'au 2026-12-17, chaque conversion recevait un profil neuf, effacé ensuite. Mesuré ce
     * jour-là sur le poste de l'étude : **48 s** pour convertir les statuts avec un profil neuf,
     * **20 s** avec un profil déjà initialisé — l'essentiel du temps passait à créer le profil
     * (inscription des extensions livrées), à refaire pour chaque acte. Un recalcul de note
     * convertissant statuts et DNSV prenait près de deux minutes.
     *
     * Le prix : deux LibreOffice ne doivent pas écrire en même temps dans le même profil. D'où
     * le verrou de {@see sousVerrou()}.
     */
    private function dossierProfil(): string
    {
        return rtrim((string) config('actes.conversion_pdf.profil'), '/\\');
    }

    /**
     * Convertit avec le profil partagé ; s'il échoue, **le refait une fois à neuf**.
     *
     * Un profil qui dure peut se corrompre — un LibreOffice tué en pleine écriture, une mise à
     * jour du logiciel — et toutes les conversions suivantes échoueraient alors, sans fin. Un
     * échec sur un profil **existant** le fait donc effacer, puis l'acte est retenté. Un échec sur
     * un profil neuf est un vrai échec : on ne recommence pas.
     *
     * Éprouvé le 2026-12-17 en remplaçant `user/` par un fichier : le profil a été refait et les
     * 12 pages retrouvées. ⚠️ Mais LibreOffice ne **sort** pas sur un profil corrompu, il attend :
     * l'incident coûte donc un `timeout` entier (120 s) avant que la réparation ne commence.
     *
     * @return string|null le chemin du PDF produit
     */
    private function convertirAvecProfil(string $source, string $sortie): ?string
    {
        $profil  = $this->dossierProfil();
        $existait = is_dir($profil);

        $pdf = $this->convertir($source, $sortie, $profil);

        if ($pdf === null && $existait) {
            Log::info('Profil LibreOffice effacé après un échec, conversion retentée', [
                'acte' => basename($source),
            ]);
            $this->effacer($profil);
            $pdf = $this->convertir($source, $sortie, $profil);
        }

        return $pdf;
    }

    /**
     * Exécute une conversion en tenant le verrou du profil partagé.
     *
     * `flock` plutôt qu'un verrou de cache : il tient entre processus quel que soit le pilote de
     * cache, et le système le relâche de lui-même si PHP meurt — pas de verrou orphelin à
     * attendre. On n'attend pas indéfiniment : au-delà du délai d'une conversion, la quantité
     * reste « non comptée » et se retente au recalcul suivant (décision #183).
     */
    private function sousVerrou(callable $conversion): ?string
    {
        $dossier = dirname($this->dossierProfil());

        if (! @mkdir($dossier, 0700, true) && ! is_dir($dossier)) {
            Log::warning('Conversion en PDF impossible : dossier du profil non inscriptible', ['dossier' => $dossier]);

            return null;
        }

        $verrou = @fopen($dossier . DIRECTORY_SEPARATOR . 'conversion.lock', 'c');

        if ($verrou === false) {
            Log::warning('Conversion en PDF impossible : verrou du profil inaccessible', ['dossier' => $dossier]);

            return null;
        }

        $limite = microtime(true) + (float) config('actes.conversion_pdf.timeout');

        try {
            while (! flock($verrou, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $limite) {
                    Log::warning('Conversion en PDF abandonnée : une autre conversion tient le profil');

                    return null;
                }

                usleep(250_000);
            }

            return $conversion();
        } finally {
            flock($verrou, LOCK_UN);
            fclose($verrou);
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
    private function convertir(string $source, string $sortie, string $profil): ?string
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
         * On lui donne donc un profil dans `storage/`, que le serveur web peut écrire. Il est
         * partagé entre conversions (voir dossierProfil()) ; il n'était, jusqu'au 2026-12-17,
         * propre qu'à une seule.
         *
         * `--norestore` : ne pas tenter de « récupérer » un document d'une session morte.
         * `--nolockcheck` : un LibreOffice tué laisse un `.lock` dans le profil ; sans cette
         * option, le suivant attendrait une réponse à une boîte de dialogue que personne ne voit.
         * C'est le verrou de sousVerrou(), et non celui de LibreOffice, qui sépare les conversions.
         */

        /*
         * `file:///` puis le chemin sans sa barre initiale. L'ancienne forme, `file://` + chemin,
         * ne tenait que sous Linux, où le chemin commence par `/` : sous Windows elle donnait
         * `file://C:/Users/…`, où `C:` est lu comme un **nom d'hôte**. LibreOffice ne trouvait
         * pas son profil et la conversion échouait sur le poste de développement (2026-12-17),
         * alors que la même commande, tapée à la main avec `file:///C:/…`, réussissait.
         */
        $url = 'file:///' . ltrim(str_replace(DIRECTORY_SEPARATOR, '/', $profil), '/');

        $process = $this->processus([
            config('actes.conversion_pdf.binaire'),
            '-env:UserInstallation=' . $url,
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
            // Code de sortie et sorties à part : le message de l'exception commence par la ligne
            // de commande entière, qui remplissait à elle seule les 300 caractères retenus — la
            // cause de l'échec n'apparaissait jamais.
            Log::warning('Conversion en PDF impossible', [
                'acte'   => basename($source),
                'code'   => $process->getExitCode(),
                'sortie' => mb_substr(trim($process->getErrorOutput() . "\n" . $process->getOutput()), 0, 500),
                // Sans code (binaire introuvable, délai dépassé), seule l'exception dit pourquoi.
                'erreur' => $process->getExitCode() === null ? mb_substr($e->getMessage(), 0, 300) : null,
            ]);

            return null;
        }

        $produits = glob($sortie . DIRECTORY_SEPARATOR . '*.pdf') ?: [];

        return $produits[0] ?? null;
    }
}
