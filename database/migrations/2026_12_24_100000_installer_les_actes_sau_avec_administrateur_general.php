<?php

use App\Enums\VarianteSau;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Donne à la SAU avec Administrateur Général son bulletin, sa DNSV et son RCCM (décision #201).
 *
 * L'étude n'a remis ces actes que dans leur version « Conseil d'Administration » (TEMSG) ; ceux-ci en
 * sont tirés, les seules mentions du mode changeant — `ModelesFinauxSauTest` tient cette égalité. La
 * migration du 2026-12-22 avait posé pour eux trois marque-places inactifs : ils sont garnis ici.
 *
 * **Un modèle posé par l'étude l'emporte** : si un autre modèle actif joue déjà ce rôle dans ce mode,
 * rien n'est touché. Idempotente, et sans effet sur une base neuve, que le seeder garnit lui-même.
 */
return new class extends Migration
{
    private const SOURCE = 'Documents reçus/Modèles finaux 2026-12/SAU';

    private const MODELES = [
        ['DNSV SAU avec Administrateur Général', 'dnsv', 'dnsv-sau-ag.docx'],
        ['Bulletin de souscription SAU avec Administrateur Général', 'bulletin', 'bulletin-sau-ag.docx'],
        ['RCCM SAU avec Administrateur Général', 'rccm', 'rccm-sau-ag.docx'],
    ];

    public function up(): void
    {
        $sau = TypeActe::where('code', 'SOC-SAU')->first();
        if (! $sau || TypeActe::where('code', 'SOC-SA')->doesntExist()) {
            return;
        }

        foreach (self::MODELES as [, , $fichier]) {
            if (! is_file(base_path(self::SOURCE . "/{$fichier}"))) {
                throw new RuntimeException('Gabarit source introuvable : ' . self::SOURCE . "/{$fichier}.");
            }
        }

        $mode = VarianteSau::AdministrateurGeneral->value;

        foreach (self::MODELES as [$nom, $role, $fichier]) {
            $destination = "modeles/societe/{$fichier}";

            $enPlace = ModeleActe::where('est_actif', true)->where('type_document', $role)
                ->whereHas('rattachements', fn ($q) => $q->where('type_acte_id', $sau->id)
                    ->where(fn ($q) => $q->whereNull('variante')->orWhere('variante', $mode)))
                ->get()
                // L'intercalaire Mo Bis partage le rôle du RCCM : il ne le remplace pas (#187).
                ->first(fn (ModeleActe $m) => ! preg_match('/\bbis\b/iu', str_replace(['-', '_'], ' ', $m->nom . ' ' . basename((string) $m->chemin_fichier))));
            if ($enPlace) {
                Log::info("Modèles SAU : « {$enPlace->nom} » (#{$enPlace->id}) sert déjà ce mode, {$fichier} n'est pas installé.");
                continue;
            }

            $modele = ModeleActe::where('chemin_fichier', $destination)->first()
                ?? ModeleActe::where('nom', $nom)->first()
                ?? new ModeleActe(['nom' => $nom]);

            Storage::disk('local')->put($destination, file_get_contents(base_path(self::SOURCE . "/{$fichier}")));
            $modele->fill([
                'type_document'   => $role,
                'chemin_fichier'  => $destination,
                'version'         => '1.0',
                'est_actif'       => true,
                'applicable_tous' => false,
            ])->save();
            $modele->definirRoles([$role]);
            $modele->rattachements()->updateOrCreate(['type_acte_id' => $sau->id], ['variante' => $mode]);
        }
    }

    /** Désactivés, pas supprimés : un acte produit s'y retrouve par son nom. */
    public function down(): void
    {
        ModeleActe::whereIn('chemin_fichier', array_map(fn ($m) => "modeles/societe/{$m[2]}", self::MODELES))
            ->update(['est_actif' => false]);
    }
};
