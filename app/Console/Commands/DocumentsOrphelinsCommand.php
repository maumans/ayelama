<?php

namespace App\Console\Commands;

use App\Support\DocumentsOrphelins;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Repère — et, sur demande, détache — les documents hérités d'un propriétaire disparu (décision #188).
 *
 *     php artisan documents:orphelins             # liste, ne change rien
 *     php artisan documents:orphelins --detacher  # détache, sans rien supprimer
 *
 * Rapporte aussi, sans y toucher, les lignes des tables liées aux dossiers (`dossier_id`) dont le
 * dossier n'existe plus ou est plus récent qu'elles : une suppression faite hors de l'application,
 * clés étrangères désactivées, aurait pu les laisser derrière elle comme les documents.
 */
class DocumentsOrphelinsCommand extends Command
{
    protected $signature = 'documents:orphelins {--detacher : Détacher les documents repérés (sans les supprimer)}';

    protected $description = 'Repère les documents hérités d’un dossier, d’une partie, d’une formalité ou d’une société disparus';

    public function handle(): int
    {
        $trouves = DocumentsOrphelins::reperer();

        if ($trouves === []) {
            $this->info('Aucun document orphelin.');
        } else {
            $this->table(
                ['#', 'Document', 'Propriétaire actuel', 'Créé le', 'Raison'],
                array_map(fn ($t) => [
                    $t['document']->id,
                    mb_strimwidth($t['document']->nom, 0, 45, '…'),
                    class_basename($t['document']->documentable_type) . '#' . $t['document']->documentable_id,
                    $t['document']->created_at,
                    $t['raison'],
                ], $trouves),
            );
            $this->line(count($trouves) . ' document(s) orphelin(s).');
        }

        $this->rapporterLesTablesDesDossiers();

        if ($trouves === [] || ! $this->option('detacher')) {
            if ($trouves !== []) {
                $this->warn('Rien n’a été modifié. Relancez avec --detacher pour les détacher (aucune suppression).');
            }

            return self::SUCCESS;
        }

        DB::transaction(function () use ($trouves) {
            foreach ($trouves as $t) {
                DocumentsOrphelins::detacher($t['document'], $t['raison']);
            }
        });
        $this->info(count($trouves) . ' document(s) détaché(s). Leur origine est dans la colonne detache_de.');

        return self::SUCCESS;
    }

    private function rapporterLesTablesDesDossiers(): void
    {
        $lignes = [];
        // Le schéma courant seulement : sans argument, MySQL rend les tables de toutes les bases.
        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), false) as $nom) {
            if ($nom === 'dossiers' || ! Schema::hasColumn($nom, 'dossier_id')) {
                continue;
            }

            $disparus = DB::table($nom)
                ->whereNotNull("{$nom}.dossier_id")
                ->whereNotExists(fn ($q) => $q->from('dossiers')->whereColumn('dossiers.id', "{$nom}.dossier_id"))
                ->count();

            $anterieurs = Schema::hasColumn($nom, 'created_at')
                ? DB::table($nom)->join('dossiers', 'dossiers.id', '=', "{$nom}.dossier_id")
                    ->whereColumn("{$nom}.created_at", '<', 'dossiers.created_at')->count()
                : 0;

            if ($disparus || $anterieurs) {
                $lignes[] = [$nom, $disparus, $anterieurs];
            }
        }

        if ($lignes === []) {
            $this->info('Tables liées aux dossiers : aucune ligne orpheline.');

            return;
        }

        $this->warn('Tables liées aux dossiers — lignes à examiner (non modifiées) :');
        $this->table(['Table', 'Dossier disparu', 'Plus ancienne que son dossier'], $lignes);
    }
}
