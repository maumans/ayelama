<?php

namespace App\Enums;

use App\Contracts\VarianteTypeActe;

/**
 * D'où vient le procès-verbal qui décide l'ouverture d'une succursale — variante de `SOC-SUC`
 * (décision #202, 2026-12-24).
 *
 * Notes de l'étude : « PV : Client : charger ; Notaire : à produire, voir modèle ». Établi par
 * l'étude, le PV est un acte du dossier ; fourni par le client, c'est une **pièce** de la société
 * mère. Tous les autres actes sont communs aux deux cas.
 *
 * Les libellés sont ceux de `ORIGINES_PV_SUCCURSALE` (questionnaires.js), gardés par `SuccursaleTest`.
 */
enum VarianteSuccursale: string implements VarianteTypeActe
{
    use \App\Concerns\LitSaVariante;

    case PvEtude  = 'pv_etude';
    case PvClient = 'pv_client';

    public const CLE = 'pv.origine';

    public function valeur(): string
    {
        return $this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::PvEtude  => "Établi par l'étude",
            self::PvClient => 'Fourni par le client',
        };
    }

    /** @return array<int, string> */
    public static function clesQuestionnaire(): array
    {
        return [self::CLE];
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

    /** `null` : les actes d'une succursale sont ceux des modèles rattachés, rien ne les énumère ailleurs. */
    public function documentsReference(): ?array
    {
        return null;
    }
}
