<?php

namespace Tests\Feature;

use App\Models\Partie;
use Tests\TestCase;

/**
 * « Rôle → pièces requises » — une règle, un détenteur (2026-09-24).
 *
 * La règle était recopiée à **quatre** endroits, et les quatre avaient divergé :
 *
 *  • `RepeatableGroup.jsx` ne couvrait que 3 des 7 rôles — cédants, cessionnaires,
 *    souscripteurs et gérants entrants n'affichaient aucune pièce avant création, alors que
 *    le serveur les exige ensuite et bloque la sortie d'Initialisation ;
 *  • `Create.jsx` et `Show.jsx` portaient une liste blanche de sept rôles (bailleur,
 *    locataire, vendeur, acheteur, liquidateur, créancier, débiteur) dont **aucun** n'a de
 *    jeu déclaré côté PHP : la section restait vide sans que rien ne le dise ;
 *  • `show()` ne passait même pas la prop, si bien qu'ajouter une personne depuis la modale
 *    d'édition n'offrait jamais de déposer ses pièces.
 *
 * Aucune de ces divergences n'était visible : une pièce jamais demandée ne produit pas
 * d'erreur, elle produit un dossier bloqué plus tard, à l'étape suivante, sans motif lisible.
 * D'où ces tests, qui interdisent la recopie plutôt que de vérifier qu'elle est correcte.
 *
 * Modèle suivi : ListesMatrimonialesTest (extraction par regex des sources JS, sans exécuter
 * de JavaScript) et PariteRenduQuestionnaireTest (interdiction de redéclarer).
 */
class PiecesRequisesParRoleTest extends TestCase
{
    private function source(string $chemin): string
    {
        $absolu = base_path($chemin);
        $this->assertFileExists($absolu, "Fichier attendu : {$chemin}");

        return file_get_contents($absolu);
    }

    /** Le code d'un module JS, commentaires retirés. */
    private function codeSansCommentaires(string $chemin): string
    {
        return preg_replace('#(//[^\n]*|/\*.*?\*/)#s', '', $this->source($chemin));
    }

    /** Les `clientRole: '…'` déclarés par le schéma de questionnaire. */
    private function rolesDuSchema(): array
    {
        preg_match_all(
            "/clientRole:\s*'([^']+)'/",
            $this->source('resources/js/data/questionnaires.js'),
            $captures,
        );

        $roles = array_values(array_unique($captures[1]));
        sort($roles);

        $this->assertNotEmpty($roles, 'Aucun clientRole trouvé — le regex a-t-il cessé de correspondre ?');

        return $roles;
    }

    // ── Le garde-fou central ─────────────────────────────────────────────────

    public function test_le_resolveur_js_ne_porte_aucune_regle_en_dur(): void
    {
        // Commentaires retirés : ils nomment délibérément rôles et jeux pour expliquer
        // d'où vient le module.
        $code = $this->codeSansCommentaires('resources/js/lib/piecesRequises.js');

        foreach (array_keys(Partie::piecesRequisesParCle()) as $jeu) {
            $this->assertStringNotContainsString(
                "'{$jeu}'",
                $code,
                "Le résolveur JS ne doit connaître aucun nom de jeu. « {$jeu} » y est écrit en dur : "
                . 'la règle doit venir du serveur (Partie::reglesPiecesRequises()).',
            );
        }

        foreach (array_keys(Partie::jeuParRole()) as $role) {
            $this->assertStringNotContainsString(
                "'{$role}'",
                $code,
                "Le résolveur JS ne doit connaître aucun rôle. « {$role} » y est écrit en dur.",
            );
        }
    }

    public function test_aucun_ecran_ne_recalcule_la_categorie_de_pieces(): void
    {
        $ecrans = [
            'resources/js/Pages/Dossiers/Create.jsx',
            'resources/js/Pages/Dossiers/Show.jsx',
            'resources/js/Components/ui/RepeatableGroup.jsx',
        ];

        foreach ($ecrans as $ecran) {
            $code = $this->codeSansCommentaires($ecran);

            foreach (['categorieRole', "'associe_physique'", "'associe_morale'"] as $marqueur) {
                $this->assertStringNotContainsString(
                    $marqueur,
                    $code,
                    "{$ecran} recompose la règle « rôle → pièces » ({$marqueur}). "
                    . 'Passez par piecesRequisesPour() de lib/piecesRequises.js.',
                );
            }
        }
    }

    public function test_les_appelants_passent_par_le_resolveur(): void
    {
        foreach ([
            'resources/js/Pages/Dossiers/Create.jsx',
            'resources/js/Pages/Dossiers/Show.jsx',
            'resources/js/Components/ui/RepeatableGroup.jsx',
        ] as $ecran) {
            $this->assertStringContainsString(
                'piecesRequisesPour',
                $this->source($ecran),
                "{$ecran} doit résoudre ses pièces via piecesRequisesPour().",
            );
        }

        // Une seule traduction « Personne morale » vers `morale`. Il y en avait deux.
        $this->assertStringContainsString(
            'typePersonneCanonique',
            $this->source('resources/js/lib/partiesPayload.js'),
        );
    }

    // ── Couverture des rôles ─────────────────────────────────────────────────

    public function test_tout_clientRole_du_schema_est_classe_cote_serveur(): void
    {
        $classes = array_merge(array_keys(Partie::jeuParRole()), Partie::rolesSansPieces());

        foreach ($this->rolesDuSchema() as $role) {
            $this->assertContains(
                $role,
                $classes,
                "Le rôle « {$role} » du questionnaire n'est classé nulle part. Ajoutez-le à "
                . "Partie::JEU_PAR_ROLE s'il exige des pièces, ou à Partie::ROLES_SANS_PIECES "
                . "avec le motif. Un rôle oublié est indistinguable d'un rôle sans pièce — "
                . 'c\'est ainsi que cedant, cessionnaire, souscripteur et gerant_entrant sont '
                . 'restés sans checklist.',
            );
        }
    }

    public function test_un_role_ne_peut_pas_etre_a_la_fois_avec_et_sans_pieces(): void
    {
        $this->assertSame(
            [],
            array_values(array_intersect(array_keys(Partie::jeuParRole()), Partie::rolesSansPieces())),
            'Un rôle déclaré dans les deux tables rend la règle ambiguë.',
        );
    }

    // ── La règle servie ──────────────────────────────────────────────────────

    public function test_les_deux_ecrans_recoivent_la_meme_regle(): void
    {
        // Assertion sur la source et non sur une requête HTTP : ce qu'on veut interdire, c'est
        // que l'un des deux écrans reconstruise sa prop autrement — ce qui était précisément
        // le cas, show() ne la passant pas du tout.
        $controleur = $this->source('app/Http/Controllers/DossierController.php');

        $this->assertSame(
            2,
            preg_match_all('/\'piecesRequises\' => Partie::reglesPiecesRequises\((\$dossier)?\)/', $controleur),
            'create() et show() doivent servir la règle par le même accesseur, et aucun autre.',
        );
    }

    public function test_la_regle_servie_est_complete_et_coherente(): void
    {
        $regles = Partie::reglesPiecesRequises();

        $this->assertSame(['jeux', 'parRole', 'moraleParRole', 'parMotif', 'roleRepresentant', 'selonQuestionnaire', 'parTypeActe', 'parLigne'], array_keys($regles));

        // Une condition qui retire une pièce inconnue du jeu ne retirerait rien, en silence.
        foreach ($regles['selonQuestionnaire'] as $role => $conditions) {
            // Les pièces du rôle, plus celles qu'un type d'acte lui ajoute (le bien vendu).
            $jeux = [$regles['parRole'][$role], ...array_filter(array_column($regles['parTypeActe'], $role)),
                ...array_merge(...array_map(fn (array $r) => array_column($r, 'jeu'), array_column($regles['parLigne'], $role)))];
            $connues = array_merge(...array_map(fn (string $jeu) => array_keys($regles['jeux'][$jeu]), $jeux));
            foreach ($conditions as $condition) {
                $this->assertSame([], array_diff($condition['retire'], $connues));
            }
        }

        $jeuxDesMotifs = array_filter(array_column($regles['parMotif'], 'ajoute'));

        foreach ([...array_values($regles['parRole']), ...array_values($regles['moraleParRole']), ...$jeuxDesMotifs] as $jeu) {
            $this->assertArrayHasKey(
                $jeu,
                $regles['jeux'],
                "Le jeu « {$jeu} » est désigné par une règle mais absent de PIECES_REQUISES : "
                . 'le frontend résoudrait une liste vide sans le signaler.',
            );
        }
    }

    /**
     * La règle servie, rejouée comme `piecesRequisesPour()` (JS) la compose, doit donner
     * exactement ce que le serveur exigera — pour chaque rôle, chaque nature, chaque motif.
     *
     * Né du retour R06 (2026-11-16) : le motif de représentation n'était pas servi, et
     * l'assistant ne demandait jamais la procuration d'une personne représentée. Tant que la
     * composition est rejouée ici sur tout le produit cartésien, une règle ajoutée d'un seul
     * côté fait échouer ce test au lieu de bloquer un dossier.
     */
    public function test_la_composition_js_rejouee_egale_la_regle_serveur(): void
    {
        $regles = Partie::reglesPiecesRequises();

        $rejouer = function (string $role, string $type, ?string $motif) use ($regles): array {
            $jeu = ($type === 'morale' ? ($regles['moraleParRole'][$role] ?? null) : null)
                ?? ($regles['parRole'][$role] ?? null);
            $pieces = $jeu ? ($regles['jeux'][$jeu] ?? []) : [];

            $regleMotif = $motif ? ($regles['parMotif'][$motif] ?? null) : null;
            if (! $regleMotif) return $pieces;

            foreach ($regleMotif['retire'] as $categorie) unset($pieces[$categorie]);

            return [...$pieces, ...($regleMotif['ajoute'] ? ($regles['jeux'][$regleMotif['ajoute']] ?? []) : [])];
        };

        $motifs = [null, ...array_map(fn ($m) => $m->value, \App\Enums\MotifRepresentation::cases())];

        foreach (array_keys(Partie::jeuParRole()) as $role) {
            foreach (['physique', 'morale'] as $type) {
                foreach ($motifs as $motif) {
                    $partie = new Partie(['role' => $role, 'type_personne' => $type, 'representation_motif' => $motif]);

                    $this->assertSame(
                        $partie->piecesRequisesDefinition(),
                        $rejouer($role, $type, $motif),
                        "Rôle {$role}, {$type}, motif " . ($motif ?? 'aucun')
                        . ' : l\'écran et le serveur ne demandent pas les mêmes pièces.',
                    );
                }
            }
        }
    }

    public function test_une_personne_morale_recoit_le_jeu_societe(): void
    {
        // Le comportement que le résolveur JS doit reproduire à l'identique.
        $this->assertArrayHasKey('pv_ag', Partie::piecesRequisesPour('associe', 'morale'));
        $this->assertArrayHasKey('cni', Partie::piecesRequisesPour('associe', 'physique'));

        // `gerant_entrant` n'admet pas la personne morale : la gérance d'une SARL est exercée
        // par une personne physique.
        $this->assertArrayNotHasKey('gerant_entrant', Partie::jeuMoraleParRole());
    }

    /**
     * Le panneau d'étape et le serveur doivent compter les **mêmes** manques.
     *
     * `DossierStepService::erreursDeConstitution()` passe par
     * `Partie::aUnePieceBloquanteManquante()`, qui ignore les pièces dont l'étude n'a pas arrêté
     * la nature (`PIECES_A_CONFIRMER`). `getStepBlockers()` (Dossiers/Show.jsx) les comptait,
     * lui : le panneau annonçait un blocage là où « Avancer » serait passé. Constaté le
     * 2026-12-02, sur la procuration d'un associé unique.
     *
     * Le JS ne doit toujours **réécrire aucune règle** : il lit `a_confirmer`, servi par
     * `piecesChecklist()`. Ce test vérifie les deux moitiés — que la clé est bien servie, et
     * que l'écran la lit.
     */
    public function test_le_panneau_d_etape_ignore_les_pieces_a_confirmer_comme_le_serveur(): void
    {
        $this->assertNotEmpty(
            Partie::PIECES_A_CONFIRMER,
            'Sans pièce à confirmer, ce test ne prouve rien : retirez-le avec la notion.',
        );

        $source = file_get_contents(base_path('resources/js/Pages/Dossiers/Show.jsx'));

        $this->assertSame(
            1,
            preg_match('/function getStepBlockers\(.*?
\}/s', $source, $m),
            "getStepBlockers() est introuvable dans Dossiers/Show.jsx : ce test ne sait plus où "
            . 'lire le décompte des pièces, mettez-le à jour en même temps.',
        );

        $this->assertStringContainsString(
            'a_confirmer',
            $m[0],
            "getStepBlockers() compte les pièces manquantes sans lire `a_confirmer` : il "
            . 'annoncera un blocage que DossierStepService::erreursDeConstitution() ne pose pas, '
            . "et le clerc cherchera une pièce qui n'empêche rien.",
        );

        // La clé doit rester servie : la lire ne sert à rien si la checklist cesse de l'émettre.
        $partie = new Partie(['role' => 'associe_unique', 'type_personne' => 'physique']);
        $partie->setRelation('pieces', collect());

        $checklist = $partie->piecesChecklist();

        $this->assertNotEmpty($checklist, 'Jeu de pièces attendu pour un associé unique.');
        $this->assertArrayHasKey(
            'a_confirmer',
            $checklist[0],
            'piecesChecklist() ne sert plus `a_confirmer` : le panneau ne peut plus distinguer '
            . 'un manque bloquant de ce qui doit seulement être signalé.',
        );
    }
}
