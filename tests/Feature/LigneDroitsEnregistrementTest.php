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
 * ⚠️ Ce test verrouille aussi la **distinction** entre deux mentions que l'écran ne doit pas
 * confondre : `a_confirmer` dit que l'étude n'a pas de tarif pour la ligne, une incertitude de
 * l'étude ; `montantConnuAuRetour()` dit que le montant est déterminé mais viendra des Impôts.
 * Les écrire pareil mentirait au client sur la nature de l'incertitude.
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

    /** Les deux mentions sont distinctes à l'écran, et le restent. */
    public function test_les_deux_mentions_ne_se_confondent_pas(): void
    {
        $facture = file_get_contents(app_path('Models/Facture.php'));

        foreach (['montantAConfirmer', 'montantAuRetour'] as $drapeau) {
            $this->assertStringContainsString(
                "'{$drapeau}'",
                $facture,
                "La ligne doit porter {$drapeau} jusqu'à l'écran.",
            );
        }

        $ecran = file_get_contents(base_path('resources/js/Pages/Dossiers/Show.jsx'));

        $this->assertStringContainsString('montant à confirmer', $ecran);
        $this->assertStringContainsString('montant connu au retour', $ecran);
    }

    /**
     * Enregistrer un retour sans montant est légitime — les Impôts n'ont pas toujours liquidé —
     * mais le taire ne l'est pas : le clerc ne pouvait pas savoir si la complémentaire existait.
     */
    public function test_un_retour_sans_montant_ne_se_fait_plus_en_silence(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/FormaliteController.php'));

        $this->assertSame(
            1,
            preg_match(
                '/if \(! is_numeric\(\$montant\).*?\{(.*?)\n        \}/s',
                $source,
                $garde,
            ),
            'La garde du montant de droits est introuvable : ce test ne sait plus où regarder.',
        );

        $this->assertStringContainsString(
            'montantConnuAuRetour',
            $garde[1],
            "Un retour sans montant de droits doit le dire quand le barème en attendait un, au "
            . "lieu de rendre une chaîne vide que personne ne voit.",
        );
    }
}
