<?php

namespace App\Models;

use App\Enums\EtapeDossier;
use App\Enums\FormeSociete;
use App\Enums\JalonLiquidation;
use App\Enums\StatutSociete;
use App\Support\Normalisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * Fiche société — **registre réutilisable** de l'étude depuis le 2026-08-11.
 *
 * La table existait depuis le 2026-06-29 mais n'était jamais alimentée : les dénominations
 * ne vivaient que dans `questionnaires.donnees`, si bien qu'ouvrir un dossier de
 * modification obligeait à retaper le nom de la société, sa forme, son capital et son
 * siège — informations que l'étude possédait déjà pour l'avoir constituée.
 *
 * Rôle exactement symétrique de celui de {@see Client} pour les personnes (décision #33) :
 * la fiche est la **source de vérité**, `questionnaires.donnees` n'en est qu'une projection
 * dérivée. `versQuestionnaire()` / `depuisQuestionnaire()` sont les deux sens de cette
 * traduction, et le seul endroit du projet qui connaisse la correspondance
 * colonne ↔ clé `soc.*`.
 */
class Societe extends Model
{
    // Ne reprend pas les documents d'un prédécesseur au même numéro (décision #188).
    use \App\Concerns\NHeritePasDeDocuments;
    protected $fillable = [
        'dossier_id',
        'denomination', 'forme', 'sigle',
        'capital_chiffres', 'nombre_parts', 'valeur_nominale_chiffres',
        'siege_quartier', 'siege_commune', 'siege_ville',
        'email_societe', 'telephone_societe',
        'objet_social', 'duree', 'exercice_social',
        'date_acte', 'date_constitution', 'notaire_origine',
        'rccm_numero', 'nif', 'jal_journal',
        'direction',
        'commissaire_titulaire', 'commissaire_suppleant',
        'derniere_modification_at',
        'statut', 'dissolution_at', 'cloture_liquidation_at', 'radiation_at',
    ];

    /**
     * Statut par défaut, **côté modèle**.
     *
     * Le défaut de la colonne ne suffit pas : après `Societe::create()`, l'instance en mémoire
     * n'a pas relu la ligne, `$societe->statut` vaut `null` et l'accès casté échoue. C'est
     * exactement ce qui est arrivé le 2026-09-28 — `SocieteController::presenter()` renvoyait
     * une 500 sur la création d'une fiche, faute d'un refresh que rien n'imposait. Déclaré ici,
     * le défaut vaut pour l'objet comme pour la table.
     */
    protected $attributes = [
        'statut' => StatutSociete::Active->value,
    ];

    /**
     * Correspondance clé de questionnaire ↔ colonne.
     *
     * Unique référence de ce mapping : le backfill, la création d'un dossier de
     * constitution, le préremplissage d'une modification et SocieteMutationService s'en
     * servent tous. Le dupliquer, c'était garantir qu'une clé oubliée d'un côté produise
     * des balises Word vides de l'autre.
     */
    private const CHAMPS_QUESTIONNAIRE = [
        'soc.denomination'             => 'denomination',
        'soc.forme'                    => 'forme',
        'soc.sigle'                    => 'sigle',
        'soc.capital_chiffres'         => 'capital_chiffres',
        'soc.nombre_parts'             => 'nombre_parts',
        'soc.valeur_nominale_chiffres' => 'valeur_nominale_chiffres',
        'soc.siege_quartier'           => 'siege_quartier',
        'soc.siege_commune'            => 'siege_commune',
        'soc.siege_ville'              => 'siege_ville',
        'soc.email_societe'            => 'email_societe',
        'soc.telephone_societe'        => 'telephone_societe',
        'soc.objet_social'             => 'objet_social',
        'soc.duree'                    => 'duree',
        'soc.rccm'                     => 'rccm_numero',
        'soc.nif'                      => 'nif',
        // ⚠️ `date_constitution` porte la date d'**immatriculation au RCCM**, pas celle de
        // signature des statuts : c'est à l'immatriculation que la société acquiert la
        // personnalité juridique, c'est cette date que l'acte cite (« immatriculée sous le
        // numéro …, en date du … ») et depuis laquelle court la durée statutaire de
        // l'article 5. Le commentaire de la migration d'origine (« depuis quand la société
        // existe ») était ambigu. Elle se remplit au retour de la formalité APIP.
        'soc.date_constitution'        => 'date_constitution',
    ];

    /**
     * Colonnes castées `date` parmi celles ci-dessus.
     *
     * `donnees` porte les dates en `JJ/MM/AAAA` et ces colonnes en ISO : la traversée demande donc
     * une conversion **dans les deux sens**. Sans elle, PHP lit le français comme du mois/jour
     * américain, et `01/04/2019` entrait au registre comme le 4 janvier.
     */
    private const COLONNES_DATE = ['date_constitution'];

    /**
     * Une succursale a sa fiche et se modifie, mais **n'est pas une forme de société** : la ranger dans
     * {@see FormeSociete} lui ferait hériter d'un capital minimum et de la grille des constitutions
     * (décision #202). Miroir de `FORME_SUCCURSALE` (`resources/js/lib/vocabulaireSociete.js`).
     */
    public const FORME_SUCCURSALE = 'Succursale';

    /** @return array<int, string> Ce que le registre et une modification acceptent comme forme. */
    public static function formesAdmises(): array
    {
        return [...array_column(FormeSociete::cases(), 'value'), self::FORME_SUCCURSALE];
    }

    public function estSuccursale(): bool
    {
        return trim((string) $this->forme) === self::FORME_SUCCURSALE;
    }

    /** La société mère d'une succursale : la dernière modification portée au registre, sinon l'ouverture. */
    public function societeMere(): ?string
    {
        if (! $this->estSuccursale()) {
            return null;
        }

        $nom = $this->direction['societe_mere'] ?? $this->dossier?->questionnaire?->donnees['mere.denomination'] ?? null;

        return filled($nom) ? trim((string) $nom) : null;
    }

    protected function casts(): array
    {
        return [
            'capital_chiffres'         => 'decimal:2',
            'valeur_nominale_chiffres' => 'decimal:2',
            'nombre_parts'             => 'integer',
            'duree'                    => 'integer',
            'date_acte'                => 'date',
            'date_constitution'        => 'date',
            'derniere_modification_at' => 'datetime',
            'statut'                   => StatutSociete::class,
            'dissolution_at'           => 'date',
            'cloture_liquidation_at'   => 'date',
            'radiation_at'             => 'date',
            'direction'                => 'array',
        ];
    }

    /**
     * Dossier de **constitution** de la société (son origine).
     *
     * Conservé sous ce nom : la relation existe depuis l'origine de la table et
     * `dossierOrigine()` en est l'alias explicite. Ne pas confondre avec `dossiers()`,
     * qui liste tous les dossiers portant *sur* cette société.
     */
    public function dossier()
    {
        return $this->belongsTo(Dossier::class);
    }

    /** Alias lisible de {@see dossier()} — c'est le dossier qui a créé la société. */
    public function dossierOrigine()
    {
        return $this->dossier();
    }

    /** Tous les dossiers portant sur cette société : constitution, modifications, dissolution. */
    public function dossiers()
    {
        return $this->hasMany(Dossier::class);
    }

    /**
     * Recherche pour l'autocomplétion. `sigle` et `nif` sont inclus : une société est
     * souvent connue de l'étude par son sigle plutôt que par sa raison sociale complète.
     */
    public function scopeRecherche(Builder $query, string $terme): Builder
    {
        return $query->where(function (Builder $q) use ($terme) {
            $q->where('denomination', 'like', "%{$terme}%")
                ->orWhere('sigle', 'like', "%{$terme}%")
                ->orWhere('rccm_numero', 'like', "%{$terme}%")
                ->orWhere('nif', 'like', "%{$terme}%");
        });
    }

    /**
     * Restreint aux statuts donnés.
     *
     * Remplace `scopeActif()`, dont l'usage unique (l'autocomplétion du sélecteur de société)
     * ne filtre plus du tout : la clôture d'une liquidation doit pouvoir désigner une société
     * en liquidation, et cacher une fiche radiée priverait le clerc de la seule explication
     * utile. Le sélecteur affiche un badge de statut à la place — le dépôt préfère « un
     * blocage énuméré à un bouton grisé ».
     *
     * @param  array<int, StatutSociete|string> $statuts
     */
    public function scopeStatut(Builder $query, array $statuts): Builder
    {
        return $query->whereIn('statut', array_map(
            fn (StatutSociete|string $s) => $s instanceof StatutSociete ? $s->value : $s,
            $statuts,
        ));
    }

    /** Sociétés dont la liquidation est en cours — cible de la commande d'alerte. */
    public function scopeEnLiquidation(Builder $query): Builder
    {
        return $query->where('statut', StatutSociete::EnLiquidation->value);
    }

    public function formeEnum(): ?FormeSociete
    {
        return $this->forme ? FormeSociete::tryFrom(trim($this->forme)) : null;
    }

    /**
     * Libellé complet de la forme juridique.
     *
     * Délègue à {@see FormeSociete::label()} plutôt que de reproduire un `match` : la
     * version précédente en portait un, et il **ignorait SNC, SCS et SAU** — les trois
     * formes ajoutées par le CR de juillet 2026. Une seule table de vérité évite que la
     * prochaine forme ajoutée s'affiche à nouveau sous son sigle brut.
     */
    public function formeLabel(): string
    {
        return $this->formeEnum()?->label() ?? ($this->forme ?? '');
    }

    /**
     * Forme normalisée d'une dénomination, pour comparaison.
     *
     * Insensible à la casse, aux espaces multiples et aux espaces de bord. Sert à la règle 4
     * (« la dénomination sociale doit être UNIQUE », voir
     * {@see \App\Services\ReglesSocieteService::verifierDenominationUnique()}) **et** au
     * rapprochement des questionnaires existants avec les fiches du registre lors du
     * backfill. Une seule implémentation : deux normalisations divergentes feraient qu'une
     * dénomination jugée unique par la règle créerait malgré tout un doublon au registre.
     */
    public static function normaliserDenomination(mixed $valeur): string
    {
        // Délègue à `Normalisation::comparable()` depuis que le référentiel de lieux a eu besoin de
        // la même comparaison : deux détenteurs auraient divergé. La forme y perd ses accents, ce
        // qui rend la règle 4 légèrement **plus** stricte — « Société Générale » et
        // « Societe Generale » sont désormais tenues pour la même dénomination. C'est le sens voulu
        // par la règle (moins de doublons acceptés), jamais l'inverse.
        return Normalisation::comparable($valeur);
    }

    /** Dénomination suivie du sigle, tel qu'on désigne la société dans une liste. */
    public function nomComplet(): string
    {
        return $this->sigle
            ? "{$this->denomination} ({$this->sigle})"
            : (string) $this->denomination;
    }

    /**
     * Attributs de fiche déduits d'un questionnaire de dossier de société.
     *
     * `soc.forme` est souvent absent des questionnaires (constat du 2026-08-05 : les 10
     * dossiers réels en sont tous dépourvus, la forme vivant dans le code du type d'acte) —
     * l'appelant passe donc `$formeParDefaut`, tiré de
     * {@see FormeSociete::depuisCodeTypeActe()}.
     *
     * @param  array<string, mixed> $donnees
     * @return array<string, mixed> prêt pour create() / update()
     */
    public static function depuisQuestionnaire(array $donnees, ?string $formeParDefaut = null): array
    {
        $attributs = [];

        foreach (self::CHAMPS_QUESTIONNAIRE as $cle => $colonne) {
            if (array_key_exists($cle, $donnees) && filled($donnees[$cle])) {
                $attributs[$colonne] = $donnees[$cle];
            }
        }

        if (blank($attributs['forme'] ?? null) && $formeParDefaut) {
            $attributs['forme'] = $formeParDefaut;
        }

        return array_merge($attributs, Normalisation::datesEnISO($attributs, self::COLONNES_DATE));
    }

    /**
     * Complète les colonnes **vides** de la fiche depuis un questionnaire, sans jamais en écraser
     * une renseignée.
     *
     * Contrepartie du fait qu'un champ `soc.*` que la fiche ne renseigne pas reste saisissable dans
     * l'assistant (voir `ficheRenseigneChamp` côté frontend) : `MICH SARL` était au registre sans
     * numéro RCCM, et le champ correspondant — obligatoire — était masqué donc impossible à remplir.
     * Sans cette méthode, la saisie ne vivrait que dans le questionnaire du dossier : le dossier
     * suivant redemanderait la même information et le registre resterait indéfiniment incomplet.
     *
     * **Jamais d'écrasement** : une valeur déjà au registre est la vérité de référence, et une
     * correction de fiche se fait depuis le registre, pas en creux par un formulaire de dossier.
     * Modifier une valeur existante relève d'une modification statutaire — c'est le travail de
     * {@see \App\Services\SocieteMutationService}, appliqué à l'entrée en Expédition.
     *
     * @param  array<string, mixed> $donnees
     * @return array<string, mixed> colonnes effectivement complétées, pour le journal
     */
    public function completerDepuisQuestionnaire(array $donnees): array
    {
        $ajouts = [];

        foreach (self::CHAMPS_QUESTIONNAIRE as $cle => $colonne) {
            if (filled($this->{$colonne}) || blank($donnees[$cle] ?? null)) {
                continue;
            }

            $ajouts[$colonne] = $donnees[$cle];
        }

        $ajouts = array_merge($ajouts, Normalisation::datesEnISO($ajouts, self::COLONNES_DATE));

        if ($ajouts !== []) {
            $this->update($ajouts);
        }

        return $ajouts;
    }

    /**
     * Projection de la fiche dans les clés `soc.*` d'un questionnaire.
     *
     * C'est ce qui préremplit le questionnaire d'un dossier de modification et, surtout, ce
     * qui peuple les balises `${soc.*}` attendues par les modèles Word : sans cette
     * projection, choisir une société dans le registre afficherait la bonne fiche à l'écran
     * mais produirait des actes aux champs vides.
     *
     * Symétrique de {@see \App\Services\ClientProjectionService} pour les personnes.
     *
     * @return array<string, mixed>
     */
    public function versQuestionnaire(): array
    {
        $donnees = [];

        foreach (self::CHAMPS_QUESTIONNAIRE as $cle => $colonne) {
            $valeur = $this->{$colonne};

            if (blank($valeur)) {
                continue;
            }

            // `donnees` porte les dates en **JJ/MM/AAAA** : c'est le format que le modèle Word
            // reçoit tel quel, celui que `DateField` sait réafficher, et le seul depuis lequel
            // `ActesGeneratorService` dérive `${..._jma}` et `${..._lettres}`.
            //
            // Ce commentaire affirmait l'inverse — les champs `date` du questionnaire attendent du
            // français, et une valeur ISO y restait invisible tout en s'imprimant dans l'acte.
            $donnees[$cle] = $valeur instanceof \DateTimeInterface
                ? $valeur->format('d/m/Y')
                : $valeur;
        }

        // Hors de CHAMPS_QUESTIONNAIRE, qui est une correspondance clé↔colonne un-pour-un : le
        // gérant est **calculé** (json `direction` ou parties du dossier d'origine), pas stocké
        // dans une colonne. Traité à part, comme `depuisQuestionnaire()` traite déjà `forme`.
        //
        // Sans cette ligne, `soc.gerant_actuel` restait vide alors que le nom était affiché juste
        // au-dessus dans « Personnes connues de cette société » — et la balise
        // `${soc.gerant_actuel}` du PV et des statuts mis à jour sortait vide.
        if ($gerant = $this->gerantActuel()) {
            $donnees['soc.gerant_actuel'] = $gerant;
        }

        if ($mere = $this->societeMere()) {
            $donnees['mere.denomination'] = $mere;
        }

        return $donnees;
    }

    /**
     * Projection restreinte aux colonnes nommées — le sens inverse de la correspondance.
     *
     * Sert au comblement d'un questionnaire déjà ouvert après un retour de formalité
     * ({@see \App\Services\EnregistrementRetourFormalite}) : seules les colonnes que le retour
     * vient d'écrire doivent voyager. Projeter toute la fiche à cette occasion remplirait des
     * clés sans rapport — mesuré le 2026-09-30 : un simple retour de NIF aurait rempli
     * `soc.objet_social`, `soc.duree` et neuf autres clés dans les dossiers ouverts, pour une
     * raison que personne n'aurait pu relier à l'événement.
     *
     * L'inverse vit ici, avec la table qu'il parcourt : le déduire dans le service aurait été
     * une seconde lecture de `CHAMPS_QUESTIONNAIRE`, donc une divergence de plus en attente.
     *
     * @param  array<int, string> $colonnes
     * @return array<string, mixed>
     */
    public function versQuestionnairePourColonnes(array $colonnes): array
    {
        $cles = array_keys(array_intersect(self::CHAMPS_QUESTIONNAIRE, $colonnes));

        return array_intersect_key($this->versQuestionnaire(), array_flip($cles));
    }

    /**
     * Dossier constitutif de la société, versé au registre.
     *
     * Nécessaire pour les sociétés que l'étude **n'a pas constituées** : il n'existe alors ni
     * dossier d'origine, ni statuts, ni RCCM en base. Rattachées à la société et non à un dossier,
     * ces pièces sont réutilisées par chacune de ses modifications futures — une seconde
     * modification deux ans plus tard doit les retrouver sans les redemander.
     *
     * Quatrième `documentable` de {@see DocumentFichier}, après Dossier, Formalite et Partie.
     */
    /**
     * Les associés de la société, passés et présents — une ligne par passage.
     *
     * Addendum v1.2 § 4.1. Avant cette table, le registre ne savait pas qui détenait la
     * société : `associesConnus()` relisait les parties du dossier de **constitution**, donc
     * rendait les associés d'origine pour toujours, et une cession de parts ne portait rien.
     */
    public function associes()
    {
        return $this->hasMany(SocieteAssocie::class)->orderByDesc('date_entree');
    }

    /** Ceux qui détiennent aujourd'hui — `date_sortie` nulle. */
    public function associesActuels()
    {
        return $this->hasMany(SocieteAssocie::class)->whereNull('date_sortie')->orderByDesc('nb_parts');
    }

    public function gerants()
    {
        return $this->hasMany(SocieteGerant::class)->orderByDesc('date_nomination');
    }

    public function gerantsEnFonction()
    {
        return $this->hasMany(SocieteGerant::class)->whereNull('date_fin')->orderByDesc('date_nomination');
    }

    /** Les opérations appliquées, de la plus récente à la plus ancienne. */
    public function historique()
    {
        return $this->hasMany(SocieteHistorique::class)->orderByDesc('date_effet')->orderByDesc('id');
    }

    /**
     * Nombre de parts réellement réparties entre les associés actuels.
     *
     * ⚠️ À distinguer de `nombre_parts`, qui est le nombre **statutaire**. Les deux doivent
     * coïncider, et l'écart est précisément ce que le contrôle bloquant de la répartition
     * projetée interdit ({@see \App\Services\EtatSocieteService}). Les confondre masquerait
     * l'erreur qu'on cherche à voir.
     */
    public function partsReparties(): int
    {
        return (int) $this->associesActuels()->sum('nb_parts');
    }

    public function piecesConstitutives()
    {
        return $this->morphMany(DocumentFichier::class, 'documentable')->orderBy('id');
    }

    /**
     * Pièces du dossier constitutif — slug ⇒ libellé + caractère requis.
     *
     * Même forme que {@see Partie::PIECES_REQUISES}, à ceci près que le caractère requis est porté
     * par la pièce : seules deux d'entre elles bloquent l'avancement.
     *
     * `statuts` est bloquant parce qu'on ne peut pas produire des « statuts mis à jour » sans avoir
     * vu les statuts d'origine — ce sont même eux qui en servent de gabarit (voir
     * {@see gabaritStatutsDocx()}). `rccm` l'est parce qu'il porte l'identité légale reprise dans
     * tous les actes.
     */
    public const PIECES_CONSTITUTIVES = [
        'statuts'             => ['label' => 'Statuts en vigueur',                        'requis' => true],
        'rccm'                => ['label' => 'Extrait / déclaration RCCM',                'requis' => true],
        'nif'                 => ['label' => 'NIF / attestation fiscale',                 'requis' => false],
        'actes_modificatifs'  => ['label' => 'PV et actes modificatifs antérieurs',       'requis' => false],
        'attestation_capital' => ['label' => 'Attestation de dépôt du capital',           'requis' => false],
        'insertion_jal'       => ['label' => "Insertion au journal d'annonces légales",   'requis' => false],
        'dnsv'                => ['label' => "DNSV d'origine",                            'requis' => false],
    ];

    /**
     * Cette société doit-elle fournir son dossier constitutif ?
     *
     * **C'est le pivot de tout le dispositif** : une société que l'étude a constituée n'a rien à
     * fournir — son dossier d'origine contient déjà statuts, PV, RCCM et DNSV, et `dossier_id` en
     * est la preuve. Seules les sociétés entrées au registre à la main (celles qu'un autre office a
     * constituées) sont concernées.
     */
    public function exigePiecesConstitutives(): bool
    {
        return $this->estExterne();
    }

    /**
     * Société constituée ailleurs — l'`origine = EXTERNE` de l'addendum v1.2 § 3.
     *
     * ⚠️ **Dérivée, et non stockée.** La spécification prévoit une colonne `origine` ; `dossier_id`
     * répond déjà à la question, et sans jamais pouvoir la contredire. Une colonne séparée aurait
     * pu dire « ÉTUDE » sur une fiche sans dossier, ou l'inverse — mesuré : les 15 fiches du
     * registre portent toutes leur dossier constitutif, aucune n'aurait servi à départager les
     * deux sources. Une seconde vérité qu'on n'a pas écrite est une divergence qu'on n'aura pas.
     *
     * Le nom est le pendant lisible de {@see exigePiecesConstitutives()}, qui exprimait la même
     * condition du point de vue de la checklist.
     */
    public function estExterne(): bool
    {
        return $this->dossier_id === null;
    }

    /**
     * État des pièces constitutives, prêt pour l'affichage.
     *
     * Miroir de {@see Partie::piecesChecklist()} — même forme de retour, donc les mêmes composants
     * de ligne (aperçu sous la ligne, téléversement) sont réutilisables tels quels.
     *
     * @return array<int, array>
     */
    public function piecesConstitutivesChecklist(): array
    {
        $existantes = $this->piecesConstitutives
            ->whereIn('categorie', array_keys(self::PIECES_CONSTITUTIVES))
            ->keyBy('categorie');

        return collect(self::PIECES_CONSTITUTIVES)->map(function (array $definition, string $slug) use ($existantes) {
            $piece = $existantes->get($slug);

            return [
                'id'             => $piece?->id,
                'categorie'      => $slug,
                'label'          => $definition['label'],
                // Une succursale n'a pas de statuts : les exiger bloquerait toute modification.
                'requis'         => $definition['requis'] && ! ($slug === 'statuts' && $this->estSuccursale()),
                'est_fourni'     => (bool) $piece?->est_fourni,
                'aUnFichier'     => (bool) $piece?->versionActuelle,
                'chemin_fichier' => $piece?->versionActuelle?->chemin_fichier,
                'nom_original'   => $piece?->versionActuelle?->nom_original,
                'version'        => $piece?->versionActuelle?->numero,
                // Seul un .docx peut servir de gabarit : le clerc doit le savoir avant la
                // génération, pas la découvrir en ouvrant l'acte produit.
                'exploitableCommeGabarit' => $slug === 'statuts' && $this->estDocx($piece),
            ];
        })->values()->all();
    }

    /**
     * Pièces requises non encore fournies — libellés, consommés par la règle bloquante.
     *
     * @return array<int, string>
     */
    public function piecesConstitutivesManquantes(): array
    {
        return collect($this->piecesConstitutivesChecklist())
            ->filter(fn (array $p) => $p['requis'] && !$p['aUnFichier'])
            ->pluck('label')
            ->values()
            ->all();
    }

    public function statutsEnVigueur(): ?DocumentFichier
    {
        return $this->piecesConstitutives->firstWhere('categorie', 'statuts');
    }

    /**
     * Chemin **absolu** des statuts déposés, s'ils peuvent servir de gabarit — `null` sinon.
     *
     * `PhpWord\TemplateProcessor` dézippe un OOXML : un PDF, un `.doc` ou une image le feraient
     * échouer. Le dépôt reste volontairement ouvert au PDF — c'est souvent ce que le client
     * apporte — mais seul un `.docx` est exploitable comme gabarit, et l'appelant retombe alors sur
     * le modèle de l'étude (voir ActesGeneratorService::gabaritPour()).
     */
    public function gabaritStatutsDocx(): ?string
    {
        return $this->gabaritStatutsEnVigueur()['absolu'] ?? null;
    }

    /**
     * Statuts **en vigueur** de la société, utilisables comme gabarit des statuts mis à jour.
     *
     * Trois sources, du plus récent au plus ancien :
     *
     *   1. la pièce constitutive `statuts` **déposée au registre** — le cas d'une société que
     *      l'étude n'a pas constituée ;
     *   2. le document `statuts_maj` de la **dernière modification devenue effective** ;
     *   3. le document `acte_principal` du **dossier de constitution**.
     *
     * Le point 2 n'est pas une élégance : après une première modification, les statuts en vigueur
     * sont ceux qu'elle a produits, non ceux de la constitution. Restreint aux dossiers en
     * **Expédition ou Clôture** — le seuil où {@see \App\Services\SocieteMutationService} considère
     * déjà la modification opposable. Un dossier de modification abandonné ne doit pas devenir la
     * référence des suivants.
     *
     * `origine` accompagne le chemin : le rédacteur doit savoir de quel texte il part (voir la
     * journalisation dans ActesGeneratorService).
     *
     * **Une génération brute n'est pas un texte** (2026-11-17). Copier le fichier produit par
     * l'application, c'est recopier les défauts du générateur *du jour où il a tourné* : les statuts
     * mis à jour de SOC-2026-0027, produits le 17 novembre, portaient « Né le
     * 1970-02-05T00:00:00.000000Z » et « (15000000) », hérités des statuts de constitution générés
     * le 6 août — avant la correction des dates et le séparateur de milliers (R13). Le générateur
     * du 17 novembre, lui, écrivait correctement. D'où :
     *
     *   - au point 2, un `statuts_maj` jamais retouché est **sauté** : c'est la copie de sa propre
     *     source, il n'apporte rien qu'on ne retrouve en remontant ;
     *   - au point 3, un acte de constitution jamais retouché est signalé par `reproduire` :
     *     l'appelant le **reproduit** depuis le modèle et le questionnaire de la constitution
     *     (ActesGeneratorService::gabaritPour()). `absolu` reste fourni, en repli.
     *
     * Un fichier retouché (`upload`, `signe_cachete`…) est en revanche copié tel quel : c'est le
     * texte du clerc, et lui seul.
     *
     * `depuis` dit ce que ce texte contient déjà : toute modification plus récente reste à y porter
     * ({@see modificationsApres()}).
     *
     * @return array{absolu: string, origine: string, reproduire?: DocumentFichier, depuis?: mixed}|null
     */
    public function gabaritStatutsEnVigueur(): ?array
    {
        // 1. Pièce déposée au registre.
        $this->loadMissing('piecesConstitutives.versionActuelle');
        $depose = $this->statutsEnVigueur();

        if ($this->estDocx($depose) && $chemin = $this->cheminExploitable($depose)) {
            return ['absolu' => $chemin, 'origine' => 'les statuts déposés au registre', 'depuis' => $depose->versionActuelle->created_at];
        }

        // 2. Statuts mis à jour de la dernière modification effective.
        // `whereHasMorph` et non `whereHas` : `documentable` est polymorphe, et un `whereHas` irait
        // chercher `societe_id` sur formalites et parties, qui ne l'ont pas.
        $modification = DocumentFichier::where('categorie', 'statuts_maj')
            ->whereHasMorph('documentable', [Dossier::class], fn ($q) => $q
                ->where('societe_id', $this->id)
                ->whereIn('etape', [EtapeDossier::Expedition->value, EtapeDossier::Cloture->value]))
            ->with(['versionActuelle', 'documentable'])
            ->latest('id')
            ->get()
            ->first(fn (DocumentFichier $d) => $this->estDocx($d) && $this->cheminExploitable($d)
                && ! self::estGenerationBrute($d));

        if ($modification) {
            return [
                'absolu'  => $this->cheminExploitable($modification),
                'origine' => 'les statuts mis à jour du dossier ' . $modification->documentable->reference,
                'depuis'  => $modification->documentable,
            ];
        }

        // 3. Statuts d'origine, produits par le dossier de constitution.
        if ($this->dossier_id) {
            $constitution = DocumentFichier::where('documentable_type', Dossier::class)
                ->where('documentable_id', $this->dossier_id)
                // `statuts` depuis le 2026-12-08 ; `acte_principal` reste accepté pour les
                // dossiers produits avant, que rien ne relit. Les deux, donc, et non l'un ou
                // l'autre : une société constituée en novembre doit continuer à retrouver ses
                // statuts.
                ->whereIn('categorie', ['statuts', 'acte_principal'])
                ->with('versionActuelle')
                ->latest('id')
                ->get()
                ->first(fn (DocumentFichier $d) => $this->estDocx($d) && $this->cheminExploitable($d));

            if ($constitution) {
                return [
                    'absolu'  => $this->cheminExploitable($constitution),
                    'origine' => 'les statuts du dossier de constitution ' . $this->dossier?->reference,
                    ...(self::estGenerationBrute($constitution) ? ['reproduire' => $constitution] : []),
                ];
            }
        }

        return null;
    }

    /**
     * Les modifications déjà effectives que des statuts pris à ce point ne contiennent pas.
     *
     * @param  Dossier|\Carbon\CarbonInterface|null $depuis `null` : les statuts de constitution
     * @return array<int, Dossier>
     */
    public function modificationsApres(mixed $depuis, Dossier $enCours): array
    {
        return Dossier::where('societe_id', $this->id)
            ->whereKeyNot($enCours->id)
            ->whereHas('typeActe', fn ($q) => $q->where('code', 'SOC-MOD'))
            ->whereIn('etape', [EtapeDossier::Expedition->value, EtapeDossier::Cloture->value])
            ->when($depuis instanceof Dossier, fn ($q) => $q->where('id', '>', $depuis->id))
            ->when($depuis instanceof \DateTimeInterface, fn ($q) => $q->where('created_at', '>', $depuis))
            ->with('questionnaire', 'typeActe')
            ->orderBy('id')
            ->get()
            ->reject(fn (Dossier $d) => $d->estNonAbouti())
            ->all();
    }

    /** Version courante produite par l'application et jamais remplacée par un fichier du clerc. */
    private static function estGenerationBrute(DocumentFichier $piece): bool
    {
        // Un document vierge aussi : le prendre pour un texte retouché le recopierait dans chaque
        // modification de la société. Il se reproduit depuis le modèle, une fois celui-ci chargé.
        return in_array($piece->versionActuelle?->source, ['genere', DocumentVersion::SOURCE_VIERGE], true);
    }

    /** Chemin absolu de la version courante, si le fichier est bien présent sur le disque. */
    private function cheminExploitable(?DocumentFichier $piece): ?string
    {
        $chemin = $piece?->versionActuelle?->chemin_fichier;

        return $chemin && Storage::disk('public')->exists($chemin)
            ? Storage::disk('public')->path($chemin)
            : null;
    }

    private function estDocx(?DocumentFichier $piece): bool
    {
        $chemin = $piece?->versionActuelle?->chemin_fichier;

        return $chemin !== null
            && strtolower(pathinfo($chemin, PATHINFO_EXTENSION)) === 'docx';
    }

    /** Sous-répertoire de stockage de ses pièces sur le disque `public`. */
    public function repertoirePieces(): string
    {
        return 'societes/' . $this->id;
    }

    /**
     * Personnes déjà connues pour cette société — associés, associé unique et gérants du
     * dossier de constitution, avec leur fiche client.
     *
     * Pour une cession de parts, le cédant est presque toujours un associé déjà fiché : le
     * proposer directement évite de le ressaisir, et garantit surtout que c'est bien la
     * **même** fiche client qui est réutilisée (décision #33 — la fiche client est la source
     * de vérité de l'identité, une ressaisie créerait un doublon concurrent).
     *
     * @return \Illuminate\Support\Collection<int, Partie>
     */
    /**
     * Les personnes connues de la société, sous la forme attendue par les écrans.
     *
     * Deux contrôleurs en ont besoin — `SocieteController::show()` pour le sélecteur de
     * l'assistant, `DossierController::show()` pour le modal d'édition du questionnaire — et
     * le front en tire les mêmes propositions dans les deux cas
     * ({@see candidatsDuRegistre} dans lib/partiesPayload.js). Recopier la projection aurait
     * suffi à ce que les deux écrans finissent par proposer des choses différentes.
     *
     * @return array<int, array{partie_id: int, client_id: ?int, nom: ?string, role: string, client: ?\App\Models\Client}>
     */
    public function personnesConnuesPourEcran(): array
    {
        return $this->associesConnus()
            ->map(fn ($personne) => [
                'partie_id' => $personne->id,
                'client_id' => $personne->client_id,
                'nom'       => $personne->nom,
                'role'      => $personne->role,
                'client'    => $personne->client,
            ])
            ->values()
            ->all();
    }

    public function associesConnus()
    {
        // ⚠️ **La table prime, le repli demeure.** `societe_associes` et `societe_gerants` sont la vérité depuis
        // l'addendum v1.2 ; mais tant que `ayelema:backfill-associes` n'a pas tourné sur une
        // fiche, elles sont vides — et rendre une liste vide ferait disparaître de l'écran des
        // personnes que l'étude connaît. Le repli lit les parties du dossier de constitution,
        // comme avant, et disparaîtra quand le backfill sera passé partout.
        $associes = $this->associesActuels()->with('client')->get();
        $gerants  = $this->gerantsEnFonction()->with('client')->get();

        if ($associes->isNotEmpty() || $gerants->isNotEmpty()) {
            $isAssocieUnique = \App\Enums\FormeSociete::tryFrom((string) $this->forme)?->exigeAssocieUnique() && $associes->count() === 1;

            $listeAssocies = $associes->map(fn (SocieteAssocie $a) => (object) [
                'id'        => $a->id,
                'nom'       => $a->nom,
                'role'      => $isAssocieUnique ? 'associe_unique' : 'associe',
                'client_id' => $a->client_id,
                'client'    => $a->client,
            ]);

            $listeGerants = $gerants->map(fn (SocieteGerant $g) => (object) [
                'id'        => $g->id,
                'nom'       => $g->nom,
                'role'      => 'gerant',
                'client_id' => $g->client_id,
                'client'    => $g->client,
            ]);

            return $listeAssocies->concat($listeGerants);
        }

        if (!$this->dossier_id) {
            return collect();
        }

        return Partie::query()
            ->where('dossier_id', $this->dossier_id)
            ->whereIn('role', ['associe', 'associe_unique', 'actionnaire', 'gerant'])
            ->with('client')
            ->get();
    }

    /**
     * Rôles susceptibles de tenir la direction, **par ordre de préférence**.
     *
     * Couvre les 9 formes, dont le dirigeant ne porte pas le même titre : `gerant` en SARL / SARLU /
     * SNC / SCS, `president` en SAS / SASU, `pca` et `dg` en SA, `administrateur` en GIE.
     *
     * `associe_unique` **en dernier** : c'est une déduction et non un rôle de direction déclaré —
     * dans une SARLU ou une SASU, l'associé unique dirige dans la quasi-totalité des cas, et le
     * questionnaire de constitution ne crée une partie dédiée que si la case « le gérant est une
     * personne différente de l'associé unique » a été cochée.
     *
     * L'ordre compte : sans lui, une SA rendrait son directeur général là où son PCA est le
     * représentant légal.
     *
     * `dirigeant` (2026-12-10) : le bloc des dirigeants d'une SAS / SASU, qui remplace la partie
     * `president` — gardée pour les dossiers antérieurs. Un seul rôle pour Président, DG et DGA :
     * c'est la ligne **Président** qui représente la société ({@see presidentParmi()}).
     *
     * SA (2026-12-11) : les administrateurs et la direction générale tiennent eux aussi le rôle
     * `dirigeant` (blocs `administrateurs` et `dirigeants`) — c'est la ligne **PCA** qui représente
     * la société. La direction générale, rôle `directeur_general`, ne vient qu'après : le DG n'est
     * pas le représentant légal d'une SA à conseil. `pca` et `dg` restent pour mémoire : aucune
     * partie ne les a jamais portés (mesuré le 2026-12-11).
     *
     * SAU (2026-12-22) : `administrateur_general`, le représentant légal d'une SAU sans conseil. Son
     * adjoint tient le même rôle : c'est la **fonction** qui les départage, comme pour `dirigeant`.
     */
    private const ROLES_DIRECTION = [
        'gerant', 'president', 'administrateur_general', 'dirigeant', 'pca', 'dg', 'directeur_general', 'administrateur', 'associe_unique',
    ];

    /**
     * Nom du dirigeant en exercice, ou `null` s'il est inconnu.
     *
     * Deux sources, dans cet ordre :
     *
     *   1. `direction['gerant']` — **autoritaire**, écrit par
     *      {@see \App\Services\SocieteMutationService} à chaque changement de gérance porté au
     *      registre. C'est la vérité dès qu'une modification a été appliquée.
     *   2. les parties du **dossier de constitution**, via {@see ROLES_DIRECTION}.
     *
     * Le repli n'est pas un raffinement : `direction` est nulle sur toutes les fiches issues du
     * backfill (le rapprochement des questionnaires ne la peuplait pas), donc sans lui le dirigeant
     * resterait introuvable pour l'intégralité du registre existant.
     *
     * Requête propre plutôt que passage par `associesConnus()` : celle-ci ne retient que les rôles
     * utiles à l'import de cédants (`associe`, `associe_unique`, `gerant`) et laisserait échapper le
     * président d'une SAS ou le PCA d'une SA.
     */
    public function gerantActuel(): ?string
    {
        $declare = $this->direction['gerant'] ?? null;

        if (filled($declare)) {
            return trim((string) $declare);
        }

        if (!$this->dossier_id) {
            return null;
        }

        $parties = Partie::query()
            ->where('dossier_id', $this->dossier_id)
            ->whereIn('role', self::ROLES_DIRECTION)
            ->get();

        $parNom = $parties->keyBy('role');

        foreach (['dirigeant', 'administrateur_general'] as $role) {
            $dirigeants = $parties->where('role', $role);
            if ($dirigeants->isNotEmpty()) {
                $parNom->put($role, $this->presidentParmi($dirigeants));
            }
        }

        foreach (self::ROLES_DIRECTION as $role) {
            $nom = $parNom->get($role)?->nom;

            if (filled($nom)) {
                return trim((string) $nom);
            }
        }

        return null;
    }

    /**
     * La ligne « Président », « Président du Conseil d'Administration » ou « Administrateur Général » parmi les dirigeants
     * du dossier de constitution.
     *
     * Une partie ne porte pas sa fonction : elle vit dans la ligne du questionnaire que la partie
     * désigne (`donnees_bloc` / `donnees_index`). **Aucun Président** — une SASU que l'associé
     * unique préside — rend `null` : le dirigeant est alors trouvé plus loin, à `associe_unique`,
     * et non attribué à un Directeur Général qui n'est pas le représentant légal.
     *
     * La ligne se lit dans **le bloc de la partie** : une SA a deux blocs de dirigeants
     * (`administrateurs`, `dirigeants`), et le même index y désigne deux personnes différentes.
     *
     * @param  \Illuminate\Support\Collection<int, Partie> $dirigeants
     */
    private function presidentParmi($dirigeants): ?Partie
    {
        $donnees = Dossier::find($this->dossier_id)?->questionnaire?->donnees ?? [];

        return $dirigeants->first(function (Partie $p) use ($donnees) {
            $ligne = $donnees[$p->donnees_bloc ?: 'dirigeants'][$p->donnees_index] ?? null;

            return is_array($ligne) && in_array($ligne['fonction'] ?? null, Partie::FONCTIONS_REPRESENTANT_LEGAL, true);
        });
    }

    /**
     * Liquidateur en exercice, ou `null`.
     *
     * Stocké dans le JSON `direction` — même emplacement que le gérant, écrit par le même
     * mécanisme d'effet à l'entrée en Expédition. Aucune colonne dédiée : le liquidateur est
     * un dirigeant de plus, pas une nature d'information nouvelle.
     *
     * **Pas de repli sur les parties du dossier**, contrairement à {@see gerantActuel()} : ce
     * repli y existe parce que `direction` est nulle sur toutes les fiches issues du backfill,
     * et qu'il va lire le dossier de **constitution**. Un liquidateur ne peut pas y figurer.
     * L'inventer depuis `ROLES_DIRECTION` rendrait le gérant sous le nom de liquidateur.
     */
    public function liquidateurActuel(): ?string
    {
        $nom = $this->direction['liquidateur'] ?? null;

        return filled($nom) ? trim((string) $nom) : null;
    }

    /** Qualité du liquidateur telle que déclarée à l'assemblée (associé, tiers désigné…). */
    public function liquidateurQualite(): ?string
    {
        $qualite = $this->direction['liquidateur_qualite'] ?? null;

        return filled($qualite) ? trim((string) $qualite) : null;
    }

    /**
     * Échéances de liquidation de cette fiche — **un seul calcul**, pour tous ses lecteurs.
     *
     * La commande d'alerte et l'écran du registre consomment celui-ci. Deux calculs
     * divergeraient : c'est exactement ce qui est arrivé au panneau « Actes attendus », qui
     * annonçait quatre documents là où `modeles_actes` n'en avait aucun d'actif.
     *
     * ⚠️ Les délais ne sont **pas garantis** — voir {@see JalonLiquidation}. `aVerifier` et
     * `source` voyagent avec chaque échéance pour que l'affichage et l'alerte le disent, au
     * lieu de présenter une hypothèse comme une règle.
     *
     * @return array<int, array{jalon: string, label: string, echeance: \Illuminate\Support\Carbon,
     *                          joursRestants: int, enRetard: bool, aVerifier: bool, source: string}>
     */
    public function echeancesLiquidation(): array
    {
        $echeances = [];

        foreach (JalonLiquidation::pourStatut($this->statut) as $jalon) {
            $depart = $this->{$jalon->colonneDepart()};

            if (! $depart) {
                // Jalon inapplicable : la date de départ n'est pas connue. Une fiche entrée au
                // registre à la main peut être en liquidation sans date de dissolution, et
                // inventer `created_at` comme point de départ produirait de fausses alertes.
                continue;
            }

            // Le délai décidé par l'acte prime sur le paramètre d'étude : le mandat du
            // liquidateur est fixé par l'assemblée, pas par une règle générale. Le paramètre
            // ne sert que de repli, pour une fiche sans dossier porteur.
            $mois     = $this->delaiDecideParLActe($jalon) ?? $jalon->delaiMois();
            $echeance = $depart->copy()->addMonths($mois)->startOfDay();

            $echeances[] = [
                'jalon'         => $jalon->value,
                'label'         => $jalon->label(),
                'echeance'      => $echeance,
                'joursRestants' => (int) now()->startOfDay()->diffInDays($echeance, false),
                'enRetard'      => $echeance->isPast(),
                // Un délai lu dans l'acte n'est plus une hypothèse : il ne porte ni le
                // marqueur « à vérifier » ni sa justification.
                'aVerifier'     => $jalon->aVerifier() && $this->delaiDecideParLActe($jalon) === null,
                'source'        => $this->delaiDecideParLActe($jalon) !== null
                    ? "Durée fixée par l'acte de dissolution."
                    : $jalon->source(),
            ];
        }

        return $echeances;
    }

    /**
     * Délai en mois que le **dossier de dissolution** a fixé pour ce jalon — `null` sinon.
     *
     * Lu sur le dernier dossier `SOC-DIS` de cette société, celui qui a prononcé la
     * dissolution. Rien n'est inventé si la clé est absente : l'appelant retombe alors sur le
     * paramètre d'étude, marqué à vérifier.
     */
    private function delaiDecideParLActe(JalonLiquidation $jalon): ?int
    {
        $cle = $jalon->cleDonneesDelai();

        if ($cle === null) {
            return null;
        }

        $valeur = $this->dossiers()
            ->aboutissables() // une dissolution non aboutie n'a rien décidé
            ->whereHas('typeActe', fn ($q) => $q->where('code', 'SOC-DIS'))
            ->with('questionnaire')
            ->latest('id')
            ->first()
            ?->questionnaire?->donnees[$cle] ?? null;

        return filled($valeur) && (int) $valeur > 0 ? (int) $valeur : null;
    }

    /**
     * Cette société est-elle immatriculée sans que son numéro figure au registre ?
     *
     * C'est la trace des données perdues avant la capture au retour de formalité : mesuré le
     * 2026-09-29, **5 des 6 sociétés** dont le dossier avait dépassé les formalités n'avaient
     * ni RCCM ni NIF. L'information existait sur l'extrait reçu ; rien ne l'enregistrait.
     *
     * Aucun rattrapage automatique n'est possible : `reference_document_recu` ne contient que
     * des valeurs de test, les importer remplirait le registre de faux numéros. On **signale**
     * donc, et l'étude corrige en une saisie — un blocage énuméré plutôt qu'un silence.
     *
     * ⚠️ Calculé depuis `dossiers`, jamais par `whereJsonContains` sur `formalites` : la
     * sémantique JSON diverge entre MySQL (développement) et SQLite (test).
     */
    /**
     * Les étapes au-delà des formalités — là où la société est réputée immatriculée.
     *
     * Dérivé de l'enum et non recopié : ajouter une étape après `Formalites` doit suffire, et
     * une liste en dur aurait laissé le registre juger sur un ordre périmé.
     *
     * @return array<int, string>
     */
    /**
     * Le siège en une ligne — quartier, commune, ville.
     *
     * Sur le modèle et non dans le contrôleur : le registre, l'autocomplétion et la carte de
     * synthèse de l'assistant montrent la même adresse, et trois compositions séparées auraient
     * fini par différer d'une virgule ou d'un champ.
     */
    public function siegeComplet(): ?string
    {
        $parties = array_filter([$this->siege_quartier, $this->siege_commune, $this->siege_ville]);

        return $parties === [] ? null : implode(', ', $parties);
    }

    public static function etapesApresFormalites(): array
    {
        return array_values(array_map(
            fn (EtapeDossier $e) => $e->value,
            array_filter(
                EtapeDossier::cases(),
                fn (EtapeDossier $e) => $e->ordre() > EtapeDossier::Formalites->ordre(),
            ),
        ));
    }

    /**
     * Version **requêtable** de {@see immatriculeeSansRccm()}.
     *
     * ⚠️ Les deux doivent dire la même chose, et `RegistreSocietesFiltresTest` l'affirme fiche
     * par fiche. Le prédicat PHP sert à l'affichage d'une ligne déjà chargée ; le scope sert à
     * **filtrer et compter**, ce que le prédicat ne peut pas faire sans charger tout le
     * registre — c'est d'ailleurs ce que la statistique de l'en-tête faisait à chaque
     * affichage de page.
     */
    // ⚠️ Nom distinct du prédicat, et non le même : Eloquent résout `Societe::xxx()` sur la
    // méthode d'instance avant de chercher un scope, et un scope homonyme lèverait
    // « Non-static method cannot be called statically » — constaté en l'écrivant.
    public function scopeManqueRccm($query)
    {
        return $query
            ->where(fn ($q) => $q->whereNull('rccm_numero')->orWhere('rccm_numero', ''))
            ->whereHas('dossiers', fn ($q) => $q->whereIn('etape', self::etapesApresFormalites()));
    }

    public function immatriculeeSansRccm(): bool
    {
        if (filled($this->rccm_numero)) {
            return false;
        }

        $this->loadMissing('dossiers');

        return $this->dossiers->contains(
            fn (Dossier $d) => $d->etape !== null
                && $d->etape->ordre() > EtapeDossier::Formalites->ordre(),
        );
    }

    /** Échéance la plus proche, ou `null` — ce qu'affiche la ligne du registre. */
    public function prochaineEcheanceLiquidation(): ?array
    {
        $echeances = $this->echeancesLiquidation();

        usort($echeances, fn (array $a, array $b) => $a['echeance'] <=> $b['echeance']);

        return $echeances[0] ?? null;
    }
}
