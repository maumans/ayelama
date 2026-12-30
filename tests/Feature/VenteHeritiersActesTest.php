<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\VarianteVente;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Services\ActesGeneratorService;
use App\Support\DocumentsVente;
use App\Support\SuccessionVente;
use App\Support\VariantesTypeActe;
use Database\Seeders\ModelesVenteSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\Concerns\StockageIsole;
use Tests\Concerns\VenteParHeritiers;
use Tests\TestCase;

/** Vente par des héritiers, lot 3 : quels actes, de quels modèles, et ce qui n'est jamais refait. */
class VenteHeritiersActesTest extends TestCase
{
    use RefreshDatabase, StockageIsole, VenteParHeritiers;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 10:00');
        $this->preparerEtude();
        (new ModelesVenteSeeder)->run();
    }

    private static function donnees(array $plus = []): array
    {
        return self::succession([self::heritier('Zz CHEF', ['administrateur' => true, 'present' => true])], [], $plus);
    }

    /** @return array<string, string> type ⇒ nom */
    private function actes(Dossier $dossier): array
    {
        return $dossier->documents()->where('categorie', '!=', 'accord_client')->orderBy('categorie')->pluck('nom', 'categorie')->all();
    }

    public function test_les_actes_attendus_attendent_leur_modele(): void
    {
        foreach (['VTE-IMM' => 'avec titre foncier', 'VTE-SAN' => 'sans titre foncier'] as $code => $titre) {
            foreach (['Personne physique' => 'acheteur personne', 'Personne morale' => 'acheteur société'] as $nature => $acheteur) {
                $dossier = $this->vendreEtProduire(self::donnees(['acq.type_personne' => $nature, 'acq.denomination' => 'ZZ ACHETANTE']), $code);

                $this->assertSame([
                    'acte_principal'     => "Contrat de vente {$titre} — vendeurs héritiers, {$acheteur}",
                    'feuille_presence'   => 'Feuille de présence du conseil de famille',
                    'page_garde'         => "Page de garde de vente {$titre} — vendeurs héritiers, {$acheteur}",
                    'pv_conseil_famille' => 'Procès-verbal de conseil de famille',
                ], $this->actes($dossier));
                $this->assertTrue($dossier->documents->every->attendSonModele());

                $ecran = DocumentsVente::pourDossier($dossier);
                foreach ($ecran['documents'] as $document) {
                    // Le procès-verbal d'une société acquéreuse n'a pas de modèle de l'étude : comme avant.
                    if ($document['coche'] && $document['type'] !== 'pv_societe') {
                        $this->assertSame('modele_absent', $document['etat'], $document['type']);
                    }
                }
                $this->assertSame(["Quittance de vente {$titre} — vendeurs héritiers, {$acheteur}"], array_column($ecran['quittances'], 'nom'));
                $this->assertTrue($ecran['quittances'][0]['modele_absent']);
            }
        }
    }

    public function test_un_proces_verbal_fourni_n_est_pas_redige(): void
    {
        $dossier = $this->vendreEtProduire(self::donnees(['pvf.origine' => SuccessionVente::PV_FOURNI]));

        $this->assertSame(['acte_principal', 'page_garde'], array_keys($this->actes($dossier)));
    }

    /** Un modèle de l'étude « pour toutes les ventes » date d'avant les héritiers : il présente un vendeur. */
    public function test_aucun_modele_ecrit_pour_un_vendeur_n_est_pris(): void
    {
        $type = TypeActe::where('code', 'VTE-IMM')->sole();
        $poser = function (string $nom, string $role, string $texte, bool $tous = false) use ($type) {
            $modele = ModeleActe::create(['nom' => $nom, 'type_document' => $role, 'chemin_fichier' => 'modeles/essai/' . md5($nom) . '.docx', 'version' => '1', 'est_actif' => true, 'applicable_tous' => $tous]);
            $modele->definirRoles([$role]);
            $tous ?: $modele->rattachements()->create(['type_acte_id' => $type->id, 'variante' => null]);
            $this->poserModele($modele->chemin_fichier, [$texte]);

            return $modele->fresh();
        };
        $heritiers = VarianteVente::HeritiersPersonne->value;

        $this->assertFalse($poser('Zz contrat commun', 'acte_principal', 'sans balise')->applicablePour($type, $heritiers));
        $this->assertFalse($poser('Zz annexe du vendeur', 'annexe', 'par ${pp.prenom_nom}', true)->applicablePour($type, $heritiers));
        $this->assertTrue($poser('Zz annexe du bien', 'annexe', 'lot ${bien.lot}', true)->applicablePour($type, $heritiers));
        $this->assertTrue(ModeleActe::firstWhere('nom', 'Zz contrat commun')->applicablePour($type, 'personne_personne'));

        $noms = $this->actes($this->vendreEtProduire(self::donnees()));
        $this->assertStringContainsString('vendeurs héritiers', $noms['acte_principal']);
        $this->assertStringNotContainsString('vendeur personne', implode(' ', $noms));
        $this->assertSame([], array_filter(VariantesTypeActe::valeurs('VTE-MEU'), fn (string $v) => str_starts_with($v, 'heritiers')));
    }

    public function test_un_proces_verbal_depose_a_la_main_n_est_jamais_remplace(): void
    {
        $donnees = self::donnees();
        $dossier = $this->vendreEtProduire($donnees);
        $dossier->forceFill(['etape' => EtapeDossier::Edition])->save();
        $pv = $dossier->documents()->where('categorie', 'pv_conseil_famille')->sole();

        // Déposé sur la ligne « Modèle à téléverser ».
        $pv->nouvelleVersion(UploadedFile::fake()->create('pv-fictif.docx', 10), 'documents/' . $dossier->reference, ['source' => 'televerse']);
        $this->assertTrue($pv->fresh()->deposeALaMain());
        $version = $pv->fresh()->version_actuelle_id;

        // L'étude charge ensuite son modèle, puis le questionnaire change.
        $this->modeleHeritiers('pv_conseil_famille', ['PV ${succ.defunt_nom}']);
        $this->enregistrer($dossier, ['succ.defunt_nom' => 'Zz AUTRE'] + $donnees);
        app(ActesGeneratorService::class)->produireActes($dossier->fresh());

        $this->assertSame($version, $pv->fresh()->version_actuelle_id);
        $this->assertSame(1, $dossier->documents()->where('categorie', 'pv_conseil_famille')->count());
        $this->assertTrue($pv->fresh()->aVerifier());
    }

    public function test_un_proces_verbal_depose_sous_un_autre_nom_ne_fait_pas_doublon(): void
    {
        $dossier = $this->creerVente(self::donnees(['pvf.origine' => SuccessionVente::PV_FOURNI]));
        $dossier->forceFill(['etape' => EtapeDossier::Edition])->save();
        $this->post("/dossiers/{$dossier->reference}/documents", ['nom' => 'Zz PV signé', 'categorie' => 'pv_conseil_famille', 'fichier' => UploadedFile::fake()->create('pv.pdf', 10, 'application/pdf')])
            ->assertSessionHasNoErrors();

        $dossier = $this->enregistrer($dossier, self::donnees());
        app(ActesGeneratorService::class)->produireActes($dossier);

        $this->assertSame('Zz PV signé', $dossier->documents()->where('categorie', 'pv_conseil_famille')->sole()->nom);
    }

    public function test_passer_d_un_vendeur_a_des_heritiers_retire_l_ancien_texte(): void
    {
        $vendeur = ['pp.type_personne' => 'Personne physique', 'pp.prenom_nom' => 'Zz VENDEUR', 'pp.civilite' => 'M.', 'succ.heritiers' => []] + self::donnees();
        $dossier = $this->vendreEtProduire($vendeur);
        $contrat = $dossier->documents()->where('categorie', 'acte_principal')->sole();
        $this->assertNotNull($contrat->version_actuelle_id);

        $this->enregistrer($dossier, self::donnees());

        $contrat->refresh();
        $this->assertStringContainsString('vendeurs héritiers', $contrat->nom);
        $this->assertTrue($contrat->attendSonModele());
        $this->assertCount(1, $contrat->versions);
        $this->assertSame(0, $dossier->parties()->where('role', 'vendeur')->count());

        // Le modèle arrive : l'acte se produit à sa place.
        $this->modeleHeritiers('acte_principal', ['Vendeur : ${succ.defunt_nom}']);
        app(ActesGeneratorService::class)->produireActes($dossier->fresh());
        $this->assertSame(['Vendeur : Zz DEFUNT'], $this->lignesDe($dossier, 'acte_principal'));
    }

    public function test_le_semis_se_rejoue_et_la_migration_se_defait(): void
    {
        $actifs = fn () => ModeleActe::where('est_actif', true)->orderBy('id')->pluck('nom')->all();
        $avant  = $actifs();
        (new ModelesVenteSeeder)->run();
        $this->assertSame($avant, $actifs());

        $this->modeleHeritiers('pv_conseil_famille', ['PV']);
        $migration = require database_path('migrations/2027_01_08_110000_preparer_les_modeles_de_vente_par_des_heritiers.php');
        $migration->down();
        $this->assertSame(['Procès-verbal de conseil de famille'], ModeleActe::whereIn('nom', array_column(ModelesVenteSeeder::heritiers(), 'nom'))->pluck('nom')->all());
        $migration->up();
        $this->assertCount(count(ModelesVenteSeeder::heritiers()), ModeleActe::whereIn('nom', array_column(ModelesVenteSeeder::heritiers(), 'nom'))->get());
    }
}
