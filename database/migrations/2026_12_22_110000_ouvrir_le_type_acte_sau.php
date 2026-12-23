<?php

use App\Enums\CategorieActe;
use App\Models\Bareme;
use App\Models\ModeleCourrier;
use App\Models\TypeActe;
use Database\Seeders\ReglesGestionHonorairesSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Ouvre le type d'acte « Constitution SAU » (`SOC-SAU`, décision #193, plan `docs/kit-modeles/11`)
 * sur une base existante : le type, son barème, ses courriers. Ses modèles d'actes s'installent
 * séparément (`2026_12_22_120000_…`).
 *
 * **Le barème** part de celui que l'étude a réglé pour la SA — mêmes organismes, mêmes formalités,
 * mêmes pièces — puis reçoit les montants de la note n° 288/24, remise avec les actes de SAU. Copié
 * depuis la base et non depuis les seeders, parce que l'étude modifie ses tarifs à l'écran. Rien
 * n'est touché si la SAU a déjà un barème : ce serait celui de l'étude.
 *
 * Idempotente. Sur une base neuve elle ne crée que le type, les seeders font le reste.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sau = TypeActe::updateOrCreate(['code' => 'SOC-SAU'], [
            'categorie'         => CategorieActe::Societe,
            'label'             => 'Constitution SAU',
            'prefixe_reference' => 'SOC',
            'delai_jours'       => 45,
            'description'       => "Acte de constitution de société anonyme unipersonnelle (actionnaire unique, Conseil d'Administration ou Administrateur Général)",
            'actif'             => true,
        ]);

        $sa = TypeActe::where('code', 'SOC-SA')->first();
        if (! $sa) {
            return;
        }

        $this->reprendreLeBareme($sa, $sau);

        ModeleCourrier::whereHas('typesActes', fn ($q) => $q->whereKey($sa->id))->get()
            ->each(fn (ModeleCourrier $m) => $m->typesActes()->syncWithoutDetaching([$sau->id]));
    }

    private function reprendreLeBareme(TypeActe $sa, TypeActe $sau): void
    {
        $lignes = Bareme::where('type_acte_id', $sa->id)->where('actif', true)->orderBy('id')->get();

        if ($lignes->isEmpty() || Bareme::where('type_acte_id', $sau->id)->exists()) {
            return;
        }

        $copies = [];
        foreach ($lignes as $ligne) {
            $copie = $ligne->replicate();
            $copie->type_acte_id = $sau->id;
            $copie->depend_de_bareme_id = null;
            $copie->save();
            $copies[$ligne->id] = $copie;
        }

        // Une formalité qui en attend une autre : celle de la SAU, pas celle de la SA.
        foreach ($lignes as $ligne) {
            if ($ligne->depend_de_bareme_id && isset($copies[$ligne->depend_de_bareme_id])) {
                $copies[$ligne->id]->update(['depend_de_bareme_id' => $copies[$ligne->depend_de_bareme_id]->id]);
            }
        }

        foreach (ReglesGestionHonorairesSeeder::montantsReleves('SOC-SAU') as $libelle => $montant) {
            Bareme::where('type_acte_id', $sau->id)->where('libelle', $libelle)->update([
                'montant_fixe' => $montant,
                'source'       => 'Note de frais n° 288/24, remise avec les actes de SAU le 2026-12-22',
                'a_confirmer'  => false,
            ]);
        }

        ReglesGestionHonorairesSeeder::poserDroitsDepotSau($sau->id);
    }

    /** Désactivé, pas supprimé : un dossier peut déjà porter ce type. */
    public function down(): void
    {
        TypeActe::where('code', 'SOC-SAU')->update(['actif' => false]);
    }
};
