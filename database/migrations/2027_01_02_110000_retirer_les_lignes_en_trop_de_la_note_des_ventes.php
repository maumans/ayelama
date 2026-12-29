<?php

use App\Models\Setting;
use App\Support\GrilleVente;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La note d'une vente portait les timbres et rôles deux fois, et l'APIP (corrections du 2026-12-29).
 * Aucune facture existante ne change : une proforma se met à jour par « Recalculer ».
 */
return new class extends Migration
{
    private const AVANT = 'vente_baremes_avant_correction';

    public function up(): void
    {
        Setting::set(self::AVANT, json_encode(GrilleVente::corriger()));
    }

    public function down(): void
    {
        foreach (json_decode(Setting::get(self::AVANT, '[]'), true) as $id => $valeurs) {
            DB::table('baremes')->where('id', $id)->update($valeurs);
        }
        Setting::where('key', self::AVANT)->delete();
    }
};
