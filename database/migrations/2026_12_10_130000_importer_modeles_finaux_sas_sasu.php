<?php

use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Installe les gabarits SAS et SASU balisés sur les dossiers finaux de l'étude.
 *
 * L'étude a remis le 2026-12-10 deux dossiers réels complets — SAMEN WERK (SASU) et SAPHIR 360
 * (SAS) — balisés le même jour par `tools/baliser-word/` (sessions 3 et 4 du plan
 * `docs/kit-modeles/09`, décisions #171 et #172). Six actes par forme ; pas de page de garde,
 * celles de constitution ne sont plus générées (#166).
 *
 * Avant : SAS et SASU servaient chacune 2 gabarits actifs sur 6 — l'attestation et la DNSV
 * balisées en juillet sur d'anciens formulaires (« M. », dates brutes, objet social d'un bloc) —
 * et aucune insertion, la leur ayant été supprimée le 2026-12-02. Après : 6 sur 6.
 *
 * Les fichiers remplacés sont archivés dans `modeles-archives/2026-12-10/` avant d'être écrasés :
 * ils portent le même nom que les nouveaux.
 *
 * ⚠️ **Bruyante**, comme `rendre_son_insertion_a_chaque_forme` : sur une base réelle, un gabarit
 * source introuvable fait échouer la migration — celle du 2026-11-20 sautait en silence ce
 * qu'elle ne trouvait pas, et quatre gabarits n'ont jamais été générés sans que rien le dise.
 *
 * Le **nom** d'un modèle existant n'est pas touché : la régénération d'un acte retrouve son
 * gabarit par le nom (`ActesGeneratorService::regenererDocument()`).
 *
 * Idempotente. Sans effet sur une base neuve (base de test), que le seeder garnit lui-même.
 */
return new class extends Migration
{
    private const SOURCE = 'Documents reçus/Modèles finaux 2026-12';

    /** nom du modèle => [code du type d'acte, rôle, fichier] — source `SOURCE/{forme}/{fichier}`. */
    private const MODELES = [
        'Statuts SAS'                           => ['SOC-SAS', 'statuts', 'statuts-sas.docx'],
        'Attestation de dépôt du capital SAS'   => ['SOC-SAS', 'attestation', 'attestation-capital-sas.docx'],
        "Déclaration sur l'honneur SAS"         => ['SOC-SAS', 'declaration', 'declaration-honneur-sas.docx'],
        'DNSV SAS'                              => ['SOC-SAS', 'dnsv', 'dnsv-sas.docx'],
        'Insertion au JORG SAS'                 => ['SOC-SAS', 'insertion', 'insertion-sas.docx'],
        'RCCM SAS'                              => ['SOC-SAS', 'rccm', 'rccm-sas.docx'],
        'Statuts SASU'                          => ['SOC-SASU', 'statuts', 'statuts-sasu.docx'],
        'Attestation de dépôt du capital SASU'  => ['SOC-SASU', 'attestation', 'attestation-capital-sasu.docx'],
        "Déclaration sur l'honneur SASU"        => ['SOC-SASU', 'declaration', 'declaration-honneur-sasu.docx'],
        'DNSV SASU'                             => ['SOC-SASU', 'dnsv', 'dnsv-sasu.docx'],
        'Insertion au JORG SASU'                => ['SOC-SASU', 'insertion', 'insertion-sasu.docx'],
        'RCCM SASU'                             => ['SOC-SASU', 'rccm', 'rccm-sasu.docx'],
    ];

    public function up(): void
    {
        // Base neuve : les types d'acte n'y sont pas encore semés, et le seeder des modèles posera
        // lui-même les douze lignes sur ces fichiers. « Aucun modèle » n'est pas le bon signe : des
        // migrations antérieures en créent déjà trois sur une base vide (dissolution).
        if (! TypeActe::whereIn('code', ['SOC-SAS', 'SOC-SASU'])->exists()) {
            return;
        }

        foreach (self::MODELES as $nom => [$code, $role, $fichier]) {
            $forme = substr($code, 4);
            $source = base_path(self::SOURCE . "/{$forme}/{$fichier}");

            if (! is_file($source)) {
                throw new RuntimeException("Gabarit source introuvable : {$source}.");
            }

            $typeActe = TypeActe::where('code', $code)->first()
                ?? throw new RuntimeException("Type d'acte {$code} introuvable.");

            $destination = "modeles/societe/{$fichier}";
            $this->archiverSiDifferent($destination, $source);
            Storage::disk('local')->put($destination, file_get_contents($source));

            $modele = ModeleActe::firstOrNew(['nom' => $nom]);
            $modele->fill([
                'type_document'   => $role,
                'chemin_fichier'  => $destination,
                'version'         => '2.0',
                'est_actif'       => true,
                'applicable_tous' => false,
            ])->save();

            $modele->definirRoles([$role]);

            // Un gabarit de constitution ne sert que sa forme (`ModeleActe::rattachementsEtrangers()`).
            // Les rattachements existants sont conservés s'ils sont légitimes — aucun aujourd'hui
            // hors de la forme, mesuré le 2026-12-10.
            if (! $modele->rattachements()->where('type_acte_id', $typeActe->id)->exists()) {
                $modele->rattachements()->create(['type_acte_id' => $typeActe->id, 'variante' => null]);
            }
        }
    }

    private function archiverSiDifferent(string $destination, string $source): void
    {
        $disque = Storage::disk('local');

        if (! $disque->exists($destination) || $disque->get($destination) === file_get_contents($source)) {
            return;
        }

        $archive = 'modeles-archives/2026-12-10/' . basename($destination);
        if (! $disque->exists($archive)) {
            $disque->put($archive, $disque->get($destination));
        }
    }

    /**
     * Pas de retour arrière automatique : les gabarits de juillet sont archivés, mais les rebrancher
     * rendrait des actes que l'étude a remplacés. Un retour se fait à la main, en connaissance de
     * cause, depuis `modeles-archives/2026-12-10/`.
     */
    public function down(): void
    {
    }
};
