<?php

namespace Tests\Feature;

use App\Enums\MoyenPaiement;
use App\Models\Partie;
use App\Services\CoherenceDonneesService;
use App\Support\SignaturesVente;
use App\Support\SuccessionVente;
use App\Support\SuiviPrixVente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Concerns\StockageIsole;
use Tests\Concerns\VenteParHeritiers;
use Tests\TestCase;

/** Vente par des héritiers, lot 1 : ce que le formulaire demande et ce que le dossier en garde. */
class VenteHeritiersFormulaireTest extends TestCase
{
    use RefreshDatabase, StockageIsole, VenteParHeritiers;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 10:00');
        $this->preparerEtude();
    }

    /** Points 1 à 8 et 11 : champs, visibilité, envoi et réouverture — le schéma est du JavaScript, il s'exécute. */
    public function test_le_formulaire_et_ses_blocages(): void
    {
        $node = (new ExecutableFinder)->find('node') ?? $this->markTestSkipped('Node absent.');
        $outil = new Process([$node, base_path('tools/verifier-sections-questionnaire.mjs')], base_path());
        $outil->setTimeout(120)->run();

        $this->assertTrue($outil->isSuccessful(), $outil->getErrorOutput());
        $this->assertStringContainsString('T. Vente par des héritiers', $outil->getOutput());
    }

    public function test_les_listes_sont_les_memes_des_deux_cotes(): void
    {
        $js = file_get_contents(resource_path('js/data/questionnaires.js'));
        $liste = fn (array $valeurs) => implode(', ', array_map(fn ($v) => str_contains($v, "'") ? "\"{$v}\"" : "'{$v}'", $valeurs));

        foreach ([
            "NATURE_HERITIERS = {$liste([SuccessionVente::NATURE])};",
            "HERITIER_DIRECT = {$liste([SuccessionVente::DIRECT])};",
            "REPRESENTANT_HERITIER = {$liste([SuccessionVente::REPRESENTANT_HERITIER])};",
            "LIENS_HERITIER = [{$liste(SuccessionVente::LIENS)}];",
            "ORIGINES_PV_FAMILLE = [{$liste([SuccessionVente::PV_ETUDE, SuccessionVente::PV_FOURNI])}];",
            "MODES_PAIEMENT_PRIX = [{$liste(array_map(fn (MoyenPaiement $m) => $m->label(), MoyenPaiement::cases()))}];",
        ] as $attendu) {
            $this->assertStringContainsString($attendu, $js);
        }
        $this->assertStringContainsString("\"Carte d'électeur\"", $js);
    }

    public function test_quatorze_heritiers_deviennent_quatorze_parties_reliees(): void
    {
        $liste = array_map(fn (int $i) => self::heritier("Zz HERITIER {$i}"), range(1, 11));
        $liste[] = self::heritier('Zz CHEF', ['administrateur' => true, 'piece_numero' => 'ZZ-CHEF']);
        $liste[] = self::heritier('Zz ABSENT', self::parHeritier('Zz CHEF'));
        $liste[] = self::heritier('Zz MEMBRE', ['branche' => 'Zz BRANCHE'] + self::parTiers('Zz TIERS'));

        foreach (['VTE-IMM', 'VTE-SAN'] as $code) {
            $dossier   = $this->creerVente(self::succession($liste, [self::branche('Zz BRANCHE')]), $code);
            $heritiers = $dossier->parties()->where('role', 'heritier')->get()->keyBy('nom');

            $this->assertCount(14, $heritiers);
            $this->assertSame(['acheteur' => 1, 'heritier' => 14, 'mandataire' => 1], $dossier->parties()->get()->countBy('role')->sortKeys()->all());
            $this->assertSame($heritiers['Zz CHEF']->id, $heritiers['Zz ABSENT']->represente_par_partie_id);

            // Le représentant est lu sur sa propre ligne, sans avoir été ressaisi.
            $ligne = $dossier->questionnaire->donnees['succ.heritiers'][12];
            $this->assertSame(['Zz CHEF', 'ZZ-CHEF', 'Zz CHEF'], [$ligne['repr_prenom_nom'], $ligne['repr_piece_numero'], $ligne['repr_heritier']]);
        }
    }

    public function test_enregistrer_sans_rien_changer_ne_perd_rien(): void
    {
        $dossier = $this->creerVente(self::succession([
            self::heritier('Zz CHEF', ['administrateur' => true]), self::heritier('Zz ABSENT', self::parHeritier('Zz CHEF')), self::heritier('Zz TROIS', self::parTiers('Zz TIERS')),
        ]));
        $avant = [$dossier->questionnaire->donnees, $dossier->parties()->orderBy('id')->get(['id', 'nom', 'role', 'represente_par_partie_id', 'donnees_index'])->toArray()];

        $apres = $this->enregistrer($dossier, $avant[0]);

        $this->assertEquals($avant[0], $apres->questionnaire->donnees);
        $this->assertSame($avant[1], $apres->parties()->orderBy('id')->get(['id', 'nom', 'role', 'represente_par_partie_id', 'donnees_index'])->toArray());
    }

    public function test_l_administrateur_signe_seul_et_recoit_le_prix(): void
    {
        $donnees = self::succession([self::heritier('Zz UN'), self::heritier('Zz CHEF', ['administrateur' => true]), self::heritier('Zz TROIS')]);
        $dossier = $this->creerVente($donnees);

        $this->assertSame(['Zz CHEF', 'Zz ACQUEREUR'], array_column(SignaturesVente::pourEcran($dossier), 'nom'));
        $this->assertSame('Zz CHEF', SuiviPrixVente::pourEcran($dossier)['beneficiaire']);

        $dossier = $this->enregistrer($dossier, ['prix.beneficiaire' => 'Zz CABINET'] + $donnees);
        $this->assertSame('Zz CABINET', SuiviPrixVente::pourEcran($dossier)['beneficiaire']);
        $this->assertSame('Les héritiers de feu Zz DEFUNT', \App\Support\RedactionVente::noms($dossier->questionnaire->donnees, 'pp'));
    }

    public function test_chaque_heritier_doit_sa_piece_d_identite(): void
    {
        $dossier = $this->creerVente(self::succession([self::heritier('Zz CHEF', ['administrateur' => true])]));

        $this->assertContains('cni', array_column($dossier->parties()->where('role', 'heritier')->sole()->piecesChecklist(), 'categorie'));
        $this->assertContains('heritier', Partie::rolesConnus());
    }

    public function test_les_dates_incoherentes_sont_refusees(): void
    {
        $erreurs = app(CoherenceDonneesService::class)->erreurs([
            'pvf.date' => '20/03/2027', 'vente.date_acte' => '10/03/2027',
            'succ.heritiers' => [self::heritier('Zz UN', ['date_naissance' => '', 'annee_naissance' => '2030']), self::heritier('Zz DEUX', ['date_naissance' => '', 'annee_naissance' => '1960'])],
        ]);

        $this->assertArrayHasKey('donnees.vente.date_acte', $erreurs);
        $this->assertCount(2, $erreurs);
        $this->assertStringContainsString('annee_naissance', array_keys($erreurs)[1] . array_keys($erreurs)[0]);
    }
}
