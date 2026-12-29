<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Bareme;
use App\Models\Client;
use App\Models\Demande;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Services\FicheRecueilPdfService;
use App\Services\FormaliteGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;

/** Module Vente, lot 1 : les anomalies relevées sur le site en décembre 2026. Personnes et biens inventés. */
class VenteLot1Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private TypeActe $type;

    /** @var array<int, string> */
    private array $aSupprimer = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur, RoleUtilisateur::Notaire]);
        $this->type = TypeActe::firstOrCreate(
            ['code' => 'VTE-IMM'],
            ['label' => 'Vente immobilière', 'categorie' => 'vente', 'prefixe_reference' => 'VTE', 'actif' => true],
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->aSupprimer as $reference) {
            File::deleteDirectory(storage_path('app/public/documents/' . $reference));
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $donnees */
    private function dossier(array $donnees = [], EtapeDossier $etape = EtapeDossier::Edition): Dossier
    {
        $dossier = Dossier::create([
            'reference' => 'TST-VTE-' . fake()->unique()->numerify('######'), 'type_acte_id' => $this->type->id, 'etape' => $etape,
            'redacteur_id' => $this->admin->id, 'notaire_id' => $this->admin->id, 'objet' => 'Vente fictive de test',
        ]);
        $dossier->questionnaire()->create(['donnees' => $donnees]);
        $this->aSupprimer[] = $dossier->reference;

        return $dossier->fresh();
    }

    private function modele(string $nom, ?string $texte): void
    {
        ModeleActe::create(['nom' => $nom, 'type_document' => 'acte_principal', 'chemin_fichier' => "modeles/vente/{$nom}.docx",
            'version' => 1, 'est_actif' => true, 'applicable_tous' => true]);
        if ($texte === null) {
            return;
        }
        $word = new PhpWord();
        $word->addSection()->addText($texte);
        Storage::disk('local')->makeDirectory('modeles/vente');
        IOFactory::createWriter($word, 'Word2007')->save(Storage::disk('local')->path("modeles/vente/{$nom}.docx"));
    }

    public function test_une_date_iso_s_ecrit_en_toutes_lettres_comme_une_date_francaise(): void
    {
        $this->modele('contrat', 'Né le ${pp.date_naissance_texte}, soit ${pp.date_naissance}.');

        $textes = array_map(function (string $date) {
            $dossier = $this->dossier(['pp.date_naissance' => $date]);
            app(ActesGeneratorService::class)->produireActes($dossier);
            $zip = new \ZipArchive();
            $zip->open(storage_path('app/public/' . $dossier->documents()->first()->versionActuelle->chemin_fichier));

            return strip_tags($zip->getFromName('word/document.xml'));
        }, ['1985-03-15', '15/03/1985']);

        $this->assertStringContainsString('quinze Mars mille neuf cent quatre-vingt-cinq', $textes[0]);
        $this->assertStringContainsString('soit 15/03/1985.', $textes[0]);
        $this->assertSame($textes[1], $textes[0]);
    }

    public function test_un_modele_absent_est_annonce_a_l_ecran_et_sur_l_acte(): void
    {
        $this->modele('contrat', 'Contrat');
        $this->modele('bordereau', null);
        $dossier = $this->dossier();

        $this->actingAs($this->admin)->post("/dossiers/{$dossier->reference}/generer-documents")
            ->assertSessionHas('success')->assertSessionHas('error');

        $this->assertStringContainsString('« bordereau »', session('error'));
        $this->assertStringNotContainsString('« contrat »', session('error'));
        $this->assertSame(['bordereau'], $dossier->fresh()->actesVierges());
    }

    public function test_une_vente_demande_le_certificateur_et_le_client_de_l_etude(): void
    {
        $envoi = ['type_acte_id' => $this->type->id, 'objet' => 'Vente fictive de test', 'notaire_id' => $this->admin->id];

        $this->actingAs($this->admin)->post('/dossiers', $envoi)
            ->assertSessionHasErrors(['reviseur_id', 'client_principal_id']);
        $this->assertSame(0, Dossier::count());

        $vendeur = Client::create(['type' => 'physique', 'nom_famille' => 'TESTVENDEUR', 'prenoms' => 'Fictif']);
        $this->actingAs($this->admin)
            ->post('/dossiers', $envoi + ['reviseur_id' => $this->certificateurId(), 'client_principal_id' => $vendeur->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($vendeur->id, Dossier::sole()->client_principal_id);
    }

    /** Une demande convertie est l'autre porte d'entrée d'un dossier : mêmes exigences. */
    public function test_une_demande_de_vente_convertie_demande_les_memes_choses(): void
    {
        $demande = Demande::create(['token' => 'jeton-fictif', 'type_acte_id' => $this->type->id, 'client_role' => 'vendeur',
            'statut' => 'soumise', 'expire_at' => now()->addWeek(), 'cree_par_id' => $this->admin->id, 'source' => 'manuel']);
        $envoi = ['objet' => 'Vente fictive de test', 'notaire_id' => $this->admin->id];

        $this->actingAs($this->admin)->post("/demandes/{$demande->id}/convertir", $envoi)
            ->assertSessionHasErrors(['reviseur_id', 'client_principal_id']);

        $client        = Client::create(['type' => 'physique', 'nom_famille' => 'TESTVENDEUR', 'prenoms' => 'Fictif']);
        $certificateur = $this->certificateurId();
        $this->actingAs($this->admin)
            ->post("/demandes/{$demande->id}/convertir", $envoi + ['reviseur_id' => $certificateur, 'client_principal_id' => $client->id])
            ->assertSessionHasNoErrors();

        $dossier = Dossier::sole();
        $this->assertSame([$certificateur, $client->id], [$dossier->reviseur_id, $dossier->client_principal_id]);
    }

    public function test_les_echeances_partent_de_la_derniere_signature(): void
    {
        Carbon::setTestNow('2026-12-01 10:00');
        Bareme::create(['type_acte_id' => $this->type->id, 'organisme' => 'dni', 'libelle' => 'Enregistrement', 'nature' => 'debours',
            'base_calcul' => 'montant_fixe', 'montant_fixe' => 1000, 'actif' => true, 'genere_formalite' => true, 'delai_heures' => 72]);
        $dossier = $this->dossier(etape: EtapeDossier::Signature);
        app(FormaliteGenerationService::class)->genererFormalites($dossier);
        $echeance = fn () => $dossier->formalites()->sole()->echeance_at?->toDateString();
        $signer   = fn (array $dates) => $this->actingAs($this->admin)
            ->patch("/dossiers/{$dossier->reference}/signatures", $dates)->assertSessionHasNoErrors();

        $this->assertNull($echeance(), "Un acte non signé n'a pas d'échéance.");

        Carbon::setTestNow('2026-12-20 10:00');
        $signer(['date_signature_client' => '2026-12-10']);
        $this->assertNull($echeance(), 'Il manque encore une signature.');
        $signer(['date_signature_notaire' => '2026-12-12']);
        $this->assertSame('2026-12-15', $echeance());
        $signer(['date_signature_client' => '2026-12-14']);
        $this->assertSame('2026-12-17', $echeance(), 'La dernière des deux dates fait foi.');

        // Une démarche déposée court de son dépôt : une date de signature corrigée n'y touche plus.
        $dossier->formalites()->sole()->update(['statut' => 'depose', 'depose_at' => '2026-12-15', 'echeance_at' => '2026-12-18']);
        app(FormaliteGenerationService::class)->fixerEcheances($dossier->fresh());
        $this->assertSame('2026-12-18', $echeance());
    }

    public function test_la_fiche_imprimee_parle_comme_le_formulaire(): void
    {
        $dossier = $this->dossier([
            'bien.prix_vente_chiffres' => 1150000000, 'bien.lieu_de' => 'Lotissement Fictif', 'pp.prenom_nom' => 'Fictif TESTVENDEUR',
            'acq.prenom_nom' => 'Fictive TESTACHETEUSE', 'acq.date_naissance' => '1990-04-01', 'pp.adresse' => 'Ancienne clé',
        ]);
        $dossier->parties()->create(['role' => 'vendeur', 'nom' => 'Fictif TESTVENDEUR']);
        $dossier->parties()->create(['role' => 'acheteur', 'nom' => 'Fictive TESTACHETEUSE']);
        $fiche = app(FicheRecueilPdfService::class);
        $signature = ['image' => 'data:image/png;base64,AAAA', 'signataire' => 'fictive testacheteuse', 'date' => '20/12/2026', 'empreinte' => 'abc'];

        $donnees = $fiche->donneesGeneriques($dossier->fresh(['typeActe', 'questionnaire', 'parties']), $signature);

        $this->assertSame(['Vendeur', 'Acquéreur', 'Bien immobilier', 'Transaction', 'Autres informations'], array_keys($donnees['groupes']));
        $this->assertSame([['label' => 'Prix de vente', 'valeur' => '1.150.000.000 GNF']], $donnees['groupes']['Transaction']);
        $this->assertContains(['label' => 'Date de naissance', 'valeur' => '01/04/1990'], $donnees['groupes']['Acquéreur']);
        $this->assertSame([['label' => 'Adresse', 'valeur' => 'Ancienne clé']], $donnees['groupes']['Autres informations']);

        $this->assertSame(['Signature du vendeur', "Signature de l'acquéreur"], array_column($donnees['signataires'], 'titre'));
        $this->assertNull($donnees['signataires'][0]['signature']);
        $this->assertSame($signature, $donnees['signataires'][1]['signature']);

        $html = view('fiches_recueil.pdf', $donnees)->render();
        $this->assertStringContainsString('Acquéreur', $html);
        $this->assertStringNotContainsString('Prix vente chiffres', $html);
    }
}
