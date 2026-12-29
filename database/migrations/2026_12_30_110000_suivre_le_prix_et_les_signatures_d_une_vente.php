<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module Vente, lot 5 : le prix de vente se suit à part de la facture de l'étude, chaque signataire a
 * sa date, et l'étape Formalités retient les numéros du dépôt à la Conservation foncière.
 *
 * Ces numéros et la libération des lieux sont sur le dossier et non dans le questionnaire : celui-ci
 * porte l'accord signé du client, qu'une réponse ajoutée après la signature rendrait caduc.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('versements_prix', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dossier_id')->constrained('dossiers')->cascadeOnDelete();
            $table->string('nature', 20);
            $table->decimal('montant', 15, 2);
            $table->date('date_versement');
            $table->string('moyen', 20)->nullable();
            $table->string('cheque_numero', 60)->nullable();
            $table->string('banque', 100)->nullable();
            $table->string('beneficiaire', 255)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('quittance_id')->nullable()->constrained('document_fichiers')->nullOnDelete();
            $table->foreignId('enregistre_par_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('parties', fn (Blueprint $t) => $t->date('date_signature')->nullable());
        Schema::table('dossiers', function (Blueprint $table) {
            $table->string('bordereau_numero', 60)->nullable();
            $table->string('registre_numero', 60)->nullable();
            $table->date('registre_date')->nullable();
            $table->date('liberation_constatee_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dossiers', fn (Blueprint $t) => $t->dropColumn(['bordereau_numero', 'registre_numero', 'registre_date', 'liberation_constatee_le']));
        Schema::table('parties', fn (Blueprint $t) => $t->dropColumn('date_signature'));
        Schema::dropIfExists('versements_prix');
    }
};
