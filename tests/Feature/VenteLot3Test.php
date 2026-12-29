<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Client;
use App\Models\Dossier;
use App\Models\Partie;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\DossierStepService;
use App\Services\FicheRecueilPdfService;
use App\Support\DocumentsVente;
use App\Support\VariantesRedaction;
use Database\Seeders\TypeActeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Module Vente, lot 3 : parties, biens, échéancier et pièces. Personnes et biens inventés. */
class VenteLot3Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur, RoleUtilisateur::Notaire, RoleUtilisateur::Reviseur]);
        $this->admin->forceFill(['initiales' => 'ZZ'])->save();
        $this->seed(TypeActeSeeder::class);
    }

    private function envoi(string $code, array $donnees, array $parties): array
    {
        $client = Client::create(['type' => 'physique', 'nom_famille' => 'ZZDEMANDEUR', 'prenoms' => 'Fictif']);

        return [
            'type_acte_id' => TypeActe::where('code', $code)->value('id'), 'objet' => 'Vente fictive de test automatique',
            'notaire_id' => $this->admin->id, 'reviseur_id' => $this->admin->id, 'client_principal_id' => $client->id,
            'donnees' => $donnees, 'parties' => $parties,
        ];
    }

    private function creer(string $code, array $donnees, array $parties): Dossier
    {
        $this->actingAs($this->admin)->post('/dossiers', $this->envoi($code, $donnees, $parties))->assertSessionHasNoErrors();

        return Dossier::latest('id')->firstOrFail();
    }

    private function vendeur(array $plus = []): array
    {
        return $plus + ['nom' => 'ZZVENDEUR Awa', 'role' => 'vendeur', 'type_personne' => 'physique', 'donnees_prefixe' => 'pp', 'cle_locale' => 'v1'];
    }

    private function acheteur(array $plus = []): array
    {
        return $plus + ['nom' => 'ZZACHETEUR Bala', 'role' => 'acheteur', 'type_personne' => 'physique', 'donnees_prefixe' => 'acq', 'cle_locale' => 'a1'];
    }

    /** @return array<int, string> catégories bloquantes manquantes, toutes parties confondues */
    private function bloquantes(Dossier $dossier): array
    {
        return $dossier->fresh()->parties->flatMap(fn (Partie $p) => $p->piecesChecklist())
            ->filter(fn (array $c) => ! $c['est_fourni'] && ! $c['a_confirmer'])->pluck('categorie')->sort()->values()->all();
    }

    public function test_deux_vendeurs_et_une_societe_representee_sont_enregistres_a_leur_place(): void
    {
        $dossier = $this->creer('VTE-SAN', [
            'pp.type_personne' => 'Personne physique', 'pp.prenom_nom' => 'ZZVENDEUR Awa',
            'co_vendeurs' => [['type_personne' => 'Personne physique', 'prenom_nom' => 'ZZSECOND Mory', 'part' => '40']],
            'acq.type_personne' => 'Personne morale', 'acq.denomination' => 'ZZFICTIVE SA', 'acq.est_represente' => true,
        ], [
            $this->vendeur(),
            ['nom' => 'ZZSECOND Mory', 'role' => 'co_vendeur', 'type_personne' => 'physique', 'donnees_bloc' => 'co_vendeurs', 'donnees_index' => 0, 'cle_locale' => 'v2'],
            $this->acheteur(['nom' => 'ZZFICTIVE SA', 'type_personne' => 'morale', 'represente_par_cle' => 'm1',
                'representation_motif' => 'organique', 'representation_qualite' => 'Directrice Générale']),
            ['nom' => 'ZZDIRIGE Nene', 'role' => 'mandataire', 'type_personne' => 'physique', 'cle_locale' => 'm1'],
        ]);

        $this->assertSame(['acheteur', 'co_vendeur', 'mandataire', 'vendeur'], $dossier->parties->pluck('role')->sort()->values()->all());
        $donnees = $dossier->questionnaire->donnees;
        $this->assertSame('ZZDIRIGE Nene', $donnees['acq.repr_prenom_nom']);
        $this->assertSame('Directrice Générale', $donnees['acq.repr_qualite']);
        $this->assertSame('40', $donnees['co_vendeurs'][0]['part'], 'La projection ne doit pas effacer la part.');

        // Une pièce d'identité par personne, le RCCM de la société, et les pièces du bien.
        $this->assertSame(
            ['acte_acquisition', 'cni', 'cni', 'cni', 'declaration_rccm', 'plan_masse'],
            $this->bloquantes($dossier),
        );
    }

    public function test_les_pieces_du_bien_dependent_du_type_de_vente(): void
    {
        foreach (['VTE-IMM' => ['cni', 'cni', 'titre_foncier'], 'VTE-SAN' => ['acte_acquisition', 'cni', 'cni', 'plan_masse'], 'VTE-MEU' => ['cni', 'cni']] as $code => $attendu) {
            $this->assertSame($attendu, $this->bloquantes($this->creer($code, [], [$this->vendeur(), $this->acheteur()])), $code);
        }
    }

    public function test_les_pieces_facultatives_suivent_le_bien_et_ne_bloquent_pas(): void
    {
        $categories = fn (array $donnees) => collect($this->creer('VTE-IMM', $donnees, [$this->vendeur()])->parties->first()->piecesChecklist())->pluck('categorie');

        $nu = $categories(['bien.bati' => 'Non bâti']);
        $this->assertNotContains('permis_construire', $nu);
        $this->assertNotContains('bail', $nu);
        $this->assertContains('quitus_edg', $nu);

        $occupe = $categories(['bien.bati' => 'Bâti', 'bien.occupe' => true]);
        $this->assertContains('permis_construire', $occupe);
        $this->assertContains('bail', $occupe);

        foreach (Partie::PIECES_FACULTATIVES as $categorie) {
            $this->assertFalse(Partie::pieceEstBloquante($categorie), $categorie);
            $this->assertContains($categorie, Partie::categoriesPiecesRequises(), "« {$categorie} » n'est dans aucun jeu.");
        }
    }

    /** Le formulaire part en FormData : une case s'enregistre « 1 », pas `true`. */
    public function test_une_case_enregistree_en_texte_reste_une_case(): void
    {
        $dossier = $this->creer('VTE-IMM', ['bien.occupe' => '1', 'pp.est_represente' => '0', 'co_vendeurs' => [['est_represente' => '1']]], [$this->vendeur()]);

        $this->assertContains('bail', collect($dossier->parties->first()->piecesChecklist())->pluck('categorie'));

        // Rouvert, le questionnaire doit retrouver des booléens : `showIf: { equals: true }`.
        $donnees = $this->actingAs($this->admin)->get("/dossiers/{$dossier->reference}")->assertOk()
            ->viewData('page')['props']['dossier']['questionnaire'];
        $this->assertTrue($donnees['bien.occupe']);
        $this->assertFalse($donnees['pp.est_represente']);
        $this->assertTrue($donnees['co_vendeurs'][0]['est_represente']);
        $this->assertSame('1', $dossier->fresh()->questionnaire->donnees['bien.occupe'], "L'enregistré ne se réécrit pas à la lecture.");
    }

    public function test_la_fiche_signee_montre_le_representant_une_seule_fois(): void
    {
        $dossier = $this->creer('VTE-MEU', ['acq.type_personne' => 'Personne morale', 'acq.denomination' => 'ZZFICTIVE', 'acq.est_represente' => '1',
            'co_vendeurs' => [['type_personne' => 'Personne physique', 'prenom_nom' => 'ZZSECOND Mory', '__saisieLibre' => '1']]], [
            $this->vendeur(),
            ['nom' => 'ZZSECOND Mory', 'role' => 'co_vendeur', 'type_personne' => 'physique', 'donnees_bloc' => 'co_vendeurs', 'donnees_index' => 0, 'cle_locale' => 'v2'],
            $this->acheteur(['nom' => 'ZZFICTIVE', 'type_personne' => 'morale', 'represente_par_cle' => 'm1', 'representation_motif' => 'organique', 'representation_qualite' => 'Gérante']),
            ['nom' => 'ZZDIRIGE Nene', 'role' => 'mandataire', 'type_personne' => 'physique', 'cle_locale' => 'm1'],
        ]);

        $fiche  = app(FicheRecueilPdfService::class)->donneesGeneriques($dossier);
        $lignes = collect($fiche['groupes'])->flatten(1);
        $this->assertSame(1, $lignes->where('valeur', 'ZZDIRIGE Nene')->count());
        $this->assertSame([], $lignes->pluck('label')->filter(fn ($l) => preg_match('/^Repr |Comparution|saisieLibre/', $l))->values()->all());
        $this->assertSame(['ZZVENDEUR Awa', 'ZZSECOND Mory', 'ZZFICTIVE'], array_column($fiche['signataires'], 'nom'));
    }

    public function test_un_mandataire_du_vendeur_apporte_sa_piece_et_le_vendeur_sa_procuration(): void
    {
        $dossier = $this->creer('VTE-MEU', ['pp.est_represente' => true, 'pp.repr_pouvoir_encaisser' => 'Oui'], [
            $this->vendeur(['represente_par_cle' => 'm1', 'representation_motif' => 'procuration', 'representation_titre_date' => '2026-12-01']),
            ['nom' => 'ZZMANDAT Issa', 'role' => 'mandataire', 'type_personne' => 'physique', 'cle_locale' => 'm1'],
        ]);

        $this->assertSame(['cni', 'cni', 'procuration'], $this->bloquantes($dossier));
        $this->assertSame('Oui', $dossier->questionnaire->donnees['pp.repr_pouvoir_encaisser'], 'La projection ne doit pas effacer ce pouvoir.');
    }

    public function test_une_vente_anterieure_ne_reclame_aucune_piece_nouvelle(): void
    {
        $ancien = Dossier::create([
            'reference' => 'TST-VT3-ANCIEN', 'type_acte_id' => TypeActe::where('code', 'VTE-IMM')->value('id'),
            'etape' => EtapeDossier::Initialisation, 'redacteur_id' => $this->admin->id, 'notaire_id' => $this->admin->id,
            'objet' => 'Vente fictive antérieure',
        ]);
        $ancien->questionnaire()->create(['donnees' => ['pp.prenom_nom' => 'ZZVENDEUR Awa']]);
        $ancien->parties()->create(['nom' => 'ZZVENDEUR Awa', 'role' => 'vendeur']);

        $this->assertSame([], $ancien->fresh()->parties->first()->piecesChecklist());

        // L'écran ne propose pas davantage : sinon on dépose une pièce que personne n'attend.
        $regles = $this->actingAs($this->admin)->get('/dossiers/TST-VT3-ANCIEN')->assertOk()->viewData('page')['props']['piecesRequises'];
        $this->assertArrayNotHasKey('vendeur', (array) $regles['parRole']);
        $this->assertArrayNotHasKey('co_acheteur', (array) $regles['moraleParRole']);
        $this->assertSame([], (array) $regles['parTypeActe']);
        $this->assertArrayHasKey('associe', (array) $regles['parRole'], 'Les autres rôles gardent leurs pièces.');
    }

    public function test_l_initialisation_attend_les_pieces_obligatoires(): void
    {
        $dossier = $this->creer('VTE-MEU', [], [$this->vendeur(), $this->acheteur()]);
        $erreurs = fn () => (new \ReflectionMethod(DossierStepService::class, 'erreursDeConstitution'))
            ->invoke(app(DossierStepService::class), $dossier->fresh());

        $this->assertArrayHasKey('pieces', $erreurs());

        foreach ($dossier->parties as $partie) {
            $this->actingAs($this->admin)->post("/parties/{$partie->id}/pieces/cni/televerser", ['fichier' => UploadedFile::fake()->create('piece.pdf', 10, 'application/pdf')])
                ->assertSessionHasNoErrors();
        }

        $this->assertArrayNotHasKey('pieces', $erreurs(), 'Le justificatif d\'achat, facultatif, ne doit pas bloquer.');
    }

    public function test_un_echeancier_different_du_prix_est_refuse(): void
    {
        $donnees = fn (string $solde) => ['bien.prix_vente_chiffres' => '100000000', 'echeancier' => [
            ['nature' => 'Acompte', 'montant_chiffres' => '30000000'], ['nature' => 'Solde', 'montant_chiffres' => $solde],
        ]];

        $this->actingAs($this->admin)->post('/dossiers', $this->envoi('VTE-IMM', $donnees('60000000'), [$this->vendeur()]))
            ->assertSessionHasErrors('donnees.echeancier');
        $this->assertSame(0, Dossier::count());

        $this->creer('VTE-IMM', $donnees('70000000'), [$this->vendeur()]);
    }

    public function test_les_textes_qui_ne_conviennent_pas_sont_signales(): void
    {
        $avertir = fn (string $code, array $donnees) => implode("\n", DocumentsVente::pourDossier($this->creer($code, $donnees, []))['avertissements']);

        $this->assertStringContainsString("n'a pas acheté le bien (Héritage)", $avertir('VTE-SAN', ['bien.origine_mode' => 'Héritage']));
        $this->assertStringContainsString('Plusieurs vendeurs', $avertir('VTE-MEU', ['co_vendeurs' => [['prenom_nom' => 'ZZSECOND Mory']]]));
        $this->assertStringContainsString('acompte', $avertir('VTE-SAN', ['bien.prix_vente_chiffres' => '10', 'echeancier' => [['nature' => 'Acompte', 'montant_chiffres' => '10']]]));
        // Au tarif normal, la clause se retire seule depuis le lot 4 (VenteLot4Test) : plus rien à relire.
        $this->assertSame('', $avertir('VTE-IMM', ['fiscalite.regime' => DocumentsVente::TARIF_NORMAL]));
        // Le contrat avec titre décrit un terrain pour habitation, celui sans titre un bien à démolir.
        $this->assertStringContainsString("n'est pas celui", $avertir('VTE-IMM', ['fiscalite.regime' => DocumentsVente::FAVEURS[0]]));
        $this->assertSame('', $avertir('VTE-SAN', ['bien.origine_mode' => 'Achat', 'fiscalite.regime' => DocumentsVente::FAVEURS[0]]));
    }

    public function test_les_reponses_du_formulaire_sont_celles_que_le_serveur_lit(): void
    {
        $js = str_replace("\r\n", "\n", file_get_contents(resource_path('js/data/questionnaires.js')));

        foreach (['ORIGINES_BIEN' => DocumentsVente::ORIGINE_ACHAT, 'REGIMES_FISCAUX_VENTE' => DocumentsVente::TARIF_NORMAL] as $liste => $premier) {
            $this->assertSame(1, preg_match("/export const {$liste} = \[(.*?)\];/s", $js, $m));
            $this->assertStringStartsWith("'{$premier}'", trim($m[1]));
            foreach ($liste === 'REGIMES_FISCAUX_VENTE' ? DocumentsVente::FAVEURS : [] as $faveur) {
                $this->assertStringContainsString($faveur, $m[1]);
            }
        }
    }

    public function test_la_ville_du_bureau_foncier_est_la_prefecture_par_defaut(): void
    {
        $this->assertSame('Dubréka', VariantesRedaction::racine(['bien.prefecture' => 'Dubréka'])['bien.ville']);
        $this->assertArrayNotHasKey('bien.ville', VariantesRedaction::racine(['bien.prefecture' => 'Dubréka', 'bien.ville' => 'Coyah']));
    }
}
