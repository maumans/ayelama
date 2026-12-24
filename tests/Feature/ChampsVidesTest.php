<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
use App\Models\JournalActivite;
use App\Models\Questionnaire;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Support\ChampsVides;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;

/** « Actes & documents » dit ce que chaque acte laisse vide (demande de l'utilisateur, 2026-12-24). */
class ChampsVidesTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_blanc_compte_autant_qu_une_balise_oubliee(): void
    {
        $vides = $this->vides(
            ['requerant.civilite' => 'M.', 'requerant.prenom_nom' => 'Ibrahima EXEMPLE', 'requerant.nationalite' => '', 'soc.sigle' => ''],
            '${requerant.prenom_nom} né${requerant.accord} ${requerant.nationalite} ${requerant.ne_a} ${soc.sigle} ${acte.nb_pages}',
        );

        // La case vidée et le champ jamais posé ; ni l'accord masculin, ni le sigle, ni le nombre de pages.
        $this->assertEqualsCanonicalizing(['requerant.nationalite', 'requerant.ne_a'], $vides);
    }

    public function test_un_acte_complet_ne_signale_rien(): void
    {
        $this->assertSame([], $this->vides(['requerant.prenom_nom' => 'Ibrahima EXEMPLE'], '${requerant.prenom_nom}'));
    }

    public function test_les_pointilles_composes_sont_signales(): void
    {
        $vides = $this->vides(
            ['administrateurs_generaux' => [['prenom_nom' => 'Ibrahima EXEMPLE', 'fonction' => 'Administrateur Général', 'commune' => 'Ratoma']]],
            '${administrateur_general.domicile}',
        );

        $this->assertSame(['administrateur_general.domicile'], $vides);
    }

    /** La liste appartient au fichier produit : la version corrigée dans Word n'en hérite pas. */
    public function test_la_liste_suit_la_version(): void
    {
        $document = $this->dossier([])->documents()->create(['nom' => 'DNSV', 'categorie' => 'dnsv', 'statut' => 'a_editer']);
        $document->nouvelleVersion('x.docx', 'documents/x', ['source' => 'genere', 'champs_vides' => ['requerant.ne_a']]);
        $this->assertSame(['requerant.ne_a'], $document->fresh()->versionActuelle->champs_vides);

        $document->nouvelleVersion('y.docx', 'documents/x', ['source' => 'upload']);
        $this->assertNull($document->fresh()->versionActuelle->champs_vides);
    }

    public function test_la_migration_reprend_les_actes_deja_produits(): void
    {
        $dossier = $this->dossier([]);
        JournalActivite::enregistrer($dossier, 'Document « dnsv-sau » généré avec 2 champ(s) resté(s) vide(s) faute de donnée : …', 'creation',
            ['document' => 'dnsv-sau', 'champs_manquants' => ['requerant.ne_a', 'soc.sigle']]);
        $document = $dossier->documents()->create(['nom' => 'DNSV SAU', 'categorie' => 'dnsv', 'statut' => 'a_editer']);
        $premiere = $document->nouvelleVersion('x.docx', 'documents/x', ['source' => 'genere']);
        $seconde = $document->nouvelleVersion('y.docx', 'documents/x', ['source' => 'genere']);
        DB::table('document_versions')->where('id', $seconde->id)->update(['created_at' => now()->addHour()]);

        $migration = require database_path('migrations/2026_12_24_200000_retenir_les_champs_vides_des_actes.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('document_versions', 'champs_vides'));
        $migration->up();

        $this->assertSame(['requerant.ne_a'], $premiere->fresh()->champs_vides);
        $this->assertNull($seconde->fresh()->champs_vides);
    }

    public function test_les_blocs_gardent_leur_rang(): void
    {
        $this->assertSame(['associes.ne_a#2'], ChampsVides::retenir(['/associes'], ['associes.ne_a#2', 'associes.accord#1'], ['associes' => [['ne_a' => 'Kindia'], ['ne_a' => '']]]));
    }

    /** @return array<int, string> ce que le générateur retient, sur un vrai .docx d'une ligne */
    private function vides(array $donnees, string $texte): array
    {
        $mot = new PhpWord();
        $mot->addSection()->addText($texte);
        $base = tempnam(sys_get_temp_dir(), 'cv');
        IOFactory::createWriter($mot, 'Word2007')->save($base);

        $service = app(ActesGeneratorService::class);
        try {
            (new \ReflectionMethod($service, 'genererDepuisModele'))->invoke($service, $this->dossier($donnees), $base, $base . '.docx', 'acte');
        } finally {
            @unlink($base);
            @unlink($base . '.docx');
        }

        return (new \ReflectionProperty($service, 'champsVides'))->getValue($service);
    }

    private function dossier(array $donnees): Dossier
    {
        $type = TypeActe::firstOrCreate(['code' => 'SOC-SAU'], ['label' => 'Constitution SAU', 'categorie' => 'societe']);
        $dossier = Dossier::create(['reference' => 'TST-' . uniqid(), 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => User::factory()->create()->id, 'objet' => 'Champs vides']);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $donnees]);

        return $dossier->fresh();
    }
}
