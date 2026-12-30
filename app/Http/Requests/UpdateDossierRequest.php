<?php

namespace App\Http\Requests;

use App\Enums\RoleUtilisateur;
use App\Rules\UtilisateurPossedeRole;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDossierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('dossier')) ?? false;
    }

    /**
     * Informations générales du dossier uniquement.
     *
     * Deux blocs en ont été retirés le 2026-08-04 :
     *
     * - `date_signature_client` / `date_signature_notaire` — acceptés en
     *   `sometimes|nullable` sans aucun contrôle d'étape, ils étaient renseignables dès
     *   l'Édition (avant toute certification) et **effaçables** par le formaliste une fois
     *   le dossier passé en Formalités. Ils relèvent désormais de
     *   `DossierController::enregistrerSignatures()`, restreint à l'étape Signature.
     *
     * - `donnees` — le questionnaire vit dans la table `questionnaires`, pas sur
     *   `dossiers`, et n'est pas dans `Dossier::$fillable` : ces règles n'écrivaient donc
     *   rien. Les laisser laissait croire que cette route pouvait modifier le
     *   questionnaire, alors que c'est le rôle de `updateQuestionnaire()`.
     */
    public function rules(): array
    {
        // Objet figé après l'Édition (voir DossierPolicy::modifierObjet) : refusé **bruyamment**
        // plutôt qu'écarté en silence, pour qu'un formulaire qui l'enverrait encore se voie.
        $objetOuvert = $this->user()?->can('modifierObjet', $this->route('dossier')) ?? false;

        return [
            'objet'           => $objetOuvert ? ['sometimes', 'string', 'min:10', 'max:500'] : ['prohibited'],
            // La valeur ne se saisit plus (2026-11-18) : l'assiette se déduit du questionnaire
            // (FacturationService::assiette). Refusée à toute étape plutôt qu'ignorée.
            'valeur'          => ['prohibited'],
            // Le client du dossier se corrige à toute étape, comme l'échéance : c'est une
            // donnée de suivi, pas une donnée de l'acte — la changer ne touche à aucune partie
            // ni à aucun acte déjà produit.
            'client_principal_id' => ['sometimes', 'nullable', 'integer', 'exists:clients,id'],
            'echeance'        => ['sometimes', 'nullable', 'date'],
            'urgent'          => ['sometimes', 'boolean'],
            // Marquer un essai reste possible à toute étape ; redevenir réel, non, une fois numéroté.
            'est_test'        => ['sometimes', 'boolean', function ($attribut, $valeur, $refus) {
                $dossier = $this->route('dossier');
                if ($dossier->est_test && ! filter_var($valeur, FILTER_VALIDATE_BOOLEAN) && $dossier->estNumerote()) {
                    $refus('Ce dossier de test a déjà reçu des numéros « TEST » : il ne peut plus devenir un dossier réel.');
                }
            }],
            'notes'           => ['sometimes', 'nullable', 'string', 'max:2000'],
            'notaire_id'      => ['sometimes', 'nullable', 'integer', 'exists:users,id', new UtilisateurPossedeRole(RoleUtilisateur::Notaire)],
            'reviseur_id'     => ['sometimes', 'nullable', 'integer', 'exists:users,id', new UtilisateurPossedeRole(RoleUtilisateur::Reviseur)],
            'formaliste_id'   => ['sometimes', 'nullable', 'integer', 'exists:users,id', new UtilisateurPossedeRole(RoleUtilisateur::Formaliste)],
        ];
    }
}
