<?php

namespace App\Enums;

use App\Contracts\VarianteTypeActe;

/**
 * Le mode d'administration d'une SAU, variante du type d'acte `SOC-SAU` (décision #193, 2026-12-22).
 *
 * Mesuré sur `docs/ACTES/SAU/` : les documents remis par l'étude décrivent **deux** circuits, pas
 * un. Avec un Conseil d'Administration, les statuts sont sous seing privé et déposés au rang des
 * minutes ; PCA et Directeur Général sont nommés par le conseil. Avec un Administrateur Général,
 * les statuts sont notariés et le nomment eux-mêmes. Les actes ne se recoupent presque pas : un
 * modèle se rattache donc à son mode, ou aux deux quand il ne dépend pas de lui (l'attestation).
 *
 * Sélection **unique**, comme {@see VarianteDissolution} : une société n'a qu'un mode.
 *
 * Les libellés sont ceux de `MODES_ADMINISTRATION_SAU` (questionnaires.js), gardés par
 * `ParitesVariantesSocieteTest`.
 */
enum VarianteSau: string implements VarianteTypeActe
{
    use \App\Concerns\LitSaVariante;

    case ConseilAdministration  = 'conseil_administration';
    case AdministrateurGeneral  = 'administrateur_general';

    public function valeur(): string
    {
        return $this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::ConseilAdministration => "Conseil d'Administration",
            self::AdministrateurGeneral => 'Administrateur Général',
        };
    }

    /** @return array<int, string> */
    public static function clesQuestionnaire(): array
    {
        return ['soc.mode_administration'];
    }

    /** @return array<int, self> zéro ou un élément */
    public static function depuisDonnees(mixed $valeur): array
    {
        foreach (is_array($valeur) ? $valeur : [$valeur] as $item) {
            foreach (self::cases() as $cas) {
                if (is_string($item) && in_array(trim($item), [$cas->value, $cas->label()], true)) {
                    return [$cas];
                }
            }
        }

        return [];
    }

    /**
     * `null` : aucune règle écrite de l'étude n'énumère les actes d'une SAU. Ceux dont le modèle
     * manque (statuts avec Conseil, procès-verbaux, insertion) sont des
     * marque-places inactifs, que `ActesGeneratorService::actesPrevus()` annonce « sans modèle ».
     */
    public function documentsReference(): ?array
    {
        return null;
    }
}
