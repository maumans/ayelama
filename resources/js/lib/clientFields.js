// Pont entre une fiche Client (personne physique/morale réutilisable, table `clients`)
// et les champs texte libres du questionnaire (préfixés pp./ger./acq./loc./bq./liquidateur.,
// ou non préfixés dans les blocs répétables). ActesGeneratorService reste 100% générique
// clé/valeur (voir app/Services/ActesGeneratorService.php) : tant que ces fonctions déposent
// les bonnes clés dans `donnees`, la génération de documents fonctionne sans aucun changement
// côté backend.

import { isoDateToFR } from '@/lib/dates';

function adresseComposite(client) {
    return [client.quartier, client.commune, client.demeurant_ville].filter(Boolean).join(', ');
}

export { adresseComposite };

// Suffixes de champ dont la valeur provient de la fiche client. Quand un rôle est
// rattaché à une fiche, ces champs sont masqués dans le formulaire : la fiche est
// la source de vérité, les réafficher en saisie libre recréerait la double vérité
// que cette refonte supprime.
//
// Miroir de ClientProjectionService::SUFFIXES_* (PHP) — les deux doivent évoluer
// ensemble ; ClientProjectionTest verrouille la correspondance côté serveur.
const SUFFIXES_IDENTITE = new Set([
    'civilite', 'prenom_nom', 'nom', 'ne_a', 'date_naissance', 'nationalite',
    // Règle 4 du CR juillet 2026 : nom de famille et prénoms séparés, pour pouvoir mettre
    // le nom en capitales dans les actes. `prenom_nom` reste projeté (accessor côté PHP)
    // car les 63 modèles Word non normalisés l'utilisent encore.
    'nom_famille', 'prenoms', 'identite_notariale',
    'situation_matrimoniale', 'regime_matrimonial',
    'piece_type', 'piece_numero', 'cni', 'piece_delivree_le', 'piece_delivree_a', 'piece_expire_le',
    'denomination', 'forme', 'rccm', 'representant_legal', 'representant_nom', 'representant_qualite',
    'quartier', 'commune', 'demeurant_ville', 'ville',
    'siege_quartier', 'siege_commune', 'siege_ville', 'siege_pays', 'siege',
    'pays', 'telephone', 'email', 'adresse', 'domicile', 'type_personne',
]);

/**
 * Ce champ est-il une donnée d'identité (portée par la fiche client) ou une donnée
 * propre à l'acte (qui doit rester saisissable même quand un client est lié) ?
 *
 * Restent saisissables : parts_chiffres, actions_chiffres, apport_chiffres,
 * fonction (au conseil d'administration), qualite (du liquidateur dans cet acte),
 * et tous les bq.* de crédit — la même personne peut détenir 100 parts dans une
 * société et 5 dans une autre.
 */
/**
 * Suffixes dont la valeur est une date, et qui doivent donc entrer dans `donnees` au format
 * **JJ/MM/AAAA** (voir le contrat dans lib/dates.js).
 *
 * La fiche client vient de l'API, où une colonne castée est sérialisée en horodatage
 * (`1970-02-05T00:00:00.000000Z`). Recopiée telle quelle, cette valeur partait **dans l'acte
 * authentique** — et comme `ActesGeneratorService` ne dérive `${..._jma}` et `${..._lettres}` que
 * depuis une date française, ces deux balises restaient en outre non produites.
 *
 * La conversion vit dans les helpers `set()` ci-dessous plutôt qu'à chaque appel : un suffixe de
 * date ajouté ensuite est ainsi couvert sans qu'on y pense.
 */
const SUFFIXES_DATE = new Set(['date_naissance', 'piece_delivree_le', 'piece_expire_le']);

const valeurQuestionnaire = (suffixe, valeur) =>
    SUFFIXES_DATE.has(suffixe) ? (isoDateToFR(valeur) || valeur) : valeur;

/**
 * Sous-espaces d'une section de personne — aujourd'hui le seul est celui du représentant.
 *
 * Déclaré une fois, et retiré avant toute consultation de `SUFFIXES_IDENTITE` : ajouter les
 * seize `repr_*` au Set serait la même duplication, en plus petit et plus facile à laisser
 * diverger. Miroir de ClientProjectionService::PREFIXE_REPRESENTANT.
 */
const SOUS_PREFIXES_PERSONNE = ['repr_'];

/** Le sous-préfixe d'un champ, et le suffixe qui reste une fois celui-ci retiré. */
function decomposer(fieldId) {
    const brut = fieldId.includes('.') ? fieldId.split('.').slice(1).join('.') : fieldId;
    const sousPrefixe = SOUS_PREFIXES_PERSONNE.find(p => brut.startsWith(p)) ?? '';

    return { sousPrefixe, suffixe: brut.slice(sousPrefixe.length) };
}

export function estChampIdentite(fieldId) {
    return SUFFIXES_IDENTITE.has(decomposer(fieldId).suffixe);
}

/**
 * Les suffixes portés par une fiche client, exposés en lecture.
 *
 * Consommé par `tools/generer-balises-resolvables.mjs`, qui doit déclarer le sous-espace du
 * représentant (`${pp.repr_*}`) comme résolvable : la projection y écrit **plus** de clés que le
 * schéma n'en déclare de champs — `repr_nom`, `repr_adresse`, `repr_identite_notariale`… —
 * et `verifier-balises.php` les dirait sinon inconnues, laissant croire à l'étude qu'elles
 * n'existent pas.
 *
 * Aucune duplication nouvelle : ce Set est déjà le miroir JS assumé de
 * ClientProjectionService::SUFFIXES_*, et ClientProjectionTest verrouille la correspondance.
 */
export function suffixesIdentite() {
    return [...SUFFIXES_IDENTITE];
}

/**
 * De quelle personne ce champ décrit-il l'identité ?
 *
 * `'partie'` ou `'representant'`. Nécessaire parce que masquer les champs d'identité « dès qu'un
 * client est lié » ne peut plus se décider globalement : rattacher une fiche au **représenté** ne
 * doit pas masquer les champs du **représentant**, qui n'en a pas encore.
 */
export function personneDuChamp(fieldId) {
    return decomposer(fieldId).sousPrefixe === 'repr_' ? 'representant' : 'partie';
}

/**
 * Ce champ d'identité doit-il être **retiré de la saisie** ?
 *
 * Deux raisons, et une seule fonction : la règle était écrite à l'identique dans `Create.jsx`,
 * dans la modale de `Show.jsx`, dans `RepeatableGroup` et dans `blocantsEtape` — quatre copies
 * d'une même condition, c'est-à-dire quatre occasions de diverger. C'est exactement ainsi que
 * `checkbox_group`, la cascade géo et `readonly` n'ont été posés que d'un côté.
 *
 * 1. **Une fiche est liée** pour la personne que ce champ décrit. La fiche est la source de
 *    vérité ; rouvrir la saisie à côté recréerait la double vérité que la refonte supprime.
 *
 * 2. **Le champ appartient au sous-espace d'un représentant** (`repr_*`) — et alors il est masqué
 *    fiche ou pas, **sauf si l'étude a choisi « Saisir sans fiche client »**
 *    (`representantLibre`, 2026-12-29) : le bouton existait et n'ouvrait aucun champ, si bien
 *    qu'un gérant sans fiche n'avait ni naissance ni pièce à l'acte (VTE-2026-0012).
 *    ⚠️ Le masquage lui-même est la correction du 2026-12-10. Un mandataire ne se tape
 *    pas : il se **désigne**, par le sélecteur de fiche placé au bas de la section (« Reprenez une
 *    personne déjà dans ce dossier, cherchez sa fiche dans le répertoire, ou créez-la »).
 *    Jusqu'ici les seize champs d'identité du représentant s'affichaient en saisie libre tant
 *    qu'aucune fiche n'était désignée : l'étude les remplissait à la main, puis la désignation
 *    d'une fiche **écrasait tout ce qui venait d'être tapé**. Le CLAUDE.md portait déjà la règle
 *    — « le sous-espace `repr_*` doit rester masqué en saisie, sinon il est tapé puis écrasé » —
 *    mais le code ne l'appliquait qu'une fois la fiche liée, c'est-à-dire trop tard.
 *
 * Ce qui reste saisissable d'un représentant : ce qui ne décrit pas sa personne mais son **titre**
 * — « À quel titre », la forme et la date de la procuration, l'autorité qui l'a établie, sa
 * qualité. Aucun de ces suffixes n'est dans `SUFFIXES_IDENTITE`, ils traversent donc sans clause
 * particulière.
 *
 * @param {string} fieldId
 * @param {{partie?: ?object, representant?: ?object, representantLibre?: boolean}} fiches
 *        fiches liées, par personne, et le choix de saisir le représentant sans fiche
 */
export function identiteMasquee(fieldId, fiches = {}) {
    if (!estChampIdentite(fieldId)) return false;

    // Un représentant se désigne : sans fiche, ses champs ne s'ouvrent que sur choix explicite.
    if (decomposer(fieldId).sousPrefixe !== '') return !!fiches.representant || !fiches.representantLibre;

    return !!fiches[personneDuChamp(fieldId)];
}

/**
 * Le représentant d'une ligne de bloc est-il saisi sans fiche ?
 *
 * Le choix est porté par la ligne (`__saisieLibreRepr`). Une ligne enregistrée avant lui se
 * reconnaît à son représentant déjà au dossier, nommé, et sans fiche : la rouvrir sans montrer
 * cette saisie laisserait croire qu'elle est perdue.
 */
export function representantLibreDeLigne(item) {
    if (item?.representant_client) return false;

    // Enregistré en FormData, le choix revient en texte : « 0 » serait vrai.
    const choix = item?.__saisieLibreRepr;
    if (choix !== undefined && choix !== null) return choix === true || String(choix) === '1';

    return !!(item?.representant_partie_id && item?.repr_prenom_nom);
}

/**
 * Ce champ appartient-il au mécanisme de représentation ?
 *
 * La case, le motif, le sous-espace du représentant et les caractéristiques du titre. Sert au
 * formulaire client public, qui doit les exclure en bloc — voir getPublicIntakeFields().
 */
export function estChampRepresentation(fieldId) {
    const brut = fieldId.includes('.') ? fieldId.split('.').slice(1).join('.') : fieldId;

    return brut === 'est_represente'
        || brut === 'representation_motif'
        || SOUS_PREFIXES_PERSONNE.some(p => brut.startsWith(p));
}

// Remplit les champs d'un bloc scalaire préfixé (ex. prefix='pp' → pp.civilite, pp.prenom_nom…)
// à partir d'un client. Ne renseigne que les champs qui existent réellement dans ce bloc
// (fieldIds) et pour lesquels le client a une valeur — pas d'écrasement avec du vide, **sauf au
// remplacement** : voir l'avertissement ci-dessous.
/**
 * ⚠️ `remplacement` — ce que la **nouvelle** fiche ne porte pas doit disparaître.
 *
 * Par défaut, un suffixe vide sur la fiche n'écrase rien : c'est ce qui permet d'attacher une
 * fiche à une identité déjà saisie à la main sans perdre la frappe.
 *
 * Mais quand on **remplace** une personne par une autre, ce même silence garde les valeurs du
 * précédent. Mesuré le 2026-12-02, en reproduisant le cas à l'écran : associé unique rattaché à
 * une fiche neuve ne portant qu'un nom, l'acte aurait écrit « ZZTEST, né à Kissidougou le
 * 22/10/1985, CNI GN0012345 » — le lieu de naissance, la date et le **numéro de pièce d'identité**
 * de la personne d'avant, sous un autre nom. Rien ne le signalait : le champ est masqué par la
 * fiche, donc invisible, et le blocant « à compléter sur la fiche » ne pouvait pas se déclencher
 * puisque la valeur n'était pas vide — seulement fausse.
 *
 * Les six points de rattachement passent donc `remplacement: true` dès que le rôle changeait déjà
 * de titulaire. Le cas de la **reprojection** (`reappliquerFiche`, ClientProjectionService) ne
 * remplace personne : il n'y touche pas, et ne doit pas y toucher — vider là effacerait en masse
 * des données saisies il y a des mois, sur tous les dossiers liés, au premier enregistrement
 * d'une fiche.
 */
export function mapClientToPrefixedFields(client, prefix, fieldIds, sousPrefixe = '', { remplacement = false } = {}) {
    const idSet = new Set(fieldIds);
    const values = {};
    const set = (suffix, value) => {
        const id = `${prefix}.${sousPrefixe}${suffix}`;
        // ⚠️ `valeurQuestionnaire` reçoit le suffixe **nu**, pas la clé complète : elle
        // consulte SUFFIXES_DATE, où `repr_date_naissance` ne figure pas. Avec la clé
        // préfixée, la date repartirait en ISO dans un acte authentique — le défaut que
        // lib/dates.js documente en tête.
        if (!idSet.has(id)) return;

        const vide = value === null || value === undefined || value === '';

        if (vide) {
            // La fiche gouverne ce suffixe : au remplacement, son silence est une valeur.
            if (remplacement) values[id] = '';
            return;
        }

        values[id] = valeurQuestionnaire(suffix, value);
    };

    if (client.type === 'physique') {
        set('civilite', client.civilite);
        set('prenom_nom', client.prenom_nom);
        set('nom', client.prenom_nom);
        // Règle 4 : nom de famille en capitales, prénoms à part. Le serveur projette les
        // mêmes suffixes (ClientProjectionService) — ClientProjectionTest verrouille
        // l'équivalence entre les deux.
        set('nom_famille', (client.nom_famille ?? '').toUpperCase());
        set('prenoms', client.prenoms);
        set('identite_notariale', [(client.nom_famille ?? '').toUpperCase(), client.prenoms ?? ''].join(' ').trim());
        set('ne_a', client.ne_a);
        set('date_naissance', client.date_naissance);
        set('nationalite', client.nationalite);
        set('situation_matrimoniale', client.situation_matrimoniale);
        set('regime_matrimonial', client.regime_matrimonial);
        set('piece_type', client.piece_type);
        set('piece_numero', client.piece_numero);
        set('piece_delivree_le', client.piece_delivree_le);
        set('piece_delivree_a', client.piece_delivree_a);
        set('piece_expire_le', client.piece_expire_le);
    } else {
        set('civilite', 'Société');
        set('prenom_nom', client.denomination);
        set('nom', client.denomination);
        // Une personne morale n'a pas de nom de famille : la dénomination en tient lieu,
        // pour que ces suffixes ne restent pas en saisie libre si un schéma les contient.
        set('nom_famille', (client.denomination ?? '').toUpperCase());
        set('prenoms', '');
        set('identite_notariale', client.denomination);
        set('denomination', client.denomination);
        set('forme', client.forme);
        set('representant_nom', client.representant_legal);
        set('representant_legal', client.representant_legal);
        set('representant_qualite', client.representant_qualite);
        set('nationalite', client.pays);
        set('rccm', client.rccm);
    }

    // ⚠️ **La nature de la personne, projetée comme le reste de l'identité.**
    // `type_personne` figure dans SUFFIXES_IDENTITE — donc le champ « Nature » disparaît de
    // l'écran dès qu'une fiche est rattachée — mais cette fonction ne le produisait pas : le
    // champ était masqué **et vide**, le pire des deux mondes. `buildPartieFields()` le pose
    // bien (l. ~215) et `ClientProjectionService` aussi côté serveur, si bien que le dossier
    // enregistré était correct : seul le formulaire mentait, en réclamant « Fiche incomplète
    // pour cet acte — il manque : Nature » sur une fiche entièrement remplie.
    //
    // Le défaut était **invisible jusqu'au 2026-09-30** : `{prefixe}.type_personne` était rangé
    // dans la carte précédente, hors du groupe, donc `champsIdentiteManquants()` — qui ne
    // parcourt que `group.fields` — ne le voyait pas. Remettre le champ dans sa carte a
    // découvert le trou, il ne l'a pas créé.
    //
    // Mesuré : sur les 37 suffixes d'identité, trois n'étaient projetés pour **aucun** des deux
    // types (`type_personne`, `cni`, `domicile`) ; seul `type_personne` est `required` dans une
    // section liée à un rôle, donc seul il bloquait.
    set('type_personne', client.type === 'physique' ? 'Personne physique' : 'Personne morale');

    set('quartier', client.quartier);
    set('commune', client.commune);
    set('demeurant_ville', client.demeurant_ville);
    set('ville', client.demeurant_ville);
    set('siege_quartier', client.quartier);
    set('siege_commune', client.commune);
    set('siege_ville', client.demeurant_ville);
    set('siege_pays', client.pays);
    set('pays', client.pays);
    set('telephone', client.telephone);
    set('email', client.email);
    set('adresse', adresseComposite(client));
    set('siege', client.siege || adresseComposite(client));

    return values;
}

// Idem, mais pour un item de bloc répétable (associé, gérant, actionnaire…) dont les
// clés ne sont PAS préfixées (ex. { nom, nationalite, adresse, cni }). `remplacement` y a le
// même sens, et pour la même raison : changer le titulaire d'une ligne ne doit pas y laisser
// l'identité de celui d'avant.
export function mapClientToRepeatableItem(client, fieldIds, sousPrefixe = '', { remplacement = false } = {}) {
    const idSet = new Set(fieldIds);
    const item = {};
    const set = (suffixe, value) => {
        const id = `${sousPrefixe}${suffixe}`;
        // Même remarque que ci-dessus : le suffixe nu pour la conversion de date.
        if (!idSet.has(id)) return;

        const vide = value === null || value === undefined || value === '';

        if (vide) {
            // Même règle que ci-dessus : au remplacement, la nouvelle fiche gouverne.
            if (remplacement) item[id] = '';
            return;
        }

        item[id] = valeurQuestionnaire(suffixe, value);
    };

    const nom = client.type === 'physique' ? client.prenom_nom : client.denomination;
    const adresse = adresseComposite(client);

    set('nom', nom);
    set('prenom_nom', nom);
    // Seulement pour une société : une ligne de vente porte les deux noms, sous condition.
    set('denomination', client.type === 'physique' ? '' : client.denomination);
    set('civilite', client.type === 'physique' ? (client.civilite || '') : 'Société');
    set('type_personne', client.type === 'physique' ? 'Personne physique' : 'Personne morale');
    set('nationalite', client.type === 'physique' ? client.nationalite : client.pays);
    set('adresse', adresse);
    set('domicile', adresse);
    set('cni', client.type === 'physique' ? client.piece_numero : client.rccm);
    set('piece_numero', client.type === 'physique' ? client.piece_numero : client.rccm);
    set('piece_type', client.piece_type);
    set('forme', client.forme);
    set('rccm', client.rccm);
    set('representant_legal', client.representant_legal);
    set('representant_qualite', client.representant_qualite);
    set('situation_matrimoniale', client.situation_matrimoniale);
    set('regime_matrimonial', client.regime_matrimonial);
    set('quartier', client.quartier);
    set('commune', client.commune);
    set('demeurant_ville', client.demeurant_ville);
    set('siege_quartier', client.quartier);
    set('siege_commune', client.commune);
    set('siege_ville', client.demeurant_ville);
    set('siege_pays', client.pays);
    set('pays', client.pays);
    set('telephone', client.telephone);
    set('email', client.email);
    set('piece_delivree_le', client.piece_delivree_le);
    set('piece_delivree_a', client.piece_delivree_a);
    set('piece_expire_le', client.piece_expire_le);
    set('ne_a', client.ne_a);
    set('date_naissance', client.date_naissance);

    return item;
}

// Se base sur `client.type` quand il est fiable, mais se rabat toujours sur les
// champs réellement renseignés (physique ou morale) si `type` est absent/inattendu
// ou si les champs habituels du type déclaré sont vides — pour ne jamais afficher
// un client "lié" sans aucun nom visible, quelle qu'en soit la cause en amont.
export function clientDisplayName(client) {
    if (!client) return '';
    const nomPhysique = [client.civilite, client.prenom_nom].filter(Boolean).join(' ');
    const nomMorale = client.denomination || '';
    if (client.type === 'morale') return nomMorale || nomPhysique;
    if (client.type === 'physique') return nomPhysique || nomMorale;
    return nomPhysique || nomMorale;
}

export function clientSubtitle(client) {
    if (!client) return '';
    const subPhysique = [client.piece_numero, client.telephone].filter(Boolean).join(' · ');
    const subMorale = [client.forme, client.rccm].filter(Boolean).join(' · ');
    if (client.type === 'morale') return subMorale || subPhysique;
    if (client.type === 'physique') return subPhysique || subMorale;
    return subPhysique || subMorale;
}

// Miroir inverse de mapClientToPrefixedFields/mapClientToRepeatableItem : à partir
// des valeurs déjà soumises pour UN rôle (préfixées ex. pp.civilite, ou aplaties
// pour un item de bloc répétable ex. civilite), reconstruit un brouillon façon
// Client pour pré-remplir ModalNouveauClient lors du rattachement d'une Demande
// convertie en dossier (Demandes/Show.jsx). `roleValues` doit déjà être la portion
// aplatie/résolue pour ce rôle (voir getPublicIntakeFields) — pas le `donnees`
// complet du dossier. Retourne null si aucune donnée exploitable n'est trouvée.
export function buildClientDraftFromDonnees(roleValues, roleFields) {
    if (!roleFields?.length || !roleValues) return null;

    const hasPrefix = roleFields[0].id.includes('.');
    const prefix = hasPrefix ? roleFields[0].id.split('.')[0] : null;
    const get = (suffix) => {
        const key = hasPrefix ? `${prefix}.${suffix}` : suffix;
        const v = roleValues[key];
        return v === undefined || v === null || v === '' ? null : v;
    };

    // Seul ASSOCIE_SCHEMA a un vrai sélecteur "Personne physique/morale" — ailleurs,
    // la civilité "Société" est le seul indice disponible ; à défaut, on suppose
    // une personne physique (l'admin peut corriger le type dans la modale).
    const civilite = get('civilite');
    // Une section qui ne demande qu'une dénomination (société mère, banque) n'a ni l'un ni l'autre :
    // la demande d'une société proposait une fiche de personne, sans son nom.
    const isMorale = get('type_personne') === 'Personne morale' || civilite === 'Société'
        || (!!get('denomination') && !get('prenom_nom') && !get('nom'));

    let quartier = get('quartier') || get('siege_quartier');
    let commune = get('commune') || get('siege_commune');
    let demeurantVille = get('demeurant_ville') || get('siege_ville');
    if (!quartier && !commune && !demeurantVille) {
        // Schéma pas encore éclaté (adresse en texte libre) — tentative de découpage
        // sur la convention "Quartier, Commune, Ville" utilisée dans tous les placeholders.
        const adresseLibre = get('adresse') || get('domicile');
        if (adresseLibre) {
            const parts = adresseLibre.split(',').map(s => s.trim()).filter(Boolean);
            [quartier, commune, demeurantVille] = parts;
        }
    }

    const draft = {
        type: isMorale ? 'morale' : 'physique',
        civilite: isMorale ? '' : (civilite || ''),
        prenom_nom: isMorale ? '' : (get('prenom_nom') || get('nom') || ''),
        denomination: isMorale ? (get('denomination') || get('prenom_nom') || get('nom') || '') : '',
        ne_a: get('ne_a') || '',
        date_naissance: get('date_naissance') || '',
        nationalite: get('nationalite') || '',
        situation_matrimoniale: get('situation_matrimoniale') || '',
        regime_matrimonial: get('regime_matrimonial') || '',
        piece_type: get('piece_type') || '',
        piece_numero: get('piece_numero') || get('cni') || '',
        piece_delivree_le: get('piece_delivree_le') || '',
        piece_delivree_a: get('piece_delivree_a') || '',
        piece_expire_le: get('piece_expire_le') || '',
        forme: isMorale ? (get('forme') || '') : '',
        rccm: isMorale ? (get('rccm') || '') : '',
        representant_legal: isMorale ? (get('representant_legal') || get('representant_nom') || '') : '',
        representant_qualite: isMorale ? (get('representant_qualite') || '') : '',
        siege: isMorale ? (get('siege') || '') : '',
        quartier: quartier || '',
        commune: commune || '',
        demeurant_ville: demeurantVille || '',
        pays: get('pays') || get('siege_pays') || '',
        telephone: get('telephone') || '',
        email: get('email') || '',
    };

    const aDesDonnees = Object.entries(draft).some(([k, v]) => k !== 'type' && v);
    return aDesDonnees ? draft : null;
}

// Construit les champs "Partie" (nom, cni, telephone, adresse, email) à partir soit
// d'un client lié, soit des valeurs texte libres saisies dans le bloc.
export function buildPartieFields(client, fallbackValues, prefix) {
    if (client) {
        return {
            nom: clientDisplayName(client),
            cni: client.type === 'physique' ? client.piece_numero : client.rccm,
            telephone: client.telephone,
            adresse: client.siege || adresseComposite(client),
            email: client.email,
        };
    }
    const v = (suffix) => fallbackValues[`${prefix}.${suffix}`];
    return {
        nom: v('prenom_nom') || v('denomination') || v('nom') || '',
        cni: v('piece_numero') || v('rccm') || null,
        telephone: v('telephone') || null,
        adresse: v('adresse') || [v('quartier'), v('commune'), v('demeurant_ville')].filter(Boolean).join(', ')
            || [v('siege_quartier'), v('siege_commune'), v('siege_ville')].filter(Boolean).join(', ') || null,
        email: v('email') || null,
    };
}
