<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Un dossier de test ne prend aucun numéro à l'étude (2026-12-30). Aucun dossier existant n'est marqué. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dossiers', fn (Blueprint $table) => $table->boolean('est_test')->default(false));
    }

    public function down(): void
    {
        Schema::table('dossiers', fn (Blueprint $table) => $table->dropColumn('est_test'));
    }
};
