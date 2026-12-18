<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
use App\Models\Partie;
use App\Models\Questionnaire;
use App\Models\Societe;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Services\CoherenceDonneesService;
use App\Support\VariantesRedaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Le questionnaire SA et ce que le moteur en tire (plan `docs/kit-modeles/10`, sessions 1 et 2,
 * 2026-12-11).
 *
 * Les valeurs viennent du dossier réel PETROSIM (`docs/ACTES/SA/`), **anonymisé** : trois
 * actionnaires personnes morales, 20 000 actions de 1 000 000 GNF, 10 840 000 000 GNF libérés
 * (54,20 %), versés à 43,66 %, 100 % et 60 %.
 */
class QuestionnaireSaTest extends TestCase
{
    use RefreshDatabase;

    private function questionnairesJs(): string
    {
        return file_get_contents(resource_path('js/data/questionnaires.js'));
    }

    // ── Les miroirs PHP / JS ────────────────────────────────────────────────

    public function test_les_fonctions_du_conseil_php_et_js_sont_identiques(): void
    {
        $this->assertSame(
            1,
            preg_match('/export const FONCTIONS_ADMINISTRATEUR = \[(.*?)\];/', $this->questionnairesJs(), $m),
            'FONCTIONS_ADMINISTRATEUR est introuvable dans questionnaires.js.',
        );
        preg_match_all('/"([^"]+)"|\'([^\']+)\'/', $m[1], $js, PREG_SET_ORDER);

        $this->assertSame(Partie::FONCTIONS_ADMINISTRATEUR, array_map(fn ($x) => $x[2] ?? '' ?: $x[1], $js));
        $this->assertContains(Partie::FONCTION_PCA, Partie::FONCTIONS_ADMINISTRATEUR);
    }

    public function test_les_planchers_php_et_js_sont_identiques(): void
    {
        $this->assertSame(
            1,
            preg_match("/export const PLANCHERS = \[(.*?)\n\];/s", $this->questionnairesJs(), $captures),
            'PLANCHERS est introuvable dans questionnaires.js.',
        );
        preg_match_all("/champ: '([^']+)',\s*base: '([^']+)',\s*fraction: ([\d.]+),/", $captures[1], $js, PREG_SET_ORDER);

        $this->assertSame(
            array_map(fn ($p) => "{$p['champ']}≥{$p['fraction']}×{$p['base']}", CoherenceDonneesService::PLANCHERS),
            array_map(fn ($m) => "{$m[1]}≥" . (float) $m[3] . "×{$m[2]}", $js),
            'Déclarez le plancher aux deux endroits : CoherenceDonneesService::PLANCHERS et questionnaires.js.',
        );
    }

    // ── Les pièces : le questionnaire SA de l'étude ─────────────────────────

    public function test_un_actionnaire_produit_les_pieces_d_un_associe_physique_ou_moral(): void
    {
        $this->assertSame('associe_physique', Partie::jeuParRole()['actionnaire']);
        $this->assertSame('associe_morale', Partie::jeuMoraleParRole()['actionnaire']);
        $this->assertNotContains('actionnaire', Partie::rolesSansPieces());
    }

    public function test_administrateurs_et_direction_generale_produisent_les_pieces_d_un_dirigeant(): void
    {
        // « POUR LES DIRIGEANTS » : pièce d'identité, certificat de résidence, deux photos.
        $this->assertSame('gerant', Partie::jeuParRole()['dirigeant']);
        $this->assertSame('gerant', Partie::jeuParRole()['directeur_general']);
        // Le requérant comparaît pour la société : on vérifie qui il est.
        $this->assertSame('mandataire', Partie::jeuParRole()['requerant']);
        // L'administrateur de GIE n'est pas touché : son questionnaire n'a pas été fourni.
        $this->assertContains('administrateur', Partie::rolesSansPieces());
    }

    // ── Les contrôles ──────────────────────────────────────────────────────

    public function test_le_capital_se_libere_du_quart_au_moins_et_pas_au_dela(): void
    {
        $service = app(CoherenceDonneesService::class);

        $this->assertSame([], $service->erreurs(['soc.capital_chiffres' => '140000000', 'soc.capital_libere_chiffres' => '35000000']));
        $this->assertSame(
            ['donnees.soc.capital_libere_chiffres' => 'Le capital doit être libéré du quart au moins à la constitution.'],
            $service->erreurs(['soc.capital_chiffres' => '140000000', 'soc.capital_libere_chiffres' => '34999999']),
        );
        $this->assertSame(
            ['donnees.soc.capital_libere_chiffres' => 'Le capital libéré ne peut pas dépasser le capital social.'],
            $service->erreurs(['soc.capital_chiffres' => '140000000', 'soc.capital_libere_chiffres' => '140000001']),
        );
    }

    public function test_les_montants_verses_totalisent_le_capital_libere(): void
    {
        $donnees = $this->petrosim();
        $this->assertSame([], app(CoherenceDonneesService::class)->erreurs($donnees));

        $donnees['actionnaires'][2]['libere_chiffres'] = '1000000000';
        $this->assertSame(
            ['donnees.actionnaires' => 'Les montants versés par les actionnaires doivent totaliser le capital libéré (10 100 000 000 au lieu de 10 840 000 000).'],
            app(CoherenceDonneesService::class)->erreurs($donnees),
        );
    }

    public function test_le_conseil_n_a_qu_un_president(): void
    {
        $erreurs = app(CoherenceDonneesService::class)->erreurs(['administrateurs' => [
            ['fonction' => Partie::FONCTION_PCA], ['fonction' => Partie::FONCTION_PCA], ['fonction' => 'Administrateur'],
        ]]);

        $this->assertSame(["Le conseil n'a qu'un Président (2 lignes « Président du Conseil d'Administration »)."], array_values($erreurs));
    }

    // ── Le registre et le nom du dossier ────────────────────────────────────

    public function test_la_fiche_societe_retient_le_pca_pas_le_directeur_general(): void
    {
        $dossier = $this->dossier(['administrateurs' => [
            ['fonction' => 'Administrateur', 'prenom_nom' => 'Administrateur UN'],
            ['fonction' => Partie::FONCTION_PCA, 'prenom_nom' => 'Présidente DU CONSEIL'],
        ], 'dirigeants' => [
            // Même index que la PCA dans l'autre bloc : la fonction se lit dans le bloc de la partie.
            ['fonction' => 'Directeur Général', 'prenom_nom' => 'Directeur GENERAL'],
            ['fonction' => 'Directeur Général Adjoint', 'prenom_nom' => 'Adjoint DG'],
        ]]);
        Partie::create(['dossier_id' => $dossier->id, 'nom' => 'Directeur GENERAL', 'role' => 'directeur_general', 'donnees_bloc' => 'dirigeants', 'donnees_index' => 0]);
        Partie::create(['dossier_id' => $dossier->id, 'nom' => 'Administrateur UN', 'role' => 'dirigeant', 'donnees_bloc' => 'administrateurs', 'donnees_index' => 0]);
        Partie::create(['dossier_id' => $dossier->id, 'nom' => 'Présidente DU CONSEIL', 'role' => 'dirigeant', 'donnees_bloc' => 'administrateurs', 'donnees_index' => 1]);

        $societe = Societe::create(['denomination' => 'SA TEST', 'forme' => 'SA', 'dossier_id' => $dossier->id]);

        $this->assertSame('Présidente DU CONSEIL', $societe->gerantActuel());
    }

    public function test_un_dossier_sa_se_nomme_par_son_actionnaire(): void
    {
        $dossier = $this->dossier([]);
        Partie::create(['dossier_id' => $dossier->id, 'nom' => 'Administrateur UN', 'role' => 'dirigeant']);
        Partie::create(['dossier_id' => $dossier->id, 'nom' => 'SOCIETE ACTIONNAIRE', 'role' => 'actionnaire']);

        $this->assertSame('SOCIETE ACTIONNAIRE', $dossier->fresh()->clientPrincipalLabel());
    }

    // ── Le moteur (session 2) ──────────────────────────────────────────────

    public function test_la_liberation_s_ecrit_comme_dans_la_dns(): void
    {
        $racine = VariantesRedaction::racine($this->petrosim());

        $this->assertSame('54,20', $racine['soc.capital_libere_pourcentage']);
        $this->assertSame('cinquante-quatre virgule vingt', $racine['soc.capital_libere_pourcentage_lettres']);
        $this->assertSame('9160000000', $racine['soc.capital_a_liberer_chiffres']);
        $this->assertSame('partiellement de leur valeur nominale', $racine['soc.liberation_texte']);
        // « actions d’UN MILLION » : l'élision devant « un », et elle seule.
        $this->assertSame('d’UN MILLION', $racine['soc.de_valeur_nominale_lettres']);
        $this->assertSame('de DIX MILLE', VariantesRedaction::racine(['soc.valeur_nominale_chiffres' => '10000'])['soc.de_valeur_nominale_lettres']);
        $this->assertSame('03', $racine['soc.nombre_souscripteurs']);
        $this->assertSame('trois', $racine['soc.nombre_souscripteurs_lettres']);
        $this->assertSame('trois (03) personnes morales', $racine['soc.souscripteurs']);
    }

    public function test_un_capital_entierement_libere_n_a_pas_de_surplus(): void
    {
        $racine = VariantesRedaction::racine(['soc.capital_chiffres' => '140000000', 'soc.capital_libere_chiffres' => '140000000']);

        $this->assertSame('100,00', $racine['soc.capital_libere_pourcentage']);
        $this->assertSame('cent', $racine['soc.capital_libere_pourcentage_lettres']);
        $this->assertArrayNotHasKey('soc.capital_a_liberer_chiffres', $racine);
    }

    public function test_chaque_bulletin_dit_ce_que_l_actionnaire_a_verse(): void
    {
        $donnees = $this->petrosim();
        $lignes = VariantesRedaction::bloc($donnees['actionnaires'], $donnees);

        $this->assertSame(['43,66', '100,00', '60,00'], array_column($lignes, 'libere_pourcentage'));
        $this->assertSame(
            ['quarante-trois virgule soixante-six', 'cent', 'soixante'],
            array_column($lignes, 'libere_pourcentage_lettres'),
        );
        // Liste des souscripteurs : « 71% », « 14,5% ».
        $this->assertSame(['71', '14,5', '14,5'], array_column($lignes, 'pourcentage_capital'));
    }

    public function test_actionnaires_rangés_par_nature_avec_une_numerotation_continue(): void
    {
        $donnees = $this->petrosim();
        $donnees['actionnaires'][] = ['nom' => 'Personne PHYSIQUE', 'type_personne' => 'Personne physique', 'civilite' => 'Mme', 'actions_chiffres' => '0'];
        array_unshift($donnees['actionnaires'], ['nom' => 'Autre PHYSIQUE', 'civilite' => 'M.']);

        $sa = $this->commeLeGenerateur($donnees);

        $this->assertSame(['SOCIETE UN', 'SOCIETE DEUX', 'SOCIETE TROIS'], array_column($sa['actionnaires_morales'], 'nom'));
        $this->assertSame(['1', '2', '3'], array_column($sa['actionnaires_morales'], 'numero'));
        $this->assertSame(['Autre PHYSIQUE', 'Personne PHYSIQUE'], array_column($sa['actionnaires_physiques'], 'nom'));
        $this->assertSame(['4', '5'], array_column($sa['actionnaires_physiques'], 'numero'));
        // Les variantes valent dans le sous-bloc : la civilité longue, le versement.
        $this->assertSame('Madame', $sa['actionnaires_physiques'][1]['civilite_longue']);
        $this->assertSame('43,66', $sa['actionnaires_morales'][0]['libere_pourcentage']);
    }

    public function test_la_pca_s_accorde_et_les_organes_suivent_le_rccm(): void
    {
        $sa = $this->commeLeGenerateur($this->petrosim());

        // À plat (`pca.*`, `dg.*`) : l'insertion les nomme dans une même phrase.
        $this->assertSame("Présidente du Conseil d'Administration", $sa['pca.fonction_accordee']);
        $this->assertSame('Madame', $sa['pca.civilite_longue']);
        $this->assertSame('Directeur GENERAL', $sa['dg.prenom_nom']);
        $this->assertSame('Directeur Général', $sa['dg.fonction_accordee']);
        // RCCM Mo Bis.
        $this->assertSame('PRÉSIDENTE DU CONSEIL D’ADMINISTRATION', $sa['administrateurs'][0]['fonction_capitales']);
        $this->assertSame('(PCA)', $sa['administrateurs'][0]['fonction_sigle_parentheses']);
        $this->assertSame('', $sa['administrateurs'][1]['fonction_sigle_parentheses']);
        $this->assertSame(['PCA', 'DG', 'DGA'], array_column($sa['organes'], 'fonction_sigle'));
        $this->assertSame(['1', '2', '3'], array_column($sa['organes'], 'numero'));
        $this->assertSame(['Directeur GENERAL'], array_column($sa['directeurs_generaux'], 'prenom_nom'));
        // Un administrateur n'a ni sigle ni accord propre.
        $this->assertArrayNotHasKey('fonction_sigle', $sa['administrateurs'][1]);
        // Pas de durée de mandat « des associés » dans une SA.
        $this->assertArrayNotHasKey('mandat_texte', $sa['directeurs_generaux'][0]);
    }

    public function test_le_siege_chez_l_office_s_ecrit_comme_dans_les_statuts(): void
    {
        $office = VariantesRedaction::racine(['soc.siege_chez_office' => true, 'soc.siege_quartier' => 'Nongo']);
        $this->assertSame(
            'PROVISOIREMENT A L’ETUDE NOTARIALE MAITRE AYELAMA BAH, 3ème ETAGE, IMMEUBLE VISTA BANK, NONGO, COMMUNE DE RATOMA, CONAKRY, REPUBLIQUE DE GUINEE, BP :2668',
            $office['soc.siege_texte'],
        );
        $this->assertStringStartsWith('FIXE PROVISOIREMENT A L’ETUDE', $office['soc.siege_en_tete']);
        $this->assertStringStartsWith('PROVISOIREMENT A L’ETUDE', $office['soc.siege_fixe']);
        // « ème » en exposant, comme l'adresse de l'office — dans les trois formes.
        foreach (VariantesRedaction::siegeVariantes(['soc.siege_chez_office' => '1']) as $morceaux) {
            $this->assertSame([false, true, false], array_column($morceaux, 1));
        }

        $saisi = VariantesRedaction::racine(['soc.siege_quartier' => 'Kipé', 'soc.siege_commune' => 'Ratoma', 'soc.siege_ville' => 'Conakry']);
        $this->assertSame('KIPÉ, COMMUNE DE RATOMA, CONAKRY, REPUBLIQUE DE GUINEE', $saisi['soc.siege_texte']);
        // Formes attestées par les actes SAS / SARL : « SIEGE SOCIAL : NONGO, COMMUNE DE … », « fixé à … ».
        $this->assertSame('KIPÉ, COMMUNE DE RATOMA', $saisi['soc.siege_en_tete']);
        $this->assertSame('à KIPÉ, COMMUNE DE RATOMA, CONAKRY, REPUBLIQUE DE GUINEE', $saisi['soc.siege_fixe']);
        // Une adresse incomplète ne s'écrit pas à moitié.
        $this->assertArrayNotHasKey('soc.siege_texte', VariantesRedaction::racine(['soc.siege_quartier' => 'Kipé']));
    }

    // ── Outils ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function petrosim(): array
    {
        return [
            'soc.capital_chiffres'          => '20000000000',
            'soc.capital_libere_chiffres'   => '10840000000',
            'soc.nombre_actions'            => '20000',
            'soc.valeur_nominale_chiffres'  => '1000000',
            'actionnaires' => [
                ['nom' => 'SOCIETE UN', 'civilite' => 'Société', 'type_personne' => 'Personne morale', 'actions_chiffres' => '14200', 'libere_chiffres' => '6200000000'],
                ['nom' => 'SOCIETE DEUX', 'civilite' => 'Société', 'type_personne' => 'Personne morale', 'actions_chiffres' => '2900', 'libere_chiffres' => '2900000000'],
                ['nom' => 'SOCIETE TROIS', 'civilite' => 'Société', 'type_personne' => 'Personne morale', 'actions_chiffres' => '2900', 'libere_chiffres' => '1740000000'],
            ],
            'administrateurs' => [
                ['fonction' => Partie::FONCTION_PCA, 'civilite' => 'Mme', 'prenom_nom' => 'Présidente DU CONSEIL'],
                ['fonction' => 'Administrateur', 'civilite' => 'M.', 'prenom_nom' => 'Directeur GENERAL'],
                ['fonction' => 'Administrateur', 'civilite' => 'M.', 'prenom_nom' => 'Administrateur TROIS'],
            ],
            'dirigeants' => [
                ['fonction' => 'Directeur Général Adjoint', 'civilite' => 'M.', 'prenom_nom' => 'Adjoint DG'],
                ['fonction' => 'Directeur Général', 'civilite' => 'M.', 'prenom_nom' => 'Directeur GENERAL'],
            ],
        ];
    }

    /** Les données telles que le générateur les donne à un gabarit d'acte SA. */
    private function commeLeGenerateur(array $donnees): array
    {
        $deriver = new \ReflectionMethod(ActesGeneratorService::class, 'deriverPersonnesParDefaut');
        $args = [&$donnees, 'SOC-SA'];
        $deriver->invokeArgs(app(ActesGeneratorService::class), $args);

        $donnees = array_merge($donnees, VariantesRedaction::racine($donnees));
        foreach ($donnees as $cle => $valeur) {
            if (is_array($valeur) && array_is_list($valeur) && $valeur !== [] && is_array($valeur[0])) {
                $donnees[$cle] = VariantesRedaction::bloc($valeur, $donnees);
            }
        }

        return $donnees;
    }

    private function dossier(array $donnees): Dossier
    {
        $type = TypeActe::firstOrCreate(['code' => 'SOC-SA'], ['label' => 'Constitution SA', 'categorie' => 'societe', 'prefixe_reference' => 'SOC']);

        $dossier = Dossier::create([
            'reference'    => 'SOC-2026-' . fake()->unique()->numerify('####'),
            'type_acte_id' => $type->id,
            'etape'        => EtapeDossier::Edition,
            'redacteur_id' => User::factory()->create()->id,
            'objet'        => 'Constitution de test',
        ]);
        Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $donnees]);

        return $dossier;
    }
}
