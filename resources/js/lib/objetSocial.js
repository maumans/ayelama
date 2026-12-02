/**
 * Découpage de l'objet social en activités — **miroir** de
 * `App\Support\VariantesRedaction::activites()`.
 *
 * Pourquoi un miroir plutôt qu'un appel au serveur : l'aperçu doit suivre la frappe, et un
 * aller-retour par caractère serait absurde. La duplication est donc assumée et **verrouillée**
 * par `ParitesObjetSocialTest`, qui compare les deux séparateurs.
 *
 * ⚠️ **La virgule ne sépare pas**, et ce n'est pas un oubli. L'objet de référence de l'étude
 * contient « La location, l'achat et la vente d'immeuble » — une seule activité, trois virgules.
 * En faire un séparateur découperait cette ligne en trois articles faux. Mesuré par ailleurs le
 * 2026-12-02 : les 28 objets sociaux en base sont écrits avec des virgules, donc rendus comme
 * **une** activité — c'est ce que l'étude a constaté. La réponse n'est pas d'ajouter la virgule
 * aux séparateurs, c'est de rendre la règle visible : une activité par ligne, et un aperçu qui
 * montre le résultat pendant la saisie.
 */

/** Séparateurs d'activités. Miroir du `preg_split` de `VariantesRedaction::activites()`. */
export const SEPARATEURS_ACTIVITES = '\\r\\n|\\r|\\n|;';

/** Puces et tirets de tête, que le clerc colle parfois depuis un autre document. */
const PUCES_DE_TETE = /^[\s\-–—•*·]+/u;

/**
 * @param {string} objet le texte saisi
 * @returns {string[]} une activité par entrée, nettoyée et capitalisée — comme dans l'acte
 */
export function decouperActivites(objet) {
    if (typeof objet !== 'string' || objet.trim() === '') return [];

    return objet
        .split(new RegExp(SEPARATEURS_ACTIVITES))
        .map((ligne) => ligne.replace(PUCES_DE_TETE, '').trim().replace(/[ .;]+$/u, ''))
        .filter((ligne) => ligne !== '')
        .map((ligne) => ligne.charAt(0).toUpperCase() + ligne.slice(1));
}
