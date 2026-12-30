import { router } from '@inertiajs/react';
import axios from 'axios';

/**
 * Session expirée pendant une saisie (2026-12-30).
 *
 * Le serveur répond 401 sans rediriger (`bootstrap/app.php`) : la page reste ouverte avec ce qui y
 * est tapé, et la fenêtre `SessionExpiree` propose de se reconnecter dans un autre onglet.
 *
 * Réservé aux pages ouvertes par un utilisateur connecté : le client qui remplit le formulaire
 * public n'a pas de compte, lui proposer de se reconnecter n'aurait pas de sens.
 */
const EVENEMENT = 'ayelema:session-expiree';
const estExpiree = (statut) => statut === 401 || statut === 419;

let connecte = false;

export function signalerSessionExpiree() {
    // Ce jeton est celui de l'ancienne session. Sans lui, axios prend le cookie XSRF-TOKEN, que la
    // reconnexion dans l'autre onglet aura renouvelé.
    delete axios.defaults.headers.common['X-CSRF-TOKEN'];
    window.dispatchEvent(new Event(EVENEMENT));
}

export function ecouterSessionExpiree(rappel) {
    window.addEventListener(EVENEMENT, rappel);

    return () => window.removeEventListener(EVENEMENT, rappel);
}

export function surveillerSession(pageInitiale) {
    const retenir = (page) => { connecte = Boolean(page?.props?.auth?.user); };

    retenir(pageInitiale);
    router.on('navigate', (event) => retenir(event.detail.page));

    // Enregistrements Inertia : sans `preventDefault`, Inertia afficherait la réponse brute.
    router.on('invalid', (event) => {
        if (!connecte || !estExpiree(event.detail.response.status)) return;

        event.preventDefault();
        signalerSessionExpiree();
    });

    // Fenêtres et brouillons qui enregistrent en axios.
    axios.interceptors.response.use(undefined, (erreur) => {
        if (connecte && estExpiree(erreur.response?.status)) signalerSessionExpiree();

        return Promise.reject(erreur);
    });
}
