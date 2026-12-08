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
     * La liste des actes timbrés est une donnée **non garantie** : elle vient de ce que l'étude a
     * dit pour une constitution, et le droit guinéen ne se devine pas. Ce test ne la valide pas —
     * il vérifie qu'elle dit bien ce que l'étude a dit, et qu'elle n'a pas glissé.
     */
    public function test_les_actes_timbres_sont_ceux_que_letude_a_nommes(): void
    {
        $timbres = CompteurPagesActes::CATEGORIES_TIMBREES;

        // « le nombre de pages du statut plus la DNSV »
        $this->assertContains('acte_principal', $timbres, 'Les statuts doivent être comptés.');
        $this->assertContains('dnsv', $timbres, 'La DNSV doit être comptée.');

        // Ce que l'étude n'a pas cité, et qui ne doit pas s'y glisser : l'insertion au JORG,
        // les formulaires d'organisme, l'accord du client.
        foreach (['insertion', 'rccm', 'attestation', 'declaration', 'accord_client'] as $exclu) {
            $this->assertNotContains(
                $exclu,
                $timbres,
                "« {$exclu} » compterait des pages que l'étude n'a pas désignées comme timbrées.",
            );
        }
    }

    /** La déclaration doit rester signalée comme à confirmer, tant qu'elle ne l'est pas. */
    public function test_la_liste_est_marquee_a_verifier(): void
    {
        $source = file_get_contents(app_path('Services/CompteurPagesActes.php'));

        $this->assertStringContainsString(
            'a_verifier',
            $source,
            "La liste des actes timbrés vient d'une analogie, pas d'une confirmation de l'étude : "
            . 'elle doit le dire tant que personne ne l\'a tranchée.',
        );
    }
}
