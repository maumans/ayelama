<?php

namespace App\Models;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Dossier extends Model
{
    // Ne reprend pas les documents d'un prédécesseur au même numéro (décision #188).
    use \App\Concerns\NHeritePasDeDocuments;
    use SoftDeletes;

    protected $fillable = [
        'reference', 'type_acte_id', 'societe_id', 'client_principal_id',
        'etape', 'redacteur_id', 'reviseur_id',
        'notaire_id', 'formaliste_id',
        'objet', 'valeur', 'echeance', 'urgent', 'notes', 'est_test',
        'etape_changed_at',
        'date_signature_client', 'date_signature_notaire',
        'non_abouti_at', 'non_abouti_motif', 'non_abouti_precision', 'non_abouti_par_id',
        'documents_choisis',
        'pieces_vente_exigees', 'mineurs_autorises',
        'bordereau_numero', 'registre_numero', 'registre_date', 'liberation_constatee_le',
    ];

    /**
     * Défaire les liens de représentation entre parties **avant** de supprimer le dossier.
     *
     * `parties.dossier_id` est en cascade, et `parties.represente_par_partie_id` est une clé
     * étrangère **auto-référente** en `ON DELETE SET NULL`. MySQL supporte mal la combinaison :
     * il lui arrive de refuser la cascade tant qu'une ligne du lot en référence une autre.
     *
     * Le hook `deleting` de Partie ne protège pas ce cas : une cascade au niveau base ne
     * déclenche **aucun** événement Eloquent. Il faut donc délier ici, depuis le dossier, avant
     * que la cascade ne parte — et cela vaut pour les deux moteurs, sans dépendre de ce que
     * SQLite tolère en test.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $dossier) {
            Partie::where('dossier_id', $dossier->id)
                ->whereNotNull('represente_par_partie_id')
                ->update(['represente_par_partie_id' => null]);
        });
    }

    protected function casts(): array
    {
        return [
            'etape'            => EtapeDossier::class,
            'echeance'         => 'date',
            'etape_changed_at' => 'datetime',
            'valeur'           => 'integer',
            'urgent'           => 'boolean',
            'est_test'         => 'boolean',
            'date_signature_client'  => 'date',
            'date_signature_notaire' => 'date',
            'non_abouti_at'    => 'datetime',
            'documents_choisis' => 'array',
            'mineurs_autorises' => 'array',
            'pieces_vente_exigees' => 'boolean',
            'registre_date'    => 'date',
            'liberation_constatee_le' => 'date',
            'non_abouti_motif' => \App\Enums\MotifNonAbouti::class,
        ];
    }

    // Relations
    public function typeActe()
    {
        return $this->belongsTo(TypeActe::class);
    }

    public function redacteur()
    {
        return $this->belongsTo(User::class, 'redacteur_id');
    }

    public function reviseur()
    {
        return $this->belongsTo(User::class, 'reviseur_id');
    }

    public function notaire()
    {
        return $this->belongsTo(User::class, 'notaire_id');
    }

    public function formaliste()
    {
        return $this->belongsTo(User::class, 'formaliste_id');
    }

    /**
     * Tous les utilisateurs ayant un rôle assigné sur ce dossier (rédacteur,
     * réviseur, notaire, formaliste), dédupliqués — les destinataires légitimes
     * d'une notification transversale au dossier (échéance, formalité urgente).
     *
     * Les comptes désactivés sont exclus : ils ne doivent plus recevoir de mail
     * même s'ils restent assignés à d'anciens dossiers. Pour une notification
     * ciblée sur un rôle précis, passer par NotificationService::destinataires().
     */
    public function ayantsDroit(): \Illuminate\Support\Collection
    {
        $this->loadMissing(['redacteur', 'reviseur', 'notaire', 'formaliste']);

        return collect([$this->redacteur, $this->reviseur, $this->notaire, $this->formaliste])
            ->filter()
            ->filter(fn (User $u) => $u->actif)
            ->unique('id')
            ->values();
    }

    /**
     * Solde restant sur l'ensemble des factures du dossier.
     *
     * Prérequis de clôture depuis le 2026-08-05 : un dossier clos est un dossier soldé —
     * c'est le moment où l'office perd son levier de recouvrement. Aucun contrôle
     * n'existait, et un dossier avait été clôturé avec plus de 5 000 000 GNF impayés.
     */
    public function soldeRestant(): float
    {
        $this->loadMissing('factures.paiements');

        return round($this->factures->sum(fn (Facture $f) => $f->soldeRestant()), 2);
    }

    public function estSolde(): bool
    {
        // Tolérance au centime : les montants sont saisis en GNF entiers, mais
        // soldeRestant() passe par des flottants.
        return $this->soldeRestant() <= 0.01;
    }

    public function questionnaire()
    {
        return $this->hasOne(Questionnaire::class);
    }

    public function documents()
    {
        return $this->morphMany(DocumentFichier::class, 'documentable')->orderBy('id');
    }

    /** Date à laquelle le **dernier** signataire a signé — `null` tant qu'il en manque un. */
    public function derniereSignature(): ?\Illuminate\Support\Carbon
    {
        if (! $this->date_signature_client || ! $this->date_signature_notaire) {
            return null;
        }

        return $this->date_signature_client->max($this->date_signature_notaire);
    }

    /**
     * Noms des actes sans fichier, faute de modèle lisible : « Modèle à téléverser ».
     *
     * @return array<int, string>
     */
    public function actesVierges(): array
    {
        return $this->documents()->with('versionActuelle')->get()
            ->filter(fn (DocumentFichier $d) => $d->attendSonModele())
            ->pluck('nom')->values()->all();
    }

    /**
     * Des numéros ont-ils déjà été donnés à ce dossier (actes, factures) ? Un dossier de test ne peut
     * alors plus redevenir réel : ses actes portent « TEST/… ».
     */
    public function estNumerote(): bool
    {
        return $this->documents()->whereNotNull('numero_etude')->exists()
            || $this->factures()->whereNotNull('note_numero')->exists();
    }

    public function revision()
    {
        return $this->hasOne(Revision::class);
    }

    public function formalites()
    {
        return $this->hasMany(Formalite::class)->orderBy('organisme');
    }

    public function parties()
    {
        return $this->hasMany(Partie::class)->orderBy('role');
    }

    /**
     * Rôles (valeurs `clientRole` de resources/js/data/questionnaires.js, stockées
     * telles quelles dans Partie::role) considérés comme "le client demandeur" de
     * l'office, par ordre de priorité décroissante.
     *
     * Reste une **heuristique**, et le repli de `clientPrincipalLabel()` : depuis le
     * 2026-11-26, `dossiers.client_principal_id` dit explicitement qui commande le dossier,
     * pour le cas que cette liste ne peut pas couvrir — un donneur d'ordre qui ne tient
     * aucun rôle dans l'acte. Aucune partie n'est « principale » en base ; cette liste ne
     * sert qu'à nommer un dossier qui ne l'a pas dit lui-même.
     */
    private const ROLES_CLIENT_PRIORITAIRES = [
        // `actionnaire` avant `dirigeant` (2026-12-11) : les administrateurs d'une SA tiennent
        // désormais le rôle `dirigeant`, et un dossier SA se nommait par son actionnaire.
        'associe_unique', 'associe', 'actionnaire', 'gerant', 'dirigeant', 'directeur_general', 'administrateur_general',
        'acheteur', 'debiteur', 'bailleur', 'liquidateur',
        // Modification statutaire : celui qui acquiert ou entre en fonction avant celui qui
        // sort, par cohérence avec `acheteur` avant `vendeur` ci-dessus. Sans ces rôles, un
        // dossier de modification s'affichait sans nom de client dans la liste.
        'cessionnaire', 'gerant_entrant', 'cedant', 'souscripteur',
        'vendeur', 'locataire', 'creancier',
        'co_acheteur', 'co_vendeur', 'heritier',
        'administrateur', 'membre',
    ];

    public function journal()
    {
        return $this->hasMany(JournalActivite::class)->orderByDesc('created_at');
    }

    /** Versements du **prix de vente** — jamais comptés avec les factures ni les décaissements. */
    public function versementsPrix()
    {
        return $this->hasMany(VersementPrix::class)->orderBy('date_versement')->orderBy('id');
    }

    /** Ce que l'étude a versé aux organismes pour ce dossier (comptabilité des dossiers, 2026-11-23). */
    public function decaissements()
    {
        return $this->hasMany(Decaissement::class)->orderBy('date_decaissement')->orderBy('id');
    }

    public function factures()
    {
        return $this->hasMany(Facture::class);
    }

    public function courriers()
    {
        return $this->hasMany(Courrier::class)->orderByDesc('created_at');
    }

    /**
     * Le client qui commande ce dossier — celui que l'étude facture et à qui elle écrit.
     *
     * Facultatif, et **distinct des parties** : le donneur d'ordre ne comparaît pas, n'a pas de
     * pièces à fournir et n'a pas de balise dans les actes. Il est renseigné quand il ne tient
     * aucun rôle dans l'acte (et peut l'être aussi quand il en tient un, pour lever l'ambiguïté
     * entre plusieurs parties). Vide, {@see clientPrincipalLabel()} retombe sur l'heuristique.
     */
    public function clientPrincipal()
    {
        return $this->belongsTo(Client::class, 'client_principal_id');
    }

    /**
     * Société sur laquelle porte ce dossier.
     *
     * Renseignée dans les trois procédures de la catégorie Société : la fiche est créée à
     * l'issue d'une constitution, et **choisie dans le registre** à l'entrée d'une
     * modification ou d'une dissolution.
     *
     * ⚠️ Ne pas confondre avec {@see societeConstituee()}, qui suit la relation inverse
     * (`societes.dossier_id`) et ne vaut que pour le dossier qui a *créé* la société.
     */
    public function societe()
    {
        return $this->belongsTo(Societe::class);
    }

    /**
     * Pièce écrite qui atteste l'accord du client, et ce que l'Initialisation en exige.
     *
     * Elle **dépend du type de dossier**. Pour une constitution, l'étude imprime la fiche du
     * dossier, la fait signer et la téléverse. Pour une **modification de statuts**, cela n'a pas
     * de sens : ce qui engage l'opération est la **décision des associés**, que le client apporte.
     * Le procès-verbal que l'étude rédige, lui, n'arrive qu'à l'Édition — trop tard pour garder
     * l'Initialisation.
     *
     * Ce raisonnement, écrit ici pour la modification, vaut mot pour mot pour une **dissolution**
     * — et personne ne l'avait transposé : jusqu'au 2026-09-28 un dossier de dissolution
     * réclamait une fiche de recueil imprimée, et restait bloqué dessus.
     *
     * ⚠️ La `categorie` reste `accord_client` dans tous les cas, délibérément : c'est le *créneau
     * technique* de cette pièce. En introduire une seconde obligerait à la classer dans
     * {@see \App\Enums\RubriqueCloture::pourDocument()} (elle tomberait sinon dans « Actes », alors
     * qu'elle est fournie et non produite), à l'exclure de l'onglet Actes et à doubler le contrôle
     * bloquant. C'est le **nom** du document qui porte le sens, et il est déjà propre à chaque
     * dossier.
     *
     * Le contenu vit désormais dans {@see \App\Support\AccordsInitialisation}, seul endroit à
     * modifier, qui porte aussi le **niveau d'exigence** ({@see \App\Enums\ExigenceAccord}) — une
     * pièce peut être bloquante, simplement attendue, ou sans objet. Cette méthode reste le point
     * d'entrée : ses quatre appelants n'ont pas changé.
     *
     * @return array{categorie: string, nom: string, titre: string, instructions: string,
     *               imprimable: bool, exigence: \App\Enums\ExigenceAccord, aVerifier: bool}
     */
    public function pieceAccordAttendue(): array
    {
        $this->loadMissing('typeActe');

        return \App\Support\AccordsInitialisation::pour($this->typeActe);
    }

    /**
     * La pièce d'accord déposée ou signée pour ce dossier, ou null.
     */
    public function pieceAccord(): ?DocumentFichier
    {
        $this->loadMissing('documents');

        return $this->documents->firstWhere('categorie', $this->pieceAccordAttendue()['categorie']);
    }

    /**
     * L'accord porte-t-il sur un questionnaire **qui a changé depuis** (retour R23, arbitré le
     * 2026-11-16 : « nouvelle signature exigée ») ?
     *
     * Faux pour un accord sans empreinte — antérieur à cette règle : on ne sait pas sur quel
     * contenu il portait, il reste valable plutôt que d'immobiliser des dossiers en cours.
     */
    public function accordCaduc(): bool
    {
        $accord = $this->pieceAccord();
        if (! $accord?->est_signe_cachete || blank($accord->empreinte_questionnaire)) {
            return false;
        }

        $this->loadMissing('questionnaire');

        return ! hash_equals(
            $accord->empreinte_questionnaire,
            \App\Support\EmpreinteQuestionnaire::calculer($this->questionnaire?->donnees),
        );
    }

    /**
     * L'accord exigé est-il acquis : déposé ou signé, **et** toujours valable ?
     *
     * Seul détenteur de la règle : le contrôle bloquant (`DossierStepService`) et l'indicateur de
     * la liste (`DossierController::constitutionComplete`) la recopiaient chacun — c'est ainsi
     * que la caducité, ajoutée d'un seul côté, aurait divergé.
     */
    public function accordAcquis(): bool
    {
        return (bool) $this->pieceAccord()?->est_signe_cachete && ! $this->accordCaduc();
    }

    /**
     * Société dont ce dossier est l'acte de constitution — `null` pour un dossier de
     * modification ou de dissolution, qui porte sur une société préexistante.
     *
     * C'est ce lien qui permet à une fiche de retrouver les associés et gérants d'origine
     * (voir {@see Societe::associesConnus()}).
     */
    public function societeConstituee()
    {
        return $this->hasOne(Societe::class);
    }

    public function bienImmobilier()
    {
        return $this->hasOne(BienImmobilier::class);
    }

    public function banque()
    {
        return $this->hasOne(Banque::class);
    }

    public function nonAboutiPar()
    {
        return $this->belongsTo(User::class, 'non_abouti_par_id');
    }

    // Scopes
    /** Sur quoi l'étude travaille encore : ni clôturé, ni déclaré non abouti (décision #199). */
    public function scopeEnCours($query)
    {
        return $query->aboutissables()->whereNotIn('etape', [EtapeDossier::Cloture->value]);
    }

    public function scopeNonAboutis($query)
    {
        return $query->whereNotNull($query->qualifyColumn('non_abouti_at'));
    }

    /** Tous sauf les non aboutis — clôturés compris. */
    public function scopeAboutissables($query)
    {
        return $query->whereNull($query->qualifyColumn('non_abouti_at'));
    }

    public function scopeEnRevision($query)
    {
        return $query->aboutissables()->where('etape', EtapeDossier::Revision->value);
    }

    public function scopeEcheanceUrgente($query, int $heures = 72)
    {
        return $query->whereNotNull('echeance')
            ->where('echeance', '<=', now()->addHours($heures))
            ->enCours();
    }

    public function scopeVisiblePar($query, User $user)
    {
        // Le Comptable n'est jamais assigné à un dossier (pas de champ comptable_id) —
        // sa mission (facturation/encaissements) est par nature transversale à tous les
        // dossiers, comme l'Administrateur.
        if ($user->hasRole(RoleUtilisateur::Administrateur) || $user->hasRole(RoleUtilisateur::Comptable)) {
            return $query;
        }

        return $query->where(function ($q) use ($user) {
            $q->where('redacteur_id', $user->id)
                ->orWhere('reviseur_id', $user->id)
                ->orWhere('notaire_id', $user->id)
                ->orWhere('formaliste_id', $user->id);
        });
    }

    // Helpers
    public function etapeOrdre(): int
    {
        return $this->etape?->ordre() ?? 0;
    }

    public function peutAvancer(): bool
    {
        return ! $this->estFige();
    }

    public function estNonAbouti(): bool
    {
        return $this->non_abouti_at !== null;
    }

    /** Clôturé ou non abouti : plus rien n'y change (la facturation a sa propre règle, voir la policy). */
    public function estFige(): bool
    {
        return $this->etape === EtapeDossier::Cloture || $this->estNonAbouti();
    }

    /**
     * Un dossier peut-il encore échouer ?
     *
     * Plus à partir de l'Expédition : les formalités sont revenues, l'acte est enregistré et la fiche
     * société l'a déjà repris ({@see \App\Support\EffetsFicheSociete}). Le dire « non abouti »
     * laisserait au registre l'effet d'un dossier censé n'avoir rien produit.
     */
    public function peutEtreDeclareNonAbouti(): bool
    {
        return ! $this->estNonAbouti()
            && $this->etape !== null
            && $this->etape->ordre() <= EtapeDossier::Formalites->ordre();
    }

    public function revisionValidee(): bool
    {
        // Comparaison sur le cas d'enum et non sur sa valeur littérale : renommer ou
        // retirer un cas de StatutRevision casse alors la compilation au lieu de
        // rendre cette condition silencieusement toujours fausse.
        return $this->revision?->statut === \App\Enums\StatutRevision::Valide;
    }

    /**
     * Bornes d'une date de signature (client ou notaire) — retour R09, arbitré le 2026-11-16.
     *
     * Ni dans le futur (une signature se constate, elle ne se prévoit pas), ni avant la création du
     * dossier. **Délibérément rien de plus**, après mesure sur les 12 dossiers signés : deux ont
     * le notaire signant la veille du client (SOC-2026-0013, 0014), deux des signatures antérieures
     * à l'entrée du dossier en étape Signature (SOC-2026-0025, 0026) — l'étude a choisi de ne pas
     * en faire des incohérences.
     *
     * Un seul détenteur : la validation de `enregistrerSignatures()` et les bornes `min`/`max` des
     * champs de date de l'écran lisent toutes deux ce tableau.
     *
     * @return array{min: string, max: string} dates ISO
     */
    public function bornesDateSignature(): array
    {
        return [
            'min' => ($this->created_at ?? now())->toDateString(),
            'max' => now()->toDateString(),
        ];
    }

    public function estEnRetard(): bool
    {
        return $this->echeance
            && $this->echeance->toDateString() < now()->toDateString()
            && ! $this->estFige();
    }

    public function partiePrincipale(): ?Partie
    {
        $this->loadMissing('parties');

        foreach (self::ROLES_CLIENT_PRIORITAIRES as $role) {
            $partie = $this->parties->firstWhere('role', $role);
            if ($partie) {
                return $partie;
            }
        }

        return $this->parties->first();
    }

    /**
     * Le nom du client du dossier : le reçu de paiement, la liste des certifications, les
     * balises des factures et des formalités, et le signataire proposé de l'accord client —
     * tous passent par ici.
     *
     * La colonne d'abord, l'heuristique ensuite : renseignée, elle dit ce que le dossier ne
     * pouvait pas deviner ; vide, le comportement est exactement celui d'avant le 2026-11-26,
     * donc aucun dossier existant ne change de nom.
     */
    public function clientPrincipalLabel(): ?string
    {
        $this->loadMissing('clientPrincipal');
        if ($this->clientPrincipal) {
            return $this->clientPrincipal->nomComplet();
        }

        $partie = $this->partiePrincipale();
        if (!$partie) {
            return null;
        }

        $this->loadMissing('parties.client');

        return $partie->client?->nomComplet() ?: $partie->nom;
    }
}
