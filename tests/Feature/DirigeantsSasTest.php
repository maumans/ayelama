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
use App\Enums\FormeSociete;
use App\Services\CoherenceDonneesService;
use App\Support\GabaritWord;
use App\Support\VariantesRedaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Le bloc des dirigeants d'une SAS / SASU (session 1 du plan `docs/kit-modeles/09`, 2026-12-10).
 *
 * Le président y était une série de champs plats et le Directeur Général un simple nom ; les actes
 * de l'étude nomment chacun avec son état civil complet, une déclaration sur l'honneur et une ligne
 * de RCCM par dirigeant. D'où un bloc unique, où la fonction dit qui est le Président.
 */
class DirigeantsSasTest extends TestCase
{
    use RefreshDatabase;

    private function questionnairesJs(): string
    {
        return file_get_contents(resource_path('js/data/questionnaires.js'));
    }

    // ── Les miroirs PHP / JS ────────────────────────────────────────────────

    public function test_les_fonctions_php_et_js_sont_identiques(): void
    {
        $this->assertSame(
            1,
            preg_match("/export const FONCTIONS_DIRIGEANT = \[(.*?)\];/", $this->questionnairesJs(), $m),
            'FONCTIONS_DIRIGEANT est introuvable dans questionnaires.js.',
        );
        preg_match_all("/'([^']+)'/", $m[1], $js);

        $this->assertSame(Partie::FONCTIONS_DIRIGEANT, $js[1]);
        $this->assertContains(Partie::FONCTION_PRESIDENT, Partie::FONCTIONS_DIRIGEANT);
    }

    public function test_les_effectifs_php_et_js_sont_identiques(): void
    {
        $this->assertSame(
            1,
            preg_match("/export const EFFECTIFS = \[(.*?)\n\];/s", $this->questionnairesJs(), $captures),
            'EFFECTIFS est introuvable dans questionnaires.js.',
        );
        // La valeur entre guillemets doubles quand elle porte une apostrophe (« Président du Conseil
        // d'Administration », SA, 2026-12-11).
        preg_match_all("/bloc: '([^']+)',\s*champ: '([^']+)',\s*valeur: (?:'([^']+)'|\"([^\"]+)\"),\s*max: (\d+),/", $captures[1], $js, PREG_SET_ORDER);

        $this->assertSame(
            array_map(fn ($e) => "{$e['bloc']}.{$e['champ']}={$e['valeur']}≤{$e['max']}", CoherenceDonneesService::EFFECTIFS),
            array_map(fn ($m) => "{$m[1]}.{$m[2]}=" . ($m[3] !== '' ? $m[3] : $m[4]) . "≤{$m[5]}", $js),
            'Déclarez le plafond aux deux endroits : CoherenceDonneesService::EFFECTIFS et questionnaires.js.',
        );
    }

    // ── Le serveur ──────────────────────────────────────────────────────────

    public function test_deux_presidents_sont_refuses(): void
    {
        $erreurs = app(CoherenceDonneesService::class)->erreurs([
            'dirigeants' => [['fonction' => 'Président'], ['fonction' => 'Président'], ['fonction' => 'Directeur Général']],
        ]);

        $this->assertSame(["Une société n'a qu'un Président (2 lignes « Président »)."], array_values($erreurs));
    }

    public function test_un_president_et_des_directeurs_generaux_passent(): void
    {
        $this->assertSame([], app(CoherenceDonneesService::class)->erreurs([
            'dirigeants' => [['fonction' => 'Président'], ['fonction' => 'Directeur Général'], ['fonction' => 'Directeur Général']],
        ]));
    }

    public function test_un_dirigeant_produit_les_pieces_d_un_gerant(): void
    {
        $this->assertSame('gerant', Partie::jeuParRole()['dirigeant']);
        $this->assertContains('dirigeant', Partie::rolesConnus());
    }

    // ── Ce que les actes recevront ─────────────────────────────────────────

    public function test_l_associe_unique_preside_une_sasu_sans_ligne_president(): void
    {
        $dirigeants = $this->derives('SOC-SASU', [
            'pp.civilite' => 'Mme', 'pp.prenom_nom' => 'Aïssatou BARRY', 'pp.ne_a' => 'Labé',
            'pp.piece_numero' => 'PX1', 'pp.repr_prenom_nom' => 'Mandataire', 'pp.quartier' => 'Kipé',
            'dirigeants' => [['fonction' => 'Directeur Général', 'prenom_nom' => 'Ousmane NDIAYE']],
        ]);

        $this->assertSame(['Président', 'Directeur Général'], array_column($dirigeants, 'fonction'));
        $this->assertSame('Aïssatou BARRY', $dirigeants[0]['prenom_nom']);
        $this->assertSame('PX1', $dirigeants[0]['piece_numero']);
        $this->assertSame('Kipé', $dirigeants[0]['quartier']);
        $this->assertArrayNotHasKey('repr_prenom_nom', $dirigeants[0], 'Le mandataire de l\'associé unique ne préside pas.');
    }

    public function test_une_sasu_qui_nomme_son_president_le_garde(): void
    {
        $dirigeants = $this->derives('SOC-SASU', [
            'pp.prenom_nom' => 'Aïssatou BARRY',
            'dirigeants' => [['fonction' => 'Président', 'prenom_nom' => 'El Hadji SY']],
        ]);

        $this->assertSame([['fonction' => 'Président', 'prenom_nom' => 'El Hadji SY']], $dirigeants);
    }

    public function test_une_sas_n_invente_pas_de_president(): void
    {
        $this->assertSame([], $this->derives('SOC-SAS', ['pp.prenom_nom' => 'Personne']));
    }

    public function test_l_ancien_format_est_lu_sans_etre_reecrit(): void
    {
        $donnees = [
            'soc.president_nom' => 'Mamadou Alpha Diallo', 'soc.president_civilite' => 'M.',
            'soc.president_date_naissance' => '03/03/1988', 'soc.president_adresse' => 'Kipé, Ratoma, Conakry',
            'soc.dg_nom' => 'Fatoumata SYLLA',
        ];

        $dirigeants = $this->derives('SOC-SAS', $donnees);

        $this->assertSame(['Président', 'Directeur Général'], array_column($dirigeants, 'fonction'));
        $this->assertSame('03/03/1988', $dirigeants[0]['date_naissance']);
        // L'adresse d'un seul tenant n'est pas découpée : deviner le quartier écrirait une fausse adresse.
        $this->assertArrayNotHasKey('quartier', $dirigeants[0]);
    }

    // ── Le registre ────────────────────────────────────────────────────────

    public function test_la_fiche_societe_retient_le_president_pas_le_directeur_general(): void
    {
        $dossier = $this->dossier('SOC-SAS', ['dirigeants' => [
            ['fonction' => 'Directeur Général', 'prenom_nom' => 'Ousmane NDIAYE'],
            ['fonction' => 'Président', 'prenom_nom' => 'Salimatou BAH'],
        ]]);
        $this->partie($dossier, 'Ousmane NDIAYE', 0);
        $this->partie($dossier, 'Salimatou BAH', 1);

        $societe = Societe::create(['denomination' => 'SAS TEST', 'forme' => 'SAS', 'dossier_id' => $dossier->id]);

        $this->assertSame('Salimatou BAH', $societe->gerantActuel());
    }

    public function test_une_sasu_sans_president_saisi_est_dirigee_par_son_associe_unique(): void
    {
        $dossier = $this->dossier('SOC-SASU', ['dirigeants' => [['fonction' => 'Directeur Général', 'prenom_nom' => 'Ousmane NDIAYE']]]);
        $this->partie($dossier, 'Ousmane NDIAYE', 0);
        Partie::create(['dossier_id' => $dossier->id, 'nom' => 'El Hadji SY', 'role' => 'associe_unique', 'donnees_prefixe' => 'pp']);

        $societe = Societe::create(['denomination' => 'SASU TEST', 'forme' => 'SASU', 'dossier_id' => $dossier->id]);

        $this->assertSame('El Hadji SY', $societe->gerantActuel());
    }

    // ── Le moteur : ce que les statuts lisent dans le bloc (session 2) ─────

    public function test_seul_le_president_s_accorde_et_jamais_sans_civilite(): void
    {
        $lignes = VariantesRedaction::bloc([
            ['fonction' => 'Président', 'civilite' => 'Mme'],
            ['fonction' => 'Président', 'civilite' => 'M.'],
            ['fonction' => 'Président'],
            ['fonction' => 'Directeur Général', 'civilite' => 'Mme'],
        ], ['associes' => [['nom' => 'A']]]);

        $this->assertSame('Présidente', $lignes[0]['fonction_accordee']);
        $this->assertSame('Président', $lignes[1]['fonction_accordee']);
        $this->assertArrayNotHasKey('fonction_accordee', $lignes[2], 'Une civilité inconnue ne donne aucun accord.');
        // « Directrice Générale » : aucun acte fourni ne l'écrit — on ne l'invente pas.
        $this->assertSame('Directeur Général', $lignes[3]['fonction_accordee']);
    }

    public function test_la_duree_du_mandat_s_ecrit_comme_dans_les_statuts(): void
    {
        $sas  = ['associes' => [['nom' => 'A'], ['nom' => 'B']]];
        $sasu = ['pp.prenom_nom' => 'El Hadji SY'];

        $this->assertSame('pour une durée de cinq (05) ans', VariantesRedaction::bloc([['fonction' => 'Président', 'mandat_annees' => '5']], $sas)[0]['mandat_texte']);
        $this->assertSame('pour une durée d’un (01) an', VariantesRedaction::bloc([['fonction' => 'Président', 'mandat_annees' => 1]], $sas)[0]['mandat_texte']);
        $this->assertSame('jusqu’à décision contraire des associés', VariantesRedaction::bloc([['fonction' => 'Président']], $sas)[0]['mandat_texte']);
        $this->assertSame('jusqu’à la décision contraire de l’associé unique', VariantesRedaction::bloc([['fonction' => 'Président']], $sasu)[0]['mandat_texte']);
    }

    public function test_un_administrateur_de_sa_n_est_pas_un_dirigeant_de_sas(): void
    {
        // Depuis le 2026-12-11 la fonction d'un administrateur de SA est une liste fermée
        // (`Partie::FONCTIONS_ADMINISTRATEUR`) : elle a son accord, mais pas de mandat « des associés ».
        $ligne = VariantesRedaction::bloc([['fonction' => 'Administrateur']], [])[0];
        $this->assertArrayNotHasKey('mandat_texte', $ligne);

        // Une fonction libre (administrateur de GIE) n'appelle toujours rien.
        $libre = VariantesRedaction::bloc([['fonction' => 'Président / Administrateur']], [])[0];
        $this->assertArrayNotHasKey('mandat_texte', $libre);
        $this->assertArrayNotHasKey('fonction_accordee', $libre);
    }

    public function test_les_dirigeants_se_rangent_par_fonction_et_se_renumerotent(): void
    {
        $donnees = [
            'associes'   => [['nom' => 'A'], ['nom' => 'B']],
            'dirigeants' => [
                ['fonction' => 'Directeur Général', 'prenom_nom' => 'DG Un'],
                ['fonction' => 'Président', 'prenom_nom' => 'Pdt', 'civilite' => 'Mme'],
                ['fonction' => 'Directeur Général', 'prenom_nom' => 'DG Deux'],
            ],
        ];

        $donnees = $this->commeLeGenerateur('SOC-SAS', $donnees);

        $this->assertSame(['Pdt'], array_column($donnees['president'], 'prenom_nom'));
        $this->assertSame('Présidente', $donnees['president'][0]['fonction_accordee']);
        $this->assertSame('Madame', $donnees['president'][0]['civilite_longue']);
        $this->assertSame(['DG Un', 'DG Deux'], array_column($donnees['directeurs_generaux'], 'prenom_nom'));
        // « 1°) … 2°) » se compte dans l'article, pas dans le bloc saisi.
        $this->assertSame(['1', '2'], array_column($donnees['directeurs_generaux'], 'numero'));
        $this->assertSame([], $donnees['directeurs_generaux_adjoints']);
    }

    public function test_la_forme_s_ecrit_en_toutes_lettres(): void
    {
        $this->assertSame('Société par Actions Simplifiée Unipersonnelle', $this->commeLeGenerateur('SOC-SASU', [])['soc.forme_libelle']);
        $this->assertSame('Société à Responsabilité Limitée', $this->commeLeGenerateur('SOC-SARL', [])['soc.forme_libelle']);
        // Une modification ne désigne pas de forme : c'est `soc.forme` qui la dit.
        $this->assertSame('Société par Actions Simplifiée', $this->commeLeGenerateur('SOC-MOD', ['soc.forme' => 'SAS'])['soc.forme_libelle']);
        $this->assertArrayNotHasKey('soc.forme_libelle', $this->commeLeGenerateur('SOC-MOD', []));
        // Chaque forme a sa rédaction : un `match` exhaustif, mais on vérifie qu'aucune n'est vide.
        foreach (FormeSociete::cases() as $forme) {
            $this->assertNotSame('', $forme->libelleLong());
        }
    }

    public function test_la_numerotation_des_actions_porte_le_point_de_milliers(): void
    {
        $lignes = VariantesRedaction::bloc([['parts_chiffres' => '2500'], ['parts_chiffres' => '2500']], []);

        $this->assertSame(['1', '2.501'], array_column($lignes, 'parts_debut'));
        $this->assertSame(['2.500', '5.000'], array_column($lignes, 'parts_fin'));
    }

    public function test_un_bloc_vide_disparait_sans_emporter_ce_qui_l_entoure(): void
    {
        $chemin = $this->gabarit(function ($section) {
            $section->addText('Avant le bloc.');
            $section->addText('${directeurs_generaux}');
            $section->addText('Est nommé Directeur Général : ${directeurs_generaux.prenom_nom}');
            $section->addText('${/directeurs_generaux}');
            $table = $section->addTable();
            $table->addRow();
            $table->addCell(3000)->addText('Ligne fixe');
            $table->addRow();
            $table->addCell(3000)->addText('${dirigeants.prenom_nom}');
            $section->addText('Après le tableau : ${solo.prenom_nom}.');
        });

        $tp = new GabaritWord($chemin);
        $remplir = new \ReflectionMethod(ActesGeneratorService::class, 'remplirBlocRepetable');
        foreach (['directeurs_generaux', 'dirigeants', 'solo'] as $bloc) {
            $remplir->invoke(app(ActesGeneratorService::class), $tp, $bloc, [], []);
        }
        $tp->saveAs($chemin);

        $texte = $this->texte($chemin);

        $this->assertStringNotContainsString('directeurs_generaux', $texte, 'Le bloc vide est resté dans l\'acte.');
        $this->assertStringNotContainsString('Est nommé Directeur Général', $texte);
        $this->assertStringNotContainsString('dirigeants.prenom_nom', $texte, 'La ligne de tableau du bloc vide est restée.');
        $this->assertStringContainsString('Avant le bloc.', $texte);
        $this->assertStringContainsString('Ligne fixe', $texte);
        // Hors tableau : PhpWord aurait cherché une ligne en arrière et pris celle du tableau.
        $this->assertStringContainsString('Après le tableau', $texte, 'Une balise hors tableau a emporté le paragraphe.');
    }

    /** Les données telles que le générateur les donne à un gabarit. */
    private function commeLeGenerateur(string $code, array $donnees): array
    {
        $deriver = new \ReflectionMethod(ActesGeneratorService::class, 'deriverPersonnesParDefaut');
        $args = [&$donnees, $code];
        $deriver->invokeArgs(app(ActesGeneratorService::class), $args);

        foreach ($donnees as $cle => $valeur) {
            if (is_array($valeur) && array_is_list($valeur) && $valeur !== [] && is_array($valeur[0])) {
                $donnees[$cle] = VariantesRedaction::bloc($valeur, $donnees);
            }
        }

        return $donnees;
    }

    private function gabarit(callable $contenu): string
    {
        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $contenu($phpWord->addSection());
        $chemin = tempnam(sys_get_temp_dir(), 'gab') . '.docx';
        \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007')->save($chemin);

        return $chemin;
    }

    private function texte(string $chemin): string
    {
        $zip = new \ZipArchive();
        $zip->open($chemin);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return strip_tags(str_replace('</w:p>', "\n", $xml));
    }

    // ── Outils ─────────────────────────────────────────────────────────────

    /** @return array<int, array<string, mixed>> */
    private function derives(string $code, array $donnees): array
    {
        $methode = new \ReflectionMethod(ActesGeneratorService::class, 'dirigeantsDerives');

        return $methode->invoke(app(ActesGeneratorService::class), $donnees, $code);
    }

    private function dossier(string $code, array $donnees): Dossier
    {
        $type = TypeActe::firstOrCreate(['code' => $code], ['label' => $code, 'categorie' => 'societe', 'prefixe_reference' => 'SOC']);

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

    private function partie(Dossier $dossier, string $nom, int $index): void
    {
        Partie::create([
            'dossier_id' => $dossier->id, 'nom' => $nom, 'role' => 'dirigeant',
            'donnees_bloc' => 'dirigeants', 'donnees_index' => $index,
        ]);
    }
}
