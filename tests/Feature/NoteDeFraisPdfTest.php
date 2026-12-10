<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Support\LogoDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ce que la note de frais imprime, et ce qu'elle met à l'imprimer.
 *
 * Deux défauts constatés le 2026-12-10 sur la note 329/MAB/26, et tenus ici.
 */
class NoteDeFraisPdfTest extends TestCase
{
    use RefreshDatabase;

    /**
     * La note ne doit porter **que** ses lignes.
     *
     * Le gabarit écrivait en dur « Timbres fiscaux » et « Rôles » avec un tiret, du temps où leur
     * montant était inconnu. Ces postes sont depuis des barèmes comptés sur les actes : la note les
     * affichait **deux fois**, une fois chiffrés, une fois en tiret, et l'étude a cru sa facture
     * périmée.
     */
    public function test_le_gabarit_nécrit_aucune_ligne_en_dur(): void
    {
        $gabarit = file_get_contents(resource_path('views/factures/pdf.blade.php'));

        $this->assertStringNotContainsString(
            'Montant variable selon le nombre de pages',
            $gabarit,
            'Le gabarit réintroduit une ligne écrite en dur : elle doublera le barème qui facture '
            . 'déjà ce poste.',
        );

        // Le test ne vaut que si la boucle sur les lignes, elle, est toujours là.
        $this->assertStringContainsString('@forelse($lignes', $gabarit);
    }

    /**
     * Le logo passe par `LogoDocument` dans **les deux** gabarits.
     *
     * Le bloc était recopié dans `factures/` et `recus/`. Un seul corrigé, l'autre garde ses huit
     * secondes — et personne ne s'en aperçoit, puisque le reçu s'imprime plus rarement.
     */
    public function test_les_deux_gabarits_passent_par_le_support_commun(): void
    {
        foreach (['factures', 'recus'] as $dossier) {
            $gabarit = file_get_contents(resource_path("views/{$dossier}/pdf.blade.php"));

            $this->assertStringContainsString(
                'LogoDocument::pourPdf()',
                $gabarit,
                "Le gabarit {$dossier} fabrique son logo lui-même : il embarquera l'image en pleine "
                . 'résolution, que dompdf parcourt pixel par pixel.',
            );

            $this->assertStringNotContainsString(
                "Setting::get('logo_path')",
                $gabarit,
                "Le gabarit {$dossier} relit le réglage en direct : le bloc a été recopié, il "
                . 'divergera.',
            );
        }
    }

    /**
     * La copie embarquée est petite, et sans transparence.
     *
     * C'est la transparence qui déclenche le chemin lent de dompdf, pas la taille seule : une
     * vignette réduite mais encore en RGBA ne gagnerait rien.
     */
    public function test_le_logo_embarque_est_reduit_et_aplati(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD absente : la réduction est délibérément sans effet.');
        }

        // Un logo aux dimensions de celui de l'étude — 2520 x 1976, avec transparence. C'est cette
        // image-là qui coûtait huit secondes par document.
        $dossier = storage_path('app/public/logos');

        if (! is_dir($dossier)) {
            mkdir($dossier, 0775, true);
        }

        $nom     = 'test-logo-' . uniqid() . '.png';
        $chemin  = $dossier . DIRECTORY_SEPARATOR . $nom;
        $grande  = imagecreatetruecolor(2520, 1976);

        imagesavealpha($grande, true);
        imagefill($grande, 0, 0, imagecolorallocatealpha($grande, 0, 0, 0, 127));
        imagepng($grande, $chemin);
        imagedestroy($grande);

        try {
            Setting::set('logo_path', 'logos/' . $nom);

            $vignette = LogoDocument::pourPdf();

            $this->assertNotNull($vignette, 'Le logo doit rester embarquable.');
            $this->assertNotSame($chemin, $vignette, "L'original est embarqué tel quel : rien n'a été réduit.");

            [$largeur, $hauteur] = getimagesize($vignette);

            $this->assertLessThanOrEqual(
                200,
                $hauteur,
                "La copie embarquée fait {$hauteur} px de haut : elle n'a pas été réduite.",
            );
            $this->assertGreaterThan(0, $largeur);

            // Sans cet aplatissement, dompdf reprend son chemin lent malgré la réduction.
            $image = imagecreatefrompng($vignette);
            $coin  = imagecolorsforindex($image, imagecolorat($image, 0, 0));
            imagedestroy($image);

            $this->assertSame(0, $coin['alpha'], 'La vignette a gardé sa transparence.');
        } finally {
            @unlink($chemin);
            if (isset($vignette) && $vignette !== null && $vignette !== $chemin) {
                @unlink($vignette);
            }
        }
    }
}
