<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Dossier;
use App\Models\JournalActivite;
use App\Models\Partie;
use App\Models\Questionnaire;

/**
 * Projette les données d'identité des fiches Client dans le questionnaire d'un
 * dossier (`questionnaires.donnees`).
 *
 * La fiche Client est la source de vérité de l'identité d'une personne ; `donnees`
 * n'en est qu'une **projection dérivée**, conservée parce que
 * ActesGeneratorService reste un moteur générique clé/valeur : les modèles Word
 * attendent des balises ${pp.prenom_nom}, ${ger.piece_numero}… La projection
 * garantit que ces balises restent alimentées sans que l'utilisateur ressaisisse
 * une identité déjà enregistrée.
 *
 * Où écrire ? Le service ne connaît pas le schéma des questionnaires (il vit en
 * JavaScript, resources/js/data/questionnaires.js). C'est la Partie qui le lui
 * dit, via donnees_prefixe / donnees_bloc / donnees_index renseignés par le
 * frontend — voir la migration add_donnees_mapping_to_parties_table.
 *
 * Ce qu'il ne touche JAMAIS : toute clé absente de SUFFIXES_* reste intacte. Les
 * données propres à l'acte ne sont pas des données de personne et n'ont rien à
 * faire sur une fiche client — `parts_chiffres` (nombre de parts dans CETTE
 * société), `actions_chiffres`, `apport_chiffres`, `fonction` (au conseil
 * d'administration), `qualite` (du liquidateur dans cet acte), les indicateurs
 * `ger.est_different` / `soc.president_est_different`, et tous les `bq.*` de
 * crédit (montant, taux, rang hypothécaire). La même personne peut détenir 100
 * parts ici et 5 ailleurs.
 */
class ClientProjectionService
{
    /**
     * Suffixe de balise → attribut de la fiche Client, pour une personne physique.
     *
     * Miroir PHP assumé de mapClientToPrefixedFields() / mapClientToRepeatableItem()
     * (resources/js/lib/clientFields.js) : les deux doivent évoluer ensemble.
     * ClientProjectionTest verrouille cette correspondance.
     *
     * Les alias (`nom` en plus de `prenom_nom`, `siege_*` en plus de
     * `quartier`/`commune`/`ville`, `cni` en plus de `piece_numero`) existent parce
     * que les schémas de questionnaire ne nomment pas ces champs uniformément —
     * projeter les deux graphies évite un mapping par rôle.
     */
    private const SUFFIXES_PHYSIQUE = [
        'civilite'               => 'civilite',
        // `prenom_nom` reste projeté : les 63 modèles Word non normalisés l'utilisent.
        // C'est un accessor du modèle depuis la séparation nom/prénoms (règle 4), pas une
        // colonne — la projection lit un attribut, la distinction lui est transparente.
        'prenom_nom'             => 'prenom_nom',
        'nom'                    => 'prenom_nom',
        // Nouvelles balises de la règle 4 : `${pp.nom_famille}` est en CAPITALES, comme
        // l'exige le document. `${pp.identite_notariale}` compose « DIALLO Ibrahima ».
        'nom_famille'            => 'nom_famille_majuscule',
        'prenoms'                => 'prenoms',
        'identite_notariale'     => 'identite_notariale',
        'ne_a'                   => 'ne_a',
        'date_naissance'         => 'date_naissance',
        'nationalite'            => 'nationalite',
        'situation_matrimoniale' => 'situation_matrimoniale',
        'regime_matrimonial'     => 'regime_matrimonial',
        'piece_type'             => 'piece_type',
        'piece_numero'           => 'piece_numero',
        'cni'                    => 'piece_numero',
        'piece_delivree_le'      => 'piece_delivree_le',
        'piece_delivree_a'       => 'piece_delivree_a',
        'piece_expire_le'        => 'piece_expire_le',
    ];

    /** Suffixe → attribut, pour une personne morale. */
    private const SUFFIXES_MORALE = [
        'denomination'         => 'denomination',
        'prenom_nom'           => 'denomination',
        'nom'                  => 'denomination',
        'forme'                => 'forme',
        'rccm'                 => 'rccm',
        'cni'                  => 'rccm',
        'piece_numero'         => 'rccm',
        'representant_legal'   => 'representant_legal',
        'representant_nom'     => 'representant_legal',
        'representant_qualite' => 'representant_qualite',
        'nationalite'          => 'pays',
    ];

    /** Suffixe → attribut, communs aux deux types. */
    private const SUFFIXES_COMMUNS = [
        'quartier'       => 'quartier',
        'commune'        => 'commune',
        'demeurant_ville' => 'demeurant_ville',
        'ville'          => 'demeurant_ville',
        'siege_quartier' => 'quartier',
        'siege_commune'  => 'commune',
        'siege_ville'    => 'demeurant_ville',
        'siege_pays'     => 'pays',
        'pays'           => 'pays',
        'telephone'      => 'telephone',
        'email'          => 'email',
    ];

    public function __construct(
        private ActesGeneratorService $generateur,
        private MentionComparutionService $mentions,
    ) {}

    /**
     * Recalcule `donnees` du dossier depuis les fiches clients de ses parties.
     *
     * @return bool true si `donnees` a effectivement changé (permet à l'appelant
     *              de n'écrire et de ne régénérer que si nécessaire).
     */
    public function reprojeter(Dossier $dossier): bool
    {
        // Un dossier clôturé est un dossier scellé : sa vérité est celle du jour de
        // la clôture, une correction de fiche client ne doit plus le réécrire.
        // Un dossier non abouti est arrêté : même parti (décision #199).
        if ($dossier->estFige()) {
            return false;
        }

        $dossier->loadMissing(['questionnaire', 'parties.client', 'parties.representant.client']);

        $donnees = $dossier->questionnaire?->donnees ?? [];
        $avant   = $donnees;

        foreach ($dossier->parties as $partie) {
            // `estLocalisee()` et non `estProjetable()` : la mention de comparution doit être
            // écrite même pour une personne saisie sans fiche client. Sans fiche il n'y a pas
            // d'identité à projeter, mais il y a toujours une façon de comparaître à restituer
            // — et un acte qui tairait « ici représenté par… » serait faux.
            if (!$partie->estLocalisee()) {
                continue;
            }

            $valeurs = $partie->client ? $this->valeursPour($partie->client) : [];

            // Sous-espace du représentant + phrase de comparution. Le séparateur suit la forme
            // de l'hôte : pointé dans une section scalaire (`pp.repr_nom`), plat dans un item
            // de bloc (`repr_nom`) — c'est la convention déjà en vigueur pour le reste.
            $valeurs += $this->valeursRepresentation($partie, $this->emplacement($donnees, $partie), $donnees);

            if ($valeurs === []) {
                continue;
            }

            if ($partie->donnees_bloc === null) {
                foreach ($valeurs as $suffixe => $valeur) {
                    $donnees["{$partie->donnees_prefixe}.{$suffixe}"] = $valeur;
                }
                continue;
            }

            // Bloc répétable : fusion dans l'item, jamais remplacement — sinon on
            // effacerait le nombre de parts / la fonction saisis sur cette ligne.
            $index = $partie->donnees_index ?? 0;
            $bloc  = $donnees[$partie->donnees_bloc] ?? [];
            if (!is_array($bloc)) {
                continue;
            }
            $bloc[$index] = array_merge(
                is_array($bloc[$index] ?? null) ? $bloc[$index] : [],
                $valeurs,
            );
            $donnees[$partie->donnees_bloc] = $bloc;
        }

        if ($donnees === $avant) {
            return false;
        }

        if ($dossier->questionnaire) {
            $dossier->questionnaire->update(['donnees' => $donnees]);
        } else {
            Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $donnees]);
        }
        $dossier->unsetRelation('questionnaire');

        return true;
    }

    /**
     * Répercute une modification de fiche client sur tous les dossiers qui la
     * référencent : reprojection puis régénération des actes non verrouillés.
     *
     * Chaque dossier touché reçoit une entrée de journal : en notarial, une
     * modification déclenchée à distance (depuis le Répertoire, hors du dossier)
     * ne doit jamais être invisible pour l'équipe qui le suit.
     *
     * @return array<int, string> Références des dossiers effectivement mis à jour.
     */
    public function reprojeterDossiersDuClient(Client $client): array
    {
        $dossiers = Dossier::query()
            ->enCours()
            ->where(fn ($q) => $q
                // Partie localisée portant cette fiche : le cas d'origine.
                ->whereHas('parties', fn ($p) => $p->projetables()->where('client_id', $client->id))
                // …ou **représentant** d'une partie localisée. Un mandataire n'est jamais
                // localisé pour lui-même : sans cette branche, corriger sa fiche ne toucherait
                // aucun dossier, et l'acte garderait son ancien numéro de pièce d'identité.
                ->orWhereHas(
                    'parties',
                    fn ($p) => $p->localisees()->whereHas(
                        'representant',
                        fn ($r) => $r->where('client_id', $client->id),
                    ),
                ))
            ->with(['questionnaire', 'parties.client', 'parties.representant.client', 'documents'])
            ->get();

        $touches = [];

        foreach ($dossiers as $dossier) {
            if (!$this->reprojeter($dossier)) {
                continue;
            }

            $regeneres = $this->regenererDocumentsNonVerrouilles($dossier);

            JournalActivite::enregistrer(
                $dossier,
                "Fiche client « {$client->nomComplet()} » modifiée — questionnaire mis à jour"
                    . ($regeneres > 0 ? ", {$regeneres} acte(s) régénéré(s)" : '')
                    . (($aVerifier = $dossier->documents->filter->aVerifier()->count()) > 0 ? ", {$aVerifier} acte(s) déposé(s) à vérifier" : ''),
                'modification',
                ['client_id' => $client->id, 'documents_regeneres' => $regeneres],
            );

            $touches[] = $dossier->reference;
        }

        return $touches;
    }

    /**
     * Régénère les actes du dossier depuis leur modèle, en épargnant ceux qui sont
     * déposés à la main (2026-12-30) et ceux qui sont
     * signés/cachetés — ceux-là portent la vérité du jour de la signature et sont
     * déjà verrouillés côté serveur (voir DocumentController).
     *
     * Extrait de DossierController::updateQuestionnaire(), qui appliquait déjà
     * exactement cette règle.
     */
    public function regenererDocumentsNonVerrouilles(Dossier $dossier): int
    {
        $dossier->loadMissing(['questionnaire', 'documents']);

        $regeneres = 0;
        foreach ($dossier->documents as $document) {
            if ($document->est_signe_cachete) {
                continue;
            }
            // Déposé par l'étude : le fichier reste. Ce qui tombe, c'est ce qu'on en avait dit — la
            // confirmation des articles et le point de certification.
            if ($document->deposeALaMain()) {
                if ($document->aVerifier()) {
                    \App\Models\RevisionPoint::perimerPour($document, $dossier);
                    $this->generateur->revoirArticles($document);
                }
                continue;
            }
            if ($this->generateur->regenererDocument($document)) {
                $regeneres++;
            }
        }

        return $regeneres;
    }

    /**
     * Valeurs projetables d'un client, indexées par suffixe de balise. Les valeurs
     * vides sont omises : la projection complète, elle n'efface pas.
     *
     * @return array<string, string>
     */
    private function valeursPour(Client $client): array
    {
        $table = $client->estPersonnePhysique()
            ? self::SUFFIXES_PHYSIQUE
            : self::SUFFIXES_MORALE;

        $valeurs = [];

        foreach ($table + self::SUFFIXES_COMMUNS as $suffixe => $attribut) {
            $valeur = $client->{$attribut};

            // Les dates sont castées en Carbon sur le modèle, et `donnees` les porte en
            // **JJ/MM/AAAA** : c'est le format que le modèle Word reçoit tel quel, celui que
            // `DateField` sait réafficher, et le seul depuis lequel `ActesGeneratorService` dérive
            // `${..._jma}` et `${..._lettres}`.
            //
            // Cette ligne produisait `Y-m-d` : la même clé existait donc en deux formats selon
            // qu'elle avait été saisie ou projetée, et l'acte imprimait la forme ISO.
            if ($valeur instanceof \DateTimeInterface) {
                $valeur = $valeur->format('d/m/Y');
            }

            if ($valeur !== null && $valeur !== '') {
                $valeurs[$suffixe] = (string) $valeur;
            }
        }

        if (!$client->estPersonnePhysique()) {
            // Aucune colonne `civilite` pour une personne morale : les schémas de
            // questionnaire utilisent la valeur « Société » comme marqueur de type
            // (voir ASSOCIE_SCHEMA), et mapClientToRepeatableItem fait de même.
            $valeurs['civilite']      = 'Société';
            $valeurs['type_personne'] = 'Personne morale';
        } else {
            $valeurs['type_personne'] = 'Personne physique';
        }

        // `adresse` / `domicile` / `siege` : certains schémas n'ont qu'un champ
        // d'adresse en texte libre là où la fiche client la stocke éclatée.
        $composite = collect([$client->quartier, $client->commune, $client->demeurant_ville])
            ->filter()
            ->join(', ');
        if ($composite !== '') {
            $valeurs['adresse']  = $composite;
            $valeurs['domicile'] = $composite;
        }
        if (filled($client->siege) || $composite !== '') {
            $valeurs['siege'] = $client->siege ?: $composite;
        }

        return $valeurs;
    }

    /**
     * Suffixes que la projection est susceptible d'écrire — exposé pour les tests
     * et pour vérifier qu'aucune donnée propre à l'acte n'y figure.
     *
     * @return array<int, string>
     */
    public static function suffixesProjetes(): array
    {
        return array_values(array_unique(array_merge(
            array_keys(self::SUFFIXES_PHYSIQUE),
            array_keys(self::SUFFIXES_MORALE),
            array_keys(self::SUFFIXES_COMMUNS),
            ['type_personne', 'adresse', 'domicile', 'siege'],
        )));
    }

    // ── Représentation ───────────────────────────────────────────────────────

    /** Préfixe du sous-espace où l'identité du représentant est projetée. */
    private const PREFIXE_REPRESENTANT = 'repr_';

    /** Suffixes propres au mandat, en plus de l'identité re-préfixée du représentant. */
    private const SUFFIXES_MANDAT = [
        'repr_motif', 'repr_qualite',
        'repr_titre_forme', 'repr_titre_date', 'repr_titre_autorite', 'repr_titre_reference',
    ];

    /**
     * Toutes les clés que la représentation écrit — identité re-préfixée, mandat, comparution.
     *
     * Exposée parce que deux choses en dépendent et ne doivent pas en tenir de copie :
     * l'effacement ci-dessous, qui doit être exhaustif par construction, et le test de parité
     * qui vérifie que ces suffixes sont masqués en saisie côté JavaScript dès qu'une fiche
     * est désignée. Sans fiche, ils se saisissent, et la projection garde la saisie.
     *
     * @return array<int, string>
     */
    public static function suffixesRepresentation(): array
    {
        return array_values(array_unique(array_merge(
            array_map(
                fn (string $s) => self::PREFIXE_REPRESENTANT . $s,
                self::suffixesProjetes(),
            ),
            self::SUFFIXES_MANDAT,
            ['comparution'],
        )));
    }

    /**
     * Ce que la représentation d'une partie ajoute à son emplacement.
     *
     * ⚠️ **Cette méthode efface**, là où le reste du service ne fait que compléter (« les
     * valeurs vides sont omises : la projection complète, elle n'efface pas ») : retirer une
     * représentation laisserait sinon l'acte imprimer un mandataire révoqué, le pire défaut
     * possible sur un acte authentique.
     *
     * ⚠️ **Mais elle ne perd plus une saisie** (2026-12-29). Ce commentaire affirmait que
     * « personne ne saisit jamais `repr_*` », et la table rase s'appuyait dessus. C'était faux
     * pour un représentant sans fiche : sa civilité, sa naissance, sa nationalité et sa pièce
     * disparaissaient à l'enregistrement, et l'acte sortait en pointillés (VTE-2026-0012).
     * L'identité écrite est donc celle de la fiche, complétée par la saisie là où la fiche est
     * vide ({@see identiteDuRepresentant()}). Les formes dérivées (nom, adresse, n° de pièce) sont
     * recalculées sur cette identité, jamais relues : elles ne peuvent pas survivre à leur source.
     *
     * @param  array<string, mixed>  $saisie  ce que porte déjà l'emplacement, clés à plat
     * @param  array<string, mixed>  $donnees le questionnaire entier : un représentant peut y avoir sa propre place
     * @return array<string, string>
     */
    private function valeursRepresentation(Partie $partie, array $saisie = [], array $donnees = []): array
    {
        // Table rase : toutes les clés du sous-espace, vides. Ce qui suit les repeuple.
        $valeurs = array_fill_keys(self::suffixesRepresentation(), '');

        $representant = $partie->representant;
        if (! $partie->estRepresentee() || $representant === null) {
            $valeurs['comparution'] = $this->mentions->pour($partie);

            return $valeurs;
        }

        // Un héritier représenté par un autre héritier (2026-12-30) : l'identité du représentant est
        // celle de **sa** ligne, pas une saisie dans celle du représenté — l'étude ne la retape pas.
        $parUneLigne = $representant->estLocalisee();
        if ($parUneLigne) {
            $saisie = collect($this->emplacement($donnees, $representant))
                ->mapWithKeys(fn ($v, $cle) => [self::PREFIXE_REPRESENTANT . $cle => $v])->all();
        }

        $identite = $this->identiteDuRepresentant($representant, $saisie);
        $valeurs['comparution'] = $this->mentions->pour($partie, $identite);

        foreach ($this->valeursPour($identite) as $suffixe => $valeur) {
            $valeurs[self::PREFIXE_REPRESENTANT . $suffixe] = $valeur;
        }

        if ($representant->client === null) {
            // Dossiers antérieurs et demandes client : l'adresse n'y est connue qu'en une ligne.
            $valeurs['repr_adresse'] = $valeurs['repr_adresse'] ?: (string) $representant->adresse;
        }

        if ($parUneLigne) {
            // Le formulaire le désigne par son nom : une fiche corrigée doit y suivre.
            $valeurs['repr_heritier'] = $valeurs['repr_prenom_nom'];
        }

        $valeurs['repr_motif']            = $partie->representation_motif?->label() ?? '';
        $valeurs['repr_qualite']          = (string) $partie->representation_qualite;
        $valeurs['repr_titre_forme']      = $partie->representation_titre_forme?->label() ?? '';
        // Format JJ/MM/AAAA, comme toute date de `donnees` : c'est de lui que
        // ActesGeneratorService dérive `${..._jma}` et `${..._lettres}`.
        $valeurs['repr_titre_date']       = $partie->representation_titre_date?->format('d/m/Y') ?? '';
        $valeurs['repr_titre_autorite']   = (string) $partie->representation_titre_autorite;
        $valeurs['repr_titre_reference']  = (string) $partie->representation_titre_reference;

        return $valeurs;
    }

    /**
     * Ce que l'étude peut saisir de l'identité d'un représentant — les champs que déclare
     * `blocRepresentation()` (questionnaires.js), sans les formes dérivées.
     */
    private const IDENTITE_SAISIE = [
        'civilite', 'prenom_nom', 'ne_a', 'date_naissance', 'nationalite',
        'demeurant_ville', 'commune', 'quartier', 'pays',
        'piece_type', 'piece_numero', 'piece_delivree_le', 'piece_delivree_a', 'piece_expire_le',
        'telephone', 'email',
    ];

    /** Celles qui valent aussi quand le représentant est une société. */
    private const IDENTITE_SAISIE_COMMUNE = ['demeurant_ville', 'commune', 'quartier', 'pays', 'telephone', 'email'];

    private const DATES_IDENTITE = ['date_naissance', 'piece_delivree_le', 'piece_expire_le'];

    /**
     * La fiche du représentant, complétée par la saisie là où elle est vide ; sans fiche, la saisie
     * seule. Une fiche **en mémoire**, jamais enregistrée : elle fait passer la saisie par la même
     * projection que les fiches, accords et formes dérivées comprises.
     *
     * @param  array<string, mixed>  $saisie
     */
    private function identiteDuRepresentant(Partie $representant, array $saisie): Client
    {
        $fiche    = $representant->client;
        $identite = $fiche ? $fiche->replicate() : new Client(['type' => 'physique', 'prenom_nom' => $representant->nom]);

        foreach ($identite->estPersonnePhysique() ? self::IDENTITE_SAISIE : self::IDENTITE_SAISIE_COMMUNE as $attribut) {
            $valeur = $saisie[self::PREFIXE_REPRESENTANT . $attribut] ?? null;
            if (filled($identite->{$attribut}) || ! is_scalar($valeur) || blank($valeur)) {
                continue;
            }
            if (in_array($attribut, self::DATES_IDENTITE, true)) {
                // `donnees` porte du JJ/MM/AAAA, la colonne castée lirait le mois d'abord.
                try {
                    $valeur = \Illuminate\Support\Carbon::createFromFormat('d/m/Y', \App\Support\DatesDonnees::francaise(trim((string) $valeur)))->startOfDay();
                } catch (\Throwable) {
                    continue;
                }
            }
            $identite->{$attribut} = $valeur;
        }

        if ($identite->estPersonnePhysique() && blank($identite->piece_numero)) {
            $identite->piece_numero = $representant->cni;
        }

        return $identite;
    }

    /**
     * Les données déjà portées par l'emplacement d'une partie, clés à plat dans les deux formes.
     *
     * @return array<string, mixed>
     */
    private function emplacement(array $donnees, Partie $partie): array
    {
        if ($partie->donnees_bloc !== null) {
            $ligne = $donnees[$partie->donnees_bloc][$partie->donnees_index ?? 0] ?? [];

            return is_array($ligne) ? $ligne : [];
        }

        $prefixe = $partie->donnees_prefixe . '.';

        return collect($donnees)
            ->filter(fn ($v, $cle) => str_starts_with((string) $cle, $prefixe))
            ->mapWithKeys(fn ($v, $cle) => [substr((string) $cle, strlen($prefixe)) => $v])
            ->all();
    }
}
