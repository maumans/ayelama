// La vente par des héritiers : ce qui relie les lignes du formulaire entre elles.
//
// Un héritier désigne sa branche et l'héritier qui le représente **par leur nom** : c'est ce que
// l'étude lit à l'écran. Un nom n'étant pas une clé, tout ce qui le rendrait ambigu ou perdu est
// énuméré ici, et refusé de nouveau à la certification par `App\Support\SuccessionVente::anomalies()`,
// qui dit les mêmes choses (parité : `VenteHeritiersFormulaireTest`).

import { HERITIER_DIRECT, NATURE_HERITIERS, REPRESENTANT_HERITIER } from '@/data/questionnaires';

export const cleNom = (nom) => String(nom ?? '').toLowerCase().replace(/\s+/g, ' ').trim();

const lignes = (v) => (Array.isArray(v) ? v : []).map(l => l ?? {});
const uniques = (noms) => [...new Map(noms.filter(n => cleNom(n) !== '').map(n => [cleNom(n), String(n).trim()])).values()];

export const estVenteParHeritiers = (valeurs) => valeurs?.['pp.type_personne'] === NATURE_HERITIERS;

/** « Héritier direct », puis les branches déjà créées. */
export function branchesSuccession({ formValues = {} } = {}) {
    return [HERITIER_DIRECT, ...uniques(lignes(formValues['succ.branches']).map(b => b.nom))].map((n, i) => ({
        valeur: n, label: i === 0 ? n : `Branche : héritiers de ${n}`,
    }));
}

export function heritiersSuccession({ formValues = {} } = {}) {
    return uniques(lignes(formValues['succ.heritiers']).map(h => h.prenom_nom)).map(n => ({ valeur: n, label: n }));
}

/** Cet héritier est-il représenté par un autre héritier du bloc, et non par un tiers ? */
export const representeParUnHeritier = (ligne) => !!ligne?.est_represente && ligne.repr_qui === REPRESENTANT_HERITIER;

/** @returns {Array<{bloc: string, idx: number, champ: string, raison: string}>} */
export function anomaliesSuccession(valeurs) {
    if (!estVenteParHeritiers(valeurs)) return [];

    const heritiers = lignes(valeurs['succ.heritiers']);
    const branches = lignes(valeurs['succ.branches']);
    const anomalies = [];
    const noter = (bloc, idx, champ, raison) => anomalies.push({ bloc, idx, champ, raison });

    const doublons = (liste, bloc, champ, raison) => {
        const vus = new Set();
        liste.forEach((l, i) => {
            const cle = cleNom(l[champ]);
            if (cle !== '' && vus.has(cle)) noter(bloc, i, champ, raison);
            vus.add(cle);
        });
    };
    doublons(branches, 'succ.branches', 'nom', 'Deux branches portent ce nom : ajoutez de quoi les distinguer');
    doublons(heritiers, 'succ.heritiers', 'prenom_nom', 'Deux héritiers portent ce nom : ajoutez de quoi les distinguer');

    const direct = cleNom(HERITIER_DIRECT);
    const nomsBranches = new Set(branches.map(b => cleNom(b.nom)));
    const parNom = new Map(heritiers.map(h => [cleNom(h.prenom_nom), h]));

    branches.forEach((b, i) => {
        const cle = cleNom(b.nom);
        if (cle !== '' && !heritiers.some(h => cleNom(h.branche) === cle)) {
            noter('succ.branches', i, 'nom', 'Aucun héritier n’est rattaché à cette branche');
        }
    });

    heritiers.forEach((h, i) => {
        const branche = cleNom(h.branche);
        if (branche !== '' && branche !== direct && !nomsBranches.has(branche)) {
            noter('succ.heritiers', i, 'branche', 'Cette branche n’existe pas ou plus : choisissez-la de nouveau');
        }
        if (!representeParUnHeritier(h) || cleNom(h.repr_heritier) === '') return;

        const autre = parNom.get(cleNom(h.repr_heritier));
        if (!autre) noter('succ.heritiers', i, 'repr_heritier', 'Cet héritier n’est pas ou plus dans la liste : choisissez-le de nouveau');
        else if (autre === h) noter('succ.heritiers', i, 'repr_heritier', 'Une personne ne peut pas se représenter elle-même');
        else if (autre.est_represente) noter('succ.heritiers', i, 'repr_heritier', 'Cet héritier est lui-même représenté : désignez une personne présente');
    });

    return anomalies;
}
