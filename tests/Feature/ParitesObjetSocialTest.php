<?php

namespace Tests\Feature;

use App\Support\VariantesRedaction;
use Tests\TestCase;

/**
 * L'aperçu de l'objet social doit découper **exactement** comme l'acte.
 *
 * Le champ montre désormais, pendant la frappe, les puces telles qu'elles paraîtront
 * (`lib/objetSocial.js`). C'est la seule façon de rendre visible que la **virgule ne sépare
 * pas** — l'étude l'a signalé le 2026-12-02, après avoir constaté qu'un objet saisi
 * « Commerce général, import-export » sortait en une seule puce, alors que le placeholder
 * suggérait précisément cette écriture.
 *
 * Mais un aperçu qui ment est pire que pas d'aperçu : s'il découpe autrement que
 * `VariantesRedaction::activites()`, le clerc valide une liste qu'il ne verra pas dans l'acte.
 * La duplication PHP/JS est inévitable (l'aperçu suit la frappe, il ne peut pas interroger le
 * serveur à chaque caractère) — ce test la verrouille, comme le dépôt le fait déjà pour les
 * listes matrimoniales et les variantes de société.
 */
class ParitesObjetSocialTest extends TestCase
{
    private const JS = 'resources/js/lib/objetSocial.js';

    public function test_les_separateurs_sont_les_memes_des_deux_cotes(): void
    {
        $php = $this->separateursPhp();
        $js  = $this->separateursJs();

        $this->assertSame(
            $php,
            $js,
            "Les séparateurs d'activités ont divergé entre VariantesRedaction::activites() "
            . "({$php}) et " . self::JS . " ({$js}). L'aperçu montrerait au clerc une liste "
            . "différente de celle que l'acte produira.",
        );
    }

    /**
     * La virgule ne doit **jamais** devenir un séparateur : l'objet de référence de l'étude
     * contient « La location, l'achat et la vente d'immeuble », une activité unique.
     */
    public function test_la_virgule_ne_separe_pas(): void
    {
        $this->assertStringNotContainsString(',', $this->separateursPhp());
        $this->assertStringNotContainsString(',', $this->separateursJs());

        $activites = $this->activites("La location, l'achat et la vente d'immeuble");

        $this->assertSame(
            ["La location, l'achat et la vente d'immeuble"],
            $activites,
            'Une activité à virgules doit rester une seule activité.',
        );
    }

    public function test_le_decoupage_suit_les_lignes_et_les_points_virgules(): void
    {
        $this->assertSame(
            ["L'import et l'export", 'Le commerce général', "L'industrie"],
            $this->activites("l'import et l'export\nle commerce général ;\n- l'industrie."),
            'Sauts de ligne et « ; » séparent ; les puces de tête, la ponctuation finale et la '
            . 'capitale initiale sont normalisées.',
        );
    }

    /** @return list<string> */
    private function activites(string $objet): array
    {
        $ajouts = VariantesRedaction::racine(['soc.objet_social' => $objet]);

        return array_column($ajouts['soc.activites'] ?? [], 'libelle');
    }

    private function separateursPhp(): string
    {
        $source = file_get_contents(app_path('Support/VariantesRedaction.php'));

        $this->assertSame(
            1,
            preg_match("#preg_split\('/(.+?)/u', \\\$objet\)#", $source, $m),
            'Le découpage des activités a changé de forme dans VariantesRedaction::activites() : '
            . 'ce test ne sait plus où lire les séparateurs, mettez-le à jour en même temps.',
        );

        return $m[1];
    }

    private function separateursJs(): string
    {
        $source = file_get_contents(base_path(self::JS));

        $this->assertSame(
            1,
            preg_match("#SEPARATEURS_ACTIVITES = '(.+?)';#", $source, $m),
            'SEPARATEURS_ACTIVITES est introuvable dans ' . self::JS . '.',
        );

        // La chaîne JS échappe ses antislashs ('\\r\\n|…') : les rendre comme le motif PHP.
        return str_replace('\\\\', '\\', $m[1]);
    }
}
