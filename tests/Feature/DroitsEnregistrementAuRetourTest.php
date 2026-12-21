<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Enums\StatutFacture;
use App\Enums\StatutFormalite;
use App\Models\Bareme;
use App\Models\CompteBancaire;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\Formalite;
use App\Models\Paiement;
use App\Models\Questionnaire;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\FacturationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Les droits d'enregistrement se comportent comme toute ligne de la note (choix de l'étude,
 * 2026-12-17) : le prix du barème par défaut — 0 —, puis le montant saisi au retour des Impôts,
 * reporté directement sur la note du dossier.
 *
 * Remplace `FactureComplementaireTest` : du 2026-11-23 au 2026-12-17, ce montant établissait une
 * facture complémentaire, que l'étude n'avait jamais demandée (aucune n'a été établie).
 */
class DroitsEnregistrementAuRetourTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Dossier $dossier;
    private Formalite $impots;
    private Facture $principale;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur]);

        $type = TypeActe::firstOrCreate(['code' => 'SOC-SARLU'], ['label' => 'SARLU', 'categorie' => 'societe']);
        $droits = Bareme::create([
            'type_acte_id' => $type->id, 'organisme' => 'Impots', 'libelle' => "Droits d'enregistrement des Statuts et de la DNSV",
            'montant_fixe' => 0, 'base_calcul' => 'montant_fixe', 'actif' => true, 'genere_formalite' => true,
            'donnees_au_retour' => ['quittance_numero', 'montant_droits'],
        ]);
        Bareme::create([
            'type_acte_id' => $type->id, 'organisme' => 'Notaire', 'libelle' => 'Honoraires Forfaitaires',
            'montant_fixe' => 4_500_000, 'base_calcul' => 'montant_fixe', 'actif' => true,
        ]);

        $this->dossier = Dossier::create([
            'reference' => 'SOC-2026-7001', 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Formalites,
            'redacteur_id' => $this->admin->id, 'objet' => 'Constitution KOUMI',
        ]);
        Questionnaire::create(['dossier_id' => $this->dossier->id, 'donnees' => []]);

        // La principale, émise et réglée sur ORABANK, avant que les Impôts ne répondent.
        $this->principale = app(FacturationService::class)->genererFacture($this->dossier);
        $this->principale->choisirCompte(CompteBancaire::create(['banque' => 'ORABANK GUINEE SA', 'numero' => '011406700100']));
        $this->principale->save();
        $this->principale->emettre();

        $this->impots = Formalite::create([
            'dossier_id' => $this->dossier->id, 'bareme_id' => $droits->id, 'organisme' => 'impots',
            'libelle' => "Droits d'enregistrement des Statuts et de la DNSV", 'statut' => StatutFormalite::Depose,
            'donnees_au_retour' => ['quittance_numero', 'montant_droits'],
        ]);
    }

    private function retour(?string $montant)
    {
        return $this->actingAs($this->admin)->post("/formalites/{$this->impots->id}/retour", [
            'resultat' => 'recu', 'date_retour' => now()->toDateString(),
            'donnees_recues' => array_filter(['quittance_numero' => 'QT-2026-0001', 'montant_droits' => $montant]),
        ]);
    }

    private function ligneDroits(?Facture $facture = null)
    {
        $facture ??= $this->dossier->factures()->principales()->latest('id')->first();

        return $facture->lignes()->where('designation', "Droits d'enregistrement des Statuts et de la DNSV")->first();
    }

    public function test_la_note_porte_le_prix_du_bareme_par_defaut(): void
    {
        $this->assertEqualsWithDelta(0, (float) $this->ligneDroits()->montant, 0.01);
        $this->assertEqualsWithDelta(4_500_000, (float) $this->principale->fresh()->total_chiffres, 0.01);
    }

    public function test_le_montant_du_retour_met_a_jour_la_note_emise(): void
    {
        $this->retour('1500000')->assertSessionHas('success', fn ($m) => str_contains($m, 'porté à 1.500.000 GNF'));

        $this->assertEqualsWithDelta(1_500_000, (float) $this->ligneDroits()->montant, 0.01);
        $this->assertEqualsWithDelta(6_000_000, (float) $this->principale->fresh()->total_chiffres, 0.01);
        $this->assertSame(1, Facture::where('dossier_id', $this->dossier->id)->count(), 'Aucune facture à part.');
        $this->assertSame(StatutFacture::Emise, $this->principale->fresh()->statut, 'La note reste émise, sous son numéro.');
    }

    public function test_un_retour_corrige_corrige_la_note(): void
    {
        $this->retour('1500000');
        $this->retour('1800000');

        $this->assertEqualsWithDelta(1_800_000, (float) $this->ligneDroits()->montant, 0.01);
        $this->assertEqualsWithDelta(6_300_000, (float) $this->principale->fresh()->total_chiffres, 0.01);
    }

    public function test_sans_montant_saisi_la_ligne_garde_le_prix_du_bareme(): void
    {
        $this->retour(null);

        $this->assertEqualsWithDelta(0, (float) $this->ligneDroits()->montant, 0.01);
    }

    public function test_sous_un_paiement_la_note_ne_bouge_pas_et_le_dit(): void
    {
        Paiement::create([
            'facture_id' => $this->principale->id, 'montant' => 1_000_000,
            'date_paiement' => now()->toDateString(), 'moyen_paiement' => 'especes',
        ]);

        $this->retour('1500000')->assertSessionHas('success', fn ($m) => str_contains($m, 'paiement'));

        $this->assertEqualsWithDelta(0, (float) $this->ligneDroits()->montant, 0.01);
        $this->assertTrue(
            $this->dossier->journal()->where('action', 'like', '%n\'a pas été modifiée%')->exists(),
            "L'écart doit être consigné au journal du dossier.",
        );
    }

    public function test_un_recalcul_de_la_proforma_garde_le_montant_du_retour(): void
    {
        // Une note encore proforma : recalculable.
        $this->principale->delete();
        $proforma = app(FacturationService::class)->genererFacture($this->dossier);
        $this->retour('1500000');

        $recalculee = app(FacturationService::class)->genererFacture($this->dossier);

        $this->assertNotSame($proforma->id, $recalculee->id);
        $this->assertEqualsWithDelta(1_500_000, (float) $this->ligneDroits($recalculee)->montant, 0.01);
    }
}
