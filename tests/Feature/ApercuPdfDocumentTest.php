<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Dossier;
use App\Models\TypeActe;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * L'aperçu d'un acte bureautique est servi **converti en PDF** (2026-12-09).
 *
 * L'aperçu lisait le `.docx` dans le navigateur. Il y manque les polices : la frise décorative
 * des statuts et de la DNSV, en Wingdings, sortait en carrés vides et en tirets. L'étude l'a
 * d'abord prise pour un défaut de ses actes, puis — une fois la frise rétablie — a constaté que
 * l'écran ne savait toujours pas la dessiner. Aucune substitution ne serait fidèle : la police
 * est propriétaire et ne se redistribue pas.
 *
 * Le serveur convertit donc par LibreOffice, déjà installé pour compter les pages des actes
 * timbrés. Ce qui est verrouillé ici tient à trois choses :
 *
 * 1. la conversion ne vit **qu'à un endroit** ({@see \App\Services\ConvertisseurPdf}) ;
 * 2. le **repli** est intact — sans convertisseur, l'aperçu sert le `.docx` comme avant, et
 *    l'écran revient à docx-preview plutôt que d'afficher le vide ;
 * 3. aucune URL supplémentaire à tenir d'accord : l'écran lit le `Content-Type` de la réponse.
 */
class ApercuPdfDocumentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function utilisateur(): User
    {
        $user = User::factory()->create(['actif' => true]);
        UserRole::create(['user_id' => $user->id, 'role' => RoleUtilisateur::Administrateur->value]);

        return $user->fresh();
    }

    private function dossierAvecActe(string $extension = 'docx'): \App\Models\DocumentFichier
    {
        $type = TypeActe::firstOrCreate(
            ['code' => 'SOC-SARLU'],
            ['label' => 'SARLU', 'categorie' => 'societe', 'actif' => true],
        );

        $dossier = Dossier::create([
            'reference'    => 'SOC-2026-' . fake()->unique()->numerify('####'),
            'type_acte_id' => $type->id,
            'etape'        => EtapeDossier::Initialisation,
            'redacteur_id' => User::factory()->create()->id,
            'objet'        => "Dossier d'essai pour l'aperçu",
        ]);

        $doc = $dossier->documents()->create([
            'nom' => 'Statuts', 'categorie' => 'statuts', 'statut' => 'edite',
        ]);

        $doc->nouvelleVersion(
            UploadedFile::fake()->createWithContent("statuts.{$extension}", 'contenu quelconque'),
            'documents/' . $dossier->reference,
        );

        return $doc->fresh();
    }

    /**
     * Sans convertisseur, rien ne change : le `.docx` est servi tel quel.
     *
     * C'est le repli, et c'est ce qui rend le changement sûr à déployer : un serveur sans
     * LibreOffice garde exactement l'aperçu d'avant.
     */
    public function test_sans_convertisseur_lapercu_sert_le_docx(): void
    {
        config(['actes.conversion_pdf.binaire' => '']);

        $doc = $this->dossierAvecActe();

        $reponse = $this->actingAs($this->utilisateur())
            ->get(route('documents.preview', $doc));

        $reponse->assertOk();
        $this->assertStringNotContainsString(
            'application/pdf',
            (string) $reponse->headers->get('content-type'),
            'Sans convertisseur, convertir est impossible : servir autre chose que le document '
            . "d'origine laisserait l'écran sans rien à afficher.",
        );
    }

    /** Un PDF n'a pas à être converti : il est déjà lisible. */
    public function test_un_pdf_nest_pas_reconverti(): void
    {
        config(['actes.conversion_pdf.binaire' => 'libreoffice']);

        $doc = $this->dossierAvecActe('pdf');

        $reponse = $this->actingAs($this->utilisateur())
            ->get(route('documents.preview', $doc));

        $reponse->assertOk();
    }

    /**
     * La conversion ne doit vivre qu'à **un** endroit.
     *
     * Deux copies divergeraient sur ce qui compte : les options passées à LibreOffice, dont le
     * profil jetable sans lequel la conversion échoue sous l'utilisateur du serveur web — une
     * panne invisible depuis un terminal, où tout marche.
     */
    public function test_la_conversion_ne_vit_qua_un_endroit(): void
    {
        $compteur = file_get_contents(app_path('Services/CompteurPagesActes.php'));

        $this->assertStringNotContainsString(
            'convert-to',
            $compteur,
            'Le compteur garde une copie de la conversion : elle divergera de celle du '
            . 'convertisseur, et la panne ne se verra que sur le serveur.',
        );

        $this->assertStringContainsString(
            '-env:UserInstallation',
            file_get_contents(app_path('Services/ConvertisseurPdf.php')),
            'Sans profil jetable, LibreOffice échoue sous l\'utilisateur du serveur web.',
        );
    }

    /**
     * L'écran choisit sa visionneuse d'après le type reçu, et non d'après un drapeau.
     *
     * Un document est sérialisé à quatre endroits : une URL de plus à tenir d'accord dans les
     * quatre aurait divergé au premier ajout, comme l'ont fait avant elle les trois moteurs de
     * rendu du questionnaire.
     */
    public function test_lecran_sadapte_au_type_recu(): void
    {
        $ecran = file_get_contents(base_path('resources/js/Components/documents/DocumentPreviewModal.jsx'));

        $this->assertStringContainsString("res.headers.get('content-type')", $ecran);
        $this->assertStringContainsString('application/pdf', $ecran);
        $this->assertStringContainsString(
            'revokeObjectURL',
            $ecran,
            'Une URL de blob non révoquée retient le PDF en mémoire pour toute la durée de la page.',
        );
    }
}
