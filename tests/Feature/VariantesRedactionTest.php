<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
use App\Models\Questionnaire;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Support\VariantesRedaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;
use ZipArchive;

/**
 * Les variantes que les actes **finaux** de l'étude écrivent sans que personne les saisisse
 * (`docs/ACTES/`, reçus le 2026-11-20 — `docs/kit-modeles/06`).
 */
class VariantesRedactionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * La forme des **noms** dans les actes de l'étude : « Monsieur Ousman JALLOH », « Monsieur
     * Thierno Diafar DIALLO » — nom de famille en capitales, prénoms en casse de saisie (dix
     * occurrences relevées le 2026-11-30 sur les deux dossiers de `docs/ACTES/`, aucun
     * contre-exemple).
     */
    public function test_le_nom_de_famille_sort_en_capitales_quand_il_est_connu(): void
    {
        $this->assertSame('Michel OLIANO', VariantesRedaction::nomNotarial('Michel', 'Oliano'));
        $this->assertSame('Thierno Diafar DIALLO', VariantesRedaction::nomNotarial('Thierno Diafar', 'DIALLO'));
    }

    /**
     * Ce qui interdit de **deviner** : sans les deux champs, on ne découpe pas `prenom_nom`
     * (l'ordre des noms varie en Guinée). La valeur saisie sort inchangée.
     */
    public function test_le_nom_nest_jamais_decoupe_faute_des_deux_champs(): void
    {
        $this->assertNull(VariantesRedaction::nomNotarial('Michel Oliano', null));
        $this->assertNull(VariantesRedaction::nomNotarial(null, 'OLIANO'));
        $this->assertNull(VariantesRedaction::nomNotarial('  ', 'OLIANO'));
        // Personne morale : ni prénoms ni nom de famille, seulement une dénomination.
        $this->assertNull(VariantesRedaction::nomNotarial(null, null));
    }

    public function test_la_civilite_donne_la_forme_longue_et_les_accords(): void
    {
        $v = VariantesRedaction::racine(['pp.civilite' => 'Mme', 'ger.civilite' => 'M.']);

        $this->assertSame('Madame', $v['pp.civilite_longue']);
        $this->assertSame('Née', $v['pp.ne']);
        $this->assertSame('e', $v['pp.accord']);
        $this->assertSame('Monsieur', $v['ger.civilite_longue']);
        $this->assertSame('Né', $v['ger.ne']);
        $this->assertSame('', $v['ger.accord']);
    }

    public function test_une_civilite_inconnue_ne_donne_aucun_accord(): void
    {
        // 11 questionnaires de société sur 28 sans civilité (2026-11-20) : le masculin par
        // défaut serait une supposition. La balise reste vide et l'historique le signale.
        $v = VariantesRedaction::racine(['pp.civilite' => '', 'associe.civilite' => 'Société']);

        $this->assertArrayNotHasKey('pp.ne', $v);
        $this->assertArrayNotHasKey('associe.ne', $v);
    }

    public function test_une_valeur_saisie_l_emporte_sur_la_variante(): void
    {
        $v = VariantesRedaction::racine(['pp.civilite' => 'M.', 'pp.civilite_longue' => 'Son Excellence']);

        $this->assertArrayNotHasKey('pp.civilite_longue', $v);
    }

    public function test_la_date_redigee_suit_l_ecriture_des_actes(): void
    {
        $this->assertSame('quinze Février mille neuf cent quatre-vingt', VariantesRedaction::dateRedigee('15/02/1980'));
        $this->assertSame('premier Mars deux mille', VariantesRedaction::dateRedigee('01/03/2000'));
        $this->assertNull(VariantesRedaction::dateRedigee('1980-02-15'));
    }

    public function test_l_objet_social_devient_une_liste(): void
    {
        $v = VariantesRedaction::racine(['soc.objet_social' => "- l'import et l'export ;\nL'industrie.\n\n• Le commerce général"]);

        $this->assertSame(
            [['libelle' => "L'import et l'export"], ['libelle' => "L'industrie"], ['libelle' => 'Le commerce général']],
            $v['soc.activites'],
        );
        $this->assertSame("L'import et l'export, l'industrie, le commerce général", $v['soc.objet_social_ligne']);
    }

    public function test_les_souscripteurs_sont_decomptes_par_nature(): void
    {
        $this->assertSame('une (01) personne physique', VariantesRedaction::racine(['pp.prenom_nom' => 'Ousman JALLOH'])['soc.souscripteurs']);

        $sarl = ['associes' => [
            ['civilite' => 'M.', 'type_personne' => 'Personne physique'],
            ['civilite' => 'M.', 'type_personne' => 'Personne physique'],
            ['civilite' => 'Société', 'type_personne' => 'Personne morale'],
        ]];
        $this->assertSame('deux (02) personnes physiques et une (01) personne morale', VariantesRedaction::racine($sarl)['soc.souscripteurs']);

        // Une nature inconnue : on ne compte rien plutôt que de compter faux.
        $this->assertArrayNotHasKey('soc.souscripteurs', VariantesRedaction::racine(['associes' => [['nom' => 'X']]]));
    }

    public function test_les_parts_sont_numerotees_dans_l_ordre_et_l_apport_calcule(): void
    {
        $items = VariantesRedaction::bloc([
            ['civilite' => 'M.', 'parts_chiffres' => '50'],
            ['civilite' => 'Mme', 'parts_chiffres' => '50'],
        ], ['soc.valeur_nominale_chiffres' => '1000000']);

        $this->assertSame(['1', '50', '50000000'], [$items[0]['parts_debut'], $items[0]['parts_fin'], $items[0]['apport_chiffres']]);
        $this->assertSame(['51', '100', 'Née'], [$items[1]['parts_debut'], $items[1]['parts_fin'], $items[1]['ne']]);

        // Un nombre de parts manquant décalerait tous les suivants : aucune numérotation.
        $incomplet = VariantesRedaction::bloc([['parts_chiffres' => '50'], ['parts_chiffres' => '']], []);
        $this->assertArrayNotHasKey('parts_debut', $incomplet[0]);
    }

    public function test_un_acte_genere_porte_les_variantes_y_compris_dans_un_bloc(): void
    {
        Storage::fake('local');

        $word = new PhpWord();
        $section = $word->addSection();
        $section->addText('CIV=${pp.civilite_longue}|NE=${pp.ne}|ACC=soussigné${pp.accord}|DN=${pp.date_naissance_texte}|PARTS=${soc.nombre_parts_lettres}|EX=${soc.premier_exercice_annee_lettres}|SOUS=${soc.souscripteurs}');
        $section->addText('${soc.activites}');
        $section->addText('ACT=${soc.activites.libelle};');
        $section->addText('${/soc.activites}');
        $section->addText('${associes}');
        $section->addText('ASS=${associes.civilite_longue} ${associes.nom} ${associes.ne} le ${associes.date_naissance_texte} / ${associes.date_naissance_lettres} parts ${associes.parts_debut}-${associes.parts_fin} apport ${associes.apport_lettres}|');
        $section->addText('${/associes}');
        // La même liste une seconde fois (apports, puis répartition) : `cloneBlock()` ne traite
        // qu'une occurrence, le moteur doit les traiter toutes.
        $section->addText('${associes}');
        $section->addText('BIS=${associes.numero}°) ${associes.nom} ${associes.date_naissance_court}|');
        $section->addText('${/associes}');
        $section->addText('DATE=${date_acte_court}|');
        // Formulaire RCCM : un dirigeant par ligne de tableau, sans marqueur de bloc.
        $table = $section->addTable();
        $table->addRow();
        $table->addCell(2000)->addText('NOM');
        $table->addRow();
        $table->addCell(2000)->addText('LIG=${gerants.numero}:${gerants.prenom_nom}');
        $table->addCell(2000)->addText('${gerants.ne} le ${gerants.date_naissance_jma}|');
        $gabarit = Storage::disk('local')->path('modeles/test-variantes.docx');
        File::ensureDirectoryExists(dirname($gabarit));
        $word->save($gabarit);

        $user = User::factory()->create();
        $type = TypeActe::create(['code' => 'TST-VAR', 'label' => 'Type de test', 'categorie' => 'societe']);
        $dossier = Dossier::create([
            'reference' => 'TST-VAR-0001', 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => $user->id, 'notaire_id' => $user->id, 'objet' => 'Test des variantes',
        ]);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => [
            'pp.civilite' => 'Mme', 'pp.prenom_nom' => 'Aïssatou BAH', 'pp.date_naissance' => '15/02/1980',
            'soc.nombre_parts' => '100', 'soc.premier_exercice_annee' => '2027', 'soc.valeur_nominale_chiffres' => '1000000',
            'soc.objet_social' => "L'import et l'export\nL'industrie",
            'associes' => [
                ['civilite' => 'M.', 'nom' => 'Thierno DIALLO', 'type_personne' => 'Personne physique', 'parts_chiffres' => '50', 'date_naissance' => '06/03/1993'],
                ['civilite' => 'Mme', 'nom' => 'Mariama DIALLO', 'type_personne' => 'Personne physique', 'parts_chiffres' => '50', 'date_naissance' => '01/06/1990'],
            ],
            'gerants' => [
                ['civilite' => 'M.', 'prenom_nom' => 'Thierno DIALLO', 'date_naissance' => '06/03/1993'],
                ['civilite' => 'Mme', 'prenom_nom' => 'Mariama DIALLO', 'date_naissance' => '01/06/1990'],
            ],
        ]]);

        try {
            $chemin = app(ActesGeneratorService::class)->genererDocument($dossier->fresh('questionnaire'), 'test-variantes.docx', 'test-variantes');
            $texte = $this->texteDocx(storage_path('app/public/' . $chemin));

            $this->assertStringContainsString('CIV=Madame|NE=Née|ACC=soussignée|DN=quinze Février mille neuf cent quatre-vingt|PARTS=CENT|EX=DEUX MILLE VINGT-SEPT|SOUS=deux (02) personnes physiques', $texte);
            $this->assertStringContainsString("ACT=L'import et l'export;ACT=L'industrie;", str_replace('&apos;', "'", $texte));
            $this->assertStringContainsString('ASS=Monsieur Thierno DIALLO Né le six Mars mille neuf cent quatre-vingt-treize / SIX MARS MILLE NEUF CENT QUATRE-VINGT-TREIZE parts 1-50 apport CINQUANTE MILLIONS|', $texte);
            $this->assertStringContainsString('ASS=Madame Mariama DIALLO Née le premier Juin mille neuf cent quatre-vingt-dix', $texte);
            $this->assertStringContainsString('parts 51-100', $texte);
            $this->assertStringContainsString('BIS=1°) Thierno DIALLO 06 Mars 1993|BIS=2°) Mariama DIALLO 01 Juin 1990|', $texte);
            $this->assertMatchesRegularExpression('/DATE=\d{2} [A-ZÉû][a-zéû]+ \d{4}\|/u', $texte);
            $this->assertStringContainsString('LIG=1:Thierno DIALLONé le 06/03/1993|', $texte);
            $this->assertStringContainsString('LIG=2:Mariama DIALLONée le 01/06/1990|', $texte);
            $this->assertStringNotContainsString('${', $texte);
        } finally {
            File::deleteDirectory(storage_path('app/public/documents/TST-VAR-0001'));
        }
    }

    /**
     * Un acte SA généré de bout en bout (plan `docs/kit-modeles/10`, session 2, 2026-12-11) :
     * actionnaires personnes morales **et** physique mêlés, libération partielle, une PCA, un DG
     * qui ne siège pas au conseil, le siège chez l'office. Valeurs de PETROSIM, anonymisées.
     */
    public function test_un_acte_sa_porte_comparution_liberation_organes_et_siege(): void
    {
        Storage::fake('local');

        $word = new PhpWord();
        $section = $word->addSection();
        $section->addText('SIEGE=${soc.siege_texte}|LIB=${soc.capital_libere_pourcentage_lettres} pourcent (${soc.capital_libere_pourcentage}%)|SURPLUS=${soc.capital_a_liberer_lettres} (${soc.capital_a_liberer_formate})|BULL=${soc.nombre_souscripteurs_lettres} (${soc.nombre_souscripteurs})|SOUS=${soc.souscripteurs}');
        $section->addText('${actionnaires_morales}');
        $section->addText('PM=${actionnaires_morales.numero}°) ${actionnaires_morales.nom}, en abrégé « ${actionnaires_morales.sigle} », au capital de ${actionnaires_morales.capital_formate}, immatriculée sous le numéro ${actionnaires_morales.rccm} du ${actionnaires_morales.rccm_date_texte} / Représentée par ${actionnaires_morales.representant_legal}, ${actionnaires_morales.representant_qualite} / verse ${actionnaires_morales.libere_formate} soit ${actionnaires_morales.libere_pourcentage}% / ${actionnaires_morales.pourcentage_capital}%|');
        $section->addText('${/actionnaires_morales}');
        $section->addText('${actionnaires_physiques}');
        $section->addText('PP=${actionnaires_physiques.numero}°) ${actionnaires_physiques.civilite_longue} ${actionnaires_physiques.nom}|');
        $section->addText('${/actionnaires_physiques}');
        $section->addText('PCA=${pca.civilite_longue} ${pca.prenom_nom}, ${pca.fonction_accordee}|');
        $section->addText('REQ=${requerant.civilite_longue} ${requerant.prenom_nom}, ${requerant.qualite}|');
        $table = $section->addTable();
        $table->addRow();
        $table->addCell(2000)->addText('NOM');
        $table->addRow();
        $table->addCell(2000)->addText('ORG=${organes.prenom_nom}');
        $table->addCell(2000)->addText('${organes.fonction_sigle}|');
        $gabarit = Storage::disk('local')->path('modeles/test-variantes-sa.docx');
        File::ensureDirectoryExists(dirname($gabarit));
        $word->save($gabarit);

        $user = User::factory()->create();
        $type = TypeActe::firstOrCreate(['code' => 'SOC-SA'], ['label' => 'Constitution SA', 'categorie' => 'societe', 'prefixe_reference' => 'SOC']);
        $dossier = Dossier::create([
            'reference' => 'TST-SA-0001', 'type_acte_id' => $type->id, 'etape' => EtapeDossier::Edition,
            'redacteur_id' => $user->id, 'notaire_id' => $user->id, 'objet' => 'Test SA',
        ]);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => [
            'soc.denomination' => 'SA TEST', 'soc.siege_chez_office' => true,
            'soc.siege_quartier' => 'Nongo', 'soc.siege_commune' => 'Ratoma', 'soc.siege_ville' => 'Conakry',
            'soc.capital_chiffres' => '20000000000', 'soc.capital_libere_chiffres' => '10840000000',
            'soc.nombre_actions' => '20000', 'soc.valeur_nominale_chiffres' => '1000000',
            'actionnaires' => [
                ['civilite' => 'Société', 'nom' => 'SOCIETE UN', 'type_personne' => 'Personne morale', 'sigle' => 'SU',
                 'capital_chiffres' => '5000000000', 'rccm' => 'GN.TCC.2015.B.00001', 'rccm_date' => '15/03/2015',
                 'representant_legal' => 'Monsieur Représentant UN', 'representant_qualite' => 'Administrateur Général Adjoint',
                 'actions_chiffres' => '14200', 'libere_chiffres' => '6200000000'],
                ['civilite' => 'Mme', 'nom' => 'Actionnaire PHYSIQUE', 'type_personne' => 'Personne physique', 'actions_chiffres' => '2900', 'libere_chiffres' => '2900000000'],
                ['civilite' => 'Société', 'nom' => 'SOCIETE TROIS', 'type_personne' => 'Personne morale', 'actions_chiffres' => '2900', 'libere_chiffres' => '1740000000'],
            ],
            'administrateurs' => [
                ['fonction' => 'Administrateur', 'civilite' => 'M.', 'prenom_nom' => 'Administrateur UN'],
                ['fonction' => "Président du Conseil d'Administration", 'civilite' => 'Mme', 'prenom_nom' => 'Présidente CONSEIL'],
                ['fonction' => 'Administrateur', 'civilite' => 'M.', 'prenom_nom' => 'Administrateur TROIS'],
            ],
            // Le DG ne siège pas au conseil (art. 20 des statuts) : il n'est que dans ce bloc.
            'dirigeants' => [['fonction' => 'Directeur Général', 'civilite' => 'M.', 'prenom_nom' => 'Directeur HORS CONSEIL']],
            'requerant.civilite' => 'M.', 'requerant.prenom_nom' => 'Directeur HORS CONSEIL', 'requerant.qualite' => 'Directeur Général',
        ]]);

        try {
            $chemin = app(ActesGeneratorService::class)->genererDocument($dossier->fresh('questionnaire'), 'test-variantes-sa.docx', 'test-variantes-sa');
            $zip = new ZipArchive();
            $zip->open(storage_path('app/public/' . $chemin));
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            $texte = str_replace(['&apos;', '&#8217;'], ["'", '’'], preg_replace('/<[^>]+>/', '', $xml));

            $this->assertStringContainsString('SIEGE=PROVISOIREMENT A L’ETUDE NOTARIALE MAITRE AYELAMA BAH, 3ème ETAGE, IMMEUBLE VISTA BANK, NONGO, COMMUNE DE RATOMA, CONAKRY, REPUBLIQUE DE GUINEE, BP :2668|', $texte);
            $this->assertMatchesRegularExpression('#<w:vertAlign w:val="superscript"/>.*?<w:t[^>]*>ème</w:t>#s', $xml, '« ème » de l\'office n\'est pas en exposant.');
            $this->assertStringContainsString('LIB=cinquante-quatre virgule vingt pourcent (54,20%)|SURPLUS=NEUF MILLIARDS CENT SOIXANTE MILLIONS (9.160.000.000)|BULL=trois (03)|SOUS=une (01) personne physique et deux (02) personnes morales', $texte);
            $this->assertStringContainsString('PM=1°) SOCIETE UN, en abrégé « SU », au capital de 5.000.000.000, immatriculée sous le numéro GN.TCC.2015.B.00001 du quinze Mars deux mille quinze / Représentée par Monsieur Représentant UN, Administrateur Général Adjoint / verse 6.200.000.000 soit 43,66% / 71%|', $texte);
            $this->assertStringContainsString('PM=2°) SOCIETE TROIS', $texte);
            $this->assertStringContainsString('soit 60,00% / 14,5%|', $texte);
            $this->assertStringContainsString('PP=3°) Madame Actionnaire PHYSIQUE|', $texte);
            $this->assertStringContainsString("PCA=Madame Présidente CONSEIL, Présidente du Conseil d'Administration|", $texte);
            $this->assertStringContainsString('REQ=Monsieur Directeur HORS CONSEIL, Directeur Général|', $texte);
            $this->assertStringContainsString('ORG=Présidente CONSEILPCA|', $texte);
            $this->assertStringContainsString('ORG=Directeur HORS CONSEILDG|', $texte);
            $this->assertStringNotContainsString('${', $texte);
        } finally {
            File::deleteDirectory(storage_path('app/public/documents/TST-SA-0001'));
        }
    }

    private function texteDocx(string $chemin): string
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($chemin) === true, "Document illisible : {$chemin}");
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return preg_replace('/<[^>]+>/', '', $xml);
    }

    /**
     * Personne saisie **sans fiche** : le pays n'est pas saisissable et les cases NOM / PRÉNOMS du
     * RCCM n'ont pas de champ. Relevé sur tous les modèles en service le 2026-12-24.
     */
    public function test_une_personne_sans_fiche_a_son_pays_et_son_nom_separes(): void
    {
        $racine = VariantesRedaction::racine([
            'ger.civilite' => 'M.', 'ger.prenom_nom' => 'Ibrahima Sory EXEMPLE', 'ger.quartier' => 'Nongo', 'ger.pays' => '',
        ]);
        $this->assertSame('République de Guinée', $racine['ger.pays']);
        $this->assertSame('Ibrahima Sory', $racine['ger.prenoms']);
        $this->assertSame('EXEMPLE', $racine['ger.nom_famille']);

        [$ligne] = VariantesRedaction::bloc([['nom' => 'Aïssatou N’DIAYE', 'civilite' => 'Mme', 'commune' => 'Ratoma']], []);
        $this->assertSame(['République de Guinée', 'Aïssatou', 'N’DIAYE'], [$ligne['pays'], $ligne['prenoms'], $ligne['nom_famille']]);
    }

    /** Ni nom deviné, ni pays supposé, ni fiche écrasée, ni société traitée comme une personne. */
    public function test_ce_qui_n_est_pas_certain_reste_vide(): void
    {
        $racine = VariantesRedaction::racine(['ger.prenom_nom' => 'Ibrahima Exemple', 'ger.demeurant_ville' => 'Paris']);
        $this->assertArrayNotHasKey('ger.nom_famille', $racine);
        $this->assertArrayNotHasKey('ger.pays', $racine);

        $racine = VariantesRedaction::racine(['ger.prenom_nom' => 'Ibrahima EXEMPLE', 'ger.nom_famille' => 'Exemple', 'ger.pays' => 'Mali', 'ger.quartier' => 'X']);
        $this->assertArrayNotHasKey('ger.nom_famille', $racine);
        $this->assertArrayNotHasKey('ger.pays', $racine);

        [$ligne] = VariantesRedaction::bloc([['nom' => 'Société EXEMPLE', 'type_personne' => 'Personne morale', 'commune' => 'Ratoma']], []);
        $this->assertArrayNotHasKey('nom_famille', $ligne);
        $this->assertArrayNotHasKey('pays', $ligne);
    }
}
