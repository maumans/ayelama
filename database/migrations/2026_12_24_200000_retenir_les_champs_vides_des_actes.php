<?php

use App\Support\ChampsVides;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Les champs laissés vides par chaque version d'acte, et la reprise des actes déjà produits depuis
 * l'historique du dossier, qui les énumérait dans `meta.champs_manquants`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_versions', function (Blueprint $table) {
            $table->json('champs_vides')->nullable();
        });

        DB::table('journal_activites')->where('action', 'like', '%faute de donnée%')->orderBy('id')
            ->each(function (object $entree) {
                $meta = json_decode((string) $entree->meta, true);
                if (empty($meta['champs_manquants']) || empty($meta['document'])) {
                    return;
                }

                // Le journal est écrit juste avant la version : on ne reprend que celle-là, sans quoi un
                // acte refait depuis, complet, hériterait des trous de son premier jet.
                $debut = Carbon::parse($entree->created_at);
                $version = DB::table('document_versions as v')
                    ->join('document_fichiers as d', 'd.id', '=', 'v.document_fichier_id')
                    ->where('d.documentable_type', \App\Models\Dossier::class)
                    ->where('d.documentable_id', $entree->dossier_id)
                    ->where('v.source', 'genere')
                    ->whereBetween('v.created_at', [$debut, $debut->copy()->addMinutes(2)])
                    ->orderBy('v.id')
                    ->get(['v.id', 'd.nom'])
                    ->first(fn (object $v) => Str::slug($v->nom) === $meta['document']);

                if ($version && ($vides = ChampsVides::retenir($meta['champs_manquants'])) !== []) {
                    DB::table('document_versions')->where('id', $version->id)->update(['champs_vides' => json_encode($vides)]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('document_versions', fn (Blueprint $table) => $table->dropColumn('champs_vides'));
    }
};
