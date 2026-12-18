<?php

namespace Tests\Feature;

use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Services\ActesGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Une constitution de SA produit ses six actes principaux — par le seeder sur une installation
 * neuve, par la migration du 2026-12-11 sur une base existante (plan `docs/kit-modeles/10`,
 * session 5 pour les actes principaux) — puis ses six actes secondaires, par la migration du
 * 2026-12-18 (décision #186) : bulletin, attestation, deux feuilles de présence, deux PV.
 *
 * Avant, elle n'en produisait **aucun** : trois marque-places inactifs et une insertion jamais
 * créée. Le test regarde ce que la génération annonce (`actesPrevus()`), pas des lignes en base.
 */
class InstallationModelesSaTest extends TestCase
{
    use RefreshDatabase;

    /** Deux RCCM : le formulaire Mo et son intercalaire Mo Bis. */
    private const ROLES = ['dnsv', 'insertion', 'liste_souscripteurs', 'rccm', 'rccm', 'statuts'];

    /** Avec les actes secondaires du 2026-12-18 : deux feuilles de présence (AG, CA). */
    private const ROLES_COMPLETS = ['attestation', 'bulletin', 'dnsv', 'feuille_presence', 'feuille_presence', 'insertion',
        'liste_souscripteurs', 'pv_ca', 'pv_constitutif', 'rccm', 'rccm', 'statuts'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(\Database\Seeders\TypeActeSeeder::class);
    }

    public function test_le_seeder_installe_les_douze_actes(): void
    {
        $this->seed(\Database\Seeders\ModeleActeSeeder::class);

        $this->assertSame(self::ROLES_COMPLETS, $this->rolesProduits());
        foreach (['statuts-sa.docx', 'bulletin-sa.docx', 'attestation-capital-sa.docx'] as $fichier) {
            $this->assertSame(
                file_get_contents(base_path("Documents reçus/Modèles finaux 2026-12/SA/{$fichier}")),
                Storage::disk('local')->get("modeles/societe/{$fichier}"),
            );
        }
        // La déclaration attend l'étude (question 7) : toujours inactive. L'attestation est celle
        // de la SAS adaptée, installée le 2026-12-18 à la demande de l'étude.
        $this->assertTrue((bool) ModeleActe::where('nom', 'Attestation de dépôt du capital SA')->value('est_actif'));
        $this->assertFalse((bool) ModeleActe::where('nom', "Déclaration sur l'honneur SA")->value('est_actif'));
    }

    public function test_la_migration_des_actes_secondaires_complete_les_six_principaux(): void
    {
        // L'état du 2026-12-18 : les six principaux installés, l'attestation marque-place inactive.
        $type = TypeActe::where('code', 'SOC-SA')->firstOrFail();
        $m = ModeleActe::create(['nom' => 'Attestation de dépôt du capital SA', 'type_document' => 'attestation',
            'chemin_fichier' => 'modeles/societe/attestation-capital-sa.docx', 'version' => '1.0', 'est_actif' => false]);
        $m->rattachements()->create(['type_acte_id' => $type->id, 'variante' => null]);
        $this->migrer();

        $this->migrer('2026_12_18_100000_installer_les_actes_secondaires_sa');
        $this->migrer('2026_12_18_100000_installer_les_actes_secondaires_sa'); // idempotente

        $this->assertSame(self::ROLES_COMPLETS, $this->rolesProduits());
        $this->assertSame(1, ModeleActe::where('nom', 'Attestation de dépôt du capital SA')->count(), 'Le nom existant doit être repris, pas doublé.');
        foreach (ModeleActe::where('nom', 'like', '%SA')->with('rattachements')->get() as $m) {
            $codes = $m->rattachements->map(fn ($r) => TypeActe::find($r->type_acte_id)->code)->all();
            $this->assertSame([], ModeleActe::rattachementsEtrangers($m->nom, $m->chemin_fichier, $codes), $m->nom);
        }
    }

    public function test_la_migration_active_les_marque_places_et_cree_ce_qui_manque(): void
    {
        // L'état mesuré le 2026-12-11 : trois marque-places inactifs, sans fichier ; ni insertion,
        // ni liste, ni Mo Bis.
        $type = TypeActe::where('code', 'SOC-SA')->firstOrFail();
        foreach (['Statuts de SA' => ['statuts', 'statuts-sa.docx'], 'DNSV SA' => ['dnsv', 'dnsv-sa.docx'], 'RCCM SA' => ['rccm', 'rccm-sa.docx']] as $nom => [$role, $fichier]) {
            $m = ModeleActe::create(['nom' => $nom, 'type_document' => $role, 'chemin_fichier' => "modeles/societe/{$fichier}", 'version' => '1.0', 'est_actif' => false]);
            $m->rattachements()->create(['type_acte_id' => $type->id, 'variante' => null]);
        }
        Storage::disk('local')->put('modeles/societe/rccm-sa.docx', 'ancien');

        $this->migrer();
        $this->migrer(); // idempotente

        $this->assertSame(self::ROLES, $this->rolesProduits());
        $this->assertSame(1, ModeleActe::where('nom', 'Statuts de SA')->count(), 'Le nom existant doit être repris, pas doublé.');
        $this->assertSame('2.0', ModeleActe::where('nom', 'RCCM Mo Bis SA')->value('version'));
        $this->assertSame('ancien', Storage::disk('local')->get('modeles-archives/2026-12-11/rccm-sa.docx'));
        // Un gabarit de constitution ne sert que sa forme.
        foreach (ModeleActe::where('nom', 'like', '%SA')->with('rattachements')->get() as $m) {
            $codes = $m->rattachements->map(fn ($r) => TypeActe::find($r->type_acte_id)->code)->all();
            $this->assertSame([], ModeleActe::rattachementsEtrangers($m->nom, $m->chemin_fichier, $codes), $m->nom);
        }
    }

    public function test_la_migration_est_sans_effet_sur_une_base_neuve(): void
    {
        TypeActe::query()->delete();

        $avant = ModeleActe::orderBy('id')->get()->toArray();
        $this->migrer();
        $this->migrer('2026_12_18_100000_installer_les_actes_secondaires_sa');

        $this->assertSame($avant, ModeleActe::orderBy('id')->get()->toArray());
    }

    /** @return list<string> */
    private function rolesProduits(): array
    {
        $prevus = array_filter(
            app(ActesGeneratorService::class)->actesPrevus(TypeActe::where('code', 'SOC-SA')->firstOrFail()),
            fn ($a) => $a['a_gabarit'],
        );

        foreach ($prevus as $a) {
            $this->assertTrue(Storage::disk('local')->exists($a['modele']->chemin_fichier), "« {$a['nom']} » est actif sans fichier.");
        }

        $roles = array_column($prevus, 'type_document');
        sort($roles);

        return $roles;
    }

    private function migrer(string $migration = '2026_12_11_100000_installer_les_actes_principaux_sa'): void
    {
        (require base_path("database/migrations/{$migration}.php"))->up();
    }
}
