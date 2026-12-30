<?php

namespace App\Support;

use App\Enums\EtapeDossier;
use App\Enums\StatutFormalite;
use App\Models\Dossier;
use App\Models\Formalite;
use App\Models\Partie;
use App\Models\Setting;
use Illuminate\Support\Carbon;

/**
 * Ce qu'une vente doit rappeler, sans jamais bloquer (module Vente, lot 5) : enregistrement de l'acte,
 * pièce d'identité expirée, fin de préavis, libération des lieux, solde à verser, facture impayée.
 *
 * Même liste pour l'écran du dossier et pour la commande quotidienne `ayelema:alerter-ventes`. Les
 * délais se règlent dans Paramètres > Ventes : ceux d'ici ne sont que les valeurs de départ.
 */
final class AlertesVente
{
    /** Valeurs de départ, données par le cahier des charges (30 jours) et choisie (7 jours). */
    public const DELAIS = [
        'vente_enregistrement_jours' => 30,
        'vente_alerte_avant_jours'   => 7,
    ];

    /** @return array<string, int> */
    public static function delais(): array
    {
        return collect(self::DELAIS)->map(fn (int $defaut, string $cle) => (int) Setting::get($cle, $defaut))->all();
    }

    /** @return array<int, array{cle: string, texte: string, notifier: bool}> */
    public static function pour(Dossier $dossier): array
    {
        if (! DocumentsVente::concerne($dossier->typeActe?->code) || $dossier->etape === EtapeDossier::Cloture || $dossier->non_abouti_at) {
            return [];
        }
        $delais = self::delais();

        return array_values(array_filter([
            self::enregistrement($dossier, $delais['vente_enregistrement_jours'], $delais['vente_alerte_avant_jours']),
            ...self::piecesExpirees($dossier),
            ...self::occupation($dossier, $delais['vente_alerte_avant_jours']),
            self::prix($dossier, $delais['vente_alerte_avant_jours']),
            self::facture($dossier),
            self::dateActe($dossier),
            self::provision($dossier),
            FacturationVente::ecart($dossier),
        ]));
    }

    private static function enregistrement(Dossier $dossier, int $delai, int $avant): ?array
    {
        $signature = $dossier->derniereSignature();
        if (! $signature) {
            return null;
        }
        $demarches = $dossier->formalites->filter(fn (Formalite $f) => $f->type_impot === 'droits_enregistrement');
        // Aucune démarche d'enregistrement au dossier une fois les formalités passées : rien à rappeler.
        $deposee = $demarches->contains(fn (Formalite $f) => $f->depose_at && $f->statut !== StatutFormalite::Rejete);
        if ($deposee || ($demarches->isEmpty() && $dossier->etape->ordre() > EtapeDossier::Formalites->ordre())) {
            return null;
        }

        return self::echeance('enregistrement', "Enregistrement de l'acte aux impôts", $signature->copy()->addDays($delai), $avant);
    }

    /** Utile jusqu'à la signature : après, la pièce qui a servi à l'acte est celle de ce jour-là. */
    private static function piecesExpirees(Dossier $dossier): array
    {
        if ($dossier->etape->ordre() > EtapeDossier::Signature->ordre()) {
            return [];
        }
        $donnees = $dossier->questionnaire?->donnees ?? [];

        return $dossier->parties->map(function (Partie $p) use ($donnees) {
            // La fiche fait foi ; à défaut, ce que le questionnaire dit de cette personne.
            $expire = $p->client
                ? $p->client->piece_expire_le
                : SuiviPrixVente::date($p->donnees_bloc
                    ? ($donnees[$p->donnees_bloc][$p->donnees_index]['piece_expire_le'] ?? null)
                    : ($donnees["{$p->donnees_prefixe}.piece_expire_le"] ?? null));

            return $expire && $expire->lt(today()) ? [
                'cle'      => "piece_{$p->id}",
                'texte'    => "Pièce d'identité de {$p->nom} expirée depuis le {$expire->format('d/m/Y')}.",
                'notifier' => true,
            ] : null;
        })->filter()->unique('texte')->values()->all();
    }

    private static function occupation(Dossier $dossier, int $avant): array
    {
        if (! SuiviPrixVente::liberationAttendue($dossier) || $dossier->liberation_constatee_le) {
            return [];
        }
        $donnees = $dossier->questionnaire?->donnees ?? [];
        $preavis = ($donnees[DocumentsVente::CLE_ISSUE] ?? null) === DocumentsVente::ISSUES['preavis']
            ? SuiviPrixVente::date($donnees['bien.preavis_fin'] ?? null) : null;
        $limite  = SuiviPrixVente::date($donnees['bien.liberation_date'] ?? null);

        return [
            $preavis ? self::echeance('preavis', 'Fin du préavis du locataire', $preavis, $avant) : null,
            $limite ? self::echeance('liberation', 'Libération des lieux', $limite, $avant) : null,
        ];
    }

    private static function prix(Dossier $dossier, int $avant): ?array
    {
        $reste = SuiviPrixVente::reste($dossier);
        if (! $reste) {
            return null;
        }
        $montant = FormatNombre::milliers($reste);
        $due     = collect(SuiviPrixVente::echeancier($dossier))->first(fn (array $e) => ! $e['couvert'] && $e['date'] !== null);

        if ($due && ($alerte = self::echeance('solde', "Prix de vente : {$montant} GNF restent à verser", Carbon::parse($due['date']), $avant))) {
            return $alerte;
        }
        // Sans suivi obligatoire ni versement saisi, on ignore si le prix a été réglé : ne rien affirmer.
        $suivi = SuiviPrixVente::obligatoire($dossier) || $dossier->versementsPrix->isNotEmpty();

        return $suivi && $dossier->derniereSignature()
            ? ['cle' => 'solde', 'texte' => "Prix de vente : {$montant} GNF restent à verser.", 'notifier' => false]
            : null;
    }

    /** L'acte prend la date de la dernière signature : le contrat déjà produit peut en porter une autre. */
    private static function dateActe(Dossier $dossier): ?array
    {
        $signature = $dossier->derniereSignature();
        $acte = SuiviPrixVente::date($dossier->questionnaire?->donnees[RedactionVente::CLE_DATE] ?? null);

        return $signature && $acte && ! $acte->isSameDay($signature) ? [
            'cle'      => 'date_acte',
            'texte'    => "Date de l'acte prévue le {$acte->format('d/m/Y')}, mais dernière signature le {$signature->format('d/m/Y')}. "
                . 'Vérifiez la date écrite dans le contrat signé.',
            'notifier' => false,
        ] : null;
    }

    /** Rien d'encaissé alors que l'on signe : l'étude avancerait les droits. À dire, pas à bloquer. */
    private static function provision(Dossier $dossier): ?array
    {
        $proche = in_array($dossier->etape, [EtapeDossier::Revision, EtapeDossier::Signature], true) && ! $dossier->derniereSignature();
        $factures = $dossier->factures->filter(fn ($f) => (float) $f->total_chiffres > 0);

        return $proche && $factures->isNotEmpty() && $factures->sum(fn ($f) => $f->totalPaye()) <= 0 ? [
            'cle'      => 'provision',
            'texte'    => "Aucune provision reçue avant la signature. La facture de l'étude s'élève à "
                . FormatNombre::milliers($factures->sum(fn ($f) => (float) $f->total_chiffres)) . ' GNF.'
                . ($factures->every(fn ($f) => $f->estProforma()) ? ' Émettez-la pour enregistrer un paiement.' : ''),
            'notifier' => false,
        ] : null;
    }

    /** L'archivage d'une vente n'attend plus la facture : au moins le dire avant d'archiver. */
    private static function facture(Dossier $dossier): ?array
    {
        return $dossier->etape === EtapeDossier::Expedition && ! $dossier->estSolde() ? [
            'cle'      => 'facture',
            'texte'    => sprintf("Facture de l'étude non soldée : %s GNF restent à encaisser. L'archivage reste possible.", FormatNombre::milliers($dossier->soldeRestant())),
            'notifier' => false,
        ] : null;
    }

    /** `null` tant que la date est plus loin que la fenêtre d'alerte. */
    private static function echeance(string $cle, string $quoi, Carbon $date, int $avant): ?array
    {
        $jours = (int) today()->diffInDays($date->copy()->startOfDay(), false);
        if ($jours > $avant) {
            return null;
        }

        return [
            'cle'      => $cle,
            'texte'    => $quoi . ($jours < 0 ? ' : date dépassée depuis le ' : ' : avant le ') . $date->format('d/m/Y') . '.',
            'notifier' => true,
        ];
    }
}
