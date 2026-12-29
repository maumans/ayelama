<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Dossier;
use App\Models\JournalActivite;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use Database\Seeders\ModelesVenteSeeder;
use Database\Seeders\TypeActeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Module Vente, lot 4 : ce que les actes écrivent. Personnes, sociétés et biens inventés. */
class VenteLot4Test extends TestCase
{
    use RefreshDatabase;

    private const SOCIETE = 'Personne morale';

    private User $admin;

    /** @var array<int, string> */
    private array $aSupprimer = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['actes.conversion_pdf.pages_a_la_generation' => false]);
        Storage::fake('local');
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur, RoleUtilisateur::Notaire]);
        $this->admin->forceFill(['initiales' => 'ZZ'])->save();
        $this->seed(TypeActeSeeder::class);
        ModeleActe::query()->delete();
        ModelesVenteSeeder::installer();
        ModeleActe::query()->update(['est_actif' => true]);
    }

    protected function tearDown(): void
    {
        foreach ($this->aSupprimer as $reference) {
            File::deleteDirectory(storage_path('app/public/documents/' . $reference));
        }
        parent::tearDown();
    }

    // ── Données fictives ─────────────────────────────────────────────────────

    private static function personne(string $prefixe, string $civilite, string $nom, array $plus = []): array
    {
        return self::prefixer($prefixe, $plus + [
            'type_personne' => 'Personne physique', 'civilite' => $civilite, 'prenom_nom' => $nom,
            'pere_nom' => 'Zz PERE', 'mere_nom' => 'Zz MERE', 'ne_a' => 'Zzville', 'date_naissance' => '15/03/1985',
            'nationalite' => 'Guinéenne', 'situation_matrimoniale' => 'Célibataire',
            'demeurant_ville' => 'Zzville', 'commune' => 'Zzcommune', 'quartier' => 'Zzquartier',
            'circonscription' => 'Commune de Zzcommune', 'pays' => 'Guinée',
            'piece_type' => 'Passeport', 'piece_numero' => 'ZZ0001', 'piece_delivree_le' => '01/02/2022',
            'piece_delivree_a' => 'Zzville', 'piece_autorite' => 'l’autorité fictive', 'piece_expire_le' => '01/02/2032',
        ]);
    }

    private static function societe(string $prefixe, string $nom, string $civiliteRepr, string $qualite, array $plus = []): array
    {
        $representant = [];
        foreach (self::personne('', $civiliteRepr, 'Zz REPRESENTANT', ['piece_type' => 'CNI CEDEAO']) as $cle => $valeur) {
            $representant["repr_{$cle}"] = $valeur;
        }

        return self::prefixer($prefixe, $plus + [
            'type_personne' => self::SOCIETE, 'denomination' => $nom, 'forme' => 'Société Fictive', 'capital_chiffres' => '10000000',
            'siege_ville' => 'Zzville', 'siege_pays' => 'Guinée', 'siege_quartier' => 'Zzquartier', 'siege_commune' => 'Zzcommune',
            'siege_adresse' => '7ème Avenue', 'rccm' => 'ZZ.0001', 'rccm_date' => '27/02/2026',
            'est_represente' => true, 'repr_qualite' => $qualite,
        ] + $representant);
    }

    private static function prefixer(string $prefixe, array $valeurs): array
    {
        return $prefixe === '' ? $valeurs
            : array_combine(array_map(fn (string $c) => "{$prefixe}.{$c}", array_keys($valeurs)), $valeurs);
    }

    private const BIEN = [
        'bien.parcelle_numero' => '12', 'bien.lot' => '7', 'bien.lieu_de' => 'Zzlotissement', 'bien.prefecture' => 'Zzprefecture',
        'bien.nature_terrain' => 'un terrain fictif', 'bien.usage' => 'Habitation', 'bien.superficie' => '500',
        'bien.plan_auteur' => 'chargé du cadastre', 'bien.plan_date' => '10/01/2020', 'bien.prix_vente_chiffres' => '1150000000',
        'bien.ancien_proprietaire_civilite' => 'Madame', 'bien.ancien_proprietaire_nom' => 'Zz ANCIENNE',
        'bien.autorisation_occuper' => 'attestation fictive', 'bien.autorisation_date' => '05/05/2015', 'acq.origine_fonds' => 'fonds propres',
        'bien.nature' => 'outils fictifs', 'bien.nom_pluriel' => 'outils', 'bien.intitule' => 'outils fictifs', 'bien.origine_propriete' => 'les avoir achetés',
        'articles' => [['quantite' => '01', 'quantite_lettres' => 'UNE', 'designation' => 'SCIE CIRCULAIRE'], ['quantite' => '02', 'quantite_lettres' => 'DEUX', 'designation' => 'RABOTEUSES']],
    ];

    private function dossier(string $code, array $donnees, EtapeDossier $etape = EtapeDossier::Edition): Dossier
    {
        $dossier = Dossier::create([
            'reference' => 'TST-VT4-' . fake()->unique()->numerify('######'),
            'type_acte_id' => TypeActe::where('code', $code)->value('id'), 'etape' => $etape,
            'redacteur_id' => $this->admin->id, 'notaire_id' => $this->admin->id, 'objet' => 'Vente fictive de test',
        ]);
        $dossier->questionnaire()->create(['donnees' => $donnees]);
        $this->aSupprimer[] = $dossier->reference;

        return $dossier->fresh();
    }

    /** @return array<string, string> catégorie ⇒ XML du corps de l'acte produit */
    private function produire(Dossier $dossier, bool $quittances = false): array
    {
        $generateur = app(ActesGeneratorService::class);
        $generateur->produireActes($dossier);
        if ($quittances) {
            foreach (\App\Support\DocumentsVente::pourDossier($dossier->fresh())['quittances'] as $q) {
                $generateur->produireQuittance($dossier->fresh(), ModeleActe::find($q['id']));
            }
        }

        return $dossier->documents()->get()->mapWithKeys(fn ($d) => [
            $d->categorie => self::partie(Storage::disk('public')->path($d->versionActuelle->chemin_fichier ?? $d->chemin_fichier), 'word/document.xml'),
        ])->all();
    }

    private static function partie(string $chemin, string $nom): string
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($chemin), $chemin);
        $xml = (string) $zip->getFromName($nom);
        $zip->close();

        return $xml;
    }

    private static function texte(string $xml): string
    {
        // Les modèles mêlent espaces simples et insécables avant « ; » : sans importance ici.
        return str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }

    /** Le corps sans son texte : tout ce qui fait la mise en forme. */
    private static function ossature(string $xml): string
    {
        // Forme canonique : un mot accordé fait réécrire le fichier, dont seule l'écriture change alors
        // (ordre des déclarations, `<w:b/>` ou `<w:b />`), jamais les éléments ni leurs attributs.
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml));

        return preg_replace('#(<w:t(?: [^>]*)?>)[^<]*(</w:t>)#', '<w:t></w:t>', $dom->C14N());
    }

    private function modele(string $type, Dossier $dossier): string
    {
        return Storage::disk('local')->path(ModeleActe::findOrFail($dossier->documents()->where('categorie', $type)->value('modele_acte_id'))->chemin_fichier);
    }

    private static function vendeur(array $plus = []): array
    {
        return self::personne('pp', 'M.', 'Zz VENDEUR', $plus);
    }

    private static function acheteuse(array $plus = []): array
    {
        return self::personne('acq', 'Mme', 'Zz ACHETEUSE', $plus + [
            'situation_matrimoniale' => 'Marié(e)', 'regime_matrimonial' => 'Séparation de biens', 'piece_type' => 'CNI CEDEAO',
        ]);
    }

    // ── Tests ────────────────────────────────────────────────────────────────

    public function test_chaque_combinaison_s_accorde_et_ne_laisse_aucune_balise(): void
    {
        $cotes = [
            'pp'  => [self::vendeur(), self::personne('pp', 'Mme', 'Zz VENDEUSE'), self::societe('pp', 'ZZ VENDANTE SARL', 'M.', 'Gérant')],
            'acq' => [self::acheteuse(), self::personne('acq', 'M.', 'Zz ACHETEUR'), self::societe('acq', 'ZZ FICTIVE & FILS SA', 'Mme', 'Directrice Générale')],
        ];
        foreach (['VTE-SAN', 'VTE-MEU'] as $code) {
            foreach ($cotes['pp'] as $vendeur) {
                foreach ($cotes['acq'] as $acquereur) {
                    foreach ($this->produire($this->dossier($code, $vendeur + $acquereur + self::BIEN)) as $type => $xml) {
                        $this->assertStringNotContainsString('${', $xml, "{$code} {$type}");
                        $texte = self::texte($xml);
                        $this->assertDoesNotMatchRegularExpression('/par son (Directrice|Gérante)/u', $texte);
                        if ($type === 'acte_principal') {
                            $this->assertSame(
                                ['date_acte_lettres'],
                                Dossier::latest('id')->first()->documents()->where('categorie', $type)->first()->versionActuelle->champs_vides,
                                "{$code} : tout est renseigné, sauf la date de l'acte.",
                            );
                        }
                    }
                }
            }
        }
    }

    public function test_les_mots_accordes_d_un_contrat_sans_titre(): void
    {
        $texte = self::texte($this->produire($this->dossier('VTE-SAN', self::vendeur() + self::acheteuse() + self::BIEN))['acte_principal']);

        foreach ([
            'Fils de Monsieur', 'Fille de Monsieur', 'titulaire du passeport numéro ZZ0001, délivré le',
            'titulaire de la carte d’identité CEDEAO numéro ZZ0001, délivrée le',
            'Célibataire, ainsi déclaré sous sa seule responsabilité.',
            'Mariée sous le régime de la séparation des biens, ainsi déclarée sous sa seule responsabilité.',
            'A ce, présent ;', 'A ce, présente ;', 'Ci-après dénommé "LE VENDEUR"', 'Ci-après dénommée "L\'ACQUEREUR"',
            'à usage d’habitation', 'moyennant le prix d’UN MILLIARD CENT CINQUANTE MILLIONS (1.150.000.000)',
        ] as $attendu) {
            $this->assertStringContainsString($attendu, $texte);
        }
    }

    public function test_deux_vendeurs_et_une_societe_representee(): void
    {
        $dossier = $this->dossier('VTE-SAN', self::vendeur() + self::societe('acq', 'ZZ FICTIVE & FILS SA', 'Mme', 'Directrice Générale')
            + ['co_vendeurs' => [self::personne('', 'Mme', 'Zz SECONDE')]] + self::BIEN);
        $texte = self::texte($this->produire($dossier, true)['acte_principal']);

        $this->assertMatchesRegularExpression('/1°\) Monsieur Zz VENDEUR.*2°\) Madame Zz SECONDE.*Née à.*Ci-après dénommés "LE VENDEUR".*3°\) LA SOCIETE ZZ FICTIVE & FILS SA/su', $texte);
        $this->assertStringContainsString('Représentée par sa Directrice Générale, Madame Zz REPRESENTANT', $texte);
        $this->assertStringContainsString('Monsieur Zz VENDEUR et Madame Zz SECONDE, vendent en s’obligeant', $texte);
        $quittance = $dossier->documents()->where('categorie', 'quittance')->first();
        $this->assertStringContainsString('LESQUELS reconnaissent avoir reçu', self::texte(self::partie(Storage::disk('public')->path($quittance->versionActuelle->chemin_fichier), 'word/document.xml')));
    }

    public function test_un_vendeur_represente_garde_le_nom_de_son_mandataire(): void
    {
        $texte = self::texte($this->produire($this->dossier('VTE-SAN', self::vendeur([
            'est_represente' => '1', 'comparution' => 'ici représenté par Monsieur Zz MANDATAIRE, en vertu d\'une procuration, laquelle demeurera annexée aux présentes après mention.',
        ]) + self::acheteuse(['est_represente' => true, 'repr_civilite' => 'M.', 'repr_prenom_nom' => 'Zz TUTEUR']) + self::BIEN))['acte_principal']);

        $this->assertStringContainsString("A ce, représenté par Monsieur Zz MANDATAIRE, en vertu d'une procuration, laquelle demeurera annexée aux présentes après mention ;", $texte);
        $this->assertStringContainsString('A ce, représentée par Monsieur Zz TUTEUR ;', $texte);
    }

    public function test_la_clause_de_faveur_ne_reste_que_pour_le_cas_qu_elle_decrit(): void
    {
        foreach (['Bâtiment à démolir pour reconstruire' => true, 'Tarif normal' => false, 'Achat par une entreprise industrielle pour son exploitation' => false] as $regime => $reste) {
            $texte = self::texte($this->produire($this->dossier('VTE-SAN', self::vendeur() + self::acheteuse() + ['fiscalite.regime' => $regime] + self::BIEN))['acte_principal']);
            foreach (['BENEFICE DE L’ARTICLE 534', 'destiné à être démolis', 'tarif de faveur'] as $mot) {
                $this->assertSame($reste, str_contains($texte, $mot), "{$regime} : {$mot}");
            }
            $this->assertStringContainsString('DETERMINATION DE LA PLUS VALUE IMMOBILIERE', $texte);
        }
    }

    public function test_au_tarif_normal_le_contrat_avec_titre_perd_aussi_sa_clause(): void
    {
        $contrat = fn (array $plus) => $this->produire($this->dossier('VTE-IMM', $plus + self::vendeur() + self::acheteuse() + self::BIEN))['acte_principal'];

        $this->assertStringContainsString('534', self::texte($contrat([])));
        $this->assertStringNotContainsString('534', self::texte($contrat(['fiscalite.regime' => 'Tarif normal'])));
        $this->assertFalse(JournalActivite::where('action', 'like', '%relisez-le%')->exists());
    }

    public function test_les_biens_d_une_vente_de_meubles_se_repetent_et_les_accessoires_se_retirent(): void
    {
        foreach ([1, 10] as $n) {
            $articles = array_map(fn (int $i) => ['quantite' => '01', 'quantite_lettres' => 'UNE', 'designation' => "MACHINE {$i}"], range(1, $n));
            $texte = self::texte($this->produire($this->dossier('VTE-MEU', ['articles' => $articles] + self::vendeur() + self::acheteuse() + self::BIEN))['acte_principal']);
            $this->assertSame($n, substr_count($texte, 'UNE (01) MACHINE'));
            $this->assertStringContainsString('ET LEURS ACCESSOIRES.', $texte);
            $this->assertStringContainsString('et leurs accessoires.)', $texte);
        }
        $sans = self::texte($this->produire($this->dossier('VTE-MEU', ['bien.accessoires' => '0'] + self::vendeur() + self::acheteuse() + self::BIEN))['acte_principal']);
        $this->assertStringNotContainsStringIgnoringCase('leurs accessoires', $sans);
        $this->assertStringContainsString('(Une scie circulaire et deux raboteuses.)', $sans);
    }

    public function test_l_acte_porte_la_date_de_la_vente_et_non_celle_de_la_generation(): void
    {
        Carbon::setTestNow('2026-12-29 10:00:00');
        $contrat = fn (Dossier $d) => self::texte($this->produire($d, true)['acte_principal']);
        $donnees = self::vendeur() + self::acheteuse() + self::BIEN;

        $this->assertStringContainsString('LE ………………… ;', $contrat($this->dossier('VTE-SAN', $donnees)));

        $fixee = $this->dossier('VTE-SAN', ['vente.date_acte' => '14/01/2027'] + $donnees);
        $texte = $contrat($fixee);
        $this->assertStringContainsString("L'AN DEUX MILLE VINGT-SEPT ;", $texte);
        $this->assertStringContainsString('LE QUATORZE JANVIER ;', $texte);

        // Signé un autre jour : la signature l'emporte.
        $fixee->update(['date_signature_client' => '2027-01-15', 'date_signature_notaire' => '2027-01-20']);
        app(ActesGeneratorService::class)->regenererDocument($fixee->documents()->where('categorie', 'acte_principal')->first()->load('documentable'));
        $acte = $fixee->documents()->where('categorie', 'acte_principal')->first()->load('versionActuelle');
        $this->assertStringContainsString('LE VINGT JANVIER ;', self::texte(self::partie(Storage::disk('public')->path($acte->versionActuelle->chemin_fichier), 'word/document.xml')));
        Carbon::setTestNow();
    }

    public function test_la_mise_en_forme_reste_celle_du_modele(): void
    {
        // Sans exposant ni personne ajoutée, rien d'autre que le texte des balises ne doit changer.
        $societe = self::societe('acq', 'ZZ FICTIVE SA', 'M.', 'Gérant', ['siege_adresse' => 'Avenue fictive']);
        foreach ([['VTE-SAN', self::acheteuse()], ['VTE-SAN', $societe], ['VTE-IMM', self::acheteuse()]] as [$code, $acquereur]) {
            // Occupé : un bien libre perd, à dessein, la phrase qui suit un délai sans objet.
            $occupe = ['bien.occupe' => true, 'bien.occupation_issue' => 'Le locataire part'];
            $dossier = $this->dossier($code, $occupe + self::vendeur() + $acquereur + self::BIEN);
            foreach ($this->produire($dossier) as $type => $xml) {
                $modele = $this->modele($type, $dossier);
                $acte = Storage::disk('public')->path($dossier->documents()->where('categorie', $type)->first()->versionActuelle->chemin_fichier);
                // Un seul acompte : la ligne des suivants, avec ses deux marqueurs, s'en va entière.
                $attendu = preg_replace('#<w:p[ >](?:(?!</w:p>).)*versements_suivants(?:(?!</w:p>).)*</w:p>#s', '', self::partie($modele, 'word/document.xml'));
                $this->assertSame(self::ossature($attendu), self::ossature($xml), "{$code} {$type}");
                foreach (['word/styles.xml', 'word/numbering.xml', 'word/header1.xml', 'word/footer1.xml', 'word/header2.xml', 'word/footer2.xml'] as $partie) {
                    $this->assertSame(self::partie($modele, $partie), self::partie($acte, $partie), "{$code} {$type} {$partie}");
                }
            }
        }
    }

    public function test_les_exposants_du_siege(): void
    {
        $xml = $this->produire($this->dossier('VTE-SAN', self::vendeur() + self::societe('acq', 'ZZ FICTIVE SA', 'M.', 'Gérant', ['siege_adresse' => '7ème Avenue & 1er étage']) + self::BIEN))['acte_principal'];

        $this->assertStringContainsString('7ème Avenue & 1er étage', self::texte($xml));
        foreach (['ème', 'er'] as $exposant) {
            $this->assertMatchesRegularExpression('#<w:vertAlign w:val="superscript"/>(?:(?!</w:r>).)*<w:t[^>]*>' . $exposant . '</w:t>#su', $xml);
        }
    }

    public function test_presque_vide_les_actes_sortent_en_pointilles_et_la_liste_est_connue_avant(): void
    {
        foreach (['VTE-SAN', 'VTE-IMM', 'VTE-MEU'] as $code) {
            $dossier = $this->dossier($code, ['pp.prenom_nom' => 'Zz SEUL', 'pp.civilite' => '', 'bien.lot' => null]);

            $reponse = $this->actingAs($this->admin)->getJson("/dossiers/{$dossier->reference}/champs-manquants")->assertOk()->json('actes');
            $this->assertSame(0, $dossier->documents()->count(), 'Lire la liste ne produit rien.');
            $annonces = collect($reponse)->pluck('champs', 'nom');

            foreach ($this->produire($dossier) as $xml) {
                $this->assertStringNotContainsString('${', $xml);
                $this->assertStringContainsString('…………', self::texte($xml));
            }
            foreach ($dossier->documents()->get() as $d) {
                $this->assertNotEmpty($annonces[$d->nom]);
                $this->assertEqualsCanonicalizing($annonces[$d->nom], $d->versionActuelle->champs_vides, "{$code} {$d->nom}");
            }
        }
        $sarl = $this->dossier('SOC-SARL', []);
        $this->actingAs($this->admin)->getJson("/dossiers/{$sarl->reference}/champs-manquants")->assertNotFound();
    }

    public function test_un_modele_reecrit_sans_la_clause_est_signale(): void
    {
        $dossier = $this->dossier('VTE-MEU', ['bien.accessoires' => false] + self::vendeur() + self::acheteuse() + self::BIEN);
        $modele = ModeleActe::where('type_document', 'acte_principal')->get()->first(fn ($m) => str_contains($m->chemin_fichier, 'meu-contrat-personne-personne'));
        $zip = new \ZipArchive();
        $zip->open(Storage::disk('local')->path($modele->chemin_fichier));
        $zip->addFromString('word/document.xml', str_replace('ET LEURS ACCESSOIRES', 'AVEC ACCESSOIRES', $zip->getFromName('word/document.xml')));
        $zip->close();
        $this->produire($dossier);

        $this->assertTrue(JournalActivite::where('action', 'like', '%relisez-le%ET LEURS ACCESSOIRES%')->exists());
    }

    public function test_les_modeles_avec_titre_foncier_se_remplissent(): void
    {
        $titre = [
            'bien.titre_foncier_numero' => '0001', 'bien.titre_foncier_date' => '03/04/2010', 'bien.titre_foncier_volume' => '5', 'bien.titre_foncier_folio' => '9',
            'bien.livre_foncier_ville' => 'Zzville', 'bien.pcp' => 'PCP-0', 'bien.origine_acte_nature' => 'acte fictif', 'bien.origine_acte_date' => '01/01/2011',
            'bien.origine_depot_notaire' => 'déposé chez Maître Zz', 'bien.origine_bordereau' => '77', 'bien.liberation_date' => '01/06/2027',
            'bien.occupe' => true, 'bien.occupation_issue' => 'Le locataire part', 'bien.occupant_nom' => 'Zz LOCATAIRE', 'bien.quartier' => 'Zzq', 'bien.commune' => 'Zzc',
            'bien.preavis_debut' => '01/02/2027', 'bien.preavis_duree_chiffres' => '3', 'bien.preavis_fin' => '01/05/2027',
            'echeancier' => [['nature' => 'Acompte', 'montant_chiffres' => '150000000'], ['nature' => 'Solde', 'montant_chiffres' => '1000000000']],
            'procuration.par_etude' => true, 'pp.est_represente' => true, 'vente.date_acte' => '14/01/2027',
            'pp.repr_titre_date' => '02/01/2027', 'acq.pv_date' => '10/01/2027', 'acq.pv_heure' => '10:00',
            'acq.pv_associes' => [['nom' => 'Zz ASSOCIE', 'parts' => '60'], ['nom' => 'Zz ASSOCIEE', 'parts' => '40']],
        ];
        foreach (self::personne('', 'M.', 'Zz MANDATAIRE') as $cle => $valeur) {
            $titre["pp.repr_{$cle}"] = $valeur;
        }
        $dossier = $this->dossier('VTE-IMM', $titre + self::personne('pp', 'Mme', 'Zz VENDEUSE') + self::acheteuse() + self::BIEN);
        $dossier->update(['documents_choisis' => ['pv_societe' => true, 'bordereau' => true, 'notification_locataire' => true, 'engagement_liberation' => true]]);
        $actes = array_map(self::texte(...), $this->produire($dossier->fresh(), true));

        if ($sortie = getenv('RELIRE')) {
            foreach ($dossier->documents()->get() as $d) {
                file_put_contents("{$sortie}/nouv-" . \Illuminate\Support\Str::slug($d->nom) . '.txt', self::texte(self::partie(Storage::disk('public')->path($d->versionActuelle->chemin_fichier), 'word/document.xml')));
            }
        }
        foreach ($actes as $type => $texte) {
            $this->assertStringNotContainsString('${', $texte, $type);
        }
        foreach (['Ci-après dénommée "LE VENDEUR"', 'Célibataire, ainsi déclarée', 'Volume numéro 5, Folio 9', 'CENT CINQUANTE MILLIONS (150.000.000) Francs Guinéens, à la signature', 'UN MILLIARD (1.000.000.000)'] as $attendu) {
            $this->assertStringContainsString($attendu, $actes['acte_principal']);
        }
        $this->assertStringContainsString('LAQUELLE', $actes['procuration']);
        $this->assertStringContainsString('LE DEUX JANVIER ;', $actes['procuration'], 'La procuration a sa propre date.');
        $this->assertStringContainsString('- Zz ASSOCIE, titulaire de soixante (60) parts sociales', $actes['pv_societe']);
        $this->assertStringContainsString('- Zz ASSOCIEE, titulaire de quarante (40) parts sociales', $actes['pv_societe']);
    }
}
