<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Enums\VarianteVente;
use App\Models\Bareme;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Services\DossierStepService;
use App\Support\DocumentsVente;
use App\Support\VariantesTypeActe;
use Database\Seeders\ModeleActeSeeder;
use Database\Seeders\ModelesVenteSeeder;
use Database\Seeders\TypeActeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Module Vente, lot 2 : variantes, vente de meubles, documents par dossier. Personnes et biens inventés. */
class VenteLot2Test extends TestCase
{
    use RefreshDatabase;

    private const SOCIETE = 'Personne morale';

    private User $admin;

    /** @var array<int, string> */
    private array $aSupprimer = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur, RoleUtilisateur::Notaire]);
        $this->admin->forceFill(['initiales' => 'ZZ'])->save();
        $this->seed(TypeActeSeeder::class);
        // Les modèles déposés par la migration l'ont été sur le disque réel, pas sur le disque simulé.
        ModeleActe::query()->delete();
    }

    protected function tearDown(): void
    {
        foreach ($this->aSupprimer as $reference) {
            File::deleteDirectory(storage_path('app/public/documents/' . $reference));
        }
        parent::tearDown();
    }

    private function dossier(string $code, array $donnees = [], EtapeDossier $etape = EtapeDossier::Edition): Dossier
    {
        $dossier = Dossier::create([
            'reference' => 'TST-VT2-' . fake()->unique()->numerify('######'),
            'type_acte_id' => TypeActe::where('code', $code)->value('id'), 'etape' => $etape,
            'redacteur_id' => $this->admin->id, 'notaire_id' => $this->admin->id, 'objet' => 'Vente fictive de test',
        ]);
        $dossier->questionnaire()->create(['donnees' => $donnees]);
        $this->aSupprimer[] = $dossier->reference;

        return $dossier->fresh();
    }

    private function noms(Dossier $dossier): array
    {
        return $dossier->documents()->orderBy('id')->pluck('nom')->all();
    }

    private function types(Dossier $dossier): array
    {
        return $dossier->documents()->orderBy('id')->pluck('categorie')->sort()->values()->all();
    }

    public function test_la_variante_croise_la_nature_du_vendeur_et_celle_de_l_acheteur(): void
    {
        $cas = [
            'personne_personne' => [],
            'personne_societe'  => ['acq.type_personne' => self::SOCIETE],
            'societe_personne'  => ['pp.type_personne' => self::SOCIETE, 'acq.type_personne' => 'Personne physique'],
            'societe_societe'   => ['pp.type_personne' => self::SOCIETE, 'acq.type_personne' => self::SOCIETE],
        ];
        foreach (['VTE-IMM', 'VTE-SAN', 'VTE-MEU'] as $code) {
            foreach ($cas as $attendu => $donnees) {
                $this->assertSame([$attendu], VariantesTypeActe::valeursDuDossier($this->dossier($code, $donnees)));
            }
        }
    }

    public function test_chaque_variante_produit_son_contrat_et_sa_page_de_garde(): void
    {
        ModelesVenteSeeder::installer();

        foreach (['VTE-SAN', 'VTE-MEU'] as $code) {
            foreach (VarianteVente::ordinaires() as $variante) {
                [$v, $a] = array_map(fn ($n) => $n === 'societe' ? self::SOCIETE : 'Personne physique', explode('_', $variante->value));
                $dossier = $this->dossier($code, ['pp.type_personne' => $v, 'acq.type_personne' => $a]);
                app(ActesGeneratorService::class)->produireActes($dossier);

                $noms = $this->noms($dossier);
                $this->assertCount(2, $noms, "{$code} {$variante->value}");
                foreach ($noms as $nom) {
                    $this->assertStringEndsWith(mb_strtolower($variante->label()), $nom);
                }
                $this->assertSame(['acte_principal', 'page_garde'], $this->types($dossier));
            }
        }
    }

    public function test_changer_la_nature_d_une_partie_change_le_modele_sans_doubler_l_acte(): void
    {
        ModelesVenteSeeder::installer();
        $dossier = $this->dossier('VTE-MEU');
        $service = app(ActesGeneratorService::class);
        $service->produireActes($dossier);

        $dossier->questionnaire->update(['donnees' => ['acq.type_personne' => self::SOCIETE]]);
        $dossier = $dossier->fresh();
        foreach ($dossier->documents as $document) {
            $this->assertTrue($service->regenererDocument($document));
        }
        $service->produireActes($dossier->fresh());

        $this->assertCount(2, $this->noms($dossier));
        foreach ($this->noms($dossier) as $nom) {
            $this->assertStringEndsWith('vendeur personne, acheteur société', $nom);
        }
    }

    public function test_la_preselection_suit_les_reponses(): void
    {
        $edition = EtapeDossier::Edition;
        $retenu  = fn (string $type, array $donnees, $etape = null) => DocumentsVente::estRetenu($type, $donnees, $etape ?? $edition);

        $this->assertTrue($retenu('acte_principal', []));
        $this->assertTrue($retenu('page_garde', []));
        foreach (DocumentsVente::FACULTATIFS as $type) {
            $this->assertFalse($retenu($type, []), $type);
        }
        $this->assertTrue($retenu('bordereau', [], EtapeDossier::Formalites));
        $this->assertTrue($retenu('procuration', ['procuration.par_etude' => true]));
        $this->assertTrue($retenu('pv_societe', ['acq.type_personne' => self::SOCIETE]));
        // Le texte fourni autorise un achat : jamais pour une société qui vend.
        $this->assertFalse($retenu('pv_societe', ['pp.type_personne' => self::SOCIETE]));

        foreach (DocumentsVente::ISSUES as $type => $issue) {
            $retenus = array_filter(array_keys(DocumentsVente::ISSUES), fn ($t) => $retenu($t, ['bien.occupe' => true, 'bien.occupation_issue' => $issue]));
            $this->assertSame([$type], array_values($retenus));
            $this->assertFalse($retenu($type, ['bien.occupe' => false, 'bien.occupation_issue' => $issue]));
        }
        $this->assertFalse(DocumentsVente::estRetenu('quittance', [], EtapeDossier::Formalites, ['quittance' => true]));
    }

    public function test_le_choix_de_l_etude_l_emporte_et_s_efface_en_revenant_a_la_preselection(): void
    {
        ModelesVenteSeeder::installer();
        $dossier = $this->dossier('VTE-IMM');
        $url     = "/dossiers/{$dossier->reference}/documents-choisis";
        $this->actingAs($this->admin);

        $this->patch($url, ['type' => 'procuration', 'coche' => true])->assertSessionHasNoErrors();
        $this->patch($url, ['type' => 'page_garde', 'coche' => false])->assertSessionHasNoErrors();
        $this->assertSame(['procuration' => true, 'page_garde' => false], $dossier->fresh()->documents_choisis);

        $this->post("/dossiers/{$dossier->reference}/generer-documents")->assertSessionHas('success');
        $this->assertSame(['acte_principal', 'procuration'], $this->types($dossier));

        $this->patch($url, ['type' => 'procuration', 'coche' => false]);
        $this->patch($url, ['type' => 'page_garde', 'coche' => true]);
        $this->assertNull($dossier->fresh()->documents_choisis);

        $this->patch($url, ['type' => 'quittance', 'coche' => true])->assertSessionHasErrors('type');
        $this->patch($url, ['type' => 'inconnu', 'coche' => true])->assertSessionHasErrors('type');
    }

    public function test_le_bordereau_est_produit_en_entrant_aux_formalites(): void
    {
        ModelesVenteSeeder::installer();
        $dossier = $this->dossier('VTE-IMM');
        app(ActesGeneratorService::class)->produireActes($dossier);
        $this->assertNotContains('bordereau', $this->types($dossier));

        $dossier->update(['etape' => EtapeDossier::Signature, 'date_signature_client' => '2026-12-01', 'date_signature_notaire' => '2026-12-01']);
        app(DossierStepService::class)->avancer($dossier->fresh(), $this->admin);

        $this->assertSame(['acte_principal', 'bordereau', 'page_garde'], $this->types($dossier));
        // Plus aucun autre document ne se choisit une fois les actes signés.
        $this->actingAs($this->admin)->patch("/dossiers/{$dossier->reference}/documents-choisis", ['type' => 'procuration', 'coche' => true])
            ->assertSessionHasErrors('type');
        $bordereau = $dossier->documents()->where('categorie', 'bordereau')->first();
        $contrat   = $dossier->documents()->where('categorie', 'acte_principal')->first();
        $this->assertTrue($this->admin->can('corriger', $bordereau));
        $this->assertFalse($this->admin->can('corriger', $contrat));
    }

    public function test_les_quittances_se_produisent_une_par_versement_et_se_refont(): void
    {
        ModelesVenteSeeder::installer();
        $dossier = $this->dossier('VTE-IMM', [], EtapeDossier::Formalites);
        $acompte = ModeleActe::where('nom', "Quittance d'acompte de vente avec titre foncier — vendeur personne, acheteur personne")->value('id');
        $solde   = ModeleActe::where('nom', 'Quittance de solde de vente avec titre foncier — vendeur personne, acheteur personne')->value('id');
        $this->actingAs($this->admin);

        foreach ([$acompte, $acompte, $solde] as $modele) {
            $this->post("/dossiers/{$dossier->reference}/quittances", ['modele_acte_id' => $modele])
                ->assertSessionHasNoErrors()->assertSessionHas('success');
        }
        $this->assertSame(["Quittance d'acompte de vente avec titre foncier — vendeur personne, acheteur personne n° 1", "Quittance d'acompte de vente avec titre foncier — vendeur personne, acheteur personne n° 2", 'Quittance de solde de vente avec titre foncier — vendeur personne, acheteur personne n° 3'], $this->noms($dossier));
        // Produites après la signature, elles portent aussitôt leur numéro de l'étude.
        $this->assertSame(3, $dossier->documents()->whereNotNull('numero_etude')->distinct()->count('numero_etude'));

        $this->assertTrue(app(ActesGeneratorService::class)->regenererDocument($dossier->documents()->first()));

        // Un modèle d'un autre type de vente est refusé, comme un dossier archivé.
        $autre = ModeleActe::where('nom', 'like', 'Quittance de vente sans titre foncier%')->value('id');
        $this->post("/dossiers/{$dossier->reference}/quittances", ['modele_acte_id' => $autre])->assertSessionHasErrors('modele_acte_id');
        $dossier->update(['etape' => EtapeDossier::Cloture]);
        $this->post("/dossiers/{$dossier->reference}/quittances", ['modele_acte_id' => $acompte])->assertForbidden();
    }

    public function test_un_collegue_etranger_au_dossier_ne_choisit_ni_ne_produit_rien(): void
    {
        ModelesVenteSeeder::installer();
        $dossier = $this->dossier('VTE-IMM');
        $autre   = User::factory()->create(['actif' => true]);
        $autre->syncRoles([RoleUtilisateur::Clerc]);

        $this->actingAs($autre)->patch("/dossiers/{$dossier->reference}/documents-choisis", ['type' => 'procuration', 'coche' => true])->assertForbidden();
        $this->post("/dossiers/{$dossier->reference}/quittances", ['modele_acte_id' => 1])->assertForbidden();
        $this->post("/dossiers/{$dossier->reference}/generer-documents")->assertForbidden();
    }

    public function test_l_apercu_de_creation_annonce_les_memes_documents(): void
    {
        ModelesVenteSeeder::installer();
        $type = TypeActe::where('code', 'VTE-MEU')->first();

        $actes = $this->actingAs($this->admin)->getJson("/types-actes/{$type->id}/actes-prevus?" . http_build_query([
            'donnees' => ['pp.type_personne' => self::SOCIETE],
        ]))->assertOk()->json('actes');

        $this->assertCount(2, $actes);
        foreach ($actes as $acte) {
            $this->assertStringEndsWith('vendeur société, acheteur personne', $acte['nom']);
        }
    }

    public function test_l_installation_respecte_les_modeles_deja_charges(): void
    {
        $this->seed(ModeleActeSeeder::class);
        $imm  = TypeActe::where('code', 'VTE-IMM')->value('id');
        $charge = function (string $nom, string $type, bool $actif) use ($imm) {
            $m = ModeleActe::create(['nom' => $nom, 'type_document' => $type, 'chemin_fichier' => 'modeles/vente/site-' . md5($nom) . '.docx', 'version' => '1', 'est_actif' => $actif]);
            $m->definirRoles([$type]);
            $m->rattachements()->create(['type_acte_id' => $imm, 'variante' => null]);

            return $m;
        };
        $contrat     = $charge('Contrat du site', 'acte_principal', true);
        $procuration = $charge('04 Procuration', 'annexe', false);
        $avant       = ModeleActe::pluck('est_actif', 'id');

        $precises = ModelesVenteSeeder::installer();

        // Ni activé, ni désactivé ; le type seul est précisé, et l'ancien rendu pour le retour arrière.
        $this->assertEquals($avant->all(), ModeleActe::whereIn('id', $avant->keys())->pluck('est_actif', 'id')->all());
        $this->assertSame([$procuration->id => 'annexe'], $precises);
        $this->assertSame('procuration', $procuration->fresh()->type_document);
        $this->assertSame(1, ModeleActe::pourTypeActe($imm)->where('type_document', 'procuration')->count());
        $this->assertSame([$contrat->id], ModeleActe::pourTypeActe($imm)->where('type_document', 'acte_principal')->where('est_actif', true)->pluck('id')->all());
        $this->assertFalse((bool) ModeleActe::where('chemin_fichier', 'modeles/vente/vente-sans-titre.docx')->value('est_actif'));

        $nombre = ModeleActe::count();
        $this->assertSame([], ModelesVenteSeeder::installer(), 'relancer ne change rien');
        $this->assertSame($nombre, ModeleActe::count());
    }

    public function test_la_migration_revient_en_arriere_et_repart_sans_perdre_l_etat(): void
    {
        $migration = require database_path('migrations/2026_12_29_110000_ouvrir_la_vente_de_meubles_et_installer_les_modeles.php');
        $migration->up();
        $etat = fn () => ModeleActe::orderBy('id')->pluck('est_actif', 'id')->all();
        ModeleActe::where('nom', 'Lettre de préavis au locataire')->update(['est_actif' => false]);
        $avant = $etat();

        $migration->down();
        $this->assertNotContains(true, $etat());
        $this->assertFalse((bool) TypeActe::where('code', 'VTE-MEU')->value('actif'));

        $migration->up();
        $this->assertSame($avant, $etat());
        $this->assertTrue((bool) TypeActe::where('code', 'VTE-MEU')->value('actif'));
    }

    public function test_la_vente_de_meubles_n_a_ni_conservation_ni_apip(): void
    {
        $type = TypeActe::where('code', 'VTE-MEU')->firstOrFail();
        $this->assertTrue((bool) $type->actif);

        $baremes = Bareme::where('type_acte_id', $type->id)->where('actif', true)->get();
        $this->assertEqualsCanonicalizing(['Honoraires', "Droits d'enregistrement", 'Timbres Fiscaux', 'Rôles'], $baremes->pluck('libelle')->all());
        $this->assertSame([], $baremes->whereIn('organisme', ['Conservation', 'APIP'])->all());
        $this->assertEquals(100000, $baremes->firstWhere('libelle', "Droits d'enregistrement")->montant_fixe);
    }

    public function test_les_listes_php_et_js_sont_identiques(): void
    {
        $js    = file_get_contents(resource_path('js/data/questionnaires.js'));
        $liste = function (string $nom) use ($js) {
            $this->assertSame(1, preg_match('/export const ' . $nom . ' = \[(.*?)\];/s', $js, $m), $nom);
            preg_match_all("/'([^']+)'/", $m[1], $valeurs);

            return $valeurs[1];
        };
        $this->assertSame(array_values(DocumentsVente::ISSUES), $liste('ISSUES_OCCUPATION'));
        $this->assertSame(DocumentsVente::CLES, $liste('CHAMPS_CHOIX_VENTE'));
    }

    public function test_les_autres_types_d_actes_ne_sont_pas_concernes(): void
    {
        foreach (['VTE-FDS', 'VTE-VEH', 'BAI-HAB', 'SOC-SARL'] as $code) {
            $dossier = $this->dossier($code);
            $this->assertNull(DocumentsVente::pourDossier($dossier));
            $this->assertFalse($this->admin->can('choisirDocuments', $dossier));
            $this->assertFalse($this->admin->can('produireQuittance', $dossier));
        }
    }
}
