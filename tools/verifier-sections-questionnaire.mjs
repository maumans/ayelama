/**
 * Deux contrôles sur la structure des questionnaires, que seule l'évaluation du schéma révèle.
 *
 *   node tools/verifier-sections-questionnaire.mjs
 *
 *   A. Chaque carte de personne ne contient que les champs de cette personne.
 *   B. Un champ d'identité masqué par le rattachement d'une fiche est bien **rempli** par elle.
 *   C. La nature déclarée à l'écran part bien au serveur, pour **toute** section liée à un rôle.
 *   D. Rattacher une fiche remplit la section **entière**, pas seulement sa partie visible.
 *   E. Le rattachement d'office ne se déclenche que sur un candidat **unique** et rattachable.
 *   I. Une fiche corrigée est reprojetée **partout** où le formulaire la cite (reappliquerFiche).
 *   J. Une fiche complète ne se voit rien réclamer par le modal (manquantsPourFiche).
 *   K. Les cases qui déplient une section sont toutes reconnues (champsDepliantLaSection).
 *   L. Le payload porte le `partie_id` des sections scalaires (sinon le serveur les recrée).
 *   M. Les champs obligatoires **des lignes** d'un bloc répétable bloquent bien l'étape.
 *   N. Aucun type de champ de ligne ne tombe sur le repli texte de RepeatableGroup.
 *   P. Un rôle ne désigne qu'**une** carte par questionnaire (demandes, formulaire public).
 *   S. Rouvrir puis enregistrer un questionnaire garde la fiche et l'identifiant du représentant.
 *   R. Dans une vente, une société doit être représentée ; la quantité d'un article s'écrit en lettres.
 *
 * **Le défaut que ce contrôle attrape.** `groupFieldsBySection()` ouvre une carte au **premier**
 * champ portant `section`. Un champ déclaré avant ce marqueur tombe donc dans la carte
 * **précédente** — sans erreur, sans avertissement, avec une mise en page qui a l'air normale.
 *
 * C'est arrivé : `personneBimodale()` retournait `{prefixe}.type_personne` avant la civilité, qui
 * portait `section`. Le select « Nature » du requérant d'une dissolution s'affichait donc sous
 * « Décision de dissolution », et celui du liquidateur dans la carte du requérant. Personne ne
 * l'a vu pendant deux semaines. Et en corrigeant, une seconde variante du même défaut est
 * apparue aussitôt : `GER_FIELDS[0]` porte `section: 'Gérant'`, que le spread recopiait, si bien
 * que la civilité rouvrait une carte « Gérant » au milieu de la personne.
 *
 * `vite build` ne voit rien de tout cela — c'est un objet de données parfaitement valide. Seule
 * l'évaluation du schéma le montre, d'où ce script plutôt qu'un test PHPUnit : la règle porte sur
 * une structure JavaScript qu'il faut exécuter pour connaître.
 *
 * La règle, vérifiée sur les 12 questionnaires au 2026-09-30 (0 violation) : dans une carte liée
 * à un rôle client, **tous les champs partagent le préfixe de la carte**. Un champ d'un autre
 * préfixe y décrirait une autre personne que celle dont la carte porte le nom — et le masquage
 * qui suit le rattachement d'une fiche se tromperait de cible.
 */
import fs from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const RACINE = path.resolve(import.meta.dirname, '..');

// Node ne connaît pas l'alias `@/` de Vite : mêmes recopie et réécriture que
// generer-balises-resolvables.mjs, dont ce script suit la technique.
const tmp = path.join(RACINE, 'node_modules/.cache-sections');
fs.rmSync(tmp, { recursive: true, force: true });
fs.mkdirSync(tmp, { recursive: true });

const copier = (relatif, transformer = (t) => t) => {
    const cible = path.join(tmp, path.basename(relatif));
    const source = fs.readFileSync(path.join(RACINE, relatif), 'utf8');
    fs.writeFileSync(
        cible,
        transformer(source)
            .replace(/'@\/lib\/([a-zA-Z]+)'/g, "'./$1.js'")
            .replace(/'@\/data\/([a-zA-Z]+)'/g, "'./$1.js'"),
    );

    return pathToFileURL(cible).href;
};

copier('resources/js/lib/dates.js');
copier('resources/js/lib/vocabulaireSociete.js');
copier('resources/js/lib/piecesRequises.js');
// Importé par partiesPayload.js depuis le 2026-11-16 (groupe des pièces du représentant d'une
// ligne de bloc) : sans copie, l'import échoue et l'outil s'arrête avant le premier contrôle.
copier('resources/js/lib/piecesStagees.js');
const urlChampsClient = copier('resources/js/lib/clientFields.js');

const urlQuestionnaires = copier('resources/js/data/questionnaires.js', (t) => t.replace(
    /^import \{ anneePremierExercice \} from '@\/lib\/dates';$/m,
    'const anneePremierExercice = () => new Date().getFullYear();',
));
const urlParties = copier('resources/js/lib/partiesPayload.js');
copier('resources/js/lib/coherenceDates.js');
const urlSuccession = copier('resources/js/lib/successionVente.js');
const urlBlocants = copier('resources/js/lib/blocantsEtape.js');

const { QUESTIONNAIRES, getVisibleFields, purgerChampsInvisibles } = await import(urlQuestionnaires);
const { groupFieldsBySection, champsDepliantLaSection, buildPartiesPayload, rolesARattacherDoffice,
        ROLE_REPRESENTANT,
        lignesDeRepartitionDepuisRegistre, repartitionEstVierge,
        optionsDynamiques, SOURCES_OPTIONS_DYNAMIQUES,
        reappliquerFiche, remplacerFicheDansLiens, manquantsPourFiche,
        roleRepresentant, initialClientLinks, attachPartieIds, personnesDesignees, natureDuRole, natureAttendue, amorceDeFiche } = await import(urlParties);
const { suffixesIdentite, mapClientToPrefixedFields, mapClientToRepeatableItem } = await import(urlChampsClient);
const { blocantsEtape } = await import(urlBlocants);
const { anomaliesSuccession } = await import(urlSuccession);
const { quantiteEnLettres, completerLigne } = await import(copier('resources/js/lib/articlesVente.js'));

fs.rmSync(tmp, { recursive: true, force: true });

const prefixeDe = (id) => id.split('.')[0];
const anomalies = [];
let cartes = 0;

for (const [nom, champs] of Object.entries(QUESTIONNAIRES)) {
    for (const groupe of groupFieldsBySection(champs)) {
        if (!groupe.clientRole) continue;

        cartes++;
        const attendu = prefixeDe(groupe.fields[0].id);
        const etrangers = groupe.fields
            .map((f) => f.id)
            .filter((id) => prefixeDe(id) !== attendu);

        if (etrangers.length > 0) {
            anomalies.push(
                `  ${nom} → « ${groupe.name} » (rôle ${groupe.clientRole}, préfixe ${attendu})\n` +
                `      champ(s) d'une autre personne : ${etrangers.join(', ')}`,
            );
        }
    }
}

if (anomalies.length > 0) {
    console.error(
        `${anomalies.length} carte(s) mélangent des personnes :\n\n${anomalies.join('\n')}\n\n` +
        'Le champ fautif est probablement déclaré **avant** celui qui porte `section`, ou hérite\n' +
        "d'un `section` par un spread. Voir personneBimodale() dans questionnaires.js.",
    );
    process.exit(1);
}

console.log(`A. ${cartes} carte(s) de personne — chacune ne contient que ses propres champs.`);

// ── B. Un champ masqué doit être un champ rempli ────────────────────────────────────────
//
// `estChampIdentite()` fait disparaître de l'écran tout champ dont le suffixe figure dans
// `SUFFIXES_IDENTITE`, dès qu'une fiche client est rattachée : l'identité vient de la fiche.
// Mais rien ne garantissait que `mapClientToPrefixedFields()` **produise** ce suffixe. Un
// suffixe déclaré sans être projeté donne un champ masqué **et vide** — et s'il est `required`,
// la carte affiche « Fiche incomplète pour cet acte » sur une fiche entièrement remplie, sans
// aucun moyen de la compléter puisque le champ n'est plus à l'écran.
//
// C'est arrivé avec `type_personne` : posé par `buildPartieFields()` (le payload) et par
// `ClientProjectionService` (le serveur), mais **pas** par la projection du formulaire. Le
// dossier enregistré était correct ; seul l'écran mentait. Et le défaut est resté invisible
// tant que le champ était rangé dans la carte voisine, hors du périmètre de
// `champsIdentiteManquants()`.

// Une fiche fictive entièrement remplie : la projection ne rend que ce qu'elle sait faire.
const ficheTest = (type) => ({
    id: 1, type,
    civilite: 'M.', prenom_nom: 'Amadou Diallo', nom_famille: 'Diallo', prenoms: 'Amadou',
    ne_a: 'Conakry', date_naissance: '1980-01-01', nationalite: 'Guinéenne',
    situation_matrimoniale: 'Marié(e)', regime_matrimonial: 'Séparation de biens',
    piece_type: 'CNI CEDEAO', piece_numero: 'GN001', piece_delivree_le: '2020-01-01',
    piece_delivree_a: 'Conakry', piece_expire_le: '2030-01-01',
    denomination: 'Société Témoin', forme: 'SARL', rccm: 'RC-0000001',
    representant_legal: 'Amadou Diallo', representant_qualite: 'Gérant',
    siege: 'Kaporo', quartier: 'Kaporo', commune: 'Ratoma', demeurant_ville: 'Conakry',
    pays: 'République de Guinée', telephone: '624 00 00 00', email: 'temoin@example.gn',
});

const suffixes = suffixesIdentite();
const muets = [];
let verifies = 0;

for (const [nom, champs] of Object.entries(QUESTIONNAIRES)) {
    for (const groupe of groupFieldsBySection(champs)) {
        if (!groupe.clientRole) continue;

        const ids = groupe.fields.map((f) => f.id);
        // Les deux natures : un champ réservé aux personnes physiques (`ne_a`) n'a pas à être
        // projeté pour une société. Seul un champ muet pour **les deux** est un trou.
        const projete = {
            ...mapClientToPrefixedFields(ficheTest('physique'), groupe.fields[0].id.split('.')[0], ids),
            ...mapClientToPrefixedFields(ficheTest('morale'), groupe.fields[0].id.split('.')[0], ids),
        };

        for (const champ of groupe.fields) {
            // ⚠️ **Descendre dans les blocs répétables.** `groupFieldsBySection()` rend le bloc
            // comme **un seul** champ de type `repeatable` : sans ce détour, six rôles sur huit
            // — associés, cédants, cessionnaires, souscripteurs, actionnaires, membres —
            // échappaient au contrôle. Leurs items sont projetés par une autre fonction,
            // `mapClientToRepeatableItem()`, et masqués par `RepeatableGroup.jsx` : c'est la
            // même règle, sur un second chemin, donc le même risque.
            if (champ.type === 'repeatable') {
                const idsItem = (champ.fields ?? []).map((f) => f.id);
                const projeteItem = {
                    ...mapClientToRepeatableItem(ficheTest('physique'), idsItem),
                    ...mapClientToRepeatableItem(ficheTest('morale'), idsItem),
                };

                for (const sous of champ.fields ?? []) {
                    if (!sous.required || !suffixes.includes(sous.id)) continue;

                    verifies++;
                    if (!(sous.id in projeteItem)) {
                        muets.push(
                            `  ${nom} → « ${groupe.name} » → ${champ.id}[] : ${sous.id} (« ${sous.label} »)`,
                        );
                    }
                }
                continue;
            }

            if (!champ.required) continue;

            const suffixe = champ.id.split('.').slice(1).join('.');
            if (!suffixes.includes(suffixe)) continue;

            verifies++;
            if (!(champ.id in projete)) {
                muets.push(
                    `  ${nom} → « ${groupe.name} » : ${champ.id} (« ${champ.label} »)`,
                );
            }
        }
    }
}

if (muets.length > 0) {
    console.error(
        `\n${muets.length} champ(s) requis sont masqués par le rattachement d'une fiche sans être\n` +
        `remplis par elle — la carte dira « Fiche incomplète » sans offrir de quoi compléter :\n\n` +
        `${muets.join('\n')}\n\n` +
        'Ajoutez le suffixe à `mapClientToPrefixedFields()` (resources/js/lib/clientFields.js),\n' +
        'ou retirez-le de SUFFIXES_IDENTITE si la fiche ne le porte réellement pas.',
    );
    process.exit(1);
}

console.log(`B. ${verifies} champ(s) requis masqués par une fiche — tous renseignés par elle.`);

// ── C. Ce qui est coché à l'écran doit partir au serveur ───────────────────────────────
//
// `buildPartiesPayload()` a **deux branches** — sections scalaires et blocs répétables — et
// elles ont divergé sans bruit : la seconde envoyait `type_personne`, la première l'oubliait.
// Mesuré le 2026-09-30 avant correction : **39 parties sur 41 avaient la colonne à NULL**.
// Rien ne le signalait, parce que le serveur a un repli — `Partie::piecesRequisesPour()` traite
// une valeur absente comme « physique ». L'écran affichait donc le jeu de pièces d'une société,
// le serveur en exigeait un autre, et les deux se croyaient d'accord.
//
// Le contrôle exécute la vraie fonction : un test PHP ne l'aurait pas vu, puisqu'il poste
// directement ce que le frontend est censé envoyer.

const cochee = 'Personne morale';
const manquantes = [];
let payloads = 0;

for (const [nom, champs] of Object.entries(QUESTIONNAIRES)) {
    for (const groupe of groupFieldsBySection(champs)) {
        if (!groupe.clientRole) continue;

        const premier = groupe.fields[0];
        const repetable = premier.type === 'repeatable';
        const prefixe = repetable ? null : premier.id.split('.')[0];

        // Seules les sections qui **declarent** une nature sont concernees. Un gerant, un
        // commissaire, un bailleur n'ont pas ce champ : leur partie vaut « physique » par
        // repli, et c'est correct. L'invariant porte sur ce que le formulaire permet de dire,
        // pas sur ce qu'il pourrait dire — l'absence du champ la ou une societe est plausible
        // (la banque creanciere, par exemple) est une autre question, consignee au devbook.
        const declareLaNature = repetable
            ? (premier.fields ?? []).some((f) => f.id === 'type_personne')
            : groupe.fields.some((f) => f.id === `${prefixe}.type_personne`);
        if (!declareLaNature) continue;

        // Une valeur pour chaque champ requis, plus la nature : `buildPartiesPayload` ignore
        // une section dont le nom est vide, et on veut le payload, pas le filtre.
        const valeurs = {};
        const remplir = (liste, prefixer) => {
            for (const f of liste) {
                const id = prefixer ? `${prefixe}.${f.id.split('.').slice(1).join('.')}` : f.id;
                valeurs[id] = f.id.endsWith('type_personne') ? cochee : 'X';
            }
        };

        if (repetable) {
            const item = {};
            for (const f of premier.fields ?? []) item[f.id] = f.id === 'type_personne' ? cochee : 'X';
            valeurs[premier.id] = [item];
        } else {
            remplir(groupe.fields, false);
        }

        const parties = buildPartiesPayload(champs, valeurs, {});
        const partie = parties.find((p) => p.role === groupe.clientRole);
        if (!partie) continue;

        payloads++;
        if (partie.type_personne !== 'morale') {
            manquantes.push(
                `  ${nom} → « ${groupe.name} » (${groupe.clientRole}, ${repetable ? 'répétable' : 'scalaire'}) : ` +
                `type_personne = ${JSON.stringify(partie.type_personne)}`,
            );
        }
    }
}

if (manquantes.length > 0) {
    console.error(
        `\n${manquantes.length} section(s) n'envoient pas la nature déclarée au serveur :\n\n` +
        `${manquantes.join('\n')}\n\n` +
        "La partie sera traitée en personne physique et le jeu de pièces exigé ne sera pas celui\n" +
        "affiché. Voir les deux branches de buildPartiesPayload() dans lib/partiesPayload.js.",
    );
    process.exit(1);
}

console.log(`C. ${payloads} section(s) liée(s) à un rôle — toutes transmettent la nature déclarée.`);

// ── D. Rattacher une fiche remplit la section entière ──────────────────────────────────
//
// `applyClientToSection()` projetait la fiche sur `group.fields`, c'est-à-dire sur le groupe
// **rendu** — donc filtré par `getVisibleFields()`. Dans un bloc bimodal, l'état civil est
// conditionné à `type_personne` : tant que la nature est inconnue, ces champs sont invisibles,
// donc absents de la liste. Or c'est le rattachement lui-même qui pose la nature. Les huit
// champs apparaissaient **juste après**, vides — et masqués, puisque ce sont des champs
// d'identité. Vérifié sur la dissolution : 10 clés projetées au lieu de 17.
//
// Le contrôle porte sur la **source**, pas sur le comportement : le défaut est une liste mal
// choisie à l'appel, et c'est exactement ce qu'on relit mal. Même technique que
// `PiecesRequisesParRoleTest`, qui lit le JS depuis PHP.

const APPELANTS = [
    'resources/js/Pages/Dossiers/Create.jsx',
    'resources/js/Pages/Dossiers/Show.jsx',
];

const filtrees = [];
for (const chemin of APPELANTS) {
    const code = fs.readFileSync(path.join(RACINE, chemin), 'utf8')
        .replace(/(\/\/[^\n]*|\/\*[\s\S]*?\*\/)/g, '');

    // Chaque appel à la projection, avec la ligne qui a construit sa liste d'ids juste avant.
    const blocs = code.match(/const fieldIds = [^;]+;[\s\S]{0,200}?mapClientToPrefixedFields\(/g) ?? [];

    for (const bloc of blocs) {
        if (!/champsDuRole\(/.test(bloc)) {
            filtrees.push(`  ${chemin} : ${bloc.split('\n')[0].trim()}`);
        }
    }
}

if (filtrees.length > 0) {
    console.error(
        `\n${filtrees.length} projection(s) de fiche partent d'une liste de champs filtrée :\n\n` +
        `${filtrees.join('\n')}\n\n` +
        "Utilisez `champsDuRole(questionnaire, role)` — le schéma complet. Une liste filtrée par\n" +
        "la visibilité laisse vides les champs que le rattachement fait justement apparaître.",
    );
    process.exit(1);
}

console.log('D. Les projections de fiche partent toutes du schéma complet du rôle.');

// ── E. Le rattachement d'office, et ses quatre abstentions ────────────────────────────
//
// La règle décide à la place du clerc : elle doit donc s'abstenir dès qu'il y a le moindre
// doute. Quatre abstentions, chacune pour une raison différente — et la première est la seule
// qui agit. Vérifiées ici parce que la règle vit dans une fonction pure, sortie du composant
// exprès pour cela.

const unClient = (id, nom) => ({ id, type: 'physique', prenom_nom: nom, civilite: 'Mme' });
const sane = unClient(1, 'Malama SANE');
const autre = unClient(2, 'Ibrahima camara');

const attendus = [
    ['un seul candidat pourvu d\'une fiche', 'dissolution',
     [{ role: 'associe_unique', client: sane }, { role: 'gerant', client: autre }], {}, 1],
    ['deux candidats pour le même rôle', 'dissolution',
     [{ role: 'associe_unique', client: sane }, { role: 'associe_unique', client: autre }], {}, 0],
    ['le rôle est déjà pourvu à la main', 'dissolution',
     [{ role: 'associe_unique', client: sane }], { associe_unique: sane }, 0],
    ['le candidat n\'a pas de fiche client', 'dissolution',
     [{ role: 'associe_unique', client: null }], {}, 0],
    ['le rôle est porté par un bloc répétable', 'creation_sarl',
     [{ role: 'associe', client: sane }], {}, 0],
];

const ecarts = [];
for (const [titre, nomQ, personnes, liens, attendu] of attendus) {
    const obtenu = rolesARattacherDoffice(QUESTIONNAIRES[nomQ], personnes, liens).length;
    if (obtenu !== attendu) {
        ecarts.push(`  ${titre} (${nomQ}) : ${obtenu} rattachement(s), ${attendu} attendu(s)`);
    }
}

if (ecarts.length > 0) {
    console.error(
        `\nLe rattachement d'office ne se comporte pas comme prévu :\n\n${ecarts.join('\n')}\n\n` +
        "Voir rolesARattacherDoffice() dans lib/partiesPayload.js. Décider à la place du clerc\n" +
        'sur un rôle ambigu désignerait un associé qui a peut-être cédé ses parts.',
    );
    process.exit(1);
}

console.log(`E. Rattachement d'office : ${attendus.length} cas — une action, quatre abstentions.`);

// ─────────────────────────────────────────────────────────────────────────────
// F. `compareA` désigne une clé que le questionnaire sait remplir
//
// Un champ d'écart affiche la valeur qu'il remplace : `compareA: 'soc.denomination'`
// (addendum § 6.2). Mais `ChampQuestionnaire` lit simplement `valeurs[field.compareA]` —
// une clé mal écrite ne lève rien, n'affiche rien, et le clerc **ne voit jamais** qu'il lui
// manque l'information. C'est le défaut silencieux par excellence : l'écran est juste un peu
// moins utile qu'il ne devrait, et personne ne le remarque.
//
// On vérifie donc que chaque cible existe bien comme champ du **même** questionnaire.
// ─────────────────────────────────────────────────────────────────────────────

const cibleManquante = [];
let nbComparaisons = 0;

for (const [nomQ, champs] of Object.entries(QUESTIONNAIRES)) {
    const connus = new Set();

    const recenser = (liste) => {
        for (const f of liste) {
            connus.add(f.id);
            if (Array.isArray(f.fields)) recenser(f.fields);
        }
    };
    recenser(champs);

    for (const f of champs) {
        if (!f.compareA) continue;
        nbComparaisons += 1;
        if (!connus.has(f.compareA)) {
            cibleManquante.push(`  ${nomQ} : ${f.id} compare à « ${f.compareA} », qui n'existe pas`);
        }
    }
}

if (cibleManquante.length > 0) {
    console.error(
        `\nUn champ compare sa valeur à une clé absente du questionnaire :\n\n${cibleManquante.join('\n')}\n\n` +
        "ChampQuestionnaire lit `valeurs[field.compareA]` : une cible inexistante n'affiche rien\n" +
        'et ne signale rien. Le clerc saisit alors à l\'aveugle, sans savoir ce qu\'il remplace.',
    );
    process.exit(1);
}

console.log(`F. ${nbComparaisons} champ(s) « actuel → nouveau » — toutes les cibles existent.`);

// ─────────────────────────────────────────────────────────────────────────────
// G. La reprise des associés : une action, trois abstentions
//
// Au rattachement d'une société, « Nouvelle répartition » se remplit avec les associés du
// registre — le clerc ne saisit plus que l'écart. Mais une aide qui écrase du travail déjà
// fait coûte plus cher que l'absence d'aide : ce contrôle vérifie que la reprise s'abstient
// dès que la carte porte quoi que ce soit.
//
// Même forme que le contrôle E, et pour la même raison : la décision est une fonction pure,
// donc vérifiable sans navigateur.
// ─────────────────────────────────────────────────────────────────────────────

const etatDeuxAssocies = {
    associes: [
        { nom: 'Mamadou CAMARA', client_id: 7, nb_parts: 600, pourcentage: 60 },
        { nom: 'Aïssatou SOW', client_id: null, nb_parts: 400, pourcentage: 40 },
    ],
};

const casReprise = [
    ['deux associés au registre, carte vierge', etatDeuxAssocies, undefined, 2],
    ['carte avec des lignes vides (min)', etatDeuxAssocies, [{ associe: '', parts_chiffres: '', pourcentage: '' }], 2],
    ['carte déjà saisie', etatDeuxAssocies, [{ associe: 'Quelqu\'un', parts_chiffres: '10', pourcentage: '' }], 0],
    ['société sans associé connu', { associes: [] }, undefined, 0],
];

const ecartsReprise = [];

for (const [titre, etat, existant, attendu] of casReprise) {
    const lignes = lignesDeRepartitionDepuisRegistre(etat);
    const reprend = repartitionEstVierge(existant);
    const obtenu = reprend ? lignes.length : 0;

    if (obtenu !== attendu) {
        ecartsReprise.push(`  ${titre} : ${obtenu} ligne(s) reprise(s), ${attendu} attendue(s)`);
    }
}

// Et la reprise doit porter les parts, pas seulement les noms — c'est tout son intérêt.
const premiere = lignesDeRepartitionDepuisRegistre(etatDeuxAssocies)[0];
if (premiere?.parts_chiffres !== '600' || premiere?.pourcentage !== '60') {
    ecartsReprise.push(
        `  les parts ne sont pas reprises : ${JSON.stringify(premiere)}`,
    );
}

// L'instantané du registre : sans lui, impossible de montrer qu'une ligne a été modifiée.
if (premiere?.__registre?.nb_parts !== 600) {
    ecartsReprise.push(
        `  l'instantané du registre manque ou est faux : ${JSON.stringify(premiere?.__registre)}`,
    );
}

if (ecartsReprise.length > 0) {
    console.error(
        `\nLa reprise des associés ne se comporte pas comme prévu :\n\n${ecartsReprise.join('\n')}\n\n` +
        'Voir lignesDeRepartitionDepuisRegistre() et repartitionEstVierge() dans\n' +
        "lib/partiesPayload.js. Écraser une saisie en cours fait perdre du travail ; ne pas\n" +
        'reprendre les parts fait retaper ce que le registre sait déjà.',
    );
    process.exit(1);
}

console.log(`G. Reprise des associés : ${casReprise.length} cas — une action, trois abstentions.`);

// ─────────────────────────────────────────────────────────────────────────────
// H. Les options dynamiques désignent une source qui existe, et ne doublonnent pas
//
// Un champ peut tirer ses choix d'une liste calculée (`optionsDe: 'personnesDuDossier'`)
// plutôt que d'un tableau figé. Deux manières de se tromper, toutes deux muettes :
//
//   1. nommer une source que personne ne fournit → le sélecteur s'affiche **vide**, et le
//      clerc n'a aucun moyen de comprendre pourquoi il n'a aucun choix ;
//   2. proposer deux fois la même personne — une associée du registre qui est aussi
//      cessionnaire — ce qui laisse choisir « laquelle » d'une personne unique.
// ─────────────────────────────────────────────────────────────────────────────

const sourcesInconnues = [];
let nbChampsDynamiques = 0;

for (const [nomQ, champs] of Object.entries(QUESTIONNAIRES)) {
    const parcourir = (liste) => {
        for (const f of liste) {
            if (f.optionsDe) {
                nbChampsDynamiques += 1;
                if (!SOURCES_OPTIONS_DYNAMIQUES.includes(f.optionsDe)) {
                    sourcesInconnues.push(`  ${nomQ} : ${f.id} demande « ${f.optionsDe} », que rien ne fournit`);
                }
            }
            if (Array.isArray(f.fields)) parcourir(f.fields);
        }
    };
    parcourir(champs);
}

// Une personne au registre **et** cessionnaire ne doit apparaître qu'une fois.
const listes = optionsDynamiques({
    etatSociete: { associes: [{ nom: 'Mamadou CAMARA' }, { nom: 'Aïssatou SOW' }] },
    formValues: {
        'modif.cessionnaires': [{ nom: 'Ibrahima BARRY' }, { nom: 'mamadou  camara' }],
        'gerant_entrant.prenom_nom': 'Ibrahima BARRY',
    },
});

const noms = listes.personnesDuDossier.map(p => p.valeur);

if (noms.length !== 3) {
    sourcesInconnues.push(`  doublon ou oubli dans personnesDuDossier : ${JSON.stringify(noms)}`);
}

// Et le registre l'emporte sur le dossier pour une même personne.
if (listes.personnesDuDossier.find(p => p.valeur === 'Mamadou CAMARA')?.origine !== 'registre') {
    sourcesInconnues.push("  « Mamadou CAMARA » doit rester marqué comme venant du registre");
}

if (sourcesInconnues.length > 0) {
    console.error(
        `\nLes options dynamiques ne se comportent pas comme prévu :\n\n${sourcesInconnues.join('\n')}\n\n` +
        'Voir personnesDuDossier() et SOURCES_OPTIONS_DYNAMIQUES dans lib/partiesPayload.js.\n' +
        "Un sélecteur vide ou doublonné ne dit pas au clerc ce qui ne va pas : il choisit, ou\n" +
        'il ne peut pas choisir, et dans les deux cas il ne sait pas pourquoi.',
    );
    process.exit(1);
}

console.log(`H. ${nbChampsDynamiques} champ(s) à options dynamiques — sources connues, aucun doublon.`);

// ── I. Une fiche corrigée est reprojetée partout ─────────────────────────────────────────
//
// Jusqu'au 2026-11-26, corriger une fiche depuis une section scalaire ne mettait à jour que son
// rattachement : les champs masqués gardaient l'ancienne valeur, et « Fiche incomplète » survivait
// à « Compléter la fiche ». `reappliquerFiche()` doit atteindre les quatre emplacements possibles
// d'une même personne. Le contrôle : rattacher une fiche A **partout**, la corriger en B, et
// vérifier que chaque clé que B projette porte bien la valeur de B.

const ficheA = { ...ficheTest('physique'), id: 7 };
const ficheB = Object.fromEntries(Object.entries(ficheA).map(([k, v]) =>
    [k, typeof v === 'string' && k !== 'type' && !/date|_le$/.test(k) ? `${v} (corrigé)` : v]));
ficheB.date_naissance = '1981-02-02';
ficheB.piece_delivree_le = '2021-03-03';
ficheB.piece_expire_le = '2031-04-04';

const nonReprojetes = [];
let emplacements = 0;

for (const [nom, champs] of Object.entries(QUESTIONNAIRES)) {
    const liens = {};
    let valeurs = {};
    const attendu = {};

    for (const groupe of groupFieldsBySection(champs)) {
        if (!groupe.clientRole || groupe.fields[0].type === 'repeatable') continue;
        const prefixe = groupe.fields[0].id.split('.')[0];
        const ids = groupe.fields.map(f => f.id);
        liens[groupe.clientRole] = ficheA;
        liens[roleRepresentant(groupe.clientRole)] = ficheA;
        valeurs = { ...valeurs, ...mapClientToPrefixedFields(ficheA, prefixe, ids), ...mapClientToPrefixedFields(ficheA, prefixe, ids, 'repr_') };
        Object.assign(attendu, mapClientToPrefixedFields(ficheB, prefixe, ids), mapClientToPrefixedFields(ficheB, prefixe, ids, 'repr_'));
        emplacements += 2;
    }

    for (const champ of champs) {
        if (champ.type !== 'repeatable' || !champ.clientRole) continue;
        const ids = (champ.fields ?? []).map(f => f.id);
        valeurs[champ.id] = [{
            ...mapClientToRepeatableItem(ficheA, ids), client: ficheA,
            ...mapClientToRepeatableItem(ficheA, ids, 'repr_'), representant_client: ficheA,
        }];
        attendu[champ.id] = { ...mapClientToRepeatableItem(ficheB, ids), ...mapClientToRepeatableItem(ficheB, ids, 'repr_') };
        emplacements += 2;
    }

    const apres = reappliquerFiche(champs, valeurs, liens, ficheB);

    for (const [cle, valeur] of Object.entries(attendu)) {
        if (typeof valeur === 'object') {
            const ligne = apres[cle]?.[0] ?? {};
            for (const [sous, v] of Object.entries(valeur)) {
                if (ligne[sous] !== v) nonReprojetes.push(`  ${nom} → ${cle}[0].${sous} : « ${ligne[sous]} » au lieu de « ${v} »`);
            }
            if (ligne.client !== ficheB || ligne.representant_client !== ficheB) {
                nonReprojetes.push(`  ${nom} → ${cle}[0] : la ligne ne porte pas la fiche corrigée`);
            }
        } else if (apres[cle] !== valeur) {
            nonReprojetes.push(`  ${nom} → ${cle} : « ${apres[cle]} » au lieu de « ${valeur} »`);
        }
    }

    const liensApres = remplacerFicheDansLiens(liens, ficheB);
    if (Object.values(liensApres).some(c => c !== ficheB)) {
        nonReprojetes.push(`  ${nom} : un rattachement désigne encore l'ancienne fiche`);
    }

    // Et la liste des personnes du dossier ne la compte qu'une fois, avec toutes ses places.
    const designees = personnesDesignees(champs, apres, liensApres);
    if (designees.length > 1) {
        nonReprojetes.push(`  ${nom} : la même fiche apparaît ${designees.length} fois parmi les personnes du dossier`);
    }
}

if (nonReprojetes.length > 0) {
    console.error(
        `\n${nonReprojetes.length} valeur(s) d'une fiche corrigée ne sont pas reprojetées :\n\n` +
        `${nonReprojetes.slice(0, 30).join('\n')}\n\n` +
        "L'écran garderait l'ancienne valeur — et l'avertissement « Fiche incomplète » qui va avec.\n" +
        'Voir reappliquerFiche() dans lib/partiesPayload.js.',
    );
    process.exit(1);
}

console.log(`I. ${emplacements} emplacement(s) de personne — une fiche corrigée les atteint tous.`);

// ── J. Une fiche complète ne se voit rien réclamer ─────────────────────────────────────
//
// Le modal de fiche signale ce que la section reprendra encore (`manquantsPourFiche`). S'il
// réclamait un champ qu'une fiche **complète** ne peut pas fournir, il mentirait exactement comme
// « Fiche incomplète » mentait sur `type_personne` (contrôle B). L'une au moins des deux natures
// doit satisfaire chaque section — l'autre peut légitimement manquer de quelque chose (une
// société n'a pas de date de naissance).

const reclames = [];
let sectionsJ = 0;

for (const [nom, champs] of Object.entries(QUESTIONNAIRES)) {
    for (const groupe of groupFieldsBySection(champs)) {
        if (!groupe.clientRole) continue;

        const verifier = (champsSection, prefixe) => {
            for (const personne of ['partie', 'representant']) {
                sectionsJ++;
                const parNature = ['physique', 'morale'].map(type => manquantsPourFiche({
                    champs: champsSection,
                    client: ficheTest(type),
                    // Case « se fait représenter » cochée : sans elle les champs du représentant
                    // sont masqués, et le contrôle ne vérifierait rien pour lui.
                    valeurs: prefixe ? { [`${prefixe}.est_represente`]: true } : { est_represente: true },
                    prefixe,
                    personne,
                }));
                if (parNature.every(m => m.length > 0)) {
                    reclames.push(`  ${nom} → « ${groupe.name} » (${personne}) : ${parNature[0].join(', ')}`);
                }
            }
        };

        if (groupe.fields[0].type === 'repeatable') {
            for (const champ of groupe.fields.filter(f => f.type === 'repeatable')) verifier(champ.fields ?? [], null);
        } else {
            verifier(groupe.fields, groupe.fields[0].id.split('.')[0]);
        }
    }
}

if (reclames.length > 0) {
    console.error(
        `\n${reclames.length} section(s) réclameraient à une fiche complète un champ qu'elle ne peut pas fournir :\n\n` +
        `${reclames.join('\n')}\n\n` +
        'Voir manquantsPourFiche() (lib/partiesPayload.js) et les projections de lib/clientFields.js.',
    );
    process.exit(1);
}

console.log(`J. ${sectionsJ} personne(s) de section — une fiche complète n'y manque de rien.`);

// ── K. Une case qui replie sa section doit être reconnue comme telle ──────────────────
//
// `ClientRoleSection` ne rend ses enfants qu'une fois une fiche rattachée. La case
// « Le gérant est une personne différente de l'associé unique » vit dans cette section :
// cochée, elle la dépliait… et disparaissait avec elle tant qu'aucune personne n'était
// désignée. Plus moyen de revenir en arrière sans créer la partie qu'on voulait annuler.
//
// `champsDepliantLaSection()` sort ces cases de la carte. Le contrôle ne fait pas confiance
// à sa lecture des `showIf` : il **mesure** le repli avec le vrai moteur de visibilité
// (`getVisibleFields`). Un jour où une case déplierait sa section par un `includes` ou un
// `all` que l'analyse ne sait pas lire, l'écart se verrait ici — pas en production.

const malReconnues = [];
let casesK = 0;

for (const [nom, champs] of Object.entries(QUESTIONNAIRES)) {
    // Tout déplier : chaque case à cocher du questionnaire est posée à vrai.
    const toutVrai = {};
    for (const f of champs) if (f.type === 'checkbox') toutVrai[f.id] = true;

    for (const groupe of groupFieldsBySection(getVisibleFields(champs, toutVrai))) {
        if (!groupe.clientRole) continue;

        const ids = new Set(groupe.fields.map(f => f.id));
        // Mesure : décocher cette case laisse-t-elle la section à un seul champ ?
        const replient = groupe.fields.filter(f => {
            // Une liste aussi peut replier sa section : « Héritiers (succession) » retire le vendeur.
            const reponses = f.type === 'checkbox' ? [false] : f.type === 'select' ? (f.options ?? []) : [];
            return reponses.some(reponse =>
                getVisibleFields(champs, { ...toutVrai, [f.id]: reponse }).filter(c => ids.has(c.id)).length <= 1);
        }).map(f => f.id);

        const reconnues = champsDepliantLaSection(groupe.fields).map(f => f.id);
        casesK += replient.length;

        const oubliees = replient.filter(id => !reconnues.includes(id));
        const enTrop    = reconnues.filter(id => !replient.includes(id));
        if (oubliees.length > 0 || enTrop.length > 0) {
            malReconnues.push(
                `  ${nom} → « ${groupe.name} » (rôle ${groupe.clientRole})` +
                (oubliees.length ? `\n      replie la section sans être reconnue : ${oubliees.join(', ')}` : '') +
                (enTrop.length ? `\n      reconnue à tort : ${enTrop.join(', ')}` : ''),
            );
        }
    }
}

if (malReconnues.length > 0) {
    console.error(
        `\n${malReconnues.length} section(s) dont la case de dépliage est mal reconnue :\n\n` +
        `${malReconnues.join('\n')}\n\n` +
        'Une case oubliée est rendue **dans** ClientRoleSection : cochée sans fiche rattachée,\n' +
        'elle disparaît et ne peut plus être décochée. Voir champsDepliantLaSection()\n' +
        '(lib/partiesPayload.js) et son rendu dans Dossiers/Create.jsx.',
    );
    process.exit(1);
}

console.log(`K. ${casesK} case(s) dépliant une section — toutes reconnues, aucune en trop.`);

// ── L. Une section scalaire doit emporter son `partie_id` ─────────────────────────────
//
// `DossierController::updateQuestionnaire()` resynchronise les Partie rôle par rôle et apparie
// sur `partie_id`. Un item qui n'en porte pas est **créé** ; toute Partie du rôle non référencée
// est ensuite supprimée par `supprimerAvecPieces()`, qui emporte ses justificatifs, leurs
// versions et les fichiers sur le disque.
//
// `buildPartiesPayload()` ne l'émettait que pour les blocs répétables. Chaque enregistrement du
// questionnaire détruisait donc l'associé unique, le gérant, le commissaire… et leurs pièces —
// sans une erreur, sans une ligne de journal : les personnes réapparaissaient identiques, seules
// les pièces manquaient, et le contrôle ne reparle qu'en Initialisation et en Édition. Signalé
// par l'étude le 2026-11-27, après un aller-retour en certification.
//
// Le contrôle **construit le payload** plutôt que de relire le code : c'est le seul moyen de voir
// ce qui partira réellement au serveur.

const sansId = [];
let sectionsL = 0;

for (const [nom, champs] of Object.entries(QUESTIONNAIRES)) {
    const scalaires = groupFieldsBySection(champs)
        .filter(g => g.clientRole && g.fields[0].type !== 'repeatable');
    if (scalaires.length === 0) continue;

    const fiche   = { ...ficheTest('physique'), id: 7 };
    const liens   = {};
    let valeurs   = {};
    const attendu = new Map();
    const attenduRepr = new Map();
    const existantes = [];

    scalaires.forEach((groupe, i) => {
        const prefixe = groupe.fields[0].id.split('.')[0];
        const ids     = groupe.fields.map(f => f.id);

        liens[groupe.clientRole] = fiche;
        liens[roleRepresentant(groupe.clientRole)] = fiche;
        valeurs = {
            ...valeurs,
            ...mapClientToPrefixedFields(fiche, prefixe, ids),
            ...mapClientToPrefixedFields(fiche, prefixe, ids, 'repr_'),
            // La personne se fait représenter : sans cela le mandataire n'est pas émis, et la
            // moitié du contrôle ne vérifierait rien.
            [`${prefixe}.est_represente`]: true,
        };

        const idPartie = 1000 + i;
        const idRepr   = 2000 + i;
        existantes.push({
            id: idPartie,
            role: groupe.clientRole,
            representation: { representant_id: idRepr },
        });
        attendu.set(groupe.clientRole, idPartie);
        attenduRepr.set(groupe.clientRole, idRepr);
        sectionsL += 2;
    });

    const payload = buildPartiesPayload(champs, valeurs, liens, {}, {}, existantes);

    for (const [role, idPartie] of attendu) {
        const emise = payload.find(p => p.role === role);
        if (!emise) {
            sansId.push(`  ${nom} → rôle ${role} : aucune partie émise (le nom manque ?)`);
            continue;
        }
        if (emise.partie_id !== idPartie) {
            sansId.push(`  ${nom} → rôle ${role} : partie_id = ${JSON.stringify(emise.partie_id)} au lieu de ${idPartie}`);
        }
    }

    // Les mandataires partagent un seul rôle : on vérifie l'ensemble des ids émis.
    const idsReprEmis = payload.filter(p => p.role === ROLE_REPRESENTANT).map(p => p.partie_id);
    for (const [role, idRepr] of attenduRepr) {
        if (!idsReprEmis.includes(idRepr)) {
            sansId.push(`  ${nom} → représentant de ${role} : partie_id ${idRepr} absent (émis : ${JSON.stringify(idsReprEmis)})`);
        }
    }
}

if (sansId.length > 0) {
    console.error(
        `\n${sansId.length} personne(s) partiraient sans leur partie_id :\n\n` +
        `${sansId.slice(0, 30).join('\n')}\n\n` +
        `Le serveur les recréerait, et supprimerait les anciennes **avec leurs pièces**.\n` +
        `Voir buildPartiesPayload() (lib/partiesPayload.js) et son appel dans Dossiers/Show.jsx.`,
    );
    process.exit(1);
}

console.log(`L. ${sectionsL} personne(s) de section scalaire — toutes emportent leur partie_id.`);

// ── M. Les champs obligatoires des lignes bloquent l'étape ──────────────────────────────
//
// **Le défaut, signalé par l'étude le 2026-11-27.** Constitution de SARL : la case « se fait
// représenter » cochée sur le troisième associé, le nom du mandataire saisi, « À quel titre »
// laissé vide. Rien ne s'allumait, « Créer » restait actif — et la soumission revenait en 422
// avec la phrase brute de Laravel, « The parties.2.representation_motif field is required when
// parties.2.represente_par_cle is present ».
//
// `blocantsEtape()` ne regardait des blocs répétables que le **nombre** de lignes. Les 72 champs
// `required` déclarés à l'intérieur des 13 blocs des 12 questionnaires ne bloquaient rien. Seul
// `representation_motif` parlait, et seulement parce que `StoreDossierRequest` porte un
// `required_with` dessus : les 62 autres partaient à NULL, en silence.
//
// Ce contrôle est le pendant de L : il ne relit pas la règle, il la **mesure**. Pour chaque bloc,
// une ligne vide doit produire au moins un blocant, et la saisie de l'étude doit faire apparaître
// « À quel titre ». Un test PHPUnit ne pourrait rien en dire — la règle vit dans le schéma JS.
const BASE_M = { step: 1, categorie: 'societe', typeActe: { code: 'X' }, objet: 'Un objet de dossier assez long', notaireId: '1', reviseurId: '1' };
const muetsM = [];
let blocsM = 0;
let requisM = 0;

for (const [nom, champs] of Object.entries(QUESTIONNAIRES)) {
    for (const bloc of champs.filter((f) => f.type === 'repeatable')) {
        const requis = (bloc.fields ?? []).filter((f) => f.required);
        if (requis.length === 0) continue;

        blocsM++;
        requisM += requis.length;

        // Une ligne vide : tout ce qui est requis **et visible** sur une ligne nue doit parler.
        const vus = blocantsEtape({ ...BASE_M, visibleFields: champs, formValues: { [bloc.id]: [{}] } })
            .filter((b) => b.cle.startsWith(`${bloc.id}.0.`));

        if (vus.length === 0) {
            muetsM.push(`  ${nom} → ${bloc.id} : ${requis.length} champ(s) requis, aucun blocant sur une ligne vide`);
        }

        // Et la saisie exacte de l'étude, là où le bloc porte la représentation.
        if (!requis.some((f) => f.id === 'representation_motif')) continue;

        const ligne = { est_represente: true, repr_prenom_nom: 'Mamadou BAH' };
        const surMotif = blocantsEtape({ ...BASE_M, visibleFields: champs, formValues: { [bloc.id]: [ligne] } })
            .some((b) => b.cle === `${bloc.id}.0.representation_motif`);

        if (!surMotif) {
            muetsM.push(`  ${nom} → ${bloc.id} : « se fait représenter » coché sans motif ne bloque pas (422 à la soumission)`);
        }
    }
}

if (muetsM.length > 0) {
    console.error(
        `\n${muetsM.length} bloc(s) répétable(s) laissent passer un champ obligatoire vide :\n\n` +
        `${muetsM.join('\n')}\n\n` +
        `Le serveur ne dira rien — sauf sur representation_motif, qui porte un required_with et\n` +
        `revient en 422 dans la langue de Laravel. Voir la branche repeatable de blocantsEtape().`,
    );
    process.exit(1);
}

console.log(`M. ${blocsM} bloc(s) répétable(s), ${requisM} champ(s) requis — tous énumérés quand ils manquent.`);

// ── N. Aucun type de champ de ligne ne tombe sur le repli texte ─────────────────────────
//
// **Le défaut, trouvé en vérifiant M à l'écran le 2026-11-27.** `RepeatableGroup` rend les champs
// d'une ligne avec sa propre chaîne de `f.type === …` — un **troisième** moteur de rendu, que le
// tableau des points de contrôle du CLAUDE.md nomme déjà. Il n'avait aucune branche `checkbox` :
// les six `est_represente` des blocs répétables tombaient sur le repli `<Input type="text">`.
//
// Le champ avait l'air normal. Mais la valeur devenait une **chaîne**, et
// `showIf: { equals: true }` échouait : « À quel titre » et l'identité du mandataire ne
// s'affichaient jamais. Pendant ce temps `{item.est_represente && …}`, qui lit la véracité
// JavaScript, ouvrait bien la fiche du représentant — une fiche rattachée là suffisait à faire
// partir `represente_par_cle` sans son motif, et le serveur refusait en 422 un formulaire que
// rien à l'écran ne permettait de corriger.
//
// Ni `vite build` ni le contrôle M ne pouvaient le voir : le schéma est juste, le rendu se charge,
// et le champ obligatoire est bien énuméré — simplement, il n'était pas atteignable. Ce contrôle
// lit les branches du composant et les confronte aux types réellement déclarés dans les blocs.
const SOURCE_RG = fs.readFileSync(path.join(RACINE, 'resources/js/Components/ui/RepeatableGroup.jsx'), 'utf8');
const BRANCHES = new Set([...SOURCE_RG.matchAll(/f\.type === '([a-z_]+)'/g)].map((m) => m[1]));
// Le repli final est un `<Input type="text">` : ces deux-là s'y rendent correctement.
BRANCHES.add('text');
BRANCHES.add('textarea');

const replis = [];
let champsN = 0;

for (const [nom, champs] of Object.entries(QUESTIONNAIRES)) {
    for (const bloc of champs.filter((f) => f.type === 'repeatable')) {
        for (const sous of bloc.fields ?? []) {
            champsN++;
            const type = sous.type ?? 'text';
            if (!BRANCHES.has(type)) {
                replis.push(`  ${nom} → ${bloc.id}.${sous.id} : type « ${type} », rendu en <input type="text">`);
            }
        }
    }
}

if (replis.length > 0) {
    console.error(
        `\n${replis.length} champ(s) de ligne tombent sur le repli texte :\n\n` +
        `${replis.join('\n')}\n\n` +
        `Le champ s'affichera, mais sa valeur sera une chaîne : tout showIf qui attend un booléen\n` +
        `ou une valeur typée échouera en silence. Ajouter la branche dans RepeatableGroup.jsx.`,
    );
    process.exit(1);
}

console.log(`N. ${champsN} champ(s) de ligne — ${BRANCHES.size} type(s) rendus, aucun repli texte involontaire.`);

// ── O. Un représentant se désigne, il ne se tape pas ────────────────────────────────────
//
// **Le défaut que ce contrôle attrape.** Le sous-espace `repr_*` porte seize champs d'identité du
// mandataire. Ils s'affichaient en saisie libre tant qu'aucune fiche n'était désignée : l'étude
// les remplissait à la main — civilité, nom, naissance, résidence, pièce, téléphone — puis
// choisissait la fiche du représentant dans le sélecteur placé juste en dessous, et **tout ce
// qui venait d'être tapé était écrasé** par la projection. Signalé sur `dossiers/create`, bloc
// des associés, le 2026-12-10.
//
// Le CLAUDE.md portait déjà la règle (« le sous-espace `repr_*` doit rester masqué en saisie,
// sinon il est tapé puis écrasé »), mais le code ne masquait qu'**une fois la fiche liée**,
// c'est-à-dire après le mal. `identiteMasquee()` masque désormais ce sous-espace, sauf quand
// l'étude choisit « Saisir sans fiche client » (2026-12-29) — vérifié aussi, dans les deux sens.
//
// Le contrôle exécute la vraie fonction sur le vrai schéma, et vérifie les deux bords :
// aucun champ d'identité du représentant ne doit rester saisissable, et les champs du **titre**
// — forme et date de la procuration, autorité, qualité, décision — doivent tous survivre, sans
// quoi la représentation deviendrait indescriptible.
// ─────────────────────────────────────────────────────────────────────────────
{
    const { identiteMasquee, estChampIdentite, personneDuChamp } = await import(urlChampsClient);
    const { QUESTIONNAIRES: QUEST, getVisibleFields: visibles } = await import(urlQuestionnaires);

    const sansFiche = { partie: null, representant: null };
    const saisissables = [];
    const titresPerdus = [];
    const inaccessibles = [];
    let blocsN = 0;
    let identitesN = 0;

    // Les trois motifs : chacun découvre des champs de titre différents.
    const MOTIFS = ['Procuration', 'Représentation légale (tutelle, curatelle)', "Représentant légal d'une personne morale"];

    /**
     * ⚠️ **Les deux formes, et non la seule ligne de bloc.** Le sous-espace existe aussi dans les
     * sections scalaires (`pp.repr_*`, `ger.repr_*`), rendues par `Create.jsx` et la modale de
     * `Show.jsx` — deux moteurs de plus, deux occasions de plus de ne corriger qu'un côté. Ne
     * contrôler que les blocs répétables aurait laissé passer exactement le défaut que ce fichier
     * existe pour empêcher.
     */
    const examiner = (nom, portee, champsDuGroupe, valeursDeBase) => {
        for (const motif of MOTIFS) {
            const contexte = { ...valeursDeBase, representation_motif: motif };

            for (const sous of visibles(champsDuGroupe, contexte)) {
                if (personneDuChamp(sous.id) !== 'representant') continue;

                const masque = identiteMasquee(sous.id, sansFiche);

                if (estChampIdentite(sous.id)) {
                    identitesN++;
                    if (!masque) saisissables.push(`  ${nom} → ${portee}${sous.id} (« ${sous.label} »)`);
                    if (identiteMasquee(sous.id, { ...sansFiche, representantLibre: true })) {
                        inaccessibles.push(`  ${nom} → ${portee}${sous.id} (« ${sous.label} »)`);
                    }
                    if (!identiteMasquee(sous.id, { representant: { id: 1 }, representantLibre: true })) {
                        saisissables.push(`  ${nom} → ${portee}${sous.id} malgré une fiche désignée`);
                    }
                } else if (masque) {
                    titresPerdus.push(`  ${nom} → ${portee}${sous.id} (« ${sous.label} », motif ${motif})`);
                }
            }
        }
    };

    for (const [nom, champs] of Object.entries(QUEST)) {
        // Forme 1 — les lignes de bloc : clés à plat (`repr_ne_a`), showIf évalués contre l'item.
        for (const bloc of champs.filter((f) => f.type === 'repeatable')) {
            if (!(bloc.fields ?? []).some((f) => f.id.startsWith('repr_'))) continue;
            blocsN++;
            examiner(nom, `${bloc.id}.`, bloc.fields, { est_represente: true });
        }

        // Forme 2 — les sections scalaires : clés préfixées (`pp.repr_ne_a`), showIf évalués
        // contre l'ensemble des valeurs du formulaire. Chaque préfixe porteur est traité à part,
        // sa case `est_represente` devant être cochée pour que son sous-espace apparaisse.
        const prefixes = new Set(
            champs
                .filter((f) => f.id.includes('.repr_'))
                .map((f) => f.id.split('.')[0]),
        );

        for (const prefixe of prefixes) {
            blocsN++;
            examiner(nom, '', champs, { [`${prefixe}.est_represente`]: true });
        }
    }

    if (saisissables.length > 0) {
        console.error(
            `\n${saisissables.length} champ(s) d'identité du représentant restent saisissables :\n\n` +
            `${[...new Set(saisissables)].join('\n')}\n\n` +
            `Ils seront tapés à la main puis écrasés par la fiche désignée dans le sélecteur de la\n` +
            `section. Un représentant se désigne : voir identiteMasquee() dans lib/clientFields.js.`,
        );
        process.exit(1);
    }

    if (inaccessibles.length > 0) {
        console.error(
            `\n${inaccessibles.length} champ(s) du représentant restent masqués en « Saisir sans fiche client » :\n\n` +
            `${[...new Set(inaccessibles)].join('\n')}`,
        );
        process.exit(1);
    }

    if (titresPerdus.length > 0) {
        console.error(
            `\n${titresPerdus.length} champ(s) du titre de représentation ont été masqués :\n\n` +
            `${[...new Set(titresPerdus)].join('\n')}\n\n` +
            `Le titre n'est pas l'identité : sans sa forme, sa date ou l'autorité qui l'a établi,\n` +
            `la représentation ne peut plus être décrite dans l'acte.`,
        );
        process.exit(1);
    }

    console.log(
        `O. ${blocsN} bloc(s) avec représentation — ${identitesN} champ(s) d'identité du représentant ` +
        `masqués, titres préservés.`,
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// P. Un rôle, une carte
//
// La demande de pièces au client (`Pages/Demandes/Index.jsx`) propose un rôle par carte, et le
// formulaire public (`getPublicIntakeFields`) retrouve la carte **par son rôle** : la première qui
// le porte. Deux cartes au même rôle, et le client de la seconde remplit la première — sans
// erreur, avec deux options de même valeur dans la liste.
//
// C'est arrivé le 2026-12-11, à la refonte du questionnaire SA : les administrateurs et la
// direction générale portaient tous deux le rôle `dirigeant`, et un Directeur Général invité à
// compléter son identité aurait rempli une ligne d'administrateur.
// ─────────────────────────────────────────────────────────────────────────────
{
    const doublons = [];
    let roles = 0;

    for (const [nom, champs] of Object.entries(QUESTIONNAIRES)) {
        const vus = new Map();
        for (const groupe of groupFieldsBySection(champs)) {
            if (!groupe.clientRole) continue;
            roles++;
            if (vus.has(groupe.clientRole)) {
                doublons.push(`  ${nom} → rôle ${groupe.clientRole} : « ${vus.get(groupe.clientRole)} » et « ${groupe.name} »`);
            } else {
                vus.set(groupe.clientRole, groupe.name);
            }
        }
    }

    if (doublons.length > 0) {
        console.error(
            `\n${doublons.length} rôle(s) portés par deux cartes :\n\n${doublons.join('\n')}\n\n` +
            'Donnez à chaque carte son rôle (Partie::JEU_PAR_ROLE ou ROLES_SANS_PIECES).',
        );
        process.exit(1);
    }

    console.log(`P. ${roles} carte(s) de rôle — aucun rôle n'en désigne deux.`);
}

// ─────────────────────────────────────────────────────────────────────────────
// Q. Une carte qui attend une société ne propose pas une personne
//
// La carte « Société mère » (2026-12-24) demandait de choisir « une personne », ne listait que des
// personnes et ouvrait « Créer une fiche » sur un état civil ; les deux cartes « Banque » aussi.
// `natureAttendue()` déduit désormais la réponse du schéma. Trois choses à tenir :
//   1. la liste PHP des rôles de société (`Partie::ROLES_SOCIETE`) dit la même chose ;
//   2. ces rôles partent au serveur en « morale », et leur fiche s'ouvre en société ;
//   3. chaque sélecteur de l'application **transmet** la nature — sauf celui d'un représentant.
// ─────────────────────────────────────────────────────────────────────────────
{
    const defauts = [];
    const compte = { societe: 0, les_deux: 0, personne: 0 };
    const rolesSociete = new Set();

    for (const [nom, champs] of Object.entries(QUESTIONNAIRES)) {
        for (const groupe of groupFieldsBySection(champs)) {
            if (!groupe.clientRole) continue;
            const nature = natureDuRole(champs, groupe.clientRole);
            compte[nature]++;
            if (nature !== 'societe') continue;

            rolesSociete.add(groupe.clientRole);
            const prefixe = groupe.fields[0].id.split('.')[0];
            const parties = buildPartiesPayload(champs, { [`${prefixe}.denomination`]: 'X' }, {});
            if (parties.find((p) => p.role === groupe.clientRole)?.type_personne !== 'morale') {
                defauts.push(`  ${nom} → « ${groupe.name} » : saisie sans fiche, elle ne part pas en « morale »`);
            }
            if (amorceDeFiche(groupe.fields, {}, prefixe)?.type !== 'morale') {
                defauts.push(`  ${nom} → « ${groupe.name} » : « Créer une société » s'ouvre sur une personne`);
            }
        }
    }

    // Témoin : si la déduction cessait de reconnaître une société, tout le reste passerait à vide.
    if (natureAttendue([{ id: 'x.denomination' }]) !== 'societe') defauts.push('  natureAttendue() ne reconnaît plus une société');

    const php = fs.readFileSync(path.join(RACINE, 'app/Models/Partie.php'), 'utf8')
        .match(/const ROLES_SOCIETE = \[([^\]]*)\]/)?.[1] ?? '';
    const rolesPhp = [...php.matchAll(/'([a-z_]+)'/g)].map((m) => m[1]).sort();
    if (rolesPhp.join() !== [...rolesSociete].sort().join()) {
        defauts.push(`  Partie::ROLES_SOCIETE [${rolesPhp}] ≠ questionnaires [${[...rolesSociete].sort()}]`);
    }

    let selecteurs = 0;
    const parcourir = (dossier) => fs.readdirSync(dossier, { withFileTypes: true }).forEach((e) => {
        const chemin = path.join(dossier, e.name);
        if (e.isDirectory()) return parcourir(chemin);
        if (!e.name.endsWith('.jsx')) return;
        const source = fs.readFileSync(chemin, 'utf8');
        for (const m of source.matchAll(/^\s*<(ClientPicker|ClientRoleSection)\s*\n([\s\S]*?)onSelect=/gm)) {
            selecteurs++;
            if (!/\bnature=/.test(m[2]) && !m[2].includes('libelleRepresentant(')) {
                const ligne = source.slice(0, m.index).split('\n').length + 1;
                defauts.push(`  ${path.relative(RACINE, chemin)}:${ligne} : <${m[1]}> sans \`nature\` (à placer avant onSelect)`);
            }
        }
    });
    parcourir(path.join(RACINE, 'resources/js'));

    if (defauts.length > 0) {
        console.error(`\n${defauts.length} carte(s) où l'on désignerait la mauvaise sorte de fiche :\n\n${defauts.join('\n')}`);
        process.exit(1);
    }

    console.log(
        `Q. ${compte.societe} carte(s) de société, ${compte.les_deux} admettant les deux, ${compte.personne} de personne — ` +
        `${selecteurs} sélecteur(s) les distinguent.`,
    );
}

// ── R. Une société qui vend ou achète est représentée, et une quantité s'écrit en lettres ──────────
//
// `requisSi` rend une case obligatoire selon une autre réponse. Il est résolu par `getVisibleFields`,
// seul passage commun au rendu et aux blocages : on vérifie les deux formes, section et ligne.
{
    const ecartsR = [];
    const bloque = (champs, valeurs, cle) =>
        blocantsEtape({ ...BASE_M, visibleFields: getVisibleFields(champs, valeurs), formValues: valeurs }).some((b) => b.cle === cle);

    for (const nom of ['vente_immeuble', 'vente_sans_titre', 'vente_meubles']) {
        for (const [prefixe, bloc] of [['pp', 'co_vendeurs'], ['acq', 'co_acquereurs']]) {
            for (const [nature, attendu] of [['Personne morale', true], ['Personne physique', false]]) {
                if (bloque(QUESTIONNAIRES[nom], { [`${prefixe}.type_personne`]: nature }, `${prefixe}.est_represente`) !== attendu)
                    ecartsR.push(`  ${nom} → ${prefixe} (${nature})`);
                if (bloque(QUESTIONNAIRES[nom], { [bloc]: [{ type_personne: nature }] }, `${bloc}.0.est_represente`) !== attendu)
                    ecartsR.push(`  ${nom} → ${bloc} (${nature})`);
            }
        }
    }
    for (const [n, mot] of [['01', 'UN'], [21, 'VINGT ET UN'], [71, 'SOIXANTE ET ONZE'], [80, 'QUATRE-VINGTS'], [81, 'QUATRE-VINGT-UN'], [91, 'QUATRE-VINGT-ONZE'], [200, 'DEUX CENTS'], [215, 'DEUX CENT QUINZE'], ['', '']]) {
        if (quantiteEnLettres(n) !== mot) ecartsR.push(`  ${n} → « ${quantiteEnLettres(n)} » au lieu de « ${mot} »`);
    }
    const une = completerLigne('article', { quantite: '1', designation: 'SCIE' }, 'quantite');
    if (une.quantite !== '01' || une.quantite_lettres !== 'UN') ecartsR.push('  quantité 1 → « 01 / UN » attendu');
    if (completerLigne('article', { ...une, quantite_lettres: 'UNE' }, 'designation').quantite_lettres !== 'UNE') ecartsR.push('  « UNE » écrit à la main est perdu');

    if (ecartsR.length > 0) {
        console.error(`\nVente, règles de saisie en défaut :\n\n${ecartsR.join('\n')}`);
        process.exit(1);
    }
    console.log('R. Ventes : une société exige un représentant, une personne non ; quantités en lettres justes.');
}

// ── S. Un représentant survit à la réouverture du questionnaire ────────────────────────────────
//
// La fenêtre de modification ne rattachait ni la fiche du représentant d'une section, ni la partie
// du représentant d'une ligne : enregistrer sans rien toucher vidait l'une et recréait l'autre.
{
    const ecartsS = [];
    let representesS = 0;
    const fiche = { ...ficheTest('physique'), id: 7 };

    for (const [nom, champs] of Object.entries(QUESTIONNAIRES)) {
        const sections = groupFieldsBySection(champs).filter((g) => g.clientRole && g.fields[0].type !== 'repeatable'
            && g.fields.some((f) => f.id.endsWith('.est_represente')));
        const blocs = champs.filter((f) => f.type === 'repeatable' && f.clientRole && f.fields.some((c) => c.id === 'est_represente'));

        for (const [role, prefixe, bloc] of [
            ...sections.map((g) => [g.clientRole, g.fields[0].id.split('.')[0], null]),
            ...blocs.map((f) => [f.clientRole, null, f.id]),
        ]) {
            representesS++;
            const parties = [
                { id: 1, role, donnees_index: bloc ? 0 : null, client: null, representation: { representant_id: 2 } },
                { id: 2, role: 'mandataire', client: fiche },
            ];
            const identite = { prenom_nom: 'ZZREPRESENTE Test', denomination: 'ZZREPRESENTE', est_represente: true, representation_motif: 'Procuration' };
            const donnees = bloc
                ? { [bloc]: [{ ...identite, repr_prenom_nom: 'ZZ' }] }
                : Object.fromEntries(Object.entries({ ...identite, repr_prenom_nom: 'ZZ' }).map(([k, v]) => [`${prefixe}.${k}`, v]));

            const payload = buildPartiesPayload(champs, attachPartieIds(champs, donnees, parties), initialClientLinks(champs, parties), {}, {}, parties);
            const representant = payload.find((p) => p.role === 'mandataire');
            if (representant?.client_id !== 7 || representant?.partie_id !== 2)
                ecartsS.push(`  ${nom} → ${bloc ?? prefixe} : fiche ${representant?.client_id}, partie ${representant?.partie_id}`);
        }
    }

    if (ecartsS.length > 0) {
        console.error(`\nReprésentant perdu à la réouverture :\n\n${ecartsS.join('\n')}`);
        process.exit(1);
    }
    console.log(`S. ${representesS} partie(s) représentable(s) — le représentant garde sa fiche et ses pièces à la réouverture.`);
}

// ── T. Une vente par des héritiers part au serveur comme elle s'affiche ───────────────────────
//
// Le choix « Héritiers (succession) » retire le vendeur du formulaire **et** de l'envoi ; un héritier
// représenté par un autre ne crée pas une seconde personne ; et rien n'est perdu à la réouverture.
{
    const ecartsT = [];
    const attendre = (condition, message) => { if (!condition) ecartsT.push(`  ${message}`); };
    const heritier = (nom, plus = {}) => ({ prenom_nom: nom, civilite: 'M.', lien: 'Fils', ...plus });

    for (const nomQ of ['vente_immeuble', 'vente_sans_titre']) {
        const champs = QUESTIONNAIRES[nomQ];
        const valeurs = {
            'pp.type_personne': 'Héritiers (succession)', 'pp.prenom_nom': 'Zz ANCIEN', co_vendeurs: [{ prenom_nom: 'Zz AUTRE' }],
            'succ.branches': [{ civilite: 'M.', nom: 'Zz BRANCHE' }],
            'succ.heritiers': [
                // Représenté par une ligne qui vient **après** lui.
                heritier('Zz UN', { est_represente: true, repr_qui: 'Un autre héritier', repr_heritier: 'Zz DEUX', representation_motif: 'Procuration', repr_titre_date: '01/02/2026' }),
                heritier('Zz DEUX', { administrateur: true }),
                heritier('Zz TROIS', { branche: 'Zz BRANCHE', est_represente: true, repr_qui: 'Un tiers', repr_prenom_nom: 'Zz TIERS', representation_motif: 'Procuration' }),
            ],
        };
        const visibles = getVisibleFields(champs, valeurs);
        const vus = new Set(visibles.map((f) => f.id));
        attendre(!vus.has('pp.prenom_nom') && !vus.has('co_vendeurs') && !vus.has('pp.pv_date') && vus.has('pp.type_personne'), `${nomQ} : la carte du vendeur ordinaire reste affichée`);
        attendre(vus.has('succ.jugement_numero') && !vus.has('bien.origine_mode'), `${nomQ} : jugement absent ou origine redemandée`);
        const sections = groupFieldsBySection(visibles);
        for (const [section, premier] of [['Origine de propriété', 'bien.arrete_numero'], ['Paiement du prix aux héritiers', 'prix.beneficiaire'], ['Défunt', 'succ.defunt_civilite']]) {
            attendre(sections.find((s) => s.name === section)?.fields[0].id === premier, `${nomQ} : la carte « ${section} » ne s'ouvre pas sur ${premier}`);
        }
        attendre(sections.every((s) => s.name !== 'Paiement du prix aux héritiers' || s.fields.every((f) => f.id.startsWith('prix.'))), `${nomQ} : un champ étranger dans la carte du paiement`);

        const ordinaire = new Set(getVisibleFields(champs, {}).map((f) => f.id));
        attendre(![...ordinaire].some((id) => /^(succ|pvf|prix)\./.test(id)), `${nomQ} : une vente ordinaire montre la succession`);
        attendre(getVisibleFields(champs, { 'bien.origine_mode': 'Héritage' }).some((f) => f.id === 'succ.jugement_numero'), `${nomQ} : le jugement n'est pas demandé pour un héritage`);

        const envoi = purgerChampsInvisibles(champs, valeurs);
        attendre(envoi['pp.prenom_nom'] === undefined && envoi.co_vendeurs === undefined, `${nomQ} : l'ancien vendeur part au serveur`);
        const parties = buildPartiesPayload(champs, envoi, {});
        const de = (nom) => parties.find((p) => p.nom === nom);
        attendre(parties.map((p) => p.role).sort().join() === 'heritier,heritier,heritier,mandataire', `${nomQ} : parties envoyées [${parties.map((p) => p.role)}]`);
        attendre(de('Zz UN')?.represente_par_cle && de('Zz UN').represente_par_cle === de('Zz DEUX')?.cle_locale, `${nomQ} : le représentant héritier n'est pas relié`);
        attendre(de('Zz UN')?.representation_titre_date === '2026-02-01', `${nomQ} : la date de la procuration se perd`);
        attendre(de('Zz TROIS')?.represente_par_cle === de('Zz TIERS')?.cle_locale, `${nomQ} : le représentant tiers n'est pas relié`);

        // Réouverture : la ligne garde sa partie, sans reprendre l'autre héritier comme représentant.
        const enBase = [
            { id: 1, role: 'heritier', donnees_index: 0, representation: { representant_id: 2 } },
            { id: 2, role: 'heritier', donnees_index: 1, client: { id: 9, type: 'physique', prenom_nom: 'Zz DEUX' } },
        ];
        const rouvert = attachPartieIds(champs, valeurs, enBase)['succ.heritiers'][0];
        attendre(rouvert.partie_id === 1 && !rouvert.representant_partie_id && !rouvert.representant_client, `${nomQ} : la réouverture prend l'héritier pour un mandataire`);

        attendre(anomaliesSuccession(valeurs).length === 0, `${nomQ} : une succession correcte est refusée`);
        const bloque = (heritiers, branches, cle) => blocantsEtape({ ...BASE_M, visibleFields: visibles, formValues: { ...valeurs, 'succ.heritiers': heritiers, 'succ.branches': branches } }).some((b) => b.cle === cle);
        attendre(bloque([heritier('Zz A')], [], 'succ.heritiers'), `${nomQ} : aucun administrateur ne bloque pas`);
        attendre(bloque([heritier('Zz A', { administrateur: true }), heritier('Zz B', { administrateur: true })], [], 'succ.heritiers'), `${nomQ} : deux administrateurs ne bloquent pas`);
        attendre(!bloque([heritier('Zz A', { administrateur: true })], [], 'succ.heritiers'), `${nomQ} : un administrateur bloque`);
        attendre(bloque([heritier('Zz A', { branche: 'Zz PERDUE' })], [], 'succ.heritiers.0.branche'), `${nomQ} : une branche inconnue passe`);
        attendre(bloque([heritier('Zz A'), heritier('zz  a')], [], 'succ.heritiers.1.prenom_nom'), `${nomQ} : deux homonymes passent`);
        attendre(bloque([heritier('Zz A')], [{ nom: 'Zz VIDE' }], 'succ.branches.0.nom'), `${nomQ} : une branche vide passe`);
    }
    attendre(!QUESTIONNAIRES.vente_meubles[0].options.includes('Héritiers (succession)'), 'vente_meubles propose les héritiers');

    if (ecartsT.length > 0) {
        console.error(`\nVente par des héritiers, écarts :\n\n${ecartsT.join('\n')}`);
        process.exit(1);
    }
    console.log('T. Vente par des héritiers : cartes, envoi, représentation et réouverture justes.');
}
