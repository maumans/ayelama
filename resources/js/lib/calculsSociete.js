// ─────────────────────────────────────────────────────────────────────────────
// Les valeurs d'un questionnaire de société qui se déduisent des autres.
//
// ⚠️ **Ce module existe parce que ces calculs vivaient dans `Dossiers/Create.jsx`, et
// nulle part ailleurs.** Le dépôt rend le même questionnaire par **trois** moteurs — la
// création, la modale d'édition de `Dossiers/Show.jsx`, et le formulaire public
// `Intake/Show.jsx`. Un dossier corrigé depuis la modale ne recalculait donc pas son capital
// après modification : les statuts mis à jour, le procès-verbal et la DNSV pouvaient porter
// trois chiffres différents, et rien ne le signalait.
//
// C'est la famille de défauts que `CLAUDE.md` nomme en premier, et elle était déjà installée.
//
// Fonctions **pures**, sans React : les trois moteurs les appellent, et
// `tools/verifier-sections-questionnaire.mjs` les charge hors navigateur pour les vérifier.
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Lit un nombre saisi au questionnaire.
 *
 * Les montants arrivent avec des espaces de groupement — insécables compris, que `Number()`
 * ne sait pas lire — et parfois une virgule décimale. Même nettoyage que `EtatSocieteService::nombre()`
 * côté PHP, pour que les deux lisent « 25 000 000 » de la même façon.
 */
export function nombre(valeur) {
    if (valeur === null || valeur === undefined || valeur === '') return 0;
    if (typeof valeur === 'number') return Number.isFinite(valeur) ? valeur : 0;

    const nettoye = String(valeur)
        .replace(/[\s  ]/g, '')
        .replace(',', '.');

    const n = parseFloat(nettoye);

    return Number.isFinite(n) ? n : 0;
}

/**
 * Le capital après une augmentation ou une diminution.
 *
 * Il n'est **jamais** saisi : il se déduit du capital actuel de la société et du montant de
 * l'opération. Le laisser en saisie libre laisserait passer une incohérence entre les statuts
 * mis à jour, le procès-verbal et la DNSV — trois documents qui doivent porter le même chiffre.
 *
 * Rend un objet ne contenant **que** les clés à écrire : un montant nul ou absent ne produit
 * rien, plutôt qu'un zéro qui effacerait une valeur déjà posée.
 *
 * @param {Record<string, unknown>} valeurs
 * @returns {Record<string, string>}
 */
export function capitauxApresModification(valeurs = {}) {
    const capital = nombre(valeurs['soc.capital_chiffres']);

    if (capital <= 0) return {};

    const calculs = [
        ['modif.augmentation_montant', 'modif.augmentation_capital_apres', 1],
        ['modif.diminution_montant', 'modif.diminution_capital_apres', -1],
    ];

    const resultat = {};

    for (const [champMontant, champApres, signe] of calculs) {
        const montant = nombre(valeurs[champMontant]);

        if (montant <= 0) continue;

        resultat[champApres] = String(Math.round(capital + signe * montant));
    }

    return resultat;
}

/**
 * Les clés que `capitauxApresModification` produit — pour que l'appelant sache quoi surveiller.
 *
 * Évite de recopier la liste des dépendances d'un `useEffect` dans trois fichiers, et surtout
 * d'en oublier une dans l'un des trois.
 */
export const CHAMPS_SOURCES_CAPITAL = [
    'soc.capital_chiffres',
    'modif.augmentation_montant',
    'modif.diminution_montant',
];

/**
 * Les champs qui déterminent la valeur nominale — dépendances de l'effet qui l'applique.
 *
 * `soc.nombre_actions` et `soc.nombre_parts` y figurent tous deux : une SA compte en actions,
 * une SARL en parts, et le même calcul sert aux deux.
 */
export const CHAMPS_SOURCES_VALEUR_NOMINALE = [
    'soc.capital_chiffres',
    'soc.nombre_parts',
    'soc.nombre_actions',
];

/**
 * La valeur nominale d'une part (ou d'une action) : capital ÷ nombre de titres.
 *
 * ⚠️ **Ce n'est pas une donnée, c'est un quotient** — comme le pourcentage de répartition et le
 * capital après opération. Le calcul vivait en dur dans l'assistant de création, avec un `ref`
 * qui pistait le dernier champ touché pour décider du sens du calcul. Deux conséquences, mesurées
 * le 2026-12-02 : le champ est `readonly` dans les **six** questionnaires de création et
 * librement saisissable dans celui de **modification** — même champ, même formule, verrouillé
 * ici et pas là —, et la modale d'édition du questionnaire ne le recalculait jamais.
 *
 * Le sens unique suffit : le champ étant `readonly` partout dans le questionnaire, la branche
 * « l'utilisateur a modifié la valeur nominale, recalculer le capital » ne pouvait plus se
 * déclencher depuis l'écran. Elle est donc retirée plutôt que recopiée. La valeur nominale reste
 * saisissable là où elle se décide : sur la **fiche société**.
 *
 * ⚠️ **Rend un objet vide tant que les deux termes ne sont pas connus.** Écrire « 0 » sur un
 * capital pas encore saisi afficherait une valeur décidée là où rien ne l'est.
 *
 * @returns {Record<string, string>} les clés à écrire, ou `{}`
 */
/**
 * Combien de parts un montant crée (ou annule) **au pair** — une proposition, jamais une règle.
 *
 * Recensement du 2026-12-02, famille C. « Nombre de parts nouvelles » et « parts annulées » sont
 * saisis librement **à côté des deux chiffres qui les déterminent** (le montant de l'opération et
 * la valeur nominale), et rien ne confronte les trois : ils partent tels quels dans le
 * procès-verbal, les statuts mis à jour et la DNSV.
 *
 * ⚠️ **Proposé, pas verrouillé, et c'est délibéré.** Une émission peut se faire au-dessus du pair
 * — prime d'émission —, auquel cas le quotient est faux. Mesuré le 2026-12-03 sur les cinq
 * augmentations du registre : **3 ne tombent pas au pair**, dont une à un prix *inférieur* à la
 * valeur nominale, ce qu'aucune prime n'explique. La donnée ne dit donc pas si l'étude pratique
 * la prime ou si ces dossiers sont fautifs, et « une contrainte inventée est pire qu'une
 * contrainte absente » : on propose le calcul au pair, on laisse corriger, et `PrixUnitaire`
 * rend l'écart **visible** au lieu de le trancher.
 *
 * @returns {Record<string, string>} les clés à proposer, ou `{}`
 */
export function propositionsDeParts(valeurs = {}) {
    const nominale = nombre(valeurs['soc.valeur_nominale_chiffres']);

    if (nominale <= 0) return {};

    const propositions = {};

    for (const [montant, parts] of [
        ['modif.augmentation_montant', 'modif.augmentation_parts_nouvelles'],
        ['modif.diminution_montant', 'modif.diminution_parts_annulees'],
    ]) {
        const somme = nombre(valeurs[montant]);
        if (somme <= 0) continue;

        const compte = somme / nominale;

        // Un nombre de parts est entier : une division qui ne tombe pas juste ne se propose pas,
        // elle signale que l'opération ne se fait pas au pair. C'est `PrixUnitaire` qui le dira.
        if (Math.abs(compte - Math.round(compte)) > 0.0001) continue;

        propositions[parts] = String(Math.round(compte));
    }

    return propositions;
}

/**
 * Les trois valeurs s'accordent-elles ? `capital = titres × valeur nominale`.
 *
 * Rend `null` quand il n'y a rien à dire (un terme manque), et sinon un verdict motivé. Deux
 * désaccords de nature différente, et c'est la distinction qui est utile — mesurée le
 * 2026-12-02 sur les deux seules sociétés fautives du registre :
 *
 *   - `quotient` : la division tombe juste mais la fiche porte autre chose. **Guiges** :
 *     50 000 000 ÷ 40 parts = 1 250 000, la fiche dit 500 000. L'un des trois chiffres est
 *     faux, et le calcul propose lequel.
 *   - `indivisible` : la division **ne tombe pas juste**. **AlTech** : 75 000 000 ÷ 110 parts
 *     = 681 818,18…. Aucune valeur nominale entière ne peut satisfaire les deux autres : c'est
 *     le capital ou le nombre de parts qu'il faut reprendre, pas la valeur nominale.
 *
 * ⚠️ **Constat, jamais correction d'office.** La fiche est une référence que l'étude tient à
 * jour ; décider lequel des trois chiffres fait foi lui appartient. Écraser la valeur stockée
 * en silence réécrirait des fiches existantes au premier enregistrement — exactement ce qu'on
 * refuse ailleurs (décision #151).
 *
 * @returns {?{genre: 'quotient'|'indivisible', capital: number, titres: number,
 *             calculee: number, stockee: ?number}}
 */
export function desaccordValeurNominale({ capital, titres, valeurNominale } = {}) {
    const c = nombre(capital);
    const t = nombre(titres);

    if (c <= 0 || t <= 0) return null;

    const exact   = c / t;
    const arrondi = Math.round(exact);
    const stockee = nombre(valeurNominale);

    // La division ne tombe pas juste : les trois ne peuvent pas être vraies ensemble, quelle
    // que soit la valeur stockée. Le seuil absorbe le flottant, pas un écart réel.
    if (Math.abs(exact - arrondi) > 0.005) {
        return { genre: 'indivisible', capital: c, titres: t, calculee: exact, stockee: stockee || null };
    }

    if (!stockee || Math.abs(stockee - arrondi) < 0.5) return null;

    return { genre: 'quotient', capital: c, titres: t, calculee: arrondi, stockee };
}

export function valeurNominaleCalculee(valeurs = {}) {
    const capital = nombre(valeurs['soc.capital_chiffres']);

    // Une SA compte en actions. Le champ absent du schéma vaut 0 : on prend celui qui est posé.
    const titres = nombre(valeurs['soc.nombre_actions']) || nombre(valeurs['soc.nombre_parts']);

    if (capital <= 0 || titres <= 0) return {};

    return { 'soc.valeur_nominale_chiffres': String(Math.round(capital / titres)) };
}

/**
 * Le nombre de parts **après** l'opération — le dénominateur des pourcentages.
 *
 * Ce n'est pas `soc.nombre_parts` : une augmentation en crée, une diminution en annule. Prendre
 * le nombre actuel ferait afficher des pourcentages qui ne totalisent pas 100 % dès qu'il y a
 * création de parts, et le clerc chercherait l'erreur dans sa saisie.
 *
 * Miroir de ce que fait `EtatSocieteService::projete()` côté PHP, aux mêmes clés.
 */
export function partsProjetees(valeurs = {}) {
    const actuelles = nombre(valeurs['soc.nombre_parts']);
    const creees    = nombre(valeurs['modif.augmentation_parts_nouvelles']);
    const annulees  = nombre(valeurs['modif.diminution_parts_annulees']);

    return Math.max(0, actuelles + creees - annulees);
}

/**
 * Renseigne le pourcentage de chaque ligne de répartition.
 *
 * ⚠️ **Le pourcentage n'est pas une donnée, c'est un quotient.** Le laisser saisir permettait à
 * l'acte d'annoncer 60 % quand les parts en disaient 55 — deux chiffres qui partent dans les
 * statuts mis à jour et le procès-verbal, sans que rien ne les confronte.
 *
 * ⚠️ **Rend le tableau d'origine si rien ne change.** L'effet qui appelle cette fonction écrit
 * dans le tableau qu'il lit : sans égalité par référence, il boucle indéfiniment.
 *
 * Une ligne sans parts saisies reste vide — afficher « 0 % » sur une ligne qu'on vient
 * d'ajouter laisserait croire à une valeur décidée.
 */
export function pourcentagesRepartition(lignes, partsTotales) {
    if (!Array.isArray(lignes) || lignes.length === 0) return lignes;

    let change = false;

    const suivant = lignes.map(ligne => {
        const parts = ligne?.parts_chiffres;
        const vide  = parts === '' || parts === null || parts === undefined;

        const voulu = vide || partsTotales <= 0
            ? ''
            : String(Math.round((nombre(parts) * 100 / partsTotales) * 100) / 100);

        if ((ligne?.pourcentage ?? '') === voulu) return ligne;

        change = true;

        return { ...ligne, pourcentage: voulu };
    });

    return change ? suivant : lignes;
}

/**
 * Applique un calcul à un jeu de valeurs, sans rien réécrire d'identique.
 *
 * ⚠️ La garde « ne rendre un nouvel objet que si quelque chose change » n'est pas une
 * optimisation : sans elle, un `setState` dans un `useEffect` qui dépend de ce même état
 * boucle indéfiniment.
 *
 * @returns {Record<string, unknown>} le même objet si rien ne bouge — l'appelant peut donc
 *                                    comparer par référence.
 */
export function appliquerCalculs(valeurs, calculees) {
    let change = false;
    const suivant = { ...valeurs };

    for (const [cle, valeur] of Object.entries(calculees)) {
        if (suivant[cle] !== valeur) {
            suivant[cle] = valeur;
            change = true;
        }
    }

    return change ? suivant : valeurs;
}
