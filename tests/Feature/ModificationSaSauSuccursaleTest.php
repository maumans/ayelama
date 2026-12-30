<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Enums\TypeAssemblee;
use App\Enums\TypeModificationStatutaire as Type;
use App\Models\DocumentFichier;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Models\Questionnaire;
use App\Models\Societe;
use App\Models\TypeActe;
use App\Models\User;
use App\Models\UserRole;
use App\Services\ActesGeneratorService;
use App\Services\ActesRequisService;
use App\Services\ReglesSocieteService;
use App\Services\SocieteMutationService;
use App\Support\StatutsMisAJour;
use App\Support\VocabulaireSociete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Modification d'une SA, d'une SAU et d'une succursale — contrôle du 29 décembre 2026, lot 1.
 *
 * Toutes les personnes et les sociétés sont inventées.
 */
class ModificationSaSauSuccursaleTest extends TestCase
{
    use RefreshDatabase;

    private string $stockage;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // Le générateur écrit sous `storage_path()` : le disque public doit désigner le même dossier.
        $this->stockage = sys_get_temp_dir() . '/ayelema-modif-' . uniqid();
        File::ensureDirectoryExists($this->stockage . '/app/public');
        $this->app->useStoragePath($this->stockage);
        config(['filesystems.disks.public.root' => $this->stockage . '/app/public']);
        Storage::forgetDisk('public');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->stockage);
        parent::tearDown();
    }

    // ── 1.1 : les statuts mis à jour portent les nouvelles valeurs ──────────

    public function test_le_nouveau_siege_est_ecrit_dans_les_statuts(): void
    {
        $societe = $this->societeConstituee();
        $modif   = $this->modification($societe, ['Transfert du siège social'], $this->nouveauSiege());

        app(ActesGeneratorService::class)->genererActesDepuisModeles($modif);

        $statuts = $modif->documents()->where('categorie', 'statuts_maj')->sole();
        $texte   = $this->texte($statuts);
        $this->assertStringContainsString('TAOUYAH', $texte);
        $this->assertStringContainsString('RATOMA', $texte);
        $this->assertStringNotContainsString('ALMAMYA', $texte);
        $this->assertSame([], $statuts->articlesEnAttente(), 'Le siège est écrit : rien à reprendre à la main.');
        // Le questionnaire de la constitution est un instantané.
        $this->assertSame('Almamya', $societe->dossier->questionnaire->fresh()->donnees['soc.siege_quartier']);
    }

    public function test_une_modification_anterieure_reste_dans_les_statuts_suivants(): void
    {
        $societe  = $this->societeConstituee();
        $premiere = $this->modification($societe, ['Transfert du siège social'], $this->nouveauSiege());
        app(ActesGeneratorService::class)->genererActesDepuisModeles($premiere);
        $premiere->update(['etape' => EtapeDossier::Expedition]);

        $seconde = $this->modification($societe, ['Modification de dénomination'], ['modif.denomination_nouvelle' => 'BAOBAB SERVICES']);
        app(ActesGeneratorService::class)->genererActesDepuisModeles($seconde);

        $texte = $this->texte($seconde->documents()->where('categorie', 'statuts_maj')->sole());
        $this->assertStringContainsString('BAOBAB SERVICES', $texte);
        $this->assertStringContainsString('TAOUYAH', $texte);
    }

    public function test_un_article_que_lapplication_ne_reecrit_pas_bloque_jusqua_confirmation(): void
    {
        $societe = $this->societeConstituee();
        $modif   = $this->modification($societe, ['Augmentation de capital'], ['modif.augmentation_capital_apres' => 300000000]);
        app(ActesGeneratorService::class)->genererActesDepuisModeles($modif);

        $statuts = $modif->documents()->where('categorie', 'statuts_maj')->sole();
        $this->assertSame(
            ['ARTICLE 6 - APPORTS', 'ARTICLE 7 - CAPITAL SOCIAL'],
            array_column($statuts->articlesEnAttente(), 'article'),
        );
        $this->assertSame('300.000.000 GNF', $statuts->articlesEnAttente()[0]['valeur']);
        $this->assertContains('statuts_a_reprendre', $this->clesBloquantes($modif));

        $admin = $this->admin();
        // Confirmer sur le fichier produit laisserait des statuts inchangés.
        $this->actingAs($admin)->post(route('documents.confirmer_articles', $statuts))->assertSessionHasErrors('articles');

        $this->actingAs($admin)->post(route('documents.corriger', $statuts), ['fichier' => $this->docx(['Statuts corrigés'])]);
        $this->actingAs($admin)->post(route('documents.confirmer_articles', $statuts))->assertSessionHasNoErrors();

        $this->assertNotContains('statuts_a_reprendre', $this->clesBloquantes($modif->fresh()));
        $this->assertSame($admin->id, $statuts->fresh()->articles_repris_par_id);
    }

    public function test_des_statuts_deposes_sans_la_nouvelle_adresse_sont_a_reprendre(): void
    {
        $chemin = $this->docx(['ARTICLE 4 - SIEGE SOCIAL', 'Le siège est fixé à Almamya, Kaloum.'])->getPathname();
        $modif  = $this->modification($this->societeConstituee(), ['Transfert du siège social'], $this->nouveauSiege());

        $this->assertSame([[
            'article' => 'ARTICLE 4 - SIEGE SOCIAL', 'modification' => 'Transfert du siège social', 'valeur' => 'Taouyah, Ratoma, Conakry',
        ]], StatutsMisAJour::aReprendre([$modif], $chemin));
    }

    // ── 1.2 : un acte requis absent se voit, se dépose et bloque ────────────

    public function test_un_acte_requis_sans_modele_est_signale_depose_et_bloque_la_certification(): void
    {
        $modif = $this->modification($this->societeConstituee(), ['Transfert du siège social'], $this->nouveauSiege());
        app(ActesGeneratorService::class)->genererActesDepuisModeles($modif);

        $absents = collect(app(ActesRequisService::class)->absents($modif->fresh()))->keyBy('type_document');
        $this->assertSame(['pv_modification', 'declaration_rccm'], $absents->keys()->all());
        $this->assertStringContainsString("Aucun modèle n'a été fourni", $absents['pv_modification']['raison']);
        $this->assertContains('actes_requis', $this->clesBloquantes($modif));

        $admin = $this->admin();
        foreach ($absents as $type => $acte) {
            $this->actingAs($admin)->post(route('dossiers.documents.store', $modif), [
                'nom' => 'Acte établi par l’étude ' . $type, 'categorie' => $type, 'fichier' => $this->docx(['Acte']),
            ])->assertSessionHasNoErrors();
        }

        $this->assertSame([], app(ActesRequisService::class)->absents($modif->fresh()));
        $this->assertNotContains('actes_requis', $this->clesBloquantes($modif->fresh()));
    }

    public function test_un_modele_fourni_mais_inactif_est_dit_a_relire(): void
    {
        $modif = $this->modification($this->societeConstituee(), ['Transfert du siège social'], $this->nouveauSiege());
        Storage::disk('local')->put('modeles/pv.docx', 'x');
        ModeleActe::create([
            'nom' => 'PV de modification', 'type_document' => 'pv_modification',
            'chemin_fichier' => 'modeles/pv.docx', 'est_actif' => false,
        ])->typesActes()->sync([$modif->type_acte_id]);

        $absent = collect(app(ActesRequisService::class)->absents($modif))->firstWhere('type_document', 'pv_modification');
        $this->assertStringContainsString("n'est pas activé", $absent['raison']);
    }

    public function test_la_certification_est_refusee_tant_quun_acte_manque(): void
    {
        $modif = $this->modification($this->societeConstituee(), ['Transfert du siège social'], $this->nouveauSiege());
        app(ActesGeneratorService::class)->genererActesDepuisModeles($modif);
        $admin = $this->admin();
        $modif->update(['etape' => EtapeDossier::Revision, 'reviseur_id' => $admin->id]);

        $points = $modif->documents()->pluck('id')->mapWithKeys(fn ($id) => [$id => ['etat' => 'ok']])->all();
        $this->actingAs($admin)->put("/dossiers/{$modif->reference}/revision", ['points' => $points]);
        $this->actingAs($admin)->post("/dossiers/{$modif->reference}/revision/valider")->assertSessionHasErrors('revision');

        $this->assertSame(EtapeDossier::Revision, $modif->fresh()->etape);
    }

    // ── 1.3 : les mots et les choix de la forme ─────────────────────────────

    public function test_une_sa_parle_dactions_et_dactionnaires(): void
    {
        $this->assertSame("Cession d'actions", VocabulaireSociete::selonForme('Cession de parts sociales', 'SA'));
        $this->assertSame('Cession de parts sociales', VocabulaireSociete::selonForme('Cession de parts sociales', 'SARL'));
        $this->assertSame("Procès-verbal des décisions de l'actionnaire unique", VocabulaireSociete::selonForme("Procès-verbal de l'assemblée", 'SAU'));
    }

    public function test_le_vocabulaire_est_le_meme_des_deux_cotes(): void
    {
        $js = file_get_contents(resource_path('js/lib/vocabulaireSociete.js'));
        foreach (['FORMES_PAR_ACTIONS', 'FORMES_A_ACTIONNAIRES', 'ACTIONS', 'ACTIONNAIRES'] as $nom) {
            $this->assertSame(1, preg_match("/const {$nom} = (\[.*?\]);/s", $js, $m), $nom);
            $liste = json_decode(preg_replace('/,(\s*)\]/', '$1]', str_replace("'", '"', $m[1])), true);
            $this->assertSame(constant(VocabulaireSociete::class . "::{$nom}"), $liste, $nom);
        }
        $this->assertStringContainsString("FORME_SUCCURSALE = '" . Societe::FORME_SUCCURSALE . "'", $js);
    }

    public function test_chaque_forme_a_ses_dirigeants(): void
    {
        $proposes = fn (string $forme) => array_values(array_map(
            fn (Type $t) => $t->value,
            array_filter(Type::cases(), fn (Type $t) => in_array($forme, $t->formes(), true)),
        ));

        foreach (['SA', 'SAU'] as $forme) {
            $this->assertNotContains('gerant_statutaire', $proposes($forme));
            foreach (['president_conseil', 'administrateur', 'directeur_general', 'administrateur_general', 'commissaire_comptes'] as $type) {
                $this->assertContains($type, $proposes($forme));
            }
        }
        $this->assertContains('gerant_statutaire', $proposes('SARL'));
        $this->assertNotContains('president_conseil', $proposes('SARL'));
    }

    public function test_une_sau_prend_une_decision_de_lactionnaire_unique(): void
    {
        $this->assertSame("Décision de l'actionnaire unique", TypeAssemblee::natureDeduite('SAU', [Type::CapitalAugmentation->label()]));
        $this->assertSame("Décision de l'associé unique", TypeAssemblee::natureDeduite('SARLU', [Type::CapitalAugmentation->label()]));
        $this->assertSame("Décision du conseil d'administration", TypeAssemblee::natureDeduite('SA', [Type::DirecteurGeneral->label()]));
    }

    public function test_le_nouveau_president_du_conseil_entre_au_registre_mais_pas_le_commissaire(): void
    {
        $societe = $this->societeConstituee();
        $modif   = $this->modification($societe, [Type::PresidentConseil->label()], ['gerant_entrant.prenom_nom' => 'Fatou KEÏTA']);
        app(SocieteMutationService::class)->appliquer($modif);
        $this->assertSame('Fatou KEÏTA', $societe->fresh()->gerantActuel());

        $modif = $this->modification($societe, [Type::CommissaireComptes->label()], ['modif.commissaire_entrant' => 'Cabinet BARRY AUDIT']);
        app(SocieteMutationService::class)->appliquer($modif);
        $this->assertSame('Fatou KEÏTA', $societe->fresh()->gerantActuel());
    }

    // ── 1.4 : la succursale ─────────────────────────────────────────────────

    public function test_une_succursale_attend_sa_decision_son_depot_et_sa_declaration_sans_statuts(): void
    {
        foreach (array_filter(Type::cases(), fn (Type $t) => $t->concerneSuccursale()) as $type) {
            $this->assertSame(['decision_societe_mere', 'depot_actes', 'declaration_rccm'], array_keys($type->documentsRequis()), $type->value);
            $this->assertSame([Societe::FORME_SUCCURSALE], $type->formes());
        }

        $modif   = $this->modification($this->succursale(), [Type::SuccSiege->label()], $this->nouveauSiege() + ['soc.forme' => 'Succursale']);
        $absents = array_column(app(ActesRequisService::class)->absents($modif), 'type_document');
        $this->assertSame(['decision_societe_mere', 'depot_actes', 'declaration_rccm'], $absents);
        $this->assertArrayNotHasKey('modif_forme', app(ReglesSocieteService::class)->anomalies($modif));
        $this->assertArrayNotHasKey('modif_pieces_societe', app(ReglesSocieteService::class)->anomalies($modif));
    }

    public function test_une_modification_de_societe_est_refusee_a_une_succursale(): void
    {
        $modif = $this->modification($this->succursale(), ['Transfert du siège social'], $this->nouveauSiege() + ['soc.forme' => 'Succursale']);

        $this->assertArrayHasKey('modif_forme', app(ReglesSocieteService::class)->anomalies($modif));
    }

    public function test_les_changements_dune_succursale_sont_portes_au_registre(): void
    {
        $succursale = $this->succursale();
        $modif = $this->modification($succursale, [Type::SuccRepresentant->label(), Type::SuccSocieteMere->label()], [
            'gerant_entrant.prenom_nom' => 'Jean DUPONT', 'modif.mere_denomination' => 'KORA HOLDING',
        ]);
        app(SocieteMutationService::class)->appliquer($modif);
        $this->assertSame('Jean DUPONT', $succursale->fresh()->gerantActuel());
        $this->assertSame('KORA HOLDING', $succursale->fresh()->versQuestionnaire()['mere.denomination']);

        $modif = $this->modification($succursale, [Type::SuccFermeture->label()], ['modif.fermeture_date' => '31/12/2026']);
        app(SocieteMutationService::class)->appliquer($modif);
        $this->assertSame('radiee', $succursale->fresh()->statut->value);
        $this->assertSame('2026-12-31', $succursale->fresh()->radiation_at->toDateString());
    }

    public function test_une_forme_hors_liste_est_refusee_par_le_serveur(): void
    {
        $admin   = $this->admin();
        $societe = $this->societeConstituee();
        $this->actingAs($admin)->patchJson(route('societes.update', $societe), ['denomination' => 'X', 'forme' => 'SOCIETE LIBRE'])
            ->assertJsonValidationErrors('forme');
        $this->actingAs($admin)->patchJson(route('societes.update', $societe), ['denomination' => 'X', 'forme' => 'Succursale'])->assertOk();

        $modif = $this->modification($societe, ['Transfert du siège social'], $this->nouveauSiege());
        $this->actingAs($admin)->patchJson("/dossiers/{$modif->reference}/questionnaire", ['donnees' => ['soc.forme' => 'SOCIETE LIBRE']])
            ->assertJsonValidationErrors('soc.forme');
    }

    // ── Outils ──────────────────────────────────────────────────────────────

    private function admin(): User
    {
        $user = User::factory()->create(['actif' => true]);
        UserRole::create(['user_id' => $user->id, 'role' => RoleUtilisateur::Administrateur->value]);
        UserRole::create(['user_id' => $user->id, 'role' => RoleUtilisateur::Reviseur->value]);

        return $user->fresh();
    }

    private function clesBloquantes(Dossier $dossier): array
    {
        return array_column(app(ActesRequisService::class)->blocages($dossier->fresh()), 'cle');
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

    /** Une SA dont les statuts ont été produits par l'application, depuis un modèle à balises. */
    private function societeConstituee(): Societe
    {
        $constitution = $this->dossier('SOC-SA', [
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
            'denomination' => 'BAOBAB NEGOCE', 'forme' => 'SA', 'dossier_id' => $constitution->id, 'capital_chiffres' => 100000000,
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
