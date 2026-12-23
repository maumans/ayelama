<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\MotifNonAbouti;
use App\Enums\RoleUtilisateur;
use App\Enums\StatutFacture;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\Formalite;
use App\Models\Revision;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\DossierStepService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** « Ce dossier n'a pas abouti » (décision #199) : arrêté, sorti du travail en cours, réouvrable. */
class DossierNonAboutiTest extends TestCase
{
    use RefreshDatabase;

    private User $notaire;

    private User $clerc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->notaire = $this->membre(RoleUtilisateur::Notaire);
        $this->clerc   = $this->membre(RoleUtilisateur::Clerc);
    }

    private function membre(RoleUtilisateur $role): User
    {
        $user = User::factory()->create(['actif' => true]);
        $user->syncRoles([$role]);

        return $user->fresh();
    }

    private function dossier(EtapeDossier $etape = EtapeDossier::Edition, array $plus = []): Dossier
    {
        $type = TypeActe::firstOrCreate(['code' => 'TST-NAB'], ['label' => 'Type de test', 'categorie' => 'procuration']);

        return Dossier::create([
            'reference'    => 'TST-2026-' . fake()->unique()->numerify('####'),
            'type_acte_id' => $type->id,
            'etape'        => $etape,
            'redacteur_id' => $this->clerc->id,
            'notaire_id'   => $this->notaire->id,
            'objet'        => 'Vente qui tombe',
            'echeance'     => now()->subDay(),
            ...$plus,
        ]);
    }

    private function arreter(Dossier $dossier): Dossier
    {
        return app(DossierStepService::class)->declarerNonAbouti($dossier, $this->notaire, MotifNonAbouti::ClientRenonce)->fresh();
    }

    public function test_le_notaire_declare_le_dossier_non_abouti_sans_en_changer_l_etape(): void
    {
        $dossier = $this->dossier(EtapeDossier::Signature);

        $this->actingAs($this->notaire)
            ->post("/dossiers/{$dossier->reference}/non-abouti", ['motif' => 'client_renonce', 'precision' => 'Part à l\'étranger'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $dossier->refresh();
        $this->assertTrue($dossier->estNonAbouti());
        $this->assertSame(EtapeDossier::Signature, $dossier->etape);
        $this->assertSame(MotifNonAbouti::ClientRenonce, $dossier->non_abouti_motif);
        $this->assertSame($this->notaire->id, $dossier->non_abouti_par_id);
        $this->assertDatabaseHas('journal_activites', ['dossier_id' => $dossier->id, 'type' => 'non_abouti']);
    }

    public function test_le_motif_est_exige_et_autre_se_precise(): void
    {
        $url = "/dossiers/{$this->dossier()->reference}/non-abouti";
        $this->actingAs($this->notaire);

        $this->post($url, [])->assertSessionHasErrors('motif');
        $this->post($url, ['motif' => 'inconnu'])->assertSessionHasErrors('motif');
        $this->post($url, ['motif' => 'autre'])->assertSessionHasErrors('precision');
        $this->assertSame(0, Dossier::nonAboutis()->count());
    }

    public function test_le_redacteur_ne_decide_pas_seul(): void
    {
        $dossier = $this->dossier();
        $this->actingAs($this->clerc)->post("/dossiers/{$dossier->reference}/non-abouti", ['motif' => 'client_renonce'])->assertForbidden();

        $this->arreter($dossier);
        $this->actingAs($this->clerc)->delete("/dossiers/{$dossier->reference}/non-abouti")->assertForbidden();
    }

    /** L'exhaustivité vient de l'enum : une étape ajoutée devra être rangée d'un côté ou de l'autre. */
    #[DataProvider('etapes')]
    public function test_seul_un_dossier_dont_les_formalites_ne_sont_pas_accomplies_peut_echouer(EtapeDossier $etape, bool $permis): void
    {
        $this->assertSame($permis, $this->notaire->can('declarerNonAbouti', $this->dossier($etape)));
    }

    public static function etapes(): iterable
    {
        foreach (EtapeDossier::cases() as $etape) {
            yield $etape->value => [$etape, ! in_array($etape, [EtapeDossier::Expedition, EtapeDossier::Cloture], true)];
        }
    }

    public function test_le_dossier_est_fige_a_toutes_les_etapes_sauf_la_facturation(): void
    {
        $admin = $this->membre(RoleUtilisateur::Administrateur);
        $gestes = ['update', 'avancer', 'delete', 'reviser', 'gererPieces', 'genererDocuments', 'modifierObjet',
            'modifierQuestionnaire', 'enregistrerSignatures', 'gererFormalites', 'cloturerDocuments', 'genererCourriers'];

        foreach (EtapeDossier::cases() as $etape) {
            if ($etape->ordre() > EtapeDossier::Formalites->ordre()) continue;
            $dossier  = $this->arreter($this->dossier($etape));
            $revision = Revision::create(['dossier_id' => $dossier->id, 'statut' => 'en_attente']);
            $acte     = $dossier->documents()->create(['nom' => 'Acte', 'categorie' => 'statuts', 'statut' => 'a_editer']);

            foreach ($gestes as $geste) {
                $this->assertFalse($admin->can($geste, $dossier), "{$geste} à l'étape {$etape->value}");
            }
            $this->assertFalse($admin->can('update', $revision->fresh()));
            $this->assertFalse($admin->can('corriger', $acte->fresh()));
            $this->assertFalse($admin->can('supprimer', $acte->fresh()));
            $this->assertTrue($admin->can('view', $dossier));
            $this->assertTrue($admin->can('gererFacturation', $dossier));
        }
    }

    public function test_le_service_refuse_aussi_d_avancer_ou_de_reculer(): void
    {
        $dossier = $this->arreter($this->dossier());

        foreach (['avancer', 'reculer'] as $geste) {
            try {
                app(DossierStepService::class)->{$geste}($dossier, $this->notaire);
                $this->fail("{$geste} aurait dû être refusé");
            } catch (ValidationException $e) {
                $this->assertStringContainsString('non abouti', $e->getMessage());
            }
        }
    }

    public function test_il_quitte_le_travail_en_cours_et_les_alertes(): void
    {
        $dossier = $this->dossier(EtapeDossier::Revision);
        $demarche = $this->dossier(EtapeDossier::Formalites);
        Formalite::create(['dossier_id' => $demarche->id, 'organisme' => 'rccm', 'statut' => 'a_deposer', 'echeance_at' => now()->subDay()]);

        $mesurer = fn () => [Dossier::enCours()->count(), Dossier::enRevision()->count(), Dossier::echeanceUrgente()->count(), Formalite::urgentes()->count()];
        $this->assertSame([2, 1, 2, 1], $mesurer());

        $this->arreter($dossier);
        $this->arreter($demarche);

        $this->assertSame([0, 0, 0, 0], $mesurer());
        $this->assertFalse($dossier->fresh()->estEnRetard());
    }

    public function test_la_liste_l_ecarte_mais_la_recherche_et_le_filtre_le_trouvent(): void
    {
        $actif  = $this->dossier();
        $arrete = $this->arreter($this->dossier());
        $this->actingAs($this->notaire);

        $references = function (string $url) {
            $vues = [];
            $this->get($url)->assertOk()->assertInertia(function (AssertableInertia $p) use (&$vues) {
                $vues = collect($p->toArray()['props']['dossiers']['data'])->pluck('reference')->all();
            });

            return $vues;
        };

        $this->assertSame([$actif->reference], $references('/dossiers'));
        $this->assertSame([$arrete->reference], $references('/dossiers?non_aboutis=1'));
        $this->assertSame([$arrete->reference], $references("/dossiers?q={$arrete->reference}"));
    }

    public function test_une_proforma_n_est_plus_attendue_mais_une_facture_emise_reste_due(): void
    {
        $dossier = $this->dossier();
        $lignes = fn (StatutFacture $s) => Facture::create(['dossier_id' => $dossier->id, 'statut' => $s, 'total_chiffres' => 1000]);
        $proforma = $lignes(StatutFacture::Proforma);
        $emise    = $lignes(StatutFacture::Emise);

        $this->assertCount(2, Facture::aEncaisserOuEncaissees()->get());
        $this->arreter($dossier);
        $this->assertSame([$emise->id], Facture::aEncaisserOuEncaissees()->pluck('id')->all());
        $this->assertModelExists($proforma);
    }

    public function test_rouvrir_reprend_a_la_meme_etape(): void
    {
        $dossier = $this->arreter($this->dossier(EtapeDossier::Signature));

        $this->actingAs($this->notaire)->delete("/dossiers/{$dossier->reference}/non-abouti")->assertSessionHasNoErrors();

        $dossier->refresh();
        $this->assertFalse($dossier->estNonAbouti());
        $this->assertNull($dossier->non_abouti_motif);
        $this->assertSame(EtapeDossier::Signature, $dossier->etape);
        $this->assertTrue($this->notaire->can('update', $dossier));
        $this->assertDatabaseHas('journal_activites', ['dossier_id' => $dossier->id, 'type' => 'rouvert']);
    }

    public function test_la_fiche_dossier_affiche_l_arret(): void
    {
        $dossier = $this->arreter($this->dossier());

        $this->actingAs($this->notaire)->get("/dossiers/{$dossier->reference}")->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('dossier.nonAbouti.motif', 'Le client a renoncé')
                ->where('can.rouvrir', true)->where('can.declarerNonAbouti', false)->where('can.avancer', false)
                ->has('motifsNonAbouti', count(MotifNonAbouti::cases())));
    }
}
