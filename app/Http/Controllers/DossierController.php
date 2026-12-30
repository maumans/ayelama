<?php

namespace App\Http\Controllers;

use App\Support\DocumentsVente;
use App\Support\LibellesQuestionnaires;
use App\Support\SignaturesVente;
use App\Enums\CategorieActe;
use App\Enums\EtapeDossier;
use App\Enums\MotifNonAbouti;
use App\Enums\FormeSociete;
use App\Enums\MotifRepresentation;
use App\Enums\RoleUtilisateur;
use App\Enums\TypeModificationStatutaire;
use App\Http\Requests\StoreDossierRequest;
use App\Http\Requests\UpdateDossierRequest;
use App\Models\Dossier;
use App\Models\JournalActivite;
use App\Models\ModeleActe;
use App\Models\ModeleCourrier;
use App\Models\DocumentFichier;
use App\Models\Partie;
use App\Models\Questionnaire;
use App\Models\Setting;
use App\Models\Societe;
use App\Models\TypeActe;
use App\Models\User;
use App\Notifications\DossierAssigneNotification;
use App\Services\DossierStepService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class DossierController extends Controller
{
    public function __construct(
        private DossierStepService $stepService,
        private NotificationService $notifications,
        private \App\Services\ClientProjectionService $projection,
        private \App\Services\InventaireClotureService $inventaire,
    ) {}

    /**
     * Colonne d'assignation → rôle notifié. Le rédacteur est exclu : c'est
     * toujours l'auteur du dossier, il n'a pas à être averti de sa propre action.
     */
    private const ROLES_ASSIGNABLES = [
        'reviseur_id'   => RoleUtilisateur::Reviseur,
        'notaire_id'    => RoleUtilisateur::Notaire,
        'formaliste_id' => RoleUtilisateur::Formaliste,
    ];

    /**
     * Notifie les utilisateurs nouvellement assignés au dossier.
     *
     * @param  array<string, int|null>  $avant  Valeurs des colonnes avant la
     *                                          modification (vide à la création).
     */
    private function notifierAssignations(Dossier $dossier, array $avant = []): void
    {
        foreach (self::ROLES_ASSIGNABLES as $colonne => $role) {
            $nouvelId = $dossier->{$colonne};

            if (!$nouvelId || $nouvelId === ($avant[$colonne] ?? null)) {
                continue;
            }

            $assigne = User::find($nouvelId);
            if (!$assigne) {
                continue;
            }

            // sauf: l'acteur — s'assigner soi-même ne doit pas s'auto-notifier.
            $this->notifications->envoyer(
                [$assigne],
                new DossierAssigneNotification($dossier, $role),
                auth()->user(),
            );
        }
    }

    /**
     * Le dossier est-il constitué ? Miroir de
     * DossierStepService::erreursDeConstitution() — objet, notaire, certificateur, pièces
     * des personnes fournies, accord client signé.
     *
     * Duplication assumée entre le serveur (qui décide) et cet indicateur (qui pilote le
     * bouton « Avancer » de la liste) : c'est le point faible connu, documenté au devbook
     * §9. Toute règle modifiée dans le service doit l'être ici.
     *
     * ⚠️ **Ce n'est pas un miroir fidèle, et ce n'est pas un oubli** : il ignore délibérément
     * `ReglesSocieteService::anomalies()` et `ReglesRepresentationService::anomalies()`, qui
     * coûtent chacune des requêtes (`conflitDenomination()` charge toute la table des
     * questionnaires) et seraient payées pour **chaque ligne** d'une liste paginée. Un bouton
     * actif dont le clic échoue reste possible sur ces règles-là ; le message d'erreur du
     * serveur fait alors foi, et le panneau « conditions requises » de la fiche dossier les
     * affiche désormais dès l'ouverture.
     *
     * ⚠️ Sauf **les pièces** : la règle « quelle pièce manque et laquelle bloque » a été
     * ramenée sur `Partie::aUnePieceBloquanteManquante()` le 2026-09-24, que les deux
     * appellent. Ne pas la réécrire ici — c'est par là que les pièces non arbitrées
     * (PIECES_A_CONFIRMER) sont exclues du blocage.
     */
    private function constitutionComplete(Dossier $dossier): bool
    {
        $dossier->loadMissing('documents', 'parties.pieces.versionActuelle');

        if (empty(trim($dossier->objet ?? '')) || !$dossier->notaire_id || !$dossier->reviseur_id) {
            return false;
        }

        $piecesManquantes = $dossier->parties->contains(
            fn ($p) => $p->aUnePieceBloquanteManquante()
        );
        if ($piecesManquantes) {
            return false;
        }

        // ⚠️ Passe par `pieceAccordAttendue()` depuis le 2026-09-28. La catégorie était codée en
        // dur ici, et le caractère bloquant supposé universel : un dossier dont l'accord n'est
        // pas exigé (une dissolution) aurait vu son bouton « Avancer » rester grisé dans la
        // liste alors que le serveur l'acceptait — la divergence exactement à l'envers de celle
        // corrigée le 2026-08-03.
        $accordAttendu = $dossier->pieceAccordAttendue();

        if (! $accordAttendu['exigence']->bloque()) {
            return true;
        }

        // Déposé **et** toujours valable : un questionnaire modifié depuis la signature rend
        // l'accord caduc (R23). Même prédicat que le contrôle bloquant.
        return $dossier->accordAcquis();
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', Dossier::class);

        $user  = auth()->user();
        $today = now()->toDateString();

        $query = Dossier::visiblePar($user)
            ->with(['typeActe', 'redacteur', 'notaire', 'nonAboutiPar', 'revision:id,dossier_id,statut', 'questionnaire'])
            ->withCount([
                'documents',
                // Passe par le scope plutôt qu'une comparaison en dur : l'état
                // terminal d'une formalité est défini une seule fois, dans
                // StatutFormalite::estTerminee().
                'formalites as formalites_non_clos' => fn ($q) => $q->nonTerminees(),
            ])
            ->when($request->q, fn ($q, $s) => $q->where(fn ($qq) =>
                $qq->where('reference', 'like', "%{$s}%")
                   ->orWhere('objet', 'like', "%{$s}%")))
            // Les non aboutis ne se mêlent pas au travail en cours, mais une **recherche** ou le lien
            // d'une société doit les trouver : sinon la référence semblerait avoir disparu.
            ->when($request->non_aboutis === '1', fn ($q) => $q->nonAboutis())
            ->when($request->non_aboutis !== '1' && ! $request->q && ! $request->societe, fn ($q) => $q->aboutissables())
            ->when($request->etape,     fn ($q, $e)   => $q->where('etape', $e))
            // Filtre exact par societe : le registre y renvoie depuis sa colonne
            // « Dossiers ». Une recherche textuelle sur la denomination aurait ramene
            // les homonymes et manque ceux dont l'objet ne la cite pas.
            ->when($request->societe,   fn ($q, $id)  => $q->where('societe_id', $id))
            ->when($request->categorie, fn ($q, $cat) => $q->whereHas('typeActe', fn ($qq) => $qq->where('categorie', $cat)))
            ->when($request->retard === '1', fn ($q)  => $q->enCours()->whereNotNull('echeance')->where('echeance', '<', $today))
            ->when($request->sort === 'echeance',  fn ($q) => $q->orderBy('echeance'))
            ->when($request->sort === 'reference', fn ($q) => $q->orderBy('reference'))
            // Plus de tri « par valeur » : la colonne n'est plus saisie (7 dossiers anciens), et
            // l'assiette réelle se déduit du questionnaire — elle ne se trie pas en SQL.
            ->when(!in_array($request->sort, ['echeance', 'reference']), fn ($q) => $q->orderByDesc('updated_at'));

        // Stats globales (indépendantes des filtres courants)
        $parEtapeRaw = Dossier::aboutissables()->selectRaw('etape, count(*) as n')
            ->groupBy('etape')
            ->pluck('n', 'etape');

        $etapesOrdered = collect(EtapeDossier::ordered());

        $stats = [
            'total'        => Dossier::count(),
            'nonAboutis'   => Dossier::visiblePar($user)->nonAboutis()->count(),
            'enCours'      => Dossier::enCours()->count(),
            'enRetard'     => Dossier::enCours()
                                ->whereNotNull('echeance')
                                ->where('echeance', '<', $today)
                                ->count(),
            'cloturesMois' => Dossier::where('etape', 'cloture')
                                ->whereMonth('updated_at', now()->month)
                                ->whereYear('updated_at', now()->year)
                                ->count(),
            'parEtape'     => $etapesOrdered->map(fn ($e) => [
                'value' => $e->value,
                'label' => $e->label(),
                'count' => $parEtapeRaw[$e->value] ?? 0,
            ])->values(),
        ];

        $dossiers = $query->paginate(25)->withQueryString();

        // L'état « prêt à clôturer » exige l'inventaire complet du dossier (actes,
        // pièces de parties et de formalités, courriers, reçus) : impossible à obtenir
        // en withCount sans une pile de sous-requêtes polymorphes. Calculé uniquement
        // pour les dossiers de la page effectivement en Expédition — en pratique une
        // poignée — plutôt que de laisser le bouton « Avancer » actif à tort, ce qui
        // recréerait la divergence serveur/liste déjà corrigée.
        $pretsACloturer = $dossiers->getCollection()
            ->filter(fn (Dossier $d) => $d->etape === EtapeDossier::Expedition)
            ->mapWithKeys(fn (Dossier $d) => [$d->id => $this->inventaire->estCompletementVerifie($d)]);

        // Même approche pour l'Initialisation : « toutes les pièces des personnes fournies »
        // et « accord client signé » supposent de parcourir des relations polymorphes,
        // impossible en withCount. Limité aux dossiers de la page à cette étape.
        $pretsAEditer = $dossiers->getCollection()
            ->filter(fn (Dossier $d) => $d->etape === EtapeDossier::Initialisation)
            ->mapWithKeys(fn (Dossier $d) => [$d->id => $this->constitutionComplete($d)]);

        return Inertia::render('Dossiers/Index', [
            'dossiers'   => $dossiers->through(fn ($d) => [
                ...$this->dossierToArray($d),
                'etapeOrdre'  => $d->etapeOrdre(),
                'canAvancer'  => $user->can('avancer', $d),
                // Miroir de DossierStepService::verifierPrerequis() : il pilote l'état
                // du bouton « Avancer » de la liste. `match` exhaustif, sans `default`
                // — c'est un `default => true` qui laissait le bouton actif à l'étape
                // Expédition alors que le serveur y exige des documents signés.
                // Toute étape ajoutée à EtapeDossier devra être décidée ici aussi.
                'peutAvancer' => match ($d->etape) {
                    // Le dossier doit être constitué : objet, intervenants, pièces des
                    // personnes et accord signé du client.
                    EtapeDossier::Initialisation => $pretsAEditer[$d->id] ?? false,
                    // Les actes existent forcément à ce stade (générés à l'entrée en
                    // Édition) ; le double contrôle de constitution reste appliqué côté
                    // serveur pour les dossiers antérieurs au 2026-08-04.
                    EtapeDossier::Edition    => ($pretsAEditer[$d->id] ?? $this->constitutionComplete($d)) && $d->documents_count > 0,
                    EtapeDossier::Revision   => $d->revisionValidee(),
                    EtapeDossier::Signature  => $d->date_signature_client && $d->date_signature_notaire
                        && $this->stepService->anomaliesMetier($d) === [],
                    EtapeDossier::Formalites => $d->formalites_non_clos === 0,
                    // Toutes les pièces de l'inventaire doivent avoir été vérifiées
                    // dans l'onglet Archivage — la configuration « documents obligatoires
                    // par type d'acte » a été supprimée le 2026-08-04.
                    EtapeDossier::Expedition => ($pretsACloturer[$d->id] ?? false) && $this->stepService->anomaliesMetier($d) === [],
                    // Étape terminale : le bouton n'est de toute façon pas rendu
                    // (voir Dossiers/Index.jsx), mais false est la réponse juste.
                    EtapeDossier::Cloture    => false,
                },
            ]),
            'filters'    => [
                'q'         => $request->q         ?? '',
                'etape'     => $request->etape      ?? '',
                'societe'   => $request->societe    ?? '',
                'categorie' => $request->categorie  ?? '',
                'retard'    => $request->retard     ?? '',
                'non_aboutis' => $request->non_aboutis ?? '',
                'sort'      => $request->sort       ?? '',
            ],
            'etapes'     => $etapesOrdered->map(fn ($e) => ['value' => $e->value, 'label' => $e->label()]),
            'categories' => collect(CategorieActe::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->label()]),
            'stats'      => $stats,
            'brouillons' => auth()->user()->can('create', Dossier::class)
                ? DossierBrouillonController::pourUtilisateur(auth()->id())
                : [],
        ]);
    }

    public function create()
    {
        $this->authorize('create', Dossier::class);

        return Inertia::render('Dossiers/Create', [
            // Plus de liste d'actes ici : elle venait de `TypeActe::modeles()`, donc de l'ancienne
            // colonne `type_acte_id`, et annonçait autre chose que ce qui serait généré. L'assistant
            // interroge désormais `/types-actes/{id}/actes-prevus`, qui tient compte des variantes
            // décidées — impossible à connaître au moment de charger cette page.
            'typesActes' => TypeActe::actif()->get()->groupBy(fn ($t) => $t->categorie->value)->map(fn ($group) => $group->map(fn ($t) => [
                'id'          => $t->id,
                'code'        => $t->code,
                'label'       => $t->label,
                'categorie'   => $t->categorie->value,
                'delai_jours' => $t->delai_jours,
                'description' => $t->description,
            ])),
            'notaires'   => User::withRole('notaire')->where('actif', true)->get(['id', 'name', 'initiales']),
            'reviseurs'  => User::withRole('reviseur')->where('actif', true)->get(['id', 'name', 'initiales']),
            'formalistes' => User::withRole('formaliste')->where('actif', true)->get(['id', 'name', 'initiales']),
            'defauts'    => Setting::defaultAssignees(),
            'piecesRequises' => Partie::reglesPiecesRequises(),
            // Saisies inachevées de l'utilisateur, proposées à la reprise en tête
            // de l'assistant (voir DossierBrouillonController).
            'brouillons' => DossierBrouillonController::pourUtilisateur(auth()->id()),
            // Règles légales par type d'acte de société (CR juillet 2026) : capital
            // minimum, associé unique, commissaire aux comptes, responsabilité. Exposées
            // pour **guider** la saisie — sans quoi elles ne se découvriraient qu'au moment
            // du blocage. Dérivées de l'enum, jamais dupliquées en JavaScript.
            'reglesParTypeActe' => TypeActe::actif()->get()
                ->mapWithKeys(fn (TypeActe $t) => [
                    $t->code => \App\Enums\FormeSociete::depuisCodeTypeActe($t->code)?->reglesApplicables(),
                ])
                ->filter()
                ->all(),
            // Règles 8 à 11 : impact statutaire, documents produits et droits d'enregistrement
            // par type de modification. Calculés depuis le 2026-08-05 mais jamais restitués —
            // on ne découvrait les actes et les coûts qu'après la création du dossier. Dérivés
            // de l'enum, jamais dupliqués en JavaScript.
            'typesModification' => TypeModificationStatutaire::toutes(),
            // Préremplissage de « Nature de la décision » (retour R05) — à la création seulement :
            // la modale de modification ouvre un instantané, qu'on ne réécrit pas.
            'natureDecision' => \App\Enums\TypeAssemblee::reglesNatureDecision(),
        ]);
    }

    /**
     * Refuse en 422 les dates de questionnaire qui décrivent une situation impossible.
     *
     * Extrait plutôt que recopié aux deux appelants (création et mise à jour du questionnaire) :
     * c'est exactement la duplication qui a produit les quatre divergences du rendu de champ.
     *
     * @param  array<string, mixed> $donnees
     */
    private function refuserDatesIncoherentes(array $donnees): void
    {
        $erreurs = app(\App\Services\CoherenceDonneesService::class)->erreurs($donnees);

        if ($erreurs !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($erreurs);
        }
    }

    /**
     * Refuse une forme juridique hors liste sur un dossier qui porte sur une société existante.
     *
     * Le serveur prenait n'importe quel texte (SOC-2026-0023, 2026-12-30), et rien de ce qui dépend de
     * la forme ne s'appliquait plus, en silence. La valeur déjà au registre ou au dossier passe : un
     * ancien dossier doit pouvoir se réenregistrer.
     *
     * @param  array<string, mixed> $donnees
     */
    private function refuserFormeInconnue(array $donnees, ?TypeActe $typeActe, ?int $societeId, ?Dossier $dossier = null): void
    {
        if (! in_array($typeActe?->code, ['SOC-MOD', 'SOC-DIS'], true)) {
            return;
        }

        $avant = $dossier?->questionnaire?->donnees ?? [];

        foreach (['soc.forme', 'modif.forme_nouvelle'] as $cle) {
            $forme  = $donnees[$cle] ?? null;
            $admises = [
                ...($cle === 'soc.forme' ? Societe::formesAdmises() : array_column(FormeSociete::cases(), 'value')),
                $avant[$cle] ?? null,
                $cle === 'soc.forme' ? Societe::find($societeId)?->forme : null,
            ];

            if (filled($forme) && ! in_array($forme, $admises, true)) {
                $message = 'Forme juridique inconnue. Choisissez-la dans la liste : ' . implode(', ', Societe::formesAdmises()) . '.';

                throw \Illuminate\Validation\ValidationException::withMessages(["donnees.{$cle}" => [$message], $cle => [$message]]);
            }
        }
    }

    /**
     * Refuse une modification qui n'existe pas pour la forme de la société : un « gérant » pour une SA.
     *
     * Celle que le dossier portait déjà passe, pour qu'un ancien dossier reste modifiable ; elle est
     * alors signalée, et {@see \App\Services\ReglesSocieteService} arrête le dossier.
     *
     * @param  array<string, mixed> $donnees
     */
    private function refuserModificationEtrangere(array $donnees, ?TypeActe $typeActe, ?int $societeId, ?Dossier $dossier = null): void
    {
        if ($typeActe?->code !== 'SOC-MOD') {
            return;
        }

        $forme  = filled($donnees['soc.forme'] ?? null) ? $donnees['soc.forme'] : Societe::find($societeId)?->forme;
        $lire   = fn (array $d) => TypeModificationStatutaire::depuisLibelles($d['modif.types'] ?? $d['modif.type'] ?? null);
        $dejaLa = $dossier ? $lire($dossier->questionnaire?->donnees ?? []) : [];
        $refus  = array_filter(
            blank($forme) ? [] : TypeModificationStatutaire::etrangersA($lire($donnees), $forme),
            fn ($t) => ! in_array($t, $dejaLa, true),
        );

        if ($refus !== []) {
            $message = TypeModificationStatutaire::refusPourForme($refus, $forme);

            throw \Illuminate\Validation\ValidationException::withMessages(['donnees.modif.types' => [$message], 'modif.types' => [$message]]);
        }
    }

    /**
     * Refuse une dénomination sociale si une société portant ce nom a déjà dépassé
     * l'étape de formalités (officiellement créée / immatriculée au RCCM ou à l'API).
     *
     * Deux dossiers de création peuvent porter la même dénomination tant qu'aucun
     * n'a dépassé les formalités. Dès qu'un dossier dépasse les formalités, toute création ultérieure
     * d'un dossier homonyme est bloquée avec une erreur explicite (non pas un simple « déjà existant »).
     *
     * @param  array<string, mixed> $donnees
     */
    private function refuserDenominationDejaCreee(array $donnees, ?TypeActe $typeActe, ?int $exclureDossierId = null): void
    {
        if (! $typeActe || FormeSociete::depuisCodeTypeActe($typeActe->code) === null) {
            return;
        }

        $denomination = $donnees['soc.denomination'] ?? null;
        if (blank($denomination)) {
            return;
        }

        $conflit = app(\App\Services\ReglesSocieteService::class)->conflitDenomination((string) $denomination, $exclureDossierId);
        if ($conflit !== null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'donnees.soc.denomination' => [$conflit['message']],
                'soc.denomination'         => [$conflit['message']],
                'soc_denomination'         => [$conflit['message']],
            ]);
        }
    }

    public function store(
        StoreDossierRequest $request,
        \App\Services\ActesGeneratorService $generatorService,
        \App\Services\FacturationService $facturationService,
        \App\Services\FormaliteGenerationService $formaliteGenerationService
    ) {
        $donnees = $request->validated();
        $typeActe = TypeActe::find($donnees['type_acte_id']);

        // Même contrôle qu'à la mise à jour du questionnaire : un dossier ne doit pas **naître**
        // incohérent. Le brouillon, lui, reste libre — c'est une saisie en cours (décision #34).
        $this->refuserDatesIncoherentes($donnees['donnees'] ?? []);
        $this->refuserDenominationDejaCreee($donnees['donnees'] ?? [], $typeActe);

        $dossier = $this->creerDossier(
            $donnees,
            $generatorService,
            $facturationService,
            $formaliteGenerationService
        );

        // Le dossier naît en Initialisation : on atterrit sur l'onglet Informations, où se
        // trouvent l'accord client à déposer, les pièces des personnes et le questionnaire
        // — c'est le travail de cette étape. `focus=pieces` affiche une bannière sur la
        // checklist quand il y a des pièces à fournir (voir
        // DossierStepService::verifierInitialisation(), qui bloque l'avancement sans elles).
        // Dérivé de la checklist elle-même plutôt que d'une liste de rôles recopiée ici :
        // les modifications statutaires en ont ajouté quatre (cédant, cessionnaire,
        // souscripteur, gérant entrant), et une liste dupliquée aurait laissé leurs dossiers
        // atterrir sans invitation à compléter les pièces.
        $aDesPiecesAFournir = $dossier->parties
            ->contains(fn (\App\Models\Partie $partie) => $partie->piecesRequisesDefinition() !== []);

        return redirect()->route('dossiers.show', array_filter([
            'dossier' => $dossier->reference,
            'tab'     => 'informations',
            'focus'   => $aDesPiecesAFournir ? 'pieces' : null,
        ]))->with('success', "Dossier {$dossier->reference} créé — déposez l'accord du client et complétez les pièces pour passer à l'édition des actes.");
    }

    /**
     * Création d'un dossier à partir d'un tableau de données déjà validées
     * (même forme que StoreDossierRequest::rules()) — factorisé pour être
     * réutilisé par DemandeController::convertir() (conversion d'une demande
     * externe en dossier), sans dupliquer la transaction.
     */
    public function creerDossier(
        array $data,
        \App\Services\ActesGeneratorService $generatorService,
        \App\Services\FacturationService $facturationService,
        \App\Services\FormaliteGenerationService $formaliteGenerationService
    ): Dossier {
        $typeActe = TypeActe::findOrFail($data['type_acte_id']);

        $this->refuserDatesIncoherentes($data['donnees'] ?? []);
        $this->refuserDenominationDejaCreee($data['donnees'] ?? [], $typeActe);
        $this->refuserFormeInconnue($data['donnees'] ?? [], $typeActe, $data['societe_id'] ?? null);
        $this->refuserModificationEtrangere($data['donnees'] ?? [], $typeActe, $data['societe_id'] ?? null);

        // Brouillon dont ce dossier est l'aboutissement : il détient les pièces déjà
        // téléversées pendant la saisie. Chargé hors transaction, supprimé après
        // succès seulement — un rollback doit laisser le brouillon intact pour que
        // l'utilisateur puisse réessayer sans avoir tout perdu.
        $brouillon = null;
        if (!empty($data['brouillon_id'])) {
            $brouillon = \App\Models\DossierBrouillon::find($data['brouillon_id']);
        }

        $dossier = DB::transaction(function () use ($data, $typeActe, $brouillon, $generatorService, $facturationService, $formaliteGenerationService) {
            $reference = $this->genererReference($typeActe, (bool) ($data['est_test'] ?? false));

            $dossier = Dossier::create([
                'reference'     => $reference,
                'type_acte_id'  => $typeActe->id,
                'societe_id'    => $data['societe_id'] ?? null,
                'client_principal_id' => $data['client_principal_id'] ?? null,
                'etape'         => EtapeDossier::Initialisation,
                'redacteur_id'  => auth()->id(),
                'reviseur_id'   => $data['reviseur_id'] ?? null,
                'notaire_id'    => $data['notaire_id'],
                'formaliste_id' => $data['formaliste_id'] ?? null,
                'objet'         => $data['objet'],
                'valeur'        => $data['valeur'] ?? null,
                'echeance'      => $data['echeance'] ?? null,
                'urgent'        => $data['urgent'] ?? false,
                'est_test'      => $data['est_test'] ?? false,
                'notes'         => $data['notes'] ?? null,
                'pieces_vente_exigees' => DocumentsVente::concerne($typeActe->code),
            ]);

            Questionnaire::create([
                'dossier_id' => $dossier->id,
                'donnees'    => $data['donnees'] ?? [],
            ]);

            foreach ($data['parties'] ?? [] as $partieData) {
                $pieces = $partieData['pieces'] ?? [];
                // Pièces héritées d'un brouillon : déjà sur le disque privé, on les
                // rejoue par le même chemin qu'un téléversement direct (nommage,
                // hash et versionnage identiques) — voir DossierBrouillon.
                foreach ($partieData['pieces_brouillon'] ?? [] as $categorie => $chemin) {
                    if (isset($pieces[$categorie])) {
                        continue; // Un fichier fraîchement choisi prime sur le brouillon.
                    }
                    $fichier = $brouillon?->fichierPourPiece($chemin);
                    if ($fichier) {
                        $pieces[$categorie] = $fichier;
                    }
                }
                unset($partieData['pieces'], $partieData['pieces_brouillon']);

                $partie = Partie::create(array_merge(
                    ['dossier_id' => $dossier->id],
                    $this->sansRepresentation($partieData),
                ));

                $this->enregistrerPiecesPartie($partie, $pieces, $dossier->reference);

                if (filled($partieData['cle_locale'] ?? null)) {
                    $parCle[$partieData['cle_locale']] = $partie;
                }
            }

            // Seconde passe : le représentant n'existait pas quand le représenté a été créé.
            $this->resoudreRepresentations($data['parties'] ?? [], $parCle ?? []);

            // Après la résolution des représentations, qui fixe le motif et donc le jeu exigé.
            $this->reprendrePiecesConnues($dossier);

            // Avant toute génération : réaligner le questionnaire sur les fiches
            // clients rattachées. Le frontend n'envoie plus l'identité des personnes
            // liées, seulement le lien (client_id + emplacement dans le schéma) —
            // c'est ici que les balises ${pp.*}/${ger.*} attendues par les modèles
            // Word sont effectivement peuplées. Projeter après aurait obligé à
            // régénérer immédiatement tous les documents.
            $this->projection->reprojeter($dossier->load(['questionnaire', 'parties.client']));
            $dossier->load('questionnaire');

            // Une constitution de société fait naître une fiche au registre : c'est elle qui
            // permettra, plus tard, d'ouvrir un dossier de modification sur cette société sans
            // ressaisir sa dénomination, sa forme, son capital ni son siège. Une modification
            // ou une dissolution, à l'inverse, arrive avec sa `societe_id` déjà choisie.
            $this->enregistrerAuRegistreDesSocietes($dossier, $typeActe);

            // Les actes ne sont PAS générés ici : ils le sont au passage Initialisation →
            // Édition (ActesGeneratorService::genererActesDepuisModeles(), appelé par
            // DossierStepService::avancer()), donc sur un questionnaire que le client a
            // validé par son accord signé. Les générer dès la création revenait à produire
            // des actes sur des données non validées, à régénérer à la moindre correction.

            // Génération automatique de la facture (note de frais)
            // Le service déduit l'assiette du questionnaire (capital, prix, loyers…)
            // et applique les barèmes configurés en base
            $dossier->load('questionnaire');
            $facturationService->genererFacture($dossier);

            // Génération automatique des formalités à partir des barèmes marqués
            // "génère une formalité" pour ce type d'acte (table baremes)
            $formaliteGenerationService->genererFormalites($dossier);

            JournalActivite::enregistrer($dossier, 'Dossier créé', 'creation', [
                'type_acte' => $typeActe->label,
            ]);

            return $dossier;
        });

        // Le brouillon a rempli son office : ses fichiers sont désormais rattachés
        // aux parties. Supprimé avec son répertoire pour ne pas laisser d'orphelins.
        $brouillon?->supprimerAvecFichiers();

        // Hors transaction : une notification ne doit jamais partir pour un
        // dossier dont la création aurait été annulée par un rollback.
        $this->notifierAssignations($dossier);

        return $dossier;
    }

    /** Champs de représentation, résolus en seconde passe et jamais posés à la création. */
    private const CHAMPS_REPRESENTATION = [
        'representation_motif', 'representation_qualite', 'representation_titre_forme',
        'representation_titre_date', 'representation_titre_autorite', 'representation_titre_reference',
    ];

    /**
     * Le payload d'une partie, débarrassé de ce qui ne se pose qu'en seconde passe.
     *
     * `cle_locale` et `represente_par_cle` sont un vocabulaire de transport, pas des colonnes ;
     * les champs de représentation, eux, n'ont de sens qu'une fois le représentant créé.
     */
    private function sansRepresentation(array $partieData): array
    {
        foreach (['cle_locale', 'represente_par_cle', ...self::CHAMPS_REPRESENTATION] as $cle) {
            unset($partieData[$cle]);
        }

        return $partieData;
    }

    /**
     * Seconde passe : relier chaque représenté à son représentant, une fois tous créés.
     *
     * La corrélation passe par `cle_locale`, et non par un id : à la création, le représentant
     * n'en a pas encore. Le même chemin sert à l'édition — deux chemins de résolution seraient
     * deux branches de validation, et une divergence garantie.
     *
     * La validation a déjà refusé une clé inconnue (422) : l'absence dans `$parCle` ne peut
     * donc venir que d'un appel hors formulaire, et on ne pose alors rien plutôt que de délier
     * silencieusement.
     *
     * @param array<int, array<string, mixed>> $parties payload validé
     * @param array<string, Partie>            $parCle  clé locale → Partie créée ou retrouvée
     */
    private function resoudreRepresentations(array $parties, array $parCle): void
    {
        foreach ($parties as $partieData) {
            $cleRepresente = $partieData['cle_locale'] ?? null;
            $cleMandataire = $partieData['represente_par_cle'] ?? null;

            if (blank($cleRepresente) || ! isset($parCle[$cleRepresente])) {
                continue;
            }

            $partie = $parCle[$cleRepresente];

            // Décocher « se fait représenter » remet tout à null : c'est ainsi qu'on retire
            // une représentation, et c'est ce qui rend l'effacement de la projection possible.
            $valeurs = ['represente_par_partie_id' => null];
            foreach (self::CHAMPS_REPRESENTATION as $champ) {
                $valeurs[$champ] = null;
            }

            if (filled($cleMandataire) && isset($parCle[$cleMandataire])) {
                $valeurs['represente_par_partie_id'] = $parCle[$cleMandataire]->id;
                foreach (self::CHAMPS_REPRESENTATION as $champ) {
                    $valeurs[$champ] = $partieData[$champ] ?? null;
                }
            }

            $partie->update($valeurs);
        }
    }

    /**
     * Crée ou met à jour les représentants du payload, **sans jamais en supprimer**.
     *
     * Hors de la boucle `managedRoles` : celle-ci supprime toute Partie d'un rôle géré non
     * référencée, et plusieurs représentants partagent le rôle `mandataire`. La suppression est
     * confiée à `supprimerRepresentantsOrphelins()`, qui raisonne sur le graphe.
     *
     * @param array<int, array<string, mixed>> $parties
     * @param array<string, Partie>            $parCle  enrichi au passage
     */
    private function synchroniserRepresentants(Dossier $dossier, array $parties, array &$parCle): void
    {
        $existants = $dossier->parties()
            ->where('role', MotifRepresentation::ROLE)
            ->get()
            ->keyBy('id');

        foreach ($parties as $partieData) {
            if (($partieData['role'] ?? null) !== MotifRepresentation::ROLE) {
                continue;
            }

            $partieId  = $partieData['partie_id'] ?? null;
            $pieces    = $partieData['pieces'] ?? [];
            $attributs = $this->sansRepresentation($partieData);
            unset($attributs['partie_id'], $attributs['pieces'], $attributs['pieces_brouillon']);

            if ($partieId && $existants->has($partieId)) {
                $partie = $existants[$partieId];
                $partie->update($attributs);
            } else {
                $partie = Partie::create(array_merge(['dossier_id' => $dossier->id], $attributs));
            }

            $this->enregistrerPiecesPartie($partie, $pieces, $dossier->reference);

            if (filled($partieData['cle_locale'] ?? null)) {
                $parCle[$partieData['cle_locale']] = $partie;
            }
        }
    }

    /**
     * Supprime les représentants que plus personne ne désigne.
     *
     * Un mandataire n'existe que par le lien qui le désigne : dès qu'aucune partie ne le
     * référence, il n'a plus de raison d'être au dossier — et sa checklist de pièces
     * continuerait sinon de bloquer la sortie d'Initialisation pour une personne révoquée.
     */
    private function supprimerRepresentantsOrphelins(Dossier $dossier): void
    {
        $designes = $dossier->parties()
            ->whereNotNull('represente_par_partie_id')
            ->pluck('represente_par_partie_id')
            ->unique()
            ->all();

        $dossier->parties()
            ->where('role', MotifRepresentation::ROLE)
            ->when($designes !== [], fn ($q) => $q->whereNotIn('id', $designes))
            ->get()
            ->each
            ->supprimerAvecPieces();
    }

    /**
     * Enregistre les pièces déposées pour une personne, en créant la version.
     *
     * Partagée par la création du dossier et la resynchronisation du questionnaire. Elle
     * existait en double, et seule la branche « nouvelle partie » de la seconde l'appliquait :
     * une pièce déposée pour une personne déjà enregistrée disparaissait sans un mot.
     *
     * `firstOrCreate` sur la catégorie : redéposer une pièce déjà présente doit produire une
     * **nouvelle version**, pas un second DocumentFichier de même catégorie — que
     * `piecesChecklist()` (un `keyBy('categorie')`) ferait alors disparaître au hasard.
     *
     * @param array<string, mixed> $pieces catégorie → fichier téléversé
     */
    /**
     * Reprend, pour chaque personne liée à une fiche client, les pièces encore manquantes qu'elle
     * a déjà fournies dans un autre dossier (retour R08, 2026-11-16).
     *
     * « Lorsque je sélectionne les clients qui existent déjà pendant la création d'un dossier,
     * n'oublie pas les fichiers qui leur sont liés » : la reprise n'existait qu'**après** création,
     * bouton par bouton sur la fiche dossier. Elle se fait désormais d'office, ici, côté serveur :
     *
     *  - aucun identifiant de pièce ne transite par le navigateur — on ne peut pas faire copier
     *    la pièce d'un autre client en forgeant une requête ;
     *  - **un fichier choisi à l'écran l'emporte** : seules les pièces encore absentes après
     *    `enregistrerPiecesPartie()` sont reprises ;
     *  - la procuration n'est jamais reprise (`Partie::PIECES_NON_REPRENABLES`) : elle vaut pour un
     *    acte déterminé.
     *
     * Même règle et même copie physique que le bouton « Reprendre » (`Partie::reprendrePiece()`,
     * version `source = 'reprise'`) : un seul comportement pour le même geste.
     */
    private function reprendrePiecesConnues(Dossier $dossier): void
    {
        foreach ($dossier->parties()->whereNotNull('client_id')->with('pieces.versionActuelle')->get() as $partie) {
            foreach ($partie->piecesReprenables() as $categorie => $reprise) {
                $source = DocumentFichier::with('versionActuelle')->find($reprise['piece_id']);
                if ($source) {
                    $partie->reprendrePiece($categorie, $source);
                }
            }
        }
    }

    private function enregistrerPiecesPartie(Partie $partie, array $pieces, string $reference): void
    {
        if ($pieces === []) {
            return;
        }

        $requis = $partie->piecesRequisesDefinition();

        foreach ($pieces as $categorie => $fichier) {
            $piece = $partie->pieces()->firstOrCreate(
                ['categorie' => $categorie],
                ['nom' => $requis[$categorie] ?? 'Pièce', 'est_requis' => true],
            );

            $piece->nouvelleVersion($fichier, 'parties/' . $reference);
        }
    }

    /** @return array<int, string>|null les documents que l'utilisateur peut produire ici ; `null` = tous */
    private function typesProductibles(Dossier $dossier): ?array
    {
        $user = auth()->user();

        return $user ? app(\App\Policies\DossierPolicy::class)->typesProductibles($user, $dossier) : [];
    }

    /**
     * Actes prévus par la configuration mais absents du dossier.
     *
     * Comparaison par `nom`, la même que la génération utilise pour ne pas écraser un acte déjà
     * produit : les deux doivent voir le même ensemble, sinon l'encart annoncerait un acte que le
     * bouton ne produirait pas.
     *
     * Seuls les actes **ayant un gabarit** y figurent : un rôle attendu sans gabarit relève de la
     * configuration, pas du dossier, et la vue Processus le signale déjà.
     *
     * @return array<int, array{nom: string, type_document: string}>
     */
    private function actesManquants(Dossier $dossier, \App\Services\ActesGeneratorService $generateur): array
    {
        $types = $this->typesProductibles($dossier);
        if ($types === []) {
            return [];
        }

        $dossier->loadMissing('documents', 'questionnaire', 'typeActe');
        // Un acte resté sans fichier redevient « à produire » dès que son modèle est chargé.
        $attendent = $dossier->documents->filter->attendSonModele()->pluck('nom')->all();
        $presents  = $dossier->documents->pluck('nom')->diff($attendent)->all();

        return collect($generateur->actesPrevusPour($dossier))
            ->filter(fn (array $a) => $a['a_gabarit'] && ($types === null || in_array($a['type_document'], $types, true)) && ! in_array($a['nom'], $presents, true))
            ->reject(fn (array $a) => in_array($a['nom'], $attendent, true) && ! \App\Support\CheminModele::existe($a['modele']?->chemin_fichier))
            ->map(fn (array $a) => ['nom' => $a['nom'], 'type_document' => $a['type_document']])
            ->values()
            ->all();
    }

    /**
     * Crée la fiche du registre d'une société qui vient d'être constituée.
     *
     * Ne fait rien si le dossier n'est pas une constitution de société (une modification ou
     * une dissolution porte sur une société **préexistante**, dont la fiche est choisie dans
     * l'assistant), si le dossier est déjà rattaché, ou si la dénomination est absente : une
     * fiche sans nom ne serait retrouvable par personne.
     *
     * Une dénomination déjà au registre est **réutilisée** plutôt que dupliquée. Cela ne
     * contredit pas la règle 4 (« la dénomination doit être unique ») : celle-ci est vérifiée
     * de façon bloquante par ReglesSocieteService avant l'avancement du dossier, et le
     * registre ne doit pas, lui, se remplir de doublons entre-temps.
     */
    private function enregistrerAuRegistreDesSocietes(Dossier $dossier, TypeActe $typeActe): void
    {
        if ($typeActe->categorie !== CategorieActe::Societe) {
            return;
        }

        // Fiche déjà rattachée — cas d'une modification ou d'une dissolution. Rien à créer, mais
        // le questionnaire peut porter des informations que la fiche n'avait pas : les champs
        // `soc.*` non renseignés au registre restent saisissables dans l'assistant précisément
        // pour cela (`MICH SARL` y était sans numéro RCCM, pourtant obligatoire à l'acte). Sans
        // cette reprise, la saisie ne vivrait que dans ce dossier et le suivant la redemanderait.
        if ($dossier->societe_id !== null) {
            $this->completerFicheSociete($dossier);

            return;
        }

        $forme        = FormeSociete::depuisCodeTypeActe($typeActe->code);
        $donnees      = $dossier->questionnaire?->donnees ?? [];
        $denomination = $donnees['soc.denomination'] ?? null;

        if (blank($denomination)) {
            return;
        }

        // Rapprochement en PHP et non en SQL : la normalisation (casse, espaces multiples)
        // doit être identique à celle de la règle 4, qui vit dans Societe. Volume attendu de
        // quelques centaines de fiches — même arbitrage que
        // ReglesSocieteService::verifierDenominationUnique().
        $cible     = Societe::normaliserDenomination($denomination);
        $existante = Societe::all()->first(
            fn (Societe $s) => Societe::normaliserDenomination($s->denomination) === $cible
        );

        // Une société existante n'est réutilisée que si elle n'appartient pas à un autre dossier
        // de constitution distinct en cours : deux dossiers en cours de création peuvent porter
        // la même dénomination tant qu'aucun n'a dépassé les formalités, et chacun conserve sa propre fiche.
        if ($existante && (! $existante->dossier_id || $existante->dossier_id === $dossier->id)) {
            $dossier->update(['societe_id' => $existante->id]);

            return;
        }

        // L'ouverture d'une succursale crée aussi sa fiche : sans forme ni origine (avant le 2026-12-30),
        // la modifier ensuite réclamait des statuts qu'elle n'a pas.
        $ouverture = $typeActe->code === 'SOC-SUC';

        // `dossier_id` n'est posé que par une **constitution** : c'est le dossier qui a créé la
        // société. Une modification ou une dissolution sur une société hors registre crée bien sa
        // fiche — sans quoi la saisie ne servirait qu'une fois et le dossier suivant la
        // redemanderait — mais sans s'en déclarer l'origine. C'est aussi ce qui fait que son
        // dossier constitutif reste exigé (`Societe::exigePiecesConstitutives()`).
        $societe = Societe::create([
            ...Societe::depuisQuestionnaire($donnees, $forme?->value ?? ($ouverture ? Societe::FORME_SUCCURSALE : null)),
            'dossier_id' => $forme || $ouverture ? $dossier->id : null,
        ]);
        $dossier->update(['societe_id' => $societe->id]);
    }

    /**
     * Reporte au registre les informations que la fiche rattachée n'avait pas.
     *
     * Jamais d'écrasement (voir {@see Societe::completerDepuisQuestionnaire()}) : corriger une
     * valeur déjà au registre relève d'une modification statutaire, appliquée par
     * `SocieteMutationService` à l'entrée en Expédition, pas d'un formulaire de création.
     *
     * Journalisé sur le dossier : une fiche de référence qui change sans trace n'est pas
     * acceptable — même exigence que pour la mise à jour d'une fiche client depuis le Répertoire.
     */
    private function completerFicheSociete(Dossier $dossier): void
    {
        $societe = $dossier->societe;
        $donnees = $dossier->questionnaire?->donnees ?? [];

        if (!$societe || $donnees === []) {
            return;
        }

        $ajouts = $societe->completerDepuisQuestionnaire($donnees);

        if ($ajouts === []) {
            return;
        }

        JournalActivite::enregistrer(
            $dossier,
            sprintf(
                'Fiche société « %s » complétée au registre depuis ce dossier : %s',
                $societe->denomination,
                implode(', ', array_keys($ajouts)),
            ),
            'modification',
            ['societe_id' => $societe->id, 'champs_ajoutes' => $ajouts],
        );
    }

    public function edit(Dossier $dossier)
    {
        return redirect()->route('dossiers.show', $dossier->reference);
    }

    public function show(
        Dossier $dossier,
        \App\Services\ReglesSocieteService $reglesSociete,
        \App\Services\ActesGeneratorService $generateur,
    )
    {
        $this->authorize('view', $dossier);

        $dossier->load([
            'typeActe', 'societe.dossier:id,reference', 'societe.piecesConstitutives.versionActuelle',
            'clientPrincipal',
            'redacteur', 'reviseur', 'notaire', 'formaliste',
            'questionnaire', 'documents.versionActuelle', 'documents.versions.creePar', 'documents.signeCachetePar', 'revision.reviseur', 'revision.points',
            'formalites.pieces.versionActuelle', 'formalites.dependDe', 'formalites.dependants',
            'parties.client', 'parties.pieces.versionActuelle', 'journal.user',
            'factures.lignes', 'factures.paiements.recu', 'factures.paiements.enregistrePar',
            'decaissements.enregistrePar',
            'versementsPrix.quittance', 'versementsPrix.enregistrePar',
            'courriers.redacteur', 'courriers.signeCachetePar',
        ]);

        return Inertia::render('Dossiers/Show', [
            'dossier'    => [
                ...$this->dossierDetailToArray($dossier),
                // Actes que la configuration prévoit et qui ne sont pas au dossier. Corriger un
                // rattachement de gabarit ne réveille pas les dossiers existants — c'est voulu, une
                // correction ne doit pas modifier en silence les dossiers d'autres clercs — mais
                // l'écart doit se voir, sinon un acte manquant reste invisible.
                'actesManquants' => $this->actesManquants($dossier, $generateur),
                'actesAbsents' => $this->typesProductibles($dossier) === [] ? [] : array_values(array_filter(
                    app(\App\Services\ActesRequisService::class)->absents($dossier),
                    fn (array $a) => ! $a['productible'],
                )),
                'lignesSansActe' => app(\App\Services\ActesRequisService::class)->lignesSansActe($dossier),
                'documentsVente' => DocumentsVente::pourDossier($dossier, $this->typesProductibles($dossier)),
                'suiviPrix'      => \App\Support\SuiviPrixVente::pourEcran($dossier),
                'signataires'    => SignaturesVente::pourEcran($dossier),
                'heritiersMineurs' => \App\Support\ControlesSuccession::pourEcran($dossier),
                'alertesVente'   => \App\Support\AlertesVente::pour($dossier),
                'factureVente'   => \App\Support\FacturationVente::pourEcran($dossier),
                'depotFoncier'   => $dossier->typeActe?->code === 'VTE-IMM' ? [
                    'bordereau_numero' => $dossier->bordereau_numero,
                    'registre_numero'  => $dossier->registre_numero,
                    'registre_date'    => $dossier->registre_date?->toDateString(),
                ] : null,
            ],
            'can'        => [
                'update'          => auth()->user()->can('update', $dossier),
                'modifierObjet'   => auth()->user()->can('modifierObjet', $dossier),
                'avancer'       => auth()->user()->can('avancer', $dossier),
                'declarerNonAbouti' => auth()->user()->can('declarerNonAbouti', $dossier),
                'rouvrir'         => auth()->user()->can('rouvrir', $dossier),
                'reviser'         => auth()->user()->can('reviser', $dossier),
                'gererFormalites' => auth()->user()->can('gererFormalites', $dossier),
                'gererFacturation' => auth()->user()->can('gererFacturation', $dossier),
                'genererDocuments' => auth()->user()->can('genererDocuments', $dossier),
                'choisirDocuments' => auth()->user()->can('choisirDocuments', $dossier),
                'produireQuittance' => auth()->user()->can('produireQuittance', $dossier),
                'gererPrixVente'    => auth()->user()->can('gererPrixVente', $dossier),
                // Dépôt des pièces des personnes : Initialisation comprise, contrairement à
                // `genererDocuments` — c'est l'étape qui les exige pour être franchie.
                'gererPieces'      => auth()->user()->can('gererPieces', $dossier),
                // Étapes différentes de `update` : le questionnaire et les parties ne se
                // modifient qu'en Édition, les signatures qu'à l'étape Signature.
                'modifierQuestionnaire' => auth()->user()->can('modifierQuestionnaire', $dossier),
                'enregistrerSignatures' => auth()->user()->can('enregistrerSignatures', $dossier),
                'cloturerDocuments' => auth()->user()->can('cloturerDocuments', $dossier),
                'genererCourriers' => auth()->user()->can('genererCourriers', $dossier),
                'reassigner'      => auth()->user()->can('reassigner', $dossier),
                'delete'          => auth()->user()->can('delete', $dossier),
                'validerRevision'  => $dossier->revision && auth()->user()->can('valider', $dossier->revision),
                'renvoyerRevision' => $dossier->revision && auth()->user()->can('renvoyer', $dossier->revision),
            ],
            'motifsNonAbouti' => MotifNonAbouti::options(),
            // Les banques de l'étude, pour l'en-tête de la facture : le numéro suit la banque choisie.
            'comptesBancaires' => \App\Models\CompteBancaire::actifs()->get()->map->versArray()->values(),
            'reviseurs'   => User::withRole('reviseur')->where('actif', true)->get(['id', 'name']),
            'formalistes' => User::withRole('formaliste')->where('actif', true)->get(['id', 'name']),
            'notaires'    => User::withRole('notaire')->where('actif', true)->get(['id', 'name']),
            // La même règle qu'à la création, et servie par le même accesseur. Elle n'était
            // **pas** passée ici : la modale d'édition du questionnaire lisait donc une prop
            // absente, et ajouter une personne depuis un dossier existant n'offrait jamais de
            // déposer ses pièces. Create et Show ne montraient pas la même chose.
            'piecesRequises' => Partie::reglesPiecesRequises($dossier),
            // Impact statutaire, actes produits et formalités à venir d'un dossier de
            // modification (`null` pour tout autre type d'acte). Calculé depuis le
            // 2026-08-05 mais jamais affiché : le clerc ne pouvait pas savoir, en consultant
            // le dossier, pourquoi tel acte y figure et tel autre non.
            'modificationStatutaire' => $reglesSociete->modificationStatutaire($dossier),
            // Nécessaire ici aussi : la modale d'édition du questionnaire en tire les
            // incompatibilités entre modifications (`incompatiblesAvec`). Sans cette prop, les
            // combinaisons interdites à la création redeviendraient saisissables après coup.
            'typesModification' => TypeModificationStatutaire::toutes(),
            // Fiche du registre sur laquelle porte le dossier — l'état de la société tel que
            // le dossier l'a figé au rattachement.
            'societe' => $dossier->societe ? [
                ...$dossier->societe->only([
                    'id', 'denomination', 'sigle', 'forme', 'rccm_numero', 'nif',
                    'capital_chiffres', 'nombre_parts', 'siege_quartier', 'siege_commune',
                    'siege_ville', 'objet_social', 'derniere_modification_at',
                ]),
                'nom_complet' => $dossier->societe->nomComplet(),
                'forme_label' => $dossier->societe->formeLabel(),
                'dossier_origine' => $dossier->societe->dossier?->only(['id', 'reference']),
                // Une société constituée par l'étude n'a rien à fournir : son dossier d'origine
                // contient déjà statuts, PV, RCCM et DNSV. La checklist ne concerne que les autres.
                'exige_pieces' => $dossier->societe->exigePiecesConstitutives(),
                'pieces' => $dossier->societe->exigePiecesConstitutives()
                    ? $dossier->societe->piecesConstitutivesChecklist()
                    : [],
                // Le modal d'édition du questionnaire propose les mêmes personnes que
                // l'assistant de création : désigner le requérant d'une dissolution ne doit
                // pas être plus difficile après coup qu'à la création.
                'personnesConnues' => $dossier->societe->personnesConnuesPourEcran(),
            ] : null,
        ]);
    }

    public function update(UpdateDossierRequest $request, Dossier $dossier)
    {
        $this->authorize('update', $dossier);

        $data = $request->validated();

        if (!auth()->user()->can('reassigner', $dossier)) {
            unset($data['notaire_id'], $data['reviseur_id'], $data['formaliste_id']);
        }

        $assignationsAvant = $dossier->only(array_keys(self::ROLES_ASSIGNABLES));
        $testAvant = $dossier->est_test;

        $dossier->update($data);

        if ($testAvant !== $dossier->est_test) {
            JournalActivite::enregistrer($dossier, $dossier->est_test ? 'Dossier marqué « test »' : 'Dossier redevenu réel', 'modification', []);
        }
        // La certification en cours gardait l'ancien nom (2026-12-30).
        if ($dossier->reviseur_id !== $assignationsAvant['reviseur_id']) {
            $dossier->revision?->suivreLeDossier($dossier);
            $nom = fn (?int $id) => User::find($id)?->name ?? 'personne';
            JournalActivite::enregistrer($dossier, "Certificateur changé : {$nom($assignationsAvant['reviseur_id'])} → {$nom($dossier->reviseur_id)}", 'modification', []);
        }

        JournalActivite::enregistrer($dossier, 'Informations du dossier mises à jour', 'modification', []);

        $this->notifierAssignations($dossier, $assignationsAvant);

        return back()->with('success', 'Dossier mis à jour.');
    }

    public function updateQuestionnaire(
        Request $request,
        Dossier $dossier,
        \App\Services\ClientProjectionService $projection,
    ) {
        // `modifierQuestionnaire` et non `update` : cette action régénère les actes, elle
        // ne doit donc pas être possible après la validation de la certification (voir
        // DossierPolicy::modifierQuestionnaire).
        $this->authorize('modifierQuestionnaire', $dossier);

        $validated = $request->validate([
            'donnees'         => ['required', 'array'],
            'managedRoles'    => ['nullable', 'array'],
            // Le rôle des représentants est exclu : la boucle par rôle supprime toute Partie
            // non référencée, et plusieurs mandataires le partagent. Leur cycle de vie passe
            // par le ramasse-miettes du graphe. `getManagedClientRoles()` ne le renvoie pas,
            // mais une règle ne peut pas ne vivre que dans le formulaire — un payload forgé
            // contournerait la protection.
            'managedRoles.*'  => ['string', 'max:100', Rule::notIn([MotifRepresentation::ROLE])],
            ...StoreDossierRequest::partiesRules(),
        ], StoreDossierRequest::partiesMessages());

        // La cohérence des liens de représentation ne s'exprime pas champ par champ : il faut
        // voir le tableau entier. Branchée ici comme dans StoreDossierRequest, par le même
        // appel — trois appelants partagent partiesRules(), une closure recopiée divergerait.
        $verificateur = \Illuminate\Support\Facades\Validator::make(
            $request->all(),
            StoreDossierRequest::partiesRules(),
            StoreDossierRequest::partiesMessages(),
        );
        StoreDossierRequest::validerRepresentations($verificateur);
        if ($verificateur->errors()->isNotEmpty()) {
            throw new \Illuminate\Validation\ValidationException($verificateur);
        }

        // `donnees` n'était validé que dans sa forme (`array`) : toute la cohérence du questionnaire
        // vivait dans le navigateur, et une pièce expirant avant sa délivrance entrait sans un mot.
        // Voir CoherenceDonneesService pour ce qui est vérifié — et pourquoi les champs obligatoires
        // ne le sont pas.
        $this->refuserDatesIncoherentes($validated['donnees']);
        $this->refuserDenominationDejaCreee($validated['donnees'], $dossier->typeActe, $dossier->id);
        $this->refuserFormeInconnue($validated['donnees'], $dossier->typeActe, $dossier->societe_id, $dossier);
        $this->refuserModificationEtrangere($validated['donnees'], $dossier->typeActe, $dossier->societe_id, $dossier);

        $facturation = app(\App\Services\FacturationService::class);
        $tarifAvant  = $facturation->tarification($dossier);

        // ⚠️ `$projection` **doit** être capturé : il est appelé plus bas dans cette closure
        // (`reprojeter`). Son absence faisait échouer tout enregistrement du questionnaire par une
        // ErrorException « Undefined variable », dans la transaction — donc annulée en silence, la
        // saisie perdue et un 500 renvoyé à l'écran.
        DB::transaction(function () use ($dossier, $validated, $projection) {
            if ($dossier->questionnaire) {
                $dossier->questionnaire->update(['donnees' => $validated['donnees']]);
            } else {
                Questionnaire::create(['dossier_id' => $dossier->id, 'donnees' => $validated['donnees']]);
            }

            // Correspondance par partie_id (transmis par le frontend, voir attachPartieIds()
            // dans Show.jsx) plutôt que par position : préserve l'id des Partie déjà
            // existantes — donc leurs pièces déjà téléversées, rattachées par documentable_id
            // sans contrainte FK — même en cas de réordonnancement ou de suppression d'un
            // item au milieu de la liste (un simple index-à-index s'y ferait piéger). Un item
            // sans partie_id (nouvellement ajouté dans cette session d'édition) est créé ;
            // toute Partie existante non référencée dans le nouveau payload est supprimée.
            $parCle = [];

            $managedRoles = $validated['managedRoles'] ?? [];
            foreach ($managedRoles as $role) {
                $existantes   = $dossier->parties()->where('role', $role)->get()->keyBy('id');
                $nouvelles    = collect($validated['parties'] ?? [])->where('role', $role)->values();
                $idsConserves = [];

                foreach ($nouvelles as $partieData) {
                    $partieId = $partieData['partie_id'] ?? null;
                    unset($partieData['partie_id']);

                    $pieces = $partieData['pieces'] ?? [];
                    unset($partieData['pieces']);

                    $attributs = $this->sansRepresentation($partieData);

                    if ($partieId && $existantes->has($partieId)) {
                        $partie = $existantes[$partieId];
                        $partie->update($attributs);
                        $idsConserves[] = $partieId;
                    } else {
                        $partie = Partie::create(array_merge(['dossier_id' => $dossier->id], $attributs));
                        $idsConserves[] = $partie->id;
                    }

                    if (filled($partieData['cle_locale'] ?? null)) {
                        $parCle[$partieData['cle_locale']] = $partie;
                    }

                    // Les deux branches enregistrent les pièces. Seule la création le faisait :
                    // une pièce déposée dans la modale pour une personne **déjà existante** était
                    // silencieusement jetée — le cas de toute deuxième sauvegarde.
                    $this->enregistrerPiecesPartie($partie, $pieces, $dossier->reference);
                }
                // `supprimerAvecPieces()` et non `delete()` : `pieces()` est un morphMany sans
                // contrainte FK, une suppression nue laissait les DocumentFichier, leurs versions
                // et les fichiers sur le disque.
                $existantes->whereNotIn('id', $idsConserves)->each->supprimerAvecPieces();
            }

            // Les représentants ne sont **pas** synchronisés par rôle : la boucle ci-dessus
            // supprime toute Partie d'un rôle géré qui n'est pas référencée, et un mandataire
            // dont le front aurait perdu l'id serait détruit puis recréé — avec perte de ses
            // pièces. Ils sont donc créés ou mis à jour à part, sans suppression…
            $this->synchroniserRepresentants($dossier, $validated['parties'] ?? [], $parCle);

            // …puis reliés, une fois tous présents.
            $this->resoudreRepresentations($validated['parties'] ?? [], $parCle);

            // …et enfin ramassés **par accessibilité dans le graphe** : est supprimé tout
            // représentant que plus aucune partie ne désigne. Règle dérivée de l'état réel et
            // non d'un appariement : il n'y a rien à apparier, donc rien à se tromper
            // d'apparier, et elle est idempotente.
            $this->supprimerRepresentantsOrphelins($dossier);

            // Une personne **ajoutée** par cette modale n'avait jamais la reprise d'office des
            // pièces que sa fiche a déjà fournies ailleurs : `reprendrePiecesConnues()` n'était
            // appelée qu'à la création du dossier. Désigner quelqu'un comme gérant après coup
            // rouvrait donc une liste vide, alors que sa CNI était déjà au dossier pour un autre
            // rôle — « pourquoi il me redemande les pièces de la même personne » (2026-11-27).
            //
            // Sûr à rejouer : seules les catégories **encore absentes** après
            // `enregistrerPiecesPartie()` sont reprises, un fichier choisi à l'écran l'emporte,
            // et la procuration n'est jamais reprise (`Partie::PIECES_NON_REPRENABLES`).
            $this->reprendrePiecesConnues($dossier->fresh());

            // Les parties viennent d'être resynchronisées : un rôle peut désormais
            // pointer vers une autre fiche client (ou vers une fiche fraîchement
            // corrigée). On réaligne le questionnaire sur ces fiches avant de
            // régénérer les actes, sinon les balises ${pp.*}/${ger.*} garderaient
            // l'identité de l'ancien client.
            $projection->reprojeter($dossier->fresh());

            // Un signataire ajouté après coup n'a pas signé : la date commune ne vaut plus.
            SignaturesVente::synchroniser($dossier->fresh());
        });

        // Les actes déjà générés référencent l'ancien contenu du questionnaire — on les
        // régénère depuis leur modèle pour qu'ils reflètent les réponses à jour. Les
        // documents verrouillés (signés/cachetés) ou sans modèle actif correspondant sont
        // ignorés silencieusement, comme le fait déjà genererDocuments() pour les cas non
        // applicables.
        $dossier->load(['questionnaire', 'documents']);
        $regeneres = $projection->regenererDocumentsNonVerrouilles($dossier);

        $message = $regeneres > 0
            ? "Questionnaire mis à jour — {$regeneres} document(s) régénéré(s) automatiquement."
            : 'Questionnaire mis à jour.';

        // Déposés par l'étude : gardés, mais le questionnaire ne dit plus la même chose qu'eux.
        $aVerifier = $dossier->documents->map->fresh()->filter->aVerifier()->pluck('nom')
            ->map(fn (string $nom) => \App\Support\VocabulaireSociete::nomActe($nom, app(\App\Services\ActesRequisService::class)->forme($dossier)));
        if ($aVerifier->isNotEmpty()) {
            $message .= " Fichier(s) déposé(s) gardé(s), à vérifier : {$aVerifier->implode(', ')}.";
        }

        JournalActivite::enregistrer($dossier, \Illuminate\Support\Str::limit($message, 240), 'modification', []);

        // La proforma suit : d'abord ses lignes, puis les pages des actes refaits.
        $note    = $facturation->suivreLeQuestionnaire($dossier, $tarifAvant);
        $pages   = $regeneres > 0 ? app(\App\Services\CompteurPagesActes::class)->reporterSurLaNote($dossier, $request->user(), dOffice: true) : null;
        $message = trim(implode(' ', array_filter([$message, $note, $pages])));

        $forme     = $dossier->questionnaire?->donnees['soc.forme'] ?? null ?: $dossier->societe?->forme;
        $etrangers = $dossier->typeActe?->code === 'SOC-MOD' ? TypeModificationStatutaire::etrangersA(\App\Support\StatutsMisAJour::types($dossier), $forme) : [];
        if ($etrangers !== []) {
            return back()->with('success', $message)->with('error', TypeModificationStatutaire::refusPourForme($etrangers, $forme));
        }

        // Leur modèle a disparu : le fichier en place est gardé, mais il ne suit plus le questionnaire.
        $figes = $dossier->documents->filter(fn ($d) => ! $d->est_signe_cachete && $d->modele_acte_id && ! $d->attendSonModele())
            ->filter(fn ($d) => ! \App\Support\CheminModele::existe(\App\Models\ModeleActe::find($d->modele_acte_id)?->chemin_fichier))->pluck('nom');
        if ($figes->isNotEmpty()) {
            return back()->with('success', $message)->with('error', "Modèle à téléverser : {$figes->implode(', ')} — acte non mis à jour, l'ancienne version est gardée.");
        }

        return $this->signalerActesVierges(back()->with('success', $message), $dossier);
    }

    /**
     * Fiche récapitulative du questionnaire — générée à la demande (jamais persistée en
     * GED, toujours à jour), destinée à être imprimée et signée par le client. Ouverte en
     * `inline` : le lecteur PDF natif du navigateur fournit à la fois impression et
     * téléchargement, sans UI supplémentaire à construire.
     */
    /** Le notaire passe outre le blocage des héritiers mineurs. Un mineur ajouté ensuite rebloque. */
    public function autoriserMineurs(Request $request, Dossier $dossier)
    {
        $this->authorize('autoriserMineurs', $dossier);
        $data = $request->validate(['motif' => ['required', 'string', 'min:5', 'max:1000']], [
            'motif.*' => 'Indiquez le motif de votre décision.',
        ]);

        $noms = array_column(\App\Support\ControlesSuccession::mineurs($dossier), 'nom');
        abort_if($noms === [], 422, 'Aucun héritier mineur dans ce dossier.');

        $dossier->update(['mineurs_autorises' => [
            'motif' => $data['motif'], 'par' => auth()->user()->name, 'par_id' => auth()->id(), 'le' => now()->toDateString(),
            'noms' => $noms, 'personnes' => array_map(\App\Support\SuccessionVente::cleNom(...), $noms),
        ]]);
        JournalActivite::enregistrer($dossier, 'Blocage levé pour héritier mineur (' . implode(', ', $noms) . ") : {$data['motif']}", 'modification',
            ['motif' => $data['motif'], 'personnes' => $noms]);

        return back()->with('success', 'Blocage levé, votre motif est conservé au journal.');
    }

    public function telechargerFicheRecueil(Dossier $dossier, \App\Services\FicheRecueilPdfService $ficheService)
    {
        $this->authorize('view', $dossier);

        $chemin = $ficheService->genererPdf($dossier);
        $path   = Storage::disk('public')->path($chemin);

        return response()->file($path, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Fiche-' . $dossier->reference . '.pdf"',
        ]);
    }

    /**
     * Dépôt de la fiche de recueil signée par le client — preuve d'accord bloquante pour
     * quitter l'étape Édition (DossierStepService::verifierEdition()). Contrairement
     * aux actes, ce document n'a pas d'état brouillon : le seul fichier qui existe jamais
     * pour cette catégorie est la preuve signée, verrouillée dès son dépôt (même mécanisme
     * que DocumentController::televerserSigne()). `firstOrCreate` permet de re-téléverser
     * (remplacement en cas d'erreur) sans dupliquer la ligne.
     */
    /**
     * Constate les dates de signature du client et du notaire.
     *
     * Action à part, et non deux champs de la mise à jour générique : une date de
     * signature est un fait daté, pas une propriété modifiable à volonté. Restreinte à
     * l'étape Signature (`DossierPolicy::enregistrerSignatures`) et tracée au journal —
     * auparavant, un formaliste pouvait effacer les dates d'un dossier déjà passé en
     * Formalités sans qu'aucune trace n'en subsiste.
     */
    public function enregistrerSignatures(Request $request, Dossier $dossier)
    {
        $this->authorize('enregistrerSignatures', $dossier);

        // Bornes servies par le modèle, les mêmes que les champs de l'écran (retour R09).
        ['min' => $min, 'max' => $max] = $dossier->bornesDateSignature();
        $borne = ['sometimes', 'nullable', 'date', "after_or_equal:{$min}", "before_or_equal:{$max}"];

        $data = $request->validate(
            [
                'date_signature_client' => $borne, 'date_signature_notaire' => $borne,
                // Ventes : une date par signataire, identifiant de la partie ⇒ date.
                'signataires' => ['sometimes', 'array'], 'signataires.*' => array_slice($borne, 1),
            ],
            [
                '*.after_or_equal'  => 'Une signature ne peut pas précéder la création du dossier ('
                    . \Carbon\Carbon::parse($min)->format('d/m/Y') . ').',
                '*.before_or_equal' => 'Une date de signature ne peut pas être dans le futur.',
            ],
        );

        // Tous signent le même jour : une date commune vaut encore pour chacun.
        $signataires = SignaturesVente::signataires($dossier);
        $parPartie   = $data['signataires'] ?? [];
        unset($data['signataires']);
        if ($signataires->isNotEmpty() && array_key_exists('date_signature_client', $data)) {
            $parPartie += $signataires->mapWithKeys(fn ($p) => [$p->id => $data['date_signature_client']])->all();
        }

        // Même borne que le questionnaire (`CONTRAINTES`), sur la date qui fera foi.
        $donnees = $dossier->questionnaire?->donnees ?? [];
        $pv      = \App\Support\SuccessionVente::concerne($dossier->typeActe?->code, $donnees)
            ? \App\Support\SuiviPrixVente::date($donnees['pvf.date'] ?? null) : null;
        if ($pv && collect($parPartie)->merge(array_values($data))->filter()->contains(fn ($d) => \Carbon\Carbon::parse($d)->lt($pv))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['signataires' => "Une signature ne peut pas précéder le procès-verbal du conseil de famille ({$pv->format('d/m/Y')})."]);
        }

        $dossier->update($data);
        if ($parPartie !== []) {
            SignaturesVente::enregistrer($dossier, $parPartie);
        }
        // Les délais des organismes courent de la signature, pas de l'ouverture du dossier.
        app(\App\Services\FormaliteGenerationService::class)->fixerEcheances($dossier);

        $faits = [];
        if (array_key_exists('date_signature_client', $data)) {
            $faits[] = $data['date_signature_client']
                ? 'signature du client le ' . \Carbon\Carbon::parse($data['date_signature_client'])->format('d/m/Y')
                : 'date de signature du client retirée';
        }
        if (array_key_exists('date_signature_notaire', $data)) {
            $faits[] = $data['date_signature_notaire']
                ? 'signature du notaire le ' . \Carbon\Carbon::parse($data['date_signature_notaire'])->format('d/m/Y')
                : 'date de signature du notaire retirée';
        }

        foreach ($signataires->whereIn('id', array_keys($parPartie)) as $partie) {
            if (! array_key_exists('date_signature_client', $data)) {
                $date    = $parPartie[$partie->id];
                $faits[] = $date ? "signature de {$partie->nom} le " . \Carbon\Carbon::parse($date)->format('d/m/Y') : "date de signature de {$partie->nom} retirée";
            }
        }

        if ($faits) {
            JournalActivite::enregistrer(
                $dossier,
                Str::limit('Signatures — ' . implode(', ', $faits), 240),
                'signature',
                $data + ($parPartie ? ['signataires' => $parPartie] : []),
            );
        }

        return back()->with('success', 'Signatures enregistrées.');
    }

    public function televerserAccordClient(Request $request, Dossier $dossier)
    {
        // L'accord porte sur le questionnaire : le remplacer après la certification
        // reviendrait à changer la pièce qui prouve l'accord du client sur un contenu
        // déjà validé.
        $this->authorize('modifierQuestionnaire', $dossier);

        // Une pièce déclarée « sans objet » pour ce type d'acte n'a pas de carte à l'écran : la
        // route resterait une porte dérobée, et une règle ne peut pas ne vivre que dans le
        // formulaire. Le message renvoie vers l'endroit où l'on change d'avis.
        if ($dossier->pieceAccordAttendue()['exigence'] === \App\Enums\ExigenceAccord::SansObjet) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'fichier' => [sprintf(
                    "Aucune pièce d'accord n'est attendue pour un dossier « %s ». Modifiez le réglage dans Paramètres → Types d'actes si ce n'est pas voulu.",
                    $dossier->typeActe?->label ?? 'de ce type',
                )],
            ]);
        }

        $request->validate(['fichier' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png']]);

        // Le nom dépend du type de dossier — une modification de statuts reçoit la décision
        // d'assemblée des associés, pas une fiche de recueil signée (voir pieceAccordAttendue()).
        $attendu = $dossier->pieceAccordAttendue();

        $document = $dossier->documents()->firstOrCreate(
            ['categorie' => $attendu['categorie']],
            ['nom' => $attendu['nom'], 'statut' => 'edite', 'created_by_id' => auth()->id()]
        );

        $document->nouvelleVersion($request->file('fichier'), 'documents/' . $dossier->reference, ['source' => 'upload']);
        $document->update([
            'est_signe_cachete'    => true,
            'signe_cachete_at'     => now(),
            'signe_cachete_par_id' => auth()->id(),
            // L'accord papier porte lui aussi sur le questionnaire du jour (R23) : même règle de
            // caducité que la signature à l'écran, pour que les deux voies disent la même chose.
            'mode_signature'          => 'papier',
            'signataire'              => null,
            'empreinte_questionnaire' => \App\Support\EmpreinteQuestionnaire::calculer($dossier->questionnaire?->donnees),
        ]);

        JournalActivite::enregistrer($dossier, "« {$attendu['nom']} » téléversé", 'etape', []);

        return back()->with('success', "« {$attendu['nom']} » enregistré.");
    }

    /**
     * Signature du questionnaire **sur l'écran de l'étude** (retour R23, arbitré le 2026-11-16 :
     * à l'étude, par le client principal, l'accord papier restant possible).
     *
     * Le client relit la fiche de recueil et signe au doigt ou à la souris. Le serveur produit la
     * fiche **avec** la signature, la date, le nom du signataire et l'empreinte du questionnaire
     * approuvé, et la range comme l'accord papier : pièce verrouillée, même catégorie, même
     * contrôle bloquant. Une modification ultérieure du questionnaire rend l'accord caduc.
     *
     * Réservée à la fiche de recueil (`imprimable`) : une modification de statuts attend la
     * décision écrite des associés, qu'une signature sur notre écran ne remplace pas.
     */
    public function signerAccordClient(Request $request, Dossier $dossier, \App\Services\FicheRecueilPdfService $fiche)
    {
        $this->authorize('modifierQuestionnaire', $dossier);

        $attendu = $dossier->pieceAccordAttendue();
        if ($attendu['exigence'] === \App\Enums\ExigenceAccord::SansObjet || ! $attendu['imprimable']) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'signature' => ["« {$attendu['nom']} » ne se signe pas à l'écran : déposez le document signé."],
            ]);
        }

        $data = $request->validate([
            'signature'  => ['required', 'string', 'max:600000', 'starts_with:data:image/png;base64,'],
            'signataire' => ['required', 'string', 'max:200'],
            'approuve'   => ['accepted'],
        ], [
            'approuve.accepted' => 'Le client doit confirmer avoir relu et approuvé le questionnaire.',
        ]);

        // Une image PNG réelle, et pas vide : un tracé tient en quelques kilo-octets, une toile
        // blanche en quelques centaines d'octets.
        $png = base64_decode(substr($data['signature'], strlen('data:image/png;base64,')), true);
        $taille = $png !== false ? @getimagesizefromstring($png) : false;
        if (! $taille || $taille['mime'] !== 'image/png' || strlen($png) < 1500) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'signature' => ['La signature est vide ou illisible : faites signer le client dans le cadre.'],
            ]);
        }

        $dossier->loadMissing('questionnaire');
        $empreinte = \App\Support\EmpreinteQuestionnaire::calculer($dossier->questionnaire?->donnees);
        $signeLe   = now();

        $chemin = $fiche->genererPdf($dossier, [
            'image'      => 'data:image/png;base64,' . base64_encode($png),
            'signataire' => $data['signataire'],
            'date'       => $signeLe->format('d/m/Y à H:i'),
            'empreinte'  => $empreinte,
        ]);

        $document = $dossier->documents()->firstOrCreate(
            ['categorie' => $attendu['categorie']],
            ['nom' => $attendu['nom'], 'statut' => 'edite', 'created_by_id' => auth()->id()]
        );
        $document->nouvelleVersion($chemin, 'documents/' . $dossier->reference, [
            'source'       => 'signature_ecran',
            'nom_original' => 'Fiche-' . $dossier->reference . '-signee.pdf',
            'mime_type'    => 'application/pdf',
        ]);
        $document->update([
            'est_signe_cachete'       => true,
            'signe_cachete_at'        => $signeLe,
            'signe_cachete_par_id'    => auth()->id(),
            'mode_signature'          => 'ecran',
            'signataire'              => $data['signataire'],
            'empreinte_questionnaire' => $empreinte,
        ]);

        JournalActivite::enregistrer(
            $dossier,
            "Questionnaire signé à l'écran par {$data['signataire']}",
            'etape',
            ['empreinte' => $empreinte, 'recueilli_par' => auth()->id()],
        );

        return back()->with('success', "Questionnaire signé par {$data['signataire']}.");
    }

    public function destroy(Dossier $dossier)
    {
        $this->authorize('delete', $dossier);

        $ref = $dossier->reference;
        $dossier->delete();

        return redirect()->route('dossiers.index')
            ->with('success', "Dossier {$ref} archivé.");
    }

    public function declarerNonAbouti(Request $request, Dossier $dossier)
    {
        $this->authorize('declarerNonAbouti', $dossier);

        $donnees = $request->validate([
            'motif'     => ['required', Rule::enum(MotifNonAbouti::class)],
            'precision' => ['nullable', 'required_if:motif,' . MotifNonAbouti::Autre->value, 'string', 'max:1000'],
        ], [
            'motif.required'        => 'Indiquez pourquoi le dossier n\'a pas abouti.',
            'precision.required_if' => 'Précisez la raison.',
        ]);

        $this->stepService->declarerNonAbouti(
            $dossier, auth()->user(), MotifNonAbouti::from($donnees['motif']), $donnees['precision'] ?? null,
        );

        return back()->with('success', "Dossier {$dossier->reference} déclaré non abouti.");
    }

    public function rouvrir(Dossier $dossier)
    {
        $this->authorize('rouvrir', $dossier);

        $this->stepService->rouvrir($dossier, auth()->user());

        return back()->with('success', "Dossier rouvert à l'étape : {$dossier->etape->label()}.");
    }

    public function avancer(Dossier $dossier)
    {
        $this->authorize('avancer', $dossier);

        $dossier = $this->stepService->avancer($dossier, auth()->user());

        return $this->signalerActesVierges(
            back()->with('success', "Dossier avancé à l'étape : {$dossier->etape->label()}."),
            $dossier,
        );
    }

    /**
     * Dit à l'écran quels actes attendent leur modèle — **uniquement en Édition**, où cela se corrige.
     */
    private function signalerActesVierges(\Illuminate\Http\RedirectResponse $reponse, Dossier $dossier): \Illuminate\Http\RedirectResponse
    {
        $vierges = $dossier->etape === EtapeDossier::Edition ? $dossier->actesVierges() : [];

        return $vierges === [] ? $reponse : $reponse->with('error',
            'Modèle à téléverser pour ' . implode(', ', array_map(fn ($nom) => "« {$nom} »", $vierges))
            . " : aucun fichier n'a été produit. Chargez le modèle dans « Modèles d'actes », ou déposez l'acte établi à la main.");
    }

    /**
     * Produit les actes du dossier depuis les gabarits configurés.
     *
     * ⚠️ **Délègue au service, et ne réimplémente rien.** Cette action portait jusqu'au 2026-08-11
     * sa propre copie de la génération, et les deux avaient dérivé : elle interrogeait encore
     * `where('type_acte_id', …)` — donc ignorait les modèles partagés entre types d'actes —,
     * n'appliquait aucun filtre par modification décidée (un transfert de siège pouvait produire un
     * acte de cession) et ne connaissait pas les gabarits hérités. D'où le « Aucun modèle actif »
     * affiché alors que deux actes venaient d'être produits par l'autre chemin.
     */
    public function genererDocuments(
        Dossier $dossier,
        \App\Services\ActesGeneratorService $generatorService
    ) {
        $types = $this->typesProductibles($dossier);
        abort_if($types === [], 403);

        $resultat = $generatorService->produireActes($dossier, $types);

        // Trois situations distinctes, que l'ancien message confondait : rien de configuré est un
        // défaut de paramétrage, « déjà présents » et « n produits » sont des succès.
        if ($resultat['attendus'] === 0) {
            return back()->with(
                'error',
                "Aucun gabarit n'est configuré pour ce processus. Ouvrez Paramètres > Types d'actes pour voir ce qui est attendu et rattacher les modèles manquants.",
            );
        }

        if ($resultat['crees'] === 0) {
            return $dossier->actesVierges() === []
                ? back()->with('success', 'Tous les actes attendus sont déjà présents au dossier.')
                : $this->signalerActesVierges(back(), $dossier);
        }

        JournalActivite::enregistrer(
            $dossier,
            "{$resultat['crees']} document(s) généré(s) depuis les modèles",
            'creation',
            [],
        );

        $pages = app(\App\Services\CompteurPagesActes::class)->reporterSurLaNote($dossier, auth()->user(), dOffice: true);

        return $this->signalerActesVierges(
            back()->with('success', trim("{$resultat['crees']} document(s) généré(s) depuis les modèles. {$pages}")),
            $dossier,
        );
    }

    /**
     * Cocher ou décocher un document d'une vente. Seul l'écart à la présélection est gardé : la
     * retrouver efface le choix, et les réponses du dossier décident de nouveau.
     */
    public function choisirDocument(Request $request, Dossier $dossier)
    {
        $this->authorize('choisirDocuments', $dossier);

        $dossier->loadMissing('questionnaire', 'typeActe', 'documents');
        $connus = array_column(DocumentsVente::pourDossier($dossier)['documents'], 'type');
        $types  = $this->typesProductibles($dossier);

        $data = $request->validate([
            'type'  => ['required', 'string', Rule::in($types === null ? $connus : array_intersect($connus, $types))],
            'coche' => ['required', 'boolean'],
        ], ['type.in' => 'Ce document ne peut pas être choisi à cette étape.']);

        $coche = (bool) $data['coche'];
        $choix = $dossier->documents_choisis ?? [];
        [$preselectionne] = DocumentsVente::preselection($data['type'], $dossier->questionnaire?->donnees ?? [], $dossier->etape);
        if ($coche === $preselectionne) {
            unset($choix[$data['type']]);
        } else {
            $choix[$data['type']] = $coche;
        }
        $dossier->update(['documents_choisis' => $choix ?: null]);

        $label = \App\Models\ModeleActe::TYPES_DOCUMENT[$data['type']] ?? $data['type'];
        JournalActivite::enregistrer($dossier, "« {$label} » " . ($coche ? 'ajouté aux' : 'retiré des') . ' documents du dossier', 'modification', []);

        return back();
    }

    /** Ce que les actes d'une vente laisseraient en pointillés, avant de les générer (module Vente). */
    public function champsManquants(Dossier $dossier, \App\Services\ActesGeneratorService $generateur)
    {
        $this->authorize('view', $dossier);
        $dossier->loadMissing('typeActe');
        abort_unless(DocumentsVente::concerne($dossier->typeActe?->code), 404);

        return response()->json(['actes' => $generateur->champsManquants($dossier)]);
    }

    /** Une quittance de plus, à la demande (module Vente). */
    public function produireQuittance(
        Request $request,
        Dossier $dossier,
        \App\Services\ActesGeneratorService $generateur,
        \App\Services\NumerotationActes $numerotation,
    ) {
        $this->authorize('produireQuittance', $dossier);

        $dossier->loadMissing('questionnaire', 'typeActe', 'documents');
        $data = $request->validate([
            'modele_acte_id' => ['required', Rule::in(array_column(DocumentsVente::pourDossier($dossier)['quittances'], 'id'))],
            // Un versement **de ce dossier** : la quittance prend son montant, sa date et son chèque.
            'versement_id'   => ['nullable', Rule::exists('versements_prix', 'id')->where('dossier_id', $dossier->id)->whereNull('quittance_id')],
        ], [
            'modele_acte_id.in'   => "Ce modèle de quittance n'est pas disponible pour ce dossier.",
            'versement_id.exists' => 'Ce versement a déjà sa quittance.',
        ]);

        // Une quittance atteste un versement : s'il y en a un sans la sienne, c'est de lui qu'il s'agit.
        $modele = \App\Models\ModeleActe::findOrFail($data['modele_acte_id']);
        $versement = \App\Models\VersementPrix::find($data['versement_id'] ?? null);
        if (! $versement) {
            $libres = $dossier->versementsPrix()->whereNull('quittance_id')->get()
                ->filter(fn ($v) => DocumentsVente::memeQuittance($modele->nom, $v->nature));
            if ($libres->count() > 1) {
                return back()->withErrors(['versement_id' => 'Plusieurs versements attendent leur quittance : produisez-la depuis « Prix de vente », sur le versement concerné.']);
            }
            $versement = $libres->first();
        }

        // Après la signature, les actes sont déjà numérotés : la quittance l'est aussitôt. Sans
        // initiales, pas de numéro possible — autant le dire avant de la créer.
        $aNumeroter = $dossier->etape->ordre() >= EtapeDossier::Formalites->ordre();
        if ($aNumeroter && ! $dossier->est_test && auth()->user()->initialesSaisies() === null) {
            return back()->with('error', 'Vos initiales manquent : la quittance ne peut pas être numérotée. Un administrateur les saisit dans Paramètres > Utilisateurs.');
        }

        $quittance = $generateur->produireQuittance($dossier, $modele, $versement);
        if (! $quittance) {
            return back()->with('error', "Modèle à téléverser : « {$modele->nom} » n'a pas été produite. Chargez son modèle Word dans « Modèles d'actes ».");
        }
        if ($aNumeroter) {
            $numerotation->attribuer($dossier, auth()->user());
            $numerotation->apposer($dossier, auth()->user());
        }
        JournalActivite::enregistrer($dossier, "« {$quittance->nom} » générée", 'generation', []);

        return $this->signalerActesVierges(back()->with('success', "« {$quittance->nom} » générée."
            . ($versement ? '' : ' Aucun versement enregistré : complétez les pointillés, ou enregistrez-le dans « Prix de vente » et produisez-la de là.')), $dossier);
    }

    private function genererReference(TypeActe $typeActe, bool $test = false): string
    {
        // Un dossier de test a sa propre suite, « TEST-VTE-2026-0001 ».
        $prefixe = ($test ? 'TEST-' : '') . $typeActe->prefixe_reference;
        $annee   = date('Y');
        $last    = Dossier::where('reference', 'like', "{$prefixe}-{$annee}-%")
            ->orderByDesc('reference')
            ->value('reference');

        $seq = 1;
        if ($last) {
            $parts = explode('-', $last);
            $seq   = (int) end($parts) + 1;
        }

        return sprintf('%s-%s-%04d', $prefixe, $annee, $seq);
    }

    private function dossierToArray(Dossier $d): array
    {
        return [
            'id'         => $d->id,
            'reference'  => $d->reference,
            'objet'      => $d->objet,
            'etape'      => ['value' => $d->etape->value, 'label' => $d->etape->label()],
            'etapeSuivante' => $d->etape->suivante()
                ? ['value' => $d->etape->suivante()->value, 'label' => $d->etape->suivante()->label()]
                : null,
            'typeActe'   => $d->typeActe ? ['label' => $d->typeActe->label, 'categorie' => $d->typeActe->categorie?->value, 'code' => $d->typeActe->code] : null,
            // `id` indispensable : la modale « Modifier » s'initialise sur `notaire.id`. Sans lui
            // (constaté le 2026-11-18), la liste « Notaire » partait de « Aucun » alors que
            // l'en-tête nommait le notaire, et **Enregistrer le désassignait** — `notaire_id`
            // envoyé à null. `reviseur` et `formaliste` (dossierDetailToArray) le portaient déjà.
            'redacteur'  => $d->redacteur ? ['id' => $d->redacteur->id, 'name' => $d->redacteur->name, 'initiales' => $d->redacteur->initiales] : null,
            'notaire'    => $d->notaire   ? ['id' => $d->notaire->id,   'name' => $d->notaire->name,   'initiales' => $d->notaire->initiales]   : null,
            // L'assiette déduite du questionnaire (capital, prix, loyers…), celle de la facture —
            // et non `valeur`, champ abandonné qui n'affichait plus rien sur les dossiers récents.
            'assiette'   => app(\App\Services\FacturationService::class)->assiette($d),
            'echeance'   => $d->echeance?->toDateString(),
            'urgent'     => $d->urgent,
            'est_test'   => $d->est_test,
            'notes'      => $d->notes,
            'date_signature_client'  => $d->date_signature_client?->toDateString(),
            'date_signature_notaire' => $d->date_signature_notaire?->toDateString(),
            'bornesDateSignature'    => $d->bornesDateSignature(),
            'estEnRetard' => $d->estEnRetard(),
            'nonAbouti'   => $d->estNonAbouti() ? [
                'motif'     => $d->non_abouti_motif?->label(),
                'precision' => $d->non_abouti_precision,
                'le'        => $d->non_abouti_at->format('d/m/Y'),
                'par'       => $d->nonAboutiPar?->name,
            ] : null,
            'updated_at' => $d->updated_at->diffForHumans(),
        ];
    }

    /**
     * Sérialisation partagée d'un DocumentFichier — utilisée pour les documents du
     * dossier et les pièces des parties (les pièces de formalité ont leur propre
     * mapping dans Formalite::versArray(), au même format).
     */
    private function documentFichierToArray(\App\Models\DocumentFichier $doc): array
    {
        return [
            'id'             => $doc->id,
            'nom'            => $doc->nom,
            'categorie'      => $doc->categorie,
            // Libellé servi avec le document : les pages n'ont plus à recopier le vocabulaire, ce
            // qui laissait sortir des slugs bruts (« statuts_maj ») dès qu'un type était ajouté.
            'typeDocLabel'   => $doc->typeDocumentLabel(),
            'statut'         => $doc->statut,
            'est_requis'     => (bool) $doc->est_requis,
            'est_fourni'     => (bool) $doc->est_fourni,
            'chemin_fichier' => $doc->versionActuelle?->chemin_fichier,
            'has_file'       => (bool) $doc->versionActuelle,
            'version'        => $doc->versionActuelle?->numero,
            // Pas d'acte, faute de modèle : l'écran affiche « Modèle à téléverser ».
            'est_vierge'     => $doc->attendSonModele(),
            'champs_vides'   => $doc->est_signe_cachete ? [] : ($doc->versionActuelle?->champs_vides ?? []),
            // Statuts mis à jour : ce que l'étude doit reprendre à la main, tant qu'elle ne l'a pas confirmé.
            'articles_a_reprendre' => $doc->articlesEnAttente(),
            // Acte déposé, questionnaire changé depuis : les champs en cause (vide si on ne sait pas lesquels).
            'a_verifier'       => $doc->aVerifier(),
            'reponses_changees' => $doc->reponsesChangees() ?? [],
            'versions_recuperables' => $doc->documentable_type === Dossier::class && (auth()->user()?->can('corriger', $doc) ?? false)
                ? $doc->versionsRecuperables()->map(fn ($v) => [
                    'id' => $v->id, 'numero' => $v->numero, 'date' => $v->created_at?->format('d/m/Y à H:i'),
                    'par' => $v->creePar?->name, 'deposee' => ! $v->estTexteDeLApplication(),
                ])->all()
                : [],
            // Le numéro de l'étude (décision #198), et s'il est imprimé sur le fichier.
            'numero_etude'        => $doc->numero_etude,
            'numero_etude_appose' => (bool) $doc->numero_etude_appose,
            'est_signe_cachete' => (bool) $doc->est_signe_cachete,
            'signe_cachete_at'  => $doc->signe_cachete_at?->format('d/m/Y H:i'),
            'signe_cachete_par' => $doc->signeCachetePar?->name,
            'url_download'      => route('documents.download', $doc),
            'url_preview'       => route('documents.preview', $doc),
            'url_televerser_signe' => route('documents.televerser_signe', $doc),
            // Décidés par DocumentFichierPolicy, par document : l'écran ne recalcule plus le droit
            // depuis un `can.*` global au dossier, qui affichait des boutons que le serveur refusait.
            'peut_supprimer' => auth()->user()?->can('supprimer', $doc) ?? false,
            'peut_corriger'  => auth()->user()?->can('corriger', $doc) ?? false,
        ];
    }

    private function dossierDetailToArray(Dossier $d): array
    {
        return [
            ...$this->dossierToArray($d),
            'reviseur'    => $d->reviseur   ? ['id' => $d->reviseur->id,   'name' => $d->reviseur->name,   'initiales' => $d->reviseur->initiales]   : null,
            'formaliste'  => $d->formaliste ? ['id' => $d->formaliste->id, 'name' => $d->formaliste->name, 'initiales' => $d->formaliste->initiales] : null,
            'etapeOrdre'  => $d->etapeOrdre(),
            'questionnaire' => $d->questionnaire?->donnees === null
                ? null
                : LibellesQuestionnaires::avecCases($d->questionnaire->donnees, $d->typeActe?->code),
            // L'accord client n'est pas un acte — exclu de la liste générique (Actes &
            // documents / Certification) et exposé à part, seul InformationsTab le consomme.
            'documents'   => $d->documents->where('categorie', '!=', 'accord_client')
                ->map(fn ($doc) => [
                    ...$this->documentFichierToArray($doc),
                    // Une SAU ne tient pas d'assemblée : le nom du modèle, commun à toutes les formes, le dirait.
                    'nom_affiche' => \App\Support\VocabulaireSociete::nomActe($doc->nom, app(\App\Services\ActesRequisService::class)->forme($d)),
                    'typeDocLabel' => \App\Support\VocabulaireSociete::nomActe($doc->typeDocumentLabel(), app(\App\Services\ActesRequisService::class)->forme($d)),
                ])->values(),
            'accordClient' => ($accordClient = $d->documents->firstWhere('categorie', 'accord_client'))
                ? [
                    ...$this->documentFichierToArray($accordClient),
                    // R23 : comment l'accord a été recueilli, par qui, et s'il porte encore sur le
                    // questionnaire actuel.
                    'mode_signature' => $accordClient->mode_signature,
                    'signataire'     => $accordClient->signataire,
                    'caduc'          => $d->accordCaduc(),
                ]
                : null,
            // Nom proposé pour signer à l'écran : le client principal (R23).
            'clientPrincipalLabel' => $d->clientPrincipalLabel(),
            // La fiche elle-même, quand le dossier la désigne : le modal « Modifier le dossier »
            // doit pouvoir l'afficher et la changer. Nulle quand le nom ci-dessus vient encore
            // de l'heuristique des rôles — l'écran le dit alors explicitement.
            'clientPrincipal' => $d->clientPrincipal,
            // Titre, consigne et bouton d'impression dépendent du type de dossier : une
            // modification de statuts attend la décision des associés, pas une fiche signée.
            'accordAttendu' => $d->pieceAccordAttendue(),
            // Anomalies métier calculées par le serveur, pour que le panneau « conditions
            // requises » les affiche **dès l'ouverture** au lieu de les révéler au clic sur
            // « Avancer ». Voir DossierStepService::anomaliesMetier() — vide hors Initialisation,
            // Édition et Signature.
            //
            // ⚠️ Un `router.reload({ only: [...] })` qui oublierait cette clé laisserait le
            // panneau afficher un état périmé.
            'blocantsMetier' => $this->stepService->anomaliesMetier($d),
            'revision'    => $d->revision ? [
                'id'         => $d->revision->id,
                'statut'     => $d->revision->statut?->value,
                'commentaire' => $d->revision->commentaire,
                'valide_at'  => $d->revision->valide_at?->format('d/m/Y à H:i'),
                'reviseur'   => $d->revision->reviseur ? ['name' => $d->revision->reviseur->name] : null,
                'points'     => $d->revision->points->map(fn ($p) => [
                    'point_id'    => $p->point_id,
                    'etat'        => $p->etat,
                    'commentaire' => $p->commentaire,
                    'perime'      => (bool) $p->perime,
                ]),
                'estValidable' => $d->revision->estValidable(),
            ] : null,
            'formalites'  => $d->formalites
                ->sortBy([['ordre', 'asc'], ['id', 'asc']])
                ->values()
                ->map(fn ($f) => $f->versArray(auth()->user())),
            'parties' => $d->parties->map(fn ($p) => [
                'id'        => $p->id,
                'nom'       => $p->nom,
                'role'      => $p->role,
                'type_personne' => $p->type_personne,
                'cni'       => $p->cni,
                'telephone' => $p->telephone,
                'adresse'   => $p->adresse,
                'email'     => $p->email,
                'initiales' => $p->initiales,
                'client_id' => $p->client_id,
                // Emplacement de la partie dans le questionnaire. Exposé pour que
                // `attachPartieIds()` (Show.jsx) apparie sur l'index réel de l'item plutôt
                // que sur son rang dans la liste : un rang se décale au premier trou, et
                // rattachait alors la partie — donc ses pièces — à la ligne voisine.
                'donnees_bloc'  => $p->donnees_bloc,
                'donnees_index' => $p->donnees_index,
                // Représentation. `null` quand la personne comparaît elle-même. Le libellé du
                // rôle vient du motif : le rôle en base reste `mandataire` pour les trois cas,
                // l'afficher tel quel devant un tuteur serait faux.
                'representation' => $p->representation_motif ? [
                    'motif'           => $p->representation_motif->value,
                    'motif_label'     => $p->representation_motif->label(),
                    'role_label'      => $p->representation_motif->labelRepresentant(),
                    'qualite'         => $p->representation_qualite,
                    'titre_forme'     => $p->representation_titre_forme?->value,
                    'titre_date'      => $p->representation_titre_date?->format('d/m/Y'),
                    'titre_autorite'  => $p->representation_titre_autorite,
                    'titre_reference' => $p->representation_titre_reference,
                    // `null` si le représentant a été supprimé : l'écran doit alors le dire,
                    // pas taire la personne. Voir ReglesRepresentationService.
                    'representant_id' => $p->represente_par_partie_id,
                ] : null,
                // La fiche **entière** (voir Client::pourFiche()) : l'écran ouvre la modale
                // « Modifier la fiche » sur cet objet, et ce qu'il n'envoie pas y paraît vide.
                'client'    => $p->client?->pourFiche(),
                'photo'     => ($photo = $p->pieces->firstWhere('categorie', 'photo'))
                    ? $this->documentFichierToArray($photo)
                    : null,
                // Les catégories de la checklist typée (piecesChecklist ci-dessous) sont
                // exclues d'ici pour ne pas être affichées deux fois.
                //
                // Exclusion par **cette** personne, et non par l'union globale de toutes les
                // catégories connues : une pièce déposée puis retirée de la checklist — le cas
                // de `cni_representant` quand une représentation organique est déclarée, ou
                // d'une procuration après qu'on a décoché la représentation — disparaîtrait
                // sinon de partout, alors que le fichier est toujours au dossier.
                'pieces'    => $p->pieces
                    ->whereNotIn('categorie', array_merge(['photo'], array_keys($p->piecesRequisesDefinition())))
                    ->values()
                    ->map(fn ($doc) => $this->documentFichierToArray($doc)),
                'piecesChecklist' => $p->piecesChecklist(),
            ]),
            'journal' => $d->journal->map(fn ($j) => [
                'id'         => $j->id,
                'action'     => $j->action,
                'type'       => $j->type,
                'user'       => $j->user ? ['name' => $j->user->name, 'initiales' => $j->user->initiales] : null,
                'created_at' => $j->created_at->diffForHumans(),
            ]),
            'factures' => $d->factures->map(fn ($f) => $f->versArray()),
            // Comptabilité des dossiers (2026-11-23) : ce que l'étude a versé aux organismes, et la
            // situation qui en découle — calculée par le même service que la vue d'ensemble.
            'decaissements'       => $d->relationLoaded('decaissements') ? $d->decaissements->map->versArray()->values() : [],
            'situationFinanciere' => $d->relationLoaded('decaissements') ? \App\Services\SituationFinanciere::pour($d) : null,
            'courriers' => $d->courriers->map(fn ($c) => [
                'id'             => $c->id,
                'reference'      => $c->reference,
                'objet'          => $c->objet,
                'destinataire'   => $c->destinataire,
                'type'           => $c->type,
                'statut'         => $c->statut,
                'envoye_at'      => $c->envoye_at?->format('d/m/Y'),
                'transmis_par'   => $c->transmis_par,
                'bornes_envoi'   => $c->bornesDateEnvoi(),
                'redacteur'      => $c->redacteur?->name,
                'chemin_fichier' => $c->chemin_fichier,
                'has_file'       => (bool) $c->chemin_fichier,
                'est_requis'        => (bool) $c->est_requis,
                'est_signe_cachete' => (bool) $c->est_signe_cachete,
                'signe_cachete_at'  => $c->signe_cachete_at?->format('d/m/Y H:i'),
                'signe_cachete_par' => $c->signeCachetePar?->name,
                'url_download'      => $c->chemin_fichier ? route('courriers.download', $c) : null,
                'url_preview'       => $c->chemin_fichier ? route('courriers.preview', $c) : null,
                'url_televerser_signe' => route('courriers.televerser_signe', $c),
            ]),
            'courrierModelesApplicables' => $this->courrierModelesApplicables($d),
            // Inventaire de clôture : toutes les pièces produites par le workflow,
            // rangées par rubrique. Alimente l'onglet Archivage — et sert de source unique
            // avec la GED pour que les deux rangements ne divergent pas.
            'inventaireCloture' => $this->inventaire->pour($d),
            'clotureProgression' => $this->inventaire->progression($d),
        ];
    }

    /**
     * Lettres de transmission (ModeleCourrier) applicables au type d'acte précis
     * du dossier — sert à la fois à l'onglet Expédition et au blocage de sortie
     * d'étape (DossierStepService::verifierExpedition).
     */
    private function courrierModelesApplicables(Dossier $d): \Illuminate\Support\Collection
    {
        return ModeleCourrier::with('typesActes')
            ->actif()
            ->get()
            ->filter(fn (ModeleCourrier $m) => $m->applicablePour($d->typeActe))
            ->map(fn (ModeleCourrier $m) => ['id' => $m->id, 'nom' => $m->nom, 'modele_absent' => ! \App\Support\CheminModele::existe($m->chemin_fichier)])
            ->values();
    }
}
