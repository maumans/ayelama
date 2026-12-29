<?php

namespace App\Support;

use App\Services\NombreEnLettres;
use Illuminate\Support\Carbon;

/**
 * Ce que les actes **écrivent** mais que personne ne saisit : la civilité en toutes lettres,
 * l'accord au féminin, une date d'état civil rédigée, le nombre de parts en lettres, l'objet
 * social en liste, la numérotation des parts…
 *
 * Né le 2026-11-20 de la réception des modèles **finaux** de l'étude (`docs/ACTES/`, détail au
 * `docs/kit-modeles/06`). Jusque-là les gabarits étaient balisés sur des formulaires à
 * pointillés, et le masculin, « M. » ou la date en capitales passaient inaperçus. Confrontés à
 * deux dossiers réels, ils produisaient un acte visiblement **différent** de celui de l'étude :
 * « M. Ousman JALLOH … Né à … le QUINZE FÉVRIER MILLE NEUF CENT QUATRE-VINGT » là où l'étude
 * écrit « Monsieur Ousman JALLOH … Né à … le quinze Février mille neuf cent quatre-vingt ».
 *
 * **Toutes ces valeurs sont dérivées, aucune n'est un champ.** Les faire saisir revenait à
 * demander au clerc un accord grammatical ou une addition.
 *
 * ⚠️ **Ce qu'on ne sait pas, on ne l'écrit pas.** Une civilité vide (11 questionnaires de
 * société sur 28, mesuré le 2026-11-20) ne donne **ni** « Né » **ni** « Née » : la balise reste
 * vide, et `consignerChampsManquants()` le dit dans l'historique du dossier. Écrire le masculin
 * par défaut serait une supposition — exactement ce que les gabarits faisaient en dur.
 * Même règle pour le nom de famille : il n'est **jamais** découpé dans `prenom_nom` (l'ordre
 * des noms varie en Guinée, voir `BalisesGabaritsActifsTest::MANQUES_CONNUS`) ; seule la fiche
 * client liée le fournit.
 *
 * ⚠️ **Miroir assumé** : `tools/generer-balises-resolvables.mjs` déclare les mêmes noms. Une
 * variante ajoutée ici sans y être déclarée est refusée par `BalisesGabaritsActifsTest` dès
 * qu'un gabarit l'emploie — c'est voulu.
 */
final class VariantesRedaction
{
    private const FEMININ  = ['Mme', 'Mlle', 'Madame', 'Mademoiselle'];
    private const MASCULIN = ['M.', 'M', 'Monsieur'];

    private const CIVILITE_LONGUE = [
        'M.' => 'Monsieur', 'M' => 'Monsieur', 'Monsieur' => 'Monsieur',
        'Mme' => 'Madame', 'Madame' => 'Madame',
        'Mlle' => 'Mademoiselle', 'Mademoiselle' => 'Mademoiselle',
    ];

    private const MOIS = [
        1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril', 5 => 'Mai', 6 => 'Juin',
        7 => 'Juillet', 8 => 'Août', 9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre',
    ];

    /**
     * Les variantes de la racine du questionnaire, à **ajouter** aux données (jamais à
     * substituer : une valeur saisie l'emporte toujours).
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, mixed>
     */
    public static function racine(array $donnees): array
    {
        $ajouts = [];

        // Personnes des sections scalaires : toute clé `préfixe.civilite`.
        foreach ($donnees as $cle => $valeur) {
            if (preg_match('/^([a-z_]+)\.civilite$/', $cle, $m) && is_string($valeur)) {
                foreach (self::personne($valeur) as $suffixe => $v) {
                    $ajouts["{$m[1]}.{$suffixe}"] = $v;
                }
            }
        }

        foreach ($donnees as $cle => $valeur) {
            if (preg_match('/^([a-z_]+)\.prenom_nom$/', $cle, $m)) {
                $lire = fn (string $suffixe) => $donnees["{$m[1]}.{$suffixe}"] ?? null;
                foreach (self::completerIdentite($lire) as $suffixe => $v) {
                    $ajouts["{$m[1]}.{$suffixe}"] = $v;
                }
            }
        }

        // Vente d'immeuble : la ville du bureau foncier et du plan est la préfecture, sauf réponse contraire.
        if (blank($donnees['bien.ville'] ?? null) && filled($donnees['bien.prefecture'] ?? null)) {
            $ajouts['bien.ville'] = $donnees['bien.prefecture'];
        }

        foreach (['nombre_parts', 'nombre_actions', 'premier_exercice_annee'] as $champ) {
            $valeur = $donnees["soc.{$champ}"] ?? null;
            if (is_numeric($valeur) && (float) $valeur > 0) {
                $ajouts["soc.{$champ}_lettres"] = NombreEnLettres::convertir((float) $valeur, '');
            }
        }

        $activites = self::activites($donnees['soc.objet_social'] ?? null);
        if ($activites !== []) {
            $ajouts['soc.activites'] = array_map(fn (string $a) => ['libelle' => $a], $activites);
            // En ligne (formulaire RCCM), seule la première activité prend la majuscule :
            // « L'import et l'export, l'industrie, le commerce général ».
            $ajouts['soc.objet_social_ligne'] = implode(', ', array_map(
                fn (string $a, int $i) => $i === 0 ? $a : mb_strtolower(mb_substr($a, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($a, 1, null, 'UTF-8'),
                $activites,
                array_keys($activites),
            ));
        }

        if (($souscripteurs = self::souscripteurs($donnees)) !== null) {
            $ajouts['soc.souscripteurs'] = $souscripteurs;
        }

        $ajouts += self::liberation($donnees);

        // « actions d’UN MILLION (1.000.000) Francs » : l'élision devant « un » (DNS, statuts et
        // insertion PETROSIM, « d’Un Million »). Les gabarits écrivaient « actions de ${…_lettres} »,
        // juste pour toutes les valeurs sauf celles qui commencent par « un ».
        $vn = self::nombre($donnees['soc.valeur_nominale_chiffres'] ?? null);
        if ($vn !== null && $vn > 0) {
            $lettres = NombreEnLettres::convertir($vn, '');
            $ajouts['soc.de_valeur_nominale_lettres'] = (preg_match('/^UN\b/u', $lettres) ? 'd’' : 'de ') . $lettres;
        }

        // « trois (03) bulletins de souscription » (DNS PETROSIM) : un bulletin par actionnaire.
        $actionnaires = is_array($donnees['actionnaires'] ?? null) ? array_filter($donnees['actionnaires'], 'is_array') : [];
        if ($actionnaires !== []) {
            $n = count($actionnaires);
            $ajouts['soc.nombre_souscripteurs'] = sprintf('%02d', $n);
            $ajouts['soc.nombre_souscripteurs_lettres'] = mb_strtolower(NombreEnLettres::convertir((float) $n, ''), 'UTF-8');
        }

        foreach (self::siegeVariantes($donnees) as $cle => $morceaux) {
            $ajouts[$cle] = implode('', array_column($morceaux, 0));
        }

        if (self::estUneSa($donnees)) {
            $ajouts += self::seancesSa($donnees);
        }

        // RCCM Mo de la SA, « Date de début : Le ………… 2026. » : l'étude laisse le jour en blanc
        // depuis son modèle du 2026-12-22 (décision #192). Saisie, la date s'écrit ; sinon la forme
        // de l'étude, avec l'année du jour plutôt que « 2026 » en dur.
        $debut = $donnees['soc.date_debut_activite'] ?? null;
        $ajouts['soc.date_debut_activite_rccm'] = (is_string($debut) && ($court = self::dateCourte($debut)) !== null)
            ? $court
            : '………… ' . now()->year;

        return array_diff_key($ajouts, array_filter($donnees, fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * Ce que les PV de l'AG constitutive et du premier CA d'une SA écrivent, et que l'étude tapait
     * à la main (décision #191, relevé du 2026-12-21) — préfixe `seance.`.
     *
     * Dérivé de ce qui est déjà saisi :
     * - la date de l'AG (`soc.date_ag_constitutive`) : « L'an deux mille vingt-six, Le 20 Février » ;
     * - le **président de séance** de l'AG, par la règle que le PV écrit lui-même (art. 407 de
     *   l'AUSCGIE) : « représentant légal de l'actionnaire ayant le plus grand nombre de
     *   souscriptions » — chez PETROSIM, M. TRAORE pour LBS (71 %) ; il est aussi l'**auteur de la
     *   convocation** (« …, Administrateur Général Adjoint de la société … en abrégé « LBS »,
     *   Actionnaire majoritaire » ; la dernière mention au-delà de la moitié du capital seulement) ;
     * - le second exercice des commissaires (le premier + 1), le nombre d'administrateurs.
     *
     * Saisi dans la carte « Assemblée constitutive et premier Conseil » (facultative) : heures,
     * scrutateurs, secrétaires, durée du mandat des administrateurs, date et bureau du CA.
     *
     * Toute valeur inconnue rend les **pointillés** que portaient les gabarits, de même longueur :
     * l'acte reste à compléter à la main, comme avant, au lieu d'un blanc qui ne se voit pas.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    private static function seancesSa(array $donnees): array
    {
        $texte = fn ($v) => is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null;
        $date = function ($v) {
            if (! is_string($v) || ! preg_match('#^\d{2}/\d{2}/\d{4}$#', $v)) {
                return null;
            }
            try {
                return Carbon::createFromFormat('d/m/Y', $v);
            } catch (\Exception) {
                return null;
            }
        };
        $an = fn (?Carbon $d) => $d ? mb_strtolower(NombreEnLettres::millesime($d->year), 'UTF-8') : '……………………………';
        $le = fn (?Carbon $d) => $d ? sprintf('%02d %s', $d->day, self::MOIS[$d->month]) : '……………………';
        $personne = '……………………………………';

        $ag = $date($donnees['soc.date_ag_constitutive'] ?? null);
        $ca = $date($donnees['soc.ca_date'] ?? null);
        [$president, $convocateur] = self::presidentDeLAg($donnees);

        $premier = self::nombre($donnees['soc.premier_exercice_annee'] ?? null);
        $mandat = self::nombre($donnees['soc.mandat_administrateurs_annees'] ?? null);
        $administrateurs = count(array_filter(is_array($donnees['administrateurs'] ?? null) ? $donnees['administrateurs'] : [], 'is_array'));

        return [
            'seance.ag_an'                  => $an($ag),
            'seance.ag_le'                  => $le($ag),
            'seance.ag_ouverture'           => self::heureRedigee($donnees['soc.ag_ouverture_heure'] ?? null) ?? '………… heures',
            'seance.ag_cloture'             => self::heureRedigee($donnees['soc.ag_cloture_heure'] ?? null) ?? '………… heures et ………… minutes',
            'seance.ag_president'           => $president ?? $personne,
            'seance.ag_convocateur'         => $convocateur ?? '……………………………………………………',
            'seance.ag_scrutateur_1'        => $texte($donnees['soc.ag_scrutateur_1'] ?? null) ?? $personne,
            'seance.ag_scrutateur_2'        => $texte($donnees['soc.ag_scrutateur_2'] ?? null) ?? $personne,
            'seance.ag_secretaire'          => $texte($donnees['soc.ag_secretaire'] ?? null) ?? $personne,
            'seance.mandat_lettres'         => $mandat ? mb_strtolower(NombreEnLettres::convertir($mandat, ''), 'UTF-8') : '…………',
            'seance.mandat'                 => $mandat ? sprintf('%02d', $mandat) : '……',
            // « … clos le 31 Décembre 2027 » : le dernier exercice du mandat, le premier compris.
            'seance.mandat_fin'             => $mandat && $premier ? (string) (int) ($premier + $mandat - 1) : '…………',
            'seance.second_exercice'        => $premier ? (string) (int) ($premier + 1) : '…………',
            'seance.administrateurs'        => $administrateurs ? sprintf('%02d', $administrateurs) : '……',
            'seance.administrateurs_lettres' => $administrateurs ? mb_strtolower(NombreEnLettres::convertir($administrateurs, ''), 'UTF-8') : '…………',
            'seance.ca_an'                  => $an($ca),
            'seance.ca_le'                  => $le($ca),
            'seance.ca_date_court'          => $ca ? self::dateCourte($ca) : '……………………',
            'seance.ca_ouverture'           => self::heureRedigee($donnees['soc.ca_heure'] ?? null) ?? '………… heures',
            'seance.ca_convocateur'         => $texte($donnees['soc.ca_convocateur'] ?? null) ?? '……………………………………………………',
            'seance.ca_president'           => $texte($donnees['soc.ca_president'] ?? null) ?? $personne,
            'seance.ca_secretaire'          => $texte($donnees['soc.ca_secretaire'] ?? null) ?? $personne,
            // Statuts, art. 7 : « … Attestation de versement de capital établie le 10 Mars 2026 par … ».
            'seance.attestation_versement_le' => ($d = $date($donnees['soc.date_attestation_versement'] ?? null)) ? self::dateCourte($d) : '………………………',
        ];
    }

    /**
     * Le président de séance de l'AG constitutive et l'auteur de la convocation : le représentant
     * de l'actionnaire qui a souscrit le plus d'actions (le premier saisi en cas d'égalité).
     *
     * @param  array<string, mixed>  $donnees
     * @return array{0: ?string, 1: ?string}
     */
    private static function presidentDeLAg(array $donnees): array
    {
        $lignes = array_values(array_filter(is_array($donnees['actionnaires'] ?? null) ? $donnees['actionnaires'] : [], 'is_array'));
        $total = array_sum(array_map(fn ($l) => self::nombre($l['actions_chiffres'] ?? null) ?? 0, $lignes));
        $premier = null;
        foreach ($lignes as $l) {
            if ($premier === null || (self::nombre($l['actions_chiffres'] ?? null) ?? 0) > (self::nombre($premier['actions_chiffres'] ?? null) ?? 0)) {
                $premier = $l;
            }
        }
        if ($premier === null) {
            return [null, null];
        }

        $majoritaire = $total > 0 && (self::nombre($premier['actions_chiffres'] ?? null) ?? 0) / $total > 0.5 ? ', Actionnaire majoritaire' : '';
        $trim = fn ($v) => is_string($v) ? trim($v) : '';

        if (self::nature($premier) === 'morale') {
            $representant = $trim($premier['representant_legal'] ?? null);
            if ($representant === '') {
                return [null, null];
            }
            $qualite = $trim($premier['representant_qualite'] ?? null);
            $sigle = $trim($premier['sigle'] ?? null);
            $convocateur = $representant
                . ($qualite !== '' ? ", {$qualite} de la société " : ', représentant de la société ')
                . $trim($premier['nom'] ?? null)
                . ($sigle !== '' ? " en abrégé «\u{00A0}{$sigle}\u{00A0}»" : '')
                . $majoritaire;

            return [$representant, $convocateur];
        }

        $nom = trim((self::CIVILITE_LONGUE[$trim($premier['civilite'] ?? null)] ?? '') . ' ' . $trim($premier['nom'] ?? null));

        return $nom === '' ? [null, null] : [$nom, $nom . $majoritaire];
    }

    /** « 10 heures », « 12 heures et 15 minutes », « 1 heure » — la forme des PV de l'étude. */
    private static function heureRedigee(mixed $valeur): ?string
    {
        $h = Heure::normaliser($valeur);
        if ($h === null) {
            return null;
        }
        [$heures, $minutes] = array_map('intval', explode(':', $h));

        return $heures . ($heures <= 1 ? ' heure' : ' heures') . ($minutes > 0 ? " et {$minutes} minutes" : '');
    }

    /**
     * Les items d'un bloc répétable, enrichis : variantes de personne, et pour les associés la
     * numérotation des parts et l'apport.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $donnees
     * @return list<array<string, mixed>>
     */
    public static function bloc(array $items, array $donnees): array
    {
        $vn = $donnees['soc.valeur_nominale_chiffres'] ?? null;

        // « numérotées de 1 à 50 ; … de 51 à 100 » : un cumul dans l'ordre de saisie, qui n'a de
        // sens que si **tous** les nombres de parts sont connus. Un seul manquant décalerait les
        // suivants : on n'écrit alors aucune numérotation.
        $toutesConnues = $items !== [] && collect($items)->every(
            fn ($i) => is_array($i) && is_numeric($i['parts_chiffres'] ?? null)
        );

        $cumul = 0;

        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $item = array_merge($item, self::completerIdentite(fn (string $suffixe) => $item[$suffixe] ?? null));

            $ajouts = is_string($item['civilite'] ?? null) ? self::personne($item['civilite']) : [];

            // « 1°) Monsieur … 2°) Monsieur … » : le rang dans la liste, que le gabarit fait
            // suivre de son « °) ».
            $ajouts['numero'] = (string) ($index + 1);

            if ($toutesConnues) {
                $parts = (int) $item['parts_chiffres'];
                // « numérotées de 2.501 à 5.000 » (statuts SAPHIR 360, 2026-12-10) : le point de
                // milliers, comme tout nombre d'acte. Sans lui, la première SAS à plus de mille
                // actions sortait « de 2501 à 5000 ».
                $ajouts['parts_debut'] = FormatNombre::milliers($cumul + 1);
                $ajouts['parts_fin'] = FormatNombre::milliers($cumul + $parts);
                $cumul += $parts;
            }

            // Dirigeants d'une SAS / SASU (2026-12-10), et d'une SA (2026-12-11).
            // Les seules fonctions de dirigeant : une fonction libre (administrateur de GIE)
            // n'appelle ni accord ni durée de mandat rédigée.
            $fonction = $item['fonction'] ?? null;
            if (in_array($fonction, [...\App\Models\Partie::FONCTIONS_DIRIGEANT, ...\App\Models\Partie::FONCTIONS_ADMINISTRATEUR], true)) {
                $accordee = self::fonctionAccordee($fonction, $item['civilite'] ?? null);
                if ($accordee !== null) {
                    $ajouts['fonction_accordee'] = $accordee;
                }
                // « PCA », « DG » : la colonne FONCTION du RCCM Mo de PETROSIM.
                if (isset(self::SIGLES_FONCTION[$fonction])) {
                    $ajouts['fonction_sigle'] = self::SIGLES_FONCTION[$fonction];
                }
                // RCCM Mo Bis : « PRESIDENTE DU CONSEIL D’ADMINISTRATION » puis « (PCA) » sur la
                // ligne suivante ; « ADMINISTRATEUR » seul. Le second paragraphe reste vide pour
                // un administrateur — vide et non absent, sinon le journal le dirait manquant.
                $ajouts['fonction_capitales'] = mb_strtoupper(str_replace("'", '’', $accordee ?? $fonction), 'UTF-8');
                $ajouts['fonction_sigle_parentheses'] = isset(self::SIGLES_FONCTION[$fonction]) ? '(' . self::SIGLES_FONCTION[$fonction] . ')' : '';
                // « ADMINISTRATEUR – DIRECTEUR GÉNÉRAL » : un administrateur qui dirige aussi la
                // société (demandé par l'étude le 2026-12-21, décision #191). Le Mo Bis de PETROSIM
                // le portait « ADMINISTRATEUR » seul ; le DG peut ne pas siéger au conseil (art. 20),
                // d'où deux blocs, et la même personne dans les deux.
                if ($fonction === 'Administrateur' && self::estAussiDirecteurGeneral($item, $donnees)) {
                    $ajouts['fonction_capitales'] = 'ADMINISTRATEUR – DIRECTEUR GÉNÉRAL';
                }
                // La durée du mandat rédigée est celle des statuts **SAS** (« jusqu’à décision
                // contraire des associés ») : une SA — un bloc `actionnaires` — n'a pas de
                // rédaction connue, on n'en écrit pas.
                if (in_array($fonction, \App\Models\Partie::FONCTIONS_DIRIGEANT, true) && ! self::estUneSa($donnees)) {
                    $mandat = self::mandat($item['mandat_annees'] ?? null, $donnees);
                    $ajouts['mandat_debut'] = $mandat['debut'];
                    $ajouts['mandat_duree'] = $mandat['duree'];
                    $ajouts['mandat_texte'] = $mandat['debut'] . $mandat['duree'];
                }
            }

            $ajouts += self::liberationDeLActionnaire($item, $donnees);

            if (is_numeric($item['parts_chiffres'] ?? null) && is_numeric($vn)) {
                $ajouts['apport_chiffres'] = (string) ((int) $item['parts_chiffres'] * (float) $vn);
            }

            $items[$index] = $item + array_diff_key($ajouts, array_filter($item, fn ($v) => $v !== null && $v !== ''));
        }

        return $items;
    }

    /**
     * Les dirigeants rangés par fonction : `president`, `directeurs_generaux`,
     * `directeurs_generaux_adjoints` — trois blocs que les statuts lisent dans trois articles.
     *
     * Le bloc `dirigeants` est saisi d'un seul tenant (une ligne par personne, sa fonction en
     * tête) parce que le RCCM et les déclarations sur l'honneur le lisent ainsi. Les statuts, eux,
     * nomment le Président à l'article « Président » et le Directeur Général à l'article suivant :
     * un bloc filtré par article, plutôt qu'une condition dans le gabarit, que Word ne sait pas
     * écrire. Un bloc vide **disparaît** — l'article DG d'une SAS sans DG ne nomme personne
     * (statuts SAARE SMART).
     *
     * Les lignes sont reprises **brutes** : leurs variantes (civilité longue, accords, rang
     * « 1°) » recompté dans le sous-bloc) leur sont données ensuite, comme à tout bloc.
     *
     * @param  list<array<string, mixed>>  $dirigeants
     * @return array<string, list<array<string, mixed>>>
     */
    public static function dirigeantsParFonction(array $dirigeants): array
    {
        $deFonction = fn (string $f) => array_values(array_map(
            fn (array $l) => array_diff_key($l, ['numero' => true]),
            array_filter($dirigeants, fn ($l) => is_array($l) && ($l['fonction'] ?? null) === $f),
        ));

        return [
            'president'                    => $deFonction('Président'),
            'directeurs_generaux'          => $deFonction('Directeur Général'),
            'directeurs_generaux_adjoints' => $deFonction('Directeur Général Adjoint'),
        ];
    }

    /**
     * Les membres du conseil et la direction d'une SA, rangés comme les actes les lisent
     * (2026-12-11, plan `docs/kit-modeles/10`, M1 et M6) :
     *
     * - `actionnaires_morales` puis `actionnaires_physiques` — la comparution des statuts décrit une
     *   société (« en abrégé …, au capital de …, immatriculée … / Représentée par … ») autrement
     *   qu'une personne (« né le …, titulaire du passeport … ») : deux paragraphes, que Word ne sait
     *   pas choisir par condition. **Numérotation continue** — « 1°) … 2°) … 3°) » sur l'ensemble des
     *   comparants : les sociétés d'abord, les personnes ensuite. Le gabarit doit donc placer le
     *   sous-bloc des sociétés en premier. Un actionnaire de nature inconnue n'est dans aucun des
     *   deux (la nature est obligatoire à la saisie).
     * - `pca.*`, `dg.*` — le PCA et le Directeur Général, à plat (voir plus bas).
     * - `organes` — le PCA, puis la direction générale : les lignes du tableau des dirigeants du
     *   RCCM Mo (« PCA », « DG »).
     *
     * Les lignes sont reprises **brutes** : leurs variantes leur sont données ensuite, comme à tout
     * bloc ({@see bloc()}).
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, list<array<string, mixed>>>
     */
    public static function organesSa(array $donnees): array
    {
        $lignes = fn (string $bloc) => array_values(array_filter(
            is_array($donnees[$bloc] ?? null) ? $donnees[$bloc] : [],
            'is_array',
        ));
        $sansRang = fn (array $l) => array_diff_key($l, ['numero' => true]);

        $morales = array_values(array_filter($lignes('actionnaires'), fn ($l) => self::nature($l) === 'morale'));
        $physiques = array_values(array_filter($lignes('actionnaires'), fn ($l) => self::nature($l) === 'physique'));
        $rang = 0;
        $numeroter = function (array $l) use (&$rang) {
            return ['numero' => (string) ++$rang] + $l;
        };
        $morales = array_map($numeroter, array_map($sansRang, $morales));
        $physiques = array_map($numeroter, array_map($sansRang, $physiques));

        $pca = array_values(array_map($sansRang, array_filter(
            $lignes('administrateurs'),
            fn ($l) => ($l['fonction'] ?? null) === \App\Models\Partie::FONCTION_PCA,
        )));

        $direction = self::dirigeantsParFonction($lignes('dirigeants'));

        $ajouts = [
            'actionnaires_morales'   => $morales,
            'actionnaires_physiques' => $physiques,
            'organes'                => [...$pca, ...$direction['directeurs_generaux'], ...$direction['directeurs_generaux_adjoints']],
        ];

        // `pca.*` et `dg.*` : **à plat**, parce que l'insertion les nomme dans une même phrase —
        // « nomme Madame … en qualité de Présidente du Conseil d'Administration et Monsieur …, en
        // qualité de Directeur Général » — et qu'un bloc Word ne tient pas au milieu d'un
        // paragraphe. Un seul PCA (`EFFECTIFS`) ; le premier DG s'il y en avait plusieurs. Leurs
        // variantes de personne (civilité longue, accords, dates rédigées) sont données à la
        // racine comme pour toute section, `fonction_accordee` et `fonction_sigle` ici.
        foreach (['pca' => $pca[0] ?? null, 'dg' => $direction['directeurs_generaux'][0] ?? null] as $prefixe => $ligne) {
            if (! is_array($ligne)) {
                continue;
            }
            foreach ($ligne as $champ => $valeur) {
                if (is_scalar($valeur)) {
                    $ajouts["{$prefixe}.{$champ}"] = $valeur;
                }
            }
            if (($accordee = self::fonctionAccordee((string) ($ligne['fonction'] ?? ''), $ligne['civilite'] ?? null)) !== null) {
                $ajouts["{$prefixe}.fonction_accordee"] = $accordee;
            }
            if (isset(self::SIGLES_FONCTION[$ligne['fonction'] ?? ''])) {
                $ajouts["{$prefixe}.fonction_sigle"] = self::SIGLES_FONCTION[$ligne['fonction']];
            }
        }

        // Le paragraphe du surplus — « La libération du surplus soit le montant de … interviendra
        // selon les modalités prévues par l'article 9 » — n'existe que si la libération est
        // partielle : un bloc d'une ligne, ou vide, que le moteur retire.
        $ajouts['liberation_surplus'] = [];
        $capital = self::nombre($donnees['soc.capital_chiffres'] ?? null);
        $libere  = self::nombre($donnees['soc.capital_libere_chiffres'] ?? null);
        if ($capital !== null && $libere !== null && $capital - $libere > 0) {
            $ajouts['liberation_surplus'] = [['montant_chiffres' => (string) round($capital - $libere)]];
        }

        return $ajouts;
    }

    /**
     * « Présidente » pour une femme, comme l'étude l'écrit (insertion et RCCM de SAPHIR 360), et
     * « Présidente du Conseil d'Administration » (RCCM Mo Bis de PETROSIM, 2026-12-11).
     *
     * ⚠️ **Seule la présidence s'accorde.** Aucun acte fourni ne nomme une femme Directeur Général :
     * « Directrice Générale » serait une rédaction inventée, la fonction sort donc telle que
     * saisie. Et une civilité inconnue ne donne **aucun** accord (règle du 2026-11-20) : `null`
     * pour un Président dont on ne sait pas s'il faut écrire « Président » ou « Présidente ».
     */
    /**
     * Cette ligne d'administrateur est-elle aussi le Directeur Général du bloc `dirigeants` ? Par la
     * fiche rattachée d'abord (`client_id`), par le nom sinon — casse et espaces ignorés.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $donnees
     */
    public static function estAussiDirecteurGeneral(array $item, array $donnees): bool
    {
        $nom = fn ($v) => is_string($v) ? mb_strtolower(preg_replace('/\s+/u', ' ', trim($v)), 'UTF-8') : '';

        foreach (is_array($donnees['dirigeants'] ?? null) ? $donnees['dirigeants'] : [] as $dg) {
            if (! is_array($dg) || ($dg['fonction'] ?? null) !== 'Directeur Général') {
                continue;
            }
            if (filled($item['client_id'] ?? null) && filled($dg['client_id'] ?? null)) {
                if ((string) $item['client_id'] === (string) $dg['client_id']) {
                    return true;
                }
                continue;
            }
            if ($nom($item['prenom_nom'] ?? null) !== '' && $nom($item['prenom_nom'] ?? null) === $nom($dg['prenom_nom'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private static function fonctionAccordee(string $fonction, mixed $civilite): ?string
    {
        if (! in_array($fonction, \App\Models\Partie::FONCTIONS_REPRESENTANT_LEGAL, true)) {
            return $fonction;
        }

        $civilite = is_string($civilite) ? trim($civilite) : '';

        $feminin = match (true) {
            in_array($civilite, self::FEMININ, true)  => true,
            in_array($civilite, self::MASCULIN, true) => false,
            default                                   => null,
        };

        return $feminin === null ? null : ($feminin ? preg_replace('/^Président/u', 'Présidente', $fonction) : $fonction);
    }

    /** Sigles de la colonne FONCTION du RCCM Mo (PETROSIM). « Administrateur » n'en a pas. */
    private const SIGLES_FONCTION = [
        "Président du Conseil d'Administration" => 'PCA',
        'Directeur Général'                     => 'DG',
        'Directeur Général Adjoint'             => 'DGA',
    ];

    /** Une SA se reconnaît à son bloc `actionnaires` — aucune autre forme ne le porte. */
    private static function estUneSa(array $donnees): bool
    {
        return is_array($donnees['actionnaires'] ?? null) && $donnees['actionnaires'] !== [];
    }

    /**
     * La libération du capital d'une SA, telle que la DNS PETROSIM l'écrit (M2, M3) :
     *
     * - « cinquante-quatre virgule vingt pourcent (54,20%) » : `soc.capital_libere_pourcentage`
     *   (deux décimales, toujours — « 60,00% » au bulletin de GUINEE OIL) et son `_lettres` ;
     * - « la libération du surplus soit le montant de Neuf Milliards cent soixante millions
     *   (9.160.000.000) » : `soc.capital_a_liberer_chiffres`, dont le moteur dérive `_lettres` et
     *   `_formate` comme de tout montant. Rien quand tout est libéré : il n'y a pas de surplus à
     *   écrire.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    private static function liberation(array $donnees): array
    {
        $capital = self::nombre($donnees['soc.capital_chiffres'] ?? null);
        $libere  = self::nombre($donnees['soc.capital_libere_chiffres'] ?? null);

        if ($capital === null || $libere === null || $capital <= 0) {
            return [];
        }

        $ajouts = self::pourcentage('soc.capital_libere_pourcentage', $libere / $capital * 100);

        // « entièrement souscrites et libérées partiellement de leur valeur nominale » (DNS SA,
        // PETROSIM) ; « … et libérées à concurrence de la totalité de leur valeur nominale » (DNSV
        // SAS de l'étude) quand tout est versé.
        $ajouts['soc.liberation_texte'] = $libere < $capital
            ? 'partiellement de leur valeur nominale'
            : 'à concurrence de la totalité de leur valeur nominale';

        if ($capital - $libere > 0) {
            $ajouts['soc.capital_a_liberer_chiffres'] = (string) round($capital - $libere);
        }

        return $ajouts;
    }

    /**
     * Ce qu'un actionnaire a versé, rapporté à ce qu'il a souscrit (bulletins : « représentant
     * quarante-trois virgule soixante-six pourcent (43,66%) du montant de la valeur nominale des
     * actions souscrites ») et sa part du capital (liste des souscripteurs : « 71% », « 14,5% »).
     *
     * Deux écritures du pourcentage, parce que l'étude en a deux : deux décimales pour la
     * libération, les décimales utiles seulement pour la part du capital (M4).
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    private static function liberationDeLActionnaire(array $item, array $donnees): array
    {
        $actions = self::nombre($item['actions_chiffres'] ?? null);
        if ($actions === null) {
            return [];
        }

        $ajouts = [];
        $total = self::nombre($donnees['soc.nombre_actions'] ?? null);
        if ($total !== null && $total > 0) {
            $ajouts['pourcentage_capital'] = self::decimalesUtiles($actions / $total * 100);
        }

        $vn = self::nombre($donnees['soc.valeur_nominale_chiffres'] ?? null);
        // « 14.200.000.000 » : la colonne « Montant capital » de la liste des souscripteurs.
        if ($vn !== null) {
            $ajouts['souscrit_chiffres'] = (string) round($actions * $vn);
        }

        // « La société LOURA BUNKER SERVICES, en abrégé « LBS », société Anonyme… » : la mention
        // n'existe qu'avec un sigle. Sans lui, la comparution enchaîne sur la forme.
        if (is_string($item['sigle'] ?? null) && trim($item['sigle']) !== '') {
            // Avec sa virgule **finale** : le gabarit écrit « ${nom}, ${sigle_mention}${forme} », si
            // bien que la mention tient dans le texte maigre qui suit le nom (en gras), et
            // disparaît sans laisser de double virgule.
            $ajouts['sigle_mention'] = "en abrégé «\u{00A0}" . trim($item['sigle']) . ' », ';
        }

        // « LA SOCIETE LOURA BUNKER SERVICES, EN ABREGE « LBS », SAU AVEC ADMINISTRATEUR GENERAL » :
        // la colonne « Nom des souscripteurs » de la liste, en capitales.
        $nature = self::nature($item);
        $nom = is_string($item['nom'] ?? null) ? trim($item['nom']) : '';
        if ($nom !== '' && $nature !== null) {
            $designation = $nature === 'morale'
                ? 'La société ' . $nom . (isset($ajouts['sigle_mention']) ? ', ' . rtrim($ajouts['sigle_mention'], ', ') : '') . (filled($item['forme'] ?? null) ? ', ' . trim($item['forme']) : '')
                : trim((self::CIVILITE_LONGUE[trim((string) ($item['civilite'] ?? ''))] ?? '') . ' ' . $nom);
            $ajouts['designation_capitales'] = mb_strtoupper($designation, 'UTF-8');
        }

        $libere = self::nombre($item['libere_chiffres'] ?? null);
        if ($vn !== null && $libere !== null && $actions * $vn > 0) {
            foreach (self::pourcentage('p', $libere / ($actions * $vn) * 100) as $cle => $valeur) {
                $ajouts['libere_pourcentage' . substr($cle, 1)] = $valeur;
            }
        }

        return $ajouts;
    }

    /**
     * « 54,20 » et « cinquante-quatre virgule vingt » ; « 60,00 » et « soixante » — la partie
     * décimale nulle ne s'écrit pas en lettres (bulletin de GUINEE OIL : « Soixante pourcent
     * (60,00%) »).
     *
     * @return array<string, string> `$cle` et `{$cle}_lettres`
     */
    public static function pourcentage(string $cle, float $valeur): array
    {
        $arrondi = round($valeur, 2);
        $entier = (int) floor($arrondi);
        $centiemes = (int) round(($arrondi - $entier) * 100);
        $lettres = fn (int $n) => mb_strtolower(NombreEnLettres::convertir((float) $n, ''), 'UTF-8');

        return [
            $cle              => number_format($arrondi, 2, ',', ''),
            "{$cle}_lettres"  => $lettres($entier) . ($centiemes > 0
                ? ' virgule ' . ($centiemes < 10 ? 'zéro ' : '') . $lettres($centiemes)
                : ''),
        ];
    }

    /** « 71 », « 14,5 », « 33,33 » : deux décimales au plus, sans zéro final. */
    private static function decimalesUtiles(float $valeur): string
    {
        return rtrim(rtrim(number_format(round($valeur, 2), 2, ',', ''), '0'), ',');
    }

    /** Un nombre saisi (« 1 000 », « 100 ») ou null — même lecture que CoherenceDonneesService. */
    public static function nombre(mixed $valeur): ?float
    {
        if ($valeur === null || $valeur === '' || is_array($valeur) || is_bool($valeur)) {
            return null;
        }

        $texte = str_replace(',', '.', preg_replace('/[\s\x{202F}\x{00A0}]/u', '', (string) $valeur));

        return is_numeric($texte) ? (float) $texte : null;
    }

    /**
     * L'adresse du siège rédigée (M8), sous les trois formes que les actes SA emploient, en
     * morceaux `[texte, en exposant ?]` pour le « 3ème » de l'office :
     *
     * | Balise | Siège chez l'office | Siège ailleurs |
     * |---|---|---|
     * | `soc.siege_texte` (« ADRESSE DU SIEGE : … ») | PROVISOIREMENT A L’ETUDE NOTARIALE… | NONGO, COMMUNE DE …, CONAKRY, REPUBLIQUE DE GUINEE |
     * | `soc.siege_en_tete` (« SIÈGE SOCIAL : … ») | FIXE PROVISOIREMENT A L’ETUDE… | NONGO, COMMUNE DE … |
     * | `soc.siege_fixe` (« Le siège social est fixé … ») | PROVISOIREMENT A L’ETUDE… | à NONGO, COMMUNE DE … |
     *
     * Chaque colonne est attestée : la première par les actes PETROSIM (statuts, DNS, liste,
     * insertion, RCCM), la seconde par les actes SAS / SARL balisés (« SIEGE SOCIAL : NONGO,
     * COMMUNE DE LAMBANYI », « fixé à NONGO, COMMUNE DE LAMBANYI, CONAKRY, REPUBLIQUE DE GUINEE »).
     *
     * La rédaction de l'office est déclarée **ici seulement**, corrigeable en une ligne. « BP :2668 »
     * sans espace et sans le « /2868 » d'`office.bp` : c'est ce que ces cinq actes écrivent.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, list<array{0: string, 1: bool}>>
     */
    public static function siegeVariantes(array $donnees): array
    {
        if (filter_var($donnees['soc.siege_chez_office'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $office = [
                ['PROVISOIREMENT A L’ETUDE NOTARIALE MAITRE AYELAMA BAH, 3', false],
                ['ème', true],
                [' ETAGE, IMMEUBLE VISTA BANK, NONGO, COMMUNE DE RATOMA, CONAKRY, REPUBLIQUE DE GUINEE, BP :2668', false],
            ];
            $office[0][0] = 'FIXE ' . $office[0][0];
            $enTete = $office;
            $office[0][0] = substr($office[0][0], strlen('FIXE '));

            return ['soc.siege_texte' => $office, 'soc.siege_en_tete' => $enTete, 'soc.siege_fixe' => $office];
        }

        $morceaux = array_map(
            fn ($v) => is_string($v) ? mb_strtoupper(trim($v), 'UTF-8') : '',
            [$donnees['soc.siege_quartier'] ?? null, $donnees['soc.siege_commune'] ?? null, $donnees['soc.siege_ville'] ?? null],
        );
        if (in_array('', $morceaux, true)) {
            return [];
        }

        // SAU (2026-12-22) : « RESIDENCE WASSOU 4 EME ETAGE, CITE MINISTERIELLE DONKA, COMMUNE DE … ».
        // Le seul questionnaire qui saisisse ce complément ; sans lui, rien ne change.
        $complement = is_string($donnees['soc.siege_complement'] ?? null) ? trim($donnees['soc.siege_complement']) : '';
        if ($complement !== '') {
            $morceaux[0] = mb_strtoupper($complement, 'UTF-8') . ', ' . $morceaux[0];
        }

        $adresse = sprintf('%s, COMMUNE DE %s, %s, REPUBLIQUE DE GUINEE', ...$morceaux);

        return [
            'soc.siege_texte'   => [[$adresse, false]],
            'soc.siege_en_tete' => [[sprintf('%s, COMMUNE DE %s', $morceaux[0], $morceaux[1]), false]],
            'soc.siege_fixe'    => [['à ' . $adresse, false]],
        ];
    }

    /**
     * « pour une durée de cinq (05) ans » ou, sans durée saisie, « jusqu’à décision contraire des
     * associés » — les deux rédactions des statuts SAS de l'étude (SAPHIR 360, SAARE SMART). Une
     * SASU écrit « jusqu’à la décision contraire de l’associé unique » (SAMEN WERK) : une société
     * sans bloc `associes` est une société à associé unique.
     *
     * Rendue en deux morceaux, `mandat_debut` + `mandat_duree`, dont `mandat_texte` est la
     * concaténation. Pourquoi (2026-12-10, `tools/fidelite/`) : les statuts SAS de l'étude mettent
     * la **durée seule** en gras — « pour une durée de **cinq (05) ans** : » — alors que son
     * insertion SAS et ses actes SASU écrivent la même valeur en maigre. Le gras dépend de l'acte,
     * pas de la valeur : le moteur ne peut pas le décider, le gabarit le porte sur
     * `${….mandat_duree}`. Une durée absente laisse `mandat_duree` vide, rien n'est en gras.
     *
     * @param  array<string, mixed>  $donnees
     * @return array{debut: string, duree: string}
     */
    private static function mandat(mixed $annees, array $donnees): array
    {
        if (is_numeric($annees) && (int) $annees > 0) {
            $n = (int) $annees;
            $lettres = mb_strtolower(NombreEnLettres::convertir((float) $n, ''), 'UTF-8');

            // « d'un (01) an » : l'élision devant « un ».
            return [
                'debut' => $n === 1 ? 'pour une durée d’' : 'pour une durée de ',
                'duree' => sprintf('%s (%02d) %s', $n === 1 ? 'un' : $lettres, $n, $n > 1 ? 'ans' : 'an'),
            ];
        }

        $associes = $donnees['associes'] ?? null;

        return [
            'debut' => is_array($associes) && $associes !== []
                ? 'jusqu’à décision contraire des associés'
                : 'jusqu’à la décision contraire de l’associé unique',
            'duree' => '',
        ];
    }

    /**
     * « Michel OLIANO » — prénoms en casse de saisie, **nom de famille en capitales**, la façon
     * dont l'étude écrit toute personne physique dans ses actes.
     *
     * Mesuré le 2026-11-30 sur les deux dossiers finaux de `docs/ACTES/` : dix occurrences
     * (« Monsieur Ousman JALLOH », « Monsieur Thierno Diafar DIALLO », « Monsieur Boubacar
     * DIALLO »), aucune contre-exemple. Le moteur écrivait `${pp.prenom_nom}` tel quel, soit
     * « Michel Oliano » quand le clerc n'avait pas tapé le nom en capitales — ce qui dépendait
     * de la saisie et non de la règle.
     *
     * ⚠️ **Jamais de découpage.** `prenom_nom` n'est pas scindé : l'ordre des noms varie en
     * Guinée (voir `BalisesGabaritsActifsTest::MANQUES_CONNUS`). La composition n'a lieu que
     * lorsque `prenoms` **et** `nom_famille` sont tous deux connus — c'est-à-dire quand une
     * fiche client est liée, ou que le questionnaire les porte (5 questionnaires sur 33,
     * mesuré le 2026-11-30). Sinon, la valeur saisie sort inchangée : une supposition de plus
     * serait pire qu'une capitale manquante.
     *
     * Une personne morale n'est pas concernée : sa `prenom_nom` est la dénomination, et elle
     * n'a ni `prenoms` ni `nom_famille`.
     */
    public static function nomNotarial(mixed $prenoms, mixed $nomFamille): ?string
    {
        $prenoms = is_string($prenoms) ? trim($prenoms) : '';
        $nom     = is_string($nomFamille) ? trim($nomFamille) : '';

        if ($prenoms === '' || $nom === '') {
            return null;
        }

        return $prenoms . ' ' . mb_strtoupper($nom, 'UTF-8');
    }

    /**
     * Ce qu'une **saisie sans fiche client** laisse vide et que le formulaire ne permet pas de taper
     * (relevé du 2026-12-24 sur tous les modèles en service).
     *
     * - **Pays** : le champ est en lecture seule, seule une fiche le remplit ; l'acte sortait
     *   « demeurant à Conakry () ». Avec un quartier ou une commune, la résidence est en Guinée —
     *   même repli que {@see RedactionSau::pays()}, dans l'orthographe des fiches.
     * - **NOM et PRÉNOMS** du formulaire RCCM : cases vides. Le nom n'est reconnu que si la saisie le
     *   distingue elle-même, en capitales et à la fin (« Mamadou Alpha BARRY »). « Mamadou Barry »
     *   reste vide : l'ordre des noms varie, on ne devine pas ({@see nomNotarial()}).
     *
     * @param  callable(string): mixed  $lire  valeur d'un suffixe d'identité
     * @return array<string, string>  les seuls suffixes à compléter
     */
    private static function completerIdentite(callable $lire): array
    {
        $texte = fn (string $suffixe) => is_scalar($v = $lire($suffixe)) ? trim((string) $v) : '';

        if ($texte('civilite') === 'Société' || in_array($texte('type_personne'), ['Personne morale', 'morale'], true)) {
            return [];
        }

        $ajouts = [];

        if ($texte('pays') === '' && ($texte('quartier') !== '' || $texte('commune') !== '')) {
            $ajouts['pays'] = 'République de Guinée';
        }

        $complet = $texte('prenom_nom') !== '' ? $texte('prenom_nom') : $texte('nom');
        if ($texte('nom_famille') === '' && $texte('prenoms') === ''
            && preg_match("/^(.*\p{Ll}\S*)\s+(\p{Lu}[\p{Lu}'’-]+(?:\s+\p{Lu}[\p{Lu}'’-]+)*)$/u", $complet, $m)) {
            $ajouts += ['prenoms' => $m[1], 'nom_famille' => $m[2]];
        }

        return $ajouts;
    }

    /**
     * Une date JJ/MM/AAAA rédigée comme l'étude l'écrit dans une comparution :
     * « quinze Février mille neuf cent quatre-vingt », « premier Mars deux mille ».
     * Distincte de `_lettres` (capitales), qui sert les formules de date d'acte.
     */
    public static function dateRedigee(string $jma): ?string
    {
        if (! preg_match('#^\d{2}/\d{2}/\d{4}$#', $jma)) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('d/m/Y', $jma);
        } catch (\Exception) {
            return null;
        }

        $jour = (int) $date->day;
        $minuscules = fn (float $n) => mb_strtolower(NombreEnLettres::convertir($n, ''), 'UTF-8');

        // L'année s'écrit sans le « s » final de vingt et cent : « mille neuf cent
        // quatre-vingt », comme dans les actes de l'étude (DNSV et statuts KOUMI). Le pluriel
        // de `convertir()` est juste pour un montant, pas pour un millésime. La règle est
        // déclarée dans `NombreEnLettres::millesime()` — elle valait ici seule, et les cinq
        // autres endroits qui écrivent une année rendaient « QUATRE-VINGTS » (2026-11-30).
        $annee = mb_strtolower(NombreEnLettres::millesime($date->year), 'UTF-8');

        return ($jour === 1 ? 'premier' : $minuscules($jour))
            . ' ' . self::MOIS[(int) $date->month]
            . ' ' . $annee;
    }

    /**
     * « 19 Novembre 2026 », « 06 Mars 1993 » : la date des en-têtes de lettre, des attestations
     * et du formulaire RCCM (modèles finaux du 2026-11-20). Accepte une date JJ/MM/AAAA ou un
     * objet date (la date de l'acte).
     */
    public static function dateCourte(string|\DateTimeInterface $date): ?string
    {
        if (is_string($date)) {
            if (! preg_match('#^\d{2}/\d{2}/\d{4}$#', $date)) {
                return null;
            }
            try {
                $date = Carbon::createFromFormat('d/m/Y', $date);
            } catch (\Exception) {
                return null;
            }
        }

        return sprintf('%02d %s %d', (int) $date->format('j'), self::MOIS[(int) $date->format('n')], (int) $date->format('Y'));
    }

    /**
     * Civilité longue et accords. Vide pour une civilité inconnue **ou** une société : une
     * personne morale n'est ni « née » ni « présente » au sens d'une comparution.
     *
     * @return array<string, string>
     */
    public static function personne(string $civilite): array
    {
        $civilite = trim($civilite);
        $feminin = in_array($civilite, self::FEMININ, true);

        if (! $feminin && ! in_array($civilite, self::MASCULIN, true)) {
            return [];
        }

        return [
            'civilite_longue' => self::CIVILITE_LONGUE[$civilite],
            'ne'              => $feminin ? 'Née' : 'Né',
            'accord'          => $feminin ? 'e' : '',
            'lequel'          => $feminin ? 'Laquelle' : 'Lequel',
            'il'              => $feminin ? 'Elle' : 'Il',
            // « la Présidente est investie » (statuts SAPHIR 360, 2026-12-10) : l'article devant une
            // fonction accordée, en minuscule — il ouvre rarement la phrase.
            'le'              => $feminin ? 'la' : 'le',
        ];
    }

    /**
     * L'objet social saisi, une activité par ligne (ou séparées par « ; »), sans puce ni
     * ponctuation finale — le gabarit apporte la puce et le « ; ».
     *
     * Mesuré le 2026-11-20 : les 28 objets sociaux en base tiennent tous sur une ligne ; ils
     * donnent donc une puce chacun, ce qui reste correct. Le découpage sert les saisies à venir.
     *
     * @return list<string>
     */
    private static function activites(mixed $objet): array
    {
        if (! is_string($objet) || trim($objet) === '') {
            return [];
        }

        $lignes = preg_split('/\r\n|\r|\n|;/u', $objet);
        $lignes = array_map(fn ($l) => rtrim(trim(preg_replace('/^[\s\-–—•*·]+/u', '', $l)), ' .;'), $lignes);

        return array_values(array_map(
            fn ($l) => mb_strtoupper(mb_substr($l, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($l, 1, null, 'UTF-8'),
            array_filter($lignes, fn ($l) => $l !== ''),
        ));
    }

    /**
     * « une (01) personne physique », « deux (02) personnes physiques et une (01) personne
     * morale » — la DNSV dit **qui** a souscrit le capital.
     *
     * `null` dès qu'un souscripteur est de nature inconnue : compter « deux personnes
     * physiques » quand l'une est peut-être une société serait affirmer ce qu'on ignore.
     *
     * @param  array<string, mixed>  $donnees
     */
    private static function souscripteurs(array $donnees): ?string
    {
        $liste = null;
        foreach (['associes', 'actionnaires'] as $bloc) {
            if (is_array($donnees[$bloc] ?? null) && $donnees[$bloc] !== []) {
                $liste = $donnees[$bloc];
                break;
            }
        }

        if ($liste === null) {
            // Associé unique (SARLU, SASU) : la section `pp`. Le champ « Nature » est récent —
            // les dossiers antérieurs ne l'ont pas, et l'associé unique y était forcément une
            // personne physique (`physiqueParDefaut`, voir PP_ASSOCIE_UNIQUE).
            if (empty($donnees['pp.prenom_nom']) && empty($donnees['pp.denomination'])) {
                return null;
            }
            $liste = [['type_personne' => $donnees['pp.type_personne'] ?? 'Personne physique']];
        }

        $compte = ['physique' => 0, 'morale' => 0];
        foreach ($liste as $item) {
            $nature = self::nature(is_array($item) ? $item : []);
            if ($nature === null) {
                return null;
            }
            $compte[$nature]++;
        }

        $morceaux = [];
        foreach ($compte as $nature => $n) {
            if ($n === 0) {
                continue;
            }
            $lettres = mb_strtolower(NombreEnLettres::convertir((float) $n, ''), 'UTF-8');
            $lettres = preg_replace('/\bun$/u', 'une', $lettres); // « personne » est féminin
            $morceaux[] = sprintf('%s (%02d) %s %s', $lettres, $n, $n > 1 ? 'personnes' : 'personne', $n > 1 ? "{$nature}s" : $nature);
        }

        return implode(' et ', $morceaux);
    }

    /** @param array<string, mixed> $item */
    private static function nature(array $item): ?string
    {
        return match (true) {
            ($item['type_personne'] ?? null) === 'Personne physique' => 'physique',
            ($item['type_personne'] ?? null) === 'Personne morale'   => 'morale',
            ($item['civilite'] ?? null) === 'Société'                => 'morale',
            in_array($item['civilite'] ?? null, [...self::FEMININ, ...self::MASCULIN], true) => 'physique',
            default => null,
        };
    }
}
