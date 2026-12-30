// Téléchargement d'un fichier servi par l'application, **avec vérification de ce qui arrive**.
//
// ⚠️ **Le défaut que ce module supprime.** Le bouton de la note de frais était un `<a href download>`
// nu. Quand la réponse n'était pas le fichier attendu — page d'erreur serveur, redirection parce que
// la session avait expiré — le navigateur l'enregistrait **quand même**, sous le nom du dernier
// segment de l'URL : l'étude se retrouvait avec un « telecharger.htm » inexploitable, sans le
// moindre message. Un échec déguisé en succès est le pire des deux.
//
// Ici la réponse est lue, son type vérifié, et un échec **se dit**.
//
// ⚠️ **Le second défaut, corrigé le 2026-12-10 : l'attente était muette.**
// Le `fetch` est asynchrone et rien ne bougeait à l'écran pendant qu'il travaillait. Sur la note de
// frais, dont le rendu prenait neuf secondes (voir `App\Support\LogoDocument`), l'étude cliquait,
// ne voyait rien, et recliquait — lançant un second rendu aussi long que le premier. Huit boutons
// répartis dans cinq écrans appellent cette fonction : le témoin est donc **ici**, pas dans les
// boutons, sinon sept d'entre eux l'auraient attendu longtemps.
//
// Le témoin ne paraît qu'au-delà de `DELAI_TEMOIN` : un téléchargement rapide ne doit pas faire
// clignoter un message, ce qui est plus pénible que pas de message du tout.

import { signalerSessionExpiree } from '@/lib/sessionExpiree';
import { toast } from '@/lib/toast';

/** Le serveur a-t-il renvoyé une page web là où un fichier était attendu ? */
function estUnePageWeb(reponse) {
    const type = reponse.headers.get('Content-Type') ?? '';

    return type.includes('text/html');
}

/** Nom proposé par le serveur (`Content-Disposition`), à défaut celui fourni par l'appelant. */
function nomDepuisEntete(reponse, nomParDefaut) {
    const disposition = reponse.headers.get('Content-Disposition') ?? '';
    const trouve = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition);

    return trouve ? decodeURIComponent(trouve[1]) : nomParDefaut;
}

/**
 * Télécharge `url` et le remet à l'utilisateur, ou explique pourquoi ce n'est pas possible.
 *
 * `credentials: 'same-origin'` : le cookie de session doit accompagner la requête, sans quoi on
 * reçoit précisément la redirection de connexion qui produisait le fichier `.htm`.
 *
 * @param {string} url
 * @param {?string} nomParDefaut employé si le serveur ne nomme pas le fichier
 */
/** Délai au-delà duquel l'attente mérite d'être signalée, en millisecondes. */
const DELAI_TEMOIN = 400;

/** Les URL en cours de téléchargement, pour ignorer un second clic sur le même bouton. */
const enCours = new Set();

export async function telechargerFichier(url, nomParDefaut = null) {
    // Un second clic pendant l'attente ne doit pas lancer un second rendu : c'est précisément ce
    // que faisait l'étude quand rien ne lui répondait.
    if (enCours.has(url)) {
        return false;
    }

    enCours.add(url);

    let temoin = null;
    const minuterie = setTimeout(() => {
        temoin = toast.info('Préparation du fichier…', { duration: 60000 });
    }, DELAI_TEMOIN);

    const terminer = () => {
        clearTimeout(minuterie);
        if (temoin !== null) toast.dismiss(temoin);
        enCours.delete(url);
    };

    try {
        const reponse = await fetch(url, {
            credentials: 'same-origin',
            headers: { Accept: 'application/pdf,application/octet-stream,*/*' },
        });

        // Un téléchargement est un GET : sans session, il est redirigé vers l'écran de connexion.
        const versConnexion = reponse.redirected && new URL(reponse.url).pathname === '/login';

        if (versConnexion || reponse.status === 419 || reponse.status === 401) {
            signalerSessionExpiree();

            return false;
        }

        if (!reponse.ok) {
            toast.error(
                `Le fichier n'a pas pu être produit (erreur ${reponse.status}).`,
            );

            return false;
        }

        // C'est **ce contrôle** qui manquait : sans lui, la page HTML était enregistrée telle quelle.
        if (estUnePageWeb(reponse)) {
            toast.error(
                "Le serveur a renvoyé une page web au lieu du fichier. Rien n'a été enregistré — "
                + 'signalez-le si cela se reproduit.',
            );

            return false;
        }

        const blob = await reponse.blob();
        const lien = document.createElement('a');
        const objet = URL.createObjectURL(blob);

        lien.href = objet;
        lien.download = nomDepuisEntete(reponse, nomParDefaut ?? 'document');
        document.body.appendChild(lien);
        lien.click();
        lien.remove();

        // Sans révocation, le blob reste en mémoire jusqu'au rechargement de la page.
        URL.revokeObjectURL(objet);

        return true;
    } catch {
        toast.error('Le téléchargement a échoué — vérifiez votre connexion.');

        return false;
    } finally {
        // `finally` et non une ligne avant chaque `return` : il y en a cinq, et l'un d'eux aurait
        // fini par être oublié — le témoin serait alors resté à l'écran une minute.
        terminer();
    }
}
