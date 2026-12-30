<?php

use App\Enums\TypeModificationStatutaire;
use App\Models\DocumentAttendu;
use App\Models\OperationSociete;
use App\Models\TypeActe;
use Database\Seeders\ReglesGestionDocumentsSeeder;
use Database\Seeders\ReglesGestionOperationsSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Modifications propres aux sociétés anonymes et aux succursales (2026-12-30).
 *
 * `documents_attendus` prime sur la règle écrite dès qu'une ligne existe pour le type d'acte : sans les
 * lignes de ces variantes, un changement d'administrateur n'attendrait aucun acte. Seules les nouvelles
 * variantes sont semées — ce que l'étude a réglé pour les autres ne bouge pas.
 */
return new class extends Migration
{
    private const VARIANTES = [
        'president_conseil', 'administrateur', 'directeur_general', 'administrateur_general', 'commissaire_comptes',
        'succ_representant', 'succ_siege', 'succ_denomination', 'succ_activites', 'succ_societe_mere', 'succ_fermeture',
    ];

    public function up(): void
    {
        $typeActe = TypeActe::where('code', 'SOC-MOD')->first();
        // Base neuve : les seeders posent l'ensemble.
        if (! $typeActe) {
            return;
        }

        $configure = DocumentAttendu::where('type_acte_id', $typeActe->id)->exists();

        foreach (self::VARIANTES as $variante) {
            if ($configure && DocumentAttendu::where('type_acte_id', $typeActe->id)->where('variante', $variante)->doesntExist()) {
                ReglesGestionDocumentsSeeder::reinitialiser($typeActe, $variante);
            }

            $code = TypeModificationStatutaire::from($variante)->codeOperation();
            if (OperationSociete::where('code', $code)->doesntExist()) {
                ReglesGestionOperationsSeeder::reinitialiser($code);
            }
        }
    }

    public function down(): void
    {
        $typeActe = TypeActe::where('code', 'SOC-MOD')->first();
        if ($typeActe) {
            DocumentAttendu::where('type_acte_id', $typeActe->id)->whereIn('variante', self::VARIANTES)->delete();
        }
        OperationSociete::where('type_acte_code', 'SOC-MOD')->whereIn('variante', self::VARIANTES)->delete();
    }
};
