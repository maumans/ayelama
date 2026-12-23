<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * « Ce dossier n'a pas abouti » (décision #199, 2026-12-23).
 *
 * Quatre colonnes et non une étape de plus : `etape` continue de dire **où** le dossier s'est arrêté,
 * ce qui permet de le rouvrir exactement là, et évite d'insérer un cas dans l'ordre du workflow.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            $table->timestamp('non_abouti_at')->nullable()->index();
            $table->string('non_abouti_motif', 40)->nullable();
            $table->text('non_abouti_precision')->nullable();
            $table->foreignId('non_abouti_par_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            $table->dropForeign(['non_abouti_par_id']);
            $table->dropIndex(['non_abouti_at']);
        });
        Schema::table('dossiers', function (Blueprint $table) {
            $table->dropColumn(['non_abouti_at', 'non_abouti_motif', 'non_abouti_precision', 'non_abouti_par_id']);
        });
    }
};
