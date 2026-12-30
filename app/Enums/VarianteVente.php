<?php

namespace App\Enums;

use App\Contracts\VarianteTypeActe;
use App\Support\SuccessionVente;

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

    /** Des héritiers vendent (2026-12-30) : les ventes d'immeuble seulement. */
    case HeritiersPersonne = 'heritiers_personne';
    case HeritiersSociete  = 'heritiers_societe';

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
            self::HeritiersPersonne => 'Vendeurs héritiers, acheteur personne',
            self::HeritiersSociete  => 'Vendeurs héritiers, acheteur société',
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
        $vendeur = SuccessionVente::vendeurEstUneSuccession($donnees) ? 'heritiers' : $cote(self::CLE_VENDEUR);

        return [self::from($vendeur . '_' . $cote(self::CLE_ACQUEREUR))];
    }

    public function vendeurHeritiers(): bool
    {
        return match ($this) {
            self::HeritiersPersonne, self::HeritiersSociete => true,
            self::PersonnePersonne, self::PersonneSociete, self::SocietePersonne, self::SocieteSociete => false,
        };
    }

    /** @return array<int, self> celles dont l'étude a fourni les modèles le 2026-12-28 */
    public static function ordinaires(): array
    {
        return array_values(array_filter(self::cases(), fn (self $v) => ! $v->vendeurHeritiers()));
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
