<?php

namespace App\Support;

use App\Models\Dossier;
use App\Models\VersementPrix;
use Illuminate\Support\Carbon;

/**
 * Le prix de vente et la libération des lieux : où l'on en est, et ce qui retient l'archivage
 * (module Vente, lot 5). Un seul calcul pour l'écran, les blocages et les alertes.
 *
 * Rien n'est exigé d'une vente ouverte avant le module (`pieces_vente_exigees`) : personne n'y a
 * enregistré de versement, elle ne pourrait plus être archivée. Rien non plus d'une vente de
 * meubles, dont le prix se règle souvent hors de l'étude : le suivi y est facultatif.
 */
final class SuiviPrixVente
{
    public static function prix(Dossier $dossier): ?float
    {
        $prix = VariantesRedaction::nombre($dossier->questionnaire?->donnees['bien.prix_vente_chiffres'] ?? null);

        return $prix !== null && $prix > 0 ? round($prix, 2) : null;
    }

    public static function verse(Dossier $dossier): float
    {
        return round((float) $dossier->versementsPrix->sum(fn (VersementPrix $v) => (float) $v->montant), 2);
    }

    /** `null` tant que le prix n'est pas saisi. */
    public static function reste(Dossier $dossier): ?float
    {
        $prix = self::prix($dossier);

        return $prix === null ? null : max(0, round($prix - self::verse($dossier), 2));
    }

    public static function obligatoire(Dossier $dossier): bool
    {
        return $dossier->pieces_vente_exigees && in_array($dossier->typeActe?->code, ['VTE-IMM', 'VTE-SAN'], true);
    }

    /** Le locataire reste quand « Le bail continue » : aucune libération n'est attendue. */
    public static function liberationAttendue(Dossier $dossier): bool
    {
        $donnees = $dossier->questionnaire?->donnees ?? [];

        return DocumentsVente::concerne($dossier->typeActe?->code)
            && filter_var($donnees[DocumentsVente::CLE_OCCUPE] ?? null, FILTER_VALIDATE_BOOLEAN)
            && ($donnees[DocumentsVente::CLE_ISSUE] ?? null) !== DocumentsVente::ISSUES['notification_locataire'];
    }

    /** @return array<int, array{cle: string, texte: string}> ce qui empêche d'archiver */
    public static function blocages(Dossier $dossier): array
    {
        if (! self::obligatoire($dossier)) {
            return [];
        }
        $reste = self::reste($dossier);

        return array_values(array_filter([
            $reste > 0 ? ['cle' => 'prix_vente', 'texte' => sprintf(
                'Prix de vente non soldé : %s GNF restent à verser au vendeur.', FormatNombre::milliers($reste),
            )] : null,
            self::liberationAttendue($dossier) && ! $dossier->liberation_constatee_le
                ? ['cle' => 'liberation', 'texte' => "Le bien était occupé : la libération des lieux n'est pas constatée."]
                : null,
        ]));
    }

    /**
     * Les versements prévus au questionnaire, avec ce que les versements reçus couvrent déjà. On compte
     * en cumul, dans l'ordre des lignes : le premier argent versé éteint la première échéance.
     *
     * @return array<int, array{nature: ?string, montant: float, date: ?string, condition: ?string, couvert: bool}>
     */
    public static function echeancier(Dossier $dossier): array
    {
        $lignes = $dossier->questionnaire?->donnees['echeancier'] ?? null;
        $verse  = self::verse($dossier);
        $cumul  = 0.0;
        $prevus = [];

        foreach (array_filter(is_array($lignes) ? $lignes : [], 'is_array') as $ligne) {
            $montant = VariantesRedaction::nombre($ligne['montant_chiffres'] ?? null) ?? 0.0;
            $cumul  += $montant;
            $prevus[] = [
                'nature'    => $ligne['nature'] ?? null,
                'montant'   => $montant,
                'date'      => self::date($ligne['date_limite'] ?? null)?->toDateString(),
                'condition' => $ligne['condition'] ?? null,
                'couvert'   => $verse >= round($cumul, 2),
            ];
        }

        return $prevus;
    }

    /** @return array<string, mixed>|null */
    public static function pourEcran(Dossier $dossier): ?array
    {
        if (! DocumentsVente::concerne($dossier->typeActe?->code)) {
            return null;
        }
        $donnees    = $dossier->questionnaire?->donnees ?? [];
        $quittances = DocumentsVente::quittances($dossier);

        return [
            'prix'         => self::prix($dossier),
            'verse'        => self::verse($dossier),
            'reste'        => self::reste($dossier),
            'obligatoire'  => self::obligatoire($dossier),
            'natures'      => VersementPrix::NATURES,
            'beneficiaire' => SuccessionVente::vendeurEstUneSuccession($donnees) ? (string) SuccessionVente::beneficiaire($donnees)
                : $dossier->parties->whereIn('role', ['vendeur', 'co_vendeur'])->sortBy('id')->pluck('nom')->implode(', '),
            'echeancier'   => self::echeancier($dossier),
            'versements'   => $dossier->versementsPrix->map(fn (VersementPrix $v) => [
                ...$v->versArray(),
                'modeles'       => self::modelesPour($v, $quittances),
                'avertissement' => self::avertissement($v, $quittances),
            ])->values()->all(),
            'liberation'   => [
                'attendue'  => self::liberationAttendue($dossier),
                'constatee' => $dossier->liberation_constatee_le?->toDateString(),
                'prevue'    => self::date($donnees['bien.liberation_date'] ?? $donnees['bien.preavis_fin'] ?? null)?->toDateString(),
            ],
        ];
    }

    /** Une date du questionnaire (« JJ/MM/AAAA »), ou `null`. */
    public static function date(mixed $valeur): ?Carbon
    {
        $valeur = DatesDonnees::normaliser(['date' => $valeur])['date'];

        return is_string($valeur) && preg_match('#^\d{2}/\d{2}/\d{4}$#', $valeur)
            ? Carbon::createFromFormat('d/m/Y', $valeur)->startOfDay() : null;
    }

    /**
     * Avec titre foncier l'étude a une quittance d'acompte et une de solde : proposer celle qui
     * convient. Les autres modèles ne disent rien dans leur nom et restent tous proposés.
     *
     * @param  array<int, array{id: int, nom: string}> $quittances
     * @return array<int, array{id: int, nom: string}>
     */
    private static function modelesPour(VersementPrix $versement, array $quittances): array
    {
        $exacts = array_values(array_filter($quittances, fn (array $q) => mb_stripos($q['nom'], $versement->nature) !== false));

        return $exacts ?: $quittances;
    }

    /** Ce que le texte de l'étude affirme et que ce versement contredit. */
    private static function avertissement(VersementPrix $versement, array $quittances): ?string
    {
        if ($quittances === []) {
            return null;
        }
        $parNature = collect($quittances)->contains(fn (array $q) => mb_stripos($q['nom'], $versement->nature) !== false);

        return match (true) {
            $parNature && $versement->moyen === null
                => 'Moyen de paiement non précisé : la quittance le laisse en pointillés.',
            $parNature && $versement->moyen !== \App\Enums\MoyenPaiement::Cheque && TextesQuittance::pour($versement->moyen->value) === null
                => "Aucun texte de quittance pour ce moyen de paiement ({$versement->moyen->label()}) : la quittance le laisse en pointillés. "
                    . "Texte à fournir par l'étude, dans Paramètres > Ventes.",
            default => null,
        };
    }
}
