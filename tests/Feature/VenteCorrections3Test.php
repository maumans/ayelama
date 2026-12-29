<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Bareme;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\CompteurPagesActes;
use App\Services\FacturationService;
use App\Services\FormaliteGenerationService;
use App\Support\GrilleVente;
use Database\Seeders\TypeActeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Corrections du 29 décembre, lot 3 : la note de frais d'une vente. Montants et parties inventés. */
class VenteCorrections3Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['actes.conversion_pdf.binaire' => 'faux-convertisseur']);
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur]);
        $this->seed(TypeActeSeeder::class);
        Bareme::query()->delete();
        // L'état du site : les anciennes lignes, toutes actives, puis la grille du lot 6.
        foreach (['VTE-IMM', 'VTE-SAN'] as $code) {
            $id = TypeActe::where('code', $code)->value('id');
            foreach ([['Impots', "Droits d'enregistrement", 2, null, true], ['Conservation', 'Frais de mutation Conservation Foncière', 2, null, true],
                ['Impots', 'Timbres fiscaux & rôles', null, 50000, false], ['APIP', 'Enregistrement APIP', null, 150000, true],
                ['Impots', 'Timbres fiscaux', null, 2000, false]] as [$organisme, $libelle, $taux, $fixe, $formalite]) {
                Bareme::create(['type_acte_id' => $id, 'organisme' => $organisme, 'libelle' => $libelle, 'taux' => $taux, 'montant_fixe' => $fixe, 'nature' => 'debours',
                    'base_calcul' => $fixe ? 'montant_fixe' : 'valeur_acte', 'quantite_defaut' => 1, 'genere_formalite' => $formalite, 'actif' => true]);
            }
        }
        GrilleVente::poser();
        $this->actingAs($this->admin);
    }

    private function migration(): object
    {
        return require database_path('migrations/2027_01_02_110000_retirer_les_lignes_en_trop_de_la_note_des_ventes.php');
    }

    private function dossier(string $code): Dossier
    {
        $dossier = Dossier::create(['reference' => 'TST-VC3-' . fake()->unique()->numerify('######'), 'type_acte_id' => TypeActe::where('code', $code)->value('id'),
            'etape' => EtapeDossier::Edition, 'redacteur_id' => $this->admin->id, 'notaire_id' => $this->admin->id, 'objet' => 'Vente fictive']);
        $dossier->questionnaire()->create(['donnees' => ['bien.prix_vente_chiffres' => '100000000', 'pp.prenom_nom' => 'Zz VENDEUR', 'acq.prenom_nom' => 'Zz ACHETEUR']]);

        return $dossier->fresh();
    }

    public function test_les_lignes_en_trop_quittent_la_note_et_les_formalites(): void
    {
        $avant = Bareme::orderBy('id')->get()->map->getAttributes()->all();
        $this->assertContains('Timbres fiscaux & rôles', app(FacturationService::class)->genererFacture($this->dossier('VTE-IMM'))->lignes->pluck('designation')->all(), 'Le défaut signalé.');
        $this->migration()->up();

        foreach (['VTE-IMM', 'VTE-SAN'] as $code) {
            $dossier = $this->dossier($code);
            $note = app(FacturationService::class)->genererFacture($dossier);
            $this->assertSame(['honoraires', 'enregistrement', 'virement', 'enquete', 'timbres', 'consentement', 'roles', 'debours'], $note->lignes->pluck('cle')->all(), $code);
            $note->definirPages(10);
            // 5 % + 5 % de 100 millions, 6 millions de forfaits, 10 pages à 2 000 et à 5 000.
            $this->assertEquals(16_070_000, $note->fresh()->total_chiffres);

            app(FormaliteGenerationService::class)->genererFormalites($dossier);
            $formalites = $dossier->formalites()->pluck('libelle')->all();
            $this->assertNotContains('Enregistrement APIP', $formalites);
            $this->assertSame($code === 'VTE-IMM', in_array('Frais de mutation Conservation Foncière', $formalites, true), $code);

            // Proposée sans être comptée, dans les deux ventes.
            $mutation = Bareme::where('type_acte_id', $dossier->type_acte_id)->where('cle', 'mutation')->sole();
            $this->post("/factures/{$note->id}/facultatives/{$mutation->id}")->assertSessionHasNoErrors();
            $this->assertEquals(18_070_000, $note->fresh()->total_chiffres);
        }

        $this->migration()->down();
        $sansDate = fn (array $lignes) => array_map(fn (array $l) => array_diff_key($l, ['updated_at' => 1]), $lignes);
        $this->assertEquals($sansDate($avant), $sansDate(Bareme::orderBy('id')->get()->map->getAttributes()->all()));
    }

    public function test_les_pages_de_l_acte_font_la_quantite_et_leur_absence_bloque_l_emission(): void
    {
        $this->migration()->up();
        $dossier = $this->dossier('VTE-SAN');
        $note = app(FacturationService::class)->genererFacture($dossier);
        try {
            $note->fresh()->emettre();
            $this->fail('Une facture sans nombre de pages ne doit pas partir.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString("pour une vente : l'acte, sans la page de garde", $e->getMessage());
        }

        foreach (['acte_principal' => 14, 'page_garde' => 1, 'bordereau' => 2] as $categorie => $pages) {
            $document = $dossier->documents()->create(['nom' => "Fictif {$categorie}", 'categorie' => $categorie]);
            $chemin = "documents/{$dossier->reference}/{$categorie}.docx";
            Storage::disk('public')->put($chemin, "contenu fictif {$categorie} " . uniqid());
            $version = $document->versions()->create(['numero' => 1, 'chemin_fichier' => $chemin, 'source' => 'generation', 'auteur_id' => $this->admin->id]);
            $document->update(['version_actuelle_id' => $version->id]);
            app(CompteurPagesActes::class)->memoriser(Storage::disk('public')->path($chemin), $pages);
        }
        $this->post("/dossiers/{$dossier->reference}/facture/recalculer")->assertSessionHasNoErrors();
        $note = Facture::where('dossier_id', $dossier->id)->sole();
        $this->assertSame(14, (int) $note->nb_pages);
        $this->assertEquals([28000, 70000], $note->lignes->whereIn('cle', ['timbres', 'roles'])->map->total()->values()->all());

        // Modifiable à la main.
        $note->definirPages(15);
        $this->assertEquals([30000, 75000], $note->fresh()->lignes->whereIn('cle', ['timbres', 'roles'])->map->total()->values()->all());
        $this->assertFalse($note->fresh()->emettre()->estProforma());
    }
}
