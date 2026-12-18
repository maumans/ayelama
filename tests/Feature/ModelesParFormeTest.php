<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\DocumentFichier;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Un gabarit de constitution sert sa forme, et l'écran Modèles ne défait pas ce qu'il ne touche pas.
 *
 * Né de la séance du 2026-12-02 sur l'écran Modèles, relevée le 2026-12-10
 * (`docs/kit-modeles/09`) : l'insertion SARL renommée « Insertion au JORG », son fichier remplacé
 * par l'insertion SARLU de juillet et rattachée à huit procédures — toute SAS recevait une
 * insertion qui la déclarait SARLU ; et un gabarit resté actif sans aucun rattachement, l'effet
 * de l'interrupteur Actif/Inactif qui réécrivait les rattachements à vide.
 */
class ModelesParFormeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(\Database\Seeders\TypeActeSeeder::class);
    }

    // ── La règle ─────────────────────────────────────────────────────────────

    public function test_la_forme_se_lit_dans_le_nom_comme_dans_le_fichier(): void
    {
        $this->assertSame(['SARLU'], ModeleActe::formesDesignees('Insertion au JORG', 'insertion-sarlu-balises.docx'));
        $this->assertSame(['SARLU'], ModeleActe::formesDesignees('Gabarit', 'modeles/INSERTION_SARLU_balises.docx'));
        $this->assertSame(['SARL'], ModeleActe::formesDesignees('Statuts de SARL', null));
        $this->assertSame(['SAS'], ModeleActe::formesDesignees('RCCM SAS', 'modeles/societe/rccm-sas.docx'));
        $this->assertSame([], ModeleActe::formesDesignees('Insertion au JORG dissolution', 'modeles/societe/insertion-dissolution.docx'));
        // « sa » en minuscules est un possessif, pas une société anonyme.
        $this->assertSame([], ModeleActe::formesDesignees('Mainlevée de sa garantie', 'modeles/mainlevee.docx'));
        // Un fichier « vente-san » ne désigne pas une SA.
        $this->assertSame([], ModeleActe::formesDesignees('Page de garde', 'modeles/vente/page-garde-vente-san.docx'));
    }

    public function test_seules_les_constitutions_d_une_autre_forme_sont_en_faute(): void
    {
        $codes = ['SOC-SARLU', 'SOC-SAS', 'SOC-MOD', 'SOC-DIS', 'VTE-IMM'];

        $this->assertSame(['SOC-SAS'], ModeleActe::rattachementsEtrangers('Insertion au JORG', 'insertion-sarlu-balises.docx', $codes));
        // Les statuts d'une SARLU servent légitimement sa modification.
        $this->assertSame([], ModeleActe::rattachementsEtrangers('Statuts SARLU', 'statuts-sarlu.docx', ['SOC-SARLU', 'SOC-MOD']));
    }

    // ── L'écran Modèles ──────────────────────────────────────────────────────

    public function test_l_interrupteur_actif_ne_detache_pas_le_gabarit(): void
    {
        $modele = $this->modele('RCCM SARLU', 'modeles/societe/rccm-sarlu.docx', 'rccm', ['SOC-SARLU', 'SOC-MOD']);

        $this->actingAs($this->administrateur())
            ->patch("/modeles/{$modele->id}", ['est_actif' => false])
            ->assertSessionHasNoErrors();

        $this->assertFalse($modele->fresh()->est_actif);
        $this->assertSame(2, $modele->rattachements()->count(), "L'interrupteur a détaché le gabarit de ses procédures.");

        $this->actingAs($this->administrateur())->patch("/modeles/{$modele->id}", ['est_actif' => true]);

        $this->assertSame(2, $modele->rattachements()->count());
    }

    public function test_un_gabarit_de_sarlu_ne_peut_pas_servir_une_sas(): void
    {
        $modele = $this->modele('Insertion au JORG', 'insertion-sarlu-balises.docx', 'insertion', ['SOC-SARLU']);

        $this->actingAs($this->administrateur())
            ->patch("/modeles/{$modele->id}", ['type_acte_ids' => [$this->type('SOC-SARLU'), $this->type('SOC-SAS')]])
            ->assertSessionHasErrors('type_acte_ids');

        $this->assertSame(['SOC-SARLU'], $modele->fresh()->typesActes->pluck('code')->all());
    }

    public function test_un_televersement_ne_peut_pas_contourner_la_regle(): void
    {
        $modele = $this->modele('Insertion au JORG', 'modeles/societe/insertion-sas.docx', 'insertion', ['SOC-SAS']);

        $this->actingAs($this->administrateur())
            ->patch("/modeles/{$modele->id}", ['fichier' => $this->docx('INSERTION_SARLU_balises.docx')])
            ->assertSessionHasErrors('type_acte_ids');

        $this->assertSame('modeles/societe/insertion-sas.docx', $modele->fresh()->chemin_fichier);
        $this->assertFalse(Storage::disk('local')->exists('modeles/insertion-sarlu-balises.docx'), 'Le fichier refusé a été écrit.');
    }

    public function test_un_gabarit_mal_rattache_peut_toujours_etre_desactive(): void
    {
        $modele = $this->modele('Insertion au JORG', 'insertion-sarlu-balises.docx', 'insertion', ['SOC-SARLU', 'SOC-SAS']);

        $this->actingAs($this->administrateur())
            ->patch("/modeles/{$modele->id}", ['est_actif' => false])
            ->assertSessionHasNoErrors();

        $this->assertFalse($modele->fresh()->est_actif);
    }

    public function test_remplacer_le_fichier_d_un_duplicata_ne_supprime_pas_celui_de_l_original(): void
    {
        $original = $this->modele('RCCM SARLU', 'modeles/rccm-sarlu-balises.docx', 'rccm', ['SOC-SARLU']);
        $admin    = $this->administrateur();

        $this->actingAs($admin)->post("/modeles/{$original->id}/dupliquer");
        $copie = ModeleActe::where('nom', 'Copie de RCCM SARLU')->firstOrFail();

        $this->actingAs($admin)
            ->patch("/modeles/{$copie->id}", ['fichier' => $this->docx('rccm-sarlu-v3.docx')])
            ->assertSessionHasNoErrors();

        $this->assertTrue(
            Storage::disk('local')->exists('modeles/rccm-sarlu-balises.docx'),
            "Le fichier partagé a été supprimé : l'original reste actif sans gabarit.",
        );
    }

    // ── La remise en ordre du 2026-12-10 ─────────────────────────────────────

    public function test_la_migration_rend_son_insertion_a_chaque_forme(): void
    {
        // L'état laissé le 2026-12-02 : la ligne générique, rattachée à huit procédures.
        Storage::disk('local')->put('modeles/insertion-sarlu-balises.docx', 'juillet');
        $generique = $this->modele(
            'Insertion au JORG', 'insertion-sarlu-balises.docx', 'insertion',
            ['SOC-SARLU', 'SOC-SARL', 'SOC-SA', 'SOC-SAS', 'SOC-SASU', 'SOC-SNC', 'SOC-GIE', 'SOC-DIS'],
        );
        $produite = $this->insertionProduite('SOC-SARLU');

        $this->migrer();

        $sarl  = ModeleActe::where('nom', 'Insertion au JORG SARL')->firstOrFail();
        $sarlu = ModeleActe::where('nom', 'Insertion au JORG SARLU')->firstOrFail();

        $this->assertSame($generique->id, $sarl->id, "La ligne générique est l'ancienne insertion SARL : elle reprend son nom.");
        $this->assertSame(['SOC-SARL'], $sarl->typesActes->pluck('code')->all());
        $this->assertSame(['SOC-SARLU'], $sarlu->typesActes->pluck('code')->all());
        $this->assertTrue($sarl->est_actif && $sarlu->est_actif);

        // Les gabarits finaux sont copiés depuis le dépôt quand le stockage ne les a pas.
        $this->assertTrue(Storage::disk('local')->exists('modeles/societe/insertion-sarl.docx'));
        $this->assertTrue(Storage::disk('local')->exists('modeles/societe/insertion-sarlu.docx'));

        // Plus aucune procédure ne reçoit l'insertion de juillet.
        $this->assertSame(0, ModeleActe::where('chemin_fichier', 'like', '%insertion-sarlu-balises%')->where('est_actif', true)->count());

        // L'acte déjà produit porte le nom de son gabarit : il ne sera pas produit une seconde fois.
        $this->assertSame('Insertion au JORG SARLU', $produite->fresh()->nom);

        // Idempotente.
        $this->migrer();
        $this->assertSame(1, ModeleActe::where('nom', 'Insertion au JORG SARLU')->count());
    }

    public function test_la_migration_est_sans_effet_sur_une_base_neuve(): void
    {
        $avant = ModeleActe::orderBy('id')->get()->toArray();

        $this->migrer();

        $this->assertSame($avant, ModeleActe::orderBy('id')->get()->toArray());
    }

    // ── Outils ───────────────────────────────────────────────────────────────

    private function migrer(): void
    {
        (require base_path('database/migrations/2026_12_10_100000_rendre_son_insertion_a_chaque_forme.php'))->up();
    }

    private function administrateur(): User
    {
        $user = User::factory()->create(['actif' => true]);
        UserRole::create(['user_id' => $user->id, 'role' => RoleUtilisateur::Administrateur->value]);

        return $user->fresh();
    }

    private function type(string $code): int
    {
        return TypeActe::where('code', $code)->firstOrFail()->id;
    }

    /** @param array<int, string> $codes */
    private function modele(string $nom, string $chemin, string $typeDocument, array $codes): ModeleActe
    {
        $stocke = str_starts_with($chemin, 'modeles/') ? $chemin : 'modeles/' . $chemin;
        if (! Storage::disk('local')->exists($stocke)) {
            Storage::disk('local')->put($stocke, 'gabarit');
        }

        $modele = ModeleActe::create([
            'nom' => $nom, 'type_document' => $typeDocument, 'chemin_fichier' => $chemin,
            'version' => '1.0', 'est_actif' => true,
        ]);

        foreach ($codes as $code) {
            $modele->rattachements()->create(['type_acte_id' => $this->type($code), 'variante' => null]);
        }
        $modele->definirRoles([$typeDocument]);

        return $modele->fresh();
    }

    private function insertionProduite(string $code): DocumentFichier
    {
        $dossier = Dossier::create([
            'reference'    => 'SOC-2026-' . fake()->unique()->numerify('####'),
            'type_acte_id' => $this->type($code),
            'etape'        => EtapeDossier::Edition,
            'redacteur_id' => User::factory()->create()->id,
            'objet'        => 'Constitution de test',
        ]);

        return $dossier->documents()->create(['nom' => 'Insertion au JORG', 'categorie' => 'insertion', 'statut' => 'a_editer']);
    }

    private function docx(string $nom): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nom, 'PK' . str_repeat("\0", 64));
    }
}
