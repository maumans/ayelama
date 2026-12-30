<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
use App\Models\JournalActivite;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Un acte produit sans son modèle doit **se dire**.
 *
 * ## ⚠️ Le défaut que ce test empêche de revenir
 *
 * (Depuis le 2026-12-30, plus aucun document de remplacement ne sort : seule la trace reste.)
 *
 * Quand le fichier d'un modèle manquait sur le disque, le générateur produisait un document de
 * remplacement **sans la moindre trace** : nommé comme l'acte, rangé avec les actes, et ne
 * contenant qu'une ligne en italique suivie des valeurs du questionnaire. Rien, nulle part, ne
 * distinguait un acte d'un faux acte avant de l'ouvrir.
 *
 * L'asymétrie trahissait l'oubli : le repli voisin — gabarit présent mais illisible — journalise
 * depuis toujours. Les deux causes diffèrent, la conséquence est la même, et c'est la conséquence
 * que l'étude subit.
 *
 * Mesuré le 2026-12-10 : **30 des 67 modèles** enregistrés n'avaient pas leur fichier sur le
 * disque de cette installation.
 *
 * Les deux replis sont éprouvés ici, et par leur **effet** — pas en lisant la source : c'est le
 * journal du dossier que l'étude consulte.
 */
class ModeleIntrouvableBruyantTest extends TestCase
{
    use RefreshDatabase;

    private Dossier $dossier;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $notaire = User::factory()->create();
        $type    = TypeActe::firstOrCreate(
            ['code' => 'SOC-TST'],
            ['label' => 'Type de test', 'categorie' => 'societe', 'prefixe_reference' => 'SOC'],
        );

        $this->dossier = Dossier::create([
            'reference'    => 'TST-BRUIT-' . fake()->unique()->numerify('####'),
            'type_acte_id' => $type->id,
            'etape'        => EtapeDossier::Edition,
            'redacteur_id' => $notaire->id,
            'notaire_id'   => $notaire->id,
            'objet'        => 'Modèle introuvable',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/public/documents/' . $this->dossier->reference));

        parent::tearDown();
    }

    /** Rien n'a été écrit pour ce dossier : ni acte, ni document de remplacement. */
    private function assertRienNEstProduit(?string $chemin): void
    {
        $this->assertNull($chemin);
        $dossier = storage_path('app/public/documents/' . $this->dossier->reference);
        $this->assertSame([], is_dir($dossier) ? File::files($dossier) : []);
    }

    /** Fichier absent : aucun document (2026-12-30), et le journal dit pourquoi et quoi faire. */
    public function test_un_modele_introuvable_laisse_une_trace(): void
    {
        $chemin = app(ActesGeneratorService::class)
            ->genererDocument($this->dossier, 'societe/statuts-fantome.docx', 'statuts');

        // Sans lever : la série ne doit pas s'interrompre, l'entrée en Édition produit tous les actes.
        $this->assertRienNEstProduit($chemin);

        $trace = JournalActivite::where('dossier_id', $this->dossier->id)
            ->where('type', 'generation')
            ->latest('id')
            ->first();

        $this->assertNotNull(
            $trace,
            "Aucune trace au journal : l'acte manque, et rien ne dit pourquoi.",
        );

        $this->assertStringContainsString('introuvable', $trace->action);
        $this->assertStringContainsString(
            'statuts-fantome.docx',
            $trace->action,
            'La trace ne nomme pas le modèle attendu : elle ne dit pas lequel téléverser.',
        );
        $this->assertSame('statuts-fantome.docx', $trace->meta['modele_attendu'] ?? null);
    }

    /**
     * Fichier présent mais illisible : l'autre repli, qui journalisait déjà.
     *
     * Éprouvé ici aussi, pour que la **paire** soit tenue : corriger l'un en laissant l'autre
     * muet est exactement ce qui s'était produit.
     */
    public function test_un_modele_illisible_laisse_aussi_une_trace(): void
    {
        Storage::disk('local')->put('modeles/societe/statuts-casse.docx', 'ceci nest pas un docx');

        $chemin = app(ActesGeneratorService::class)
            ->genererDocument($this->dossier, 'societe/statuts-casse.docx', 'statuts');

        $this->assertRienNEstProduit($chemin);

        $trace = JournalActivite::where('dossier_id', $this->dossier->id)
            ->where('type', 'generation')
            ->latest('id')
            ->first();

        $this->assertNotNull($trace, 'Le repli du gabarit illisible a cessé de parler.');
        $this->assertStringContainsString('illisible', $trace->action);
    }

    /** Un modèle présent et valide ne doit rien journaliser : le bruit doit rester rare. */
    public function test_une_generation_normale_ne_bruit_pas(): void
    {
        // Un .docx minimal mais réel, produit par la même bibliothèque que les actes.
        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $phpWord->addSection()->addText('Modèle de test');
        $temporaire = tempnam(sys_get_temp_dir(), 'gab') . '.docx';
        \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007')->save($temporaire);

        Storage::disk('local')->put('modeles/societe/statuts-ok.docx', file_get_contents($temporaire));
        @unlink($temporaire);

        app(ActesGeneratorService::class)
            ->genererDocument($this->dossier, 'societe/statuts-ok.docx', 'statuts');

        $this->assertSame(
            0,
            JournalActivite::where('dossier_id', $this->dossier->id)->where('type', 'generation')->count(),
            "Une génération normale journalise : le bruit cesserait d'être un signal.",
        );
    }
}
