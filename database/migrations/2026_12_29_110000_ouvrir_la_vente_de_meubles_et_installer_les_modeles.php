<?php

use App\Enums\CategorieActe;
use App\Models\ModeleActe;
use App\Models\Setting;
use App\Models\TypeActe;
use Database\Seeders\BaremeSeeder;
use Database\Seeders\ModelesVenteSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Ouvre « Vente de biens meubles » (`VTE-MEU`) et installe les modèles de vente remis le 2026-12-28.
 *
 * Aucun modèle présent n'est remplacé, désactivé ni activé : voir {@see ModelesVenteSeeder}. Seul le
 * **type** des modèles de vente avec titre foncier déjà chargés est précisé, pour qu'ils puissent
 * être choisis ; l'ancien type est gardé et rendu par `down()`.
 */
return new class extends Migration
{
    private const ANCIENS_TYPES = 'vente_anciens_types_modeles';

    /** Ce que `down()` a éteint : relancer la migration doit le rallumer, et cela seulement. */
    private const ETEINTS = 'vente_modeles_eteints';

    public function up(): void
    {
        $type = TypeActe::firstOrCreate(['code' => 'VTE-MEU'], [
            'categorie'         => CategorieActe::Vente,
            'label'             => 'Vente de biens meubles',
            'prefixe_reference' => 'VTE',
            'delai_jours'       => 21,
            'description'       => 'Acte authentique de vente de biens meubles (outils, matériel, mobilier)',
        ]);
        $type->update(['actif' => true]);
        BaremeSeeder::poserGrilleVenteMeubles($type->id);

        if ($anciens = ModelesVenteSeeder::installer()) {
            Setting::set(self::ANCIENS_TYPES, json_encode($anciens));
        }

        ModeleActe::whereIn('id', json_decode(Setting::get(self::ETEINTS, '[]'), true))->update(['est_actif' => true]);
        Setting::where('key', self::ETEINTS)->delete();
    }

    /** Désactivés, pas supprimés : un dossier peut déjà porter le type, un acte son modèle. */
    public function down(): void
    {
        foreach (json_decode(Setting::get(self::ANCIENS_TYPES, '[]'), true) as $id => $ancien) {
            if ($modele = ModeleActe::find($id)) {
                $modele->update(['type_document' => $ancien]);
                $modele->definirRoles([$ancien]);
            }
        }
        Setting::where('key', self::ANCIENS_TYPES)->delete();

        $actifs = ModeleActe::whereIn('chemin_fichier', ModelesVenteSeeder::destinations())->where('est_actif', true)->pluck('id');
        Setting::set(self::ETEINTS, $actifs->toJson());
        ModeleActe::whereIn('id', $actifs)->update(['est_actif' => false]);
        TypeActe::where('code', 'VTE-MEU')->update(['actif' => false]);
    }
};
