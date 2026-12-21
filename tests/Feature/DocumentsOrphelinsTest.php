<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\DocumentFichier;
use App\Models\Dossier;
use App\Models\Partie;
use App\Models\TypeActe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Un document ne passe pas d'un propriétaire disparu à celui qui reçoit son numéro (décision #188).
 *
 * Constaté en production le 2026-12-21 : des dossiers retirés de la base hors de l'application,
 * la numérotation repartie de bas, la nouvelle SA SOC-2026-0011 affichait « RCCM SARLU » et
 * « Statuts mis à jour » de l'ancienne modification SOC-2026-0007, qui avait le même numéro.
 */
class DocumentsOrphelinsTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_nouveau_dossier_n_herite_pas_des_documents_d_un_dossier_retire_de_la_base(): void
    {
        $ancien = $this->dossier('SOC-2026-0007');
        $doc = $this->document($ancien, 'RCCM SARLU', 'declaration_rccm');
        // Retiré hors de l'application (la corbeille, elle, garde les documents).
        DB::table('dossiers')->where('id', $ancien->id)->delete();

        $nouveau = $this->dossier('SOC-2026-0011', $ancien->id);

        $this->assertSame($ancien->id, $nouveau->id, 'Le scénario suppose un numéro réutilisé.');
        $this->assertCount(0, $nouveau->documents, 'Le nouveau dossier ne doit rien hériter.');
        $doc->refresh();
        $this->assertSame(0, $doc->documentable_id);
        $this->assertSame(Dossier::class . '#' . $ancien->id, $doc->detache_de);
        $this->assertNotNull($doc->detache_le);
        $this->assertTrue(DocumentFichier::whereKey($doc->id)->exists(), 'Détaché, jamais supprimé.');
    }

    public function test_une_nouvelle_partie_n_herite_pas_du_passeport_d_une_autre(): void
    {
        $dossier = $this->dossier('SOC-2026-0001');
        $partie = Partie::create(['dossier_id' => $dossier->id, 'role' => 'associe', 'nom' => 'Ancien client']);
        $passeport = $this->document($partie, 'Passeport', 'piece');
        DB::table('parties')->where('id', $partie->id)->delete();

        $nouvelle = new Partie(['dossier_id' => $dossier->id, 'role' => 'associe', 'nom' => 'Nouveau client']);
        $nouvelle->id = $partie->id;
        $nouvelle->save();

        $this->assertCount(0, $nouvelle->fresh()->pieces);
        $this->assertSame(0, $passeport->fresh()->documentable_id);
    }

    public function test_la_commande_liste_d_abord_puis_detache_sur_demande(): void
    {
        $dossier = $this->dossier('SOC-2026-0010');
        $legitime = $this->document($dossier, 'Statuts SA', 'statuts');
        // Hérité avant la garde : plus ancien que le dossier qui le porte.
        $herite = $this->document($dossier, 'Accord client', 'accord_client');
        DB::table('document_fichiers')->where('id', $herite->id)->update(['created_at' => '2026-09-14 14:57:02']);
        // Propriétaire disparu.
        $perdu = DocumentFichier::create(['documentable_type' => Dossier::class, 'documentable_id' => 999, 'nom' => 'DNSV', 'categorie' => 'dnsv']);

        $this->artisan('documents:orphelins')->expectsOutputToContain('2 document(s) orphelin(s).')->assertSuccessful();
        $this->assertSame($dossier->id, $herite->fresh()->documentable_id, 'Sans --detacher, rien ne change.');

        $this->artisan('documents:orphelins', ['--detacher' => true])->expectsOutputToContain('2 document(s) détaché(s)')->assertSuccessful();
        $this->assertSame(0, $herite->fresh()->documentable_id);
        $this->assertSame(0, $perdu->fresh()->documentable_id);
        $this->assertSame($dossier->id, $legitime->fresh()->documentable_id, 'Un document légitime reste à sa place.');

        $this->artisan('documents:orphelins')->expectsOutputToContain('Aucun document orphelin.')->assertSuccessful();
    }

    public function test_un_dossier_a_la_corbeille_garde_ses_documents(): void
    {
        $dossier = $this->dossier('SOC-2026-0002');
        $doc = $this->document($dossier, 'Statuts', 'statuts');
        $dossier->delete();

        $this->artisan('documents:orphelins')->expectsOutputToContain('Aucun document orphelin.')->assertSuccessful();
        $this->assertSame($dossier->id, $doc->fresh()->documentable_id);
    }

    private function dossier(string $reference, ?int $id = null): Dossier
    {
        $type = TypeActe::firstOrCreate(['code' => 'SOC-SA'], ['label' => 'SA', 'categorie' => 'societe']);
        $d = new Dossier([
            'reference' => $reference, 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Initialisation,
            'redacteur_id' => User::factory()->create()->id, 'objet' => 'Test',
        ]);
        if ($id !== null) {
            $d->id = $id;
        }
        $d->save();

        return $d->fresh();
    }

    private function document($proprietaire, string $nom, string $categorie): DocumentFichier
    {
        // `documents()` pour un dossier, `pieces()` pour une partie.
        $relation = $proprietaire instanceof Partie ? $proprietaire->pieces() : $proprietaire->documents();

        return $relation->create(['nom' => $nom, 'categorie' => $categorie]);
    }
}
