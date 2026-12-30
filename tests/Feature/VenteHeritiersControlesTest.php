<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
use App\Models\JournalActivite;
use App\Models\User;
use App\Services\ActesRequisService;
use App\Support\ControlesSuccession;
use App\Support\DocumentsVente;
use App\Support\SuccessionVente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\StockageIsole;
use Tests\Concerns\VenteParHeritiers;
use Tests\TestCase;

/** Vente par des héritiers, lot 2 : ce qui empêche de certifier, et la décision du notaire. */
class VenteHeritiersControlesTest extends TestCase
{
    use RefreshDatabase, StockageIsole, VenteParHeritiers;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 10:00');
        $this->preparerEtude();
    }

    private function blocages(Dossier $dossier): string
    {
        return implode("\n", array_column(app(ActesRequisService::class)->blocages($dossier->fresh()), 'texte'));
    }

    private static function chef(array $plus = []): array
    {
        return self::heritier('Zz CHEF', $plus + ['administrateur' => true, 'present' => true]);
    }

    public function test_une_succession_complete_ne_bloque_pas(): void
    {
        $dossier = $this->creerVente(self::succession([self::chef(), self::heritier('Zz ABSENT', self::parHeritier('Zz CHEF'))]));

        $this->assertSame('', $this->blocages($dossier));
        $this->assertNull(ControlesSuccession::pourEcran($dossier));
    }

    public function test_un_mineur_attend_son_representant_puis_la_piece(): void
    {
        $mineur  = ['date_naissance' => '11/03/2009'];
        $donnees = self::succession([self::chef(), self::heritier('Zz MINEUR', $mineur + ['present' => true])]);
        $dossier = $this->creerVente($donnees);

        // Majeur le lendemain de l'acte : encore mineur ce jour-là, même présent.
        $this->assertStringContainsString('Zz MINEUR : mineur sans représentant. ' . ControlesSuccession::AVERTISSEMENT_MINEUR, $this->blocages($dossier));

        $donnees['succ.heritiers'][1] = self::heritier('Zz MINEUR', $mineur + self::parTiers('Zz TUTEUR', 'Représentation légale'));
        $dossier = $this->enregistrer($dossier, $donnees);
        $this->assertStringContainsString('la pièce qui justifie les pouvoirs', $this->blocages($dossier));

        $partie = $dossier->parties()->where('nom', 'Zz MINEUR')->sole();
        $this->post("/parties/{$partie->id}/pieces/acte_tutelle/televerser", ['fichier' => \Illuminate\Http\UploadedFile::fake()->create('fictif.pdf', 10, 'application/pdf')])->assertSessionHasNoErrors();
        $this->assertSame('', $this->blocages($dossier));

        // L'avertissement, lui, reste à l'écran.
        $this->assertSame(ControlesSuccession::AVERTISSEMENT_MINEUR, ControlesSuccession::pourEcran($dossier->fresh())['avertissement']);
        $this->get("/dossiers/{$dossier->reference}")->assertInertia(fn ($p) => $p->where('dossier.heritiersMineurs.mineurs.0.nom', 'Zz MINEUR')->etc());
        $this->get("/dossiers/{$dossier->reference}/revision")->assertInertia(fn ($p) => $p->where('heritiersMineurs.mineurs.0.age', 17)->etc());

        // Dix-huit ans à la date de l'acte : plus rien.
        $donnees['vente.date_acte'] = '11/03/2027';
        $this->assertSame([], ControlesSuccession::mineurs($this->enregistrer($dossier, $donnees)));
    }

    public function test_l_annee_seule_et_l_age_inconnu(): void
    {
        $de = fn (string $annee) => ['date_naissance' => '', 'annee_naissance' => $annee, 'present' => true];
        $dossier = $this->creerVente(self::succession([self::chef(), self::heritier('Zz ANCIEN', $de('1960')), self::heritier('Zz LIMITE', $de('2009')), self::heritier('Zz INCONNU', $de(''))]));

        $mineurs = array_column(ControlesSuccession::mineurs($dossier), 'manque', 'nom');
        $this->assertSame(['Zz LIMITE', 'Zz INCONNU'], array_keys($mineurs));
        $this->assertStringContainsString('âge inconnu', $mineurs['Zz INCONNU']);
    }

    public function test_seul_le_notaire_du_dossier_leve_le_blocage_avec_un_motif(): void
    {
        $mineur  = self::heritier('Zz MINEUR', ['date_naissance' => '01/01/2015']);
        $donnees = self::succession([self::chef(), $mineur]);
        $dossier = $this->creerVente($donnees);
        $url     = "/dossiers/{$dossier->reference}/heritiers-mineurs/autoriser";

        $autre = User::factory()->create(['actif' => true]);
        $autre->syncRoles([\App\Enums\RoleUtilisateur::Administrateur]);
        $this->actingAs($autre)->post($url, ['motif' => 'motif fictif'])->assertForbidden();

        $this->actingAs($this->admin)->post($url, ['motif' => ''])->assertSessionHasErrors('motif');
        $this->assertNotSame('', $this->blocages($dossier));

        $this->post($url, ['motif' => 'motif fictif'])->assertSessionHasNoErrors();
        $this->assertSame('', $this->blocages($dossier));
        $trace = JournalActivite::where('dossier_id', $dossier->id)->where('action', 'like', 'Blocage levé%')->sole();
        $this->assertStringContainsString('motif fictif', $trace->action);
        $this->assertSame($this->admin->id, $trace->user_id);

        // La décision vaut pour les mineurs qu'elle visait, pas pour un nouveau.
        $donnees['succ.heritiers'][] = self::heritier('Zz SECOND', ['date_naissance' => '01/01/2016']);
        $blocages = $this->blocages($this->enregistrer($dossier, $donnees));
        $this->assertStringContainsString('Zz SECOND', $blocages);
        $this->assertStringNotContainsString('Zz MINEUR', $blocages);
    }

    public function test_presence_administrateur_jugements_et_liens(): void
    {
        $dossier = $this->creerVente(self::succession([
            self::heritier('Zz UN'),
            self::heritier('Zz DEUX', ['present' => true, 'branche' => 'Zz PERDUE']),
            self::heritier('Zz TROIS', self::parHeritier('Zz PARTI')),
        ], [self::branche('Zz VIDE', ['jugement_numero' => ''])], ['succ.jugement_date' => '']));
        $blocages = $this->blocages($dossier);

        foreach (["Zz UN n'est ni présent ni représenté", "Désignez l'administrateur", "Jugement d'hérédité incomplet : date d'audience",
            '« Zz VIDE » incomplet : numéro', 'Zz VIDE : ' . ControlesSuccession::RAISONS['branche_vide'], 'Zz DEUX : ' . ControlesSuccession::RAISONS['branche_inconnue'],
            'Zz TROIS : ' . ControlesSuccession::RAISONS['representant_inconnu']] as $attendu) {
            $this->assertStringContainsString($attendu, $blocages);
        }

        $deux = $this->creerVente(self::succession([self::chef(), self::heritier('Zz AUTRE', ['administrateur' => true, 'present' => true])]));
        $this->assertStringContainsString("n'a qu'un administrateur : 2 sont désignés", $this->blocages($deux));
    }

    public function test_les_raisons_sont_les_memes_des_deux_cotes(): void
    {
        $js = file_get_contents(resource_path('js/lib/successionVente.js'));
        foreach (ControlesSuccession::RAISONS as $raison) {
            $this->assertStringContainsString("'{$raison}'", $js);
        }
    }

    public function test_un_heritage_sans_jugement_bloque_la_vente_ordinaire(): void
    {
        $donnees = ['pp.type_personne' => 'Personne physique', 'pp.prenom_nom' => 'Zz VENDEUR', 'bien.origine_mode' => 'Héritage', 'succ.heritiers' => []];
        $donnees = $donnees + self::succession([]);
        $sans = ['succ.jugement_numero' => '', 'succ.jugement_tribunal' => '', 'succ.jugement_date' => ''] + $donnees;

        $this->assertStringContainsString("renseignez le jugement d'hérédité (numéro, tribunal, date d'audience à compléter)", $this->blocages($this->creerVente($sans, 'VTE-SAN')));
        $dossier = $this->creerVente($donnees, 'VTE-SAN');
        $this->assertSame('', $this->blocages($dossier));

        // L'avertissement sur l'origine reste pour elle, et disparaît quand des héritiers vendent.
        $avertit = fn (Dossier $d) => str_contains(implode(' ', DocumentsVente::pourDossier($d, null)['avertissements']), 'Héritage');
        $this->assertTrue($avertit($dossier));
        $this->assertFalse($avertit($this->creerVente(self::succession([self::chef()], [], ['bien.origine_mode' => 'Héritage']))));
    }

    public function test_une_signature_ne_precede_pas_le_proces_verbal(): void
    {
        $dossier = $this->creerVente(self::succession([self::chef()], [], ['pvf.date' => '10/03/2027']));
        // Le temps de signer : le dossier existe depuis plus longtemps que le procès-verbal.
        $dossier->forceFill(['etape' => EtapeDossier::Signature, 'created_at' => '2027-01-01'])->save();

        $this->patch("/dossiers/{$dossier->reference}/signatures", ['date_signature_client' => '2027-03-01'])->assertSessionHasErrors('signataires');
        $this->patch("/dossiers/{$dossier->reference}/signatures", ['date_signature_client' => '2027-03-10'])->assertSessionHasNoErrors();
    }
}
