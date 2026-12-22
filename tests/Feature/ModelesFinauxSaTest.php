<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
use App\Models\Questionnaire;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use Illuminate\Support\Facades\File;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * Les six actes principaux SA balisés le 2026-12-11 sur le dossier réel PETROSIM (`docs/ACTES/SA`,
 * session 3 du plan `docs/kit-modeles/10`) produisent un acte complet, sans rien garder du client.
 *
 * Même principe que `ModelesFinauxSasTest`. Ce qui est propre à la SA : des actionnaires personnes
 * morales **et** physiques (deux sous-blocs, numérotation continue), la libération partielle ou
 * totale (le paragraphe du surplus disparaît), le PCA et le DG nommés dans une même phrase, une
 * ligne de RCCM par organe, une ligne du Mo Bis par administrateur, le siège chez l'office.
 *
 * ⚠️ Non installés : la migration, le seeder et les rattachements sont la session 5.
 */
class ModelesFinauxSaTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = 'Documents reçus/Modèles finaux 2026-12/SA';

    private const DOCUMENTS = ['statuts', 'dnsv', 'liste-souscripteurs', 'insertion', 'rccm', 'rccm-bis',
        // Actes secondaires, balisés le 2026-12-18 (décision #186).
        'bulletin', 'attestation-capital', 'feuille-presence-ag', 'feuille-presence-ca', 'pv-ag', 'pv-ca'];

    /** @var array<string, string> document → XML produit (`word/document.xml`) */
    private array $xml = [];

    /** Copie de `docs/ACTES/SA_BALISES/` quand son nom ne se déduit pas du gabarit. */
    private const COPIES = ['attestation-capital' => 'ATTESTATION'];

    /** PETROSIM : sociétés, personnes, numéros, banque, commissaires aux comptes, objet. */
    private const DONNEES_REELLES = [
        'PETROSIM', 'LOURA', 'BUNKER', 'LBS', 'SIMANDOU', 'Simandou', 'GUINEE OIL', 'TRAORE', 'SANGARE', 'Saran',
        'HANN', 'DOUKOURE', 'PEDRO', 'Floreale', 'Floréale', 'AA0820355', 'Camayenne', 'Sangoyah', 'Kamsar', 'Bamako',
        '06619', '01766', '024.405A', '03665', 'CORIS', 'GRANT', 'Thornton', 'FIDUCIAIRE', 'pétroliers', 'Coléah',
        'Sandervalia', 'Taouyah', '20.000.000.000', '10.840.000.000', '54,20', '9.160.000.000', '14.200',
        'ayeama',
    ];

    public function test_aucun_gabarit_ne_garde_de_donnee_du_dossier_reel(): void
    {
        foreach (self::DOCUMENTS as $doc) {
            $chemin = base_path(self::SOURCE . "/{$doc}-sa.docx");
            $this->assertFileExists($chemin);
            $this->assertFileEquals($chemin, base_path('docs/ACTES/SA_BALISES/' . (self::COPIES[$doc] ?? strtoupper(str_replace('-', '_', $doc))) . '_SA_balises.docx'), "Les deux copies de {$doc}-sa divergent.");

            $zip = new ZipArchive();
            $zip->open($chemin);
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $partie = $zip->getNameIndex($i);
                if (! str_ends_with($partie, '.xml')) {
                    continue;
                }
                $texte = strip_tags($zip->getFromIndex($i));
                foreach (self::DONNEES_REELLES as $donnee) {
                    $this->assertStringNotContainsString($donnee, $texte, "{$doc}-sa ({$partie}) contient encore « {$donnee} »");
                }
            }
            $zip->close();
        }
    }

    public function test_societes_et_personne_actionnaires_liberation_partielle_siege_chez_l_office(): void
    {
        $textes = $this->generer($this->donnees());

        $statuts = $textes['statuts'];
        $this->assertStringContainsString('KANKAN MINES', $statuts);
        $this->assertStringContainsString('SIÈGE SOCIAL : FIXE PROVISOIREMENT A L’ETUDE NOTARIALE MAITRE AYELAMA BAH, 3ème ETAGE, IMMEUBLE VISTA BANK, NONGO, COMMUNE DE RATOMA, CONAKRY, REPUBLIQUE DE GUINEE, BP :2668', $statuts);
        $this->assertStringContainsString('1°) La société SOCIETE ALPHA, en abrégé « SA1 », société à Responsabilité Limitée, au capital de GNF 10.000.000, ayant son siège social à Kipé, commune de Ratoma, Conakry, République de Guinée, immatriculée au Registre de Commerce et du Crédit Mobilier sous le numéro RCCM/GN.TCC.2020.B.00001 du 15 Mars 2020.', $statuts);
        $this->assertStringContainsString('Représentée par Monsieur Représentant ALPHA, Gérant, ayant tous pouvoirs', $statuts);
        // Sans sigle, la comparution enchaîne sur la forme.
        $this->assertStringContainsString('2°) La société SOCIETE BETA, société Anonyme, au capital de GNF', $statuts);
        $this->assertStringContainsString('3°) Madame Kadiatou SOW, demeurant à Conakry, quartier Kipé, commune de Ratoma, Guinée ;', $statuts);
        $this->assertStringContainsString('Née à Labé (Guinée), le quinze Février mille neuf cent quatre-vingt', $statuts);
        $this->assertStringContainsString('Le siège social est fixé PROVISOIREMENT A L’ETUDE NOTARIALE', $statuts);
        $this->assertStringContainsString('libérées à hauteur de vingt-cinq pourcent (25,00%) du montant du capital soit la somme de CINQUANTE MILLIONS (50.000.000)', $statuts);
        $this->assertStringContainsString('La libération du surplus soit le montant de CENT CINQUANTE MILLIONS (150.000.000) de Francs Guinéens', $statuts);
        $this->assertStringContainsString('numérotées de 1 à 20.000,', $statuts);
        $this->assertStringContainsString('le 31 décembre 2027', $statuts);
        $this->assertStringContainsString('fixée à quatre-vingt-dix-neuf (99) années', $statuts);

        $dnsv = $textes['dnsv'];
        $this->assertStringContainsString('Monsieur Ibrahima CONDÉ, demeurant à Conakry (Guinée), quartier Dixinn, Commune de Ratoma ;', $dnsv);
        $this->assertStringContainsString('A ce présent ;', $dnsv);
        $this->assertStringContainsString('en date du 02 Mars 2027.', $dnsv);
        $this->assertStringContainsString('libérées partiellement de leur valeur nominale par une (01) personne physique et deux (02) personnes morales, en numéraire.', $dnsv);
        $this->assertStringContainsString('correspondant à vingt-cinq pourcent (25,00%)', $dnsv);
        $this->assertStringContainsString('dans les livres de Ecobank Guinée SA.', $dnsv);
        $this->assertStringContainsString('trois (03) bulletins de souscription', $dnsv);
        $this->assertStringContainsString('La libération du surplus', $dnsv);

        $liste = $textes['liste-souscripteurs'];
        $this->assertStringContainsString('1LA SOCIÉTÉ SOCIETE ALPHA, EN ABRÉGÉ « SA1 », SOCIÉTÉ À RESPONSABILITÉ LIMITÉE', $liste);
        $this->assertStringContainsString('10.000100.000.00050%', $liste);
        $this->assertStringContainsString('3MADAME KADIATOU SOW', $liste);
        $this->assertStringContainsString('20.000200.000.000100%', $liste);

        $insertion = $textes['insertion'];
        $this->assertStringContainsString('KANKAN MINES SA', $insertion);
        $this->assertStringContainsString('SIEGE SOCIAL : PROVISOIREMENT A L’ETUDE NOTARIALE', $insertion);
        $this->assertStringContainsString('Madame Aïssatou BARRY ;Monsieur Ibrahima CONDÉ ;Monsieur Mamadou DIALLO ;', $insertion);
        $this->assertStringContainsString("nomme Madame Aïssatou BARRY en qualité de Présidente du Conseil d'Administration et Monsieur Ibrahima CONDÉ, en qualité de Directeur Général.", $insertion);
        $this->assertStringContainsString('Titulaire : Cabinet AUDIT, ayant son siège social à Kaloum, Conakry', $insertion);

        $rccm = $textes['rccm'];
        $this->assertStringContainsString('ADRESSE DU SIEGE : PROVISOIREMENT A L’ETUDE NOTARIALE', $rccm);
        $this->assertStringContainsString('SIGLE : KM', $rccm);
        $this->assertStringContainsString('DUREE : 99 ANNEES', $rccm);
        $this->assertStringContainsString('BARRYAïssatouNée le 15 Février 1980, à Labé (Guinée)', $rccm);
        $this->assertStringContainsString(' PCA', $rccm);
        $this->assertStringContainsString('CONDÉIbrahimaNé le 15 Février 1980, à Labé (Guinée)', $rccm);
        $this->assertStringContainsString('Date de début : Le 01 Avril 2027.', $rccm);
        // Modèle de l'étude du 2026-12-22 (#192) : « Commune de », « République de ».
        $this->assertStringContainsString('Kipé, Commune de Ratoma, Conakry (République de Guinée).', $rccm);

        $bis = $textes['rccm-bis'];
        $this->assertStringContainsString('Madame Aïssatou BARRY, demeurant à Conakry (Guinée), quartier Kipé, Commune de Ratoma, née à Labé (Guinée), le 15 Février 1980, de nationalité Guinéenne.', $bis);
        $this->assertStringContainsString('PRÉSIDENTE DU CONSEIL D’ADMINISTRATION(PCA)', $bis);
        $this->assertSame(2, substr_count($bis, 'ADMINISTRATEUR'), 'Deux administrateurs simples, plus la PCA.');
        // Ibrahima CONDÉ siège au conseil et dirige la société (#191).
        $this->assertSame(1, substr_count($bis, 'ADMINISTRATEUR – DIRECTEUR GÉNÉRAL'), 'Le DG administrateur, et lui seul.');
        $this->assertStringContainsString('Monsieur Mamadou DIALLO, demeurant à Conakry (Guinée), quartier Dixinn, Commune de Ratoma, né à Labé (Guinée)', $bis);

        // Un bulletin par société souscriptrice, puis un par personne physique (#189).
        // Les balises racine y sont remplies **avant** le clonage du document : elles sortaient
        // vides (« divisé en  (20.000) actions », objet « - ; ») jusqu'au 2026-12-18.
        $bulletin = $textes['bulletin'];
        $this->assertSame(3, substr_count($bulletin, 'BULLETIN DE SOUSCRIPTION'));
        $this->assertSame(3, substr_count($bulletin, 'divisé en VINGT MILLE (20.000) actions de valeur nominale égale à DIX MILLE (10.000)'));
        $this->assertSame(3, substr_count($bulletin, 'au prix de souscription de DIX MILLE (10.000) Francs'));
        $this->assertSame(3, substr_count($bulletin, 'exploitation minière ;'));
        $this->assertStringNotContainsString('- ;', $bulletin);
        $this->assertStringContainsString('Je soussigné Monsieur Représentant ALPHA, Gérant de la société SOCIETE ALPHA, en abrégé « SA1 », société à Responsabilité Limitée', $bulletin);
        $this->assertStringContainsString('pour le compte de la société SOCIETE BETA à SIX MILLE (6.000) actions', $bulletin);
        $this->assertStringContainsString('la somme de VINGT-CINQ MILLIONS (25.000.000) Francs Guinéens, représentant vingt-cinq pourcent (25,00%)', $bulletin);
        $this->assertStringContainsString('bon pour souscription de 6.000 actions', $bulletin);
        // La personne physique : comparution de l'étude pour une personne, accordée, et sa
        // souscription sans « au nom et pour le compte de ».
        $this->assertStringContainsString('Je soussignée Kadiatou SOW, demeurant à Conakry, quartier Kipé, commune de Ratoma, Guinée, née à Labé (Guinée), le quinze Février mille neuf cent quatre-vingt, de nationalité Guinéenne, titulaire du passeport numéro PX-SOW', $bulletin);
        $this->assertStringContainsString('je déclare souscrire à QUATRE MILLE (4.000) actions de ladite société', $bulletin);
        $this->assertStringContainsString('bon pour souscription de 4.000 actions', $bulletin);
        $this->assertSame(2, substr_count($bulletin, 'au nom et pour le compte de'), 'Les deux sociétés seulement.');
        // Chaque bulletin commence sur sa page, sauf le premier : en tête de document, l'aperçu
        // (`docx-preview`) dessinait une page blanche (signalé le 2026-12-21).
        $this->assertSame(2, substr_count($this->xml['bulletin'], '<w:pageBreakBefore'), 'Un saut de page avant chaque bulletin, le premier excepté.');
        preg_match('/<w:body>.*?<\/w:p>/s', $this->xml['bulletin'], $premier);
        $this->assertStringNotContainsString('pageBreakBefore', $premier[0]);

        $this->assertStringContainsString('du Capital Social de la Société KANKAN MINES - SA, en formation.', $textes['attestation-capital']);

        $feuilleAg = $textes['feuille-presence-ag'];
        $this->assertStringContainsString('La société SOCIETE ALPHA, en abrégé « SA1 »', $feuilleAg);
        $this->assertStringContainsString('Représentée par Monsieur Représentant ALPHA, Gérant, ayant tous pouvoirs', $feuilleAg);
        $this->assertStringContainsString('Madame Kadiatou SOW, demeurant à Conakry (Guinée), quartier Kipé, Commune de Ratoma, née à Labé (Guinée), le 15 Février 1980, de nationalité Guinéenne.', $feuilleAg);
        $this->assertStringContainsString('arrêtée à trois (03) actionnaires', $feuilleAg);
        $this->assertStringContainsString('02 Mars 2027', $feuilleAg);

        $feuilleCa = $textes['feuille-presence-ca'];
        $this->assertStringContainsString('Madame Aïssatou BARRY, demeurant à Conakry (Guinée), quartier Kipé, Commune de Ratoma, née à Labé (Guinée)', $feuilleCa);
        $this->assertStringContainsString('Monsieur Mamadou DIALLO, demeurant à Conakry (Guinée), quartier Dixinn', $feuilleCa);

        $pvAg = $textes['pv-ag'];
        $this->assertStringContainsString('possèdent VINGT MILLE (20.000) actions', $pvAg);
        $this->assertStringContainsString('Madame Aïssatou BARRY ;Monsieur Ibrahima CONDÉ ;Monsieur Mamadou DIALLO ;', $pvAg);
        $this->assertStringContainsString('libéré à hauteur de vingt-cinq pourcent (25,00%) soit la somme de CINQUANTE MILLIONS (50.000.000)', $pvAg);
        $this->assertStringContainsString('La libération du surplus, soit le montant de CENT CINQUANTE MILLIONS (150.000.000)', $pvAg);
        $this->assertStringContainsString('Titulaire : Cabinet AUDIT, ayant son siège social à Kaloum, Conakry', $pvAg);
        $this->assertStringContainsString('confère tous pouvoirs à Ibrahima CONDÉ', $pvAg);

        $pvCa = $textes['pv-ca'];
        $this->assertStringContainsString("nomme Madame Aïssatou BARRY en qualité du Président du Conseil d’Administration", $pvCa);
        $this->assertStringContainsString('nomme Monsieur Ibrahima CONDÉ en qualité de Directeur Général', $pvCa);
    }

    public function test_un_capital_entierement_libere_n_ecrit_pas_de_surplus_et_un_siege_saisi_s_ecrit(): void
    {
        $donnees = $this->donnees();
        $donnees['soc.capital_libere_chiffres'] = '200000000';
        $donnees['actionnaires'][0]['libere_chiffres'] = '100000000';
        $donnees['actionnaires'][1]['libere_chiffres'] = '60000000';
        $donnees['actionnaires'][2]['libere_chiffres'] = '40000000';
        $donnees['soc.siege_chez_office'] = false;
        $donnees['soc.siege_quartier'] = 'Kipé';

        $textes = $this->generer($donnees);

        foreach (['statuts', 'dnsv', 'insertion'] as $doc) {
            $this->assertStringNotContainsString('La libération du surplus soit', $textes[$doc], "{$doc} : surplus écrit alors que tout est libéré");
        }
        $this->assertStringNotContainsString('La libération du surplus', $textes['pv-ag'], 'pv-ag : surplus écrit alors que tout est libéré');
        $this->assertStringContainsString('libérées à concurrence de la totalité de leur valeur nominale par', $textes['dnsv']);
        $this->assertStringContainsString('SIÈGE SOCIAL : KIPÉ, COMMUNE DE RATOMA', $textes['statuts']);
        $this->assertStringContainsString('Le siège social est fixé à KIPÉ, COMMUNE DE RATOMA, CONAKRY, REPUBLIQUE DE GUINEE.', $textes['statuts']);
        $this->assertStringContainsString('ADRESSE DU SIEGE : KIPÉ, COMMUNE DE RATOMA, CONAKRY, REPUBLIQUE DE GUINEE.', $textes['rccm']);
        $this->assertStringNotContainsString('PROVISOIREMENT', $textes['statuts']);
    }

    public function test_des_actionnaires_tous_personnes_physiques_ont_chacun_leur_bulletin(): void
    {
        // SOC-2026-0012 en production (2026-12-21) : deux personnes physiques, bulletin vide.
        $donnees = $this->donnees();
        $donnees['actionnaires'] = [
            ['nom' => 'Ismael DIAKITE', 'type_personne' => 'Personne physique', 'actions_chiffres' => '10000', 'libere_chiffres' => '25000000', 'cni' => 'PX-1'] + $this->personne('M.', 'Kipé'),
            ['nom' => 'Aïcha DIALLO', 'type_personne' => 'Personne physique', 'actions_chiffres' => '10000', 'libere_chiffres' => '25000000', 'cni' => 'PX-2'] + $this->personne('Mme', 'Dixinn'),
        ];

        $bulletin = $this->generer($donnees)['bulletin'];

        $this->assertSame(2, substr_count($bulletin, 'BULLETIN DE SOUSCRIPTION'));
        $this->assertStringContainsString('Je soussigné Ismael DIAKITE, demeurant à Conakry, quartier Kipé', $bulletin);
        $this->assertStringContainsString('Je soussignée Aïcha DIALLO, demeurant à Conakry, quartier Dixinn', $bulletin);
        $this->assertStringNotContainsString('pour le compte de', $bulletin);
        $this->assertSame(1, substr_count($this->xml['bulletin'], '<w:pageBreakBefore'), 'Pas de page blanche en tête, un saut avant le second bulletin.');
    }

    public function test_les_pv_ecrivent_ce_qui_se_derive_et_gardent_des_pointilles_pour_le_reste(): void
    {
        // Relevé du 2026-12-21 (#191) : sans la carte « Assemblée constitutive et premier Conseil »,
        // ni date de début d'activité.
        $donnees = $this->donnees();
        unset($donnees['soc.date_debut_activite']);
        $t = $this->generer($donnees);

        $pvAg = $t['pv-ag'];
        $this->assertStringContainsString("L'an deux mille vingt-sept,Le 02 Mars,", $pvAg);
        // Le président de séance, par la règle que le PV écrit : SOCIETE ALPHA, 10.000 actions sur 20.000.
        $this->assertStringContainsString("l'Assemblée est présidée par Monsieur Représentant ALPHA, représentant légal", $pvAg);
        $this->assertStringContainsString('Monsieur Représentant ALPHA, dépose sur le bureau', $pvAg);
        // La moitié du capital n'est pas la majorité.
        $this->assertStringContainsString('sur convocation faite par Monsieur Représentant ALPHA, Gérant de la société SOCIETE ALPHA en abrégé « SA1 », après', $pvAg);
        $this->assertStringContainsString('exercices sociaux (2027 et 2028)', $pvAg);
        $this->assertStringContainsString('à ………… heures', $pvAg);
        $this->assertStringContainsString('pour une durée de ………… (……) ans', $pvAg);
        $this->assertStringContainsString('levée à ………… heures et ………… minutes', $pvAg);

        $this->assertStringContainsString('arrêtée à trois (03) administrateurs', $t['feuille-presence-ca']);
        $this->assertStringContainsString('confère spécialement tous pouvoirs à Monsieur Ibrahima CONDÉ, à l’effet', $t['pv-ca']);
        $this->assertStringContainsString('La réunion est présidée par …………………………………… ;', $t['pv-ca']);
        $this->assertStringContainsString('versement de capital établie le ……………………… par Ecobank', $t['statuts']);
        // L'année du jour, et non celle des actes de l'étude.
        $this->assertStringContainsString('Le ……………………' . now()->year, $t['rccm']);
        // Modèle RCCM de l'étude du 2026-12-22 (#192) : le jour du début d'activité en blanc.
        $this->assertStringContainsString('Date de début : Le ………… ' . now()->year . '.', $t['rccm']);
    }

    public function test_la_carte_des_seances_remplit_les_pv(): void
    {
        $t = $this->generer($this->donnees() + [
            'soc.ag_ouverture_heure' => '10:00', 'soc.ag_cloture_heure' => '12:15',
            'soc.ag_scrutateur_1' => 'Madame Awa CAMARA', 'soc.ag_scrutateur_2' => 'Monsieur Sékou KEITA', 'soc.ag_secretaire' => 'Monsieur Alpha BAH',
            'soc.mandat_administrateurs_annees' => '2', 'soc.date_attestation_versement' => '10/03/2027',
            'soc.ca_date' => '02/03/2027', 'soc.ca_heure' => '15:30', 'soc.ca_convocateur' => 'Monsieur Représentant ALPHA',
            'soc.ca_president' => 'Madame Aïssatou BARRY', 'soc.ca_secretaire' => 'Monsieur Mamadou DIALLO',
        ]);

        $pvAg = $t['pv-ag'];
        $this->assertStringContainsString('à 10 heures', $pvAg);
        $this->assertStringContainsString('Madame Awa CAMARA et Monsieur Sékou KEITA, sont désignés comme scrutateurs', $pvAg);
        $this->assertStringContainsString('Monsieur Alpha BAH, est désigné secrétaire de séance', $pvAg);
        // Deux ans à partir de 2027 : le mandat prend fin avec l'exercice 2028.
        $this->assertStringContainsString('pour une durée de deux (02) ans', $pvAg);
        $this->assertStringContainsString('clos le 31 Décembre 2028.', $pvAg);
        $this->assertStringContainsString('levée à 12 heures et 15 minutes', $pvAg);

        $pvCa = $t['pv-ca'];
        $this->assertStringContainsString("L'an deux mille vingt-sept,Le 02 Mars ;A Conakry, à 15 heures et 30 minutes", $pvCa);
        $this->assertStringContainsString('sur convocation faite par Monsieur Représentant ALPHA.', $pvCa);
        $this->assertStringContainsString('La réunion est présidée par Madame Aïssatou BARRY ;Monsieur Mamadou DIALLO, est désigné secrétaire de séance', $pvCa);
        $this->assertStringContainsString('exercice clos le 31 décembre 2028', $pvCa);
        $this->assertStringContainsString('Conakry, le 02 Mars 2027', $t['feuille-presence-ca']);
        $this->assertStringContainsString('versement de capital établie le 10 Mars 2027 par Ecobank', $t['statuts']);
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

    private function donnees(): array
    {
        $morale = fn (string $nom, ?string $sigle, string $forme, string $actions, string $libere) => [
            'nom' => $nom, 'civilite' => 'Société', 'type_personne' => 'Personne morale', 'sigle' => $sigle, 'forme' => $forme,
            'capital_chiffres' => '10000000', 'demeurant_ville' => 'Conakry', 'quartier' => 'Kipé', 'commune' => 'Ratoma',
            'rccm' => 'RCCM/GN.TCC.2020.B.00001', 'rccm_date' => '15/03/2020',
            'representant_legal' => 'Monsieur Représentant ALPHA', 'representant_qualite' => 'Gérant',
            'actions_chiffres' => $actions, 'libere_chiffres' => $libere,
        ];

        return [
            'soc.denomination' => 'Kankan Mines', 'soc.sigle' => 'KM', 'soc.capital_chiffres' => '200000000',
            'soc.capital_libere_chiffres' => '50000000', 'soc.nombre_actions' => '20000', 'soc.valeur_nominale_chiffres' => '10000',
            'soc.siege_chez_office' => true, 'soc.siege_quartier' => 'Nongo', 'soc.siege_commune' => 'Ratoma', 'soc.siege_ville' => 'Conakry',
            'soc.objet_social' => "L'exploitation minière\nLe transport", 'soc.duree' => '99', 'soc.premier_exercice_annee' => '2027',
            'soc.date_debut_activite' => '01/04/2027', 'soc.banque_depot' => 'Ecobank Guinée SA', 'soc.date_ag_constitutive' => '02/03/2027',
            'actionnaires' => [
                $morale('SOCIETE ALPHA', 'SA1', 'société à Responsabilité Limitée', '10000', '25000000'),
                $morale('SOCIETE BETA', null, 'société Anonyme', '6000', '15000000'),
                ['nom' => 'Kadiatou SOW', 'type_personne' => 'Personne physique', 'actions_chiffres' => '4000', 'libere_chiffres' => '10000000', 'cni' => 'PX-SOW']
                    + $this->personne('Mme', 'Kipé'),
            ],
            'administrateurs' => [
                $this->membre("Président du Conseil d'Administration", 'Mme', 'Aïssatou', 'BARRY', 'Kipé'),
                $this->membre('Administrateur', 'M.', 'Ibrahima', 'CONDÉ', 'Dixinn'),
                $this->membre('Administrateur', 'M.', 'Mamadou', 'DIALLO', 'Dixinn'),
            ],
            'dirigeants' => [$this->membre('Directeur Général', 'M.', 'Ibrahima', 'CONDÉ', 'Dixinn')],
            'requerant.civilite' => 'M.', 'requerant.prenom_nom' => 'Ibrahima CONDÉ', 'requerant.demeurant_ville' => 'Conakry',
            'requerant.pays' => 'Guinée', 'requerant.quartier' => 'Dixinn', 'requerant.commune' => 'Ratoma', 'requerant.ne_a' => 'Labé (Guinée)',
            'requerant.date_naissance' => '15/02/1980', 'requerant.nationalite' => 'Guinéenne', 'requerant.piece_type' => 'Passeport',
            'requerant.piece_numero' => 'PX-CONDÉ', 'requerant.piece_delivree_le' => '06/02/2025', 'requerant.piece_delivree_a' => 'Conakry',
            'requerant.piece_expire_le' => '06/02/2030',
            'cac_titulaire.prenom_nom' => 'Cabinet AUDIT', 'cac_titulaire.adresse' => 'Kaloum, Conakry',
            'cac_suppleant.prenom_nom' => 'Cabinet REVISION', 'cac_suppleant.adresse' => 'Matam, Conakry',
        ];
    }

    /** @return array<string, string> document → texte produit, espaces insécables ramenées à l'espace */
    private function generer(array $donnees): array
    {
        Storage::fake('local');

        foreach (self::DOCUMENTS as $doc) {
            Storage::disk('local')->put("modeles/societe/{$doc}-sa.docx", file_get_contents(base_path(self::SOURCE . "/{$doc}-sa.docx")));
        }

        $user = User::factory()->create();
        $type = TypeActe::firstOrCreate(['code' => 'SOC-SA'], ['label' => 'SOC-SA', 'categorie' => 'societe']);
        $reference = 'TST-SA-' . fake()->unique()->numerify('####');
        $dossier = Dossier::create([
            'reference' => $reference, 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => $user->id, 'notaire_id' => $user->id, 'objet' => 'Constitution de test',
        ]);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $donnees]);

        $textes = [];
        try {
            foreach (self::DOCUMENTS as $doc) {
                $chemin = app(ActesGeneratorService::class)->genererDocument($dossier->fresh('questionnaire'), "societe/{$doc}-sa.docx", "{$doc}-sa");
                $zip = new ZipArchive();
                $this->assertTrue($zip->open(storage_path('app/public/' . $chemin)) === true);
                $xml = $zip->getFromName('word/document.xml');
                $this->xml[$doc] = $xml;
                $zip->close();

                $texte = str_replace("\u{00A0}", ' ', html_entity_decode(preg_replace('/<[^>]+>/', '', $xml), ENT_QUOTES | ENT_XML1, 'UTF-8'));
                $this->assertStringNotContainsString('${', $texte, "{$doc}-sa : balise restée dans l'acte");
                $textes[$doc] = $texte;
            }
        } finally {
            File::deleteDirectory(storage_path("app/public/documents/{$reference}"));
        }

        return $textes;
    }
}
