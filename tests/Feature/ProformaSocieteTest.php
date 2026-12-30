<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Bareme;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\Questionnaire;
use App\Models\TypeActe;
use App\Models\User;
use App\Models\UserRole;
use App\Services\ActesRequisService;
use App\Services\CompteurPagesActes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** La proforma des sociétés — contrôle du 29 décembre 2026, lot 4. Données inventées. */
class ProformaSocieteTest extends TestCase
{
    use RefreshDatabase;

    public function test_lacte_de_depot_compte_dans_les_timbres(): void
    {
        foreach (['SOC-SUC', 'SOC-SAU'] as $code) {
            $dossier = $this->dossier($code);
            foreach (['depot_actes', 'rccm'] as $categorie) {
                $dossier->documents()->create(['nom' => $categorie, 'categorie' => $categorie])
                    ->nouvelleVersion("documents/{$categorie}.docx", 'documents', ['source' => 'genere']);
            }

            $actes = (fn () => $this->actesTimbres($dossier->fresh()))->call(app(CompteurPagesActes::class));
            $this->assertSame(['depot_actes'], $actes->pluck('categorie')->values()->all(), $code);
        }
    }

    public function test_un_tarif_a_la_page_sapplique_a_tous_les_actes(): void
    {
        $creer = fn (string $code, string $libelle, int $montant, bool $parPage = true) => Bareme::create([
            'type_acte_id' => $this->type($code)->id, 'organisme' => 'Impots', 'libelle' => $libelle,
            'montant_fixe' => $montant, 'par_page' => $parPage, 'base_calcul' => 'montant_fixe', 'actif' => true,
        ]);
        $sa      = $creer('SOC-SA', 'Timbres fiscaux', 3000);
        $suc     = $creer('SOC-SUC', 'Timbres fiscaux', 2000);
        $vente   = $creer('VTE-IMM', 'Timbres Fiscaux', 2000);
        $roles   = $creer('SOC-SUC', 'Rôles', 5000);
        $forfait = $creer('SOC-MOD', 'Timbres fiscaux', 700, false);
        $this->actingAs($this->admin());

        $this->patch("/parametres/baremes/{$sa->id}", ['montant_fixe' => 2500])->assertRedirect();
        $this->assertEquals(2000, $suc->fresh()->montant_fixe);

        $this->patch("/parametres/baremes/{$sa->id}", ['montant_fixe' => 2500, 'partout' => true])->assertRedirect();
        $this->assertEquals([2500, 2500, 2500, 5000, 700], array_map(fn ($b) => (float) $b->fresh()->montant_fixe, [$sa, $suc, $vente, $roles, $forfait]));
    }

    public function test_une_modification_signale_les_lignes_sans_acte(): void
    {
        $dossier = $this->dossier('SOC-MOD', ['modif.types' => ['Augmentation de capital'], 'soc.forme' => 'SA']);
        $facture = Facture::create(['dossier_id' => $dossier->id, 'statut' => 'proforma', 'total_chiffres' => 0]);
        foreach (['Enregistrement du procès-verbal', 'Enregistrement DNSV (déclaration de souscription et de versement)', 'Honoraires'] as $i => $designation) {
            $facture->lignes()->create(['designation' => $designation, 'montant' => 100000, 'quantite' => 1, 'ordre' => $i]);
        }

        $service = app(ActesRequisService::class);
        $this->assertSame(
            ['Enregistrement du procès-verbal', 'Enregistrement DNSV (déclaration de souscription et de versement)'],
            $service->lignesSansActe($dossier->fresh()),
        );

        $facture->update(['statut' => 'emise']);
        $this->assertSame([], $service->lignesSansActe($dossier->fresh()));
    }

    private function type(string $code): TypeActe
    {
        return TypeActe::firstOrCreate(['code' => $code], ['label' => $code, 'categorie' => str_starts_with($code, 'VTE') ? 'vente' : 'societe', 'prefixe_reference' => 'SOC']);
    }

    private function dossier(string $code, array $donnees = []): Dossier
    {
        $dossier = Dossier::create([
            'reference' => 'SOC-2099-' . fake()->unique()->numerify('####'), 'type_acte_id' => $this->type($code)->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => User::factory()->create()->id, 'objet' => 'Dossier fictif de contrôle',
        ]);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $donnees]);

        return $dossier->fresh();
    }

    private function admin(): User
    {
        $user = User::factory()->create(['actif' => true]);
        UserRole::create(['user_id' => $user->id, 'role' => RoleUtilisateur::Administrateur->value]);

        return $user->fresh();
    }
}
