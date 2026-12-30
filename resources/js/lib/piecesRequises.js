// Quelles pièces justificatives une personne du dossier doit-elle fournir ?
//
// La règle est **servie par le serveur** (`Partie::reglesPiecesRequises()`, prop `piecesRequises`)
// et seulement *lue* ici. Ce module ne connaît aucun rôle, aucun nom de jeu, aucune catégorie :
// trois lectures de dictionnaire, zéro connaissance métier. C'est ce qui permet à
// `PiecesRequisesParRoleTest` d'affirmer qu'aucune règle n'est réécrite côté JavaScript.
//
// Pourquoi ce module existe : la règle était recopiée à quatre endroits — RepeatableGroup.jsx,
// Create.jsx, Show.jsx, plus la normalisation physique/morale de partiesPayload.js — et les
// quatre copies avaient divergé. Mesuré le 2026-09-24 :
//   • RepeatableGroup ne couvrait que 3 des 7 rôles : cédant, cessionnaire, souscripteur et
//     gérant entrant n'affichaient aucune pièce avant création, alors que le serveur les exige
//     ensuite et bloque la sortie d'Initialisation ;
//   • Create.jsx et Show.jsx portaient une liste blanche de sept rôles (bailleur, locataire,
//     vendeur, acheteur, liquidateur, créancier, débiteur) dont aucun n'a de jeu déclaré côté
//     PHP — la checklist y était donc toujours vide, sans que rien ne le dise ;
//   • `show()` ne passait même pas la prop, si bien qu'ajouter une personne depuis la modale
//     d'édition n'offrait jamais de déposer ses pièces.
//
// ⚠️ Ce module n'est pas couvert par le contrôle de zone morte temporelle de
// `ListesMatrimonialesTest`, qui ne lit que `questionnaires.js`. Déclarer avant d'utiliser.

/**
 * Le questionnaire dit « Personne morale », la base dit `morale`.
 *
 * Seul point de traduction entre les deux vocabulaires. Il en existait deux, et rien ne
 * garantissait qu'ils restent d'accord.
 *
 * @param {string|null|undefined} valeur
 * @returns {'physique'|'morale'}
 */
export function typePersonneCanonique(valeur) {
    return valeur === 'Personne morale' || valeur === 'morale' ? 'morale' : 'physique';
}

const cle = (v) => String(v ?? '').toLowerCase().replace(/\s+/g, ' ').trim();

/**
 * La ligne `rang` apporte-t-elle ce jeu pour les autres ? `designe` : la ligne cochée, à défaut la
 * première ; `memes` : la première de celles qui partagent ce champ. Règle servie (`parLigne`,
 * `Partie::PIECES_PAR_LIGNE`) ; le serveur laisse en plus une pièce déposée à qui la porte.
 */
function apportePourLesAutres({ designe, memes, sauf }, lignes, rang) {
    const nommees = lignes.map((l, i) => [l ?? {}, i]).filter(([l]) => cle(l.prenom_nom) !== '');
    if (memes) {
        const valeur = cle(lignes[rang]?.[memes]);
        return valeur !== '' && valeur !== cle(sauf) && nommees.find(([l]) => cle(l[memes]) === valeur)?.[1] === rang;
    }
    return (nommees.find(([l]) => l[designe] === true) ?? nommees[0])?.[1] === rang;
}

/**
 * Les pièces exigées d'une personne, d'après les règles servies par le serveur.
 *
 * Renvoie `{}` — et non une erreur — pour un rôle sans jeu déclaré : c'est le cas légitime
 * des rôles de `Partie::ROLES_SANS_PIECES`. Le garde-fou contre l'oubli n'est pas ici mais
 * dans `PiecesRequisesParRoleTest`, qui exige que tout rôle du schéma soit classé côté serveur,
 * dans un jeu ou dans « sans pièces ». Un module de lecture ne peut pas distinguer les deux.
 *
 * `motif` : la valeur du motif de représentation **du représenté** (`procuration`…), ou rien
 * s'il comparaît lui-même. Ajouté le 2026-11-16 (retour R06) : sans lui, l'assistant ne
 * demandait jamais la procuration d'une personne représentée, que le serveur exige pourtant
 * (`Partie::piecesRequisesDefinition()`). Même composition que là-bas — jeu de base, moins ce
 * que le motif retire, plus le jeu de son titre — et `PiecesRequisesParRoleTest` la rejoue.
 *
 * @param {{jeux?: object, parRole?: object, moraleParRole?: object, parMotif?: object}} regles  prop `piecesRequises`
 * `donnees` : les réponses du questionnaire, quand une pièce en dépend (2026-12-24, le PV d'une
 * société mère que l'étude rédige elle-même) — règle servie, `Partie::piecesSelonQuestionnaire()`.
 *
 * `typeActe` : le code du type d'acte, quand il ajoute des pièces au rôle — le titre foncier du bien
 * vendu (module Vente, lot 3). Règle servie, `Partie::PIECES_PAR_TYPE_ACTE`.
 *
 * `lignes` et `rang` : le bloc où figure la personne, quand une seule ligne apporte une pièce pour
 * toutes — le jugement d'hérédité (vente par des héritiers).
 *
 * @param {{role?: string, typePersonne?: string, motif?: string, donnees?: object, typeActe?: string, lignes?: object[], rang?: number}} personne
 * @returns {Record<string, string>} catégorie → libellé
 */
export function piecesRequisesPour(regles, { role, typePersonne, motif, donnees, typeActe, lignes = [], rang } = {}) {
    if (!regles || !role) return {};

    const jeu = (typePersonneCanonique(typePersonne) === 'morale'
        ? regles.moraleParRole?.[role]
        : null) ?? regles.parRole?.[role];

    const jeuDuBien = regles.parTypeActe?.[typeActe]?.[role];
    const pieces = {
        ...(jeu ? (regles.jeux?.[jeu] ?? {}) : {}),
        ...(jeuDuBien ? (regles.jeux?.[jeuDuBien] ?? {}) : {}),
    };

    for (const regle of regles.parLigne?.[typeActe]?.[role] ?? []) {
        if (apportePourLesAutres(regle, lignes, rang)) Object.assign(pieces, regles.jeux?.[regle.jeu]);
    }

    for (const { champ, valeur, retire, sauf } of regles.selonQuestionnaire?.[role] ?? []) {
        // `sauf` : la règle s'applique tant que la réponse n'est **pas** celle-là.
        if ((donnees?.[champ] === valeur) !== !!sauf) for (const categorie of retire) delete pieces[categorie];
    }

    const regleMotif = motif ? regles.parMotif?.[motif] : null;
    if (!regleMotif) return pieces;

    for (const categorie of regleMotif.retire ?? []) delete pieces[categorie];

    return { ...pieces, ...(regleMotif.ajoute ? (regles.jeux?.[regleMotif.ajoute] ?? {}) : {}) };
}

/**
 * Les pièces du **représentant** d'une personne : celles de son rôle, servi par le serveur.
 *
 * @param {object} regles  prop `piecesRequises`
 * @param {?string} typePersonne
 */
export function piecesDuRepresentant(regles, typePersonne) {
    return piecesRequisesPour(regles, { role: regles?.roleRepresentant, typePersonne });
}
