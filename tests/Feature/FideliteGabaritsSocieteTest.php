<?php

namespace Tests\Feature;

use App\Models\ModeleActe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * Les 24 gabarits de constitution (SARLU, SARL, SAS, SASU) sont ceux que
 * `tools/fidelite/verifier-fidelite.py` a jugés fidèles, dans leur mise en forme, aux actes de
 * l'étude dont ils sont tirés.
 *
 * Pourquoi (2026-12-10) : l'étude a trouvé la comparution des statuts SARL entièrement en gras,
 * alors que seul « 1°) Monsieur … DIALLO, » l'est dans son acte. Mesuré : 816 écarts sur les 24
 * gabarits. Rien ne les voyait — ni `verifier-balises.php`, ni les tests de génération, qui
 * regardent le texte. Ce sont des actes notariés : la mise en forme fait partie de l'acte.
 *
 * Le vérificateur aligne chaque gabarit sur sa référence, caractère par caractère. Les références
 * portent des données de clients réels et ne sont pas versionnées : ce test ne peut pas refaire la
 * comparaison. Il garantit que chaque gabarit est **exactement** celui qui a été jugé fidèle
 * (empreinte de chaque partie XML, `tools/fidelite/empreintes.json`). Retoucher un gabarit le fait
 * échouer jusqu'à ce que le vérificateur, relancé avec `--empreintes`, l'ait à nouveau accepté —
 * il refuse tant qu'un écart n'est ni corrigé ni justifié dans `ecarts-voulus.json`.
 */
class FideliteGabaritsSocieteTest extends TestCase
{
    use RefreshDatabase;

    private const EMPREINTES = 'tools/fidelite/empreintes.json';

    private const FORMES = [
        'SARLU' => 'Documents reçus/Modèles finaux 2026-11/SARLU',
        'SARL'  => 'Documents reçus/Modèles finaux 2026-11/SARL',
        'SAS'   => 'Documents reçus/Modèles finaux 2026-12/SAS',
        'SASU'  => 'Documents reçus/Modèles finaux 2026-12/SASU',
        'SA'    => 'Documents reçus/Modèles finaux 2026-12/SA',
        'SAU'   => 'Documents reçus/Modèles finaux 2026-12/SAU',
    ];

    private const ACTES = [
        'statuts' => 'STATUTS', 'attestation-capital' => 'ATTESTATION', 'declaration-honneur' => 'DECLARATION',
        'dnsv' => 'DNSV', 'insertion' => 'INSERTION', 'rccm' => 'RCCM',
        'liste-souscripteurs' => 'LISTE_SOUSCRIPTEURS', 'rccm-bis' => 'RCCM_BIS',
        'bulletin' => 'BULLETIN', 'feuille-presence-ag' => 'FEUILLE_PRESENCE_AG', 'feuille-presence-ca' => 'FEUILLE_PRESENCE_CA',
        'pv-ag' => 'PV_AG', 'pv-ca' => 'PV_CA', 'depot-actes' => 'DEPOT_ACTES',
    ];

    /**
     * Les actes de chaque forme — miroir de `REFERENCES` dans `tools/fidelite/verifier-fidelite.py`.
     * La SA (2026-12-11) n'a pas de déclaration (question 7 du plan 10), mais une liste des
     * souscripteurs, un RCCM Mo Bis et, depuis le 2026-12-18 (#186), ses actes secondaires — dont
     * l'attestation, celle de la SAS adaptée.
     *
     * @return list<string>
     */
    private function actesDe(string $forme): array
    {
        return match ($forme) {
            'SA' => ['statuts', 'attestation-capital', 'dnsv', 'liste-souscripteurs', 'insertion', 'rccm', 'rccm-bis',
                'bulletin', 'feuille-presence-ag', 'feuille-presence-ca', 'pv-ag', 'pv-ca'],
            // Les sept actes que l'étude a remis (2026-12-22, #196) ; ni insertion ni PV.
            'SAU' => ['statuts', 'attestation-capital', 'dnsv', 'depot-actes', 'bulletin', 'rccm', 'rccm-bis'],
            default => ['statuts', 'attestation-capital', 'declaration-honneur', 'dnsv', 'insertion', 'rccm'],
        };
    }

    /** @return array<string, array{fichier: string, parties: array<string, string>}> */
    private function empreintes(): array
    {
        $json = json_decode((string) file_get_contents(base_path(self::EMPREINTES)), true, flags: JSON_THROW_ON_ERROR);

        return $json['gabarits'];
    }

    /** @return array<string, string> partie => sha256, `docProps/` exclu (comme `empreinte.py`) */
    private function parties(string $chemin): array
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($chemin) === true, "Gabarit illisible : {$chemin}");
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nom = $zip->getNameIndex($i);
            if (str_starts_with($nom, 'docProps/') || str_ends_with($nom, '/')) {
                continue;
            }
            $out[$nom] = hash('sha256', $zip->getFromIndex($i));
        }
        $zip->close();
        ksort($out, SORT_STRING);

        return $out;
    }

    public function test_les_43_gabarits_sont_ceux_juges_fideles(): void
    {
        $empreintes = $this->empreintes();
        $attendus = [];
        foreach (self::FORMES as $forme => $dossier) {
            foreach ($this->actesDe($forme) as $acte) {
                $attendus[] = $acte . '-' . strtolower($forme);
            }
        }
        sort($attendus);
        $connus = array_keys($empreintes);
        sort($connus);
        $this->assertSame($attendus, $connus, 'empreintes.json doit couvrir les 43 gabarits, et eux seuls.');

        $derives = [];
        foreach ($empreintes as $cle => $e) {
            $chemin = base_path($e['fichier']);
            $this->assertFileExists($chemin, "{$cle} : gabarit absent.");
            $reelles = $this->parties($chemin);
            $changees = array_keys(array_diff_assoc($reelles, $e['parties']) + array_diff_assoc($e['parties'], $reelles));
            if ($changees) {
                $derives[] = "{$e['fichier']} (" . implode(', ', $changees) . ')';
            }
        }

        $this->assertSame([], $derives,
            "Gabarits modifiés depuis leur vérification de fidélité. Relancer\n"
            . "  python -I -X utf8 tools/fidelite/verifier-fidelite.py --empreintes\n"
            . "(références de docs/ACTES/<FORME>/ requises) — il refuse tant qu'un écart de mise en forme reste :\n  "
            . implode("\n  ", $derives));
    }

    public function test_les_copies_de_docs_actes_sont_les_memes_fichiers(): void
    {
        // `docs/ACTES/<FORME>_BALISES/` sert de dossier de travail à l'étude : une copie divergente
        // y ferait relire un gabarit qui n'est pas celui en service.
        $ecarts = [];
        foreach (self::FORMES as $forme => $dossier) {
            foreach ($this->actesDe($forme) as $acte) {
                $copie = self::ACTES[$acte];
                $source = base_path("{$dossier}/{$acte}-" . strtolower($forme) . '.docx');
                $double = base_path("docs/ACTES/{$forme}_BALISES/{$copie}_{$forme}_balises.docx");
                if (! is_file($double) || hash_file('sha256', $double) !== hash_file('sha256', $source)) {
                    $ecarts[] = $double;
                }
            }
        }
        $this->assertSame([], $ecarts, 'Copies _BALISES absentes ou différentes du gabarit.');
    }

    /**
     * « 3ème Etage » : l'étude met « ème » en exposant (12 occurrences sur 12 dans ses actes
     * finaux). `${office.adresse}` le rendait à plat — défaut que le gabarit seul ne pouvait pas
     * corriger, la balise étant une constante du moteur. Contrôlé sur le document **produit**.
     */
    public function test_l_adresse_de_l_office_garde_son_exposant(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('modeles/societe/dnsv-sarlu.docx',
            file_get_contents(base_path(self::FORMES['SARLU'] . '/dnsv-sarlu.docx')));

        $user = \App\Models\User::factory()->create();
        $type = \App\Models\TypeActe::firstOrCreate(['code' => 'SOC-SARLU'], ['label' => 'SARLU', 'categorie' => 'societe']);
        $dossier = \App\Models\Dossier::create([
            'reference' => 'TST-ADR-0001', 'type_acte_id' => $type->id, 'etape' => \App\Enums\EtapeDossier::Edition,
            'redacteur_id' => $user->id, 'notaire_id' => $user->id, 'objet' => 'Adresse de l’office',
        ]);
        \App\Models\Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => ['soc.denomination' => 'Fleuve Énergie']]);

        try {
            $chemin = app(\App\Services\ActesGeneratorService::class)
                ->genererDocument($dossier->fresh('questionnaire'), 'societe/dnsv-sarlu.docx', 'dnsv-sarlu');
            $zip = new ZipArchive();
            $zip->open(storage_path('app/public/' . $chemin));
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory(storage_path('app/public/documents/TST-ADR-0001'));
        }

        $this->assertStringNotContainsString('${office.adresse}', $xml);
        $this->assertMatchesRegularExpression(
            '#<w:t[^>]*>Nongo, 3</w:t></w:r><w:r>(?:(?!</w:r>).)*<w:vertAlign w:val="superscript"/>(?:(?!</w:r>).)*<w:t[^>]*>ème</w:t></w:r><w:r>(?:(?!</w:r>).)*<w:t[^>]*> Etage, Immeuble VISTA BANK</w:t>#s',
            $xml,
            '« ème » doit être un run à part, en exposant, entre « Nongo, 3 » et « Etage ».'
        );
        // L'exposant ne déborde pas : seul « ème » est surélevé.
        $this->assertSame(1, substr_count($xml, '<w:vertAlign w:val="superscript"/>') - substr_count(
            (string) file_get_contents('zip://' . base_path(self::FORMES['SARLU'] . '/dnsv-sarlu.docx') . '#word/document.xml'),
            '<w:vertAlign w:val="superscript"/>'
        ));
    }

    /**
     * « pour une durée de **cinq (05) ans** : » — les statuts SAS de l'étude ne mettent en gras que
     * la durée. `${….mandat_texte}` rendait la phrase d'une seule forme ; le gabarit porte
     * désormais `${….mandat_debut}${….mandat_duree}`, la seconde en gras. Contrôlé sur l'acte
     * produit, pour le Président et le Directeur Général.
     */
    public function test_les_statuts_sas_mettent_la_duree_du_mandat_en_gras(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('modeles/societe/statuts-sas.docx',
            file_get_contents(base_path(self::FORMES['SAS'] . '/statuts-sas.docx')));

        $dirigeant = fn (string $fonction, string $civ, string $nom, ?string $annees) => [
            'fonction' => $fonction, 'civilite' => $civ, 'prenom_nom' => $nom, 'mandat_annees' => $annees,
            'demeurant_ville' => 'Conakry', 'quartier' => 'Kipé', 'commune' => 'Ratoma', 'pays' => 'Guinée',
            'ne_a' => 'Labé (Guinée)', 'date_naissance' => '25/03/1991', 'nationalite' => 'Guinéenne',
            'piece_type' => 'passeport', 'piece_numero' => 'PX1', 'piece_delivree_le' => '10/03/2025',
            'piece_delivree_a' => 'Conakry', 'piece_expire_le' => '10/03/2035',
        ];
        $user = \App\Models\User::factory()->create();
        $type = \App\Models\TypeActe::firstOrCreate(['code' => 'SOC-SAS'], ['label' => 'SAS', 'categorie' => 'societe']);
        $dossier = \App\Models\Dossier::create([
            'reference' => 'TST-MAN-0001', 'type_acte_id' => $type->id, 'etape' => \App\Enums\EtapeDossier::Edition,
            'redacteur_id' => $user->id, 'notaire_id' => $user->id, 'objet' => 'Durée du mandat',
        ]);
        \App\Models\Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => [
            'soc.denomination' => 'Fleuve Énergie',
            'associes' => [['civilite' => 'M.', 'nom' => 'Alpha BARRY', 'parts_chiffres' => '100']],
            'dirigeants' => [
                $dirigeant('Président', 'Mme', 'Kadiatou SOW', '5'),
                $dirigeant('Directeur Général', 'M.', 'Alpha BARRY', '1'),
            ],
        ]]);

        try {
            $chemin = app(\App\Services\ActesGeneratorService::class)
                ->genererDocument($dossier->fresh('questionnaire'), 'societe/statuts-sas.docx', 'statuts-sas');
            $zip = new ZipArchive();
            $zip->open(storage_path('app/public/' . $chemin));
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory(storage_path('app/public/documents/TST-MAN-0001'));
        }

        $run = fn (string $texte) => '#<w:r>(?:<w:rPr>((?:(?!</w:rPr>).)*)</w:rPr>)?<w:t[^>]*>' . preg_quote($texte, '#') . '</w:t></w:r>#s';
        foreach (['cinq (05) ans' => 'pour une durée de ', 'un (01) an' => 'pour une durée d’'] as $duree => $debut) {
            $this->assertMatchesRegularExpression($run($duree), $xml, "« {$duree} » doit être un run à part.");
            preg_match($run($duree), $xml, $m);
            $this->assertStringContainsString('<w:b/>', $m[1] ?? '', "« {$duree} » doit être en gras, comme chez l'étude.");
            $this->assertMatchesRegularExpression($run($debut), $xml);
            preg_match($run($debut), $xml, $m);
            $this->assertStringNotContainsString('<w:b/>', $m[1] ?? '', "« {$debut} » reste maigre.");
            // Sans `xml:space="preserve"`, Word supprime l'espace finale : « durée decinq ».
            $this->assertStringContainsString('<w:t xml:space="preserve">' . $debut . '</w:t>', $xml, "« {$debut} » perd son espace.");
        }
        $this->assertStringNotContainsString('mandat_', $xml, 'Balise de mandat restée dans l’acte.');
    }

    public function test_le_seeder_installe_ces_fichiers_en_version_2_1(): void
    {
        Storage::fake('local');
        $this->seed(\Database\Seeders\TypeActeSeeder::class);
        $this->seed(\Database\Seeders\ModeleActeSeeder::class);

        foreach (self::FORMES as $forme => $dossier) {
            foreach ($this->actesDe($forme) as $acte) {
                $fichier = $acte . '-' . strtolower($forme) . '.docx';
                $modele = ModeleActe::where('chemin_fichier', "modeles/societe/{$fichier}")->first();
                $this->assertNotNull($modele, "{$fichier} : aucun modèle.");
                // 2.2 : statuts SAS, durée du mandat en gras (#176) ; 2.0 : les douze SA, première
                // version installée (#179, #186) ; 2.1 : les autres (#174).
                // Statuts, DNSV et RCCM : nombre de pages et cases d'une constitution (#190), une
                // version de plus que leurs voisins.
                $retouche = in_array($acte, ['statuts', 'dnsv', 'rccm', 'rccm-bis', 'pv-ag', 'pv-ca', 'feuille-presence-ca'], true);
                $attendue = match (true) {
                    $fichier === 'statuts-sas.docx' => '2.3',
                    // le nouveau modèle RCCM de l'étude (#192)
                    $fichier === 'rccm-sa.docx'     => '2.2',
                    // le bulletin d'une personne physique ajouté (#189)
                    $fichier === 'bulletin-sa.docx' => '2.1',
                    // première version installée (#196)
                    $forme === 'SAU'                => '1.0',
                    $forme === 'SA'                 => $retouche ? '2.1' : '2.0',
                    default                         => $retouche ? '2.2' : '2.1',
                };
                $this->assertSame($attendue, $modele->version, "{$fichier} : version.");
                $this->assertSame(
                    hash_file('sha256', base_path("{$dossier}/{$fichier}")),
                    hash('sha256', Storage::disk('local')->get("modeles/societe/{$fichier}")),
                    "{$fichier} : le seeder n'installe pas le gabarit vérifié."
                );
            }
        }
    }
}
