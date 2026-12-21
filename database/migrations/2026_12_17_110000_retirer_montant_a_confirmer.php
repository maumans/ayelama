<?php

use App\Models\Bareme;
use Illuminate\Database\Migrations\Migration;

/**
 * Plus aucun barème n'est « à confirmer » (demandé par l'étude le 2026-12-17 : « oui, partout »).
 *
 * Depuis le 2026-10-30, tout tarif dont aucune note de frais de l'étude ne donnait le montant
 * était marqué `a_confirmer`, et la note du client l'affichait (« montant à confirmer ») — 38
 * barèmes actifs au moment du retrait : honoraires et insertion des SA, SNC et GIE, ventes, baux,
 * hypothèques, modification. L'étude veut que tout montant de barème soit simplement la valeur
 * par défaut, modifiable sur la note. La **provenance** (`source`) est gardée : elle reste lisible
 * à l'écran Barèmes, sans avertissement.
 *
 * La colonne demeure — vide de sens, mais citée par d'anciennes migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Bareme::where('a_confirmer', true)->update(['a_confirmer' => false]);
    }

    /** Pas de retour : rien ne dit plus quels barèmes l'étaient. */
    public function down(): void
    {
    }
};
