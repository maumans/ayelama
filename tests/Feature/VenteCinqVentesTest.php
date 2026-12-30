<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Bareme;
use App\Models\Client;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\FactureVenteService;
use App\Support\DocumentsVente;
use App\Support\SuiviPrixVente;
use Database\Seeders\BaremeSeeder;
use Database\Seeders\ModelesVenteSeeder;
use Database\Seeders\ReglesGestionHonorairesSeeder;
use Database\Seeders\TypeActeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\StockageIsole;
use Tests\TestCase;

/**
 * Les cinq ventes du test final (corrections du 2026-12-29), par les écrans : de la création à
 * l'archivage. Personnes, sociétés et biens inventés.
 *
 * `VENTES_SORTIE=<dossier>` y copie les actes et les factures, pour les ouvrir dans Word et Excel.
 */
class VenteCinqVentesTest extends TestCase
{
    use RefreshDatabase, StockageIsole;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 10:00');
        config(['actes.conversion_pdf.pages_a_la_generation' => false, 'actes.conversion_pdf.binaire' => '']);
        $this->isolerLeStockage();
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur, RoleUtilisateur::Notaire, RoleUtilisateur::Reviseur]);
        $this->admin->forceFill(['initiales' => 'ZZ'])->save();
        $this->seed(TypeActeSeeder::class);
        Bareme::query()->delete();
        $this->seed(BaremeSeeder::class);
        $this->seed(ReglesGestionHonorairesSeeder::class);
        ModeleActe::query()->delete();
        (new ModelesVenteSeeder)->run();
        $this->actingAs($this->admin);
    }

    private static function personne(string $civilite, string $nom, array $plus = []): array
    {
        return $plus + ['civilite' => $civilite, 'prenom_nom' => $nom, 'pere_nom' => 'Zz PERE', 'mere_nom' => 'Zz MERE', 'ne_a' => 'Zzville',
            'date_naissance' => '15/03/1985', 'nationalite' => 'Guinéenne', 'situation_matrimoniale' => 'Célibataire', 'demeurant_ville' => 'Zzville',
            'commune' => 'Zzcommune', 'quartier' => 'Zzquartier', 'pays' => 'Guinée', 'piece_type' => 'Passeport', 'piece_numero' => 'ZZ0001',
            'piece_delivree_le' => '01/02/2022', 'piece_delivree_a' => 'Zzville', 'piece_autorite' => 'l’autorité fictive', 'piece_expire_le' => '01/02/2032',
            'circonscription' => 'Zzcirconscription', 'origine_fonds' => 'fonds fictifs'];
    }

    private static function cles(string $prefixe, array $valeurs): array
    {
        return collect($valeurs)->mapWithKeys(fn ($v, $k) => ["{$prefixe}{$k}" => $v])->all();
    }

    /** Une partie : ses réponses et ce que le formulaire envoie. `$representant` = [identité, qualité, motif]. */
    private static function partie(string $prefixe, string $role, array $identite, bool $societe = false, ?array $representant = null, array $repr = []): array
    {
        $donnees = self::cles("{$prefixe}.", $identite + ['type_personne' => $societe ? 'Personne morale' : 'Personne physique', 'est_represente' => $representant !== null]);
        $parties = [['nom' => $identite[$societe ? 'denomination' : 'prenom_nom'], 'role' => $role, 'type_personne' => $societe ? 'morale' : 'physique',
            'donnees_prefixe' => $prefixe, 'cle_locale' => $prefixe]];
        if ($representant) {
            [$qui, $qualite, $motif] = $representant;
            $donnees += self::cles("{$prefixe}.repr_", $qui + ['qualite' => $qualite]) + self::cles("{$prefixe}.repr_", $repr);
            $parties[0] += ['represente_par_cle' => "{$prefixe}-r", 'representation_motif' => $motif, 'representation_qualite' => $qualite]
                + (isset($repr['titre_date']) ? ['representation_titre_forme' => \App\Enums\FormeTitreRepresentation::cases()[0]->value, 'representation_titre_date' => '2027-02-01'] : []);
            $parties[] = ['nom' => $qui['prenom_nom'], 'role' => 'mandataire', 'cle_locale' => "{$prefixe}-r", 'cni' => $qui['piece_numero'], 'adresse' => 'Zzquartier, Zzcommune, Zzville'];
        }

        return [$donnees, $parties];
    }

    private static function societe(string $nom): array
    {
        return ['denomination' => $nom, 'forme' => 'SARL', 'sigle' => 'ZZ', 'capital_chiffres' => '10000000', 'siege_ville' => 'Zzville', 'siege_pays' => 'Guinée',
            'siege_quartier' => 'Zzquartier', 'siege_commune' => 'Zzcommune', 'siege_adresse' => 'Avenue fictive', 'rccm' => 'ZZ.0001', 'rccm_date' => '27/02/2026', 'origine_fonds' => 'fonds fictifs'];
    }

    private const BIEN = [
        'bien.parcelle_numero' => '12', 'bien.lot' => '7', 'bien.lieu_de' => 'Zzlieu', 'bien.prefecture' => 'Zzprefecture', 'bien.ville' => 'Zzville',
        'bien.quartier' => 'Zzq', 'bien.commune' => 'Zzc', 'bien.nature_terrain' => 'un terrain fictif', 'bien.usage' => 'Habitation', 'bien.superficie' => '500',
        'bien.origine_mode' => 'Achat', 'bien.ancien_proprietaire_civilite' => 'Madame', 'bien.ancien_proprietaire_nom' => 'Zz ANCIENNE',
        'bien.autorisation_occuper' => 'attestation fictive', 'bien.autorisation_date' => '05/05/2015', 'bien.plan_auteur' => 'cadastre', 'bien.plan_date' => '10/01/2020',
        'bien.prix_vente_chiffres' => '900000000', 'bien.preavis_duree_chiffres' => '3', 'bien.liberation_date' => '01/06/2027', 'vente.date_acte' => '10/03/2027',
        'bien.occupe' => false, 'bien.nature_batiment' => 'un bâtiment fictif', 'bien.batiment' => 'un bâtiment fictif',
    ];

    private const TITRE = [
        'bien.pcp' => 'PCP-0', 'bien.titre_foncier_numero' => '0001', 'bien.titre_foncier_date' => '03/04/2010', 'bien.titre_foncier_volume' => '5',
        'bien.titre_foncier_folio' => '9', 'bien.livre_foncier_ville' => 'Zzville', 'bien.origine_acte_nature' => 'acte fictif', 'bien.origine_acte_date' => '01/01/2011',
        'bien.origine_depot_notaire' => 'déposé chez Maître Zz', 'bien.origine_bordereau' => '77',
        'echeancier' => [
            ['nature' => 'Acompte', 'montant_chiffres' => '300000000'],
            ['nature' => 'Acompte', 'montant_chiffres' => '200000000', 'date_limite' => '03/04/2027', 'condition' => 'à la remise des clés'],
            ['nature' => 'Solde', 'montant_chiffres' => '400000000', 'date_limite' => '02/06/2027'],
        ],
        'acq.pv_date' => '10/01/2027', 'acq.pv_heure' => '10:00', 'acq.pv_associes' => [['nom' => 'Zz ASSOCIE', 'parts' => '60'], ['nom' => 'Zz ASSOCIEE', 'parts' => '40']],
    ];

    /** @return array<string, array{0: string, 1: array, 2: array, 3: float, 4: array<string, float>, 5: list<string>}> */
    public static function ventes(): array
    {
        $gerante = self::personne('Mme', 'Zz GERANTE');
        $mandataire = self::personne('M.', 'Zz MANDATAIRE', ['nationalite' => 'Sénégalaise', 'piece_numero' => 'ZZ0009']);
        $marie = ['situation_matrimoniale' => 'Marié(e)', 'regime_matrimonial' => 'Séparation de biens'];
        $procuration = ['titre_date' => '01/02/2027'];
        $immeuble = ['virement' => 500_000, 'enquete' => 2_500_000, 'timbres' => 20_000, 'consentement' => 1_000_000, 'roles' => 50_000, 'debours' => 2_000_000];
        $cinq = 45_000_000.0;

        return [
            '1 titre foncier, personne à personne' => ['VTE-IMM', self::partie('pp', 'vendeur', self::personne('Mme', 'Zz VENDEUSE', $marie)),
                self::partie('acq', 'acheteur', self::personne('M.', 'Zz ACHETEUR')), ['fiscalite.regime' => DocumentsVente::TARIF_NORMAL] + self::BIEN + self::TITRE,
                ['honoraires' => $cinq, 'enregistrement' => $cinq] + $immeuble,
                ['Madame Zz VENDEUSE, demeurant', 'Mariée sous le régime de la séparation des biens, ainsi déclarée', 'Fils de Monsieur Zz PERE', '3. Le solde soit le montant de QUATRE CENTS MILLIONS']],
            '2 titre foncier, vendeur représenté, société' => ['VTE-IMM', self::partie('pp', 'vendeur', self::personne('M.', 'Zz VENDEUR'), false, [$mandataire, 'mandataire', 'procuration'], $procuration),
                self::partie('acq', 'acheteur', self::societe('ZZ ACHETANTE'), true, [$gerante, 'Gérante', 'organique']), self::BIEN + self::TITRE + ['fiscalite.regime' => DocumentsVente::TARIF_NORMAL],
                ['honoraires' => $cinq, 'enregistrement' => $cinq] + $immeuble,
                ['LA SOCIETE ZZ ACHETANTE', 'Représentée par sa Gérante, Madame Zz GERANTE', 'Zz MANDATAIRE', 'Célibataire, ainsi déclaré sous']],
            '3 sans titre, société à personne, 2 %' => ['VTE-SAN', self::partie('pp', 'vendeur', self::societe('ZZ VENDANTE'), true, [$gerante, 'Gérante', 'organique']),
                self::partie('acq', 'acheteur', self::personne('Mme', 'Zz ACHETEUSE')), ['fiscalite.regime' => DocumentsVente::FAVEURS[0]] + self::BIEN,
                ['honoraires' => $cinq, 'enregistrement' => 18_000_000.0] + $immeuble,
                ['LA SOCIETE ZZ VENDANTE', 'Représentée par sa Gérante, Madame Zz GERANTE', 'Madame Zz ACHETEUSE']],
            '4 sans titre, personne à société, 5 %' => ['VTE-SAN', self::partie('pp', 'vendeur', self::personne('M.', 'Zz VENDEUR')),
                self::partie('acq', 'acheteur', self::societe('ZZ ACHETANTE'), true, [$gerante, 'Gérante', 'organique']), ['fiscalite.regime' => DocumentsVente::TARIF_NORMAL] + self::BIEN,
                ['honoraires' => $cinq, 'enregistrement' => $cinq] + $immeuble,
                ['Monsieur Zz VENDEUR', 'LA SOCIETE ZZ ACHETANTE']],
            '5 meubles, personne à personne' => ['VTE-MEU', self::partie('pp', 'vendeur', self::personne('M.', 'Zz VENDEUR')), self::partie('acq', 'acheteur', self::personne('Mme', 'Zz ACHETEUSE')),
                ['articles' => [['quantite' => '01', 'quantite_lettres' => 'UNE', 'designation' => 'MACHINE FICTIVE']], 'bien.accessoires' => true, 'bien.nature' => 'outils de menuiserie', 'bien.nom_pluriel' => 'outils',
                    'bien.intitule' => 'MATERIELS FICTIFS', 'bien.origine_propriete' => 'les avoir acquis de Zz ANCIENNE', 'bien.prix_vente_chiffres' => '900000000', 'vente.date_acte' => '10/03/2027'],
                ['honoraires' => $cinq, 'enregistrement' => 100_000.0, 'timbres' => 20_000, 'roles' => 50_000],
                ['MACHINE FICTIVE', 'Ci-après dénommée : « LE CLIENT']],
        ];
    }

    private static function texte(string $chemin): string
    {
        $zip = new \ZipArchive;
        self::assertTrue($zip->open($chemin), $chemin);
        $texte = strip_tags(str_replace('</w:p>', "\n", $zip->getFromName('word/document.xml')));
        $zip->close();

        return str_replace(["\u{A0}", "\u{202F}"], ' ', html_entity_decode($texte, ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }

    private function avancer(Dossier $dossier, EtapeDossier $attendue): void
    {
        $this->post("/dossiers/{$dossier->reference}/avancer")->assertSessionHasNoErrors();
        $this->assertSame($attendue, $dossier->fresh()->etape);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ventes')]
    public function test_une_vente_de_la_creation_a_l_archivage(string $code, array $vendeur, array $acheteur, array $bien, array $note, array $attendus): void
    {
        $pdf = fn () => UploadedFile::fake()->create('fictif.pdf', 10, 'application/pdf');
        $client = Client::create(['type' => 'physique', 'nom_famille' => 'ZZDEMANDEUR', 'prenoms' => 'Fictif']);
        $this->post('/dossiers', ['type_acte_id' => TypeActe::where('code', $code)->value('id'), 'objet' => 'Vente fictive de test', 'notaire_id' => $this->admin->id,
            'reviseur_id' => $this->admin->id, 'client_principal_id' => $client->id, 'donnees' => $vendeur[0] + $acheteur[0] + $bien, 'parties' => [...$vendeur[1], ...$acheteur[1]]])
            ->assertSessionHasNoErrors();
        $dossier = Dossier::latest('id')->firstOrFail();

        // ── Initialisation : pièces et accord
        foreach ($dossier->parties as $partie) {
            foreach ($partie->piecesChecklist() as $piece) {
                if (! $piece['est_fourni']) {
                    $this->post("/parties/{$partie->id}/pieces/{$piece['categorie']}/televerser", ['fichier' => $pdf()])->assertSessionHasNoErrors();
                }
            }
        }
        $this->post("/dossiers/{$dossier->reference}/accord-client", ['fichier' => $pdf()])->assertSessionHasNoErrors();
        $this->avancer($dossier, EtapeDossier::Edition);

        // ── Actes
        $aLire = $dossier->documents()->with('versionActuelle')->where('categorie', '!=', 'accord_client')->get();
        $this->assertTrue($aLire->contains('categorie', 'acte_principal') && $aLire->contains('categorie', 'page_garde'));
        $contrat = null;
        foreach ($aLire as $document) {
            $texte = self::texte(Storage::disk('public')->path($document->versionActuelle->chemin_fichier));
            $this->assertStringNotContainsString('${', $texte, $document->nom);
            // Le nombre de pages demande LibreOffice : hors de ce test.
            $vides = array_diff($document->versionActuelle->champs_vides ?? [], ['acte.nb_pages', 'acte.nb_pages_lettres']);
            $this->assertSame([], array_values($vides), $document->nom);
            $contrat ??= $document->categorie === 'acte_principal' ? $texte : null;
        }
        foreach ($attendus as $attendu) {
            $this->assertStringContainsString($attendu, $contrat);
        }

        // ── Note de frais
        $facture = $dossier->factures()->sole();
        $facture->definirPages(10);
        $facture->refresh();
        $this->assertEquals($note, $facture->lignes->mapWithKeys(fn ($l) => [$l->cle => $l->total()])->all());
        $this->assertEquals(array_sum($note), $facture->total_chiffres);

        // ── Certification — cas 2 : le certificateur change en cours de route (test du 2026-12-30)
        $complet = str_starts_with($this->dataName(), '2');
        $this->avancer($dossier, EtapeDossier::Revision);
        if ($complet) {
            $autre = User::factory()->create(['actif' => true, 'name' => 'Zz CERTIFICATRICE']);
            $autre->syncRoles([RoleUtilisateur::Reviseur]);
            $this->patch("/dossiers/{$dossier->reference}", ['reviseur_id' => $autre->id])->assertSessionHasNoErrors();
            $this->actingAs($autre);
        }
        $points = $dossier->fresh()->revision->documentsACertifier()->pluck('id')->mapWithKeys(fn ($id) => [$id => ['etat' => 'ok']])->all();
        $this->put("/dossiers/{$dossier->reference}/revision", ['points' => $points])->assertSessionHasNoErrors();
        $this->post("/dossiers/{$dossier->reference}/revision/valider")->assertSessionHasNoErrors();
        $this->assertSame(EtapeDossier::Signature, $dossier->fresh()->etape);
        $this->assertSame($complet ? 'Zz CERTIFICATRICE' : $this->admin->name, $dossier->fresh()->revision->reviseur->name);
        $this->actingAs($this->admin);

        // ── Signature
        $signataires = array_fill_keys(array_column(\App\Support\SignaturesVente::pourEcran($dossier->fresh()), 'id'), '2027-03-10');
        $this->patch("/dossiers/{$dossier->reference}/signatures", ['date_signature_notaire' => '2027-03-10', 'signataires' => $signataires])->assertSessionHasNoErrors();
        $this->avancer($dossier, EtapeDossier::Formalites);

        // ── Prix et quittances
        $versements = $code === 'VTE-IMM' ? [['Acompte', 300_000_000], ['Acompte', 200_000_000], ['Solde', 400_000_000]] : [['Solde', 900_000_000]];
        if ($complet) {
            \App\Models\Setting::set('vente_quittance_virement', 'par texte fictif de virement sur [banque]');
        }
        foreach ($versements as $i => [$nature, $montant]) {
            $this->post("/dossiers/{$dossier->reference}/versements-prix", ['nature' => $nature, 'montant' => $montant, 'date_versement' => '2027-03-10']
                + ($complet && $i === 0 ? ['moyen' => 'virement', 'banque' => 'ZZ BANQUE'] : ['moyen' => 'cheque', 'cheque_numero' => 'CHQ-1']))->assertSessionHasNoErrors();
        }
        foreach (SuiviPrixVente::pourEcran($dossier->fresh())['versements'] as $versement) {
            foreach (array_slice($versement['modeles'], 0, 1) as $modele) {
                $this->post("/dossiers/{$dossier->reference}/quittances", ['modele_acte_id' => $modele['id'], 'versement_id' => $versement['id']])->assertSessionHasNoErrors();
            }
        }
        $quittances = $dossier->documents()->with('versionActuelle')->where('categorie', 'quittance')->get();
        $this->assertCount(['VTE-IMM' => 3, 'VTE-SAN' => 1, 'VTE-MEU' => 0][$code], $quittances);
        foreach ($quittances as $quittance) {
            $this->assertSame([], $quittance->versionActuelle->champs_vides ?? [], $quittance->nom);
        }

        if ($complet) {
            $textes = $quittances->map(fn ($q) => self::texte(Storage::disk('public')->path($q->versionActuelle->chemin_fichier)));
            foreach ($textes as $texte) {
                $this->assertMatchesRegularExpression('/A ce, représenté par [^\n]*Zz MANDATAIRE/u', $texte);
            }
            $this->assertStringContainsString('par texte fictif de virement sur ZZ BANQUE', $textes[0]);
            $this->assertStringNotContainsStringIgnoringCase('chèque', $textes[0]);
            $this->assertStringContainsString('par chèque numéro CHQ-1', $textes[1]);
        }

        // ── Formalités
        $formalites = $dossier->formalites()->get();
        $this->assertNotContains('Enregistrement APIP', $formalites->pluck('libelle'));
        foreach ($formalites as $formalite) {
            $this->post("/formalites/{$formalite->id}/deposer", ['date_depot' => '2027-03-10'])->assertSessionHasNoErrors();
            foreach ($formalite->pieces as $piece) {
                $this->post("/formalites/pieces/{$piece->id}/televerser", ['fichier' => $pdf()])->assertSessionHasNoErrors();
            }
            $this->post("/formalites/{$formalite->id}/retour", ['resultat' => 'recu', 'date_retour' => '2027-03-10'])->assertSessionHasNoErrors();
        }
        if ($code === 'VTE-IMM') {
            $this->patch("/dossiers/{$dossier->reference}/depot-foncier", ['bordereau_numero' => 'B-1', 'registre_numero' => 'R-1', 'registre_date' => '2027-03-10'])->assertSessionHasNoErrors();
            $bordereau = $dossier->documents()->with('versionActuelle')->where('categorie', 'bordereau')->sole();
            $this->assertSame([], $bordereau->versionActuelle->champs_vides ?? []);
        }

        if ($sortie = getenv('VENTES_SORTIE')) {
            $dans = $sortie . '/' . mb_substr($this->dataName(), 0, 1);
            File::ensureDirectoryExists($dans);
            foreach ($dossier->documents()->with('versionActuelle')->get()->filter(fn ($d) => str_ends_with((string) $d->versionActuelle?->chemin_fichier, '.docx')) as $d) {
                copy(Storage::disk('public')->path($d->versionActuelle->chemin_fichier), "{$dans}/{$d->categorie}-{$d->id}.docx");
            }
            file_put_contents("{$dans}/facture.xlsx", app(FactureVenteService::class)->classeur($facture->fresh()));
        }

        // ── Expédition et archivage — les deux lettres n'ont pas de modèle : aucun courrier
        foreach ($complet ? ['Transmission vente bien immeuble', 'Réquisition conservation foncière'] : [] as $nom) {
            \App\Models\ModeleCourrier::create(['nom' => $nom, 'type_document' => 'lettre', 'chemin_fichier' => 'courrier/' . \Illuminate\Support\Str::slug($nom) . '.docx', 'version' => 1, 'est_actif' => true, 'applicable_tous' => true]);
        }
        $this->avancer($dossier, EtapeDossier::Expedition);
        $this->assertSame(0, \App\Models\Courrier::count());
        $this->avancer($dossier, EtapeDossier::Cloture);
    }
}
