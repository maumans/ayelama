// Dictionnaire des balises PAR TYPE D'ACTE, pour une personne extérieure qui balise les
// documents sans connaître l'application (kit `docs/kit-balisage/`).
//
//   node tools/kit-balisage/dictionnaire.mjs <sortie.json>
//
// Pourquoi pas `balises-resolvables.txt` : cette liste est l'union de tous les questionnaires.
// `${ger.prenom_nom}` y est valide, et pourtant vide dans un acte de SARL. Ici chaque balise est
// rattachée aux types d'acte où elle se remplit, avec un libellé et un exemple fictif.
//
// ⚠️ Garde-fou : l'union calculée ici doit être EXACTEMENT `balises-resolvables.txt`. Une balise
// ajoutée au moteur et oubliée ici fait échouer le script, plutôt que de manquer au kit.

import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { pathToFileURL } from 'node:url';

const RACINE = path.resolve(import.meta.dirname, '../..');
const SORTIE = process.argv[2];

// Même contournement de l'alias Vite que tools/generer-balises-resolvables.mjs.
const temp = path.join(RACINE, 'node_modules/.cache-kit-balisage');
fs.rmSync(temp, { recursive: true, force: true });
fs.mkdirSync(temp, { recursive: true });
const copier = (rel, f = (t) => t) => {
    const cible = path.join(temp, path.basename(rel));
    fs.writeFileSync(cible, f(fs.readFileSync(path.join(RACINE, rel), 'utf8')).replace(/'@\/lib\/([a-zA-Z]+)'/g, "'./$1.js'"));
    return pathToFileURL(cible).href;
};
copier('resources/js/lib/dates.js');
const urlClient = copier('resources/js/lib/clientFields.js');
const urlQ = copier('resources/js/data/questionnaires.js');
const { QUESTIONNAIRES, TYPE_ACTE_CODE_MAP } = await import(urlQ);
const { suffixesIdentite } = await import(urlClient);
fs.rmSync(temp, { recursive: true, force: true });

const TITRES = {
    creation_sarlu: 'SARLU', creation_sarl: 'SARL', creation_sa: 'SA', creation_sau: 'SAU', creation_sas: 'SAS',
    creation_sasu: 'SASU', creation_snc: 'SNC', creation_gie: 'GIE', creation_succursale: 'Succursale',
    dissolution: 'Dissolution', vente_immeuble: 'Vente avec titre foncier', vente_sans_titre: 'Vente sans titre foncier',
    bail_habitation: "Bail d'habitation", bail_commercial: 'Bail commercial', bail_construction: 'Bail à construction',
    hypotheque_conv: 'Hypothèque', mainlevee: "Mainlevée d'hypothèque", modification: 'Modification de société',
};

// ── Libellés des suffixes d'identité projetés depuis la fiche client ─────────────────────────
const LIBELLES = {
    civilite: 'Civilité (abrégée)', prenom_nom: 'Nom et prénoms', nom: 'Nom', prenoms: 'Prénoms seuls',
    nom_famille: 'Nom de famille seul, en capitales', nom_famille_majuscule: 'Nom de famille en capitales',
    ne_a: 'Lieu de naissance', date_naissance: 'Date de naissance', nationalite: 'Nationalité',
    situation_matrimoniale: 'Situation matrimoniale', regime_matrimonial: 'Régime matrimonial',
    demeurant_ville: 'Ville de résidence', commune: 'Commune de résidence', quartier: 'Quartier de résidence',
    pays: 'Pays de résidence', adresse: 'Adresse sur une ligne (quartier, commune, ville)', domicile: 'Domicile sur une ligne',
    piece_type: "Type de pièce d'identité", piece_numero: 'Numéro de la pièce', cni: "Numéro de la pièce d'identité",
    piece_delivree_le: 'Date de délivrance de la pièce', piece_delivree_a: 'Lieu de délivrance de la pièce',
    piece_expire_le: "Date d'expiration de la pièce", telephone: 'Téléphone', email: 'E-mail', profession: 'Profession',
    denomination: 'Dénomination (personne morale)', forme: 'Forme juridique (personne morale)', rccm: 'Numéro RCCM (personne morale)',
    type_personne: 'Personne physique ou morale', representant_legal: 'Représentant légal (personne morale)',
    identite_notariale: 'Comparution complète déjà rédigée', nif: 'NIF', siege: 'Siège (personne morale)',
    capital: 'Capital (personne morale)', motif: 'Titre de la représentation', qualite: 'Qualité du représentant',
    titre_forme: 'Forme de la procuration', titre_date: 'Date de la procuration',
    titre_autorite: 'Autorité qui a reçu la procuration', titre_reference: 'Décision qui institue la mesure',
    nom_pere: 'Nom du père', nom_mere: 'Nom de la mère', sigle: 'Sigle', registre: 'Registre',
    ville: 'Ville', siege_quartier: 'Quartier du siège', siege_commune: 'Commune du siège', siege_ville: 'Ville du siège',
    representant_qualite: 'Qualité du représentant légal', representant_nom: 'Nom du représentant légal (personne morale)',
};
const EXEMPLES = {
    civilite: 'M.', prenom_nom: 'Ibrahima EXEMPLE', nom: 'Ibrahima EXEMPLE', prenoms: 'Ibrahima', nom_famille: 'EXEMPLE',
    ne_a: 'Kindia', nationalite: 'Guinéenne', situation_matrimoniale: 'Célibataire', demeurant_ville: 'Conakry',
    commune: 'Ratoma', quartier: 'Nongo', pays: 'Guinée', adresse: 'Nongo, Ratoma, Conakry', domicile: 'Nongo, Ratoma, Conakry',
    piece_type: 'Passeport', piece_numero: 'X0000000', cni: 'X0000000', piece_delivree_a: 'Conakry',
    telephone: '600 00 00 00', email: 'exemple@exemple.com', profession: 'Ingénieur', denomination: 'SOCIÉTÉ EXEMPLE',
    qualite: 'Gérant', fonction: 'Directeur Général', representant_legal: 'Ibrahima EXEMPLE',
    comparution: '« non présent, mais représenté par… » (vide si la personne est présente)',
};
const DATE = { '': '15/03/1990', _jma: '15/03/1990', _lettres: 'QUINZE MARS MILLE NEUF CENT QUATRE-VINGT-DIX', _texte: 'quinze Mars mille neuf cent quatre-vingt-dix', _court: '15 Mars 1990' };
const DATE_NOTE = { _jma: 'en chiffres', _lettres: 'en lettres, capitales', _texte: 'rédigée (état civil)', _court: 'jour chiffré, mois en lettres' };
const CIVILITE = {
    civilite_longue: ['Civilité en toutes lettres', 'Monsieur'], ne: ['Né / Née selon la personne', 'Né'],
    accord: ['Accord : « e » au féminin, rien au masculin', 'e'], lequel: ['Lequel / Laquelle', 'Lequel'],
    il: ['Il / Elle', 'Il'], le: ['le / la (article)', 'le'],
};
const MILLIERS = ['nombre_parts', 'nombre_actions', 'superficie', 'avance_loyer', 'augmentation_montant', 'diminution_montant', 'montant_souscrit', 'prix_cession', 'prix_paye'];
const points = (n) => String(n).replace(/\B(?=(\d{3})+$)/g, '.');
const dernier = (id) => id.split('.').pop();
const lettres = new Set(); // nombres à écrire en lettres par le vrai moteur (PHP)
const L = (n, bas = false) => { lettres.add(+n); return `@@${bas ? 'l' : 'L'}${+n}@@`; };

// ── Balises de tout acte ─────────────────────────────────────────────────────────────────────
const OFFICE = [
    ['office.notaire', 'Nom du notaire', 'Maître Ayelama BAH'], ['office.titre', 'Titre', 'Notaire'],
    ['office.charge', 'Numéro de la charge', 'n°21'], ['office.residence', 'Résidence', 'Ratoma'],
    ['office.adresse', "Adresse de l'étude", 'Nongo, 3ème Etage, Immeuble VISTA BANK'], ['office.bp', 'Boîte postale', 'BP 2668/2868'],
    ['office.commune', "Commune de l'étude", 'Commune de Ratoma/Lambanyi'], ['office.ville', "Ville de l'étude", 'Conakry'],
    ['office.telephones', "Téléphones de l'étude", '622 49 69 44 / 664 20 96 07 / 655 61 38 38'],
    ['office.email', "E-mail de l'étude", 'ayelama.bah@notaire-guinee.com'],
];
const ACTE = [
    ['date_acte_lettres', "Date de l'acte : jour et mois en lettres, SANS l'année", 'QUINZE MARS'],
    ['annee_lettres', "Année de l'acte en lettres", 'DEUX MILLE VINGT-SIX'],
    ['date_acte_lettres_complete', "Date de l'acte complète, en lettres", 'QUINZE MARS DEUX MILLE VINGT-SIX'],
    ['date_acte_court', "Date de l'acte, mois en lettres", '15 Mars 2026'], ['date_acte_jma', "Date de l'acte en chiffres", '15/03/2026'],
    ['acte.annee', "Année de l'acte en chiffres", '2026'],
    ['acte.nb_pages_lettres', "Nombre de pages de l'acte, en lettres", 'TRENTE-DEUX'], ['acte.nb_pages', "Nombre de pages de l'acte", '32'],
    ['dossier.objet', "Objet du dossier, tel que saisi à l'ouverture", 'Constitution de la société'],
    ['dossier.reference', 'Référence interne du dossier', 'SOC-2026-0042'],
    ['acte.numero', "Référence interne de l'acte", '', "Ne pas employer : l'application imprime elle-même le numéro d'étude en première page."],
    ['acte.reference', "Référence interne de l'acte", '', "Ne pas employer : l'application imprime elle-même le numéro d'étude en première page."],
];
const TARD = "Connu seulement après la formalité : vide (ou pointillés) à la première édition de l'acte.";
const RETOUR = [
    ['retour.rccm_numero', 'Numéro RCCM délivré par le greffe', 'GN.TCC.2026.B.00000'], ['retour.rccm_date', 'Date du RCCM délivré', DATE],
    ['retour.nif', 'NIF délivré', '000000000'], ['retour.jal_journal', "Journal de l'insertion", 'Journal Officiel'],
    ['retour.jal_date_parution', "Date de parution de l'insertion", DATE], ['retour.depot_greffe_numero', 'Numéro du dépôt au greffe', '000'],
    ['retour.quittance_numero', "Numéro de la quittance d'enregistrement", '000'],
    ['retour.declaration_modificative_numero', 'Numéro de la déclaration modificative', '000'],
    ['retour.montant_droits', "Droits d'enregistrement payés", '1.000.000'],
];

const communes = new Map();
const poserCommun = (section, [b, l, ex, note], niveau) => communes.set(b, { b, l, ex, section, niveau: note?.startsWith('Ne pas') ? 'À éviter' : niveau, note: note ?? '' });
OFFICE.forEach(x => poserCommun("L'étude (tous les actes)", x, 'Courant'));
ACTE.forEach(x => poserCommun("L'acte et sa date (tous les actes)", x, 'Courant'));
for (const [b, l, ex] of RETOUR) {
    if (ex === DATE) for (const s of ['', '_jma', '_lettres']) poserCommun('Retour des formalités (tous les actes)', [b + s, l + (DATE_NOTE[s] ? `, ${DATE_NOTE[s]}` : ''), DATE[s], TARD], 'Rare');
    else poserCommun('Retour des formalités (tous les actes)', [b, l, ex, TARD], 'Rare');
}

// ── Un type d'acte ───────────────────────────────────────────────────────────────────────────
function pourType(cle, champs) {
    const d = new Map();
    const constitution = cle.startsWith('creation_');
    const poser = (b, l, ex, o = {}) => { if (!d.has(b)) d.set(b, { b, l, ex, niveau: 'Courant', note: '', bloc: '', ...o }); };
    const a = (b) => d.has(b);

    const ajouter = (id, f, o) => {
        const s = dernier(id);
        const identite = s.replace(/^repr_/, '');
        const type = f.type;
        let ex = EXEMPLES[identite] ?? String(f.placeholder ?? '').replace(/^Ex\s*:\s*/, '');
        if (f.options?.length && !['civilite', 'fonction'].includes(identite)) ex = typeof f.options[0] === 'object' ? (f.options[0].label ?? '') : f.options[0];
        if (f.options?.length && identite === 'fonction') ex = f.options[0];
        if (type === 'date') ex = DATE[''];
        if (type === 'time') ex = '10:30';
        if (id === 'mode_traitement') o = { ...o, niveau: 'À éviter' };
        // Certains exemples de l'application viennent de dossiers réels : aucun nom ne sort dans le kit.
        ex = String(ex).replace(/^((?:Monsieur|Madame) )?\p{Lu}\p{Ll}+ \p{Lu}{2,}\b/u, '$1Ibrahima EXEMPLE');
        if (s === 'siege_complement') ex = 'Immeuble Exemple, 4ème étage';
        if (/mosqu/i.test(ex)) ex = 'Nongo';
        const notes = [];
        if (f.options?.length) notes.push('Valeurs possibles : ' + f.options.map(x => x?.label ?? x).join(' / '));
        if (type === 'checkbox') { poser(id, f.label, '', { ...o, niveau: 'À éviter', note: 'Case à cocher du questionnaire : ne donne pas de texte utilisable.' }); return; }
        const nombre = type === 'number' || s.endsWith('_chiffres');
        const n = nombre ? (+String(ex).replace(/\D/g, '') || (/parts|actions/.test(s) ? 100 : /annees|duree/.test(s) ? 3 : 10000000)) : null;
        if (nombre) ex = (s.endsWith('_chiffres') || MILLIERS.includes(s)) ? points(n) : String(n);
        if (constitution && ['soc.denomination', 'soc.siege_quartier', 'soc.siege_commune', 'soc.siege_ville', 'mere.denomination', 'mere.siege', 'mere.pays'].includes(id)) {
            ex = (id.endsWith('denomination') ? 'Société Exemple' : ex).toUpperCase(); notes.push("Toujours en capitales dans l'acte.");
        }
        poser(id, f.label, ex, { ...o, note: notes.join(' ') });
        const v = { ...o };
        if (type === 'date') for (const x of ['_court', '_texte', '_jma', '_lettres']) poser(id + x, `${f.label}, ${DATE_NOTE[x]}`, DATE[x], v);
        if (id.endsWith('.civilite')) {
            const p = id.slice(0, -8);
            for (const [x, [l, e]] of Object.entries(CIVILITE)) poser(p + x, l, e, v);
        }
        if (id.endsWith('heure')) { poser(`${id}_lettres`, `${f.label}, en lettres`, 'DIX HEURES TRENTE', v); poser(`${id}_formate`, `${f.label}, en chiffres`, '10 h 30', v); }
        if (id.endsWith('_chiffres')) {
            poser(id.replace('_chiffres', '_lettres'), `${f.label}, en lettres`, L(n), { ...v, note: "La devise ou l'unité s'écrit dans le document." });
            poser(id.replace('_chiffres', '_formate'), `${f.label} (identique à _chiffres)`, points(n), { ...v, niveau: 'Rare' });
        }
    };

    const emplacements = new Map(); let prefixe = null; let section = '';
    for (const f of champs) {
        if (f.type === 'repeatable') {
            const o = { section: `Liste : ${f.label}`, bloc: f.id };
            poser(f.id, `DÉBUT de la liste « ${f.label} » (fin : \${/${f.id}})`, '', { ...o, note: 'Seule dans son paragraphe. Inutile dans une ligne de tableau.' });
            poser(`${f.id}.numero`, 'Rang dans la liste', '1', o);
            for (const s of f.fields ?? []) ajouter(`${f.id}.${s.id}`, s, { ...o, niveau: /^(repr_|est_|representation)/.test(s.id) ? 'Rare' : 'Courant' });
            if ((f.fields ?? []).some(s => s.id === 'parts_chiffres')) {
                poser(`${f.id}.parts_debut`, 'Première part numérotée', '1', o); poser(`${f.id}.parts_fin`, 'Dernière part numérotée', '50', o);
                ajouter(`${f.id}.apport_chiffres`, { type: 'number', label: 'Apport (parts × valeur nominale)', placeholder: '25000000' }, o);
            }
            if (f.clientRole) emplacements.set(f.id, o);
            continue;
        }
        if (f.section) { section = f.section; prefixe = f.id.includes('.') ? f.id.split('.')[0] : null; }
        const o = { section };
        if (f.clientRole && prefixe) emplacements.set(prefixe, o);
        ajouter(f.id, f, { ...o, niveau: /\.(repr_|est_|representation)/.test(f.id) ? 'Rare' : 'Courant' });
    }
    for (const [e, o] of emplacements) {
        const rare = { ...o, niveau: 'Rare', note: 'Vide si aucune fiche client n’est liée.' };
        poser(`${e}.comparution`, 'Mention de comparution', EXEMPLES.comparution, o);
        poser(`${e}.nom_famille`, LIBELLES.nom_famille, 'EXEMPLE', { ...o, note: rare.note });
        poser(`${e}.prenoms`, LIBELLES.prenoms, 'Ibrahima', { ...o, note: rare.note });
        poser(`${e}.identite_notariale`, LIBELLES.identite_notariale, '', rare);
        // Une fiche client liée projette TOUTE l'identité, même les champs que ce questionnaire ne
        // déclare pas (ClientProjectionService) : les baux emploient ainsi `${pp.ne_a}`.
        for (const s of suffixesIdentite()) {
            if (!LIBELLES[s]) throw new Error(`Libellé manquant pour le suffixe ${s}`);
            const avant = new Set(d.keys());
            ajouter(`${e}.${s}`, { type: /^(date_|piece_delivree_le|piece_expire_le)/.test(s) ? 'date' : 'text', label: LIBELLES[s] }, rare);
            for (const b of d.keys()) if (!avant.has(b)) d.get(b).fiche = true;
        }
        for (const s of [...suffixesIdentite(), 'motif', 'qualite', 'titre_forme', 'titre_date', 'titre_autorite', 'titre_reference']) {
            if (!LIBELLES[s]) throw new Error(`Libellé manquant pour le suffixe ${s}`);
            ajouter(`${e}.repr_${s}`, { type: s === 'titre_date' ? 'date' : 'text', label: `Représentant — ${LIBELLES[s]}` }, rare);
        }
    }

    // Dérivées à la racine.
    const soc = { section: champs.find(f => f.id?.startsWith('soc.') && f.section)?.section ?? 'Société' };
    for (const p of ['pp', 'ger', 'acq', 'loc', 'liquidateur']) if ([...d.keys()].some(b => b.startsWith(p + '.'))) poser(`${p}.adresse`, LIBELLES.adresse, EXEMPLES.adresse, { section: d.get([...d.keys()].find(b => b.startsWith(p + '.'))).section });
    for (const [c, l] of [['nombre_parts', 'Nombre de parts'], ['nombre_actions', "Nombre d'actions"], ['premier_exercice_annee', "Année de clôture du 1er exercice"]]) {
        if (a(`soc.${c}`)) poser(`soc.${c}_lettres`, `${l}, en lettres`, L(c.includes('annee') ? 2027 : 100), soc);
    }
    if (a('soc.objet_social')) {
        const o = { section: 'Liste : activités (objet social)', bloc: 'soc.activites' };
        poser('soc.activites', "DÉBUT de la liste des activités (fin : ${/soc.activites})", '', { ...o, note: 'Seule dans son paragraphe.' });
        poser('soc.activites.libelle', 'Une activité par ligne', "L'import et l'export", o);
        poser('soc.objet_social_ligne', 'Objet social sur une seule ligne', "L'import et l'export, le commerce général", soc);
        d.get('soc.objet_social').note = 'Préférer la liste ${soc.activites} ou ${soc.objet_social_ligne}.';
    }
    if (a('associes') || a('actionnaires') || (constitution && a('pp.prenom_nom'))) poser('soc.souscripteurs', 'Décompte des associés', 'deux (02) personnes physiques', soc);
    if (a('soc.duree')) poser('soc.duree_lettres', 'Durée en lettres (minuscules)', 'quatre-vingt-dix-neuf', soc);
    if (constitution && !['creation_succursale'].includes(cle) || a('soc.forme')) poser('soc.forme_libelle', 'Forme sociale en toutes lettres', 'Société à Responsabilité Limitée', soc);
    if (a('soc.date_debut_activite')) poser('soc.date_debut_activite_rccm', "Début d'activité pour le RCCM (pointillés si inconnue)", '………… 2026', soc);
    if (a('bail.duree_chiffres') && a('bail.date_prise_effet')) poser('bail.date_fin', 'Fin du bail (calculée)', '14/03/2029', { section: d.get('bail.duree_chiffres').section });
    if (cle === 'dissolution') {
        poser('soc.mention_liquidation', 'Mention d’état de la société', '(EN LIQUIDATION)', soc);
        poser('dissolution.duree_reduite', 'Durée réellement écoulée (calculée)', 'deux ans trois mois', { section: 'Décision de dissolution' });
        poser('dissolution.date_expiration', 'Date d’expiration (calculée)', '15/03/2026', { section: 'Décision de dissolution' });
    }

    if (cle === 'creation_succursale') {
        const mere = { section: 'Société mère' }, pv = { section: 'Procès-verbal de la société mère' };
        for (const [b, l, ex] of [['nom_complet', 'Dénomination suivie de la forme', 'EXEMPLE SAU'], ['forme_redigee', 'Forme en toutes lettres', 'Société Anonyme Unipersonnelle'],
            ['forme_capitales', 'Forme en capitales', 'SOCIÉTÉ ANONYME UNIPERSONNELLE'], ['capital_en_tete', 'Capital avec sa devise, en-tête', '10.000.000 DE FRANCS CFA'],
            ['capital_redige', 'Capital avec sa devise', '10.000.000 Francs CFA'], ['siege_redige', 'Siège et pays', 'Bamako, rue 12 (République du Mali)'],
            ['rccm_date_mention', 'Date du RCCM (ou rien)', ' en date du 15 Mars 2020']]) poser(`mere.${b}`, l, ex, mere);
        for (const [b, l, ex] of [['auteur', 'Qui décide', 'Actionnaire Unique'], ['auteur_sujet', 'Qui décide, début de phrase', 'L’actionnaire unique'],
            ['auteur_minuscule', 'Qui décide, dans la phrase', 'l’actionnaire unique'], ['de_auteur_capitales', 'De qui, en capitales', 'DE L’ACTIONNAIRE UNIQUE'],
            ['decide', 'Verbe accordé', 'décide'], ['donne', 'Verbe accordé', 'donne'], ['a_pris', 'Verbe accordé', 'a pris'],
            ['decision_capitales', 'Décision ou résolution', 'DECISION'], ['decisions', 'Décisions ou résolutions', 'décisions'], ['decisions_capitales', 'Décisions ou résolutions', 'DECISIONS'],
            ['signataires', 'Signataires', 'de la personne qui y est nommée'], ['annee_capitales', 'Année du PV en lettres', 'DEUX MILLE VINGT-SIX'], ['jour_capitales', 'Jour du PV en lettres', 'DOUZE JUIN'],
            ['date_capitales', 'Date du PV', '12 JUIN 2026'], ['pages_texte', 'Pages du PV', 'DEUX (02)'], ['heure_capitales', 'Heure du PV', 'DOUZE HEURES']]) poser(`pv.${b}`, l, ex, pv);
        poser('soc.siege_succursale', 'Siège de la succursale, rédigé (avec « fixé à »)', 'fixé à Almamya, Commune de Kaloum, Conakry (République de Guinée)', soc);
        poser('soc.siege_succursale_rccm', 'Siège de la succursale pour le RCCM', 'ALMAMYA, COMMUNE DE KALOUM, CONAKRY (REPUBLIQUE DE GUINEE)', soc);
        const ger = { section: d.get('ger.prenom_nom').section };
        personneSau('ger', ger); personneSau('mere_associes');
        for (const [e, o] of [['ger', ger], ['mere_associes', { section: d.get('mere_associes').section, bloc: 'mere_associes' }]]) {
            poser(`${e}.piece_titre`, "Pièce d'identité avec son article", 'de la Carte d’identité CEDEAO', o); poser(`${e}.piece_accord`, "Accord de « délivré » avec la pièce : « e » ou rien", 'e', o);
        }
    }

    // Sous-listes : les mêmes lignes, filtrées.
    const decliner = (source, sous, titre) => {
        const o = { section: `Liste : ${titre}`, bloc: sous };
        poser(sous, `DÉBUT de la liste « ${titre} » (fin : \${/${sous}})`, '', { ...o, note: 'Mêmes champs que la liste ' + source + ', filtrés. Disparaît si personne n’est concerné.' });
        for (const x of [...d.values()]) if (x.b.startsWith(source + '.')) poser(sous + x.b.slice(source.length), x.l, x.ex, { ...o, niveau: x.niveau, note: x.note });
    };
    if (cle === 'creation_succursale') {
        decliner('mere_associes', 'mere_associes_physiques', 'Associés de la société mère, personnes physiques seulement');
        decliner('mere_associes', 'mere_associes_morales', 'Associés de la société mère, sociétés seulement');
        // Seule la fiche projette ces champs-là, jamais une ligne de ce bloc : ils resteraient vides.
        for (const sous of ['mere_associes_physiques', 'mere_associes_morales']) {
            for (const s of ['denomination', 'representant_nom', 'ville', 'siege_quartier', 'siege_commune', 'siege_ville', 'siege', 'telephone', 'email', 'adresse']) d.delete(`${sous}.${s}`);
        }
        d.delete('mere_associes_morales.prenom_nom'); d.delete('mere_associes_morales.piece_numero');
        const ph = { section: 'Liste : Associés de la société mère, personnes physiques seulement', bloc: 'mere_associes_physiques' };
        poser('mere_associes_physiques.designation', 'Civilité et nom', 'Monsieur Ibrahima EXEMPLE', ph);
        poser('mere_associes_physiques.qualite', 'Qualité (vide pour une personne physique)', '', { ...ph, niveau: 'À éviter' });
        poser('mere_associes_physiques.actionnaire_accord', "Accord : « e » ou rien", 'e', ph);
        poser('mere_associes_morales.representant', 'Représentant et sa qualité', 'Madame Aïssatou EXEMPLE, Directrice Générale', { section: 'Liste : Associés de la société mère, sociétés seulement', bloc: 'mere_associes_morales' });
    }
    const aPlat = (source, p, titre) => { for (const x of [...d.values()]) if (x.b.startsWith(source + '.')) poser(p + x.b.slice(source.length), x.l, x.ex, { section: `${titre} (une seule personne)`, niveau: x.niveau, note: x.note }); };
    const SA = cle === 'creation_sa' || cle === 'creation_sau';
    if (a('dirigeants')) {
        const o = { section: d.get('dirigeants').section, bloc: 'dirigeants' };
        poser('dirigeants.fonction_accordee', 'Fonction, accordée au féminin pour la présidence', 'Présidente', o);
        const sas = SA ? { ...o, niveau: 'À éviter', note: 'Vide pour une SA ou une SAU.' } : o;
        poser('dirigeants.mandat_texte', 'Durée du mandat rédigée', 'pour une durée de cinq (05) ans', sas);
        poser('dirigeants.mandat_debut', 'Durée du mandat, 1re moitié', 'pour une durée de ', { ...sas, note: sas.note || 'Avec mandat_duree, pour ne mettre que la durée en gras.' });
        poser('dirigeants.mandat_duree', 'Durée du mandat, 2de moitié', 'cinq (05) ans', sas);
        if (SA) {
            poser('dirigeants.fonction_sigle', 'Fonction en sigle', 'DG', o); poser('dirigeants.fonction_capitales', 'Fonction en capitales', 'DIRECTEUR GÉNÉRAL', o);
            poser('dirigeants.fonction_sigle_parentheses', 'Sigle entre parenthèses', '(DG)', o);
        }
        decliner('dirigeants', 'president', 'Président seul'); decliner('dirigeants', 'directeurs_generaux', 'Directeurs Généraux seuls');
        decliner('dirigeants', 'directeurs_generaux_adjoints', 'Directeurs Généraux Adjoints seuls');
        if (SA) for (const x of [...d.values()]) if (x.b === 'president' || x.b.startsWith('president.')) { x.niveau = 'À éviter'; x.note = 'Le président d’une SA est dans ${pca.…}.'; }
    }
    if (SA) {
        const adm = { section: d.get('administrateurs').section, bloc: 'administrateurs' };
        poser('administrateurs.fonction_accordee', 'Fonction accordée', "Présidente du Conseil d'Administration", adm);
        poser('administrateurs.fonction_sigle', 'Fonction en sigle', 'PCA', adm);
        poser('administrateurs.fonction_capitales', 'Fonction en capitales', "PRÉSIDENTE DU CONSEIL D'ADMINISTRATION", adm);
        poser('administrateurs.fonction_sigle_parentheses', 'Sigle entre parenthèses', '(PCA)', adm);
        const act = { section: d.get('actionnaires').section, bloc: 'actionnaires' };
        poser('actionnaires.libere_pourcentage', 'Part libérée, en %', '54,20', act); poser('actionnaires.libere_pourcentage_lettres', 'Part libérée, en lettres', 'cinquante-quatre virgule vingt', act);
        poser('actionnaires.pourcentage_capital', 'Part du capital, en %', '14,5', act);
        poser('actionnaires.sigle_mention', 'Mention du sigle (disparaît sans sigle)', 'en abrégé « SE », ', act);
        poser('actionnaires.designation_capitales', 'Désignation complète en capitales', 'LA SOCIÉTÉ EXEMPLE, EN ABRÉGÉ « SE », SA', act);
        ajouter('actionnaires.souscrit_chiffres', { type: 'number', label: 'Montant souscrit', placeholder: '50000000' }, act);
        for (const [b, l, ex] of [
            ['capital_libere_pourcentage', 'Capital libéré, en %', '54,20'], ['capital_libere_pourcentage_lettres', 'Capital libéré, en lettres', 'cinquante-quatre virgule vingt'],
            ['nombre_souscripteurs', "Nombre d'actionnaires", '03'], ['nombre_souscripteurs_lettres', "Nombre d'actionnaires, en lettres", 'trois'],
            ['siege_texte', 'Siège rédigé (« ADRESSE DU SIÈGE : … »)', 'NONGO, COMMUNE DE RATOMA, CONAKRY, REPUBLIQUE DE GUINEE'],
            ['siege_en_tete', 'Siège pour l’en-tête (« SIÈGE SOCIAL : … »)', 'NONGO, COMMUNE DE RATOMA'],
            ['siege_fixe', 'Siège pour la phrase « Le siège est fixé … »', 'à NONGO, COMMUNE DE RATOMA, CONAKRY, REPUBLIQUE DE GUINEE'],
            ['liberation_texte', 'Étendue de la libération', 'partiellement de leur valeur nominale'],
            ['de_valeur_nominale_lettres', 'Valeur nominale en lettres, avec « de » ou « d’ »', 'd’UN MILLION'],
        ]) poser(`soc.${b}`, l, ex, soc);
        ajouter('soc.capital_a_liberer_chiffres', { type: 'number', label: 'Reste du capital à libérer', placeholder: '22900000' }, soc);
        const sur = { section: 'Liste : capital restant à libérer (0 ou 1 ligne)', bloc: 'liberation_surplus' };
        poser('liberation_surplus', 'DÉBUT du paragraphe présent seulement si le capital n’est pas entièrement libéré (fin : ${/liberation_surplus})', '', { ...sur, note: 'Seule dans son paragraphe.' });
        poser('liberation_surplus.numero', 'Rang', '1', { ...sur, niveau: 'Rare' });
        ajouter('liberation_surplus.montant_chiffres', { type: 'number', label: 'Montant restant à libérer', placeholder: '22900000' }, sur);
        const sea = { section: 'Séances (AG constitutive et premier conseil)', note: 'Pointillés automatiques si l’information n’est pas saisie.' };
        for (const [b, l, ex] of [
            ['ag_an', "AG : année en lettres", 'deux mille vingt-six'], ['ag_le', 'AG : jour et mois', '20 Février'], ['ag_ouverture', "AG : heure d'ouverture", '10 heures'],
            ['ag_cloture', 'AG : heure de clôture', '12 heures et 15 minutes'], ['ag_president', 'AG : président de séance', 'Monsieur Ibrahima EXEMPLE'],
            ['ag_convocateur', 'AG : auteur de la convocation', 'Monsieur Ibrahima EXEMPLE, Actionnaire majoritaire'], ['ag_scrutateur_1', 'AG : 1er scrutateur', 'Ibrahima EXEMPLE'],
            ['ag_scrutateur_2', 'AG : 2e scrutateur', 'Aïssatou EXEMPLE'], ['ag_secretaire', 'AG : secrétaire', 'Aïssatou EXEMPLE'],
            ['mandat_lettres', 'Mandat des administrateurs, en lettres', 'deux'], ['mandat', 'Mandat des administrateurs', '02'], ['mandat_fin', 'Dernier exercice du mandat', '2027'],
            ['second_exercice', 'Année du second exercice', '2028'], ['administrateurs', "Nombre d'administrateurs", '03'], ['administrateurs_lettres', "Nombre d'administrateurs, en lettres", 'trois'],
            ['ca_an', 'Conseil : année en lettres', 'deux mille vingt-six'], ['ca_le', 'Conseil : jour et mois', '20 Février'], ['ca_date_court', 'Conseil : date', '20 Février 2026'],
            ['ca_ouverture', "Conseil : heure d'ouverture", '15 heures'], ['ca_convocateur', 'Conseil : auteur de la convocation', 'Ibrahima EXEMPLE'],
            ['ca_president', 'Conseil : président de séance', 'Ibrahima EXEMPLE'], ['ca_secretaire', 'Conseil : secrétaire', 'Aïssatou EXEMPLE'],
            ['attestation_versement_le', "Date de l'attestation de versement", '10 Mars 2026'],
        ]) poser(`seance.${b}`, l, ex, sea);

        if (cle === 'creation_sau') {
            for (const [b, l, ex] of [
                ['soc.sigle_mention', 'Mention du sigle (disparaît sans sigle)', ' en abrégé « SE »'], ['soc.sigle_rccm', 'Sigle seul, ou rien', 'SE'],
                ['soc.siege_redige', 'Siège rédigé, avec complément', 'Quartier Nongo, Commune de Ratoma, Conakry, République de Guinée'],
                ['soc.siege_quartier_redige', 'Siège rédigé, sans complément', 'Quartier Nongo, Commune de Ratoma, Conakry, République de Guinée'],
                ['soc.liberation_part', 'Part du capital libérée', 'la totalité'], ['soc.liberation_qualificatif', 'Libération totale ou partielle', 'totale'],
            ]) poser(b, l, ex, soc);
            const dep = { section: 'Acte de dépôt' };
            for (const [b, l, ex] of [['decisions_le', 'Date des décisions constitutives', '20 Février 2026'], ['statuts_le', 'Date des statuts', '20 Février 2026'], ['conseil_le', 'Date du conseil', '20 Février 2026'],
                ['pages_decisions', 'Pages des décisions', 'trois (03)'], ['pages_statuts', 'Pages des statuts', 'vingt (20)'], ['pages_conseil', 'Pages du PV du conseil', 'deux (02)']]) poser(`depot.${b}`, l, ex, dep);
            for (const [b, s, l, ex] of [['sigle_ligne', 'sigle', 'Sigle', 'SE'], ['ordre_du_jour_dga', 'libelle', 'Intitulé', 'Directeur Général Adjoint']]) {
                const t = b === 'sigle_ligne' ? 'ligne du sigle (0 ou 1)' : 'nomination d’un DGA à l’ordre du jour (0 ou 1)';
                const o = { section: `Liste : ${t}`, bloc: b };
                poser(b, `DÉBUT de la ${t} (fin : \${/${b}})`, '', { ...o, note: 'Seule dans son paragraphe.' }); poser(`${b}.${s}`, l, ex, o);
            }
            for (const x of ['administrateurs', 'dirigeants', 'administrateurs_generaux', 'actionnaires']) personneSau(x);
            poser('administrateurs.fonction_cumulee', 'Fonctions cumulées en capitales (Mo Bis)', 'ADMINISTRATEUR ET DIRECTEUR GENERAL', adm);
        }
        decliner('actionnaires', 'actionnaires_morales', 'Actionnaires sociétés seulement'); decliner('actionnaires', 'actionnaires_physiques', 'Actionnaires personnes physiques seulement');
        aPlat('administrateurs', 'pca', 'Président du Conseil (PCA)');
        aPlat('dirigeants', 'dg', 'Directeur Général');
        decliner('administrateurs', 'organes', 'PCA puis direction générale'); decliner('dirigeants', 'organes', 'PCA puis direction générale');
        if (cle === 'creation_sau') {
            aPlat('administrateurs_generaux', 'administrateur_general', 'Administrateur Général');
            poser('administrateur_general.mandat_texte', 'Durée du mandat rédigée', 'deux (02) années', { section: 'Administrateur Général (une seule personne)' });
            aPlat('requerant', 'comparant', "Personne qui comparaît pour l'actionnaire unique");
            const c = { section: "Personne qui comparaît pour l'actionnaire unique (une seule personne)" };
            poser('comparant.designation', 'Civilité et nom', 'Monsieur Ibrahima EXEMPLE', c); poser('comparant.qualite', 'Qualité', 'Gérant', c);
            poser('comparant.actionnaire_accord', "Accord avec l'actionnaire unique : « e » ou rien", 'e', c);
            personneSau('comparant', c);
        }
    }
    function personneSau(e, o = { section: d.get(e).section, bloc: e }) {
        for (const [s, l, ex] of [
            ['domicile', 'Domicile rédigé', 'demeurant au quartier Nongo, Commune de Ratoma'],
            ['domicile_comparution', 'Domicile rédigé, avec ville et pays', 'demeurant à Conakry (Guinée) quartier Nongo, Commune de Ratoma'],
            ['domicile_rccm', 'Domicile pour le RCCM', 'Quartier Nongo, Commune de Ratoma, Conakry, (République de Guinée)'],
            ['siege_redige', 'Siège rédigé (société actionnaire)', 'à Nongo, Commune de Ratoma, Conakry, République de Guinée'],
            ['profession_mention', 'Profession, avec sa virgule (ou rien)', ', Ingénieur'], ['piece_lieu_mention', 'Lieu de délivrance, avec « à » (ou rien)', ' à Conakry'],
            ['registre_texte', "Registre d'immatriculation", 'Registre de Commerce et du Crédit Mobilier'],
        ]) poser(`${e}.${s}`, l, ex, o);
    }
    return d;
}

const types = [];
for (const [cle, champs] of Object.entries(QUESTIONNAIRES)) {
    const code = Object.entries(TYPE_ACTE_CODE_MAP).filter(([, q]) => q === cle).map(([c]) => c);
    if (!code.length) { console.error(`(ignoré : ${cle}, relié à aucun type d'acte)`); continue; }
    if (!TITRES[cle]) throw new Error(`Titre manquant pour ${cle}`);
    types.push({ cle, titre: TITRES[cle], code: code.join(', '), balises: [...pourType(cle, champs).values()] });
}

// Montants en lettres : rendus par le vrai moteur, jamais réécrits ici.
const php = `require 'vendor/autoload.php'; $r=[]; foreach (json_decode($argv[1]) as $n) $r[$n]=App\\Services\\NombreEnLettres::convertir((float)$n,''); echo json_encode($r);`;
const map = JSON.parse(execFileSync('php', ['-r', php, '--', JSON.stringify([...lettres])], { cwd: RACINE, encoding: 'utf8' }));
for (const t of types) for (const x of t.balises) x.ex = String(x.ex ?? '').replace(/@@([lL])(\d+)@@/g, (_, c, n) => (c === 'l' ? map[n].toLowerCase() : map[n]));

// Contrôle de parité avec la liste de référence du moteur.
const reference = new Set(fs.readFileSync(path.join(RACINE, 'docs/kit-modeles/balises-resolvables.txt'), 'utf8').split(/\s+/).filter(Boolean));
// Les déclinaisons à plat ou filtrées (`pca.*`, `dg.*`, `organes.*`…) reprennent ici toute la liste
// source, alors que la référence n'en déclare qu'une partie : le surplus est retiré, puisque
// `BalisesGabaritsActifsTest` refuserait un gabarit qui l'emploie.
const DECLINAISONS = /^(president|directeurs_generaux|directeurs_generaux_adjoints|pca|dg|organes|actionnaires_morales|actionnaires_physiques|administrateur_general|comparant)\./;
for (const t of types) t.balises = t.balises.filter(x => reference.has(x.b) || !(x.fiche || DECLINAISONS.test(x.b)));
// Artefacts de la référence : elle décline l'union de tous les questionnaires, donc des champs que
// la SA et la SAU n'ont pas (`adresse` d'un administrateur de GIE, `mandat_annees` d'une SAS…).
const ARTEFACTS = ['dg.adresse', 'dg.profession', 'organes.adresse', 'organes.mandat_annees', 'pca.adresse'];
const union = new Set([...communes.keys(), ...types.flatMap(t => t.balises.map(x => x.b))]);
const oubliees = [...reference].filter(b => !union.has(b) && !ARTEFACTS.includes(b));
const inventees = [...union].filter(b => !reference.has(b));
console.log(`${types.length} types, ${union.size} balises ; référence ${reference.size}`);
if (oubliees.length || inventees.length) {
    console.error('Oubliées :', oubliees.length, oubliees.slice(0, 60).join(' ')); console.error('Inventées :', inventees.length, inventees.slice(0, 60).join(' '));
    process.exitCode = 1;
}
for (const t of types) for (const x of t.balises) delete x.fiche;
fs.writeFileSync(SORTIE, JSON.stringify({ genere: new Date().toISOString().slice(0, 10), communes: [...communes.values()], types }));
