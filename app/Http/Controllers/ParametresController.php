<?php

namespace App\Http\Controllers;

use App\Enums\CategorieActe;
use App\Enums\OrganismeFormalite;
use App\Enums\RoleUtilisateur;
use App\Enums\TypeAssemblee;
use App\Models\Bareme;
use App\Models\CompteBancaire;
use App\Models\DocumentAttendu;
use App\Models\ModeleActe;
use App\Models\ModeleCourrier;
use App\Models\OperationSociete;
use App\Models\Setting;
use App\Models\TypeActe;
use App\Models\User;
use App\Models\UserRole;
use App\Support\VariantesTypeActe;
use Database\Seeders\ReglesGestionDocumentsSeeder;
use Database\Seeders\ReglesGestionOperationsSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class ParametresController extends Controller
{
    public function index()
    {
        $parRole = UserRole::selectRaw('role, count(*) as n')
            ->groupBy('role')
            ->get()
            ->map(fn ($r) => ['role' => $r->getRawOriginal('role'), 'count' => (int) $r->n])
            ->values();

        $parCategorie = TypeActe::selectRaw('categorie, count(*) as n')
            ->groupBy('categorie')
            ->get()
            ->map(fn ($t) => [
                'categorie' => $t->categorie?->value,
                'label'     => $t->categorie?->label(),
                'count'     => (int) $t->n,
            ])
            ->values();

        // Données Utilisateurs
        $utilisateurs = $this->utilisateursPourEcran();

        $roles = collect(RoleUtilisateur::cases())->map(fn ($r) => [
            'value' => $r->value,
            'label' => $r->label(),
        ]);

        // Données Types d'actes
        $typesActes = TypeActe::orderBy('categorie')->orderBy('label')->get()->map(fn ($t) => [
            'id'             => $t->id,
            'code'           => $t->code,
            'label'          => $t->label,
            'categorie'      => $t->categorie?->value,
            'categorieLabel' => $t->categorie?->label(),
            'delai_jours'    => $t->delai_jours,
            'actif'          => $t->actif,
            'description'    => $t->description,
        ]);

        $settings = array_merge(
            $this->apparenceDefaults(),
            Setting::all()->toArray()
        );
        $settings['logo_url'] = $settings['logo_path']
            ? url('storage/' . $settings['logo_path'])
            : null;

        return Inertia::render('Parametres/Index', [
            'stats' => [
                'utilisateurs'       => User::count(),
                'utilisateursActifs' => User::where('actif', true)->count(),
                'typesActes'         => TypeActe::count(),
                'typesActifs'        => TypeActe::where('actif', true)->count(),
                'baremes'            => Bareme::count(),
                'baremesActifs'      => Bareme::where('actif', true)->count(),
                'typesAvecBaremes'   => TypeActe::has('baremes')->count(),
            ],
            'parRole'           => $parRole,
            'parCategorie'      => $parCategorie,
            'utilisateurs'      => $utilisateurs,
            'roles'             => $roles,
            'typesActes'        => $typesActes,
            'apparence'         => $settings,
            'securite'          => $this->securiteSettings(),
            'defauts'           => Setting::defaultAssignees(),
            'comptesBancaires'  => $this->comptesBancaires(),
            'ventes'            => \App\Support\AlertesVente::delais() + \App\Support\TextesQuittance::reglages(),
        ]);
    }

    public function utilisateurs()
    {
        return Inertia::render('Parametres/Utilisateurs', [
            'utilisateurs' => $this->utilisateursPourEcran(),
            'roles' => collect(RoleUtilisateur::cases())->map(fn ($r) => [
                'value' => $r->value,
                'label' => $r->label(),
            ]),
        ]);
    }

    /** Les deux écrans qui listent les comptes (`Parametres/Index` et `Parametres/Utilisateurs`). */
    private function utilisateursPourEcran(): \Illuminate\Support\Collection
    {
        // « Qui a généré combien d'actes » (décision #198) : on **compte** les actes numérotés, on ne
        // lit pas le dernier numéro — un acte supprimé laisse un trou dans la suite.
        $numerotes = \App\Models\DocumentFichier::whereNotNull('numero_etude')
            ->selectRaw('numero_etude_user_id, numero_etude_annee, count(*) as n')
            ->groupBy('numero_etude_user_id', 'numero_etude_annee')
            ->get()
            ->groupBy('numero_etude_user_id');

        return User::with('roles')->orderBy('name')->get()->map(fn ($u) => [
            'id'         => $u->id,
            'name'       => $u->name,
            'email'      => $u->email,
            'roles'      => $u->roleValues(),
            'roleLabels' => $u->roleLabels(),
            // Les initiales saisies, pas celles déduites du nom : l'écran signale ce qui manque.
            'initiales'  => $u->initialesSaisies(),
            'telephone'  => $u->telephone,
            'actif'      => $u->actif,
            'created_at' => $u->created_at?->format('d/m/Y'),
            'actes_annee' => (int) ($numerotes->get($u->id)?->firstWhere('numero_etude_annee', now()->year)?->n ?? 0),
            'actes_total' => (int) ($numerotes->get($u->id)?->sum('n') ?? 0),
        ]);
    }

    /**
     * Les initiales composent le numéro des actes (`MAB/2026/0001`) : uniques, sans barre oblique ni
     * accent, et jamais celles d'un numéro déjà attribué à quelqu'un d'autre — deux personnes
     * produiraient alors le même numéro.
     */
    private function reglesInitiales(?User $user = null): array
    {
        return [
            'string', 'max:5', 'regex:/^[A-Z][A-Z0-9]{1,4}$/',
            Rule::unique('users', 'initiales')->ignore($user?->id),
            function (string $attribut, mixed $valeur, \Closure $refuser) use ($user) {
                if ($valeur === 'TEST') {
                    $refuser('« TEST » est réservé aux dossiers de test.');
                }
                $pris = \App\Models\DocumentFichier::where('numero_etude', 'like', $valeur . '/%')
                    ->when($user, fn ($q) => $q->where('numero_etude_user_id', '!=', $user->id))
                    ->exists();
                if ($pris) {
                    $refuser("Des actes d'une autre personne portent déjà les initiales {$valeur}.");
                }
            },
        ];
    }

    private const MESSAGES_INITIALES = [
        'initiales.required' => 'Les initiales sont obligatoires : elles composent le numéro des actes.',
        'initiales.regex'    => 'Les initiales comptent 2 à 5 caractères : des lettres sans accent, puis éventuellement un chiffre.',
        'initiales.unique'   => 'Ces initiales sont déjà celles d\'un autre utilisateur.',
    ];

    /** En capitales avant la validation : « mab » et « MAB » sont les mêmes initiales. */
    private function normaliserInitiales(Request $request): void
    {
        if (is_string($request->input('initiales'))) {
            $request->merge(['initiales' => mb_strtoupper(trim($request->input('initiales')))]);
        }
    }

    public function storeUtilisateur(Request $request)
    {
        $this->normaliserInitiales($request);
        $data = $request->validate([
            'name'      => ['required', 'string', 'max:200'],
            'email'     => ['required', 'email', 'unique:users,email'],
            'password'  => ['required', Password::defaults()],
            'roles'     => ['required', 'array', 'min:1'],
            'roles.*'   => ['string', 'in:' . implode(',', array_column(RoleUtilisateur::cases(), 'value'))],
            // Obligatoires : elles étaient déduites des deux premières lettres du nom.
            'initiales' => ['required', ...$this->reglesInitiales()],
            'telephone' => ['nullable', 'string', 'max:20'],
        ], self::MESSAGES_INITIALES);

        $user = User::create([
            'name'      => $data['name'],
            'email'     => $data['email'],
            'password'  => Hash::make($data['password']),
            'initiales' => $data['initiales'],
            'telephone' => $data['telephone'] ?? null,
            'actif'     => true,
        ]);
        $user->syncRoles($data['roles']);

        return back()->with('success', 'Utilisateur créé.');
    }

    public function updateUtilisateur(Request $request, User $user)
    {
        $this->normaliserInitiales($request);
        $data = $request->validate([
            'name'      => ['sometimes', 'string', 'max:200'],
            'email'     => ['sometimes', 'email', Rule::unique('users', 'email')->ignore($user->id)],
            'password'  => ['sometimes', 'nullable', Password::defaults()],
            'roles'     => ['sometimes', 'array', 'min:1'],
            'roles.*'   => ['string', 'in:' . implode(',', array_column(RoleUtilisateur::cases(), 'value'))],
            'initiales' => ['sometimes', 'required', ...$this->reglesInitiales($user)],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'actif'     => ['sometimes', 'boolean'],
        ], self::MESSAGES_INITIALES);

        if (array_key_exists('password', $data)) {
            if ($data['password']) {
                $data['password'] = Hash::make($data['password']);
            } else {
                unset($data['password']);
            }
        }

        $roles = $data['roles'] ?? null;
        unset($data['roles']);

        $user->update($data);
        if ($roles !== null) {
            $user->syncRoles($roles);
        }

        return back()->with('success', 'Utilisateur mis à jour.');
    }

    /**
     * Référentiel des lieux — ville → commune → quartier.
     *
     * L'arborescence est renvoyée en entier : 126 lieux amorcés, quelques centaines à terme. Un
     * chargement paresseux par niveau compliquerait l'écran sans gain mesurable à cette échelle.
     */
    public function lieux(Request $request)
    {
        $this->authorize('viewAny', \App\Models\Lieu::class);

        $villes = \App\Models\Lieu::whereNull('parent_id')
            ->with(['enfants.enfants'])
            ->orderBy('nom')
            ->get();

        // Une seule fois pour l'écran : `estSupprimable()` sans argument rebalaierait les
        // questionnaires pour chacun des 126 lieux.
        $employes = \App\Models\Lieu::nomsEmployes();

        return Inertia::render('Parametres/Lieux', [
            'villes' => $villes->map(fn ($ville) => [
                'id'          => $ville->id,
                'nom'         => $ville->nom,
                'actif'       => $ville->actif,
                'a_verifier'  => $ville->a_verifier,
                'supprimable' => $ville->estSupprimable($employes),
                'communes'   => $ville->enfants->map(fn ($commune) => [
                    'id'          => $commune->id,
                    'nom'         => $commune->nom,
                    'actif'       => $commune->actif,
                    'a_verifier'  => $commune->a_verifier,
                    'supprimable' => $commune->estSupprimable($employes),
                    'quartiers'  => $commune->enfants->map(fn ($q) => [
                        'id'          => $q->id,
                        'nom'         => $q->nom,
                        'actif'       => $q->actif,
                        'a_verifier'  => $q->a_verifier,
                        'supprimable' => $q->estSupprimable($employes),
                    ])->values(),
                ])->values(),
            ]),
            // Compteur de travail : les lieux amorcés au seeder dont l'exactitude n'est pas
            // garantie et que l'étude doit valider.
            'aVerifier' => \App\Models\Lieu::where('a_verifier', true)->count(),
        ]);
    }

    /**
     * Corrige un lieu : renomme, valide (« à vérifier » retiré) ou désactive.
     *
     * Pas de suppression — un nom peut figurer dans des dossiers et des actes déjà produits, et le
     * référentiel ne stocke pas de clé étrangère vers eux. Désactiver retire le lieu des listes
     * proposées sans réécrire le passé, même parti que pour les fiches clients.
     */
    public function updateLieu(Request $request, \App\Models\Lieu $lieu)
    {
        $this->authorize('update', $lieu);

        $data = $request->validate([
            'nom'        => ['sometimes', 'string', 'max:120'],
            'actif'      => ['sometimes', 'boolean'],
            'a_verifier' => ['sometimes', 'boolean'],
        ]);

        $lieu->update($data);

        return back()->with('success', 'Lieu mis à jour.');
    }

    /**
     * Valide d'un coup les enfants directs d'un lieu — les quartiers d'une commune, les communes
     * d'une ville.
     *
     * L'étude a 53 quartiers marqués « à vérifier » : les confirmer un par un demanderait autant
     * d'allers-retours, et cette friction est exactement ce qui a fait que **rien** n'a été validé
     * depuis l'amorçage. La validation reste un geste humain, elle n'a pas à être laborieuse.
     *
     * Bornée aux **enfants directs**, jamais récursive : valider une ville ne doit pas confirmer en
     * silence des dizaines de quartiers que personne n'a lus. C'est aussi pourquoi l'autorisation
     * porte sur le parent — celui que l'utilisateur a effectivement sous les yeux.
     */
    public function validerLieux(Request $request)
    {
        $data = $request->validate([
            'parent_id' => ['required', 'integer', 'exists:lieux,id'],
        ]);

        $parent = \App\Models\Lieu::findOrFail($data['parent_id']);

        $this->authorize('update', $parent);

        $valides = $parent->enfants()->where('a_verifier', true)->update(['a_verifier' => false]);

        return back()->with(
            'success',
            $valides === 0
                ? "Aucun lieu à valider sous « {$parent->nom} »."
                : sprintf('%d lieu(x) validé(s) sous « %s ».', $valides, $parent->nom),
        );
    }

    /**
     * Supprime un lieu du référentiel — **uniquement s'il n'est référencé nulle part**.
     *
     * La désactivation seule laissait le référentiel se remplir de scories sans recours : un lieu
     * ajouté par erreur, mal orthographié ou placé au mauvais niveau ne pouvait plus partir.
     *
     * Le refus est **explicite** et distingue ses deux causes, parce que la conduite à tenir
     * diffère : vider un lieu de ses enfants, ou se rabattre sur la désactivation quand son nom
     * figure déjà dans une fiche — et donc possiblement dans un acte produit.
     */
    public function destroyLieu(\App\Models\Lieu $lieu)
    {
        $this->authorize('update', $lieu);

        if ($lieu->enfants()->exists()) {
            return back()->with(
                'error',
                sprintf(
                    "« %s » contient %d lieu(x) : supprimez-les d'abord, une suppression en cascade serait silencieuse.",
                    $lieu->nom,
                    $lieu->enfants()->count(),
                ),
            );
        }

        if (! $lieu->estSupprimable()) {
            return back()->with(
                'error',
                sprintf(
                    '« %s » est employé dans une fiche ou un questionnaire — désactivez-le plutôt, pour ne pas réécrire le passé.',
                    $lieu->nom,
                ),
            );
        }

        $nom = $lieu->nom;
        $lieu->delete();

        return back()->with('success', "« {$nom} » retiré du référentiel.");
    }

    public function typesActes()
    {
        $modeles = ModeleActe::with('rattachements')->get();

        return Inertia::render('Parametres/TypesActes', [
            'typesActes' => TypeActe::orderBy('categorie')->orderBy('label')->get()->map(fn ($t) => [
                'id'             => $t->id,
                'code'           => $t->code,
                'label'          => $t->label,
                'categorie'      => $t->categorie?->value,
                'categorieLabel' => $t->categorie?->label(),
                'delai_jours'    => $t->delai_jours,
                'actif'          => $t->actif,
                'description'    => $t->description,
                // La carte du processus : ce que la procédure attend, et ce qui peut le produire.
                'processus'      => $this->processus($t, $modeles),
                // La pièce d'accord exigée à l'Initialisation. `reference` est ce que le code
                // déclare, `exigence` ce que l'étude a éventuellement imposé par-dessus, `null`
                // signifiant « suivre la référence ». L'écart se voit, comme pour les documents
                // attendus (`DocumentAttendu::divergeDeLaReference()`).
                'accord'         => [
                    'exigence'   => $t->exigence_accord?->value,
                    'effective'  => \App\Support\AccordsInitialisation::pour($t)['exigence']->value,
                    'reference'  => \App\Support\AccordsInitialisation::reference($t->code)['exigence']->value,
                    'diverge'    => \App\Support\AccordsInitialisation::divergeDeLaReference($t),
                    'aVerifier'  => \App\Support\AccordsInitialisation::pour($t)['aVerifier'],
                    'nom'        => \App\Support\AccordsInitialisation::pour($t)['nom'],
                    // Combien de dossiers en cours deviendraient bloqués si l'étude durcissait
                    // l'exigence : `verifierEdition()` rejoue les contrôles de constitution, donc
                    // un durcissement **bloque rétroactivement** ce qui est déjà en Édition.
                    // Mesurer avant de décider, porté à l'écran.
                    'impactes'   => $this->dossiersSansAccord($t),
                ],
            ]),
            'typesDocument' => ModeleActe::typesDocumentOptions(),
            // Second onglet : le catalogue des opérations sur les sociétés (addendum v1.2 § 5).
            // Il vit ici plutôt que sur un écran à lui parce qu'il règle la même chose que la
            // colonne « Accord initial » — ce qu'une procédure exige — à un autre grain.
            'operations'    => $this->catalogueOperations(),
            'assemblees'    => TypeAssemblee::toutes(),
        ]);
    }

    /**
     * Le catalogue éditable, et son écart à la référence écrite dans les enums.
     *
     * Même parti pris que `documents_attendus` : le code porte la règle sourcée, la base en
     * porte une copie réglable, et l'écran montre **les deux**. Une règle qu'on peut corriger
     * sans voir ce qu'elle valait au départ se corrige une fois et se perd.
     *
     * `regle_validee` est repris de la spécification, qui marque chaque ligne ✅ ou ⚠ : l'étude
     * doit savoir lesquelles elle peut changer sans contredire une décision déjà prise.
     *
     * @return array<int, array<string, mixed>>
     */
    private function catalogueOperations(): array
    {
        return OperationSociete::orderBy('ordre')->get()->map(function (OperationSociete $o) {
            $reference = $o->referenceEnum();

            return [
                'id'                 => $o->id,
                'code'               => $o->code,
                'type_acte_code'     => $o->type_acte_code,
                'variante'           => $o->variante,
                'libelle'            => $o->libelle,
                'assemblee'          => $o->assemblee->value,
                'assembleeLabel'     => $o->assemblee->abrege(),
                'impacte_statuts'    => $o->impacte_statuts,
                'impacte_rccm'       => $o->impacte_rccm,
                'publication_jal'    => $o->publication_jal,
                'exclusive'          => $o->exclusive,
                'regle_validee'      => $o->regle_validee,
                'description_statut' => $o->description_statut,
                'est_actif'          => $o->est_actif,
                // Une ligne sans référence n'est pas réglable : il n'y a rien à quoi la
                // comparer, et rien côté code pour l'exécuter. L'écran le dit plutôt que de
                // proposer un bouton « Réinitialiser » qui ne ferait rien.
                'aUneReference'      => $reference !== null,
                'diverge'            => $o->divergeDeLaReference($reference),
                'differences'        => $o->differencesAvecLaReference($reference),
            ];
        })->all();
    }

    /**
     * Régler une opération du catalogue — test T13 de la spécification.
     *
     * Les six champs réglables sont exactement ceux que `divergeDeLaReference()` compare : un
     * champ modifiable sans être comparé serait un réglage dont l'écart ne se verrait jamais.
     */
    public function updateOperationSociete(Request $request, OperationSociete $operation)
    {
        $data = $request->validate([
            'assemblee'       => ['required', Rule::enum(TypeAssemblee::class)],
            'impacte_statuts' => ['required', 'boolean'],
            'impacte_rccm'    => ['required', 'boolean'],
            'publication_jal' => ['required', 'boolean'],
            'exclusive'       => ['required', 'boolean'],
            'regle_validee'   => ['required', 'boolean'],
            'est_actif'       => ['required', 'boolean'],
        ]);

        $avant = $operation->only(array_keys($data));
        $operation->update($data);

        // Une règle qui décide des actes produits et des formalités engagées ne change pas en
        // silence — même exigence que pour les documents attendus.
        Log::info('Opération de société modifiée', [
            'code'  => $operation->code,
            'avant' => $avant,
            'apres' => $data,
            'par'   => auth()->id(),
        ]);

        return back()->with('success', "Règle de l'opération {$operation->code} mise à jour.");
    }

    /** Restaure la règle écrite dans l'enum pour une opération. */
    public function reinitialiserOperationSociete(OperationSociete $operation)
    {
        if (! ReglesGestionOperationsSeeder::reinitialiser($operation->code)) {
            // Ne pas faire croire à une remise à zéro qui n'a pas eu lieu : une ligne hors
            // référence n'a pas de valeur d'origine à retrouver.
            return back()->with('error', "L'opération {$operation->code} n'a pas de référence au code : rien à restaurer.");
        }

        Log::info('Opération de société réinitialisée à la référence', [
            'code' => $operation->code,
            'par'  => auth()->id(),
        ]);

        return back()->with('success', "Règle de l'opération {$operation->code} restaurée.");
    }

    /**
     * Couverture du processus d'un type d'acte : ses variantes, leurs documents attendus, et le
     * gabarit qui remplit chacun — ou son absence.
     *
     * C'est ce que l'étude n'avait nulle part : jusqu'ici, un gabarit manquant se découvrait en
     * générant un dossier, et le message d'erreur ne disait pas lequel. Le compteur d'incomplets
     * donne l'état de la configuration **avant** d'ouvrir un dossier.
     *
     * @param  \Illuminate\Support\Collection<int, ModeleActe> $modeles
     */
    private function processus(TypeActe $typeActe, $modeles): array
    {
        $variantes = VariantesTypeActe::options($typeActe->code);

        // Un type d'acte sans variante n'a pas de liste imposée : ses actes sont ceux de ses
        // gabarits actifs. On ne lui invente pas de procédure — même raisonnement que l'abandon des
        // « documents obligatoires configurés » pour la clôture.
        if ($variantes === []) {
            return [
                'seDecline'  => false,
                'variantes'  => [],
                'incomplets' => 0,
                'gabarits'   => $modeles->where('est_actif', true)
                    ->filter(fn (ModeleActe $m) => $m->applicablePour($typeActe))
                    ->map(fn (ModeleActe $m) => ['id' => $m->id, 'nom' => $m->nom, 'roles' => $m->rolesRemplis()])
                    ->values(),
            ];
        }

        $lignes     = [];
        $incomplets = 0;

        foreach ($variantes as $variante) {
            $attendus = DocumentAttendu::pourProcedure($typeActe->id, $variante['valeur'])->get();

            // Aucune configuration : on montre la référence légale, pour que l'écran soit lisible
            // avant même que le seeder ait tourné.
            $reference = DocumentAttendu::reference($typeActe->code, $variante['valeur']) ?? [];
            $slugs     = $attendus->isNotEmpty()
                ? $attendus->pluck('type_document')->all()
                : array_keys($reference);

            // ⚠️ Sans cette branche, une variante sans référence écrite **et** sans configuration
            // produisait `slugs = []`, donc `documents = []`, donc `collect([])->every()` — c'est
            // `true`. L'écran annonçait « Complet » sur une procédure qui n'attend rien et que
            // rien ne peut produire. Le cas était inatteignable tant que `SOC-MOD` était la seule
            // catégorie déclinée ; inscrire `SOC-DIS` au registre l'a rendu atteignable, et aurait
            // remplacé un silence par un mensonge — strictement pire.
            //
            // On montre donc ce qui existe réellement : les gabarits rattachés à cette variante,
            // **actifs comme inactifs**, les inactifs comptés comme manquants. Un marque-place
            // (`chemin_fichier` vide, `est_actif = false`) est précisément l'information utile.
            if ($slugs === []) {
                $rattaches = $modeles
                    ->filter(fn (ModeleActe $m) => $m->applicablePour($typeActe, $variante['valeur']))
                    ->values();

                $documents = $rattaches->map(fn (ModeleActe $m) => [
                    'slug'    => $m->type_document,
                    'label'   => ModeleActe::TYPES_DOCUMENT[$m->type_document] ?? $m->nom,
                    'gabarit' => $m->est_actif ? ['id' => $m->id, 'nom' => $m->nom] : null,
                    'source'  => $m->est_actif
                        ? 'modèle « ' . $m->nom . ' »'
                        : null,
                    // Distingue « aucun gabarit déclaré » de « gabarit déclaré mais absent » :
                    // les deux se corrigent différemment, l'un en rattachant, l'autre en
                    // téléversant le fichier.
                    'manque'  => $m->est_actif ? null : 'gabarit manquant',
                ])->all();

                $incomplets += $rattaches->where('est_actif', false)->count();

                $lignes[] = [
                    ...$variante,
                    'documents' => $documents,
                    // Jamais `true` sur une procédure vide : rien à produire et rien pour le
                    // produire, ce n'est pas « complet », c'est « pas encore configuré ».
                    'complet'   => $rattaches->isNotEmpty()
                        && $rattaches->every(fn (ModeleActe $m) => $m->est_actif),
                    'diverge'   => false,
                    'reference' => [],
                    // L'écran doit pouvoir dire *pourquoi* la liste est vide, sans le déduire.
                    'sansReference' => true,
                ];

                continue;
            }

            $documents = [];
            foreach ($slugs as $slug) {
                $gabarit = $modeles->where('est_actif', true)->first(
                    fn (ModeleActe $m) => $m->remplitRole($slug)
                        && $m->applicablePour($typeActe, $variante['valeur']),
                );

                // Les statuts se produisent aussi depuis ceux de la société, sans aucun gabarit —
                // ne pas les compter comme manquants serait mentir, les compter aussi.
                $heriteDeLaSociete = $slug === 'statuts_maj';

                $documents[] = [
                    'slug'    => $slug,
                    'label'   => ModeleActe::TYPES_DOCUMENT[$slug] ?? ($reference[$slug] ?? $slug),
                    'gabarit' => $gabarit ? ['id' => $gabarit->id, 'nom' => $gabarit->nom] : null,
                    'source'  => $gabarit
                        ? 'modèle « ' . $gabarit->nom . ' »'
                        : ($heriteDeLaSociete ? 'statuts en vigueur de la société' : null),
                ];

                if (!$gabarit && !$heriteDeLaSociete) {
                    $incomplets++;
                }
            }

            $lignes[] = [
                ...$variante,
                'documents' => $documents,
                'complet'   => collect($documents)->every(fn (array $d) => $d['gabarit'] || $d['source']),
                'sansReference' => $reference === [],
                // Écart à la règle écrite : une configuration modifiée doit se voir, puisqu'elle
                // décide du contenu d'actes authentiques.
                'diverge'   => DocumentAttendu::divergeDeLaReference($typeActe->code, $variante['valeur'], $slugs),
                'reference' => array_keys($reference),
            ];
        }

        return [
            'seDecline'  => true,
            'variantes'  => $lignes,
            'incomplets' => $incomplets,
            'gabarits'   => [],
        ];
    }

    /** Ajoute ou retire un document attendu d'une procédure. */
    public function updateDocumentsAttendus(Request $request, TypeActe $typeActe)
    {
        $data = $request->validate([
            'variante'        => ['nullable', 'string', Rule::in(VariantesTypeActe::valeurs($typeActe->code))],
            'type_documents'  => ['present', 'array'],
            'type_documents.*' => ['string', Rule::in(array_keys(ModeleActe::TYPES_DOCUMENT))],
        ]);

        $variante = $data['variante'] ?? null;
        $avant    = DocumentAttendu::pourProcedure($typeActe->id, $variante)->pluck('type_document')->all();

        DocumentAttendu::where('type_acte_id', $typeActe->id)->where('variante', $variante)->delete();

        $ordre = 0;
        foreach ($data['type_documents'] as $slug) {
            DocumentAttendu::create([
                'type_acte_id'  => $typeActe->id,
                'variante'      => $variante,
                'type_document' => $slug,
                'obligatoire'   => true,
                'ordre'         => $ordre++,
            ]);
        }

        // Une règle qui décide du contenu d'actes authentiques ne change pas en silence.
        Log::info('Documents attendus modifiés', [
            'type_acte' => $typeActe->code,
            'variante'  => $variante,
            'avant'     => $avant,
            'apres'     => $data['type_documents'],
            'par'       => auth()->id(),
        ]);

        return back()->with('success', 'Documents attendus mis à jour.');
    }

    /** Restaure la liste écrite au CR de juillet 2026 pour une procédure. */
    public function reinitialiserDocumentsAttendus(Request $request, TypeActe $typeActe)
    {
        $data = $request->validate([
            'variante' => ['nullable', 'string', Rule::in(VariantesTypeActe::valeurs($typeActe->code))],
        ]);

        ReglesGestionDocumentsSeeder::reinitialiser($typeActe, $data['variante'] ?? null);

        Log::info('Documents attendus réinitialisés à la référence', [
            'type_acte' => $typeActe->code,
            'variante'  => $data['variante'] ?? null,
            'par'       => auth()->id(),
        ]);

        return back()->with('success', 'Liste restaurée à la référence légale.');
    }

    public function updateTypeActe(Request $request, TypeActe $typeActe)
    {
        $data = $request->validate([
            'label'       => ['sometimes', 'string', 'max:200'],
            'delai_jours' => ['sometimes', 'integer', 'min:1'],
            'actif'       => ['sometimes', 'boolean'],
            'description' => ['sometimes', 'nullable', 'string'],
            // `nullable` = revenir à la référence déclarée en code. Distinct d'une valeur égale
            // à la référence, qui reste une décision explicite de l'étude.
            'exigence_accord' => ['sometimes', 'nullable', Rule::enum(\App\Enums\ExigenceAccord::class)],
        ]);

        $avant = $typeActe->exigence_accord;

        $typeActe->update($data);

        // Une règle qui décide du blocage d'un dossier ne change pas en silence — même parti
        // que `updateDocumentsAttendus()`.
        if (array_key_exists('exigence_accord', $data) && $avant !== $typeActe->exigence_accord) {
            \Illuminate\Support\Facades\Log::info("Pièce d'accord du type d'acte {$typeActe->code} : exigence modifiée", [
                'avant'       => $avant?->value,
                'apres'       => $typeActe->exigence_accord?->value,
                'reference'   => \App\Support\AccordsInitialisation::reference($typeActe->code)['exigence']->value,
                'utilisateur' => auth()->id(),
            ]);
        }

        return back()->with('success', 'Type d\'acte mis à jour.');
    }

    /**
     * Dossiers en cours de ce type qui n'ont pas de pièce d'accord signée.
     *
     * Ce sont ceux que **durcir** l'exigence bloquerait rétroactivement : `verifierEdition()`
     * rejoue les contrôles de constitution pour les dossiers antérieurs au 2026-08-04. L'écran
     * le dit avant l'enregistrement — mesurer avant de décider, y compris à l'interface.
     */
    private function dossiersSansAccord(TypeActe $typeActe): int
    {
        return \App\Models\Dossier::enCours()->where('type_acte_id', $typeActe->id)
            ->whereIn('etape', [
                \App\Enums\EtapeDossier::Initialisation->value,
                \App\Enums\EtapeDossier::Edition->value,
            ])
            ->whereDoesntHave('documents', fn ($q) => $q
                ->where('categorie', 'accord_client')
                ->where('est_signe_cachete', true))
            ->count();
    }

    // ── Barèmes (facturation + génération automatique de formalités) ───────

    /**
     * Les organismes proposés à la création d'un barème.
     *
     * ⚠️ Dérivés de {@see OrganismeFormalite}, plus recopiés. La liste écrite en clair
     * ignorait `JAL` et aurait fait poser la publication au journal sous « Autre », que
     * l'écran Formalités ne sait pas afficher.
     *
     * `Notaire` s'y ajoute : des honoraires ne se déposent nulle part, mais ils portent
     * bien un organisme sur la ligne de barème — c'est la seule valeur de cette colonne
     * qui ne corresponde à aucune formalité, et c'est voulu.
     */
    private static function organismes(): array
    {
        return [
            ...array_map(fn (OrganismeFormalite $o) => $o->libelleBareme(), OrganismeFormalite::cases()),
            'Notaire',
        ];
    }

    private function baremeToArray(Bareme $b): array
    {
        return [
            'id'                  => $b->id,
            'organisme'           => $b->organisme,
            'nature'              => $b->nature?->value,
            'libelle'             => $b->libelle,
            'taux'                => $b->taux,
            'taux_reduit'         => $b->taux_reduit,
            'facultatif'          => (bool) $b->facultatif,
            // Ces deux réglages n'ont d'effet que sur les trois ventes : l'écran ne les montre que là.
            'vente'               => \App\Support\DocumentsVente::concerne($b->typeActe?->code),
            'montant_fixe'        => $b->montant_fixe,
            'quantite_defaut'     => $b->quantite_defaut ?? 1,
            // ⚠️ **Rendu visible le 2026-12-09.** Une ligne « à la page » tire sa quantité du
            // nombre de pages des actes, et sa quantité par défaut est alors ignorée. Le drapeau
            // n'était ni servi ni validé : l'étude voyait « 52 » sur ses timbres sans pouvoir
            // comprendre pourquoi le comptage des pages ne s'y appliquait pas, ni le corriger.
            'par_page'            => (bool) $b->par_page,
            // Les honoraires de l'étude se remisent, un débours non : elle verse au tiers
            // l'intégralité de ce qu'elle facture. Voir App\Enums\TypeRemise.
            'remise_autorisee'    => (bool) $b->remise_autorisee,
            'base_calcul'         => $b->base_calcul,
            'description'         => $b->description,
            // D'où vient ce montant, et l'étude l'a-t-elle confirmé ? Un tarif que personne n'a
            // communiqué part quand même sur une facture : il doit au moins le dire. Voir la
            // migration `ajouter_source_aux_baremes` pour les trois états.
            'source'              => $b->source,
            'actif'               => $b->actif,
            'ordre'               => $b->ordre,
            'genere_formalite'    => $b->genere_formalite,
            'depend_de_bareme_id' => $b->depend_de_bareme_id,
            'type_impot'          => $b->type_impot,
            'retour_attendu'      => $b->retour_attendu,
            // Ce que l'autorité **délivre**, par opposition à `retour_attendu` qui nomme le
            // papier reçu. Voir App\Enums\DonneeAuRetour.
            'donnees_au_retour'   => $b->donnees_au_retour ?? [],
            'delai_heures'        => $b->delai_heures,
            'pieces_requises'     => $b->pieces_requises ?? [],
            'pieces_au_depot'     => $b->pieces_au_depot ?? [],
        ];
    }

    public function baremes(Request $request)
    {
        // Tous les types d'actes sont servis, quel que soit le filtre : le filtrage se fait côté
        // écran (catégorie, organisme, statut, recherche…). Filtrer ici privait la modale de
        // création des types hors catégorie — on ne pouvait plus y cocher qu'une partie d'entre eux.
        $typesActes = TypeActe::with(['baremes' => fn ($q) => $q->orderBy('ordre')->orderBy('organisme')])
            ->orderBy('categorie')
            ->orderBy('label')
            ->get()
            ->map(fn ($t) => [
                'id'             => $t->id,
                'label'          => $t->label,
                'categorie'      => $t->categorie?->value,
                'categorieLabel' => $t->categorie?->label(),
                'baremes'        => $t->baremes->map(fn ($b) => $this->baremeToArray($b->setRelation('typeActe', $t)))->values(),
            ]);

        return Inertia::render('Parametres/Baremes', [
            'typesActes' => $typesActes,
            'categories' => collect(CategorieActe::cases())->map(fn ($c) => [
                'value' => $c->value,
                'label' => $c->label(),
            ]),
            'organismes' => self::organismes(),
            // Le catalogue des données captables, servi au lieu d'être recopié en JavaScript :
            // l'écran ne porte ainsi aucun nom de donnée, et un cas ajouté à l'enum y apparaît
            // sans toucher au front. Même parti que `piecesRequises.js` pour les rôles.
            'donneesAuRetour' => \App\Enums\DonneeAuRetour::toutes(),
            'filters'    => $request->only(['categorie']),
            'stats'      => [
                'total'  => Bareme::count(),
                'actifs' => Bareme::where('actif', true)->count(),
                // Combien de tarifs facturés ne viennent d'aucune note de frais de l'étude.
                // Compté plutôt que deviné : c'est ce que l'étude doit relire avant d'émettre.
            ],
        ]);
    }

    /**
     * Vérifie que le barème "dépend de" appartient bien au même type d'acte
     * (une démarche ne peut être bloquée que par une autre démarche du même type d'acte).
     */
    private function assertDependanceMemeTypeActe(int $typeActeId, ?int $dependDeBaremeId): void
    {
        if (!$dependDeBaremeId) {
            return;
        }

        $valide = Bareme::where('id', $dependDeBaremeId)
            ->where('type_acte_id', $typeActeId)
            ->where('genere_formalite', true)
            ->exists();

        if (!$valide) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'depend_de_bareme_id' => ["La démarche dont dépend celle-ci doit appartenir au même type d'acte et générer elle-même une formalité."],
            ]);
        }
    }

    public function storeBareme(Request $request)
    {
        $data = $request->validate([
            'applicable_tous'   => ['required', 'boolean'],
            'type_acte_ids'     => ['required_if:applicable_tous,false', 'array'],
            'type_acte_ids.*'   => ['exists:types_actes,id'],
            'organisme'         => ['required', 'string', 'max:100'],
            'libelle'           => ['required', 'string', 'max:200'],
            'taux'              => ['nullable', 'numeric', 'min:0', 'max:100'],
            'taux_reduit'       => ['nullable', 'numeric', 'min:0', 'max:100'],
            'facultatif'        => ['boolean'],
            'montant_fixe'      => ['nullable', 'numeric', 'min:0'],
            'quantite_defaut'   => ['nullable', 'integer', 'min:1'],
            'par_page'          => ['boolean'],
            'remise_autorisee'  => ['boolean'],
            // Honoraire ou débours ; absente, elle se déduit de l'organisme (Bareme::booted).
            'nature'            => ['nullable', Rule::enum(\App\Enums\NatureLigne::class)],
            'base_calcul'       => ['required', 'in:valeur_acte,montant_fixe'],
            'description'       => ['nullable', 'string'],
            'genere_formalite'    => ['boolean'],
            'depend_de_bareme_id' => ['nullable', 'integer', 'exists:baremes,id'],
            'type_impot'        => ['nullable', 'string', 'max:100'],
            'retour_attendu'    => ['nullable', 'string', 'max:200'],
            'delai_heures'      => ['nullable', 'integer', 'min:1'],
            'pieces_requises'   => ['nullable', 'array'],
            'pieces_requises.*' => ['string', 'max:200'],
            'pieces_au_depot'   => ['nullable', 'array'],
            'pieces_au_depot.*' => ['string', 'max:200'],
            'donnees_au_retour'   => ['nullable', 'array'],
            'donnees_au_retour.*' => [Rule::enum(\App\Enums\DonneeAuRetour::class)],
        ]);

        $typeActeIds = $data['applicable_tous'] ? TypeActe::pluck('id')->all() : $data['type_acte_ids'];
        unset($data['applicable_tous'], $data['type_acte_ids']);

        foreach ($typeActeIds as $typeActeId) {
            $this->assertDependanceMemeTypeActe($typeActeId, $data['depend_de_bareme_id'] ?? null);
        }

        foreach ($typeActeIds as $typeActeId) {
            Bareme::create(array_merge($data, [
                'type_acte_id' => $typeActeId,
                // En dernier dans son type d'acte. Sans cela, tout barème créé depuis l'écran
                // naissait à `ordre = 0` et se rangeait **avant** ceux des seeders, donc en tête
                // de la note de frais. `updateBareme()` acceptait pourtant `ordre` de longue
                // date : c'est la création — et elle seule — qui l'oubliait, et aucun écran ne
                // l'offrait, si bien que l'ordre n'était réglable par personne.
                'ordre'        => (int) Bareme::where('type_acte_id', $typeActeId)->max('ordre') + 1,
            ]));
        }

        $count = count($typeActeIds);
        return back()->with('success', $count > 1 ? "{$count} barèmes créés." : 'Barème créé.');
    }

    public function updateBareme(Request $request, Bareme $bareme)
    {
        $data = $request->validate([
            'organisme'         => ['sometimes', 'string', 'max:100'],
            'libelle'           => ['sometimes', 'string', 'max:200'],
            'taux'              => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'taux_reduit'       => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'facultatif'        => ['sometimes', 'boolean'],
            'montant_fixe'      => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'quantite_defaut'   => ['sometimes', 'nullable', 'integer', 'min:1'],
            'par_page'          => ['sometimes', 'boolean'],
            'remise_autorisee'  => ['sometimes', 'boolean'],
            'nature'            => ['sometimes', Rule::enum(\App\Enums\NatureLigne::class)],
            'base_calcul'       => ['sometimes', 'in:valeur_acte,montant_fixe'],
            'description'       => ['sometimes', 'nullable', 'string'],
            'actif'             => ['sometimes', 'boolean'],
            'ordre'             => ['sometimes', 'integer', 'min:0'],
            'genere_formalite'    => ['sometimes', 'boolean'],
            'depend_de_bareme_id' => ['sometimes', 'nullable', 'integer', 'exists:baremes,id'],
            'type_impot'        => ['sometimes', 'nullable', 'string', 'max:100'],
            'retour_attendu'    => ['sometimes', 'nullable', 'string', 'max:200'],
            'delai_heures'      => ['sometimes', 'nullable', 'integer', 'min:1'],
            'pieces_requises'   => ['sometimes', 'nullable', 'array'],
            'pieces_requises.*' => ['string', 'max:200'],
            'pieces_au_depot'   => ['sometimes', 'nullable', 'array'],
            'pieces_au_depot.*' => ['string', 'max:200'],
            'donnees_au_retour'   => ['sometimes', 'nullable', 'array'],
            'donnees_au_retour.*' => [Rule::enum(\App\Enums\DonneeAuRetour::class)],
            'partout'             => ['sometimes', 'boolean'],
        ]);
        $partout = (bool) ($data['partout'] ?? false);
        unset($data['partout']);

        if (array_key_exists('depend_de_bareme_id', $data) && $data['depend_de_bareme_id'] === (int) $bareme->id) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'depend_de_bareme_id' => ["Une démarche ne peut pas dépendre d'elle-même."],
            ]);
        }

        if (array_key_exists('depend_de_bareme_id', $data)) {
            $this->assertDependanceMemeTypeActe($bareme->type_acte_id, $data['depend_de_bareme_id']);
        }

        // Un prix à la page est le même pour tous les actes : le timbre valait 2 000 sur une succursale
        // et 3 000 sur une SA, faute de pouvoir le changer partout à la fois (2026-12-30).
        $autres = $partout && $bareme->par_page ? $bareme->memeTarifALaPage()->get() : collect();

        \Illuminate\Support\Facades\DB::transaction(function () use ($bareme, $data, $autres) {
            $bareme->update($data);
            $autres->each(fn (Bareme $b) => $b->update(['montant_fixe' => $bareme->montant_fixe]));
        });

        return back()->with('success', $autres->isEmpty()
            ? 'Barème mis à jour.'
            : "Barème mis à jour, et le même tarif appliqué à {$autres->count()} autre(s) type(s) d'acte.");
    }

    /**
     * Monte ou descend un barème **d'un rang** dans son type d'acte.
     *
     * L'ordre des barèmes est celui des lignes de la note de frais : déplacer ici, c'est déplacer
     * sur la facture à venir.
     *
     * ⚠️ **On renumérote toute la liste, on n'échange pas deux rangs.** Les `ordre` en base ne
     * sont ni contigus ni uniques — les seeders les posent par paquets (1, 2, 3… puis 10, 11…) et
     * rien n'empêchait jusqu'ici deux barèmes de partager le même. Un simple échange sur une
     * paire ex æquo faisait alors sauter **deux** rangs d'un clic : constaté à l'écran le
     * 2026-11-30 sur « Honoraires Forfaitaires », qui passait de la 3ᵉ à la 1ʳᵉ place. Après un
     * déplacement, la liste est donc renumérotée 1..n et le problème ne peut plus revenir.
     *
     * L'ordre de référence est **celui de l'écran** (`ordre`, puis `organisme`, voir
     * `baremes()`) : déplacer ce qu'on voit, et non une autre liste que le serveur aurait triée
     * autrement. Le client n'envoie qu'une direction — une liste réordonnée depuis une page
     * périmée serait fausse.
     */
    public function deplacerBareme(Request $request, Bareme $bareme)
    {
        $data = $request->validate(['direction' => ['required', 'in:haut,bas']]);

        $liste = Bareme::where('type_acte_id', $bareme->type_acte_id)
            ->orderBy('ordre')->orderBy('organisme')->orderBy('id')
            ->get();

        $this->reordonner($liste, $bareme->id, $data['direction']);

        return back();
    }

    /**
     * Échange un élément avec son voisin dans `$liste`, puis renumérote `ordre` de 1 à n.
     *
     * Partagé par les barèmes et les lignes de facture : les deux listes se réordonnent de la
     * même façon, et deux implémentations auraient fini par diverger sur le cas des ex æquo —
     * celui-là même qui a motivé la renumérotation.
     *
     * Sans effet si l'élément est déjà en bout de liste : un bouton de bord ne doit pas produire
     * d'erreur.
     *
     * @param  \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Model>  $liste  dans l'ordre affiché
     */
    public static function reordonner($liste, int $id, string $direction): void
    {
        $items = $liste->values();
        $index = $items->search(fn ($item) => $item->id === $id);

        if ($index === false) {
            return;
        }

        $cible = $direction === 'haut' ? $index - 1 : $index + 1;

        if ($cible < 0 || $cible >= $items->count()) {
            return;
        }

        $ordonnes = $items->all();
        [$ordonnes[$index], $ordonnes[$cible]] = [$ordonnes[$cible], $ordonnes[$index]];

        DB::transaction(function () use ($ordonnes) {
            foreach ($ordonnes as $rang => $item) {
                // `updateQuietly` : renuméroter n'est pas une modification métier, et les modèles
                // concernés (lignes de facture) ont un hook de création à ne pas réveiller.
                $item->updateQuietly(['ordre' => $rang + 1]);
            }
        });
    }

    public function destroyBareme(Bareme $bareme)
    {
        $bareme->delete();

        return back()->with('success', 'Barème supprimé.');
    }

    // ── Types d'actes : création ──────────────────────────────────────────

    public function storeTypeActe(Request $request)
    {
        $data = $request->validate([
            'label'       => ['required', 'string', 'max:200'],
            'code'        => ['required', 'string', 'max:30', 'unique:types_actes,code', 'regex:/^[A-Z0-9\-]+$/'],
            'categorie'   => ['required', 'string', 'in:' . implode(',', array_column(CategorieActe::cases(), 'value'))],
            'delai_jours' => ['required', 'integer', 'min:1'],
            'description' => ['nullable', 'string'],
        ]);

        $cat = CategorieActe::from($data['categorie']);

        TypeActe::create([
            'label'              => $data['label'],
            'code'               => strtoupper($data['code']),
            'categorie'          => $cat,
            'prefixe_reference'  => $cat->prefixeReference(),
            'delai_jours'        => $data['delai_jours'],
            'description'        => $data['description'] ?? null,
            'actif'              => true,
            'ordre'              => 0,
        ]);

        return back()->with('success', "Type d'acte créé.");
    }

    // ── Apparence ─────────────────────────────────────────────────────────

    private function apparenceDefaults(): array
    {
        return [
            'office_nom'        => 'Maître Ayelama Bah',
            'office_sous_titre' => 'Notaire',
            'couleur_primaire'  => '#0F2D60',
            'couleur_accent'    => '#E8A520',
            'couleur_fond'      => '#F5F5F3',
            'logo_path'         => null,
        ];
    }

    public function apparence()
    {
        $settings = array_merge(
            $this->apparenceDefaults(),
            Setting::all()->toArray()
        );

        $settings['logo_url'] = $settings['logo_path']
            ? url('storage/' . $settings['logo_path'])
            : null;

        return Inertia::render('Parametres/Index', $this->buildIndexData([
            'apparence' => $settings,
        ]));
    }

    public function updateApparence(Request $request)
    {
        $data = $request->validate([
            'office_nom'        => ['required', 'string', 'max:100'],
            'office_sous_titre' => ['required', 'string', 'max:60'],
            'couleur_primaire'  => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'couleur_accent'    => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'couleur_fond'      => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ]);

        Setting::setMany($data);

        return back()->with('success', 'Apparence mise à jour.');
    }

    public function uploadLogo(Request $request)
    {
        $request->validate([
            'logo' => ['required', 'image', 'mimes:png,jpg,jpeg,svg', 'max:2048'],
        ]);

        $old = Setting::get('logo_path');
        if ($old) Storage::disk('public')->delete($old);

        $path = $request->file('logo')->store('logos', 'public');
        Setting::set('logo_path', $path);

        return back()->with('success', 'Logo mis à jour.');
    }

    public function deleteLogo()
    {
        $path = Setting::get('logo_path');
        if ($path) Storage::disk('public')->delete($path);
        Setting::set('logo_path', null);

        return back()->with('success', 'Logo supprimé.');
    }

    // ── Sécurité (OTP / 2FA) ──────────────────────────────────────────────

    private function securiteDefaults(): array
    {
        return [
            'otp_enabled'          => false,
            'otp_duration_minutes' => 10,
        ];
    }

    private function securiteSettings(): array
    {
        $settings = array_merge($this->securiteDefaults(), Setting::all()->toArray());
        $settings['otp_enabled'] = (bool) $settings['otp_enabled'];
        $settings['otp_duration_minutes'] = (int) $settings['otp_duration_minutes'];

        return $settings;
    }

    public function securite()
    {
        return Inertia::render('Parametres/Index', $this->buildIndexData([
            'securite' => $this->securiteSettings(),
        ]));
    }

    public function updateSecurite(Request $request)
    {
        $data = $request->validate([
            'otp_enabled'          => ['required', 'boolean'],
            'otp_duration_minutes' => ['required', 'integer', 'min:1', 'max:60'],
        ]);

        Setting::setMany($data);

        return back()->with('success', 'Paramètres de sécurité mis à jour.');
    }

    // ── Assignations par défaut (notaire/réviseur/formaliste pré-sélectionnés) ────

    public function updateDefauts(Request $request)
    {
        $data = $request->validate([
            'default_notaire_id'    => ['nullable', 'integer', Rule::exists('users', 'id')],
            'default_reviseur_id'   => ['nullable', 'integer', Rule::exists('users', 'id')],
            'default_formaliste_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
        ]);

        Setting::setMany($data);

        return back()->with('success', 'Assignations par défaut mises à jour.');
    }

    /** Délais des rappels d'une vente ({@see \App\Support\AlertesVente}). */
    public function updateVentes(Request $request)
    {
        $textes = array_keys(\App\Support\TextesQuittance::reglages());
        Setting::setMany($request->validate([
            'vente_enregistrement_jours' => ['required', 'integer', 'min:1', 'max:365'],
            'vente_alerte_avant_jours'   => ['required', 'integer', 'min:0', 'max:90'],
        ] + array_fill_keys($textes, ['sometimes', 'nullable', 'string', 'max:1000', 'not_regex:/[${}\r\n]/']),
            array_fill_keys(array_map(fn (string $c) => "{$c}.not_regex", $textes), 'Ce texte tient sur une ligne, sans « $ » ni accolades.')));

        return back()->with('success', 'Réglages des ventes mis à jour.');
    }

    // ── Comptes bancaires de l'étude ──────────────────────────────────────

    /** @return array<string, array<int, mixed>> */
    private function reglesCompteBancaire(): array
    {
        return [
            'banque'     => ['required', 'string', 'max:100'],
            // Chiffres seulement, espaces tolérés à la saisie : c'est un numéro imprimé sur la facture,
            // une lettre glissée par erreur partirait chez le client.
            'numero'     => ['required', 'string', 'max:60', 'regex:/^[0-9 ]+$/'],
            'actif'      => ['boolean'],
            'a_verifier' => ['boolean'],
        ];
    }

    public function storeCompteBancaire(Request $request)
    {
        $data = $request->validate($this->reglesCompteBancaire());
        $data['numero'] = str_replace(' ', '', $data['numero']);
        $data['ordre'] = (int) CompteBancaire::max('ordre') + 1;

        CompteBancaire::create($data);

        return back()->with('success', "Compte {$data['banque']} ajouté.");
    }

    /**
     * Corriger un numéro ne touche **pas** les factures qui l'ont déjà imprimé : elles en gardent
     * une copie (`Facture::choisirCompte()`). Seules les factures à venir prennent le nouveau.
     */
    public function updateCompteBancaire(Request $request, CompteBancaire $compteBancaire)
    {
        $data = $request->validate($this->reglesCompteBancaire());
        $data['numero'] = str_replace(' ', '', $data['numero']);

        $compteBancaire->update($data);

        return back()->with('success', "Compte {$compteBancaire->banque} mis à jour.");
    }

    /** @return \Illuminate\Support\Collection<int, array<string, mixed>> */
    private function comptesBancaires()
    {
        return CompteBancaire::withCount('factures')->orderBy('ordre')->orderBy('banque')->get()
            ->map->versArray()->values();
    }

    // ── Helper commun pour index() et apparence() ─────────────────────────

    private function buildIndexData(array $extra = []): array
    {
        $settings = array_merge(
            $this->apparenceDefaults(),
            Setting::all()->toArray()
        );
        $settings['logo_url'] = $settings['logo_path']
            ? url('storage/' . $settings['logo_path'])
            : null;

        return array_merge([
            'apparence' => $settings,
            'securite'  => $this->securiteSettings(),
            'defauts'   => Setting::defaultAssignees(),
            'comptesBancaires' => $this->comptesBancaires(),
            'ventes'    => \App\Support\AlertesVente::delais() + \App\Support\TextesQuittance::reglages(),
        ], $extra);
    }
}
