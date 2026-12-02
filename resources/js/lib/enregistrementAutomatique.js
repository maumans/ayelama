import { useCallback, useEffect, useRef, useState } from 'react';

/**
 * Ne pas perdre une saisie en cours — le déclencheur, déclaré **une fois**.
 *
 * Le questionnaire se saisit à trois endroits (`Dossiers/Create`, le modal de `Dossiers/Show`,
 * `Intake/Show`), et CLAUDE.md les désigne comme un même point de contrôle : trois divergences
 * de suite sont nées d'une règle posée sur un seul des trois. Le déclenchement vit donc ici, et
 * chaque écran n'apporte que sa façon de ranger ce qu'il sauvegarde — le brouillon serveur
 * existant pour la création, le stockage local pour les deux autres.
 *
 * ⚠️ **Rien n'est jamais restauré tout seul.** `useBrouillonLocal` *propose* la reprise, il ne
 * l'applique pas. Un questionnaire est un instantané qui alimente des actes déjà produits :
 * réappliquer en silence une saisie vieille de trois jours par-dessus des valeurs corrigées
 * depuis serait exactement le genre de défaut muet que ce dépôt chasse. L'utilisateur voit la
 * date, et choisit.
 */

/** Comparaison par la valeur sérialisée : les états sont des objets recréés à chaque frappe. */
function empreinte(valeur) {
    try {
        return JSON.stringify(valeur);
    } catch {
        // Valeur non sérialisable (un `File`, une référence circulaire) : on ne peut ni la
        // comparer ni la sauvegarder. Mieux vaut ne rien faire que sauvegarder à chaque rendu.
        return null;
    }
}

/**
 * Appelle `enregistrer()` quand `valeur` a cessé de changer depuis `delai` ms.
 *
 * Ne déclenche **pas** au montage : ouvrir un formulaire ne doit pas écrire un brouillon de ce
 * qu'on vient d'y lire. Le premier enregistrement suit la première modification réelle.
 *
 * @param {object}   o
 * @param {*}        o.valeur       l'état à surveiller
 * @param {Function} o.enregistrer  appelé avec la valeur courante ; peut être asynchrone
 * @param {boolean} [o.actif]       false suspend la surveillance (modal fermé, type non choisi…)
 * @param {number}  [o.delai]       défaut 3000 ms
 * @returns {{ enregistreA: Date|null, enregistrementEnCours: boolean, enregistrerMaintenant: Function }}
 */
export function useEnregistrementAutomatique({ valeur, enregistrer, actif = true, delai = 3000 }) {
    const [enregistreA, setEnregistreA] = useState(null);
    const [enregistrementEnCours, setEnregistrementEnCours] = useState(false);

    // Refs : la fonction d'enregistrement est recréée à chaque rendu par les écrans appelants,
    // et la mettre en dépendance relancerait le minuteur sans fin.
    const enregistrerRef = useRef(enregistrer);
    enregistrerRef.current = enregistrer;

    const derniereEmpreinte = useRef(null);
    const minuteur = useRef(null);

    const lancer = useCallback(async (valeurCourante) => {
        setEnregistrementEnCours(true);
        try {
            await enregistrerRef.current(valeurCourante);
            setEnregistreA(new Date());
        } catch {
            // Un brouillon qui échoue ne doit rien interrompre : la saisie continue, et la
            // prochaine modification retentera. L'écran appelant reste libre de le signaler.
        } finally {
            setEnregistrementEnCours(false);
        }
    }, []);

    const empreinteCourante = empreinte(valeur);

    useEffect(() => {
        if (!actif || empreinteCourante === null) return undefined;

        // Première observation : on mémorise sans enregistrer.
        if (derniereEmpreinte.current === null) {
            derniereEmpreinte.current = empreinteCourante;

            return undefined;
        }

        if (derniereEmpreinte.current === empreinteCourante) return undefined;

        derniereEmpreinte.current = empreinteCourante;
        clearTimeout(minuteur.current);
        minuteur.current = setTimeout(() => lancer(valeur), delai);

        return () => clearTimeout(minuteur.current);
    }, [actif, empreinteCourante, delai, lancer, valeur]);

    // `actif` repasse à false (modal fermé) : on oublie l'empreinte, pour que la prochaine
    // ouverture reparte d'une première observation et n'enregistre pas ce qu'elle vient de lire.
    useEffect(() => {
        if (!actif) {
            derniereEmpreinte.current = null;
            clearTimeout(minuteur.current);
        }
    }, [actif]);

    const enregistrerMaintenant = useCallback(() => {
        clearTimeout(minuteur.current);

        return lancer(valeur);
    }, [lancer, valeur]);

    return { enregistreA, enregistrementEnCours, enregistrerMaintenant };
}

const PREFIXE = 'ayelema.brouillon.';

/** Lecture tolérante : stockage refusé (navigation privée), quota plein, contenu illisible. */
function lire(cle) {
    try {
        const brut = window.localStorage.getItem(PREFIXE + cle);
        if (!brut) return null;

        const { valeur, a } = JSON.parse(brut);

        return valeur === undefined ? null : { valeur, a: a ? new Date(a) : null };
    } catch {
        return null;
    }
}

/**
 * Brouillon **local** d'un formulaire : ce que `Dossiers/Create` fait côté serveur, pour les
 * écrans qui n'ont pas de brouillon serveur.
 *
 * Volontairement local et non serveur pour le formulaire public : un lien d'intake n'est
 * authentifié que par son jeton, et lui faire créer des enregistrements à chaque frappe
 * ouvrirait une surface d'abus que rien n'oblige à ouvrir. La contrepartie est assumée — le
 * brouillon ne suit pas d'un appareil à l'autre.
 *
 * @param {object}  o
 * @param {string}  o.cle     identifiant stable du formulaire (jeton d'intake, id de dossier…)
 * @param {*}       o.valeur  l'état à conserver
 * @param {boolean} [o.actif]
 * @param {number}  [o.delai]
 * @returns {{ brouillon: {valeur: *, a: Date|null}|null, reprendre: Function, oublier: Function, enregistreA: Date|null }}
 *          `brouillon` est ce qui existait **à l'ouverture** : à proposer, jamais à appliquer.
 *          Tant qu'il n'est pas `null`, **rien n'est écrit** — `reprendre()` rend son contenu et
 *          relance l'enregistrement, `oublier()` l'efface et le relance aussi.
 */
export function useBrouillonLocal({ cle, valeur, actif = true, delai = 2000 }) {
    // ⚠️ La lecture initiale ne dépend **pas** d'`actif`. `actif` ne gouverne que l'écriture —
    // « n'enregistre pas encore ». L'y mêler rendait le brouillon invisible là où la condition
    // d'écriture n'est vraie qu'après coup : dans l'assistant de création, `actif` vaut
    // `!!typeActe`, donc faux au montage, et le bandeau de reprise ne s'affichait jamais — la
    // saisie était bien conservée, mais rien ne la proposait (constaté à l'écran le 2026-12-02).
    const [brouillon, setBrouillon] = useState(() => (cle ? lire(cle) : null));

    // Relu quand `actif` **redevient** vrai, et seulement là.
    //
    // ⚠️ Un modal n'est pas démonté quand on le ferme : `Dialog` le garde en vie avec
    // `open={false}`. Lire au seul montage suffisait pour le formulaire public, qui est une
    // page rechargée — mais dans le modal du questionnaire, fermer puis rouvrir ne reproposait
    // jamais la saisie, alors qu'elle était bien dans le stockage. Constaté à l'écran le
    // 2026-11-30 : le pied affichait « Saisie conservée (17:41) » à la réouverture, preuve que
    // le composant n'avait pas été démonté, pendant qu'aucun bandeau ne la proposait.
    //
    // Relire en continu serait pire : on se reproposerait ce qu'on vient d'écrire.
    const etaitActif = useRef(actif);
    useEffect(() => {
        if (actif && !etaitActif.current) {
            setBrouillon(cle ? lire(cle) : null);
        }
        etaitActif.current = actif;
    }, [actif, cle]);

    const ecrire = useCallback((v) => {
        try {
            window.localStorage.setItem(PREFIXE + cle, JSON.stringify({ valeur: v, a: Date.now() }));
        } catch {
            // Quota, mode privé, stockage bloqué : la saisie n'en dépend pas.
        }
    }, [cle]);

    // ⚠️ **On n'écrit pas tant qu'une reprise attend une réponse.**
    //
    // Sans cela, rouvrir un formulaire détruit le brouillon qu'il vient de proposer : les
    // valeurs du serveur s'écrivent par-dessus dans la seconde qui suit, et le bouton
    // « Reprendre » ne restaure plus que ce qui est déjà à l'écran. Constaté le 2026-11-30 sur
    // le modal du questionnaire — le bandeau s'affichait, la reprise ne ramenait rien, et le
    // stockage contenait la valeur du serveur. Le brouillon n'est donc remis à jour qu'une fois
    // `reprendre()` ou `oublier()` appelé.
    const { enregistreA } = useEnregistrementAutomatique({
        valeur,
        enregistrer: ecrire,
        actif: actif && !!cle && brouillon === null,
        delai,
    });

    /** Le contenu du brouillon, et la reprise des enregistrements. */
    const reprendre = useCallback(() => {
        const valeurReprise = brouillon?.valeur;
        setBrouillon(null);

        return valeurReprise;
    }, [brouillon]);

    const oublier = useCallback(() => {
        try {
            window.localStorage.removeItem(PREFIXE + cle);
        } catch {
            // Idem.
        }
        // Et en mémoire : sans cela, un écran qui ne tiendrait pas son propre « écarté »
        // reproposerait la reprise d'un brouillon qui n'existe plus.
        setBrouillon(null);
    }, [cle]);

    return { brouillon, reprendre, oublier, enregistreA };
}

/** « enregistré à 14:32 » — même formulation que le brouillon serveur de `Dossiers/Create`. */
export function heureCourte(date) {
    return date ? date.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) : null;
}

/** « le 28/11 à 14:32 » — pour une reprise, où le jour compte autant que l'heure. */
export function dateEtHeure(date) {
    return date
        ? `le ${date.toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit' })} à ${heureCourte(date)}`
        : null;
}
