<?php

namespace Tests\Feature;

use App\Services\CompteurPagesActes;
use Barryvdh\DomPDF\Facade\Pdf;
use Tests\TestCase;

/**
 * Les timbres et les rôles se comptent à la page — encore faut-il connaître le nombre de pages.
 *
 * Demandé par l'étude le 2026-12-08 : « le 52, qui constitue ici la quantité, c'est le nombre de
 * pages du statut plus la DNSV ; une fois que les actes sont générés, ça devrait se voir ».
 *
 * ⚠️ **Le nombre de pages ne se lit pas dans le `.docx`**, et c'est la mesure qui a décidé de la
 * méthode : PhpWord recopie `docProps/app.xml` du gabarit sans le recalculer. L'acte rempli de
 * SOC-2026-0005 annonçait 8 pages, 3 118 mots et 17 152 caractères — les chiffres **exacts** de
 * son modèle, au caractère près. On convertit donc en PDF, où la pagination est arrêtée.
 *
 * Ce que cette suite tient : le **comptage**, sur un vrai PDF, et le refus de deviner. La
 * **conversion** elle-même dépend de LibreOffice, absent de la machine de développement : elle
 * est vérifiée en production, et son échec est conçu pour ne rien casser.
 */
class ComptagePagesActesTest extends TestCase
{
    private function compteur(): CompteurPagesActes
    {
        return app(CompteurPagesActes::class);
    }

    /** Un PDF de trois pages doit être compté trois. */
    public function test_le_comptage_dit_le_nombre_de_pages_dun_vrai_pdf(): void
    {
        $html = '<html><body>'
            . '<div>Page une</div>'
            . '<div style="page-break-before: always;">Page deux</div>'
            . '<div style="page-break-before: always;">Page trois</div>'
            . '</body></html>';

        $chemin = tempnam(sys_get_temp_dir(), 'pages') . '.pdf';
        file_put_contents($chemin, Pdf::loadHTML($html)->output());

        try {
            $this->assertSame(3, $this->compteur()->compterPdf($chemin));
        } finally {
            @unlink($chemin);
        }
    }

    /** Un fichier qui n'est pas un PDF ne doit pas produire un nombre inventé. */
    public function test_un_fichier_illisible_ne_donne_aucun_nombre(): void
    {
        $chemin = tempnam(sys_get_temp_dir(), 'pages') . '.pdf';
        file_put_contents($chemin, "ceci n'est pas un PDF");

        try {
            $this->assertNull($this->compteur()->compterPdf($chemin));
        } finally {
            @unlink($chemin);
        }
    }

    /**
     * Sans convertisseur, **aucun nombre** : la quantité reste saisie à la main. Un comptage
     * approximatif serait plus nuisible que son absence, puisqu'il se présenterait comme un fait.
     */
    public function test_sans_convertisseur_le_comptage_sabstient(): void
    {
        config(['actes.conversion_pdf.binaire' => '']);

        $this->assertFalse($this->compteur()->convertisseurDisponible());
    }

    /**
     * « On doit compter le nombre de pages du statut et le nombre de pages de la DNSV, faire la
     * somme » — l'étude, le 2026-12-08. Ce test tient cette phrase.
     */
    public function test_les_actes_timbres_sont_le_statut_et_la_dnsv(): void
    {
        $timbres = CompteurPagesActes::CATEGORIES_TIMBREES;

        $this->assertContains('statuts', $timbres, 'Les statuts doivent être comptés.');
        $this->assertContains('dnsv', $timbres, 'La DNSV doit être comptée.');

        // Le même document, refait par une modification : sans lui, une modification ne
        // compterait que sa DNSV.
        $this->assertContains('statuts_maj', $timbres);

        // ⚠️ `acte_principal` ne doit **pas** y revenir : il couvre aussi un acte de vente, un
        // bail, une procuration et un procès-verbal. C'est pour cela que `statuts` a été créé.
        foreach (['acte_principal', 'insertion', 'rccm', 'attestation', 'declaration', 'accord_client'] as $exclu) {
            $this->assertNotContains(
                $exclu,
                $timbres,
                "« {$exclu} » compterait des pages que l'étude n'a pas désignées comme timbrées.",
            );
        }
    }

    /**
     * Le type `statuts` doit exister dans le vocabulaire, sinon rien ne peut le porter : c'est
     * ce qui manquait avant le 2026-12-08, et qui rendait la règle de l'étude inapplicable.
     */
    public function test_le_type_statuts_existe_dans_le_vocabulaire(): void
    {
        $this->assertArrayHasKey(
            'statuts',
            \App\Models\ModeleActe::TYPES_DOCUMENT,
            "Sans type `statuts`, les statuts retombent dans `acte_principal` — qui couvre aussi "
            . 'les ventes, les baux et les procès-verbaux.',
        );

        // Et la règle de validation en découle, elle n'est pas recopiée à côté.
        $this->assertStringContainsString('statuts', \App\Models\ModeleActe::reglesTypeDocument());
    }


    /**
     * La commande de diagnostic doit dire quoi faire, et non échouer en silence : c'est elle qui
     * permet à l'étude de vérifier son installation de LibreOffice sans créer de dossier.
     */
    public function test_le_diagnostic_dit_quoi_faire_sans_convertisseur(): void
    {
        config(['actes.conversion_pdf.binaire' => '']);

        $this->artisan('actes:verifier-conversion')
            ->expectsOutputToContain('LIBREOFFICE_BIN')
            ->assertExitCode(1);
    }

    /**
     * ⚠️ **Deux causes qui se ressemblaient.** Une clé de configuration absente se lit `null`,
     * qui vaut `''` converti : la commande envoyait donc vers le `.env` alors que celui-ci était
     * bon et que `config/actes.php`, tout neuf, n'était simplement pas chargé — un cache de
     * configuration antérieur à son ajout. Constaté sur le serveur de l'étude le 2026-12-09,
     * qui a suivi le mauvais conseil.
     */
    public function test_le_diagnostic_distingue_un_cache_perime_dun_reglage_vide(): void
    {
        config(['actes' => null]);

        $this->artisan('actes:verifier-conversion')
            ->expectsOutputToContain('config:clear')
            ->assertExitCode(1);
    }

    /**
     * Le drapeau « à la page » doit être **réglable à l'écran**.
     *
     * Il décide si la quantité d'une ligne vient du nombre de pages des actes ou du barème, et
     * il n'était ni servi ni validé : l'étude voyait « 52 » sur ses timbres alors que les actes
     * faisaient 12 pages, sans pouvoir comprendre ni corriger. Constaté sur SOC-2026-0006 le
     * 2026-12-09.
     */
    public function test_le_drapeau_a_la_page_est_servi_et_accepte(): void
    {
        $controleur = file_get_contents(app_path('Http/Controllers/ParametresController.php'));

        $this->assertStringContainsString(
            "'par_page'            => (bool) \$b->par_page,",
            $controleur,
            "L'écran des barèmes ne reçoit pas `par_page` : impossible d'y voir si une ligne est "
            . 'facturée à la page.',
        );

        $this->assertSame(
            2,
            substr_count($controleur, "'par_page'          =>"),
            'Création et modification doivent toutes deux accepter `par_page`, sinon le réglage '
            . 'se perd à la première retouche.',
        );

        $ecran = file_get_contents(base_path('resources/js/Pages/Parametres/Baremes.jsx'));

        $this->assertStringContainsString('par_page', $ecran);
        $this->assertStringContainsString('nombre de pages des actes', $ecran);
    }

    /**
     * Compter sans pouvoir appliquer est un silence : la note doit le dire.
     */
    public function test_le_comptage_se_plaint_si_aucune_ligne_nest_a_la_page(): void
    {
        // Logique déplacée le 2026-12-17 dans CompteurPagesActes::reporterSurLaNote(), partagée par
        // l'entrée en Édition et le recalcul de la note.
        $source = file_get_contents(app_path('Services/CompteurPagesActes.php'));

        $this->assertStringContainsString(
            'comptePages()',
            $source,
            "Sans ce contrôle, un comptage qui ne s'applique à aucune ligne ne laisse aucune "
            . 'trace, et la quantité reste inexpliquée.',
        );
    }
}
