// Vente de biens meubles : la quantité d'un article s'écrit « UNE (01) » dans l'acte.
//
// La quantité en lettres est **proposée** au masculin et reste modifiable : « UN » ou « UNE »
// dépend du bien, que rien ici ne connaît. Elle n'est refaite que si la quantité change.

const UNITES = ['zéro', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix', 'onze', 'douze',
    'treize', 'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf'];
const DIZAINES = { 2: 'vingt', 3: 'trente', 4: 'quarante', 5: 'cinquante', 6: 'soixante', 8: 'quatre-vingt' };

function moinsDeCent(n) {
    if (n < 20) return UNITES[n];
    let dizaine = Math.floor(n / 10);
    let reste = n % 10;
    if (dizaine === 7 || dizaine === 9) { dizaine -= 1; reste += 10; }
    const mot = DIZAINES[dizaine];
    if (reste === 0) return dizaine === 8 ? 'quatre-vingts' : mot;
    if ((reste === 1 || reste === 11) && dizaine !== 8) return `${mot} et ${UNITES[reste]}`;
    return `${mot}-${UNITES[reste]}`;
}

/** 1 à 999 en toutes lettres, en capitales. Au-delà, rien : l'étude l'écrit elle-même. */
export function quantiteEnLettres(quantite) {
    const n = Number(quantite);
    if (!Number.isInteger(n) || n < 1 || n > 999) return '';
    const centaines = Math.floor(n / 100);
    const reste = n % 100;
    const cent = centaines === 0 ? '' : `${centaines > 1 ? `${UNITES[centaines]} ` : ''}cent${centaines > 1 && reste === 0 ? 's' : ''}`;

    return [cent, reste > 0 ? moinsDeCent(reste) : ''].filter(Boolean).join(' ').toUpperCase();
}

/**
 * Ce qu'une saisie entraîne sur le reste de sa ligne. `genre` vient du schéma (`completer`) : un
 * bloc qui n'en déclare pas est rendu tel quel.
 */
export function completerLigne(genre, ligne, champModifie) {
    if (genre !== 'article' || champModifie !== 'quantite') return ligne;
    const chiffres = String(ligne.quantite ?? '').replace(/\D/g, '').slice(0, 3);
    // « 1 » devient « 01 », « 012 » devient « 12 » : deux chiffres au moins, comme dans l'acte.
    const quantite = chiffres.replace(/^0+(?=\d)/, '').padStart(chiffres ? 2 : 0, '0');

    return { ...ligne, quantite, quantite_lettres: quantiteEnLettres(quantite) };
}
