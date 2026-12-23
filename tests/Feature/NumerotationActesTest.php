<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\DocumentFichier;
use App\Models\Dossier;
use App\Models\JournalActivite;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\DossierStepService;
use App\Services\NumerotationActes;
use App\Support\NumeroSurActe;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;
use ZipArchive;

/**
 * Le numéro de l'étude sur les actes, `MAB/2026/0001` (décision #198) : qui l'a généré, l'année, son
 * rang. Attribué et imprimé à l'entrée aux Formalités, jamais avant, et définitif.
 */
class NumerotationActesTest extends TestCase
{
    use RefreshDatabase;

    private User $mab;

    private User $matc;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->travelTo('2026-12-23 10:00:00');
        $this->mab  = User::factory()->create(['initiales' => 'MAB']);
        $this->matc = User::factory()->create(['initiales' => 'MATC']);
    }

    private function dossier(?User $redacteur = null): Dossier
    {
        $type = TypeActe::firstOrCreate(['code' => 'TST-NUM'], ['label' => 'Type de test', 'categorie' => 'procuration']);

        return Dossier::create([
            'reference'    => 'TST-2026-' . fake()->unique()->numerify('####'),
            'type_acte_id' => $type->id,
            'etape'        => EtapeDossier::Signature,
            'redacteur_id' => ($redacteur ?? $this->matc)->id,
            'objet'        => 'Dossier de test pour la numérotation',
            'date_signature_client'  => '2026-12-23',
            'date_signature_notaire' => '2026-12-23',
        ]);
    }

    /** Un acte généré par `$auteur`. */
    private function acte(Dossier $dossier, ?User $auteur, string $nom = 'Statuts', string $categorie = 'statuts', string $ext = 'docx'): DocumentFichier
    {
        $acte   = $dossier->documents()->create(['nom' => $nom, 'categorie' => $categorie, 'statut' => 'a_editer']);
        $chemin = "documents/{$dossier->reference}/" . str($nom)->slug() . ".{$ext}";
        Storage::disk('public')->put($chemin, $ext === 'docx' ? $this->docx("Corps de {$nom}") : '%PDF-1.4 fictif');
        $acte->nouvelleVersion($chemin, "documents/{$dossier->reference}", ['source' => 'genere', 'cree_par_id' => $auteur?->id]);

        return $acte->fresh();
    }

    private function docx(string $texte): string
    {
        $word = new PhpWord();
        $word->addSection()->addText($texte);
        $tmp = tempnam(sys_get_temp_dir(), 'num');
        IOFactory::createWriter($word, 'Word2007')->save($tmp);
        $contenu = file_get_contents($tmp);
        unlink($tmp);

        return $contenu;
    }

    private function xml(DocumentFichier $acte): string
    {
        $zip = new ZipArchive();
        $zip->open(Storage::disk('public')->path($acte->fresh()->versionActuelle->chemin_fichier));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return $xml;
    }

    private function avancer(Dossier $dossier): Dossier
    {
        return app(DossierStepService::class)->avancer($dossier->fresh(), $this->mab);
    }

    public function test_le_numero_arrive_aux_formalites_et_pas_avant(): void
    {
        $dossier = $this->dossier();
        $acte    = $this->acte($dossier, $this->mab);

        $this->assertNull($acte->numero_etude);
        $this->assertStringNotContainsString('MAB/', $this->xml($acte));

        $this->assertSame(EtapeDossier::Formalites, $this->avancer($dossier)->etape);

        $acte->refresh();
        $this->assertSame('MAB/2026/0001', $acte->numero_etude);
        $this->assertTrue($acte->numero_etude_appose);
        $this->assertSame(2, $acte->versionActuelle->numero, 'La version sans numéro est conservée.');
        $this->assertSame('genere', $acte->versionActuelle->source);
        $this->assertSame(
            hash_file('sha256', Storage::disk('public')->path($acte->versionActuelle->chemin_fichier)),
            $acte->versionActuelle->hash_sha256,
        );

        // En tête du corps, dans un cadre placé par rapport à la page : hors du flux du texte.
        $this->assertMatchesRegularExpression(
            '#<w:body><w:p><w:pPr><w:framePr [^>]*w:vAnchor="page" w:hAnchor="page" w:x="567" w:y="284"/>.*?<w:t>MAB/2026/0001</w:t>#s',
            $this->xml($acte),
        );
        $this->assertStringContainsString('Corps de Statuts', $this->xml($acte));
    }

    public function test_chaque_personne_a_sa_suite_quel_que_soit_le_redacteur(): void
    {
        $un = $this->dossier();
        $a  = $this->acte($un, $this->mab, 'Statuts');
        $b  = $this->acte($un, $this->matc, 'DNSV', 'dnsv');
        $c  = $this->acte($un, $this->mab, 'RCCM', 'rccm');
        $this->avancer($un);

        $deux = $this->dossier();
        $d    = $this->acte($deux, $this->mab);
        $this->avancer($deux);

        $this->assertSame(
            ['MAB/2026/0001', 'MATC/2026/0001', 'MAB/2026/0002', 'MAB/2026/0003'],
            array_map(fn ($x) => $x->fresh()->numero_etude, [$a, $b, $c, $d]),
        );
    }

    public function test_sans_auteur_connu_le_redacteur_du_dossier(): void
    {
        $dossier = $this->dossier($this->matc);
        $acte    = $this->acte($dossier, null);
        $this->avancer($dossier);

        $this->assertSame('MATC/2026/0001', $acte->fresh()->numero_etude);
    }

    public function test_la_suite_repart_chaque_annee(): void
    {
        $dossier = $this->dossier();
        $this->acte($dossier, $this->mab);
        $this->avancer($dossier);

        $this->travelTo('2027-01-02 09:00:00');
        $suivant = $this->dossier();
        $acte    = $this->acte($suivant, $this->mab);
        $this->avancer($suivant);

        $this->assertSame('MAB/2027/0001', $acte->fresh()->numero_etude);
    }

    public function test_le_numero_survit_au_retour_en_arriere_et_a_une_correction(): void
    {
        $dossier = $this->dossier();
        $acte    = $this->acte($dossier, $this->mab);
        $this->avancer($dossier);

        app(DossierStepService::class)->reculer($dossier->fresh(), $this->mab, 'essai');

        // Le clerc télécharge l'acte numéroté, le corrige et le redépose : un seul numéro.
        $numerote = Storage::disk('public')->path($acte->fresh()->versionActuelle->chemin_fichier);
        $acte->fresh()->nouvelleVersion(new UploadedFile($numerote, 'corrige.docx', null, null, true), "documents/{$dossier->reference}", ['cree_par_id' => $this->matc->id]);
        $this->assertSame(1, substr_count($this->xml($acte), 'MAB/2026/0001'));

        // Il en redépose un sans numéro — comme le ferait une régénération : le numéro revient.
        $acte->fresh()->nouvelleVersion(UploadedFile::fake()->createWithContent('neuf.docx', $this->docx('Texte repris')), "documents/{$dossier->reference}", ['cree_par_id' => $this->matc->id]);
        $this->assertStringContainsString('MAB/2026/0001', $this->xml($acte));

        $versions = $acte->versions()->count();
        $this->avancer($dossier);

        $this->assertSame('MAB/2026/0001', $acte->fresh()->numero_etude);
        $this->assertSame($versions, $acte->versions()->count(), "Déjà numéroté : rien à refaire.");
        $this->assertSame(1, (int) DB::table('compteurs_actes')->value('dernier'));
    }

    public function test_un_acte_supprime_ne_rend_pas_son_numero(): void
    {
        $dossier = $this->dossier();
        $acte    = $this->acte($dossier, $this->mab);
        $this->avancer($dossier);
        $acte->fresh()->supprimerAvecFichiers();

        $suivant = $this->dossier();
        $nouveau = $this->acte($suivant, $this->mab);
        $this->avancer($suivant);

        $this->assertSame('MAB/2026/0002', $nouveau->fresh()->numero_etude);
    }

    public function test_deux_actes_ne_peuvent_pas_porter_le_meme_numero(): void
    {
        $dossier = $this->dossier();
        $this->acte($dossier, $this->mab)->forceFill(['numero_etude' => 'MAB/2026/0009'])->save();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->acte($dossier, $this->mab, 'DNSV')->forceFill(['numero_etude' => 'MAB/2026/0009'])->save();
    }

    public function test_un_pdf_et_un_acte_signe_sont_numerotes_sans_etre_modifies(): void
    {
        $dossier = $this->dossier();
        $pdf     = $this->acte($dossier, $this->mab, 'Statuts', 'statuts', 'pdf');
        $signe   = $this->acte($dossier, $this->mab, 'DNSV', 'dnsv');
        $signe->update(['est_signe_cachete' => true]);
        $avant = [$pdf->versionActuelle->hash_sha256, $signe->versionActuelle->hash_sha256];

        $this->avancer($dossier);

        $this->assertSame(['MAB/2026/0001', 'MAB/2026/0002'], [$pdf->fresh()->numero_etude, $signe->fresh()->numero_etude]);
        $this->assertSame($avant, [$pdf->fresh()->versionActuelle->hash_sha256, $signe->fresh()->versionActuelle->hash_sha256]);
        $this->assertFalse($pdf->fresh()->numero_etude_appose);
        $this->assertTrue(JournalActivite::where('action', 'like', 'Numéro à porter à la main%Statuts — MAB/2026/0001%')->exists());
    }

    public function test_ce_qui_n_est_pas_un_acte_n_a_pas_de_numero(): void
    {
        $dossier = $this->dossier();
        $accord  = $this->acte($dossier, $this->mab, 'Accord', 'accord_client');
        $annexe  = $this->acte($dossier, $this->mab, 'Annexe', 'annexe');
        $this->avancer($dossier);

        $this->assertNull($accord->fresh()->numero_etude);
        $this->assertNull($annexe->fresh()->numero_etude);
    }

    public function test_sans_initiales_le_dossier_s_arrete_et_nomme_la_personne(): void
    {
        $sans    = User::factory()->create(['name' => 'Aminata Sans-Initiales', 'initiales' => null]);
        $dossier = $this->dossier();
        $acte    = $this->acte($dossier, $sans);

        try {
            $this->avancer($dossier);
            $this->fail('Le passage aux Formalités devait être refusé.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Aminata Sans-Initiales', $e->errors()['initiales'][0]);
        }
        $this->assertSame(EtapeDossier::Signature, $dossier->fresh()->etape);
        $this->assertNull($acte->fresh()->numero_etude);
        // Le panneau « conditions requises » le dit avant le clic.
        $this->assertStringContainsString('Aminata', app(DossierStepService::class)->anomaliesMetier($dossier->fresh())[0]['texte']);

        $sans->update(['initiales' => 'asi']);
        $this->avancer($dossier);
        $this->assertSame('ASI/2026/0001', $acte->fresh()->numero_etude);
    }

    /** Des statuts mis à jour partent du fichier des statuts d'un autre dossier. */
    public function test_un_acte_tire_d_un_autre_ne_garde_pas_son_numero(): void
    {
        $dossier = $this->dossier();
        $acte    = $this->acte($dossier, $this->mab);
        $this->avancer($dossier);

        $copie = 'documents/copie.docx';
        Storage::disk('public')->copy($acte->fresh()->versionActuelle->chemin_fichier, $copie);
        $herite = $this->dossier()->documents()->create(['nom' => 'Statuts mis à jour', 'categorie' => 'statuts_maj']);
        $herite->nouvelleVersion($copie, 'documents', ['source' => 'genere']);

        $this->assertStringNotContainsString('MAB/2026/0001', $this->xml($herite));
        $this->assertStringContainsString('Corps de Statuts', $this->xml($herite));
    }

    public function test_un_signet_sorti_de_son_cadre_n_emporte_pas_le_texte(): void
    {
        $chemin = Storage::disk('public')->path('x.docx');
        Storage::disk('public')->put('x.docx', $this->docx('Clause importante'));
        $this->assertTrue(NumeroSurActe::accorder($chemin, 'MAB/2026/0001'));

        $zip = new ZipArchive();
        $zip->open($chemin);
        $xml = preg_replace('#<w:framePr[^>]*/>#', '', $zip->getFromName('word/document.xml'));
        $zip->addFromString('word/document.xml', str_replace('MAB/2026/0001', 'Clause ajoutée', $xml));
        $zip->close();

        $this->assertTrue(NumeroSurActe::accorder($chemin, 'MAB/2026/0001'));
        $zip->open($chemin);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertStringContainsString('Clause ajoutée', $xml);
        $this->assertSame(1, substr_count($xml, 'MAB/2026/0001'));
    }

    // ── Initiales et décompte ────────────────────────────────────────────────

    private function admin(): User
    {
        $admin = User::factory()->create(['initiales' => 'ADM']);
        $admin->syncRoles([RoleUtilisateur::Administrateur]);

        return $admin;
    }

    public function test_les_initiales_sont_obligatoires_uniques_et_sans_barre(): void
    {
        $admin = $this->admin();
        $creer = fn (?string $initiales) => $this->actingAs($admin)->post('/parametres/utilisateurs', [
            'name' => 'Mamadou Test', 'email' => fake()->unique()->safeEmail(), 'password' => 'Ayelema-2026!x',
            'roles' => [RoleUtilisateur::Clerc->value], 'initiales' => $initiales,
        ]);

        foreach ([null, '', 'M', 'mab', 'M/B', 'ÉD', 'TROPLONG'] as $refusees) {
            $creer($refusees)->assertSessionHasErrors('initiales');
        }
        $creer('mt')->assertSessionHasNoErrors();
        $this->assertTrue(User::where('initiales', 'MT')->exists());

        $this->patch("/parametres/utilisateurs/{$this->matc->id}", ['initiales' => 'MAB'])->assertSessionHasErrors('initiales');
        $this->patch("/parametres/utilisateurs/{$this->matc->id}", ['initiales' => 'MATC'])->assertSessionHasNoErrors();
        $this->patch("/parametres/utilisateurs/{$this->matc->id}", ['actif' => false])->assertSessionHasNoErrors();
    }

    /** Changer d'initiales ne réécrit rien, et personne ne reprend celles d'un numéro attribué. */
    public function test_des_initiales_deja_imprimees_ne_se_reprennent_pas(): void
    {
        $dossier = $this->dossier();
        $acte    = $this->acte($dossier, $this->mab);
        $this->avancer($dossier);
        $this->mab->update(['initiales' => 'AB']);

        $this->assertSame('MAB/2026/0001', $acte->fresh()->numero_etude);
        $this->actingAs($this->admin())
            ->patch("/parametres/utilisateurs/{$this->matc->id}", ['initiales' => 'MAB'])
            ->assertSessionHasErrors('initiales');
        $this->patch("/parametres/utilisateurs/{$this->mab->id}", ['initiales' => 'MAB'])->assertSessionHasNoErrors();
    }

    public function test_l_ecran_des_utilisateurs_compte_les_actes(): void
    {
        $dossier = $this->dossier();
        $this->acte($dossier, $this->mab, 'Statuts');
        $this->acte($dossier, $this->mab, 'DNSV', 'dnsv');
        $this->avancer($dossier);
        $sans = User::factory()->create(['initiales' => null]);

        foreach (['/parametres', '/parametres/utilisateurs'] as $url) {
            $lignes = collect($this->actingAs(User::firstWhere('initiales', 'ADM') ?? $this->admin())->get($url)
                ->viewData('page')['props']['utilisateurs'])->keyBy('id');
            $this->assertSame([2, 2], [$lignes[$this->mab->id]['actes_annee'], $lignes[$this->mab->id]['actes_total']]);
            $this->assertSame(0, $lignes[$this->matc->id]['actes_annee']);
            $this->assertNull($lignes[$sans->id]['initiales'], "Des initiales déduites du nom passeraient pour saisies.");
        }
    }
}
