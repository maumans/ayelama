<?php

namespace Tests\Feature;

use App\Models\Bareme;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** La succursale s'installe de la même façon sur une base existante et sur une base neuve (#202). */
class InstallationSuccursaleTest extends TestCase
{
    use RefreshDatabase;

    private const ACTES = ['depot_actes', 'insertion', 'page_garde', 'pv_succursale', 'rccm'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(\Database\Seeders\TypeActeSeeder::class);
    }

    public function test_la_migration_et_le_seeder_donnent_les_memes_modeles(): void
    {
        $this->effacer();
        $this->migrer('2026_11_30_120000_ouvrir_le_type_acte_succursale');
        $this->migrer();
        $this->migrer();
        $migre = $this->etat();

        $this->effacer();
        $this->seed(\Database\Seeders\ModeleActeSeeder::class);

        $this->assertSame($this->etat(), $migre);
        $this->assertSame(self::ACTES, array_column($migre, 1));
        // Base neuve : les migrations, puis le seeder par-dessus, sans doublon.
        $this->migrer();
        $this->seed(\Database\Seeders\ModeleActeSeeder::class);
        $this->assertSame($migre, $this->etat());
        foreach ($migre as [, , $chemin]) {
            Storage::disk('local')->assertExists($chemin);
        }
    }

    public function test_la_declaration_sur_l_honneur_n_est_plus_annoncee(): void
    {
        $this->effacer();
        $this->migrer('2026_11_30_120000_ouvrir_le_type_acte_succursale');
        $this->migrer();

        $declaration = ModeleActe::where('nom', "Déclaration sur l'honneur Succursale")->firstOrFail();
        $this->assertFalse((bool) $declaration->est_actif);
        $this->assertCount(0, $declaration->rattachements);
    }

    public function test_un_modele_de_l_etude_l_emporte(): void
    {
        $this->effacer();
        $m = ModeleActe::create(['nom' => 'Notre RCCM', 'type_document' => 'rccm', 'chemin_fichier' => 'modeles/societe/notre.docx', 'version' => '1.0', 'est_actif' => true]);
        $m->definirRoles(['rccm']);
        $m->rattachements()->create(['type_acte_id' => $this->type()->id, 'variante' => null]);

        $this->migrer();

        $rccm = array_values(array_filter($this->etat(), fn ($l) => $l[1] === 'rccm'));
        $this->assertSame(['Notre RCCM'], array_column($rccm, 0));
    }

    public function test_la_grille_totalise_6_300_000_hors_pages_et_survit_aux_seeders(): void
    {
        $this->migrer();
        foreach ([\Database\Seeders\BaremeSeeder::class, \Database\Seeders\ReglesGestionBaremeSeeder::class, \Database\Seeders\ReglesGestionHonorairesSeeder::class] as $seeder) {
            $this->seed($seeder);
        }

        $actifs = Bareme::where('type_acte_id', $this->type()->id)->where('actif', true)->get();
        $this->assertCount(6, $actifs);
        $this->assertSame(6_300_000.0, (float) $actifs->where('par_page', false)->sum('montant_fixe'));
        $this->assertEqualsCanonicalizing(['Timbres fiscaux', 'Rôles'], $actifs->where('par_page', true)->pluck('libelle')->all());
        $this->assertEqualsCanonicalizing(['Impots', 'APIP'], $actifs->where('genere_formalite', true)->pluck('organisme')->all());
    }

    public function test_un_montant_corrige_par_l_etude_est_garde(): void
    {
        $this->migrer();
        Bareme::where('type_acte_id', $this->type()->id)->where('organisme', 'APIP')->update(['montant_fixe' => 400000]);
        $this->migrer();

        $this->assertSame(400000.0, (float) Bareme::where('type_acte_id', $this->type()->id)->where('organisme', 'APIP')->value('montant_fixe'));
    }

    private function type(): TypeActe
    {
        return TypeActe::where('code', 'SOC-SUC')->firstOrFail();
    }

    private function etat(): array
    {
        return ModeleActe::whereHas('rattachements', fn ($q) => $q->where('type_acte_id', $this->type()->id))
            ->with('rattachements')->orderBy('type_document')->get()
            ->map(fn (ModeleActe $m) => [$m->nom, $m->type_document, $m->chemin_fichier, $m->version, (bool) $m->est_actif, $m->rattachements->pluck('variante')->all()])->all();
    }

    private function effacer(): void
    {
        ModeleActe::all()->each(function (ModeleActe $m) { $m->rattachements()->delete(); $m->delete(); });
    }

    private function migrer(string $nom = '2026_12_24_160000_installer_les_actes_de_succursale'): void
    {
        (require database_path("migrations/{$nom}.php"))->up();
    }
}
