<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\StatutRevision;
use App\Models\Dossier;
use App\Models\Revision;
use App\Services\ActesGeneratorService;
use App\Support\ControlesSuccession;
use App\Support\SignaturesVente;
use App\Support\SuccessionVente;
use Database\Seeders\ModelesVenteSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\StockageIsole;
use Tests\Concerns\VenteParHeritiers;
use Tests\TestCase;

/**
 * Les cas demandés par l'étude pour la vente par des héritiers, du formulaire aux actes, avec de petits
 * modèles d'essai. Le cinquième, une vente ordinaire inchangée, est `VenteOrdinaireInchangeeTest`.
 */
class VenteHeritiersBoutEnBoutTest extends TestCase
{
    use RefreshDatabase, StockageIsole, VenteParHeritiers;

    private const HERITIERS = ['${heritiers}', '${heritiers.rang}. ${heritiers.prenom_nom}, ${heritiers.ne}', '${/heritiers}'];
    private const BRANCHES  = ['${branches}', '${branches.rang}. ${branches.designation}', '${branches.membres}', '- ${branches.membres.prenom_nom}', '${/branches.membres}', '${/branches}'];
    private const PRESENCE  = ['${presence}', '${presence.rang}. ${presence.nom}, ${presence.mandataire}', '${/presence}'];
    private const CASES     = ['${signatures_heritiers}', '${signatures_heritiers.nom}', '${/signatures_heritiers}'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 10:00');
        $this->preparerEtude();
        ModelesVenteSeeder::preparerHeritiers();
    }

    private function modeles(string $code = 'VTE-IMM'): void
    {
        $this->modeleHeritiers('pv_conseil_famille', ['PV ${succ.nb_heritiers_lettres}', ...self::HERITIERS, ...self::BRANCHES, ...self::CASES], $code);
        $this->modeleHeritiers('feuille_presence', self::PRESENCE, $code);
        $this->modeleHeritiers('acte_principal', [...self::HERITIERS, ...self::BRANCHES, '${acq.rang}. ${acq.prenom_nom}', 'Signe : ${adm.nom_complet}'], $code);
        $this->modeleHeritiers('page_garde', ['${succ.designation}'], $code);
        $this->modeleHeritiers('quittance', ['${adm.prenom_nom} reçoit ${versement.montant_chiffres}'], $code);
    }

    private function quittance(Dossier $dossier): array
    {
        $modele    = \App\Models\ModeleActe::where('type_document', 'quittance')->get()->sole(fn ($m) => $m->applicablePour($dossier->typeActe, 'heritiers_personne'));
        $versement = $dossier->versementsPrix()->create(['nature' => 'Solde', 'montant' => 900000000, 'date_versement' => '2027-03-10', 'moyen' => 'virement']);
        app(ActesGeneratorService::class)->produireQuittance($dossier->fresh(), $modele, $versement);

        return $this->lignesDe($dossier, 'quittance');
    }

    public function test_1_trois_heritiers_directs_et_un_proces_verbal_de_l_etude(): void
    {
        foreach (['VTE-IMM', 'VTE-SAN'] as $code) {
            $this->modeles($code);
            $dossier = $this->vendreEtProduire(self::succession([
                self::heritier('Zz CHEF', ['administrateur' => true, 'present' => true]),
                self::heritier('Zz SOEUR', ['civilite' => 'Mme', 'lien' => 'Fille', 'present' => true]),
                self::heritier('Zz ABSENT', self::parHeritier('Zz CHEF')),
            ]), $code);

            $liste = ['1. Zz CHEF, Né', '2. Zz SOEUR, Née', '3. Zz ABSENT, Né'];
            $this->assertSame(['PV TROIS', ...$liste, 'Monsieur Zz CHEF', 'Madame Zz SOEUR', 'Monsieur Zz CHEF'], $this->lignesDe($dossier, 'pv_conseil_famille'));
            $this->assertSame(['1. Monsieur Zz CHEF,', '2. Madame Zz SOEUR,', '3. Monsieur Zz ABSENT, Monsieur Zz CHEF'], $this->lignesDe($dossier, 'feuille_presence'));
            $this->assertSame([...$liste, '4. Zz ACQUEREUR', 'Signe : Monsieur Zz CHEF'], $this->lignesDe($dossier, 'acte_principal'));
            $this->assertSame(['Les héritiers de feu Zz DEFUNT'], $this->lignesDe($dossier, 'page_garde'));
            $this->assertSame(['Zz CHEF reçoit 900.000.000'], $this->quittance($dossier));
            $this->assertEqualsCanonicalizing(['Zz CHEF', 'Zz ACQUEREUR'], SignaturesVente::signataires($dossier->fresh())->pluck('nom')->all());
        }
    }

    public function test_2_treize_heritiers_deux_branches_un_mineur_et_un_proces_verbal_fourni(): void
    {
        $this->modeles();
        $liste = array_map(fn (int $i) => self::heritier("Zz D{$i}", ['administrateur' => $i === 1, 'present' => true]), range(1, 8));
        foreach (['Zz B1' => 3, 'Zz B2' => 2] as $branche => $nombre) {
            foreach (range(1, $nombre) as $i) {
                $liste[] = self::heritier("{$branche} M{$i}", ['branche' => $branche] + ($branche === 'Zz B2' && $i === 2
                    ? ['date_naissance' => '01/01/2015'] + self::parTiers('Zz TUTRICE', 'Représentation légale') : ['present' => true]));
            }
        }
        $dossier = $this->vendreEtProduire(self::succession($liste, [self::branche('Zz B1'), self::branche('Zz B2')], ['pvf.origine' => SuccessionVente::PV_FOURNI]));

        $this->assertCount(13, $dossier->parties->where('role', 'heritier'));
        $this->assertSame([
            ...array_map(fn (int $i) => "{$i}. Zz D{$i}, Né", range(1, 8)),
            '9. Les héritiers de feu Zz B1', '- Zz B1 M1', '- Zz B1 M2', '- Zz B1 M3',
            '10. Les héritiers de feu Zz B2', '- Zz B2 M1', '- Zz B2 M2',
            '11. Zz ACQUEREUR', 'Signe : Monsieur Zz D1',
        ], $this->lignesDe($dossier, 'acte_principal'));
        $this->assertSame(0, $dossier->documents()->whereIn('categorie', ['pv_conseil_famille', 'feuille_presence'])->count());
        $this->assertSame(['Zz B2 M2'], array_column(ControlesSuccession::mineurs($dossier), 'nom'));
    }

    public function test_3_un_mineur_sans_representant_arrete_la_certification(): void
    {
        $this->modeles();
        $dossier = $this->vendreEtProduire(self::succession([
            self::heritier('Zz CHEF', ['administrateur' => true, 'present' => true]), self::heritier('Zz MINEUR', ['date_naissance' => '01/01/2015']),
        ]));
        $dossier->forceFill(['etape' => EtapeDossier::Revision])->save();
        $revision = Revision::create(['dossier_id' => $dossier->id, 'reviseur_id' => $this->admin->id, 'statut' => StatutRevision::EnCours]);
        $points   = $revision->documentsACertifier()->mapWithKeys(fn ($d) => [$d->id => ['etat' => 'ok']])->all();
        $this->put("/dossiers/{$dossier->reference}/revision", ['points' => $points])->assertSessionHasNoErrors();

        $this->post("/dossiers/{$dossier->reference}/revision/valider");
        $this->assertSame(EtapeDossier::Revision, $dossier->fresh()->etape);
        $this->assertNull($revision->fresh()->valide_at);

        // Le notaire du dossier lève le blocage : la même demande passe.
        $this->post("/dossiers/{$dossier->reference}/heritiers-mineurs/autoriser", ['motif' => 'Motif fictif'])->assertSessionHasNoErrors();
        $this->post("/dossiers/{$dossier->reference}/revision/valider")->assertSessionHasNoErrors();
        $this->assertNotNull($revision->fresh()->valide_at);
    }
}
