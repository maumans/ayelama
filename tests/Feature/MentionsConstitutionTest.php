<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
use App\Models\Questionnaire;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Services\CompteurPagesActes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;
use ZipArchive;

/**
 * Retours de l'étude du 2026-12-21 sur les actes SA, appliqués aux cinq formes (décision #190) :
 * le nombre de pages écrit dans les statuts et la DNSV, les cases d'une constitution cochées au
 * RCCM, le Directeur Général requérant par défaut.
 */
class MentionsConstitutionTest extends TestCase
{
    use RefreshDatabase;

    private const FORMES = [
        'sarlu' => 'Documents reçus/Modèles finaux 2026-11/SARLU',
        'sarl'  => 'Documents reçus/Modèles finaux 2026-11/SARL',
        'sas'   => 'Documents reçus/Modèles finaux 2026-12/SAS',
        'sasu'  => 'Documents reçus/Modèles finaux 2026-12/SASU',
        'sa'    => 'Documents reçus/Modèles finaux 2026-12/SA',
    ];

    public function test_les_statuts_et_la_dnsv_ecrivent_leur_nombre_de_pages(): void
    {
        config(['actes.conversion_pdf.pages_a_la_generation' => true]);
        $compteur = Mockery::mock(CompteurPagesActes::class)->makePartial();
        $compteur->shouldReceive('pagesDuFichier')->andReturn(32);
        $this->app->instance(CompteurPagesActes::class, $compteur);

        foreach (['statuts', 'dnsv'] as $acte) {
            $this->assertStringContainsString('DONT ACTE EN MINUTE SUR TRENTE-DEUX (32) PAGES', $this->generer("{$acte}-sa"), $acte);
        }
    }

    public function test_sans_comptage_les_pointilles_restent(): void
    {
        config(['actes.conversion_pdf.pages_a_la_generation' => true]);
        $compteur = Mockery::mock(CompteurPagesActes::class)->makePartial();
        $compteur->shouldReceive('pagesDuFichier')->andReturn(null);
        $this->app->instance(CompteurPagesActes::class, $compteur);

        $this->assertStringContainsString('DONT ACTE EN MINUTE SUR ………… (……) PAGES', $this->generer('statuts-sa'));
    }

    public function test_les_dix_gabarits_portent_les_balises_des_pages(): void
    {
        foreach (self::FORMES as $forme => $dossier) {
            foreach (['statuts', 'dnsv'] as $acte) {
                $xml = $this->xml(base_path("{$dossier}/{$acte}-{$forme}.docx"));
                $this->assertStringContainsString('${acte.nb_pages_lettres}', $xml, "{$acte}-{$forme}");
                $this->assertStringContainsString('${acte.nb_pages}', $xml, "{$acte}-{$forme}");
            }
        }
    }

    public function test_le_rccm_de_chaque_forme_coche_les_trois_cases_d_une_constitution(): void
    {
        foreach (self::FORMES as $forme => $dossier) {
            $xml = $this->xml(base_path("{$dossier}/rccm-{$forme}.docx"));
            // Le RCCM SARLU a perdu deux de ses cases Word : « ☒ » les remplace.
            $this->assertSame(3, substr_count($xml, '<w:checked/>') + substr_count($xml, '☒'), "rccm-{$forme}");
        }
    }

    public function test_sans_requerant_le_directeur_general_requiert(): void
    {
        $dnsv = $this->generer('dnsv-sa', fn (array $d) => array_filter($d, fn ($k) => ! str_starts_with($k, 'requerant.'), ARRAY_FILTER_USE_KEY));

        $this->assertStringContainsString('Monsieur Ibrahima CONDÉ, demeurant à Conakry (Guinée), quartier Dixinn, Commune de Ratoma ;', $dnsv);
        $this->assertStringContainsString('titulaire du passeport numéro PX-CONDÉ', $dnsv);
    }

    private function generer(string $gabarit, ?callable $modifier = null): string
    {
        Storage::fake('local');
        Storage::disk('local')->put("modeles/societe/{$gabarit}.docx", file_get_contents(base_path(self::FORMES['sa'] . "/{$gabarit}.docx")));

        $donnees = (new \ReflectionMethod(ModelesFinauxSaTest::class, 'donnees'))->invoke(new ModelesFinauxSaTest('donnees'));
        if ($modifier) {
            $donnees = $modifier($donnees);
        }

        $user = User::factory()->create();
        $type = TypeActe::firstOrCreate(['code' => 'SOC-SA'], ['label' => 'SOC-SA', 'categorie' => 'societe']);
        $reference = 'TST-MC-' . fake()->unique()->numerify('####');
        $dossier = Dossier::create(['reference' => $reference, 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => $user->id, 'notaire_id' => $user->id, 'objet' => 'Test']);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $donnees]);

        try {
            $chemin = app(ActesGeneratorService::class)->genererDocument($dossier->fresh('questionnaire'), "societe/{$gabarit}.docx", $gabarit);

            return str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($this->xml(storage_path('app/public/' . $chemin))), ENT_QUOTES | ENT_XML1, 'UTF-8'));
        } finally {
            File::deleteDirectory(storage_path("app/public/documents/{$reference}"));
        }
    }

    private function xml(string $chemin): string
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($chemin) === true, $chemin);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return $xml;
    }
}
