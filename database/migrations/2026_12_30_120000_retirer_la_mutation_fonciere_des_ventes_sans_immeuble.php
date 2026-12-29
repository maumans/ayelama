<?php

use App\Models\Bareme;
use App\Models\Setting;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;

/**
 * Un véhicule et un fonds de commerce n'ont pas de titre foncier : pas de mutation foncière, ni en
 * formalité ni en proforma (module Vente, lot 5). Désactivée, jamais supprimée ; les formalités et
 * les factures déjà créées ne bougent pas. Version pour une installation neuve :
 * `ReglesGestionHonorairesSeeder::CONTREDITS`.
 */
return new class extends Migration
{
    private const MEMOIRE = 'migration_2026_12_30_120000';

    private const MOTIF = "Désactivé le 2026-12-29 : un fonds de commerce ou un véhicule n'a pas de titre foncier à muter.";

    public function up(): void
    {
        $baremes = Bareme::whereIn('type_acte_id', TypeActe::whereIn('code', ['VTE-FDS', 'VTE-VEH'])->pluck('id'))
            ->where('libelle', 'Frais de mutation Conservation Foncière')->where('actif', true)->get();

        // De quoi rendre exactement l'état d'avant : seuls ceux-ci seront réactivés.
        Setting::set(self::MEMOIRE, $baremes->mapWithKeys(fn (Bareme $b) => [$b->id => [$b->source, (bool) $b->a_confirmer]])->toJson());
        Bareme::whereIn('id', $baremes->pluck('id'))->update(['actif' => false, 'source' => self::MOTIF, 'a_confirmer' => false]);
    }

    public function down(): void
    {
        foreach (json_decode(Setting::get(self::MEMOIRE, '[]'), true) as $id => [$source, $aConfirmer]) {
            Bareme::whereKey($id)->update(['actif' => true, 'source' => $source, 'a_confirmer' => $aConfirmer]);
        }
        Setting::where('key', self::MEMOIRE)->delete();
    }
};
