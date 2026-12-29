<?php

namespace App\Enums;

use App\Contracts\VarianteTypeActe;

/**
 * Qui vend, qui achète — variante des ventes d'immeuble, avec ou sans titre foncier, et de biens
 * meubles (module Vente ; le titre foncier depuis le 2026-12-29).
 *
 * L'étude a fourni quatre rédactions du même acte : la comparution d'une société n'est pas celle
 * d'une personne. La variante se déduit de **deux** réponses, d'où `depuisQuestionnaire()`.
 *
 * Sans réponse, la partie est une **personne** : c'est la règle du formulaire (« Nature » est
 * facultative, voir `physiqueParDefaut`), et celle des dossiers créés avant ce champ.
 */
enum VarianteVente: string implements VarianteTypeActe
{
    case PersonnePersonne = 'personne_personne';
    case PersonneSociete  = 'personne_societe';
    case SocietePersonne  = 'societe_personne';
    case SocieteSociete   = 'societe_societe';

    public const CLE_VENDEUR   = 'pp.type_personne';
    public const CLE_ACQUEREUR = 'acq.type_personne';

    public function valeur(): string
    {
        return $this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::PersonnePersonne => 'Vendeur personne, acheteur personne',
            self::PersonneSociete  => 'Vendeur personne, acheteur société',
            self::SocietePersonne  => 'Vendeur société, acheteur personne',
            self::SocieteSociete   => 'Vendeur société, acheteur société',
        };
    }

    /** @return array<int, string> */
    public static function clesQuestionnaire(): array
    {
        return [self::CLE_VENDEUR, self::CLE_ACQUEREUR];
    }

    /** @return array<int, self> toujours un élément */
    public static function depuisQuestionnaire(array $donnees): array
    {
        $cote = fn (string $cle) => self::estSociete($donnees[$cle] ?? null) ? 'societe' : 'personne';

        return [self::from($cote(self::CLE_VENDEUR) . '_' . $cote(self::CLE_ACQUEREUR))];
    }

    public static function estSociete(mixed $nature): bool
    {
        return is_string($nature) && trim($nature) === 'Personne morale';
    }

    /** Depuis une valeur technique ou un libellé — la nature d'une seule partie n'en désigne aucune. */
    public static function depuisDonnees(mixed $valeur): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $cas) => in_array($valeur, [$cas->value, $cas->label()], true),
        ));
    }

    /** `null` : les actes d'une vente sont ceux des modèles rattachés et des documents choisis. */
    public function documentsReference(): ?array
    {
        return null;
    }
}
