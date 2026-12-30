<?php

namespace App\Support;

use App\Models\Dossier;
use App\Models\Partie;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Une date de signature par signataire, pour les trois ventes (module Vente, lot 5).
 *
 * `dossiers.date_signature_client` reste ce que tout le reste lit (échéances, date de l'acte, liste
 * des dossiers) : c'est la date du **dernier** signataire, vide tant qu'il en manque un.
 *
 * Un dossier signé avant ce lot n'a que cette date commune : elle vaut alors pour chacun.
 */
final class SignaturesVente
{
    /**
     * Qui signe : le vendeur et l'acquéreur, ou la personne qui les représente. Un mandataire de
     * deux parties ne signe qu'une fois.
     *
     * @return Collection<int, Partie>
     */
    public static function signataires(Dossier $dossier): Collection
    {
        if (! DocumentsVente::concerne($dossier->typeActe?->code)) {
            return collect();
        }
        $parties = $dossier->parties->keyBy('id');

        // Les vendeurs d'abord, comme dans l'acte.
        $ordre = array_flip(['vendeur', 'co_vendeur', 'acheteur', 'co_acheteur']);

        // Une succession vend par son administrateur : les autres héritiers ont signé au conseil de famille.
        $cotes = $dossier->parties->whereIn('role', array_keys($ordre))->sortBy(fn (Partie $p) => [$ordre[$p->role], $p->id]);
        if (SuccessionVente::concerne($dossier->typeActe->code, $dossier->questionnaire?->donnees ?? [])) {
            $cotes = SuccessionVente::vendeurs($dossier)->concat($cotes);
        }

        return $cotes
            ->map(fn (Partie $p) => $parties->get($p->represente_par_partie_id) ?? $p)
            ->unique('id')->values();
    }

    /** @return array<int, array{id: int, nom: string, qualite: string, date: ?string}> */
    public static function pourEcran(Dossier $dossier): array
    {
        $signataires = self::signataires($dossier);
        $commune = self::dateCommune($dossier, $signataires);

        return $signataires->map(fn (Partie $p) => [
            'id'      => $p->id,
            'nom'     => $p->nom,
            'qualite' => self::qualite($dossier, $p),
            'date'    => ($p->date_signature ?? $commune)?->toDateString(),
        ])->all();
    }

    /** @return array<int, string> noms de ceux qui n'ont pas signé */
    public static function manquants(Dossier $dossier): array
    {
        return array_column(array_filter(self::pourEcran($dossier), fn (array $s) => $s['date'] === null), 'nom');
    }

    /** @param array<int, ?string> $dates identifiant de la partie ⇒ date ISO, `null` pour la retirer */
    public static function enregistrer(Dossier $dossier, array $dates): void
    {
        $signataires = self::signataires($dossier);
        // La date commune d'un ancien dossier est d'abord écrite sur chacun : corriger une personne
        // ferait sinon disparaître celle des autres.
        $commune = self::dateCommune($dossier, $signataires);

        foreach ($signataires as $partie) {
            $date = array_key_exists($partie->id, $dates) ? $dates[$partie->id] : ($partie->date_signature ?? $commune);
            $partie->update(['date_signature' => $date]);
        }
        self::synchroniser($dossier);
    }

    /** À rejouer quand les parties changent : un vendeur ajouté doit signer à son tour. */
    public static function synchroniser(Dossier $dossier): void
    {
        $dossier->load('parties');
        $signataires = self::signataires($dossier);
        if ($signataires->isEmpty() || self::dateCommune($dossier, $signataires) !== null) {
            return;
        }
        $dates = $signataires->pluck('date_signature');
        $dossier->update(['date_signature_client' => $dates->contains(null) ? null : $dates->max()]);
    }

    /** @param Collection<int, Partie> $signataires */
    private static function dateCommune(Dossier $dossier, Collection $signataires): ?Carbon
    {
        return $signataires->every(fn (Partie $p) => $p->date_signature === null) ? $dossier->date_signature_client : null;
    }

    private static function qualite(Dossier $dossier, Partie $signataire): string
    {
        $libelles = ['vendeur' => 'Vendeur', 'co_vendeur' => 'Vendeur', 'acheteur' => 'Acquéreur', 'co_acheteur' => 'Acquéreur',
            SuccessionVente::ROLE => 'Vendeur, administrateur de la succession'];
        $representes = $dossier->parties->where('represente_par_partie_id', $signataire->id)->pluck('nom')->implode(', ');

        return implode(' · ', array_filter([
            $libelles[$signataire->role] ?? null,
            $representes !== '' ? "Signe pour {$representes}" : null,
        ])) ?: 'Signataire';
    }
}
