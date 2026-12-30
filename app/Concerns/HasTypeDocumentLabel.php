<?php

namespace App\Concerns;

trait HasTypeDocumentLabel
{
    /**
     * Types de document d'un modèle — **seule référence** du projet.
     *
     * Cette liste était écrite en dur trois fois : la règle de validation de
     * `ModeleActeController::store()`, celle de `update()`, et le `match` des libellés ci-dessous.
     * Résultat constaté le 2026-08-11 : les quatre slugs de la modification statutaire
     * (`acte_cession`, `pv_modification`, `statuts_maj`, `declaration_rccm`) avaient été ajoutés au
     * seeder mais **oubliés dans les deux règles** — charger ou modifier un modèle de modification
     * partait donc en 422, et l'étude ne pouvait pas fournir son gabarit de procès-verbal.
     *
     * Une seule table : ajouter un type de document ne doit plus se faire à trois endroits.
     */
    public const TYPES_DOCUMENT = [
        'acte_principal'   => 'Acte principal',
        // ⚠️ **Les statuts ont leur type depuis le 2026-12-08**, à la demande de l'étude : ils
        // étaient rangés sous `acte_principal`, qui couvre aussi un acte de vente, un bail, une
        // procuration et un procès-verbal de dissolution. Impossible, dès lors, de désigner « le
        // statut » — ce qu'exige le comptage des pages timbrées, qui additionne les pages des
        // statuts et de la DNSV (voir App\Services\CompteurPagesActes).
        //
        // `statuts_maj` existait déjà pour la modification : les deux se répondent, l'un pour la
        // constitution, l'autre pour les statuts refaits.
        'statuts'          => 'Statuts',
        'page_garde'       => 'Page de garde',
        'attestation'      => 'Attestation',
        'declaration'      => 'Déclaration',
        'dnsv'             => 'DNSV',
        'insertion'        => 'Insertion au JORG',
        'rccm'             => 'RCCM',
        // SA (2026-12-11, D9 du plan `docs/kit-modeles/10`) : la liste notariée des souscripteurs,
        // annexe de la DNS. Un type propre plutôt qu'`annexe` : l'écran Modèles la nomme, et elle
        // n'est **pas** timbrée (`CompteurPagesActes` : l'étude a dit « statuts + DNSV »).
        'liste_souscripteurs' => 'Liste des souscripteurs',
        // Actes secondaires de la SA (2026-12-18, D9 du plan `docs/kit-modeles/10`, gabarits de
        // `docs/ACTES/SA_BALISES/`). Types propres et non `annexe` / `pv_modification` : ce dernier
        // sert les modifications statutaires (`TypeModificationStatutaire::documentsRequis()`), et
        // l'y ranger ferait compter un PV de constitution parmi les pièces d'une modification.
        // **Aucun n'est timbré** : `CompteurPagesActes` ne compte que les types qu'il nomme.
        'bulletin'         => 'Bulletin de souscription',
        'feuille_presence' => 'Feuille de présence',
        'pv_constitutif'   => "PV d'assemblée générale constitutive",
        'pv_ca'            => "PV du conseil d'administration",
        // Acte de dépôt au rang des minutes des statuts sous seing privé et des PV d'une SAU avec
        // Conseil d'Administration (2026-12-22, décision #193). Non timbré tant que l'étude n'a pas
        // dit ce qu'elle compte (question 8 du plan 11).
        'depot_actes'      => 'Acte de dépôt',
        // Le PV par lequel la société mère ouvre une succursale (2026-12-24, décision #202) : ni une
        // assemblée constitutive, ni une modification statutaire. Non timbré, comme l'acte de dépôt.
        'pv_succursale'    => "PV d'ouverture de succursale",
        // Modification statutaire (CR de juillet 2026, règle 9) — voir
        // App\Enums\TypeModificationStatutaire::documentsRequis().
        'acte_cession'     => 'Acte de cession de parts',
        'pv_modification'  => "Procès-verbal de l'assemblée",
        'statuts_maj'      => 'Statuts mis à jour',
        'declaration_rccm' => 'Déclaration de modification RCCM',
        'decision_societe_mere' => 'Décision de la société mère',
        // Vente (module Vente, lot 2) : des documents que l'on choisit dossier par dossier, d'où un
        // type chacun — `App\Support\DocumentsVente` les présélectionne par ce type.
        'procuration'            => 'Procuration',
        'pv_societe'             => "Procès-verbal autorisant l'achat",
        'pv_conseil_famille'     => 'Procès-verbal de conseil de famille',
        'preavis'                => 'Lettre de préavis',
        'notification_locataire' => 'Notification au locataire',
        'engagement_liberation'  => 'Engagement de libérer les lieux',
        'quittance'              => 'Quittance',
        'note_frais'       => 'Note de frais',
        'bordereau'        => 'Bordereau / Tableau',
        'annexe'           => 'Annexe',
        'procedure'        => 'Procédure',
        'lettre'           => 'Lettre / Transmission',
        'recepisse'        => 'Récépissé',
    ];

    /**
     * Colonne portant le slug du type de document.
     *
     * Une méthode et non une propriété : PHP refuse qu'une classe redéclare une propriété de trait
     * avec une valeur par défaut différente (« definition differs and is considered incompatible »).
     *
     * `ModeleActe` et `ModeleCourrier` la nomment `type_document` ; `DocumentFichier` la nomme
     * `categorie` — héritage de l'unification GED du 2026-07-24, où un document produit et une pièce
     * justificative ont été réunis dans la même table. Un modèle qui diffère surcharge cette
     * propriété, plutôt que de redéclarer le vocabulaire de son côté.
     */
    protected function champTypeDocument(): string
    {
        return 'type_document';
    }

    public function typeDocumentLabel(): string
    {
        $slug = $this->{$this->champTypeDocument()} ?? null;

        // Repli sur le slug lui-même et non sur une chaîne vide : un type non répertorié doit rester
        // lisible à l'écran — c'est ce qui a permis de repérer que `statuts_maj` manquait aux tables
        // recopiées côté frontend.
        return self::TYPES_DOCUMENT[$slug] ?? ($slug ?? '—');
    }

    /** Règle de validation `in:` correspondante. */
    public static function reglesTypeDocument(): string
    {
        return 'in:' . implode(',', array_keys(self::TYPES_DOCUMENT));
    }

    /** @return array<int, array{value: string, label: string}> pour les listes déroulantes. */
    public static function typesDocumentOptions(): array
    {
        return collect(self::TYPES_DOCUMENT)
            ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
            ->values()
            ->all();
    }
}
