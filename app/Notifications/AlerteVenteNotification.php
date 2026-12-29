<?php

namespace App\Notifications;

use App\Models\Dossier;
use App\Notifications\Concerns\CanauxNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AlerteVenteNotification extends Notification
{
    use CanauxNotification;

    /** @param array{cle: string, texte: string} $alerte voir {@see \App\Support\AlertesVente} */
    public function __construct(public Dossier $dossier, public array $alerte) {}

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Rappel — Dossier {$this->dossier->reference}")
            ->greeting("Bonjour {$notifiable->name},")
            ->line("Dossier « {$this->dossier->objet} » ({$this->dossier->reference}).")
            ->line($this->alerte['texte'])
            ->action('Consulter le dossier', url("/dossiers/{$this->dossier->reference}"));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type'    => 'alerte_vente',
            'dossier' => $this->dossier->reference,
            'cle'     => $this->alerte['cle'],
            'href'    => "/dossiers/{$this->dossier->reference}",
            'message' => "{$this->dossier->reference} — {$this->alerte['texte']}",
        ];
    }
}
