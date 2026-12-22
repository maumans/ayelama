<?php

namespace Tests\Feature;

use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Services\ActesGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Les migrations de constitution sur la base **de production** telle que mesurée le 2026-12-21
 * (décision #187) : des modèles créés par l'étude depuis l'écran Modèles, sous ses propres noms et
 * fichiers (« STATUT SARLU » sur `statuts-sarlu-balises.docx`…), plus les doublons qu'y a laissés
 * `importer_modeles_finaux_sas_sasu` en les cherchant par nom.
 *
 * Avant le correctif : `installer_les_gabarits_de_constitution_fideles` échouait (« Aucun modèle
 * d'acte ne sert modeles/societe/statuts-sarlu.docx »), et une SAS aurait produit deux statuts.
 */
class ReconciliationModelesProductionTest extends TestCase
{
    use RefreshDatabase;

    /** Restants en production le 2026-12-21, dans l'ordre. */
    private const MIGRATIONS = [
        '2026_12_10_140000_reconcilier_les_modeles_de_constitution',
        '2026_12_10_150000_installer_les_gabarits_de_constitution_fideles',
        '2026_12_10_160000_installer_les_statuts_sas_a_duree_en_gras',
        '2026_12_11_100000_installer_les_actes_principaux_sa',
        '2026_12_18_100000_installer_les_actes_secondaires_sa',
        '2026_12_21_110000_installer_le_bulletin_des_personnes_physiques',
        '2026_12_21_120000_installer_les_pages_et_les_cases_des_constitutions',
        '2026_12_22_100000_installer_le_nouveau_rccm_sa_de_l_etude',
    ];

    /** Les modèles de constitution de la production : [nom, rôle, fichier, type d'acte, actif]. */
    private const PRODUCTION = [
        1  => ['STATUT SARLU', 'statuts', 'statuts-sarlu-balises.docx', 'SOC-SARLU', true],
        3  => ['Attestation de dépôt du capital SARLU', 'attestation', 'attestation-sarlu-balises.docx', 'SOC-SARLU', true],
        4  => ["Déclaration sur l'honneur SARLU", 'declaration', 'declaration-sarlu-balises.docx', 'SOC-SARLU', true],
        5  => ['DNSV SARLU', 'dnsv', 'dnsv-sarlu-balises.docx', 'SOC-SARLU', true],
        7  => ['RCCM SARLU', 'rccm', 'rccm-sarlu-balises.docx', 'SOC-SARLU', true],
        47 => ['Statuts mis à jour', 'statuts_maj', 'statuts-sarlu-balises.docx', 'SOC-MOD', false],
        69 => ['Insertion au JORG SARLU', 'insertion', 'insertion-sarlu-balises.docx', 'SOC-SARLU', true],
        71 => ['RCCM DISOLLUTION', 'acte_principal', 'rccm-sarlu-balises.docx', 'SOC-DIS', true],
        74 => ['Attestation de dépôt du capital SARL', 'attestation', 'attestation-sarl-balises.docx', 'SOC-SARL', true],
        75 => ["Déclaration sur l'honneur SARL", 'declaration', 'declaration-sarl-balises.docx', 'SOC-SARL', true],
        76 => ['DNSV SARL', 'dnsv', 'dnsv-sarl-balises.docx', 'SOC-SARL', true],
        77 => ['Insertion au JORG SARL', 'insertion', 'insertion-sarl-balises.docx', 'SOC-SARL', true],
        78 => ['RCCM SARL', 'rccm', 'rccm-sarl-balises.docx', 'SOC-SARL', true],
        79 => ['STATUT SARL', 'statuts', 'statuts-sarl-balises.docx', 'SOC-SARL', true],
        80 => ['Attestation de dépôt de capital SAS', 'attestation', 'attestation-sas-balises.docx', 'SOC-SAS', true],
        81 => ["Déclaration sur l'honneur SAS", 'declaration', 'modeles/societe/declaration-honneur-sas.docx', 'SOC-SAS', true],
        82 => ['DNSV SAS', 'dnsv', 'modeles/societe/dnsv-sas.docx', 'SOC-SAS', true],
        83 => ['Insertion au JORG SAS', 'insertion', 'modeles/societe/insertion-sas.docx', 'SOC-SAS', true],
        84 => ['RCCM SAS', 'rccm', 'modeles/societe/rccm-sas.docx', 'SOC-SAS', true],
        85 => ['STATUT SASU', 'statuts', 'statuts-sas-balises.docx', 'SOC-SASU', true],
        86 => ['Attestation SASU', 'attestation', 'attestation-sas-balises.docx', 'SOC-SASU', true],
        87 => ["Déclaration sur l'honneur SASU", 'declaration', 'modeles/societe/declaration-honneur-sasu.docx', 'SOC-SASU', true],
        88 => ['STATUT SAS', 'statuts', 'statuts-sas-balises.docx', 'SOC-SAS', true],
        89 => ['DNSV SASU', 'dnsv', 'modeles/societe/dnsv-sasu.docx', 'SOC-SASU', true],
        90 => ['Insertion au JORG SASU', 'insertion', 'modeles/societe/insertion-sasu.docx', 'SOC-SASU', true],
        91 => ['RCCM SASU', 'rccm', 'modeles/societe/rccm-sasu.docx', 'SOC-SASU', true],
        92 => ['STATUT SASU', 'statuts', 'statuts-sasu-balises.docx', 'SOC-SASU', true],
        93 => ['Statuts SA', 'statuts', 'statuts-sa-balises.docx', 'SOC-SA', true],
        94 => ['Insertion au JORG SA', 'insertion', 'insertion-sa-balises.docx', 'SOC-SA', true],
        95 => ['DNSV SA', 'dnsv', 'dnsv-sa-balises.docx', 'SOC-SA', true],
        96 => ['RCCM SA', 'rccm', 'rccm-sa-balises.docx', 'SOC-SA', true],
        97 => ['RCCM BIS SA', 'rccm', 'rccm-bis-sa-balises.docx', 'SOC-SA', true],
        98 => ['Liste des souscripteurs SA', 'acte_principal', 'liste-souscripteurs-sa-balises.docx', 'SOC-SA', true],
        99 => ['Statuts SAS', 'statuts', 'modeles/societe/statuts-sas.docx', 'SOC-SAS', true],
        100 => ['Attestation de dépôt du capital SAS', 'attestation', 'modeles/societe/attestation-capital-sas.docx', 'SOC-SAS', true],
        101 => ['Statuts SASU', 'statuts', 'modeles/societe/statuts-sasu.docx', 'SOC-SASU', true],
        102 => ['Attestation de dépôt du capital SASU', 'attestation', 'modeles/societe/attestation-capital-sasu.docx', 'SOC-SASU', true],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(\Database\Seeders\TypeActeSeeder::class);
        // Des migrations créent quelques modèles sur une base vide (dissolution) : la production a
        // les siens, aux mêmes numéros.
        \App\Models\ModeleActeRattachement::query()->delete();
        ModeleActe::query()->delete();

        foreach (self::PRODUCTION as $id => [$nom, $role, $fichier, $code, $actif]) {
            $m = new ModeleActe(['nom' => $nom, 'type_document' => $role, 'chemin_fichier' => $fichier, 'version' => '1.0', 'est_actif' => $actif]);
            $m->id = $id;
            $m->save();
            $m->rattachements()->create(['type_acte_id' => TypeActe::where('code', $code)->firstOrFail()->id, 'variante' => null]);
            if (! Storage::disk('local')->exists($fichier)) {
                Storage::disk('local')->put($fichier, "fichier de l'étude : {$fichier}");
            }
        }
    }

    public function test_chaque_forme_retrouve_un_modele_par_acte_sous_le_nom_de_l_etude(): void
    {
        $this->migrer();
        $this->migrer(); // idempotentes

        $six = ['attestation', 'declaration', 'dnsv', 'insertion', 'rccm', 'statuts'];
        $this->assertSame($six, $this->roles('SOC-SARLU'));
        $this->assertSame($six, $this->roles('SOC-SARL'));
        $this->assertSame($six, $this->roles('SOC-SAS'), 'Une SAS ne produit plus deux statuts ni deux attestations.');
        $this->assertSame($six, $this->roles('SOC-SASU'), 'Une SASU ne produit plus trois statuts.');
        $this->assertSame(['attestation', 'bulletin', 'dnsv', 'feuille_presence', 'feuille_presence', 'insertion',
            'liste_souscripteurs', 'pv_ca', 'pv_constitutif', 'rccm', 'rccm', 'statuts'], $this->roles('SOC-SA'));

        // Les noms de l'étude restent : la régénération d'un acte retrouve son modèle par le nom.
        $this->assertModele(1, 'STATUT SARLU', 'modeles/societe/statuts-sarlu.docx', '2.2');
        $this->assertModele(88, 'STATUT SAS', 'modeles/societe/statuts-sas.docx', '2.3');
        $this->assertModele(80, 'Attestation de dépôt de capital SAS', 'modeles/societe/attestation-capital-sas.docx', '2.1');
        $this->assertModele(85, 'STATUT SASU', 'modeles/societe/statuts-sasu.docx', '2.2');
        $this->assertModele(93, 'Statuts SA', 'modeles/societe/statuts-sa.docx', '2.1');
        $this->assertModele(97, 'RCCM BIS SA', 'modeles/societe/rccm-bis-sa.docx', '2.1');
        $this->assertModele(98, 'Liste des souscripteurs SA', 'modeles/societe/liste-souscripteurs-sa.docx', '2.0');
        $this->assertSame('liste_souscripteurs', ModeleActe::find(98)->type_document);
        $this->assertSame('2.1', ModeleActe::where('chemin_fichier', 'modeles/societe/bulletin-sa.docx')->value('version'), 'Le bulletin des personnes physiques est installé.');

        // Les doublons sont désactivés, jamais supprimés.
        foreach ([92, 99, 100, 101, 102] as $id) {
            $this->assertFalse((bool) ModeleActe::find($id)->est_actif, "#{$id} devait être désactivé.");
        }
        $this->assertSame(0, ModeleActe::whereIn('nom', ['Statuts de SA', 'RCCM Mo Bis SA'])->count(), 'Aucun doublon SA créé par nom.');

        // Les gabarits installés sont ceux vérifiés ; les fichiers de l'étude ne sont pas touchés, et
        // ce qui n'est pas une constitution non plus.
        $this->assertSame(
            file_get_contents(base_path('Documents reçus/Modèles finaux 2026-11/SARLU/statuts-sarlu.docx')),
            Storage::disk('local')->get('modeles/societe/statuts-sarlu.docx'),
        );
        $this->assertSame("fichier de l'étude : statuts-sarlu-balises.docx", Storage::disk('local')->get('statuts-sarlu-balises.docx'));
        $this->assertModele(71, 'RCCM DISOLLUTION', 'rccm-sarlu-balises.docx', '1.0');
        $this->assertTrue((bool) ModeleActe::find(71)->est_actif);
        $this->assertModele(47, 'Statuts mis à jour', 'statuts-sarlu-balises.docx', '1.0');
    }

    private function migrer(): void
    {
        foreach (self::MIGRATIONS as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
    }

    private function assertModele(int $id, string $nom, string $chemin, string $version): void
    {
        $m = ModeleActe::findOrFail($id);
        $this->assertSame([$nom, $chemin, $version], [$m->nom, $m->chemin_fichier, $m->version], "#{$id}");
    }

    /** @return list<string> */
    private function roles(string $code): array
    {
        $prevus = array_filter(
            app(ActesGeneratorService::class)->actesPrevus(TypeActe::where('code', $code)->firstOrFail()),
            fn ($a) => $a['a_gabarit'],
        );
        foreach ($prevus as $a) {
            $this->assertTrue(Storage::disk('local')->exists($a['modele']->chemin_fichier), "{$code} : « {$a['nom']} » sans fichier.");
        }
        $roles = array_column($prevus, 'type_document');
        sort($roles);

        return $roles;
    }
}
