<?php

use App\Models\ModeleActe;
use App\Models\ModeleActeRattachement;
use App\Models\Setting;
use Database\Seeders\ModelesVenteSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Vente avec titre foncier : une version par nature de vendeur et d'acheteur, les pointillés fixes
 * devenus des champs, et les annexes en service (corrections du 2026-12-29).
 *
 * Rien n'est supprimé ni écrasé : les anciens modèles sont éteints, leurs fichiers restent, et
 * `down()` les rallume.
 */
return new class extends Migration
{
    private const FAIT = 'vente_titre_foncier_remplacement';

    public function up(): void
    {
        Setting::set(self::FAIT, json_encode(ModelesVenteSeeder::remplacerAvecTitre()));
    }

    public function down(): void
    {
        $fait = json_decode(Setting::get(self::FAIT, '{}'), true) ?: [];
        ModeleActe::whereIn('id', $fait['installes'] ?? [])->update(['est_actif' => false]);
        ModeleActe::whereIn('id', $fait['eteints'] ?? [])->update(['est_actif' => true]);
        foreach ($fait['detaches'] ?? [] as $rattachement) {
            ModeleActeRattachement::firstOrCreate($rattachement);
        }
        Setting::where('key', self::FAIT)->delete();
    }
};
