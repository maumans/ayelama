<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\LigneFacture;
use App\Models\TypeActe;
use App\Models\User;
use App\Models\UserRole;
use App\Services\FactureGeneratorService;
use App\Support\FormatNombre;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * La même facture, rendue trois fois, doit dire trois fois la même chose.
 *
 * ## ⚠️ Pourquoi ce test existe
 *
 * Une facture est rendue à **trois endroits** qui ne partagent aucun code :
 *
 * | | source | colonne du montant |
 * |---|---|---|
 * | écran | `Facture::versArray()` → `Dossiers/Show.jsx` | « P.U. » + « Montant » |
 * | PDF | `resources/views/factures/pdf.blade.php` | « Montant » = `total()` |
 * | .docx | `FactureGeneratorService` | `ligne.montant` = `total()` |
 *
 * Ils ont dérivé sans bruit, exactement comme les trois moteurs du questionnaire. Deux écarts
 * constatés le 2026-12-10 sur la note 329/MAB/26 :
 *
 * 1. le gabarit PDF remplaçait **tout montant unitaire nul** par « à déterminer », là où l'écran
 *    et le .docx imprimaient le zéro que l'étude avait saisi ;
 * 2. la colonne « Montant (GNF) » portait le **prix unitaire** à l'écran et le **total** sur le
 *    papier — 3 000 d'un côté, 156 000 de l'autre, pour 52 timbres.
 *
 * L'étude en a conclu que sa facture n'était pas à jour. Elle l'était : c'est la façon de la lire
 * qui différait d'un rendu à l'autre.
 */
class PariteRenduFactureTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Le PDF imprime, pour chaque ligne, le **total** que l'écran affiche — zéro compris.
     *
     * Les trois lignes du jeu couvrent les trois cas qui ont divergé : un zéro délibéré, une
     * quantité supérieure à 1, et un montant ordinaire.
     */
    public function test_le_pdf_affiche_les_memes_montants_que_lecran(): void
    {
        $facture = $this->facture();

        $ecran = $facture->versArray();
        $pdf   = $this->montantsDuPdf($facture);

        $this->assertCount(
            count($ecran['lignes']),
            $pdf,
            'Le PDF ne rend pas le même nombre de lignes que l\'écran : une ligne est inventée ou perdue.',
        );

        foreach ($ecran['lignes'] as $rang => $ligne) {
            $attendu = FormatNombre::milliers(round((float) $ligne['total']));

            $this->assertSame(
                $attendu,
                $pdf[$rang],
                "Ligne « {$ligne['designation']} » : l'écran totalise {$attendu}, le PDF imprime "
                . "« {$pdf[$rang]} ». Les deux doivent se lire colonne contre colonne.",
            );
        }
    }

    /** Un zéro saisi par l'étude est un montant, pas une absence. */
    public function test_un_zero_delibere_simprime(): void
    {
        $facture = $this->facture();
        $pdf     = $this->montantsDuPdf($facture);

        $this->assertContains(
            '0',
            $pdf,
            "Le zéro des droits d'enregistrement ne s'imprime pas : le gabarit le confond de nouveau "
            . "avec un montant inconnu.",
        );
    }

    /**
     * Aucun rendu ne doit remplacer un montant par une phrase.
     *
     * C'est la forme exacte qu'avait le défaut : une substitution dans la colonne des montants,
     * invisible aux tests qui ne regardaient que les libellés.
     */
    public function test_aucun_rendu_ne_substitue_une_phrase_au_montant(): void
    {
        $gabarit = file_get_contents(resource_path('views/factures/pdf.blade.php'));

        // Hors commentaires Blade : le gabarit raconte son histoire, il ne doit plus la jouer.
        $code = preg_replace('/\{\{--.*?--\}\}/s', '', $gabarit);

        $this->assertStringNotContainsString(
            'à déterminer',
            $code,
            'Le gabarit substitue de nouveau une phrase au montant.',
        );
    }

    /**
     * Les trois rendus tirent le montant de ligne de **`total()`**, jamais du montant unitaire.
     *
     * Le .docx ne se rend pas sans gabarit Word : on vérifie sa source. Employer `montant` au lieu
     * de `total()` est le défaut qui ne s'additionnait pas dès que la quantité dépassait 1.
     */
    public function test_les_trois_rendus_totalisent_de_la_meme_facon(): void
    {
        $docx = file_get_contents(app_path('Services/FactureGeneratorService.php'));

        $this->assertStringContainsString(
            '$ligne->total()',
            $docx,
            'Le .docx ne totalise plus par `total()` : il divergera du PDF dès une quantité > 1.',
        );

        $pdf = file_get_contents(resource_path('views/factures/pdf.blade.php'));

        $this->assertStringContainsString('$fmt($ligne->total())', $pdf);
    }

    /**
     * L'écran emploie le vocabulaire du papier.
     *
     * « Montant » désigne le total sur le formulaire de l'étude. L'écran, qui montre en plus le
     * prix unitaire, doit le nommer autrement — sinon deux colonnes homonymes portent deux
     * nombres différents.
     */
    public function test_lecran_ne_nomme_pas_montant_le_prix_unitaire(): void
    {
        $ecran = file_get_contents(base_path('resources/js/Pages/Dossiers/Show.jsx'));

        $this->assertStringContainsString(
            'P.U. (GNF)',
            $ecran,
            'La colonne du prix unitaire a repris le nom « Montant », déjà pris par le total sur '
            . 'le papier.',
        );

        $this->assertStringNotContainsString(
            'Total (GNF)',
            $ecran,
            "L'écran parle de « Total » là où le papier dit « Montant » : les deux ne se lisent "
            . 'plus colonne contre colonne.',
        );
    }

    /**
     * Les pastilles de l'écran ne passent pas sur le papier. **Décision de l'étude, 2026-12-10.**
     *
     * « Montant à confirmer » et « montant connu au retour » disent à l'étude où elle en est dans
     * son propre travail. La facture remise au client ne porte que des chiffres : un montant non
     * encore liquidé s'y lit « 0 ». (Depuis le 2026-12-17, ces mentions ont aussi quitté l'écran,
     * et le montant liquidé met la ligne à jour — ce test garde le papier, au cas où.)
     *
     * Ce test existe parce que la décision est **contre-intuitive** : voyant « 0 » sur une ligne
     * de droits d'enregistrement, on aura un jour la bonne intention d'expliquer au client ce que
     * ce zéro signifie. C'est à l'étude de le décider, pas au code — et elle a décidé non.
     */
    public function test_les_mentions_de_lecran_ne_passent_pas_sur_le_papier(): void
    {
        $facture = $this->facture();
        $gabarit = app(FactureGeneratorService::class);

        $html = view('factures.pdf', [
            'facture'        => $facture,
            'detail'         => $gabarit->detailPrestations($facture->lignes),
            'totalEnLettres' => $gabarit->totalEnLettres((float) $facture->total_chiffres),
        ])->render();

        foreach ([
            'à confirmer',
            'au retour',
            'facturé à part',
            'à déterminer',
        ] as $mention) {
            $this->assertStringNotContainsString(
                $mention,
                $html,
                "La facture porte « {$mention} ». L'étude a tranché le 2026-12-10 : la note remise "
                . "au client ne porte que des chiffres. Si l'étude change d'avis, c'est ce test "
                . "qu'il faut changer d'abord.",
            );
        }
    }

    /** Les montants de la colonne « Montant » du PDF, dans l'ordre des lignes. */
    private function montantsDuPdf(Facture $facture): array
    {
        $gabarit = app(FactureGeneratorService::class);

        $html = view('factures.pdf', [
            'facture'        => $facture,
            'detail'         => $gabarit->detailPrestations($facture->lignes),
            'totalEnLettres' => $gabarit->totalEnLettres((float) $facture->total_chiffres),
        ])->render();

        // La dernière cellule « montant » de chaque ligne de prestation. La ligne de total porte
        // un `colspan` et ne correspond pas à ce motif.
        preg_match_all(
            '#<td class="rang">.*?</td>\s*<td>.*?</td>\s*<td class="qte">.*?</td>\s*<td class="montant">(.*?)</td>#s',
            $html,
            $trouves,
        );

        return array_map(
            fn (string $cellule) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($cellule)))),
            $trouves[1],
        );
    }

    private function facture(): Facture
    {
        $notaire = User::factory()->create(['actif' => true]);
        UserRole::create(['user_id' => $notaire->id, 'role' => RoleUtilisateur::Notaire->value]);

        $type = TypeActe::create([
            'code'      => 'TST-' . fake()->unique()->numberBetween(1000, 9999),
            'label'     => 'Type de test',
            'categorie' => 'societe',
        ]);

        $dossier = Dossier::create([
            'reference'    => 'TST-2026-' . fake()->unique()->numerify('####'),
            'type_acte_id' => $type->id,
            'etape'        => EtapeDossier::Expedition,
            'redacteur_id' => $notaire->id,
            'notaire_id'   => $notaire->id,
            'objet'        => 'Parité des rendus de facture',
        ]);

        $facture = Facture::create([
            'dossier_id'     => $dossier->id,
            'statut'         => \App\Enums\StatutFacture::Emise,
            'note_numero'    => '001/MAB/26',
            'note_date'      => now(),
            'objet'          => 'Constitution de société',
            'total_chiffres' => 4_656_000,
        ]);

        foreach ([
            ['Honoraires forfaitaires', 1, 4_500_000],
            // Le zéro que l'étude saisit délibérément : il doit s'imprimer.
            ["Droits d'enregistrement des Statuts et de la DNSV", 1, 0],
            // Quantité > 1 : c'est là que le montant unitaire et le total divergent.
            ['Timbres fiscaux', 52, 3_000],
        ] as [$designation, $quantite, $montant]) {
            LigneFacture::create([
                'facture_id'  => $facture->id,
                'designation' => $designation,
                'quantite'    => $quantite,
                'montant'     => $montant,
            ]);
        }

        return $facture->fresh(['lignes', 'dossier']);
    }
}
