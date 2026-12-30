<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Enums\TypeModificationStatutaire as Type;
use App\Models\Bareme;
use App\Models\DocumentFichier;
use App\Models\DocumentVersion;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\ModeleActe;
use App\Models\ModeleCourrier;
use App\Models\Questionnaire;
use App\Models\Revision;
use App\Models\Societe;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Services\ActesRequisService;
use App\Services\CompteurPagesActes;
use App\Services\FacturationService;
use App\Services\ReglesSocieteService;
use App\Support\VocabulaireSociete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\StockageIsole;
use Tests\TestCase;

/** SA, SAU, succursale : points restants après le test du 30 décembre 2026. Sociétés inventées. */
class SocieteCorrections30DecembreTest extends TestCase
{
    use RefreshDatabase, StockageIsole;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolerLeStockage();
        config(['actes.conversion_pdf.pages_a_la_generation' => false, 'actes.conversion_pdf.binaire' => '']);
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur, RoleUtilisateur::Reviseur]);
        $this->actingAs($this->admin = $this->admin->fresh());
    }

    // ── 1. Un acte déposé n'est jamais refait ───────────────────────────────

    /** Le test final de l'étude : déposer, confirmer, modifier un autre champ — pour la SA et la SAU. */
    public function test_les_statuts_deposes_restent_et_perdent_leur_confirmation(): void
    {
        foreach (['SA', 'SAU'] as $forme) {
            ModeleActe::query()->delete();
            $modif   = $this->modification($this->societeConstituee($forme), ['Augmentation de capital'], ['modif.augmentation_capital_apres' => 300000000]);
            app(ActesGeneratorService::class)->genererActesDepuisModeles($modif);
            $statuts = $modif->documents()->where('categorie', 'statuts_maj')->sole();

            $this->post(route('documents.corriger', $statuts), ['fichier' => $this->docx(['TEXTE DE L ETUDE'])])->assertSessionHasNoErrors();
            $this->post(route('documents.confirmer_articles', $statuts))->assertSessionHasNoErrors();
            $version = $statuts->fresh()->version_actuelle_id;
            $revision = Revision::create(['dossier_id' => $modif->id, 'reviseur_id' => $this->admin->id, 'statut' => 'en_cours']);
            $point = $revision->points()->create(['point_id' => (string) $statuts->id, 'etat' => 'ok']);

            // Rouvrir et enregistrer sans rien changer, ou ne changer qu'un téléphone : rien ne bouge.
            $this->enregistrer($modif, []);
            $this->enregistrer($modif, ['requerant.telephone' => '600000001']);
            $this->assertFalse($statuts->fresh()->aVerifier(), $forme);
            $this->assertNotNull($statuts->fresh()->articles_repris_at);

            $this->enregistrer($modif, ['modif.augmentation_capital_apres' => 400000000]);
            $statuts = $statuts->fresh();
            $this->assertSame($version, $statuts->version_actuelle_id, "{$forme} : le fichier déposé doit rester");
            $this->assertStringContainsString('TEXTE DE L ETUDE', $this->texte($statuts));
            $this->assertSame(['modif.augmentation_capital_apres'], $statuts->reponsesChangees());
            $this->assertNull($statuts->articles_repris_at);
            $this->assertSame('400.000.000 GNF', $statuts->articlesEnAttente()[0]['valeur']);
            $this->assertTrue($point->fresh()->perime);
            $this->assertContains('statuts_a_reprendre', array_column(app(ActesRequisService::class)->blocages($modif->fresh()), 'cle'));
            $this->get("/dossiers/{$modif->reference}")->assertInertia(fn ($page) => $page
                ->where('dossier.documents', fn ($d) => collect($d)->firstWhere('id', $statuts->id)['a_verifier'] === true));

            // Confirmer de nouveau suffit, et tient.
            $this->post(route('documents.confirmer_articles', $statuts))->assertSessionHasNoErrors();
            $this->enregistrer($modif, []);
            $this->assertFalse($statuts->fresh()->aVerifier());
            $this->assertSame([], $statuts->fresh()->articlesEnAttente());
        }
    }

    public function test_les_autres_actes_deposes_sont_signales_y_compris_pour_une_succursale(): void
    {
        $cas = [
            [$this->modification($this->societeConstituee(), ['Transfert du siège social'], $this->nouveauSiege()), ['pv_modification', 'declaration_rccm']],
            [$this->modification($this->succursale(), [Type::SuccSiege->label()], $this->nouveauSiege()), ['decision_societe_mere', 'depot_actes', 'declaration_rccm']],
        ];
        foreach ($cas as [$modif, $types]) {
            foreach ($types as $type) {
                $this->post("/dossiers/{$modif->reference}/documents", ['nom' => $type, 'categorie' => $type, 'fichier' => $this->docx([$type])])->assertSessionHasNoErrors();
            }
            $versions = $modif->documents()->pluck('version_actuelle_id', 'nom')->all();

            $this->enregistrer($modif, ['modif.siege_nouveau_quartier' => 'Kipé']);
            $this->assertStringContainsString('à vérifier', session('success'));
            foreach ($types as $type) {
                $acte = $modif->documents()->where('categorie', $type)->sole();
                $this->assertSame($versions[$type], $acte->version_actuelle_id);
                $this->assertContains('modif.siege_nouveau_quartier', $acte->reponsesChangees(), $type);
            }

            $this->post(route('documents.verifier', $acte))->assertSessionHasNoErrors();
            $this->assertFalse($acte->fresh()->aVerifier());

            // La réponse revient à sa valeur du dépôt : les autres ne sont plus en cause.
            $this->enregistrer($modif, ['modif.siege_nouveau_quartier' => 'Taouyah']);
            $this->assertFalse($modif->documents()->where('categorie', $types[0])->sole()->aVerifier());
        }
    }

    public function test_un_acte_depose_avant_cette_mise_a_jour_est_signale_aussi(): void
    {
        $modif = $this->modification($this->societeConstituee(), ['Transfert du siège social'], $this->nouveauSiege());
        $acte  = $modif->documents()->create(['nom' => 'PV', 'categorie' => 'pv_modification']);
        $acte->nouvelleVersion($this->docx(['PV']), 'documents/x', ['empreinte_donnees' => null]);
        $this->assertFalse($acte->fresh()->aVerifier());

        $this->enregistrer($modif, ['modif.siege_nouveau_quartier' => 'Kipé']);
        $this->assertTrue($acte->fresh()->aVerifier());
    }

    public function test_un_acte_produit_par_lapplication_suit_toujours_le_questionnaire(): void
    {
        $modif = $this->modification($this->societeConstituee(), ['Transfert du siège social'], $this->nouveauSiege());
        app(ActesGeneratorService::class)->genererActesDepuisModeles($modif);

        $this->enregistrer($modif, ['modif.siege_nouveau_quartier' => 'Kipé']);
        $statuts = $modif->documents()->where('categorie', 'statuts_maj')->sole();
        $this->assertStringContainsString('KIPÉ', mb_strtoupper($this->texte($statuts)));
        $this->assertFalse($statuts->aVerifier());
    }

    public function test_une_version_precedente_se_recupere_sans_rien_effacer(): void
    {
        $modif = $this->modification($this->societeConstituee(), ['Augmentation de capital'], ['modif.augmentation_capital_apres' => 300000000]);
        app(ActesGeneratorService::class)->genererActesDepuisModeles($modif);
        $statuts = $modif->documents()->where('categorie', 'statuts_maj')->sole();
        $this->post(route('documents.corriger', $statuts), ['fichier' => $this->docx(['TEXTE DE L ETUDE'])]);
        // Le défaut d'avant : l'application a repassé son texte par-dessus (v3).
        $v2 = $statuts->fresh()->versionActuelle;
        $v2->update(['empreinte_donnees' => null]);
        Storage::disk('public')->put('documents/x/v3.docx', file_get_contents($this->docx(['ANCIEN TEXTE'])->getPathname()));
        $statuts->fresh()->nouvelleVersion('documents/x/v3.docx', 'documents/x', ['source' => 'genere']);

        $this->post(route('documents.restaurer', $statuts), ['version_id' => $v2->id])->assertSessionHasNoErrors();
        $statuts = $statuts->fresh();
        $this->assertSame([4, DocumentVersion::SOURCE_RESTAUREE], [$statuts->versionActuelle->numero, $statuts->versionActuelle->source]);
        $this->assertStringContainsString('TEXTE DE L ETUDE', $this->texte($statuts));
        $this->assertSame(4, $statuts->versions()->count());
        $this->assertTrue($statuts->aVerifier(), 'On ignore avec quelles réponses cette version avait été déposée.');

        $this->enregistrer($modif, ['modif.augmentation_capital_apres' => 500000000]);
        $this->assertSame($statuts->version_actuelle_id, $statuts->fresh()->version_actuelle_id);

        // Rappeler le texte de l'application ne vaut pas correction : la confirmation reste refusée.
        $this->post(route('documents.restaurer', $statuts), ['version_id' => $statuts->versions()->where('numero', 1)->value('id')])->assertSessionHasNoErrors();
        $this->post(route('documents.confirmer_articles', $statuts))->assertSessionHasErrors('articles');

        // Un rôle sans droit est refusé par le serveur, comme la version d'un autre acte.
        $autre = $modif->documents()->create(['nom' => 'Autre', 'categorie' => 'annexe']);
        $autre->nouvelleVersion($this->docx(['x']), 'documents/x');
        $this->post(route('documents.restaurer', $statuts), ['version_id' => $autre->fresh()->version_actuelle_id])->assertSessionHasErrors('version_id');
        $clerc = User::factory()->create(['actif' => true]);
        $clerc->syncRoles([RoleUtilisateur::Clerc]);
        $this->actingAs($clerc->fresh())->post(route('documents.restaurer', $statuts), ['version_id' => $v2->id])->assertForbidden();
        $this->post(route('documents.verifier', $statuts))->assertForbidden();
    }

    // ── 2. Modèle sans fichier ──────────────────────────────────────────────

    public function test_un_modele_sans_fichier_ne_sactive_pas(): void
    {
        $type   = $this->dossier('SOC-SAU', [])->typeActe;
        $modele = ModeleActe::create(['nom' => 'Statuts SAU', 'type_document' => 'statuts', 'chemin_fichier' => 'modeles/absent.docx', 'est_actif' => false]);
        $modele->rattachements()->create(['type_acte_id' => $type->id]);
        $lettre = ModeleCourrier::create(['nom' => 'Lettre', 'type_document' => 'lettre', 'chemin_fichier' => 'modeles/courrier/absent.docx', 'version' => '1', 'est_actif' => false, 'applicable_tous' => true]);

        foreach (["/modeles/{$modele->id}", "/modeles-courriers/{$lettre->id}"] as $url) {
            $this->patch($url, ['est_actif' => true])->assertSessionHasErrors('est_actif');
        }
        $this->assertFalse($modele->fresh()->est_actif || $lettre->fresh()->est_actif);

        $this->post('/modeles', ['nom' => 'Autre', 'type_document' => 'statuts', 'version' => '1', 'chemin_fichier' => 'nulle-part.docx', 'type_acte_ids' => [$type->id]])->assertSessionHasNoErrors();
        $this->assertFalse(ModeleActe::firstWhere('nom', 'Autre')->est_actif);

        Storage::disk('local')->put('modeles/absent.docx', 'x');
        $this->patch("/modeles/{$modele->id}", ['est_actif' => true])->assertSessionHasNoErrors();
        $this->assertTrue($modele->fresh()->est_actif);

        // Fichier disparu ensuite : désactiver reste possible, et rien n'est produit.
        Storage::disk('local')->delete('modeles/absent.docx');
        $dossier = $this->dossier('SOC-SAU', ['soc.denomination' => 'KORA SAU']);
        app(ActesGeneratorService::class)->genererActesDepuisModeles($dossier);
        $this->assertSame(0, DocumentVersion::count());
        $this->patch("/modeles/{$modele->id}", ['est_actif' => false])->assertSessionHasNoErrors();
    }

    // ── 3. Une modification étrangère à la forme ────────────────────────────

    public function test_chaque_forme_refuse_les_modifications_qui_ne_sont_pas_les_siennes(): void
    {
        foreach ([['SA', Type::GerantStatutaire], ['SAU', Type::GerantNonStatutaire], ['SARL', Type::PresidentConseil], ['SAS', Type::SuccSiege], ['Succursale', Type::SiegeSocial]] as [$forme, $type]) {
            $societe = Societe::create(['denomination' => "ESSAI {$forme}", 'forme' => $forme]);
            $modif   = $this->modification($societe, ['Décision de gestion'], []);
            $modif->questionnaire->update(['donnees' => ['modif.types' => []] + $modif->questionnaire->donnees]);
            $envoi = ['donnees' => ['modif.types' => [$type->label()]] + $modif->questionnaire->donnees];
            $this->patchJson("/dossiers/{$modif->reference}/questionnaire", $envoi)->assertJsonValidationErrors('modif.types');
            $this->assertSame([], $modif->questionnaire->fresh()->donnees['modif.types'], $forme);

            // Un ancien dossier qui la porte déjà reste modifiable, mais on le dit et il n'avance pas.
            $ancien = $this->modification($societe, [$type->label()], []);
            $this->enregistrer($ancien, ['ag.date' => '02/12/2026']);
            $this->assertStringContainsString($type->label(), session('error'));
            $this->assertArrayHasKey('modif_forme', app(ReglesSocieteService::class)->anomalies($ancien->fresh()));
        }

        $bon = $this->modification(Societe::create(['denomination' => 'KORA SA', 'forme' => 'SA']), [Type::PresidentConseil->label()], []);
        $this->assertArrayNotHasKey('modif_forme', app(ReglesSocieteService::class)->anomalies($bon));
    }

    // ── 4. Libellé ──────────────────────────────────────────────────────────

    public function test_une_sau_attend_une_decision_de_lactionnaire_unique(): void
    {
        $modele = ModeleActe::create(['nom' => "Procès-verbal d'assemblée générale extraordinaire", 'type_document' => 'pv_modification', 'chemin_fichier' => 'x.docx', 'est_actif' => false]);
        foreach (['SAU' => "Décision de l'actionnaire unique", 'SA' => "Procès-verbal d'assemblée générale extraordinaire"] as $forme => $attendu) {
            $modif = $this->modification(Societe::create(['denomination' => "ESSAI {$forme}", 'forme' => $forme]), ['Transfert du siège social'], $this->nouveauSiege());
            $modele->rattachements()->firstOrCreate(['type_acte_id' => $modif->type_acte_id]);
            $pv = collect(app(ActesRequisService::class)->absents($modif))->firstWhere('type_document', 'pv_modification');
            $this->assertSame($attendu, VocabulaireSociete::nomActe($modele->nom, $forme));
            $this->assertStringNotContainsString($forme === 'SAU' ? 'assemblée' : 'actionnaire unique', $pv['libelle']);
        }
        // Même motif côté écran.
        $this->assertStringContainsString(trim(VocabulaireSociete::PV_ASSEMBLEE, '/u'), file_get_contents(resource_path('js/lib/vocabulaireSociete.js')));
    }

    // ── 5. Proforma ─────────────────────────────────────────────────────────

    public function test_les_pages_suivent_les_actes_deposes(): void
    {
        config(['actes.conversion_pdf.binaire' => 'fictif']);
        foreach (['SOC-SUC', 'SOC-SAU'] as $code) {
            $dossier = $this->dossier($code, []);
            // Les migrations posent déjà une grille : seules ces deux lignes comptent ici.
            Bareme::where('type_acte_id', $dossier->type_acte_id)->delete();
            foreach (['Timbres fiscaux' => 2000, 'Rôles' => 5000] as $libelle => $prix) {
                $this->bareme($code, $libelle, $prix, ['par_page' => true, 'quantite_defaut' => 0]);
            }
            $note = app(FacturationService::class)->genererFacture($dossier);

            // Un PDF se compte sans convertisseur : l'acte de dépôt établi par l'étude suffit.
            $dossier->documents()->create(['nom' => 'Acte de dépôt', 'categorie' => 'depot_actes'])->nouvelleVersion($this->pdf(2), 'documents/x');
            $this->post(route('documents.corriger', $dossier->documents()->sole()), ['fichier' => $this->pdf(3)])->assertSessionHasNoErrors();
            $this->assertSame([3, 3], $note->lignes()->pluck('quantite')->map(fn ($q) => (int) $q)->all(), $code);
            $this->assertEquals(21000, $note->fresh()->total_chiffres);

            // Le clerc corrige le nombre : il tient tant que les actes gardent leurs pages.
            $note->fresh()->definirPages(9);
            $this->assertNull(app(CompteurPagesActes::class)->suivreLActe($dossier->documents()->sole()));
            $this->assertSame(9, (int) $note->fresh()->nb_pages);
        }
    }

    public function test_la_proforma_suit_le_type_de_modification(): void
    {
        $modif = $this->modification($this->societeConstituee(), ['Transfert du siège social'], $this->nouveauSiege());
        $fixe  = $this->bareme('SOC-MOD', 'Honoraires', 500000);
        $siege = $this->bareme('SOC-MOD', 'Publication du siège', 80000, ['condition_modification' => 'siege_social']);
        $dnsv  = $this->bareme('SOC-MOD', 'Enregistrement de la DNSV', 100000, ['condition_modification' => 'capital_augmentation']);
        $note  = app(FacturationService::class)->genererFacture($modif);
        // Montant négocié, ligne ajoutée à la main : aucun changement du questionnaire ne les reprend.
        $note->lignes()->where('bareme_id', $fixe->id)->update(['montant' => 450000]);
        $note->lignes()->create(['designation' => 'Course', 'montant' => 10000, 'quantite' => 1]);

        $this->enregistrer($modif, ['modif.types' => ['Augmentation de capital'], 'modif.augmentation_capital_apres' => 300000000]);
        $note = $note->fresh();
        $this->assertSame(['Honoraires', 'Course', 'Enregistrement de la DNSV'], $note->lignes()->orderBy('ordre')->pluck('designation')->all());
        $this->assertEquals(560000, $note->total_chiffres);

        // Émise, elle ne bouge plus, et l'écran le dit.
        $note->update(['statut' => 'emise', 'note_numero' => '001/T/26']);
        $this->enregistrer($modif, ['modif.types' => ['Transfert du siège social']]);
        $this->assertStringContainsString("n'a pas suivi", session('success'));
        $this->assertEquals(560000, $note->fresh()->total_chiffres);
        $this->assertSame(1, Facture::count());
    }

    // ── Outils ──────────────────────────────────────────────────────────────

    private function enregistrer(Dossier $dossier, array $changements): void
    {
        $this->patch("/dossiers/{$dossier->reference}/questionnaire", ['donnees' => $changements + $dossier->questionnaire()->first()->donnees])
            ->assertSessionHasNoErrors();
    }

    private function bareme(string $code, string $libelle, int $montant, array $plus = []): Bareme
    {
        return Bareme::create($plus + [
            'type_acte_id' => TypeActe::firstWhere('code', $code)->id, 'organisme' => 'Impots', 'libelle' => $libelle, 'montant_fixe' => $montant,
            'base_calcul' => 'montant_fixe', 'actif' => true, 'quantite_defaut' => 1, 'ordre' => Bareme::count() + 1,
        ]);
    }

    private function pdf(int $pages): UploadedFile
    {
        $html = implode('<div style="page-break-after: always"></div>', array_fill(0, $pages, '<p>Page</p>'));

        return UploadedFile::fake()->createWithContent('acte.pdf', \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->output());
    }

    private function nouveauSiege(): array
    {
        return ['modif.siege_nouveau_quartier' => 'Taouyah', 'modif.siege_nouveau_commune' => 'Ratoma', 'modif.siege_nouveau_ville' => 'Conakry'];
    }

    private function dossier(string $code, array $donnees, ?Societe $societe = null, EtapeDossier $etape = EtapeDossier::Edition): Dossier
    {
        $type = TypeActe::firstOrCreate(['code' => $code], ['label' => $code, 'categorie' => 'societe', 'prefixe_reference' => 'SOC']);
        $dossier = Dossier::create([
            'reference' => 'SOC-2099-' . fake()->unique()->numerify('####'), 'type_acte_id' => $type->id, 'societe_id' => $societe?->id,
            'etape' => $etape, 'redacteur_id' => User::factory()->create()->id, 'objet' => 'Dossier fictif de contrôle',
        ]);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $donnees]);

        return $dossier->fresh();
    }

    private function modification(Societe $societe, array $types, array $donnees): Dossier
    {
        return $this->dossier('SOC-MOD', ['modif.types' => $types, 'soc.forme' => $societe->forme, 'soc.denomination' => $societe->denomination, 'ag.date' => '01/12/2026'] + $donnees, $societe);
    }

    private function succursale(): Societe
    {
        $ouverture = $this->dossier('SOC-SUC', ['mere.denomination' => 'KORA NEGOCE'], etape: EtapeDossier::Cloture);

        return Societe::create(['denomination' => 'KORA GUINEE', 'forme' => Societe::FORME_SUCCURSALE, 'dossier_id' => $ouverture->id, 'rccm_numero' => 'GN.TEST.1']);
    }

    /** Une société dont les statuts ont été produits par l'application, depuis un modèle à balises. */
    private function societeConstituee(string $forme = 'SA'): Societe
    {
        $constitution = $this->dossier('SOC-' . $forme, [
            'soc.denomination' => 'BAOBAB NEGOCE', 'soc.siege_quartier' => 'Almamya', 'soc.siege_commune' => 'Kaloum',
            'soc.siege_ville' => 'Conakry', 'soc.objet_social' => 'Le commerce général', 'soc.capital_chiffres' => 100000000,
        ], etape: EtapeDossier::Cloture);
        Storage::disk('local')->put('modeles/statuts-essai.docx', file_get_contents($this->docx([
            'ARTICLE 2 - OBJET SOCIAL', '${soc.objet_social}',
            'ARTICLE 3 - DENOMINATION SOCIALE', 'La société a pour dénomination ${soc.denomination}.',
            'ARTICLE 4 - SIEGE SOCIAL', 'Le siège social est fixé ${soc.siege_fixe}.',
            'ARTICLE 6 - APPORTS', 'Il est apporté ${soc.capital_formate} francs.',
            'ARTICLE 7 - CAPITAL SOCIAL', 'Le capital est de ${soc.capital_formate} francs.',
        ])->getPathname()));
        ModeleActe::create(['nom' => 'Statuts', 'type_document' => 'statuts', 'chemin_fichier' => 'modeles/statuts-essai.docx', 'est_actif' => true])
            ->typesActes()->sync([$constitution->type_acte_id]);
        app(ActesGeneratorService::class)->genererActesDepuisModeles($constitution);

        return Societe::create([
            'denomination' => 'BAOBAB NEGOCE', 'forme' => $forme, 'dossier_id' => $constitution->id, 'capital_chiffres' => 100000000,
            'siege_quartier' => 'Almamya', 'siege_commune' => 'Kaloum', 'siege_ville' => 'Conakry',
        ]);
    }

    private function docx(array $paragraphes): UploadedFile
    {
        $chemin = tempnam(sys_get_temp_dir(), 'essai') . '.docx';
        $word   = new \PhpOffice\PhpWord\PhpWord();
        $section = $word->addSection();
        foreach ($paragraphes as $p) {
            $section->addText($p);
        }
        \PhpOffice\PhpWord\IOFactory::createWriter($word, 'Word2007')->save($chemin);

        return new UploadedFile($chemin, 'acte.docx', null, null, true);
    }

    private function texte(DocumentFichier $document): string
    {
        $chemin = Storage::disk('public')->path($document->versionActuelle->chemin_fichier);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($chemin));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return html_entity_decode(strip_tags($xml));
    }
}
