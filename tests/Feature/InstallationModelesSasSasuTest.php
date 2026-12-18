<?php

namespace Tests\Feature;

use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Services\ActesGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Une constitution de SAS ou de SASU produit ses six actes — par le seeder sur une installation
 * neuve, par la migration du 2026-12-10 sur une base existante (session 5 du plan
 * `docs/kit-modeles/09`).
 *
 * Avant, chacune en produisait deux, balisés en juillet sur d'anciens formulaires, et aucune
 * insertion. Le test regarde ce que la génération **annonce** (`actesPrevus()`), pas seulement
 * des lignes en base : un gabarit actif sans fichier ou mal rattaché passerait un comptage.
 */
class InstallationModelesSasSasuTest extends TestCase
{
    use RefreshDatabase;

    private const ROLES = ['attestation', 'declaration', 'dnsv', 'insertion', 'rccm', 'statuts'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(\Database\Seeders\TypeActeSeeder::class);
    }

    public function test_le_seeder_installe_six_actes_par_forme(): void
    {
        $this->seed(\Database\Seeders\ModeleActeSeeder::class);

        foreach (['SOC-SAS' => 'sas', 'SOC-SASU' => 'sasu'] as $code => $forme) {
            $this->assertSame(self::ROLES, $this->rolesProduits($code), "{$code} : jeu incomplet.");
            $this->assertSame(
                file_get_contents(base_path("Documents reçus/Modèles finaux 2026-12/" . strtoupper($forme) . "/statuts-{$forme}.docx")),
                Storage::disk('local')->get("modeles/societe/statuts-{$forme}.docx"),
                "{$code} : les statuts installés ne sont pas ceux du 2026-12-10.",
            );
        }
    }

    public function test_la_migration_remplace_les_gabarits_de_juillet_et_les_archive(): void
    {
        // L'état mesuré le 2026-12-10 : attestation et DNSV actives sur les fichiers de juillet,
        // statuts, déclaration et RCCM inactifs sans fichier, insertion supprimée.
        foreach (['SAS', 'SASU'] as $forme) {
            $f = strtolower($forme);
            $type = TypeActe::where('code', "SOC-{$forme}")->firstOrFail();
            foreach ([
                "Attestation de dépôt du capital {$forme}" => ['attestation', "attestation-capital-{$f}.docx", true],
                "DNSV {$forme}"                           => ['dnsv', "dnsv-{$f}.docx", true],
                "Statuts {$forme}"                        => ['statuts', "statuts-{$f}.docx", false],
                "Déclaration sur l'honneur {$forme}"      => ['declaration', "declaration-honneur-{$f}.docx", false],
                "RCCM {$forme}"                           => ['rccm', "rccm-{$f}.docx", false],
            ] as $nom => [$role, $fichier, $actif]) {
                if ($actif) {
                    Storage::disk('local')->put("modeles/societe/{$fichier}", 'juillet');
                }
                $m = ModeleActe::create(['nom' => $nom, 'type_document' => $role, 'chemin_fichier' => "modeles/societe/{$fichier}", 'version' => '1.0', 'est_actif' => $actif]);
                $m->rattachements()->create(['type_acte_id' => $type->id, 'variante' => null]);
            }
        }

        $this->migrer();
        $this->migrer(); // idempotente

        foreach (['SOC-SAS', 'SOC-SASU'] as $code) {
            $this->assertSame(self::ROLES, $this->rolesProduits($code), "{$code} : jeu incomplet après migration.");
        }
        $this->assertSame(1, ModeleActe::where('nom', 'Insertion au JORG SAS')->count());
        $this->assertSame('2.0', ModeleActe::where('nom', 'DNSV SASU')->value('version'));
        $this->assertSame('juillet', Storage::disk('local')->get('modeles-archives/2026-12-10/dnsv-sasu.docx'), 'Le gabarit de juillet n\'a pas été archivé.');
        $this->assertNotSame('juillet', Storage::disk('local')->get('modeles/societe/dnsv-sasu.docx'));
    }

    public function test_la_migration_est_sans_effet_sur_une_base_neuve(): void
    {
        TypeActe::query()->delete();

        $avant = ModeleActe::orderBy('id')->get()->toArray();
        $this->migrer();

        $this->assertSame($avant, ModeleActe::orderBy('id')->get()->toArray());
    }

    /** Les rôles des actes que la génération annonce **avec** gabarit, triés. */
    private function rolesProduits(string $code): array
    {
        $prevus = app(ActesGeneratorService::class)->actesPrevus(TypeActe::where('code', $code)->firstOrFail());

        $roles = array_column(array_filter($prevus, fn ($a) => $a['a_gabarit']), 'type_document');
        sort($roles);

        foreach (array_filter($prevus, fn ($a) => $a['a_gabarit']) as $a) {
            $this->assertTrue(
                Storage::disk('local')->exists($a['modele']->chemin_fichier),
                "{$code} : « {$a['nom']} » est actif sans fichier.",
            );
        }

        return $roles;
    }

    private function migrer(): void
    {
        (require base_path('database/migrations/2026_12_10_130000_importer_modeles_finaux_sas_sasu.php'))->up();
    }
}
