<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
use App\Models\Questionnaire;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Support\RedactionSau;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * Les sept actes SAU balisés le 2026-12-22 (décision #196, plan `docs/kit-modeles/11`) produisent un
 * acte complet, dans le mode que leur modèle couvre, pour un actionnaire société comme personne.
 *
 * Ce qui est propre à la SAU : deux circuits (Conseil d'Administration, Administrateur Général), un
 * seul actionnaire, des adresses à l'étranger, et ce qui manque écrit en pointillés (#195).
 */
class ModelesFinauxSauTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = 'Documents reçus/Modèles finaux 2026-12/SAU';

    private const CONSEIL = ['attestation-capital', 'dnsv', 'depot-actes', 'bulletin', 'rccm', 'rccm-bis'];

    private const ADMINISTRATEUR_GENERAL = ['statuts', 'attestation-capital'];

    private const COPIES = ['attestation-capital' => 'ATTESTATION'];

    /**
     * Ce que les dossiers réels portaient et qu'aucun gabarit ne doit garder. Des mots de sociétés et
     * de lieux, jamais une personne ni une pièce : ce fichier est versionné, les actes non.
     */
    private const DONNEES_REELLES = [
        'TEMSG', 'TOTALENERG', 'TotalEnerg', 'AMCO', 'ATLANTIC', 'AQUARIUS', 'BELVEDERE', 'Belvédère', 'SIMFER',
        'Simandou', 'WASSOU', 'VISTA GUI', 'Coleah', 'KPMG', 'Ernst', 'ERNST', 'A2A', 'Hamriyah', 'Singapour',
        'Nouméa', 'TIASSALE', 'Tiassale', 'Mapusa', '143.000.000', '140.000.000', '0690', '21422', 'Hydrocarbures',
        'portuaire',
    ];

    /** @var array<string, string> document → XML produit */
    private array $xml = [];

    public function test_aucun_gabarit_ne_garde_de_donnee_du_dossier_reel(): void
    {
        foreach (array_unique([...self::CONSEIL, ...self::ADMINISTRATEUR_GENERAL]) as $doc) {
            $chemin = base_path(self::SOURCE . "/{$doc}-sau.docx");
            $this->assertFileExists($chemin);
            $this->assertFileEquals($chemin, base_path('docs/ACTES/SAU_BALISES/' . (self::COPIES[$doc] ?? strtoupper(str_replace('-', '_', $doc))) . '_SAU_balises.docx'));

            $zip = new ZipArchive();
            $zip->open($chemin);
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $partie = $zip->getNameIndex($i);
                if (! str_ends_with($partie, '.xml')) {
                    continue;
                }
                $texte = strip_tags($zip->getFromIndex($i));
                // Le jaune posé par l'étude sur un passage à revoir ne sort pas dans l'acte (les cases
                // du RCCM, elles, sont des champs de formulaire surlignés dans toutes les formes).
                if ($doc !== 'rccm') {
                    $this->assertStringNotContainsString('<w:highlight', $zip->getFromIndex($i), "{$doc}-sau ({$partie}) garde un surlignage.");
                }
                foreach (self::DONNEES_REELLES as $donnee) {
                    $this->assertStringNotContainsString($donnee, $texte, "{$doc}-sau ({$partie}) contient encore « {$donnee} »");
                }
            }
            $zip->close();
        }
    }

    public function test_conseil_d_administration_avec_une_societe_actionnaire(): void
    {
        $t = $this->generer($this->conseil(), self::CONSEIL);

        $this->assertStringContainsString('la somme de DEUX CENTS MILLIONS (200.000.000) FRANCS GUINEENS', $t['attestation-capital']);
        $this->assertStringContainsString('la libération totale du Capital Social de la Société KANKAN MINES SAU, en formation', $t['attestation-capital']);

        $dnsv = $t['dnsv'];
        $this->assertStringContainsString('KANKAN MINESEN ABREGE « KM »SOCIETE ANONYME UNIPERSONNELLE AVEC CONSEIL D’ADMINISTRATIONCAPITAL SOCIAL : 200.000.000 DE FRANCS', $dnsv);
        $this->assertStringContainsString('SIEGE SOCIAL : IMMEUBLE FICTIF', $dnsv);
        $this->assertStringContainsString('Madame Fatou KEITA, demeurant à Conakry (Guinée) quartier Kipé, Commune de Ratoma ;', $dnsv);
        $this->assertStringContainsString('A ce, présente ;', $dnsv);
        $this->assertStringContainsString('Ci-après dénommée "', $dnsv);
        $this->assertStringContainsString('de : KANKAN MINES en abrégé « KM ».', $dnsv);
        $this->assertStringContainsString('libérées à concurrence de la totalité de leur valeur nominale par une (01) personne morale, en numéraire', $dnsv);
        $this->assertStringContainsString('correspondant à la totalité de la valeur nominale', $dnsv);
        $this->assertStringContainsString('dans les livres de Banque Fictive SA sous le numéro 000111222.', $dnsv);

        $depot = $t['depot-actes'];
        $this->assertStringContainsString('Constitutives tenue en date du 04 Novembre 2026', $depot);
        $this->assertStringContainsString('pour une durée de deux (02) exercices sociaux', $depot);
        $this->assertStringContainsString('clos le 31 Décembre 2028', $depot);
        $this->assertStringContainsString('Monsieur Alpha SYLLA, Ingénieur, demeurant au quartier Dixinn, Commune de Ratoma, né à Labé (Guinée), le quinze Février', $depot);
        // Une administratrice domiciliée hors de Guinée : ni quartier ni commune.
        $this->assertStringContainsString('Madame Claire MARTIN, demeurant en France, 10 Rue Inventée, née à', $depot);
        $this->assertSame(3, substr_count($depot, 'titulaire du passeport numéro'), 'Un paragraphe par administrateur.');
        $this->assertStringContainsString('titulaire : Cabinet AUDIT ;', preg_replace('/\s+/u', ' ', $depot));
        $this->assertStringContainsString('le Conseil désigne Monsieur Alpha SYLLA en qualité de Président du Conseil', $depot);
        $this->assertStringContainsString('de nommer Monsieur Benoît CAMARA en qualité de Directeur Général pour', $depot);
        $this->assertStringNotContainsString('Directeur Général Adjoint', $depot, "Annoncé à l'ordre du jour sans qu'il y en ait un.");
        $this->assertStringContainsString('sur trois (03), seize (16) et trois (03) pages', $depot);

        $bulletin = $t['bulletin'];
        $this->assertStringContainsString('gérée par Monsieur Alpha SYLLA (PCA) et Monsieur Benoît CAMARA (DG)', $bulletin);
        $this->assertStringContainsString('Je soussigné Monsieur Paul REPRESENTANT, agissant au nom et pour le compte de la société dénommée Société SOCIETE MERE', $bulletin);
        $this->assertStringContainsString('ayant son siège social à Kipé, Commune de Ratoma, Conakry, République de Guinée, immatriculée au Registre de Commerce et du Crédit Mobilier sous numéro RCCM/GN.TCC.2020.B.00001', $bulletin);
        $this->assertStringNotContainsString('demandée par moi-même', $bulletin, 'Le bulletin de la personne physique ne sort pas.');
        $this->assertSame(1, substr_count($bulletin, 'Après avoir pris connaissance'));

        $rccm = $t['rccm'];
        $this->assertStringContainsString('SIGLE : KM', $rccm);
        $this->assertStringContainsString('DUREE : 99 ANNEES', $rccm);
        $this->assertStringContainsString('SYLLA', $rccm);
        $this->assertStringContainsString('CAMARA', $rccm);
        $this->assertStringContainsString('Quartier Dixinn, Commune de Ratoma, Conakry, (République de Guinée)', $rccm);

        $bis = $t['rccm-bis'];
        $this->assertStringContainsString('ADMINISTRATEUR ET PRESIDENT DU CONSEIL D’ADMINISTRATION(PCA)', $bis);
        $this->assertStringContainsString('ADMINISTRATEUR ET DIRECTEUR GENERAL', $bis);
        $this->assertStringContainsString('ADMINISTRATRICE', $bis);
    }

    public function test_conseil_d_administration_avec_une_personne_actionnaire_unique(): void
    {
        $donnees = $this->conseil();
        $donnees['actionnaires'] = [$this->actionnairePersonne()];
        $donnees['soc.capital_libere_chiffres'] = '50000000';
        $donnees['actionnaires'][0]['libere_chiffres'] = '50000000';

        $t = $this->generer($donnees, self::CONSEIL);

        $this->assertStringContainsString('Je soussignée Madame Kadiatou SOW, demeurant à Conakry (Guinée) quartier Kipé, Commune de Ratoma ;Née à Labé (Guinée)', $t['bulletin']);
        $this->assertStringContainsString('sans que j’aie été touchée par une publicité', $t['bulletin']);
        $this->assertStringNotContainsString('mandate', $t['bulletin']);
        $this->assertStringNotContainsString('Pour la personnes morale', $t['bulletin']);
        $this->assertStringContainsString('par une (01) personne physique, en numéraire', $t['dnsv']);
        // Un quart seulement : l'attestation ne peut pas dire « totale ».
        $this->assertStringContainsString('la libération partielle du Capital Social', $t['attestation-capital']);
        $this->assertStringContainsString('correspondant à vingt-cinq pourcent (25,00%) de la valeur nominale', $t['dnsv']);
    }

    /**
     * Le pays tel que l'application l'enregistre : « République de Guinée » depuis une fiche, rien
     * en saisie libre. Les autres tests donnent « Guinée », qu'aucun des deux chemins ne produit —
     * d'où deux défauts vus seulement en créant un dossier à l'écran (2026-12-23).
     */
    public function test_le_pays_d_une_fiche_ou_son_absence_ecrivent_la_meme_adresse(): void
    {
        foreach (['République de Guinée', null] as $pays) {
            $donnees = ['requerant.pays' => $pays] + $this->conseil();
            foreach (['administrateurs', 'dirigeants', 'actionnaires'] as $bloc) {
                $donnees[$bloc] = array_map(fn (array $l) => ['pays' => $pays] + $l, $donnees[$bloc]);
            }

            $textes = $this->generer($donnees, ['dnsv', 'depot-actes', 'rccm', 'rccm-bis', 'bulletin']);

            foreach ($textes as $doc => $texte) {
                $this->assertStringNotContainsString('République de République', $texte, $doc);
            }
            $this->assertStringContainsString('demeurant à Conakry (Guinée) quartier Kipé', $textes['dnsv']);
            $this->assertStringContainsString('demeurant à Conakry (Guinée) quartier Kipé', $textes['depot-actes']);
            $this->assertStringContainsString('Conakry, (République de Guinée)', $textes['rccm']);
        }
    }

    public function test_statuts_avec_administrateur_general_et_une_societe_etrangere(): void
    {
        $donnees = $this->administrateurGeneral();
        $donnees['actionnaires'][0] = [
            'forme' => 'Société de droit étranger', 'adresse_etrangere' => 'au Bureau 12, Zone Franche, Pays Fictif',
            'registre' => 'Registre des Compagnies', 'rccm' => 'X-1234', 'rccm_date' => '22/11/2023',
        ] + $donnees['actionnaires'][0];

        $statuts = $this->generer($donnees, self::ADMINISTRATEUR_GENERAL)['statuts'];

        $this->assertStringContainsString('Société de droit étranger, ayant son siège social au Bureau 12, Zone Franche, Pays Fictif, immatriculée au Registre des Compagnies sous numéro X-1234 en date du 22 Novembre 2023 ;', $statuts);
        $this->assertStringContainsString('Représentée par Monsieur Paul REPRESENTANT, Gérant, ayant tous pouvoirs', $statuts);
        $this->assertStringContainsString('Ci-après dénommée «', $statuts);
        $this->assertStringContainsString('Le siège social est fixé à ', $statuts);
        $this->assertStringContainsString('Dès à présent Madame Aïcha BAH, demeurant à Conakry (Guinée) quartier Kipé, Commune de Ratoma; née à Labé (Guinée), le 15 Février 1980, de nationalité Guinéenne, pour une durée de deux (02) années,', $statuts);
        $this->assertStringContainsString('sera clos le 31 Décembre 2027', $statuts);
        $this->assertStringContainsString('correspondant à la totalité de la valeur des actions', $statuts);
        $this->assertSame(1, substr_count($statuts, 'exploitation minière ;'));
    }

    public function test_statuts_avec_administrateur_general_et_une_personne_sans_sigle(): void
    {
        $donnees = $this->administrateurGeneral();
        $donnees['actionnaires'] = [$this->actionnairePersonne()];
        unset($donnees['soc.sigle']);

        $statuts = $this->generer($donnees, self::ADMINISTRATEUR_GENERAL)['statuts'];

        $this->assertStringContainsString('Madame Kadiatou SOW, demeurant à Conakry (Guinée) quartier Kipé, Commune de Ratoma ;Née à Labé (Guinée)', $statuts);
        $this->assertStringContainsString('A ce, présente', $statuts);
        $this->assertStringNotContainsString('Représentée par', $statuts);
        $this->assertStringNotContainsString('En abrégé', $statuts, "Pas de sigle, pas de ligne « En abrégé ».");
        $this->assertStringContainsString('dénomination sociale de : KANKAN MINES.', $statuts);
    }

    public function test_bulletin_dnsv_et_rccm_avec_administrateur_general(): void
    {
        $requerant = array_filter($this->conseil(), fn ($k) => str_starts_with($k, 'requerant.'), ARRAY_FILTER_USE_KEY);
        $textes = $this->generer(['actionnaires' => [$this->actionnairePersonne()]] + $requerant + $this->administrateurGeneral(), ['bulletin', 'dnsv', 'rccm'], '-ag');

        $this->assertStringContainsString('La société est gérée par Madame Aïcha BAH (Administrateur Général).', $textes['bulletin']);
        $this->assertStringContainsString('Je soussignée Madame Kadiatou SOW', $textes['bulletin']);
        $this->assertStringContainsString("il a été établi les statuts d'une Société Anonyme Unipersonnelle", $textes['dnsv']);
        $this->assertStringContainsString('Madame Fatou KEITA, demeurant à Conakry', $textes['dnsv']);
        $this->assertStringContainsString('Societe Anonyme Unipersonnelle avec Administrateur Général', $textes['rccm']);
        $this->assertMatchesRegularExpression('/BAH\s*Aïcha\s*Née\s+à\s+Labé \(Guinée\), le 15 Février 1980.*Administrateur Général/u', $textes['rccm']);
        foreach ($textes as $doc => $texte) {
            $this->assertDoesNotMatchRegularExpression("/conseil d.administration|\(PCA\)|\(DG\)|avec CA\b/iu", $texte, "{$doc} parle encore du Conseil.");
        }
    }

    /**
     * Ces trois gabarits n'ont pas d'original à l'étude : ils sont ceux du Conseil, jugés fidèles
     * (`FideliteGabaritsSocieteTest`), aux seules mentions du mode près. Une correction portée à l'un
     * doit l'être à l'autre.
     */
    public function test_les_actes_de_l_administrateur_general_sont_ceux_du_conseil_au_mode_pres(): void
    {
        $lire = function (string $chemin): array {
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($chemin) === true, $chemin);
            $parties = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $parties[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
            }
            $zip->close();

            return $parties;
        };
        $texte = fn (string $xml) => html_entity_decode(preg_replace('/<[^>]+>/', '', $xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $changements = [
            'bulletin' => [
                'AVEC CONSEIL D’ADMINISTRATION' => 'AVEC ADMINISTRATEUR GENERAL', 'avec Conseil d’Administration' => 'avec Administrateur Général',
                '${pca.civilite_longue} ${pca.prenom_nom} (PCA) et ${dg.civilite_longue} ${dg.prenom_nom} (DG).' => '${administrateur_general.civilite_longue} ${administrateur_general.prenom_nom} (Administrateur Général).',
            ],
            'dnsv' => ['AVEC CONSEIL D’ADMINISTRATION' => 'AVEC ADMINISTRATEUR GENERAL', "établi le dépôt des statuts d'une" => "établi les statuts d'une"],
            'rccm' => ['avec CA' => 'avec Administrateur Général', '${organes.fonction_accordee}' => '${organes.fonction}', '${organes.' => '${administrateurs_generaux.'],
        ];

        foreach ($changements as $doc => $remplacements) {
            $conseil = $lire(base_path(self::SOURCE . "/{$doc}-sau.docx"));
            $general = $lire(base_path(self::SOURCE . "/{$doc}-sau-ag.docx"));
            $attendu = $texte($conseil['word/document.xml']);
            foreach ($remplacements as $avant => $apres) {
                $this->assertStringContainsString($avant, $attendu, $doc);
                $attendu = str_replace($avant, $apres, $attendu);
            }
            $this->assertSame($attendu, $texte($general['word/document.xml']), $doc);
            unset($conseil['word/document.xml'], $general['word/document.xml']);
            $this->assertSame($conseil, $general, "{$doc} : styles, en-têtes ou réglages différents.");

            $copie = base_path('docs/ACTES/SAU_BALISES/' . strtoupper($doc) . '_SAU_AG_balises.docx');
            $this->assertFileEquals(base_path(self::SOURCE . "/{$doc}-sau-ag.docx"), $copie);
        }
    }

    public function test_un_dossier_a_peine_rempli_ecrit_des_pointilles_jamais_un_blanc(): void
    {
        $minimum = [
            'soc.denomination' => 'Kankan Mines', 'soc.capital_chiffres' => '200000000',
            'soc.capital_libere_chiffres' => '200000000', 'soc.nombre_actions' => '200', 'soc.valeur_nominale_chiffres' => '1000000',
        ];
        $ca = $this->generer(['soc.mode_administration' => "Conseil d'Administration",
            'actionnaires' => [['nom' => 'SOCIETE MERE', 'civilite' => 'Société', 'type_personne' => 'Personne morale']]] + $minimum, self::CONSEIL);

        $this->assertStringContainsString('tenue en date du ' . RedactionSau::POINTILLES, $ca['depot-actes']);
        $this->assertStringContainsString('sur ………… (……), ………… (……) et ………… (……) pages', $ca['depot-actes']);
        $this->assertStringContainsString('sous le numéro ' . RedactionSau::POINTILLES, $ca['dnsv']);

        $ag = $this->generer(['soc.mode_administration' => 'Administrateur Général',
            'actionnaires' => [['nom' => 'Awa CAMARA', 'type_personne' => 'Personne physique']],
            'administrateurs_generaux' => [['fonction' => 'Administrateur Général', 'prenom_nom' => 'Awa CAMARA']]] + $minimum, self::ADMINISTRATEUR_GENERAL);

        foreach ([...$ca, ...$ag] as $doc => $texte) {
            // Une balise vide laisse sa trace entre deux mots de l'étude.
            $this->assertDoesNotMatchRegularExpression('/(,\s*,|\(\s*\)|\bnuméro\s*[,;.]|\ble\s*[,;]|\bà\s*[,;])/u', $texte, "{$doc} : un blanc est resté dans l'acte.");
        }
    }

    // ── Outils ─────────────────────────────────────────────────────────────

    private function personne(string $civilite, string $quartier): array
    {
        return [
            'civilite' => $civilite, 'demeurant_ville' => 'Conakry', 'quartier' => $quartier, 'commune' => 'Ratoma',
            'pays' => 'Guinée', 'ne_a' => 'Labé (Guinée)', 'date_naissance' => '15/02/1980', 'nationalite' => 'Guinéenne',
            'piece_type' => 'passeport', 'piece_delivree_le' => '06/02/2025', 'piece_delivree_a' => 'Conakry',
            'piece_expire_le' => '06/02/2030',
        ];
    }

    private function membre(string $fonction, string $civilite, string $prenoms, string $nom, string $quartier): array
    {
        return ['fonction' => $fonction, 'prenom_nom' => "{$prenoms} {$nom}", 'prenoms' => $prenoms, 'nom_famille' => $nom,
            'piece_numero' => 'PX-' . $nom] + $this->personne($civilite, $quartier);
    }

    private function actionnairePersonne(): array
    {
        return ['nom' => 'Kadiatou SOW', 'type_personne' => 'Personne physique', 'actions_chiffres' => '200',
            'libere_chiffres' => '200000000', 'cni' => 'PX-SOW'] + $this->personne('Mme', 'Kipé');
    }

    private function commun(): array
    {
        $representant = [];
        foreach ($this->personne('M.', 'Dixinn') + ['prenom_nom' => 'Paul REPRESENTANT', 'piece_numero' => 'PX-REP'] as $cle => $valeur) {
            $representant["repr_{$cle}"] = $valeur;
        }

        return [
            'soc.denomination' => 'Kankan Mines', 'soc.sigle' => 'KM', 'soc.capital_chiffres' => '200000000',
            'soc.capital_libere_chiffres' => '200000000', 'soc.nombre_actions' => '200', 'soc.valeur_nominale_chiffres' => '1000000',
            'soc.siege_complement' => 'Immeuble Fictif', 'soc.siege_quartier' => 'Kipé', 'soc.siege_commune' => 'Ratoma', 'soc.siege_ville' => 'Conakry',
            'soc.objet_social' => "L'exploitation minière\nLe transport", 'soc.duree' => '99', 'soc.premier_exercice_annee' => '2027',
            'soc.date_debut_activite' => '01/04/2027', 'soc.banque_depot' => 'Banque Fictive SA', 'soc.compte_depot' => '000111222',
            'actionnaires' => [[
                'nom' => 'SOCIETE MERE', 'civilite' => 'Société', 'type_personne' => 'Personne morale', 'forme' => 'Société Anonyme',
                'capital_chiffres' => '10000000', 'demeurant_ville' => 'Conakry', 'quartier' => 'Kipé', 'commune' => 'Ratoma',
                'rccm' => 'RCCM/GN.TCC.2020.B.00001', 'rccm_date' => '15/03/2020',
                'representant_legal' => 'Paul REPRESENTANT', 'representant_qualite' => 'Gérant',
                'actions_chiffres' => '200', 'libere_chiffres' => '200000000',
            ] + $representant],
        ];
    }

    private function conseil(): array
    {
        return $this->commun() + [
            'soc.mode_administration' => "Conseil d'Administration",
            'administrateurs' => [
                ['profession' => 'Ingénieur'] + $this->membre("Président du Conseil d'Administration", 'M.', 'Alpha', 'SYLLA', 'Dixinn'),
                $this->membre('Administrateur', 'M.', 'Benoît', 'CAMARA', 'Kipé'),
                ['adresse_etrangere' => 'en France, 10 Rue Inventée'] + $this->membre('Administrateur', 'Mme', 'Claire', 'MARTIN', ''),
            ],
            'dirigeants' => [$this->membre('Directeur Général', 'M.', 'Benoît', 'CAMARA', 'Kipé')],
            'requerant.civilite' => 'Mme', 'requerant.prenom_nom' => 'Fatou KEITA', 'requerant.demeurant_ville' => 'Conakry',
            'requerant.pays' => 'Guinée', 'requerant.quartier' => 'Kipé', 'requerant.commune' => 'Ratoma', 'requerant.ne_a' => 'Labé (Guinée)',
            'requerant.date_naissance' => '15/02/1980', 'requerant.nationalite' => 'Guinéenne', 'requerant.piece_type' => 'Passeport',
            'requerant.piece_numero' => 'PX-KEITA', 'requerant.piece_delivree_le' => '06/02/2025', 'requerant.piece_delivree_a' => 'Conakry',
            'requerant.piece_expire_le' => '06/02/2030',
            'cac_titulaire.prenom_nom' => 'Cabinet AUDIT', 'cac_titulaire.adresse' => 'Kaloum, Conakry',
            'cac_suppleant.prenom_nom' => 'Cabinet REVISION', 'cac_suppleant.adresse' => 'Matam, Conakry',
            'soc.date_decisions_constitutives' => '04/11/2026', 'soc.depot_pages_decisions' => '3',
            'soc.date_statuts_ssp' => '04/11/2026', 'soc.depot_pages_statuts' => '16',
            'soc.ca_date' => '04/11/2026', 'soc.depot_pages_conseil' => '3', 'soc.mandat_administrateurs_annees' => '2',
        ];
    }

    private function administrateurGeneral(): array
    {
        return $this->commun() + [
            'soc.mode_administration' => 'Administrateur Général',
            'administrateurs_generaux' => [['mandat_annees' => '2'] + $this->membre('Administrateur Général', 'Mme', 'Aïcha', 'BAH', 'Kipé')],
        ];
    }

    /**
     * @param  list<string>  $documents
     * @return array<string, string> document → texte produit, espaces insécables ramenées à l'espace
     */
    private function generer(array $donnees, array $documents, string $suffixe = ''): array
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $type = TypeActe::firstOrCreate(['code' => 'SOC-SAU'], ['label' => 'SOC-SAU', 'categorie' => 'societe']);
        $reference = 'TST-SAU-' . fake()->unique()->numerify('####');
        $dossier = Dossier::create([
            'reference' => $reference, 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => $user->id, 'notaire_id' => $user->id, 'objet' => 'Constitution de test',
        ]);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $donnees]);

        $textes = [];
        try {
            foreach ($documents as $doc) {
                Storage::disk('local')->put("modeles/societe/{$doc}-sau{$suffixe}.docx", file_get_contents(base_path(self::SOURCE . "/{$doc}-sau{$suffixe}.docx")));
                $chemin = app(ActesGeneratorService::class)->genererDocument($dossier->fresh('questionnaire'), "societe/{$doc}-sau{$suffixe}.docx", "{$doc}-sau{$suffixe}");
                $zip = new ZipArchive();
                $this->assertTrue($zip->open(storage_path('app/public/' . $chemin)) === true);
                $this->xml[$doc] = $zip->getFromName('word/document.xml');
                $zip->close();

                $texte = str_replace("\u{00A0}", ' ', html_entity_decode(preg_replace('/<[^>]+>/', '', $this->xml[$doc]), ENT_QUOTES | ENT_XML1, 'UTF-8'));
                $this->assertStringNotContainsString('${', $texte, "{$doc}-sau{$suffixe} : balise restée dans l'acte");
                $textes[$doc] = $texte;
            }
        } finally {
            File::deleteDirectory(storage_path("app/public/documents/{$reference}"));
        }

        return $textes;
    }
}
