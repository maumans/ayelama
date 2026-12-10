<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Désigner une personne, et la retirer : les deux gestes, et ce qu'ils doivent emporter.
 *
 * Deux défauts signalés le 2026-12-10, sur la même carte d'associé.
 *
 * 1. **On pouvait désigner un associé comme son propre mandataire.** Le filtre existait, mais ne
 *    couvrait qu'un des deux chemins du sélecteur : les raccourcis « Déjà dans ce dossier ».
 *    La recherche au répertoire, elle, proposait tout le monde — il suffisait de taper le nom.
 * 2. **Retirer une fiche laissait ses pièces.** Les remplacer les purgeait ; les détacher, non.
 *    Les pièces du précédent restaient listées, cochées, rattachées à personne.
 *
 * Les contrôles portent sur la **source** : ce sont des règles de câblage entre composants, que
 * ni le rendu PHP ni `vite build` ne voient. Le refus serveur, lui, est éprouvé pour de bon par
 * `RepresentationPayloadTest`.
 */
class DesignationEtDetachementTest extends TestCase
{
    private function lire(string $chemin): string
    {
        return file_get_contents(base_path($chemin));
    }

    /**
     * Le code seul, commentaires retirés.
     *
     * Les commentaires de ce dépôt racontent ce qui a cassé, et **nomment** donc ce qu'ils
     * interdisent : chercher un nom dans le fichier entier accuserait l'histoire autant que la
     * rechute. Premier essai de ce test, d'ailleurs — il butait sur sa propre explication.
     */
    private function codeSeul(string $chemin): string
    {
        $source = $this->lire($chemin);

        return preg_replace(
            ['#/\*.*?\*/#s', '#^\s*//.*$#m', '#\{/\*.*?\*/\}#s'],
            '',
            $source,
        );
    }

    /** Le sélecteur applique l'exclusion aux **deux** chemins, et refuse par sécurité. */
    public function test_le_selecteur_exclut_sur_les_deux_chemins(): void
    {
        $picker = $this->lire('resources/js/Components/ui/client-picker.jsx');

        $this->assertStringContainsString(
            'interdits = []',
            $picker,
            "Le sélecteur n'accepte plus d'exclusion : l'appelant devra de nouveau filtrer lui-même "
            . 'la seule liste qu\'il prépare, et la recherche au répertoire laissera passer.',
        );

        // Trois usages attendus : le garde de `choisir`, la liste des raccourcis, les résultats.
        $this->assertGreaterThanOrEqual(
            3,
            substr_count($picker, 'raisonInterdite'),
            'L\'exclusion ne couvre plus les deux listes et le garde de sélection. C\'est '
            . 'exactement par le chemin non couvert que le défaut est passé.',
        );

        $this->assertStringContainsString(
            'if (raisonInterdite(client)) return;',
            $picker,
            'Le garde de `choisir` a disparu : un troisième chemin vers une fiche ne buterait '
            . 'sur rien.',
        );
    }

    /**
     * L'ancienne demi-règle ne doit pas revenir.
     *
     * `personnesPouvantRepresenter()` filtrait la liste des raccourcis et avait l'air complète.
     * Elle a été supprimée plutôt que laissée à côté de la nouvelle : qui l'appellerait croirait
     * le cas traité.
     */
    public function test_la_demi_regle_na_pas_ete_laissee_a_cote(): void
    {
        $sources = [
            'resources/js/lib/partiesPayload.js',
            'resources/js/Pages/Dossiers/Create.jsx',
            'resources/js/Pages/Dossiers/Show.jsx',
            'resources/js/Components/ui/RepeatableGroup.jsx',
        ];

        foreach ($sources as $chemin) {
            $source = $this->codeSeul($chemin);

            $this->assertStringNotContainsString(
                'personnesPouvantRepresenter(',
                $source,
                "{$chemin} appelle de nouveau la demi-règle : elle ne filtre que les raccourcis, "
                . 'et la recherche au répertoire reste ouverte.',
            );
        }
    }

    /** Les trois écrans qui proposent un mandataire passent l'exclusion. */
    public function test_les_trois_ecrans_excluent_la_personne_representee(): void
    {
        foreach ([
            'resources/js/Components/ui/RepeatableGroup.jsx',
            'resources/js/Pages/Dossiers/Create.jsx',
            'resources/js/Pages/Dossiers/Show.jsx',
        ] as $chemin) {
            $this->assertStringContainsString(
                'interditsPourRepresentant(',
                $this->lire($chemin),
                "{$chemin} ne passe plus d'exclusion au sélecteur de mandataire : la personne "
                . 'représentée redevient désignable comme son propre représentant.',
            );
        }

        $this->assertStringContainsString(
            'interdits={interdits}',
            $this->lire('resources/js/Components/ui/client-role-section.jsx'),
            "ClientRoleSection ne relaie plus l'exclusion : les écrans la passent dans le vide.",
        );
    }

    /**
     * Les quatre détachements rendent les pièces.
     *
     * Quatre, et non un : la ligne de bloc et sa sous-section représentant, puis la section
     * scalaire dans chacun des deux écrans de questionnaire.
     */
    public function test_les_quatre_detachements_purgent_les_pieces(): void
    {
        $bloc = $this->lire('resources/js/Components/ui/RepeatableGroup.jsx');

        foreach ([
            ['unlinkClient = (idx) => {', "onPersonneChangee?.(idx, 'partie');"],
            ['unlinkClientRepresentant = (idx) => {', "onPersonneChangee?.(idx, 'representant');"],
        ] as [$entete, $purge]) {
            $depuis = strpos($bloc, $entete);
            $this->assertNotFalse($depuis, "Le détachement « {$entete} » a disparu de RepeatableGroup.");

            $this->assertStringContainsString(
                $purge,
                substr($bloc, $depuis, 400),
                "Le détachement « {$entete} » ne purge plus les pièces : celles du précédent "
                . 'resteront cochées, rattachées à personne.',
            );
        }

        $creation = $this->lire('resources/js/Pages/Dossiers/Create.jsx');
        $depuis   = strpos($creation, 'const unlinkClientFromSection = (role) => {');
        $this->assertNotFalse($depuis);
        $this->assertStringContainsString('oublierPiecesDuGroupe(role);', substr($creation, $depuis, 300));

        $modale = $this->lire('resources/js/Pages/Dossiers/Show.jsx');
        $depuis = strpos($modale, 'const unlinkClientFromSection = (role) => {');
        $this->assertNotFalse($depuis);
        $this->assertStringContainsString('sansGroupe(prev, role)', substr($modale, $depuis, 300));
    }
}
