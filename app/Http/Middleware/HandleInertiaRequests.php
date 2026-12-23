<?php

namespace App\Http\Middleware;

use App\Enums\RoleUtilisateur;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    private function loadApparence(): array
    {
        try {
            $defaults = [
                'office_nom'        => 'Maître Ayelama Bah',
                'office_sous_titre' => 'Notaire',
                'couleur_primaire'  => '#0F2D60',
                'couleur_accent'    => '#E8A520',
                'couleur_fond'      => '#F5F5F3',
                'logo_path'         => null,
                'logo_url'          => null,
            ];
            $settings = array_merge($defaults, Setting::all()->toArray());
            $settings['logo_url'] = $settings['logo_path']
                ? url('storage/' . $settings['logo_path'])
                : null;
            return $settings;
        } catch (\Throwable) {
            // Table pas encore créée (avant la migration)
            return [
                'office_nom'        => 'Maître Ayelama Bah',
                'office_sous_titre' => 'Notaire',
                'couleur_primaire'  => '#0F2D60',
                'couleur_accent'    => '#E8A520',
                'couleur_fond'      => '#F5F5F3',
                'logo_path'         => null,
                'logo_url'          => null,
            ];
        }
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        $urgentCount = 0;
        $revisionCount = 0;
        $factureImpayeCount = 0;
        $unreadNotificationsCount = 0;

        if ($user) {
            $urgentCount   = Dossier::visiblePar($user)->echeanceUrgente()->count();
            $revisionCount = Dossier::visiblePar($user)->enRevision()->count();
            $factureImpayeCount = Facture::with('paiements')
                ->aEncaisserOuEncaissees()
                ->whereHas('dossier', fn ($d) => $d->visiblePar($user))
                ->get()
                ->filter(fn ($f) => $f->soldeRestant() > 0)
                ->count();
            $unreadNotificationsCount = $user->unreadNotifications()->count();
        }

        return [
            ...parent::share($request),
            // Listes fermées servies par le serveur (2026-11-23) : l'écran n'en recopie aucune, il
            // n'y a donc pas de miroir JavaScript à tenir d'accord. Constantes, aucune requête.
            'referentiels' => [
                'moyensPaiement' => \App\Enums\MoyenPaiement::options(),
                'naturesLigne'   => \App\Enums\NatureLigne::options(),
            ],
            'auth' => [
                'user' => $user ? [
                    'id'         => $user->id,
                    'name'       => $user->name,
                    'email'      => $user->email,
                    'roles'      => $user->roleValues(),
                    'roleLabels' => $user->roleLabels(),
                    'initiales'  => $user->initiales,
                    'avatar'     => $user->avatar,
                    'actif'      => $user->actif,
                    'can'        => [
                        'creerDossier'    => $user->can('create', \App\Models\Dossier::class),
                        'reviser'         => $user->hasAnyRole(RoleUtilisateur::peuventReviser()),
                        'signer'          => $user->hasAnyRole(RoleUtilisateur::peuventSigner()),
                        'gererFormalites' => $user->hasAnyRole(RoleUtilisateur::peuventGererFormalites()),
                        'gererFacturation' => $user->hasAnyRole(RoleUtilisateur::peuventGererFacturation()),
                        'administrer'     => $user->hasRole(RoleUtilisateur::Administrateur),
                    ],
                ] : null,
            ],
            'notifications' => [
                'urgentCount'        => $urgentCount,
                'revisionCount'      => $revisionCount,
                'factureImpayeCount' => $factureImpayeCount,
                'unreadCount'        => $unreadNotificationsCount,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error'   => fn () => $request->session()->get('error'),
            ],
            'apparence' => fn () => $this->loadApparence(),
        ];
    }
}
