<?php

namespace Tests\Feature;

use App\Models\Dossier;
use App\Models\Partie;
use App\Support\DocumentsVente;
use App\Support\SuccessionVente;
use Database\Seeders\ModelesVenteSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Symfony\Component\Process\Process;
use Tests\Concerns\StockageIsole;
use Tests\Concerns\VenteParHeritiers;
use Tests\TestCase;

/** Vente par des héritiers, lot 5 : qui apporte quelle pièce, et les annexes du contrat. */
class VenteHeritiersPiecesTest extends TestCase
{
    use RefreshDatabase, StockageIsole, VenteParHeritiers;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 10:00');
        $this->preparerEtude();
    }

    private static function donnees(array $plus = []): array
    {
        return self::succession([
            self::heritier('Zz DIRECT', ['present' => true]),
            self::heritier('Zz CHEF', ['administrateur' => true, 'present' => true]),
            self::heritier('Zz B1 UN', ['branche' => 'Zz B1', 'present' => true]),
            self::heritier('Zz B1 DEUX', ['branche' => 'zz  b1', 'date_naissance' => '01/01/2015'] + self::parTiers('Zz TUTRICE', 'Représentation légale')),
            self::heritier('Zz B2 UN', ['branche' => 'Zz B2', 'present' => true]),
        ], [self::branche('Zz B1'), self::branche('Zz B2')], $plus + ['bien.bati' => 'Non bâti', 'bien.occupe' => false]);
    }

    /** @return array<string, array<int, string>> nom ⇒ pièces exigées, sans les facultatives */
    private function pieces(Dossier $dossier): array
    {
        return $dossier->fresh()->parties->whereIn('role', ['heritier', 'mandataire'])->mapWithKeys(fn (Partie $p) => [
            $p->nom => array_values(array_diff(array_keys($p->piecesRequisesDefinition()), Partie::PIECES_FACULTATIVES)),
        ])->all();
    }

    public function test_chaque_piece_est_demandee_une_seule_fois(): void
    {
        foreach (['VTE-IMM' => ['titre_foncier'], 'VTE-SAN' => ['acte_acquisition', 'plan_masse']] as $code => $duBien) {
            $dossier = $this->creerVente(self::donnees(['pvf.origine' => SuccessionVente::PV_FOURNI]), $code);

            $this->assertEquals([
                'Zz DIRECT'  => ['cni'],
                'Zz CHEF'    => ['cni', 'jugement_heredite', 'pv_conseil_famille', ...$duBien],
                'Zz B1 UN'   => ['cni', 'jugement_branche'],
                'Zz B1 DEUX' => ['cni', 'acte_tutelle'],
                'Zz B2 UN'   => ['cni', 'jugement_branche'],
                'Zz TUTRICE' => ['cni'],
            ], $this->pieces($dossier), $code);
        }
    }

    public function test_un_proces_verbal_de_l_etude_n_est_pas_une_piece(): void
    {
        $this->assertNotContains('pv_conseil_famille', array_merge(...array_values($this->pieces($this->creerVente(self::donnees())))));
    }

    public function test_un_jugement_depose_reste_ou_il_est(): void
    {
        $donnees = self::donnees();
        $dossier = $this->creerVente($donnees);
        $chef    = $dossier->parties()->where('nom', 'Zz CHEF')->sole();
        $this->post("/parties/{$chef->id}/pieces/jugement_heredite/televerser", ['fichier' => UploadedFile::fake()->create('jugement.pdf', 5, 'application/pdf')])
            ->assertSessionHasNoErrors()->assertRedirect();

        // L'administrateur change : le jugement n'est pas redemandé au nouveau, le reste passe à lui.
        $donnees['succ.heritiers'][1]['administrateur'] = false;
        $donnees['succ.heritiers'][0]['administrateur'] = true;
        $pieces = $this->pieces($this->enregistrer($dossier, $donnees));

        $this->assertSame(['cni', 'jugement_heredite'], $pieces['Zz CHEF']);
        $this->assertSame(['cni', 'titre_foncier'], $pieces['Zz DIRECT']);
    }

    /** Le formulaire demande à chaque ligne ce que le serveur exigera d'elle. */
    public function test_l_ecran_et_le_serveur_demandent_les_memes_pieces(): void
    {
        foreach ([SuccessionVente::PV_FOURNI, SuccessionVente::PV_ETUDE] as $origine) {
            foreach ([false, true] as $sansAdministrateur) {
                $donnees = self::donnees(['pvf.origine' => $origine]);
                if ($sansAdministrateur) {
                    $donnees['succ.heritiers'][1]['administrateur'] = false;
                }
                $dossier = $this->creerVente($donnees);
                $script  = 'import { piecesRequisesPour } from ' . json_encode('file:///' . str_replace('\\', '/', resource_path('js/lib/piecesRequises.js'))) . ';'
                    . 'let s = ""; for await (const m of process.stdin) s += m; const { regles, donnees } = JSON.parse(s); const lignes = donnees["succ.heritiers"];'
                    . 'console.log(JSON.stringify(lignes.map((l, rang) => Object.keys(piecesRequisesPour(regles, { role: "heritier", typeActe: "VTE-IMM", donnees, lignes, rang })))));';
                $node = new Process(['node', '--input-type=module', '-e', $script], base_path(), null, json_encode(['regles' => Partie::reglesPiecesRequises($dossier), 'donnees' => $donnees]));
                $node->mustRun();

                // Le titre du représentant suit son motif : `PiecesRequisesParRoleTest` le tient déjà.
                $serveur = $dossier->parties()->where('role', 'heritier')->orderBy('donnees_index')->get()
                    ->map(fn (Partie $p) => array_values(array_diff(array_keys($p->piecesRequisesDefinition()), ['acte_tutelle'])))->all();
                $this->assertEqualsCanonicalizing($serveur, json_decode($node->getOutput(), true));
            }
        }
    }

    public function test_les_jugements_et_le_proces_verbal_sont_des_annexes_du_contrat(): void
    {
        ModelesVenteSeeder::preparerHeritiers();
        $this->modeleHeritiers('acte_principal', ['${annexes}', '${annexes.rang}. ${annexes.libelle}', '${/annexes}']);
        $dossier  = $this->vendreEtProduire(self::donnees());
        $attendus = [
            "Jugement d'hérédité n° J-1, Tribunal de Zzville, 05/06/2021",
            "Jugement d'hérédité de la branche de feu Zz B1 n° J-Zz B1, Tribunal de Zzville, 07/08/2022",
            "Jugement d'hérédité de la branche de feu Zz B2 n° J-Zz B2, Tribunal de Zzville, 07/08/2022",
            'Procès-verbal de conseil de famille, 20/02/2027',
        ];

        $this->assertSame(array_map(fn (string $l, int $i) => ($i + 1) . ". {$l}", $attendus, array_keys($attendus)), $this->lignesDe($dossier, 'acte_principal'));
        $this->assertSame($attendus, DocumentsVente::pourDossier($dossier)['annexes']);
    }
}
