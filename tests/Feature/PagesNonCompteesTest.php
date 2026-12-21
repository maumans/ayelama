<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Bareme;
use App\Models\Dossier;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\CompteurPagesActes;
use App\Services\FacturationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Un comptage de pages impossible se dit, et se retente au recalcul (demandé par l'étude le
 * 2026-12-17 : « pourquoi je vois timbres fiscaux et rôles à 0 ? »).
 *
 * Sur un poste sans LibreOffice, la conversion des statuts et de la DNSV échouait sans un mot :
 * la quantité restait à 0, l'historique muet, l'en-tête disait « à indiquer » sans raison. Et le
 * comptage n'avait lieu qu'à l'entrée en Édition — installer LibreOffice ensuite n'y changeait rien.
 */
class PagesNonCompteesTest extends TestCase
{
    use RefreshDatabase;

    private User $comptable;
    private Dossier $dossier;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        // Un convertisseur qui n'existe pas : la situation du poste de l'étude.
        config(['actes.conversion_pdf.binaire' => 'convertisseur-introuvable-ayelama']);

        $this->comptable = User::factory()->create(['actif' => true]);
        $this->comptable->syncRoles([RoleUtilisateur::Administrateur]);

        $type = TypeActe::firstOrCreate(['code' => 'SOC-SARLU'], ['label' => 'SARLU', 'categorie' => 'societe']);
        foreach ([['Honoraires Forfaitaires', 4_500_000, false], ['Timbres fiscaux', 2_000, true], ['Rôles', 5_000, true]] as $i => [$libelle, $montant, $parPage]) {
            Bareme::create([
                'type_acte_id' => $type->id, 'organisme' => 'Notaire', 'libelle' => $libelle,
                'montant_fixe' => $montant, 'base_calcul' => 'montant_fixe', 'quantite_defaut' => $parPage ? 0 : 1,
                'par_page' => $parPage, 'actif' => true, 'ordre' => $i,
            ]);
        }

        $this->dossier = Dossier::create([
            'reference' => 'SOC-2026-9301', 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => $this->comptable->id, 'objet' => 'TEST PAGES SOC',
        ]);
        app(FacturationService::class)->genererFacture($this->dossier);
    }

    private function statutsAuDossier(): void
    {
        $chemin = tempnam(sys_get_temp_dir(), 'st') . '.docx';
        $word = new \PhpOffice\PhpWord\PhpWord();
        $word->addSection()->addText('Statuts.');
        \PhpOffice\PhpWord\IOFactory::createWriter($word, 'Word2007')->save($chemin);

        $doc = $this->dossier->documents()->create(['nom' => 'Statuts SARLU', 'categorie' => 'statuts', 'statut' => 'a_editer']);
        $doc->nouvelleVersion(new UploadedFile($chemin, 'statuts.docx', null, null, true), 'documents/' . $this->dossier->reference);
    }

    private function note()
    {
        return $this->dossier->factures()->principales()->latest('id')->first();
    }

    public function test_un_echec_de_conversion_se_dit_au_journal_et_sur_la_note(): void
    {
        $this->statutsAuDossier();

        $message = app(CompteurPagesActes::class)->reporterSurLaNote($this->dossier, $this->comptable);

        $this->assertStringContainsString('LibreOffice', (string) $message);
        $this->assertTrue($this->dossier->journal()->where('action', 'like', 'Pages non comptées%')->exists());
        $this->assertStringContainsString('LibreOffice', (string) $this->note()->versArray()['pagesRaison']);
    }

    public function test_le_recalcul_retente_le_comptage_et_le_dit(): void
    {
        $this->statutsAuDossier();

        $this->actingAs($this->comptable)
            ->post("/dossiers/{$this->dossier->reference}/facture/recalculer")
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Pages non comptées'));

        // La raison suit la note recréée par le recalcul.
        $this->assertNotNull($this->note()->versArray()['pagesRaison']);
    }

    public function test_un_nombre_saisi_fait_taire_la_raison(): void
    {
        $this->statutsAuDossier();
        app(CompteurPagesActes::class)->reporterSurLaNote($this->dossier, $this->comptable);

        $this->note()->definirPages(12);

        $this->assertNull($this->note()->fresh()->versArray()['pagesRaison']);
    }

    public function test_sans_statuts_ni_dnsv_rien_a_dire(): void
    {
        $this->assertNull(app(CompteurPagesActes::class)->reporterSurLaNote($this->dossier, $this->comptable));
        $this->assertFalse($this->dossier->journal()->where('action', 'like', 'Pages non comptées%')->exists());
    }
}
