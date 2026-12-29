<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Bareme;
use App\Models\Client;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\ModeleActe;
use App\Models\Setting;
use App\Models\TypeActe;
use App\Models\User;
use App\Models\VersementPrix;
use App\Notifications\AlerteVenteNotification;
use App\Services\ActesGeneratorService;
use App\Services\DossierStepService;
use App\Support\AlertesVente;
use App\Support\SignaturesVente;
use App\Support\SuiviPrixVente;
use Database\Seeders\ModelesVenteSeeder;
use Database\Seeders\TypeActeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;

/** Module Vente, lot 5 : prix versé, signatures, dépôt, archivage, rappels. Personnes et biens inventés. */
class VenteLot5Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var array<int, string> */
    private array $aSupprimer = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00');
        config(['actes.conversion_pdf.pages_a_la_generation' => false]);
        Storage::fake('local');
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur, RoleUtilisateur::Notaire]);
        $this->admin->forceFill(['initiales' => 'ZZ'])->save();
        $this->seed(TypeActeSeeder::class);
        ModeleActe::query()->delete();
        ModelesVenteSeeder::installer();
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        foreach ($this->aSupprimer as $reference) {
            File::deleteDirectory(storage_path('app/public/documents/' . $reference));
        }
        parent::tearDown();
    }

    private function dossier(string $code, EtapeDossier $etape, array $donnees = [], array $attributs = []): Dossier
    {
        $dossier = Dossier::create($attributs + [
            'reference' => 'TST-VT5-' . fake()->unique()->numerify('######'),
            'type_acte_id' => TypeActe::where('code', $code)->value('id'), 'etape' => $etape,
            'redacteur_id' => $this->admin->id, 'notaire_id' => $this->admin->id, 'objet' => 'Vente fictive de test',
            'pieces_vente_exigees' => true,
        ]);
        $dossier->questionnaire()->create(['donnees' => $donnees + ['bien.prix_vente_chiffres' => '1000000']]);
        $this->aSupprimer[] = $dossier->reference;

        return $dossier->fresh();
    }

    private function verser(Dossier $dossier, array $plus = [])
    {
        return $this->post("/dossiers/{$dossier->reference}/versements-prix", $plus + [
            'nature' => 'Acompte', 'montant' => 400000, 'date_versement' => '2026-12-10', 'moyen' => 'cheque', 'cheque_numero' => 'CHQ-77',
        ]);
    }

    private static function texte(Dossier $dossier, string $categorie): string
    {
        $version = $dossier->documents()->where('categorie', $categorie)->latest('id')->first()->versionActuelle;
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('public')->path($version->chemin_fichier));
        $texte = strip_tags($zip->getFromName('word/document.xml'));
        $zip->close();

        return str_replace(["\u{A0}", "\u{202F}"], ' ', $texte);
    }

    /** Remplace le fichier d'un modèle par une ligne de balises. */
    private function modele(string $nom, string $ligne): ModeleActe
    {
        $modele = ModeleActe::where('nom', $nom)->firstOrFail();
        $word = new PhpWord;
        $word->addSection()->addText($ligne);
        IOFactory::createWriter($word, 'Word2007')->save(Storage::disk('local')->path($modele->chemin_fichier));

        return $modele;
    }

    private function refus(Dossier $dossier): array
    {
        try {
            app(DossierStepService::class)->avancer($dossier->fresh(), $this->admin);
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    }

    public function test_le_prix_se_suit_sans_toucher_a_la_facture(): void
    {
        $dossier = $this->dossier('VTE-IMM', EtapeDossier::Formalites);
        $this->verser($dossier)->assertSessionHasNoErrors();
        $this->verser($dossier, ['nature' => 'Solde', 'montant' => 700000])->assertSessionHasErrors('montant');
        $this->verser($dossier, ['date_versement' => '2026-12-21'])->assertSessionHasErrors('date_versement');
        $this->verser($dossier, ['nature' => 'Solde', 'montant' => 600000, 'moyen' => 'virement'])->assertSessionHasNoErrors();

        $suivi = SuiviPrixVente::pourEcran($dossier->fresh());
        $this->assertEquals([1000000, 1000000, 0], [$suivi['prix'], $suivi['verse'], $suivi['reste']]);
        $this->assertNull($suivi['versements'][1]['cheque_numero'], 'un virement ne garde pas de numéro de chèque');
        $this->assertSame(0, $dossier->factures()->count() + $dossier->decaissements()->count());

        // Corriger compte son propre montant comme disponible.
        $solde = VersementPrix::where('nature', 'Solde')->sole();
        $envoi = ['nature' => 'Solde', 'montant' => 600000, 'date_versement' => '2026-12-11'];
        $this->patch("/versements-prix/{$solde->id}", $envoi)->assertSessionHasNoErrors();
        $this->patch("/versements-prix/{$solde->id}", ['montant' => 600001] + $envoi)->assertSessionHasErrors('montant');
        $this->delete("/versements-prix/{$solde->id}")->assertSessionHasNoErrors();
        $this->assertSame(1, $dossier->versementsPrix()->count());
    }

    public function test_la_quittance_reprend_son_versement_et_le_suit(): void
    {
        $modele  = $this->modele("Quittance d'acompte de vente avec titre foncier — vendeur personne, acheteur personne", 'LE ${date_acte_lettres} [${versement.montant_chiffres}] (${versement.montant_lettres}) CHEQUE ${versement.cheque_numero}');
        $dossier = $this->dossier('VTE-IMM', EtapeDossier::Edition);
        $this->verser($dossier);
        $versement = $dossier->versementsPrix()->sole();
        $url       = "/dossiers/{$dossier->reference}/quittances";

        $this->assertSame(["Quittance d'acompte de vente avec titre foncier — vendeur personne, acheteur personne"], array_column(SuiviPrixVente::pourEcran($dossier->fresh())['versements'][0]['modeles'], 'nom'));
        $this->post($url, ['modele_acte_id' => $modele->id, 'versement_id' => $versement->id])->assertSessionHasNoErrors();
        $this->post($url, ['modele_acte_id' => $modele->id, 'versement_id' => $versement->id])->assertSessionHasErrors('versement_id');

        $texte = self::texte($dossier, 'quittance');
        $this->assertStringContainsStringIgnoringCase('dix décembre', $texte);
        $this->assertStringContainsString('[400 000]', str_replace('.', ' ', $texte));
        $this->assertStringContainsString('CHQ-77', $texte);

        $this->delete("/versements-prix/{$versement->id}")->assertSessionHasErrors('versement');
        $this->patch("/versements-prix/{$versement->id}", ['nature' => 'Acompte', 'montant' => 300000, 'date_versement' => '2026-12-12', 'moyen' => 'cheque', 'cheque_numero' => 'CHQ-78'])
            ->assertSessionHasNoErrors();
        $this->assertStringContainsString('CHQ-78', self::texte($dossier, 'quittance'));

        // Reprise à la main, elle n'est plus réécrite : le message le dit.
        $dossier->documents()->sole()->versionActuelle->update(['source' => 'upload']);
        $this->patch("/versements-prix/{$versement->id}", ['nature' => 'Acompte', 'montant' => 300000, 'date_versement' => '2026-12-12', 'moyen' => 'cheque', 'cheque_numero' => 'CHQ-79']);
        $this->assertStringContainsString("n'a pas été modifié", session('success'));
        $this->assertStringContainsString('CHQ-78', self::texte($dossier, 'quittance'));

        // Un versement d'un autre dossier est refusé.
        $autre = $this->dossier('VTE-IMM', EtapeDossier::Edition);
        $this->post("/dossiers/{$autre->reference}/quittances", ['modele_acte_id' => $modele->id, 'versement_id' => $versement->id])->assertSessionHasErrors('versement_id');
    }

    public function test_une_date_par_signataire(): void
    {
        $dossier  = $this->dossier('VTE-IMM', EtapeDossier::Signature, [], ['created_at' => '2026-12-01']);
        $mandant  = $dossier->parties()->create(['role' => 'vendeur', 'nom' => 'Zz MANDANT']);
        $mandat   = $dossier->parties()->create(['role' => 'mandataire', 'nom' => 'Zz MANDATAIRE']);
        $mandant->update(['represente_par_partie_id' => $mandat->id]);
        $second   = $dossier->parties()->create(['role' => 'co_vendeur', 'nom' => 'Zz SECOND']);
        $acheteur = $dossier->parties()->create(['role' => 'acheteur', 'nom' => 'Zz ACHETEUR']);
        $url      = "/dossiers/{$dossier->reference}/signatures";
        Dossier::whereKey($dossier->id)->update(['created_at' => '2026-12-01']);

        $this->assertSame(['Zz MANDATAIRE', 'Zz SECOND', 'Zz ACHETEUR'], array_column(SignaturesVente::pourEcran($dossier->fresh()), 'nom'));
        $this->patch($url, ['date_signature_notaire' => '2026-12-05', 'signataires' => [$mandat->id => '2026-12-10', $second->id => '2026-12-08']])->assertSessionHasNoErrors();
        $this->assertNull($dossier->fresh()->date_signature_client);
        $this->assertSame(['Zz ACHETEUR'], SignaturesVente::manquants($dossier->fresh()));
        $this->assertContains('date_signature_client', $this->refus($dossier));

        $this->patch($url, ['signataires' => [$acheteur->id => '2026-12-21']])->assertSessionHasErrors();
        $this->patch($url, ['signataires' => [$acheteur->id => '2026-12-09']])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-10', $dossier->fresh()->date_signature_client->toDateString());

        // Un signataire ajouté rouvre l'attente.
        $dossier->parties()->create(['role' => 'co_acheteur', 'nom' => 'Zz TARDIF']);
        SignaturesVente::synchroniser($dossier->fresh());
        $this->assertNull($dossier->fresh()->date_signature_client);
    }

    public function test_un_dossier_signe_avant_garde_ses_signatures(): void
    {
        $dossier = $this->dossier('VTE-SAN', EtapeDossier::Signature, [], ['date_signature_client' => '2026-12-20', 'date_signature_notaire' => '2026-12-20']);
        $a = $dossier->parties()->create(['role' => 'vendeur', 'nom' => 'Zz A']);
        $dossier->parties()->create(['role' => 'acheteur', 'nom' => 'Zz B']);
        $this->assertSame([], SignaturesVente::manquants($dossier->fresh()));

        // Retirer la date d'une personne ne retire pas celle de l'autre.
        $this->patch("/dossiers/{$dossier->reference}/signatures", ['signataires' => [$a->id => null]])->assertSessionHasNoErrors();
        $this->assertSame(['Zz A'], SignaturesVente::manquants($dossier->fresh()));
    }

    public function test_le_depot_foncier_s_ecrit_sur_le_bordereau(): void
    {
        $nom = ModeleActe::where('type_document', 'bordereau')->value('nom');
        $this->modele($nom, 'N° ${bien.bordereau_numero} REGISTRE ${bien.registre_numero} DU ${bien.registre_date_court}');
        $dossier = $this->dossier('VTE-IMM', EtapeDossier::Formalites);
        app(ActesGeneratorService::class)->produireActes($dossier, ['bordereau']);
        $this->assertStringContainsString('…', self::texte($dossier, 'bordereau'));

        $this->patch("/dossiers/{$dossier->reference}/depot-foncier", ['bordereau_numero' => 'B-12', 'registre_numero' => 'R-34', 'registre_date' => '2026-12-15'])
            ->assertSessionHasNoErrors();
        $this->assertStringContainsString('N° B-12 REGISTRE R-34 DU 15 Décembre 2026', self::texte($dossier, 'bordereau'));

        $sans = $this->dossier('VTE-SAN', EtapeDossier::Formalites);
        $this->patch("/dossiers/{$sans->reference}/depot-foncier", ['bordereau_numero' => 'B'])->assertNotFound();
    }

    public function test_l_archivage_attend_le_prix_et_les_lieux_mais_pas_la_facture(): void
    {
        $occupe  = ['bien.occupe' => true, 'bien.occupation_issue' => 'Le locataire part'];
        $dossier = $this->dossier('VTE-IMM', EtapeDossier::Expedition, $occupe);
        $facture = Facture::create(['dossier_id' => $dossier->id, 'numero' => 'ZZ-F1', 'statut' => 'emise', 'total_chiffres' => 50000]);
        $this->assertGreaterThan(0, $dossier->fresh()->soldeRestant());

        $this->assertEqualsCanonicalizing(['prix_vente', 'liberation'], $this->refus($dossier));
        $this->assertContains('facture', array_column(AlertesVente::pour($dossier->fresh()), 'cle'));

        $this->verser($dossier, ['nature' => 'Solde', 'montant' => 1000000]);
        $this->assertSame(['liberation'], $this->refus($dossier));
        $this->patch("/dossiers/{$dossier->reference}/liberation", ['liberation_constatee_le' => '2027-01-01'])->assertSessionHasErrors();
        $this->patch("/dossiers/{$dossier->reference}/liberation", ['liberation_constatee_le' => '2026-12-18'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->refus($dossier));
        $this->assertSame(EtapeDossier::Cloture, $dossier->fresh()->etape);

        // Archivé, le prix ne bouge plus ; la facture reste encaissable jusqu'à son solde.
        $this->verser($dossier)->assertForbidden();
        $this->assertTrue($this->admin->can('gererFacturation', $dossier->fresh()));
        $facture->update(['total_chiffres' => 0]);
        $this->assertFalse($this->admin->can('gererFacturation', $dossier->fresh()));
    }

    public function test_ce_qui_ne_retient_pas_l_archivage(): void
    {
        $occupe = ['bien.occupe' => true, 'bien.occupation_issue' => 'Le bail continue'];
        $bail   = $this->dossier('VTE-SAN', EtapeDossier::Expedition, $occupe);
        $this->assertSame(['prix_vente'], array_column(SuiviPrixVente::blocages($bail), 'cle'));
        $this->patch("/dossiers/{$bail->reference}/liberation", ['liberation_constatee_le' => '2026-12-18'])->assertNotFound();

        $this->assertSame([], $this->refus($this->dossier('VTE-MEU', EtapeDossier::Expedition)));
        $ancien = $this->dossier('VTE-IMM', EtapeDossier::Expedition, ['bien.occupe' => true, 'bien.occupation_issue' => 'Le locataire part'], ['pieces_vente_exigees' => false]);
        $this->assertSame([], $this->refus($ancien));

        // Les autres actes gardent leur règle : une facture impayée retient toujours l'archivage.
        $autre = $this->dossier('SOC-SARL', EtapeDossier::Expedition);
        Facture::create(['dossier_id' => $autre->id, 'numero' => 'ZZ-F2', 'statut' => 'emise', 'total_chiffres' => 50000]);
        $this->assertSame(['facturation'], $this->refus($autre));
        $this->assertNull(SuiviPrixVente::pourEcran($autre));
        $this->assertSame([], SignaturesVente::pourEcran($autre));
        $this->assertSame([], AlertesVente::pour($autre));
        $this->verser($autre)->assertForbidden();
    }

    public function test_les_rappels_suivent_les_delais_regles_et_ne_se_repetent_pas(): void
    {
        $client  = Client::create(['type' => 'physique', 'nom_famille' => 'ZZTEST', 'prenoms' => 'Fictif', 'piece_expire_le' => '2026-12-01']);
        $dossier = $this->dossier('VTE-IMM', EtapeDossier::Signature, [
            'bien.occupe' => true, 'bien.occupation_issue' => 'Le locataire part', 'bien.preavis_fin' => '25/12/2026',
            'echeancier' => [
                ['nature' => 'Acompte', 'montant_chiffres' => '400000', 'date_limite' => '01/12/2026'],
                ['nature' => 'Solde', 'montant_chiffres' => '600000', 'date_limite' => '30/12/2026'],
            ],
        ], ['date_signature_client' => '2026-11-25', 'date_signature_notaire' => '2026-11-26']);
        $dossier->parties()->create(['role' => 'vendeur', 'nom' => 'Zz EXPIRE', 'client_id' => $client->id]);
        $cles = fn () => array_map(fn ($c) => preg_replace('/_\d+$/', '', $c), array_column(AlertesVente::pour($dossier->fresh()), 'cle'));

        $this->assertEqualsCanonicalizing(['enregistrement', 'piece', 'preavis', 'solde'], $cles());
        $textes = implode(' ', array_column(AlertesVente::pour($dossier->fresh()), 'texte'));
        $this->assertStringContainsString('avant le 26/12/2026', $textes);
        $this->assertStringContainsString('dépassée depuis le 01/12/2026', $textes);

        $envoyees = fn () => $this->admin->notifications()->where('type', AlerteVenteNotification::class)->count();
        $this->artisan('ayelema:alerter-ventes')->assertSuccessful();
        $this->assertSame(4, $envoyees());
        $this->artisan('ayelema:alerter-ventes');
        $this->assertSame(4, $envoyees());

        // Les délais se règlent : 60 jours pour enregistrer, 2 jours d'avance.
        $this->post('/parametres/ventes', ['vente_enregistrement_jours' => 60, 'vente_alerte_avant_jours' => 2])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['piece', 'solde'], $cles());
        $this->verser($dossier);
        $this->assertEqualsCanonicalizing(['piece', 'solde'], $cles());
        $this->assertStringNotContainsString('dépassée', implode(' ', array_column(AlertesVente::pour($dossier->fresh()), 'texte')));

        // Déposé aux impôts, l'enregistrement n'est plus rappelé.
        Setting::set('vente_enregistrement_jours', 1);
        $this->assertContains('enregistrement', $cles());
        $dossier->formalites()->create(['organisme' => 'impots', 'libelle' => 'Zz', 'type_impot' => 'droits_enregistrement', 'statut' => 'depose', 'depose_at' => now()]);
        $this->assertNotContains('enregistrement', $cles());
    }

    public function test_un_collegue_etranger_au_dossier_ne_suit_pas_le_prix(): void
    {
        $dossier = $this->dossier('VTE-IMM', EtapeDossier::Formalites);
        $clerc = User::factory()->create(['actif' => true]);
        $clerc->syncRoles([RoleUtilisateur::Clerc]);
        $this->actingAs($clerc);
        $this->verser($dossier)->assertForbidden();
        $this->patch("/dossiers/{$dossier->reference}/depot-foncier", [])->assertForbidden();
        $this->post('/parametres/ventes', [])->assertForbidden();
    }

    public function test_la_fiche_du_dossier_s_ouvre_a_chaque_etape(): void
    {
        foreach (['VTE-IMM', 'VTE-SAN', 'VTE-MEU'] as $code) {
            foreach (EtapeDossier::cases() as $etape) {
                $dossier = $this->dossier($code, $etape, [], ['pieces_vente_exigees' => $code !== 'VTE-SAN']);
                $props = $this->get("/dossiers/{$dossier->reference}")->assertOk()->viewData('page')['props']['dossier'];
                $this->assertNotNull($props['suiviPrix']);
                $this->assertSame($code === 'VTE-IMM', $props['depotFoncier'] !== null);
            }
        }
    }

    public function test_pas_de_mutation_fonciere_sans_immeuble_et_retour_arriere(): void
    {
        $migration = require database_path('migrations/2026_12_30_120000_retirer_la_mutation_fonciere_des_ventes_sans_immeuble.php');
        $creer = fn (string $code, bool $actif) => Bareme::create(['type_acte_id' => TypeActe::where('code', $code)->value('id'), 'organisme' => 'Conservation',
            'libelle' => 'Frais de mutation Conservation Foncière', 'nature' => 'debours', 'base_calcul' => 'valeur_acte', 'taux' => 2, 'actif' => $actif, 'source' => 'Zz', 'genere_formalite' => true]);
        Bareme::where('libelle', 'Frais de mutation Conservation Foncière')->delete();
        $veh = $creer('VTE-VEH', true);
        $fds = $creer('VTE-FDS', false);
        $imm = $creer('VTE-IMM', true);
        $etat = fn () => [(bool) $veh->fresh()->actif, (bool) $fds->fresh()->actif, (bool) $imm->fresh()->actif];

        $migration->up();
        $this->assertSame([false, false, true], $etat());
        $migration->down();
        $this->assertSame([true, false, true], $etat());
        $this->assertSame('Zz', $veh->fresh()->source);
    }

    public function test_la_migration_des_tables_revient_en_arriere(): void
    {
        $migration = require database_path('migrations/2026_12_30_110000_suivre_le_prix_et_les_signatures_d_une_vente.php');
        $dossier = $this->dossier('VTE-IMM', EtapeDossier::Edition);
        $migration->down();
        $this->assertFalse(Schema::hasTable('versements_prix') || Schema::hasColumn('parties', 'date_signature') || Schema::hasColumn('dossiers', 'registre_date'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('versements_prix'));
        $this->assertNotNull($dossier->fresh());
    }
}
