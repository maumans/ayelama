<?php

use App\Models\Bareme;
use App\Models\LigneFacture;
use App\Models\Setting;
use App\Support\GrilleVente;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La note de frais des ventes (module Vente, lot 6) : ses huit lignes, le taux réduit de l'article 534
 * et les lignes facultatives.
 *
 * Aucune facture existante ne change : ni ligne, ni montant. Ses lignes reçoivent seulement la clé de
 * leur barème, qui dit où les écrire dans le fichier Excel de l'étude.
 */
return new class extends Migration
{
    /** L'état des barèmes de vente avant le passage, rendu par `down()`. */
    private const AVANT = 'vente_baremes_avant_note';

    private const RENDUS = ['libelle', 'taux', 'ordre', 'actif', 'source', 'description'];

    public function up(): void
    {
        Schema::table('baremes', function (Blueprint $table) {
            $table->string('cle', 30)->nullable();
            $table->decimal('taux_reduit', 8, 4)->nullable();
            $table->boolean('facultatif')->default(false);
        });
        Schema::table('lignes_factures', function (Blueprint $table) {
            $table->string('cle', 30)->nullable();
            $table->decimal('taux', 8, 4)->nullable();
        });

        $avant = Bareme::whereIn('type_acte_id', GrilleVente::typesActes()->keys())->get();
        Setting::set(self::AVANT, $avant->mapWithKeys(fn (Bareme $b) => [$b->id => $b->only(self::RENDUS)])->toJson());

        GrilleVente::poser();

        foreach (Bareme::whereNotNull('cle')->pluck('cle', 'id') as $id => $cle) {
            LigneFacture::where('bareme_id', $id)->update(['cle' => $cle]);
        }
    }

    public function down(): void
    {
        $avant = json_decode(Setting::get(self::AVANT, '[]'), true);

        foreach (Bareme::whereNotNull('cle')->get() as $bareme) {
            if (isset($avant[$bareme->id])) {
                $bareme->update($avant[$bareme->id]);
            } elseif (LigneFacture::where('bareme_id', $bareme->id)->exists()) {
                $bareme->update(['actif' => false, 'source' => GrilleVente::RETIREE]); // une facture s'en sert : éteint, pas supprimé
            } else {
                $bareme->delete();
            }
        }
        Setting::where('key', self::AVANT)->delete();

        // Une par une : SQLite refuse de retirer plusieurs colonnes en une fois sur d'anciennes versions.
        foreach (['cle', 'taux_reduit', 'facultatif'] as $colonne) {
            Schema::table('baremes', fn (Blueprint $table) => $table->dropColumn($colonne));
        }
        foreach (['cle', 'taux'] as $colonne) {
            Schema::table('lignes_factures', fn (Blueprint $table) => $table->dropColumn($colonne));
        }
    }
};
