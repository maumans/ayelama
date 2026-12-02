<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Client extends Model
{
    /**
     * Régimes matrimoniaux — **liste fermée**, et seule référence du projet.
     *
     * Le champ était en saisie libre, avec pour résultat mesuré en base **quatre orthographes pour
     * deux régimes** : « Communauté de biens », « Communaté de bien » (deux fautes), « Séparation »
     * et « Séparation de biens ». Les modèles Word substituant la valeur brute, la faute partait
     * telle quelle dans les actes authentiques.
     *
     * ⚠️ Ces quatre régimes sont le socle civiliste. Que tous soient praticables en Guinée, et
     * lequel s'applique à défaut de contrat de mariage, relèvent de l'étude : la liste est ici, à un
     * seul endroit, pour être corrigeable en une ligne — et non recopiée dans huit déclarations de
     * questionnaire comme avant.
     *
     * Miroir côté frontend : `REGIMES_MATRIMONIAUX` dans `resources/js/data/questionnaires.js`, que
     * les questionnaires étant statiques on ne peut pas alimenter depuis PHP. Un test compare les
     * deux listes, sans quoi un régime ajouté d'un seul côté serait sélectionnable et refusé.
     */
    public const REGIMES_MATRIMONIAUX = [
        'Communauté de biens',
        'Séparation de biens',
        'Communauté réduite aux acquêts',
        'Communauté universelle',
    ];

    /** Situations matrimoniales — déjà un `select` partout, mais dont les options étaient recopiées. */
    public const SITUATIONS_MATRIMONIALES = ['Célibataire', 'Marié(e)', 'Divorcé(e)', 'Veuf/Veuve'];

    protected $fillable = [
        'type', 'statut',
        // Personne physique
        // `prenom_nom` reste fillable sans être une colonne : le mutateur ci-dessous le
        // découpe en nom_famille/prenoms. Indispensable pour ne pas casser les appels
        // existants (intake public, imports, modèles Word) — voir la migration
        // separer_nom_famille_et_prenoms_sur_clients.
        'civilite', 'nom_famille', 'prenoms', 'prenom_nom', 'ne_a', 'date_naissance',
        'nationalite', 'piece_type', 'piece_numero',
        'piece_delivree_le', 'piece_delivree_a', 'piece_expire_le',
        'situation_matrimoniale', 'regime_matrimonial',
        // Personne morale
        'denomination', 'forme', 'rccm', 'representant_legal', 'representant_qualite',
        // Communs
        'demeurant_ville', 'quartier', 'commune', 'pays',
        'telephone', 'email', 'siege',
    ];

    /**
     * `prenom_nom` n'est plus une colonne : sans cet `$appends`, il disparaîtrait des
     * réponses JSON (autocomplétion du répertoire, retour de création de fiche) et des
     * props Inertia qui l'affichent encore.
     */
    protected $appends = ['prenom_nom'];

    protected function casts(): array
    {
        return [
            'date_naissance'     => 'date',
            'piece_delivree_le'  => 'date',
            'piece_expire_le'    => 'date',
            // Volontairement **hors `$fillable`** : ce témoin est posé par la migration de
            // reprise des dates inversées, et levé par ClientController::update() quand l'étude
            // a validé la fiche. Aucune requête ne doit pouvoir l'écrire.
            'dates_a_confirmer'  => 'array',
        ];
    }

    /**
     * Champs **hors fiche** : `$fillable` les accepte en écriture, mais ils n'ont pas de
     * champ dans la modale d'édition.
     *   - `statut` est géré par le workflow prospect/client, jamais saisi à la main ;
     *   - `prenom_nom` n'est pas une colonne — le mutateur le découpe en nom/prénoms, et
     *     le renvoyer dans le formulaire ferait deux sources pour la même donnée.
     */
    private const HORS_FICHE = ['statut', 'prenom_nom'];

    /**
     * La fiche **entière**, telle que la modale d'édition la réclame.
     *
     * Pourquoi cette méthode plutôt qu'un tableau écrit sur place : la projection des parties
     * de `Dossiers/Show` n'envoyait que neuf champs (identité d'affichage), et la modale
     * « Modifier la fiche » remplit tout ce qu'elle ne reçoit pas avec les valeurs **vides**
     * d'`EMPTY_CLIENT`. Ouvrir la fiche d'un associé depuis le dossier montrait donc des
     * champs vides — et l'enregistrer aurait effacé en base la naissance, le domicile, la
     * situation matrimoniale et l'e-mail, tous `nullable` côté validation. Mesuré le
     * 2026-12-02 : 17 des 26 champs de la modale manquaient.
     *
     * Toute page qui ouvre cette modale doit donc passer par ici. `ParitesFicheClientTest`
     * verrouille la correspondance avec `EMPTY_CLIENT`.
     *
     * @return array<string, mixed>
     */
    public function pourFiche(): array
    {
        $champs = array_values(array_diff($this->getFillable(), self::HORS_FICHE));

        return [
            'id' => $this->id,
            // Conservé en plus des champs de la fiche : les écrans affichent l'identité
            // par cet accesseur, et la modale ignore les clés qu'`EMPTY_CLIENT` ne porte pas.
            'prenom_nom' => $this->prenom_nom,
            ...$this->only($champs),
        ];
    }

    public function parties()
    {
        return $this->hasMany(Partie::class);
    }

    public function scopeProspects($query)
    {
        return $query->where('statut', 'prospect');
    }

    public function scopeClientsConfirmes($query)
    {
        return $query->where('statut', 'client');
    }

    public function estPersonnePhysique(): bool
    {
        return $this->type === 'physique';
    }

    /**
     * La pièce d'identité est-elle expirée ?
     *
     * **Avertissement, jamais blocage** (décision du 2026-08-12) : l'étude doit pouvoir consigner la
     * situation réelle du client — constater qu'une pièce est périmée fait partie du travail — puis
     * lui demander un renouvellement. La cohérence des dates entre elles, en revanche, est bloquante
     * (voir `ClientController::regles()`) : c'est une saisie impossible, pas un fait à consigner.
     */
    public function pieceExpiree(): bool
    {
        return $this->piece_expire_le !== null
            && $this->piece_expire_le->isPast();
    }

    /**
     * Ce qui mérite d'être signalé sur cette fiche sans en empêcher l'enregistrement.
     *
     * @return array<int, string>
     */
    public function avertissements(): array
    {
        $avertissements = [];

        if ($this->pieceExpiree()) {
            $avertissements[] = sprintf(
                "Pièce d'identité expirée depuis le %s — à renouveler avant signature.",
                $this->piece_expire_le->format('d/m/Y'),
            );
        }

        if ($this->dates_a_confirmer) {
            $avertissements[] = $this->messageDatesAConfirmer();
        }

        return $avertissements;
    }

    /** Libellés des colonnes reprises, tels qu'un clerc les lit sur la fiche. */
    private const LIBELLES_DATES = [
        'date_naissance'    => 'naissance',
        'piece_delivree_le' => 'délivrance de la pièce',
        'piece_expire_le'   => 'expiration de la pièce',
    ];

    /**
     * Deux modales postaient leurs dates en français vers une colonne castée : PHP y lisait un
     * mois/jour américain et `01/04/1985` devenait le 4 janvier. La migration
     * `corriger_dates_inversees_clients` a réinversé ces valeurs.
     *
     * Le mécanisme est certain, mais **une ligne prise isolément reste ambiguë** — « 04/01/1985 »
     * peut être un vrai 4 janvier. L'avertissement donne donc les deux lectures et invite au
     * recontrôle sur la pièce d'identité, plutôt que de présenter la valeur reprise comme sûre.
     *
     * Il disparaît au premier enregistrement de la fiche : ouvrir et valider, c'est confirmer.
     */
    private function messageDatesAConfirmer(): string
    {
        $details = [];

        foreach ((array) $this->dates_a_confirmer as $colonne => $lectures) {
            $retenu = $this->enFrancais($lectures['retenu'] ?? null);
            $avant  = $this->enFrancais($lectures['avant'] ?? null);

            if ($retenu === null) {
                continue;
            }

            $libelle   = self::LIBELLES_DATES[$colonne] ?? $colonne;
            $details[] = $avant === null
                ? "{$libelle} {$retenu}"
                : "{$libelle} {$retenu} (enregistrée {$avant})";
        }

        return 'Dates reprises automatiquement — jour et mois avaient été inversés à la saisie. '
            . "À recontrôler sur la pièce d'identité : " . implode(', ', $details)
            . '. Enregistrer la fiche lève cet avertissement.';
    }

    private function enFrancais(?string $iso): ?string
    {
        if (!$iso || !preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $iso, $p)) {
            return null;
        }

        return "{$p[3]}/{$p[2]}/{$p[1]}";
    }

    public function estProspect(): bool
    {
        return $this->statut === 'prospect';
    }

    public function estClient(): bool
    {
        return $this->statut === 'client';
    }

    public function nomComplet(): string
    {
        return $this->type === 'physique'
            ? trim(($this->civilite ? $this->civilite . ' ' : '') . $this->prenom_nom)
            : $this->denomination ?? '';
    }

    /**
     * Nom de famille en capitales — règle 4 du CR de juillet 2026.
     *
     * Exposé aux modèles Word via `${pp.nom_famille}`. Le **gras** exigé par la même règle
     * n'est pas programmable : PhpWord hérite du formatage du placeholder, c'est donc une
     * consigne de mise en page des modèles (voir dictionnaire_balises.md).
     */
    public function nomFamilleMajuscule(): string
    {
        return mb_strtoupper((string) $this->nom_famille);
    }

    /**
     * Identité composée « NOM Prénoms », nom de famille en capitales.
     *
     * Ordre voulu par l'usage notarial : le nom de famille d'abord, en capitales, pour
     * qu'il se distingue immédiatement des prénoms dans un acte.
     */
    public function identiteNotariale(): string
    {
        return trim($this->nomFamilleMajuscule() . ' ' . (string) $this->prenoms);
    }

    /**
     * `prenom_nom` — champ historique, conservé en lecture/écriture alors que la colonne
     * n'existe plus.
     *
     * **Accessor** : les 63 modèles Word non normalisés référencent `${pp.prenom_nom}`, et
     * la projection d'identité comme le répertoire l'affichent encore. Restitue
     * « Prénoms Nom », l'ordre de saisie d'origine.
     *
     * **Mutateur** : un appel qui écrit `prenom_nom` (intake public, import, ancien
     * formulaire) est découpé plutôt que rejeté — même règle que la migration, dernier mot
     * = nom de famille.
     */
    /** Accessors correspondants — ClientProjectionService lit des attributs, pas des méthodes. */
    public function getNomFamilleMajusculeAttribute(): string
    {
        return $this->nomFamilleMajuscule();
    }

    public function getIdentiteNotarialeAttribute(): string
    {
        return $this->identiteNotariale();
    }

    public function getPrenomNomAttribute(): string
    {
        return trim(((string) $this->prenoms) . ' ' . ((string) $this->nom_famille));
    }

    public function setPrenomNomAttribute(?string $valeur): void
    {
        $mots = preg_split('/\s+/u', trim((string) $valeur), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (!$mots) {
            $this->attributes['nom_famille'] = null;
            $this->attributes['prenoms']     = null;
            return;
        }

        if (count($mots) === 1) {
            $this->attributes['nom_famille'] = $mots[0];
            $this->attributes['prenoms']     = '';
            return;
        }

        $this->attributes['nom_famille'] = array_pop($mots);
        $this->attributes['prenoms']     = implode(' ', $mots);
    }
}
