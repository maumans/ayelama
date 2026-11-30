<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\FormeSociete;
use App\Models\Dossier;
use App\Models\Partie;
use App\Models\Questionnaire;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * Le type d'acte « Ouverture de succursale » (`SOC-SUC`), ouvert le 2026-11-30 d'après le
 * `QUESTIONNAIRE SUCCURSALE` de l'étude (`docs/ACTES/`).
 *
 * Ce que ce test tient, et pourquoi chacun :
 *
 *   1. **Une succursale n'est pas une forme de société.** Si quelqu'un ajoute un jour un cas
 *      `SUCCURSALE` à `FormeSociete` ou mappe `SOC-SUC` dans `depuisCodeTypeActe()`, la
 *      succursale héritera d'un capital minimum, d'une règle d'associé unique et de toute la
 *      grille tarifaire des constitutions — en silence, parce que `BaremeSeeder` filtre
 *      précisément là-dessus.
 *   2. **La casse de l'identité ne dépend plus de `estConstitution()`.** Le formulaire RCCM est
 *      le même imprimé pour une société et pour une succursale, et l'étude en écrit les cases
 *      DENOMINATION et ADRESSE DU SIEGE en capitales. La règle a donc son propre prédicat.
 *   3. **Les deux gabarits produisent un acte complet**, sans balise restée au texte — le défaut
 *      qu'aucune vérification statique n'attrape (cf. `ModelesFinauxSocieteTest`).
 *   4. **Les pièces exigées sont celles de l'étude**, pour la société mère comme pour le
 *      représentant légal, sans qu'un cinquième jeu ait été inventé.
 */
class SuccursaleTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = 'Documents reçus/Modèles succursale 2026-11-30';

    private const DOCUMENTS = ['declaration-honneur' => 'declaration-honneur-succursale.docx', 'rccm' => 'rccm-succursale.docx'];

    /** Le dossier réel dont les gabarits sont dérivés ne doit rien avoir laissé. */
    private const DONNEES_REELLES = ['KOUMI', 'JALLOH', 'Ousman', 'SLR149762', 'Tongo', 'Freetown', 'CONTEYAH', 'LAMBANYI'];

    public function test_une_succursale_n_est_pas_une_forme_de_societe(): void
    {
        $this->assertNull(
            FormeSociete::depuisCodeTypeActe('SOC-SUC'),
            "SOC-SUC ne doit designer aucune forme : une succursale n'a ni capital, ni associes, ni statuts. "
            . 'Un mapping ici lui ferait heriter du capital minimum, de la regle d\'associe unique et de toute '
            . 'la grille tarifaire des constitutions (BaremeSeeder filtre sur ce predicat).',
        );

        $this->assertNotContains('SUCCURSALE', array_column(FormeSociete::cases(), 'name'));
    }

    public function test_les_pieces_sont_celles_du_questionnaire_de_l_etude(): void
    {
        $regles = Partie::reglesPiecesRequises();

        // Colonne « POUR LA SOCIETE MERE » : Statuts / RCCM / Proces-Verbal / P.I representant legal.
        $mere = $regles['jeux'][$regles['parRole']['societe_mere']] ?? [];
        $this->assertSame(
            ['statuts', 'declaration_rccm', 'pv_ag', 'cni_representant'],
            array_keys($mere),
            "Les pieces de la societe mere doivent rester les quatre de l'etude.",
        );

        // Colonne « POUR LE REPRESENTANT LEGAL » : piece d'identite / certificat de residence /
        // deux photos. C'est le jeu `gerant`, et c'est pourquoi le representant garde ce role.
        $representant = $regles['jeux'][$regles['parRole']['gerant']] ?? [];
        $this->assertSame(['cni', 'certificat_residence', 'photo_secondaire'], array_keys($representant));
    }

    public function test_aucun_gabarit_ne_garde_de_donnee_du_dossier_dont_il_derive(): void
    {
        foreach (self::DOCUMENTS as $fichier) {
            $chemin = base_path(self::SOURCE . "/{$fichier}");
            $this->assertFileExists($chemin);

            $zip = new ZipArchive();
            $zip->open($chemin);
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $partie = $zip->getNameIndex($i);
                if (! str_ends_with($partie, '.xml')) {
                    continue;
                }
                $texte = strip_tags($zip->getFromIndex($i));
                foreach (self::DONNEES_REELLES as $donnee) {
                    $this->assertStringNotContainsString($donnee, $texte, "{$fichier} ({$partie}) contient encore « {$donnee} »");
                }
            }
            $zip->close();
        }
    }

    public function test_les_deux_actes_sont_complets_et_suivent_la_forme_du_formulaire(): void
    {
        $textes = $this->generer([
            'soc.denomination'        => 'Atlantique Négoce — Succursale de Guinée',
            'soc.siege_quartier'      => 'Almamya',
            'soc.siege_commune'       => 'Kaloum',
            'soc.siege_ville'         => 'Conakry',
            'soc.objet_social'        => "Le négoce\nLa logistique",
            'soc.date_debut_activite' => '01/12/2026',
            'mere.denomination'       => 'Atlantique Négoce Limited',
            'mere.forme_juridique'    => 'Limited Company',
            'mere.pays'               => 'Ghana',
            'mere.siege'              => 'Accra',
            'mere.rccm'               => 'GH-AC-2018-B-9912',
            'mere.capital_chiffres'   => '250000000',
            'mere.duree'              => '99',
            'ger.civilite'            => 'Mme',
            'ger.prenom_nom'          => 'Fatoumata Camara',
            'ger.prenoms'             => 'Fatoumata',
            'ger.nom_famille'         => 'Camara',
            'ger.ne_a'                => 'Kindia (Guinée)',
            'ger.date_naissance'      => '15/02/1980',
            'ger.nationalite'         => 'Guinéenne',
            'ger.demeurant_ville'     => 'Conakry',
            'ger.quartier'            => 'Almamya',
            'ger.commune'             => 'Kaloum',
            'ger.pays'                => 'Guinée',
            'ger.piece_type'          => 'passeport',
            'ger.piece_numero'        => 'PX000001',
            'ger.piece_delivree_le'   => '06/02/2025',
            'ger.piece_delivree_a'    => 'Conakry',
            'ger.piece_expire_le'     => '06/02/2030',
        ]);

        $rccm = $textes['rccm'];

        // La « personne morale » du formulaire, c'est la SOCIETE MERE — et en capitales, comme
        // l'etude remplit cette case.
        $this->assertStringContainsString('DENOMINATION: ATLANTIQUE NÉGOCE LIMITED', $rccm);
        $this->assertStringContainsString('ACCRA, GHANA', $rccm);
        $this->assertStringContainsString('Limited Company', $rccm);
        $this->assertStringContainsString('GH-AC-2018-B-9912', $rccm);

        // L'ETABLISSEMENT CREE, c'est la SUCCURSALE.
        $this->assertStringContainsString('ALMAMYA, COMMUNE DE KALOUM, CONAKRY, REPUBLIQUE DE GUINEE', $rccm);

        // L'activite et la date de debut sont celles de la succursale, pas de la mere.
        $this->assertStringContainsString('Le négoce, la logistique', $rccm);
        $this->assertStringContainsString('Le 01 Décembre 2026', $rccm);

        // Le dirigeant est le representant legal, et la case NOM du formulaire sort le nom de
        // famille **en capitales** -- c'est ainsi que l'etude remplit ce formulaire, et la regle
        // vaut pour `nom_famille` seul comme pour `prenom_nom` (2026-11-30).
        $this->assertMatchesRegularExpression('/CAMARA\s+Fatoumata/u', $rccm);
        $this->assertStringContainsString('Représentant légal', $rccm);
        $this->assertStringNotContainsString('Gérant Statutaire', $rccm);

        // La declaration sur l'honneur ne parle que de la personne : accords au feminin compris.
        $this->assertStringContainsString('Madame Fatoumata CAMARA', $textes['declaration-honneur']);
        $this->assertStringContainsString('Je soussignée, Fatoumata CAMARA', $textes['declaration-honneur']);
    }

    /** @param array<string, mixed> $donnees @return array<string, string> */
    private function generer(array $donnees): array
    {
        Storage::fake('local');

        foreach (self::DOCUMENTS as $fichier) {
            Storage::disk('local')->put(
                "modeles/societe/{$fichier}",
                file_get_contents(base_path(self::SOURCE . "/{$fichier}")),
            );
        }

        $user = User::factory()->create();
        $type = TypeActe::firstOrCreate(['code' => 'SOC-SUC'], ['label' => 'Ouverture de succursale', 'categorie' => 'societe']);
        $reference = 'TST-SUC-0001';
        $dossier = Dossier::create([
            'reference' => $reference, 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => $user->id, 'notaire_id' => $user->id, 'objet' => 'Ouverture de succursale de test',
        ]);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $donnees]);

        $textes = [];
        try {
            foreach (self::DOCUMENTS as $cle => $fichier) {
                $chemin = app(ActesGeneratorService::class)
                    ->genererDocument($dossier->fresh('questionnaire'), "societe/{$fichier}", $cle);
                $texte = $this->texteDocx(storage_path('app/public/' . $chemin));

                $this->assertStringNotContainsString('${', $texte, "{$cle} : balise restée dans l'acte");
                $textes[$cle] = $texte;
            }
        } finally {
            File::deleteDirectory(storage_path("app/public/documents/{$reference}"));
        }

        return $textes;
    }

    private function texteDocx(string $chemin): string
    {
        $zip = new ZipArchive();
        $zip->open($chemin);
        $texte = '';
        foreach (['word/document.xml', 'word/header1.xml', 'word/footer1.xml'] as $partie) {
            $xml = $zip->getFromName($partie);
            if ($xml !== false) {
                $texte .= strip_tags(str_replace(['</w:p>', '</w:tc>'], ["\n", ''], $xml));
            }
        }
        $zip->close();

        return $texte;
    }
}
