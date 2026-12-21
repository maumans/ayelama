<?php

use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Rattache chaque gabarit de constitution au modèle que l'étude **utilise déjà**, avant que les
 * migrations d'installation ne le remplacent (décision #187).
 *
 * Pourquoi (2026-12-21, déploiement en production) : la base de production n'est pas celle de
 * développement. L'étude y a créé ses modèles elle-même, depuis l'écran Modèles : « STATUT SARLU »
 * sur `statuts-sarlu-balises.docx`, « STATUT SAS », « Attestation de dépôt de capital SAS »… Mesuré
 * ce jour-là :
 * - `installer_les_gabarits_de_constitution_fideles` cherchait les modèles par **fichier**
 *   (`modeles/societe/statuts-sarlu.docx`) : aucun, elle a échoué — à bon droit ;
 * - `importer_modeles_finaux_sas_sasu`, déjà passée, les cherchait par **nom** : elle a repris
 *   « DNSV SAS » ou « RCCM SASU », mais **créé** « Statuts SAS », « Attestation de dépôt du capital
 *   SAS », « Statuts SASU » et « Attestation de dépôt du capital SASU » à côté de ceux de l'étude.
 *   Une SAS produisait deux statuts et deux attestations, une SASU trois statuts (dont un sur le
 *   fichier de la SAS) ;
 * - les migrations SA, par nom aussi, auraient doublé « Statuts SA » et « RCCM BIS SA ».
 *
 * Règle, pour chaque forme et chaque gabarit attendu : parmi les modèles **actifs** rattachés au
 * type d'acte qui jouent ce rôle, le plus ancien — celui de l'étude — reçoit le gabarit ; les autres
 * sont **désactivés**, jamais supprimés. Le plus ancien, parce que la régénération d'un acte retrouve
 * son modèle par le **nom** (`regenererDocument()`) : les actes déjà produits portent les noms de
 * l'étude. Les fichiers de l'étude ne sont pas touchés : le modèle reçoit un nouveau chemin.
 *
 * Sans effet là où chaque rôle n'a déjà qu'un modèle, sur son fichier (base de développement), et
 * sur une base neuve. Idempotente.
 */
return new class extends Migration
{
    /** type d'acte => [rôle, fichier, est un RCCM Mo Bis ?] */
    private const ATTENDUS = [
        'SOC-SARLU' => 'sarlu',
        'SOC-SARL'  => 'sarl',
        'SOC-SAS'   => 'sas',
        'SOC-SASU'  => 'sasu',
    ];

    private const SOURCES = [
        'sarlu' => 'Documents reçus/Modèles finaux 2026-11/SARLU',
        'sarl'  => 'Documents reçus/Modèles finaux 2026-11/SARL',
        'sas'   => 'Documents reçus/Modèles finaux 2026-12/SAS',
        'sasu'  => 'Documents reçus/Modèles finaux 2026-12/SASU',
        'sa'    => 'Documents reçus/Modèles finaux 2026-12/SA',
    ];

    /** @return array<string, list<array{0: string, 1: string, 2: bool}>> */
    private function attendus(): array
    {
        $out = [];
        foreach (self::ATTENDUS as $code => $f) {
            $out[$code] = [
                ['statuts', "statuts-{$f}.docx", false],
                ['attestation', "attestation-capital-{$f}.docx", false],
                ['declaration', "declaration-honneur-{$f}.docx", false],
                ['dnsv', "dnsv-{$f}.docx", false],
                ['insertion', "insertion-{$f}.docx", false],
                ['rccm', "rccm-{$f}.docx", false],
            ];
        }
        // SA : les six actes principaux ; le RCCM et son intercalaire Mo Bis partagent le rôle
        // `rccm` et se distinguent par « bis » dans leur nom ou leur fichier.
        $out['SOC-SA'] = [
            ['statuts', 'statuts-sa.docx', false],
            ['dnsv', 'dnsv-sa.docx', false],
            ['liste_souscripteurs', 'liste-souscripteurs-sa.docx', false],
            ['insertion', 'insertion-sa.docx', false],
            ['rccm', 'rccm-sa.docx', false],
            ['rccm', 'rccm-bis-sa.docx', true],
        ];

        return $out;
    }

    public function up(): void
    {
        foreach ($this->attendus() as $code => $gabarits) {
            $typeActe = TypeActe::where('code', $code)->first();
            if (! $typeActe) {
                continue; // base neuve : le seeder posera les modèles
            }

            $actifs = ModeleActe::where('est_actif', true)
                ->whereHas('rattachements', fn ($q) => $q->where('type_acte_id', $typeActe->id))
                ->orderBy('id')
                ->get();

            foreach ($gabarits as [$role, $fichier, $bis]) {
                $destination = "modeles/societe/{$fichier}";
                $candidats = $actifs->filter(fn (ModeleActe $m) => $this->joue($m, $role, $bis))->values();

                if ($candidats->isEmpty()) {
                    continue; // l'installation le créera
                }

                $retenu = $candidats->first();
                $this->garantirFichier($fichier, $destination);

                if ($retenu->chemin_fichier !== $destination || $retenu->type_document !== $role) {
                    Log::info("Réconciliation des modèles : « {$retenu->nom} » (#{$retenu->id}) sert désormais {$destination}", [
                        'ancien_chemin' => $retenu->chemin_fichier, 'ancien_role' => $retenu->type_document,
                    ]);
                    $retenu->forceFill(['chemin_fichier' => $destination, 'type_document' => $role])->save();
                    $retenu->definirRoles([$role]);
                }

                foreach ($candidats->slice(1) as $doublon) {
                    Log::info("Réconciliation des modèles : « {$doublon->nom} » (#{$doublon->id}) désactivé, doublon de « {$retenu->nom} » pour {$code}", [
                        'chemin' => $doublon->chemin_fichier,
                    ]);
                    $doublon->forceFill(['est_actif' => false])->save();
                }

                $actifs = $actifs->reject(fn (ModeleActe $m) => $candidats->contains('id', $m->id));
            }
        }
    }

    /**
     * Ce modèle joue-t-il ce rôle ? Son type de document, ou — la liste des souscripteurs SA,
     * créée par l'étude avant que son type existe — son fichier. Le Mo Bis se reconnaît à « bis ».
     */
    private function joue(ModeleActe $m, string $role, bool $bis): bool
    {
        $libelle = mb_strtolower($m->nom . ' ' . basename((string) $m->chemin_fichier));
        $estBis = (bool) preg_match('/\bbis\b/u', str_replace(['-', '_'], ' ', $libelle));

        if ($role === 'rccm' && $estBis !== $bis) {
            return false;
        }

        return $m->type_document === $role
            || ($role === 'liste_souscripteurs' && str_contains($libelle, 'souscripteurs'));
    }

    /** Le gabarit est posé s'il manque : un modèle ne doit pas pointer sur un fichier absent. */
    private function garantirFichier(string $fichier, string $destination): void
    {
        if (Storage::disk('local')->exists($destination)) {
            return;
        }

        $forme = preg_replace('/^.*-([a-z]+)\.docx$/', '$1', $fichier);
        $source = base_path(self::SOURCES[$forme] . "/{$fichier}");
        if (! is_file($source)) {
            throw new RuntimeException("Gabarit source introuvable : {$source}.");
        }
        Storage::disk('local')->put($destination, file_get_contents($source));
    }

    /** Pas de retour arrière automatique : les anciens chemins sont au journal (`Log::info`). */
    public function down(): void
    {
    }
};
