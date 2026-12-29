<?php

namespace App\Http\Controllers;

use App\Enums\MoyenPaiement;
use App\Models\DocumentFichier;
use App\Models\DocumentVersion;
use App\Models\Dossier;
use App\Models\JournalActivite;
use App\Models\VersementPrix;
use App\Services\ActesGeneratorService;
use App\Support\FormatNombre;
use App\Support\SuiviPrixVente;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Ce qui se suit d'une vente après la rédaction (module Vente, lot 5) : les versements du prix, la
 * libération des lieux, les numéros du dépôt à la Conservation foncière.
 */
class SuiviVenteController extends Controller
{
    public function __construct(private ActesGeneratorService $generateur) {}

    public function enregistrerVersement(Request $request, Dossier $dossier)
    {
        $this->authorize('gererPrixVente', $dossier);

        $versement = $dossier->versementsPrix()->create([...$this->valider($request, $dossier), 'enregistre_par_id' => $request->user()->id]);
        $this->journaliser($dossier, 'Versement du prix enregistré', $versement);

        return back()->with('success', 'Versement enregistré.');
    }

    public function corrigerVersement(Request $request, VersementPrix $versement)
    {
        $dossier = $versement->dossier;
        $this->authorize('gererPrixVente', $dossier);

        $versement->update($this->valider($request, $dossier, $versement));
        $this->journaliser($dossier, 'Versement du prix corrigé', $versement);

        return $this->retour('Versement corrigé.', $versement->quittance);
    }

    public function supprimerVersement(VersementPrix $versement)
    {
        $dossier = $versement->dossier;
        $this->authorize('gererPrixVente', $dossier);

        // La quittance dirait alors un versement qui n'existe plus.
        if ($quittance = $versement->quittance) {
            throw ValidationException::withMessages(['versement' => $quittance->numero_etude || $quittance->est_signe_cachete
                ? "« {$quittance->nom} » constate ce versement et porte un numéro ou une signature : corrigez le versement au lieu de le supprimer."
                : "« {$quittance->nom} » constate ce versement : supprimez d'abord la quittance."]);
        }
        $this->journaliser($dossier, 'Versement du prix supprimé', $versement);
        $versement->delete();

        return back()->with('success', 'Versement supprimé.');
    }

    public function constaterLiberation(Request $request, Dossier $dossier)
    {
        $this->authorize('gererPrixVente', $dossier);
        abort_unless(SuiviPrixVente::liberationAttendue($dossier), 404);

        $data = $request->validate(
            ['liberation_constatee_le' => ['present', 'nullable', 'date', 'before_or_equal:today']],
            ['*.before_or_equal' => 'La libération des lieux se constate une fois faite : la date ne peut pas être dans le futur.'],
        );
        $dossier->update($data);
        JournalActivite::enregistrer($dossier, $dossier->liberation_constatee_le
            ? 'Libération des lieux constatée le ' . $dossier->liberation_constatee_le->format('d/m/Y')
            : 'Constat de libération des lieux retiré', 'modification', $data);

        return back()->with('success', 'Libération des lieux enregistrée.');
    }

    public function enregistrerDepot(Request $request, Dossier $dossier)
    {
        $this->authorize('gererFormalites', $dossier);
        abort_unless($dossier->typeActe?->code === 'VTE-IMM', 404);

        $data = $request->validate([
            'bordereau_numero' => ['nullable', 'string', 'max:60'],
            'registre_numero'  => ['nullable', 'string', 'max:60'],
            'registre_date'    => ['nullable', 'date', 'before_or_equal:today'],
        ], ['registre_date.before_or_equal' => 'La date du registre des dépôts ne peut pas être dans le futur.']);

        $dossier->update($data);
        JournalActivite::enregistrer($dossier, 'Bordereau et registre des dépôts renseignés', 'formalite', $data);

        return $this->retour('Numéros enregistrés.', $dossier->documents()->where('categorie', 'bordereau')->first());
    }

    /** @return array<string, mixed> */
    private function valider(Request $request, Dossier $dossier, ?VersementPrix $corrige = null): array
    {
        $data = $request->validate([
            'nature'         => ['required', Rule::in(VersementPrix::NATURES)],
            'montant'        => ['required', 'numeric', 'min:1'],
            'date_versement' => ['required', 'date', 'before_or_equal:today'],
            'moyen'          => ['nullable', Rule::enum(MoyenPaiement::class)],
            'cheque_numero'  => ['nullable', 'string', 'max:60'],
            'banque'         => ['nullable', 'string', 'max:100'],
            'beneficiaire'   => ['nullable', 'string', 'max:255'],
            'notes'          => ['nullable', 'string', 'max:1000'],
        ], ['date_versement.before_or_equal' => 'Un versement se constate une fois reçu : la date ne peut pas être dans le futur.']);

        // Le numéro d'un chèque remplacé par un virement ne doit pas rester dans la quittance.
        if (($data['moyen'] ?? null) !== MoyenPaiement::Cheque->value) {
            $data['cheque_numero'] = null;
        }

        $reste = SuiviPrixVente::reste($dossier);
        if ($reste !== null) {
            $possible = $reste + (float) $corrige?->montant;
            if ((float) $data['montant'] > $possible) {
                throw ValidationException::withMessages(['montant' => sprintf(
                    'Ce montant dépasse ce qui reste à verser sur le prix de vente (%s GNF).', FormatNombre::milliers($possible),
                )]);
            }
        }

        return $data;
    }

    /** L'acte suit la donnée corrigée, sauf s'il est signé ou repris à la main : là, on le dit. */
    private function retour(string $message, ?DocumentFichier $acte)
    {
        if (! $acte) {
            return back()->with('success', $message);
        }
        $intact = ! $acte->est_signe_cachete
            && in_array($acte->versionActuelle?->source, ['genere', DocumentVersion::SOURCE_VIERGE], true);

        return $intact && $this->generateur->regenererDocument($acte)
            ? back()->with('success', "{$message} « {$acte->nom} » a été refait.")
            : back()->with('success', "{$message} « {$acte->nom} » n'a pas été modifié : corrigez-le à la main.");
    }

    private function journaliser(Dossier $dossier, string $quoi, VersementPrix $v): void
    {
        JournalActivite::enregistrer($dossier, sprintf(
            '%s : %s de %s GNF le %s', $quoi, mb_strtolower($v->nature), FormatNombre::milliers($v->montant), $v->date_versement->format('d/m/Y'),
        ), 'modification', ['versement_prix_id' => $v->id]);
    }
}
