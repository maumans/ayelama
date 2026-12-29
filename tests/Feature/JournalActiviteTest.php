<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
use App\Models\JournalActivite;
use App\Models\TypeActe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * L'historique ne doit jamais interrompre le travail qu'il raconte (erreur 500 en production le
 * 2026-12-24). SQLite n'applique pas la largeur des colonnes : on contrôle donc la longueur.
 */
class JournalActiviteTest extends TestCase
{
    use RefreshDatabase;

    public function test_une_phrase_trop_longue_est_abregee_et_gardee_entiere_a_cote(): void
    {
        $phrase = 'Document « dnsv » généré avec 18 champ(s) resté(s) vide(s) : ' . str_repeat('é', 400);

        $entree = JournalActivite::enregistrer($this->dossier(), $phrase, 'creation', ['document' => 'dnsv'])->fresh();

        $this->assertSame(JournalActivite::LONGUEUR_ACTION, mb_strlen($entree->action));
        $this->assertStringEndsWith('…', $entree->action);
        $this->assertSame($phrase, $entree->meta['action_complete']);
        $this->assertSame('dnsv', $entree->meta['document']);
    }

    public function test_une_phrase_qui_tient_n_est_pas_touchee(): void
    {
        $phrase = str_repeat('é', JournalActivite::LONGUEUR_ACTION);

        $entree = JournalActivite::enregistrer($this->dossier(), $phrase)->fresh();

        $this->assertSame($phrase, $entree->action);
        $this->assertArrayNotHasKey('action_complete', $entree->meta);
    }

    public function test_un_historique_impossible_a_ecrire_ne_bloque_rien(): void
    {
        $dossier = $this->dossier();
        \Illuminate\Support\Facades\Schema::drop('journal_activites');

        $entree = JournalActivite::enregistrer($dossier, 'Acte produit');

        $this->assertFalse($entree->exists);
    }

    private function dossier(): Dossier
    {
        $type = TypeActe::firstOrCreate(['code' => 'SOC-SAU'], ['label' => 'Constitution SAU', 'categorie' => 'societe']);

        return Dossier::create(['reference' => 'TST-' . uniqid(), 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => User::factory()->create()->id, 'objet' => 'Journal']);
    }
}
