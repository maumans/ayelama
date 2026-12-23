<?php

use App\Enums\VarianteSau;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Installe les sept actes de constitution SAU balisés le 2026-12-22 (décision #196, plan
 * `docs/kit-modeles/11`), chacun rattaché à son mode d'administration, et pose les marque-places
 * inactifs de ceux dont l'étude n'a pas remis le modèle : le récapitulatif du dossier les annonce
 * « sans modèle » au lieu de les taire.
 *
 * **Quel modèle reçoit le gabarit** (décision #187 — en production, l'étude crée ses modèles sous
 * ses propres noms) : celui qui sert déjà ce **fichier** ; sinon un modèle rattaché au type SAU qui
 * joue ce **rôle** dans ce mode ; sinon celui qui porte ce **nom** ; sinon il est créé. Le nom d'un
 * modèle existant n'est jamais touché : la régénération d'un acte s'y retrouve par lui.
 *
 * ⚠️ **Bruyante** : un gabarit source introuvable fait échouer la migration, avant toute écriture.
 * Idempotente. Sans effet sur une base neuve, que le seeder garnit lui-même.
 */
return new class extends Migration
{
    private const SOURCE = 'Documents reçus/Modèles finaux 2026-12/SAU';

    private const CA = VarianteSau::ConseilAdministration;

    private const AG = VarianteSau::AdministrateurGeneral;

    /** @return list<array{0: string, 1: string, 2: string, 3: ?VarianteSau}> nom, rôle, fichier, mode */
    private static function modeles(): array
    {
        return [
            ['Statuts SAU avec Administrateur Général', 'statuts', 'statuts-sau.docx', self::AG],
            ['Attestation de dépôt du capital SAU', 'attestation', 'attestation-capital-sau.docx', null],
            ["DNSV SAU avec Conseil d'Administration", 'dnsv', 'dnsv-sau.docx', self::CA],
            ["Acte de dépôt SAU avec Conseil d'Administration", 'depot_actes', 'depot-actes-sau.docx', self::CA],
            ["Bulletin de souscription SAU avec Conseil d'Administration", 'bulletin', 'bulletin-sau.docx', self::CA],
            ["RCCM SAU avec Conseil d'Administration", 'rccm', 'rccm-sau.docx', self::CA],
            ["RCCM Mo Bis SAU avec Conseil d'Administration", 'rccm', 'rccm-bis-sau.docx', self::CA],
        ];
    }

    /** Sans rédaction fournie par l'étude : annoncés, jamais produits. */
    private static function attendus(): array
    {
        return [
            ["Statuts SAU avec Conseil d'Administration", 'statuts', 'statuts-sau-conseil.docx', self::CA],
            ['PV des décisions constitutives SAU', 'pv_constitutif', 'pv-decisions-sau.docx', self::CA],
            ["PV du premier Conseil d'Administration SAU", 'pv_ca', 'pv-ca-sau.docx', self::CA],
            ['Insertion au JORG SAU', 'insertion', 'insertion-sau.docx', null],
            ['DNSV SAU avec Administrateur Général', 'dnsv', 'dnsv-sau-ag.docx', self::AG],
            ['Bulletin de souscription SAU avec Administrateur Général', 'bulletin', 'bulletin-sau-ag.docx', self::AG],
            ['RCCM SAU avec Administrateur Général', 'rccm', 'rccm-sau-ag.docx', self::AG],
        ];
    }

    public function up(): void
    {
        $sau = TypeActe::where('code', 'SOC-SAU')->first();

        // Base neuve : la migration précédente a ouvert le type SAU, mais les autres types viennent des
        // seeders — sans celui de la SA, rien n'est semé, et le seeder posera ces modèles lui-même.
        if (! $sau || TypeActe::where('code', 'SOC-SA')->doesntExist()) {
            return;
        }

        foreach (self::modeles() as [, , $fichier]) {
            if (! is_file(base_path(self::SOURCE . "/{$fichier}"))) {
                throw new RuntimeException('Gabarit source introuvable : ' . self::SOURCE . "/{$fichier}.");
            }
        }

        $pris = collect();

        foreach (self::modeles() as [$nom, $role, $fichier, $mode]) {
            $source = base_path(self::SOURCE . "/{$fichier}");
            $destination = "modeles/societe/{$fichier}";
            $this->archiverSiDifferent($destination, $source);
            Storage::disk('local')->put($destination, file_get_contents($source));

            $modele = $this->existant($sau, $nom, $role, $destination, $mode, $pris) ?? new ModeleActe(['nom' => $nom]);
            if ($modele->exists && $modele->chemin_fichier !== $destination) {
                Log::info("Modèles SAU : « {$modele->nom} » (#{$modele->id}) sert désormais {$destination}", [
                    'ancien_chemin' => $modele->chemin_fichier,
                ]);
            }
            $modele->fill([
                'type_document'   => $role,
                'chemin_fichier'  => $destination,
                'version'         => '1.0',
                'est_actif'       => true,
                'applicable_tous' => false,
            ])->save();
            $modele->definirRoles([$role]);
            $this->rattacher($modele, $sau, $mode);
            $pris->push($modele->id);
        }

        foreach (self::attendus() as [$nom, $role, $fichier, $mode]) {
            // L'étude l'a peut-être déjà posé elle-même : son modèle vaut mieux que l'annonce.
            if ($this->existant($sau, $nom, $role, "modeles/societe/{$fichier}", $mode, $pris)) {
                continue;
            }
            $modele = ModeleActe::create([
                'nom'             => $nom,
                'type_document'   => $role,
                'chemin_fichier'  => "modeles/societe/{$fichier}",
                'version'         => '1.0',
                'est_actif'       => false,
                'applicable_tous' => false,
            ]);
            $modele->definirRoles([$role]);
            $this->rattacher($modele, $sau, $mode);
        }
    }

    private function existant(TypeActe $sau, string $nom, string $role, string $destination, ?VarianteSau $mode, Collection $pris): ?ModeleActe
    {
        $libres = fn () => ModeleActe::whereNotIn('id', $pris)->orderBy('id');

        return $libres()->where('chemin_fichier', $destination)->first()
            ?? $libres()->where('nom', $nom)->first()
            ?? $libres()->where('est_actif', true)->where('type_document', $role)
                ->whereHas('rattachements', fn ($q) => $q->where('type_acte_id', $sau->id)
                    ->where(fn ($q) => $q->whereNull('variante')->orWhere('variante', $mode?->value)))
                // Un modèle partagé avec une autre forme n'est pas repris : son fichier changerait pour elle aussi.
                ->whereDoesntHave('rattachements', fn ($q) => $q->where('type_acte_id', '!=', $sau->id))
                ->get()
                // Le RCCM et son intercalaire Mo Bis partagent le rôle ; « bis » les distingue (#187).
                ->first(fn (ModeleActe $m) => $this->estBis($m->nom . ' ' . basename((string) $m->chemin_fichier)) === $this->estBis($nom));
    }

    private function estBis(string $libelle): bool
    {
        return (bool) preg_match('/\bbis\b/iu', str_replace(['-', '_'], ' ', $libelle));
    }

    /** Le modèle de l'étude, rattaché au type entier, est restreint à son mode : sa rédaction n'en vise qu'un. */
    private function rattacher(ModeleActe $modele, TypeActe $sau, ?VarianteSau $mode): void
    {
        $modele->rattachements()->updateOrCreate(['type_acte_id' => $sau->id], ['variante' => $mode?->value]);
    }

    private function archiverSiDifferent(string $destination, string $source): void
    {
        $disque = Storage::disk('local');

        if (! $disque->exists($destination) || $disque->get($destination) === file_get_contents($source)) {
            return;
        }

        $archive = 'modeles-archives/2026-12-22/' . basename($destination);
        if (! $disque->exists($archive)) {
            $disque->put($archive, $disque->get($destination));
        }
    }

    /** Pas de retour arrière automatique : rendre une SAU sans ses actes n'est pas une restauration. */
    public function down(): void
    {
    }
};
