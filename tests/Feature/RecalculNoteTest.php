<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Enums\StatutFacture;
use App\Models\Bareme;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\LigneFacture;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\FacturationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Recalculer une note la refait depuis les barèmes — sans perdre ce que quelqu'un a voulu.
 *
 * Demandé par l'étude le 2026-12-08 : la note n'était établie qu'à la **création** du dossier,
 * si bien qu'un barème corrigé ensuite ne pouvait plus l'atteindre. C'est ce qui l'a bloquée
 * après la correction de la ligne des droits d'enregistrement — la ligne manquante ne pouvait
 * revenir que par une ressaisie à la main.
 *
 * ⚠️ **Le danger du geste, et pourquoi ce test existe** : `genererFacture()` **supprime** la
 * note principale et la reconstruit. Les remises et l'en-tête étaient déjà repris ; les lignes
 * **saisies à la main**, elles, n'avaient aucun barème pour les recréer et disparaissaient. Le
 * défaut était sans conséquence tant que rien n'offrait de régénérer — le bouton le met à portée
 * de clic, et c'est lui qui rend la perte possible.
 */
class RecalculNoteTest extends TestCase
{
    use RefreshDatabase;

    private User $comptable;

    protected function setUp(): void
    {
        parent::setUp();
        $this->comptable = User::factory()->create();
        $this->comptable->syncRoles([RoleUtilisateur::Comptable]);
    }

    /** Un dossier, un barème à 400 000, et sa note déjà établie. */
    private function dossierAvecNote(): Dossier
    {
        $type = TypeActe::firstOrCreate(['code' => 'TST-REC'], ['label' => 'Type de test', 'categorie' => 'societe']);

        Bareme::create([
            'type_acte_id' => $type->id, 'organisme' => 'Etude', 'libelle' => 'Honoraires',
            'montant_fixe' => 400000, 'base_calcul' => 'montant_fixe', 'actif' => true, 'ordre' => 1,
        ]);

        $dossier = Dossier::create([
            'reference' => 'TST-2026-' . fake()->unique()->numerify('####'), 'type_acte_id' => $type->id,
            'etape' => EtapeDossier::Formalites, 'redacteur_id' => $this->comptable->id,
            'objet' => 'Dossier de test recalcul',
        ]);

        app(FacturationService::class)->genererFacture($dossier);

        return $dossier->fresh();
    }

    public function test_le_recalcul_refait_les_lignes_depuis_les_baremes(): void
    {
        $dossier = $this->dossierAvecNote();

        // Le tarif change après coup : sans recalcul, la note garderait l'ancien.
        Bareme::where('libelle', 'Honoraires')->update(['montant_fixe' => 650000]);

        $this->actingAs($this->comptable)
            ->post("/dossiers/{$dossier->reference}/facture/recalculer")
            ->assertSessionHasNoErrors();

        $facture = $dossier->fresh()->factures()->principales()->first();

        $this->assertSame(650000.0, (float) $facture->total_chiffres);
    }

    /**
     * Le cœur du test : une ligne qu'aucun barème ne recréerait doit survivre.
     */
    public function test_une_ligne_saisie_a_la_main_survit_au_recalcul(): void
    {
        $dossier = $this->dossierAvecNote();
        $facture = $dossier->factures()->principales()->first();

        LigneFacture::create([
            'facture_id' => $facture->id, 'bareme_id' => null,
            'designation' => 'Frais de déplacement à Kindia', 'quantite' => 1, 'montant' => 150000,
        ]);

        $this->actingAs($this->comptable)
            ->post("/dossiers/{$dossier->reference}/facture/recalculer")
            ->assertSessionHasNoErrors();

        $refaite = $dossier->fresh()->factures()->principales()->first();
        $designations = $refaite->lignes->pluck('designation');

        $this->assertTrue(
            $designations->contains('Frais de déplacement à Kindia'),
            'La ligne saisie à la main a disparu au recalcul : aucun barème ne la recréera.',
        );
        $this->assertSame(550000.0, (float) $refaite->total_chiffres);
    }

    /**
     * Le cas que la première correction du 2026-12-08 manquait : un barème **ajouté à la main**
     * depuis Paramètres → Barèmes & Taux, à 0 GNF, sans aucune déclaration de données au
     * retour. L'étude en avait un en production ; la ligne restait invisible même après
     * recalcul.
     */
    public function test_un_bareme_a_zero_sans_declaration_a_quand_meme_sa_ligne(): void
    {
        $dossier = $this->dossierAvecNote();

        Bareme::create([
            'type_acte_id' => $dossier->type_acte_id,
            'organisme'    => 'Impots',
            'libelle'      => "Droits d'enregistrement des Statuts et de la DNSV",
            'montant_fixe' => 0,
            'base_calcul'  => 'montant_fixe',
            'actif'        => true,
            'ordre'        => 2,
            // Ni `donnees_au_retour`, ni `a_confirmer` : exactement ce que produit l'ajout
            // depuis l'écran des barèmes.
        ]);

        $this->actingAs($this->comptable)
            ->post("/dossiers/{$dossier->reference}/facture/recalculer")
            ->assertSessionHasNoErrors();

        $facture = $dossier->fresh()->factures()->principales()->first();

        $this->assertTrue(
            $facture->lignes->pluck('designation')->contains(
                fn (string $d) => str_contains($d, "Droits d'enregistrement"),
            ),
            "Un barème actif à 0 GNF n'a pas produit sa ligne : il a pourtant été configuré "
            . "exprès, et sa formalité figure au dossier.",
        );

        // Et il n'ajoute rien au total : la ligne informe, elle ne facture pas.
        $this->assertSame(400000.0, (float) $facture->total_chiffres);
    }

    /** Une note émise porte un numéro légal : la refaire trouerait le registre. */
    public function test_une_note_emise_ne_se_recalcule_pas(): void
    {
        $dossier = $this->dossierAvecNote();
        $dossier->factures()->principales()->update([
            'statut' => StatutFacture::Emise, 'note_numero' => '001-TST-26',
        ]);

        $this->actingAs($this->comptable)
            ->post("/dossiers/{$dossier->reference}/facture/recalculer")
            ->assertSessionHasErrors('facture');

        $this->assertSame('001-TST-26', $dossier->fresh()->factures()->principales()->first()->note_numero);
    }

    /** Sans droit de facturation, le geste n'est pas offert. */
    public function test_seul_un_role_de_facturation_recalcule(): void
    {
        $dossier = $this->dossierAvecNote();

        $clerc = User::factory()->create();
        $clerc->syncRoles([RoleUtilisateur::Clerc]);

        $this->actingAs($clerc)
            ->post("/dossiers/{$dossier->reference}/facture/recalculer")
            ->assertForbidden();
    }
}
