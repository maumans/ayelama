<?php

use App\Models\Bareme;
use Database\Seeders\ReglesGestionHonorairesSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Le débours des constitutions redevient une ligne comme les autres (demandé par l'étude le
 * 2026-12-17 : « une valeur par défaut, modifiable comme les autres ; retire les complications »).
 *
 * Il suivait depuis le 2026-11-23 une grille par tranche de capital (moins de 100 M → 500 000,
 * dès 100 M → 1 000 000) et portait la mention « montant à confirmer » sur la note. Désormais :
 * `montant_fixe` = 500 000 (`ReglesGestionHonorairesSeeder::DEBOURS_PAR_DEFAUT`), plus de grille,
 * plus de mention. La valeur se change dans Paramètres → Barèmes & Taux, et sur chaque note.
 *
 * ⚠️ **Seuls les barèmes encore sur la grille** sont touchés : un débours dont l'étude aurait
 * déjà fixé le montant à la main garde sa valeur. Les notes déjà établies ne bougent pas — une
 * proforma le reprendra à son prochain recalcul, une note émise garde ce qui a été facturé.
 *
 * Idempotente : une fois la grille vidée, plus rien ne correspond.
 */
return new class extends Migration
{
    public function up(): void
    {
        Bareme::where('libelle', 'Débours')
            ->whereNotNull('tranches')
            ->update([
                'tranches'     => null,
                'montant_fixe' => ReglesGestionHonorairesSeeder::DEBOURS_PAR_DEFAUT,
                'base_calcul'  => 'montant_fixe',
                'a_confirmer'  => false,
                'description'  => 'Débours (valeur par défaut, modifiable sur la note).',
            ]);
    }

    /** Pas de retour à la grille : l'étude l'a retirée. */
    public function down(): void
    {
    }
};
