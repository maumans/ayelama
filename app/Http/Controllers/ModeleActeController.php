<?php

namespace App\Http\Controllers;

use App\Enums\CategorieActe;
use App\Models\ModeleActe;
use App\Models\ModeleCourrier;
use App\Models\TypeActe;
use App\Support\VariantesTypeActe;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

class ModeleActeController extends Controller
{
    // APP_LOCALE=en (config par défaut jamais changée) => les messages de validation
    // Laravel natifs (mimes, max…) sortent en anglais alors que tout le reste de
    // l'app est en français — on ne traduit pas tout Laravel, juste ce qui touche
    // à ce formulaire précis.
    private const FICHIER_MESSAGES = [
        'fichier.required' => 'Veuillez sélectionner un fichier.',
        'fichier.mimes'     => 'Le fichier doit être un vrai .docx (Word 2007+) — un .doc renommé en .docx ne fonctionne pas, il faut l\'ouvrir dans Word et l\'enregistrer sous .docx.',
        'fichier.max'       => 'Le fichier est trop volumineux (20 Mo maximum).',
    ];

    /**
     * Même logique de normalisation de chemin que ActesGeneratorService::genererDocument()
     * (chemin_fichier peut être stocké avec ou sans le préfixe 'modeles/') — sert à repérer
     * dans l'UI un modèle actif dont le fichier a été déplacé/supprimé depuis, avant qu'un
     * dossier ne le découvre au moment de la génération.
     */
    private function fichierExiste(?string $cheminFichier): bool
    {
        return \App\Support\CheminModele::existe($cheminFichier);
    }

    public function index(Request $request, \App\Services\ActesGeneratorService $generateur)
    {
        $modeles = ModeleActe::with('typeActe', 'typesActes', 'rattachements')
            ->when($request->q, fn ($q, $s) => $q->where('nom', 'like', "%{$s}%")
                ->orWhereHas('typeActe', fn ($q2) => $q2->where('label', 'like', "%{$s}%")))
            ->when($request->categorie, fn ($q, $cat) => $q->whereHas('typeActe', fn ($q2) => $q2->where('categorie', $cat)))
            ->when($request->type_document, fn ($q, $td) => $q->where('type_document', $td))
            ->when($request->statut === 'actif',   fn ($q) => $q->where('est_actif', true))
            ->when($request->statut === 'inactif', fn ($q) => $q->where('est_actif', false))
            ->when($request->sort === 'date', fn ($q) => $q->orderByDesc('updated_at'))
            ->when($request->sort !== 'date', fn ($q) => $q->orderBy('nom'))
            ->get()
            ->map(fn ($m) => [
                'id'             => $m->id,
                'nom'            => $m->nom,
                'type_document'  => $m->type_document,
                'typeDocLabel'   => $m->typeDocumentLabel(),
                'chemin_fichier' => $m->chemin_fichier,
                'fichier_existe' => $this->fichierExiste($m->chemin_fichier),
                'version'        => $m->version,
                'est_actif'      => $m->est_actif,
                                'typeActeLabel'  => $m->typeActe?->label,
                // Un modèle peut servir plusieurs types depuis le 2026-08-11 — c'est le pivot qui
                // décide de l'applicabilité — il n'y a plus de « type d'origine » séparé.
                'applicable_tous'  => $m->applicable_tous,
                'type_acte_ids'    => $m->rattachements->pluck('type_acte_id')->unique()->values(),
                'typesActesLabels' => $m->typesActes->pluck('label'),
                // Rattachements détaillés : c'est la variante qui distingue « sert toutes les
                // modifications » de « ne sert qu'aux cessions de parts ».
                'rattachements'    => $m->rattachements->map(fn ($r) => [
                    'type_acte_id' => $r->type_acte_id,
                    'variante'     => $r->variante,
                ])->values(),
                'roles'            => $m->rolesRemplis(),
                'categorie'      => $m->typeActe?->categorie?->value,
                'categorieLabel' => $m->typeActe?->categorie?->label(),
                'updated_at'     => $m->updated_at?->format('d/m/Y'),
            ]);

        $total     = ModeleActe::count();
        $actifs    = ModeleActe::where('est_actif', true)->count();

        $parCategorie = ModeleActe::with('typeActe')
            ->get()
            ->groupBy(fn ($m) => $m->typeActe?->categorie?->label() ?? 'Autre')
            ->map->count()
            ->sortDesc()
            ->take(5)
            ->toArray();

        $modelesCourriers = ModeleCourrier::with('typesActes')
            ->orderBy('nom')
            ->get()
            ->map(fn (ModeleCourrier $m) => [
                'id'              => $m->id,
                'nom'             => $m->nom,
                'type_document'   => $m->type_document,
                'typeDocLabel'    => $m->typeDocumentLabel(),
                'chemin_fichier'  => $m->chemin_fichier,
                'fichier_existe'  => $this->fichierExiste($m->chemin_fichier),
                'version'         => $m->version,
                'est_actif'       => $m->est_actif,
                'applicable_tous' => $m->applicable_tous,
                'type_acte_ids'   => $m->typesActes->pluck('id'),
                'typesActesLabels' => $m->typesActes->pluck('label'),
                'updated_at'      => $m->updated_at?->format('d/m/Y'),
            ]);

        return Inertia::render('Modeles/Index', [
            'modeles'          => $modeles,
            'modelesCourriers' => $modelesCourriers,
            // `variantes` accompagne chaque type : c'est ce qui permet à la modale de proposer
            // « restreindre à certaines résolutions » sans redéclarer la nomenclature en JavaScript.
            'typesActes' => TypeActe::orderBy('label')->get(['id', 'code', 'label', 'categorie'])
                ->map(fn (TypeActe $t) => [
                    ...$t->only(['id', 'code', 'label']),
                    'categorie' => $t->categorie?->value,
                    'variantes' => VariantesTypeActe::options($t->code),
                    // Rôles que cette procédure attend — `null` quand elle les accepte tous
                    // (constitutions, ventes, baux). La modale s'en sert pour distinguer les rôles
                    // pertinents des autres : déclarer un rôle qu'aucun type rattaché n'attend est
                    // resté sans effet et sans avertissement jusqu'au 2026-08-11.
                    'roles_attendus' => $generateur->rolesAttendusPour($t),
                ]),
            'categories' => collect(CategorieActe::cases())->map(fn ($c) => [
                'value' => $c->value,
                'label' => $c->label(),
            ]),
            // Vocabulaire des rôles — référence unique, pour ne pas le redéclarer en JavaScript.
            'typesDocument' => ModeleActe::typesDocumentOptions(),
            'filters' => [
                'q'             => $request->q             ?? '',
                'categorie'     => $request->categorie     ?? '',
                'type_document' => $request->type_document ?? '',
                'statut'        => $request->statut        ?? '',
                'sort'          => $request->sort          ?? 'nom',
            ],
            'stats'   => [
                'total'        => $total,
                'actifs'       => $actifs,
                'inactifs'     => $total - $actifs,
                'parCategorie' => $parCategorie,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $rules = [
            'nom'                 => ['required', 'string', 'max:200'],
            'type_document'       => ['required', ModeleActe::reglesTypeDocument()],
            'version'             => ['required', 'string', 'max:10'],
            'applicable_tous'     => ['sometimes', 'boolean'],
            // Sans `type_acte_id`, plus rien n'imposait qu'un gabarit serve à quelque chose : un
            // modèle rattaché à aucun type ne serait généré nulle part, sans que rien ne le dise.
            'type_acte_ids'       => ['required_without_all:applicable_tous,rattachements', 'array'],
            'type_acte_ids.*'     => ['exists:types_actes,id'],
            // Rattachements portant une variante — forme complète, `type_acte_ids` restant un
            // raccourci « toutes variantes » pour les appels qui l'ignorent.
            'rattachements'            => ['sometimes', 'array'],
            'rattachements.*.type_acte_id' => ['required', 'exists:types_actes,id'],
            'rattachements.*.variante'     => ['nullable', 'string', 'max:60'],
            'roles'               => ['sometimes', 'array'],
            'roles.*'             => ['string', ModeleActe::reglesTypeDocument()],
        ];

        if ($request->hasFile('fichier')) {
            $rules['fichier'] = ['required', 'file', 'mimes:docx', 'max:20480'];
        } else {
            $rules['chemin_fichier'] = ['required', 'string', 'max:500'];
        }

        $data = $request->validate($rules, self::FICHIER_MESSAGES);
        $rattachements = $this->rattachementsDemandes($data);
        $roles         = $data['roles'] ?? [];
        unset($data['type_acte_ids'], $data['rattachements'], $data['roles']);

        $this->refuserUneFormeEtrangere(
            $data['nom'],
            $request->hasFile('fichier') ? $this->nomDeFichier($request) : ($data['chemin_fichier'] ?? null),
            $rattachements,
        );

        if ($request->hasFile('fichier')) {
            $file     = $request->file('fichier');
            $filename = $this->nomDeFichier($request);
            $file->storeAs('modeles', $filename, 'local');
            $data['chemin_fichier'] = $filename;
            unset($data['fichier']);
        }

        $modele = ModeleActe::create(array_merge($data, [
            // Sans son fichier Word, un modèle n'est jamais en service.
            'est_actif'  => \App\Support\CheminModele::existe($data['chemin_fichier'] ?? null),
            'updated_by' => Auth::id(),
        ]));

        $this->ecrireRattachements($modele, $rattachements);
        $modele->definirRoles($roles !== [] ? $roles : [$modele->type_document]);

        return back()->with('success', $modele->est_actif ? 'Modèle créé avec succès.' : 'Modèle créé, inactif : fichier à téléverser.');
    }

    /**
     * Types auxquels le modèle s'applique.
     *
     * Repli sur le type d'origine quand le formulaire ne les envoie pas : un appel qui ne connaît
     * pas encore le partage (ancien client, seeder, import) ne doit pas délier le modèle de son
     * type et couper la génération d'actes.
     *
     * @param  array<string, mixed> $data
     * @return array<int, int>
     */
    private function rattachementsDemandes(array $data, ?ModeleActe $modele = null): array
    {
        // Forme complète, avec variantes.
        if (array_key_exists('rattachements', $data)) {
            return array_map(
                fn (array $r) => ['type_acte_id' => (int) $r['type_acte_id'], 'variante' => $r['variante'] ?? null],
                $data['rattachements'] ?? [],
            );
        }

        // Raccourci « toutes variantes ».
        if (array_key_exists('type_acte_ids', $data)) {
            return array_map(
                fn ($id) => ['type_acte_id' => (int) $id, 'variante' => null],
                $data['type_acte_ids'] ?? [],
            );
        }

        // Aucun des deux : on ne devine plus rien. `type_acte_id` a disparu, et inventer un
        // rattachement rendrait le gabarit applicable à un type que personne n'a coché.
        return [];
    }

    private function nomDeFichier(Request $request): string
    {
        return Str::slug(pathinfo($request->file('fichier')->getClientOriginalName(), PATHINFO_FILENAME)) . '.docx';
    }

    private function cheminStocke(string $cheminFichier): string
    {
        return str_starts_with($cheminFichier, 'modeles/') ? $cheminFichier : 'modeles/' . $cheminFichier;
    }

    /**
     * Refuse un gabarit nommé — ou dont le **fichier** est nommé — pour une forme, et rattaché à la
     * constitution d'une autre. Mieux vaut l'acte manquant que le mauvais : c'est ainsi qu'une
     * modification de SA a sorti un RCCM de SARLU, puis que toute SAS a reçu, du 2026-12-02 au
     * 2026-12-10, une insertion la déclarant SARLU. La règle vit dans
     * {@see ModeleActe::rattachementsEtrangers()} ; `NormalisationActesSocieteTest` l'applique au
     * seeder.
     *
     * @param  array<int, array{type_acte_id: int, variante: ?string}> $rattachements
     */
    private function refuserUneFormeEtrangere(?string $nom, ?string $cheminFichier, array $rattachements): void
    {
        $codes = TypeActe::whereIn('id', array_column($rattachements, 'type_acte_id'))->pluck('code')->all();
        $fautifs = ModeleActe::rattachementsEtrangers($nom, $cheminFichier, $codes);

        if ($fautifs === []) {
            return;
        }

        $formes = implode(', ', ModeleActe::formesDesignees($nom, $cheminFichier));

        throw \Illuminate\Validation\ValidationException::withMessages([
            'type_acte_ids' => "Ce gabarit est celui d'une {$formes} (par son nom ou son fichier) : il ne peut pas "
                . 'servir ' . implode(', ', $fautifs) . '. Un acte de constitution porte la forme '
                . 'en toutes lettres — rattaché à une autre, il la déclarerait fausse.',
        ]);
    }

    /** @param array<int, array{type_acte_id: int, variante: ?string}> $rattachements */
    private function ecrireRattachements(ModeleActe $modele, array $rattachements): void
    {
        $modele->rattachements()->delete();

        foreach ($rattachements as $r) {
            $modele->rattachements()->create($r);
        }
    }

    public function update(Request $request, ModeleActe $modele)
    {
        $rules = [
            'nom'                 => ['sometimes', 'string', 'max:200'],
            'type_document'       => ['sometimes', ModeleActe::reglesTypeDocument()],
            'applicable_tous'     => ['sometimes', 'boolean'],
            'type_acte_ids'       => ['sometimes', 'array'],
            'type_acte_ids.*'     => ['exists:types_actes,id'],
            // Rattachements portant une variante — forme complète, `type_acte_ids` restant un
            // raccourci « toutes variantes » pour les appels qui l'ignorent.
            'rattachements'            => ['sometimes', 'array'],
            'rattachements.*.type_acte_id' => ['required', 'exists:types_actes,id'],
            'rattachements.*.variante'     => ['nullable', 'string', 'max:60'],
            'roles'               => ['sometimes', 'array'],
            'roles.*'             => ['string', ModeleActe::reglesTypeDocument()],
            'version'             => ['sometimes', 'string', 'max:10'],
            'est_actif'           => ['sometimes', 'boolean'],
        ];

        if ($request->hasFile('fichier')) {
            $rules['fichier'] = ['required', 'file', 'mimes:docx', 'max:20480'];
        } else {
            $rules['chemin_fichier'] = ['sometimes', 'string', 'max:500'];
        }

        $data = $request->validate($rules, self::FICHIER_MESSAGES);

        // ⚠️ `null` quand la requête ne parle pas des rattachements — l'interrupteur
        // Actif/Inactif n'envoie que `est_actif`. Réécrire alors les rattachements avec une liste
        // vide détachait le gabarit de **toutes** ses procédures, en silence : il restait actif et
        // n'était plus généré nulle part. Constaté le 2026-12-10 sur « Procès-verbal de
        // l'assemblée » (actif, zéro rattachement depuis le 2026-12-02). Même règle que
        // `ModeleCourrierController::update()`, qui l'avait déjà.
        $rattachements = array_key_exists('rattachements', $data) || array_key_exists('type_acte_ids', $data)
            ? $this->rattachementsDemandes($data, $modele)
            : null;
        $roles         = array_key_exists('roles', $data) ? $data['roles'] : null;
        unset($data['type_acte_ids'], $data['rattachements'], $data['roles']);

        // Un gabarit inactif n'est généré nulle part : le désactiver reste toujours possible,
        // y compris quand il est mal rattaché — c'est même le premier geste pour réparer.
        \App\Support\CheminModele::exigerPourActiver($data['est_actif'] ?? false, $request->hasFile('fichier'), $data['chemin_fichier'] ?? $modele->chemin_fichier);

        if ($data['est_actif'] ?? $modele->est_actif) {
            $this->refuserUneFormeEtrangere(
                $data['nom'] ?? $modele->nom,
                $request->hasFile('fichier') ? $this->nomDeFichier($request) : ($data['chemin_fichier'] ?? $modele->chemin_fichier),
                $rattachements ?? $modele->rattachements->map->only(['type_acte_id', 'variante'])->all(),
            );
        }

        if ($request->hasFile('fichier')) {
            $file     = $request->file('fichier');
            $filename = $this->nomDeFichier($request);

            $ancienChemin = $modele->chemin_fichier ? $this->cheminStocke($modele->chemin_fichier) : null;

            // ⚠️ Un fichier peut servir **plusieurs** gabarits : « Dupliquer » recopie le chemin.
            // Le supprimer en remplaçant celui de l'un laissait l'autre actif sans fichier.
            $partage = $ancienChemin && ModeleActe::whereKeyNot($modele->id)
                ->whereIn('chemin_fichier', [$ancienChemin, Str::after($ancienChemin, 'modeles/')])
                ->exists();

            if ($ancienChemin && ! $partage && $ancienChemin !== 'modeles/' . $filename && Storage::disk('local')->exists($ancienChemin)) {
                Storage::disk('local')->delete($ancienChemin);
            }

            $file->storeAs('modeles', $filename, 'local');
            $data['chemin_fichier'] = $filename;
            unset($data['fichier']);
        }

        $modele->update(array_merge($data, ['updated_by' => Auth::id()]));

        // Les rattachements sont la seule source de vérité de l'applicabilité ; l'ancien
        // type d'origine et suit le premier rattachement, pour que l'affichage et les seeders
        // continuent de fonctionner.
        if ($rattachements !== null) {
            $this->ecrireRattachements($modele, $rattachements);
        }

        if ($roles !== null) {
            $modele->definirRoles($roles !== [] ? $roles : [$modele->type_document]);
        }

        return back()->with('success', 'Modèle mis à jour.');
    }

    public function dupliquer(ModeleActe $modele)
    {
        $copie = ModeleActe::create([
            'nom'            => 'Copie de ' . $modele->nom,
            'type_document'  => $modele->type_document,
            'chemin_fichier' => $modele->chemin_fichier,
            'version'        => '1.0',
            'est_actif'      => false,
            'updated_by'     => Auth::id(),
            'applicable_tous' => $modele->applicable_tous,
        ]);

        // Rattachements et rôles recopiés : l'applicabilité ne vit plus dans une colonne du modèle.
        // Sans cette reprise, la copie ne serait générée nulle part — un « duplicata » qui ne
        // duplique pas ce qui compte.
        foreach ($modele->rattachements as $r) {
            $copie->rattachements()->create(['type_acte_id' => $r->type_acte_id, 'variante' => $r->variante]);
        }

        $copie->definirRoles($modele->rolesRemplis());

        return back()->with('success', 'Modèle dupliqué — pensez à le renommer.');
    }

    public function destroy(ModeleActe $modele)
    {
        $modele->delete();

        return back()->with('success', 'Modèle supprimé.');
    }
}
