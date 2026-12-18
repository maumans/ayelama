<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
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
 * Les six gabarits SASU balisés le 2026-12-10 sur le dossier réel SAMEN WERK (`docs/ACTES/SASU`,
 * session 3 du plan `docs/kit-modeles/09`) produisent un acte **complet**, avec des données
 * fictives — et ne gardent rien du client réel.
 *
 * Même principe que `ModelesFinauxSocieteTest` : on génère pour de vrai et on lit le document,
 * parce qu'une balise résolvable peut sortir vide. Les gabarits sont lus dans le dépôt
 * (`Documents reçus/Modèles finaux 2026-12/SASU/`).
 *
 * Pas de page de garde : celles de constitution ne sont plus générées (décision #166).
 */
class ModelesFinauxSasuTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = 'Documents reçus/Modèles finaux 2026-12/SASU';

    private const DOCUMENTS = ['statuts', 'attestation-capital', 'declaration-honneur', 'dnsv', 'insertion', 'rccm'];

    /** SAMEN WERK, son associé unique, son DG, et ce que l'insertion de l'étude contenait à tort. */
    private const DONNEES_REELLES = [
        'SAMEN', 'WERK', 'NDIAYE', 'Ousmane', 'El Hadji', 'A04717726', '19780703', 'Nongo village',
        'Sédhiou', 'Dakar', 'Sénégal', 'MINT/DGPN', 'Coléah', 'Matam', 'Mohamed', 'FiBank',
    ];

    public function test_aucun_gabarit_ne_garde_de_donnee_du_dossier_reel(): void
    {
        foreach (self::DOCUMENTS as $doc) {
            $chemin = base_path(self::SOURCE . "/{$doc}-sasu.docx");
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
                    $this->assertStringNotContainsString($donnee, $texte, "{$doc}-sasu ({$partie}) contient encore « {$donnee} »");
                }
                $this->assertDoesNotMatchRegularExpression('/\bSY\b/', $texte, "{$doc}-sasu ({$partie}) contient encore « SY »");
            }
            $zip->close();
        }
    }

    public function test_l_associe_unique_preside_et_le_dg_a_son_article(): void
    {
        $textes = $this->generer($this->donnees([
            ['fonction' => 'Directeur Général', 'civilite' => 'M.', 'prenom_nom' => 'Lamine KOUROUMA',
             'nom_famille' => 'KOUROUMA', 'prenoms' => 'Lamine', 'ne_a' => 'Kankan (Guinée)', 'date_naissance' => '03/07/1978',
             'nationalite' => 'Guinéenne', 'demeurant_ville' => 'Conakry', 'quartier' => 'Taouyah', 'commune' => 'Ratoma',
             'pays' => 'Guinée', 'piece_type' => 'carte d’identité', 'piece_numero' => 'CI0000002',
             'piece_delivree_le' => '22/03/2017', 'piece_delivree_a' => 'Conakry', 'piece_expire_le' => '21/03/2027',
             'mandat_annees' => '5'],
        ]));

        $statuts = $textes['statuts'];
        $this->assertStringContainsString('SOCIETE PAR ACTIONS SIMPLIFIEE UNIPERSONNELLE', $statuts);
        $this->assertStringContainsString('Madame Aïssatou BARRY, demeurant à Conakry, quartier Kipé, Commune de Ratoma (Guinée)', $statuts);
        $this->assertStringContainsString('Née à Labé (Guinée), le quinze Février mille neuf cent quatre-vingt', $statuts);
        $this->assertStringContainsString('A ce, présente', $statuts);
        $this->assertStringContainsString('Ci-après dénommée « L’ASSOCIE UNIQUE »', $statuts);
        $this->assertStringContainsString('VINGT MILLIONS (20.000.000)', $statuts);
        $this->assertStringContainsString('DEUX CENTS (200) actions de CENT MILLE (100.000)', $statuts);
        $this->assertStringContainsString("Le conseil ;L'audit ;", $statuts);
        // L'associé unique préside : l'article 13 la nomme Présidente, accords compris.
        $this->assertStringContainsString('est nommée en qualité de Présidente de la société, jusqu’à la décision contraire de l’associé unique', $statuts);
        $this->assertSame(2, substr_count($statuts, 'Madame Aïssatou BARRY, demeurant à Conakry'), 'Comparution et article Président.');
        // Le DG a son article, avec la durée de son mandat.
        $this->assertStringContainsString('est nommé en qualité de Directeur Général de la société, pour une durée de cinq (05) ans', $statuts);
        $this->assertStringContainsString('Monsieur Lamine KOUROUMA, demeurant à Conakry, quartier Taouyah, Commune de Ratoma (Guinée), né à Kankan (Guinée)', $statuts);
        $this->assertStringContainsString('clos le 31 Décembre 2027', $statuts);

        $this->assertStringContainsString('par une (01) personne physique, en numéraire', $textes['dnsv']);
        $this->assertStringContainsString('en formation KANKAN CONSEIL SASU', $textes['dnsv']);

        // Une déclaration par dirigeant : la Présidente, puis le DG.
        $this->assertSame(2, substr_count($textes['declaration-honneur'], 'DECLARATION SUR L’HONNEUR'));
        $this->assertStringContainsString('Je soussignée, Aïssatou BARRY', $textes['declaration-honneur']);
        $this->assertStringContainsString('Je soussigné, Lamine KOUROUMA', $textes['declaration-honneur']);

        $this->assertStringContainsString('ADMINISTRATION : Madame Aïssatou BARRY est nommée Présidente Statutaire', $textes['insertion']);
        $this->assertStringContainsString('ADMINISTRATION : Monsieur Lamine KOUROUMA est nommé Directeur Général Statutaire de ladite société, pour une durée de cinq (05) ans.', $textes['insertion']);
        $this->assertStringContainsString('SIEGE SOCIAL: KIPÉ, COMMUNE DE RATOMA, CONAKRY, REPUBLIQUE DE GUINEE.', $textes['insertion']);
        $this->assertStringContainsString('DEUX MILLE VINGT-SEPT', $textes['insertion']);

        // Une ligne de RCCM par dirigeant, avec la fonction accordée.
        $this->assertStringContainsString('BARRYAïssatouNée le 15 Février 1980 à Labé (Guinée)', $textes['rccm']);
        $this->assertStringContainsString('Présidente', $textes['rccm']);
        $this->assertStringContainsString('KOUROUMALamineNé le 03 Juillet 1978 à Kankan (Guinée)', $textes['rccm']);
        $this->assertStringContainsString("Le conseil, l'audit, etc. (Voir Statuts)", $textes['rccm']);

        $this->assertStringContainsString('VINGT MILLIONS (20.000.000) FRANCS GUINEENS', $textes['attestation-capital']);
        $this->assertStringContainsString('KANKAN CONSEIL - SASU', $textes['attestation-capital']);
    }

    public function test_sans_directeur_general_l_article_se_tait(): void
    {
        $textes = $this->generer($this->donnees([]));

        $this->assertStringNotContainsString('est nommé en qualité de Directeur Général de la société', $textes['statuts']);
        // Le texte général de l'article 13-2 demeure : il dit ce qu'un DG pourrait être.
        $this->assertStringContainsString('Il peut également être nommé un ou plusieurs Directeurs Généraux', $textes['statuts']);
        $this->assertSame(1, substr_count($textes['declaration-honneur'], 'DECLARATION SUR L’HONNEUR'));
        $this->assertSame(1, substr_count($textes['insertion'], 'ADMINISTRATION :'));
    }

    // ── Outils ─────────────────────────────────────────────────────────────

    /** @param list<array<string, mixed>> $dirigeants */
    private function donnees(array $dirigeants): array
    {
        return [
            'soc.denomination' => 'Kankan Conseil', 'soc.capital_chiffres' => '20000000', 'soc.nombre_parts' => '200',
            'soc.valeur_nominale_chiffres' => '100000', 'soc.siege_quartier' => 'Kipé', 'soc.siege_commune' => 'Ratoma',
            'soc.siege_ville' => 'Conakry', 'soc.objet_social' => "Le conseil\nL'audit", 'soc.premier_exercice_annee' => '2027',
            'soc.date_debut_activite' => '01/12/2026',
            'pp.type_personne' => 'Personne physique',
            'pp.civilite' => 'Mme', 'pp.prenom_nom' => 'Aïssatou BARRY', 'pp.nom_famille' => 'BARRY', 'pp.prenoms' => 'Aïssatou',
            'pp.demeurant_ville' => 'Conakry', 'pp.quartier' => 'Kipé', 'pp.commune' => 'Ratoma', 'pp.pays' => 'Guinée',
            'pp.ne_a' => 'Labé (Guinée)', 'pp.date_naissance' => '15/02/1980', 'pp.nationalite' => 'Guinéenne',
            'pp.piece_type' => 'passeport', 'pp.piece_numero' => 'PX000001', 'pp.piece_delivree_le' => '06/02/2025',
            'pp.piece_delivree_a' => 'Conakry', 'pp.piece_expire_le' => '06/02/2030',
            'dirigeants' => $dirigeants,
        ];
    }

    /** @return array<string, string> document → texte produit, espaces insécables ramenées à l'espace */
    private function generer(array $donnees): array
    {
        Storage::fake('local');

        foreach (self::DOCUMENTS as $doc) {
            Storage::disk('local')->put("modeles/societe/{$doc}-sasu.docx", file_get_contents(base_path(self::SOURCE . "/{$doc}-sasu.docx")));
        }

        $user = User::factory()->create();
        $type = TypeActe::firstOrCreate(['code' => 'SOC-SASU'], ['label' => 'SOC-SASU', 'categorie' => 'societe']);
        $reference = 'TST-SASU-' . fake()->unique()->numerify('####');
        $dossier = Dossier::create([
            'reference' => $reference, 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => $user->id, 'notaire_id' => $user->id, 'objet' => 'Constitution de test',
        ]);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $donnees]);

        $textes = [];
        try {
            foreach (self::DOCUMENTS as $doc) {
                $chemin = app(ActesGeneratorService::class)->genererDocument($dossier->fresh('questionnaire'), "societe/{$doc}-sasu.docx", "{$doc}-sasu");
                $zip = new ZipArchive();
                $this->assertTrue($zip->open(storage_path('app/public/' . $chemin)) === true);
                $xml = $zip->getFromName('word/document.xml');
                $zip->close();

                $texte = str_replace("\u{00A0}", ' ', html_entity_decode(preg_replace('/<[^>]+>/', '', $xml), ENT_QUOTES | ENT_XML1, 'UTF-8'));
                $this->assertStringNotContainsString('${', $texte, "{$doc}-sasu : balise restée dans l'acte");
                $textes[$doc] = $texte;
            }
        } finally {
            File::deleteDirectory(storage_path("app/public/documents/{$reference}"));
        }

        return $textes;
    }
}
