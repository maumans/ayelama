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
 * Les six gabarits SAS balisés le 2026-12-10 sur le dossier réel SAPHIR 360 (`docs/ACTES/SAS`,
 * session 4 du plan `docs/kit-modeles/09`) produisent un acte complet, sans rien garder du client.
 *
 * Même principe que `ModelesFinauxSasuTest`. Ce qui est propre à la SAS : plusieurs associés
 * (comparution, apports et répartition numérotée des actions, chacun un bloc), et un Président
 * qui n'est pas forcément un associé, accordé jusque dans « la Présidente est investie ».
 */
class ModelesFinauxSasTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = 'Documents reçus/Modèles finaux 2026-12/SAS';

    private const DOCUMENTS = ['statuts', 'attestation-capital', 'declaration-honneur', 'dnsv', 'insertion', 'rccm'];

    /** SAPHIR 360 et SAARE SMART — le second a servi de comparaison pour les clauses. */
    private const DONNEES_REELLES = [
        'SAPHIR', 'PLATINUM', 'Salimatou', 'Elhadj', 'Aliou', 'O05282260', 'O05215251', 'Kaporo',
        'SAARE', 'LEYBALLA', 'BALDE', 'Ingénierie de Projet', 'intermédiation',
    ];

    public function test_aucun_gabarit_ne_garde_de_donnee_des_dossiers_reels(): void
    {
        foreach (self::DOCUMENTS as $doc) {
            $chemin = base_path(self::SOURCE . "/{$doc}-sas.docx");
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
                    $this->assertStringNotContainsString($donnee, $texte, "{$doc}-sas ({$partie}) contient encore « {$donnee} »");
                }
                // « BAH » est aussi le nom de la notaire : seul celui d'un client est interdit.
                $this->assertDoesNotMatchRegularExpression('/(?<!Ayelama )(?<!AYELAMA )\bBAH\b/', $texte, "{$doc}-sas ({$partie}) contient un « BAH » de client");
            }
            $zip->close();
        }
    }

    public function test_deux_associes_une_presidente_et_un_directeur_general(): void
    {
        $textes = $this->generer($this->donnees([
            $this->dirigeant('Président', 'Mme', 'Kadiatou', 'SOW', '5'),
            $this->dirigeant('Directeur Général', 'M.', 'Ibrahima', 'CONDÉ', null),
        ]));

        $statuts = $textes['statuts'];
        $this->assertStringContainsString('SOCIETE PAR ACTIONS SIMPLIFIEE', $statuts);
        $this->assertStringContainsString('1°) Monsieur Ibrahima CONDÉ, demeurant à Conakry, quartier Dixinn', $statuts);
        $this->assertStringContainsString('2°) Madame Kadiatou SOW, demeurant à Conakry, quartier Kipé', $statuts);
        $this->assertStringContainsString('Née à Labé (Guinée), le quinze Février mille neuf cent quatre-vingt', $statuts);
        $this->assertStringContainsString('Monsieur Ibrahima CONDÉ, la somme de TRENTE MILLIONS (30.000.000) de Francs Guinéens', $statuts);
        $this->assertStringContainsString('Madame Kadiatou SOW, la somme de VINGT MILLIONS (20.000.000) de Francs Guinéens', $statuts);
        $this->assertStringContainsString('à concurrence de TROIS MILLE (3.000) actions, numérotées de 1 à 3.000', $statuts);
        $this->assertStringContainsString('à concurrence de DEUX MILLE (2.000) actions, numérotées de 3.001 à 5.000', $statuts);
        $this->assertStringContainsString('fixé à la somme de CINQUANTE MILLIONS (50.000.000)', $statuts);
        $this->assertStringContainsString('CINQ MILLE (5.000) actions de DIX MILLE (10.000) Francs Guinéens chacune', $statuts);
        $this->assertStringContainsString('est nommée Présidente de la société pour une durée de cinq (05) ans : Madame Kadiatou SOW', $statuts);
        $this->assertStringContainsString('Dans les rapports avec les tiers, la Présidente est investie', $statuts);
        $this->assertStringContainsString('est nommé Directeur Général de la société jusqu’à décision contraire des associés : Monsieur Ibrahima CONDÉ', $statuts);
        $this->assertStringContainsString('le 31 décembre 2027', $statuts);

        $this->assertStringContainsString('par deux (02) personnes physiques, en numéraire', $textes['dnsv']);
        $this->assertStringContainsString('« KANKAN CAPITAL SAS »', $textes['dnsv']);

        $this->assertSame(2, substr_count($textes['declaration-honneur'], 'DECLARATION SUR L’HONNEUR'));
        $this->assertStringContainsString('Je soussignée, Kadiatou SOW', $textes['declaration-honneur']);
        $this->assertStringContainsString('Je soussigné, Ibrahima CONDÉ', $textes['declaration-honneur']);

        $this->assertStringContainsString('ADMINISTRATION : Madame Kadiatou SOW est nommée Présidente Statutaire de ladite société, pour une durée de cinq (05) ans.', $textes['insertion']);
        $this->assertStringContainsString('ADMINISTRATION : Monsieur Ibrahima CONDÉ est nommé Directeur Général Statutaire de ladite société, jusqu’à décision contraire des associés.', $textes['insertion']);
        $this->assertStringContainsString('SIEGE SOCIAL: KIPÉ, COMMUNE DE RATOMA, CONAKRY, REPUBLIQUE DE GUINEE.', $textes['insertion']);

        $this->assertStringContainsString('SOWKadiatouNée le 15 Février 1980 à Labé (Guinée)', $textes['rccm']);
        $this->assertStringContainsString('CONDÉIbrahimaNé le 15 Février 1980 à Labé (Guinée)', $textes['rccm']);
        $this->assertStringContainsString('compétentes : Le conseil, l\'audit, etc. (Voir Statuts)', $textes['rccm']);

        $this->assertStringContainsString('la somme de CINQUANTE MILLIONS (50.000.000) FRANCS GUINEENS', $textes['attestation-capital']);
        $this->assertStringContainsString('KANKAN CAPITAL - SAS', $textes['attestation-capital']);
    }

    public function test_un_president_sans_directeur_general(): void
    {
        $textes = $this->generer($this->donnees([$this->dirigeant('Président', 'M.', 'Ibrahima', 'CONDÉ', null)]));

        $this->assertStringContainsString('Dans les rapports avec les tiers, le Président est investi', $textes['statuts']);
        $this->assertStringContainsString('est nommé Président de la société jusqu’à décision contraire des associés', $textes['statuts']);
        $this->assertStringNotContainsString('est nommé Directeur Général de la société', $textes['statuts']);
        $this->assertStringContainsString('Il peut également être nommé un ou plusieurs Directeurs Généraux', $textes['statuts']);
        $this->assertSame(1, substr_count($textes['declaration-honneur'], 'DECLARATION SUR L’HONNEUR'));
        $this->assertSame(1, substr_count($textes['insertion'], 'ADMINISTRATION :'));
    }

    // ── Outils ─────────────────────────────────────────────────────────────

    private function personne(string $civilite, string $prenoms, string $nom, string $quartier): array
    {
        return [
            'civilite' => $civilite, 'demeurant_ville' => 'Conakry', 'quartier' => $quartier, 'commune' => 'Ratoma',
            'pays' => 'Guinée', 'ne_a' => 'Labé (Guinée)', 'date_naissance' => '15/02/1980', 'nationalite' => 'Guinéenne',
            'piece_type' => 'passeport', 'piece_delivree_le' => '06/02/2025', 'piece_delivree_a' => 'Conakry',
            'piece_expire_le' => '06/02/2030',
        ];
    }

    private function dirigeant(string $fonction, string $civilite, string $prenoms, string $nom, ?string $mandat): array
    {
        return ['fonction' => $fonction, 'prenom_nom' => "{$prenoms} {$nom}", 'prenoms' => $prenoms, 'nom_famille' => $nom,
            'piece_numero' => 'PX-' . $nom, 'mandat_annees' => $mandat]
            + $this->personne($civilite, $prenoms, $nom, $nom === 'SOW' ? 'Kipé' : 'Dixinn');
    }

    /** @param list<array<string, mixed>> $dirigeants */
    private function donnees(array $dirigeants): array
    {
        return [
            'soc.denomination' => 'Kankan Capital', 'soc.capital_chiffres' => '50000000', 'soc.nombre_parts' => '5000',
            'soc.valeur_nominale_chiffres' => '10000', 'soc.siege_quartier' => 'Kipé', 'soc.siege_commune' => 'Ratoma',
            'soc.siege_ville' => 'Conakry', 'soc.objet_social' => "Le conseil\nL'audit", 'soc.premier_exercice_annee' => '2027',
            'soc.date_debut_activite' => '01/12/2026',
            'associes' => [
                ['nom' => 'Ibrahima CONDÉ', 'type_personne' => 'Personne physique', 'parts_chiffres' => '3000', 'cni' => 'PX-CONDÉ']
                    + $this->personne('M.', 'Ibrahima', 'CONDÉ', 'Dixinn'),
                ['nom' => 'Kadiatou SOW', 'type_personne' => 'Personne physique', 'parts_chiffres' => '2000', 'cni' => 'PX-SOW']
                    + $this->personne('Mme', 'Kadiatou', 'SOW', 'Kipé'),
            ],
            'dirigeants' => $dirigeants,
        ];
    }

    /** @return array<string, string> document → texte produit, espaces insécables ramenées à l'espace */
    private function generer(array $donnees): array
    {
        Storage::fake('local');

        foreach (self::DOCUMENTS as $doc) {
            Storage::disk('local')->put("modeles/societe/{$doc}-sas.docx", file_get_contents(base_path(self::SOURCE . "/{$doc}-sas.docx")));
        }

        $user = User::factory()->create();
        $type = TypeActe::firstOrCreate(['code' => 'SOC-SAS'], ['label' => 'SOC-SAS', 'categorie' => 'societe']);
        $reference = 'TST-SAS-' . fake()->unique()->numerify('####');
        $dossier = Dossier::create([
            'reference' => $reference, 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => $user->id, 'notaire_id' => $user->id, 'objet' => 'Constitution de test',
        ]);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $donnees]);

        $textes = [];
        try {
            foreach (self::DOCUMENTS as $doc) {
                $chemin = app(ActesGeneratorService::class)->genererDocument($dossier->fresh('questionnaire'), "societe/{$doc}-sas.docx", "{$doc}-sas");
                $zip = new ZipArchive();
                $this->assertTrue($zip->open(storage_path('app/public/' . $chemin)) === true);
                $xml = $zip->getFromName('word/document.xml');
                $zip->close();

                $texte = str_replace("\u{00A0}", ' ', html_entity_decode(preg_replace('/<[^>]+>/', '', $xml), ENT_QUOTES | ENT_XML1, 'UTF-8'));
                $this->assertStringNotContainsString('${', $texte, "{$doc}-sas : balise restée dans l'acte");
                $textes[$doc] = $texte;
            }
        } finally {
            File::deleteDirectory(storage_path("app/public/documents/{$reference}"));
        }

        return $textes;
    }
}
