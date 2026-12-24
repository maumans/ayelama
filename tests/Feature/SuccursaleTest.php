<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\FormeSociete;
use App\Enums\VarianteSuccursale;
use App\Models\Dossier;
use App\Models\Partie;
use App\Models\Questionnaire;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Support\RedactionSuccursale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * L'ouverture de succursale (`SOC-SUC`) : le questionnaire du 2026-11-30, puis les cinq actes et les
 * notes de l'étude du 2026-12-24 (décision #202).
 *
 *   1. **Une succursale n'est pas une forme de société** : la mapper dans `FormeSociete` lui ferait
 *      hériter d'un capital minimum et de la grille des constitutions, en silence.
 *   2. **Les actes s'accordent à la forme de la société mère** (actionnaire ou associé, décision ou
 *      résolution).
 *   3. **Le RCCM porte deux adresses** et le numéro RCCM du siège.
 *   4. **Le PV est une pièce ou un acte**, jamais les deux.
 *   5. Aucune balise ni aucune donnée du dossier d'origine ne reste dans un acte.
 */
class SuccursaleTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = 'Documents reçus/Modèles succursale 2026-12-24';

    private const DOCUMENTS = [
        'pv' => 'pv-succursale.docx', 'depot' => 'depot-actes-succursale.docx', 'garde' => 'page-garde-succursale.docx',
        'rccm' => 'rccm-succursale.docx', 'insertion' => 'insertion-succursale.docx',
    ];

    /** Fragments du dossier réel dont les gabarits sont tirés — volontairement incomplets. */
    private const DONNEES_REELLES = ['OURA GR', 'KE, Ing', 'NIAR', 'HAMDALLAYE', 'BKO/2019', 'AA05', '21270823', '144.100', 'Samaya', 'E4106', 'Nongo Tady'];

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

    /** Note de l'étude : le terme, puis décision ou résolution, selon la forme de la société mère. */
    public static function formes(): array
    {
        return [
            'SAU'   => [['mere.forme_juridique' => 'Société Anonyme Unipersonnelle'], 'Actionnaire Unique de la', 'L’actionnaire unique décide', 'DECISION', "DE L’ACTIONNAIRE UNIQUE", 'a pris les décisions', 'KORA NÉGOCE SAU'],
            'SA'    => [['mere.forme_juridique' => 'Société Anonyme'], 'Actionnaires de la', 'Les actionnaires décident', 'RESOLUTION', 'DES ACTIONNAIRES', 'ont pris les résolutions', 'KORA NÉGOCE SA'],
            'SARLU' => [['mere.forme_juridique' => 'Société à Responsabilité Limitée Unipersonnelle'], 'Associé Unique de la', 'L’associé unique décide', 'DECISION', 'DE L’ASSOCIÉ UNIQUE', 'a pris les décisions', 'KORA NÉGOCE SARLU'],
            'SARL'  => [['mere.forme_juridique' => 'Société à Responsabilité Limitée'], 'Associés de la', 'Les associés décident', 'RESOLUTION', 'DES ASSOCIÉS', 'ont pris les résolutions', 'KORA NÉGOCE SARL'],
            'SASU'  => [['mere.forme_juridique' => 'Société par Actions Simplifiée Unipersonnelle'], 'Associé Unique de la', 'L’associé unique décide', 'DECISION', 'DE L’ASSOCIÉ UNIQUE', 'a pris les décisions', 'KORA NÉGOCE SASU'],
            'SAS'   => [['mere.forme_juridique' => 'Société par Actions Simplifiée'], 'Associés de la', 'Les associés décident', 'RESOLUTION', 'DES ASSOCIÉS', 'ont pris les résolutions', 'KORA NÉGOCE SAS'],
            'étrangère, plusieurs' => [['mere.forme_juridique' => 'Autre forme', 'mere.forme_autre' => 'Limited Company', 'mere.associes_nombre' => 'Plusieurs'], 'Associés de la', 'Les associés décident', 'RESOLUTION', 'DES ASSOCIÉS', 'ont pris les résolutions', 'KORA NÉGOCE'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('formes')]
    public function test_les_actes_s_accordent_a_la_forme_de_la_societe_mere(array $forme, string $qualite, string $decide, string $decision, string $auteur, string $aPris, string $nom): void
    {
        $textes = $this->generer($forme + $this->donnees());

        $this->assertStringContainsString("{$qualite} société dénommée {$nom},", $textes['pv']);
        $this->assertStringContainsString("{$decide} d’ouvrir une Succursale", $textes['pv']);
        $this->assertStringContainsString("{$decide} de nommer", $textes['pv']);
        foreach (['PREMIERE', 'DEUXIEME', 'TROISIEME'] as $rang) {
            $this->assertStringContainsString("{$rang} {$decision}", $textes['pv']);
        }

        foreach (['pv', 'depot', 'insertion'] as $acte) {
            $this->assertStringContainsString("{$aPris} suivantes", $textes[$acte], $acte);
        }
        foreach (['depot', 'garde'] as $acte) {
            $this->assertStringContainsString("PROCES VERBAL DES {$decision}S {$auteur}", str_replace('PROCES-VERBAL', 'PROCES VERBAL', $textes[$acte]), $acte);
        }

        // Aucun mot de l'autre vocabulaire.
        $autre = $decision === 'DECISION' ? 'résolution' : 'décision';
        foreach ($textes as $acte => $texte) {
            $this->assertStringNotContainsString($autre, mb_strtolower($texte), "{$acte} mêle les deux vocabulaires.");
        }
    }

    public function test_le_rccm_porte_les_deux_adresses_et_le_numero_du_siege(): void
    {
        $rccm = $this->generer($this->donnees())['rccm'];

        $this->assertStringContainsString('DENOMINATION : KORA NÉGOCE GUINÉE', $rccm);
        $this->assertStringContainsString('ADRESSE DU SIEGE : BAMAKO, QUARTIER BADALABOUGOU (RÉPUBLIQUE DU MALI)', $rccm);
        $this->assertSame(2, substr_count($rccm, 'ALMAMYA, COMMUNE DE KALOUM, CONAKRY (REPUBLIQUE DE GUINEE), BP.1234'));
        $this->assertMatchesRegularExpression('/DU SIEGE : RCCM\/ML-BKO\/2020\.B\.1234/', $rccm);
        $this->assertStringContainsString('FORME JURIDIQUE : SUCCURSALE', $rccm);

        // Note de l'étude : « la fonction devient Représentant légal à la place de gérant ou DG ».
        $this->assertMatchesRegularExpression('/Repr[ée]sentant L[ée]gal/ui', $rccm);
        $this->assertStringNotContainsString('Gérant Statutaire', $rccm);
        $this->assertMatchesRegularExpression('/CAMARA\s+Fatoumata/u', $rccm);
    }

    public function test_les_identites_et_le_siege_sont_rediges(): void
    {
        $textes = $this->generer($this->donnees());

        // Le représentant légal est le requérant du dépôt, accords au féminin compris.
        $this->assertStringContainsString('Madame Fatoumata CAMARA', $textes['depot']);
        $this->assertStringContainsString('dénommée « LE REQUERANT»', $textes['depot']);
        $this->assertStringContainsString('dont le siège social sera fixé à Almamya, Commune de Kaloum, Conakry (République de Guinée), BP.1234, sous', $textes['depot']);
        $this->assertStringContainsString('CAPITAL SOCIAL : 10.000.000 DE FRANCS CFA', $textes['pv']);
        $this->assertStringContainsString('en date du 15 Mars 2020', $textes['insertion']);
        // L'actionnaire de la société mère, son domicile à l'étranger, et rien d'une personne morale.
        $this->assertStringContainsString('Monsieur Issa KEITA', $textes['pv']);
        $this->assertStringContainsString('Ingénieur, demeurant à Bamako, quartier Quinzambougou (Mali)', $textes['pv']);
        $this->assertStringNotContainsString('représentée par', $textes['pv']);
        // La pièce d'identité s'accorde, comme dans l'acte de l'étude.
        $this->assertStringContainsString('titulaire du Passeport numéro PX000009, délivré le neuf Juin', $textes['pv']);
        $this->assertStringContainsString('titulaire de la Carte d’identité CEDEAO numéro PX000001, délivrée le six Février', $textes['depot']);
        $this->assertStringContainsString("Le négoce ;\nLa logistique ;", $textes['pv']);

        $office = $this->generer(['soc.siege_chez_office' => true] + $this->donnees());
        $this->assertStringContainsString('sera fixé provisoirement à l’étude de Maître Ayelama BAH', $office['depot']);
    }

    public function test_les_copies_balisees_sont_les_gabarits_installes(): void
    {
        foreach (['PV_DECISION' => 'pv', 'ACTE_DE_DEPOT' => 'depot', 'PAGE_DE_GARDE' => 'garde', 'RCCM' => 'rccm', 'INSERTION' => 'insertion'] as $copie => $cle) {
            $this->assertFileEquals(base_path(self::SOURCE . '/' . self::DOCUMENTS[$cle]), base_path("docs/ACTES/SUCCURSALE_BALISES/{$copie}_SUCCURSALE_balises.docx"));
        }
    }

    public function test_un_associe_societe_est_represente(): void
    {
        $pv = $this->generer(['mere_associes' => [[
            'type_personne' => 'Personne morale', 'nom' => 'Sahel Holding', 'forme' => 'SA', 'rccm' => 'ML-BKO-2015-B-77',
            'representant_legal' => 'Awa Diallo', 'representant_qualite' => 'Directrice Générale',
            'demeurant_ville' => 'Bamako', 'quartier' => 'Hippodrome', 'pays' => 'Mali',
        ]]] + $this->donnees())['pv'];

        $this->assertMatchesRegularExpression('/La société SAHEL HOLDING, SA, ayant son siège social à Bamako, quartier Hippodrome \(Mali\), .*ML-BKO-2015-B-77, représentée par .*Awa D/ui', $pv);
        $this->assertStringNotContainsString('titulaire de ,', $pv);
    }

    public function test_une_donnee_absente_laisse_des_pointilles_jamais_un_trou(): void
    {
        $textes = $this->generer(['soc.denomination' => 'Kora Guinée', 'mere.denomination' => 'Kora']);

        foreach (['pv', 'depot', 'insertion'] as $acte) {
            $this->assertStringContainsString('……', $textes[$acte], $acte);
            $this->assertStringNotContainsString('des  ', $textes[$acte], $acte);
        }
    }

    public function test_le_pv_est_une_piece_ou_un_acte(): void
    {
        $user = User::factory()->create();
        $type = TypeActe::where('code', 'SOC-SUC')->firstOrFail();
        $pieces = function (?string $origine) use ($user, $type): array {
            $dossier = Dossier::create(['reference' => 'TST-' . uniqid(), 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Initialisation, 'redacteur_id' => $user->id, 'objet' => 'x']);
            Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => array_filter(['pv.origine' => $origine])]);
            $partie = Partie::create(['dossier_id' => $dossier->id, 'nom' => 'Kora', 'role' => 'societe_mere', 'type_personne' => 'morale']);

            return array_keys($partie->fresh()->piecesRequisesDefinition());
        };

        $this->assertContains('pv_ag', $pieces('Fourni par le client'));
        $this->assertNotContains('pv_ag', $pieces("Établi par l'étude"));
        $this->assertContains('statuts', $pieces("Établi par l'étude"));
        // Tant que rien n'est dit, la pièce reste demandée.
        $this->assertContains('pv_ag', $pieces(null));
    }

    public function test_les_listes_du_questionnaire_sont_celles_du_serveur(): void
    {
        $js = file_get_contents(resource_path('js/data/questionnaires.js'));
        $liste = function (string $nom) use ($js): array {
            $this->assertSame(1, preg_match("/export const {$nom} = \[(.*?)\];/s", $js, $m), $nom);
            preg_match_all('/"([^"]*)"|\'([^\']*)\'/', $m[1], $v, PREG_SET_ORDER);

            return array_map(fn ($x) => $x[2] ?? $x[1], $v);
        };

        $this->assertSame(RedactionSuccursale::libellesFormes(), $liste('FORMES_SOCIETE_MERE'));
        $this->assertSame([RedactionSuccursale::ASSOCIE_SEUL, RedactionSuccursale::ASSOCIES_PLUSIEURS], $liste('NOMBRES_ASSOCIES_MERE'));
        $this->assertSame(array_map(fn ($c) => $c->label(), VarianteSuccursale::cases()), $liste('ORIGINES_PV_SUCCURSALE'));
    }

    /** @return array<string, mixed> */
    private function donnees(): array
    {
        return [
            'soc.denomination' => 'Kora Négoce Guinée', 'soc.siege_quartier' => 'Almamya', 'soc.siege_commune' => 'Kaloum',
            'soc.siege_ville' => 'Conakry', 'soc.siege_bp' => 'BP 1234', 'soc.objet_social' => "Le négoce\nLa logistique",
            'soc.date_debut_activite' => '01/12/2026',
            'mere.denomination' => 'Kora Négoce', 'mere.forme_juridique' => 'Société Anonyme Unipersonnelle',
            'mere.pays' => 'République du Mali', 'mere.siege' => 'Bamako, quartier Badalabougou',
            'mere.rccm' => 'RCCM/ML-BKO/2020.B.1234', 'mere.rccm_date' => '15/03/2020',
            'mere.capital_chiffres' => '10000000', 'mere.capital_devise' => 'Francs CFA',
            'pv.origine' => "Établi par l'étude", 'pv.date' => '12/11/2026', 'pv.heure' => '12:00', 'pv.pages' => '2',
            'mere_associes' => [[
                'type_personne' => 'Personne physique', 'civilite' => 'M.', 'nom' => 'Issa Keita', 'prenoms' => 'Issa', 'nom_famille' => 'Keita', 'ne_a' => 'Bamako (Mali)',
                'date_naissance' => '16/06/1975', 'nationalite' => 'Malienne', 'demeurant_ville' => 'Bamako', 'quartier' => 'Quinzambougou',
                'pays' => 'Mali', 'profession' => 'Ingénieur', 'piece_type' => 'Passeport', 'cni' => 'PX000009',
                'piece_delivree_le' => '09/06/2024', 'piece_delivree_a' => 'Bamako', 'piece_expire_le' => '09/06/2029',
            ]],
            'ger.civilite' => 'Mme', 'ger.prenom_nom' => 'Fatoumata Camara', 'ger.prenoms' => 'Fatoumata', 'ger.nom_famille' => 'Camara',
            'ger.ne_a' => 'Kindia (Guinée)', 'ger.date_naissance' => '15/02/1980', 'ger.nationalite' => 'Guinéenne',
            'ger.demeurant_ville' => 'Conakry', 'ger.quartier' => 'Almamya', 'ger.commune' => 'Kaloum', 'ger.pays' => 'Guinée',
            'ger.piece_type' => 'CNI CEDEAO', 'ger.piece_numero' => 'PX000001', 'ger.piece_delivree_le' => '06/02/2025',
            'ger.piece_delivree_a' => 'Conakry', 'ger.piece_expire_le' => '06/02/2030',
        ];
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
        $reference = 'TST-SUC-' . uniqid();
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

        return str_replace("\u{00A0}", " ", $texte);
    }
}
