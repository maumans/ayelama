<?php

namespace Tests\Feature;

use App\Models\Bareme;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Services\ActesGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * La SAU s'installe de la même façon par le seeder (base neuve) et par les deux migrations du
 * 2026-12-22 (base existante) — y compris là où l'étude a déjà créé ses modèles sous ses propres
 * noms, comme en production (décision #187).
 */
class InstallationModelesSauTest extends TestCase
{
    use RefreshDatabase;

    private const CONSEIL = ['attestation', 'bulletin', 'depot_actes', 'dnsv', 'rccm', 'rccm'];

    private const ADMINISTRATEUR_GENERAL = ['attestation', 'bulletin', 'dnsv', 'rccm', 'statuts'];

    private const ACTES_AG = '2026_12_24_100000_installer_les_actes_sau_avec_administrateur_general';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(\Database\Seeders\TypeActeSeeder::class);
    }

    public function test_seeder_et_migration_donnent_les_memes_modeles(): void
    {
        $etat = fn () => ModeleActe::whereHas('rattachements', fn ($q) => $q->where('type_acte_id', $this->sau()->id))
            ->with('rattachements')->orderBy('nom')->get()
            ->map(fn (ModeleActe $m) => [$m->nom, $m->type_document, $m->chemin_fichier, $m->version, (bool) $m->est_actif, $m->rattachements->pluck('variante')->all()])->all();

        $this->seed(\Database\Seeders\ModeleActeSeeder::class);
        $seme = $etat();
        $this->assertCount(14, $seme);

        ModeleActe::whereHas('rattachements', fn ($q) => $q->where('type_acte_id', $this->sau()->id))->get()
            ->each(function (ModeleActe $m) { $m->rattachements()->delete(); $m->delete(); });
        $this->migrer();
        $this->migrer(); // idempotente
        $this->migrer(self::ACTES_AG);
        $this->migrer(self::ACTES_AG);

        $this->assertSame($seme, $etat());
        $this->verifierLesDeuxModes();
    }

    public function test_un_modele_cree_par_l_etude_garde_son_nom_et_n_est_pas_double(): void
    {
        $cree = function (string $nom, string $role, string $fichier) {
            $m = ModeleActe::create(['nom' => $nom, 'type_document' => $role, 'chemin_fichier' => "modeles/societe/{$fichier}", 'version' => '1.0', 'est_actif' => true]);
            $m->definirRoles([$role]);
            $m->rattachements()->create(['type_acte_id' => $this->sau()->id, 'variante' => null]);

            return $m;
        };
        $dnsv = $cree('DNSV SAU ETUDE', 'dnsv', 'dnsv-etude.docx');
        $bis = $cree('RCCM BIS SAU', 'rccm', 'rccm-bis-etude.docx');
        Storage::disk('local')->put('modeles/societe/dnsv-etude.docx', 'ancien');

        $this->migrer();
        $this->migrer();

        $this->assertSame('DNSV SAU ETUDE', $dnsv->fresh()->nom);
        $this->assertSame('modeles/societe/dnsv-sau.docx', $dnsv->fresh()->chemin_fichier);
        $this->assertSame('modeles/societe/rccm-bis-sau.docx', $bis->fresh()->chemin_fichier, 'Le Mo Bis se reconnaît à « bis ».');
        $this->assertSame('ancien', Storage::disk('local')->get('modeles/societe/dnsv-etude.docx'), "Le fichier de l'étude n'est pas touché.");
        $this->migrer(self::ACTES_AG);
        $this->verifierLesDeuxModes();
    }

    /** Le modèle que l'étude aurait posé elle-même pour ce mode vaut mieux que celui tiré du Conseil. */
    public function test_un_modele_actif_de_l_etude_n_est_pas_remplace(): void
    {
        $this->migrer();
        $etude = ModeleActe::create(['nom' => 'DNSV AG ETUDE', 'type_document' => 'dnsv', 'chemin_fichier' => 'modeles/societe/dnsv-ag-etude.docx', 'version' => '1.0', 'est_actif' => true]);
        $etude->definirRoles(['dnsv']);
        $etude->rattachements()->create(['type_acte_id' => $this->sau()->id, 'variante' => 'administrateur_general']);

        $this->migrer(self::ACTES_AG);

        $this->assertSame('modeles/societe/dnsv-ag-etude.docx', $etude->fresh()->chemin_fichier);
        $this->assertFalse((bool) ModeleActe::where('nom', 'DNSV SAU avec Administrateur Général')->firstOrFail()->est_actif);
        $this->assertTrue((bool) ModeleActe::where('nom', 'RCCM SAU avec Administrateur Général')->firstOrFail()->est_actif);
    }

    public function test_sans_le_type_ou_sur_une_base_neuve_la_migration_ne_fait_rien(): void
    {
        $avant = ModeleActe::count();

        TypeActe::where('code', 'SOC-SA')->delete(); // base neuve : seul le type SAU est ouvert
        $this->migrer();
        $this->assertSame($avant, ModeleActe::count());

        $this->seed(\Database\Seeders\TypeActeSeeder::class);
        TypeActe::where('code', 'SOC-SAU')->delete();
        $this->migrer();
        $this->assertSame($avant, ModeleActe::count());
    }

    public function test_l_ouverture_du_type_reprend_le_bareme_de_la_sa(): void
    {
        $this->seed(\Database\Seeders\BaremeSeeder::class);
        $sa = TypeActe::where('code', 'SOC-SA')->firstOrFail();
        Bareme::where('type_acte_id', $this->sau()->id)->update(['depend_de_bareme_id' => null]);
        Bareme::where('type_acte_id', $this->sau()->id)->delete();
        TypeActe::where('code', 'SOC-SAU')->delete();

        $this->migrer('2026_12_22_110000_ouvrir_le_type_acte_sau');
        $lignes = Bareme::where('type_acte_id', $this->sau()->id)->count();
        $this->migrer('2026_12_22_110000_ouvrir_le_type_acte_sau');

        $this->assertGreaterThanOrEqual(Bareme::where('type_acte_id', $sa->id)->where('actif', true)->count(), $lignes);
        $this->assertSame($lignes, Bareme::where('type_acte_id', $this->sau()->id)->count(), 'Le barème se copie une fois.');
        // Une formalité de SAU n'attend jamais une formalité de SA.
        foreach (Bareme::where('type_acte_id', $this->sau()->id)->whereNotNull('depend_de_bareme_id')->get() as $b) {
            $this->assertSame($this->sau()->id, Bareme::find($b->depend_de_bareme_id)->type_acte_id, $b->libelle);
        }
    }

    private function verifierLesDeuxModes(): void
    {
        foreach (['conseil_administration' => self::CONSEIL, 'administrateur_general' => self::ADMINISTRATEUR_GENERAL] as $mode => $attendus) {
            $prevus = app(ActesGeneratorService::class)->actesPrevus($this->sau(), [$mode]);
            $produits = array_filter($prevus, fn ($a) => $a['a_gabarit']);
            foreach ($produits as $a) {
                $this->assertTrue(Storage::disk('local')->exists($a['modele']->chemin_fichier), "« {$a['nom']} » est actif sans fichier.");
            }
            $roles = array_column($produits, 'type_document');
            sort($roles);
            $this->assertSame($attendus, $roles, $mode);
            $this->assertNotCount(count($produits), $prevus, "{$mode} : ce que l'étude n'a pas remis doit être annoncé.");
        }
    }

    private function sau(): TypeActe
    {
        return TypeActe::where('code', 'SOC-SAU')->firstOrFail();
    }

    private function migrer(string $migration = '2026_12_22_120000_installer_les_modeles_sau'): void
    {
        (require base_path("database/migrations/{$migration}.php"))->up();
    }
}
