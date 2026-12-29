<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Bareme;
use App\Models\CompteBancaire;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\Setting;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\CompteurPagesActes;
use App\Services\FacturationService;
use App\Services\FactureVenteService;
use App\Services\FormaliteGenerationService;
use App\Support\AlertesVente;
use App\Support\DocumentsVente;
use App\Support\GrilleVente;
use Database\Seeders\BaremeSeeder;
use Database\Seeders\ReglesGestionHonorairesSeeder;
use Database\Seeders\TypeActeSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use ZipArchive;

/** Module Vente, lot 6 : la note de frais, dans le fichier Excel de l'étude. Personnes et biens inventés. */
class VenteLot6Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-29 10:00');
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur, RoleUtilisateur::Notaire]);
        $this->seed(TypeActeSeeder::class);
        $this->seed(BaremeSeeder::class);
        $this->seed(ReglesGestionHonorairesSeeder::class);
        $this->actingAs($this->admin);
    }

    private function dossier(string $code, array $donnees = [], EtapeDossier $etape = EtapeDossier::Edition): Dossier
    {
        $dossier = Dossier::create([
            'reference' => 'TST-VT6-' . fake()->unique()->numerify('######'),
            'type_acte_id' => TypeActe::where('code', $code)->value('id'), 'etape' => $etape,
            'redacteur_id' => $this->admin->id, 'notaire_id' => $this->admin->id, 'objet' => 'Vente fictive de test',
        ]);
        $dossier->questionnaire()->create(['donnees' => $donnees + [
            'bien.prix_vente_chiffres' => '1150000000',
            'pp.type_personne' => 'Personne physique', 'pp.civilite' => 'M.', 'pp.prenom_nom' => 'Fictif TESTVENDEUR',
            'acq.type_personne' => 'Personne morale', 'acq.denomination' => 'TEST FICTIVE SA',
        ]]);

        return $dossier->fresh();
    }

    private function facture(string $code, array $donnees = [], ?int $pages = 32): Facture
    {
        $facture = app(FacturationService::class)->genererFacture($this->dossier($code, $donnees));

        return $pages ? $facture->definirPages($pages)->fresh() : $facture->fresh();
    }

    private static function lignes(Facture $facture): array
    {
        return $facture->fresh()->lignes->mapWithKeys(fn ($l) => [$l->designationImprimee() => $l->total()])->all();
    }

    /** @return array{0: array<string, string>, 1: DOMXPath, 2: string} cellules, feuille, classeur */
    private function lire(string $octets): array
    {
        $chemin = tempnam(sys_get_temp_dir(), 'vt6');
        file_put_contents($chemin, $octets);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($chemin));
        $dom = new DOMDocument;
        $dom->loadXML($zip->getFromName('xl/worksheets/sheet1.xml'));
        $classeur = $zip->getFromName('xl/workbook.xml');
        $zip->close();
        unlink($chemin);
        $x = new DOMXPath($dom);
        $x->registerNamespace('x', FactureVenteServiceNs::NS);
        $cellules = [];
        foreach ($x->query('//x:c[x:v or x:is]') as $c) {
            $v = $x->query('x:v', $c)->item(0);
            $cellules[$c->getAttribute('r')] = trim($v ? $v->textContent : $c->textContent);
        }

        return [$cellules, $x, $classeur];
    }

    public function test_les_huit_lignes_d_un_immeuble_et_le_taux_que_commande_la_fiscalite(): void
    {
        $communes = [
            'Frais de virement' => 500000.0, "Frais d'enquête" => 2500000.0, 'Timbres Fiscaux' => 64000.0,
            'Frais acte de consentement' => 1000000.0, 'Rôles' => 160000.0, 'Débours' => 2000000.0,
        ];
        foreach (['VTE-IMM', 'VTE-SAN'] as $code) {
            $normal = $this->facture($code);
            $this->assertEquals(['Honoraires = 5%' => 57500000.0, "Droits d'enregistrement = 5%" => 57500000.0] + $communes, self::lignes($normal));
            $this->assertSame(['honoraires', 'enregistrement', 'virement', 'enquete', 'timbres', 'consentement', 'roles', 'debours'], $normal->lignes->pluck('cle')->all());

            foreach (DocumentsVente::FAVEURS as $faveur) {
                $reduit = $this->facture($code, ['fiscalite.regime' => $faveur]);
                $this->assertSame(23000000.0, self::lignes($reduit)["Droits d'enregistrement = 2%"]);
                $this->assertEquals(86724000, $reduit->total_chiffres); // le total de l'exemple de l'étude
            }
        }
        $this->assertEquals(
            ['Honoraires = 5%' => 57500000.0, "Droits d'enregistrement" => 100000.0, 'Timbres Fiscaux' => 64000.0, 'Rôles' => 160000.0],
            self::lignes($this->facture('VTE-MEU')),
        );
    }

    public function test_la_demarche_d_enregistrement_suit_le_meme_taux(): void
    {
        foreach ([[[], 57500000], [['fiscalite.regime' => DocumentsVente::FAVEURS[0]], 23000000]] as [$donnees, $attendu]) {
            $dossier = $this->dossier('VTE-IMM', $donnees);
            app(FormaliteGenerationService::class)->genererFormalites($dossier);
            $this->assertEquals($attendu, $dossier->formalites()->where('type_impot', 'droits_enregistrement')->value('montant_calcule'));
            // Facultative sur la facture, la mutation reste une démarche.
            $this->assertTrue($dossier->formalites()->where('organisme', 'conservation_fonciere')->exists()
                || $dossier->formalites()->where('libelle', 'like', '%mutation%')->exists());
        }
    }

    public function test_le_fichier_sans_titre_foncier_reprend_l_exemple_de_l_etude(): void
    {
        $facture = $this->facture('VTE-SAN', ['fiscalite.regime' => DocumentsVente::FAVEURS[0]]);
        [$c, $x, $classeur] = $this->lire(app(FactureVenteService::class)->classeur($facture));

        $this->assertStringContainsString('N°…………/MAB /26', $c['A6']);
        $this->assertStringContainsString('…………', $c['A8']);
        $this->assertSame("Objet:Actes de vente d'un bien Immeuble par Monsieur Fictif TESTVENDEUR au profit de", $c['A9']);
        $this->assertSame('LA SOCIETE TEST FICTIVE SA', $c['A10']);
        $this->assertSame('Date: Le 29 Décembre 2026', $c['A12']);
        $this->assertSame('Assiette: Prix de vente soit GNF 1 150 000 000', $c['B15']);
        $this->assertMatchesRegularExpression('/^Honoraires {10,}= 5%$/', $c['B16']);
        $this->assertMatchesRegularExpression("/^Droits d'enregistrement {5,}=2%$/", $c['B17']);
        $this->assertSame(['57500000', '23000000', '500000', '2500000', '64000', '1000000', '160000', '2000000'],
            array_map(fn (int $r) => $c["D{$r}"], range(16, 23)));
        $this->assertSame(['1', '2', '3', '4', '5', '6', '7', '8'], array_map(fn (int $r) => $c["A{$r}"], range(16, 23)));
        $this->assertSame('32', $c['C20']);
        $this->assertArrayNotHasKey('C19', $c); // « Frais d'enquête » : quantité vide, comme sur la note
        $this->assertSame('86724000', $c['D25']);
        $this->assertSame('SUM(D16:D23)', $x->query("//x:c[@r='D25']/x:f")->item(0)->textContent);
        $this->assertStringContainsString('(86.724.000) FRANCS GUINEENS', $c['A27']);
        $this->assertStringContainsString("\$D\$44<", $classeur);
        $this->assertStringNotContainsString('${', implode(' ', $c));
    }

    public function test_avec_titre_foncier_et_meubles_la_ligne_se_repete_sans_toucher_au_format(): void
    {
        foreach (['VTE-IMM' => 8, 'VTE-MEU' => 4] as $code => $nombre) {
            [$c, $x, $classeur] = $this->lire(app(FactureVenteService::class)->classeur($this->facture($code)));
            $fin = 15 + $nombre;
            $this->assertSame('Honoraires  = 5%', $c['B16']);
            $this->assertSame("SUM(D16:D{$fin})", $x->query('//x:f')->item(0)->textContent);
            $this->assertStringContainsString('$D$' . (37 + $nombre - 1) . '<', $classeur);
            $this->assertStringContainsString($code === 'VTE-MEU' ? 'de biens meubles par' : "d'un bien Immeuble par", $c['A9']);
            $this->assertStringNotContainsString('${', implode(' ', $c));

            // Chaque ligne garde les styles et la hauteur de la rangée du modèle ; le reste est décalé tel quel.
            $modele = new ZipArchive;
            $modele->open(resource_path('factures/vente.xlsx'));
            $dom = new DOMDocument;
            $dom->loadXML($modele->getFromName('xl/worksheets/sheet1.xml'));
            $m = new DOMXPath($dom);
            $m->registerNamespace('x', FactureVenteServiceNs::NS);
            $forme = fn (DOMXPath $p, int $r) => array_map(
                fn ($n) => $n->nodeValue, iterator_to_array($p->query("//x:row[@r='{$r}']/@ht | //x:row[@r='{$r}']/@s | //x:row[@r='{$r}']/x:c/@s"), false),
            );
            foreach (range(1, 40) as $r) {
                $source = $r <= 16 ? $r : ($r <= $fin ? 16 : $r - $nombre + 1);
                $this->assertSame($forme($m, $source), $forme($x, $r), "{$code}, rangée {$r}");
            }
            $this->assertSame($m->query('//x:mergeCell')->length, $x->query('//x:mergeCell')->length);
        }
    }

    public function test_ajouter_renommer_et_retirer_des_lignes(): void
    {
        $facture = $this->facture('VTE-SAN');
        $ajout = ['designation' => 'Frais de test', 'quantite' => 1, 'montant' => 1, 'nature' => 'debours', 'taux' => 2.5];
        $this->post("/factures/{$facture->id}/lignes", $ajout)->assertSessionHasNoErrors();
        $this->assertSame(28750000.0, self::lignes($facture)['Frais de test = 2,5%']); // calculé par le serveur

        $virement = $facture->lignes->firstWhere('cle', 'virement');
        $this->patch("/lignes/{$virement->id}", ['designation' => 'Virement renommé', 'quantite' => 3, 'montant' => 1000])->assertSessionHasNoErrors();
        $this->delete('/lignes/' . $facture->lignes->firstWhere('cle', 'enquete')->id)->assertSessionHasNoErrors();

        [$c, $x] = $this->lire(app(FactureVenteService::class)->classeur($facture->fresh()));
        $this->assertSame(['Virement renommé', '3', '3000'], [$c['B18'], $c['C18'], $c['D18']]);
        $this->assertSame('Timbres Fiscaux', $c['B19']);
        $this->assertSame(['8', 'Frais de test  = 2,5%', '28750000'], [$c['A23'], $c['B23'], $c['D23']]);
        // La ligne ajoutée a la mise en forme de « Frais de virement ».
        $style = fn (string $r) => $x->query("//x:c[@r='{$r}']/@s")->item(0)->nodeValue;
        $this->assertSame([$style('B18'), $style('C18'), $style('D18')], [$style('B23'), $style('C23'), $style('D23')]);

        // Un autre acte n'a pas de ligne au taux : le champ est ignoré.
        $bail = $this->facture('BAI-HAB', [], null);
        $this->post("/factures/{$bail->id}/lignes", ['montant' => 700] + $ajout)->assertSessionHasNoErrors();
        $this->assertSame(700.0, self::lignes($bail)['Frais de test']);
        $this->get("/factures/{$bail->id}/excel")->assertNotFound();
    }

    public function test_la_mutation_fonciere_ne_se_compte_que_si_on_l_ajoute(): void
    {
        $facture = $this->facture('VTE-IMM');
        $mutation = Bareme::where('type_acte_id', $facture->dossier->type_acte_id)->where('cle', 'mutation')->sole();
        $this->assertFalse($facture->lignes->contains('bareme_id', $mutation->id));
        $this->get("/dossiers/{$facture->dossier->reference}")->assertInertia(fn ($p) => $p
            ->where('dossier.factureVente.facultatives.0.id', $mutation->id)->where('dossier.factureVente.plusValue.taux', 15));

        $this->post("/factures/{$facture->id}/facultatives/{$mutation->id}")->assertSessionHasNoErrors();
        $this->post("/factures/{$facture->id}/facultatives/{$mutation->id}")->assertSessionHasErrors('ligne');
        $this->assertSame(23000000.0, self::lignes($facture)['Frais de mutation Conservation Foncière = 2%']);

        // Ajoutée, elle survit au recalcul.
        $note = app(FacturationService::class)->genererFacture($facture->dossier->fresh());
        $this->assertTrue($note->lignes->contains('bareme_id', $mutation->id));
        $honoraires = Bareme::where('cle', 'honoraires')->first();
        $this->post("/factures/{$note->id}/facultatives/{$honoraires->id}")->assertNotFound();
    }

    public function test_les_rappels_de_provision_et_d_ecart_ne_bloquent_rien(): void
    {
        $cles = fn (Dossier $d) => array_column(AlertesVente::pour($d->fresh()), 'cle');
        $dossier = $this->dossier('VTE-SAN', [], EtapeDossier::Signature);
        $facture = app(FacturationService::class)->genererFacture($dossier);
        $facture->definirPages(10);
        $this->assertContains('provision', $cles($dossier));
        $this->assertNotContains('facture_ecart', $cles($dossier));

        $dossier->questionnaire->update(['donnees' => ['fiscalite.regime' => DocumentsVente::FAVEURS[0]] + $dossier->questionnaire->donnees]);
        $this->assertContains('facture_ecart', $cles($dossier));
        app(FacturationService::class)->genererFacture($dossier->fresh());
        $this->assertNotContains('facture_ecart', $cles($dossier));

        $facture = $dossier->factures()->first()->emettre('Testeur');
        $facture->paiements()->create(['montant' => 1000, 'date_paiement' => now(), 'enregistre_par_id' => $this->admin->id]);
        $this->assertNotContains('provision', $cles($dossier));

        $sarl = $this->dossier('SOC-SARL', [], EtapeDossier::Signature);
        $this->assertSame([], AlertesVente::pour($sarl));
    }

    public function test_le_pdf_suit_le_classeur_et_l_ecran_dit_quand_il_n_a_pas_pu(): void
    {
        $facture = $this->facture('VTE-MEU');
        $facture->choisirCompte(CompteBancaire::create(['banque' => 'BANQUE TEST', 'numero' => '000 000', 'actif' => true]));
        $facture->save();
        $convertisseur = \Mockery::mock(CompteurPagesActes::class)->makePartial();
        $convertisseur->shouldReceive('classeurEnPdf')->twice()->andReturn(null, '%PDF-essai');
        $this->app->instance(CompteurPagesActes::class, $convertisseur);

        $this->assertStringStartsWith('%PDF', $this->get("/factures/{$facture->id}/telecharger")->assertOk()->getContent());
        $this->assertTrue(FactureVenteService::dernierPdfEnEchec($facture));

        foreach ([1, 2] as $ignore) { // la seconde fois, sans nouvelle conversion
            $this->assertSame('%PDF-essai', $this->get("/factures/{$facture->id}/telecharger")->assertOk()->getContent());
        }
        $this->assertFalse(FactureVenteService::dernierPdfEnEchec($facture));

        $excel = $this->get("/factures/{$facture->id}/excel")->assertOk();
        $this->assertStringContainsString('.xlsx', $excel->headers->get('content-disposition'));
        $this->assertStringContainsString('000 000 BANQUE TEST', $this->lire($excel->getContent())[0]['A8']);
    }

    public function test_une_facture_presque_vide_se_genere_avec_des_pointilles(): void
    {
        $dossier = $this->dossier('VTE-IMM');
        $dossier->questionnaire->update(['donnees' => []]);
        $facture = app(FacturationService::class)->genererFacture($dossier->fresh());
        [$c] = $this->lire(app(FactureVenteService::class)->classeur($facture));
        $this->assertStringContainsString('par ………… au profit de', $c['A9']);
        $this->assertStringContainsString('GNF …………', $c['B15']);
        $this->assertSame('…………', $c['C20']); // pages pas encore comptées

        $facture->lignes()->delete();
        [$c] = $this->lire(app(FactureVenteService::class)->classeur($facture->recalculerTotal()->fresh()));
        $this->assertSame('0', $c['D17']);
        $this->assertStringNotContainsString('${', implode(' ', $c));
    }

    public function test_les_grilles_ne_se_doublent_pas_et_respectent_les_reglages(): void
    {
        $honoraires = Bareme::where('cle', 'honoraires')->first();
        $honoraires->update(['taux' => 3, 'libelle' => 'Honoraires réglés']);
        $avant = Bareme::count();
        $this->seed(BaremeSeeder::class);
        $this->seed(ReglesGestionHonorairesSeeder::class);
        $this->assertSame($avant, Bareme::count());
        $this->assertEquals(3, $honoraires->fresh()->taux);

        $this->patch("/parametres/baremes/{$honoraires->id}", ['taux_reduit' => 1.5, 'facultatif' => true])->assertSessionHasNoErrors();
        $this->assertEquals(1.5, $honoraires->fresh()->taux_reduit);

        // Les autres actes et les autres ventes gardent leurs barèmes.
        $this->assertSame(0, Bareme::whereNotNull('cle')->whereNotIn('type_acte_id', GrilleVente::typesActes()->keys())->count());
    }

    public function test_la_migration_revient_en_arriere_et_garde_les_factures(): void
    {
        $migration = require database_path('migrations/2026_12_31_100000_facturer_les_ventes_selon_la_note_de_l_etude.php');
        $etat = fn () => Bareme::orderBy('id')->get(['id', 'libelle', 'taux', 'ordre', 'actif'])->toArray();

        $migration->down();
        $this->assertFalse(Schema::hasColumn('baremes', 'cle'));
        // Une base d'avant le lot : anciens libellés, 2 % partout, une facture déjà faite.
        $type = TypeActe::where('code', 'VTE-IMM')->value('id');
        Bareme::where('type_acte_id', $type)->delete();
        foreach ([['Honoraires du notaire', 5, 1], ["Droits d'enregistrement", 2, 2], ['Frais de mutation Conservation Foncière', 2, 3]] as [$l, $t, $o]) {
            Bareme::create(['type_acte_id' => $type, 'organisme' => 'Impots', 'libelle' => $l, 'taux' => $t, 'base_calcul' => 'valeur_acte', 'ordre' => $o, 'actif' => true]);
        }
        $dossier = $this->dossier('VTE-IMM');
        $facture = $dossier->factures()->create(['statut' => 'proforma', 'note_date' => now(), 'objet' => 'x', 'total_chiffres' => 100, 'assiette_chiffres' => 5000]);
        $droits = Bareme::where('type_acte_id', $type)->where('libelle', "Droits d'enregistrement")->first();
        $ligne = $facture->lignes()->create(['bareme_id' => $droits->id, 'designation' => "Droits d'enregistrement (2% de 5.000 GNF)", 'quantite' => 1, 'montant' => 100]);
        $avant = $etat();

        $migration->up();
        $this->assertEquals([5, 2], [$droits->fresh()->taux, $droits->fresh()->taux_reduit]);
        $this->assertTrue(Bareme::where('cle', 'mutation')->sole()->facultatif);
        $this->assertSame(8, Bareme::where('type_acte_id', $type)->actif()->where('facultatif', false)->count());
        $ligne = $ligne->fresh();
        $this->assertSame(["Droits d'enregistrement (2% de 5.000 GNF)", 100.0, 'enregistrement', null], [$ligne->designation, $ligne->total(), $ligne->cle, $ligne->taux]);
        $this->assertEquals(100, $facture->fresh()->total_chiffres);
        [$c] = $this->lire(app(FactureVenteService::class)->classeur($facture->fresh()));
        $this->assertSame('100', $c['D16']);

        $migration->down();
        $this->assertEquals($avant, $etat());
        $migration->up();
        $this->assertSame(8, Bareme::where('type_acte_id', $type)->actif()->where('facultatif', false)->count());
    }
}

/** L'espace de noms des feuilles, écrit ici pour ne pas l'emprunter au code testé. */
final class FactureVenteServiceNs
{
    public const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
}
