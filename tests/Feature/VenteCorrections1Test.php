<?php

namespace Tests\Feature;

use App\Enums\RoleUtilisateur;
use App\Models\Client;
use App\Models\Dossier;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ClientProjectionService;
use Database\Seeders\TypeActeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Corrections du 29 décembre, lot 1 : un représentant saisi à la main garde sa saisie. Personnes inventées. */
class VenteCorrections1Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private const SAISIE = [
        'repr_civilite' => 'Mme', 'repr_prenom_nom' => 'Nene ZZDIRIGE', 'repr_ne_a' => 'Kindia', 'repr_date_naissance' => '05/03/1980',
        'repr_nationalite' => 'Guinéenne', 'repr_demeurant_ville' => 'Conakry', 'repr_commune' => 'Ratoma', 'repr_quartier' => 'Kipé',
        'repr_piece_type' => 'Passeport', 'repr_piece_numero' => 'T0000007', 'repr_piece_delivree_le' => '04/02/2021',
        'repr_piece_delivree_a' => 'Conakry', 'repr_piece_expire_le' => '03/02/2026',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur, RoleUtilisateur::Notaire, RoleUtilisateur::Reviseur]);
        $this->admin->forceFill(['initiales' => 'ZZ'])->save();
        $this->seed(TypeActeSeeder::class);
        $this->actingAs($this->admin);
    }

    private static function prefixer(string $prefixe, array $valeurs): array
    {
        return collect($valeurs)->mapWithKeys(fn ($v, $k) => ["{$prefixe}.{$k}" => $v])->all();
    }

    /** Une partie et son représentant, tels que le formulaire les envoie. */
    private static function representee(string $role, array $lieu, ?int $fiche = null, string $adresse = 'Kipé, Ratoma, Conakry'): array
    {
        return [
            $lieu + ['nom' => "ZZ{$role} SARL", 'role' => $role, 'type_personne' => 'morale', 'cle_locale' => "p-{$role}",
                'represente_par_cle' => "m-{$role}", 'representation_motif' => 'organique', 'representation_qualite' => 'Gérante'],
            ['nom' => 'Nene ZZDIRIGE', 'role' => 'mandataire', 'cle_locale' => "m-{$role}", 'client_id' => $fiche, 'cni' => 'T0000007', 'adresse' => $adresse],
        ];
    }

    private function vente(?int $fiche = null): array
    {
        $ligne = ['type_personne' => 'Personne morale', 'est_represente' => true] + self::SAISIE;

        return [
            'donnees' => ['pp.type_personne' => 'Personne morale', 'pp.est_represente' => true, 'acq.type_personne' => 'Personne morale', 'acq.est_represente' => true,
                'co_vendeurs' => [$ligne], 'co_acquereurs' => [$ligne]] + self::prefixer('pp', self::SAISIE) + self::prefixer('acq', self::SAISIE),
            'parties' => [
                ...self::representee('vendeur', ['donnees_prefixe' => 'pp'], $fiche),
                ...self::representee('acheteur', ['donnees_prefixe' => 'acq'], $fiche),
                ...self::representee('co_vendeur', ['donnees_bloc' => 'co_vendeurs', 'donnees_index' => 0], $fiche),
                ...self::representee('co_acheteur', ['donnees_bloc' => 'co_acquereurs', 'donnees_index' => 0], $fiche),
            ],
        ];
    }

    private function creer(array $vente): Dossier
    {
        $client = Client::create(['type' => 'physique', 'nom_famille' => 'ZZDEMANDEUR', 'prenoms' => 'Fictif']);
        $this->post('/dossiers', $vente + [
            'type_acte_id' => TypeActe::where('code', 'VTE-SAN')->value('id'), 'objet' => 'Vente fictive de test automatique',
            'notaire_id' => $this->admin->id, 'reviseur_id' => $this->admin->id, 'client_principal_id' => $client->id,
        ])->assertSessionHasNoErrors();

        return Dossier::latest('id')->firstOrFail();
    }

    /** @return array<string, array<string, mixed>> les quatre emplacements, clés à plat */
    private static function emplacements(Dossier $dossier): array
    {
        $donnees = $dossier->fresh()->questionnaire->donnees;
        $section = fn (string $p) => collect($donnees)->filter(fn ($v, $k) => str_starts_with($k, "{$p}."))
            ->mapWithKeys(fn ($v, $k) => [substr($k, strlen($p) + 1) => $v])->all();

        return ['vendeur' => $section('pp'), 'acquéreur' => $section('acq'),
            'co-vendeur' => $donnees['co_vendeurs'][0], 'co-acquéreur' => $donnees['co_acquereurs'][0]];
    }

    private function assertSaisieGardee(Dossier $dossier, array $attendu = self::SAISIE): void
    {
        foreach (self::emplacements($dossier) as $qui => $valeurs) {
            foreach ($attendu as $cle => $valeur) {
                $this->assertSame($valeur, $valeurs[$cle] ?? null, "{$qui} : {$cle}");
            }
            $this->assertSame('T0000007', $valeurs['repr_cni'], $qui);
            $this->assertStringContainsString('représentée par Madame Nene ZZDIRIGE', $valeurs['comparution'], $qui);
            $this->assertStringContainsString('titulaire du Passeport n° T0000007', $valeurs['comparution'], $qui);
        }
    }

    public function test_sans_fiche_la_saisie_est_conservee_a_la_creation_et_a_la_modification(): void
    {
        $dossier = $this->creer($this->vente());
        $this->assertSaisieGardee($dossier);

        $vente = $this->vente();
        $vente['donnees']['pp.repr_ne_a'] = 'Labé';
        $this->patch("/dossiers/{$dossier->reference}/questionnaire", $vente + ['managedRoles' => ['vendeur', 'acheteur', 'co_vendeur', 'co_acheteur']])
            ->assertSessionHasNoErrors();
        $this->assertSame('Labé', $dossier->fresh()->questionnaire->donnees['pp.repr_ne_a']);
        $this->assertSaisieGardee($dossier, array_diff_key(self::SAISIE, ['repr_ne_a' => 0]));

        // Une nouvelle projection ne change plus rien : l'acte est stable.
        $this->assertFalse(app(ClientProjectionService::class)->reprojeter($dossier->fresh()));
    }

    public function test_une_fiche_incomplete_n_efface_pas_la_saisie_et_garde_la_priorite(): void
    {
        $fiche = Client::create(['type' => 'physique', 'civilite' => 'Mme', 'prenom_nom' => 'Nene ZZDIRIGE', 'ne_a' => 'Boké']);
        $dossier = $this->creer($this->vente($fiche->id));

        $this->assertSaisieGardee($dossier, ['repr_ne_a' => 'Boké'] + self::SAISIE);
        $this->assertNull($fiche->fresh()->piece_numero, "La saisie du dossier ne s'écrit pas sur la fiche.");
    }
}
