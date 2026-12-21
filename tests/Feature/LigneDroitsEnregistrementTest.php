<?php

namespace Tests\Feature;

use App\Enums\DonneeAuRetour;
use App\Models\Bareme;
use Tests\TestCase;

/**
 * Une ligne dont le montant n'est pas encore connu doit rester sur la note.
 *
 * Signalé par l'étude le 2026-12-08, sur SOC-2026-0005 : « pourquoi je ne vois pas Droits
 * d'enregistrement des Statuts et de la DNSV alors que je l'ai ajouté — même si son montant est
 * 0 il doit apparaître ». La formalité s'affichait bien, avec ses trois pièces et sa quittance ;
 * la ligne, elle, avait **entièrement disparu** de la note.
 *
 * La cause : les droits sont liquidés par les Impôts, leur barème ne porte donc aucun tarif
 * (`montant_fixe = 0`), et `FacturationService` écartait sans un mot toute ligne calculée à zéro.
 *
 * `montantConnuAuRetour()` dit que le montant viendra des Impôts — il remplace alors le prix du
 * barème sur la note, sans mention particulière ni facture à part (choix de l'étude, 2026-12-17).
 */
class LigneDroitsEnregistrementTest extends TestCase
{
    public function test_un_bareme_qui_attend_son_montant_au_retour_se_reconnait(): void
    {
        $attendu = new Bareme(['donnees_au_retour' => ['quittance_numero', DonneeAuRetour::MontantDroits->value]]);
        $ordinaire = new Bareme(['donnees_au_retour' => ['quittance_numero']]);
        $sansRetour = new Bareme(['donnees_au_retour' => null]);

        $this->assertTrue($attendu->montantConnuAuRetour());
        $this->assertFalse($ordinaire->montantConnuAuRetour());
        $this->assertFalse($sansRetour->montantConnuAuRetour());
    }

    /**
     * ⚠️ **Aucune ligne n'est écartée parce qu'elle vaut zéro**, et la règle ne tient à aucune
     * déclaration du barème.
     *
     * La première correction du 2026-12-08 ne gardait la ligne que si le barème déclarait
     * attendre son montant au retour. Trop étroit : un barème **ajouté à la main** depuis
     * Paramètres → Barèmes & Taux ne porte pas cette déclaration, et la ligne restait
     * invisible — l'étude l'a reconstaté le jour même, sur la note déjà recalculée.
     *
     * Un barème actif et applicable a été configuré exprès : il a sa ligne. Ce qui ne s'applique
     * pas est écarté plus haut, par `actif` et `estApplicableA()`.
     */
    public function test_aucune_ligne_nest_ecartee_parce_quelle_vaut_zero(): void
    {
        $source = file_get_contents(app_path('Services/FacturationService.php'));

        $this->assertStringNotContainsString(
            '$montant <= 0',
            $source,
            'Une garde écarte de nouveau les lignes à zéro : les postes sans tarif connu — droits '
            . "d'enregistrement, publication au JAL, dépôt au greffe — disparaîtront de la note, "
            . 'alors que leurs formalités y figurent.',
        );
    }

    /**
     * Aucune mention sur la ligne de note (2026-12-17) : ni « montant connu au retour — facturé à
     * part », ni « montant à confirmer ». Un montant de barème est la valeur par défaut, modifiable
     * comme toute ligne ; l'étude a fait retirer les deux.
     */
    public function test_aucune_mention_sur_la_ligne_de_note(): void
    {
        $facture = file_get_contents(app_path('Models/Facture.php'));
        $ecran   = file_get_contents(base_path('resources/js/Pages/Dossiers/Show.jsx'));

        foreach (["'montantAConfirmer'", "'montantAuRetour'"] as $drapeau) {
            $this->assertStringNotContainsString($drapeau, $facture);
        }
        foreach (['montant à confirmer', 'facturé à part'] as $mention) {
            $this->assertStringNotContainsString($mention, $ecran);
        }
    }
}
