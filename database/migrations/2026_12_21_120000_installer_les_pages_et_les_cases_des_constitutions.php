<?php

use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Installe les dix-neuf gabarits de constitution retouchés le 2026-12-21 (décision #190), sur les
 * retours de l'étude après ses premiers actes SA en production, appliqués aux cinq formes :
 *
 * - statuts et DNSV : « DONT ACTE EN MINUTE SUR ${acte.nb_pages_lettres} (${acte.nb_pages}) PAGES »,
 *   que le moteur remplit du nombre de pages compté (pointillés jusque-là, en dur) ;
 * - RCCM (formulaire Mo) : les cases « Déclaration de constitution de personne morale »,
 *   « Origine : Création » et « Demande d'immatriculation au R.C.C.M. » cochées d'office ;
 *   et, avec le Mo Bis SA, l'année du jour (`${acte.annee}`) au lieu de « 2026 » en dur (#191) ;
 * - SA (#191) : les PV de l'AG constitutive et du premier CA, la feuille de présence du CA et
 *   l'article 7 des statuts écrivent ce qui se dérive ou se saisit dans la carte « Assemblée
 *   constitutive et premier Conseil » (dates, heures, bureau, mandats), pointillés à défaut.
 *
 * Gabarits retouchés par `tools/baliser-word/mentions-constitution.py`. Remplace le fichier de tout
 * modèle qui sert `modeles/societe/<fichier>` (l'ancien archivé dans
 * `modeles-archives/2026-12-21-mentions/`) et lui donne sa version. Bruyante : une forme dont un
 * de ces fichiers n'a aucun modèle fait échouer — la réconciliation du 2026-12-10 les a rattachés.
 * Idempotente. Sans effet sur une base neuve, que le seeder garnit. Les actes déjà produits ne
 * changent pas.
 */
return new class extends Migration
{
    /** fichier => [dossier source sous `Documents reçus/`, version] */
    private const GABARITS = [
        'statuts-sarlu.docx' => ['Modèles finaux 2026-11/SARLU', '2.2'],
        'dnsv-sarlu.docx'    => ['Modèles finaux 2026-11/SARLU', '2.2'],
        'rccm-sarlu.docx'    => ['Modèles finaux 2026-11/SARLU', '2.2'],
        'statuts-sarl.docx'  => ['Modèles finaux 2026-11/SARL', '2.2'],
        'dnsv-sarl.docx'     => ['Modèles finaux 2026-11/SARL', '2.2'],
        'rccm-sarl.docx'     => ['Modèles finaux 2026-11/SARL', '2.2'],
        'statuts-sas.docx'   => ['Modèles finaux 2026-12/SAS', '2.3'],
        'dnsv-sas.docx'      => ['Modèles finaux 2026-12/SAS', '2.2'],
        'rccm-sas.docx'      => ['Modèles finaux 2026-12/SAS', '2.2'],
        'statuts-sasu.docx'  => ['Modèles finaux 2026-12/SASU', '2.2'],
        'dnsv-sasu.docx'     => ['Modèles finaux 2026-12/SASU', '2.2'],
        'rccm-sasu.docx'     => ['Modèles finaux 2026-12/SASU', '2.2'],
        'statuts-sa.docx'    => ['Modèles finaux 2026-12/SA', '2.1'],
        'dnsv-sa.docx'       => ['Modèles finaux 2026-12/SA', '2.1'],
        'rccm-sa.docx'       => ['Modèles finaux 2026-12/SA', '2.1'],
        'rccm-bis-sa.docx'   => ['Modèles finaux 2026-12/SA', '2.1'],
        'pv-ag-sa.docx'      => ['Modèles finaux 2026-12/SA', '2.1'],
        'pv-ca-sa.docx'      => ['Modèles finaux 2026-12/SA', '2.1'],
        'feuille-presence-ca-sa.docx' => ['Modèles finaux 2026-12/SA', '2.1'],
    ];

    public function up(): void
    {
        if (! TypeActe::whereIn('code', ['SOC-SARLU', 'SOC-SARL', 'SOC-SAS', 'SOC-SASU', 'SOC-SA'])->exists()) {
            return;
        }

        $disque = Storage::disk('local');

        foreach (self::GABARITS as $fichier => [$dossier, $version]) {
            $source = base_path("Documents reçus/{$dossier}/{$fichier}");
            if (! is_file($source)) {
                throw new RuntimeException("Gabarit source introuvable : {$source}.");
            }

            $destination = "modeles/societe/{$fichier}";
            $modeles = ModeleActe::where('chemin_fichier', $destination)->get();
            if ($modeles->isEmpty()) {
                throw new RuntimeException("Aucun modèle ne sert {$destination} : la base n'est pas celle attendue.");
            }

            $contenu = file_get_contents($source);
            if ($disque->exists($destination) && $disque->get($destination) !== $contenu) {
                $archive = "modeles-archives/2026-12-21-mentions/{$fichier}";
                if (! $disque->exists($archive)) {
                    $disque->put($archive, $disque->get($destination));
                }
            }
            $disque->put($destination, $contenu);

            foreach ($modeles as $modele) {
                $modele->forceFill(['version' => $version])->save();
            }
        }
    }

    public function down(): void
    {
    }
};
