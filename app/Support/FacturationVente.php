<?php

namespace App\Support;

use App\Models\Bareme;
use App\Models\Dossier;
use App\Models\Facture;
use App\Services\FacturationService;
use App\Services\FactureVenteService;

/** Ce que l'onglet Facturation d'une vente montre en plus des autres actes (module Vente, lot 6). */
final class FacturationVente
{
    /** @return array<string, mixed>|null */
    public static function pourEcran(Dossier $dossier): ?array
    {
        if (! DocumentsVente::concerne($dossier->typeActe?->code)) {
            return null;
        }
        $note = self::note($dossier);
        $plusValue = Bareme::where('type_acte_id', $dossier->type_acte_id)->where('cle', 'plus_value')->first();

        return [
            // Proposées sans être comptées : l'étude les ajoute d'un clic.
            'facultatives' => Bareme::where('type_acte_id', $dossier->type_acte_id)->actif()->where('facultatif', true)
                ->whereNotIn('id', $note?->lignes->pluck('bareme_id')->filter() ?? [])->orderBy('ordre')->get()
                ->map(fn (Bareme $b) => ['id' => $b->id, 'libelle' => $b->libelle, 'taux' => $b->tauxPour($dossier)])->all(),
            // Calcul indicatif : rien n'est ni enregistré ni facturé.
            'plusValue'  => $plusValue?->taux ? ['taux' => (float) $plusValue->taux, 'prix' => SuiviPrixVente::prix($dossier)] : null,
            'pdfEnEchec' => $note !== null && FactureVenteService::dernierPdfEnEchec($note),
        ];
    }

    /**
     * La proforma ne suit plus le questionnaire : le prix ou le cas de faveur a changé depuis. Elle
     * n'est pas refaite d'office — l'étude a pu la régler à la main —, mais l'écart se dit.
     */
    public static function ecart(Dossier $dossier): ?array
    {
        $note = self::note($dossier);
        if (! $note?->estProforma() || $note->lignes->isEmpty()) {
            return null;
        }
        $prix  = (float) app(FacturationService::class)->assiette($dossier);
        $ligne = $note->lignes->firstWhere('cle', 'enregistrement');
        $droits = $ligne?->taux !== null ? $ligne->bareme : null;
        // Un troisième taux est un choix de l'étude sur cette facture : on ne le conteste pas.
        $taux = $droits && in_array((float) $ligne->taux, [(float) $droits->taux, (float) $droits->taux_reduit], true)
            && (float) $ligne->taux !== $droits->tauxPour($dossier);
        $ecarts = array_filter([
            abs($prix - (float) $note->assiette_chiffres) >= 1 ? 'le prix de vente' : null,
            $taux ? "le taux des droits d'enregistrement" : null,
        ]);

        return $ecarts ? [
            'cle'      => 'facture_ecart',
            'texte'    => 'La facture proforma ne suit plus le questionnaire : ' . implode(' et ', $ecarts) . ' a changé. Cliquez sur « Recalculer » dans Facturation.',
            'notifier' => false,
        ] : null;
    }

    private static function note(Dossier $dossier): ?Facture
    {
        return $dossier->factures->reject(fn (Facture $f) => $f->estComplementaire())->sortByDesc('id')->first();
    }
}
