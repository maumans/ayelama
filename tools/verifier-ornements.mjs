// Les ornements Wingdings de l'aperçu (resources/js/lib/ornements.js) : ce qui se traduit, et ce qui
// ne doit pas bouger. Lancé par `OrnementsApercuTest`.
//
//   node tools/verifier-ornements.mjs

import assert from 'node:assert/strict';
import { traduireOrnements } from '../resources/js/lib/ornements.js';

// La frise des actes, et un espace au milieu.
assert.deepEqual(traduireOrnements('\uf09d\uf020\uf09d', 'Wingdings'), { texte: '\u{1F65F} \u{1F65F}', inconnu: false });
// Une puce arrive d'une feuille de style, avec ses guillemets.
assert.equal(traduireOrnements('"\uf0fc"', 'Arial, Wingdings').texte, '"✔"');
// « Arial, Wingdings » sur de vrais tirets : c'est du texte, l'ancien masquage l'effaçait.
assert.equal(traduireOrnements('-----', 'Arial, Wingdings'), null);
assert.equal(traduireOrnements('Vente', 'Century Gothic'), null);
// Sans équivalent déclaré : signalé, jamais remplacé au hasard.
assert.equal(traduireOrnements('\uf0c5', 'Wingdings').inconnu, true);
assert.equal(traduireOrnements('\uf09d', 'Webdings').inconnu, true);

console.log('Ornements : 6 cas vérifiés.');
