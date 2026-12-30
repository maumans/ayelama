<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'role' => \App\Http\Middleware\RoleMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /**
         * ⚠️ Ce prédicat **remplace** l'heuristique par défaut de Laravel (`expectsJson()`), il ne
         * s'y ajoute pas. Réduit au seul `api/*` — préfixe qu'aucune route du projet n'utilise —
         * il rendait **toute** erreur de validation en redirection HTML, y compris pour les appels
         * XHR.
         *
         * Conséquence constatée le 2026-08-12 : les modales en axios (nouveau client, nouvelle
         * société, dépôt de pièce) recevaient un 302 suivi d'une page HTML au lieu d'une 422 avec
         * ses `errors`. Leur branche `status === 422` était du code mort, aucune erreur de champ ne
         * s'affichait jamais, et le HTML reçu était même interprété comme une session expirée.
         *
         * `expectsJson()` est donc rétabli, et `api/*` conservé pour un futur préfixe d'API qui
         * répondrait en JSON sans que le client le demande explicitement.
         */
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        /**
         * Enregistrer après l'expiration de la session (2026-12-30).
         *
         * `auth` passe avant le middleware d'Inertia : son 302 n'est donc jamais converti en 303, et
         * le navigateur, qui garde la méthode d'un PATCH sur un 302, demandait `PATCH /login` — page
         * 405. En POST la redirection aboutissait, mais l'écran de connexion remplaçait la saisie.
         *
         * Un enregistrement Inertia reçoit donc un 401 sans redirection : la page reste en place et
         * `lib/sessionExpiree.js` propose de se reconnecter dans un autre onglet. La déconnexion
         * n'a rien à préserver, elle mène à l'écran de connexion comme un formulaire ordinaire.
         */
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->isMethodSafe() || $request->expectsJson()) {
                return null;
            }

            if ($request->header('X-Inertia') && ! $request->routeIs('logout')) {
                return response()->json(['message' => 'Votre session a expiré.'], 401);
            }

            return redirect()->guest($e->redirectTo($request) ?? route('login'))->setStatusCode(303);
        });
    })->create();
