<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Support\DocumentsVente;
use Database\Seeders\ModelesVenteSeeder;
use Database\Seeders\TypeActeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Corrections du 29 décembre, lots 2, 4 et 5 : les actes de vente. Personnes et biens inventés. */
class VenteCorrections2Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var array<int, string> */
    private array $aSupprimer = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['actes.conversion_pdf.pages_a_la_generation' => false]);
        Storage::fake('local');
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur, RoleUtilisateur::Notaire, RoleUtilisateur::Reviseur]);
        $this->admin->forceFill(['initiales' => 'ZZ'])->save();
        $this->seed(TypeActeSeeder::class);
        ModeleActe::query()->delete();
        (new ModelesVenteSeeder)->run();
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        foreach ($this->aSupprimer as $reference) {
            File::deleteDirectory(storage_path('app/public/documents/' . $reference));
        }
        parent::tearDown();
    }

    private static function identite(string $civilite, string $nom, array $plus = []): array
    {
        return $plus + [
            'type_personne' => 'Personne physique', 'civilite' => $civilite, 'prenom_nom' => $nom, 'pere_nom' => 'Zz PERE', 'mere_nom' => 'Zz MERE',
            'ne_a' => 'Zzville', 'date_naissance' => '15/03/1985', 'nationalite' => 'Guinéenne', 'situation_matrimoniale' => 'Célibataire',
            'circonscription' => 'Commune fictive', 'demeurant_ville' => 'Zzville', 'commune' => 'Zzcommune', 'quartier' => 'Zzquartier', 'pays' => 'Guinée',
            'piece_type' => 'Passeport', 'piece_numero' => 'ZZ0001', 'piece_delivree_le' => '01/02/2022', 'piece_delivree_a' => 'Zzville',
            'piece_autorite' => 'l’autorité fictive', 'piece_expire_le' => '01/02/2032',
        ];
    }

    private static function societe(string $nom, string $civilite, string $qualite): array
    {
        $gerant = collect(self::identite($civilite, 'Zz GERANT'))->except('type_personne')->mapWithKeys(fn ($v, $k) => ["repr_{$k}" => $v])->all();

        return $gerant + [
            'type_personne' => 'Personne morale', 'denomination' => $nom, 'forme' => 'SARL', 'sigle' => 'ZZ', 'capital_chiffres' => '10000000',
            'siege_ville' => 'Zzville', 'siege_pays' => 'Guinée', 'siege_quartier' => 'Zzquartier', 'siege_commune' => 'Zzcommune',
            'siege_adresse' => 'Avenue fictive', 'rccm' => 'ZZ.0001', 'rccm_date' => '27/02/2026', 'est_represente' => true, 'repr_qualite' => $qualite,
        ];
    }

    private static function cote(string $prefixe, array $valeurs): array
    {
        return collect($valeurs)->mapWithKeys(fn ($v, $k) => ["{$prefixe}.{$k}" => $v])->all();
    }

    private const BIEN = [
        'bien.parcelle_numero' => '12', 'bien.lot' => '7', 'bien.lieu_de' => 'Zzlieu', 'bien.prefecture' => 'Zzprefecture', 'bien.ville' => 'Zzville',
        'bien.quartier' => 'Zzq', 'bien.commune' => 'Zzc', 'bien.nature_terrain' => 'un terrain fictif', 'bien.usage' => 'Habitation', 'bien.superficie' => '500',
        'bien.pcp' => 'PCP-0', 'bien.titre_foncier_numero' => '0001', 'bien.titre_foncier_date' => '03/04/2010', 'bien.titre_foncier_volume' => '5',
        'bien.titre_foncier_folio' => '9', 'bien.livre_foncier_ville' => 'Zzville', 'bien.origine_mode' => 'Achat',
        'bien.ancien_proprietaire_civilite' => 'Madame', 'bien.ancien_proprietaire_nom' => 'Zz ANCIENNE', 'bien.origine_acte_nature' => 'acte fictif',
        'bien.origine_acte_date' => '01/01/2011', 'bien.origine_depot_notaire' => 'déposé chez Maître Zz', 'bien.origine_bordereau' => '77',
        'bien.autorisation_occuper' => 'attestation fictive', 'bien.autorisation_date' => '05/05/2015', 'bien.plan_auteur' => 'cadastre', 'bien.plan_date' => '10/01/2020',
        'acq.origine_fonds' => 'fonds propres', 'bien.prix_vente_chiffres' => '900000000', 'bien.preavis_duree_chiffres' => '3', 'bien.liberation_date' => '01/06/2027',
        'bien.occupe' => true, 'bien.occupation_issue' => 'Le locataire part', 'bien.occupant_nom' => 'Zz LOCATAIRE', 'bien.occupant_adresse' => 'Zzadresse',
        'bien.preavis_debut' => '01/02/2027', 'bien.preavis_fin' => '01/05/2027', 'vente.date_acte' => '14/01/2027', 'fiscalite.regime' => "Terrain destiné à des maisons exclusivement d'habitation",
        'echeancier' => [
            ['nature' => 'Acompte', 'montant_chiffres' => '300000000'],
            ['nature' => 'Acompte', 'montant_chiffres' => '200000000', 'date_limite' => '03/03/2027', 'condition' => 'à la remise des clés'],
            ['nature' => 'Solde', 'montant_chiffres' => '400000000', 'date_limite' => '02/06/2027'],
        ],
        'acq.pv_date' => '10/01/2027', 'acq.pv_heure' => '10:00', 'acq.pv_associes' => [['nom' => 'Zz ASSOCIE', 'parts' => '60'], ['nom' => 'Zz ASSOCIEE', 'parts' => '40']],
    ];

    private function dossier(string $code, array $donnees, array $attributs = []): Dossier
    {
        $dossier = Dossier::create($attributs + [
            'reference' => 'TST-VC2-' . fake()->unique()->numerify('######'), 'type_acte_id' => TypeActe::where('code', $code)->value('id'),
            'etape' => EtapeDossier::Edition, 'redacteur_id' => $this->admin->id, 'notaire_id' => $this->admin->id, 'objet' => 'Vente fictive de test',
        ]);
        $dossier->questionnaire()->create(['donnees' => $donnees]);
        $this->aSupprimer[] = $dossier->reference;

        return $dossier->fresh();
    }

    /** Une vente entre un vendeur et un acheteur, réponses à remplacer comprises. */
    private function vente(string $code, array $plus = [], ?array $acheteur = null): Dossier
    {
        return $this->dossier($code, $plus + self::cote('pp', self::identite('M.', 'Zz VENDEUR')) + self::cote('acq', $acheteur ?? self::identite('Mme', 'Zz ACHETEUSE')) + self::BIEN);
    }

    /** @return array{0: string, 1: array<int, string>} le texte d'un document et ses champs vides */
    private function document1(Dossier $dossier, string $type): array
    {
        app(ActesGeneratorService::class)->produireActes($dossier);
        $version = $dossier->documents()->where('categorie', $type)->sole()->versionActuelle;

        return [self::texte(Storage::disk('public')->path($version->chemin_fichier)), $version->champs_vides ?? []];
    }

    /** @return array<string, string> « catégorie nom » ⇒ texte de l'acte */
    private function produire(Dossier $dossier): array
    {
        $generateur = app(ActesGeneratorService::class);
        $generateur->produireActes($dossier);
        foreach (DocumentsVente::quittances($dossier->fresh()) as $q) {
            $generateur->produireQuittance($dossier->fresh(), ModeleActe::find($q['id']));
        }

        return $dossier->documents()->with('versionActuelle')->get()
            ->mapWithKeys(fn ($d) => ["{$d->categorie} {$d->nom}" => self::texte(Storage::disk('public')->path($d->versionActuelle->chemin_fichier))])->all();
    }

    private static function xml(string $chemin): string
    {
        $zip = new \ZipArchive;
        self::assertTrue($zip->open($chemin), $chemin);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return $xml;
    }

    private static function texte(string $chemin): string
    {
        return str_replace("\u{A0}", ' ', html_entity_decode(strip_tags(str_replace('</w:p>', "\n", self::xml($chemin))), ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }

    private static function acte(array $actes, string $debut): string
    {
        foreach ($actes as $cle => $texte) {
            if (str_starts_with($cle, $debut)) {
                return $texte;
            }
        }
        self::fail("Aucun acte « {$debut} » parmi " . implode(', ', array_keys($actes)));
    }

    /** Chaque document avec titre foncier, dans les quatre combinaisons, avec un dossier complet. */
    public function test_les_quatre_combinaisons_avec_titre_foncier_ne_laissent_aucun_pointille(): void
    {
        $vendeurs = ['personne' => self::identite('Mme', 'Zz VENDEUSE'), 'societe' => self::societe('ZZ VENDANTE', 'Mme', 'Gérante')];
        $acheteurs = ['personne' => self::identite('M.', 'Zz ACHETEUR', ['situation_matrimoniale' => 'Marié(e)', 'regime_matrimonial' => 'Séparation de biens']),
            'societe' => self::societe('ZZ ACHETANTE', 'M.', 'Gérant')];
        $choisis = array_fill_keys(['bordereau', 'preavis', 'notification_locataire', 'engagement_liberation'], true);

        foreach ($vendeurs as $v => $vendeur) {
            foreach ($acheteurs as $a => $acheteur) {
                $dossier = $this->dossier('VTE-IMM', self::cote('pp', $vendeur) + self::cote('acq', $acheteur) + self::BIEN, ['documents_choisis' => $choisis]);
                $dossier->forceFill(['bordereau_numero' => 'B-1', 'registre_numero' => 'R-1', 'registre_date' => '2027-02-01'])->save();
                $actes = $this->produire($dossier->fresh());
                $this->assertCount($a === 'societe' ? 9 : 8, $actes, "{$v} {$a} : " . implode(', ', array_keys($actes)));

                foreach ($actes as $nom => $texte) {
                    $this->assertStringNotContainsString('${', $texte, $nom);
                    $this->assertDoesNotMatchRegularExpression('/Enfant de|Marié\(e\)|son Gérante/u', $texte, $nom);
                }
                foreach ($dossier->documents()->with('versionActuelle')->get() as $d) {
                    // Une quittance sans versement garde sa date, son montant et son chèque à compléter.
                    $vides = array_filter($d->versionActuelle->champs_vides ?? [], fn (string $c) => $d->categorie !== 'quittance' || ! preg_match('/^(date_acte|versement\.)/', $c));
                    $this->assertSame([], array_values($vides), "{$v} {$a} {$d->nom}");
                }

                $contrat = self::acte($actes, 'acte_principal');
                $this->assertStringContainsString($v === 'societe' ? '1°) LA SOCIETE ZZ VENDANTE, au capital de' : '1°) Madame Zz VENDEUSE, demeurant', $contrat);
                $this->assertStringContainsString($a === 'societe' ? '2°) LA SOCIETE ZZ ACHETANTE, au capital de' : '2°) Monsieur Zz ACHETEUR, demeurant', $contrat);
                foreach (['1. Un acompte correspondant au montant de TROIS CENTS MILLIONS (300.000.000) Francs Guinéens, à la signature des présentes.',
                    '2. Un acompte correspondant au montant de DEUX CENTS MILLIONS (200.000.000) Francs Guinéens, à la remise des clés, au plus tard le trois Mars',
                    '3. Le solde soit le montant de QUATRE CENTS MILLIONS (400.000.000) de Francs Guinéens, sera payé à la libération effective du bien, ce qui doit intervenir au plus tard le deux Juin',
                    'dans un délai de 3 mois', "L'AN DEUX MILLE VINGT-SEPT", 'Volume numéro 5, Folio 9', 'bordereau analytique numéro 77'] as $attendu) {
                    $this->assertStringContainsString($attendu, $contrat, "{$v} {$a}");
                }
                $this->assertSame(2, substr_count($contrat, 'pour l’avoir acquis de Madame Zz ANCIENNE'), 'Origine de propriété et déclaration de plus-value.');
                if ($v === 'personne') {
                    $this->assertStringContainsString('Célibataire, ainsi déclarée', $contrat);
                    $this->assertStringNotContainsString('Célibataire sous le régime', $contrat);
                }
                if ($a === 'personne') {
                    $this->assertStringContainsString('Fils de Monsieur Zz PERE et de Madame Zz MERE', $contrat);
                }
                $this->assertStringContainsString($a === 'societe' ? 'LA SOCIETE ZZ ACHETANTE' : 'Monsieur Zz ACHETEUR', self::acte($actes, 'preavis'));
            }
        }
    }

    public function test_une_donnee_non_saisie_reste_en_pointilles_et_se_liste(): void
    {
        $donnees = self::BIEN;
        unset($donnees['bien.titre_foncier_folio'], $donnees['bien.origine_bordereau']);
        $dossier = $this->dossier('VTE-IMM', self::cote('pp', self::identite('M.', 'Zz VENDEUR', ['piece_autorite' => ''])) + self::cote('acq', self::identite('Mme', 'Zz ACHETEUSE')) + $donnees);
        $contrat = self::acte($this->produire($dossier), 'acte_principal');

        $this->assertStringContainsString('Folio …', $contrat);
        $vides = $dossier->documents()->where('categorie', 'acte_principal')->sole()->versionActuelle->champs_vides;
        $this->assertEqualsCanonicalizing(['bien.titre_foncier_folio', 'bien.origine_bordereau', 'pp.piece_autorite'], $vides);
    }

    public function test_la_migration_remplace_les_modeles_du_site_et_revient_en_arriere(): void
    {
        $imm = TypeActe::where('code', 'VTE-IMM')->value('id');
        ModeleActe::query()->delete();
        $charge = function (string $nom, string $type, bool $actif) use ($imm) {
            $m = ModeleActe::create(['nom' => $nom, 'type_document' => $type, 'chemin_fichier' => 'modeles/vente/site-' . md5($nom) . '.docx', 'version' => '4.0', 'est_actif' => $actif]);
            $m->definirRoles([$type]);
            $m->rattachements()->create(['type_acte_id' => $imm, 'variante' => null]);
            Storage::disk('local')->put($m->chemin_fichier, file_get_contents(base_path('Documents reçus/Modèles vente 2026-12-28/imm-contrat.docx')));

            return $m;
        };
        $contrat = $charge('Contrat du site', 'acte_principal', true);
        $preavis = $charge('07 Lettre de préavis', 'preavis', false);
        $partage = $charge('Modèle partagé', 'page_garde', true);
        $partage->rattachements()->create(['type_acte_id' => TypeActe::where('code', 'BAI-HAB')->value('id'), 'variante' => null]);

        // Un ancien dossier, dont l'acte vient du modèle du site.
        $ancien = $this->dossier('VTE-IMM', self::cote('pp', self::identite('M.', 'Zz ANCIEN')) + self::cote('acq', self::identite('Mme', 'Zz ACHETEUSE')) + self::BIEN);
        app(ActesGeneratorService::class)->produireActes($ancien, ['acte_principal']);
        $document = $ancien->documents()->sole();

        $migration = require database_path('migrations/2027_01_02_100000_mettre_en_service_les_modeles_avec_titre_foncier.php');
        $migration->up();

        $this->assertFalse($contrat->fresh()->est_actif);
        $this->assertTrue($partage->fresh()->est_actif, 'Partagé avec un bail : il reste en service pour lui.');
        $this->assertSame(1, $partage->rattachements()->count());
        $actifs = ModeleActe::pourTypeActe($imm)->where('est_actif', true)->get()->countBy('type_document');
        foreach (['procuration' => 1, 'preavis' => 1, 'notification_locataire' => 1, 'engagement_liberation' => 2, 'pv_societe' => 1, 'quittance' => 8, 'acte_principal' => 4, 'page_garde' => 4, 'bordereau' => 4] as $type => $n) {
            $this->assertSame($n, $actifs[$type] ?? 0, $type);
        }

        // Rien ne se double, et refaire l'acte passe au nouveau modèle, sous son nom.
        app(ActesGeneratorService::class)->produireActes($ancien->fresh(), ['acte_principal']);
        $this->assertSame(1, $ancien->documents()->count());
        $this->assertTrue(app(ActesGeneratorService::class)->regenererDocument($document->fresh()));
        $this->assertStringStartsWith('Contrat de vente avec titre foncier', $document->fresh()->nom);
        $this->assertStringContainsString('3. Le solde', self::texte(Storage::disk('public')->path($document->fresh()->versionActuelle->chemin_fichier)));

        $migration->down();
        $this->assertTrue($contrat->fresh()->est_actif);
        $this->assertFalse($preavis->fresh()->est_actif, 'Il était inactif avant.');
        $this->assertSame(2, $partage->rattachements()->count());
        $this->assertSame([$contrat->id], ModeleActe::pourTypeActe($imm)->where('type_document', 'acte_principal')->where('est_actif', true)->pluck('id')->all());
        $migration->up();
        $this->assertFalse($contrat->fresh()->est_actif);
    }

    private static function document(Dossier $dossier, string $type): ?array
    {
        return collect(DocumentsVente::pourDossier($dossier->fresh())['documents'])->firstWhere('type', $type);
    }

    public function test_un_document_coche_sans_modele_en_service_se_dit_et_se_depose(): void
    {
        $dossier = $this->dossier('VTE-IMM', self::cote('pp', self::identite('M.', 'Zz VENDEUR')) + self::cote('acq', self::identite('Mme', 'Zz ACHETEUSE')) + self::BIEN,
            ['documents_choisis' => ['preavis' => true, 'notification_locataire' => false]]);
        ModeleActe::where('type_document', 'preavis')->update(['est_actif' => false]);

        $actes = array_keys($this->produire($dossier));
        $this->assertSame([], array_values(array_filter($actes, fn (string $a) => preg_match('/^(preavis|notification)/', $a) === 1)));
        $this->assertSame(['inactif', true], [self::document($dossier, 'preavis')['etat'], self::document($dossier, 'preavis')['a_deposer']]);
        $this->assertFalse(self::document($dossier, 'notification_locataire')['a_deposer']);

        $fichier = fn () => \Illuminate\Http\UploadedFile::fake()->create('preavis-fictif.pdf', 10, 'application/pdf');
        $this->post("/dossiers/{$dossier->reference}/documents", ['nom' => 'Lettre de préavis', 'categorie' => 'preavis', 'fichier' => $fichier()])->assertSessionHasNoErrors();
        $this->assertSame(['present', false], [self::document($dossier, 'preavis')['etat'], self::document($dossier, 'preavis')['a_deposer']]);

        // Réservé aux ventes : un autre type d'acte garde sa liste.
        $bail = $this->dossier('BAI-HAB', []);
        $this->post("/dossiers/{$bail->reference}/documents", ['nom' => 'Zz', 'categorie' => 'preavis', 'fichier' => $fichier()])->assertSessionHasErrors('categorie');
    }

    public function test_un_modele_d_annexe_inactif_n_est_pas_coche_d_office(): void
    {
        $san = TypeActe::where('code', 'VTE-SAN')->value('id');
        $annexe = ModeleActe::create(['nom' => "Modèle d'essai", 'type_document' => 'annexe', 'chemin_fichier' => 'modeles/vente/essai.docx', 'version' => '1.0', 'est_actif' => false]);
        $annexe->definirRoles(['annexe']);
        $annexe->rattachements()->create(['type_acte_id' => $san, 'variante' => null]);
        $dossier = $this->dossier('VTE-SAN', []);

        $this->assertFalse(self::document($dossier, 'annexe')['coche']);
        $annexe->update(['est_actif' => true]);
        $this->assertTrue(self::document($dossier, 'annexe')['coche'], 'Actif, il reste présélectionné comme avant.');
    }

    public function test_les_accords_des_quittances_et_des_ventes_de_meubles(): void
    {
        $femme = fn (string $nom) => self::identite('Mme', $nom);
        $quittance = self::acte($this->produire($this->dossier('VTE-SAN', self::cote('pp', $femme('Zz VENDEUSE')) + self::cote('acq', self::societe('ZZ ACHETANTE', 'Mme', 'Gérante')) + self::BIEN)), 'quittance');
        $this->assertStringContainsString('LAQUELLE reconnait avoir reçu', $quittance);
        $this->assertStringContainsString('Madame Zz GERANT, dûment habilitée', $quittance);
        $quittance = self::acte($this->produire($this->dossier('VTE-SAN', self::cote('pp', self::societe('ZZ VENDANTE', 'M.', 'Gérant')) + self::cote('acq', self::identite('M.', 'Zz ACHETEUR')) + self::BIEN)), 'quittance');
        $this->assertStringContainsString('Monsieur Zz GERANT, dûment habilité.', $quittance);

        $meubles = ['meubles.articles' => [['designation' => 'Meuble fictif', 'quantite' => '1']], 'meubles.prix_chiffres' => '1000000'];
        foreach ([['M.', 'Mme', 'dénommé', 'dénommée'], ['Mme', 'M.', 'dénommée', 'dénommé']] as [$v, $a, $vendeur, $acheteur]) {
            $contrat = self::acte($this->produire($this->dossier('VTE-MEU', self::cote('pp', self::identite($v, 'Zz VEND')) + self::cote('acq', self::identite($a, 'Zz ACHETE')) + $meubles)), 'acte_principal');
            $this->assertMatchesRegularExpression("/Ci-après {$vendeur} : «LE VENDEUR/u", $contrat);
            $this->assertMatchesRegularExpression("/Ci-après {$acheteur} : « LE CLIENT/u", $contrat);
        }
    }

    public function test_une_origine_autre_qu_un_achat_est_surlignee(): void
    {
        foreach (['VTE-IMM', 'VTE-SAN'] as $code) {
            $xml = [];
            foreach (['Achat', 'Héritage'] as $origine) {
                $dossier = $this->dossier($code, ['bien.origine_mode' => $origine] + self::cote('pp', self::identite('M.', 'Zz VENDEUR')) + self::cote('acq', self::identite('Mme', 'Zz ACHETEUSE')) + self::BIEN);
                app(ActesGeneratorService::class)->produireActes($dossier, ['acte_principal']);
                $xml[$origine] = self::xml(Storage::disk('public')->path($dossier->documents()->sole()->versionActuelle->chemin_fichier));
            }
            // Les modèles ont déjà du jaune, mais sur des lignes vides : seul un texte surligné compte.
            $jaune = function (string $x): string {
                $dom = new \DOMDocument;
                $dom->loadXML($x);
                $xp = new \DOMXPath($dom);
                $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

                return implode('', array_map(fn ($r) => $r->textContent, iterator_to_array($xp->query('//w:r[w:rPr/w:highlight/@w:val="yellow"]'), false)));
            };
            $this->assertSame('', $jaune($xml['Achat']));
            $this->assertSame(str_repeat('pour l’avoir acquis de Madame Zz ANCIENNE', 2), $jaune($xml['Héritage']), $code);
            // Le texte et le reste de la mise en forme ne bougent pas.
            $this->assertSame(strip_tags($xml['Achat']), strip_tags($xml['Héritage']));
        }
    }

    // ── Contrôle du 29 décembre, après-midi ──────────────────────────────────

    public function test_la_liberation_des_lieux_suit_l_occupation_du_bien(): void
    {
        $libre = 'libre de tout locataire ou occupant';
        $perime = ['bien.preavis_duree_chiffres' => '3', 'bien.liberation_date' => '01/06/2027'];
        foreach ([
            'libre, réponses périmées' => [['bien.occupe' => false] + $perime, "{$libre}."],
            'libre, sans rien'  => [['bien.occupe' => null, 'bien.preavis_duree_chiffres' => null, 'bien.liberation_date' => null], "{$libre}."],
            'dossier antérieur' => [['bien.occupe' => null] + $perime, "{$libre} dans un délai de 3 mois à partir de la signature des présentes, ce qui doit intervenir au plus tard le premier Juin"],
            'locataire'         => [[], "{$libre} dans un délai de 3 mois à partir de la signature des présentes, ce qui doit intervenir au plus tard le premier Juin"],
            'vendeur, délai'    => [['bien.occupation_issue' => 'Le vendeur libère les lieux', 'bien.liberation_delai_chiffres' => '4'], "{$libre} dans un délai de 4 mois à partir de la signature des présentes, ce qui doit intervenir au plus tard le premier Juin"],
            'vendeur, date'     => [['bien.occupation_issue' => 'Le vendeur libère les lieux'], "{$libre}, ce qui doit intervenir au plus tard le premier Juin"],
            'bail continué'     => [['bien.occupation_issue' => 'Le bail continue'], "{$libre}."],
        ] as $cas => [$reponses, $attendu]) {
            $dossier = $this->vente('VTE-IMM', $reponses);
            [$contrat, $vides] = $this->document1($dossier, 'acte_principal');
            $this->assertStringContainsStringIgnoringCase($attendu, $contrat, $cas);
            $this->assertSame([], $vides, $cas);
            $this->assertSame(! str_ends_with($attendu, '.'), str_contains($contrat, 'Passé ce délai et sans mise à disposition'), $cas);
            $this->assertSame($cas === 'bail continué', str_contains(implode(' ', DocumentsVente::pourDossier($dossier->fresh())['avertissements']), 'Le bail continue'), $cas);
        }
    }

    public function test_l_origine_des_fonds_est_celle_du_questionnaire(): void
    {
        foreach (['VTE-IMM', 'VTE-SAN'] as $code) {
            [$contrat, $vides] = $this->document1($this->vente($code, ['acq.origine_fonds' => 'un prêt fictif']), 'acte_principal');
            $this->assertStringContainsString('acquisition au moyen d’un prêt fictif.', $contrat);
            $this->assertNotContains('acq.origine_fonds', $vides);

            [$contrat, $vides] = $this->document1($this->vente($code, ['acq.origine_fonds' => '']), 'acte_principal');
            $this->assertMatchesRegularExpression('/acquisition au moyen de …+/u', $contrat);
            $this->assertStringNotContainsString('fonds propres', $contrat);
            $this->assertContains('acq.origine_fonds', $vides);
            $this->assertStringContainsString('ce qui est accepté par lui', $contrat);
            $this->assertStringNotContainsString('acceptée par lui', $contrat);
        }
    }

    public function test_le_proces_verbal_calcule_les_parts_et_parle_d_actions(): void
    {
        $associes = fn (?string $a, ?string $b, array $plus = []) => $plus + ['acq.pv_associes' => [['nom' => 'Zz ASSOCIE', 'parts' => $a], ['nom' => 'Zz ASSOCIEE', 'parts' => $b]]];
        $sarl = self::societe('ZZ ACHETANTE', 'M.', 'Gérant');

        [$pv, $vides] = $this->document1($this->vente('VTE-IMM', $associes('60', '40'), $sarl), 'pv_societe');
        foreach (['soixante (60) parts sociales, représentant 60% du capital', 'représentant 40% du capital', '100 parts sociales, soit 100% des parts composant', 'Associé-gérant de la Société, préside',
            'autorisent le gérant Monsieur', 'en qualité de Gérant de la société'] as $attendu) {
            $this->assertStringContainsString($attendu, $pv);
        }
        $this->assertSame([], $vides);

        // Un associé absent : la base est le nombre de parts de la société.
        [$pv] = $this->document1($this->vente('VTE-IMM', $associes('20', '10', ['acq.pv_parts_capital' => '90']), $sarl), 'pv_societe');
        foreach (['représentant 22,22% du capital', 'représentant 11,11% du capital', 'soit 33,33% des parts'] as $attendu) {
            $this->assertStringContainsString($attendu, $pv);
        }
        // Parts inconnues, ou plus nombreuses que celles de la société : pointillés, et signalés.
        foreach ([$associes('60', null), $associes('60', '40', ['acq.pv_parts_capital' => '50'])] as $reponses) {
            [$pv, $vides] = $this->document1($this->vente('VTE-IMM', $reponses, $sarl), 'pv_societe');
            $this->assertMatchesRegularExpression('/représentant …+% du capital/u', $pv);
            $this->assertContains('acq.pv_total_pourcentage', $vides);
        }

        foreach (['SA', 'S.A.', 'Société Anonyme'] as $forme) {
            $dossier = $this->vente('VTE-IMM', $associes('60', '40'), ['forme' => $forme] + self::societe('ZZ ACHETANTE', 'M.', 'Directeur Général'));
            [$pv, $vides] = $this->document1($dossier, 'pv_societe');
            foreach (['soixante (60) actions, représentant 60%', 'Total des actions présentes : 100 actions, soit 100% des actions composant', 'Zz GERANT, Directeur Général de la Société, préside',
                'autorisent Monsieur', 'agissant en qualité de Directeur Général de la société'] as $attendu) {
                $this->assertStringContainsString($attendu, $pv, $forme);
            }
            $this->assertDoesNotMatchRegularExpression('/parts sociales|[Gg]érant\b/u', str_replace('Zz GERANT', '', $pv), $forme);
            $this->assertSame([], $vides);
            $this->assertStringContainsString('Rédaction à valider', implode(' ', DocumentsVente::pourDossier($dossier->fresh())['avertissements']));
        }
        $this->assertFalse(\App\Support\RedactionVente::parActions('Société Anonyme à Responsabilité Limitée'));
    }

    public function test_la_quittance_sans_titre_foncier_n_atteste_que_le_versement(): void
    {
        $dossier = $this->vente('VTE-SAN', ['bien.prix_vente_chiffres' => '1150000000', 'echeancier' => [
            ['nature' => 'Acompte', 'montant_chiffres' => '150000000'], ['nature' => 'Solde', 'montant_chiffres' => '1000000000']]]);
        $url = "/dossiers/{$dossier->reference}/quittances";
        $modele = ['modele_acte_id' => DocumentsVente::quittances($dossier)[0]['id']];
        $derniere = function () use ($dossier): array {
            $version = $dossier->documents()->where('categorie', 'quittance')->get()->sortBy('id')->last()->versionActuelle;

            return [self::texte(Storage::disk('public')->path($version->chemin_fichier)), $version->champs_vides ?? []];
        };
        $verser = fn (string $nature, int $montant) => $dossier->versementsPrix()->create(['nature' => $nature, 'montant' => $montant, 'date_versement' => '2027-03-10', 'moyen' => 'cheque']);

        // Rien d'encaissé : ni montant, ni « solde ».
        $this->post($url, $modele)->assertSessionHasNoErrors();
        $this->assertStringContainsString('Aucun versement enregistré', session('success'));
        [$texte, $vides] = $derniere();
        $this->assertDoesNotMatchRegularExpression('/1\.150\.000\.000|MILLIARD|solde/iu', $texte);
        $this->assertMatchesRegularExpression('/reçu le montant de …+ \(…+\) DE FRANCS/u', $texte);
        foreach (['versement.montant_lettres', 'versement.montant_chiffres', 'versement.nature_acte'] as $champ) {
            $this->assertContains($champ, $vides);
        }

        // Un seul versement sans quittance : c'est le sien.
        $acompte = $verser('Acompte', 150_000_000);
        $this->post($url, $modele)->assertSessionHasNoErrors();
        [$texte, $vides] = $derniere();
        foreach (['reçu le montant de CENT CINQUANTE MILLIONS (150.000.000) DE FRANCS', 'représente l’acompte sur le prix de vente', 'vaut acompte sur le prix de vente'] as $attendu) {
            $this->assertStringContainsString($attendu, $texte);
        }
        $this->assertStringNotContainsStringIgnoringCase('solde', $texte);
        $this->assertSame([], $vides);
        $this->assertNotNull($acompte->fresh()->quittance_id);

        // Deux en attente : on demande lequel.
        $solde = $verser('Solde', 1_000_000_000);
        $autre = $verser('Acompte', 1);
        $avant = $dossier->documents()->count();
        $this->post($url, $modele)->assertSessionHasErrors('versement_id');
        $this->assertSame($avant, $dossier->documents()->count());
        $autre->delete();

        $this->post($url, $modele + ['versement_id' => $solde->id])->assertSessionHasNoErrors();
        [$texte] = $derniere();
        foreach (['reçu le montant d’UN MILLIARD (1.000.000.000) DE FRANCS', 'représente le solde sur le prix de vente', 'vaut solde du prix de vente'] as $attendu) {
            $this->assertStringContainsString($attendu, $texte);
        }
    }
}
