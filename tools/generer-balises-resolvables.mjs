// Produit docs/kit-modeles/balises-resolvables.txt — la liste EXHAUSTIVE des balises
// que `ActesGeneratorService` sait remplir, dérivée de la source de vérité
// `resources/js/data/questionnaires.js`.
//
// Pourquoi un fichier généré plutôt qu'une liste tenue à la main : la liste à la main
// a déjà divergé — le dictionnaire de balises cite 83 balises sans champ réel, et trois
// modèles en service portent des balises qui ne se rempliront jamais.
//
//   node tools/generer-balises-resolvables.mjs
//
// `tools/verifier-balises.php` refuse de tourner si ce fichier est plus vieux que
// questionnaires.js — une liste périmée serait pire qu'aucune liste.

import fs from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const RACINE = path.resolve(import.meta.dirname, '..');
const SORTIE = path.join(RACINE, 'docs/kit-modeles/balises-resolvables.txt');

// questionnaires.js importe `@/lib/dates` (alias Vite, inconnu de Node) : on neutralise
// l'import le temps de l'évaluation. Seule la liste des champs nous intéresse.
// Node ne connaît pas l'alias `@/` de Vite : les modules sont recopiés dans un répertoire
// temporaire, l'alias réécrit en chemin relatif. Seules leurs données nous intéressent.
const tempDir = path.join(RACINE, 'node_modules/.cache-balises');
fs.rmSync(tempDir, { recursive: true, force: true });
fs.mkdirSync(tempDir, { recursive: true });

const copier = (relatif, transformer = (t) => t) => {
    const cible = path.join(tempDir, path.basename(relatif));
    const source = fs.readFileSync(path.join(RACINE, relatif), 'utf8');
    fs.writeFileSync(cible, transformer(source).replace(/'@\/lib\/([a-zA-Z]+)'/g, "'./$1.js'"));

    return pathToFileURL(cible).href;
};

copier('resources/js/lib/dates.js');
copier('resources/js/lib/vocabulaireSociete.js');
const urlChampsClient = copier('resources/js/lib/clientFields.js');
const urlQuestionnaires = copier('resources/js/data/questionnaires.js', (t) => t.replace(
    /^import \{ anneePremierExercice \} from '@\/lib\/dates';$/m,
    'const anneePremierExercice = () => new Date().getFullYear();',
));

const { QUESTIONNAIRES } = await import(urlQuestionnaires);

// Miroir JS assumé de ClientProjectionService::SUFFIXES_* — voir clientFields.js, dont le
// contrat est verrouillé côté serveur par ClientProjectionTest.
const { suffixesIdentite } = await import(urlChampsClient);

fs.rmSync(tempDir, { recursive: true, force: true });

const balises = new Set();

// Injectées par ActesGeneratorService quel que soit l'acte — miroir de
// remplirConstantesOffice() et remplirInfosDossier().
for (const b of [
    'office.notaire', 'office.titre', 'office.charge', 'office.residence', 'office.adresse',
    'office.bp', 'office.commune', 'office.ville', 'office.telephones', 'office.email',
    'dossier.reference', 'dossier.objet', 'acte.numero', 'acte.reference',
    'acte.nb_pages', 'acte.nb_pages_lettres', 'acte.annee',
    'date_acte_jma', 'annee_lettres', 'date_acte_lettres', 'date_acte_lettres_complete', 'date_acte_court',
    // Dérivées par remplirQuestionnaire() hors du parcours des champs.
    'bail.date_fin',
    'pp.adresse', 'ger.adresse', 'acq.adresse', 'loc.adresse', 'liquidateur.adresse',
    // Dissolution : mentions dérivées par remplirMentionsDissolution(), donc absentes du
    // schéma. `soc.mention_liquidation` vient du **statut de la fiche** (les deux actes de
    // l'étude écrivaient deux formulations différentes) ; la durée de l'article 5 se calcule
    // depuis la constitution et la date d'effet (celle du PV réel était fausse de vingt jours).
    'soc.mention_liquidation', 'soc.duree_lettres',
    'dissolution.duree_reduite', 'dissolution.date_expiration',
    // Variantes de rédaction — miroir de App\Support\VariantesRedaction::racine() (modèles
    // finaux du 2026-11-20, docs/kit-modeles/06). L'objet social devient un bloc d'une puce par
    // activité ; le nombre de parts et l'année du premier exercice s'écrivent en lettres.
    'soc.nombre_parts_lettres', 'soc.nombre_actions_lettres', 'soc.premier_exercice_annee_lettres',
    'soc.activites', 'soc.activites.libelle', 'soc.objet_social_ligne', 'soc.souscripteurs',
]) balises.add(b);

// Données délivrées par les organismes au retour d'une formalité — miroir assumé de
// `App\Enums\DonneeAuRetour`. Elles ne viennent d'aucun schéma de questionnaire : c'est le
// formaliste qui les saisit à la réception, et `ActesGeneratorService::remplirDonneesAuRetour()`
// les injecte.
//
// ⚠️ Duplication PHP/JS **gardée** : `DonneesAuRetourTest` confronte cette liste à l'enum. Sans
// elle, `verifier-balises.php` déclarerait non résolvable une balise que le moteur remplit — et
// l'étude en conclurait qu'elle n'existe pas.
//
// ⚠️ Ces balises sont **vides dans un acte produit avant le retour** : les actes sortent à
// l'Édition, la formalité revient deux étapes plus tard. Elles servent aux actes régénérés.
for (const d of [
    'rccm_numero', 'nif', 'jal_journal', 'depot_greffe_numero',
    'quittance_numero', 'declaration_modificative_numero',
    // Montant des droits d'enregistrement (2026-11-23) : rendu avec le point de milliers.
    'montant_droits',
]) balises.add(`retour.${d}`);

// Les deux données de type date, dont le moteur dérive `_jma` et `_lettres`. Les variantes
// sont écrites en clair plutôt que par `ajouter()` : cette fonction est déclarée **plus bas**,
// et l'appeler ici la placerait dans sa zone morte temporelle — le défaut que ce dépôt a déjà
// rencontré trois fois, et que `vite build` ne rattrape pas.
for (const d of ['rccm_date', 'jal_date_parution']) {
    balises.add(`retour.${d}`);
    balises.add(`retour.${d}_jma`);
    balises.add(`retour.${d}_lettres`);
}

// Variantes automatiques — mêmes règles que remplirQuestionnaire() : `_jma`/`_lettres`
// pour une date, `_lettres`/`_formate` pour un nom finissant par `_chiffres` ou par `heure`
// (champ `time`, 2026-11-16 — App\Support\Heure). Rien d'autre.
const ajouter = (id, type) => {
    balises.add(id);
    // `_texte` : « quinze Février mille neuf cent quatre-vingt » (VariantesRedaction::dateRedigee),
    // à la racine comme dans un bloc depuis le 2026-11-20.
    // `_court` : « 06 Mars 1993 » (VariantesRedaction::dateCourte) — formulaire RCCM.
    if (type === 'date') { for (const s of ['_jma', '_lettres', '_texte', '_court']) balises.add(id + s); }
    // Civilité longue et accords, dérivés de toute civilité (VariantesRedaction::personne()).
    if (id.endsWith('.civilite')) {
        const p = id.slice(0, -'civilite'.length);
        for (const s of ['civilite_longue', 'ne', 'accord', 'lequel', 'il', 'le']) balises.add(p + s);
    }
    if (id.endsWith('heure')) { balises.add(`${id}_lettres`); balises.add(`${id}_formate`); }
    if (id.endsWith('_chiffres')) {
        balises.add(id.replace('_chiffres', '_lettres'));
        balises.add(id.replace('_chiffres', '_formate'));
    }
};

// Emplacements qui portent une personne : le préfixe d'une section scalaire (`pp`), ou la clé
// d'un bloc répétable (`associes`). C'est là que la projection écrit le sous-espace du
// représentant et la mention de comparution.
const emplacements = new Set();

for (const champs of Object.values(QUESTIONNAIRES)) {
    let prefixeSection = null;

    for (const f of champs) {
        if (f.type === 'repeatable') {
            balises.add(f.id);
            for (const s of f.fields ?? []) ajouter(`${f.id}.${s.id}`, s.type);
            // Rang de l'élément (« 1°) ») — VariantesRedaction::bloc(), pour tout bloc.
            balises.add(`${f.id}.numero`);
            // Numérotation cumulée des parts et apport — VariantesRedaction::bloc().
            if ((f.fields ?? []).some(s => s.id === 'parts_chiffres')) {
                for (const s of ['parts_debut', 'parts_fin']) balises.add(`${f.id}.${s}`);
                ajouter(`${f.id}.apport_chiffres`, 'number');
            }
            if (f.clientRole) emplacements.add(f.id);
            continue;
        }

        // `clientRole` est porté par le premier champ de la section : son préfixe est celui de
        // toute la section.
        if (f.section) prefixeSection = f.id.includes('.') ? f.id.split('.')[0] : null;
        if (f.clientRole && prefixeSection) emplacements.add(prefixeSection);

        ajouter(f.id, f.type);
    }
}

// Sous-espace du représentant et mention de comparution — écrits par
// ClientProjectionService::valeursRepresentation(), donc **absents du schéma** pour la plupart.
// La projection re-préfixe TOUTE l'identité d'une fiche (`repr_nom`, `repr_adresse`,
// `repr_identite_notariale`…), là où le questionnaire n'en déclare qu'une vingtaine en saisie.
// Sans ces lignes, `verifier-balises.php` dirait non résolvable un modèle qui les emploie, et
// l'étude en conclurait qu'elles n'existent pas.
const SUFFIXES_MANDAT = [
    'repr_motif', 'repr_qualite',
    'repr_titre_forme', 'repr_titre_date', 'repr_titre_autorite', 'repr_titre_reference',
];

for (const emplacement of emplacements) {
    balises.add(`${emplacement}.comparution`);

    // Nom de famille et prénoms **séparés** : seule la fiche client liée les fournit
    // (mapClientToPrefixedFields / ClientProjectionService), jamais un découpage de prenom_nom.
    // Le formulaire RCCM du greffe les demande en deux colonnes.
    for (const s of ['nom_famille', 'prenoms', 'identite_notariale']) balises.add(`${emplacement}.${s}`);

    for (const suffixe of [...suffixesIdentite().map(s => `repr_${s}`), ...SUFFIXES_MANDAT]) {
        // `repr_titre_date` est une date au format JJ/MM/AAAA dans `donnees` : le moteur en
        // dérive `_jma` et `_lettres` comme pour n'importe quelle autre.
        ajouter(`${emplacement}.${suffixe}`, suffixe === 'repr_titre_date' ? 'date' : 'text');
    }
}

// Dirigeants d'une SAS / SASU (2026-12-10) — miroir de VariantesRedaction::bloc() et
// ::dirigeantsParFonction(). Toute ligne portant une `fonction` gagne son accord et la durée de
// son mandat rédigée ; et le bloc se décline en trois sous-blocs par fonction, que les statuts
// lisent dans trois articles. Les sous-blocs reprennent **toutes** les balises du bloc source,
// variantes comprises : ce sont les mêmes lignes, filtrées.
// Le seul bloc dont la `fonction` est une fonction de dirigeant (`FONCTIONS_DIRIGEANT`) — celle
// d'un administrateur de SA est un libellé libre, que le moteur ne touche pas.
balises.add('dirigeants.fonction_accordee');
balises.add('dirigeants.mandat_texte');
// … et ses deux morceaux, pour qu'un gabarit mette la durée seule en gras (statuts SAS de
// l'étude : « pour une durée de **cinq (05) ans** », 2026-12-10).
balises.add('dirigeants.mandat_debut');
balises.add('dirigeants.mandat_duree');
for (const sousBloc of ['president', 'directeurs_generaux', 'directeurs_generaux_adjoints']) {
    balises.add(sousBloc);
    for (const b of [...balises]) {
        if (b.startsWith('dirigeants.')) balises.add(sousBloc + b.slice('dirigeants'.length));
    }
}
// SA (2026-12-11, plan `docs/kit-modeles/10`, M1 à M8 et M10) — miroir de
// VariantesRedaction::racine(), ::bloc() et ::organesSa().
//
// La présidence du conseil s'accorde (« Présidente du Conseil d'Administration ») et la colonne
// FONCTION du RCCM Mo écrit « PCA », « DG » ; la direction générale d'une SA est le bloc
// `dirigeants`, déjà décliné plus haut.
for (const b of ['administrateurs.fonction_accordee', 'administrateurs.fonction_sigle', 'dirigeants.fonction_sigle',
                 // RCCM Mo Bis : « PRESIDENTE DU CONSEIL D’ADMINISTRATION » / « (PCA) ».
                 'administrateurs.fonction_capitales', 'administrateurs.fonction_sigle_parentheses',
                 'dirigeants.fonction_capitales', 'dirigeants.fonction_sigle_parentheses',
                 'directeurs_generaux.fonction_sigle', 'directeurs_generaux_adjoints.fonction_sigle']) balises.add(b);
// Libération : par actionnaire (bulletins, liste des souscripteurs) et au total (DNS).
for (const b of ['actionnaires.libere_pourcentage', 'actionnaires.libere_pourcentage_lettres', 'actionnaires.pourcentage_capital',
                 'soc.capital_libere_pourcentage', 'soc.capital_libere_pourcentage_lettres',
                 'soc.nombre_souscripteurs', 'soc.nombre_souscripteurs_lettres',
                 // Le siège sous ses trois formes — VariantesRedaction::siegeVariantes().
                 'soc.siege_texte', 'soc.siege_en_tete', 'soc.siege_fixe',
                 'soc.liberation_texte', 'soc.de_valeur_nominale_lettres',
                 'actionnaires.sigle_mention', 'actionnaires.designation_capitales',
                 // Le paragraphe du surplus, bloc d'une ligne ou vide.
                 'liberation_surplus', 'liberation_surplus.numero']) balises.add(b);
// Séances d'une SA (décision #191) — VariantesRedaction::seancesSa(), pointillés à défaut.
for (const b of ['ag_an', 'ag_le', 'ag_ouverture', 'ag_cloture', 'ag_president', 'ag_convocateur',
                 'ag_scrutateur_1', 'ag_scrutateur_2', 'ag_secretaire', 'mandat_lettres', 'mandat', 'mandat_fin',
                 'second_exercice', 'administrateurs', 'administrateurs_lettres', 'ca_an', 'ca_le', 'ca_date_court',
                 'ca_ouverture', 'ca_convocateur', 'ca_president', 'ca_secretaire', 'attestation_versement_le']) balises.add(`seance.${b}`);
// RCCM Mo SA : la date de début d'activité, ou « ………… 2026 » (décision #192).
balises.add('soc.date_debut_activite_rccm');
ajouter('soc.capital_a_liberer_chiffres', 'number');
ajouter('actionnaires.souscrit_chiffres', 'number');
ajouter('liberation_surplus.montant_chiffres', 'number');
// Sous-blocs : les mêmes lignes, filtrées — toutes les balises du bloc source, variantes comprises.
const decliner = (source, sousBloc) => {
    balises.add(sousBloc);
    for (const b of [...balises]) {
        if (b.startsWith(`${source}.`)) balises.add(sousBloc + b.slice(source.length));
    }
};
decliner('actionnaires', 'actionnaires_morales');
decliner('actionnaires', 'actionnaires_physiques');
// Le PCA et le DG **à plat** (`pca.*`, `dg.*`) : l'insertion les nomme dans une même phrase.
for (const prefixe of ['pca', 'dg']) {
    for (const b of [...balises]) {
        if (b.startsWith('administrateurs.')) balises.add(prefixe + b.slice('administrateurs'.length));
    }
}
// `organes` : le PCA puis la direction générale, même schéma d'identité.
decliner('administrateurs', 'organes');
decliner('dirigeants', 'organes');

// SAU (décision #195) — miroir de App\Support\RedactionSau::ajouts().
for (const b of ['soc.sigle_mention', 'soc.sigle_rccm', 'sigle_ligne', 'sigle_ligne.sigle',
                 'soc.siege_redige', 'soc.siege_quartier_redige', 'soc.liberation_part', 'soc.liberation_qualificatif',
                 'depot.decisions_le', 'depot.statuts_le', 'depot.conseil_le',
                 'depot.pages_decisions', 'depot.pages_statuts', 'depot.pages_conseil',
                 'ordre_du_jour_dga', 'ordre_du_jour_dga.libelle', 'pca.fonction_accordee']) balises.add(b);
// Domicile, profession et registre rédigés, sur chaque ligne de personne.
const PERSONNE_SAU = ['domicile', 'domicile_comparution', 'domicile_rccm', 'siege_redige',
                      'profession_mention', 'piece_lieu_mention', 'registre_texte'];
for (const bloc of ['administrateurs', 'dirigeants', 'organes', 'administrateurs_generaux',
                    'actionnaires', 'actionnaires_morales', 'actionnaires_physiques']) {
    for (const s of PERSONNE_SAU) balises.add(`${bloc}.${s}`);
}
balises.add('administrateurs.fonction_cumulee');
// L'Administrateur Général à plat, et la personne qui comparaît pour l'actionnaire unique.
for (const b of [...balises]) {
    if (b.startsWith('administrateurs_generaux.')) balises.add('administrateur_general' + b.slice('administrateurs_generaux'.length));
    if (b.startsWith('requerant.')) balises.add('comparant' + b.slice('requerant'.length));
}
balises.add('administrateur_general.mandat_texte');
for (const s of [...PERSONNE_SAU, 'designation', 'qualite', 'actionnaire_accord']) balises.add(`comparant.${s}`);

// Succursale (décision #202) — miroir de App\Support\RedactionSuccursale::ajouts().
for (const b of ['nom_complet', 'forme_redigee', 'forme_capitales', 'capital_en_tete', 'capital_redige',
                 'siege_redige', 'rccm_date_mention']) balises.add(`mere.${b}`);
for (const b of ['auteur', 'auteur_sujet', 'auteur_minuscule', 'de_auteur_capitales', 'decide', 'donne', 'a_pris',
                 'decision_capitales', 'decisions', 'decisions_capitales', 'signataires', 'annee_capitales',
                 'jour_capitales', 'date_capitales', 'pages_texte', 'heure_capitales']) balises.add(`pv.${b}`);
balises.add('soc.siege_succursale');
balises.add('soc.siege_succursale_rccm');
for (const s of [...PERSONNE_SAU, 'piece_titre', 'piece_accord']) { balises.add(`ger.${s}`); balises.add(`mere_associes.${s}`); }
decliner('mere_associes', 'mere_associes_physiques');
decliner('mere_associes', 'mere_associes_morales');
balises.add('mere_associes_morales.representant');
// Une personne physique prend la forme `comparant` : `nom` et `cni` y deviennent ceux d'une identité.
for (const s of ['prenom_nom', 'piece_numero', 'designation', 'qualite', 'actionnaire_accord']) balises.add(`mere_associes_physiques.${s}`);

// Module Vente, lot 4 — miroir de App\Support\RedactionVente::ajouts().
for (const partie of ['pp', 'acq', 'co_vendeurs', 'co_acquereurs']) {
    for (const s of ['ne', 'denomme', 'domicilie', 'lequel', 'lequel_capitales', 'civilite_longue', 'fils', 'piece_type_du', 'piece_delivre']) {
        balises.add(`${partie}.${s}`);
        balises.add(`${partie}.repr_${s}`);
    }
    balises.add(`${partie}.regime_phrase`);
}
for (const b of ['pp.autres', 'acq.autres', 'bien.prix_elision', 'bien.usage_de', 'bien.articles_phrase',
                 'acq.pv_an', 'acq.pv_jour', 'acq.pv_heures', 'acq.pv_total_parts', 'acq.pv_signataires', 'acq.pv_associes.parts_lettres',
                 'acq.pv_associes.parts_pourcentage', 'acq.pv_total_pourcentage']) balises.add(b);
for (const b of ['vente.acompte_chiffres', 'vente.solde_chiffres', 'versement.montant_chiffres', 'versements_suivants.montant_chiffres']) ajouter(b, 'number');
ajouter('vente.solde_date', 'date');
for (const b of ['versements_suivants', 'versements_suivants.rang', 'versements_suivants.echeance', 'vente.acompte_echeance', 'vente.solde_rang', 'vente.solde_echeance']) balises.add(b);
// Lot 5 — miroir de App\Support\RedactionVente::suivi() : ces valeurs viennent du dossier.
for (const b of ['versement.cheque_numero', 'versement.banque', 'versement.beneficiaire', 'versement.nature_acte', 'versement.elision', 'bien.bordereau_numero', 'bien.registre_numero', 'bien.registre_date_court']) balises.add(b);

// Vente par des héritiers — miroir de App\Support\RedactionSuccession::ajouts().
const PERSONNE = ['rang', 'nom_complet', 'mandataire', 'signataire', 'lien', 'representation_phrase', 'naissance_texte', 'piece_phrase',
                  'ne', 'denomme', 'domicilie', 'lequel', 'lequel_capitales', 'civilite_longue', 'fils', 'piece_type_du', 'piece_delivre', 'regime_phrase', 'comparution', 'adresse'];
const heritier = (QUESTIONNAIRES.vente_immeuble ?? []).find((c) => c.id === 'succ.heritiers')?.fields ?? [];
if (heritier.length === 0) throw new Error('succ.heritiers introuvable : les balises des héritiers manqueraient à la liste.');
for (const bloc of ['heritiers', 'branches.membres', 'adm']) {
    if (bloc !== 'adm') balises.add(bloc);
    for (const s of PERSONNE) if (bloc !== 'adm' || s !== 'rang') balises.add(`${bloc}.${s}`);
    for (const f of heritier) ajouter(`${bloc}.${f.id}`, f.type);
}
const branche = QUESTIONNAIRES.vente_immeuble.find((c) => c.id === 'succ.branches').fields;
for (const f of branche) ajouter(`branches.${f.id}`, f.type);
for (const b of ['branches', 'branches.rang', 'branches.feu', 'branches.designation', 'branches.nb_membres',
                 'annexes', 'annexes.rang', 'annexes.libelle',
                 'presence', 'presence.rang', 'presence.nom', 'presence.mandataire',
                 'signatures_heritiers', 'signatures_heritiers.rang', 'signatures_heritiers.nom', 'signatures_heritiers.heritier',
                 'succ.designation', 'succ.defunt_feu', 'succ.defunt_civilite_longue', 'succ.nb_heritiers', 'succ.nb_heritiers_lettres',
                 'acq.rang', 'co_acquereurs.rang']) balises.add(b);

// La forme en toutes lettres — FormeSociete::libelleLong(), posée par
// ActesGeneratorService::deriverPersonnesParDefaut() d'après le type d'acte ou `soc.forme`.
balises.add('soc.forme_libelle');

fs.writeFileSync(SORTIE, [...balises].sort().join('\n') + '\n');
console.log(`${balises.size} balises résolvables → ${path.relative(RACINE, SORTIE)}`);
