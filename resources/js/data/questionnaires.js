import { anneePremierExercice } from '@/lib/dates';
import { FORME_SUCCURSALE, champSelonForme } from '@/lib/vocabulaireSociete';

// Configurations des questionnaires par type de dossier.
// Clé = identifiant frontend (utilisé dans Create.jsx et Show.jsx).
// TYPE_ACTE_CODE_MAP fait le lien avec les codes TypeActe stockés en base.
//
// Types de champs supportés :
//   text | textarea | number | date | checkbox | select | checkbox_required
//   checkbox_group — choix multiple : { options:[...] }, valeur = tableau de libellés
//   repeatable — bloc répétable : { id, type:'repeatable', label, section, min, max, fields:[...] }
//
// Marqueurs de section (portés par le premier champ de la section) :
//   section        — démarre une nouvelle section (voir groupFieldsBySection)
//   clientRole     — la section est rattachable à une fiche Client, et produit une `Partie`
//   societePicker  — la section est rattachable à une fiche Societe du registre

// ─────────────────────────────────────────────────────────────────────────────
// Blocs réutilisables (évite la duplication)
// ─────────────────────────────────────────────────────────────────────────────

// ⚠️ **Déclarées avant les schémas, et non plus à côté de FORMES_SOCIETE.** Les littéraux de
// schéma ci-dessous s'évaluent à l'initialisation du module : une constante `const` référencée
// depuis eux mais déclarée plus bas est dans sa zone morte temporelle, et le module échoue à
// l'exécution — « Cannot access 'SITUATIONS_MATRIMONIALES' before initialization ». Un bundler
// ne le signale pas, et la page reste blanche. FORMES_SOCIETE n'a pas ce problème : elle n'est
// utilisée qu'après sa propre déclaration.

// Régimes matrimoniaux — miroir de App\Models\Client::REGIMES_MATRIMONIAUX. Le champ était en
// saisie libre : la base en portait **quatre orthographes pour deux régimes**, dont « Communaté de
// bien », que les modèles Word reprenaient telle quelle dans les actes.
export const REGIMES_MATRIMONIAUX = [
    'Communauté de biens',
    'Séparation de biens',
    'Communauté réduite aux acquêts',
    'Communauté universelle',
];

// Situations matrimoniales — miroir de App\Models\Client::SITUATIONS_MATRIMONIALES. Déjà un
// `select` partout, mais dont les dix déclarations recopiaient chacune leurs options : même défaut
// que celui corrigé sur FORMES_SOCIETE.
export const SITUATIONS_MATRIMONIALES = ['Célibataire', 'Marié(e)', 'Divorcé(e)', 'Veuf/Veuve'];

/**
 * Banques citées dans les actes — une **aide à la saisie**, pas une liste fermée.
 *
 * Mesuré le 2026-12-03 : les trois dossiers qui nomment une banque de dépôt en portent **trois
 * orthographes pour deux établissements** — « Ecobank », « Ecobank SA », « Ecobank Guinée SA ».
 * C'est le défaut que le dépôt connaît déjà sous une autre forme (quatre orthographes pour deux
 * régimes matrimoniaux), et il part tel quel dans la DNSV.
 *
 * ⚠️ **Une `datalist`, et non un `select` ni une fiche.** Le modèle `Banque` existe avec **zéro
 * enregistrement**, et le registre des clients ne compte **aucune personne morale** : faire de la
 * banque une fiche rattachée supposerait un registre qui n'existe pas, et c'est une décision de
 * projet, pas une correction de formulaire. Une liste ouverte normalise l'orthographe courante
 * sans interdire une banque absente de la liste.
 *
 * ⚠️ Ces noms ne sont **pas garantis** : ils viennent de ce que l'étude a déjà saisi. À corriger
 * ici, en une ligne, si l'un d'eux est mal orthographié.
 */
export const BANQUES = [
    'Ecobank Guinée SA',
    'Afriland First Bank Guinée',
    'Société Générale de Banques en Guinée',
    "Banque Internationale pour le Commerce et l'Industrie de la Guinée",
    'Vista Bank Guinée',
    'Orabank Guinée',
];

export const PIECES_TYPES = [
    'CNI CEDEAO',
    'Passeport',
    'Extrait de naissance',
    'Carte Consulaire',
    'Permis de conduire',
    "Carte d'électeur",
];

// ─────────────────────────────────────────────────────────────────────────────
// Représentation d'une partie à l'acte
// ─────────────────────────────────────────────────────────────────────────────
//
// ⚠️ Déclaré **avant** les schémas qui le consomment : les littéraux ci-dessous s'évaluent à
// l'initialisation du module, et une constante référencée depuis eux mais déclarée plus bas est
// dans sa zone morte temporelle. `vite build` ne le signale pas, et la page devient blanche.
//
// Le représenté reste la partie à l'acte ; le représentant comparaît « ès qualités ». Ces champs
// décrivent donc un **mode de comparution**, pas une personne de plus — c'est pourquoi ils vivent
// dans la section de la personne représentée, et non dans une section à part.

// Miroir de App\Enums\MotifRepresentation — verrouillé par PiecesRequisesParRoleTest.
// Les questionnaires étant statiques, la liste ne peut pas venir de PHP : la duplication est
// inévitable, donc gardée.
export const MOTIFS_REPRESENTATION = [
    'Procuration',
    'Représentation légale (tutelle, curatelle)',
    "Représentant légal d'une personne morale",
];

/**
 * Comment nommer le représentant à l'écran, selon le motif.
 *
 * Miroir de `MotifRepresentation::labelRepresentant()`. Le rôle en base reste `mandataire` pour
 * les trois motifs — un seul rôle, la distinction vivant sur le lien — mais l'afficher tel quel
 * devant un tuteur serait faux. Le libellé se dérive donc du motif au moment du rendu.
 */
export const LIBELLE_REPRESENTANT_PAR_MOTIF = {
    'Procuration': 'Mandataire',
    'Représentation légale (tutelle, curatelle)': 'Tuteur / curateur',
    "Représentant légal d'une personne morale": 'Représentant légal',
};

/** Le libellé du représentant, avec un repli tant que le motif n'est pas choisi. */
export function libelleRepresentant(motif) {
    return LIBELLE_REPRESENTANT_PAR_MOTIF[motif] ?? 'Représentant';
}

/** Libellé affiché → valeur stockée en base. Converti au moment du payload, nulle part ailleurs. */
export const MOTIF_REPRESENTATION_PAR_LIBELLE = {
    'Procuration': 'procuration',
    'Représentation légale (tutelle, curatelle)': 'legale',
    "Représentant légal d'une personne morale": 'organique',
};

// Miroir de App\Enums\FormeTitreRepresentation.
export const FORMES_TITRE_REPRESENTATION = [
    'Sous seing privé',
    'Notariée',
    'Sous seing privé, signature légalisée',
    'Consulaire',
];

export const FORME_TITRE_PAR_LIBELLE = {
    'Sous seing privé': 'sous_seing_prive',
    'Notariée': 'notariee',
    'Sous seing privé, signature légalisée': 'legalisee',
    'Consulaire': 'consulaire',
};

// Préfixes des sections de personne qui reçoivent le bloc. Déclaré ici et consommé par
// `blocRepresentation()`, `TRIPLETS_GEO` et `PAIRES_DATES` : le devbook enregistre déjà que
// `gerant_entrant.*`, bloc dérivé, n'avait ni cascade géo ni contrôle de dates parce que personne
// ne l'avait inscrit dans ces deux tables. Elles sont donc **générées**, pas tapées.
// `null` = item de bloc répétable, dont les clés sont à plat.
export const PREFIXES_REPRESENTATION = ['pp', 'ger', 'acq', 'loc', null];

const EST_REPRESENTE = (prefixe) => ({
    field: prefixe ? `${prefixe}.est_represente` : 'est_represente',
    equals: true,
});

const MOTIF_EST = (prefixe, libelle) => ({
    all: [
        EST_REPRESENTE(prefixe),
        { field: prefixe ? `${prefixe}.representation_motif` : 'representation_motif', equals: libelle },
    ],
});

/**
 * Les champs de représentation, pour un préfixe donné.
 *
 * `prefixe = null` produit les clés à plat d'un item de bloc répétable (`repr_prenom_nom`), avec
 * un point pour une section scalaire (`pp.repr_prenom_nom`) : le sous-espace suit la forme de son
 * hôte, comme le reste du schéma.
 *
 * ⚠️ `repr_*` et non `representant_*` : ces derniers existent déjà dans `SUFFIXES_MORALE` de
 * ClientProjectionService, où ils désignent le représentant **statutaire** d'une fiche personne
 * morale. Réemployer le nom ferait porter deux sens à la même clé, dans un fichier qui alimente
 * des actes authentiques.
 */
export function blocRepresentation(prefixe = null, { section = null, showIfSection = null, vente = false } = {}) {
    const cle = (id) => (prefixe ? `${prefixe}.${id}` : id);
    const conditionner = (showIf) => {
        if (!showIfSection) return showIf;
        // Le bloc lui-même peut être conditionnel (gerant_entrant.*) : la condition de section
        // s'**ajoute**, elle ne remplace pas.
        const existantes = showIf?.all ?? (showIf ? [showIf] : []);
        return { all: [showIfSection, ...existantes] };
    };

    const champs = [
        { id: cle('est_represente'), label: 'Se fait représenter à l\'acte', type: 'checkbox',
          note: 'La personne ne comparaît pas elle-même : un mandataire signe pour elle.' },

        { id: cle('representation_motif'), label: 'À quel titre', type: 'select',
          options: MOTIFS_REPRESENTATION, required: true, showIf: EST_REPRESENTE(prefixe) },

        // Identité du représentant. Masquée dès qu'une fiche client lui est rattachée — voir
        // estChampIdentite() et SOUS_PREFIXES_PERSONNE dans lib/clientFields.js.
        { id: cle('repr_civilite'), label: 'Civilité du représentant', type: 'select',
          options: ['M.', 'Mme', 'Mlle'], showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_prenom_nom'), label: 'Nom et prénoms du représentant', type: 'text',
          placeholder: 'Mamadou BAH', required: true, showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_ne_a'), label: 'Né(e) à', type: 'text', placeholder: 'Conakry', showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_date_naissance'), label: 'Date de naissance', type: 'date', showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_nationalite'), label: 'Nationalité', type: 'text', placeholder: 'Guinéenne', showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_demeurant_ville'), label: 'Ville (résidence)', type: 'text', placeholder: 'Conakry', showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_commune'), label: 'Commune (résidence)', type: 'text', placeholder: 'Kaloum', showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_quartier'), label: 'Quartier (résidence)', type: 'text', placeholder: 'Almamya', showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_pays'), label: 'Pays de résidence', type: 'text', placeholder: 'Guinée', readonly: true, showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_piece_type'), label: "Type de pièce d'identité", type: 'text',
          datalist: PIECES_TYPES, placeholder: 'CNI CEDEAO / Passeport', showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_piece_numero'), label: 'Numéro de pièce', type: 'text',
          placeholder: 'GN00123456', required: true, mono: true, showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_piece_delivree_le'), label: 'Pièce délivrée le', type: 'date', showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_piece_delivree_a'), label: 'Délivrée à', type: 'text', placeholder: 'Conakry', showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_piece_expire_le'), label: 'Expire le', type: 'date', showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_telephone'), label: 'Téléphone', type: 'tel', placeholder: '622 XX XX XX', showIf: EST_REPRESENTE(prefixe) },
        { id: cle('repr_email'), label: 'Email', type: 'email', placeholder: 'email@exemple.com', showIf: EST_REPRESENTE(prefixe) },

        // Le titre. Ce qui suit dépend du motif : une procuration se vise par sa forme et sa
        // date, une tutelle par la décision qui l'institue, un gérant par les statuts.
        { id: cle('repr_titre_forme'), label: 'Forme de la procuration', type: 'select',
          options: FORMES_TITRE_REPRESENTATION, required: true,
          showIf: MOTIF_EST(prefixe, 'Procuration') },
        { id: cle('repr_titre_date'), label: 'Date de la procuration', type: 'date', required: true,
          raisonSiVide: "Renseignez la date : l'acte vise la procuration « en date du… »",
          showIf: MOTIF_EST(prefixe, 'Procuration') },
        { id: cle('repr_titre_autorite'), label: 'Établie par', type: 'text',
          placeholder: 'Maître / mairie / poste consulaire',
          note: 'Le notaire, l\'autorité de légalisation ou le poste consulaire qui l\'a reçue.',
          showIf: MOTIF_EST(prefixe, 'Procuration') },

        // Une seule qualité, une seule colonne (`parties.representation_qualite`). Deux champs
        // — un par motif — auraient obligé le payload à choisir lequel lire, et les deux
        // auraient fini par diverger. La condition porte donc sur « pas une procuration »
        // plutôt que sur chacun des deux autres motifs : un mandataire sur procuration agit au
        // nom du mandant, sans qualité propre.
        { id: cle('repr_qualite'), label: 'Qualité du représentant', type: 'text',
          placeholder: 'Tuteur / Curateur / Gérant / Directeur général', required: true,
          raisonSiVide: 'Précisez la qualité — elle est reprise telle quelle dans l\'acte',
          showIf: { all: [
              EST_REPRESENTE(prefixe),
              // Le motif doit être choisi : sans cette condition, `undefined !== 'Procuration'`
              // suffirait à afficher un champ obligatoire avant même qu'on sache s'il
              // s'applique — et il bloquerait l'étape sans raison lisible.
              { field: prefixe ? `${prefixe}.representation_motif` : 'representation_motif' },
              { field: prefixe ? `${prefixe}.representation_motif` : 'representation_motif',
                equals: 'Procuration', not: true },
          ] } },

        { id: cle('repr_titre_reference'), label: 'Décision qui institue la mesure', type: 'text',
          placeholder: 'Référence du jugement ou de l\'ordonnance',
          // ⚠️ Facultatif tant que l'étude n'a pas dit quel document guinéen établit une tutelle.
          // Voir Partie::PIECES_A_CONFIRMER : la pièce correspondante ne bloque pas non plus.
          note: 'Facultatif : la forme exacte reste à arbitrer avec l\'étude.',
          showIf: MOTIF_EST(prefixe, 'Représentation légale (tutelle, curatelle)') },

        // Module Vente, lot 3. Hors des autres actes : leurs questionnaires ne changent pas.
        ...(vente ? [
            { id: cle('repr_piece_autorite'), label: 'Pièce du représentant délivrée par', type: 'text',
              placeholder: 'Ministère de la Sécurité', showIf: EST_REPRESENTE(prefixe) },
            { id: cle('repr_pouvoir_encaisser'), label: 'Le mandataire peut-il encaisser le prix ?', type: 'select',
              options: ['Oui', 'Non'], showIf: MOTIF_EST(prefixe, 'Procuration') },
        ] : []),
    ];

    return champs.map((champ, i) => ({
        ...champ,
        ...(champ.showIf ? { showIf: conditionner(champ.showIf) } : {}),
        ...(i === 0 && section ? { section } : {}),
    }));
}


/**
 * L'objet social — **déclaré une fois**, employé par les cinq questionnaires qui le portent.
 *
 * Il devient une **liste à puces** dans les actes, et c'est là que tout se joue : le découpage
 * se fait sur les sauts de ligne et le point-virgule, **pas sur la virgule**. L'objet de
 * référence de l'étude contient « La location, l'achat et la vente d'immeuble » — une seule
 * activité, trois virgules : en faire un séparateur produirait trois articles faux.
 *
 * Mais le placeholder disait « Commerce général, import-export… », ce qui suggérait exactement
 * l'inverse : mesuré le 2026-12-02, les 28 objets en base sont écrits avec des virgules et
 * sortent donc en **une seule** puce. L'étude l'a signalé. La règle n'est pas changée — elle est
 * rendue **visible** : exemple sur plusieurs lignes, note explicite, et surtout un aperçu en
 * direct sous le champ (`apercuListe`) qui montre les puces telles qu'elles paraîtront.
 */
function champObjetSocial({ id = 'soc.objet_social', label = 'Objet social', required = true } = {}) {
    return {
        id,
        label,
        type: 'textarea',
        required,
        publicIntake: true,
        apercuListe: true,
        // Une seule ligne : un placeholder de quatre lignes encombre le champ, et l'exemple
        // est plus utile dans la note, qui reste visible pendant la saisie.
        placeholder: "L'import et l'export",
        note: "Une activité par ligne (ou séparées par « ; »). La virgule ne sépare pas : « La location, l'achat et la vente d'immeuble » reste une seule activité.",
    };
}

const SOC_BASE = [
    { id: 'soc.denomination', label: 'Dénomination sociale', type: 'text', placeholder: 'Ex : Faya Distribution SARLU', required: true, section: 'Société', publicIntake: true },
    { id: 'soc.sigle', label: 'Sigle (facultatif)', type: 'text', placeholder: 'Ex : FD', required: false, publicIntake: true },
    { id: 'soc.capital_chiffres', label: 'Capital social (GNF)', type: 'number', placeholder: '50 000 000', required: true, mono: true, publicIntake: true },
    { id: 'soc.nombre_parts', label: 'Nombre de parts sociales', type: 'number', placeholder: '100', required: true, mono: true, publicIntake: true },
    { id: 'soc.valeur_nominale_chiffres', label: "Valeur nominale d'une part (GNF)", type: 'number', placeholder: '500 000', required: true, mono: true, readonly: true, publicIntake: true },
    { id: 'soc.siege_ville', label: 'Ville du siège social', type: 'text', placeholder: 'Conakry', required: true, publicIntake: true },
    { id: 'soc.siege_commune', label: 'Commune du siège social', type: 'text', placeholder: 'Kaloum', required: true, publicIntake: true },
    { id: 'soc.siege_quartier', label: 'Quartier du siège social', type: 'text', placeholder: 'Almamya', required: true, publicIntake: true },
    champObjetSocial(),
    { id: 'soc.duree', label: 'Durée (années)', type: 'number', placeholder: '99', required: false, publicIntake: true },
    { id: 'soc.premier_exercice_annee', label: '1er exercice — année', type: 'year', placeholder: String(anneePremierExercice()), required: false, publicIntake: true },
    // Retour R17 (2026-11-16) : le formulaire RCCM du greffe demande la date de début d'activité
    // (`${soc.date_debut_activite_jma}`, dérivée d'office comme pour toute date). Elle n'est pas la
    // date de constitution — une société peut être immatriculée avant de commencer. Facultative :
    // l'absence est consignée au journal à la génération, sans bloquer. Questionnaire seul, pas de
    // colonne sur la fiche société (question Q7 du suivi, ouverte).
    { id: 'soc.date_debut_activite', label: "Date de début d'activité", type: 'date', placeholder: '01/01/2027', required: false, publicIntake: true },
    { id: 'soc.email_societe', label: 'Email de la société', type: 'text', placeholder: 'contact@societe.com', required: false, publicIntake: true },
    { id: 'soc.telephone_societe', label: 'Téléphone de la société', type: 'tel', placeholder: '622 XX XX XX', required: false, publicIntake: true },
    { id: 'soc.regime_fiscal_faveur', label: 'Bénéficie d\'un régime fiscal de faveur', type: 'checkbox', required: false, publicIntake: true },
    { id: 'soc.regime_fiscal_reference', label: 'Référence du décret/arrêté d\'agrément', type: 'text', placeholder: 'Décret n° ... du ...', required: false, showIf: { field: 'soc.regime_fiscal_faveur' }, publicIntake: true },
];

const SOC_COMMISSAIRES = [
    { id: 'cac_titulaire.civilite', label: 'Civilité / Type', type: 'select', options: ['M.', 'Mme', 'Cabinet'], required: false, section: 'Commissaire aux comptes titulaire', clientRole: 'commissaire_titulaire' },
    { id: 'cac_titulaire.prenom_nom', label: 'Nom du cabinet ou expert', type: 'text', placeholder: 'Cabinet Diallo & Associés', required: false },
    { id: 'cac_titulaire.agrement', label: "N° d'agrément", type: 'text', placeholder: 'N° 001/OECA', required: false },
    { id: 'cac_titulaire.adresse', label: 'Adresse complète', type: 'text', placeholder: 'Quartier, Commune, Ville', required: false },

    { id: 'cac_suppleant.civilite', label: 'Civilité / Type', type: 'select', options: ['M.', 'Mme', 'Cabinet'], required: false, section: 'Commissaire aux comptes suppléant', clientRole: 'commissaire_suppleant' },
    { id: 'cac_suppleant.prenom_nom', label: 'Nom du cabinet ou expert', type: 'text', placeholder: 'Cabinet Sow & Co', required: false },
    { id: 'cac_suppleant.agrement', label: "N° d'agrément", type: 'text', placeholder: 'N° 002/OECA', required: false },
    { id: 'cac_suppleant.adresse', label: 'Adresse complète', type: 'text', placeholder: 'Quartier, Commune, Ville', required: false },
];

const SOC_COMMISSAIRES_REQUIS = SOC_COMMISSAIRES.map(f => 
    f.id.startsWith('cac_titulaire') ? { ...f, required: true } : f
);

/**
 * Mentions qu'une personne morale n'a pas : elles passent sous condition dans un bloc bimodal.
 *
 * ⚠️ **Déclarée ici, et non près de `rendreBimodal()` qui l'utilise.** `PP_ASSOCIE_UNIQUE`, juste
 * dessous, appelle `rendreBimodal()` à l'évaluation du module : une `const` déclarée plus bas
 * serait lue dans sa **zone morte temporelle** et lèverait « Cannot access before
 * initialization » — une page blanche que `vite build` laisse passer sans un mot. C'est
 * exactement ce que `ListesMatrimonialesTest` interdit ailleurs dans ce fichier.
 */
const PHYSIQUE_SEULEMENT = [
    'ne_a', 'date_naissance', 'situation_matrimoniale', 'regime_matrimonial',
    'piece_type', 'piece_numero', 'piece_delivree_le', 'piece_delivree_a', 'piece_expire_le',
];

/**
 * Associé unique — SARLU / SASU. **Bimodal depuis le 2026-09-30.**
 *
 * Il ne l'était pas, et c'était une impasse mesurable : `Partie::ROLES_ADMETTANT_PERSONNE_MORALE`
 * admet `associe_unique`, le serveur sait donc exiger les pièces d'un associé société — mais le
 * formulaire n'avait ni champ « Nature », ni civilité « Société », et réclamait lieu de
 * naissance, date de naissance et quatre champs de pièce d'identité. **Une SARLU détenue par une
 * société était insaisissable**, alors que c'est un montage courant.
 *
 * ⚠️ `physiqueParDefaut: true`, et ce n'est pas un détail de confort. Les huit `required`
 * ci-dessous sont **conservés** — une SARLU à associé physique reste aussi exigeante
 * qu'avant — mais ils passent sous condition, et la condition doit être **tolérante** : les 12
 * dossiers SARLU/SASU du registre n'ont pas la clé `pp.type_personne`, puisque le champ vient
 * d'être créé. Une condition stricte y ferait disparaître tout l'état civil déjà saisi.
 * Voir {@see rendreBimodal}.
 */
const PP_ASSOCIE_UNIQUE = [
    ...rendreBimodal([
        { id: 'pp.civilite', label: 'Civilité', type: 'select', options: ['M.', 'Mme', 'Mlle'], required: true },
        { id: 'pp.prenom_nom', label: 'Nom et prénoms / Dénomination', type: 'text', placeholder: 'Ibrahima DIALLO', required: true },
        { id: 'pp.ne_a', label: 'Né(e) à', type: 'text', placeholder: 'Conakry', required: true },
        { id: 'pp.date_naissance', label: 'Date de naissance', type: 'date', placeholder: '15/03/1985', required: true },
        { id: 'pp.nationalite', label: 'Nationalité / Pays', type: 'text', placeholder: 'Guinéenne', required: false },
        { id: 'pp.situation_matrimoniale', label: 'Situation matrimoniale', type: 'select', options: SITUATIONS_MATRIMONIALES, required: false },
        { id: 'pp.regime_matrimonial', label: 'Régime matrimonial', type: 'select', options: REGIMES_MATRIMONIAUX, required: false },
        { id: 'pp.demeurant_ville', label: 'Ville (résidence / siège)', type: 'text', placeholder: 'Conakry', required: true },
        { id: 'pp.commune', label: 'Commune (résidence / siège)', type: 'text', placeholder: 'Kaloum', required: true },
        { id: 'pp.quartier', label: 'Quartier (résidence / siège)', type: 'text', placeholder: 'Almamya', required: true },
        { id: 'pp.pays', label: 'Pays de résidence', type: 'text', placeholder: 'Guinée', required: false, readonly: true },
        { id: 'pp.piece_type', label: "Type de pièce d'identité", type: 'text', placeholder: 'CNI CEDEAO / Passeport', required: true, datalist: PIECES_TYPES },
        { id: 'pp.piece_numero', label: 'Numéro de pièce', type: 'text', placeholder: 'GN00123456', required: true, mono: true },
        { id: 'pp.piece_delivree_le', label: 'Pièce délivrée le', type: 'date', placeholder: '01/01/2020', required: true },
        { id: 'pp.piece_delivree_a', label: 'Délivrée à', type: 'text', placeholder: 'Conakry', required: true },
        { id: 'pp.piece_expire_le', label: 'Expire le', type: 'date', placeholder: '01/01/2030', required: false },
        { id: 'pp.telephone', label: 'Téléphone', type: 'tel', placeholder: '622 XX XX XX', required: false },
        { id: 'pp.email', label: 'Email', type: 'email', placeholder: 'email@exemple.com', required: false },
    ], { prefixe: 'pp', section: 'Associé unique', clientRole: 'associe_unique', physiqueParDefaut: true }),

    // En queue de section : la représentation est un mode de comparution de cette personne,
    // pas une personne de plus. Elle reste repliée tant que la case n'est pas cochée.
    // Hors de `rendreBimodal()` à dessein — le sous-espace `repr_*` décrit le mandataire, qui
    // n'a rien à voir avec la nature de la personne représentée.
    ...blocRepresentation('pp'),
];

// Gérant (personne physique)
const GER_FIELDS = [
    { id: 'ger.civilite', label: 'Civilité du gérant', type: 'select', options: ['M.', 'Mme', 'Mlle'], required: true, section: 'Gérant' },
    { id: 'ger.prenom_nom', label: 'Nom et prénoms', type: 'text', placeholder: 'Ibrahima DIALLO', required: true },
    { id: 'ger.ne_a', label: 'Né(e) à', type: 'text', placeholder: 'Conakry', required: true },
    { id: 'ger.date_naissance', label: 'Date de naissance', type: 'date', placeholder: '15/03/1985', required: true },
    { id: 'ger.nationalite', label: 'Nationalité', type: 'text', placeholder: 'Guinéenne', required: false },
    { id: 'ger.situation_matrimoniale', label: 'Situation matrimoniale', type: 'select', options: SITUATIONS_MATRIMONIALES, required: false },
    { id: 'ger.demeurant_ville', label: 'Ville (résidence)', type: 'text', placeholder: 'Conakry', required: false },
    { id: 'ger.commune', label: 'Commune (résidence)', type: 'text', placeholder: 'Kaloum', required: false },
    { id: 'ger.quartier', label: 'Quartier (résidence)', type: 'text', placeholder: 'Almamya', required: false },
    { id: 'ger.pays', label: 'Pays de résidence', type: 'text', placeholder: 'Guinée', required: false, readonly: true },
    { id: 'ger.piece_type', label: "Type de pièce d'identité", type: 'text', placeholder: 'CNI CEDEAO / Passeport', required: true, datalist: PIECES_TYPES },
    { id: 'ger.piece_numero', label: 'Numéro de pièce', type: 'text', placeholder: 'GN00123456', required: true, mono: true },
    { id: 'ger.piece_delivree_le', label: 'Pièce délivrée le', type: 'date', placeholder: '01/01/2020', required: true },
    { id: 'ger.piece_delivree_a', label: 'Délivrée à', type: 'text', placeholder: 'Conakry', required: true },
    { id: 'ger.piece_expire_le', label: 'Expire le', type: 'date', placeholder: '01/01/2030', required: false },
    { id: 'ger.telephone', label: 'Téléphone', type: 'tel', placeholder: '622 XX XX XX', required: false },
    { id: 'ger.email', label: 'Email', type: 'email', placeholder: 'email@exemple.com', required: false },
];

// Schéma d'un associé dans un bloc répétable — aligné sur les mentions exigées par les actes
// notariés réels (DNSV, statuts) : civilité, état civil complet et pièce d'identité détaillée,
// pas seulement un nom et une adresse sommaire.
const ASSOCIE_SCHEMA = [
    { id: 'civilite', label: 'Civilité', type: 'select', options: ['M.', 'Mme', 'Mlle', 'Société'], required: true },
    { id: 'nom', label: 'Nom et prénoms / Dénomination', type: 'text', placeholder: 'Ibrahima DIALLO', required: true },
    { id: 'type_personne', label: 'Type', type: 'select', options: ['Personne physique', 'Personne morale'], required: true },
    { id: 'parts_chiffres', label: 'Nombre de parts', type: 'number', placeholder: '100', required: true, mono: true },
    { id: 'forme', label: 'Forme juridique', type: 'text', placeholder: 'SARL, SA…', required: false, showIf: { field: 'type_personne', equals: 'Personne morale' } },
    { id: 'rccm', label: 'Numéro RCCM', type: 'text', placeholder: 'GN-CON-2020-B-XXXX', required: false, mono: true, showIf: { field: 'type_personne', equals: 'Personne morale' } },
    { id: 'representant_legal', label: 'Représentant légal', type: 'text', placeholder: 'Ibrahima DIALLO', required: false, showIf: { field: 'type_personne', equals: 'Personne morale' } },
    { id: 'ne_a', label: 'Né(e) à', type: 'text', placeholder: 'Conakry', required: false, showIf: { field: 'type_personne', equals: 'Personne physique' } },
    { id: 'date_naissance', label: 'Date de naissance', type: 'date', placeholder: '15/03/1985', required: false, showIf: { field: 'type_personne', equals: 'Personne physique' } },
    { id: 'nationalite', label: 'Nationalité / Pays', type: 'text', placeholder: 'Guinéenne', required: false, showIf: { field: 'type_personne', equals: 'Personne physique' } },
    { id: 'situation_matrimoniale', label: 'Situation matrimoniale', type: 'select', options: SITUATIONS_MATRIMONIALES, required: false, showIf: { field: 'type_personne', equals: 'Personne physique' } },
    { id: 'regime_matrimonial', label: 'Régime matrimonial', type: 'select', options: REGIMES_MATRIMONIAUX, required: false, showIf: { field: 'type_personne', equals: 'Personne physique' } },
    { id: 'demeurant_ville', label: 'Ville (résidence)', type: 'text', placeholder: 'Conakry', required: false },
    { id: 'commune', label: 'Commune (résidence)', type: 'text', placeholder: 'Kaloum', required: false },
    { id: 'quartier', label: 'Quartier (résidence)', type: 'text', placeholder: 'Almamya', required: false },
    { id: 'pays', label: 'Pays de résidence', type: 'text', placeholder: 'Guinée', required: false, readonly: true },
    { id: 'piece_type', label: "Type de pièce d'identité", type: 'text', placeholder: 'CNI CEDEAO / Passeport', required: false, datalist: PIECES_TYPES },
    { id: 'cni', label: "N° pièce d'identité", type: 'text', placeholder: 'GN00123456', required: false, mono: true, showIf: { field: 'type_personne', equals: 'Personne physique' } },
    { id: 'piece_delivree_le', label: 'Pièce délivrée le', type: 'date', placeholder: '01/01/2020', required: false },
    { id: 'piece_delivree_a', label: 'Délivrée à', type: 'text', placeholder: 'Conakry', required: false },
    { id: 'piece_expire_le', label: 'Expire le', type: 'date', placeholder: '01/01/2030', required: false },
    // Clés à plat : dans un item de bloc, le sous-espace s'écrit `repr_*` sans point.
    // PERSONNE_REPEATABLE en hérite par son `filter`, donc CEDANT_SCHEMA, CESSIONNAIRE_SCHEMA et
    // SOUSCRIPTEUR_SCHEMA l'obtiennent via schemaPersonne() — sans double insertion.
    ...blocRepresentation(null),
];

// Schéma d'un gérant dans un bloc répétable (SARL multi-gérants)
const GERANT_SCHEMA = [
    { id: 'civilite', label: 'Civilité', type: 'select', options: ['M.', 'Mme', 'Mlle'], required: true },
    { id: 'prenom_nom', label: 'Nom et prénoms', type: 'text', placeholder: 'Ibrahima DIALLO', required: true },
    { id: 'ne_a', label: 'Né(e) à', type: 'text', placeholder: 'Conakry', required: false },
    { id: 'date_naissance', label: 'Date de naissance', type: 'date', placeholder: '15/03/1985', required: false },
    { id: 'nationalite', label: 'Nationalité', type: 'text', placeholder: 'Guinéenne', required: false },
    { id: 'situation_matrimoniale', label: 'Situation matrimoniale', type: 'select', options: SITUATIONS_MATRIMONIALES, required: false },
    { id: 'regime_matrimonial', label: 'Régime matrimonial', type: 'select', options: REGIMES_MATRIMONIAUX, required: false },
    { id: 'demeurant_ville', label: 'Ville (résidence)', type: 'text', placeholder: 'Conakry', required: false },
    { id: 'commune', label: 'Commune (résidence)', type: 'text', placeholder: 'Kaloum', required: false },
    { id: 'quartier', label: 'Quartier (résidence)', type: 'text', placeholder: 'Almamya', required: false },
    { id: 'pays', label: 'Pays de résidence', type: 'text', placeholder: 'Guinée', required: false, readonly: true },
    { id: 'piece_type', label: "Type de pièce d'identité", type: 'text', placeholder: 'CNI CEDEAO / Passeport', required: false, datalist: PIECES_TYPES },
    { id: 'piece_numero', label: "N° pièce d'identité", type: 'text', placeholder: 'GN00123456', required: false, mono: true },
    { id: 'piece_delivree_le', label: 'Pièce délivrée le', type: 'date', placeholder: '01/01/2020', required: false },
    { id: 'piece_delivree_a', label: 'Délivrée à', type: 'text', placeholder: 'Conakry', required: false },
    { id: 'piece_expire_le', label: 'Expire le', type: 'date', placeholder: '01/01/2030', required: false },
];

/**
 * Fonctions de direction d'une SAS ou d'une SASU — miroir de `Partie::FONCTIONS_DIRIGEANT`,
 * verrouillé par `DirigeantsSasTest`.
 *
 * Relevées sur les actes de l'étude (`docs/ACTES/SAS`, `SASU`, 2026-12-10) : un Président,
 * obligatoire ; un ou plusieurs Directeurs Généraux et Directeurs Généraux Adjoints, facultatifs.
 * Le questionnaire SAS de l'étude les nomme dans le même ordre (« h.1) Obligatoire. PRESIDENT ;
 * h.2) Facultatif. DIRECTEUR GENERAL, DIRECTEUR GENERAL ADJOINT »).
 */
export const FONCTIONS_DIRIGEANT = ['Président', 'Directeur Général', 'Directeur Général Adjoint'];

/**
 * Un dirigeant de SAS / SASU : sa fonction, puis la même identité complète qu'un gérant.
 *
 * Un **bloc unique** plutôt qu'une section par fonction (choix de l'étude, 2026-12-10) : il colle
 * au RCCM, qui donne une ligne par dirigeant avec sa fonction, et aux déclarations sur l'honneur,
 * une par dirigeant. Les statuts, qui nomment le Président et le Directeur Général dans deux
 * articles distincts, les retrouvent par la fonction.
 *
 * Le président y était une série de champs plats (`soc.president_nom`, `_adresse`…) sans quartier,
 * sans dates de pièce ni fiche liable, et le Directeur Général un simple texte : les actes nomment
 * chacun avec son état civil complet. Les anciens champs restent lus en repli
 * (`ActesGeneratorService::deriverPersonnesParDefaut()`), un questionnaire étant un instantané.
 *
 * `mandat_annees` vide = « jusqu'à décision contraire des associés », l'autre rédaction des actes.
 * ⚠️ Président **personne morale** non pris en charge : les statuts l'admettent, aucun acte fourni
 * n'en donne la rédaction.
 */
const DIRIGEANT_SCHEMA = [
    { id: 'fonction', label: 'Fonction', type: 'select', options: FONCTIONS_DIRIGEANT, required: true },
    ...GERANT_SCHEMA,
    { id: 'mandat_annees', label: 'Durée du mandat (années)', type: 'number', placeholder: "Vide : jusqu’à décision contraire", required: false, mono: true },
];

/**
 * Une SAS et une SASU divisent leur capital en **actions**, pas en parts sociales : les actes de
 * l'étude ne disent jamais « parts ». Seuls les **libellés** changent — les clés restent
 * `soc.nombre_parts` et `parts_chiffres`, que les gabarits, les sommes de bloc et les dossiers
 * existants emploient déjà.
 */
const LIBELLES_ACTIONS = {
    'soc.nombre_parts': "Nombre d'actions",
    'soc.valeur_nominale_chiffres': "Valeur nominale d'une action (GNF)",
    parts_chiffres: "Nombre d'actions",
};

function enActions(champs) {
    return champs.map(f => (LIBELLES_ACTIONS[f.id] ? { ...f, label: LIBELLES_ACTIONS[f.id] } : f));
}

// ─── Société anonyme (plan `docs/kit-modeles/10`, session 1, 2026-12-11) ──────
//
// Mesuré sur le dossier réel PETROSIM (`docs/ACTES/SA/`) : le questionnaire SA ne savait pas
// décrire ce que les actes nomment — actionnaires sans identité, administrateurs sans état civil,
// PCA et DG à plat, ni requérant, ni banque, ni montant versé par souscripteur. 0 dossier SOC-SA
// en base : la refonte se fait **sans repli de lecture**, il n'y a aucun instantané à préserver.
//
// ⚠️ Seule la SA **avec Conseil d'Administration, PCA + DG** est outillée. La SA à Administrateur
// Général et la SA à PDG, que le questionnaire de l'étude prévoit, attendent sa réponse
// (question 5 du plan 10) : aucun acte fourni n'en donne la rédaction.

/**
 * Fonctions d'un membre du Conseil d'Administration — miroir de `Partie::FONCTIONS_ADMINISTRATEUR`,
 * verrouillé par `QuestionnaireSaTest`.
 *
 * Le PCA est **un administrateur** désigné par le conseil, d'où une fonction portée par la ligne
 * plutôt qu'une section à part (décision D2 du plan 10) : le RCCM Mo Bis et la feuille de présence
 * du CA l'écrivent parmi les administrateurs, avec la même identité.
 */
export const FONCTIONS_ADMINISTRATEUR = ["Président du Conseil d'Administration", 'Administrateur'];

/**
 * Un administrateur de SA : sa fonction au conseil, puis l'identité complète d'un gérant — le
 * Mo Bis et la feuille de présence du CA donnent civilité, nom, quartier, commune, ville, lieu et
 * date de naissance, nationalité. Le bloc ne portait que nom, nationalité, un domicile d'un seul
 * tenant et une fonction en texte libre.
 *
 * ⚠️ Administrateur **personne morale** (art. 14 des statuts PETROSIM, représentant permanent) non
 * pris en charge : aucun acte fourni n'en donne la rédaction (question 10 du plan 10).
 */
const ADMINISTRATEUR_SCHEMA = [
    { id: 'fonction', label: 'Fonction au conseil', type: 'select', options: FONCTIONS_ADMINISTRATEUR, required: true },
    ...GERANT_SCHEMA,
];

/**
 * La direction générale d'une SA : un Directeur Général, et des Directeurs Généraux Adjoints
 * facultatifs. Un bloc à part des administrateurs, parce que le DG **peut ne pas siéger** au
 * conseil (art. 20 des statuts PETROSIM) ; s'il y siège, il figure dans les deux blocs, comme il
 * figure dans le Mo Bis (administrateur) et dans le Mo (DG).
 *
 * Pas de durée de mandat : la rédaction des statuts SAS (« jusqu'à décision contraire des
 * associés ») ne vaut pas pour une SA, et les actes PETROSIM ne la donnent pas.
 */
const DIRIGEANT_SA_SCHEMA = [
    { id: 'fonction', label: 'Fonction', type: 'select', options: FONCTIONS_DIRIGEANT.filter(f => f !== 'Président'), required: true },
    ...GERANT_SCHEMA,
];

/** Mentions propres à un actionnaire personne morale. */
const SI_MORALE = { field: 'type_personne', equals: 'Personne morale' };

/**
 * Un actionnaire de SA : le schéma des associés — bimodal, représentation comprise — et ce que la
 * comparution de l'étude écrit d'une société actionnaire : « La société LOURA BUNKER SERVICES,
 * **en abrégé** « LBS », société Anonyme Unipersonnelle avec Administrateur Général **au capital
 * de** GNF …, ayant son siège social à …, **immatriculée** … sous le numéro … **du** … /
 * Représentée par Monsieur …, Administrateur Général Adjoint ».
 *
 * - `actions_chiffres` : **clé inchangée** (balise `${actionnaires.actions_chiffres}` et somme
 *   `SOMMES`), au lieu du `parts_chiffres` des associés.
 * - `libere_chiffres` : le montant **versé** par ce souscripteur — 100 %, 60 % et 43,66 % chez
 *   PETROSIM. Les bulletins et la liste des souscripteurs l'écrivent un par un ; il n'existait
 *   qu'un total, `soc.capital_libere_chiffres`. La somme des lignes doit lui être égale (`SOMMES`).
 * - `sigle`, `capital_chiffres`, `rccm_date` : saisis sur la ligne, **pas** sur la fiche — la
 *   table `clients` ne porte ni sigle, ni capital, ni date d'immatriculation. Ils ne sont donc pas
 *   des suffixes d'identité : un rattachement ne les masque pas (sinon : masqués **et** vides).
 * - `representant_qualite` : « Administrateur Général Adjoint ». Projetée de la fiche, comme le
 *   nom du représentant légal.
 *
 * `type_personne` redevient **obligatoire** : le commentaire qui l'avait rendu facultatif le
 * 2026-09-30 l'annonçait — « le jour où un gabarit ou un jeu de pièces l'emploie, il redeviendra
 * exigible ». Les deux l'emploient désormais (jeu `associe_morale`, sous-blocs
 * `actionnaires_morales` / `actionnaires_physiques`).
 */
const ACTIONNAIRE_SCHEMA = ASSOCIE_SCHEMA.flatMap((f) => {
    if (f.id === 'parts_chiffres') {
        return [
            { id: 'actions_chiffres', label: "Nombre d'actions souscrites", type: 'number', placeholder: '1000', required: true, mono: true },
            { id: 'libere_chiffres', label: 'Montant versé (GNF)', type: 'number', placeholder: '10000000', required: true, mono: true,
              note: 'Ce que ce souscripteur libère à la constitution. Les montants versés totalisent le capital libéré.' },
        ];
    }
    if (f.id === 'forme') {
        return [
            { id: 'sigle', label: 'Sigle', type: 'text', placeholder: 'LBS', required: false, showIf: SI_MORALE },
            { ...f, placeholder: 'SA avec Conseil d’Administration, SARL…' },
            { id: 'capital_chiffres', label: 'Capital social (GNF)', type: 'number', placeholder: '1000000000', required: false, mono: true, showIf: SI_MORALE },
        ];
    }
    if (f.id === 'rccm') {
        return [f, { id: 'rccm_date', label: "Date d'immatriculation", type: 'date', placeholder: '15/03/2015', required: false, showIf: SI_MORALE }];
    }
    if (f.id === 'representant_legal') {
        return [f, { id: 'representant_qualite', label: 'Qualité du représentant légal', type: 'text', placeholder: 'Administrateur Général', required: false, showIf: SI_MORALE }];
    }

    return [f];
});

/**
 * Le requérant de la DNS et de l'acte de dépôt des PV : « A LA REQUETE DE : Monsieur …, agissant
 * en vertu des pouvoirs qui lui ont été conférés aux termes de l'Assemblée Générale constitutive ».
 * Une personne physique, avec l'état civil et la pièce d'un gérant — le préfixe est dérivé de
 * `GER_FIELDS`, comme `gerant_entrant.*` et `liquidateur.*`, et se déclare donc dans
 * `TRIPLETS_GEO` et `PAIRES_DATES` comme eux.
 *
 * Tranché par l'étude le 2026-12-21 (question 6 du plan 10, décision #190) : laissé vide, le
 * requérant est le **Directeur Général** — le moteur reprend ses champs un à un
 * (`ActesGeneratorService::deriverPersonnesParDefaut()`). Une autre personne se saisit ici.
 */
const REQUERANT_SA_FIELDS = [
    ...GER_FIELDS.map((f, i) => ({
        ...f,
        id: f.id.replace(/^ger\./, 'requerant.'),
        section: i === 0 ? 'Requérant (DNS, dépôt des PV)' : undefined,
        ...(i === 0 ? { label: 'Civilité du requérant', clientRole: 'requerant' } : {}),
    })),
    { id: 'requerant.qualite', label: 'Qualité à l’acte', type: 'text', placeholder: 'Directeur Général', required: false,
      note: "Laissez la carte vide si le requérant est le Directeur Général : les actes reprennent son identité." },
];

/**
 * L'Assemblée Générale constitutive et la première réunion du Conseil d'Administration d'une SA :
 * ce que leurs PV écrivent et que rien ne dérive (décision #191, relevé du 2026-12-21). Le
 * questionnaire SA de l'étude n'en demande rien — ses PV PETROSIM étaient complétés à la main.
 *
 * Tout est **facultatif** : une valeur absente laisse dans l'acte les pointillés d'avant. Le
 * président de séance et l'auteur de la convocation de l'AG ne se saisissent pas : le PV pose la
 * règle (« le représentant légal de l'actionnaire ayant le plus grand nombre de souscriptions »),
 * `VariantesRedaction::seancesSa()` l'applique. La date de l'AG est plus haut (`soc.date_ag_constitutive`).
 * Les personnes s'écrivent comme dans l'acte, civilité comprise (« Madame Saran SANGARE »).
 */
const SEANCES_SA_FIELDS = [
    { id: 'soc.ag_ouverture_heure', label: "AG constitutive — heure d'ouverture", type: 'time', required: false, section: 'Assemblée constitutive et premier Conseil' },
    { id: 'soc.ag_cloture_heure', label: 'AG constitutive — heure de clôture', type: 'time', required: false },
    { id: 'soc.ag_scrutateur_1', label: 'AG — premier scrutateur', type: 'text', placeholder: 'Madame Saran SANGARE', required: false },
    { id: 'soc.ag_scrutateur_2', label: 'AG — second scrutateur', type: 'text', placeholder: 'Monsieur Boubacar HANN', required: false },
    { id: 'soc.ag_secretaire', label: 'AG — secrétaire de séance', type: 'text', placeholder: 'Monsieur Aliou DOUKOURE', required: false },
    { id: 'soc.mandat_administrateurs_annees', label: 'Durée du mandat des premiers administrateurs (années)', type: 'number', placeholder: '2', required: false, mono: true },
    { id: 'soc.date_attestation_versement', label: "Date de l'attestation de versement du capital (banque)", type: 'date', placeholder: '10/03/2026', required: false,
      note: 'Citée par les statuts (article 7).' },
    { id: 'soc.ca_date', label: 'Premier Conseil — date', type: 'date', placeholder: '02/03/2026', required: false },
    { id: 'soc.ca_heure', label: 'Premier Conseil — heure', type: 'time', required: false },
    { id: 'soc.ca_convocateur', label: 'Premier Conseil — convoqué par', type: 'text', placeholder: 'Monsieur Mamadou TRAORE', required: false },
    { id: 'soc.ca_president', label: 'Premier Conseil — président de séance', type: 'text', placeholder: 'Madame Saran SANGARE', required: false },
    { id: 'soc.ca_secretaire', label: 'Premier Conseil — secrétaire de séance', type: 'text', placeholder: 'Monsieur Mamadou TRAORE', required: false },
];

// ─── Société anonyme unipersonnelle (plan `docs/kit-modeles/11`, 2026-12-22) ──
//
// Les actes remis par l'étude (`docs/ACTES/SAU/`) décrivent **deux** SAU : avec Conseil
// d'Administration (TEMSG) et avec Administrateur Général (AMCO). Le questionnaire part de celui de
// la SA — même bloc `actionnaires`, limité à une ligne — et n'ajoute que ce que ces actes écrivent
// et que la SA ne savait pas dire.

/**
 * Modes d'administration d'une SAU — miroir de `App\Enums\VarianteSau`, verrouillé par
 * `ParitesVariantesSocieteTest`. C'est la **variante** du type d'acte : elle décide des actes.
 */
export const MODES_ADMINISTRATION_SAU = ["Conseil d'Administration", 'Administrateur Général'];

const SI_CONSEIL_SAU = { field: 'soc.mode_administration', equals: "Conseil d'Administration" };
const SI_ADMINISTRATEUR_GENERAL = { field: 'soc.mode_administration', equals: 'Administrateur Général' };

/** Miroir de `Partie::FONCTIONS_ADMINISTRATEUR_GENERAL`, verrouillé par `QuestionnaireSauTest`. */
export const FONCTIONS_ADMINISTRATEUR_GENERAL = ['Administrateur Général', 'Administrateur Général Adjoint'];

/**
 * Une adresse hors de Guinée, écrite comme l'acte la donne : « au 2 Cairnhill Circle, Unit 15-04
 * Singapour 229811 », « en France, 44 Rue Baudelaire… ». Ni quartier ni commune n'y existent, et le
 * référentiel de lieux est guinéen. Saisie sur la ligne et non sur la fiche, qui n'a pas de colonne
 * pour elle : ce n'est donc **pas** un suffixe d'identité, un rattachement ne la masque pas.
 */
const ADRESSE_ETRANGERE = {
    id: 'adresse_etrangere', label: "Adresse à l'étranger, telle que l'acte l'écrit", type: 'text',
    placeholder: 'au 2 Cairnhill Circle, Singapour', required: false,
    note: 'Avec sa préposition (« au … », « en France, … »). Remplace alors quartier et commune.',
};

const PROFESSION = { id: 'profession', label: 'Profession', type: 'text', placeholder: 'Ingénieur', required: false };

const avecAdresseEtrangere = (champs, ...suite) => champs.flatMap(
    f => (f.id === 'pays' ? [f, ADRESSE_ETRANGERE, ...suite] : [f]),
);

/** L'actionnaire unique : celui de la SA, plus le registre étranger et l'adresse étrangère. */
const ACTIONNAIRE_SAU_SCHEMA = avecAdresseEtrangere(ACTIONNAIRE_SCHEMA).flatMap(f => (f.id === 'rccm'
    ? [{ id: 'registre', label: "Registre d'immatriculation", type: 'text', placeholder: 'Registre des Compagnies', required: false, showIf: SI_MORALE,
         note: 'Vide pour une société guinéenne : « Registre de Commerce et du Crédit Mobilier ».' },
       { ...f, label: "Numéro d'immatriculation" }]
    : [f]));

const ADMINISTRATEUR_SAU_SCHEMA = avecAdresseEtrangere(ADMINISTRATEUR_SCHEMA, PROFESSION);
const DIRIGEANT_SAU_SCHEMA = avecAdresseEtrangere(DIRIGEANT_SA_SCHEMA);

/** « Dès à présent Monsieur …, pour une durée de deux (02) années » (statuts AMCO, article 15). */
const ADMINISTRATEUR_GENERAL_SCHEMA = [
    { id: 'fonction', label: 'Fonction', type: 'select', options: FONCTIONS_ADMINISTRATEUR_GENERAL, required: true },
    ...avecAdresseEtrangere(GERANT_SCHEMA),
    { id: 'mandat_annees', label: 'Durée du premier mandat (années)', type: 'number', placeholder: '2', required: false, mono: true },
];

/**
 * Le requérant de la DNSV et de l'acte de dépôt d'une SAU : un « porteur de pièces », **pas** le
 * Directeur Général de la règle SA (#190). Il se saisit — question 3 du plan 11.
 *
 * Dans les **deux** modes depuis le 2026-12-24 (#201) : la DNSV existe aussi avec un Administrateur
 * Général, et sortirait « A LA REQUÊTE DE : ………………… » si le formulaire ne le demandait qu'au Conseil.
 */
const REQUERANT_SAU_FIELDS = GER_FIELDS.map((f, i) => ({
    ...f,
    id: f.id.replace(/^ger\./, 'requerant.'),
    section: i === 0 ? 'Requérant (DNSV, acte de dépôt)' : undefined,
    ...(i === 0 ? { label: 'Civilité du requérant', clientRole: 'requerant', note: 'Le porteur de pièces qui comparaît devant le notaire.' } : {}),
}));

/** Ce que l'acte de dépôt cite des trois actes sous seing privé — pointillés à défaut. */
const DEPOT_SAU_FIELDS = [
    { id: 'soc.date_decisions_constitutives', label: "Décisions constitutives de l'actionnaire unique — date", type: 'date', placeholder: '04/11/2026', section: 'Actes sous seing privé déposés' },
    { id: 'soc.depot_pages_decisions', label: 'Décisions constitutives — nombre de pages', type: 'number', placeholder: '3', mono: true },
    { id: 'soc.date_statuts_ssp', label: 'Statuts sous seing privé — date', type: 'date', placeholder: '04/11/2026' },
    { id: 'soc.depot_pages_statuts', label: 'Statuts — nombre de pages', type: 'number', placeholder: '16', mono: true },
    { id: 'soc.ca_date', label: 'Premier Conseil — date', type: 'date', placeholder: '04/11/2026' },
    { id: 'soc.depot_pages_conseil', label: 'PV du premier Conseil — nombre de pages', type: 'number', placeholder: '3', mono: true },
    { id: 'soc.mandat_administrateurs_annees', label: 'Premier mandat des administrateurs et des commissaires (exercices)', type: 'number', placeholder: '2', mono: true },
].map(f => ({ ...f, required: false, showIf: SI_CONSEIL_SAU }));

// Formes juridiques — miroir de App\Enums\FormeSociete (9 cas depuis le CR de juillet
// 2026, qui a ajouté SCS et SAU). Une seule liste : les questionnaires en portaient
// chacun leur copie de sept valeurs, et les deux formes ajoutées n'y sont jamais entrées.
export const FORMES_SOCIETE = ['SA', 'SAU', 'SARL', 'SARLU', 'SAS', 'SASU', 'SNC', 'SCS', 'GIE'];

// Ce que le registre et une modification admettent : une succursale n'est pas une forme de société
// (elle ne se constitue pas), mais elle a une fiche et se modifie. Miroir de Societe::formesAdmises().
export const FORMES_REGISTRE = [...FORMES_SOCIETE, FORME_SUCCURSALE];

// ─── Blocs de la modification de société ─────────────────────────────────────

// Identité d'une personne dans un bloc répétable, sans donnée propre à l'acte.
// Dérivé d'ASSOCIE_SCHEMA (mêmes mentions que celles exigées par les actes réels) privé
// de `parts_chiffres`, qui est justement la donnée d'acte : chaque rôle apporte la sienne
// (parts cédées, parts acquises, montant souscrit…).
const PERSONNE_REPEATABLE = [
    ...ASSOCIE_SCHEMA.filter(f => f.id !== 'parts_chiffres'),
    { id: 'telephone', label: 'Téléphone', type: 'tel', placeholder: '622 XX XX XX', required: false },
    { id: 'email', label: 'Email', type: 'email', placeholder: 'email@exemple.com', required: false },
];

// Compose le schéma d'un rôle : ses champs propres à l'acte sont insérés juste après le
// type de personne, avant l'état civil — pour que la donnée qui distingue le rôle soit
// lue en premier, et non noyée en fin de formulaire.
function schemaPersonne(champsActe) {
    const i = PERSONNE_REPEATABLE.findIndex(f => f.id === 'type_personne');
    return [
        ...PERSONNE_REPEATABLE.slice(0, i + 1),
        ...champsActe,
        ...PERSONNE_REPEATABLE.slice(i + 1),
    ];
}

const CEDANT_SCHEMA = schemaPersonne([
    { id: 'parts_detenues', label: 'Parts détenues avant cession', type: 'number', placeholder: '100', required: false, mono: true },
    { id: 'parts_cedees', label: 'Parts cédées', type: 'number', placeholder: '40', required: true, mono: true },
    { id: 'prix_cession', label: 'Prix de cession (GNF)', type: 'number', placeholder: '20 000 000', required: false, mono: true },
]);

const CESSIONNAIRE_SCHEMA = schemaPersonne([
    { id: 'parts_acquises', label: 'Parts acquises', type: 'number', placeholder: '40', required: true, mono: true },
    { id: 'prix_paye', label: 'Prix payé (GNF)', type: 'number', placeholder: '20 000 000', required: false, mono: true },
]);

const SOUSCRIPTEUR_SCHEMA = schemaPersonne([
    { id: 'parts_souscrites', label: 'Parts souscrites', type: 'number', placeholder: '100', required: true, mono: true },
    { id: 'montant_souscrit', label: 'Montant souscrit (GNF)', type: 'number', placeholder: '50 000 000', required: true, mono: true },
]);

// Le bloc « gérant » couvre les deux types de changement — statutaire et non statutaire :
// les champs sont identiques, seul l'impact sur les statuts diffère, et c'est
// TypeModificationStatutaire::impacteStatuts() qui le porte, pas le formulaire.
const SHOW_IF_GERANT = {
    field: 'modif.types',
    // Un seul bloc pour tous les changements de dirigeant : le serveur les rend exclusifs l'un de l'autre.
    includesAny: [
        'Changement de gérant statutaire', 'Changement de gérant non statutaire',
        "Changement de président du conseil d'administration", "Changement d'administrateur",
        'Changement de directeur général', "Changement d'administrateur général",
        'Succursale — changement de représentant légal',
    ],
};
const SI_SOCIETE = { field: 'soc.forme', equals: FORME_SUCCURSALE, not: true };
const SI_SUCCURSALE = { field: 'soc.forme', equals: FORME_SUCCURSALE };
const SI_COMMISSAIRE = { field: 'modif.types', includes: 'Changement de commissaire aux comptes' };
const SI_SOCIETE_MERE = { field: 'modif.types', includes: 'Succursale — changement de la société mère' };
const SI_FERMETURE = { field: 'modif.types', includes: 'Succursale — fermeture' };

// Gérant entrant — bloc scalaire préfixé, rattachable à une fiche client (c'est lui dont
// les pièces d'identité sont exigées). Dérivé de GER_FIELDS pour ne pas redéclarer les
// dix-sept mentions d'état civil et de pièce d'identité une troisième fois.
const GERANT_ENTRANT_FIELDS = [
    ...GER_FIELDS.map((f, i) => ({
        ...f,
        id: f.id.replace(/^ger\./, 'gerant_entrant.'),
        showIf: SHOW_IF_GERANT,
        ...(i === 0
            ? { label: 'Civilité du gérant entrant', section: 'Gérant entrant', clientRole: 'gerant_entrant' }
            : {}),
    })),
    { id: 'gerant_entrant.duree_mandat', label: 'Durée du mandat', type: 'text', placeholder: 'Indéterminée / 4 ans', required: false, showIf: SHOW_IF_GERANT },
    { id: 'gerant_entrant.pouvoirs', label: 'Pouvoirs conférés', type: 'textarea', placeholder: 'Pouvoirs les plus étendus pour agir au nom de la société…', required: false, showIf: SHOW_IF_GERANT },
];

// ── Dissolution : conditions de phase et bloc liquidateur ──────────────────
//
// `dissolution.phase` porte la variante du type d'acte `SOC-DIS` (miroir de
// `App\Enums\VarianteDissolution`). Les deux conditions ci-dessous sont les seules à la lire :
// déclarées une fois, elles ne peuvent pas diverger entre les champs qu'elles gouvernent.
const SHOW_IF_DISSOLUTION = { field: 'dissolution.phase', equals: 'Dissolution anticipée' };
const SHOW_IF_CLOTURE     = { field: 'dissolution.phase', equals: 'Clôture de la liquidation' };

/**
 * Bloc de personne **bimodale** — physique ou morale — dérivé de GER_FIELDS.
 *
 * Écrit le 2026-09-28 après lecture de deux actes réels de l'étude (`PV DECISION ASSOCIE.docx`
 * et `MY_INSERTION.doc`, dossier L'OR D'AFRIQUE) : le liquidateur nommé y est **le Cabinet
 * TEDSOM SARLU**, une société, « représenté par Monsieur … ». Le bloc liquidateur, dérivé du
 * gérant, ne savait décrire qu'une personne physique — il ne pouvait donc pas produire cet acte.
 *
 * Un seul helper pour deux emplacements (le requérant et le liquidateur) : redéclarer les
 * dix-sept mentions d'état civil une quatrième fois était le défaut que la dérivation de
 * `GERANT_ENTRANT_FIELDS` avait déjà évité.
 *
 * Convention reprise d'`ASSOCIE_SCHEMA`, qui résout le même problème dans un bloc répétable :
 * une civilité qui inclut « Société », **un** champ de nom qui sert de dénomination, et les
 * mentions propres à chaque nature sous condition. Les champs d'état civil passent tous en
 * facultatif — les exiger bloquerait une personne morale, qui n'en a aucun.
 *
 * ⚠️ N'inscrit **pas** le rôle dans `Partie::ROLES_ADMETTANT_PERSONNE_MORALE` : cette constante
 * ne gouverne que le **jeu de pièces**, et le liquidateur est délibérément sans pièces. La
 * projection, elle, bascule sur le type du client, pas sur le rôle — elle écrit donc déjà
 * `denomination`, `forme`, `rccm` et `representant_legal` dès qu'une fiche morale est liée.
 */
/**
 * Rend bimodal un bloc d'identité déjà préfixé : la même personne peut être physique ou morale.
 *
 * Trois gestes, et c'est tout :
 *
 *  1. un champ **Nature** est inséré en tête, et c'est **lui** qui porte `section` / `clientRole` ;
 *  2. les mentions propres aux personnes physiques passent sous condition ;
 *  3. « Société » rejoint les civilités, et les mentions propres aux personnes morales
 *     (forme, RCCM, représentant légal et sa qualité) sont ajoutées en queue, sous condition.
 *
 * ⚠️ **`section` et `clientRole` sont retirés des champs reçus et portés par « Nature ».**
 * `groupFieldsBySection()` (lib/partiesPayload.js) ouvre une carte sur le **premier** champ qui
 * porte `section` : laisser la marque sur la civilité ferait tomber « Nature » — déclaré avant
 * elle — dans la carte **précédente**. Constaté à l'écran le 2026-09-30, sur la dissolution : le
 * select « Nature » du requérant s'affichait sous « Décision de dissolution », celui du
 * liquidateur dans la carte du requérant. Le nettoyage porte sur **tous** les champs reçus, et
 * pas seulement le premier : `GER_FIELDS[0]` porte `section: 'Gérant'` pour son usage d'origine,
 * et le spread le recopiait — une carte « Gérant » rouvrait au milieu de la personne.
 *
 * Le `prefix` du groupe reste celui du bloc (`partiesPayload.js` lit `fields[0].id`), donc le
 * payload `parties` n'est pas affecté par ce déplacement.
 *
 * ⚠️ `physiqueParDefaut` n'est pas une commodité, c'est une question de **données existantes**.
 * Avec la condition stricte (`equals: 'Personne physique'`), un bloc dont la clé `type_personne`
 * n'a jamais existé voit tout son état civil **disparaître** — c'est le cas des 12 dossiers
 * SARLU/SASU du registre. La forme tolérante (`equals: 'Personne morale', not: true`, supportée
 * par `estVisible()`) montre l'état civil tant qu'on n'a pas déclaré l'inverse, et rend « Nature »
 * facultatif : on ne le renseigne que pour dire « c'est une société ». Les blocs répétables et la
 * dissolution gardent la forme stricte — mesuré, leurs items portent tous la valeur.
 *
 * @param champs   champs d'identité, **déjà préfixés**
 * @param options  prefixe, section, clientRole, showIfSection, physiqueParDefaut
 */
function rendreBimodal(champs, { prefixe, section, clientRole, showIfSection = null, physiqueParDefaut = false }) {
    const cle = (id) => `${prefixe}.${id}`;
    const et = (condition) => (showIfSection
        ? { all: [showIfSection, ...(condition ? [condition] : [])] }
        : condition);

    const EST_PHYSIQUE = physiqueParDefaut
        ? { field: cle('type_personne'), equals: 'Personne morale', not: true }
        : { field: cle('type_personne'), equals: 'Personne physique' };
    const EST_MORALE = { field: cle('type_personne'), equals: 'Personne morale' };

    const identite = champs.map((f) => {
        const suffixe = f.id.slice(prefixe.length + 1);

        return {
            ...f,
            section: null,
            clientRole: null,
            showIf: et(PHYSIQUE_SEULEMENT.includes(suffixe) ? EST_PHYSIQUE : f.showIf ?? null),
            // Une société comparaît sous sa dénomination : la civilité doit pouvoir le dire.
            ...(suffixe === 'civilite' ? { options: [...(f.options ?? []), 'Société'] } : {}),
        };
    });

    return [
        { id: cle('type_personne'), label: 'Nature', type: 'select', options: ['Personne physique', 'Personne morale'], required: !physiqueParDefaut, showIf: et(null), section, clientRole },
        ...identite,
        { id: cle('forme'), label: 'Forme juridique', type: 'text', placeholder: 'SARL, SA…', required: false, showIf: et(EST_MORALE) },
        { id: cle('rccm'), label: 'Numéro RCCM', type: 'text', placeholder: 'GN-CON-2020-B-XXXX', required: false, mono: true, showIf: et(EST_MORALE) },
        // « Le Cabinet TEDSOM SARLU **représenté par Monsieur …** » : c'est le représentant
        // légal de la société nommée, pas un mandataire sous procuration — à ne pas confondre
        // avec le sous-espace `repr_*`, qui décrit une représentation à l'acte.
        { id: cle('representant_legal'), label: 'Représentant légal', type: 'text', placeholder: 'Ibrahima DIALLO', required: false, showIf: et(EST_MORALE) },
        { id: cle('representant_qualite'), label: 'Qualité du représentant légal', type: 'text', placeholder: 'Gérant', required: false, showIf: et(EST_MORALE) },
    ];
}

/**
 * Bloc de personne **dérivé du gérant**, avec une politique propre : tout l'état civil devient
 * facultatif au-delà du nom.
 *
 * C'est justifié ici et nulle part ailleurs : le liquidateur et le requérant d'une dissolution
 * peuvent être des sociétés, et exiger une date de naissance les rendrait insaisissables. Là où
 * l'étude a besoin d'un état civil complet — la constitution d'une SARLU — on **conditionne**
 * sans relâcher, en appelant `rendreBimodal()` directement.
 */
function personneBimodale(prefixe, { section, clientRole, libelleCivilite, libelleNom, showIfSection = null }) {
    const identite = GER_FIELDS.map((f, i) => ({
        ...f,
        id: f.id.replace(/^ger\./, `${prefixe}.`),
        required: i <= 1 ? f.required : false,
        ...(i === 0 ? { label: libelleCivilite } : {}),
        ...(i === 1 ? { label: libelleNom } : {}),
    }));

    return rendreBimodal(identite, { prefixe, section, clientRole, showIfSection });
}

// Liquidateur — dérivé de GER_FIELDS par substitution de préfixe, comme GERANT_ENTRANT_FIELDS.
//
// Le bloc ne comptait auparavant que trois champs libres : `liquidateur.nom`,
// `liquidateur.qualite` et une `liquidateur.adresse` en texte libre. C'est pourtant le
// dirigeant qui signe les actes de liquidation et représente la société : il lui faut le même
// état civil et la même pièce d'identité qu'à un gérant, sans quoi l'acte ne peut pas
// l'identifier.
//
// Cela corrige au passage une dérivation morte d'`ActesGeneratorService`, qui recomposait
// `liquidateur.adresse` depuis un quartier, une commune et une ville qui **n'existaient pas**
// dans ce questionnaire. Les trois champs géo existent désormais, et avec eux la cascade du
// référentiel de lieux — à condition de les inscrire en clair dans TRIPLETS_GEO, ce que la
// dérivation ne fait pas d'elle-même (c'est le défaut qu'a connu `gerant_entrant.*`).
//
// ⚠️ `liquidateur.nom` devient `liquidateur.prenom_nom`, par cohérence avec tous les autres
// blocs de personne. Aucune donnée n'est perdue : mesuré le 2026-09-28, la base ne contient
// aucun dossier SOC-DIS, et les deux gabarits Word du type sont des marque-places sans fichier.
const LIQUIDATEUR_FIELDS = [
    ...personneBimodale('liquidateur', {
        section: 'Liquidateur',
        clientRole: 'liquidateur',
        libelleCivilite: 'Civilité du liquidateur',
        libelleNom: 'Nom et prénoms / Dénomination du liquidateur',
        showIfSection: SHOW_IF_DISSOLUTION,
    }),
    { id: 'liquidateur.qualite', label: 'Qualité du liquidateur', type: 'text', placeholder: 'Associé / Tiers désigné / Cabinet', required: true, showIf: SHOW_IF_DISSOLUTION },
    // « nommé pour une durée de trois (03) mois à compter de la dissolution » (PV du 05/12/2023).
    //
    // ⚠️ Saisi, et non paramétré globalement : cette durée est **décidée par l'assemblée**, acte
    // par acte. C'est ce que le seul acte réel disponible établit, et c'est ce qui invalidait le
    // premier modèle — un seuil unique dans les paramètres aurait figé une décision variable.
    // Les trois mois sont l'usage observé sur ce dossier, pas une règle vérifiée.
    // ⚠️ Suffixe `_chiffres` délibéré : c'est lui qui fait dériver `_lettres` et `_formate` par
    // le moteur. L'acte écrit « une durée de trois (03) mois » — il lui faut les deux formes, et
    // un nom en `_mois` n'en aurait produit aucune.
    { id: 'liquidateur.duree_mandat_chiffres', label: 'Durée du mandat (mois)', type: 'number', placeholder: '3', required: false, mono: true, showIf: SHOW_IF_DISSOLUTION,
      note: "À compter de la dissolution. Laisser vide si le mandat court « pour la durée de la liquidation »." },
    { id: 'liquidateur.remuneration', label: 'Rémunération du liquidateur', type: 'text', placeholder: 'Prévue ultérieurement', required: false, showIf: SHOW_IF_DISSOLUTION },
    { id: 'liquidateur.pouvoirs', label: 'Pouvoirs conférés', type: 'textarea', placeholder: "Pouvoirs les plus étendus pour réaliser l'actif et apurer le passif…", required: false, showIf: SHOW_IF_DISSOLUTION },
];

/**
 * Requérant de l'acte — l'associé unique, ou son mandataire.
 *
 * Absent jusqu'au 2026-09-28, et c'était un manque de fond : le PV réel comparaît « A LA REQUETE
 * DE : Monsieur …, Administrateur de Société, agissant en qualité de gérant de la Société », puis
 * « **A ce, non présent, mais représenté par** Monsieur …, en vertu des pouvoirs qui lui ont été
 * conférés […] aux termes d'une procuration établie en date du 04 Décembre 2023 ». Sans partie
 * déclarée, ni la comparution ni la procuration ne pouvaient s'accrocher à quoi que ce soit.
 *
 * Préfixe `pp` — celui de la première personne physique d'un acte, déjà employé par la vente, le
 * bail et la donation. Il est déjà inscrit dans `PREFIXES_REPRESENTATION`, `TRIPLETS_GEO` et
 * `PAIRES_DATES` : aucune table dérivée à compléter, et la cascade géo comme les contrôles de
 * dates fonctionnent d'emblée.
 *
 * Rôle `associe_unique` : il existe déjà, admet la personne morale et porte le jeu de pièces des
 * associés. ⚠️ **Limite assumée** — une dissolution décidée par **plusieurs** associés demanderait
 * un bloc répétable. Aucun acte de ce type n'a été fourni, et le PV disponible est écrit d'un bout
 * à l'autre pour un associé unique : inventer la forme plurielle serait deviner.
 */
const REQUERANT_DISSOLUTION_FIELDS = [
    ...personneBimodale('pp', {
        section: 'Associé unique (requérant)',
        clientRole: 'associe_unique',
        libelleCivilite: "Civilité de l'associé unique",
        libelleNom: 'Nom et prénoms / Dénomination',
        showIfSection: SHOW_IF_DISSOLUTION,
    }),
    { id: 'pp.qualite', label: "Qualité à l'acte", type: 'text', placeholder: 'Gérant de la société / Associé unique', required: false, showIf: SHOW_IF_DISSOLUTION },
    // La procuration du PV : « non présent, mais représenté par … ». Le sous-espace `pp.repr_*`
    // et `${pp.comparution}` en découlent.
    ...blocRepresentation('pp', { showIfSection: SHOW_IF_DISSOLUTION }),
];

// Bailleur (personne physique) — Bail
const PP_BAILLEUR = [
    { id: 'pp.civilite', label: 'Civilité du bailleur', type: 'select', options: ['M.', 'Mme', 'Mlle', 'M. et Mme'], required: true, section: 'Bailleur', clientRole: 'bailleur' },
    { id: 'pp.prenom_nom', label: 'Nom et prénoms', type: 'text', placeholder: 'Ibrahima DIALLO', required: true },
    // Cités par les baux de l'étude comme `loc.ne_a` ci-dessous, et oubliés ici jusqu'au 2026-12-24 :
    // « Né(e) à , le ; » pour tout bailleur.
    { id: 'pp.ne_a', label: 'Né(e) à', type: 'text', placeholder: 'Conakry', required: false },
    { id: 'pp.date_naissance', label: 'Date de naissance', type: 'date', placeholder: '01/01/1980', required: false },
    { id: 'pp.nationalite', label: 'Nationalité', type: 'text', placeholder: 'Guinéenne', required: false },
    { id: 'pp.adresse', label: 'Adresse du bailleur', type: 'text', placeholder: 'Quartier, Commune, Ville', required: true },
    { id: 'pp.piece_type', label: "Type de pièce d'identité", type: 'text', placeholder: 'CNI CEDEAO / Passeport', required: true, datalist: PIECES_TYPES },
    { id: 'pp.piece_numero', label: 'Numéro de pièce', type: 'text', placeholder: 'GN00123456', required: true, mono: true },
    { id: 'pp.telephone', label: 'Téléphone bailleur', type: 'tel', placeholder: '622 XX XX XX', required: false },
    { id: 'pp.email', label: 'Email bailleur', type: 'email', placeholder: 'email@exemple.com', required: false },
];

// Locataire / Preneur (loc.*) — Bail
const LOC_PRENEUR = [
    { id: 'loc.civilite', label: 'Civilité du locataire/preneur', type: 'select', options: ['M.', 'Mme', 'Mlle', 'M. et Mme', 'Société'], required: true, section: 'Locataire / Preneur', clientRole: 'locataire' },
    { id: 'loc.prenom_nom', label: 'Nom et prénoms / Dénomination', type: 'text', placeholder: 'Mariama SOW / Société XYZ SARL', required: true },
    // ⚠️ Ajoutés le 2026-11-02, et pas par symétrie : les contrats de bail fournis par
    // l'étude citent `${loc.ne_a}` et `${loc.date_naissance}`, que le questionnaire ne
    // collectait pas. Les deux balises ressortaient donc **littéralement** dans l'acte —
    // le générateur laisse en l'état ce qu'il ne sait pas remplir.
    //
    // Facultatifs comme `pp.ne_a` et `acq.ne_a` dans les autres questionnaires : un locataire
    // peut être une société, qui ne naît nulle part. Les deux suffixes figurent déjà dans
    // `SUFFIXES_IDENTITE`, donc une fiche client rattachée les renseigne — le contrôle B de
    // `verifier-sections-questionnaire.mjs` le vérifie.
    { id: 'loc.ne_a', label: 'Né(e) à', type: 'text', placeholder: 'Conakry', required: false },
    { id: 'loc.date_naissance', label: 'Date de naissance', type: 'date', placeholder: '01/01/1990', required: false },
    { id: 'loc.nationalite', label: 'Nationalité / Pays', type: 'text', placeholder: 'Guinéenne', required: false },
    { id: 'loc.adresse', label: 'Adresse du locataire', type: 'text', placeholder: 'Quartier, Commune, Ville', required: true },
    { id: 'loc.piece_type', label: "Type de pièce", type: 'text', placeholder: 'CNI CEDEAO / RCCM', required: true, datalist: PIECES_TYPES },
    { id: 'loc.piece_numero', label: 'Numéro de pièce', type: 'text', placeholder: 'GN00123456', required: true, mono: true },
    { id: 'loc.telephone', label: 'Téléphone locataire', type: 'tel', placeholder: '622 XX XX XX', required: false },
    { id: 'loc.email', label: 'Email locataire', type: 'email', placeholder: 'email@exemple.com', required: false },
];

// ─────────────────────────────────────────────────────────────────────────────
// QUESTIONNAIRES
// ─────────────────────────────────────────────────────────────────────────────

// ── Succursale d'une société étrangère (SOC-SUC) ────────────────────────
//
// Relevé champ par champ sur `docs/ACTES/QUESTIONNAIRE SUCCURSALE Etude MAB.doc` : l'étude y
// informations complémentaires (régime fiscal de faveur, ouverture de compte). Le reste — forme fermée
// et capital de la mère, procès-verbal — vient des actes et des notes remis le 2026-12-24 (#202). (dénomination, adresse du siège, email, objet social « en accord
// avec les activités de la société mère », représentant légal, publication au JAL) et deux
// informations complémentaires (régime fiscal de faveur, ouverture de compte). Rien d'autre n'est
// ajouté ici.
//
// ⚠️ **`soc.*` désigne la succursale, pas la société mère.** C'est la succursale que l'étude
// immatricule et suit : elle a le siège en Guinée, l'objet, le RCCM, et c'est elle qui devient la
// fiche société du dossier. Tout l'outillage existant la sert alors sans rien apprendre — la mise
// en capitales du siège et de la dénomination dans les actes, le triplet géographique, le
// registre des sociétés. La société mère vit sous son propre préfixe `mere.*`, le seul nouveau.
//
// ⚠️ Le représentant légal garde le préfixe **`ger.`**, sous un libellé qui dit « représentant
// légal ». Ce n'est pas une approximation : le formulaire RCCM range ses coordonnées sous
// « RENSEIGNEMENTS RELATIFS AUX DIRIGEANTS — Gérants, Administrateurs **ou associés ayant le
// pouvoir d'engager la personne morale** », et la déclaration sur l'honneur, qui ne parle que de
// la personne, s'applique mot pour mot. Un préfixe de plus aurait obligé chaque miroir
// (projection d'identité, pièces, représentation, dérivation des dates) à l'apprendre, pour la
// même personne au même endroit des mêmes documents.
const SUCCURSALE_REPRESENTANT = GER_FIELDS.map((f, i) => ({
    ...f,
    ...(i === 0
        ? { label: 'Civilité du représentant légal', section: 'Représentant légal', clientRole: 'gerant',
            note: 'Il dirige la succursale, et comparaît à l’acte de dépôt comme porteur de pièces.' }
        : {}),
}));

/** Miroir de `RedactionSuccursale::libellesFormes()`, verrouillé par `SuccursaleTest`. */
export const FORMES_SOCIETE_MERE = [
    'Société Anonyme', 'Société Anonyme Unipersonnelle',
    'Société à Responsabilité Limitée', 'Société à Responsabilité Limitée Unipersonnelle',
    'Société par Actions Simplifiée', 'Société par Actions Simplifiée Unipersonnelle',
    'Autre forme',
];
export const NOMBRES_ASSOCIES_MERE = ['Un seul', 'Plusieurs'];
/** La **variante** du type d'acte — miroir de `App\Enums\VarianteSuccursale`, verrouillé par `SuccursaleTest`. */
export const ORIGINES_PV_SUCCURSALE = ["Établi par l'étude", 'Fourni par le client'];

const SI_AUTRE_FORME_MERE = { field: 'mere.forme_juridique', equals: 'Autre forme' };
const SI_PV_ETUDE = { field: 'pv.origine', equals: "Établi par l'étude" };
const DEVISES_CAPITAL = ['Francs CFA', 'Francs Guinéens', 'Dollars US', 'Euros'];

/** Un associé de la société mère : l'identité d'un actionnaire de SAU, sans ses actions. */
const ASSOCIE_MERE_SCHEMA = ACTIONNAIRE_SAU_SCHEMA
    .filter(f => !['actions_chiffres', 'libere_chiffres', 'sigle', 'capital_chiffres', 'rccm_date'].includes(f.id))
    .flatMap(f => (f.id === 'adresse_etrangere' ? [f, PROFESSION] : [f]));

/**
 * Le procès-verbal qui décide l'ouverture (note de l'étude, 2026-12-24) : le client l'apporte, et
 * c'est une pièce de la société mère ; ou l'étude le rédige, et il faut alors savoir qui le signe.
 * Sa date et ses pages sont citées par l'acte de dépôt et l'insertion dans les deux cas.
 */
const PV_SUCCURSALE_FIELDS = [
    // Jamais `publicIntake` : ce choix décide des actes produits, c'est à l'étude de le poser.
    { id: 'pv.origine', label: 'Procès-verbal de la société mère', type: 'select', options: ORIGINES_PV_SUCCURSALE, required: true, section: 'Procès-verbal de la société mère',
      note: 'Fourni par le client : à déposer dans les pièces de la société mère. Sinon, l’application le produit.' },
    { id: 'pv.date', label: 'Date du procès-verbal', type: 'date', placeholder: '12/06/2026', required: false,
      note: 'Vide : des pointillés à compléter à la main.' },
    { id: 'pv.heure', label: 'Heure', type: 'time', required: false, showIf: SI_PV_ETUDE },
    { id: 'pv.pages', label: 'Nombre de pages du procès-verbal', type: 'number', placeholder: '2', required: false, mono: true,
      note: 'Cité par l’acte de dépôt.' },
    {
        id: 'mere_associes', type: 'repeatable', label: 'Associés ou actionnaires de la société mère', section: 'Associés de la société mère', clientRole: 'associe_mere',
        min: 1, max: 20, showIf: SI_PV_ETUDE,
        fields: ASSOCIE_MERE_SCHEMA,
        uneSeuleSi: [
            { champ: 'mere.forme_juridique', parmi: FORMES_SOCIETE_MERE.filter(f => f.endsWith('Unipersonnelle')) },
            { champ: 'mere.associes_nombre', parmi: ['Un seul'] },
        ],
    },
];

const SOCIETE_MERE_FIELDS = [
    // `clientRole: 'societe_mere'` → jeu de pièces `associe_morale`, qui est **exactement** la
    // liste de l'étude pour la société mère : Statuts, RCCM, Procès-Verbal, pièce d'identité du
    // représentant légal. Mesuré, pas supposé — les quatre entrées coïncident une à une.
    { id: 'mere.denomination', label: 'Dénomination de la société mère', type: 'text', placeholder: 'Ex : KOUMI INVESTMENTS LTD', required: true, section: 'Société mère', clientRole: 'societe_mere' },
    // Liste fermée depuis le 2026-12-24 : la forme décide des mots du procès-verbal (« l'actionnaire
    // unique … décision », « les associés … résolution ») — `RedactionSuccursale`. Une forme étrangère
    // ne dit pas combien d'associés elle a : on le demande.
    { id: 'mere.forme_juridique', label: 'Forme juridique', type: 'select', options: FORMES_SOCIETE_MERE, required: true,
      note: 'Décide des termes des actes : actionnaire ou associé, décision ou résolution.' },
    { id: 'mere.forme_autre', label: 'Forme juridique, en toutes lettres', type: 'text', placeholder: 'Ex : Limited Company', required: true, showIf: SI_AUTRE_FORME_MERE },
    { id: 'mere.associes_nombre', label: "Nombre d'associés", type: 'select', options: NOMBRES_ASSOCIES_MERE, required: true, showIf: SI_AUTRE_FORME_MERE },
    // « SUCCURSALE D'UNE PERSONNE MORALE **ETRANGERE** » : le pays est ce qui fait la succursale.
    // Texte libre et non une liste : le référentiel de lieux de ce dépôt ne couvre que la Guinée,
    // et inventer une liste de pays serait une contrainte de plus sans source.
    { id: 'mere.pays', label: 'Pays de la société mère', type: 'text', placeholder: 'Ex : République du Mali', required: true },
    { id: 'mere.siege', label: 'Adresse du siège social (société mère)', type: 'text', placeholder: 'Bamako, quartier Badalabougou, rue 12', required: true,
      note: 'Sans le pays : les actes l’ajoutent.' },
    // Obligatoire depuis le 2026-12-24 (note de l'étude) : « le numéro du RCCM siège doit figurer sur
    // le RCCM de la succursale ».
    { id: 'mere.rccm', label: "N° RCCM (ou d'immatriculation) de la société mère", type: 'text', placeholder: 'RCCM/ML-BKO/2020.B.1234', required: true, mono: true },
    { id: 'mere.rccm_date', label: "Date d'immatriculation", type: 'date', placeholder: '15/03/2020', required: false,
      note: 'Citée par l’avis de publication.' },
    // Le capital de la mère figure en tête du PV et de l'acte de dépôt, dans SA devise. La **durée**
    // a disparu : le RCCM de succursale de l'étude laisse cette case vide.
    { id: 'mere.capital_chiffres', label: 'Capital social de la société mère', type: 'number', placeholder: '10000000', required: false, mono: true },
    { id: 'mere.capital_devise', label: 'Devise du capital', type: 'text', placeholder: 'Francs CFA', required: false, datalist: DEVISES_CAPITAL },
    // Demandés par le tableau « PIECES A FOURNIR OBLIGATOIREMENT » du questionnaire de l'étude,
    // colonne « POUR LA SOCIETE MERE » : « N° de tél » et « Email de la société ».
    { id: 'mere.telephone', label: 'Téléphone de la société mère', type: 'tel', placeholder: '+232 XX XX XX XX', required: false },
    { id: 'mere.email', label: 'Email de la société mère', type: 'email', placeholder: 'contact@societe.com', required: false },
];

/** Partie principale ⇒ bloc des personnes ajoutées du même côté. */
const BLOCS_VENTE = { pp: 'co_vendeurs', acq: 'co_acquereurs' };

/**
 * Une partie à une vente — les trois ventes et les quatre cartes (vendeur, acquéreur, et les
 * personnes ajoutées de chaque côté) partagent ce schéma (module Vente, lot 3).
 *
 * `prefixe` : `pp` / `acq` pour la partie principale, `null` pour une ligne de bloc.
 *
 * Une personne ou une société. Dans la section principale, « Nature » reste facultative et tout ce
 * qui n'est pas une société est une personne : les ventes antérieures n'ont pas ce champ, et leur
 * état civil disparaîtrait. Le serveur suit la même règle : `App\Enums\VarianteVente`.
 *
 * Les mentions que la fiche client ne porte pas (père, mère, circonscription, autorité, capital,
 * sigle, date du RCCM) restent saisies ici même quand une fiche est liée.
 */
function partieVente(prefixe, { section = null, clientRole = null, quoi }) {
    const cle = (id) => (prefixe ? `${prefixe}.${id}` : id);
    const MORALE = { field: cle('type_personne'), equals: 'Personne morale' };
    const PHYSIQUE = { ...MORALE, not: true };
    const personne = (id, label, reste = {}) => ({ id: cle(id), label, type: 'text', required: false, ...reste, showIf: PHYSIQUE });
    const societe = (id, label, reste = {}) => ({ id: cle(id), label, type: 'text', required: false, ...reste, showIf: MORALE });

    return [
        { id: cle('type_personne'), label: 'Nature', type: 'select', options: ['Personne physique', 'Personne morale'],
          required: !prefixe, ...(section ? { section, clientRole } : {}) },

        personne('civilite', `Civilité ${quoi}`, { type: 'select', options: ['M.', 'Mme', 'Mlle', 'M. et Mme'], required: true }),
        personne('prenom_nom', `Nom et prénoms ${quoi}`, { placeholder: 'Ibrahima DIALLO', required: true }),
        personne('pere_nom', 'Nom du père', { placeholder: 'Mamadou DIALLO' }),
        personne('mere_nom', 'Nom de la mère', { placeholder: 'Fatoumata BAH' }),
        personne('ne_a', 'Né(e) à', { placeholder: 'Conakry' }),
        personne('date_naissance', 'Date de naissance', { type: 'date', placeholder: '15/03/1985' }),
        // Beaucoup d'actes de naissance anciens ne portent que l'année (2026-12-30). Hors de
        // `SUFFIXES_IDENTITE` : la fiche client n'a pas cette donnée, elle reste donc saisie ici.
        { ...personne('annee_naissance', 'Année de naissance, si elle seule est connue', { type: 'year', placeholder: '1960', mono: true,
            note: "L'acte écrit alors « en mille neuf cent soixante »." }),
          showIf: { all: [PHYSIQUE, { field: cle('date_naissance'), not: true }] } },
        personne('nationalite', 'Nationalité', { placeholder: 'Guinéenne' }),
        personne('situation_matrimoniale', 'Situation matrimoniale', { type: 'select', options: SITUATIONS_MATRIMONIALES }),
        personne('regime_matrimonial', 'Régime matrimonial', { type: 'select', options: REGIMES_MATRIMONIAUX }),
        personne('demeurant_ville', 'Ville (résidence)', { placeholder: 'Conakry', required: true }),
        personne('commune', 'Commune (résidence)', { placeholder: 'Kaloum', required: true }),
        personne('quartier', 'Quartier (résidence)', { placeholder: 'Almamya', required: true }),
        personne('circonscription', 'Circonscription', { placeholder: 'Commune de Ratoma, Conakry / Préfecture de Kindia' }),
        personne('pays', 'Pays de résidence', { placeholder: 'Guinée', readonly: true }),
        personne('piece_type', 'Type de pièce', { placeholder: 'CNI CEDEAO / Passeport', required: true, datalist: PIECES_TYPES }),
        personne('piece_numero', 'Numéro de pièce', { placeholder: 'GN00123456', required: true, mono: true }),
        personne('piece_delivree_le', 'Pièce délivrée le', { type: 'date', placeholder: '01/01/2020' }),
        personne('piece_delivree_a', 'Délivrée à', { placeholder: 'Conakry' }),
        personne('piece_autorite', 'Délivrée par', { placeholder: 'Ministère de la Sécurité' }),
        personne('piece_expire_le', 'Expire le', { type: 'date', placeholder: '01/01/2030' }),

        societe('denomination', 'Dénomination', { placeholder: 'FAYA DISTRIBUTION', required: true,
            note: "Sans article : l'acte écrit « LA SOCIETE » ou « L'ENTREPRISE »." }),
        societe('sigle', 'Sigle', { placeholder: 'FD' }),
        societe('forme', 'Forme juridique en toutes lettres', { placeholder: 'Société Anonyme / Entreprise Individuelle' }),
        societe('capital_chiffres', 'Capital (GNF)', { type: 'number', placeholder: '100000000', mono: true }),
        societe('siege_ville', 'Ville du siège', { placeholder: 'Conakry', required: true }),
        societe('siege_commune', 'Commune du siège', { placeholder: 'Kaloum', required: true }),
        societe('siege_quartier', 'Quartier du siège', { placeholder: 'Almamya', required: true }),
        societe('siege_pays', 'Pays du siège', { placeholder: 'République de Guinée' }),
        societe('siege_adresse', 'Adresse du siège', { placeholder: 'Immeuble, 7ème Avenue, BP 1234' }),
        societe('rccm', 'Numéro RCCM', { placeholder: 'GN.TCC.2020.B.00000', required: true, mono: true }),
        societe('rccm_date', 'Date du RCCM', { type: 'date' }),

        { id: cle('telephone'), label: 'Téléphone', type: 'tel', placeholder: '622 XX XX XX', required: false },
        { id: cle('email'), label: 'Email', type: 'email', placeholder: 'email@exemple.com', required: false },
        // Répartition décidée entre les parties : jamais demandée au client par le lien public.
        { id: cle('part'), label: 'Part (%)', type: 'number', placeholder: '50', required: false, mono: true, decimals: 2, interne: true,
          ...(prefixe ? { showIf: { field: BLOCS_VENTE[prefixe] } } : {}) },

        // Une société ne comparaît que par quelqu'un : la case devient obligatoire pour elle.
        ...blocRepresentation(prefixe, { vente: true }).map(f => (f.id === cle('est_represente') ? {
            ...f, requisSi: MORALE,
            raisonSiVide: 'Une société est représentée à l’acte : cochez, puis désignez son représentant',
        } : f)),

        // Les lignes n'ont pas de carte à part pour le procès-verbal : il suit la société.
        ...(prefixe ? [] : pvVente(null, MORALE)),
    ];
}

/** Procès-verbal d'une société qui vend ou achète. */
function pvVente(prefixe, MORALE, section = null) {
    const cle = (id) => (prefixe ? `${prefixe}.${id}` : id);

    return [
        { id: cle('pv_date'), label: 'Date du procès-verbal', type: 'date', required: false, showIf: MORALE, ...(section ? { section } : {}) },
        { id: cle('pv_heure'), label: 'Heure de la réunion', type: 'time', required: false, showIf: MORALE },
        { id: cle('pv_operation'), label: 'Opération autorisée', type: 'text', placeholder: "L'achat de la parcelle n° 12", required: false, showIf: MORALE },
        prefixe
            ? { id: cle('pv_associes'), label: 'Associé présent', type: 'repeatable', min: 0, max: 30, boutonAjout: 'Ajouter un associé', showIf: MORALE, fields: [
                { id: 'nom', label: 'Nom et prénoms / Dénomination', type: 'text', placeholder: 'Ibrahima DIALLO', required: true },
                { id: 'parts', label: 'Nombre de parts', type: 'number', placeholder: '50', required: false, mono: true },
            ] }
            // Un bloc ne se répète pas dans un bloc.
            : { id: 'pv_associes', label: 'Associés présents et leurs parts', type: 'textarea', placeholder: 'Ibrahima DIALLO : 50 parts', required: false, showIf: MORALE },
        ...(prefixe ? [{ id: cle('pv_parts_capital'), label: 'Nombre total de parts ou actions de la société', type: 'number', placeholder: '100', required: false, mono: true, showIf: MORALE,
            note: 'Seulement si un associé est absent. Vide, les pourcentages se calculent sur les associés saisis.' }] : []),
    ];
}

/** Troisième nature du vendeur : ses héritiers. Miroir de `App\Support\SuccessionVente::NATURE`. */
export const NATURE_HERITIERS = 'Héritiers (succession)';

const SI_HERITIERS = { field: 'pp.type_personne', equals: NATURE_HERITIERS };
const SAUF_HERITIERS = { ...SI_HERITIERS, not: true };

/**
 * Le vendeur d'un immeuble, qui peut aussi être une succession : ce choix retire tout ce qui décrit
 * **un** vendeur, sinon une identité à moitié saisie resterait dans l'acte à côté des héritiers.
 */
const vendeurOuHeritiers = (champs) => champs.map((f, i) => (i === 0
    // Qualifier la vente revient à l'étude : le choix n'est pas offert sur le lien public.
    ? { ...f, options: [...f.options, NATURE_HERITIERS], optionsInternes: [NATURE_HERITIERS] }
    : { ...f, showIf: f.showIf ? { all: [SAUF_HERITIERS, f.showIf] } : SAUF_HERITIERS }));

/** Un côté de la vente : la partie principale, les personnes ajoutées, le procès-verbal. */
function coteVente(prefixe, { section, clientRole, quoi, autres }) {
    return [
        ...partieVente(prefixe, { section, clientRole, quoi }),
        { id: BLOCS_VENTE[prefixe], label: autres.label, type: 'repeatable', required: false, section: autres.section,
          clientRole: autres.clientRole, min: 0, max: 10, boutonAjout: 'Ajouter une personne',
          fields: partieVente(null, { quoi }) },
        ...pvVente(prefixe, { field: `${prefixe}.type_personne`, equals: 'Personne morale' }, `Procès-verbal de la société (${section.toLowerCase()})`),
    ];
}

const VENDEUR_VENTE = coteVente('pp', { section: 'Vendeur', clientRole: 'vendeur', quoi: 'du vendeur',
    autres: { section: 'Autres vendeurs', label: 'Autre vendeur', clientRole: 'co_vendeur' } });

/** Un héritier est représenté par un autre héritier, déjà saisi, ou par quelqu'un d'extérieur. */
export const REPRESENTANT_HERITIER = 'Un autre héritier';
export const HERITIER_DIRECT = 'Héritier direct';

/** Une ligne du bloc des héritiers : l'identité d'un vendeur, plus sa place dans la succession. */
function champsHeritier() {
    const TIERS = { field: 'repr_qui', equals: REPRESENTANT_HERITIER, not: true };
    // Le titre décrit le pouvoir, pas la personne : il reste dû quand un autre héritier représente.
    const duTitre = (id) => /^repr_(titre_|qualite$)/.test(id);

    const identite = partieVente(null, { quoi: "de l'héritier" })
        .filter(f => f.showIf?.equals !== 'Personne morale' || f.showIf.not)
        .filter(f => !['type_personne', 'part', 'est_represente', 'representation_motif'].includes(f.id) && !f.id.startsWith('repr_'))
        .map(({ showIf, ...f }) => ({
            ...f,
            ...(f.id === 'civilite' ? { options: ['M.', 'Mme', 'Mlle'] } : {}),
            ...(f.id === 'annee_naissance' ? { showIf: { field: 'date_naissance', not: true } } : {}),
        }));

    const representation = blocRepresentation(null, { vente: true })
        .filter(f => f.id !== 'repr_pouvoir_encaisser')
        .flatMap((f) => {
            if (f.id === 'representation_motif') return [
                // Un héritier est une personne : jamais le représentant légal d'une société.
                { ...f, options: MOTIFS_REPRESENTATION.slice(0, 2) },
                { id: 'repr_qui', label: 'Représenté par', type: 'select', options: [REPRESENTANT_HERITIER, 'Un tiers'], required: true, showIf: EST_REPRESENTE(null) },
                { id: 'repr_heritier', label: 'Héritier qui le représente', type: 'select', optionsDe: 'heritiersSuccession', required: true,
                  showIf: { all: [EST_REPRESENTE(null), { field: 'repr_qui', equals: REPRESENTANT_HERITIER }] } },
            ];

            return [f.id.startsWith('repr_') && !duTitre(f.id) ? { ...f, showIf: { all: [f.showIf, TIERS] } } : f];
        });

    return [
        { id: 'branche', label: 'Place dans la succession', type: 'select', optionsDe: 'branchesSuccession', required: false, interne: true,
          note: "Laissez vide pour un héritier direct. Une branche se crée au-dessus." },
        { id: 'lien', label: 'Lien avec le défunt', type: 'select', options: LIENS_HERITIER, required: true },
        { id: 'lien_precision', label: 'Précisez le lien', type: 'text', placeholder: 'petit-fils', required: true, showIf: { field: 'lien', equals: 'Autre' } },
        { id: 'administrateur', label: 'Administrateur de la succession', type: 'checkbox', required: false, interne: true,
          note: 'Une seule personne : elle signe la vente pour tous les héritiers.' },
        ...identite,
        { id: 'present', label: 'Présent en personne', type: 'checkbox', required: false, interne: true, showIf: { ...EST_REPRESENTE(null), not: true } },
        ...representation,
    ];
}

/** Miroir de `App\Support\SuccessionVente::LIENS`. */
export const LIENS_HERITIER = ['Fils', 'Fille', 'Veuf', 'Veuve', 'Autre'];

/** Qui a rédigé le procès-verbal du conseil de famille. Miroir de `SuccessionVente::PV_*`. */
export const ORIGINES_PV_FAMILLE = ["Établi par l'étude", 'Fourni par la famille'];

const SI_PV_FOURNI = { all: [SI_HERITIERS, { field: 'pvf.origine', equals: ORIGINES_PV_FAMILLE[1] }] };

/** Le jugement sert aussi à une vente ordinaire dont le vendeur tient le bien d'un héritage. */
const SI_JUGEMENT = { any: [SI_HERITIERS, { field: 'bien.origine_mode', equals: 'Héritage' }] };

/** La succession qui vend : le défunt, le jugement, les branches, les héritiers, le conseil de famille. */
const SUCCESSION_VENTE = [
    { id: 'succ.defunt_civilite', label: 'Civilité du défunt', type: 'select', options: ['M.', 'Mme', 'Mlle'], required: true, section: 'Défunt', showIf: SI_HERITIERS },
    { id: 'succ.defunt_nom', label: 'Nom et prénoms du défunt', type: 'text', placeholder: 'Mamadou BAH', required: true, showIf: SI_HERITIERS },
    { id: 'succ.defunt_profession', label: 'Profession', type: 'text', placeholder: 'Commerçant', required: false, showIf: SI_HERITIERS },
    { id: 'succ.defunt_domicile', label: 'Dernier domicile', type: 'text', placeholder: 'Quartier, Commune, Ville', required: false, showIf: SI_HERITIERS },
    { id: 'succ.deces_date', label: 'Date du décès', type: 'date', required: true, showIf: SI_HERITIERS },
    { id: 'succ.deces_lieu', label: 'Lieu du décès', type: 'text', placeholder: 'Conakry', required: false, showIf: SI_HERITIERS },
    { id: 'succ.deces_cause', label: 'Cause du décès (facultatif)', type: 'text', placeholder: 'des suites de maladie', required: false, showIf: SI_HERITIERS },

    { id: 'succ.jugement_numero', label: "Numéro du jugement d'hérédité", type: 'text', placeholder: '1234', required: false, requisSi: SI_HERITIERS, mono: true, section: "Jugement d'hérédité", showIf: SI_JUGEMENT },
    { id: 'succ.jugement_tribunal', label: 'Tribunal', type: 'text', placeholder: 'Tribunal de Première Instance de Dixinn', required: false, requisSi: SI_HERITIERS, showIf: SI_JUGEMENT },
    { id: 'succ.jugement_date', label: "Date de l'audience", type: 'date', required: false, requisSi: SI_HERITIERS, showIf: SI_JUGEMENT },

    { id: 'succ.branches', label: 'Branche', type: 'repeatable', required: false, section: "Branches d'héritiers décédés", min: 0, max: 100, boutonAjout: "Ajouter la branche d'un héritier décédé", showIf: SI_HERITIERS,
      note: "Un héritier décédé est remplacé par ses propres héritiers : créez sa branche ici, puis rattachez-y ses membres dans la liste des héritiers.",
      fields: [
          { id: 'civilite', label: "Civilité de l'héritier décédé", type: 'select', options: ['M.', 'Mme', 'Mlle'], required: true },
          { id: 'nom', label: 'Nom et prénoms', type: 'text', placeholder: 'Ousmane BAH', required: true },
          { id: 'jugement_numero', label: "Numéro de son jugement d'hérédité", type: 'text', placeholder: '1234', required: true, mono: true },
          { id: 'jugement_tribunal', label: 'Tribunal', type: 'text', placeholder: 'Tribunal de Première Instance de Dixinn', required: true },
          { id: 'jugement_date', label: "Date de l'audience", type: 'date', required: true },
      ] },

    // Sans limite pratique : les blocs du formulaire s'arrêtaient à dix lignes.
    { id: 'succ.heritiers', label: 'Héritier', type: 'repeatable', required: true, section: 'Héritiers', clientRole: 'heritier', min: 1, max: 500, boutonAjout: 'Ajouter un héritier', showIf: SI_HERITIERS,
      exige: [{ champ: 'administrateur', valeur: true, message: "Désignez l'administrateur de la succession parmi les héritiers" }],
      auPlus: [{ champ: 'administrateur', valeur: true, max: 1, message: "Une succession n'a qu'un administrateur" }],
      fields: champsHeritier() },

    { id: 'pvf.origine', label: 'Procès-verbal du conseil de famille', type: 'select', options: ORIGINES_PV_FAMILLE, required: true, section: 'Conseil de famille', showIf: SI_HERITIERS,
      note: "Établi par l'étude, il est produit avec la feuille de présence." },
    { id: 'pvf.date', label: 'Date du procès-verbal', type: 'date', required: false, requisSi: SI_PV_FOURNI, showIf: SI_HERITIERS },
    { id: 'pvf.forme', label: 'Forme', type: 'text', placeholder: 'sous seing privé', datalist: ['sous seing privé', 'authentique'], required: false, showIf: SI_PV_FOURNI },
    { id: 'pvf.depot_notaire', label: 'Notaire chez qui il est déposé', type: 'text', placeholder: 'Maître …', required: false, showIf: SI_PV_FOURNI },
    { id: 'pvf.depot_adresse', label: "Adresse de l'office", type: 'text', placeholder: 'Quartier, Commune, Ville', required: false, showIf: SI_PV_FOURNI },
    { id: 'pvf.depot_date', label: 'Date du dépôt', type: 'date', required: false, showIf: SI_PV_FOURNI },
];

/** Comment le prix est payé. Miroir des libellés de `App\Enums\MoyenPaiement`. */
export const MODES_PAIEMENT_PRIX = ['Espèces', 'Chèque', 'Virement', 'Mobile money'];

/** À qui et comment le prix d'une succession est payé. */
const PAIEMENT_SUCCESSION = [
    { id: 'prix.beneficiaire', label: 'Bénéficiaire du prix', type: 'text', placeholder: "L'administrateur de la succession", required: false, section: 'Paiement du prix aux héritiers', showIf: SI_HERITIERS,
      note: "Laissé vide, c'est l'administrateur." },
    { id: 'prix.mode', label: 'Mode de paiement', type: 'select', options: MODES_PAIEMENT_PRIX, required: false, showIf: SI_HERITIERS },
    { id: 'prix.banque', label: 'Banque', type: 'text', placeholder: 'Ecobank Guinée SA', required: false, datalist: BANQUES, showIf: SI_HERITIERS },
    { id: 'prix.compte_intitule', label: 'Intitulé du compte', type: 'text', placeholder: 'Succession Mamadou BAH', required: false, showIf: SI_HERITIERS },
];

const VENDEUR_IMMEUBLE = [...vendeurOuHeritiers(VENDEUR_VENTE), ...SUCCESSION_VENTE];

const ACQUEREUR_VENTE = coteVente('acq', { section: 'Acquéreur', clientRole: 'acheteur', quoi: "de l'acquéreur",
    autres: { section: 'Autres acquéreurs', label: 'Autre acquéreur', clientRole: 'co_acheteur' } });

/** Ce que devient un bien occupé. Miroir de `DocumentsVente::ISSUES` : chaque réponse appelle une lettre. */
export const ISSUES_OCCUPATION = ['Le locataire part', 'Le bail continue', 'Le vendeur libère les lieux'];

/** Réponses dont dépendent la variante et les documents d'une vente. Miroir de `DocumentsVente::CLES`. */
export const CHAMPS_CHOIX_VENTE = [
    'pp.type_personne', 'acq.type_personne', 'procuration.par_etude', 'bien.occupe', 'bien.occupation_issue', 'pvf.origine',
];

const SI_ISSUE = (...issues) => ({ all: [
    { field: 'bien.occupe', equals: true },
    ...(issues.length === 1 ? [{ field: 'bien.occupation_issue', equals: issues[0] }] : []),
] });

const OCCUPATION_VENTE = [
    { id: 'bien.occupe', label: 'Le bien est occupé', type: 'checkbox', required: false, section: 'Occupation du bien' },
    { id: 'bien.occupation_issue', label: 'Que devient l\'occupation ?', type: 'select', options: ISSUES_OCCUPATION, required: true,
      note: 'Détermine la lettre ou l\'engagement à produire.', showIf: SI_ISSUE() },
    { id: 'bien.occupant_nom', label: "Nom de l'occupant", type: 'text', placeholder: 'Mariama SOW', required: false, showIf: SI_ISSUE() },
    { id: 'bien.occupant_adresse', label: "Adresse de l'occupant", type: 'text', placeholder: 'Quartier, Commune, Ville', required: false, showIf: SI_ISSUE() },
    { id: 'bien.preavis_debut', label: 'Début du préavis', type: 'date', required: false, showIf: SI_ISSUE('Le locataire part') },
    { id: 'bien.preavis_duree_chiffres', label: 'Durée du préavis (mois)', type: 'number', placeholder: '3', required: false, mono: true, showIf: SI_ISSUE('Le locataire part') },
    { id: 'bien.preavis_fin', label: 'Fin du préavis', type: 'date', required: false, showIf: SI_ISSUE('Le locataire part') },
    { id: 'bien.loyers_avance_chiffres', label: "Loyers payés d'avance (GNF)", type: 'number', placeholder: '5000000', required: false, mono: true,
      showIf: { all: [SI_ISSUE(), { field: 'bien.occupation_issue', equals: 'Le vendeur libère les lieux', not: true }] } },
    { id: 'bien.liberation_date', label: 'Date limite de libération des lieux', type: 'date', required: false,
      showIf: { all: [SI_ISSUE(), { field: 'bien.occupation_issue', equals: 'Le bail continue', not: true }] } },
    // Distinct du préavis, qui est celui du locataire.
    { id: 'bien.liberation_delai_chiffres', label: 'Délai de libération par le vendeur (mois)', type: 'number', placeholder: '3', required: false, mono: true,
      note: "Laissé vide, le contrat n'écrit que la date limite.", showIf: SI_ISSUE('Le vendeur libère les lieux') },
];

/** D'où le vendeur tient le bien. Miroir de `DocumentsVente::ORIGINE_ACHAT` pour le premier. */
export const ORIGINES_BIEN = ['Achat', 'Héritage', 'Donation', 'Autre'];

const ORIGINE_VENTE = [
    // Des héritiers tiennent le bien du défunt : la question ne se pose plus, c'est le titre de
    // celui-ci qu'on décrit. L'une ou l'autre ouvre la section, jamais les deux.
    { id: 'bien.arrete_numero', label: "Numéro de l'arrêté d'attribution", type: 'text', placeholder: '1234/MUH/CAB', required: false, mono: true, section: 'Origine de propriété', showIf: SI_HERITIERS },
    { id: 'bien.arrete_autorite', label: "Autorité qui a pris l'arrêté", type: 'text', placeholder: "Ministre de l'Urbanisme et de l'Habitat", required: false, showIf: SI_HERITIERS },
    { id: 'bien.arrete_date', label: "Date de l'arrêté", type: 'date', required: false, showIf: SI_HERITIERS },
    { id: 'bien.origine_mode', label: 'Comment le vendeur a-t-il eu le bien ?', type: 'select', options: ORIGINES_BIEN, required: false, section: 'Origine de propriété', showIf: SAUF_HERITIERS,
      avertir: { si: ['Héritage', 'Donation', 'Autre'], message: "Le texte de l'acte ne convient qu'à un vendeur qui a acheté le bien : demandez à l'étude la rédaction à employer." } },
    { id: 'bien.ancien_proprietaire_civilite', label: "Civilité de l'ancien propriétaire", type: 'select', options: ['Monsieur', 'Madame'], required: false },
    { id: 'bien.ancien_proprietaire_nom', label: "Nom de l'ancien propriétaire", type: 'text', placeholder: 'Mamadou BAH', required: false },
    { id: 'bien.origine_acte_nature', label: "Nature de l'acte d'origine", type: 'text', placeholder: 'acte de vente notarié', required: false },
    { id: 'bien.origine_acte_date', label: "Date de l'acte d'origine", type: 'date', required: false },
    { id: 'bien.origine_depot_notaire', label: 'Déposé chez le notaire', type: 'text', placeholder: 'Maître …, notaire à Conakry', required: false },
    { id: 'bien.origine_bordereau', label: "Numéro du bordereau d'origine", type: 'text', required: false, mono: true },
    { id: 'bien.origine_propriete', label: "Précisions sur l'origine", type: 'textarea', placeholder: 'Achat selon acte du…', required: false },
];

/**
 * Tarif d'enregistrement : normal, ou l'un des trois cas de faveur de l'article 534 du CGI.
 * Miroir de `DocumentsVente::FAVEURS`. Sans réponse, la vente est au tarif normal.
 */
export const REGIMES_FISCAUX_VENTE = [
    'Tarif normal',
    'Bâtiment à démolir pour reconstruire',
    "Terrain destiné à des maisons exclusivement d'habitation",
    'Achat par une entreprise industrielle pour son exploitation',
];

const FISCALITE_VENTE = [
    { id: 'fiscalite.regime', label: "Droits d'enregistrement", type: 'select', options: REGIMES_FISCAUX_VENTE, required: false, defaut: 'Tarif normal', section: 'Fiscalité',
      note: "Les trois autres choix sont les cas de faveur de l'article 534 du Code général des impôts." },
];

const USAGES_BIEN = ['Habitation', 'Résidentiel', 'Commercial', 'Industriel', 'Mixte', 'Agricole'];

/** Ce que les deux ventes d'immeuble décrivent de la même façon. */
const immeubleVente = ({ parcelleRequise, lieu }) => [
    { id: 'bien.parcelle_numero', label: 'Numéro de parcelle', type: 'text', placeholder: '12', required: parcelleRequise, mono: true, section: 'Bien immobilier', publicIntake: true },
    { id: 'bien.lot', label: 'Lot', type: 'text', placeholder: '7', required: false, publicIntake: true },
    lieu,
    { id: 'bien.quartier', label: 'Quartier du bien', type: 'text', placeholder: 'Kaporo', required: false, publicIntake: true },
    { id: 'bien.commune', label: 'Commune du bien', type: 'text', placeholder: 'Ratoma', required: false, publicIntake: true },
    { id: 'bien.prefecture', label: 'Préfecture', type: 'text', placeholder: 'Dubréka', required: false, publicIntake: true },
    { id: 'bien.ville', label: 'Ville du bureau foncier et du plan', type: 'text', placeholder: 'Dubréka', required: false,
      note: 'Laissée vide, la préfecture est reprise.' },
    { id: 'bien.bati', label: 'Bâti ou non bâti', type: 'select', options: ['Bâti', 'Non bâti'], required: false, publicIntake: true },
    { id: 'bien.nature_terrain', label: 'Nature du terrain', type: 'text', placeholder: 'un terrain urbain bâti, comportant des constructions', required: true, publicIntake: true },
    { id: 'bien.usage', label: 'Usage', type: 'select', options: USAGES_BIEN, required: true, publicIntake: true },
    { id: 'bien.superficie', label: 'Superficie (m²)', type: 'number', placeholder: '500', required: true, mono: true, publicIntake: true },
    // Demandés pour la vente par des héritiers seulement : les ventes ordinaires ne changent pas.
    { id: 'bien.magasins_chiffres', label: 'Nombre de magasins', type: 'number', placeholder: '12', required: false, mono: true, showIf: SI_HERITIERS },
    { id: 'bien.description_libre', label: 'Description du bien', type: 'textarea', placeholder: 'douze magasins et une cour', required: false, showIf: SI_HERITIERS },
    { id: 'bien.plan_copie_par', label: 'Copie du plan de masse certifiée conforme par', type: 'text', placeholder: 'le Directeur du cadastre', required: false, showIf: SI_HERITIERS },
    { id: 'bien.plan_copie_date', label: 'Date de cette certification', type: 'date', required: false, showIf: SI_HERITIERS },
];

/**
 * Prix, origine des fonds et échéancier — les trois ventes. La somme des versements doit égaler le
 * prix : `SOMMES`, contrôlé aussi par le serveur.
 */
const prixVente = ({ noteEcheancier = null } = {}) => [
    { id: 'bien.prix_vente_chiffres', label: 'Prix de vente (GNF)', type: 'number', placeholder: '250000000', required: true, mono: true, section: 'Transaction', publicIntake: true },
    // Fixée avant la signature, elle s'écrit dans l'acte ; la date de signature l'emporte ensuite.
    { id: 'vente.date_acte', label: "Date de l'acte", type: 'date', required: false, interne: true,
      note: "Laissez vide tant qu'elle n'est pas fixée : l'acte garde des pointillés." },
    { id: 'acq.origine_fonds', label: "Origine des fonds de l'acquéreur", type: 'text', placeholder: 'fonds propres', required: false, defaut: 'fonds propres' },
    { id: 'echeancier', label: 'Versement', type: 'repeatable', required: false, min: 0, max: 12, boutonAjout: 'Ajouter un versement',
      ...(noteEcheancier ? { note: noteEcheancier } : {}),
      fields: [
          { id: 'nature', label: 'Nature', type: 'select', options: ['Acompte', 'Solde'], required: true },
          { id: 'montant_chiffres', label: 'Montant (GNF)', type: 'number', placeholder: '100000000', required: true, mono: true },
          { id: 'date_limite', label: 'Date limite', type: 'date', required: false },
          { id: 'condition', label: 'Condition du versement', type: 'text', placeholder: 'à la libération effective du bien', required: false },
      ] },
];

const PROCURATION_VENTE = [
    { id: 'procuration.par_etude', label: "Une partie est représentée et l'étude rédige la procuration", type: 'checkbox', required: false, section: 'Procuration' },
];

export const QUESTIONNAIRES = {

    // ── SARLU — Associé unique ──────────────────────────────────────────────
    creation_sarlu: [
        ...SOC_BASE,
        ...PP_ASSOCIE_UNIQUE,
        // Gérant : souvent l'associé unique lui-même → champs masqués par défaut
        { id: 'ger.est_different', label: "Le gérant est une personne différente de l'associé unique", type: 'checkbox', section: 'Gérant', clientRole: 'gerant', required: false },
        { id: 'ger.civilite', label: 'Civilité du gérant', type: 'select', options: ['M.', 'Mme', 'Mlle'], required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.prenom_nom', label: 'Nom et prénoms', type: 'text', placeholder: 'Ibrahima DIALLO', required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.ne_a', label: 'Né(e) à', type: 'text', placeholder: 'Conakry', required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.date_naissance', label: 'Date de naissance', type: 'date', placeholder: '15/03/1985', required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.nationalite', label: 'Nationalité', type: 'text', placeholder: 'Guinéenne', required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.situation_matrimoniale', label: 'Situation matrimoniale', type: 'select', options: SITUATIONS_MATRIMONIALES, required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.demeurant_ville', label: 'Ville (résidence)', type: 'text', placeholder: 'Conakry', required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.commune', label: 'Commune (résidence)', type: 'text', placeholder: 'Kaloum', required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.quartier', label: 'Quartier (résidence)', type: 'text', placeholder: 'Almamya', required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.pays', label: 'Pays de résidence', type: 'text', placeholder: 'Guinée', required: false, readonly: true, showIf: { field: 'ger.est_different' } },
        { id: 'ger.piece_type', label: "Type de pièce d'identité", type: 'text', placeholder: 'CNI CEDEAO / Passeport', required: false, showIf: { field: 'ger.est_different' }, datalist: PIECES_TYPES },
        { id: 'ger.piece_numero', label: 'Numéro de pièce', type: 'text', placeholder: 'GN00123456', required: false, mono: true, showIf: { field: 'ger.est_different' } },
        { id: 'ger.piece_delivree_le', label: 'Pièce délivrée le', type: 'date', placeholder: '01/01/2020', required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.piece_delivree_a', label: 'Délivrée à', type: 'text', placeholder: 'Conakry', required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.piece_expire_le', label: 'Expire le', type: 'date', placeholder: '01/01/2030', required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.telephone', label: 'Téléphone', type: 'tel', placeholder: '622 XX XX XX', required: false, showIf: { field: 'ger.est_different' } },
        { id: 'ger.email', label: 'Email', type: 'email', placeholder: 'email@exemple.com', required: false, showIf: { field: 'ger.est_different' } },
        ...SOC_COMMISSAIRES,
    ],

    // ── SARL — Multi-associés ───────────────────────────────────────────────
    creation_sarl: [
        ...SOC_BASE,
        {
            id: 'associes', type: 'repeatable', label: 'Associés', section: 'Associés', clientRole: 'associe',
            min: 2, max: 10,
            fields: ASSOCIE_SCHEMA,
        },
        {
            id: 'gerants', type: 'repeatable', label: 'Gérant(s)', section: 'Gérant(s)', clientRole: 'gerant',
            min: 1, max: 5,
            fields: GERANT_SCHEMA,
        },
        ...SOC_COMMISSAIRES,
    ],

    // ── Succursale — établissement d'une société étrangère ────────────────────
    //
    // Pas de `SOC_BASE` : il porte le capital, le nombre de parts et la valeur nominale, qu'une
    // succursale n'a pas — elle n'émet rien et ne libère rien. Les champs communs réellement
    // partagés (siège, objet, email, régime fiscal) sont redéclarés ici, aux libellés de
    // l'étude. Pas de `SOC_COMMISSAIRES` non plus : le commissaire aux comptes est une
    // obligation de la société, pas de son établissement.
    creation_succursale: [
        { id: 'soc.denomination', label: 'Dénomination de la succursale', type: 'text', placeholder: 'Ex : KOUMI INVESTMENTS LTD — Succursale de Guinée', required: true, section: 'Succursale', publicIntake: true },
        { id: 'soc.siege_ville', label: 'Ville du siège', type: 'text', placeholder: 'Conakry', required: true, publicIntake: true },
        { id: 'soc.siege_commune', label: 'Commune du siège', type: 'text', placeholder: 'Ratoma', required: true, publicIntake: true },
        { id: 'soc.siege_quartier', label: 'Quartier du siège', type: 'text', placeholder: 'Nongo', required: true, publicIntake: true },
        { id: 'soc.siege_bp', label: 'Boîte postale', type: 'text', placeholder: '1234', required: false, publicIntake: true },
        { id: 'soc.siege_chez_office', label: "Siège fixé provisoirement à l'office notarial", type: 'checkbox', required: false, publicIntake: true,
          note: "Renseignez alors l'adresse de l'office : Nongo, Ratoma, Conakry." },
        { id: 'soc.email_societe', label: 'Email de la succursale', type: 'email', placeholder: 'contact@succursale.com', required: false, publicIntake: true },
        { id: 'soc.telephone_societe', label: 'Téléphone de la succursale', type: 'tel', placeholder: '622 XX XX XX', required: false, publicIntake: true },
        // « en accord avec les activités de la société mère » : la mention est de l'étude, elle
        // est reprise telle quelle plutôt que transformée en contrôle — rien ne permet de
        // vérifier automatiquement cet accord, et un blocage inventé coûterait plus qu'il ne
        // vaut. L'objet alimente `soc.activites` (une puce par ligne), comme pour une société.
        champObjetSocial({ label: 'Objet social (en accord avec les activités de la société mère)' }),
        // Réclamée par le formulaire RCCM (« Date de début »), facultative comme pour les
        // sociétés — retour R17.
        { id: 'soc.date_debut_activite', label: "Date de début d'activité", type: 'date', placeholder: '01/01/2027', required: false, publicIntake: true },
        // « INFORMATIONS COMPLEMENTAIRES ET DIVERS » du questionnaire de l'étude : « Si vous
        // bénéficiez d'un régime fiscal de faveur, veuillez produire le décret ou l'arrêté
        // d'agrément. »
        { id: 'soc.regime_fiscal_faveur', label: "Bénéficie d'un régime fiscal de faveur", type: 'checkbox', required: false, publicIntake: true },
        { id: 'soc.regime_fiscal_reference', label: "Référence du décret/arrêté d'agrément", type: 'text', placeholder: 'Décret n° … du …', required: false, showIf: { field: 'soc.regime_fiscal_faveur' }, publicIntake: true },

        ...SOCIETE_MERE_FIELDS,
        ...PV_SUCCURSALE_FIELDS,
        ...SUCCURSALE_REPRESENTANT,
    ],

    // ── SA — Société Anonyme ────────────────────────────────────────────────
    creation_sa: [
        { id: 'soc.denomination', label: 'Dénomination sociale', type: 'text', placeholder: 'Ex : Faya Holdings SA', required: true, section: 'Société', publicIntake: true },
        { id: 'soc.sigle', label: 'Sigle (facultatif)', type: 'text', placeholder: 'Ex : FH', required: false, publicIntake: true },
        { id: 'soc.capital_chiffres', label: 'Capital social (GNF — min. 140 000 000)', type: 'number', placeholder: '140000000', required: true, mono: true, publicIntake: true },
        { id: 'soc.capital_libere_chiffres', label: 'Capital libéré à la constitution (au moins le quart)', type: 'number', placeholder: '35000000', required: true, mono: true, publicIntake: true },
        { id: 'soc.nombre_actions', label: "Nombre d'actions", type: 'number', placeholder: '14000', required: true, mono: true, publicIntake: true },
        { id: 'soc.valeur_nominale_chiffres', label: "Valeur nominale d'une action (GNF)", type: 'number', placeholder: '10000', required: true, mono: true, readonly: true, publicIntake: true },
        { id: 'soc.siege_ville', label: 'Ville du siège social', type: 'text', placeholder: 'Conakry', required: true, publicIntake: true },
        { id: 'soc.siege_commune', label: 'Commune du siège social', type: 'text', placeholder: 'Kaloum', required: true, publicIntake: true },
        { id: 'soc.siege_quartier', label: 'Quartier du siège social', type: 'text', placeholder: 'Almamya', required: true, publicIntake: true },
        // « Le siège social est fixé PROVISOIREMENT A L'ETUDE NOTARIALE MAITRE AYELAMA BAH… »
        // (statuts, DNS, liste des souscripteurs, insertion et RCCM PETROSIM). La case ne change
        // que la **rédaction** (`${soc.siege_texte}`, VariantesRedaction) : le quartier, la commune
        // et la ville restent saisis, parce que ce sont l'adresse réelle de la société en formation,
        // que la fiche du registre et le formulaire RCCM reprennent case par case. Les masquer les
        // aurait laissés vides au registre.
        { id: 'soc.siege_chez_office', label: "Siège fixé provisoirement à l'office notarial", type: 'checkbox', required: false, publicIntake: true,
          note: "Renseignez alors l'adresse de l'office : Nongo, Ratoma, Conakry." },
        champObjetSocial(),
        { id: 'soc.duree', label: 'Durée (années)', type: 'number', placeholder: '99', required: false, publicIntake: true },
        { id: 'soc.premier_exercice_annee', label: '1er exercice — année', type: 'year', placeholder: String(anneePremierExercice()), required: false, publicIntake: true },
        // Retour R17 — voir SOC_BASE.
        { id: 'soc.date_debut_activite', label: "Date de début d'activité", type: 'date', placeholder: '01/01/2027', required: false, publicIntake: true },
        { id: 'soc.email_societe', label: 'Email de la société', type: 'text', placeholder: 'contact@societe.com', required: false, publicIntake: true },
        { id: 'soc.telephone_societe', label: 'Téléphone de la société', type: 'tel', placeholder: '622 XX XX XX', required: false, publicIntake: true },
        // La DNS, les bulletins et le PV d'AG nomment la banque où les fonds sont déposés — sous
        // quatre orthographes chez PETROSIM (« CORIS INTERNATIONAL BANK », « CORIS BANK
        // INTERNATIONALE »…) : un champ, une orthographe. Facultatif : le questionnaire de l'étude
        // admet le dépôt « à la Comptabilité du Notaire », sans banque.
        { id: 'soc.banque_depot', label: 'Banque dépositaire des fonds', type: 'text', placeholder: 'Ecobank Guinée SA', required: false, datalist: BANQUES,
          note: 'Vide si le capital est déposé à la comptabilité du notaire.' },
        // « en vertu des pouvoirs qui lui ont été conférés par l'Assemblée Générale constitutive des
        // Actionnaires en date du 02 Mars 2026 » (DNS PETROSIM). ⚠️ **a_verifier** — question 1 du
        // plan 10 : chez PETROSIM la DNS (10 mars) vise l'AG du 2 mars, et le PV de cette AG se dit
        // tenu « après l'établissement de la DNS ». Facultative : sans elle, la DNS sort avec la date
        // en blanc, consignée au journal.
        { id: 'soc.date_ag_constitutive', label: "Date de l'Assemblée Générale constitutive", type: 'date', placeholder: '02/03/2026', required: false,
          note: "Celle que la DNS cite pour les pouvoirs du requérant. L'ordre DNS / AG est à confirmer par l'étude." },
        {
            id: 'actionnaires', type: 'repeatable', label: 'Actionnaires', section: 'Actionnaires', clientRole: 'actionnaire',
            min: 2, max: 20,
            fields: ACTIONNAIRE_SCHEMA,
        },
        {
            // Rôle `dirigeant`, et non `administrateur` : le questionnaire SA de l'étude range les
            // administrateurs parmi les « Dirigeants sociaux », dont il exige pièce d'identité,
            // certificat de résidence et deux photos — le jeu du gérant, celui du rôle `dirigeant`.
            // `administrateur` reste au GIE, sans pièce : son questionnaire n'a pas été fourni, et
            // lui donner ce jeu serait inventer une exigence.
            id: 'administrateurs', type: 'repeatable', label: "Membres du Conseil d'Administration", section: "Conseil d'Administration", clientRole: 'dirigeant',
            min: 3, max: 12,
            fields: ADMINISTRATEUR_SCHEMA,
            // « Administrateurs : Minimum (3), Maximum (12) » (questionnaire de l'étude). Un PCA et un
            // seul : le premier se vérifie ici, le second aussi au serveur (`EFFECTIFS`).
            exige: [{ champ: 'fonction', valeur: "Président du Conseil d'Administration", message: "Désignez le Président du Conseil d'Administration parmi les administrateurs." }],
        },
        {
            // Rôle propre, `directeur_general`, et non `dirigeant` : un rôle désigne **une** carte. La
            // demande de pièces au client (`Demandes/Index`) et le formulaire public
            // (`getPublicIntakeFields`) retrouvent la carte par son rôle — deux cartes `dirigeant`
            // auraient envoyé un Directeur Général remplir une ligne d'administrateur.
            // `node tools/verifier-sections-questionnaire.mjs`, contrôle P.
            id: 'dirigeants', type: 'repeatable', label: 'Direction générale', section: 'Direction générale', clientRole: 'directeur_general',
            min: 1, max: 6,
            fields: DIRIGEANT_SA_SCHEMA,
            exige: [{ champ: 'fonction', valeur: 'Directeur Général', message: 'Désignez le Directeur Général.' }],
        },
        ...REQUERANT_SA_FIELDS,
        ...SOC_COMMISSAIRES_REQUIS,
        ...SEANCES_SA_FIELDS,
    ],

    // ── SAU — actionnaire unique, avec Conseil ou Administrateur Général ────
    creation_sau: [
        { id: 'soc.denomination', label: 'Dénomination sociale', type: 'text', placeholder: 'Ex : Faya Holdings', required: true, section: 'Société', publicIntake: true,
          note: 'Sans la forme : les actes ajoutent « SAU ».' },
        { id: 'soc.sigle', label: 'Sigle (facultatif)', type: 'text', placeholder: 'Ex : FH', required: false, publicIntake: true },
        // Jamais `publicIntake` : ce choix décide des actes produits, c'est à l'étude de le poser.
        { id: 'soc.mode_administration', label: "Mode d'administration", type: 'select', options: MODES_ADMINISTRATION_SAU, required: true,
          note: 'Décide des dirigeants à saisir et des actes produits.' },
        { id: 'soc.capital_chiffres', label: 'Capital social (GNF — min. 140 000 000)', type: 'number', placeholder: '140000000', required: true, mono: true, publicIntake: true },
        { id: 'soc.capital_libere_chiffres', label: 'Capital libéré à la constitution (au moins le quart)', type: 'number', placeholder: '140000000', required: true, mono: true, publicIntake: true },
        { id: 'soc.nombre_actions', label: "Nombre d'actions", type: 'number', placeholder: '1400', required: true, mono: true, publicIntake: true },
        { id: 'soc.valeur_nominale_chiffres', label: "Valeur nominale d'une action (GNF)", type: 'number', placeholder: '100000', required: true, mono: true, readonly: true, publicIntake: true },
        { id: 'soc.siege_ville', label: 'Ville du siège social', type: 'text', placeholder: 'Conakry', required: true, publicIntake: true },
        { id: 'soc.siege_commune', label: 'Commune du siège social', type: 'text', placeholder: 'Kaloum', required: true, publicIntake: true },
        { id: 'soc.siege_quartier', label: 'Quartier du siège social', type: 'text', placeholder: 'Almamya', required: true, publicIntake: true },
        { id: 'soc.siege_complement', label: "Complément d'adresse du siège", type: 'text', placeholder: 'Résidence Wassou, 4ème étage', required: false, publicIntake: true },
        { id: 'soc.siege_chez_office', label: "Siège fixé provisoirement à l'office notarial", type: 'checkbox', required: false, publicIntake: true,
          note: "Renseignez alors l'adresse de l'office : Nongo, Ratoma, Conakry." },
        champObjetSocial(),
        { id: 'soc.duree', label: 'Durée (années)', type: 'number', placeholder: '99', required: false, publicIntake: true },
        { id: 'soc.premier_exercice_annee', label: '1er exercice — année', type: 'year', placeholder: String(anneePremierExercice()), required: false, publicIntake: true },
        { id: 'soc.date_debut_activite', label: "Date de début d'activité", type: 'date', placeholder: '01/01/2027', required: false, publicIntake: true },
        { id: 'soc.email_societe', label: 'Email de la société', type: 'text', placeholder: 'contact@societe.com', required: false, publicIntake: true },
        { id: 'soc.telephone_societe', label: 'Téléphone de la société', type: 'tel', placeholder: '622 XX XX XX', required: false, publicIntake: true },
        { id: 'soc.banque_depot', label: 'Banque dépositaire des fonds', type: 'text', placeholder: 'Ecobank Guinée SA', required: false, datalist: BANQUES,
          note: 'Vide si le capital est déposé à la comptabilité du notaire.' },
        { id: 'soc.compte_depot', label: 'Numéro du compte de dépôt', type: 'text', placeholder: '4002132047 GNF', required: false, mono: true },
        {
            id: 'actionnaires', type: 'repeatable', label: 'Actionnaire unique', section: 'Actionnaire unique', clientRole: 'actionnaire',
            min: 1, max: 1,
            fields: ACTIONNAIRE_SAU_SCHEMA,
        },
        {
            id: 'administrateurs', type: 'repeatable', label: "Membres du Conseil d'Administration", section: "Conseil d'Administration", clientRole: 'dirigeant',
            min: 3, max: 12, showIf: SI_CONSEIL_SAU,
            fields: ADMINISTRATEUR_SAU_SCHEMA,
            exige: [{ champ: 'fonction', valeur: "Président du Conseil d'Administration", message: "Désignez le Président du Conseil d'Administration parmi les administrateurs." }],
        },
        {
            id: 'dirigeants', type: 'repeatable', label: 'Direction générale', section: 'Direction générale', clientRole: 'directeur_general',
            min: 1, max: 6, showIf: SI_CONSEIL_SAU,
            fields: DIRIGEANT_SAU_SCHEMA,
            exige: [{ champ: 'fonction', valeur: 'Directeur Général', message: 'Désignez le Directeur Général.' }],
        },
        {
            // Rôle propre : une carte par rôle (contrôle P), et le bloc `dirigeants` est déjà
            // celui de la direction générale d'une SA.
            id: 'administrateurs_generaux', type: 'repeatable', label: 'Administrateur Général', section: 'Administrateur Général', clientRole: 'administrateur_general',
            min: 1, max: 3, showIf: SI_ADMINISTRATEUR_GENERAL,
            fields: ADMINISTRATEUR_GENERAL_SCHEMA,
            exige: [{ champ: 'fonction', valeur: 'Administrateur Général', message: "Désignez l'Administrateur Général." }],
        },
        ...REQUERANT_SAU_FIELDS,
        ...SOC_COMMISSAIRES_REQUIS,
        ...DEPOT_SAU_FIELDS,
    ],

    // ── SAS — Multi-associés ────────────────────────────────────────────────
    creation_sas: [
        ...enActions(SOC_BASE),
        {
            id: 'associes', type: 'repeatable', label: 'Associés', section: 'Associés', clientRole: 'associe',
            min: 2, max: 20,
            fields: enActions(ASSOCIE_SCHEMA),
        },
        {
            id: 'dirigeants', type: 'repeatable', label: 'Dirigeants', section: 'Dirigeants', clientRole: 'dirigeant',
            min: 1, max: 6,
            fields: DIRIGEANT_SCHEMA,
            // Un Président et un seul : le premier se vérifie ici (une obligation de saisie vit dans
            // le schéma, décision #33), le second aussi côté serveur (`EFFECTIFS`).
            exige: [{ champ: 'fonction', valeur: 'Président', message: 'Désignez le Président : il est obligatoire dans une SAS.' }],
        },
        ...SOC_COMMISSAIRES,
    ],

    // ── SASU — Associé unique ───────────────────────────────────────────────
    creation_sasu: [
        ...enActions(SOC_BASE),
        ...PP_ASSOCIE_UNIQUE,
        // Le président est le plus souvent l'associé unique : sans ligne « Président », c'est lui
        // qui préside (`ActesGeneratorService::deriverPersonnesParDefaut()`). La case « le
        // président est une personne différente » disparaît avec les champs plats qu'elle
        // dévoilait — la ligne Président dit la même chose, en nommant la personne.
        {
            id: 'dirigeants', type: 'repeatable', label: "Dirigeants — sans ligne « Président », l'associé unique préside", section: 'Dirigeants', clientRole: 'dirigeant',
            min: 0, max: 6,
            fields: DIRIGEANT_SCHEMA,
        },
        ...SOC_COMMISSAIRES,
    ],

    // ── SNC — Société en Nom Collectif ──────────────────────────────────────
    creation_snc: [
        ...SOC_BASE,
        {
            id: 'associes', type: 'repeatable', label: 'Associés (responsabilité illimitée)', section: 'Associés', clientRole: 'associe',
            min: 2, max: 10,
            // `schemaPersonne()` plutôt qu'un schéma de cinq champs écrit à la main : le bloc
            // était le seul des quatre formes à associés qui ne savait pas décrire une personne
            // morale, alors que `Partie::ROLES_ADMETTANT_PERSONNE_MORALE` admet bien `associe`
            // — un associé de SNC peut être une société. L'utilitaire apporte « Nature », la
            // forme, le RCCM et le représentant légal, et aligne le bloc sur SARL, SAS et les
            // trois schémas de cession. Mesuré avant de le faire : **aucun dossier SNC en
            // base**, donc pas de migration de données à prévoir.
            fields: schemaPersonne([
                { id: 'apport_chiffres', label: 'Apport (GNF)', type: 'number', placeholder: '25000000', required: true, mono: true },
            ]),
        },
        {
            id: 'gerants', type: 'repeatable', label: 'Gérant(s)', section: 'Gérant(s)', clientRole: 'gerant',
            min: 1, max: 5,
            fields: GERANT_SCHEMA,
        },
    ],

    // ── GIE — Groupement d'Intérêt Économique ──────────────────────────────
    creation_gie: [
        { id: 'soc.denomination', label: 'Dénomination du groupement', type: 'text', placeholder: 'Ex : GIE Agricole de Guinée', required: true, section: 'Groupement', publicIntake: true },
        { id: 'soc.capital_chiffres', label: 'Capital (GNF — facultatif)', type: 'number', placeholder: '0 si pas de capital', required: false, mono: true, publicIntake: true },
        { id: 'soc.siege_ville', label: 'Ville du siège', type: 'text', placeholder: 'Conakry', required: true, publicIntake: true },
        { id: 'soc.siege_commune', label: 'Commune du siège', type: 'text', placeholder: 'Kaloum', required: true, publicIntake: true },
        { id: 'soc.siege_quartier', label: 'Quartier du siège', type: 'text', placeholder: 'Almamya', required: true, publicIntake: true },
        champObjetSocial({ label: 'Objet du groupement' }),
        { id: 'soc.duree', label: 'Durée (années)', type: 'number', placeholder: '10', required: false, publicIntake: true },
        {
            id: 'membres', type: 'repeatable', label: 'Membres', section: 'Membres', clientRole: 'membre',
            min: 2, max: 20,
            fields: [
                { id: 'nom', label: 'Nom / Dénomination', type: 'text', placeholder: 'Ibrahima DIALLO', required: true },
                // `required: false` depuis le 2026-09-30, et c'est une décision mesurée : ici le
                // type de personne **ne commande rien**. Aucun `showIf` du bloc ne le consulte,
                // le rôle n'est pas dans `Partie::ROLES_ADMETTANT_PERSONNE_MORALE` (donc aucun
                // jeu de pièces n'en dépend) et **aucun des 37 gabarits .docx ne cite la
                // balise**. Un champ obligatoire sans conséquence est de la friction pure.
                //
                // Il n'est pas supprimé pour autant : l'information est réelle — un membre de GIE est souvent une entreprise — et sa
                // balise est documentée. Le jour où un gabarit ou un jeu de pièces l'emploie,
                // il redeviendra exigible. C'est l'inverse des blocs d'associés, où il pilote
                // neuf champs conditionnels.
                { id: 'type_personne', label: 'Type', type: 'select', options: ['Personne physique', 'Personne morale'], required: false },
                { id: 'apport_chiffres', label: 'Apport (GNF)', type: 'number', placeholder: '5000000', required: false, mono: true },
                { id: 'adresse', label: 'Adresse', type: 'text', placeholder: 'Quartier, Commune, Ville', required: false },
            ],
        },
        {
            id: 'administrateurs', type: 'repeatable', label: 'Administrateur(s)', section: 'Administration', clientRole: 'administrateur',
            min: 1, max: 5,
            fields: [
                { id: 'prenom_nom', label: 'Nom et prénoms', type: 'text', placeholder: 'Ibrahima DIALLO', required: true },
                { id: 'fonction', label: 'Fonction', type: 'text', placeholder: 'Président / Administrateur', required: false },
                { id: 'adresse', label: 'Adresse', type: 'text', placeholder: 'Quartier, Commune, Ville', required: false },
            ],
        },
        ...SOC_COMMISSAIRES,
    ],

    // ── Dissolution ─────────────────────────────────────────────────────────
    dissolution: [

        // ── 1. Société dissoute — rattachée au registre ──────────────────────
        // `societePicker` ajouté le 2026-09-28. Son absence était la **cause directe** des
        // incohérences constatées sur L'OR D'AFRIQUE : les sept champs `soc.*` étaient
        // ressaisis à la main d'un dossier à l'autre, d'où un capital à 23,9 millions sur une
        // pièce et 23,9 milliards sur la suivante. La fiche est la source de vérité
        // (décision #33) ; le questionnaire n'en est qu'une projection.
        // ── 0. Mode de traitement ────────────────────────────────────────────
        // Première question de la carte, parce qu'elle commande tout le reste : deux dossiers
        // portant la même opération ne produisent pas les mêmes actes selon que l'étude rédige
        // ou se borne à déposer le procès-verbal du client (addendum v1.2 § 5.2).
        //
        // Miroir de App\Enums\ModeTraitement — libellés identiques, verrouillés par
        // ParitesVariantesSocieteTest. Jamais `publicIntake` : le client ne qualifie pas la
        // prestation de l'étude.
        //
        // ⚠️ Porte `section` et `societePicker` : groupFieldsBySection ouvre la carte au
        // **premier** champ qui déclare une section, et remonte le drapeau du picker depuis ce
        // même champ. Les deux marqueurs suivent donc le champ de tête — les laisser sur
        // `soc.denomination` aurait relégué ce select dans la carte précédente.
        { id: 'mode_traitement', label: "Qui rédige l'acte ?", type: 'select', required: true,
          section: 'Société dissoute', societePicker: true,
          options: ["Rédaction par l'étude", 'Dépôt au rang des minutes'],
          // ⚠️ Note volontairement **courte** : la première tenait trois lignes et occupait
          // plus de place que le champ lui-même, au point de repousser « Gérant actuel » en
          // bas de carte. Le détail — gabarits du dépôt au rang des minutes en cours de
          // numérisation — vit dans `App\Enums\ModeTraitement`, pas sous un select.
          note: 'Les actes propres au dépôt au rang des minutes restent à câbler.' },

        { id: 'soc.denomination', label: 'Dénomination de la société dissoute', type: 'text', placeholder: 'Faya Distribution SARLU', required: true, publicIntake: true },
        { id: 'soc.forme', label: 'Forme juridique', type: 'select', options: FORMES_SOCIETE, required: true, publicIntake: true },
        { id: 'soc.rccm', label: 'Numéro RCCM', type: 'text', placeholder: 'GN-CON-2020-B-XXXX', required: true, mono: true, publicIntake: true },
        // Ces deux champs ne sont pas décoratifs : `dissolution.docx` les consomme dans la phrase
        // qui **porte la décision** — « la durée de la société qui était initialement fixée à
        // ${soc.duree_lettres} (${soc.duree}) années, à dater du ${soc.date_constitution}, est
        // réduite à ${dissolution.duree_reduite} » — et `${soc.date_constitution}` sert aussi à
        // « immatriculée au RCCM sous le numéro … en date du … ». Non déclarés, les trois
        // emplacements sortaient **vides** du PV : mesuré sur le gabarit réel le 2026-09-30.
        //
        // Aucune table de correspondance à toucher : les deux clés sont déjà dans `CHAMPS`
        // (societeFields.js) et `Societe::CHAMPS_QUESTIONNAIRE`, donc préremplies et masquées
        // dès que la fiche les porte. `societes.duree` étant non nulle (défaut 99), le premier
        // est **toujours** masqué sur une société du registre — c'est l'effet voulu.
        { id: 'soc.duree', label: 'Durée initiale de la société (années)', type: 'number', placeholder: '99', required: false, mono: true, publicIntake: true },
        { id: 'soc.date_constitution', label: "Date d'immatriculation au RCCM", type: 'date', required: false, publicIntake: true },
        { id: 'soc.capital_chiffres', label: 'Capital social (GNF)', type: 'number', placeholder: '50 000 000', required: true, mono: true, publicIntake: true },
        { id: 'soc.siege_ville', label: 'Ville du siège', type: 'text', placeholder: 'Conakry', required: true, publicIntake: true },
        { id: 'soc.siege_commune', label: 'Commune du siège', type: 'text', placeholder: 'Kaloum', required: true, publicIntake: true },
        { id: 'soc.siege_quartier', label: 'Quartier du siège', type: 'text', placeholder: 'Almamya', required: true, publicIntake: true },

        // ── 2. Phase — la variante du type d'acte ────────────────────────────
        // Une dissolution-liquidation se traite en **deux dossiers** : l'assemblée qui dissout
        // et nomme le liquidateur, puis, des mois ou des années plus tard, celle qui approuve
        // les comptes et donne quitus. Ce champ dit lequel des deux on ouvre — donc quels actes
        // produire et quel statut poser sur la fiche société.
        //
        // ⚠️ Pas de `publicIntake`, comme `modif.types` : qualifier juridiquement une opération
        // n'appartient pas au client. Le miroir PHP est `VarianteDissolution`, et
        // `ParitesVariantesSocieteTest` vérifie que les deux libellés coïncident — sans quoi la
        // phase choisie ne déclencherait strictement rien, en silence.
        { id: 'dissolution.phase', label: 'Phase de la procédure', type: 'select', required: true, section: 'Phase de la procédure',
          options: ['Dissolution anticipée', 'Clôture de la liquidation'],
          note: "Deux assemblées, deux dossiers : la dissolution nomme le liquidateur, la clôture approuve ses comptes." },

        // ── 3. Décision de dissolution (phase 1) ─────────────────────────────
        { id: 'dissolution.date_assemblee', label: "Date de l'assemblée de dissolution", type: 'date', placeholder: '01/07/2026', required: true, section: 'Décision de dissolution', showIf: SHOW_IF_DISSOLUTION, publicIntake: true },
        // « prononce, par anticipation, la dissolution […] **à compter de ce jour** » : l'effet
        // peut être différé de la date d'assemblée, et c'est lui qui fait courir la liquidation
        // et le mandat du liquidateur. Laissé facultatif — vide, l'effet est celui du jour de
        // l'assemblée, ce que l'acte réel écrit.
        { id: 'dissolution.date_effet', label: "Date d'effet de la dissolution", type: 'date', placeholder: '01/07/2026', required: false, showIf: SHOW_IF_DISSOLUTION,
          note: "Vide : la dissolution prend effet le jour de l'assemblée." },
        { id: 'dissolution.raison', label: 'Raison de dissolution', type: 'textarea', placeholder: 'Décision des associés / Objet réalisé / Autres…', required: true, showIf: SHOW_IF_DISSOLUTION, publicIntake: true },
        { id: 'dissolution.type', label: 'Type de dissolution', type: 'select', options: ['Amiable', 'Judiciaire'], required: true, showIf: SHOW_IF_DISSOLUTION, publicIntake: true },

        // « L'associé unique fixe le siège de la liquidation au siège social du Cabinet …,
        // situé au quartier Kipé Mosquée, Commune de Ratoma, Conakry » : une adresse **distincte
        // du siège social** de la société dissoute, celle où la liquidation se tient. Triplet
        // géo, donc inscrit en clair dans TRIPLETS_GEO pour bénéficier du référentiel de lieux.
        { id: 'dissolution.siege_ville', label: 'Ville du siège de liquidation', type: 'text', placeholder: 'Conakry', required: false, showIf: SHOW_IF_DISSOLUTION },
        { id: 'dissolution.siege_commune', label: 'Commune du siège de liquidation', type: 'text', placeholder: 'Ratoma', required: false, showIf: SHOW_IF_DISSOLUTION },
        { id: 'dissolution.siege_quartier', label: 'Quartier du siège de liquidation', type: 'text', placeholder: 'Kipé Mosquée', required: false, showIf: SHOW_IF_DISSOLUTION },

        // ── 4. Associé unique requérant (phase 1) ────────────────────────────
        ...REQUERANT_DISSOLUTION_FIELDS,

        // ── 5. Liquidateur (phase 1) ─────────────────────────────────────────
        ...LIQUIDATEUR_FIELDS,

        // ── 6. Formalités (renseigné au retour du greffe) ────────────────────
        // L'insertion attend « La déclaration modificative au Registre du Commerce et du Crédit
        // Mobilier a été faite sous le numéro RCCM-GN-TCC.2023……… ». Ce numéro n'existe qu'une
        // fois la formalité revenue : le champ reste donc vide à l'Édition, et se complète
        // ensuite. Facultatif par construction — l'exiger bloquerait avant même le dépôt.
        { id: 'dissolution.rccm_modificatif', label: 'N° de déclaration modificative RCCM', type: 'text', placeholder: 'RCCM-GN-TCC.2026-XXXX', required: false, mono: true, section: 'Formalités',
          note: 'Renseigné au retour du greffe. Repris dans l\'insertion au journal.' },

        // ── 7. Clôture de la liquidation (phase 2) ───────────────────────────
        // Contenu **délibérément minimal**. Rapport du liquidateur, comptes détaillés, mali de
        // liquidation : ces mentions viendront du gabarit `.docx` quand l'étude le fournira,
        // c'est lui qui dicte les balises. Déclarer ici des champs qu'aucun acte ne consomme
        // ferait saisir pour rien — et laisserait croire que la procédure est couverte.
        { id: 'cloture.date_assemblee', label: "Date de l'assemblée de clôture", type: 'date', placeholder: '01/07/2029', required: true, section: 'Clôture de la liquidation', showIf: SHOW_IF_CLOTURE },
        { id: 'cloture.quitus', label: 'Quitus donné au liquidateur', type: 'select', options: ['Oui', 'Non'], required: true, showIf: SHOW_IF_CLOTURE },
        { id: 'cloture.boni_chiffres', label: 'Boni de liquidation (GNF)', type: 'number', placeholder: '0', required: false, mono: true, showIf: SHOW_IF_CLOTURE,
          note: "Laisser vide ou à zéro s'il n'y a ni boni ni mali." },
        { id: 'cloture.observations', label: 'Observations', type: 'textarea', placeholder: "Opérations de liquidation, sort des archives sociales…", required: false, showIf: SHOW_IF_CLOTURE },
    ],

    // ── Vente immobilière avec titre foncier ────────────────────────────────
    vente_immeuble: [
        ...VENDEUR_IMMEUBLE,
        ...ACQUEREUR_VENTE,
        ...immeubleVente({ parcelleRequise: false,
            lieu: { id: 'bien.lieu_de', label: 'Situé à', type: 'text', placeholder: 'Quartier, Commune, Ville', required: true, publicIntake: true } }),
        { id: 'bien.pcp', label: 'PCP (Plan de Codification Parcellaire)', type: 'text', placeholder: 'PCP-XXX', required: false, mono: true },
        { id: 'bien.titre_foncier_numero', label: 'Numéro du titre foncier', type: 'text', placeholder: 'TF-2018-KAL-004521', required: true, mono: true, publicIntake: true },
        { id: 'bien.titre_foncier_date', label: 'Date du titre foncier', type: 'date', required: false },
        { id: 'bien.titre_foncier_volume', label: 'Volume', type: 'text', placeholder: '12', required: false, mono: true },
        { id: 'bien.titre_foncier_folio', label: 'Folio', type: 'text', placeholder: '45', required: false, mono: true },
        { id: 'bien.livre_foncier_ville', label: 'Ville du livre foncier', type: 'text', placeholder: 'Conakry', required: true },
        { id: 'bien.dernier_bordereau', label: 'Numéro du dernier bordereau', type: 'text', required: false, mono: true },
        { id: 'bien.limite_nord', label: 'Limite Nord', type: 'text', placeholder: 'Rue de la Paix', required: false },
        { id: 'bien.limite_sud', label: 'Limite Sud', type: 'text', placeholder: 'Parcelle voisine', required: false },
        { id: 'bien.limite_est', label: 'Limite Est', type: 'text', placeholder: 'Route Nationale', required: false },
        { id: 'bien.limite_ouest', label: 'Limite Ouest', type: 'text', placeholder: 'Cours d\'eau', required: false },
        ...ORIGINE_VENTE,
        ...OCCUPATION_VENTE,
        ...FISCALITE_VENTE,
        ...PROCURATION_VENTE,
        ...prixVente(),
        { id: 'transaction.taxe_plusvalue_chiffres', label: 'Taxe de plus-value (GNF)', type: 'number', placeholder: '0', required: false, mono: true },
        { id: 'transaction.provision_chiffres', label: 'Provision réclamée (GNF)', type: 'number', placeholder: '5000000', required: false, mono: true },
        ...PAIEMENT_SUCCESSION,
    ],

    // ── Vente immobilière sans titre foncier ────────────────────────────────
    vente_sans_titre: [
        ...VENDEUR_IMMEUBLE,
        ...ACQUEREUR_VENTE,
        ...immeubleVente({ parcelleRequise: true,
            lieu: { id: 'bien.lieu_de', label: 'Lotissement', type: 'text', placeholder: 'Kaporo Rails', required: true, publicIntake: true } }),
        { id: 'bien.autorisation_occuper', label: "Acte d'acquisition du vendeur", type: 'text',
          placeholder: 'attestation de vente sous seing-privé établi et visé par le Chef de quartier', required: false, publicIntake: true,
          note: "Repris tel quel dans l'acte, après « suivant »." },
        { id: 'bien.autorisation_date', label: 'Date de cet acte', type: 'date', required: false },
        { id: 'bien.plan_auteur', label: 'Plan de masse dressé par', type: 'text', placeholder: 'chargé du cadastre', required: false, defaut: 'chargé du cadastre' },
        { id: 'bien.plan_date', label: 'Date du plan de masse', type: 'date', required: false },
        ...ORIGINE_VENTE,
        ...OCCUPATION_VENTE,
        ...FISCALITE_VENTE,
        ...PROCURATION_VENTE,
        // Relevé dans le contrat de l'étude : « a payé au VENDEUR dès avant ce jour », prix entier.
        ...prixVente({ noteEcheancier: "Le contrat sans titre foncier dit que le prix entier est déjà payé : relisez-le si vous prévoyez un acompte." }),
        { id: 'transaction.taxe_plusvalue_chiffres', label: 'Taxe de plus-value (GNF)', type: 'number', placeholder: '0', required: false, mono: true },
        { id: 'transaction.provision_chiffres', label: 'Provision réclamée (GNF)', type: 'number', placeholder: '5000000', required: false, mono: true },
        ...PAIEMENT_SUCCESSION,
    ],

    // ── Vente de biens meubles ──────────────────────────────────────────────
    vente_meubles: [
        ...VENDEUR_VENTE,
        ...ACQUEREUR_VENTE,
        { id: 'articles', label: 'Article', type: 'repeatable', required: true, min: 1, max: 100, section: 'Biens vendus', completer: 'article', boutonAjout: 'Ajouter un article',
          fields: [
              { id: 'quantite', label: 'Quantité', type: 'text', placeholder: '01', required: true, mono: true },
              { id: 'quantite_lettres', label: 'Quantité en lettres', type: 'text', placeholder: 'UNE', required: true,
                note: 'Proposée : écrivez « UNE » si le bien est féminin.' },
              { id: 'designation', label: 'Désignation', type: 'text', placeholder: 'SCIE CIRCULAIRE', required: true },
          ] },
        { id: 'bien.accessoires', label: 'et leurs accessoires', type: 'checkbox', required: false, defaut: true },
        { id: 'bien.nature', label: 'Nature des biens', type: 'text', placeholder: 'outils de menuiserie', required: true, publicIntake: true,
          note: 'Au pluriel et sans article.' },
        { id: 'bien.nom_pluriel', label: 'Mot employé dans l\'acte', type: 'select', options: ['outils', 'matériels', 'meubles', 'équipements'], required: true },
        { id: 'bien.intitule', label: 'Titre de la page de garde, après « VENTE DE »', type: 'text', placeholder: 'matériel de menuiserie', required: false },
        { id: 'bien.origine_propriete', label: 'Origine de la propriété', type: 'textarea', placeholder: 'les avoir achetés lui-même', required: false,
          note: 'Suite de « appartiennent au vendeur pour ».' },
        ...PROCURATION_VENTE,
        ...prixVente(),
    ],

    // ── Bail d'habitation ───────────────────────────────────────────────────
    bail_habitation: [
        ...PP_BAILLEUR,
        ...LOC_PRENEUR,
        { id: 'bien.adresse', label: 'Adresse du bien loué', type: 'text', placeholder: 'Quartier, Commune, Ville', required: true, section: 'Bien immobilier', publicIntake: true },
        { id: 'bien.description', label: 'Description du bien', type: 'textarea', placeholder: 'Villa 4 pièces / Appartement F3…', required: false, publicIntake: true },
        { id: 'bien.superficie', label: 'Superficie (m²)', type: 'number', placeholder: '120', required: false, mono: true, publicIntake: true },
        { id: 'bien.usage', label: 'Usage', type: 'select', options: ['Résidentiel', 'Usage mixte'], required: true, publicIntake: true },
        { id: 'bien.origine_propriete', label: 'Origine de la propriété du bailleur', type: 'textarea', placeholder: 'Acquis par acte du…, titre foncier n°…', required: false, publicIntake: true },
        { id: 'bail.date_prise_effet', label: "Date de prise d'effet", type: 'date', placeholder: '01/08/2026', required: true, section: 'Conditions du bail', publicIntake: true },
        { id: 'bail.duree_chiffres', label: 'Durée du bail (années)', type: 'number', placeholder: '2', required: true, mono: true, publicIntake: true },
        { id: 'bail.loyer_chiffres', label: 'Loyer mensuel (GNF)', type: 'number', placeholder: '5000000', required: true, mono: true, publicIntake: true },
        { id: 'bail.periodicite', label: 'Périodicité du paiement', type: 'select', options: ['Mensuel', 'Trimestriel', 'Semestriel', 'Annuel'], required: true, publicIntake: true },
        { id: 'bail.caution_chiffres', label: 'Caution (GNF)', type: 'number', placeholder: '10000000', required: false, mono: true, publicIntake: true },
        { id: 'bail.avance_loyer', label: "Avance sur loyer (mois)", type: 'number', placeholder: '3', required: false, mono: true, publicIntake: true },
        { id: 'bail.destination', label: 'Destination des lieux', type: 'text', placeholder: 'Habitation principale', required: false, publicIntake: true },
    ],

    // ── Bail commercial ─────────────────────────────────────────────────────
    bail_commercial: [
        ...PP_BAILLEUR,
        ...LOC_PRENEUR,
        { id: 'bien.adresse', label: 'Adresse du local commercial', type: 'text', placeholder: 'Quartier, Commune, Ville', required: true, section: 'Local commercial', publicIntake: true },
        { id: 'bien.description', label: 'Description du local', type: 'textarea', placeholder: 'Local rez-de-chaussée, 80 m²…', required: false, publicIntake: true },
        { id: 'bien.superficie', label: 'Superficie (m²)', type: 'number', placeholder: '80', required: false, mono: true, publicIntake: true },
        { id: 'bail.date_prise_effet', label: "Date de prise d'effet", type: 'date', placeholder: '01/08/2026', required: true, section: 'Conditions du bail', publicIntake: true },
        { id: 'bail.duree_chiffres', label: 'Durée du bail (années)', type: 'number', placeholder: '3', required: true, mono: true, publicIntake: true },
        { id: 'bail.loyer_chiffres', label: 'Loyer mensuel (GNF)', type: 'number', placeholder: '20000000', required: true, mono: true, publicIntake: true },
        { id: 'bail.periodicite', label: 'Périodicité du paiement', type: 'select', options: ['Mensuel', 'Trimestriel', 'Semestriel', 'Annuel'], required: true, publicIntake: true },
        { id: 'bail.caution_chiffres', label: 'Caution (GNF)', type: 'number', placeholder: '60000000', required: false, mono: true, publicIntake: true },
        { id: 'bail.droit_entree_chiffres', label: "Droit d'entrée / Pas-de-porte (GNF)", type: 'number', placeholder: '0', required: false, mono: true, publicIntake: true },
        { id: 'bail.destination', label: 'Activité commerciale autorisée', type: 'text', placeholder: 'Commerce général, import-export…', required: true, publicIntake: true },
        { id: 'bail.clause_renouvellement', label: 'Clause de renouvellement', type: 'text', placeholder: 'Tacite reconduction / Non renouvelable', required: false, publicIntake: true },
    ],

    // ── Bail à construction ─────────────────────────────────────────────────
    bail_construction: [
        ...PP_BAILLEUR,
        ...LOC_PRENEUR,
        { id: 'bien.superficie', label: 'Superficie du terrain (m²)', type: 'number', placeholder: '2000', required: true, mono: true, section: 'Terrain', publicIntake: true },
        { id: 'bien.lieu_de', label: 'Situé à', type: 'text', placeholder: 'Quartier, Commune, Ville', required: true, publicIntake: true },
        { id: 'bien.titre_foncier_numero', label: 'Numéro du titre foncier', type: 'text', placeholder: 'TF-2018-KAL-004521', required: false, mono: true, publicIntake: true },
        { id: 'bien.description', label: 'Description du terrain', type: 'textarea', placeholder: 'Terrain nu, non construit, clôturé…', required: false, publicIntake: true },
        { id: 'bail.date_prise_effet', label: "Date de prise d'effet", type: 'date', placeholder: '01/08/2026', required: true, section: 'Conditions du bail', publicIntake: true },
        { id: 'bail.duree_chiffres', label: 'Durée du bail à construction (années)', type: 'number', placeholder: '30', required: true, mono: true, publicIntake: true },
        { id: 'bail.loyer_chiffres', label: 'Redevance annuelle (GNF)', type: 'number', placeholder: '10000000', required: true, mono: true, publicIntake: true },
        { id: 'bail.engagement_construction', label: 'Engagement de construction', type: 'textarea', placeholder: 'Nature des constructions prévues, délai de réalisation…', required: true, publicIntake: true },
        { id: 'bail.valeur_constructions_chiffres', label: 'Valeur estimée des constructions (GNF)', type: 'number', placeholder: '500000000', required: false, mono: true, publicIntake: true },
        { id: 'bail.destination', label: 'Destination des constructions', type: 'text', placeholder: 'Résidentiel / Commercial / Industriel', required: false, publicIntake: true },
    ],

    // ── Hypothèque conventionnelle ──────────────────────────────────────────
    hypotheque_conv: [
        { id: 'pp.civilite', label: 'Civilité du débiteur', type: 'select', options: ['M.', 'Mme', 'Mlle'], required: true, section: 'Débiteur / Emprunteur', clientRole: 'debiteur' },
        { id: 'pp.prenom_nom', label: 'Nom et prénoms', type: 'text', placeholder: 'Ibrahima DIALLO', required: true },
        { id: 'pp.ne_a', label: 'Né(e) à', type: 'text', placeholder: 'Conakry', required: false },
        { id: 'pp.date_naissance', label: 'Date de naissance', type: 'date', placeholder: '15/03/1985', required: false },
        { id: 'pp.nationalite', label: 'Nationalité', type: 'text', placeholder: 'Guinéenne', required: false },
        { id: 'pp.situation_matrimoniale', label: 'Situation matrimoniale', type: 'select', options: SITUATIONS_MATRIMONIALES, required: false },
        { id: 'pp.regime_matrimonial', label: 'Régime matrimonial', type: 'select', options: REGIMES_MATRIMONIAUX, required: false },
        { id: 'pp.adresse', label: 'Adresse complète', type: 'text', placeholder: 'Quartier, Commune, Ville', required: true },
        { id: 'pp.piece_type', label: "Type de pièce d'identité", type: 'text', placeholder: 'CNI CEDEAO / Passeport', required: true, datalist: PIECES_TYPES },
        { id: 'pp.piece_numero', label: 'Numéro de pièce', type: 'text', placeholder: 'GN00123456', required: true, mono: true },
        { id: 'pp.piece_delivree_le', label: 'Pièce délivrée le', type: 'date', placeholder: '01/01/2020', required: false },
        { id: 'pp.piece_delivree_a', label: 'Délivrée à', type: 'text', placeholder: 'Conakry', required: false },
        { id: 'pp.telephone', label: 'Téléphone', type: 'tel', placeholder: '622 XX XX XX', required: false },
        { id: 'pp.email', label: 'Email', type: 'email', placeholder: 'email@exemple.com', required: false },
        { id: 'bq.denomination', label: 'Dénomination de la banque', type: 'text', placeholder: 'Ecobank Guinée SA', required: true, datalist: BANQUES, section: 'Banque / Créancier', clientRole: 'creancier' },
        { id: 'bq.forme', label: 'Forme juridique', type: 'text', placeholder: 'SA', required: false },
        { id: 'bq.siege_ville', label: 'Ville', type: 'text', placeholder: 'Conakry', required: false },
        { id: 'bq.siege_commune', label: 'Commune du siège', type: 'text', placeholder: 'Conakry', required: false },
        { id: 'bq.siege_quartier', label: 'Quartier du siège', type: 'text', placeholder: 'Kaloum', required: false },
        { id: 'bq.representant_nom', label: 'Représentant légal de la banque', type: 'text', placeholder: 'Nom du Directeur Général', required: true },
        { id: 'bq.representant_qualite', label: 'Qualité du représentant', type: 'text', placeholder: 'Directeur Général / Fondé de pouvoir', required: false },
        { id: 'bq.montant_credit_chiffres', label: 'Montant du crédit accordé (GNF)', type: 'number', placeholder: '500000000', required: true, mono: true },
        { id: 'bq.taux_interet', label: "Taux d'intérêt annuel (%)", type: 'number', placeholder: '18', required: false, mono: true, decimals: 2 },
        { id: 'bq.duree_credit_chiffres', label: 'Durée du crédit (mois)', type: 'number', placeholder: '60', required: false, mono: true },
        { id: 'bq.type_garantie', label: 'Type de garantie', type: 'text', placeholder: 'Affectation hypothécaire de 1er rang', required: false },
        { id: 'bq.rang_hypothecaire', label: "Rang de l'hypothèque", type: 'text', placeholder: '1er rang', required: false },
        { id: 'bien.titre_foncier_numero', label: 'Numéro du titre foncier hypothéqué', type: 'text', placeholder: 'TF-2018-KAL-004521', required: true, mono: true, section: 'Bien hypothéqué', publicIntake: true },
        { id: 'bien.superficie', label: 'Superficie (m²)', type: 'number', placeholder: '500', required: false, mono: true, publicIntake: true },
        { id: 'bien.lieu_de', label: 'Situé à', type: 'text', placeholder: 'Quartier, Commune, Ville', required: true, publicIntake: true },
        { id: 'bien.nature_terrain', label: 'Nature du terrain / bien', type: 'text', placeholder: 'Terrain bâti / Immeuble à usage résidentiel', required: false, publicIntake: true },
        { id: 'bien.limite_nord', label: 'Limite Nord', type: 'text', placeholder: 'Rue de la Paix', required: false },
        { id: 'bien.limite_sud', label: 'Limite Sud', type: 'text', placeholder: 'Parcelle de M. Camara', required: false },
        { id: 'bien.limite_est', label: 'Limite Est', type: 'text', placeholder: 'Route Nationale', required: false },
        { id: 'bien.limite_ouest', label: 'Limite Ouest', type: 'text', placeholder: "Cours d'eau", required: false },
    ],

    // ── Mainlevée d'hypothèque ──────────────────────────────────────────────
    mainlevee: [
        { id: 'pp.civilite', label: 'Civilité du débiteur', type: 'select', options: ['M.', 'Mme', 'Mlle'], required: true, section: 'Débiteur', clientRole: 'debiteur' },
        { id: 'pp.prenom_nom', label: 'Nom et prénoms', type: 'text', placeholder: 'Ibrahima DIALLO', required: true },
        { id: 'pp.adresse', label: 'Adresse', type: 'text', placeholder: 'Quartier, Commune, Ville', required: true },
        { id: 'pp.piece_type', label: "Type de pièce", type: 'text', placeholder: 'CNI CEDEAO / Passeport', required: false, datalist: PIECES_TYPES },
        { id: 'pp.piece_numero', label: 'Numéro de pièce', type: 'text', placeholder: 'GN00123456', required: false, mono: true },
        { id: 'pp.telephone', label: 'Téléphone', type: 'tel', placeholder: '622 XX XX XX', required: false },
        { id: 'bq.denomination', label: 'Dénomination de la banque créancière', type: 'text', placeholder: 'Ecobank Guinée SA', required: true, datalist: BANQUES, section: 'Banque créancière', clientRole: 'creancier' },
        { id: 'bq.representant_nom', label: 'Représentant légal', type: 'text', placeholder: 'Nom du Directeur Général', required: true },
        { id: 'bq.representant_qualite', label: 'Qualité du représentant', type: 'text', placeholder: 'Directeur Général / Fondé de pouvoir', required: false },
        { id: 'hypotheque.reference_acte', label: "Référence de l'acte d'hypothèque", type: 'text', placeholder: 'HYP-2023-0045', required: true, mono: true, section: 'Hypothèque à radier' },
        { id: 'hypotheque.date_acte', label: "Date de l'acte", type: 'date', placeholder: '15/03/2023', required: true },
        { id: 'hypotheque.notaire_acte', label: 'Notaire instrumentaire', type: 'text', placeholder: 'Maître Ayelama BAH', required: false },
        { id: 'hypotheque.montant_chiffres', label: 'Montant garanti à l\'origine (GNF)', type: 'number', placeholder: '500000000', required: false, mono: true },
        { id: 'bien.titre_foncier_numero', label: 'Numéro du titre foncier concerné', type: 'text', placeholder: 'TF-2018-KAL-004521', required: true, mono: true, publicIntake: true },
        { id: 'hypotheque.rang', label: "Rang de l'hypothèque", type: 'text', placeholder: '1er rang', required: false },
    ],

    // ── Modification de société ─────────────────────────────────────────────
    // Réécrit le 2026-08-11. La version précédente tenait en six champs, dont un
    // texte libre pour la dénomination et un choix unique pour le type de
    // modification : elle ne captait ni l'état de la société **avant** le
    // changement, ni l'assemblée qui le décide, ni les personnes qui y figurent —
    // or les statuts mis à jour et le procès-verbal exigent les trois.
    //
    // Trois principes :
    //   1. la société vient du **registre** (`societePicker`), pas d'une ressaisie ;
    //   2. l'assemblée décide **plusieurs** modifications (`modif.types`), constatées
    //      par un seul PV ;
    //   3. chaque type ouvre son bloc « avant → après », et rien d'autre.
    modification: [

        // ── 1. Société concernée — état AVANT modification ───────────────────
        // Rattachée à une fiche du registre : les champs sont alors masqués et
        // remplis par la fiche (même parti pris que pour les clients liés). Ils
        // restent déclarés parce qu'ils sont la projection ${soc.*} attendue par
        // les modèles Word.
        // ── 0. Mode de traitement ────────────────────────────────────────────
        // Première question de la carte, parce qu'elle commande tout le reste : deux dossiers
        // portant la même opération ne produisent pas les mêmes actes selon que l'étude rédige
        // ou se borne à déposer le procès-verbal du client (addendum v1.2 § 5.2).
        //
        // Miroir de App\Enums\ModeTraitement — libellés identiques, verrouillés par
        // ParitesVariantesSocieteTest. Jamais `publicIntake` : le client ne qualifie pas la
        // prestation de l'étude.
        //
        // ⚠️ Porte `section` et `societePicker` : groupFieldsBySection ouvre la carte au
        // **premier** champ qui déclare une section, et remonte le drapeau du picker depuis ce
        // même champ. Les deux marqueurs suivent donc le champ de tête — les laisser sur
        // `soc.denomination` aurait relégué ce select dans la carte précédente.
        { id: 'mode_traitement', label: "Qui rédige l'acte ?", type: 'select', required: true,
          section: 'Société concernée', societePicker: true,
          options: ["Rédaction par l'étude", 'Dépôt au rang des minutes'],
          // ⚠️ Note volontairement **courte** : la première tenait trois lignes et occupait
          // plus de place que le champ lui-même, au point de repousser « Gérant actuel » en
          // bas de carte. Le détail — gabarits du dépôt au rang des minutes en cours de
          // numérisation — vit dans `App\Enums\ModeTraitement`, pas sous un select.
          note: 'Les actes propres au dépôt au rang des minutes restent à câbler.' },

        { id: 'soc.denomination', label: 'Dénomination sociale', type: 'text', placeholder: 'Raison sociale exacte', required: true, publicIntake: true },
        { id: 'soc.sigle', label: 'Sigle', type: 'text', placeholder: 'Ex : FD', required: false, publicIntake: true },
        { id: 'soc.forme', label: 'Forme juridique', type: 'select', options: FORMES_REGISTRE, required: true, publicIntake: true },
        { id: 'soc.rccm', label: 'Numéro RCCM actuel', type: 'text', placeholder: 'GN-CON-2020-B-XXXX', required: true, mono: true, publicIntake: true },
        { id: 'soc.nif', label: 'NIF', type: 'text', placeholder: '000123456', required: false, mono: true, publicIntake: true },
        // Précisé le 2026-09-29 : c'est la date d'**immatriculation au RCCM**, celle que l'acte
        // cite (« immatriculée sous le numéro …, en date du … »), et celle depuis laquelle
        // court la durée statutaire. Elle se remplit désormais toute seule au retour de la
        // formalité APIP — voir App\Enums\DonneeAuRetour::RccmDate.
        { id: 'soc.date_constitution', label: "Date d'immatriculation au RCCM", type: 'date', placeholder: '15/03/2020', required: false, publicIntake: true },
        { id: 'soc.capital_chiffres', label: 'Capital social actuel (GNF)', type: 'number', placeholder: '50 000 000', required: true, mono: true, publicIntake: true, showIf: SI_SOCIETE },
        { id: 'soc.nombre_parts', label: 'Nombre de parts actuel', type: 'number', placeholder: '100', required: false, mono: true, publicIntake: true, showIf: SI_SOCIETE },
        // `readonly` comme dans les six questionnaires de création : c'est un quotient
        // (capital ÷ parts), pas une donnée. Il ne l'était pas ici, et le calcul n'existait
        // que dans l'assistant de création — une modification pouvait donc porter une valeur
        // nominale qui ne divisait pas son propre capital. Voir valeurNominaleCalculee().
        { id: 'soc.valeur_nominale_chiffres', label: "Valeur nominale d'une part (GNF)", type: 'number', placeholder: '500 000', required: false, mono: true, readonly: true, publicIntake: true, showIf: SI_SOCIETE },
        { id: 'mere.denomination', label: 'Société mère actuelle', type: 'text', placeholder: 'KOUMI INVESTMENTS LTD', required: true, publicIntake: true, showIf: SI_SUCCURSALE },
        { id: 'soc.siege_ville', label: 'Ville du siège actuel', type: 'text', placeholder: 'Conakry', required: true, publicIntake: true },
        { id: 'soc.siege_commune', label: 'Commune du siège actuel', type: 'text', placeholder: 'Kaloum', required: true, publicIntake: true },
        { id: 'soc.siege_quartier', label: 'Quartier du siège actuel', type: 'text', placeholder: 'Almamya', required: true, publicIntake: true },
        champObjetSocial({ label: 'Objet social actuel', required: false }),
        // ⚠️ **Prérempli depuis le registre mais resté modifiable, et c'était documenté** :
        // `estChampSociete()` l'exclut volontairement des champs masqués, parce que le
        // dirigeant était *calculé* (json `direction`, parties du dossier d'origine) et pouvait
        // être périmé ou inconnu.
        //
        // La première raison a vieilli : depuis le lot 1, `societe_gerants` tient les mandats
        // et `EtatSocieteService::courant()` rend les gérants en fonction. La seconde reste
        // vraie — d'où une **liste** plutôt qu'un verrou, avec l'échappement « Saisir un autre
        // nom » pour une société dont le registre ignore le dirigeant.
        { id: 'soc.gerant_actuel', label: 'Gérant / dirigeant actuel', type: 'select', optionsDe: 'gerantsEnFonction',
          placeholder: 'Ibrahima DIALLO', required: false, publicIntake: true, saisieLibreAutorisee: true },
        { id: 'soc.email_societe', label: 'Email de la société', type: 'text', placeholder: 'contact@societe.com', required: false, publicIntake: true },
        { id: 'soc.telephone_societe', label: 'Téléphone de la société', type: 'tel', placeholder: '622 XX XX XX', required: false, publicIntake: true },

        // ── 2. Modification(s) décidée(s) ────────────────────────────────────
        // Miroir de App\Enums\TypeModificationStatutaire — les libellés doivent
        // correspondre exactement (depuisLibelles() les reconnaît par label). Choix
        // multiple : une même assemblée décide couramment une cession de parts, un
        // nouveau gérant et un transfert de siège. Jamais `publicIntake` : la
        // qualification juridique du changement n'est pas au client de la faire.
        { id: 'modif.types', label: 'Modifications décidées', type: 'checkbox_group', required: true, section: 'Modification(s) décidée(s)',
          // Fait afficher sous les cases l'impact, les actes produits et les droits
          // d'enregistrement de la sélection courante (voir ConsequencesModification).
          //
          // ⚠️ Aucun commentaire à l'intérieur de `options` : le test de parité extrait
          // tout littéral entre guillemets du bloc, et une apostrophe de commentaire
          // y passe pour un libellé. « Décision de gestion » est la seule opération du
          // catalogue qui ne touche ni les statuts ni le RCCM — elle se prend en AGO et
          // ne produit qu'un procès-verbal.
          consequences: 'modification',
          options: [
            'Changement de gérant statutaire',
            'Changement de gérant non statutaire',
            'Transfert du siège social',
            'Augmentation de capital',
            'Diminution de capital',
            'Cession de parts sociales',
            "Modification de l'objet social",
            'Modification de dénomination',
            'Modification de forme juridique',
            'Décision de gestion',
            "Changement de président du conseil d'administration",
            "Changement d'administrateur",
            'Changement de directeur général',
            "Changement d'administrateur général",
            'Changement de commissaire aux comptes',
            'Succursale — changement de représentant légal',
            'Succursale — transfert du siège',
            'Succursale — changement de dénomination',
            'Succursale — modification des activités',
            'Succursale — changement de la société mère',
            'Succursale — fermeture',
          ],
          note: 'Détermine les actes à produire, les formalités à engager et les droits à percevoir.' },

        // ── 3. Assemblée générale (procès-verbal) ────────────────────────────
        // Produit dans TOUS les cas de modification. Le président et le secrétaire de
        // séance sont de simples mentions de l'acte : ils ne fournissent aucune pièce,
        // donc pas de `clientRole` ni de fiche client à rattacher.
        { id: 'ag.type', label: "Nature de la décision", type: 'select', required: true, section: 'Assemblée générale',
          options: ['Assemblée générale extraordinaire', 'Assemblée générale ordinaire', "Décision de l'associé unique",
            "Décision de l'actionnaire unique", "Décision du conseil d'administration", 'Décision de la société mère'] },
        { id: 'ag.date', label: "Date de l'assemblée", type: 'date', placeholder: '01/08/2026', required: true },
        // `time` et obligatoire depuis le 2026-11-16 (retour R02) : texte libre jusque-là, six PV en
        // portaient six graphies (« 10H », « 10h00 »…). Balises dérivées `ag.heure_lettres`
        // (« DIX HEURES TRENTE ») et `ag.heure_formate` (« 10 h 30 ») — App\Support\Heure.
        { id: 'ag.heure', label: 'Heure', type: 'time', required: true },
        { id: 'ag.lieu', label: "Lieu de l'assemblée", type: 'text', placeholder: 'Siège social, Conakry', required: false },
        { id: 'ag.president_seance', label: 'Président de séance', type: 'text', placeholder: 'Ibrahima DIALLO', required: false },
        { id: 'ag.secretaire_seance', label: 'Secrétaire de séance', type: 'text', placeholder: 'Mariama SOW', required: false },
        // Retour R03 (2026-11-16) : un nombre de **parts** (mesuré, jamais un pourcentage), affiché
        // « sur N parts (x %) » (`surTotal`), plafonné par PLAFONDS, et prérempli à la création
        // avec le total (`defautDepuis`) — l'assemblée d'une SARLU réunit toutes les parts.
        { id: 'ag.parts_representees', label: 'Parts présentes ou représentées', type: 'number', placeholder: '100', required: false, mono: true,
          surTotal: 'soc.nombre_parts', defautDepuis: 'soc.nombre_parts', showIf: SI_SOCIETE },
        // Coché d'office à la création (retour R04, 2026-11-16) : un PV ne se dresse que si
        // l'assemblée a pu délibérer. `defaut` n'est lu qu'à la création (initRepeatableFields).
        //
        // Masqué pour une décision de l'associé unique (2026-11-16) : il n'y a pas d'assemblée, donc
        // pas de quorum. Le libellé comparé est celui que sert TypeAssemblee::LIBELLE_ASSOCIE_UNIQUE
        // — NatureDecisionTest vérifie qu'ils restent identiques.
        //
        // Décoché : un **avertissement**, pas un blocage. La règle de droit (seuils par forme et
        // par convocation, effet d'une seconde convocation) n'est pas arbitrée — question Q8 du
        // suivi. Une contrainte inventée serait pire qu'une contrainte absente.
        { id: 'ag.quorum_atteint', label: 'Quorum atteint', type: 'checkbox', required: false, defaut: true,
          showIf: { all: [
              { field: 'ag.type', equals: "Décision de l'associé unique", not: true },
              { field: 'ag.type', equals: "Décision de l'actionnaire unique", not: true },
              { field: 'ag.type', equals: 'Décision de la société mère', not: true },
          ] },
          avertir: { si: false, message: "Le quorum n'est pas atteint : l'assemblée ne peut en principe pas délibérer valablement. Vérifiez qu'il s'agit d'une seconde convocation." } },
        // Souvent différente de la date d'assemblée (effet différé, ou rétroactif au
        // premier jour de l'exercice) : c'est elle qui figure aux statuts mis à jour.
        { id: 'ag.date_effet', label: "Date d'effet de la modification", type: 'date', placeholder: '01/09/2026', required: false,
          note: "Laisser vide si l'effet est immédiat à la date de l'assemblée." },
        { id: 'ag.resolutions', label: 'Résolutions adoptées', type: 'textarea', placeholder: 'Texte des résolutions, ou complément au détail des blocs ci-dessous', required: false },

        // ── 4. Cession de parts sociales ─────────────────────────────────────
        // Actes édités : acte de cession, PV d'AGE, statuts mis à jour et RCCM.
        {
            id: 'modif.cedants', type: 'repeatable', label: 'Cédant(s)', section: 'Cession de parts — cédants', clientRole: 'cedant',
            min: 1, max: 10, showIf: { field: 'modif.types', includes: 'Cession de parts sociales' },
            fields: CEDANT_SCHEMA,
        },
        {
            id: 'modif.cessionnaires', type: 'repeatable', label: 'Cessionnaire(s)', section: 'Cession de parts — cessionnaires', clientRole: 'cessionnaire',
            min: 1, max: 10, showIf: { field: 'modif.types', includes: 'Cession de parts sociales' },
            fields: CESSIONNAIRE_SCHEMA,
        },
        { id: 'modif.date_cession', label: 'Date de la cession', type: 'date', placeholder: '01/08/2026', required: false, section: 'Cession de parts — conditions',
          showIf: { field: 'modif.types', includes: 'Cession de parts sociales' } },
        { id: 'modif.valeur_parts_cedees', label: 'Valeur totale des parts cédées (GNF)', type: 'number', placeholder: '25 000 000', required: true, mono: true,
          showIf: { field: 'modif.types', includes: 'Cession de parts sociales' },
          note: 'Assiette du droit de cession de 2 % — la valeur des parts, non le capital social.' },
        // L'agrément préalable des associés est une condition de validité de la
        // cession à un tiers en SARL : sans lui, l'acte est attaquable.
        { id: 'modif.agrement_associes', label: 'Agrément des associés obtenu', type: 'checkbox', required: false,
          showIf: { field: 'modif.types', includes: 'Cession de parts sociales' },
          note: "Obligatoire pour une cession à un tiers en SARL — mentionné au procès-verbal." },
        // ── 5. Transfert du siège social ─────────────────────────────────────
        // Documents établis : statuts mis à jour et procès-verbal.
        { id: 'modif.siege_nouveau_ville', section: 'Transfert du siège social', label: 'Nouvelle ville', type: 'text', placeholder: 'Conakry', required: true,
          compareA: 'soc.siege_ville',
          showIf: { field: 'modif.types', includesAny: ['Transfert du siège social', 'Succursale — transfert du siège'] } },
        { id: 'modif.siege_nouveau_commune', label: 'Nouvelle commune', type: 'text', placeholder: 'Kaloum', required: true,
          compareA: 'soc.siege_commune',
          showIf: { field: 'modif.types', includesAny: ['Transfert du siège social', 'Succursale — transfert du siège'] } },
        { id: 'modif.siege_nouveau_quartier', label: 'Nouveau quartier du siège', type: 'text', placeholder: 'Almamya', required: true,
          compareA: 'soc.siege_quartier',
          showIf: { field: 'modif.types', includesAny: ['Transfert du siège social', 'Succursale — transfert du siège'] } },
        { id: 'modif.siege_justificatif', label: "Titre d'occupation du nouveau siège", type: 'select',
          options: ['Bail', 'Titre foncier', 'Attestation de domiciliation', 'Autre'], required: false,
          showIf: { field: 'modif.types', includesAny: ['Transfert du siège social', 'Succursale — transfert du siège'] } },

        // ── 6. Augmentation de capital ───────────────────────────────────────
        // Une DNSV est établie pour constater le montant augmenté.
        { id: 'modif.augmentation_montant', label: "Montant de l'augmentation (GNF)", type: 'number', placeholder: '50 000 000', required: true, mono: true, section: 'Augmentation de capital',
          showIf: { field: 'modif.types', includes: 'Augmentation de capital' } },
        { id: 'modif.augmentation_capital_apres', label: 'Capital après augmentation (GNF)', type: 'number', placeholder: '100 000 000', required: false, mono: true, readonly: true,
          compareA: 'soc.capital_chiffres',
          showIf: { field: 'modif.types', includes: 'Augmentation de capital' },
          note: 'Calculé : capital actuel + montant de l’augmentation.' },
        { id: 'modif.augmentation_modalite', label: "Modalité de l'augmentation", type: 'select',
          options: ['Apports en numéraire', 'Apports en nature', 'Incorporation de réserves'], required: true,
          showIf: { field: 'modif.types', includes: 'Augmentation de capital' } },
        // Proposé au pair (`propositionsDeParts`), jamais imposé : une prime d'émission reste
        // saisissable. `prixUnitaire` affiche alors le prix réellement pratiqué — mesuré le
        // 2026-12-03, 3 des 5 augmentations du registre ne tombent pas au pair, et rien ne le
        // disait.
        { id: 'modif.augmentation_parts_nouvelles', label: 'Nombre de parts nouvelles', type: 'number', placeholder: '100', required: false, mono: true,
          prixUnitaire: { montant: 'modif.augmentation_montant', reference: 'soc.valeur_nominale_chiffres' },
          showIf: { field: 'modif.types', includes: 'Augmentation de capital' } },
        { id: 'modif.augmentation_banque', label: 'Banque de dépôt des fonds', type: 'text', placeholder: 'Ecobank Guinée SA', required: false, datalist: BANQUES,
          showIf: { field: 'modif.types', includes: 'Augmentation de capital' },
          note: "Reporté sur la DNSV avec l'attestation de dépôt." },
        { id: 'modif.augmentation_date_versement', label: 'Date du versement', type: 'date', placeholder: '01/08/2026', required: false,
          showIf: { field: 'modif.types', includes: 'Augmentation de capital' } },
        {
            id: 'modif.souscripteurs', type: 'repeatable', label: 'Souscripteurs', section: 'Augmentation de capital — souscripteurs', clientRole: 'souscripteur',
            min: 1, max: 20, showIf: { field: 'modif.types', includes: 'Augmentation de capital' },
            fields: SOUSCRIPTEUR_SCHEMA,
        },

        // ── 7. Diminution de capital ─────────────────────────────────────────
        // Aucune DNSV n'est requise : rien n'est souscrit ni versé.
        { id: 'modif.diminution_montant', label: 'Montant de la réduction (GNF)', type: 'number', placeholder: '20 000 000', required: true, mono: true, section: 'Diminution de capital',
          showIf: { field: 'modif.types', includes: 'Diminution de capital' } },
        { id: 'modif.diminution_capital_apres', label: 'Capital après réduction (GNF)', type: 'number', placeholder: '30 000 000', required: false, mono: true, readonly: true,
          compareA: 'soc.capital_chiffres',
          showIf: { field: 'modif.types', includes: 'Diminution de capital' },
          note: 'Calculé : capital actuel − montant de la réduction.' },
        { id: 'modif.diminution_motif', label: 'Motif de la réduction', type: 'select',
          options: ['Résorption de pertes', 'Remboursement aux associés'], required: true,
          showIf: { field: 'modif.types', includes: 'Diminution de capital' } },
        { id: 'modif.diminution_parts_annulees', label: 'Nombre de parts annulées', type: 'number', placeholder: '40', required: false, mono: true,
          prixUnitaire: { montant: 'modif.diminution_montant', reference: 'soc.valeur_nominale_chiffres' },
          showIf: { field: 'modif.types', includes: 'Diminution de capital' } },

        // ── 7 bis. Répartition du capital après ──────────────────────────────
        // Affichée pour les **trois** opérations qui changent qui détient quoi : une cession, mais
        // aussi une augmentation (parts nouvelles) et une diminution (parts annulées). C'est ce
        // tableau que les statuts mis à jour reprennent — restreinte à la cession, la répartition
        // finale d'une augmentation devait être ressaisie à la main dans le .docx généré.
        //
        // Placée **après** les blocs de capital, et non au milieu de la cession comme à l'origine :
        // on ne renseigne la répartition finale qu'une fois connu de combien le capital varie.
        {
            id: 'modif.repartition_apres', type: 'repeatable', label: 'Répartition du capital après modification', section: 'Répartition du capital après',
            min: 1, max: 20,
            showIf: { field: 'modif.types', includesAny: ['Cession de parts sociales', 'Augmentation de capital', 'Diminution de capital'] },
            fields: [
                // ⚠️ **Une liste, pas une zone de texte.** Ce nom est la clé qui retrouve
                // l'associé au registre : `SocieteMutationService::appliquerRepartition()`
                // s'en sert pour savoir qui perd ses parts. La casse et les espaces sont
                // normalisés, mais une faute de frappe ne l'est pas — « Maurice MANSARE »
                // pour « Maurice Mansaré » fait sortir l'associé réel et entrer un fantôme
                // avec ses parts, en silence. `optionsDe` propose les personnes que le
                // dossier connaît déjà ; un entrant passe par « Saisir un autre nom ».
                { id: 'associe', label: 'Associé', type: 'select', optionsDe: 'personnesDuDossier',
                  placeholder: 'Ibrahima DIALLO', required: true, saisieLibreAutorisee: true },
                { id: 'parts_chiffres', label: 'Nombre de parts détenues', type: 'number', placeholder: '60', required: true, mono: true },
                // Déduit de `parts / total projeté`, jamais saisi : le laisser libre permettait
                // à l'acte d'annoncer 60 % quand les parts en disaient 55. Voir
                // `pourcentagesRepartition()` dans `lib/calculsSociete.js`.
                { id: 'pourcentage', label: 'Pourcentage (%)', type: 'number', placeholder: '60', required: false, mono: true, decimals: 2, readonly: true },
            ],
        },

        // ── 8. Changement de gérant ──────────────────────────────────────────
        // Un seul bloc pour les deux types : les champs sont identiques, seul l'impact
        // statutaire diffère — et c'est TypeModificationStatutaire qui le porte
        // (impacteStatuts() est faux pour le gérant non statutaire).
        //
        // Le gérant sortant est une mention de l'acte, pas un fournisseur de pièces :
        // sans `clientRole`, il n'ouvre pas de checklist. Le gérant entrant, si.
        // ⚠️ **Une liste, pas une zone de texte** — même raison que l'associé de la
        // répartition : ce nom est la clé qui clôture le mandat au registre. Mal orthographié,
        // le mandat n'est pas clôturé et le nouveau gérant s'ajoute quand même : la société
        // compte alors deux gérants en fonction, sans que rien ne le signale.
        { id: 'gerant_sortant.prenom_nom', label: 'Gérant sortant', type: 'select', optionsDe: 'gerantsEnFonction',
          placeholder: 'Ibrahima DIALLO', required: true, section: 'Gérant sortant', saisieLibreAutorisee: true,
          showIf: SHOW_IF_GERANT },
        { id: 'gerant_sortant.motif', label: 'Motif de la cessation', type: 'select',
          options: ['Démission', 'Révocation', 'Décès', 'Fin de mandat'], required: true,
          showIf: SHOW_IF_GERANT },
        { id: 'gerant_sortant.date_cessation', label: 'Date de cessation des fonctions', type: 'date', placeholder: '01/08/2026', required: false,
          showIf: SHOW_IF_GERANT },

        // Durée du mandat et pouvoirs sont dans ce même bloc : ce sont des données de
        // l'acte, non de l'identité — elles restent donc saisissables quand une fiche
        // client est rattachée au gérant entrant.
        ...GERANT_ENTRANT_FIELDS,

        // ── 8 bis. Commissaire aux comptes ───────────────────────────────────
        // Hors du bloc des dirigeants : il ne dirige pas la société, et c'est souvent un cabinet — ni
        // état civil ni pièce d'identité à réclamer, comme à la création d'une SA.
        { id: 'modif.commissaire_fonction', label: 'Fonction', type: 'select', options: ['Commissaire titulaire', 'Commissaire suppléant'], required: true, section: 'Commissaire aux comptes', showIf: SI_COMMISSAIRE },
        { id: 'modif.commissaire_sortant', label: 'Commissaire sortant', type: 'text', placeholder: 'Cabinet AUDIT GUINÉE', required: false, showIf: SI_COMMISSAIRE },
        { id: 'modif.commissaire_entrant', label: 'Nouveau commissaire aux comptes', type: 'text', placeholder: 'Cabinet EXPERTISE CONSEIL', required: true, showIf: SI_COMMISSAIRE },
        { id: 'modif.commissaire_adresse', label: 'Adresse du nouveau commissaire', type: 'text', placeholder: 'Almamya, Kaloum, Conakry', required: false, showIf: SI_COMMISSAIRE },

        // ── 8 ter. Succursale : société mère et fermeture ────────────────────
        { id: 'modif.mere_denomination', label: 'Nouvelle société mère', type: 'text', placeholder: 'KOUMI HOLDING LTD', required: true, section: 'Nouvelle société mère', compareA: 'mere.denomination', showIf: SI_SOCIETE_MERE },
        { id: 'modif.mere_forme', label: 'Forme juridique', type: 'text', placeholder: 'Limited', required: false, showIf: SI_SOCIETE_MERE },
        { id: 'modif.mere_siege', label: 'Siège social', type: 'text', placeholder: '10 King Street, Londres, Royaume-Uni', required: true, showIf: SI_SOCIETE_MERE },
        { id: 'modif.mere_registre', label: "Numéro d'immatriculation", type: 'text', placeholder: '11223344', required: false, mono: true, showIf: SI_SOCIETE_MERE },
        { id: 'modif.mere_representant', label: 'Représentant légal', type: 'text', placeholder: 'John SMITH', required: false, showIf: SI_SOCIETE_MERE },
        { id: 'modif.fermeture_date', label: 'Date de fermeture', type: 'date', placeholder: '31/12/2026', required: true, section: 'Fermeture de la succursale', showIf: SI_FERMETURE },
        { id: 'modif.fermeture_motif', label: 'Motif de la fermeture', type: 'textarea', placeholder: 'Cessation des activités en Guinée', required: false, showIf: SI_FERMETURE },

        // ── 9. Objet social ──────────────────────────────────────────────────
        { id: 'modif.objet_operation', label: "Nature du changement d'objet", type: 'select',
          options: ["Ajout d'activités", "Retrait d'activités", "Remplacement complet de l'objet"], required: true, section: 'Objet social',
          showIf: { field: 'modif.types', includesAny: ["Modification de l'objet social", 'Succursale — modification des activités'] } },
        { id: 'modif.objet_nouveau', label: 'Nouvel objet social', type: 'textarea', placeholder: "Texte complet du nouvel objet social, tel qu'il figurera aux statuts", required: true,
          // ⚠️ La note disait « L'objet actuel est repris dans la section « Société concernée »
          // ci-dessus » : elle renvoyait le clerc à une autre carte pour savoir ce qu'il
          // remplaçait, ce qui nommait exactement le défaut que `compareA` corrige.
          compareA: 'soc.objet_social',
          showIf: { field: 'modif.types', includesAny: ["Modification de l'objet social", 'Succursale — modification des activités'] } },

        // ── 10. Modification de dénomination ─────────────────────────────────
        // `compareA` fait afficher la valeur actuelle sous l'intitulé — addendum § 6.2.
        // Lu par `ChampQuestionnaire`, donc acquis aux trois moteurs de rendu d'un coup.
        { id: 'modif.denomination_nouvelle', label: 'Nouvelle dénomination sociale', type: 'text', placeholder: 'Nouvelle Raison Sociale', required: true, section: 'Modification de dénomination',
          compareA: 'soc.denomination',
          showIf: { field: 'modif.types', includesAny: ['Modification de dénomination', 'Succursale — changement de dénomination'] } },
        { id: 'modif.sigle_nouveau', label: 'Nouveau sigle (facultatif)', type: 'text', placeholder: 'NRS', required: false,
          compareA: 'soc.sigle',
          showIf: { field: 'modif.types', includesAny: ['Modification de dénomination', 'Succursale — changement de dénomination'] } },

        // ── 11. Modification de forme juridique ──────────────────────────────
        { id: 'modif.forme_nouvelle', label: 'Nouvelle forme juridique', type: 'select',
          options: FORMES_SOCIETE, required: true, section: 'Modification de forme juridique',
          compareA: 'soc.forme',
          showIf: { field: 'modif.types', includes: 'Modification de forme juridique' } },

        // ── 11 bis. Décision de gestion ──────────────────────────────────────
        // Aucune liste fermée de natures : le droit guinéen n'en pose pas, et une liste
        // inventée écarterait la décision que l'étude doit passer. Le texte de la résolution
        // est repris mot pour mot au procès-verbal — c'est la seule pièce produite.
        { id: 'modif.decision_objet', label: 'Objet de la décision', type: 'text',
          placeholder: "Constitution d'une hypothèque sur l'immeuble sis à Kaloum", required: true,
          section: 'Décision de gestion',
          showIf: { field: 'modif.types', includes: 'Décision de gestion' } },
        { id: 'modif.decision_texte', label: 'Texte de la résolution', type: 'textarea',
          placeholder: "Rédaction complète, telle qu'elle figurera au procès-verbal", required: true,
          showIf: { field: 'modif.types', includes: 'Décision de gestion' },
          note: "Reprise mot pour mot dans l'acte : ni la fiche société ni le RCCM n'en gardent trace." },
        { id: 'modif.decision_mandataire', label: 'Personne habilitée à exécuter la décision', type: 'text',
          placeholder: 'Ibrahima DIALLO, gérant', required: false,
          showIf: { field: 'modif.types', includes: 'Décision de gestion' } },

        // ── 12. Précisions ───────────────────────────────────────────────────
        // Conservé mais rétrogradé : ce champ portait à lui seul toute l'information
        // de la modification, il n'est plus qu'un complément.
        { id: 'objet_modification', label: 'Précisions complémentaires', type: 'textarea', placeholder: 'Éléments de contexte non couverts par les sections ci-dessus', required: false, section: 'Précisions', publicIntake: true },
    ],
};

// ─────────────────────────────────────────────────────────────────────────────
// ─────────────────────────────────────────────────────────────────────────────
// Filtre les champs selon showIf et les valeurs actuelles du formulaire.
// showIf: { field: 'fieldId' }                     → visible si values[fieldId] est truthy
// showIf: { field: 'fieldId', not: true }           → visible si values[fieldId] est falsy
// showIf: { field: 'fieldId', equals: 'v' }         → visible si la valeur vaut exactement 'v'
// showIf: { field: 'fieldId', includes: 'v' }       → visible si le tableau contient 'v'
// showIf: { field: 'fieldId', includesAny: [...] }  → visible si le tableau contient au moins
//                                                     l'une des valeurs
//
// showIf: { all: [c1, c2] } / { any: [c1, c2] }     → toutes / au moins une des conditions
//
// `includes` / `includesAny` servent aux champs multi-choix (type `checkbox_group`), dont la
// valeur est un tableau de libellés : c'est ce qui rend les blocs de la modification de
// société conditionnels au type de modification décidé, sans logique ad hoc dans le rendu.
// ─────────────────────────────────────────────────────────────────────────────
//
// `requisSi` : obligatoire selon une réponse (une société doit être représentée, une personne non).
// Résolu **ici**, seul passage commun aux moteurs de rendu et à `blocantsEtape` : l'astérisque et le
// blocage ne peuvent pas diverger.
export function getVisibleFields(fields, values) {
    // Une modification se lit dans les mots de la société : « actions » pour une SA (2026-12-30). Ici et
    // non dans un écran, pour que les trois moteurs de rendu et les blocages disent la même chose.
    const forme = fields.some(f => f.id === 'modif.types') ? values['soc.forme'] : null;

    return fields
        .filter(field => estVisible(field.showIf, values))
        .map(field => (forme ? champSelonForme(field, forme, values['modif.types']) : field))
        .map(field => (field.requisSi && estVisible(field.requisSi, values) ? { ...field, required: true } : field));
}

/**
 * Une condition `showIf` est-elle satisfaite ?
 *
 * Extraite de `getVisibleFields()` pour pouvoir être **récursive** : la forme `{ all: [...] }`
 * conjugue plusieurs conditions. Les champs propres à un motif de représentation en exigent deux
 * — « la personne se fait représenter » ET « le motif est celui-ci ». Sans conjonction, décocher
 * la case laisserait le motif en valeur dans `formValues` et ses champs affichés : la famille de
 * défaut que `purgerChampsInvisibles()` décrit déjà.
 *
 * Volontairement **pas transitive** (un champ visible dont la condition désigne un champ lui-même
 * masqué reste visible). Ce serait sans doute la sémantique juste, et cela réparerait toute la
 * famille d'un coup — mais c'est un changement de comportement sur les 16 questionnaires, à
 * mesurer avant d'adopter, pas à glisser dans cette passe.
 */
function estVisible(showIf, values) {
    if (!showIf) return true;

    if (showIf.all !== undefined) {
        return showIf.all.every(condition => estVisible(condition, values));
    }
    if (showIf.any !== undefined) {
        return showIf.any.some(condition => estVisible(condition, values));
    }

    {
        const current = values[showIf.field];

        if (showIf.equals !== undefined) {
            return showIf.not ? current !== showIf.equals : current === showIf.equals;
        }
        if (showIf.includes !== undefined) {
            const present = Array.isArray(current) && current.includes(showIf.includes);
            return showIf.not ? !present : present;
        }
        if (showIf.includesAny !== undefined) {
            const present = Array.isArray(current) && showIf.includesAny.some(v => current.includes(v));
            return showIf.not ? !present : present;
        }

        // Un tableau vide est une absence de choix, pas une valeur : sans ce cas, un
        // `checkbox_group` vidé de ses cases laisserait ses champs dépendants affichés
        // ([] étant truthy en JavaScript).
        if (Array.isArray(current)) {
            return showIf.not ? current.length === 0 : current.length > 0;
        }
        return showIf.not ? !current : !!current;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// Complément de getVisibleFields() : retire des valeurs celles des champs que
// `showIf` masque actuellement.
//
// Décocher une modification n'effaçait pas ses champs. Cocher « Cession de parts »,
// saisir 25 000 000 en valeur des parts cédées, puis décocher : la valeur restait dans
// `donnees`, partait au serveur, et `FacturationService::deduireAssiette()` la retenait
// **en priorité** — la facture portait donc une assiette de 25 000 000 sur un dossier
// sans cession. Le même travers existait ailleurs sans être traité : les champs `ger.*`
// d'une SARLU restaient soumis après avoir décoché « le gérant est une personne
// différente de l'associé unique ».
//
// ⚠️ À appliquer **à la soumission uniquement**, jamais en cours de saisie ni sur un
// brouillon : un brouillon doit conserver une saisie mise de côté, pour qu'en recochant
// la case l'utilisateur retrouve ses valeurs.
//
// Les champs absents du schéma sont conservés : `donnees` peut porter des clés dérivées
// (projection d'une fiche client ou société) qui ne correspondent à aucun champ déclaré.
// ─────────────────────────────────────────────────────────────────────────────
export function purgerChampsInvisibles(fields, values) {
    const declares = new Set(fields.map(f => f.id));
    const visibles = new Set(getVisibleFields(fields, values).map(f => f.id));

    return Object.fromEntries(
        Object.entries(values).filter(([cle]) => !declares.has(cle) || visibles.has(cle)),
    );
}

// Lien TypeActe.code (BD) → clé QUESTIONNAIRES (frontend)
// ─────────────────────────────────────────────────────────────────────────────
export const TYPE_ACTE_CODE_MAP = {
    // Société
    'SOC-SARLU': 'creation_sarlu',
    'SOC-SARL': 'creation_sarl',
    'SOC-SA': 'creation_sa',
    'SOC-SAU': 'creation_sau',
    'SOC-SAS': 'creation_sas',
    'SOC-SASU': 'creation_sasu',
    'SOC-SNC': 'creation_snc',
    'SOC-GIE': 'creation_gie',
    'SOC-SUC': 'creation_succursale',
    'SOC-DIS': 'dissolution',
    // Vente
    'VTE-IMM': 'vente_immeuble',
    'VTE-SAN': 'vente_sans_titre',
    'VTE-MEU': 'vente_meubles',
    // Bail
    'BAI-HAB': 'bail_habitation',
    'BAI-COM': 'bail_commercial',
    'BAI-CON': 'bail_construction',
    // Hypothèque
    'HYP-CON': 'hypotheque_conv',
    'HYP-MAI': 'mainlevee',
    // Modification
    'SOC-MOD': 'modification',
};

// ─────────────────────────────────────────────────────────────────────────────
// Triplets géographiques — ville → commune → quartier
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Les triplets ville/commune/quartier des questionnaires, déclarés **une fois**.
 *
 * Le référentiel de lieux (2026-08-12) rend ces trois champs dépendants : une commune n'existe que
 * sous sa ville, un quartier que sous sa commune. Plutôt que de retyper les **48 déclarations de
 * champ** concernées — et de risquer d'en oublier —, la relation est décrite ici et les rendus la
 * consultent. Les identifiants de champ ne changent pas : ni `questionnaires.donnees`, ni les
 * balises `${soc.siege_quartier}` des modèles Word n'ont à bouger.
 *
 * Le préfixe varie (`soc.siege_`, `pp.`, `bq.siege_`, `modif.siege_nouveau_`, ou rien du tout dans
 * les blocs répétables) et le nom du champ ville n'est pas régulier (`siege_ville` ici,
 * `demeurant_ville` là) : une convention de nommage ne suffisait pas, cette table est explicite.
 */
export const TRIPLETS_GEO = [
    { ville: 'soc.siege_ville',              commune: 'soc.siege_commune',              quartier: 'soc.siege_quartier' },
    { ville: 'bq.siege_ville',               commune: 'bq.siege_commune',               quartier: 'bq.siege_quartier' },
    { ville: 'modif.siege_nouveau_ville',    commune: 'modif.siege_nouveau_commune',    quartier: 'modif.siege_nouveau_quartier' },
    { ville: 'pp.demeurant_ville',           commune: 'pp.commune',                     quartier: 'pp.quartier' },
    { ville: 'ger.demeurant_ville',          commune: 'ger.commune',                    quartier: 'ger.quartier' },
    { ville: 'acq.demeurant_ville',          commune: 'acq.commune',                    quartier: 'acq.quartier' },
    // Bloc **dérivé** de GER_FIELDS par substitution de préfixe (`ger.` → `gerant_entrant.`) : ses
    // champs géo existaient donc sans figurer ici, et n'avaient aucune cascade — le clerc y saisissait
    // une commune en texte libre pendant que le bloc « gérant » d'à côté proposait le référentiel.
    // Un préfixe dérivé se déclare ici comme les autres : la dérivation ne l'inscrit pas d'elle-même.
    { ville: 'gerant_entrant.demeurant_ville', commune: 'gerant_entrant.commune',        quartier: 'gerant_entrant.quartier' },
    // Même cas, même piège : `liquidateur.*` est dérivé de GER_FIELDS par substitution de
    // préfixe, donc ses champs géo existent sans figurer ici. Sans cette ligne, le liquidateur
    // serait le seul dirigeant du projet à saisir sa commune en texte libre.
    { ville: 'liquidateur.demeurant_ville',  commune: 'liquidateur.commune',            quartier: 'liquidateur.quartier' },
    // Requérant d'une SA (2026-12-11) — dérivé de GER_FIELDS lui aussi.
    { ville: 'requerant.demeurant_ville',    commune: 'requerant.commune',              quartier: 'requerant.quartier' },
    // Siège **de la liquidation**, distinct du siège social de la société dissoute.
    { ville: 'dissolution.siege_ville',      commune: 'dissolution.siege_commune',      quartier: 'dissolution.siege_quartier' },
    // Siège d'une société qui vend ou achète (module Vente, lot 3).
    { ville: 'pp.siege_ville',               commune: 'pp.siege_commune',               quartier: 'pp.siege_quartier' },
    { ville: 'acq.siege_ville',              commune: 'acq.siege_commune',              quartier: 'acq.siege_quartier' },
    { ville: 'siege_ville',                  commune: 'siege_commune',                  quartier: 'siege_quartier' },
    // Blocs répétables (associés, gérants) : les champs y sont nommés sans préfixe.
    { ville: 'demeurant_ville',              commune: 'commune',                        quartier: 'quartier' },
    // Sous-espace du représentant. Écrit en clair, comme PAIRES_DATES et pour la même raison :
    // ces tables sont relues par regex, ligne par ligne, par les tests de parité. L'oubli — le
    // défaut qu'a connu `gerant_entrant.*` — est fermé par
    // `test_tout_prefixe_de_representation_a_ses_controles_de_dates_et_sa_cascade_geo`.
    { ville: 'pp.repr_demeurant_ville',      commune: 'pp.repr_commune',                quartier: 'pp.repr_quartier' },
    { ville: 'ger.repr_demeurant_ville',     commune: 'ger.repr_commune',               quartier: 'ger.repr_quartier' },
    { ville: 'acq.repr_demeurant_ville',     commune: 'acq.repr_commune',               quartier: 'acq.repr_quartier' },
    { ville: 'loc.repr_demeurant_ville',     commune: 'loc.repr_commune',               quartier: 'loc.repr_quartier' },
    { ville: 'repr_demeurant_ville',         commune: 'repr_commune',                   quartier: 'repr_quartier' },
];

/**
 * Rôle géographique d'un champ — `null` s'il n'en a pas.
 *
 * ⚠️ `bien.livre_foncier_ville` finit par « ville » sans être un lieu du référentiel : c'est la
 * ville du livre foncier, une mention cadastrale. Ne pas se fier au suffixe est précisément la
 * raison d'être de `TRIPLETS_GEO`.
 *
 * @returns {{niveau: string, parentField: string|null}|null}
 */
/**
 * Groupes de dates dont la cohérence se contrôle ensemble — naissance, délivrance et expiration
 * d'une même personne.
 *
 * Même parti que `TRIPLETS_GEO` juste au-dessus, et pour la même raison : les contrôles existaient
 * dans `ModalNouveauClient` sur la fiche client, et **nulle part** sur les 25 champs de date des
 * questionnaires. Une déclaration, pas une règle recopiée par champ.
 *
 * ⚠️ `gerant_entrant.*` est un bloc **dérivé** de `GER_FIELDS` par substitution de préfixe : ses
 * dates existent sans être écrites nulle part en clair. Elles se déclarent donc ici comme les
 * autres — la dérivation ne les inscrit pas d'elle-même.
 */
export const PAIRES_DATES = [
    { naissance: 'pp.date_naissance',              delivree: 'pp.piece_delivree_le',              expire: 'pp.piece_expire_le' },
    { naissance: 'ger.date_naissance',             delivree: 'ger.piece_delivree_le',             expire: 'ger.piece_expire_le' },
    { naissance: 'acq.date_naissance',             delivree: 'acq.piece_delivree_le',             expire: 'acq.piece_expire_le' },
    { naissance: 'gerant_entrant.date_naissance',  delivree: 'gerant_entrant.piece_delivree_le',  expire: 'gerant_entrant.piece_expire_le' },
    // Bloc dérivé lui aussi (voir LIQUIDATEUR_FIELDS) : ses dates n'existent en clair nulle part.
    { naissance: 'liquidateur.date_naissance',     delivree: 'liquidateur.piece_delivree_le',     expire: 'liquidateur.piece_expire_le' },
    // Requérant d'une SA (2026-12-11) — même dérivation, même déclaration en clair.
    { naissance: 'requerant.date_naissance',       delivree: 'requerant.piece_delivree_le',       expire: 'requerant.piece_expire_le' },
    // Blocs répétables (associés, gérants, souscripteurs) : champs nommés sans préfixe.
    { naissance: 'date_naissance',                 delivree: 'piece_delivree_le',                 expire: 'piece_expire_le' },
    // Le président d'une SASU n'a qu'une date de naissance déclarée.
    { naissance: 'soc.president_date_naissance',   delivree: null,                                expire: null },
    // Sous-espace du représentant : sa pièce d'identité mérite les mêmes contrôles de cohérence
    // que celle des parties — c'est elle qui l'identifie au moment où il signe.
    //
    // ⚠️ Écrit en clair et non généré depuis PREFIXES_REPRESENTATION, bien que ce soit la même
    // liste : `CoherenceDonneesTest` extrait cette table **ligne par ligne, par regex**, pour la
    // confronter à son miroir PHP (`CoherenceDonneesService::GROUPES_DATES`). Une expression
    // générée y serait illisible, et la parité — qui est le vrai garde-fou — cesserait d'être
    // vérifiée. Un test dédié affirme que ces préfixes sont bien ceux de PREFIXES_REPRESENTATION.
    { naissance: 'pp.repr_date_naissance',   delivree: 'pp.repr_piece_delivree_le',   expire: 'pp.repr_piece_expire_le' },
    { naissance: 'ger.repr_date_naissance',  delivree: 'ger.repr_piece_delivree_le',  expire: 'ger.repr_piece_expire_le' },
    { naissance: 'acq.repr_date_naissance',  delivree: 'acq.repr_piece_delivree_le',  expire: 'acq.repr_piece_expire_le' },
    { naissance: 'loc.repr_date_naissance',  delivree: 'loc.repr_piece_delivree_le',  expire: 'loc.repr_piece_expire_le' },
    { naissance: 'repr_date_naissance',      delivree: 'repr_piece_delivree_le',      expire: 'repr_piece_expire_le' },
];

/**
 * Dates isolées dont on peut affirmer une borne, **et elles seules**.
 *
 * ⚠️ Ce qui n'y figure pas est délibéré, pas oublié : `bail.date_prise_effet` et
 * `modif.augmentation_date_versement` sont légitimement futures ; `hypotheque.date_acte`,
 * `modif.date_cession` et `gerant_sortant.date_cessation` restent libres parce que je ne sais pas
 * quelle borne leur donner (`dissolution.date_assemblee` a été arbitrée le 2026-11-16, ci-dessous) — même doctrine que pour les régimes
 * matrimoniaux : une contrainte inventée est pire qu'une contrainte absente. Une ligne suffira le
 * jour où l'étude les arbitrera.
 */
export const CONTRAINTES_DATES = [
    {
        champ: 'soc.date_constitution',
        genre: 'passee',
        message: 'La date de constitution ne peut pas être dans le futur.',
    },
    {
        champ: 'ag.date_effet',
        genre: 'ordre',
        apres: 'ag.date',
        message: "La date d'effet ne peut pas précéder l'assemblée qui l'a décidée.",
    },
    // Une assemblée ne se tient pas avant que la société existe (retour R02, arbitré par l'étude
    // le 2026-11-16). Une date **future** reste permise : l'étude prépare des PV à l'avance —
    // mesuré, SOC-2026-0027 porte une assemblée postérieure à sa création. Sans date de
    // constitution connue, la contrainte se tait (comportement de `incoherenceOrdre`).
    {
        champ: 'ag.date',
        genre: 'ordre',
        apres: 'soc.date_constitution',
        message: "L'assemblée ne peut pas précéder la constitution de la société.",
    },
    {
        champ: 'dissolution.date_assemblee',
        genre: 'ordre',
        apres: 'soc.date_constitution',
        message: "L'assemblée ne peut pas précéder la constitution de la société.",
    },
    {
        champ: 'cloture.date_assemblee',
        genre: 'ordre',
        apres: 'soc.date_constitution',
        message: "L'assemblée ne peut pas précéder la constitution de la société.",
    },
    {
        champ: 'bien.preavis_fin',
        genre: 'ordre',
        apres: 'bien.preavis_debut',
        message: 'La fin du préavis ne peut pas précéder son début.',
    },
    {
        champ: 'vente.date_acte',
        genre: 'ordre',
        apres: 'pvf.date',
        message: "L'acte ne peut pas précéder le procès-verbal du conseil de famille.",
    },
];

/**
 * Plafonds numériques : un champ ne peut pas dépasser un autre (retour R03, 2026-11-16).
 *
 * Les parts présentes ou représentées se comptent en **parts** — mesuré : « 100 » sur 100 parts
 * dans chaque PV saisi, jamais un pourcentage — et ne peuvent excéder celles qui composent le
 * capital au jour de l'assemblée (`soc.nombre_parts`, avant l'opération décidée). Miroir de
 * `CoherenceDonneesService::PLAFONDS` ; `CoherenceDonneesTest` verrouille l'égalité.
 */
export const PLAFONDS = [
    {
        champ: 'ag.parts_representees',
        plafond: 'soc.nombre_parts',
        message: 'Les parts présentes ou représentées ne peuvent dépasser le nombre de parts de la société.',
    },
    // SA (2026-12-11) : on ne libère pas plus que le capital souscrit.
    {
        champ: 'soc.capital_libere_chiffres',
        plafond: 'soc.capital_chiffres',
        message: 'Le capital libéré ne peut pas dépasser le capital social.',
    },
];

/**
 * Planchers : un champ ne peut pas descendre sous une fraction d'un autre (2026-12-11).
 *
 * Né de la SA : « les actions souscrites en numéraire doivent être libérées d'un quart au moins »
 * — article 9 des statuts PETROSIM, et le questionnaire SA de l'étude (« la possibilité de le
 * libérer le quart […] à la constitution »). La règle est **écrite dans les actes de l'étude**,
 * elle n'est pas inventée. Contrôlée sur le total : le quart par souscripteur, que l'article vise
 * aussi, n'est pas vérifié ici.
 *
 * Miroir de `CoherenceDonneesService::PLANCHERS` ; `QuestionnaireSaTest` verrouille l'égalité.
 */
export const PLANCHERS = [
    {
        champ: 'soc.capital_libere_chiffres',
        base: 'soc.capital_chiffres',
        fraction: 0.25,
        message: 'Le capital doit être libéré du quart au moins à la constitution.',
    },
];

/**
 * Sommes qui doivent tomber juste : un bloc répétable doit totaliser une valeur connue.
 *
 * Signalé par l'étude le 2026-12-02 sur une carte d'associés — deux associés à 100 parts chacun
 * pour un capital divisé en 100 parts, et rien ne le disait. Le mécanisme des plafonds existait
 * depuis le 2026-11-16 et ne servait qu'**une seule fois**.
 *
 * `total` désigne soit un champ du questionnaire, soit un autre bloc : une cession se compare à
 * elle-même, les parts acquises aux parts cédées.
 *
 * ⚠️ **Rendu bloquant après mesure**, parce qu'un refus rétroactif enferme l'étude hors de ses
 * propres dossiers : la répartition tombe juste 2 fois sur 2, la cession et les actions n'ont
 * aucun cas, et les souscriptions portent 2 écarts sur 3 — dont un seul dossier encore
 * modifiable, et son écart est une vraie erreur de calcul.
 *
 * Miroir de `CoherenceDonneesService::SOMMES` ; `CoherenceDonneesTest` verrouille l'égalité.
 */
export const SOMMES = [
    {
        bloc: 'associes',
        champ: 'parts_chiffres',
        total: 'soc.nombre_parts',
        message: 'Les parts réparties entre les associés doivent totaliser le nombre de parts de la société.',
    },
    {
        bloc: 'actionnaires',
        champ: 'actions_chiffres',
        total: 'soc.nombre_actions',
        message: "Les actions réparties entre les actionnaires doivent totaliser le nombre d'actions de la société.",
    },
    {
        // SA (2026-12-11) : les montants versés ligne à ligne (bulletins, liste des souscripteurs)
        // et le total que la DNS écrit doivent être la même somme.
        bloc: 'actionnaires',
        champ: 'libere_chiffres',
        total: 'soc.capital_libere_chiffres',
        message: 'Les montants versés par les actionnaires doivent totaliser le capital libéré.',
    },
    {
        bloc: 'modif.souscripteurs',
        champ: 'parts_souscrites',
        total: 'modif.augmentation_parts_nouvelles',
        message: "Les parts souscrites doivent totaliser les parts nouvelles créées par l'augmentation.",
    },
    {
        // Mesuré le 2026-12-03 : 1 écart sur 3, dans un dossier déjà en Formalités — dont le
        // questionnaire n'est plus modifiable. Personne n'est donc enfermé par ce contrôle.
        bloc: 'modif.souscripteurs',
        champ: 'montant_souscrit',
        total: 'modif.augmentation_montant',
        message: "Les montants souscrits doivent totaliser le montant de l'augmentation.",
    },
    {
        bloc: 'modif.cessionnaires',
        champ: 'parts_acquises',
        total: { bloc: 'modif.cedants', champ: 'parts_cedees' },
        message: 'Les parts acquises par les cessionnaires doivent égaler les parts cédées.',
    },
    {
        // Échéancier d'une vente (module Vente, lot 3).
        bloc: 'echeancier',
        champ: 'montant_chiffres',
        total: 'bien.prix_vente_chiffres',
        message: 'La somme des versements doit être égale au prix de vente.',
    },
];

/**
 * Effectifs plafonnés dans un bloc répétable : au plus `max` lignes portant `valeur`.
 *
 * Né du bloc des dirigeants (2026-12-10) : deux lignes « Président » donneraient des statuts qui
 * nomment deux présidents. Le **plafond** se vérifie aussi au serveur, qui n'a pas besoin du schéma
 * pour compter ; le **minimum** (« désignez le Président ») est une obligation de saisie, déclarée
 * sur le bloc (`exige`) et vérifiée par `blocantsEtape` seul.
 *
 * Miroir de `CoherenceDonneesService::EFFECTIFS` ; `CoherenceDonneesTest` verrouille l'égalité.
 */
export const EFFECTIFS = [
    {
        bloc: 'dirigeants',
        champ: 'fonction',
        valeur: 'Président',
        max: 1,
        message: "Une société n'a qu'un Président.",
    },
    {
        bloc: 'administrateurs',
        champ: 'fonction',
        valeur: "Président du Conseil d'Administration",
        max: 1,
        message: "Le conseil n'a qu'un Président.",
    },
    {
        bloc: 'administrateurs_generaux',
        champ: 'fonction',
        valeur: 'Administrateur Général',
        max: 1,
        message: "Une société n'a qu'un Administrateur Général.",
    },
];

export function roleGeo(fieldId) {
    for (const triplet of TRIPLETS_GEO) {
        if (fieldId === triplet.ville)    return { niveau: 'ville',    parentField: null };
        if (fieldId === triplet.commune)  return { niveau: 'commune',  parentField: triplet.ville };
        if (fieldId === triplet.quartier) return { niveau: 'quartier', parentField: triplet.commune };
    }

    return null;
}

/**
 * Valeurs à écrire quand un champ géographique change : la valeur elle-même, **et le vidage de ses
 * descendants**.
 *
 * Sans ce vidage, changer la ville laisse une commune orpheline — « Ratoma » sous « Kindia » —
 * c'est-à-dire exactement l'incohérence que la cascade est là pour supprimer.
 *
 * @returns {Object} patch à fusionner dans les valeurs du formulaire
 */
export function patchGeo(fieldId, valeur) {
    const triplet = TRIPLETS_GEO.find(t => [t.ville, t.commune, t.quartier].includes(fieldId));

    if (!triplet) return { [fieldId]: valeur };

    if (fieldId === triplet.ville) {
        return { [triplet.ville]: valeur, [triplet.commune]: '', [triplet.quartier]: '' };
    }

    if (fieldId === triplet.commune) {
        return { [triplet.commune]: valeur, [triplet.quartier]: '' };
    }

    return { [triplet.quartier]: valeur };
}
