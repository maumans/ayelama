<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Le numéro de l'étude sur les actes — « MAB/2026/0001 » (décision #198, 2026-12-23).
 *
 * Trois choses : des initiales **uniques** par utilisateur, le numéro porté par le document, et un
 * compteur par personne et par an.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->libererLesInitialesEnDouble();

        Schema::table('users', function (Blueprint $table) {
            // 4 en base contre 5 dans la validation : cinq lettres passaient le contrôle et
            // échouaient à l'écriture.
            $table->string('initiales', 5)->nullable()->change();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->unique('initiales');
        });

        Schema::table('document_fichiers', function (Blueprint $table) {
            // Le numéro complet est **écrit**, pas recomposé : une personne qui change d'initiales
            // ne doit pas changer les numéros déjà apposés. L'unicité en base est le dernier filet.
            $table->string('numero_etude', 40)->nullable()->unique();
            // `restrict` : supprimer un compte effacerait la réponse à « qui a généré cet acte ».
            $table->foreignId('numero_etude_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('numero_etude_annee')->nullable();
            // Le fichier courant porte-t-il ce numéro ? Faux pour un PDF ou un scan, qu'on ne
            // modifie pas : l'écran demande alors de le porter à la main.
            $table->boolean('numero_etude_appose')->default(false);
            $table->index(['numero_etude_user_id', 'numero_etude_annee']);
        });

        // Un compteur, et non `max() + 1` sur les documents : un acte supprimé rendrait son numéro
        // au suivant, et deux passages simultanés liraient le même maximum.
        Schema::create('compteurs_actes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('annee');
            $table->unsignedInteger('dernier')->default(0);
            $table->unique(['user_id', 'annee']);
        });
    }

    /**
     * Met les initiales en capitales et retire les doublons **sans en inventer** : le compte le plus
     * ancien garde les siennes, les autres repassent à vide, affichés « À renseigner » dans
     * Paramètres > Utilisateurs. Mesuré le 2026-12-23 sur la base locale : 7 valeurs distinctes,
     * 1 vide, aucun doublon. La base de production n'a pas été mesurée.
     */
    private function libererLesInitialesEnDouble(): void
    {
        $vues = [];

        foreach (DB::table('users')->whereNotNull('initiales')->orderBy('id')->get(['id', 'initiales']) as $user) {
            $initiales = mb_strtoupper(trim($user->initiales));

            if ($initiales === '' || isset($vues[$initiales])) {
                if ($initiales !== '') {
                    Log::warning("Initiales « {$initiales} » en double : retirées du compte n° {$user->id}, à ressaisir dans Paramètres > Utilisateurs.");
                }
                $initiales = null;
            } else {
                $vues[$initiales] = true;
            }

            if ($initiales !== $user->initiales) {
                DB::table('users')->where('id', $user->id)->update(['initiales' => $initiales]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('compteurs_actes');

        Schema::table('document_fichiers', function (Blueprint $table) {
            $table->dropForeign(['numero_etude_user_id']);
            $table->dropIndex(['numero_etude_user_id', 'numero_etude_annee']);
            $table->dropUnique(['numero_etude']);
        });
        Schema::table('document_fichiers', function (Blueprint $table) {
            $table->dropColumn(['numero_etude', 'numero_etude_user_id', 'numero_etude_annee', 'numero_etude_appose']);
        });

        // La longueur reste à 5 : la ramener à 4 tronquerait des initiales saisies depuis.
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['initiales']);
        });
    }
};
