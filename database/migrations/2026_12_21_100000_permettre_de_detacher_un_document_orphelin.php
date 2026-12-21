<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un document peut être **détaché** de son propriétaire sans être supprimé (décision #188).
 *
 * Pourquoi (2026-12-21, production) : `document_fichiers` désigne son propriétaire par un couple
 * `documentable_type` / `documentable_id`, sans clé étrangère. Des dossiers retirés de la base hors
 * de l'application ont laissé 99 documents derrière eux ; la numérotation repartie de bas, les
 * nouveaux dossiers SOC-2026-0010 et SOC-2026-0011 ont **hérité** des documents des anciens
 * SOC-2026-0006 et SOC-2026-0007 (« RCCM SARLU », « Statuts mis à jour » sur une SA). Les parties,
 * formalités et sociétés y sont exposées de la même façon — le passeport d'un client sur la partie
 * d'un autre.
 *
 * Détacher, c'est mettre `documentable_id` à 0 — aucun propriétaire n'a ce numéro — en gardant
 * l'origine (`detache_de` : « App\Models\Dossier#11 ») et la date (`detache_le`). La ligne, ses
 * versions et son fichier restent : rien n'est perdu, et un rattachement se refait à la main.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_fichiers', function (Blueprint $table) {
            $table->string('detache_de')->nullable();
            $table->timestamp('detache_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('document_fichiers', function (Blueprint $table) {
            $table->dropColumn(['detache_de', 'detache_le']);
        });
    }
};
