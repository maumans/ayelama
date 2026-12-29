<?php

namespace Tests\Feature;

use App\Enums\CategorieActe;
use App\Enums\RoleUtilisateur;
use App\Models\Client;
use App\Models\Partie;
use App\Models\TypeActe;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Une société mère ou une banque se désigne par la fiche d'une **société**.
 *
 * Signalé le 2026-12-24 : la carte « Société mère » ne proposait que des personnes. Le versant écran
 * est tenu par le contrôle Q de `tools/verifier-sections-questionnaire.mjs` ; ici, le serveur.
 */
class NatureFicheDesigneeTest extends TestCase
{
    use RefreshDatabase;

    private function clerc(): User
    {
        $user = User::factory()->create(['actif' => true]);
        $user->syncRoles([RoleUtilisateur::Administrateur]);

        return $user->fresh();
    }

    private function personne(): Client
    {
        return Client::create(['type' => 'physique', 'civilite' => 'M.', 'prenom_nom' => 'Essai KOUMI']);
    }

    private function societe(array $plus = []): Client
    {
        return Client::create(['type' => 'morale', 'denomination' => 'KOUMI ESSAI SA', 'representant_legal' => 'Essai DIALLO', ...$plus]);
    }

    private function creerAvec(string $role, Client $client)
    {
        $notaire = User::factory()->create(['actif' => true]);
        UserRole::create(['user_id' => $notaire->id, 'role' => RoleUtilisateur::Notaire->value]);
        $type = TypeActe::firstOrCreate(
            ['code' => 'SOC-SUC'],
            ['label' => 'Succursale', 'categorie' => CategorieActe::Societe, 'delai_jours' => 30, 'actif' => true],
        );

        return $this->actingAs($this->clerc())->post('/dossiers', [
            'type_acte_id' => $type->id,
            'objet'        => 'Ouverture de succursale pour essai',
            'notaire_id'   => $notaire->id,
            'reviseur_id'  => $this->certificateurId(),
            'donnees'      => ['suc.denomination' => 'ESSAI'],
            'parties'      => [['nom' => 'KOUMI', 'role' => $role, 'client_id' => $client->id]],
        ]);
    }

    public function test_la_recherche_se_limite_aux_societes_quand_la_carte_en_attend_une(): void
    {
        $societe = $this->societe();
        // Plus récentes que la société, et assez nombreuses pour remplir la liste d'ouverture.
        for ($i = 0; $i < 21; $i++) {
            $this->personne();
        }
        $clerc = $this->clerc();

        foreach (['', 'KOUMI'] as $terme) {
            $ids = collect($this->actingAs($clerc)->getJson("/clients/autocomplete?type=morale&q={$terme}")->assertOk()->json())->pluck('id');
            $this->assertSame([$societe->id], $ids->all(), "recherche « {$terme} »");
        }

        $this->assertCount(20, $this->actingAs($clerc)->getJson('/clients/autocomplete')->json());
    }

    public function test_la_fiche_d_une_personne_est_refusee_pour_un_role_de_societe(): void
    {
        foreach (Partie::ROLES_SOCIETE as $role) {
            $this->creerAvec($role, $this->personne())->assertSessionHasErrors('parties.0.client_id');
        }
    }

    public function test_la_fiche_d_une_societe_est_acceptee_et_une_personne_reste_admise_ailleurs(): void
    {
        $this->creerAvec('societe_mere', $this->societe())->assertSessionDoesntHaveErrors('parties.0.client_id');
        $this->creerAvec('gerant', $this->personne())->assertSessionDoesntHaveErrors('parties.0.client_id');
    }

    /** Le siège est à l'étranger : son téléphone aussi. */
    public function test_un_telephone_etranger_est_accepte_avec_son_indicatif(): void
    {
        $clerc  = $this->clerc();
        $poster = fn (string $tel) => $this->actingAs($clerc)->postJson('/clients', [
            'type' => 'morale', 'denomination' => 'KOUMI ESSAI SA', 'representant_legal' => 'Essai DIALLO', 'telephone' => $tel,
        ]);

        foreach (['+223 20 22 33 44', '0033 1 42 68 53 00', '+1 202 555 0143'] as $tel) {
            $poster($tel)->assertCreated();
        }
        // Un numéro guinéen reste contrôlé comme tel, même écrit avec son indicatif.
        foreach (['20 22 33 44', '+224 722 78 37 32', '+223 20'] as $tel) {
            $poster($tel)->assertStatus(422)->assertJsonValidationErrors('telephone');
        }
    }
}
