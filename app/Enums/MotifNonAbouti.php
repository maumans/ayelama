<?php

namespace App\Enums;

/**
 * Pourquoi un dossier n'a pas abouti (décision #199, 2026-12-23).
 *
 * Liste proposée par l'application, pas dictée par l'étude : elle sert à compter les causes. Elle est
 * déclarée ici seulement et servie à l'écran avec le dossier — aucun miroir JavaScript.
 */
enum MotifNonAbouti: string
{
    case ClientRenonce      = 'client_renonce';
    case DesaccordParties   = 'desaccord_parties';
    case PiecesNonFournies  = 'pieces_non_fournies';
    case DefautPaiement     = 'defaut_paiement';
    case RefusAdministratif = 'refus_administratif';
    case Autre              = 'autre';

    public function label(): string
    {
        return match ($this) {
            self::ClientRenonce      => 'Le client a renoncé',
            self::DesaccordParties   => 'Désaccord entre les parties',
            self::PiecesNonFournies  => 'Pièces jamais fournies',
            self::DefautPaiement     => 'Frais non réglés',
            self::RefusAdministratif => 'Refus de l\'administration',
            self::Autre              => 'Autre raison',
        };
    }

    /** @return list<array{valeur: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $c) => ['valeur' => $c->value, 'label' => $c->label()], self::cases());
    }
}
