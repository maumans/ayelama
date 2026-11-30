<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Donne un **ordre propre** aux lignes d'une note de frais.
 *
 * Jusqu'ici elles sortaient dans l'ordre de leur `id`, c'est-à-dire celui où `FacturationService`
 * les avait créées — lui-même l'ordre des barèmes (`->orderBy('ordre')`). Deux conséquences que
 * l'étude ne pouvait pas corriger :
 *
 *   • une ligne **ajoutée à la main** sur la note (il y a une route pour cela depuis l'origine)
 *     tombait forcément en dernier, après le total des honoraires ;
 *   • une note déjà créée gardait l'ordre des barèmes **du jour de sa création**, et rien ne
 *     permettait de la réorganiser avant de l'émettre.
 *
 * L'ordre est porté par la ligne, et non relu du barème à l'affichage : une note est un document
 * émis. Réordonner un barème ne doit pas réécrire une note déjà établie — même raison qui fait
 * qu'on ne réécrit pas un questionnaire (devbook, « référence vivante et instantané »).
 *
 * La reprise suit l'ordre existant (`id`), par note : l'affichage ne bouge pour personne.
 *
 * MySQL en développement, SQLite en test : `default(0)` et une reprise en PHP plutôt qu'une
 * fenêtre SQL, que SQLite ne sert pas de la même façon.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lignes_factures', function (Blueprint $table) {
            $table->unsignedInteger('ordre')->default(0)->after('bareme_id');
        });

        // Reprise : l'ordre d'affichage d'aujourd'hui, figé. Par paquets de notes, pour ne pas
        // charger toutes les lignes de la base d'un coup.
        DB::table('lignes_factures')
            ->select('facture_id')
            ->distinct()
            ->orderBy('facture_id')
            ->chunk(200, function ($factures) {
                foreach ($factures as $f) {
                    $lignes = DB::table('lignes_factures')
                        ->where('facture_id', $f->facture_id)
                        ->orderBy('id')
                        ->pluck('id');

                    foreach ($lignes as $rang => $id) {
                        DB::table('lignes_factures')->where('id', $id)->update(['ordre' => $rang + 1]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('lignes_factures', function (Blueprint $table) {
            $table->dropColumn('ordre');
        });
    }
};
