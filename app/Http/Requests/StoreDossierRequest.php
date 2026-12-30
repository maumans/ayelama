<?php

namespace App\Http\Requests;

use App\Enums\CategorieActe;
use App\Enums\FormeTitreRepresentation;
use App\Enums\MotifRepresentation;
use App\Enums\RoleUtilisateur;
use App\Rules\UtilisateurPossedeRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDossierRequest extends FormRequest
{
    /** Exigé dès la création, et non plus découvert en quittant l'Initialisation. */
    public const CERTIFICATEUR_REQUIS = 'Le certificateur est obligatoire.';

    public const CLIENT_REQUIS = "Indiquez qui est le client de l'étude : le vendeur, l'acquéreur ou un tiers.";

    /** Faut-il demander qui est le client de l'étude pour ce type d'acte ? */
    public static function demandeLeClient(mixed $typeActeId): bool
    {
        return \App\Models\TypeActe::whereKey($typeActeId)->first()?->categorie === CategorieActe::Vente;
    }

    public function authorize(): bool
    {
        return $this->user()?->can('create', \App\Models\Dossier::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'type_acte_id'  => ['required', 'integer', 'exists:types_actes,id'],
            // Société du registre sur laquelle porte le dossier — renseignée pour une
            // modification ou une dissolution (fiche choisie), créée après coup pour une
            // constitution (voir DossierController::creerDossier).
            'societe_id'    => ['nullable', 'integer', 'exists:societes,id'],
            // Qui commande le dossier, quand ce n'est aucune des parties à l'acte. Donnée du
            // dossier et non de l'acte : pas de rôle, pas de pièces, pas de balise. Sans elle,
            // `clientPrincipalLabel()` continue de deviner d'après les rôles.
            //
            // Obligatoire pour une **vente** (2026-12-29) : l'acte oppose deux parties, et deviner
            // prenait toujours l'acquéreur. Ailleurs, le repli désigne la bonne personne.
            'client_principal_id' => [
                Rule::requiredIf(fn () => self::demandeLeClient($this->input('type_acte_id'))),
                'nullable', 'integer', 'exists:clients,id',
            ],
            'objet'         => ['required', 'string', 'min:10', 'max:500'],
            // Plus saisie : l'assiette se déduit du questionnaire (FacturationService::assiette).
            'valeur'        => ['prohibited'],
            'echeance'      => ['nullable', 'date', 'after:today'],
            'urgent'        => ['boolean'],
            'est_test'      => ['boolean'],
            'notes'         => ['nullable', 'string', 'max:2000'],
            'reviseur_id'   => ['required', 'integer', 'exists:users,id', new UtilisateurPossedeRole(RoleUtilisateur::Reviseur)],
            'notaire_id'    => ['required', 'integer', 'exists:users,id', new UtilisateurPossedeRole(RoleUtilisateur::Notaire)],
            'formaliste_id' => ['nullable', 'integer', 'exists:users,id', new UtilisateurPossedeRole(RoleUtilisateur::Formaliste)],
            'donnees'       => ['nullable', 'array'],
            // Brouillon dont ce dossier est l'aboutissement : ses pièces déjà
            // téléversées sont reprises, puis le brouillon est supprimé.
            'brouillon_id'  => ['nullable', 'integer', 'exists:dossier_brouillons,id'],
            ...self::partiesRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'type_acte_id.required'  => 'Le type d\'acte est obligatoire.',
            'type_acte_id.exists'    => 'Le type d\'acte sélectionné n\'existe pas.',
            'objet.required'         => 'L\'objet du dossier est obligatoire.',
            'objet.min'              => 'L\'objet doit contenir au moins 10 caractères.',
            'notaire_id.required'    => 'Le notaire en charge est obligatoire.',
            'reviseur_id.required'   => self::CERTIFICATEUR_REQUIS,
            'client_principal_id.required' => self::CLIENT_REQUIS,
            'echeance.after'         => 'L\'échéance doit être une date future.',
            ...self::partiesMessages(),
        ];
    }

    /**
     * Messages du tableau `parties`, partagés comme `partiesRules()` l'est.
     *
     * **Pourquoi ils existent.** Un refus de représentation revenait à l'étude sous la forme
     * « Le champ parties.2.representation_motif est obligatoire quand parties.2.represente_par_cle
     * est présent » — l'index du tableau, le nom de la colonne, et rien qui dise quoi faire. Le
     * clerc qui l'a vu le 2026-11-27 ne pouvait pas savoir qu'il s'agissait du troisième associé,
     * ni que « À quel titre » était le champ à remplir.
     *
     * Le blocage en amont (branche `repeatable` de `blocantsEtape.js`) fait que ce message ne
     * devrait plus se voir depuis un formulaire à jour. Il reste la dernière ligne pour un
     * brouillon restauré, un payload forgé ou un écran en retard : un refus illisible finit en
     * appel téléphonique.
     *
     * Déclarés ici et non dans chaque appelant : `partiesRules()` a trois appelants, et le
     * commentaire de `DossierController::updateQuestionnaire()` dit déjà pourquoi une recopie
     * divergerait.
     *
     * @return array<string, string>
     */
    public static function partiesMessages(): array
    {
        return [
            'parties.*.nom.required_with' => 'Chaque personne du dossier doit porter un nom.',
            'parties.*.representation_motif.required_with' =>
                'Dites à quel titre le mandataire représente cette personne — le champ « À quel titre » '
                . "de sa carte : procuration, représentation légale, ou représentant légal d'une personne morale.",
            'parties.*.representation_motif.enum' =>
                "Le titre de représentation choisi n'est pas reconnu.",
            'parties.*.cle_locale.distinct' =>
                'Deux personnes portent la même clé de représentation dans cet envoi.',
        ];
    }

    /**
     * Règles de validation du tableau `parties`, réutilisées par
     * DossierController::updateQuestionnaire() pour la synchronisation des
     * Partie à l'édition du questionnaire.
     */
    public static function partiesRules(): array
    {
        return [
            'parties'              => ['nullable', 'array'],
            'parties.*.nom'        => ['required_with:parties', 'string', 'max:200'],
            // Liste blanche depuis le 2026-11-26 — voir Partie::rolesConnus().
            'parties.*.role'       => ['required_with:parties', 'string', Rule::in(\App\Models\Partie::rolesConnus())],
            'parties.*.partie_id'  => ['nullable', 'integer'],
            'parties.*.type_personne' => ['nullable', 'in:physique,morale'],
            'parties.*.client_id'  => ['nullable', 'integer', 'exists:clients,id', self::societeAttendue()],
            // Emplacement de la partie dans le questionnaire. Émis par le frontend depuis
            // l'origine (partiesPayload.js) et `$fillable` sur le modèle — mais **absent de
            // ces règles**, donc écarté par `validated()` sur lequel travaillent store() et
            // updateQuestionnaire(). Résultat mesuré le 2026-09-24 : les trois colonnes
            // étaient NULL sur les 36 parties en base, `estProjetable()` toujours faux, et
            // tout ClientProjectionService dormant depuis le 2026-08-03 — la décision #33
            // (« la fiche client est la source de vérité de l'identité ») sans effet.
            // Bornes reprises de add_donnees_mapping_to_parties_table.
            'parties.*.donnees_prefixe' => ['nullable', 'string', 'max:30'],
            'parties.*.donnees_bloc'    => ['nullable', 'string', 'max:60'],
            'parties.*.donnees_index'   => ['nullable', 'integer', 'min:0', 'max:65535'],
            'parties.*.cni'        => ['nullable', 'string', 'max:50'],
            'parties.*.telephone'  => ['nullable', 'string', 'max:20'],
            'parties.*.adresse'    => ['nullable', 'string', 'max:500'],
            'parties.*.email'      => ['nullable', 'email', 'max:200'],
            'parties.*.pieces'     => ['nullable', 'array'],
            'parties.*.pieces.*'   => ['file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,doc,docx'],
            // Pièces déjà téléversées dans un brouillon : transmises par catégorie
            // sous forme de clés vers l'état du brouillon, pas de fichiers.
            // { categorie: "brouillons/12/xyz.pdf" }
            'parties.*.pieces_brouillon'   => ['nullable', 'array'],
            'parties.*.pieces_brouillon.*' => ['string', 'max:255'],

            // ── Représentation ───────────────────────────────────────────────
            // Le représentant n'a pas d'id à la création : le lien passe donc par une clé
            // locale, propre à cette soumission, que le serveur résout en seconde passe.
            // **Toujours** par la clé, même en édition où l'id existe : deux chemins de
            // résolution seraient deux branches de validation, et une divergence garantie.
            'parties.*.cle_locale'         => ['nullable', 'string', 'max:64', 'distinct'],
            'parties.*.represente_par_cle' => ['nullable', 'string', 'max:64'],
            'parties.*.representation_motif' => [
                'nullable',
                Rule::enum(MotifRepresentation::class),
                // Déclarer un représentant sans dire pourquoi laisserait l'acte sans clause
                // d'habilitation, et les pièces du titre non réclamées.
                'required_with:parties.*.represente_par_cle',
            ],
            'parties.*.representation_qualite'        => ['nullable', 'string', 'max:100'],
            'parties.*.representation_titre_forme'    => ['nullable', Rule::enum(FormeTitreRepresentation::class)],
            // ⚠️ ISO, et non JJ/MM/AAAA : c'est une **colonne castée**, et le contrat de
            // resources/js/lib/dates.js est formel — « poster du français vers une colonne
            // castée est le défaut à ne pas refaire : PHP y lit un mois/jour américain, et
            // 01/04/1985 devient le 4 janvier sans la moindre erreur ». Le format français
            // reste celui de `donnees`, où la projection réécrit cette date.
            'parties.*.representation_titre_date'     => ['nullable', 'date'],
            'parties.*.representation_titre_autorite' => ['nullable', 'string', 'max:200'],
            'parties.*.representation_titre_reference' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** Une société mère ou une banque ne se désigne pas par la fiche d'une personne. */
    private static function societeAttendue(): \Closure
    {
        return function (string $attribut, mixed $valeur, \Closure $refuser): void {
            $role = request()->input(preg_replace('/client_id$/', 'role', $attribut));

            if (in_array($role, \App\Models\Partie::ROLES_SOCIETE, true)
                && \App\Models\Client::whereKey($valeur)->where('type', 'physique')->exists()) {
                $refuser('Ce rôle est tenu par une société : désignez la fiche d’une société, pas celle d’une personne.');
            }
        };
    }

    /**
     * Cohérence des liens de représentation à l'intérieur d'un même payload.
     *
     * Ce que `partiesRules()` ne peut pas exprimer, parce qu'il faut voir le tableau entier.
     * Refuse **bruyamment**, en 422 : une clé inconnue résolue en `null` produirait un dossier
     * où une partie se déclare représentée par personne — un acte annonçant « ici représenté
     * par » suivi de rien.
     *
     * Extraite en méthode statique parce que trois appelants partagent `partiesRules()` :
     * StoreDossierRequest, DossierController::updateQuestionnaire() et
     * DemandeController::convertir(). Une closure recopiée trois fois divergerait.
     */
    public static function validerRepresentations(\Illuminate\Validation\Validator $validator): void
    {
        $parties = $validator->getData()['parties'] ?? [];
        if (! is_array($parties)) {
            return;
        }

        $cles = [];
        foreach ($parties as $i => $partie) {
            if (is_array($partie) && filled($partie['cle_locale'] ?? null)) {
                $cles[$partie['cle_locale']] = $i;
            }
        }

        foreach ($parties as $i => $partie) {
            $cible = is_array($partie) ? ($partie['represente_par_cle'] ?? null) : null;
            if (blank($cible)) {
                continue;
            }

            if (! array_key_exists($cible, $cles)) {
                $validator->errors()->add(
                    "parties.{$i}.represente_par_cle",
                    'Le représentant désigné ne figure pas dans les personnes du dossier.',
                );
                continue;
            }

            if (($partie['cle_locale'] ?? null) === $cible) {
                $validator->errors()->add(
                    "parties.{$i}.represente_par_cle",
                    'Une personne ne peut pas se représenter elle-même.',
                );
                continue;
            }

            /*
             * ⚠️ **La même personne sous deux clés** — défaut constaté le 2026-12-10.
             *
             * Le contrôle ci-dessus compare des **clés locales**. Or le mandataire est une partie
             * à part entière, avec sa clé propre : un associé désigné comme son propre
             * représentant produit deux parties distinctes qui pointent la **même fiche client**.
             * Les clés diffèrent, le contrôle passait, et l'acte sortait avec « M. X, représenté
             * par M. X ».
             *
             * L'écran l'empêche désormais aussi (`interditsPourRepresentant`, appliqué aux deux
             * chemins du sélecteur), mais un contrôle d'écran n'est pas un contrôle : ce qui
             * arrive ici peut venir d'ailleurs.
             *
             * Comparaison sur `client_id` seulement : deux parties sans fiche ne sont pas
             * comparables sur leur nom — deux homonymes existent, et refuser sur un nom identique
             * serait inventer une contrainte que l'étude n'a pas posée.
             */
            $ficheRepresente = $partie['client_id'] ?? null;
            $ficheMandataire = $parties[$cles[$cible]]['client_id'] ?? null;

            if (filled($ficheRepresente) && (int) $ficheRepresente === (int) $ficheMandataire) {
                $validator->errors()->add(
                    "parties.{$i}.represente_par_cle",
                    'Une personne ne peut pas se représenter elle-même : la fiche désignée comme '
                    . 'représentant est celle de la personne représentée.',
                );
                continue;
            }

            // Chaîne de représentation : le mandataire est lui-même représenté. Hors périmètre
            // arbitré, et refusé explicitement plutôt que laissé produire une comparution
            // récursive — « représenté par X, lui-même représenté par Y » — dans un acte
            // authentique.
            if (filled($parties[$cles[$cible]]['represente_par_cle'] ?? null)) {
                $validator->errors()->add(
                    "parties.{$i}.represente_par_cle",
                    'Le représentant désigné est lui-même représenté : une substitution de mandat '
                    . "n'est pas gérée. Désignez une personne qui comparaît en personne.",
                );
            }
        }
    }

    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(fn ($v) => self::validerRepresentations($v));
    }
}
