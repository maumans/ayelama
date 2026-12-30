// Produit resources/data/libelles-questionnaires.json — les sections et les libellés du formulaire,
// pour ce que le serveur imprime (la fiche de recueil, FicheRecueilPdfService).
//
// Les questionnaires vivent en JavaScript : PHP n'en connaissait aucun libellé et les fabriquait
// depuis les clés, d'où « PP », « Lieu de » et « Prix vente chiffres » sur une fiche que le client
// signe. Un fichier **généré**, et non une liste recopiée : elle divergerait.
//
//   node tools/generer-libelles-questionnaires.mjs              écrit le fichier
//   node tools/generer-libelles-questionnaires.mjs --verifier   échoue s'il est périmé
//
// `LibellesQuestionnairesTest` lance la vérification.

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const RACINE = path.resolve(import.meta.dirname, '..');
const SORTIE = path.join(RACINE, 'resources/data/libelles-questionnaires.json');

// Node ne connaît pas l'alias `@/` de Vite : questionnaires.js est lu depuis une copie temporaire.
const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'libelles-'));
let modules;
try {
    fs.writeFileSync(path.join(temp, 'package.json'), '{"type":"module"}');
    for (const f of ['resources/js/lib/dates.js', 'resources/js/lib/vocabulaireSociete.js', 'resources/js/data/questionnaires.js']) {
        fs.writeFileSync(
            path.join(temp, path.basename(f)),
            fs.readFileSync(path.join(RACINE, f), 'utf8').replace(/'@\/lib\/([a-zA-Z]+)'/g, "'./$1.js'"),
        );
    }
    modules = await import(pathToFileURL(path.join(temp, 'questionnaires.js')).href);
} finally {
    fs.rmSync(temp, { recursive: true, force: true });
}

const { QUESTIONNAIRES, TYPE_ACTE_CODE_MAP } = modules;

const champ = (f) => ({
    id: f.id,
    label: f.label ?? f.id,
    // Relu par `LibellesQuestionnaires::avecCases()` : une case arrive au serveur en texte.
    ...(['checkbox', 'checkbox_required'].includes(f.type) ? { case: true } : {}),
    ...(f.type === 'repeatable' ? { champs: (f.fields ?? []).map(champ) } : {}),
});

// Même regroupement que `groupFieldsBySection()` : seul le premier champ d'une section la porte.
const sections = (champs) => {
    const groupes = [];
    for (const f of champs) {
        if (f.section || !groupes.length) groupes.push({ section: f.section ?? null, role: f.clientRole ?? null, champs: [] });
        groupes.at(-1).champs.push(champ(f));
    }
    return groupes;
};

const texte = JSON.stringify({
    codes: TYPE_ACTE_CODE_MAP,
    questionnaires: Object.fromEntries(Object.entries(QUESTIONNAIRES).map(([cle, champs]) => [cle, sections(champs)])),
}, null, 1) + '\n';

const relatif = path.relative(RACINE, SORTIE);
if (process.argv.includes('--verifier')) {
    const actuel = fs.existsSync(SORTIE) ? fs.readFileSync(SORTIE, 'utf8').replace(/\r\n/g, '\n') : '';
    if (actuel !== texte) {
        console.error(`${relatif} est périmé. Lancez : node tools/generer-libelles-questionnaires.mjs`);
        process.exit(1);
    }
    console.log(`${relatif} est à jour.`);
} else {
    fs.mkdirSync(path.dirname(SORTIE), { recursive: true });
    fs.writeFileSync(SORTIE, texte);
    console.log(`${Object.keys(QUESTIONNAIRES).length} questionnaires → ${relatif}`);
}
