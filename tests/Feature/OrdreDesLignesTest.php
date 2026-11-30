<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\NatureLigne;
use App\Models\Bareme;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\LigneFacture;
use App\Models\TypeActe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * L'ordre des barèmes et des lignes d'une note de frais (2026-11-30).
 *
 * Trois défauts motivent ces tests, tous constatés à l'écran :
 *
 *   1. `ordre` existait sur `baremes`, triait déjà la liste et était même accepté en **mise à
 *      jour** — mais aucun écran ne l'offrait, et la **création** l'ignorait : `storeBareme()`
 *      ne le posait pas, si bien que tout barème ajouté depuis l'écran naissait à 0, donc en
 *      tête de la note. L'ordre n'était donc réglable par personne.
 *   2. Les lignes d'une note n'avaient **aucun ordre** : elles sortaient dans l'ordre de leur
 *      `id`, si bien qu'une ligne ajoutée à la main tombait toujours en dernier.
 *   3. Les `ordre` en base ne sont ni contigus ni uniques (les seeders les posent par paquets).
 *      Un simple échange de deux rangs faisait alors sauter **deux** places d'un seul clic.
 */
class OrdreDesLignesTest extends TestCase
{
    use RefreshDatabase;

    private function administrateur(): User
    {
        $user = User::factory()->create();
        $user->roles()->create(['role' => \App\Enums\RoleUtilisateur::Administrateur]);

        return $user->fresh();
    }

    private function typeActe(): TypeActe
    {
        return TypeActe::firstOrCreate(['code' => 'TST-ORD'], ['label' => 'Test ordre', 'categorie' => 'societe']);
    }

    private function bareme(TypeActe $type, string $libelle, int $ordre, string $organisme = 'Notaire'): Bareme
    {
        return Bareme::create([
            'type_acte_id' => $type->id,
            'organisme'    => $organisme,
            'libelle'      => $libelle,
            'montant_fixe' => 1000,
            'base_calcul'  => 'montant_fixe',
            'ordre'        => $ordre,
            'actif'        => true,
        ]);
    }

    /**
     * Un rang posé à la main reste accepté — `updateBareme()` le validait déjà avant ce travail,
     * et le retirer aurait cassé un usage existant. Mais il peut créer des ex æquo, et c'est le
     * déplacement qui remet la séquence d'aplomb : après lui, les rangs sont contigus et uniques.
     *
     * Les deux moitiés comptent. Sans la première, on croit le champ fermé ; sans la seconde, on
     * croit qu'un rang manuel suffit à tenir l'ordre.
     */
    public function test_un_rang_pose_a_la_main_est_rattrape_par_le_deplacement(): void
    {
        $type = $this->typeActe();
        $a = $this->bareme($type, 'A', 1);
        $b = $this->bareme($type, 'B', 2);

        $admin = $this->administrateur();

        $this->actingAs($admin)
            ->patch("/parametres/baremes/{$b->id}", ['ordre' => 1])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $b->fresh()->ordre, 'Le rang posé à la main est accepté.');
        $this->assertSame([1, 1], Bareme::where('type_acte_id', $type->id)->orderBy('id')->pluck('ordre')->all());

        // Un déplacement renumérote toute la liste : plus d'ex æquo.
        $this->actingAs($admin)
            ->patch("/parametres/baremes/{$a->id}/deplacer", ['direction' => 'bas'])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            [1, 2],
            Bareme::where('type_acte_id', $type->id)->orderBy('ordre')->pluck('ordre')->all(),
            'Après un déplacement, les rangs sont contigus et uniques.',
        );
    }

    public function test_un_bareme_cree_depuis_l_ecran_se_range_en_dernier(): void
    {
        $type = $this->typeActe();
        $this->bareme($type, 'Premier', 1);
        $this->bareme($type, 'Deuxieme', 2);

        $this->actingAs($this->administrateur())
            ->post('/parametres/baremes', [
                'applicable_tous' => false,
                'type_acte_ids'   => [$type->id],
                'organisme'       => 'Notaire',
                'libelle'         => 'Troisieme',
                'montant_fixe'    => 500,
                'base_calcul'     => 'montant_fixe',
            ])
            ->assertSessionHasNoErrors();

        $cree = Bareme::where('type_acte_id', $type->id)->where('libelle', 'Troisieme')->firstOrFail();

        $this->assertSame(3, $cree->ordre, 'Un barème créé doit naître en dernier, pas à 0 — donc en tête.');
    }

    /**
     * Le cas qui a motivé la renumérotation : deux barèmes partagent le même `ordre`. Un échange
     * de rangs les laisserait ex æquo et ferait sauter deux places.
     */
    public function test_deplacer_un_bareme_le_decale_d_exactement_une_place(): void
    {
        $type = $this->typeActe();
        $a = $this->bareme($type, 'A', 1, 'Notaire');
        $b = $this->bareme($type, 'B', 2, 'Impots');
        $c = $this->bareme($type, 'C', 2, 'Notaire');   // ex æquo avec B, départagé par organisme
        $d = $this->bareme($type, 'D', 9, 'Autre');

        // Ordre affiché (ordre, puis organisme) : A, B, C, D.
        $this->actingAs($this->administrateur())
            ->patch("/parametres/baremes/{$d->id}/deplacer", ['direction' => 'haut'])
            ->assertSessionHasNoErrors();

        $apres = Bareme::where('type_acte_id', $type->id)
            ->orderBy('ordre')->orderBy('organisme')->pluck('libelle')->all();

        $this->assertSame(['A', 'B', 'D', 'C'], $apres, 'D ne doit remonter que d’une place.');

        // Et les rangs sont désormais contigus : le problème ne peut plus revenir.
        $this->assertSame(
            [1, 2, 3, 4],
            Bareme::where('type_acte_id', $type->id)->orderBy('ordre')->pluck('ordre')->all(),
        );
    }

    public function test_un_bareme_en_bout_de_liste_ne_bouge_pas(): void
    {
        $type = $this->typeActe();
        $a = $this->bareme($type, 'A', 1);
        $this->bareme($type, 'B', 2);

        $this->actingAs($this->administrateur())
            ->patch("/parametres/baremes/{$a->id}/deplacer", ['direction' => 'haut'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['A', 'B'], Bareme::where('type_acte_id', $type->id)->orderBy('ordre')->pluck('libelle')->all());
    }

    // ── Lignes de note de frais ──────────────────────────────────────────

    private function facture(): Facture
    {
        $user = $this->administrateur();
        $dossier = Dossier::create([
            'reference' => 'TST-ORD-0001', 'type_acte_id' => $this->typeActe()->id,
            'etape' => EtapeDossier::Edition, 'redacteur_id' => $user->id, 'notaire_id' => $user->id,
            'objet' => 'Test ordre des lignes',
        ]);

        return Facture::create(['dossier_id' => $dossier->id, 'total_chiffres' => 0, 'assiette_chiffres' => 0]);
    }

    private function ligne(Facture $facture, string $designation): LigneFacture
    {
        return LigneFacture::create([
            'facture_id'  => $facture->id,
            'designation' => $designation,
            'quantite'    => 1,
            'montant'     => 1000,
            'nature'      => NatureLigne::Debours,
        ]);
    }

    public function test_une_ligne_nait_en_dernier_sur_sa_note(): void
    {
        $facture = $this->facture();

        $this->ligne($facture, 'Une');
        $this->ligne($facture, 'Deux');
        $this->ligne($facture, 'Trois');

        $this->assertSame(
            [1, 2, 3],
            $facture->fresh()->lignes->pluck('ordre')->all(),
            'Le hook `creating` de LigneFacture doit poser le rang : sans lui, toutes les lignes '
            . 'restent a 0 et se classent dans l’ordre de leur `id`.',
        );
        $this->assertSame(['Une', 'Deux', 'Trois'], $facture->fresh()->lignes->pluck('designation')->all());
    }

    public function test_la_relation_rend_les_lignes_dans_l_ordre_de_la_note(): void
    {
        $facture = $this->facture();
        $a = $this->ligne($facture, 'A');
        $b = $this->ligne($facture, 'B');

        // Rangs inversés « à la main », comme le ferait un déplacement.
        $a->updateQuietly(['ordre' => 2]);
        $b->updateQuietly(['ordre' => 1]);

        $this->assertSame(
            ['B', 'A'],
            $facture->fresh()->lignes->pluck('designation')->all(),
            'Le tri est porte par la relation : les quatre lecteurs de `$facture->lignes` '
            . '(generation .docx, PDF, ecran, totaux) en dependent.',
        );
    }

    public function test_deplacer_une_ligne_la_decale_d_exactement_une_place(): void
    {
        $facture = $this->facture();
        $this->ligne($facture, 'A');
        $this->ligne($facture, 'B');
        $c = $this->ligne($facture, 'C');

        $this->actingAs($this->administrateur())
            ->patch("/lignes/{$c->id}/deplacer", ['direction' => 'haut'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['A', 'C', 'B'], $facture->fresh()->lignes->pluck('designation')->all());
        $this->assertSame([1, 2, 3], $facture->fresh()->lignes->pluck('ordre')->all());
    }

    /** Une note déjà payée ne se réorganise pas, pas plus qu'elle ne se corrige. */
    public function test_une_note_payee_ne_se_reordonne_pas(): void
    {
        $facture = $this->facture();
        $this->ligne($facture, 'A');
        $b = $this->ligne($facture, 'B');

        $facture->paiements()->create([
            'montant' => 500, 'date_paiement' => now(), 'moyen_paiement' => 'especes',
        ]);

        $this->actingAs($this->administrateur())
            ->patch("/lignes/{$b->id}/deplacer", ['direction' => 'haut'])
            ->assertSessionHasErrors();

        $this->assertSame(['A', 'B'], $facture->fresh()->lignes->pluck('designation')->all());
    }
}
