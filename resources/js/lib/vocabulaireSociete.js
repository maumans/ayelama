// Le vocabulaire d'une société selon sa forme (2026-12-30) : une SA a des actions et des actionnaires,
// une SARL des parts et des associés.
//
// Le questionnaire de modification garde **une** liste d'options, dont la valeur enregistrée ne change
// pas (« Cession de parts sociales ») : `showIf`, les règles et les anciens dossiers la lisent. Seul ce
// qui s'affiche est adapté. Miroir de `App\Support\VocabulaireSociete` — ModificationSaSauSuccursaleTest compare.

export const FORMES_PAR_ACTIONS = ['SA', 'SAU', 'SAS', 'SASU'];
export const FORMES_A_ACTIONNAIRES = ['SA', 'SAU'];
export const FORME_SUCCURSALE = 'Succursale';

const ACTIONS = [
    ['de parts sociales', 'd’actions'],
    ['parts sociales', 'actions'],
    ['de parts', 'd’actions'],
    ['Parts', 'Actions'],
    ['parts', 'actions'],
    ['part', 'action'],
];

const ACTIONNAIRES = [
    ['associés', 'actionnaires'],
    ['associé', 'actionnaire'],
    ['Associés', 'Actionnaires'],
    ['Associé', 'Actionnaire'],
];

// Une SAU n'a pas d'assemblée : son actionnaire unique décide. Même motif que `VocabulaireSociete::PV_ASSEMBLEE`.
const PV_ASSEMBLEE = /Procès-verbal (?:de l'|d')assemblée(?: générale(?: (?:extraordinaire|ordinaire))?)?/gu;

// Le bloc « gérant » sert tous les changements de dirigeant : son intitulé suit la personne changée.
const PERSONNES = [
    ['Changement de président du conseil d’administration', 'président du conseil'],
    ['Changement d’administrateur général', 'administrateur général'],
    ['Changement d’administrateur', 'administrateur'],
    ['Changement de directeur général', 'directeur général'],
    ['Succursale — changement de représentant légal', 'représentant légal'],
];

const droite = (t) => String(t).replace(/’/g, "'");

function remplacer(texte, regles) {
    return regles.reduce(
        (t, [de, vers]) => t.replace(new RegExp(`(?<!\\p{L})${de}(?!\\p{L})`, 'gu'), droite(vers)),
        texte,
    );
}

/** Le mot qui désigne le dirigeant changé ; `null` tant que « gérant » convient. */
function personneChangee(forme, types) {
    const choisie = PERSONNES.find(([type]) => (types ?? []).some((t) => droite(t) === droite(type)));
    if (choisie) return choisie[1];
    if (forme === FORME_SUCCURSALE) return 'représentant légal';

    return FORMES_PAR_ACTIONS.includes(forme) ? 'dirigeant' : null;
}

/** Un texte d'écran dans les mots de cette forme. */
export function selonForme(texte, forme, types = []) {
    if (typeof texte !== 'string' || texte === '') return texte;

    let t = texte;
    if (FORMES_PAR_ACTIONS.includes(forme)) t = remplacer(t, ACTIONS);
    if (FORMES_A_ACTIONNAIRES.includes(forme)) t = remplacer(t, ACTIONNAIRES);
    if (forme === 'SAU') t = t.replace(PV_ASSEMBLEE, "Décision de l'actionnaire unique");

    const mot = personneChangee(forme, types);
    if (mot) {
        t = t.replace('Gérant / dirigeant', 'Dirigeant')
            .replace(/du gérant/g, /^[aeiouéè]/.test(mot) ? `de l'${mot}` : `du ${mot}`)
            .replace(/(?<!\p{L})gérant(?!\p{L})/gu, mot)
            .replace(/(?<!\p{L})Gérant(?!\p{L})/gu, mot[0].toUpperCase() + mot.slice(1));
    }

    return t;
}

/** Un champ de la modification, dit dans les mots de la forme — récursif pour les blocs répétables. */
export function champSelonForme(field, forme, types) {
    const dire = (t) => selonForme(t, forme, types);

    return {
        ...field,
        label: dire(field.label),
        ...(field.section ? { section: dire(field.section) } : {}),
        ...(field.note ? { note: dire(field.note) } : {}),
        ...(FORMES_PAR_ACTIONS.includes(forme) ? { unite: 'action' } : {}),
        ...(field.fields ? { fields: field.fields.map((f) => champSelonForme(f, forme, types)) } : {}),
    };
}

/**
 * Les options qu'une forme ne propose pas : les changements de gérant pour une SA, ceux d'une
 * succursale pour une société. La règle vient du serveur (`typesModification[].formes`). Une option
 * déjà cochée reste visible, pour qu'un ancien dossier puisse être relu et corrigé.
 */
export function optionsMasquees(typesModification, forme, selection = []) {
    if (!forme) return [];

    return (typesModification ?? [])
        .filter((t) => t.formes && !t.formes.includes(forme) && !(selection ?? []).includes(t.label))
        .map((t) => t.label);
}
