<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\Bareme;
use App\Models\Dossier;
use App\Models\Questionnaire;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\FacturationService;
use Database\Seeders\ReglesGestionHonorairesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Décisions de l'étude du 2026-11-23 sur ses notes de frais (`docs/ANALYSE-NOTES-DE-FRAIS-2026-11.md`) :
 * débours sur toutes les constitutions — valeur par défaut depuis le 2026-12-17, la grille par
 * capital ayant été retirée —, libellés des notes, retrait du greffe en modification. Joue la vraie chaîne des seeders, dans l'ordre de `DatabaseSeeder`.
 */
class DeboursEtLibellesBaremesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\TypeActeSeeder::class);
        $this->seed(\Database\Seeders\BaremeSeeder::class);
        $this->seed(\Database\Seeders\ReglesGestionBaremeSeeder::class);
        $this->seed(ReglesGestionHonorairesSeeder::class);
    }

    private function bareme(string $code, string $libelle): ?Bareme
    {
        return Bareme::where('type_acte_id', TypeActe::where('code', $code)->value('id'))
            ->where('libelle', $libelle)->first();
    }

    /**
     * Une valeur par défaut, quel que soit le capital (demandé par l'étude le 2026-12-17) : la
     * grille par tranche du 2026-11-23 est retirée.
     */
    public function test_le_debours_a_une_valeur_par_defaut_quel_que_soit_le_capital(): void
    {
        $debours = $this->bareme('SOC-SARL', 'Débours');

        foreach ([0, 10_000_000, 100_000_000, 1_000_000_000] as $capital) {
            $this->assertSame((float) ReglesGestionHonorairesSeeder::DEBOURS_PAR_DEFAUT, $debours->calculerMontant($capital));
        }
        $this->assertNull($debours->tranches);
    }

    public function test_toutes_les_constitutions_portent_le_debours_sans_mention_et_non_remisable(): void
    {
        foreach (ReglesGestionHonorairesSeeder::TYPES_CONSTITUTION as $code) {
            $debours = $this->bareme($code, 'Débours');
            $this->assertNotNull($debours, "{$code} n'a pas de débours");
            $this->assertTrue($debours->actif);
            // Une ligne comme les autres : pas de « montant à confirmer » sur la note.
            $this->assertFalse($debours->a_confirmer, "{$code} : le débours ne porte plus de mention");
            $this->assertFalse($debours->remise_autorisee, 'Un débours ne se remise pas : il est reversé.');
            $this->assertFalse($debours->genere_formalite);
        }

        // Ni une modification ni une dissolution ne constituent de société.
        $this->assertNull($this->bareme('SOC-MOD', 'Débours'));
        $this->assertNull($this->bareme('SOC-DIS', 'Débours'));
    }

    public function test_une_facture_de_constitution_porte_le_debours_par_defaut(): void
    {
        $dossier = Dossier::create([
            'reference' => 'SOC-2026-8001', 'type_acte_id' => TypeActe::where('code', 'SOC-SARL')->value('id'),
            'etape' => EtapeDossier::Initialisation, 'redacteur_id' => User::factory()->create()->id, 'objet' => 'Constitution NEXIUM',
        ]);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => ['soc.capital_chiffres' => '100000000']]);

        $facture = app(FacturationService::class)->genererFacture($dossier->fresh('questionnaire'))->load('lignes');
        $lignes = $facture->lignes->pluck('montant', 'designation')->map(fn ($m) => (float) $m);

        // Capital de 100 M : la grille aurait donné 1 000 000 ; la valeur par défaut s'applique.
        $this->assertSame(500_000.0, $lignes['Débours']);
        $this->assertSame(4_500_000.0, $lignes['Honoraires Forfaitaires']);
        $this->assertSame(250_000.0, $lignes["Insertion dans un Journal d'Annonces Légales"]);
        // Les tarifs retirés le 2026-11-20 n'y figurent plus.
        $this->assertArrayNotHasKey('Enregistrement fiscal acte', $lignes);
        $this->assertArrayNotHasKey('Enregistrement au Tribunal de Commerce (RCCM)', $lignes);
    }

    public function test_les_libelles_sont_ceux_des_notes_de_l_etude(): void
    {
        foreach (['Honoraires Forfaitaires', "Insertion dans un Journal d'Annonces Légales", 'Timbres fiscaux', 'Rôles'] as $libelle) {
            $this->assertNotNull($this->bareme('SOC-SARLU', $libelle), "Libellé attendu : {$libelle}");
        }

        foreach (['Honoraires forfaitaires', 'Insertion JAL (Journal Annonces Légales)', 'Timbres fiscaux (à la page)', 'Rôles (à la page)'] as $ancien) {
            $this->assertSame(0, Bareme::where('libelle', $ancien)->count(), "Ancien libellé resté en base : {$ancien}");
        }

        // Les deux lignes à la page restent à la page.
        $this->assertTrue($this->bareme('SOC-SARLU', 'Timbres fiscaux')->par_page);
        $this->assertTrue($this->bareme('SOC-SARLU', 'Rôles')->par_page);
    }

    public function test_le_greffe_est_retire_des_modifications_aussi(): void
    {
        $greffe = $this->bareme('SOC-MOD', 'Enregistrement au Tribunal de Commerce (RCCM)');

        $this->assertNotNull($greffe, 'Désactivé, jamais supprimé : des factures de modification le citent.');
        $this->assertFalse($greffe->actif);
    }
}
