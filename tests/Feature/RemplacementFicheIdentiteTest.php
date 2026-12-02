<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Changer de titulaire efface ce que la nouvelle fiche ne porte pas.
 *
 * Le défaut, reproduit à l'écran le 2026-12-02 : l'associé unique d'un dossier a été rattaché à
 * une fiche neuve ne portant qu'un nom. Les projections d'identité ignorent les valeurs vides —
 * c'est voulu, pour qu'attacher une fiche à une identité déjà tapée ne perde pas la frappe. Mais
 * au **remplacement**, ce silence conserve les valeurs du précédent : l'acte aurait écrit
 * « ZZTEST, né à Kissidougou le 22/10/1985, CNI GN0012345 » — le lieu, la date de naissance et le
 * **numéro de pièce d'identité** d'une autre personne, sous un nom différent.
 *
 * Rien ne pouvait le signaler : le champ est masqué dès qu'une fiche est liée, donc invisible, et
 * le blocant « à compléter sur la fiche » ne se déclenche que sur une valeur **vide** — ici elle
 * ne l'était pas, seulement fausse. C'est ce qui a rendu le cas masqué inatteignable et conduit à
 * cette mesure.
 *
 * ⚠️ La reprojection n'est **pas** concernée, et ce test le vérifie aussi : `reappliquerFiche()`
 * et `ClientProjectionService` reprojettent la *même* personne. Y vider effacerait en masse des
 * données saisies il y a des mois, sur tous les dossiers liés, au premier enregistrement d'une
 * fiche — c'est exactement l'inverse du service rendu.
 */
class RemplacementFicheIdentiteTest extends TestCase
{
    private const MAPPEURS = 'resources/js/lib/clientFields.js';

    /** Les six gestes de rattachement, et le rôle que chacun tient. */
    private const RATTACHEMENTS = [
        'resources/js/Pages/Dossiers/Show.jsx'             => 2,
        'resources/js/Pages/Dossiers/Create.jsx'           => 2,
        'resources/js/Components/ui/RepeatableGroup.jsx'   => 2,
    ];

    public function test_les_deux_mappeurs_acceptent_le_remplacement(): void
    {
        $source = file_get_contents(base_path(self::MAPPEURS));

        foreach (['mapClientToPrefixedFields', 'mapClientToRepeatableItem'] as $mappeur) {
            $this->assertMatchesRegularExpression(
                '/export function ' . $mappeur . '\([^)]*\{ remplacement = false \} = \{\}\)/s',
                $source,
                "{$mappeur}() doit accepter `remplacement` : sans lui, changer de titulaire laisse "
                . "l'identité du précédent dans un champ masqué, donc invisible.",
            );
        }

        // Et le silence de la fiche doit bien devenir une valeur quand on remplace.
        $this->assertSame(
            2,
            preg_match_all("/if \(remplacement\) (?:values|item)\[id\] = '';/", $source),
            "Les deux mappeurs doivent émettre la chaîne vide au remplacement — une seule moitié "
            . 'corrigée laisse les blocs répétables ou les sections scalaires en défaut.',
        );
    }

    public function test_chaque_geste_de_rattachement_transmet_le_remplacement(): void
    {
        foreach (self::RATTACHEMENTS as $fichier => $attendus) {
            $source = file_get_contents(base_path($fichier));

            $this->assertSame(
                $attendus,
                preg_match_all('/remplacement[,:} ]/', $source) > 0
                    ? substr_count($source, 'remplacement:') + substr_count($source, '{ remplacement }')
                    : 0,
                "{$fichier} doit transmettre `remplacement` à ses {$attendus} rattachements (la "
                . 'personne et son représentant). Un seul traité, et le mandataire garde le lieu '
                . "de naissance de l'ancien.",
            );
        }
    }

    public function test_la_reprojection_ne_vide_jamais(): void
    {
        $js = file_get_contents(base_path('resources/js/lib/partiesPayload.js'));

        $this->assertSame(
            1,
            preg_match('/export function reappliquerFiche\(.*?\n\}/s', $js, $m),
            'reappliquerFiche() est introuvable : ce test ne sait plus où regarder.',
        );

        $this->assertStringNotContainsString(
            'remplacement',
            $m[0],
            'reappliquerFiche() reprojette la **même** personne après correction de sa fiche : y '
            . 'vider effacerait des données saisies de longue date sur tous les dossiers liés.',
        );

        $php = file_get_contents(app_path('Services/ClientProjectionService.php'));

        $this->assertStringContainsString(
            "if (\$valeur !== null && \$valeur !== '') {",
            $php,
            'ClientProjectionService doit continuer à ignorer les valeurs vides, pour la même '
            . 'raison : il reprojette, il ne remplace pas.',
        );
    }
}
