<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Ce que le questionnaire déduit au lieu de le faire saisir.
 *
 * Recensement du 2026-12-02 (voir `docs/RECENSEMENT-AUTOMATISME-2026-12-02.md`), demandé par
 * l'étude après avoir vu « Nombre de parts » saisi à la main sur chaque associé.
 *
 * Deux garde-fous, pour deux défauts de nature différente :
 *
 * 1. **La valeur nominale est un quotient, pas une donnée.** Son calcul vivait en dur dans
 *    l'assistant de création — le seul des trois moteurs de rendu à l'avoir. Conséquences
 *    mesurées : le champ était `readonly` dans les six questionnaires de création et librement
 *    saisissable dans celui de modification, et surtout il était **mort dans le formulaire
 *    public** — grisé, vide, marqué obligatoire, impossible à remplir pour le client.
 *
 * 2. **Le registre connaît les parts détenues** — 19 associés sur 19 — et elles étaient saisies
 *    à la main sur chaque cédant, ce qui laissait inerte la règle serveur « un cédant ne peut
 *    céder plus de parts qu'il n'en détient ».
 */
class ValeursDeduitesQuestionnaireTest extends TestCase
{
    private const MOTEURS = [
        'resources/js/Pages/Dossiers/Create.jsx',
        'resources/js/Pages/Dossiers/Show.jsx',
        'resources/js/Pages/Intake/Show.jsx',
    ];

    public function test_les_trois_moteurs_calculent_la_valeur_nominale(): void
    {
        foreach (self::MOTEURS as $fichier) {
            $source = file_get_contents(base_path($fichier));

            $this->assertStringContainsString(
                'valeurNominaleCalculee',
                $source,
                "{$fichier} n'applique pas le calcul de la valeur nominale. Le champ y est "
                . 'pourtant `readonly` : il restera vide, et nul ne pourra le remplir.',
            );

            $this->assertStringContainsString(
                'CHAMPS_SOURCES_VALEUR_NOMINALE',
                $source,
                "{$fichier} doit surveiller les champs sources déclarés par calculsSociete, et "
                . 'non une liste recopiée — c\'est ainsi qu\'une dépendance se perd dans un seul '
                . 'des trois écrans.',
            );
        }
    }

    /**
     * Le champ ne doit jamais être saisissable : trois valeurs libres pour une seule relation
     * (capital = parts × valeur nominale) laissent passer un acte qui se contredit.
     */
    public function test_la_valeur_nominale_est_verrouillee_dans_tous_les_questionnaires(): void
    {
        $source = file_get_contents(base_path('resources/js/data/questionnaires.js'));

        preg_match_all(
            "/\{ id: 'soc\.valeur_nominale_chiffres'.*?\},/",
            $source,
            $declarations,
        );

        $this->assertNotEmpty($declarations[0], 'Aucune déclaration de valeur nominale trouvée.');

        foreach ($declarations[0] as $declaration) {
            $this->assertStringContainsString(
                'readonly: true',
                $declaration,
                'Une déclaration de `soc.valeur_nominale_chiffres` reste saisissable : '
                . $declaration,
            );
        }
    }

    /**
     * Le bloc répétable ne doit porter **aucune** connaissance métier : il reçoit une lecture
     * du registre, il ne la calcule pas. Même doctrine que `lib/piecesRequises.js`.
     */
    public function test_le_bloc_repetable_ne_connait_pas_le_registre(): void
    {
        $source = file_get_contents(base_path('resources/js/Components/ui/RepeatableGroup.jsx'));

        $this->assertStringContainsString(
            'valeursRegistre',
            $source,
            'RepeatableGroup doit accepter la lecture du registre fournie par l\'écran.',
        );

        // Ce qui est interdit, c'est d'aller **chercher** le registre ou la société : lire
        // `__registre.nb_parts` sur la ligne elle-même est légitime — c'est l'instantané de
        // provenance que la ligne porte, et que `MentionRegistre` affiche.
        foreach (['associes', 'societe', 'parts_detenues'] as $interdit) {
            $this->assertStringNotContainsString(
                $interdit,
                $source,
                "RepeatableGroup nomme « {$interdit} » : il réécrit une règle qui appartient à "
                . 'valeursDuRegistrePour(), et les deux divergeront.',
            );
        }
    }

    /**
     * Le questionnaire n'affiche plus que le quotient : l'écart entre capital, parts et valeur
     * nominale ne s'y voit donc plus. Il doit se voir **sur la fiche**, seul endroit où les trois
     * se saisissent — sinon le verrouillage du questionnaire a masqué un défaut au lieu de le
     * corriger. Mesuré le 2026-12-02 : 2 des 18 sociétés du registre se contredisent.
     */
    public function test_la_fiche_societe_signale_le_desaccord_sans_le_corriger(): void
    {
        $source = file_get_contents(base_path('resources/js/Components/ModalNouvelleSociete.jsx'));

        $this->assertStringContainsString(
            'desaccordValeurNominale',
            $source,
            'La fiche société ne contrôle pas la cohérence de ses trois chiffres du capital. '
            . "Le questionnaire ne la montre plus : l'écart ne serait signalé nulle part.",
        );

        // La formule vit dans calculsSociete : la fiche la lit, elle ne la refait pas.
        $this->assertDoesNotMatchRegularExpression(
            '#capital_chiffres\s*/\s*#',
            $source,
            'La fiche société recalcule le quotient elle-même : deux formules, donc deux '
            . 'verdicts possibles pour la même société.',
        );

        // ⚠️ Constat, jamais correction d'office : écraser la valeur stockée réécrirait des
        // fiches existantes au premier enregistrement (même doctrine que la décision #151).
        $this->assertDoesNotMatchRegularExpression(
            '#useEffect\([^)]*desaccord#s',
            $source,
            "Le désaccord est appliqué par un effet : la valeur stockée serait corrigée sans "
            . "que l'étude l'ait décidé. Il doit rester derrière un clic.",
        );
    }

    /**
     * ⚠️ La modale d'édition de fiche n'est **rendue nulle part** (mesuré le 2026-12-02 : les
     * sociétés naissent de leurs dossiers de constitution). Le constat doit donc aussi vivre sur
     * la **page** de fiche, la seule que l'étude ouvre — sinon verrouiller le champ dans le
     * questionnaire aurait masqué l'écart au lieu de le dire.
     */
    public function test_la_page_de_fiche_societe_montre_le_desaccord(): void
    {
        $source = file_get_contents(base_path('resources/js/Pages/Societes/Fiche.jsx'));

        $this->assertStringContainsString(
            'desaccordValeurNominale',
            $source,
            "La page de fiche société ne signale pas l'écart entre capital, parts et valeur "
            . "nominale. « Valeur nominale » y est le quotient **recalculé** : la colonne "
            . 'stockée peut contredire son propre capital sans que rien ne le dise.',
        );

        // Déclaré avant son usage : `vite build` ignore la zone morte temporelle, et une
        // constante déclarée sous son usage rend une page blanche (CLAUDE.md, règle 2).
        $this->assertLessThan(
            strpos($source, '<DesaccordCapital'),
            strpos($source, 'function DesaccordCapital'),
            'DesaccordCapital est utilisé avant sa déclaration : la page rendra un écran blanc, '
            . 'et la construction ne le verra pas.',
        );
    }

    /**
     * Le nombre de parts d'une operation est propose au pair, jamais impose.
     *
     * Une emission au-dessus du pair (prime d'emission) est legitime : verrouiller le quotient
     * la rendrait impossible a saisir. Mesure du 2026-12-03 : 3 des 5 augmentations du registre
     * ne tombent pas au pair, dont une a un prix INFERIEUR a la valeur nominale, ce qu'aucune
     * prime n'explique. La donnee ne tranche donc pas, et "une contrainte inventee est pire
     * qu'une contrainte absente" : on propose, on laisse corriger, et on rend l'ecart visible.
     */
    public function test_les_parts_dune_operation_sont_proposees_et_non_imposees(): void
    {
        $calculs = file_get_contents(base_path('resources/js/lib/calculsSociete.js'));

        $this->assertStringContainsString(
            'export function propositionsDeParts',
            $calculs,
            'Le calcul du nombre de parts doit vivre dans calculsSociete, avec les autres.',
        );

        $schema = file_get_contents(base_path('resources/js/data/questionnaires.js'));

        // Jamais `readonly` : ce serait interdire la prime d'emission.
        foreach (['modif.augmentation_parts_nouvelles', 'modif.diminution_parts_annulees'] as $champ) {
            $this->assertSame(
                1,
                preg_match("/\{ id: '" . preg_quote($champ, '/') . "'.*?\},/s", $schema, $declaration),
                "Declaration de {$champ} introuvable.",
            );

            $this->assertStringNotContainsString(
                'readonly: true',
                $declaration[0],
                "{$champ} est verrouille : une emission au-dessus du pair deviendrait "
                . 'impossible a saisir, alors que la donnee ne dit pas si l\'etude la pratique.',
            );

            $this->assertStringContainsString(
                'prixUnitaire:',
                $declaration[0],
                "{$champ} doit afficher le prix unitaire reellement pratique : sans lui, un ecart "
                . 'au pair ne se voit nulle part.',
            );
        }

        $moteur = file_get_contents(base_path('resources/js/Components/Questionnaire/ChampQuestionnaire.jsx'));

        $this->assertStringContainsString(
            'function PrixUnitaire',
            $moteur,
            'PrixUnitaire doit vivre dans le moteur de rendu, comme PartDuTotal et Avertissement.',
        );
    }

    /**
     * La proposition est posee a la creation seulement : la modale ouvre un instantane, et y
     * ecrire une valeur reviendrait a decider a la place de qui a saisi (decision #108).
     */
    public function test_la_proposition_de_parts_ne_touche_pas_un_questionnaire_existant(): void
    {
        $this->assertStringContainsString(
            'propositionsDeParts',
            file_get_contents(base_path('resources/js/Pages/Dossiers/Create.jsx')),
            "L'assistant de creation doit proposer le nombre de parts.",
        );

        $this->assertStringNotContainsString(
            'propositionsDeParts',
            file_get_contents(base_path('resources/js/Pages/Dossiers/Show.jsx')),
            'La modale de modification ouvre un instantane : elle ne doit y poser aucune valeur '
            . '(decision #108).',
        );
    }

    /**
     * Trois orthographes pour deux banques, mesurees le 2026-12-03. Une liste ouverte normalise
     * la saisie courante sans interdire une banque absente.
     */
    public function test_les_banques_sont_proposees_depuis_une_liste_unique(): void
    {
        $schema = file_get_contents(base_path('resources/js/data/questionnaires.js'));

        $this->assertSame(
            1,
            preg_match('/export const BANQUES = \[/', $schema),
            'BANQUES doit etre declaree une seule fois.',
        );

        // Six : celle où le prix d'une succession est versé (2026-12-30) ; cinq avec celle d'une SAU (2026-12-22, #193) ; quatre depuis le 2026-12-11 : la banque depositaire des fonds d'une SA
        // (`soc.banque_depot`), que la DNS PETROSIM ecrivait sous quatre orthographes.
        $this->assertSame(
            6,
            substr_count($schema, 'datalist: BANQUES'),
            'Les six champs qui nomment une banque doivent proposer la meme liste.',
        );

        // Declaree avant son usage : `vite build` ignore la zone morte temporelle, et une
        // constante declaree sous son usage rend une page blanche (CLAUDE.md, regle 2).
        $this->assertLessThan(
            strpos($schema, 'datalist: BANQUES'),
            strpos($schema, 'export const BANQUES'),
            'BANQUES est utilisee avant sa declaration : la page rendra un ecran blanc.',
        );
    }

    public function test_une_seule_formule_pour_la_valeur_nominale(): void
    {
        $source = file_get_contents(base_path('resources/js/lib/calculsSociete.js'));

        foreach (['valeurNominaleCalculee', 'desaccordValeurNominale'] as $fonction) {
            $this->assertStringContainsString(
                "export function {$fonction}",
                $source,
                "{$fonction}() doit vivre dans calculsSociete : le questionnaire et la fiche "
                . 'société doivent diviser de la même façon.',
            );
        }
    }

    public function test_les_deux_ecrans_de_saisie_passent_la_lecture_du_registre(): void
    {
        foreach (['Create', 'Show'] as $ecran) {
            $source = file_get_contents(base_path("resources/js/Pages/Dossiers/{$ecran}.jsx"));

            $this->assertStringContainsString(
                'valeursDuRegistrePour',
                $source,
                "Dossiers/{$ecran}.jsx ne lit pas le registre : les parts détenues y resteront "
                . 'saisies à la main, et la règle serveur sur les parts cédées restera inerte.',
            );

            $this->assertStringContainsString(
                'valeursRegistre={',
                $source,
                "Dossiers/{$ecran}.jsx lit le registre sans le transmettre au bloc répétable.",
            );
        }
    }
}
