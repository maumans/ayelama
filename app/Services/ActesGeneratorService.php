<?php

namespace App\Services;

use App\Enums\TypeModificationStatutaire;
use App\Enums\DonneeAuRetour;
use App\Models\Dossier;
use App\Models\DocumentFichier;
use App\Models\JournalActivite;
use App\Models\DocumentAttendu;
use App\Models\ModeleActe;
use App\Models\Partie;
use App\Models\RevisionPoint;
use App\Models\TypeActe;
use App\Support\CheminModele;
use App\Support\DocumentsVente;
use App\Support\SuccessionVente;
use App\Support\VariantesTypeActe;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\TemplateProcessor;

class ActesGeneratorService
{
    /** @var array<int, string> Champs vides du dernier acte produit, à retenir avec sa version. */
    private array $champsVides = [];

    /** Type et nom de l'acte en cours : une vente ne date pas sa procuration comme son contrat. */
    private ?string $typeEnCours = null;

    private ?string $nomEnCours = null;

    /** Le versement que constate la quittance en cours, s'il est enregistré (module Vente, lot 5). */
    private ?\App\Models\VersementPrix $versementEnCours = null;

    /** @var array<int, array>|null Statuts mis à jour : les articles à reprendre à la main. */
    private ?array $articlesAReprendre = null;

    /** @var array<int, string> Ce que `RedactionVente::preparer()` n'a pas trouvé à ôter. */
    private array $introuvables = [];

    /**
     * Régénère un document déjà généré depuis son modèle actif, avec les données
     * (questionnaire) à jour. Retourne false sans effet si aucun modèle actif ne
     * correspond — appelant libre d'ignorer silencieusement ce cas (ex. régénération
     * en masse après édition du questionnaire) ou de le signaler (régénération manuelle).
     */
    public function regenererDocument(DocumentFichier $document): bool
    {
        // Un acte déposé à la main n'est jamais remplacé, d'où que vienne la demande (2026-12-30).
        if ($document->deposeALaMain()) {
            return false;
        }

        $dossier = $document->documentable;

        // `pourTypeActe` et non un `where` sur la colonne : un modèle peut servir plusieurs types
        // depuis le 2026-08-11 (les statuts d'une SARLU servent aussi à sa modification).
        $modele = $this->modeleDuDocument($dossier, $document);

        // Le vendeur ou l'acheteur a changé de nature : l'acte change de modèle, et prend son nom.
        // Sans quoi l'ancien resterait au dossier, et le nouveau s'y ajouterait.
        // De même quand l'étude a remplacé le modèle (titre foncier, 2026-12-29) : l'ancien est éteint,
        // et sans ce passage le document ne se referait plus jamais, sans un mot.
        $ancien = DocumentsVente::concerne($dossier->typeActe?->code) ? $modele ?? $this->modeleRemplace($dossier, $document) : null;
        if ($ancien) {
            $variantes = $this->variantesDuDossier($dossier);
            if (! $modele || ! $this->sertUneVariante($modele, $dossier->typeActe, $variantes)) {
                $modele = ModeleActe::pourTypeActe($dossier->type_acte_id)->with('rattachements')
                    ->where('type_document', $ancien->type_document)->where('est_actif', true)->orderBy('id')->get()
                    ->first(fn (ModeleActe $m) => $this->sertUneVariante($m, $dossier->typeActe, $variantes)
                        && DocumentsVente::memeQuittance($m->nom, $ancien->nom));

                if (! $modele) {
                    JournalActivite::enregistrer(
                        $dossier,
                        Str::limit("« {$document->nom} » n'a pas été refait : aucun modèle actif pour ce vendeur et cet acheteur", 240),
                        'generation',
                        ['document' => $document->nom, 'variantes' => $variantes],
                    );

                    return false;
                }

                $document->nom = str_replace($ancien->nom, $modele->nom, $document->nom);
                $document->modele_acte_id = $modele->id;
                // Des héritiers vendent à présent, et leur modèle manque : l'acte écrit pour l'ancien
                // vendeur ne peut pas rester sous ce nom. Sa version reste à l'historique.
                if (SuccessionVente::vendeurEstUneSuccession($dossier->questionnaire?->donnees ?? []) && ! $document->est_signe_cachete
                    && ! \App\Support\CheminModele::existe($modele->chemin_fichier)) {
                    $document->version_actuelle_id = null;
                    $document->unsetRelation('versionActuelle');
                }
                $document->save();
            }
        }

        // `gabaritPour()` et non le modèle seul : sans ce partage, « Régénérer » repartirait du
        // gabarit de l'étude et écraserait des statuts reconstruits depuis ceux d'une société qu'on
        // n'a pas constituée. C'est aussi ce qui permet de régénérer alors qu'**aucun** modèle actif
        // n'existe — le cas des statuts hérités, dont le modèle `statuts_maj` reste inactif faute de
        // gabarit fourni à l'étude.
        $gabarit = $this->gabaritPour($dossier, $document->categorie, $modele);

        if (! $gabarit) {
            return false;
        }

        // Le contenu change : la vérification déjà enregistrée n'est plus fiable.
        RevisionPoint::perimerPour($document, $dossier);

        $referenceActe = $document->reference_acte;
        if (! $referenceActe) {
            $numeroActe = DocumentFichier::where('documentable_type', Dossier::class)
                ->where('documentable_id', $dossier->id)
                ->max('numero_acte') + 1;
                
            $notaireInitials = $dossier->notaire?->initiales ?? 'XX';
            $redacteurInitials = $dossier->redacteur?->initiales ?? 'XX';
            $referenceActe = sprintf('%s/%s/%s/%02d', $notaireInitials, $redacteurInitials, $dossier->reference, $numeroActe);
            
            $document->numero_acte = $numeroActe;
            $document->reference_acte = $referenceActe;
            $document->save();
        }

        [$this->typeEnCours, $this->nomEnCours] = [$document->categorie, $document->nom];
        $this->versementEnCours = \App\Models\VersementPrix::where('quittance_id', $document->id)->first();
        $chemin = $this->genererDepuisGabarit($dossier, $gabarit, Str::slug($document->nom), $referenceActe);

        // Modèle absent ou illisible : la version en place, s'il y en a une, reste. L'historique le dit.
        if ($chemin === null) {
            return false;
        }

        $document->nouvelleVersion($chemin, 'documents/' . $dossier->reference, ['source' => 'genere', 'champs_vides' => $this->champsVides]);
        $document->update([
            'statut' => 'a_editer',
            // Le fichier est refait : la confirmation donnée sur le précédent ne vaut plus.
            'articles_a_reprendre' => $this->articlesAReprendre, 'articles_repris_at' => null, 'articles_repris_par_id' => null,
        ]);

        return true;
    }

    /**
     * Statuts déposés, puis questionnaire modifié : la confirmation de l'étude tombe, et la liste des
     * articles est refaite **sur son fichier**, avec les nouvelles valeurs.
     */
    public function revoirArticles(DocumentFichier $document): void
    {
        $dossier = $document->documentable?->fresh();
        $chemin  = $document->versionActuelle?->chemin_fichier;
        if ($document->categorie !== 'statuts_maj' || ! $dossier || ! $chemin) {
            return;
        }

        $modifications = $this->modificationsAEcrire($dossier, $dossier->societe?->gabaritStatutsEnVigueur()) ?: [$dossier];
        $document->update([
            'articles_a_reprendre' => \App\Support\StatutsMisAJour::aReprendre($modifications, storage_path('app/public/' . $chemin)) ?: null,
            'articles_repris_at'   => null, 'articles_repris_par_id' => null,
        ]);
    }

    /** @return array<int, Dossier> */
    private function modificationsAEcrire(Dossier $dossier, ?array $enVigueur): array
    {
        return $enVigueur
            ? [...$dossier->societe->modificationsApres($enVigueur['depuis'] ?? null, $dossier), $dossier]
            : [];
    }

    /**
     * Génère les actes du dossier depuis les modèles actifs de son type d'acte.
     *
     * Appelée au passage Initialisation → Édition (`DossierStepService::avancer()`), et
     * non plus à la création : les actes sont ainsi produits sur un questionnaire que le
     * client a validé par son accord signé.
     *
     * **Ne régénère jamais un acte déjà présent** — correspondance par `nom`, même
     * convention que `DocumentController::regenerer()`. Sans ce garde-fou, un renvoi en
     * correction (qui ramène le dossier en Édition, donc repasse ici) écraserait les
     * actes corrigés à la main. Pour régénérer volontairement, il y a le bouton dédié.
     *
     * @return int Nombre d'actes effectivement créés.
     */
    public function genererActesDepuisModeles(Dossier $dossier): int
    {
        return $this->produireActes($dossier)['crees'];
    }

    /**
     * Produit les actes et **dit ce qui s'est passé** — `crees` et `attendus`.
     *
     * Nécessaire pour distinguer trois situations que le bouton « Générer » confondait en un seul
     * message trompeur : aucun gabarit configuré pour ce processus, tout est déjà présent au dossier,
     * ou *n* actes produits. Le premier cas est un défaut de configuration, les deux autres non.
     *
     * @param  array<int, string>|null $types ne produire que ces types de document
     * @return array{crees: int, attendus: int}
     */
    public function produireActes(Dossier $dossier, ?array $types = null): array
    {
        $dossier->loadMissing('documents', 'questionnaire', 'typeActe');
        $aProduire = array_filter(
            $this->actesAProduire($dossier),
            fn (array $acte) => $types === null || in_array($acte['type_document'], $types, true),
        );
        $crees     = 0;

        foreach ($aProduire as $acte) {
            // Une vente n'a qu'un document de chaque type : produit par un modèle remplacé depuis, il
            // est au dossier sous l'ancien nom, et le nouveau ferait double emploi.
            $present = $dossier->documents->firstWhere('nom', $acte['nom'])
                ?? (DocumentsVente::concerne($dossier->typeActe?->code) && DocumentsVente::dejaAuDossier($dossier, $acte['type_document'])
                    ? $dossier->documents->firstWhere('categorie', $acte['type_document']) : null);

            if ($present) {
                // Il attendait son modèle : chargé depuis, l'acte se produit à sa place.
                if ($present->attendSonModele() && ! $present->est_signe_cachete && $this->regenererDocument($present)) {
                    $crees++;
                }
                continue;
            }

            if ($this->creerActe($dossier, $acte['nom'], $acte['type_document'], $acte['gabarit'], $acte['modele_acte_id'])?->version_actuelle_id) {
                $crees++;
            }
        }

        return ['crees' => $crees, 'attendus' => count($aProduire)];
    }

    /**
     * Une quittance de plus : il y en a une par versement, là où les autres actes n'existent qu'une
     * fois. Le rang dans le nom les distingue, et `modele_acte_id` permet de la refaire.
     *
     * `null` si son modèle est absent ou illisible : rien n'est alors ajouté au dossier.
     */
    public function produireQuittance(Dossier $dossier, ModeleActe $modele, ?\App\Models\VersementPrix $versement = null): ?DocumentFichier
    {
        $dossier->loadMissing('questionnaire', 'typeActe');
        // Le plus grand rang et non le nombre : une quittance supprimée ne doit pas faire doublon.
        $rang = $dossier->documents()->where('categorie', DocumentsVente::QUITTANCE)->pluck('nom')
            ->map(fn (string $nom) => preg_match('/ n° (\d+)$/u', $nom, $m) ? (int) $m[1] : 0)->max() + 1;

        $quittance = $this->creerActe(
            $dossier,
            "{$modele->nom} n° {$rang}",
            DocumentsVente::QUITTANCE,
            $this->gabaritPour($dossier, DocumentsVente::QUITTANCE, $modele),
            $modele->id,
            $versement,
        );
        if ($quittance) {
            $versement?->update(['quittance_id' => $quittance->id]);
        }

        return $quittance;
    }

    /**
     * L'acte entre au dossier même sans modèle, mais **sans fichier** : l'écran écrit « Modèle à
     * téléverser » et l'étude peut y déposer le sien. Une quittance, elle, ne s'annonce pas à vide.
     */
    private function creerActe(Dossier $dossier, string $nom, string $type, array $gabarit, ?int $modeleId, ?\App\Models\VersementPrix $versement = null): ?DocumentFichier
    {
        $numeroActe = DocumentFichier::where('documentable_type', Dossier::class)
            ->where('documentable_id', $dossier->id)
            ->max('numero_acte') + 1;

        $notaireInitials = $dossier->notaire?->initiales ?? 'XX';
        $redacteurInitials = $dossier->redacteur?->initiales ?? 'XX';
        $referenceActe = sprintf('%s/%s/%s/%02d', $notaireInitials, $redacteurInitials, $dossier->reference, $numeroActe);

        [$this->typeEnCours, $this->nomEnCours] = [$type, $nom];
        $this->versementEnCours = $versement;
        $chemin = $this->genererDepuisGabarit($dossier, $gabarit, Str::slug($nom), $referenceActe);
        if ($chemin === null && $type === DocumentsVente::QUITTANCE) {
            return null;
        }

        $document = $dossier->documents()->create([
            'nom'            => $nom,
            'categorie'      => $type,
            'statut'         => 'a_editer',
            'numero_acte'    => $numeroActe,
            'reference_acte' => $referenceActe,
            'modele_acte_id' => $modeleId,
            'articles_a_reprendre' => $this->articlesAReprendre,
        ]);
        if ($chemin !== null) {
            $document->nouvelleVersion($chemin, 'documents/' . $dossier->reference, ['source' => 'genere', 'champs_vides' => $this->champsVides]);
        }

        return $document;
    }

    /**
     * Le modèle d'un document déjà produit. Par son **nom**, convention de toujours ; à défaut par
     * `modele_acte_id`, seul lien d'une quittance, dont le nom porte un rang.
     */
    private function modeleDuDocument(Dossier $dossier, DocumentFichier $document): ?ModeleActe
    {
        $actifs = fn () => ModeleActe::pourTypeActe($dossier->type_acte_id)->with('rattachements')->where('est_actif', true);

        return $actifs()->where('nom', $document->nom)->first()
            ?? ($document->modele_acte_id && $document->categorie === DocumentsVente::QUITTANCE
                ? $actifs()->whereKey($document->modele_acte_id)->first()
                : null);
    }

    /** Le modèle dont un document est issu quand il n'est plus en service. */
    private function modeleRemplace(Dossier $dossier, DocumentFichier $document): ?ModeleActe
    {
        return ($document->modele_acte_id ? ModeleActe::find($document->modele_acte_id) : null)
            ?? ModeleActe::pourTypeActe($dossier->type_acte_id)->where('nom', $document->nom)->first();
    }

    /**
     * Actes à produire pour ce dossier : leur nom, leur `type_document` et le gabarit à employer.
     *
     * Deux sources, dans cet ordre :
     *
     *   1. les **modèles actifs** du type d'acte, filtrés par les modifications décidées
     *      (`typesDocumentsRetenus()`) ;
     *   2. les types dont le gabarit peut être **hérité de la société** (§TYPES_A_GABARIT_HERITABLE).
     *      Cette seconde passe est indispensable : le modèle `statuts_maj` est seedé **inactif**,
     *      faute de gabarit fourni à l'étude. Sans elle, « Statuts mis à jour » n'apparaîtrait
     *      jamais au dossier alors que les statuts déposés permettent parfaitement de le produire.
     *
     * @return array<int, array{nom: string, type_document: string, gabarit: array}>
     */
    private function actesAProduire(Dossier $dossier): array
    {
        $aProduire = [];

        foreach ($this->actesPrevusPour($dossier) as $prevu) {
            // `gabaritPour()` a besoin du dossier — il peut hériter des statuts de la société, ce
            // que `actesPrevus()` ne sait pas. Un acte annoncé « attendu sans gabarit » peut donc
            // devenir productible ici, et c'est voulu.
            $gabarit = $this->gabaritPour($dossier, $prevu['type_document'], $prevu['modele']);

            if (! $gabarit) {
                continue;
            }

            $aProduire[] = [
                'nom'           => $prevu['nom'],
                'type_document' => $prevu['type_document'],
                'gabarit'       => $gabarit,
                'modele_acte_id' => $prevu['modele']?->id,
            ];
        }

        return $aProduire;
    }

    /** L'application sait-elle produire cet acte prévu ? Même décision que {@see actesAProduire()}. */
    public function peutProduire(Dossier $dossier, array $prevu): bool
    {
        if ($prevu['type_document'] === 'statuts_maj' && $dossier->typeActe?->code === 'SOC-MOD' && $dossier->societe?->gabaritStatutsEnVigueur()) {
            return true;
        }

        return $prevu['modele'] !== null;
    }

    /**
     * Les actes prévus pour **ce** dossier : ceux de sa procédure, moins ceux qu'une vente ne demande
     * pas. Partagé par la génération et l'encart « actes manquants » : les deux doivent s'accorder.
     *
     * @return array<int, array{nom: string, type_document: string, modele: ?ModeleActe, a_gabarit: bool}>
     */
    public function actesPrevusPour(Dossier $dossier): array
    {
        return DocumentsVente::retenir(
            $dossier->typeActe?->code,
            $this->actesPrevus($dossier->typeActe, $this->variantesDuDossier($dossier)),
            $dossier->questionnaire?->donnees ?? [],
            $dossier->etape,
            $dossier->documents_choisis,
        );
    }

    /**
     * Ce qu'une procédure produira, **sans dossier** : son type d'acte et ses variantes suffisent.
     *
     * Extrait de `actesAProduire()` pour que l'assistant puisse annoncer les actes **avant** que le
     * dossier existe. La règle — rôle attendu × variante × `applicable_tous` — n'est écrite qu'ici :
     * la réécrire en JavaScript pour l'aperçu garantirait la divergence entre ce qui est annoncé et
     * ce qui est produit, exactement le défaut que la carte « Actes à produire » présentait.
     *
     * Les lignes **sans gabarit** sont retournées elles aussi, marquées : c'est précisément
     * l'information utile avant création. `actesAProduire()` les écarte ensuite.
     *
     * @param  array<int, string> $variantes valeurs techniques
     * @return array<int, array{nom: string, type_document: string, modele: ?ModeleActe, a_gabarit: bool}>
     */
    public function actesPrevus(?TypeActe $typeActe, array $variantes = []): array
    {
        if (! $typeActe) {
            return [];
        }

        $retenus   = $this->typesDocumentsRetenusPour($typeActe, $variantes);
        $estRetenu = fn (?string $type) => $retenus === null || in_array($type, $retenus, true);

        // Tous les modèles, actifs ou non : les inactifs servent à retrouver le **nom** attendu d'un
        // acte dont le gabarit est hérité ou manquant, plutôt que d'en inventer un.
        // Les rôles ne sont pas une relation Eloquent : `rolesRemplis()` les lit en mémoïsant
        // (voir ModeleActe), il n'y a donc rien à charger d'avance pour eux.
        $modeles = ModeleActe::pourTypeActe($typeActe->id)
            ->with('rattachements')
            ->orderBy('type_document')
            ->get();

        $prevus        = [];
        $typesCouverts = [];

        foreach ($modeles->where('est_actif', true) as $modele) {
            // Un gabarit peut remplir plusieurs rôles : celui qu'on retient est le rôle attendu par
            // cette procédure, pas nécessairement son rôle principal. C'est ce qui permet à un
            // gabarit de statuts de servir `acte_principal` en création et `statuts_maj` ici.
            $role = $this->rolePourProcedure($modele, $retenus);
            if ($role === null || ! $estRetenu($role)) {
                continue;
            }

            // Un acte de cession ne doit pas être produit sur un dossier qui ne décide aucune
            // cession, même si son gabarit est actif.
            if (! $this->sertUneVariante($modele, $typeActe, $variantes)) {
                continue;
            }

            $prevus[]        = ['nom' => $modele->nom, 'type_document' => $role, 'modele' => $modele, 'a_gabarit' => true];
            $typesCouverts[] = $role;
        }

        // Rôles attendus par la procédure que **aucun** gabarit actif ne remplit. Sans eux, un
        // manque de configuration resterait invisible jusqu'à la génération.
        foreach ($retenus ?? [] as $role) {
            if (in_array($role, $typesCouverts, true) || in_array($role, self::TYPES_DOCUMENTS_INCONDITIONNELS, true)) {
                continue;
            }

            // ⚠️ **Le nom se cherche parmi les gabarits qui servent cette variante**, pas parmi
            // tous ceux du type d'acte. `firstWhere('type_document', …)` seul rendait le
            // premier venu : une **clôture de liquidation** s'annonçait « Acte de dissolution
            // et liquidation », nom du marque-place de l'autre variante. Rien de faux n'était
            // produit — le gabarit est nul dans les deux cas — mais l'écran nommait à l'étude
            // un acte qu'elle n'allait pas établir, ce qui est pire qu'un libellé générique.
            // ⚠️ **Aucun repli sur un gabarit d'une autre variante.** La première version en
            // gardait un (`?? firstWhere('type_document', …)`), et il suffisait qu'aucun
            // gabarit ne serve la variante courante pour que le nom d'une autre remonte :
            // une dissolution s'annonçait « PV de clôture de liquidation ». Faute de gabarit
            // pour cette variante-ci, c'est le libellé générique du rôle qui s'affiche — il
            // ne dit pas grand-chose, mais il ne dit rien de faux.
            $marquePlace = $modeles->first(
                fn (ModeleActe $m) => $m->type_document === $role
                    && $this->sertUneVariante($m, $typeActe, $variantes),
            );

            $prevus[] = [
                'nom'           => $marquePlace?->nom
                    ?? self::TYPES_A_GABARIT_HERITABLE[$role]
                    ?? ModeleActe::TYPES_DOCUMENT[$role]
                    ?? $role,
                'type_document' => $role,
                'modele'        => null,
                'a_gabarit'     => false,
            ];
        }

        // Type **décliné** mais sans règle écrite : la boucle ci-dessus ne tourne pas (`retenus`
        // est nul), si bien qu'un dossier de dissolution n'affichait strictement rien — ni acte,
        // ni manque. Ses deux gabarits sont des marque-places (`est_actif = false`, fichier
        // absent), et un marque-place inactif était donc indiscernable d'une procédure achevée.
        //
        // **Portée volontairement restreinte** aux types déclinés sans référence. Mesuré le
        // 2026-09-28 : 54 des 69 modèles sont inactifs, répartis sur 22 des 24 types. Étendre ce
        // signalement à tous les types aurait rendu bavardes les créations, ventes et baux d'un
        // coup — SOC-SA afficherait sept actes manquants. Le bruit aurait noyé le signal. La
        // restriction n'est pas arbitraire : un type sans variante n'a **pas** de liste attendue,
        // ses actes sont par définition ceux de ses gabarits actifs (voir `processus()`).
        if ($retenus === null && VariantesTypeActe::existePour($typeActe->code)) {
            foreach ($modeles->where('est_actif', false) as $modele) {
                if (! $this->sertUneVariante($modele, $typeActe, $variantes)) {
                    continue;
                }

                $role = $modele->type_document;

                if ($role === null || in_array($role, $typesCouverts, true)) {
                    continue;
                }

                $prevus[]        = [
                    'nom'           => $modele->nom,
                    'type_document' => $role,
                    'modele'        => null,
                    'a_gabarit'     => false,
                ];
                $typesCouverts[] = $role;
            }
        }

        return $prevus;
    }

    /**
     * Types de document dont le gabarit peut venir de la société plutôt que de la bibliothèque de
     * modèles — `type_document` ⇒ nom par défaut si aucun modèle ne le porte.
     *
     * Les statuts seulement, et c'est délibéré : ce sont les seuls dont le contenu appartient à la
     * société et non à l'étude. Un procès-verbal ou une déclaration RCCM se rédigent selon les
     * usages de l'office, pas selon ceux du confrère qui a constitué la société.
     */
    private const TYPES_A_GABARIT_HERITABLE = ['statuts_maj' => 'Statuts mis à jour'];

    /**
     * Gabarit à employer pour un type de document — la décision, en **un seul endroit**.
     *
     * Consommée par `genererActesDepuisModeles()` **et** par `regenererDocument()` : sans ce
     * partage, le bouton « Régénérer » repartirait du modèle de l'étude et écraserait des statuts
     * reconstruits depuis ceux de la société. Même raison qui a fait extraire
     * `Bareme::estApplicableA()` plutôt que de dupliquer le prédicat entre facturation et
     * formalités.
     *
     * @return array{absolu?: string, relatif?: string, herite: bool}|null
     */
    private function gabaritPour(Dossier $dossier, ?string $typeDocument, ?ModeleActe $modele): ?array
    {
        if ($typeDocument === 'statuts_maj' && $dossier->typeActe?->code === 'SOC-MOD') {
            // Trois sources possibles, du plus récent au plus ancien : statuts déposés au registre,
            // statuts mis à jour de la dernière modification effective, statuts du dossier de
            // constitution. Toujours préférable à un gabarit générique, dont ni les articles ni la
            // numérotation ne correspondraient à cette société.
            $enVigueur = $dossier->societe?->gabaritStatutsEnVigueur();
            // Ce que ces statuts ne contiennent pas encore : les modifications effectives depuis, puis
            // celle de ce dossier. Elles étaient oubliées, et l'acte sortait identique au précédent.
            $modifications = $this->modificationsAEcrire($dossier, $enVigueur);

            // Statuts de constitution jamais retouchés : on les reproduit plutôt que de recopier
            // les défauts du générateur du jour où ils ont été produits (voir
            // Societe::gabaritStatutsEnVigueur()). Le fichier est temporaire, supprimé par
            // genererDepuisGabarit() une fois les statuts mis à jour écrits.
            if (isset($enVigueur['reproduire']) && ($reproduit = $this->reproduireActe($enVigueur['reproduire'], $modifications)) !== null) {
                return [
                    'absolu'     => $reproduit,
                    'herite'     => true,
                    'origine'    => $enVigueur['origine'] . ', reproduits depuis son questionnaire',
                    'temporaire' => true,
                    'modifications' => $modifications,
                ];
            }

            if ($enVigueur) {
                return [
                    'absolu'  => $enVigueur['absolu'],
                    'herite'  => true,
                    'origine' => $enVigueur['origine'],
                    'modifications' => $modifications,
                ];
            }
        }

        return $modele ? ['relatif' => $modele->chemin_fichier, 'herite' => false] : null;
    }

    /**
     * `type_document` des modèles à retenir pour ce dossier, ou `null` quand tous
     * s'appliquent — le cas de tous les types d'acte sauf `SOC-MOD`.
     *
     * Une modification de statuts ne produit pas les mêmes actes selon ce qui a été décidé :
     * une cession de parts donne un acte de cession, un transfert de siège n'en donne pas, et
     * une diminution de capital ne donne **aucune** DNSV, contrairement à une augmentation.
     * Sans ce filtre, le dossier recevait tous les modèles du type d'acte : un transfert de
     * siège arrivait en Édition avec un acte de cession vide et une DNSV sans objet, à
     * supprimer à la main.
     *
     * Aucune colonne n'a été ajoutée pour cela : `modeles_actes.type_document` **est** déjà le
     * vocabulaire qui porte la distinction (`dnsv`, `rccm`, `acte_principal`…), et les clés de
     * `TypeModificationStatutaire::documentsRequis()` sont posées dans ce même vocabulaire.
     *
     * @return array<int, string>|null
     */
    /**
     * Variantes décidées par ce dossier — `[]` si son type d'acte ne se décline pas.
     *
     * @return array<int, string> valeurs techniques
     */
    private function variantesDuDossier(Dossier $dossier): array
    {
        // Délègue au registre depuis le 2026-09-28 : cette méthode nommait `modif.types` en dur
        // et ne pouvait donc rendre que des modifications statutaires, alors que sa garde
        // `existePour()` laissait déjà entendre qu'elle traitait tous les types déclinés. Un
        // dossier de dissolution y recevait [] et voyait passer *tous* les gabarits du type.
        return VariantesTypeActe::valeursDuDossier($dossier);
    }

    /**
     * Ce gabarit sert-il au moins une des variantes décidées par le dossier ?
     *
     * Un type d'acte sans variante laisse passer : c'est le cas de toutes les créations, ventes,
     * baux et hypothèques, dont le comportement reste celui d'avant.
     *
     * @param array<int, string> $variantes
     */
    private function sertUneVariante(ModeleActe $modele, TypeActe $typeActe, array $variantes): bool
    {
        if (! VariantesTypeActe::existePour($typeActe->code)) {
            return $modele->applicablePour($typeActe);
        }

        // Aucune variante décidée : seuls les gabarits non restreints passent. Un dossier dont le
        // type de modification n'est pas encore précisé ne doit pas se remplir d'actes hors sujet.
        if ($variantes === []) {
            return $modele->applicablePour($typeActe, null);
        }

        foreach ($variantes as $variante) {
            if ($modele->applicablePour($typeActe, $variante)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rôle sous lequel ce gabarit est retenu pour cette procédure.
     *
     * Un gabarit remplissant plusieurs rôles (statuts de constitution *et* statuts mis à jour) doit
     * être retenu sous celui que la procédure attend, pas sous son rôle principal — sinon un gabarit
     * de statuts partagé serait rejeté par le filtre alors qu'il couvre exactement le besoin.
     *
     * @param array<int, string>|null $retenus
     */
    /**
     * Rôles qu'un type d'acte attend, toutes variantes confondues — `null` s'il n'en déclare aucun.
     *
     * `null` n'est pas « rien » mais « tout » : une constitution, une vente ou un bail acceptent
     * n'importe quel rôle, faute de liste de documents attendus. La modale des modèles s'en sert
     * pour distinguer les rôles pertinents des autres, et ne scinde donc pas sa liste dans ce cas.
     *
     * Motivé par une configuration restée sans effet : un gabarit portait le rôle « Déclaration de
     * modification RCCM » — qui n'existe que dans la procédure de modification — tout en n'étant
     * rattaché qu'à des constitutions. Rien ne le signalait, et l'acte n'était produit nulle part.
     *
     * @return array<int, string>|null
     */
    public function rolesAttendusPour(TypeActe $typeActe): ?array
    {
        $variantes = array_column(VariantesTypeActe::options($typeActe->code), 'valeur');

        // Sans variante, la procédure est unique : ses attendus se lisent d'un coup. Avec, on prend
        // l'union — un gabarit sert le type d'acte, pas une résolution en particulier.
        $cibles = $variantes === [] ? [[]] : array_map(fn (string $v) => [$v], $variantes);

        $roles = [];
        foreach ($cibles as $cible) {
            $retenus = $this->typesDocumentsRetenusPour($typeActe, $cible);

            if ($retenus === null) {
                return null;
            }

            $roles = [...$roles, ...$retenus];
        }

        return array_values(array_unique($roles));
    }

    private function rolePourProcedure(ModeleActe $modele, ?array $retenus): ?string
    {
        $roles = $modele->rolesRemplis();

        if ($retenus === null) {
            // Aucune attente de la procédure — le cas de tous les types d'actes sauf `SOC-MOD`.
            // Le **rôle principal** tranche alors, et non le premier rôle rencontré : `type_document`
            // est la déclaration explicite de l'administrateur, l'ordre d'insertion en table n'en est
            // pas une. Sans cela, un gabarit « RCCM » déclarant aussi `declaration_rccm` produisait
            // un document typé `declaration_rccm` sur une constitution, au seul motif que ce rôle
            // avait été enregistré en premier.
            return in_array($modele->type_document, $roles, true)
                ? $modele->type_document
                : ($roles[0] ?? $modele->type_document);
        }

        foreach ($retenus as $attendu) {
            if (in_array($attendu, $roles, true)) {
                return $attendu;
            }
        }

        return null;
    }

    /**
     * Documents attendus **configurés** pour ce dossier — `null` si l'étude n'a rien configuré.
     *
     * Union sur les variantes décidées : une assemblée qui décide une cession et un transfert de
     * siège attend les documents des deux, sans doublon.
     *
     * @return array<int, string>|null
     */
    private function documentsAttendusConfiguresPour(TypeActe $typeActe, array $variantes): ?array
    {
        if (DocumentAttendu::where('type_acte_id', $typeActe->id)->doesntExist()) {
            return null;
        }

        // Aucune variante décidée : seules les lignes non restreintes s'appliquent.
        $cibles = $variantes === [] ? [null] : $variantes;

        $slugs = [];
        foreach ($cibles as $variante) {
            $slugs = [
                ...$slugs,
                ...DocumentAttendu::pourProcedure($typeActe->id, $variante)
                    ->pluck('type_document')
                    ->all(),
            ];
        }

        return array_values(array_unique([...$slugs, ...self::TYPES_DOCUMENTS_INCONDITIONNELS]));
    }

    private function typesDocumentsRetenusPour(TypeActe $typeActe, array $variantes): ?array
    {
        // Configuration de l'étude d'abord : `documents_attendus` prime dès qu'une ligne existe pour
        // ce type d'acte. Vide, on replie sur la règle écrite — garantie que le déploiement ne
        // change rien tant que personne n'a pris la main.
        $configures = $this->documentsAttendusConfiguresPour($typeActe, $variantes);
        if ($configures !== null) {
            return $configures;
        }

        // `!== 'SOC-MOD'` codé en dur jusqu'au 2026-09-28. La référence écrite est désormais
        // portée par la variante elle-même (`documentsReference()`), ce qui distingue deux cas
        // que le code en dur confondait :
        //
        //   - le type ne se décline pas (vente, bail, hypothèque) → `null`, tous ses gabarits ;
        //   - le type se décline mais **aucune règle écrite ne dit quels documents produire**
        //     → `null` également, et c'est le cas de la dissolution. Le compte rendu de
        //     juillet 2026 n'en parle pas ; inventer une liste la ferait afficher comme
        //     faisant foi par l'écran Processus.
        $reference = $this->documentsReferencePourVariantes($typeActe, $variantes);

        if ($reference === null) {
            return null;
        }

        if ($reference === []) {
            // Le type a une référence écrite, mais aucune variante reconnue n'a été décidée :
            // ne rien produire plutôt que tout produire. L'avancement en Édition est de toute
            // façon refusé par ReglesSocieteService tant que la variante n'est pas précisée —
            // ce cas ne devrait pas se présenter, mais s'il se présente, un dossier vide est
            // plus lisible qu'un dossier rempli d'actes hors sujet.
            return self::TYPES_DOCUMENTS_INCONDITIONNELS;
        }

        return [
            ...array_keys($reference),
            ...self::TYPES_DOCUMENTS_INCONDITIONNELS,
        ];
    }

    /**
     * Documents imposés par une référence écrite, pour des variantes déjà résolues en valeurs.
     *
     * Distingue trois retours, et la distinction porte tout le sens :
     *
     *   - `null` — aucune référence écrite pour ce type d'acte (il ne se décline pas, ou ses
     *     variantes n'en déclarent aucune). L'appelant retombe sur les gabarits rattachés.
     *   - `[]`   — une référence existe, mais aucune variante reconnue n'est décidée.
     *   - une liste — l'union des exigences des variantes décidées.
     *
     * Pendant de {@see VariantesTypeActe::documentsReferencePour()}, qui part d'un dossier ;
     * celle-ci part de valeurs techniques, forme dont dispose la génération d'actes.
     *
     * @param  array<int, string> $variantes
     * @return array<string, string>|null
     */
    private function documentsReferencePourVariantes(TypeActe $typeActe, array $variantes): ?array
    {
        if (! VariantesTypeActe::existePour($typeActe->code)) {
            return null;
        }

        $resolues = array_filter(array_map(
            fn (string $v) => VariantesTypeActe::resoudre($typeActe->code, $v),
            $variantes,
        ));

        // Aucune variante décidée : on ne peut pas conclure depuis les seules variantes, donc on
        // interroge le type d'acte — déclare-t-il une référence, quelle que soit la variante ?
        if ($resolues === []) {
            foreach (VariantesTypeActe::pour($typeActe->code) as $variante) {
                if ($variante->documentsReference() !== null) {
                    return [];
                }
            }

            return null;
        }

        $documents = null;

        foreach ($resolues as $variante) {
            $reference = $variante->documentsReference();

            if ($reference === null) {
                continue;
            }

            $documents = [...($documents ?? []), ...$reference];
        }

        // Une union non vide doit rester triée comme la règle écrite l'ordonne, pas comme le
        // clerc a coché les cases — même raison que `documentsRequisPour()`.
        if ($documents !== null && $resolues !== []) {
            $modifications = array_filter(
                $resolues,
                fn ($v) => $v instanceof TypeModificationStatutaire,
            );

            if (count($modifications) === count($resolues)) {
                $documents = TypeModificationStatutaire::documentsRequisPour(array_values($modifications));
            }
        }

        return $documents;
    }

    /**
     * Types de document produits quelle que soit la modification décidée : la page de garde
     * habille le dossier, elle ne dépend d'aucune résolution.
     */
    private const TYPES_DOCUMENTS_INCONDITIONNELS = ['page_garde'];

    /**
     * Mentions propres à une société dissoute : l'état accolé à la dénomination, et la durée
     * réduite de l'article 5 des statuts.
     *
     * **Pourquoi dériver plutôt que saisir.** Les deux actes de référence de l'étude (dossier
     * L'OR D'AFRIQUE, décembre 2023) divergent sur la mention — « (EN COURS DE LIQUIDATION) »
     * au procès-verbal, « (EN LIQUIDATION) » à l'insertion, pour la même société au même
     * moment. Et le calcul de durée du procès-verbal est faux : constitution le 24/08/2021,
     * durée « réduite à deux ans quatre (04) mois » et expirant « le 04 Décembre 2023 » — or
     * 24/08/2021 + 2 ans 4 mois donne le 24/12/2023, et l'écart réel jusqu'au 04/12/2023 est de
     * 2 ans 3 mois et 10 jours. Vingt jours d'écart, dans un acte authentique.
     *
     * Une valeur calculée depuis deux dates ne peut pas se tromper de vingt jours.
     *
     * @param array<string, mixed> $donnees
     */
    private function remplirMentionsDissolution(TemplateProcessor $tp, Dossier $dossier, array $donnees): void
    {
        // Mention d'état, depuis le **statut de la fiche** et non depuis le questionnaire : elle
        // change quand la société change d'état, pas quand un clerc la retape.
        if (!isset($donnees['soc.mention_liquidation'])) {
            $dossier->loadMissing('societe');
            $tp->setValue('soc.mention_liquidation', $dossier->societe?->statut->mentionActe() ?? '');
        }

        // Durée statutaire initiale en toutes lettres : l'acte écrit « quatre-vingt-dix-neuf
        // (99) années ». `_lettres` n'est dérivé d'office que pour les dates et les suffixes
        // `_chiffres` ; `soc.duree` n'est ni l'un ni l'autre.
        // ⚠️ En **minuscules**, contrairement aux autres `_lettres` du moteur, que
        // `NombreEnLettres` rend en capitales. Ce n'est pas une incohérence : les capitales sont
        // la convention des **montants** (« LA SOMME DE CINQ MILLIONS »), ces deux mentions-ci
        // sont de la prose courante — l'acte écrit « fixée à quatre-vingt-dix-neuf (99) années »
        // et « réduite à deux ans quatre mois ». Une balise en capitales au milieu d'une phrase
        // se verrait, et le rédacteur du modèle n'a aucun moyen de la rabaisser.
        $duree = $donnees['soc.duree'] ?? null;
        if (filled($duree) && !isset($donnees['soc.duree_lettres'])) {
            $tp->setValue('soc.duree_lettres', mb_strtolower(NombreEnLettres::convertir((int) $duree, ''), 'UTF-8'));
        }

        // Durée écoulée entre la constitution et la prise d'effet — la phrase de l'article 5.
        // La date d'effet peut être différée ; à défaut, c'est celle de l'assemblée.
        $constitution = $this->dateFrancaise($donnees['soc.date_constitution'] ?? null);
        $effet        = $this->dateFrancaise($donnees['dissolution.date_effet'] ?? null)
            ?? $this->dateFrancaise($donnees['dissolution.date_assemblee'] ?? null);

        if ($constitution && $effet && $effet > $constitution && !isset($donnees['dissolution.duree_reduite'])) {
            $tp->setValue('dissolution.duree_reduite', $this->dureeEnLettres($constitution->diff($effet)));
            $tp->setValue('dissolution.date_expiration', $effet->format('d/m/Y'));
        }
    }

    /**
     * Balises `${retour.*}` — ce que les organismes ont effectivement délivré.
     *
     * **Espace de noms distinct de `soc.*`**, et la distinction porte du sens : `${soc.rccm}`
     * est ce que le **questionnaire** dit de la société, `${retour.rccm_numero}` ce que le
     * greffe a **délivré sur ce dossier**. Un acte peut légitimement citer l'un ou l'autre. Et
     * ni l'un ni l'autre n'est `${pm.rccm}`, qui est le RCCM d'une **partie** personne morale.
     *
     * ⚠️ **Ces balises sont vides dans les actes déjà produits, et c'est structurel.** Les
     * actes sont générés à l'entrée en **Édition** ; la formalité revient à l'étape
     * **Formalités**, deux étapes plus tard. Une insertion au journal produite en Édition ne
     * peut donc pas porter un numéro RCCM qui n'existait pas encore. Elles servent à deux
     * choses : un acte **régénéré** après le retour, et les dossiers suivants de la même
     * société — qui, eux, lisent `${soc.*}` depuis la fiche désormais renseignée.
     *
     * `EnregistrementRetourFormalite` signale au retour les actes à régénérer ; il ne les
     * régénère pas — `regenererDocument()` écraserait une correction faite à la main.
     *
     * La précédence habituelle s'applique : une valeur déjà présente dans `donnees` l'emporte,
     * ce qui laisse la porte ouverte à une saisie manuelle exceptionnelle.
     *
     * @param array<string, mixed> $donnees
     */
    private function remplirDonneesAuRetour(TemplateProcessor $tp, Dossier $dossier, array $donnees): void
    {
        $dossier->loadMissing('formalites');

        // La valeur la plus récemment revenue l'emporte : deux formalités peuvent rapporter la
        // même donnée (une déclaration modificative après une immatriculation), et c'est la
        // dernière qui décrit l'état courant.
        $formalites = $dossier->formalites
            ->filter(fn ($f) => filled($f->donnees_recues))
            ->sortBy(fn ($f) => $f->retour_at?->timestamp ?? 0);

        $valeurs = [];

        foreach ($formalites as $formalite) {
            foreach ($formalite->donnees_recues as $cle => $valeur) {
                if (filled($valeur)) {
                    $valeurs[$cle] = $valeur;
                }
            }
        }

        foreach (DonneeAuRetour::depuis(array_keys($valeurs)) as $donnee) {
            $cle = $donnee->baliseCle();

            if (isset($donnees[$cle])) {
                continue;
            }

            $valeur = $valeurs[$donnee->value];

            // `donnees_recues` stocke les dates en **ISO** (c'est du stockage structuré) ; un
            // acte les veut en JJ/MM/AAAA. La conversion se fait ici, à l'unique endroit où la
            // valeur sort — c'est le contrat de `resources/js/lib/dates.js`.
            if ($donnee->type() === 'date') {
                $date = $this->dateISO($valeur);

                if (! $date) {
                    continue;
                }

                $tp->setValue($cle, $date->format('d/m/Y'));
                $tp->setValue($cle . '_jma', $date->format('d/m/Y'));
                $tp->setValue($cle . '_lettres', $this->dateJourMoisEnLettres($date) . ' ' . NombreEnLettres::millesime($date->year));

                continue;
            }

            // Un montant (droits d'enregistrement, 2026-11-23) s'écrit avec le point de milliers
            // des documents (R13), comme tout montant d'acte.
            if ($donnee->type() === 'montant') {
                $valeur = \App\Support\FormatNombre::milliers($valeur);
            }

            $tp->setValue($cle, htmlspecialchars((string) $valeur, ENT_XML1 | ENT_COMPAT, 'UTF-8'));
        }
    }

    /** Lit une date **ISO**, telle que `donnees_recues` la stocke. */
    private function dateISO(mixed $valeur): ?\Illuminate\Support\Carbon
    {
        if (blank($valeur) || !is_string($valeur)) {
            return null;
        }

        try {
            return \Illuminate\Support\Carbon::createFromFormat('Y-m-d', substr(trim($valeur), 0, 10))->startOfDay();
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Lit une date de `donnees`, qui les porte en **JJ/MM/AAAA** — et en ISO sur quelques dossiers.
     *
     * ⚠️ `createFromFormat('d/m/Y')` explicitement, jamais `Carbon::parse` : c'est lui qui a
     * inversé sept dates au jour et au mois (décision #40).
     */
    private function dateFrancaise(mixed $valeur): ?\Illuminate\Support\Carbon
    {
        if (blank($valeur) || !is_string($valeur)) {
            return null;
        }

        try {
            return \Illuminate\Support\Carbon::createFromFormat('d/m/Y', \App\Support\DatesDonnees::francaise(trim($valeur)))->startOfDay();
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * « deux ans, trois mois et dix jours » — les composantes nulles sont omises.
     *
     * Omettre les zéros n'est pas une coquetterie : « deux ans, zéro mois et zéro jour » dans un
     * acte authentique se remarque.
     */
    private function dureeEnLettres(\DateInterval $ecart): string
    {
        $morceaux = [];

        foreach ([['y', 'an', 'ans'], ['m', 'mois', 'mois'], ['d', 'jour', 'jours']] as [$cle, $singulier, $pluriel]) {
            $n = (int) $ecart->{$cle};

            if ($n === 0) {
                continue;
            }

            // Minuscules : voir la note de `remplirMentionsDissolution()` — cette durée s'insère
            // dans une phrase, pas dans une mention de montant.
            $morceaux[] = mb_strtolower(NombreEnLettres::convertir($n, ''), 'UTF-8') . ' ' . ($n > 1 ? $pluriel : $singulier);
        }

        if ($morceaux === []) {
            return 'zéro jour';
        }

        // « a, b et c » : la dernière composante se sépare par « et », pas par une virgule.
        $derniere = array_pop($morceaux);

        return $morceaux === [] ? $derniere : implode(', ', $morceaux) . ' et ' . $derniere;
    }

    /** @return ?string `null` si le modèle est absent ou illisible : aucun fichier n'est écrit. */
    public function genererDocument(Dossier $dossier, string $templatePath, string $outputName): ?string
    {
        return $this->genererDepuisGabarit($dossier, ['relatif' => $templatePath, 'herite' => false], $outputName);
    }

    /**
     * Produit un document depuis un gabarit, qu'il vienne de la bibliothèque de modèles
     * (`relatif`, disque `local`) ou d'un fichier déposé au registre (`absolu`).
     *
     * ⚠️ Sans modèle lisible, **rien n'est produit** (2026-12-30). Un document de remplacement sortait,
     * nommé comme l'acte ou la lettre, avec toutes les réponses du questionnaire en clair.
     *
     * @param array{absolu?: string, relatif?: string, herite: bool} $gabarit
     * @return ?string chemin sur le disque « public », `null` si le modèle est absent ou illisible
     */
    private function genererDepuisGabarit(Dossier $dossier, array $gabarit, string $outputName, ?string $referenceActe = null): ?string
    {
        $this->champsVides = [];
        $this->articlesAReprendre = null;

        // Convention unifiée avec les documents téléversés manuellement (voir DocumentFichier /
        // plan GED) — auparavant ce service écrivait dans 'dossiers/{id}/', un dossier distinct
        // jamais nettoyé et jamais relié aux enregistrements en base (fichiers orphelins).
        $outputAbsDir = storage_path('app' . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'documents' . DIRECTORY_SEPARATOR . $dossier->reference);
        if (!is_dir($outputAbsDir) && !mkdir($outputAbsDir, 0755, true) && !is_dir($outputAbsDir)) {
            throw new \RuntimeException("Impossible de créer le répertoire : {$outputAbsDir}");
        }

        $ts                 = time();
        $filename           = $outputName . '_' . $ts . '.docx';
        $outputPath         = 'documents/' . $dossier->reference . '/' . $filename;
        $outputAbsolutePath = $outputAbsDir . DIRECTORY_SEPARATOR . $filename;

        if (isset($gabarit['absolu'])) {
            $templateAbsPath = $gabarit['absolu'];
        } else {
            // Le disque 'local' (racine storage/app/private) est la source des modèles uploadés.
            $templateAbsPath = Storage::disk('local')->path(CheminModele::relatif($gabarit['relatif'] ?? ''));
        }

        if (!file_exists($templateAbsPath)) {
            // Journalisé plutôt que levé : l'entrée en Édition produit **tous** les actes du dossier, et
            // interrompre la série pour un modèle manquant priverait l'étude des autres.
            JournalActivite::enregistrer(
                $dossier,
                Str::limit("Document « {$outputName} » non produit, modèle à téléverser : introuvable sur le disque (" . basename($templateAbsPath) . ')', 240),
                'generation',
                ['gabarit_herite' => $gabarit['herite'], 'modele_attendu' => basename($templateAbsPath)],
            );

            return null;
        }

        try {
            $nbBalises = $this->genererDepuisModele($dossier, $templateAbsPath, $outputAbsolutePath, $outputName, $referenceActe);
        } catch (\Throwable $e) {
            if (! empty($gabarit['temporaire'])) {
                @unlink($templateAbsPath);
            }
            // Un gabarit hérité vient de l'extérieur : fichier corrompu, .docx protégé, structure
            // OOXML inattendue. Il ne doit jamais interrompre l'entrée en Édition, qui produit
            // aussi tous les autres actes du dossier.
            @unlink($outputAbsolutePath);
            JournalActivite::enregistrer(
                $dossier,
                Str::limit("Document « {$outputName} » non produit, modèle à téléverser : gabarit illisible ({$e->getMessage()})", 240),
                'generation',
                ['gabarit_herite' => $gabarit['herite']],
            );

            return null;
        }

        if (! empty($gabarit['temporaire'])) {
            @unlink($templateAbsPath);
        }

        if (! empty($gabarit['modifications'])) {
            $this->articlesAReprendre = \App\Support\StatutsMisAJour::aReprendre($gabarit['modifications'], $outputAbsolutePath) ?: null;
        }

        if ($gabarit['herite']) {
            $this->consignerGabaritHerite($dossier, $outputName, $nbBalises, $gabarit['origine'] ?? null);
        }

        return $outputPath;
    }

    /**
     * Trace qu'un acte a été produit depuis un document déposé au registre plutôt que depuis un
     * modèle de l'étude.
     *
     * Le cas sans aucune balise n'est **pas** une anomalie : les statuts d'un confrère ne portent
     * évidemment pas nos `${...}`, et le document produit est alors une copie fidèle des statuts
     * d'origine — bien supérieure à un gabarit Ayelema dont la numérotation d'articles ne
     * correspondrait à rien. Mais le rédacteur doit le savoir, sans quoi il croirait les
     * modifications déjà reportées.
     */
    private function consignerGabaritHerite(Dossier $dossier, string $outputName, int $nbBalises, ?string $origine = null): void
    {
        $source = $origine ?? 'les statuts en vigueur de la société';

        JournalActivite::enregistrer(
            $dossier,
            $nbBalises === 0
                ? "Document « {$outputName} » produit depuis {$source} — aucune balise détectée : les articles modifiés sont à reprendre à la main."
                : "Document « {$outputName} » produit depuis {$source}.",
            'generation',
            ['gabarit_herite' => true, 'balises_restantes' => $nbBalises, 'origine' => $source],
        );
    }

    // ── Génération réelle ────────────────────────────────────────────────────

    /** @return int Nombre de balises restées sans valeur — 0 pour un gabarit sans aucune balise. */
    /** Balises mises en gras dans un acte de constitution — retour R15, déclarées ici seulement. */
    private const BALISES_EN_GRAS_CONSTITUTION = [
        'soc.denomination', 'soc.sigle', 'soc.siege', 'soc.siege_quartier', 'soc.siege_commune', 'soc.siege_ville',
        // Succursale (2026-11-30) : sur le formulaire RCCM, la « personne morale » est la societe
        // mere, et c'est sa denomination qui occupe la case que l'etude met en gras.
        'mere.denomination',
    ];

    /** Un dossier de constitution de société — le type d'acte désigne une forme (SARLU, SAS…). */
    /**
     * Ce dossier ecrit-il l'identite de la societe **en capitales** dans ses actes ?
     *
     * Distinct de `estConstitution()`, et c'est le point : la regle R15 (« la denomination d'une
     * societe constituee s'ecrit en majuscules ») decrivait une forme typographique par la
     * qualite juridique du dossier. Les deux coincidaient tant que seules des constitutions
     * produisaient ces documents. Une succursale ne constitue rien, et pourtant elle remplit le
     * **meme formulaire RCCM**, dont l'etude ecrit les cases DENOMINATION et ADRESSE DU SIEGE en
     * capitales (releve du 2026-11-30 sur les deux dossiers de `docs/ACTES/`). Laisser la regle
     * sur `estConstitution()` aurait produit « Nongo, COMMUNE DE Ratoma » au milieu d'un imprime
     * que l'etude remplit « NONGO CONTEYAH, COMMUNE DE LAMBANYI ».
     *
     * Confirme le 2026-12-24 par le RCCM de succursale de l'etude (`docs/ACTES/SUCCURSALE/`).
     */
    private function ecritIdentiteEnCapitales(Dossier $dossier): bool
    {
        $dossier->loadMissing('typeActe');

        return $this->estConstitution($dossier) || $dossier->typeActe?->code === 'SOC-SUC';
    }

    private function estConstitution(Dossier $dossier): bool
    {
        $dossier->loadMissing('typeActe');

        return \App\Enums\FormeSociete::depuisCodeTypeActe($dossier->typeActe?->code) !== null;
    }

    private function genererDepuisModele(Dossier $dossier, string $templateAbsPath, string $outputAbsPath, string $outputName, ?string $referenceActe = null): int
    {
        $this->introuvables = [];
        $tp = $this->remplirGabarit($dossier, $templateAbsPath, $referenceActe);
        $nbBalises = $this->consignerChampsManquants($tp, $dossier, $outputName);
        $residuelles = [...$tp->getVariables(), ...$tp->balisesPointillees()];
        $blanches = $tp->balisesBlanches();
        $this->effacerMacrosResiduelles($tp, $dossier);

        // Le modèle a été réécrit par l'étude : ce qu'on devait en ôter y est peut-être encore.
        if ($this->introuvables !== []) {
            JournalActivite::enregistrer(
                $dossier,
                "Document « {$outputName} » : relisez-le, " . implode(' et ', $this->introuvables) . " n'a pas été trouvée dans le modèle pour en être retirée",
                'generation',
                ['document' => $outputName],
            );
        }

        $tp->saveAs($outputAbsPath);
        $this->avecNombreDePages($dossier, $templateAbsPath, $referenceActe, $outputAbsPath);
        $this->champsVides = $this->retenirChampsVides($dossier, $residuelles, $blanches);

        return $nbBalises;
    }

    /**
     * @param  array<int, string>  $residuelles
     * @param  array<int, string>  $blanches
     * @return array<int, string>
     */
    private function retenirChampsVides(Dossier $dossier, array $residuelles, array $blanches): array
    {
        $vente = DocumentsVente::concerne($dossier->typeActe?->code);

        // Une vente retire ses cases vides avant de remplir : un blanc y est voulu.
        return \App\Support\ChampsVides::retenir($residuelles, $vente ? [] : $blanches, $dossier->questionnaire?->donnees ?? [], $vente);
    }

    /**
     * Ce que chaque acte à produire laisserait en pointillés, **avant** de le produire. Les modèles
     * sont remplis en mémoire comme pour la génération, sans écrire ni journaliser : une seconde
     * liste de champs obligatoires finirait par ne plus dire la même chose que les actes.
     *
     * @return array<int, array{nom: string, champs: array<int, string>}>
     */
    public function champsManquants(Dossier $dossier): array
    {
        $dossier->loadMissing('documents', 'questionnaire', 'typeActe');
        $presents = $dossier->documents->pluck('nom')->all();
        $manquants = [];

        foreach ($this->actesAProduire($dossier) as $acte) {
            if (in_array($acte['nom'], $presents, true) || ! isset($acte['gabarit']['relatif'])) {
                continue;
            }
            $relatif = $acte['gabarit']['relatif'];
            $chemin = Storage::disk('local')->path(str_starts_with($relatif, 'modeles/') ? $relatif : 'modeles/' . $relatif);
            if (! file_exists($chemin)) {
                continue;
            }
            [$this->typeEnCours, $this->nomEnCours, $this->versementEnCours] = [$acte['type_document'], $acte['nom'], null];
            try {
                $tp = $this->remplirGabarit($dossier, $chemin, null);
            } catch (\Throwable $e) {
                // Modèle illisible : la génération l'annoncera. La liste des autres reste utile.
                report($e);
                continue;
            }
            $manquants[] = [
                'nom'    => $acte['nom'],
                'champs' => $this->retenirChampsVides($dossier, [...$tp->getVariables(), ...$tp->balisesPointillees()], $tp->balisesBlanches()),
            ];
        }

        return $manquants;
    }

    /**
     * « DONT ACTE EN MINUTE SUR TRENTE-DEUX (32) PAGES » : le nombre de pages de l'acte, écrit dans
     * l'acte (retour de l'étude du 2026-12-21, décision #190).
     *
     * Il ne se connaît qu'une fois l'acte produit : on le compte sur ce premier jet — qui porte des
     * pointillés à sa place — puis on remplit le gabarit une seconde fois, à l'identique, avec le
     * nombre. Le nombre en lettres remplace des pointillés de longueur voisine, sur une ligne courte :
     * il ne change pas la pagination, et il n'est pas recompté. Le compte est retenu
     * (`CompteurPagesActes::memoriser()`) : la note de frais, qui compte les mêmes actes à l'entrée
     * en Édition, ne refait pas la conversion.
     *
     * Seuls les gabarits qui portent `${acte.nb_pages}` sont concernés (statuts et DNSV des cinq
     * formes). Sans convertisseur, ou s'il échoue, les pointillés restent : l'étude écrit le nombre
     * à la main, comme avant.
     */
    private function avecNombreDePages(Dossier $dossier, string $templateAbsPath, ?string $referenceActe, string $outputAbsPath): void
    {
        if (! config('actes.conversion_pdf.pages_a_la_generation')
            || ! in_array('acte.nb_pages', (new \App\Support\GabaritWord($templateAbsPath))->getVariables(), true)) {
            return;
        }

        $compteur = app(CompteurPagesActes::class);
        $pages = $compteur->pagesDuFichier($outputAbsPath);
        if ($pages === null) {
            return;
        }

        $tp = $this->remplirGabarit($dossier, $templateAbsPath, $referenceActe, null, $pages);
        $this->effacerMacrosResiduelles($tp, $dossier);
        $tp->saveAs($outputAbsPath);
        $compteur->memoriser($outputAbsPath, $pages);
    }

    /**
     * Le remplissage d'un modèle, sans écriture ni journal — partagé par la génération et par
     * `reproduireActe()`, pour qu'un acte reproduit le soit exactement comme un acte produit.
     */
    private function remplirGabarit(Dossier $dossier, string $templateAbsPath, ?string $referenceActe, ?\Illuminate\Support\Carbon $dateActe = null, ?int $pages = null): \App\Support\GabaritWord
    {
        $tp = new \App\Support\GabaritWord($templateAbsPath);

        // Retour R15 (2026-11-16) : dans un acte de **constitution**, la dénomination, le sigle et
        // le siège sont en gras — appliqué ici plutôt que fichier par fichier, les onze gabarits
        // actifs étant incohérents (voir GabaritWord). Avant le remplissage : on repère les balises.
        if ($this->ecritIdentiteEnCapitales($dossier)) {
            $tp->mettreEnGras(self::BALISES_EN_GRAS_CONSTITUTION);
        }

        $this->remplirConstantesOffice($tp);
        $this->remplirInfosDossier($tp, $dossier, $referenceActe, $dateActe, $pages);
        $this->remplirQuestionnaire($tp, $dossier);
        $tp->oterSautDePageInitial();

        return $tp;
    }

    /**
     * Reproduit un acte **généré et jamais retouché** avec le générateur d'aujourd'hui, dans un
     * fichier temporaire — `null` si son modèle a disparu ou ne s'ouvre plus, l'appelant
     * retombant alors sur la copie du fichier.
     *
     * Même modèle que l'original (correspondance par `nom`, convention de `regenererDocument()`),
     * même questionnaire, même référence d'acte, et **même date d'acte** : celle de la version
     * reproduite, non celle du jour — des statuts datés du jour de la modification seraient faux.
     * Aucune trace n'est écrite dans le journal du dossier d'origine : il n'est pas modifié.
     *
     * `$modifications` : les dossiers dont les nouvelles valeurs remplacent celles de l'origine — dans
     * une **copie en mémoire** du questionnaire, qui reste l'instantané de la constitution.
     *
     * @param array<int, Dossier> $modifications
     */
    private function reproduireActe(DocumentFichier $acte, array $modifications = []): ?string
    {
        $dossier = $acte->documentable;

        if (! $dossier instanceof Dossier) {
            return null;
        }

        $nouvelles = [];
        foreach ($modifications as $modification) {
            $nouvelles = [...$nouvelles, ...\App\Support\StatutsMisAJour::valeurs(
                \App\Support\StatutsMisAJour::types($modification),
                $modification->questionnaire?->donnees ?? [],
            )];
        }
        if ($nouvelles !== [] && $dossier->questionnaire) {
            $questionnaire = $dossier->questionnaire->replicate();
            $questionnaire->donnees = [...$dossier->questionnaire->donnees, ...$nouvelles];
            $dossier = (clone $dossier)->setRelation('questionnaire', $questionnaire);
        }

        $modele = ModeleActe::pourTypeActe($dossier->type_acte_id)
            ->where('nom', $acte->nom)
            ->where('est_actif', true)
            ->first();

        if (! $modele) {
            return null;
        }

        $relatif = str_starts_with($modele->chemin_fichier, 'modeles/') ? $modele->chemin_fichier : 'modeles/' . $modele->chemin_fichier;
        $source  = Storage::disk('local')->path($relatif);

        if (! file_exists($source)) {
            return null;
        }

        // `tempnam()` crée le fichier sans extension ; PhpWord écrit à côté, avec la sienne.
        $base   = tempnam(sys_get_temp_dir(), 'acte');
        $sortie = $base . '.docx';
        @unlink($base);

        // Des statuts de constitution, même repris pour une modification : sans leur type d'origine, les
        // accords propres aux statuts se perdaient (« LAQUELLE » redevenait « LEQUEL », 2026-12-30).
        $typeEnCours = $this->typeEnCours;
        $this->typeEnCours = $acte->categorie;

        try {
            $tp = $this->remplirGabarit($dossier, $source, $acte->reference_acte, $acte->versionActuelle?->created_at);
            $this->effacerMacrosResiduelles($tp, $dossier);
            $tp->saveAs($sortie);
        } catch (\Throwable) {
            @unlink($sortie);

            return null;
        } finally {
            $this->typeEnCours = $typeEnCours;
        }

        return $sortie;
    }

    /**
     * Un champ du modèle sans valeur correspondante n'est PAS bloquant (le document est
     * quand même généré, avec ce passage laissé vide par `effacerMacrosResiduelles`) — mais
     * ça ne doit plus rester silencieux : on le consigne dans l'historique du dossier pour
     * que le rédacteur/notaire s'en aperçoive avant signature plutôt qu'à la relecture papier.
     */
    private function consignerChampsManquants(TemplateProcessor $tp, Dossier $dossier, string $outputName): int
    {
        $manquants = array_values(array_unique($tp->getVariables()));
        if (empty($manquants)) {
            return 0;
        }

        // La liste complète part dans `meta` ; le résumé, lui, reste lisible. La limite de la colonne
        // `action` est tenue par `JournalActivite` : 150 caractères ici n'y suffisaient pas quand le
        // nom de l'acte est long (« dnsv-sau-avec-administrateur-general », 2026-12-24).
        $resume = implode(', ', $manquants);
        if (mb_strlen($resume) > 150) {
            $resume = mb_substr($resume, 0, 150) . '…';
        }

        JournalActivite::enregistrer(
            $dossier,
            "Document « {$outputName} » généré avec " . count($manquants) . " champ(s) resté(s) vide(s) faute de donnée : {$resume}",
            'creation',
            ['document' => $outputName, 'champs_manquants' => $manquants]
        );

        return count($manquants);
    }

    private function remplirConstantesOffice(TemplateProcessor $tp): void
    {
        $tp->setValue('office.notaire',    'Maître Ayelama BAH');
        $tp->setValue('office.titre',      'Notaire');
        $tp->setValue('office.charge',     'n°21');
        $tp->setValue('office.residence',  'Ratoma');
        // « 3ème Etage », et non « 3ᵉ étage » (caractère ᵉ) : c'est le texte de l'étude. Mais
        // « ème » y est **en exposant** — douze occurrences sur douze dans les actes finaux de
        // `docs/ACTES/` (SARLU, SARL, SAS, SASU), mesuré par `tools/fidelite/` le 2026-12-10. Le
        // relevé du 2026-11-30 disait « aucune en exposant » : il lisait le texte, pas la forme, et
        // `setValue()` rendait « 3ème » à plat dans onze gabarits de constitution.
        $adresse = [['Nongo, 3', false], ['ème', true], [' Etage, Immeuble VISTA BANK', false]];
        if ($tp instanceof \App\Support\GabaritWord) {
            $tp->remplacerAvecExposants('office.adresse', $adresse);
        } else {
            $tp->setValue('office.adresse', implode('', array_column($adresse, 0)));
        }
        $tp->setValue('office.bp',         'BP 2668/2868');
        $tp->setValue('office.commune',    'Commune de Ratoma/Lambanyi');
        $tp->setValue('office.ville',      'Conakry');
        $tp->setValue('office.telephones', '622 49 69 44 / 664 20 96 07 / 655 61 38 38');
        $tp->setValue('office.email',      'ayelama.bah@notaire-guinee.com');
    }

    private function remplirInfosDossier(TemplateProcessor $tp, Dossier $dossier, ?string $referenceActe = null, ?\Illuminate\Support\Carbon $dateActe = null, ?int $pages = null): void
    {
        $now = $dateActe ?? now();

        $tp->setValue('dossier.reference',     $dossier->reference);
        $tp->setValue('acte.numero',           $referenceActe ?? '');
        $tp->setValue('acte.reference',        $referenceActe ?? '');
        $tp->setValue('dossier.objet',         $dossier->objet ?? '');
        // Une vente porte la date de l'acte, jamais celle de la génération (lot 4). Posée d'abord : une
        // balise déjà remplie ne l'est plus par les lignes qui suivent.
        if (DocumentsVente::concerne($dossier->typeActe?->code)) {
            $dateVente = $dateActe ?? \App\Support\RedactionVente::dateActe($dossier, $this->typeEnCours, $this->versementEnCours);
            foreach (\App\Support\RedactionVente::balisesDate($dateVente) as $balise => $valeur) {
                $tp->setValue($balise, $valeur);
            }
        }
        $tp->setValue('date_acte_jma',              $now->format('d/m/Y'));
        $tp->setValue('annee_lettres',               NombreEnLettres::millesime($now->year));
        $tp->setValue('date_acte_lettres',           $this->dateJourMoisEnLettres($now));
        $tp->setValue('date_acte_lettres_complete',  $this->dateJourMoisEnLettres($now) . ' ' . NombreEnLettres::millesime($now->year));
        // « Conakry, le 19 Novembre 2026 » — attestation de dépôt, déclaration sur l'honneur.
        $tp->setValue('date_acte_court',             \App\Support\VariantesRedaction::dateCourte($now));
        // « SUR TRENTE-DEUX (32) PAGES » : connu seulement après un premier jet (`avecNombreDePages()`).
        // Inconnu, des pointillés à remplir à la main — les dix gabarits de statuts et de DNSV les
        // portaient en dur jusqu'au 2026-12-21 (décision #190), et un blanc se voyait mal.
        // « Le ……………… 2026 » (RCCM, Mo Bis) : l'année du jour, et non celle des actes de l'étude.
        $tp->setValue('acte.annee',            (string) $now->year);
        $tp->setValue('acte.nb_pages',         $pages !== null ? sprintf('%02d', $pages) : '……');
        $tp->setValue('acte.nb_pages_lettres', $pages !== null ? mb_strtoupper(NombreEnLettres::convertir((float) $pages, ''), 'UTF-8') : '…………');
    }

    // Jour + mois en lettres, sans l'année — utilisé dans les templates qui affichent
    // déjà l'année séparément via ${annee_lettres} (ex. « L'AN ... ; LE ... ; ») pour
    // éviter de la répéter deux fois dans le même acte.
    //
    // Le corps a été remonté dans NombreEnLettres le 2026-09-24 : MentionComparutionService
    // vise lui aussi des dates en lettres (« une procuration en date du … »), et deux
    // implémentations auraient fini par diverger sur le premier du mois.
    private function dateJourMoisEnLettres(\Illuminate\Support\Carbon $date): string
    {
        return NombreEnLettres::dateJourMois($date);
    }

    private function remplirQuestionnaire(TemplateProcessor $tp, Dossier $dossier): void
    {
        // Dates ramenées à JJ/MM/AAAA avant toute lecture : une date ISO ne produisait ni `_lettres` ni
        // `_texte`, sans avertissement. En mémoire seulement — le questionnaire est un instantané.
        $donnees = \App\Support\DatesDonnees::normaliser($dossier->questionnaire?->donnees ?? []);

        $this->deriverPersonnesParDefaut($donnees, $dossier->typeActe?->code);

        // Ce que l'acte écrit sans que personne le saisisse — civilité longue, accords, objet
        // social en liste, numérotation des parts (modèles finaux du 2026-11-20). **Après** la
        // dérivation des personnes : le gérant d'une SARLU hérite ainsi aussi de ses accords.
        $donnees = array_merge($donnees, \App\Support\VariantesRedaction::racine($donnees));

        // Ce qui vient du dossier et non des réponses, que `deriverPersonnesParDefaut()` ne voit pas.
        if (DocumentsVente::concerne($dossier->typeActe?->code)) {
            $donnees = array_merge($donnees, \App\Support\RedactionVente::suivi($dossier, $this->versementEnCours));
        }

        if ($tp instanceof \App\Support\GabaritWord && DocumentsVente::concerne($dossier->typeActe?->code)) {
            $introuvables = \App\Support\RedactionVente::preparer($tp, $donnees, $dossier->typeActe->code, $this->typeEnCours);
            if ($introuvables !== []) {
                $this->introuvables = $introuvables;
            }
            foreach (\App\Support\RedactionVente::exposants($donnees) as $cle => $morceaux) {
                $tp->remplacerAvecExposants($cle, $morceaux);
            }
        }

        if ($tp instanceof \App\Support\GabaritWord && $dossier->typeActe?->categorie === \App\Enums\CategorieActe::Societe) {
            \App\Support\RetouchesSociete::preparer($tp, $donnees, $dossier->typeActe->code, $this->typeEnCours);
        }

        // Le siège chez l'office porte le « 3ème » de l'étude, « ème » en exposant (comme
        // `office.adresse`) : posé avant le parcours, qui n'écrirait que le texte à plat.
        if ($tp instanceof \App\Support\GabaritWord) {
            $sieges = \App\Support\VariantesRedaction::siegeVariantes($donnees);
            if ($dossier->typeActe?->code === \App\Support\RedactionSuccursale::TYPE_ACTE) {
                $sieges += \App\Support\RedactionSuccursale::siege($donnees);
            }
            foreach ($sieges as $cle => $morceaux) {
                if (count($morceaux) > 1) {
                    $tp->remplacerAvecExposants($cle, $morceaux);
                }
            }
        }
        foreach ($donnees as $cle => $valeur) {
            if (is_array($valeur) && array_is_list($valeur) && $valeur !== [] && is_array($valeur[0])) {
                $donnees[$cle] = \App\Support\VariantesRedaction::bloc($valeur, $donnees);
            }
        }

        $blocs = [];
        foreach ($donnees as $cle => $valeur) {
            if (is_array($valeur) && array_is_list($valeur)) {
                // Liste de valeurs scalaires (choix multiple, ex. `modif.types`) : ce n'est pas
                // un bloc répétable — il n'y a pas de sous-champs à cloner, seulement une
                // énumération à écrire. Sans ce cas, la balise restait littérale dans l'acte,
                // `remplirBlocRepetable()` ignorant les items non-tableaux.
                if ($valeur !== [] && !is_array($valeur[0])) {
                    $tp->setValue($cle, htmlspecialchars(
                        implode(' · ', array_filter($valeur, 'is_scalar')),
                        ENT_XML1 | ENT_COMPAT,
                        'UTF-8',
                    ));
                    continue;
                }

                // Bloc répétable (associés, gérants, administrateurs…) — rempli à la fin, après
                // toutes les balises racine : voir `remplirBlocs()`.
                $blocs[$cle] = $valeur;
                continue;
            }

            if (is_array($valeur)) {
                continue;
            }

            // Les dates du questionnaire sont stockées en JJ/MM/AAAA. Le dictionnaire de
            // balises annonce depuis l'origine que « toute date a la variante `_jma` », sans
            // qu'aucun code ne la produise : un modèle normalisé selon la documentation
            // laissait donc `${ag.date_jma}` littéral dans l'acte. Dérivée ici pour tous les
            // champs de date, avec la variante en toutes lettres que les actes emploient
            // (« LE VINGT-CINQ JUILLET »).
            if (is_string($valeur) && preg_match('#^\d{2}/\d{2}/\d{4}$#', $valeur)) {
                foreach (["{$cle}_jma" => $valeur] as $alias => $v) {
                    if (!isset($donnees[$alias])) {
                        $tp->setValue($alias, $v);
                    }
                }

                $cleLettres = "{$cle}_lettres";
                if (!isset($donnees[$cleLettres])) {
                    try {
                        $date = \Illuminate\Support\Carbon::createFromFormat('d/m/Y', $valeur);
                        $tp->setValue($cleLettres, $this->dateJourMoisEnLettres($date)
                            . ' ' . NombreEnLettres::millesime($date->year));
                    } catch (\Exception) {
                        // Date non interprétable : la balise `_lettres` reste vide plutôt que
                        // de faire échouer la génération de tout l'acte pour une saisie douteuse.
                    }
                }

                // « le quinze Février mille neuf cent quatre-vingt » : la forme des comparutions
                // dans les actes finaux de l'étude, là où `_lettres` écrit en capitales.
                if (!isset($donnees["{$cle}_texte"]) && ($texte = \App\Support\VariantesRedaction::dateRedigee($valeur)) !== null) {
                    $tp->setValue("{$cle}_texte", $texte);
                }
                // « 06 Mars 1993 » : formulaire RCCM, en-têtes de lettre.
                if (!isset($donnees["{$cle}_court"]) && ($court = \App\Support\VariantesRedaction::dateCourte($valeur)) !== null) {
                    $tp->setValue("{$cle}_court", $court);
                }
            }

            // Une heure (`ag.heure`, champ `time` depuis le 2026-11-16 — retour R02) : « A DIX
            // HEURES TRENTE » dans un PV, que le dictionnaire de balises annonce (« A …… HEURES »).
            // Lue par `Heure`, qui accepte aussi les graphies libres d'avant (« 10H », « 10h30 ») :
            // le questionnaire est un instantané, on ne le réécrit pas.
            if (str_ends_with($cle, 'heure') && ($heure = \App\Support\Heure::normaliser($valeur)) !== null) {
                if (!isset($donnees["{$cle}_lettres"])) {
                    $tp->setValue("{$cle}_lettres", \App\Support\Heure::enLettres($heure));
                }
                if (!isset($donnees["{$cle}_formate"])) {
                    $tp->setValue("{$cle}_formate", \App\Support\Heure::formatee($heure));
                }
            }

            if (str_ends_with($cle, '_chiffres') && is_numeric($valeur)) {
                // _lettres : sans devise (le template apporte lui-même "FRANCS GUINÉENS")
                $cleLettre = str_replace('_chiffres', '_lettres', $cle);
                if (!isset($donnees[$cleLettre])) {
                    $tp->setValue($cleLettre, NombreEnLettres::convertir((float) $valeur, ''));
                }
                // _formate : 30000000 → « 30.000.000 ». Espace fine insécable jusqu'au 2026-11-16 ;
                // désormais le point, comme partout dans les documents (FormatNombre).
                $cleFormate = str_replace('_chiffres', '_formate', $cle);
                if (!isset($donnees[$cleFormate])) {
                    $tp->setValue($cleFormate, \App\Support\FormatNombre::milliers($valeur));
                }
            }

            // La balise **brute** d'un montant ou d'un compte porte elle aussi le séparateur
            // (retour R13, 2026-11-16) : `${soc.capital_chiffres}` et `${soc.nombre_parts}`, les plus
            // employées des modèles actifs, sortaient « 50000000 ». Un nombre de moins de mille
            // ne change pas — une durée de 99 ans reste « 99 ».
            if (\App\Support\FormatNombre::doitFormater($cle) && is_scalar($valeur)) {
                $valeur = \App\Support\FormatNombre::milliers($valeur);
            }

            // Retour R15 : la dénomination d'une société **constituée** s'écrit en majuscules dans
            // ses actes, quelle que soit la casse saisie. La fiche et le questionnaire gardent la
            // saisie (un instantané ne se réécrit pas) ; seul l'acte la met en capitales.
            // Même règle pour le **siège** depuis les modèles finaux du 2026-11-20 : les deux dossiers
            // de l'étude l'écrivent en capitales partout — en-tête, article 4, DNSV, insertion,
            // RCCM (« NONGO CONTEYAH, COMMUNE DE LAMBANYI »). Saisi « Dixinn », il sortait
            // « SIÈGE SOCIAL : Dixinn, COMMUNE DE Dixinn » au milieu d'une ligne en capitales.
            // `mere.*` : la succursale ecrit la societe mere dans les cases que le formulaire
            // RCCM reserve a la personne morale -- memes cases, meme casse.
            if (in_array($cle, ['soc.denomination', 'soc.siege_quartier', 'soc.siege_commune', 'soc.siege_ville',
                                'mere.denomination', 'mere.siege', 'mere.pays'], true)
                && is_string($valeur) && $this->ecritIdentiteEnCapitales($dossier)) {
                $valeur = mb_strtoupper($valeur, 'UTF-8');
            }

            // Même règle, pour le **nom d'une personne physique** : l'étude écrit « Monsieur
            // Michel OLIANO », nom de famille en capitales (relevé du 2026-11-30, dix
            // occurrences sur les deux dossiers finaux). Comme ci-dessus, seul l'acte est
            // transformé — la fiche et le questionnaire gardent la saisie. Rien n'est deviné :
            // `nomNotarial()` ne compose que si `prenoms` et `nom_famille` sont tous deux là.
            // Le **nom de famille seul** suit la meme regle que dans `prenom_nom` : l'etude
            // l'ecrit en capitales partout, y compris dans la case NOM du formulaire RCCM, que
            // `${ger.nom_famille}` remplit (releve du 2026-11-30). La fiche client expose deja
            // `nom_famille_majuscule` pour cet usage, signe que la balise brute ne l'etait pas :
            // les gabarits employaient l'une ou l'autre au hasard de leur balisage.
            if (preg_match('/(?:^|\.)nom_famille$/', $cle) && is_string($valeur)) {
                $valeur = mb_strtoupper($valeur, 'UTF-8');
            }

            if (preg_match('/(?:^|\.)prenom_nom$/', $cle) && is_string($valeur)) {
                $prefixe  = str_contains($cle, '.') ? substr($cle, 0, strrpos($cle, '.') + 1) : '';
                $notarial = \App\Support\VariantesRedaction::nomNotarial(
                    $donnees["{$prefixe}prenoms"] ?? null,
                    $donnees["{$prefixe}nom_famille"] ?? null,
                );
                if ($notarial !== null) {
                    $valeur = $notarial;
                }
            }

            $tp->setValue($cle, htmlspecialchars((string) $valeur, ENT_XML1 | ENT_COMPAT, 'UTF-8'));
        }

        // Dériver pp.adresse / ger.adresse / … à partir des champs séparés si le questionnaire
        // utilise la forme décomposée (quartier + commune + demeurant_ville + pays).
        foreach (['pp', 'ger', 'acq', 'loc', 'liquidateur', 'adm'] as $pfx) {
            $q = $donnees["{$pfx}.quartier"]        ?? null;
            $c = $donnees["{$pfx}.commune"]         ?? null;
            $v = $donnees["{$pfx}.demeurant_ville"] ?? null;

            if (($q !== null || $c !== null || $v !== null) && !isset($donnees["{$pfx}.adresse"])) {
                $adresse = implode(', ', array_filter([$q, $c, $v]));
                $tp->setValue("{$pfx}.adresse", htmlspecialchars($adresse, ENT_XML1 | ENT_COMPAT, 'UTF-8'));
            }
        }

        // ── Dissolution : mentions et durées que l'acte écrit mais que nul ne saisit ──
        //
        // Ajouté le 2026-09-28 après lecture de deux actes réels de l'étude. Ces trois valeurs
        // sont **dérivées** et non demandées : elles se déduisent de la fiche société et de la
        // date d'effet, et les faire saisir revenait à demander un calcul — que l'acte étudié
        // a d'ailleurs raté.
        $this->remplirMentionsDissolution($tp, $dossier, $donnees);

        // Ce que les organismes ont délivré — numéro RCCM, NIF, quittance… Voir
        // `remplirDonneesAuRetour()` pour la raison d'un espace de noms distinct.
        $this->remplirDonneesAuRetour($tp, $dossier, $donnees);

        // Terme du bail (baux habitation/commercial/construction) : les modèles écrivent
        // « … commence à courir le [date_prise_effet] pour se terminer le [date_fin] », mais
        // le questionnaire ne demande que la durée en années — la date de fin ne serait donc
        // jamais fournie. On la déduit ici plutôt que de l'ajouter comme un champ de plus à saisir.
        $dateEffet = $donnees['bail.date_prise_effet'] ?? null;
        $duree     = $donnees['bail.duree_chiffres'] ?? null;
        if ($dateEffet && $duree && !isset($donnees['bail.date_fin'])) {
            try {
                $dateFin = \Illuminate\Support\Carbon::createFromFormat('d/m/Y', $dateEffet)
                    ->addYears((int) $duree)
                    ->format('d/m/Y');
                $tp->setValue('bail.date_fin', $dateFin);
            } catch (\Exception) {
                // Date saisie dans un format inattendu — laisser le placeholder vide plutôt que planter.
            }
        }

        $this->remplirBlocs($tp, $blocs, $donnees);
    }

    /**
     * Les blocs répétables, **après** toutes les balises racine, et **du plus étroit au plus large**.
     *
     * Pourquoi (2026-12-18, bulletin de souscription SA) : un bloc cloné voit **toutes** ses balises
     * renommées `#n` par PhpWord (`indexClonedVariables`), marqueurs de blocs internes compris. Le
     * bulletin met le document entier dans `${actionnaires_morales}`, un bulletin par société : les
     * balises racine remplies après lui dans l'ordre de `$donnees` — `soc.nombre_actions_lettres`,
     * `soc.de_valeur_nominale_lettres`, dérivées par `VariantesRedaction::racine()` et fusionnées
     * **après** les sous-blocs d'`organesSa()` — devenaient `#1`, `#2` et sortaient vides ; le bloc
     * `${soc.activites}` qu'il contient, renommé, n'était plus jamais cloné (« - ; »). Rien ne le
     * signalait. La déclaration SAS (document entier dans `${dirigeants}`) n'y échappait que parce
     * qu'elle ne porte que `office.*` et `date_acte_*`, remplies avant le questionnaire.
     *
     * Une ligne de tableau (sans marqueurs, étendue nulle) passe la première : elle peut tenir dans
     * un bloc, jamais l'inverse. À étendue égale, l'ordre de `$donnees` est gardé (tri stable).
     *
     * @param  array<string, array<int, mixed>>  $blocs
     * @param  array<string, mixed>  $donnees
     */
    private function remplirBlocs(TemplateProcessor $tp, array $blocs, array $donnees): void
    {
        if ($tp instanceof \App\Support\GabaritWord) {
            $etendues = [];
            foreach (array_keys($blocs) as $bloc) {
                $etendues[$bloc] = $tp->etendueDuBloc($bloc) ?? 0;
            }
            $cles = array_keys($blocs);
            usort($cles, fn (string $a, string $b) => $etendues[$a] <=> $etendues[$b]
                ?: array_search($a, array_keys($blocs), true) <=> array_search($b, array_keys($blocs), true));
            $blocs = array_replace(array_flip($cles), $blocs);
        }

        foreach ($blocs as $bloc => $items) {
            $this->remplirBlocRepetable($tp, $bloc, $items, $donnees);
        }
    }

    /**
     * SARLU (`creation_sarlu`) propose une case à cocher « le gérant est une personne
     * différente de l'associé unique » (la SASU l'avait aussi pour son président jusqu'au
     * 2026-12-10 — voir {@see dirigeantsDerives()}), décochée
     * par défaut car c'est le cas le plus fréquent — l'associé unique se nomme lui-même
     * gérant/président. Une case à cocher jamais touchée par l'utilisateur n'existe même
     * pas dans `donnees` (React ne l'ajoute qu'au premier clic) : on ne peut donc PAS se
     * fier à sa présence pour savoir si la dérivation s'applique, seulement au code du
     * type d'acte. Tant qu'elle reste décochée (ou absente), les champs ger.xxx ne sont
     * jamais collectés : sans cette dérivation, les paragraphes
     * du modèle qui les utilisent (ex. statuts-sarlu.docx : "Dès à présent,
     * ${ger.civilite} ${ger.prenom_nom}…") seraient générés vides.
     */
    private function deriverPersonnesParDefaut(array &$donnees, ?string $typeActeCode): void
    {
        if ($typeActeCode === 'SOC-SARLU' && empty($donnees['ger.est_different'])) {
            foreach ($donnees as $cle => $valeur) {
                if (!str_starts_with($cle, 'pp.')) {
                    continue;
                }
                $cleGer = 'ger.' . substr($cle, 3);
                if (empty($donnees[$cleGer])) {
                    $donnees[$cleGer] = $valeur;
                }
            }
        }

        if ($typeActeCode === 'SOC-SAS' || $typeActeCode === 'SOC-SASU') {
            $donnees['dirigeants'] = $this->dirigeantsDerives($donnees, $typeActeCode);
            $donnees += \App\Support\VariantesRedaction::dirigeantsParFonction($donnees['dirigeants']);
        }

        // SA (2026-12-11, plan `docs/kit-modeles/10`) : les actionnaires par nature, le PCA, et les
        // organes de direction que le RCCM Mo tabule. La direction générale se range comme celle
        // d'une SAS — même bloc `dirigeants`, mêmes sous-blocs. Aucun repli de lecture : 0 dossier
        // SOC-SA en base au moment de la refonte du questionnaire.
        //
        // La SAU (2026-12-22, décision #195) a les mêmes blocs : la règle porte sur la **société
        // anonyme**, pas sur un code. Elle ajoute les siens par-dessus (`RedactionSau`).
        $formeConstituee = \App\Enums\FormeSociete::depuisCodeTypeActe($typeActeCode);
        if ($formeConstituee === \App\Enums\FormeSociete::SAU) {
            $donnees = \App\Support\RedactionSau::sansVides($donnees);
            $donnees = array_merge($donnees, \App\Support\RedactionSau::ajouts($donnees));
        }

        // Succursale (2026-12-24, décision #202) : la société mère décide, ses actes s'accordent à sa forme.
        if ($typeActeCode === \App\Support\RedactionSuccursale::TYPE_ACTE) {
            $donnees = \App\Support\RedactionSau::sansVides($donnees);
            $donnees = array_merge($donnees, \App\Support\RedactionSuccursale::ajouts($donnees));
        }

        if (DocumentsVente::concerne($typeActeCode)) {
            $donnees = \App\Support\RedactionSau::sansVides($donnees);
            $donnees = array_merge($donnees, \App\Support\RedactionVente::ajouts($donnees, $this->nomEnCours, $this->typeEnCours));
        }

        if ($formeConstituee?->estSocieteAnonyme()) {
            $donnees += \App\Support\VariantesRedaction::organesSa($donnees);
            $donnees += \App\Support\VariantesRedaction::dirigeantsParFonction(
                array_values(array_filter(is_array($donnees['dirigeants'] ?? null) ? $donnees['dirigeants'] : [], 'is_array')),
            );

            // Requérant non désigné : le Directeur Général (décision #190, tranché par l'étude le
            // 2026-12-21 — question 6 du plan 10). C'était lui chez PETROSIM ; la DNSV et le PV
            // d'AG sortaient sans nom (« A LA REQUÊTE DE : , demeurant à … »). Champ par champ : une
            // saisie partielle du requérant n'est pas écrasée, seulement complétée.
            //
            // **La SA seulement** : chez une SAU, l'étude fait comparaître un porteur de pièces, qui
            // n'est pas le DG (question 3 du plan 11). Le nommer d'office serait faux.
            if ($formeConstituee === \App\Enums\FormeSociete::SA && blank($donnees['requerant.prenom_nom'] ?? null)) {
                foreach ($donnees as $cle => $valeur) {
                    if (str_starts_with($cle, 'dg.') && is_scalar($valeur)
                        && blank($donnees['requerant.' . substr($cle, 3)] ?? null)) {
                        $donnees['requerant.' . substr($cle, 3)] = $valeur;
                    }
                }
            }
        }

        // « SAMEN WERK – Société par Actions Simplifiée Unipersonnelle » : la forme en toutes
        // lettres, du **type d'acte** d'abord (une constitution ne peut désigner qu'une forme),
        // de `soc.forme` ensuite (modification, dissolution). Une valeur saisie l'emporte.
        $forme = \App\Enums\FormeSociete::depuisCodeTypeActe($typeActeCode)
            ?? \App\Enums\FormeSociete::tryFrom((string) ($donnees['soc.forme'] ?? ''));
        if ($forme && blank($donnees['soc.forme_libelle'] ?? null)) {
            $donnees['soc.forme_libelle'] = $forme->libelleLong();
        }
    }

    /**
     * Les dirigeants d'une SAS / SASU tels que les actes les nomment — le bloc `dirigeants`,
     * complété de ce qu'il ne dit pas lui-même.
     *
     * 1. **Ancien format** (avant le 2026-12-10) : le président était une série de champs plats
     *    `soc.president_*` et le Directeur Général un simple nom, `soc.dg_nom`. Un questionnaire est
     *    un instantané : on le **lit** sous sa forme d'alors, on ne le réécrit pas. L'adresse,
     *    saisie d'un seul tenant, n'est pas découpée en quartier, commune et ville — deviner ce
     *    découpage écrirait une fausse adresse dans un acte authentique.
     * 2. **SASU sans ligne « Président »** : l'associé unique préside, comme le questionnaire le dit
     *    au libellé du bloc. Sa ligne est composée depuis la section `pp`, clé pour clé.
     *
     * @param  array<string, mixed> $donnees
     * @return array<int, array<string, mixed>>
     */
    private function dirigeantsDerives(array $donnees, string $typeActeCode): array
    {
        $lignes = array_values(array_filter(
            is_array($donnees['dirigeants'] ?? null) ? $donnees['dirigeants'] : [],
            'is_array',
        ));

        $aUnPresident = fn () => collect($lignes)->contains(fn ($l) => ($l['fonction'] ?? null) === Partie::FONCTION_PRESIDENT);

        if ($lignes === [] && filled($donnees['soc.president_nom'] ?? null)) {
            $lignes[] = array_filter([
                'fonction'       => Partie::FONCTION_PRESIDENT,
                'civilite'       => $donnees['soc.president_civilite'] ?? null,
                'prenom_nom'     => $donnees['soc.president_nom'],
                'ne_a'           => $donnees['soc.president_ne_a'] ?? null,
                'date_naissance' => $donnees['soc.president_date_naissance'] ?? null,
                'nationalite'    => $donnees['soc.president_nationalite'] ?? null,
                'piece_numero'   => $donnees['soc.president_piece_numero'] ?? null,
            ], 'filled');

            if (filled($donnees['soc.dg_nom'] ?? null)) {
                $lignes[] = ['fonction' => 'Directeur Général', 'prenom_nom' => $donnees['soc.dg_nom']];
            }
        }

        if ($typeActeCode === 'SOC-SASU' && ! $aUnPresident() && empty($donnees['soc.president_est_different'])) {
            $associeUnique = [];
            foreach ($donnees as $cle => $valeur) {
                if (str_starts_with($cle, 'pp.') && ! str_starts_with($cle, 'pp.repr_') && filled($valeur)) {
                    $associeUnique[substr($cle, 3)] = $valeur;
                }
            }

            if (filled($associeUnique['prenom_nom'] ?? null)) {
                array_unshift($lignes, ['fonction' => Partie::FONCTION_PRESIDENT] + $associeUnique);
            }
        }

        return $lignes;
    }

    /** Voir {@see \App\Support\GabaritWord::estDansUneLigneDeTableau()}. */
    private function dansUneLigne(TemplateProcessor $tp, string $ancre): bool
    {
        return ! $tp instanceof \App\Support\GabaritWord || $tp->estDansUneLigneDeTableau($ancre);
    }

    /**
     * Remplit un bloc répétable dans le template .docx.
     *
     * Dans le modèle Word, le bloc doit être délimité par les balises :
     *   ${associes}  …  ${/associes}
     * Et les champs internes : ${associes.nom}, ${associes.parts_chiffres}, etc.
     *
     * PhpWord clonera le bloc autant de fois qu'il y a d'items. Avec `cloneBlock(...,
     * $indexVariables: true)`, chaque variable ${associes.nom} du bloc N est renommée en
     * ${associes.nom#N} — l'index est ajouté à LA FIN du nom de variable complet, pas
     * inséré entre le nom du bloc et le champ (voir TemplateProcessor::indexClonedVariables
     * dans PhpWord, qui fait `preg_replace('/\$\{([^:]*?)(:.*?)?\}/', '${\1#N\2}', ...)`).
     * D'où la clé "{$bloc}.{$champ}#{$index}" ci-dessous, et surtout pas "{$bloc}#{$index}.{$champ}".
     *
     * `$suffixe` : un bloc **dans** un bloc (2026-12-30, les membres d'une branche d'héritiers). Le
     * premier clonage a renommé ses marqueurs `${branches.membres#1}` et ses balises
     * `${branches.membres.nom#1}` ; le sien ajoute son rang à la suite, `${branches.membres.nom#1#2}`.
     */
    private function remplirBlocRepetable(TemplateProcessor $tp, string $bloc, array $items, array $allDonnees, string $suffixe = ''): void
    {
        $marqueur = $bloc . $suffixe;
        $duBloc   = fn (string $v) => str_starts_with($v, "{$bloc}.") && ($suffixe === '' || str_ends_with($v, $suffixe));

        // ⚠️ Un bloc **vide** se retire — zéro copie, par les mêmes deux mécanismes que plus bas.
        // Il était laissé tel quel : ses marqueurs `${bloc}` … `${/bloc}` et ses balises sortaient
        // en clair dans l'acte, alors que le kit (`docs/kit-modeles/05`) promettait « un bloc vide
        // disparaît proprement ». Trouvé le 2026-12-10 avec l'article « Directeur Général » des
        // statuts SAS, qu'une SAS sans DG doit taire (SAARE SMART). `deleteBlock()` n'est pas
        // employé : son motif gourmand (`<w:p.*>`) peut emporter tout ce qui précède le bloc.
        if (empty($items)) {
            $variables = $tp->getVariables();
            if (in_array($marqueur, $variables, true)) {
                for ($passe = 0; $passe < 20 && in_array($marqueur, $tp->getVariables(), true); $passe++) {
                    $tp->cloneBlock($marqueur, 0, true, true);
                }

                return;
            }
            foreach (array_filter($variables, $duBloc) as $ancre) {
                if ($this->dansUneLigne($tp, $ancre)) {
                    $tp->cloneRow($ancre, 0);
                }
            }

            return;
        }

        // Deux façons de répéter, selon ce que le gabarit porte :
        //  - des marqueurs `${bloc}` … `${/bloc}`, chacun dans son paragraphe → `cloneBlock` ;
        //  - aucun marqueur, mais des `${bloc.champ}` dans une **ligne de tableau** → `cloneRow`,
        //    qui duplique la ligne. C'est la forme du formulaire RCCM du greffe, où chaque
        //    dirigeant occupe une ligne (modèles finaux du 2026-11-20) : un marqueur de bloc ne
        //    peut pas y tenir seul dans un paragraphe sans casser le tableau.
        // Les deux numérotent les variables `#1`, `#2`… : la suite est commune.
        $variables = $tp->getVariables();

        // Vente à plusieurs : les paragraphes sont déjà recopiés et leurs balises numérotées
        // (`GabaritWord::repeterComparution()`), il ne reste qu'à les remplir.
        if (preg_grep('/^' . preg_quote($bloc, '/') . '\..+' . $suffixe . '#\d+$/', $variables)) {
            // Rien à cloner.
        } elseif (in_array($marqueur, $variables, true)) {
            // ⚠️ `cloneBlock()` ne traite qu'**une** occurrence du bloc — la dernière, son motif
            // commençant par un `.*` gourmand. Les statuts de SARL énumèrent pourtant les associés
            // trois fois (comparution, apports, répartition des parts) : sans cette boucle, les
            // deux premières listes sortaient vides, sans erreur. Chaque passe numérote ses
            // variables `#1…#n` comme la précédente, si bien qu'un seul `setValue` les remplit
            // toutes. La borne protège d'un motif que PhpWord ne saurait pas reconnaître.
            for ($passe = 0; $passe < 20 && in_array($marqueur, $tp->getVariables(), true); $passe++) {
                $tp->cloneBlock($marqueur, count($items), true, true);
            }
        } else {
            $ancres = array_filter($variables, $duBloc);
            $ligneClonee = false;
            foreach ($ancres as $ancre) {
                if (! $this->dansUneLigne($tp, $ancre)) {
                    continue;
                }
                try {
                    $tp->cloneRow($ancre, count($items));
                    $ligneClonee = true;
                    break;
                } catch (\Exception) {
                    // Cette balise n'est pas dans un tableau : essayer la suivante.
                }
            }
            if (! $ligneClonee) {
                // Ni bloc ni ligne : le gabarit n'emploie pas cette liste.
                return;
            }
        }

        // Une date qu'une personne n'a pas s'ôte de **sa** ligne, avant le remplissage.
        if ($tp instanceof \App\Support\GabaritWord) {
            $accords = [];
            foreach ($items as $i => $item) {
                $accords += \App\Support\RedactionSuccession::accordsIdentite($bloc, $suffixe . '#' . ($i + 1), $item['accords_modele'] ?? []);
            }
            $tp->accorder($accords);
        }

        foreach ($items as $i => $item) {
            if (!is_array($item)) {
                continue;
            }
            // PhpWord utilise #1, #2, … ; un bloc imbriqué porte d'abord le rang de celui qui le contient.
            $index = ltrim($suffixe, '#') . ($suffixe === '' ? '' : '#') . ($i + 1);
            unset($item['accords_modele']);

            // Même dérivation que remplirQuestionnaire() pour les champs préfixés :
            // reconstitue "adresse" à partir de quartier/commune/demeurant_ville si le
            // schéma de ce bloc répétable utilise la forme décomposée (voir GERANT_SCHEMA/
            // ASSOCIE_SCHEMA côté frontend) plutôt qu'un champ adresse en texte libre.
            if (!isset($item['adresse'])) {
                $adresse = implode(', ', array_filter([
                    $item['quartier'] ?? null,
                    $item['commune'] ?? null,
                    $item['demeurant_ville'] ?? null,
                ]));
                if ($adresse !== '') {
                    $item['adresse'] = $adresse;
                }
            }

            // Nom de famille en capitales, comme à la racine : un associé de SARL est écrit
            // « Monsieur Boubacar DIALLO » dans les statuts de l'étude. Posé sur l'item avant
            // la boucle, pour que `${associes.prenom_nom}` en bénéficie sans dépendre de
            // l'ordre des clés.
            if (($notarial = \App\Support\VariantesRedaction::nomNotarial(
                $item['prenoms'] ?? null,
                $item['nom_famille'] ?? null,
            )) !== null) {
                $item['prenom_nom'] = $notarial;
            }

            foreach ($item as $champ => $valeur) {
                // Un item de bloc répétable peut porter des valeurs non scalaires : la fiche client
                // complète sous la clé `client` (déposée par le sélecteur de client, et utilisée par
                // `buildPartiesPayload`), ou un `checkbox_group`. Les caster produisait un
                // « Array to string conversion » à chaque génération.
                if (is_array($valeur)) {
                    // Liste de libellés → énumération lisible ; objet (la fiche client) → rien à
                    // écrire, ses champs sont déjà projetés individuellement.
                    if (!array_is_list($valeur)) {
                        continue;
                    }
                    // Un bloc dans le bloc : ses lignes, ou ses marqueurs à retirer s'il est vide.
                    if (is_array($valeur[0] ?? null) || ($valeur === [] && in_array("{$bloc}.{$champ}#{$index}", $tp->getVariables(), true))) {
                        $this->remplirBlocRepetable($tp, "{$bloc}.{$champ}", $valeur, $allDonnees, "#{$index}");
                        continue;
                    }
                    $valeur = implode(', ', array_filter($valeur, 'is_scalar'));
                }

                $valeur = (string) ($valeur ?? '');

                // Les dates d'un bloc ont les mêmes variantes qu'à la racine. Elles ne les avaient
                // pas : `balises-resolvables.txt` annonçait `${associes.date_naissance_lettres}`,
                // le vérificateur le validait, et l'acte sortait un blanc (constaté le 2026-11-20
                // sur les statuts SARL, qui datent la naissance de chaque associé).
                if (preg_match('#^\d{2}/\d{2}/\d{4}$#', $valeur)) {
                    $variantes = ["{$champ}_jma" => $valeur];
                    try {
                        $date = \Illuminate\Support\Carbon::createFromFormat('d/m/Y', $valeur);
                        $variantes["{$champ}_lettres"] = $this->dateJourMoisEnLettres($date)
                            . ' ' . NombreEnLettres::millesime($date->year);
                    } catch (\Exception) {
                        // Même tolérance qu'à la racine : variante vide, acte produit.
                    }
                    if (($texte = \App\Support\VariantesRedaction::dateRedigee($valeur)) !== null) {
                        $variantes["{$champ}_texte"] = $texte;
                    }
                    if (($court = \App\Support\VariantesRedaction::dateCourte($valeur)) !== null) {
                        $variantes["{$champ}_court"] = $court;
                    }
                    foreach ($variantes as $alias => $v) {
                        if (!isset($item[$alias])) {
                            $tp->setValue("{$bloc}.{$alias}#{$index}", htmlspecialchars($v, ENT_XML1 | ENT_COMPAT, 'UTF-8'));
                        }
                    }
                }

                // Auto-conversion montants en lettres
                if (str_ends_with($champ, '_chiffres') && is_numeric($valeur)) {
                    $champLettres = str_replace('_chiffres', '_lettres', $champ);
                    if (!isset($item[$champLettres])) {
                        // Sans devise, comme à la racine (2026-11-16) : `convertir()` ajoutait par
                        // défaut « Francs Guinéens », d'où « CENT FRANCS GUINÉENS » pour
                        // `${associes.parts_chiffres}` — un nombre de parts. Aucun modèle actif
                        // n'emploie de `_lettres` de bloc ; le modèle apporte sa devise.
                        $tp->setValue("{$bloc}.{$champLettres}#{$index}", NombreEnLettres::convertir((float) $valeur, ''));
                    }
                    // `_formate`, comme à la racine. `balises-resolvables.txt` l'annonçait pour tout
                    // bloc (`associes.apport_formate`…) sans que rien ne le remplisse : la balise
                    // sortait vide (constaté le 2026-12-11 en outillant les montants versés de SA).
                    $champFormate = str_replace('_chiffres', '_formate', $champ);
                    if (!isset($item[$champFormate])) {
                        $tp->setValue("{$bloc}.{$champFormate}#{$index}", \App\Support\FormatNombre::milliers($valeur));
                    }
                }

                // Séparateur de milliers, comme à la racine (retour R13).
                if (\App\Support\FormatNombre::doitFormater($champ)) {
                    $valeur = \App\Support\FormatNombre::milliers($valeur);
                }

                $tp->setValue(
                    "{$bloc}.{$champ}#{$index}",
                    htmlspecialchars($valeur, ENT_XML1 | ENT_COMPAT, 'UTF-8')
                );
            }
        }
    }

    // Remplace toutes les balises ${...} non résolues par une chaîne vide.
    // Appelé en dernier, après tous les setValue, pour ne jamais laisser de
    // marqueur brut dans le document final.
    //
    // SAU (2026-12-22, décision #195) : des **pointillés**, à compléter à la main. Un blanc au milieu
    // d'un acte ne se voit pas ; l'étude l'a demandé après la SA (#190, #191), où seules les balises
    // prévues pour cela en portent. La succursale suit la même règle (#202) ; les autres formes gardent la
    // forme validée.
    private function effacerMacrosResiduelles(TemplateProcessor $tp, Dossier $dossier): void
    {
        // Les trois ventes du module aussi (2026-12-29).
        $repli = in_array($dossier->typeActe?->code, ['SOC-SAU', \App\Support\RedactionSuccursale::TYPE_ACTE, ...DocumentsVente::TYPES_ACTES], true)
            ? \App\Support\RedactionSau::POINTILLES : '';

        foreach ($tp->getVariables() as $var) {
            try {
                $tp->setValue($var, $repli);
            } catch (\Exception) {
                // Variable dans un bloc répétable déjà cloné — on ignore.
            }
        }
    }
}
