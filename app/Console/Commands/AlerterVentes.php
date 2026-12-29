<?php

namespace App\Console\Commands;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
use App\Notifications\AlerteVenteNotification;
use App\Services\NotificationService;
use App\Support\AlertesVente;
use App\Support\DocumentsVente;
use Illuminate\Console\Command;

/** Rappels des ventes en cours (module Vente, lot 5) — ce qu'ils disent est dans {@see AlertesVente}. */
class AlerterVentes extends Command
{
    protected $signature = 'ayelema:alerter-ventes';

    protected $description = 'Rappelle les échéances des ventes : enregistrement, pièces expirées, préavis, solde du prix';

    /** Comme les liquidations : un même rappel chaque jour finirait par ne plus être lu. */
    private const FENETRE_ANTI_DOUBLON_JOURS = 7;

    public function handle(NotificationService $notifications): int
    {
        $envois = 0;
        $dossiers = Dossier::with(['typeActe', 'questionnaire', 'parties.client', 'formalites', 'versementsPrix', 'factures'])
            ->whereHas('typeActe', fn ($q) => $q->whereIn('code', DocumentsVente::TYPES_ACTES))
            ->where('etape', '!=', EtapeDossier::Cloture)->whereNull('non_abouti_at')
            ->get();

        foreach ($dossiers as $dossier) {
            foreach (array_filter(AlertesVente::pour($dossier), fn (array $a) => $a['notifier']) as $alerte) {
                $destinataires = $dossier->ayantsDroit()->reject(fn ($u) => $u->notifications()
                    ->where('type', AlerteVenteNotification::class)
                    ->where('created_at', '>=', now()->subDays(self::FENETRE_ANTI_DOUBLON_JOURS))
                    ->whereJsonContains('data->dossier', $dossier->reference)
                    ->whereJsonContains('data->cle', $alerte['cle'])
                    ->exists());
                $notifications->envoyer($destinataires, new AlerteVenteNotification($dossier, $alerte));
                $envois += $destinataires->count();
            }
        }

        $this->info("{$dossiers->count()} vente(s) suivie(s) — {$envois} notification(s) envoyée(s).");

        return self::SUCCESS;
    }
}
