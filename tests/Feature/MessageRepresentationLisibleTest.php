<?php

namespace Tests\Feature;

use App\Enums\CategorieActe;
use App\Enums\RoleUtilisateur;
use App\Http\Requests\StoreDossierRequest;
use App\Models\Dossier;
use App\Models\TypeActe;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Un refus de représentation doit se lire.
 *
 * **Le défaut, signalé par l'étude le 2026-11-27.** Constitution de SARL : la case « se fait
 * représenter » cochée sur le troisième associé, le nom du mandataire saisi, « À quel titre »
 * laissé vide. L'écran ne bloquait rien — c'est corrigé dans `blocantsEtape.js`, et le contrôle M
 * de `tools/verifier-sections-questionnaire.mjs` le garde — et la soumission revenait avec
 * « The parties.2.representation_motif field is required when parties.2.represente_par_cle is
 * present ». L'index du tableau, le nom de la colonne, et rien qui dise quoi faire.
 *
 * Ce refus ne devrait plus arriver depuis un écran à jour. Il reste la dernière ligne pour un
 * brouillon restauré ou un payload forgé : ce test vérifie qu'elle parle français, et que les
 * **trois** appelants de `partiesRules()` la portent — une recopie en aurait oublié un, comme
 * `DemandeController` avait déjà été oublié par `validerRepresentations()`.
 */
class MessageRepresentationLisibleTest extends TestCase
{
    use RefreshDatabase;

    private function clerc(): User
    {
        $user = User::factory()->create(['actif' => true]);
        $user->syncRoles([RoleUtilisateur::Administrateur]);

        return $user->fresh();
    }

    private function notaire(): User
    {
        $user = User::factory()->create(['actif' => true]);
        UserRole::create(['user_id' => $user->id, 'role' => RoleUtilisateur::Notaire->value]);

        return $user->fresh();
    }

    private function typeActe(): TypeActe
    {
        return TypeActe::firstOrCreate(
            ['code' => 'SOC-SARL'],
            ['label' => 'Constitution SARL', 'categorie' => CategorieActe::Societe, 'delai_jours' => 30, 'actif' => true],
        );
    }

    /** Exactement le payload de la capture : un représenté, son mandataire, aucun motif. */
    private function partiesSansMotif(): array
    {
        return [
            [
                'nom'                => 'M. Ibrahim DIALLO',
                'role'               => 'associe',
                'type_personne'      => 'physique',
                'donnees_prefixe'    => 'pp',
                'cle_locale'         => 'a1',
                'represente_par_cle' => 'm1',
            ],
            [
                'nom'        => 'M. Mamadou BAH',
                'role'       => 'representant',
                'cle_locale' => 'm1',
            ],
        ];
    }

    private function messageAttendu(): string
    {
        return StoreDossierRequest::partiesMessages()['parties.*.representation_motif.required_with'];
    }

    public function test_la_creation_refuse_en_francais(): void
    {
        $this->actingAs($this->clerc())->post('/dossiers', [
            'type_acte_id' => $this->typeActe()->id,
            'objet'        => 'Constitution SARL dont un associé est représenté',
            'notaire_id'   => $this->notaire()->id,
            'reviseur_id'  => $this->certificateurId(),
            'donnees'      => ['soc.denomination' => 'MI INVESTMENT SARL'],
            'parties'      => $this->partiesSansMotif(),
        ])->assertSessionHasErrors(['parties.0.representation_motif' => $this->messageAttendu()]);
    }

    public function test_l_edition_du_questionnaire_refuse_en_francais(): void
    {
        $clerc = $this->clerc();

        $this->actingAs($clerc)->post('/dossiers', [
            'type_acte_id' => $this->typeActe()->id,
            'objet'        => 'Constitution SARL à corriger ensuite',
            'notaire_id'   => $this->notaire()->id,
            'reviseur_id'  => $this->certificateurId(),
            'donnees'      => ['soc.denomination' => 'MI INVESTMENT SARL'],
            'parties'      => [[
                'nom'             => 'M. Ibrahim DIALLO',
                'role'            => 'associe',
                'type_personne'   => 'physique',
                'donnees_prefixe' => 'pp',
            ]],
        ])->assertSessionHasNoErrors();

        $dossier = Dossier::latest('id')->firstOrFail();

        $this->actingAs($clerc)
            ->patch("/dossiers/{$dossier->reference}/questionnaire", [
                'donnees'      => ['soc.denomination' => 'MI INVESTMENT SARL'],
                'managedRoles' => ['associe'],
                'parties'      => $this->partiesSansMotif(),
            ])
            ->assertSessionHasErrors(['parties.0.representation_motif' => $this->messageAttendu()]);
    }

    /**
     * Le message est déclaré à un seul endroit — mais rien n'oblige un appelant à le passer.
     * `partiesRules()` en a trois : la création, l'édition du questionnaire, et la conversion
     * d'une demande. Ce contrôle lit la source, faute de pouvoir interroger un `validate()`.
     */
    public function test_les_trois_appelants_de_parties_rules_portent_les_messages(): void
    {
        $this->assertStringContainsString(
            '...self::partiesMessages()',
            file_get_contents(base_path('app/Http/Requests/StoreDossierRequest.php')),
            'messages() ne reprend plus les messages des parties.',
        );

        // Chaque *usage* de partiesRules() — pas chaque mention : les commentaires de ces deux
        // contrôleurs la citent aussi — doit être suivi des messages dans le même appel.
        foreach (['app/Http/Controllers/DossierController.php', 'app/Http/Controllers/DemandeController.php'] as $relatif) {
            $source = file_get_contents(base_path($relatif));
            preg_match_all('/StoreDossierRequest::partiesRules\(\),(.{0,160})/s', $source, $m);

            $this->assertNotEmpty($m[1], "{$relatif} n'appelle plus partiesRules().");

            foreach ($m[1] as $suite) {
                $this->assertStringContainsString(
                    'partiesMessages()',
                    $suite,
                    "{$relatif} valide avec partiesRules() sans les messages qui vont avec : un refus y "
                    . 'reviendrait dans la langue de Laravel, avec un index de tableau pour toute explication.',
                );
            }
        }
    }
}
