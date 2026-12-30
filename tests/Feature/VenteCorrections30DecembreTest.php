<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Enums\StatutRevision;
use App\Models\Client;
use App\Models\Courrier;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\JournalActivite;
use App\Models\ModeleActe;
use App\Models\ModeleCourrier;
use App\Models\Revision;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Services\DossierStepService;
use App\Services\NumerotationActes;
use App\Support\CheminModele;
use App\Models\Bareme;
use App\Support\AlertesVente;
use App\Support\DocumentsVente;
use App\Support\SuiviPrixVente;
use Database\Seeders\ModelesVenteSeeder;
use Database\Seeders\TypeActeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\Concerns\StockageIsole;
use Tests\TestCase;

/** Corrections du test complet d'une vente (2026-12-30). Personnes, biens et montants inventés. */
class VenteCorrections30DecembreTest extends TestCase
{
    use RefreshDatabase, StockageIsole;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 10:00');
        config(['actes.conversion_pdf.pages_a_la_generation' => false, 'actes.conversion_pdf.binaire' => '']);
        $this->isolerLeStockage();

        $this->admin = $this->personne('Zz ADMINISTRATRICE', [RoleUtilisateur::Administrateur, RoleUtilisateur::Notaire, RoleUtilisateur::Reviseur], 'ZZ');
        $this->seed(TypeActeSeeder::class);
        ModeleActe::query()->delete();
        ModeleCourrier::query()->delete();
        ModelesVenteSeeder::installer();
        $this->actingAs($this->admin);
    }

    private function personne(string $nom, array $roles, ?string $initiales = null): User
    {
        $user = User::factory()->create(['actif' => true, 'name' => $nom]);
        $user->syncRoles($roles);
        $user->forceFill(['initiales' => $initiales])->save();

        return $user;
    }

    private function dossier(EtapeDossier $etape, array $donnees = [], array $attributs = [], string $code = 'VTE-IMM'): Dossier
    {
        $dossier = Dossier::create($attributs + [
            'reference' => 'TST-V30-' . fake()->unique()->numerify('######'),
            'type_acte_id' => TypeActe::where('code', $code)->value('id'), 'etape' => $etape,
            'redacteur_id' => $this->admin->id, 'notaire_id' => $this->admin->id, 'reviseur_id' => $this->admin->id,
            'objet' => 'Vente fictive de test',
        ]);
        $dossier->questionnaire()->create(['donnees' => $donnees + ['bien.prix_vente_chiffres' => '1000000', 'pp.telephone' => '600000042']]);

        return $dossier->fresh();
    }

    private function fichierWord(string $chemin, string $texte): void
    {
        $word = new PhpWord;
        $word->addSection()->addText($texte);
        Storage::disk('local')->makeDirectory(dirname($chemin));
        IOFactory::createWriter($word, 'Word2007')->save(Storage::disk('local')->path($chemin));
    }

    private function retirerFichier(ModeleActe $modele): void
    {
        Storage::disk('local')->delete(CheminModele::relatif($modele->chemin_fichier));
    }

    private function lettre(string $nom): ModeleCourrier
    {
        return ModeleCourrier::create(['nom' => $nom, 'type_document' => 'lettre', 'chemin_fichier' => "courrier/{$nom}.docx", 'version' => 1, 'est_actif' => true, 'applicable_tous' => true]);
    }

    private static function texte(string $chemin): string
    {
        $zip = new \ZipArchive;
        self::assertTrue($zip->open($chemin), $chemin);
        $texte = strip_tags(str_replace('</w:p>', "\n", $zip->getFromName('word/document.xml')));
        $zip->close();

        return str_replace(["\u{A0}", "\u{202F}"], ' ', html_entity_decode($texte, ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }

    // ── 1. Modèle absent

    public function test_une_lettre_sans_modele_ne_cree_aucun_courrier(): void
    {
        $sans = $this->lettre('Lettre sans modele');
        $avec = $this->lettre('Lettre fournie');
        $this->fichierWord('modeles/courrier/Lettre fournie.docx', 'Madame, Monsieur');
        $dossier = $this->dossier(EtapeDossier::Formalites);

        app(DossierStepService::class)->avancer($dossier, $this->admin);
        $this->assertSame(['Lettre fournie'], Courrier::where('dossier_id', $dossier->id)->pluck('objet')->all());

        // À la main non plus, et l'écran le sait avant le clic.
        $this->post("/dossiers/{$dossier->reference}/courriers/generer", ['modele_courrier_id' => $sans->id])->assertSessionHas('error');
        $this->assertStringContainsString('Modèle à téléverser', session('error'));
        $this->assertSame(1, Courrier::count());
        $this->assertSame(1, collect(File::files(storage_path("app/public/documents/{$dossier->reference}")))->filter(fn ($f) => str_contains($f->getFilename(), 'lettre'))->count());
        $this->get("/dossiers/{$dossier->reference}")->assertInertia(fn ($page) => $page
            ->where('dossier.courrierModelesApplicables', fn ($m) => collect($m)->pluck('modele_absent', 'id')->all() == [$sans->id => true, $avec->id => false]));

        $this->fichierWord('modeles/courrier/Lettre sans modele.docx', 'Madame, Monsieur');
        $this->post("/dossiers/{$dossier->reference}/courriers/generer", ['modele_courrier_id' => $sans->id])->assertSessionHas('success');
        $this->assertSame(2, Courrier::count());
    }

    public function test_un_acte_sans_modele_attend_puis_se_produit(): void
    {
        $contrats = ModeleActe::where('type_document', 'acte_principal')->where('est_actif', true)->get()->each($this->retirerFichier(...));
        $dossier = $this->dossier(EtapeDossier::Edition);

        $this->post("/dossiers/{$dossier->reference}/generer-documents")->assertSessionHas('error');
        $this->assertStringContainsString('Modèle à téléverser', session('error'));
        $acte = $dossier->documents()->where('categorie', 'acte_principal')->sole();
        $this->assertNull($acte->version_actuelle_id);
        foreach (File::files(storage_path("app/public/documents/{$dossier->reference}")) as $fichier) {
            $this->assertStringNotContainsString('pp.telephone', self::texte($fichier->getPathname()));
        }
        $this->get("/dossiers/{$dossier->reference}")->assertInertia(fn ($page) => $page
            ->where('dossier.documentsVente.documents', fn ($d) => collect($d)->firstWhere('type', 'acte_principal')['etat'] === 'modele_absent')
            ->where('dossier.actesManquants', fn ($a) => collect($a)->where('type_document', 'acte_principal')->isEmpty()));

        // Le modèle chargé, le même document reçoit son fichier : pas de doublon.
        $contrats->each(fn (ModeleActe $m) => $this->fichierWord(CheminModele::relatif($m->chemin_fichier), 'Contrat fictif'));
        $this->post("/dossiers/{$dossier->reference}/generer-documents")->assertSessionHasNoErrors();
        $this->assertSame([$acte->id], $dossier->documents()->where('categorie', 'acte_principal')->pluck('id')->all());
        $version = $acte->fresh()->version_actuelle_id;
        $this->assertNotNull($version);
        $this->assertSame([], $dossier->fresh()->actesVierges());

        // Modèle perdu ensuite : la version en place n'est pas remplacée.
        $contrats->each($this->retirerFichier(...));
        $this->assertFalse(app(ActesGeneratorService::class)->regenererDocument($acte->fresh()));
        $this->assertSame($version, $acte->fresh()->version_actuelle_id);
    }

    public function test_une_quittance_sans_modele_ne_cree_rien(): void
    {
        $dossier = $this->dossier(EtapeDossier::Edition, ['pp.type_personne' => 'Personne physique', 'acq.type_personne' => 'Personne physique']);
        $modele = ModeleActe::findOrFail(DocumentsVente::quittances($dossier)[0]['id']);
        $this->retirerFichier($modele);

        $this->post("/dossiers/{$dossier->reference}/quittances", ['modele_acte_id' => $modele->id])->assertSessionHas('error');
        $this->assertSame(0, $dossier->documents()->count());
    }

    // ── 2. Certificateur

    public function test_la_certification_suit_le_certificateur_puis_nomme_celui_qui_a_certifie(): void
    {
        $premier = $this->personne('Zz PREMIER', [RoleUtilisateur::Reviseur]);
        $second  = $this->personne('Zz SECONDE', [RoleUtilisateur::Reviseur]);
        $dossier = $this->dossier(EtapeDossier::Edition, attributs: ['reviseur_id' => $premier->id]);
        app(ActesGeneratorService::class)->produireActes($dossier);
        $dossier->update(['etape' => EtapeDossier::Revision]);
        $revision = Revision::create(['dossier_id' => $dossier->id, 'reviseur_id' => $premier->id, 'statut' => StatutRevision::EnCours]);

        $this->patch("/dossiers/{$dossier->reference}", ['reviseur_id' => $second->id])->assertSessionHasNoErrors();
        $this->assertSame($second->id, $revision->fresh()->reviseur_id);

        // Droit retiré au premier : le serveur refuse, quel que soit l'écran.
        $points = $revision->fresh()->documentsACertifier()->mapWithKeys(fn ($d) => [$d->id => ['etat' => 'ok']])->all();
        $this->actingAs($premier)->put("/dossiers/{$dossier->reference}/revision", ['points' => $points])->assertForbidden();
        $this->actingAs($premier)->post("/dossiers/{$dossier->reference}/revision/valider")->assertForbidden();

        $this->actingAs($second)->put("/dossiers/{$dossier->reference}/revision", ['points' => $points])->assertSessionHasNoErrors();
        $this->actingAs($second)->post("/dossiers/{$dossier->reference}/revision/valider")->assertSessionHasNoErrors();
        $this->assertSame([$second->id, '30/12/2026'], [$revision->fresh()->reviseur_id, $revision->fresh()->valide_at->format('d/m/Y')]);

        // Changer le certificateur ensuite ne réécrit pas qui a certifié.
        $this->actingAs($this->admin)->patch("/dossiers/{$dossier->reference}", ['reviseur_id' => $premier->id])->assertSessionHasNoErrors();
        $this->get("/dossiers/{$dossier->reference}")->assertInertia(fn ($page) => $page
            ->where('dossier.revision.reviseur.name', 'Zz SECONDE')->where('dossier.revision.valide_at', '30/12/2026 à 10:00'));
        $journal = JournalActivite::where('dossier_id', $dossier->id)->pluck('action');
        $this->assertContains('Actes certifiés par Zz SECONDE', $journal);
        $this->assertContains('Certificateur changé : Zz PREMIER → Zz SECONDE', $journal);
    }

    // ── 3. Dossier de test

    public function test_un_dossier_de_test_ne_prend_aucun_numero_reel(): void
    {
        $client = Client::create(['type' => 'physique', 'nom_famille' => 'ZZDEMANDEUR', 'prenoms' => 'Fictif']);
        foreach ([true, false] as $test) {
            $this->post('/dossiers', ['type_acte_id' => TypeActe::where('code', 'VTE-IMM')->value('id'), 'objet' => 'Vente fictive de test', 'notaire_id' => $this->admin->id,
                'reviseur_id' => $this->admin->id, 'client_principal_id' => $client->id, 'est_test' => $test])->assertSessionHasNoErrors();
        }
        [$essai, $reel] = Dossier::orderBy('id')->get()->all();
        $this->assertSame(['TEST-VTE-2026-0001', 'VTE-2026-0001'], [$essai->reference, $reel->reference]);

        foreach ([$essai, $reel] as $dossier) {
            app(ActesGeneratorService::class)->produireActes($dossier->fresh());
            app(NumerotationActes::class)->attribuer($dossier, $this->admin);
        }
        $numeros = fn (Dossier $d) => $d->documents()->whereNotNull('numero_etude')->orderBy('id')->pluck('numero_etude')->all();
        $this->assertSame('TEST/2026/0001', $numeros($essai)[0]);
        $this->assertSame('ZZ/2026/0001', $numeros($reel)[0]);
        $this->assertSame(count($numeros($reel)), (int) DB::table('compteurs_actes')->sum('dernier'));

        $this->assertSame(['TEST-COU-2026-0001', 'COU-2026-0001'], [Courrier::prochaineReference($essai), Courrier::prochaineReference($reel)]);
        $avant = Facture::genererNumero();
        $essai->factures()->first()->update(['note_numero' => Facture::genererNumero(test: true)]);
        $this->assertSame([$avant, 'TEST-002/MAB/26'], [Facture::genererNumero(), Facture::genererNumero(test: true)]);

        // Numéroté « TEST », il ne redevient pas réel ; un dossier existant peut être marqué.
        $this->patch("/dossiers/{$essai->reference}", ['est_test' => false])->assertSessionHasErrors('est_test');
        $this->patch("/dossiers/{$reel->reference}", ['est_test' => true])->assertSessionHasNoErrors();
        $this->assertSame('ZZ/2026/0001', $numeros($reel)[0]);
    }

    // ── 4 et 5. Quittances

    /** Le texte de la quittance d'un versement, dans le modèle dont le nom contient `$modele`. */
    private function quittance(Dossier $dossier, array $versement, string $modele = 'acompte'): array
    {
        $v = $dossier->versementsPrix()->create($versement + ['nature' => 'Acompte', 'montant' => 400000, 'date_versement' => '2026-12-30']);
        $id = collect(DocumentsVente::quittances($dossier->fresh()))->first(fn ($q) => mb_stripos($q['nom'], $modele) !== false)['id'];
        $this->post("/dossiers/{$dossier->reference}/quittances", ['modele_acte_id' => $id, 'versement_id' => $v->id])->assertSessionHasNoErrors();
        $version = $v->fresh()->quittance->versionActuelle;

        return [self::texte(storage_path('app/public/' . $version->chemin_fichier)), $version->champs_vides ?? []];
    }

    private const VENDEUR = ['pp.type_personne' => 'Personne physique', 'pp.civilite' => 'Mme', 'pp.prenom_nom' => 'Zz VENDEUSE', 'pp.situation_matrimoniale' => 'Célibataire',
        'acq.type_personne' => 'Personne physique', 'acq.civilite' => 'M.', 'acq.prenom_nom' => 'Zz ACHETEUR'];

    private const MANDATAIRE = ['pp.est_represente' => true, 'pp.repr_civilite' => 'M.', 'pp.repr_prenom_nom' => 'Zz MANDATAIRE'];

    public function test_la_quittance_dit_que_le_vendeur_est_represente(): void
    {
        foreach (['VTE-IMM' => 'acompte', 'VTE-SAN' => 'quittance'] as $code => $modele) {
            [$represente] = $this->quittance($this->dossier(EtapeDossier::Edition, self::VENDEUR + self::MANDATAIRE, [], $code), ['moyen' => 'cheque', 'cheque_numero' => 'CHQ-7'], $modele);
            $this->assertMatchesRegularExpression('/sous sa seule responsabilité\. A ce, représentée par [^\n]*Zz MANDATAIRE[^\n]*\.\n/u', $represente, $code);

            [$present] = $this->quittance($this->dossier(EtapeDossier::Edition, self::VENDEUR, [], $code), ['moyen' => 'cheque', 'cheque_numero' => 'CHQ-7'], $modele);
            $this->assertMatchesRegularExpression('/sous sa seule responsabilité\.\n/u', $present, $code);
        }

        // Le premier vendeur est là, le second est représenté : chacun sa mention.
        $deux = self::VENDEUR + ['co_vendeurs' => [['type_personne' => 'Personne physique', 'civilite' => 'M.', 'prenom_nom' => 'Zz SECOND', 'situation_matrimoniale' => 'Célibataire',
            'est_represente' => true, 'repr_civilite' => 'Mme', 'repr_prenom_nom' => 'Zz MANDATEE']]];
        [$texte] = $this->quittance($this->dossier(EtapeDossier::Edition, $deux), ['moyen' => 'cheque', 'cheque_numero' => 'CHQ-7']);
        $this->assertSame(1, substr_count($texte, 'A ce, représenté'));
        $this->assertMatchesRegularExpression('/Zz SECOND.*A ce, représenté par [^\n]*Zz MANDATEE/su', $texte);
    }

    public function test_la_quittance_suit_le_moyen_de_paiement(): void
    {
        $dossier = $this->dossier(EtapeDossier::Edition, self::VENDEUR);
        [$cheque] = $this->quittance($dossier, ['montant' => 100000, 'moyen' => 'cheque', 'cheque_numero' => 'CHQ-7']);
        $this->assertStringContainsString('par chèque numéro CHQ-7 à l’ordre de Madame Zz VENDEUSE tiré du compte bancaire', $cheque);

        // Sans texte de l'étude : ni chèque, ni phrase inventée.
        foreach (['virement', null] as $moyen) {
            [$texte, $vides] = $this->quittance($dossier, ['montant' => 100000, 'moyen' => $moyen]);
            $this->assertStringNotContainsStringIgnoringCase('chèque', $texte);
            $this->assertStringNotContainsString('BSIC', $texte);
            $this->assertMatchesRegularExpression('/Francs Guinéens …+\.?\n/u', $texte);
            $this->assertContains('versement.mode_paiement', $vides);
        }
        $avertis = fn () => collect(SuiviPrixVente::pourEcran($dossier->fresh())['versements'])->pluck('avertissement', 'moyen');
        $this->assertStringContainsString('Texte à fournir par l\'étude', $avertis()['virement']);
        $this->assertNull($avertis()['cheque']);

        // L'étude donne son texte dans les réglages.
        $delais = ['vente_enregistrement_jours' => 30, 'vente_alerte_avant_jours' => 7];
        $this->post('/parametres/ventes', $delais + ['vente_quittance_virement' => 'par texte ${piege}'])->assertSessionHasErrors('vente_quittance_virement');
        $this->post('/parametres/ventes', $delais + ['vente_quittance_virement' => 'par texte fictif sur [banque] pour [bénéficiaire].', 'vente_quittance_cheque' => null])->assertSessionHasNoErrors();
        $this->assertNull($avertis()['virement']);
        [$texte, $vides] = $this->quittance($dossier, ['montant' => 100000, 'moyen' => 'virement', 'banque' => 'ZZ BANQUE', 'beneficiaire' => 'Zz VENDEUSE']);
        $this->assertMatchesRegularExpression('/Francs Guinéens par texte fictif sur ZZ BANQUE pour Zz VENDEUSE\.?\n/u', $texte);
        $this->assertNotContains('versement.mode_paiement', $vides);

        // La quittance sans titre foncier ne disait pas le moyen : elle le dit quand le texte existe.
        [$sans] = $this->quittance($this->dossier(EtapeDossier::Edition, self::VENDEUR, [], 'VTE-SAN'), ['moyen' => 'virement', 'banque' => 'ZZ BANQUE', 'beneficiaire' => 'Zz VENDEUSE'], 'quittance');
        $this->assertStringContainsString('DE FRANCS GUINEENS par texte fictif sur ZZ BANQUE pour Zz VENDEUSE, de :', $sans);

        // Réservé à qui règle l'application.
        $this->actingAs($this->personne('Zz REDACTRICE', [RoleUtilisateur::Clerc]))->post('/parametres/ventes', $delais)->assertForbidden();
    }

    // ── 7. Date de l'acte

    public function test_une_date_d_acte_differente_de_la_signature_est_signalee(): void
    {
        $alertes = fn (string $date) => collect(AlertesVente::pour($this->dossier(EtapeDossier::Signature, ['vente.date_acte' => $date],
            ['date_signature_client' => '2026-12-30', 'date_signature_notaire' => '2026-12-30'])))->firstWhere('cle', 'date_acte');

        $this->assertStringContainsString('prévue le 29/12/2026, mais dernière signature le 30/12/2026', $alertes('29/12/2026')['texte']);
        $this->assertNull($alertes('30/12/2026'));
        $this->assertNull($alertes(''));
    }

    // ── 8. Titre foncier : l'original au dépôt, le titre mis à jour au retour

    public function test_l_original_se_demande_au_depot_et_le_titre_mis_a_jour_au_retour(): void
    {
        $bareme = Bareme::create(['type_acte_id' => TypeActe::where('code', 'VTE-IMM')->value('id'), 'organisme' => 'Conservation', 'libelle' => 'Démarche fictive', 'base_calcul' => 'montant_fixe',
            'montant_fixe' => 1000, 'actif' => true, 'genere_formalite' => true, 'retour_attendu' => 'Titre foncier mis à jour',
            'pieces_au_depot' => ['Titre foncier original'], 'pieces_requises' => ['Titre foncier mis à jour']]);
        $dossier = $this->dossier(EtapeDossier::Formalites);
        app(\App\Services\FormaliteGenerationService::class)->genererFormalites($dossier);
        $formalite = $dossier->formalites()->where('bareme_id', $bareme->id)->sole();
        $this->assertSame(['Titre foncier original' => true, 'Titre foncier mis à jour' => false], $formalite->pieces->pluck('au_depot', 'nom')->all());

        $this->post("/formalites/{$formalite->id}/deposer", ['date_depot' => '2026-12-30'])->assertSessionHasNoErrors();
        $retour = fn () => $this->post("/formalites/{$formalite->id}/retour", ['resultat' => 'recu', 'date_retour' => '2026-12-30']);
        $retour()->assertSessionHasErrors('pieces');
        $formalite->pieces()->where('nom', 'Titre foncier mis à jour')->update(['est_fourni' => true]);
        $retour()->assertSessionHasNoErrors();
        $this->assertSame('retour_recu', $formalite->fresh()->statut->value);
    }

    public function test_la_migration_des_pieces_se_defait_sans_rien_perdre(): void
    {
        $migration = require database_path('migrations/2027_01_06_110000_demander_l_original_au_depot_et_le_titre_mis_a_jour_au_retour.php');
        $migration->down();
        $pieces = json_encode(['Titre foncier original', 'Certificat de situation juridique']);
        $id = DB::table('baremes')->insertGetId(['type_acte_id' => TypeActe::where('code', 'VTE-IMM')->value('id'), 'organisme' => 'Conservation', 'libelle' => 'Démarche fictive',
            'base_calcul' => 'montant_fixe', 'actif' => true, 'retour_attendu' => 'Titre foncier mis à jour', 'pieces_requises' => $pieces]);
        $dossier = $this->dossier(EtapeDossier::Formalites);
        $creer = function (string $statut) use ($dossier, $id): int {
            $f = DB::table('formalites')->insertGetId(['dossier_id' => $dossier->id, 'organisme' => 'conservation', 'libelle' => "Démarche {$statut}", 'statut' => $statut,
                'retour_attendu' => 'Titre foncier mis à jour', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('document_fichiers')->insert(['documentable_type' => \App\Models\Formalite::class, 'documentable_id' => $f, 'nom' => 'Titre foncier original', 'categorie' => 'piece_justificative', 'est_requis' => true]);

            return $f;
        };
        [$ouverte, $revenue] = [$creer('depose'), $creer('retour_recu')];
        $noms = fn (int $f) => DB::table('document_fichiers')->where('documentable_id', $f)->where('documentable_type', \App\Models\Formalite::class)->orderBy('id')->pluck('nom')->all();

        $migration->up();
        $this->assertSame(['Titre foncier original'], json_decode(DB::table('baremes')->find($id)->pieces_au_depot, true));
        $this->assertSame(['Titre foncier mis à jour', 'Certificat de situation juridique'], json_decode(DB::table('baremes')->find($id)->pieces_requises, true));
        $this->assertSame(['Titre foncier original', 'Titre foncier mis à jour'], $noms($ouverte));
        $this->assertSame(['Titre foncier original'], $noms($revenue), 'une démarche terminée ne bouge pas');

        $migration->down();
        $this->assertEqualsCanonicalizing(json_decode($pieces, true), json_decode(DB::table('baremes')->find($id)->pieces_requises, true));
        $this->assertSame(['Titre foncier original'], $noms($ouverte));
        $migration->up();
    }

    // ── 10. Versement trop élevé

    public function test_un_versement_au_dela_du_reste_est_refuse_avec_sa_raison(): void
    {
        $dossier = $this->dossier(EtapeDossier::Formalites);
        $verser = fn () => $this->post("/dossiers/{$dossier->reference}/versements-prix", ['nature' => 'Solde', 'montant' => 1000001, 'date_versement' => '2026-12-30']);
        $verser()->assertSessionHasErrors('montant');
        $this->assertStringContainsString('dépasse ce qui reste à verser', session('errors')->first('montant'));
        $this->assertStringContainsString("{Object.values(erreurs).filter(Boolean).map(", file_get_contents(resource_path('js/Components/Dossiers/SuiviVente.jsx')));

        // Le droit se vérifie sur le serveur, écran ou pas.
        $this->actingAs($this->personne('Zz SANS DROIT', [RoleUtilisateur::Reviseur]));
        $verser()->assertForbidden();
        $this->patch("/dossiers/{$dossier->reference}/depot-foncier", ['bordereau_numero' => 'B-1'])->assertForbidden();
        $this->assertSame(0, $dossier->versementsPrix()->count());
    }
}
