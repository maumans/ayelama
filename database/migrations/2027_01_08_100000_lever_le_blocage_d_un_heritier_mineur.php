<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Vente par des héritiers (2026-12-30) : la décision du notaire sur les mineurs, avec son motif et les personnes visées. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dossiers', fn (Blueprint $table) => $table->json('mineurs_autorises')->nullable());
    }

    public function down(): void
    {
        Schema::table('dossiers', fn (Blueprint $table) => $table->dropColumn('mineurs_autorises'));
    }
};
