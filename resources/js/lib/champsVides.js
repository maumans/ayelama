// Dire en clair ce qu'un acte laisse vide. Le serveur retient des **balises**
// (`requerant.date_naissance_texte`, `associes.ne_a#2`) ; l'étude lit « Requérant : Né(e) à ».
//
// Les libellés viennent du questionnaire lui-même, jamais d'une seconde liste : un champ renommé
// l'est aussi ici.

import { QUESTIONNAIRES, TYPE_ACTE_CODE_MAP } from '@/data/questionnaires';

/** Ce que le moteur dérive d'un champ, ramené au champ qui se saisit. */
const CHAMP_SAISI = {
    civilite_longue: 'civilite', ne: 'civilite', accord: 'civilite', lequel: 'civilite', il: 'civilite', le: 'civilite',
    denomme: 'civilite', domicilie: 'civilite', fils: 'civilite', lequel_capitales: 'civilite', comparution: 'civilite',
    piece_type_du: 'piece_type', piece_delivre: 'piece_type', usage_de: 'usage', prix_elision: 'prix_vente_chiffres',
    regime_phrase: 'situation_matrimoniale',
    // Vente par des héritiers : ce que `RedactionSuccession` compose d'une ligne.
    nom_complet: 'prenom_nom', naissance_texte: 'date_naissance', piece_phrase: 'piece_numero', representation_phrase: 'repr_prenom_nom', feu: 'civilite',
    defunt_civilite_longue: 'defunt_civilite', defunt_feu: 'defunt_civilite',
    pv_an: 'pv_date', pv_jour: 'pv_date', pv_heures: 'pv_heure', pv_total_parts: 'pv_associes', pv_total_pourcentage: 'pv_associes', parts_pourcentage: 'parts', pv_signataires: 'pv_associes',
    actionnaire_accord: 'civilite', nom_famille: 'prenom_nom', prenoms: 'prenom_nom', designation: 'prenom_nom',
};

const LIBELLES = {
    // La case NOM du RCCM : le nom est peut-être saisi, mais sans fiche rien n'en sépare les prénoms.
    prenom_nom: 'Nom et prénoms (nom de famille en capitales, ou fiche client)',
    domicile: 'Adresse de résidence', domicile_comparution: 'Adresse de résidence', domicile_rccm: 'Adresse de résidence',
    adresse: 'Adresse', siege_redige: 'Adresse du siège', souscripteurs: 'Souscripteurs', civilite: 'Civilité',
    pays: 'Pays de résidence (rempli par la fiche client)',
    activites: 'Objet social', libelle: 'Objet social', numero: null,
    // Mentions rédigées par le moteur : on nomme ce qu'il faut saisir pour qu'elles s'écrivent.
    ca_an: 'Premier Conseil — date', ca_le: 'Premier Conseil — date',
    ag_an: 'AG constitutive — date', ag_le: 'AG constitutive — date',
    ag_president: 'AG constitutive — président (représentant du principal actionnaire)',
    ag_convocateur: 'AG constitutive — auteur de la convocation',
    attestation_versement_le: "Date de l'attestation de versement",
    decisions_le: 'Décisions constitutives — date', statuts_le: 'Statuts sous seing privé — date', conseil_le: 'Premier Conseil — date',
    capital_en_tete: 'Capital de la société mère', capital_redige: 'Capital de la société mère',
    date_capitales: 'Date du procès-verbal', annee_capitales: 'Date du procès-verbal', jour_capitales: 'Date du procès-verbal', heure_capitales: 'Heure du procès-verbal',
    duree_reduite: "Durée réduite (date d'immatriculation à saisir)", date_expiration: "Date d'expiration (date d'immatriculation à saisir)",
    representant: 'Représentant légal',
    // Ventes : ce que l'acte écrit, ramené à ce qui se saisit.
    signataire: 'Signataire (désigner le représentant)', mandataire: 'Mandataire',
    regime_phrase: 'Situation et régime matrimonial', articles_phrase: 'Articles vendus',
    acompte_chiffres: "Montant de l'acompte (échéancier)", solde_chiffres: 'Montant du solde (échéancier)', montant_chiffres: 'Montant du versement', nature_acte: 'Nature du versement (acompte ou solde)',
    mode_paiement: 'Texte du moyen de paiement (Paramètres > Ventes)',
};

/** Blocs que le moteur compose à partir de ceux du questionnaire. */
const BLOCS_DERIVES = {
    actionnaires_morales: 'actionnaires', actionnaires_physiques: 'actionnaires', comparant: 'actionnaires',
    mere_associes_morales: 'mere_associes', mere_associes_physiques: 'mere_associes',
    administrateur_general: 'administrateurs_generaux',
    heritiers: 'succ.heritiers', branches: 'succ.branches', 'branches.membres': 'succ.heritiers', presence: 'succ.heritiers', signatures_heritiers: 'succ.heritiers', adm: 'succ.heritiers',
};

const GROUPES = {
    organes: 'Dirigeants', president: 'Président', directeurs_generaux: 'Directeurs généraux', dg: 'Directeur général',
    pp: 'Comparant', acq: 'Acquéreur', ger: 'Gérant / dirigeant', soc: 'Société', depot: 'Actes déposés', seance: 'Séances', mere: 'Société mère', pv: 'Procès-verbal', dissolution: 'Dissolution', 'soc.activites': 'Société', associes: 'Associés',
    comparant: "Personne qui comparaît pour l'actionnaire",
    adm: 'Administrateur de la succession', heritiers: 'Héritiers', branches: 'Branches de la succession', 'branches.membres': 'Héritiers des branches',
    presence: 'Feuille de présence', signatures_heritiers: 'Signatures des héritiers', succ: 'Succession', pvf: 'Conseil de famille', prix: 'Paiement du prix', annexes: 'Annexes du contrat',
};

/** Date de l'acte d'une vente : des balises sans préfixe, que le reste prendrait pour un bloc vide. */
const DATES_ACTE = /^date_acte_/;

const SUFFIXES = /_(texte|lettres|court|jma|formate)$/;
const phrase = (mot) => (mot.charAt(0).toUpperCase() + mot.slice(1)).replace(/_/g, ' ');
const dernier = (id) => id.slice(id.lastIndexOf('.') + 1);

function indexer(champs) {
    const parId = new Map();
    const parSuffixe = new Map();
    let section = null;
    for (const f of champs) {
        if (f.section) section = f.section;
        parId.set(f.id, { libelle: f.label, section, champs: f.fields });
        for (const g of f.fields ?? [f]) {
            if (!parSuffixe.has(dernier(g.id))) parSuffixe.set(dernier(g.id), g.label);
        }
    }
    return { parId, parSuffixe };
}

/** Du nom dérivé au nom saisi : `date_naissance_texte` → `date_naissance`, `soc.duree_lettres` → `soc.duree`. */
function variantes(champ) {
    const nu = champ.replace(SUFFIXES, '');
    // Le représentant d'une partie : `repr_ne` se remplit par `repr_civilite`.
    const repr = champ.startsWith('repr_') ? CHAMP_SAISI[champ.slice(5)] : null;
    return [champ, nu, `${nu}_chiffres`, CHAMP_SAISI[champ], repr && `repr_${repr}`].filter(Boolean);
}

/** Des champs du questionnaire, nommés comme à l'écran. Ce que le serveur en dérive seul n'est pas dit. */
export function nommerChamps(cles, typeActeCode) {
    const { parId } = indexer(QUESTIONNAIRES[TYPE_ACTE_CODE_MAP[typeActeCode]] ?? []);

    return [...new Set((cles ?? []).map((c) => parId.get(c)?.libelle).filter(Boolean))];
}

/** Numéros reçus au dépôt : ils se saisissent dans les Formalités, pas dans le questionnaire. */
const DU_DEPOT = /^bien\.(bordereau_numero|registre_numero|registre_date(_court)?)$/;
export const champsDuDepot = (balises) => (balises ?? []).filter((b) => DU_DEPOT.test(b));

/**
 * @param {string[]} balises
 * @param {string} typeActeCode
 * @returns {{groupe: string, champs: string[]}[]} sans doublon, dans l'ordre de l'acte
 */
export function decrireChampsVides(balises, typeActeCode) {
    const { parId, parSuffixe } = indexer(QUESTIONNAIRES[TYPE_ACTE_CODE_MAP[typeActeCode]] ?? []);
    const groupes = new Map();
    const ajouter = (groupe, libelle) => {
        if (libelle === null) return;
        if (!groupes.has(groupe)) groupes.set(groupe, new Set());
        groupes.get(groupe).add(libelle);
    };

    for (const balise of balises ?? []) {
        if (DATES_ACTE.test(balise)) {
            ajouter('Acte', "Date de l'acte (en pointillés tant qu'elle n'est pas fixée)");
            continue;
        }
        const [nom, rang] = balise.split('#');
        const point = nom.lastIndexOf('.');
        const prefixe = point < 0 ? nom : nom.slice(0, point);
        const champ = point < 0 ? '' : nom.slice(point + 1);

        // Un bloc entier, faute de la moindre ligne.
        if (champ === '') {
            ajouter(GROUPES[nom] ?? parId.get(nom)?.libelle ?? phrase(nom), 'Aucune personne saisie');
            continue;
        }

        const racine = variantes(champ).map(v => parId.get(`${prefixe}.${v}`)).find(Boolean);
        const bloc = parId.get(prefixe) ?? parId.get(BLOCS_DERIVES[prefixe]);
        const duBloc = variantes(champ).map(v => bloc?.champs?.find(f => f.id === v)?.label).find(Boolean);

        const connu = variantes(champ).find(v => v in LIBELLES);
        const libelle = connu ? LIBELLES[connu] : racine?.libelle ?? duBloc
            ?? variantes(champ).map(v => parSuffixe.get(v)).find(Boolean)
            ?? phrase(champ.replace(SUFFIXES, ''));

        // Le rang n'est sûr que pour un bloc du questionnaire : les blocs composés sont renumérotés.
        const groupe = racine?.section ?? GROUPES[prefixe] ?? bloc?.libelle ?? phrase(prefixe);
        ajouter(parId.has(prefixe) && rang ? `${parId.get(prefixe).libelle} — n° ${rang}` : groupe, libelle);
    }

    return [...groupes].map(([groupe, champs]) => ({ groupe, champs: [...champs] }));
}
