<?php

namespace App\Enums;

/**
 * Une facture de dossier est la **principale** (calculée sur les barèmes, régénérable tant
 * qu'elle est proforma) ou une **complémentaire**, établie après coup pour un montant que
 * l'organisme seul connaît.
 *
 * ⚠️ **Plus aucune n'est établie depuis le 2026-12-17.** Elle avait été introduite le 2026-11-23
 * pour les droits d'enregistrement, connus au seul retour des Impôts — une lecture de la réponse
 * de l'étude, qui n'avait pas demandé de facture séparée. Le montant liquidé met désormais à jour
 * la ligne de la note principale (`FacturationService::appliquerMontantDuRetour`). Le cas reste
 * déclaré pour la colonne `nature` et l'affichage ; mesuré le 2026-12-17 : aucune en base.
 */
enum NatureFacture: string
{
    case Principale     = 'principale';
    case Complementaire = 'complementaire';

    public function label(): string
    {
        return match ($this) {
            self::Principale     => 'Facture principale',
            self::Complementaire => 'Facture complémentaire',
        };
    }
}
