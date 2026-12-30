<?php

namespace Tests\Feature;

use App\Models\Dossier;
use App\Services\ActesGeneratorService;
use Database\Seeders\ModelesVenteSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\StockageIsole;
use Tests\Concerns\VenteParHeritiers;
use Tests\TestCase;

/** Vente par des héritiers, lot 4 : chaque balise promise, accordée à chaque personne. */
class VenteHeritiersBalisesTest extends TestCase
{
    use RefreshDatabase, StockageIsole, VenteParHeritiers;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 10:00');
        $this->preparerEtude();
        ModelesVenteSeeder::preparerHeritiers();
    }

    /** @return array<int, string> */
    private function acte(array $donnees, array $modele, string $type = 'acte_principal'): array
    {
        $this->modeleHeritiers($type, $modele);

        return $this->lignesDe($this->vendreEtProduire($donnees), $type);
    }

    public function test_les_balises_simples(): void
    {
        $lignes = $this->acte(self::succession([
            self::heritier('Zz CHEFFE', ['civilite' => 'Mme', 'lien' => 'Fille', 'administrateur' => true, 'present' => true]),
            self::heritier('Zz DEUX', ['present' => true]),
        ], [], ['succ.defunt_civilite' => 'Mme', 'succ.deces_cause' => 'cause fictive', 'pvf.origine' => 'Fourni par la famille', 'pvf.forme' => 'authentique', 'pvf.depot_notaire' => 'Maître Zz',
            'pvf.depot_adresse' => 'Zzville', 'pvf.depot_date' => '25/02/2027', 'prix.mode' => 'Virement', 'prix.banque' => 'ZZ BANQUE', 'prix.compte_intitule' => 'Zz COMPTE',
            'bien.magasins_chiffres' => '12', 'bien.arrete_numero' => 'A-1', 'bien.arrete_date' => '01/02/2000', 'bien.plan_copie_par' => 'Zz CADASTRE', 'bien.plan_copie_date' => '03/02/2026']), [
            '${succ.defunt_civilite} ${succ.defunt_civilite_longue} ${succ.defunt_feu} ${succ.defunt_nom}, ${succ.defunt_profession}, ${succ.defunt_domicile}',
            '${succ.deces_date} ${succ.deces_date_texte} ${succ.deces_lieu} ${succ.deces_cause}',
            '${succ.jugement_numero} ${succ.jugement_tribunal} ${succ.jugement_date}',
            '${succ.nb_heritiers} ${succ.nb_heritiers_lettres} ${succ.designation}',
            '${adm.civilite_longue} ${adm.prenom_nom}, ${adm.ne} à ${adm.ne_a}, le ${adm.date_naissance_texte}, ${adm.regime_phrase}, ${adm.fils} de ${adm.pere_nom}, ${adm.adresse}',
            '${pvf.forme} ${pvf.date} ${pvf.depot_notaire} ${pvf.depot_adresse} ${pvf.depot_date}',
            '${prix.beneficiaire} ${prix.mode} ${prix.compte_intitule} ${prix.banque}',
            '${bien.magasins_lettres} (${bien.magasins_chiffres}) ${bien.arrete_numero} ${bien.arrete_date} ${bien.plan_copie_par} ${bien.plan_copie_date}',
        ]);

        $this->assertSame([
            'Mme Madame feue Zz DEFUNT, Commerçant, Zzquartier, Zzville',
            '02/01/2020 deux Janvier deux mille vingt Zzville cause fictive',
            'J-1 Tribunal de Zzville 05/06/2021',
            '2 DEUX Les héritiers de feue Zz DEFUNT',
            'Madame Zz CHEFFE, Née à Zzville, le quinze Mars mille neuf cent quatre-vingt-cinq, Célibataire, ainsi déclarée, Fille de Zz PERE, Zzquartier, Zzcommune, Zzville',
            'authentique 20/02/2027 Maître Zz Zzville 25/02/2027',
            'Zz CHEFFE virement Zz COMPTE ZZ BANQUE',
            'DOUZE (12) A-1 01/02/2000 Zz CADASTRE 03/02/2026',
        ], $lignes);
    }

    public function test_les_blocs_les_rangs_et_le_bloc_dans_le_bloc(): void
    {
        $lignes = $this->acte(self::succession([
            self::heritier('Zz CHEF', ['administrateur' => true, 'present' => true]),
            self::heritier('Zz FILLE', ['civilite' => 'Mme', 'lien' => 'Fils'] + self::parHeritier('Zz CHEF')),
            self::heritier('Zz MEMBRE UN', ['branche' => 'Zz B1', 'present' => true, 'lien' => 'Autre', 'lien_precision' => 'petit-fils']),
            self::heritier('Zz MEMBRE DEUX', ['branche' => 'Zz B2', 'date_naissance' => '01/01/2015'] + self::parTiers('Zz TUTRICE', 'Représentation légale')),
            self::heritier('Zz MEMBRE TROIS', ['branche' => 'Zz B1', 'present' => true]),
        ], [self::branche('Zz B1'), self::branche('Zz B2', ['civilite' => 'Mme'])]), [
            '${heritiers}', '${heritiers.rang}°) ${heritiers.civilite_longue} ${heritiers.prenom_nom}, ${heritiers.lien}, ${heritiers.ne}, ${heritiers.piece_delivre}${heritiers.representation_phrase}', '${/heritiers}',
            '${branches}', '${branches.rang}°) ${branches.designation}, ${branches.feu}, ${branches.nom}, ${branches.jugement_numero} du ${branches.jugement_date_texte}',
            '${branches.membres}', [['- ${branches.membres.rang} ', false], ['${branches.membres.prenom_nom}', true], [' ${branches.membres.lien}', false]], '${/branches.membres}', 'fin de ${branches.nom}', '${/branches}',
            '${acq.rang}°) ${acq.prenom_nom}',
            '${presence}', '${presence.rang} | ${presence.nom} | ${presence.mandataire}', '${/presence}',
            '${signatures_heritiers}', [['${signatures_heritiers.nom}', true]], '${/signatures_heritiers}',
            '${succ.nb_heritiers_lettres}',
        ]);

        $this->assertSame([
            '1°) Monsieur Zz CHEF, fils, Né, délivré',
            '2°) Madame Zz FILLE, fille, Née, délivré, représentée par Monsieur Zz CHEF, en vertu d\'une procuration en date du PREMIER FÉVRIER DEUX MILLE VINGT-SEPT, laquelle demeurera annexée aux présentes après mention',
            '3°) Les héritiers de feu Zz B1, feu, Zz B1, J-Zz B1 du sept Août deux mille vingt-deux',
            '- 1 Zz MEMBRE UN petit-fils', '- 2 Zz MEMBRE TROIS fils', 'fin de Zz B1',
            '4°) Les héritiers de feue Zz B2, feue, Zz B2, J-Zz B2 du sept Août deux mille vingt-deux',
            '- 1 Zz MEMBRE DEUX fils', 'fin de Zz B2',
            '5°) Zz ACQUEREUR',
            '1 | Monsieur Zz CHEF |', '2 | Madame Zz FILLE | Monsieur Zz CHEF', '3 | Monsieur Zz MEMBRE UN |', '4 | Monsieur Zz MEMBRE TROIS |', '5 | Monsieur Zz MEMBRE DEUX | Madame Zz TUTRICE',
            'Monsieur Zz CHEF', 'Monsieur Zz CHEF', 'Monsieur Zz MEMBRE UN', 'Monsieur Zz MEMBRE TROIS', 'Madame Zz TUTRICE',
            'CINQ',
        ], $lignes);
    }

    public function test_le_gras_du_modele_suit_chaque_ligne(): void
    {
        $this->modeleHeritiers('acte_principal', ['${branches}', '${branches.membres}', [['n° ', false], ['${branches.membres.prenom_nom}', true]], '${/branches.membres}', '${/branches}',
            '${signatures_heritiers}', [['${signatures_heritiers.nom}', true], [' signe', false]], '${/signatures_heritiers}']);
        $dossier = $this->vendreEtProduire(self::succession([self::heritier('Zz UN', ['branche' => 'Zz B', 'present' => true]), self::heritier('Zz DEUX', ['branche' => 'Zz B', 'present' => true])], [self::branche('Zz B')]));

        $xml  = $this->xmlDe($dossier->documents()->where('categorie', 'acte_principal')->sole());
        $gras = fn (string $texte) => preg_match('#<w:r>(?:(?!</w:r>).)*<w:b(?: w:val="1")?/>(?:(?!</w:r>).)*' . $texte . '#s', $xml);
        foreach (['Zz UN', 'Zz DEUX', 'Monsieur Zz UN', 'Monsieur Zz DEUX'] as $nom) {
            $this->assertSame(1, $gras($nom), $nom);
        }
        $this->assertSame(0, $gras('n° '));
        $this->assertSame(0, $gras(' signe'));
    }

    public function test_un_bloc_repete_ailleurs_et_un_bloc_vide(): void
    {
        $modele = ['${heritiers}', 'H ${heritiers.prenom_nom}', '${/heritiers}', '${branches}', 'B ${branches.nom}', '${branches.membres}', 'M ${branches.membres.prenom_nom}', '${/branches.membres}', '${/branches}'];
        $chef = self::heritier('Zz CHEF', ['administrateur' => true, 'present' => true]);

        $this->assertSame(['H Zz CHEF', 'H Zz CHEF'], $this->acte(self::succession([$chef]), [...$modele, ...$modele]));

        // Une branche sans membre — la certification la refuse — ne laisse aucun marqueur dans l'acte.
        $donnees = self::succession([['branche' => 'Zz B'] + $chef], [self::branche('Zz B'), self::branche('Zz VIDE')]);
        $this->assertSame(['B Zz B', 'M Zz CHEF', 'B Zz VIDE', 'B Zz B', 'M Zz CHEF', 'B Zz VIDE'], $this->acte($donnees, [...$modele, ...$modele]));
    }

    public function test_ce_qui_manque_est_nomme_et_jamais_affirme(): void
    {
        $this->modeleHeritiers('acte_principal', ['${heritiers}', '${heritiers.comparution} ; ${heritiers.profession}', '${/heritiers}', '${signatures_heritiers}', '${signatures_heritiers.nom}', '${/signatures_heritiers}', 'mort${succ.deces_cause}.']);
        $dossier = $this->vendreEtProduire(self::succession([self::heritier('Zz MINEUR', ['date_naissance' => '01/01/2015', 'profession' => ''])]));
        $points  = \App\Support\RedactionSau::POINTILLES;

        // Ni présent ni représenté : l'acte ne dit pas « présent » ; un mineur seul ne signe pas.
        $this->assertSame(["A ce, {$points} ; {$points}", $points, 'mort.'], $this->lignesDe($dossier, 'acte_principal'));
        $vides = $dossier->documents()->where('categorie', 'acte_principal')->sole()->versionActuelle->champs_vides;
        $this->assertContains('heritiers.profession#1', $vides);
    }

    public function test_les_actes_du_conseil_portent_sa_date_et_la_quittance_nomme_l_administrateur(): void
    {
        $donnees = self::succession([self::heritier('Zz CHEF', ['administrateur' => true, 'present' => true])]);
        $this->modeleHeritiers('pv_conseil_famille', ['le ${date_acte_jma}']);
        $this->modeleHeritiers('page_garde', ['${succ.designation} à ${acq.prenom_nom}']);
        $quittance = $this->modeleHeritiers('quittance', ['${adm.civilite_longue} ${adm.prenom_nom} reçoit ${versement.montant_chiffres} de ${acq.prenom_nom}']);
        $dossier = $this->vendreEtProduire($donnees);

        $this->assertSame(['le 20/02/2027'], $this->lignesDe($dossier, 'pv_conseil_famille'));
        $this->assertSame(['Les héritiers de feu Zz DEFUNT à Zz ACQUEREUR'], $this->lignesDe($dossier, 'page_garde'));

        $versement = $dossier->versementsPrix()->create(['nature' => 'Solde', 'montant' => 900000000, 'date_versement' => '2027-03-10', 'moyen' => 'virement']);
        app(ActesGeneratorService::class)->produireQuittance($dossier->fresh(), $quittance, $versement);
        $this->assertSame(['Monsieur Zz CHEF reçoit 900.000.000 de Zz ACQUEREUR'], $this->lignesDe($dossier, 'quittance'));
    }

    /** Dans les phrases de l'étude, telles que ses modèles les écrivent. */
    public function test_annee_seule_et_piece_sans_date(): void
    {
        $phrase = fn (string $p) => "\${{$p}.ne} à \${{$p}.ne_a}, le \${{$p}.date_naissance_texte}, titulaire \${{$p}.piece_type_du} numéro \${{$p}.piece_numero}, \${{$p}.piece_delivre} le \${{$p}.piece_delivree_le_texte} à \${{$p}.piece_delivree_a} et expirant le \${{$p}.piece_expire_le_texte} ;";
        $electeur = ['date_naissance' => '', 'annee_naissance' => '1960', 'piece_type' => "Carte d'électeur", 'piece_delivree_le' => '', 'piece_expire_le' => ''];
        $acq = collect($electeur)->mapWithKeys(fn ($v, $k) => ["acq.{$k}" => $v])->all();

        $lignes = $this->acte(self::succession([
            self::heritier('Zz UN', $electeur + ['administrateur' => true, 'present' => true]),
            self::heritier('Zz DEUX', ['civilite' => 'Mme', 'present' => true]),
            self::heritier('Zz TROIS', ['piece_delivree_a' => '', 'branche' => 'Zz B', 'present' => true] + $electeur),
        ], [self::branche('Zz B')], $acq), [
            '${heritiers}', $phrase('heritiers'), '${heritiers.naissance_texte} / ${heritiers.piece_phrase}', '${/heritiers}',
            '${branches}', '${branches.membres}', $phrase('branches.membres'), '${/branches.membres}', '${/branches}', $phrase('adm'), $phrase('acq'),
        ]);

        $sansDate = 'Né à Zzville, en mille neuf cent soixante, titulaire de la carte d\'électeur numéro %s, délivrée à Zzville ;';
        $this->assertSame([
            sprintf($sansDate, 'ZZ0001'),
            'en mille neuf cent soixante / de la carte d\'électeur numéro ZZ0001, délivrée à Zzville',
            'Née à Zzville, le quinze Mars mille neuf cent quatre-vingt-cinq, titulaire du passeport numéro ZZ0001, délivré le premier Février deux mille vingt-deux à Zzville et expirant le premier Février deux mille trente-deux ;',
            'le quinze Mars mille neuf cent quatre-vingt-cinq / du passeport numéro ZZ0001, délivré le premier Février deux mille vingt-deux à Zzville et expirant le premier Février deux mille trente-deux',
            'Né à Zzville, en mille neuf cent soixante, titulaire de la carte d\'électeur numéro ZZ0001 ;',
            sprintf($sansDate, 'ZZ0001'),
            sprintf($sansDate, 'ZZ0002'),
        ], $lignes);
    }
}
