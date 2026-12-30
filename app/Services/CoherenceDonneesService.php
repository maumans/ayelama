<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/**
 * Cohérence des dates d'un questionnaire, côté serveur.
 *
 * `questionnaires.donnees` était validé `['required', 'array']` : **toute** la validation du
 * questionnaire vivait dans le navigateur. Un appel direct, un import, ou simplement un écran dont
 * les contrôles avaient été oubliés (c'est arrivé quatre fois) laissait entrer une pièce expirant
 * avant d'avoir été délivrée ou une naissance dans le futur — et l'acte authentique le reprenait.
 *
 * ⚠️ **Ce service ne vérifie pas les champs obligatoires, et c'est délibéré.** La visibilité d'un
 * champ dépend des `showIf` du schéma, qui vit en JavaScript ([décision #33](devbook.md)) : l'exiger
 * ici imposerait de dupliquer ce schéma en PHP, donc de le faire diverger. La cohérence **entre deux
 * dates**, elle, ne demande aucune connaissance du schéma — d'où ce périmètre.
 *
 * ⚠️ **Ne s'applique pas aux brouillons** : un brouillon est un formulaire en cours de saisie
 * ([décision #34](devbook.md)), il doit rester enregistrable incomplet et incohérent.
 *
 * Miroir de `PAIRES_DATES` et `CONTRAINTES_DATES` dans `resources/js/data/questionnaires.js` —
 * `CoherenceDonneesTest` verrouille la correspondance.
 */
class CoherenceDonneesService
{
    /**
     * Groupes d'état civil — naissance, délivrance et expiration d'une même personne.
     *
     * Le dernier groupe est **sans préfixe** : c'est celui des blocs répétables (associés, gérants,
     * souscripteurs), appliqué à chaque entrée du bloc.
     *
     * @var list<array{naissance: string, delivree: ?string, expire: ?string}>
     */
    public const GROUPES_DATES = [
        ['naissance' => 'pp.date_naissance',             'delivree' => 'pp.piece_delivree_le',             'expire' => 'pp.piece_expire_le'],
        ['naissance' => 'ger.date_naissance',            'delivree' => 'ger.piece_delivree_le',            'expire' => 'ger.piece_expire_le'],
        ['naissance' => 'acq.date_naissance',            'delivree' => 'acq.piece_delivree_le',            'expire' => 'acq.piece_expire_le'],
        ['naissance' => 'gerant_entrant.date_naissance', 'delivree' => 'gerant_entrant.piece_delivree_le', 'expire' => 'gerant_entrant.piece_expire_le'],
        ['naissance' => 'liquidateur.date_naissance', 'delivree' => 'liquidateur.piece_delivree_le', 'expire' => 'liquidateur.piece_expire_le'],
        ['naissance' => 'requerant.date_naissance', 'delivree' => 'requerant.piece_delivree_le', 'expire' => 'requerant.piece_expire_le'],
        ['naissance' => 'date_naissance',                'delivree' => 'piece_delivree_le',                'expire' => 'piece_expire_le'],
        ['naissance' => 'soc.president_date_naissance',  'delivree' => null,                               'expire' => null],
        // Sous-espace du représentant (2026-09-24). Sa pièce d'identité mérite les mêmes
        // contrôles que celle des parties : c'est elle qui l'identifie au moment où il signe.
        // Ordre et contenu calqués sur PREFIXES_REPRESENTATION dans questionnaires.js, d'où
        // ces entrées sont **générées** côté JS — CoherenceDonneesTest verrouille l'égalité.
        ['naissance' => 'pp.repr_date_naissance',   'delivree' => 'pp.repr_piece_delivree_le',   'expire' => 'pp.repr_piece_expire_le'],
        ['naissance' => 'ger.repr_date_naissance',  'delivree' => 'ger.repr_piece_delivree_le',  'expire' => 'ger.repr_piece_expire_le'],
        ['naissance' => 'acq.repr_date_naissance',  'delivree' => 'acq.repr_piece_delivree_le',  'expire' => 'acq.repr_piece_expire_le'],
        ['naissance' => 'loc.repr_date_naissance',  'delivree' => 'loc.repr_piece_delivree_le',  'expire' => 'loc.repr_piece_expire_le'],
        ['naissance' => 'repr_date_naissance',      'delivree' => 'repr_piece_delivree_le',      'expire' => 'repr_piece_expire_le'],
    ];

    /**
     * Dates isolées dont on peut affirmer une borne, **et elles seules**.
     *
     * Ce qui n'y figure pas est délibéré : `bail.date_prise_effet` et
     * `modif.augmentation_date_versement` sont légitimement futures ; `hypotheque.date_acte`,
     * `modif.date_cession` et `gerant_sortant.date_cessation` restent libres faute de savoir quelle
     * borne leur donner (`dissolution.date_assemblee` a été arbitrée le 2026-11-16, ci-dessous). Une contrainte inventée est pire qu'une absente.
     *
     * @var list<array{champ: string, genre: string, apres?: string, message: string}>
     */
    public const CONTRAINTES = [
        [
            'champ'   => 'soc.date_constitution',
            'genre'   => 'passee',
            'message' => 'La date de constitution ne peut pas être dans le futur.',
        ],
        [
            'champ'   => 'ag.date_effet',
            'genre'   => 'ordre',
            'apres'   => 'ag.date',
            'message' => "La date d'effet ne peut pas précéder l'assemblée qui l'a décidée.",
        ],
        // Retour R02, arbitré le 2026-11-16 : pas d'assemblée avant la constitution ; une date
        // future reste permise (l'étude prépare des PV à l'avance). Miroir de CONTRAINTES_DATES.
        [
            'champ'   => 'ag.date',
            'genre'   => 'ordre',
            'apres'   => 'soc.date_constitution',
            'message' => "L'assemblée ne peut pas précéder la constitution de la société.",
        ],
        [
            'champ'   => 'dissolution.date_assemblee',
            'genre'   => 'ordre',
            'apres'   => 'soc.date_constitution',
            'message' => "L'assemblée ne peut pas précéder la constitution de la société.",
        ],
        [
            'champ'   => 'cloture.date_assemblee',
            'genre'   => 'ordre',
            'apres'   => 'soc.date_constitution',
            'message' => "L'assemblée ne peut pas précéder la constitution de la société.",
        ],
        [
            'champ'   => 'bien.preavis_fin',
            'genre'   => 'ordre',
            'apres'   => 'bien.preavis_debut',
            'message' => 'La fin du préavis ne peut pas précéder son début.',
        ],
        [
            'champ'   => 'vente.date_acte',
            'genre'   => 'ordre',
            'apres'   => 'pvf.date',
            'message' => "L'acte ne peut pas précéder le procès-verbal du conseil de famille.",
        ],
    ];

    /**
     * Plafonds numériques — un champ ne peut dépasser un autre (retour R03, 2026-11-16).
     * Miroir de `PLAFONDS` dans questionnaires.js.
     *
     * @var list<array{champ: string, plafond: string, message: string}>
     */
    public const PLAFONDS = [
        [
            'champ'   => 'ag.parts_representees',
            'plafond' => 'soc.nombre_parts',
            'message' => 'Les parts présentes ou représentées ne peuvent dépasser le nombre de parts de la société.',
        ],
        // SA (2026-12-11) : on ne libère pas plus que le capital souscrit.
        [
            'champ'   => 'soc.capital_libere_chiffres',
            'plafond' => 'soc.capital_chiffres',
            'message' => 'Le capital libéré ne peut pas dépasser le capital social.',
        ],
    ];

    /**
     * Planchers — un champ ne peut descendre sous une fraction d'un autre (2026-12-11).
     *
     * « Libérées d'un quart au moins » : article 9 des statuts SA de l'étude (PETROSIM) et son
     * questionnaire SA. Écrit dans ses actes, pas inventé. Miroir de `PLANCHERS` dans
     * questionnaires.js, verrouillé par `QuestionnaireSaTest`.
     *
     * @var list<array{champ: string, base: string, fraction: float, message: string}>
     */
    public const PLANCHERS = [
        [
            'champ'    => 'soc.capital_libere_chiffres',
            'base'     => 'soc.capital_chiffres',
            'fraction' => 0.25,
            'message'  => 'Le capital doit être libéré du quart au moins à la constitution.',
        ],
    ];

    /**
     * Sommes qui doivent tomber juste : un bloc répétable doit totaliser une valeur connue.
     *
     * Recensement du 2026-12-02, signalé par l'étude sur une carte d'associés — deux associés
     * à 100 parts chacun pour un capital divisé en 100 parts, et rien ne le disait. Le mécanisme
     * des plafonds existait depuis le 2026-11-16 et ne servait qu'**une seule fois**.
     *
     * `total` désigne soit un champ du questionnaire, soit un autre bloc : une cession se
     * compare à elle-même, les parts acquises aux parts cédées.
     *
     * ⚠️ **Mesuré avant d'être rendu bloquant**, parce qu'un refus rétroactif enferme l'étude
     * hors de ses propres dossiers. Sur les questionnaires existants : la répartition des parts
     * tombe juste 2 fois sur 2, la cession et les actions n'ont aucun cas, et les souscriptions
     * portent **2 écarts sur 3** — dont un seul dossier encore modifiable (SOC-2026-0024,
     * 50 parts souscrites pour 100 créées), un désaccord arithmétique réel. Les deux appelants
     * de ce service sont des enregistrements délibérés du clerc ; la reprojection d'une fiche
     * n'y passe pas, et ne peut donc pas échouer sur un dossier tiers.
     *
     * Une somme ne se compare que si **les deux termes existent** : une saisie en cours n'est
     * pas une erreur. Miroir de `SOMMES` dans questionnaires.js, verrouillé par
     * `CoherenceDonneesTest`.
     *
     * @var list<array{bloc: string, champ: string, total: string|array{bloc: string, champ: string}, message: string}>
     */
    public const SOMMES = [
        [
            'bloc'    => 'associes',
            'champ'   => 'parts_chiffres',
            'total'   => 'soc.nombre_parts',
            'message' => 'Les parts réparties entre les associés doivent totaliser le nombre de parts de la société.',
        ],
        [
            'bloc'    => 'actionnaires',
            'champ'   => 'actions_chiffres',
            'total'   => 'soc.nombre_actions',
            'message' => "Les actions réparties entre les actionnaires doivent totaliser le nombre d'actions de la société.",
        ],
        [
            // SA (2026-12-11) : versé ligne à ligne (bulletins, liste) = total de la DNS.
            'bloc'    => 'actionnaires',
            'champ'   => 'libere_chiffres',
            'total'   => 'soc.capital_libere_chiffres',
            'message' => 'Les montants versés par les actionnaires doivent totaliser le capital libéré.',
        ],
        [
            'bloc'    => 'modif.souscripteurs',
            'champ'   => 'parts_souscrites',
            'total'   => 'modif.augmentation_parts_nouvelles',
            'message' => "Les parts souscrites doivent totaliser les parts nouvelles créées par l'augmentation.",
        ],
        [
            // Mesuré le 2026-12-03 : 1 écart sur 3, dans un dossier déjà en Formalités — dont le
            // questionnaire n'est plus modifiable. Personne n'est donc enfermé par ce contrôle.
            'bloc'    => 'modif.souscripteurs',
            'champ'   => 'montant_souscrit',
            'total'   => 'modif.augmentation_montant',
            'message' => "Les montants souscrits doivent totaliser le montant de l'augmentation.",
        ],
        [
            'bloc'    => 'modif.cessionnaires',
            'champ'   => 'parts_acquises',
            'total'   => ['bloc' => 'modif.cedants', 'champ' => 'parts_cedees'],
            'message' => 'Les parts acquises par les cessionnaires doivent égaler les parts cédées.',
        ],
        [
            // Échéancier d'une vente (module Vente, lot 3).
            'bloc'    => 'echeancier',
            'champ'   => 'montant_chiffres',
            'total'   => 'bien.prix_vente_chiffres',
            'message' => 'La somme des versements doit être égale au prix de vente.',
        ],
    ];

    /**
     * Effectifs plafonnés : au plus `max` lignes d'un bloc portant `valeur`.
     *
     * Deux lignes « Président » dans les dirigeants d'une SAS donneraient des statuts nommant deux
     * présidents. Compter ne demande aucune connaissance du schéma, d'où sa place ici ; le
     * **minimum** (« désignez le Président ») est une obligation de saisie et reste au schéma.
     * Miroir de `EFFECTIFS` dans questionnaires.js, verrouillé par `CoherenceDonneesTest`.
     *
     * @var list<array{bloc: string, champ: string, valeur: string, max: int, message: string}>
     */
    public const EFFECTIFS = [
        [
            'bloc'    => 'dirigeants',
            'champ'   => 'fonction',
            'valeur'  => 'Président',
            'max'     => 1,
            'message' => "Une société n'a qu'un Président.",
        ],
        [
            'bloc'    => 'administrateurs',
            'champ'   => 'fonction',
            'valeur'  => \App\Models\Partie::FONCTION_PCA,
            'max'     => 1,
            'message' => "Le conseil n'a qu'un Président.",
        ],
        [
            'bloc'    => 'administrateurs_generaux',
            'champ'   => 'fonction',
            'valeur'  => \App\Models\Partie::FONCTION_ADMINISTRATEUR_GENERAL,
            'max'     => 1,
            'message' => "Une société n'a qu'un Administrateur Général.",
        ],
    ];

    /**
     * Le total d'un champ sur les lignes d'un bloc répétable.
     *
     * `null` quand aucune ligne ne le renseigne : zéro dirait « rien n'est réparti », ce qui
     * n'est pas la même chose que « personne n'a encore saisi ».
     *
     * @param array<string, mixed> $donnees
     */
    public function sommeDuBloc(array $donnees, string $bloc, string $champ): ?float
    {
        $lignes = $donnees[$bloc] ?? null;

        if (!is_array($lignes)) {
            return null;
        }

        $total = null;

        foreach ($lignes as $ligne) {
            if (!is_array($ligne)) {
                continue;
            }

            $valeur = $this->nombre($ligne[$champ] ?? null);

            if ($valeur !== null) {
                $total = ($total ?? 0) + $valeur;
            }
        }

        return $total;
    }

    /** Un nombre saisi (« 1 000 », « 100 ») ou null — miroir de `nombre()` dans blocantsEtape.js. */
    private function nombre(mixed $valeur): ?float
    {
        if ($valeur === null || $valeur === '' || is_array($valeur)) {
            return null;
        }

        $texte = str_replace(',', '.', preg_replace('/[\s\x{202F}\x{00A0}]/u', '', (string) $valeur));

        return is_numeric($texte) ? (float) $texte : null;
    }

    /**
     * Incohérences trouvées, sous la forme attendue par `ValidationException`.
     *
     * @param  array<string, mixed> $donnees
     * @return array<string, string> clé de champ (préfixée `donnees.` pour la réponse 422) → message
     */
    public function erreurs(array $donnees): array
    {
        $erreurs = [];

        foreach (self::GROUPES_DATES as $groupe) {
            // Le groupe sans préfixe s'applique **dans** les blocs répétables, pas à la racine.
            if (!str_contains($groupe['naissance'], '.')) {
                continue;
            }

            $erreurs += $this->erreursDuGroupe($donnees, $groupe, '');
        }

        // Blocs répétables : chaque entrée porte les champs sans préfixe.
        $sansPrefixe = collect(self::GROUPES_DATES)->firstWhere(fn (array $g) => !str_contains($g['naissance'], '.'));

        foreach ($donnees as $cle => $valeur) {
            if (!is_array($valeur) || !array_is_list($valeur)) {
                continue;
            }

            foreach ($valeur as $index => $entree) {
                if (is_array($entree) && $sansPrefixe) {
                    $erreurs += $this->erreursDuGroupe($entree, $sansPrefixe, "{$cle}.{$index}.");
                }
            }
        }

        foreach (self::CONTRAINTES as $contrainte) {
            $message = $contrainte['genre'] === 'passee'
                ? $this->siFuture($donnees[$contrainte['champ']] ?? null, $contrainte['message'])
                : $this->siAnterieure(
                    $donnees[$contrainte['champ']] ?? null,
                    $donnees[$contrainte['apres']] ?? null,
                    $contrainte['message'],
                );

            if ($message !== null) {
                $erreurs["donnees.{$contrainte['champ']}"] = $message;
            }
        }

        foreach (self::PLAFONDS as $p) {
            $valeur = $this->nombre($donnees[$p['champ']] ?? null);
            $max    = $this->nombre($donnees[$p['plafond']] ?? null);

            if ($valeur !== null && $max !== null && $valeur > $max) {
                $erreurs["donnees.{$p['champ']}"] = $p['message'];
            }
        }

        foreach (self::PLANCHERS as $p) {
            $valeur    = $this->nombre($donnees[$p['champ']] ?? null);
            $reference = $this->nombre($donnees[$p['base']] ?? null);

            if ($valeur !== null && $reference !== null && $valeur < $reference * $p['fraction'] - 0.0001) {
                $erreurs["donnees.{$p['champ']}"] = $p['message'];
            }
        }

        foreach (self::SOMMES as $somme) {
            $total = $this->sommeDuBloc($donnees, $somme['bloc'], $somme['champ']);

            $attendu = is_array($somme['total'])
                ? $this->sommeDuBloc($donnees, $somme['total']['bloc'], $somme['total']['champ'])
                : $this->nombre($donnees[$somme['total']] ?? null);

            // Les deux termes, sinon rien : une saisie en cours n'est pas une erreur.
            if ($total === null || $attendu === null || abs($total - $attendu) < 0.0001) {
                continue;
            }

            // Les deux nombres dans le message : « ça ne tombe pas juste » sans dire de combien
            // oblige le clerc à tout recompter à la main.
            $erreurs["donnees.{$somme['bloc']}"] = sprintf(
                '%s (%s au lieu de %s).',
                rtrim($somme['message'], '.'),
                $this->lisible($total),
                $this->lisible($attendu),
            );
        }

        foreach (self::EFFECTIFS as $effectif) {
            $lignes = $donnees[$effectif['bloc']] ?? null;
            $nb = is_array($lignes)
                ? count(array_filter($lignes, fn ($l) => is_array($l) && ($l[$effectif['champ']] ?? null) === $effectif['valeur']))
                : 0;

            if ($nb > $effectif['max']) {
                $erreurs["donnees.{$effectif['bloc']}"] = sprintf(
                    '%s (%d lignes « %s »).', rtrim($effectif['message'], '.'), $nb, $effectif['valeur'],
                );
            }
        }

        return $erreurs;
    }

    /** Un total sans décimale inutile : « 100 » plutôt que « 100,00 ». */
    private function lisible(float $valeur): string
    {
        $texte = number_format($valeur, 2, ',', ' ');

        return str_contains($texte, ',') ? rtrim(rtrim($texte, '0'), ',') : $texte;
    }

    /**
     * Les quatre contrôles d'un groupe d'état civil.
     *
     * Chaque incohérence décrit une saisie **impossible**, jamais un simple avertissement : une pièce
     * expirée reste enregistrable — l'étude consigne la situation réelle du client — mais une pièce
     * délivrée avant la naissance de son porteur est une erreur de saisie.
     *
     * @param  array<string, mixed> $source
     * @param  array{naissance: string, delivree: ?string, expire: ?string} $groupe
     * @return array<string, string>
     */
    private function erreursDuGroupe(array $source, array $groupe, string $prefixeErreur): array
    {
        $erreurs = [];

        $naissance = $this->date($source[$groupe['naissance']] ?? null);
        $delivree  = $groupe['delivree'] ? $this->date($source[$groupe['delivree']] ?? null) : null;
        $expire    = $groupe['expire']   ? $this->date($source[$groupe['expire']]   ?? null) : null;

        $cle = fn (string $champ) => "donnees.{$prefixeErreur}{$champ}";

        if ($naissance && $naissance->startOfDay()->gte(Carbon::today())) {
            $erreurs[$cle($groupe['naissance'])] = 'La date de naissance ne peut pas être dans le futur.';
        }

        if ($naissance && $naissance->year < 1900) {
            $erreurs[$cle($groupe['naissance'])] = 'La date de naissance semble erronée (avant 1900).';
        }

        // L'année seule, quand le jour est inconnu (2026-12-30) : jugée comme la date.
        $champAnnee = str_replace('date_naissance', 'annee_naissance', $groupe['naissance']);
        $annee      = $source[$champAnnee] ?? null;
        if (! $naissance && is_scalar($annee) && filled($annee) && ((int) $annee < 1900 || (int) $annee > Carbon::today()->year)) {
            $erreurs[$cle($champAnnee)] = "L'année de naissance doit être comprise entre 1900 et cette année.";
        }

        if ($delivree && $delivree->startOfDay()->gt(Carbon::today())) {
            $erreurs[$cle($groupe['delivree'])] = "La pièce ne peut pas avoir été délivrée dans le futur.";
        }

        if ($naissance && $delivree && $delivree->lt($naissance)) {
            $erreurs[$cle($groupe['delivree'])] = "La pièce ne peut pas avoir été délivrée avant la naissance du titulaire.";
        }

        if ($delivree && $expire && $expire->lte($delivree)) {
            $erreurs[$cle($groupe['expire'])] = "L'expiration doit être postérieure à la délivrance.";
        }

        return $erreurs;
    }

    private function siFuture(mixed $valeur, string $message): ?string
    {
        $date = $this->date($valeur);

        return $date && $date->startOfDay()->gt(Carbon::today()) ? $message : null;
    }

    private function siAnterieure(mixed $valeur, mixed $reference, string $message): ?string
    {
        $date = $this->date($valeur);
        $ref  = $this->date($reference);

        return $date && $ref && $date->lt($ref) ? $message : null;
    }

    /**
     * Lit une date de questionnaire — `JJ/MM/AAAA`, le format de `donnees` (voir le contrat en tête
     * de `resources/js/lib/dates.js`). L'ISO est toléré, un import pouvant en porter.
     *
     * ⚠️ `Carbon::parse()` est proscrit ici : il lit `JJ/MM/AAAA` comme du **mois/jour américain** et
     * `01/04/1985` y devient le 4 janvier. C'est le défaut qui a inversé sept dates en base.
     */
    private function date(mixed $valeur): ?Carbon
    {
        if (!is_string($valeur) || trim($valeur) === '') {
            return null;
        }

        $valeur = trim($valeur);

        try {
            if (preg_match('#^\d{2}/\d{2}/\d{4}$#', $valeur)) {
                return Carbon::createFromFormat('d/m/Y', $valeur);
            }

            if (preg_match('#^(\d{4}-\d{2}-\d{2})#', $valeur, $p)) {
                return Carbon::createFromFormat('Y-m-d', $p[1]);
            }
        } catch (\Exception) {
            // Saisie illisible : ce n'est pas une incohérence entre dates, et l'inventer ici
            // masquerait le vrai problème. On laisse passer plutôt que de deviner.
        }

        return null;
    }
}
