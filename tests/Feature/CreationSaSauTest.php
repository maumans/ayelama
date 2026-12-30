<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Models\Partie;
use App\Models\Questionnaire;
use App\Models\Societe;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Services\ActesRequisService;
use App\Services\ClientProjectionService;
use App\Services\ReglesSocieteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Création d'une SA et d'une SAU — contrôle du 29 décembre 2026, lots 2 et 3.
 *
 * Toutes les personnes et les sociétés sont inventées.
 */
class CreationSaSauTest extends TestCase
{
    use RefreshDatabase;

    private string $stockage;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->stockage = sys_get_temp_dir() . '/ayelema-creation-' . uniqid();
        File::ensureDirectoryExists($this->stockage . '/app/public');
        $this->app->useStoragePath($this->stockage);
        config(['filesystems.disks.public.root' => $this->stockage . '/app/public', 'actes.conversion_pdf.binaire' => '']);
        Storage::forgetDisk('public');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->stockage);
        parent::tearDown();
    }

    // ── 2.1, 2.2 : les actes que l'étude n'a pas fournis ────────────────────

    public function test_une_sau_avec_conseil_signale_ses_quatre_actes_sans_modele(): void
    {
        $this->seed([\Database\Seeders\TypeActeSeeder::class, \Database\Seeders\ModeleActeSeeder::class]);
        $dossier = $this->dossier('SOC-SAU', ['soc.mode_administration' => "Conseil d'Administration"]);

        $absents = collect(app(ActesRequisService::class)->absents($dossier))->pluck('type_document');
        foreach (['statuts', 'pv_constitutif', 'pv_ca', 'insertion'] as $type) {
            $this->assertContains($type, $absents, $type);
        }
        $this->assertContains('actes_requis', array_column(app(ActesRequisService::class)->blocages($dossier), 'cle'));
    }

    public function test_une_sau_avec_administrateur_general_signale_son_insertion(): void
    {
        $this->seed([\Database\Seeders\TypeActeSeeder::class, \Database\Seeders\ModeleActeSeeder::class]);
        $dossier = $this->dossier('SOC-SAU', ['soc.mode_administration' => 'Administrateur Général']);

        $absents = collect(app(ActesRequisService::class)->absents($dossier))->pluck('type_document');
        $this->assertContains('insertion', $absents);
        $this->assertNotContains('pv_ca', $absents);
    }

    // ── 2.3 : l'attestation de dépôt ────────────────────────────────────────

    public static function formes(): array
    {
        return [
            'SA' => ['SA', '2026-12/SA'], 'SAS' => ['SAS', '2026-12/SAS'], 'SASU' => ['SASU', '2026-12/SASU'], 'SAU' => ['SAU', '2026-12/SAU'],
            'SARL' => ['SARL', '2026-11/SARL'], 'SARLU' => ['SARLU', '2026-11/SARLU'],
        ];
    }

    #[DataProvider('formes')]
    public function test_lattestation_certifie_le_montant_libere(string $forme, string $dossierModeles): void
    {
        $modele  = glob(base_path("Documents reçus/Modèles finaux {$dossierModeles}/attestation-capital-*.docx"))[0];
        $donnees = ['soc.denomination' => 'BAOBAB', 'soc.capital_chiffres' => '200000000'];

        $partielle = $this->produire("SOC-{$forme}", $modele, $donnees + ['soc.capital_libere_chiffres' => '100000000']);
        $this->assertStringContainsString('la somme de CENT MILLIONS (100.000.000) FRANCS GUINEENS', $partielle);
        $this->assertStringContainsString('la libération partielle du Capital Social', $partielle);
        $this->assertStringNotContainsString('200.000.000', $partielle);

        $totale = $this->produire("SOC-{$forme}", $modele, $donnees + ['soc.capital_libere_chiffres' => '200000000']);
        $this->assertStringContainsString('DEUX CENTS MILLIONS (200.000.000)', $totale);
        $this->assertStringContainsString('la libération totale du Capital Social', $totale);
    }

    // ── 2.4 : le représentant saisi sans fiche ──────────────────────────────

    public function test_le_representant_dun_actionnaire_saisi_a_la_main_est_garde(): void
    {
        $saisie = [
            'repr_civilite' => 'Mme', 'repr_prenom_nom' => 'Nene DIALLO', 'repr_ne_a' => 'Labé', 'repr_date_naissance' => '04/02/1985',
            'repr_nationalite' => 'Guinéenne', 'repr_demeurant_ville' => 'Conakry', 'repr_commune' => 'Ratoma', 'repr_quartier' => 'Kipé',
            'repr_piece_type' => 'Passeport', 'repr_piece_numero' => 'T0000009', 'repr_piece_delivree_le' => '04/02/2021', 'repr_piece_delivree_a' => 'Conakry',
        ];

        foreach (['SOC-SA', 'SOC-SAU'] as $code) {
            $dossier = $this->dossier($code, ['actionnaires' => [['nom' => 'KORA SARL', 'type_personne' => 'Personne morale', 'est_represente' => true] + $saisie]]);
            $representant = Partie::create(['dossier_id' => $dossier->id, 'nom' => 'Nene DIALLO', 'role' => 'mandataire', 'cni' => 'T0000009']);
            Partie::create([
                'dossier_id' => $dossier->id, 'nom' => 'KORA SARL', 'role' => 'actionnaire', 'type_personne' => 'morale', 'donnees_bloc' => 'actionnaires', 'donnees_index' => 0,
                'represente_par_partie_id' => $representant->id, 'representation_motif' => 'organique', 'representation_qualite' => 'Gérante',
            ]);

            app(ClientProjectionService::class)->reprojeter($dossier->fresh());

            $ligne = $dossier->fresh()->questionnaire->donnees['actionnaires'][0];
            foreach ($saisie as $cle => $valeur) {
                $this->assertSame($valeur, $ligne[$cle] ?? null, "{$code} : {$cle}");
            }
        }
    }

    // ── 2.5 : les contrôles de la SA ────────────────────────────────────────

    public function test_un_nombre_dactions_incoherent_avec_le_capital_est_signale(): void
    {
        $donnees  = ['soc.capital_chiffres' => '100000000', 'soc.nombre_actions' => '2000', 'soc.valeur_nominale_chiffres' => '100000'];
        $anomalie = $this->anomalies('SOC-SA', $donnees)['soc_titres'][0];
        $this->assertStringContainsString('2 000 actions de 100 000 GNF font 200 000 000 GNF', $anomalie);

        $this->assertArrayNotHasKey('soc_titres', $this->anomalies('SOC-SA', ['soc.valeur_nominale_chiffres' => '50000'] + $donnees));
        $this->assertArrayHasKey('soc_titres', $this->anomalies('SOC-SARL', ['soc.capital_chiffres' => '1000000', 'soc.nombre_parts' => '10', 'soc.valeur_nominale_chiffres' => '1000']));
        $this->assertArrayNotHasKey('soc_titres', $this->anomalies('SOC-SARL', ['soc.capital_chiffres' => '1000000']));
    }

    public function test_un_conseil_de_moins_de_trois_administrateurs_est_signale(): void
    {
        $membres = fn (int $n) => ['administrateurs' => array_fill(0, $n, ['prenom_nom' => 'Awa CAMARA'])];

        $this->assertArrayHasKey('soc_administrateurs', $this->anomalies('SOC-SA', $membres(1)));
        $this->assertArrayNotHasKey('soc_administrateurs', $this->anomalies('SOC-SA', $membres(3)));
        $this->assertArrayHasKey('soc_administrateurs', $this->anomalies('SOC-SA', $membres(13)));
        $this->assertArrayHasKey('soc_administrateurs', $this->anomalies('SOC-SAU', $membres(2) + ['soc.mode_administration' => "Conseil d'Administration"]));
        $this->assertArrayNotHasKey('soc_administrateurs', $this->anomalies('SOC-SAU', $membres(0) + ['soc.mode_administration' => 'Administrateur Général']));
    }

    // ── Lot 3 : les tournures ───────────────────────────────────────────────

    private const SA = 'Documents reçus/Modèles finaux 2026-12/SA/';

    private const SAU = 'Documents reçus/Modèles finaux 2026-12/SAU/';

    public function test_linsertion_dune_sa_parle_de_ses_actionnaires(): void
    {
        $texte = $this->produire('SOC-SA', base_path(self::SA . 'insertion-sa.docx'), ['soc.denomination' => 'BAOBAB']);

        $this->assertStringContainsString('Les actionnaires ont nommé, pour une durée de deux', $texte);
        $this->assertStringNotContainsString('actionnaire unique', $texte);
        $this->assertStringNotContainsString('*-', $texte);
    }

    public function test_le_pv_du_conseil_saccorde_a_chacun(): void
    {
        $produire = fn (string $pca, string $dg, array $seance) => $this->produire('SOC-SA', base_path(self::SA . 'pv-ca-sa.docx'), [
            'soc.denomination' => 'BAOBAB',
            'actionnaires'     => [['nom' => 'KORA', 'type_personne' => 'Personne morale']],
            'administrateurs'  => [['fonction' => "Président du Conseil d'Administration", 'civilite' => $pca, 'prenom_nom' => 'Alpha SYLLA']],
            'dirigeants'       => [['fonction' => 'Directeur Général', 'civilite' => $dg, 'prenom_nom' => 'Claude CAMARA']],
        ] + $seance);

        $t = $produire('M.', 'Mme', ['soc.ca_president' => 'SYLLA Alpha', 'soc.ca_secretaire' => 'Madame Awa BAH']);
        $this->assertStringContainsString('Le président constate que', $t);
        $this->assertStringContainsString('Madame Awa BAH, est désignée secrétaire', $t);
        $this->assertStringContainsString('d’une part qu’il n’exerce', $t);
        $this->assertStringContainsString('d’autre part, qu’il ne cumule', $t);
        $this->assertMatchesRegularExpression('/en sa qualité du Président.*? est investi des/u', $t);
        $this->assertMatchesRegularExpression('/en sa qualité de Directeur Général est investie des/u', $t);
        $this->assertMatchesRegularExpression('/en qualité de Président Conseil d’Administration, le Conseil d’Administration le mandate/u', $t);
        $this->assertMatchesRegularExpression('/en qualité de Directeur Général, le Conseil d’Administration la mandate/u', $t);

        $t = $produire('Mme', 'M.', ['soc.ca_president' => 'Madame Alpha SYLLA']);
        $this->assertStringContainsString('La présidente constate que', $t);
        $this->assertStringContainsString('d’une part qu’elle n’exerce', $t);
        $this->assertStringContainsString('d’autre part, qu’elle ne cumule', $t);
        $this->assertMatchesRegularExpression('/en qualité de Directeur Général, le Conseil d’Administration le mandate/u', $t);
    }

    public function test_le_sigle_saisi_figure_aux_statuts_de_chaque_forme(): void
    {
        foreach (['SA' => '2026-12/SA', 'SAS' => '2026-12/SAS', 'SASU' => '2026-12/SASU', 'SARL' => '2026-11/SARL', 'SARLU' => '2026-11/SARLU'] as $forme => $dossier) {
            $modele = base_path("Documents reçus/Modèles finaux {$dossier}/statuts-" . strtolower($forme) . '.docx');

            $avec = $this->produire("SOC-{$forme}", $modele, ['soc.denomination' => 'BAOBAB', 'soc.sigle' => 'BB']);
            $this->assertStringContainsString('BAOBAB en abrégé « BB ».', $avec, $forme);
            $this->assertStringNotContainsString('en abrégé « BB »', $this->produire("SOC-{$forme}", $modele, ['soc.denomination' => 'BAOBAB']), $forme);
        }
    }

    public function test_lacte_de_depot_dune_sau_saccorde_au_requerant(): void
    {
        $modele = base_path(self::SAU . 'depot-actes-sau.docx');

        $homme = $this->produire('SOC-SAU', $modele, ['requerant.civilite' => 'M.', 'requerant.prenom_nom' => 'Alpha SYLLA']);
        $this->assertStringContainsString('En outre, ledit requérant requiert, par les présentes', $homme);
        $this->assertStringContainsString('LEQUEL requérant', $homme);

        $femme = $this->produire('SOC-SAU', $modele, ['requerant.civilite' => 'Mme', 'requerant.prenom_nom' => 'Awa BAH']);
        $this->assertStringContainsString('En outre, ladite requérante requiert, par les présentes', $femme);
        $this->assertStringContainsString('LAQUELLE requérante', $femme);
        $this->assertStringContainsString('LADITE requérante', $femme);
        $this->assertDoesNotMatchRegularExpression('/\b(ledit|lequel) requérant\b/iu', $femme);
    }

    public function test_les_statuts_mis_a_jour_gardent_les_accords_de_la_constitution(): void
    {
        $dossier = $this->dossier('SOC-SAU', [
            'soc.mode_administration' => 'Administrateur Général', 'soc.denomination' => 'BAOBAB',
            'soc.siege_quartier' => 'Kipé', 'soc.siege_commune' => 'Ratoma', 'soc.siege_ville' => 'Conakry',
            'actionnaires' => [['nom' => 'KORA', 'type_personne' => 'Personne morale']],
        ]);
        Storage::disk('local')->put('modeles/statuts.docx', file_get_contents(base_path(self::SAU . 'statuts-sau.docx')));
        ModeleActe::create(['nom' => 'Statuts', 'type_document' => 'statuts', 'chemin_fichier' => 'modeles/statuts.docx', 'est_actif' => true])
            ->typesActes()->sync([$dossier->type_acte_id]);
        app(ActesGeneratorService::class)->genererActesDepuisModeles($dossier);
        $dossier->update(['etape' => EtapeDossier::Cloture]);

        $societe = Societe::create(['denomination' => 'BAOBAB', 'forme' => 'SAU', 'dossier_id' => $dossier->id]);
        $modif   = $this->dossier('SOC-MOD', [
            'modif.types' => ['Transfert du siège social'], 'soc.forme' => 'SAU', 'modif.siege_nouveau_quartier' => 'Taouyah',
            'modif.siege_nouveau_commune' => 'Dixinn', 'modif.siege_nouveau_ville' => 'Conakry',
        ]);
        $modif->update(['societe_id' => $societe->id]);
        app(ActesGeneratorService::class)->genererActesDepuisModeles($modif->fresh());

        $statuts = $modif->documents()->where('categorie', 'statuts_maj')->sole();
        $texte   = $this->texteDe($statuts->versionActuelle->chemin_fichier);
        $this->assertStringContainsString('TAOUYAH', $texte);
        $this->assertStringContainsString('LAQUELLE, conformément', $texte);
    }

    public function test_lacte_de_depot_dune_succursale_saccorde_au_requerant(): void
    {
        $modele = base_path('Documents reçus/Modèles succursale 2026-12-24/depot-actes-succursale.docx');

        $femme = $this->produire('SOC-SUC', $modele, ['ger.civilite' => 'Mme', 'ger.prenom_nom' => 'Awa BAH']);
        $this->assertStringContainsString('LAQUELLE Requérante', $femme);
        $this->assertStringContainsString('En outre, ladite comparante', $femme);
        $this->assertDoesNotMatchRegularExpression('/\b(ledit|lequel|le)\s+requérant\b/u', $femme);
        $this->assertStringContainsString('LEQUEL Requérant', $this->produire('SOC-SUC', $modele, ['ger.civilite' => 'M.', 'ger.prenom_nom' => 'Alpha BAH']));
    }

    public function test_le_bulletin_dune_societe_ne_reclame_pas_le_domicile_de_son_representant(): void
    {
        $dossier = $this->dossier('SOC-SAU', ['actionnaires' => [[
            'nom' => 'KORA', 'type_personne' => 'Personne morale', 'repr_civilite' => 'M.', 'repr_prenom_nom' => 'Paul SYLLA',
        ]]]);
        Storage::disk('local')->put('modeles/essai.docx', file_get_contents(base_path(self::SAU . 'bulletin-sau.docx')));
        $service = app(ActesGeneratorService::class);
        $service->genererDocument($dossier, 'essai.docx', 'essai');

        $vides = json_encode((fn () => $this->champsVides)->call($service), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('comparant', $vides);
    }

    public function test_le_bulletin_dune_societe_actionnaire_ne_se_repete_pas(): void
    {
        $texte = $this->produire('SOC-SAU', base_path(self::SAU . 'bulletin-sau.docx'), [
            'actionnaires' => [['nom' => 'KORA', 'type_personne' => 'Personne morale']],
        ]);

        $this->assertStringContainsString('de la société dénommée KORA,', $texte);
    }

    // ── Outils ──────────────────────────────────────────────────────────────

    private function anomalies(string $code, array $donnees): array
    {
        return app(ReglesSocieteService::class)->anomalies($this->dossier($code, $donnees));
    }

    private function dossier(string $code, array $donnees): Dossier
    {
        $type    = TypeActe::firstOrCreate(['code' => $code], ['label' => $code, 'categorie' => 'societe', 'prefixe_reference' => 'SOC']);
        $dossier = Dossier::create([
            'reference' => 'SOC-2099-' . fake()->unique()->numerify('####'), 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => User::factory()->create()->id, 'objet' => 'Dossier fictif de contrôle',
        ]);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $donnees]);

        return $dossier->fresh();
    }

    /** Le texte d'un acte, produit depuis un modèle réel de l'étude. */
    private function produire(string $code, string $modele, array $donnees): string
    {
        Storage::disk('local')->put('modeles/essai.docx', file_get_contents($modele));
        $chemin = app(ActesGeneratorService::class)->genererDocument($this->dossier($code, $donnees), 'essai.docx', 'essai');

        return $this->texteDe($chemin);
    }

    private function texteDe(string $chemin): string
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open(storage_path('app/public/' . $chemin)));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return str_replace("\u{00A0}", ' ', html_entity_decode(preg_replace('/<[^>]+>/', '', str_replace('</w:p>', "\n", $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }
}
