<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Statuts mis à jour : les articles à reprendre à la main, et qui a confirmé l'avoir fait (2026-12-30).
 *
 * Vide sur les documents existants : rien n'a été contrôlé pour eux, et un dossier déjà certifié ne se
 * retrouve pas bloqué. Un document refait depuis est contrôlé.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_fichiers', function (Blueprint $table) {
            $table->json('articles_a_reprendre')->nullable();
            $table->timestamp('articles_repris_at')->nullable();
            $table->foreignId('articles_repris_par_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('document_fichiers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('articles_repris_par_id');
            $table->dropColumn(['articles_a_reprendre', 'articles_repris_at']);
        });
    }
};
