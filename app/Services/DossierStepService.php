<?php

namespace App\Services;

use App\Enums\EtapeDossier;
use App\Enums\MotifNonAbouti;
use App\Enums\RoleUtilisateur;
use App\Enums\RubriqueCloture;
use App\Models\Client;
use App\Models\Courrier;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\JournalActivite;
use App\Models\ModeleCourrier;
use App\Models\Revision;
use App\Models\User;
use App\Notifications\CertificationValideeNotification;
use App\Notifications\DossierRenvoyeNotification;
use App\Notifications\FormalitesAFaireNotification;
use App\Notifications\ActesAProduireNotification;
use App\Notifications\ExpeditionAFaireNotification;
use App\Notifications\FactureAEncaisserNotification;
use App\Notifications\RevisionEnAttenteNotification;
use App\Notifications\SignatureClientEnAttenteNotification;
use App\Services\ActesGeneratorService;
use App\Support\DocumentsVente;
use App\Support\SignaturesVente;
use App\Support\SuiviPrixVente;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DossierStepService
{
    public function __construct(
        private NotificationService $notifications,
        private InventaireClotureService $inventaire,
        private ActesGeneratorService $actes,
        private ReglesSocieteService $reglesSociete,
        private SocieteMutationService $societeMutation,
        private ReglesRepresentationService $reglesRepresentation,
        private CompteurPagesActes $pagesActes,
        private NumerotationActes $numerotation,
        private ActesRequisService $actesRequis,
    ) {}

    /**
     * Arrêter un dossier qui n'aboutira pas (décision #199). L'étape ne bouge pas : c'est elle qui
     * dit où il s'est arrêté, et où il reprendrait. Rien n'est supprimé — actes, numéros, factures.
     */
    public function declarerNonAbouti(Dossier $dossier, User $user, MotifNonAbouti $motif, ?string $precision = null): Dossier
    {
        if (! $dossier->peutEtreDeclareNonAbouti()) {
            throw ValidationException::withMessages([
                'etape' => ['Ce dossier ne peut plus être déclaré non abouti : ses formalités sont accomplies, ou il l\'est déjà.'],
            ]);
        }

        $dossier->update([
            'non_abouti_at'        => now(),
            'non_abouti_motif'     => $motif,
            'non_abouti_precision' => $precision,
            'non_abouti_par_id'    => $user->id,
        ]);

        JournalActivite::enregistrer(
            $dossier,
            "Dossier déclaré non abouti à l'étape « {$dossier->etape->label()} » — {$motif->label()}"
                . (filled($precision) ? " : {$precision}" : ''),
            'non_abouti',
            ['motif' => $motif->value, 'etape' => $dossier->etape->value],
            $user,
        );

        return $dossier;
    }

    /** Le client revient : le dossier reprend à l'étape où il s'était arrêté. Le journal garde les deux gestes. */
    public function rouvrir(Dossier $dossier, User $user): Dossier
    {
        if (! $dossier->estNonAbouti()) {
            throw ValidationException::withMessages(['etape' => ['Ce dossier n\'est pas déclaré non abouti.']]);
        }

        $dossier->update([
            'non_abouti_at' => null, 'non_abouti_motif' => null,
            'non_abouti_precision' => null, 'non_abouti_par_id' => null,
        ]);

        JournalActivite::enregistrer($dossier, "Dossier rouvert à l'étape « {$dossier->etape->label()} »", 'rouvert', [], $user);

        return $dossier;
    }

    public function avancer(Dossier $dossier, User $user): Dossier
    {
        $this->refuserSiNonAbouti($dossier);
        $this->verifierPrerequis($dossier);

        $etapeSuivante = $dossier->etape->suivante();

        if (!$etapeSuivante) {
            throw ValidationException::withMessages([
                'etape' => ['Ce dossier est déjà à l\'étape finale.'],
            ]);
        }

        // Les numéros sont attribués **avant** le changement d'étape : si l'attribution échoue, le
        // dossier reste où il est, au lieu d'arriver aux Formalités avec des actes sans numéro.
        if ($etapeSuivante === EtapeDossier::Formalites) {
            $this->numerotation->attribuer($dossier, $user);
        }

        $ancienneEtape = $dossier->etape;
        $dossier->etape = $etapeSuivante;
        $dossier->save();

        // Décision #198 : le numéro s'imprime sur l'acte à l'arrivée aux Formalités, pas avant.
        if ($etapeSuivante === EtapeDossier::Formalites) {
            $this->numerotation->apposer($dossier, $user);

            // Le bordereau analytique se dépose avec l'acte signé (module Vente) : produit ici, et
            // non avec les actes à certifier.
            if (\App\Support\DocumentsVente::concerne($dossier->typeActe?->code)) {
                $crees = $this->actes->produireActes($dossier, ['bordereau'])['crees'];
                if ($crees > 0) {
                    JournalActivite::enregistrer($dossier, 'Bordereau analytique généré', 'generation', [], $user);
                }
            }
        }

        // Les actes sont produits en entrant en Édition, et non à la création : ils
        // reflètent ainsi un questionnaire que le client a validé par son accord signé.
        // genererActesDepuisModeles() n'écrase jamais un acte déjà présent — un renvoi en
        // correction repasse ici, et les corrections manuelles doivent survivre.
        if ($etapeSuivante === EtapeDossier::Edition) {
            $crees = $this->actes->genererActesDepuisModeles($dossier);
            if ($crees > 0) {
                JournalActivite::enregistrer(
                    $dossier,
                    "{$crees} acte(s) généré(s) depuis les modèles du type d'acte",
                    'generation',
                    [],
                    $user,
                );
            }

            // Les timbres et les rôles se comptent à la page : c'est **ici**, les actes une fois
            // produits, que leur nombre devient un fait. Il était tapé à la main dans l'en-tête
            // de la note (voir CompteurPagesActes).
            // Un échec du comptage est désormais consigné (CompteurPagesActes::reporterSurLaNote).
            $this->pagesActes->reporterSurLaNote($dossier, $user);
        }

        // Créer la révision automatiquement si on arrive en révision
        if ($etapeSuivante === EtapeDossier::Revision) {
            $revision = Revision::firstOrCreate(
                ['dossier_id' => $dossier->id],
                [
                    'reviseur_id' => $dossier->reviseur_id,
                    'statut'      => \App\Enums\StatutRevision::EnAttente,
                ]
            );
            // Nouveau round (re-entry après renvoi en édition) : table rase des verdicts précédents
            if (!$revision->wasRecentlyCreated) {
                $revision->resetPoints();
            }

        }

        // Générer automatiquement les lettres de transmission applicables en
        // arrivant en Expédition — toutes les données du dossier sont déjà
        // définitives à ce stade, aucune raison d'attendre un clic manuel.
        if ($etapeSuivante === EtapeDossier::Expedition) {
            $this->genererLettresTransmission($dossier, $user);

            // Les formalités sont revenues : ce que le dossier a décidé est enregistré au RCCM,
            // donc opposable. C'est le moment de le porter à la fiche du registre — sans quoi
            // le prochain dossier se préremplirait avec un état périmé.
            //
            // Passe par le registre d'effets depuis le 2026-09-28 : une modification
            // statutaire écrit le siège, le capital ou le gérant ; une dissolution écrit le
            // statut, la date du jalon et le liquidateur. L'appel en dur à un seul service ne
            // pouvait pas porter les deux, et un `match` sur le code de type d'acte aurait
            // exigé une branche par défaut — voir App\Support\EffetsFicheSociete.
            \App\Support\EffetsFicheSociete::appliquer($dossier, $user);
        }

        // Un client ajouté pendant la création du dossier n'est qu'un prospect tant que le
        // dossier n'a pas abouti — il devient client confirmé une fois le dossier clôturé.
        if ($etapeSuivante === EtapeDossier::Cloture) {
            // pluck()->unique() plutôt que ->distinct() en SQL : Dossier::parties() applique
            // un orderBy('role') par défaut, incompatible avec DISTINCT en SQL strict (MySQL).
            $clientIds = $dossier->parties()->whereNotNull('client_id')->pluck('client_id')->unique();
            Client::whereIn('id', $clientIds)->where('statut', 'prospect')->update(['statut' => 'client']);
        }

        JournalActivite::enregistrer(
            $dossier,
            "Dossier avancé de « {$ancienneEtape->label()} » à « {$etapeSuivante->label()} »",
            'etape',
            ['de' => $ancienneEtape->value, 'vers' => $etapeSuivante->value],
            $user
        );

        // Après les effets de l'entrée (révision créée, lettres générées) : la notification
        // décrit un travail qui existe déjà.
        $this->notifierTachesDEntree($dossier);

        return $dossier->fresh();
    }

    /**
     * Génère une fois chaque lettre de transmission applicable (celles pas
     * déjà générées, identifiées par leur nom) — même logique que
     * CourrierController::genererDepuisModele(), déclenchée automatiquement
     * plutôt que sur clic.
     */
    private function genererLettresTransmission(Dossier $dossier, User $user): void
    {
        $dossier->loadMissing('typeActe', 'questionnaire', 'courriers');

        $modeles = ModeleCourrier::with('typesActes')
            ->actif()
            ->get()
            ->filter(fn (ModeleCourrier $m) => $m->applicablePour($dossier->typeActe));

        if ($modeles->isEmpty()) {
            return;
        }

        $dejaGenerees = $dossier->courriers->where('type', 'transmission')->pluck('objet')->all();
        $generatorService = app(ActesGeneratorService::class);
        $generees = 0;

        foreach ($modeles as $modele) {
            if (in_array($modele->nom, $dejaGenerees, true)) {
                continue;
            }

            $chemin = $generatorService->genererDocument($dossier, $modele->chemin_fichier, Str::slug($modele->nom));
            // Sans modèle, pas de courrier : l'onglet Expédition affiche « Modèle à téléverser ».
            if ($chemin === null) {
                continue;
            }
            $generees++;

            $reference = Courrier::prochaineReference($dossier);

            Courrier::create([
                'reference'      => $reference,
                'dossier_id'     => $dossier->id,
                'redacteur_id'   => $user->id,
                'destinataire'   => '',
                'objet'          => $modele->nom,
                'type'           => 'transmission',
                'statut'         => 'brouillon',
                'chemin_fichier' => $chemin,
            ]);
        }

        if ($generees > 0) {
            JournalActivite::enregistrer($dossier, 'Lettres de transmission générées automatiquement', 'expedition', [], $user);
        }
    }

    private function refuserSiNonAbouti(Dossier $dossier): void
    {
        if ($dossier->estNonAbouti()) {
            throw ValidationException::withMessages([
                'etape' => ['Ce dossier est déclaré non abouti : rouvrez-le avant de changer son étape.'],
            ]);
        }
    }

    public function reculer(Dossier $dossier, User $user, ?string $motif = null): Dossier
    {
        $this->refuserSiNonAbouti($dossier);
        $etapePrecedente = $dossier->etape->precedente();

        if (!$etapePrecedente) {
            throw ValidationException::withMessages([
                'etape' => ['Ce dossier est déjà à l\'étape initiale.'],
            ]);
        }

        $ancienneEtape = $dossier->etape;

        // Sortie d'Expédition : ce que le dossier avait porté à la fiche société n'est plus
        // acquis. Chaque effet décide s'il peut se défaire sans écraser une correction faite
        // depuis — le cycle de vie revert, la modification statutaire se contente d'avertir.
        // Appelé **avant** le changement d'étape : les effets lisent l'état d'où l'on part.
        if ($ancienneEtape === EtapeDossier::Expedition) {
            \App\Support\EffetsFicheSociete::annuler($dossier, $user);
        }

        $dossier->etape = $etapePrecedente;
        $dossier->save();

        $action = "Dossier renvoyé de « {$ancienneEtape->label()} » à « {$etapePrecedente->label()} »";
        if ($motif) {
            $action .= " — Motif : {$motif}";
        }

        JournalActivite::enregistrer($dossier, $action, 'renvoye', ['motif' => $motif], $user);

        // Le rédacteur est le seul à devoir agir sur un renvoi — il n'était averti
        // par rien jusqu'ici et devait constater le retour en rouvrant le dossier.
        // $user exclu : celui qui renvoie n'a pas besoin d'être notifié de son
        // propre geste (cas d'un notaire à la fois certificateur et rédacteur).
        $this->notifications->notifierRoles(
            $dossier,
            RoleUtilisateur::Clerc,
            new DossierRenvoyeNotification($dossier, $ancienneEtape->label(), $etapePrecedente->label(), $motif),
            sauf: $user,
        );

        return $dossier->fresh();
    }

    /**
     * Prérequis à remplir pour quitter l'étape courante.
     *
     * `match` **exhaustif**, sans branche `default` : ajouter une étape à
     * EtapeDossier provoque une erreur PHP tant qu'on n'a pas décidé ce qu'elle
     * exige. Un `default => null` laisserait au contraire la nouvelle étape
     * franchissable sans aucun contrôle, en silence — même classe de piège que la
     * comparaison `!== 'cloture'` qui avait bloqué l'étape Formalités.
     */
    private function verifierPrerequis(Dossier $dossier): void
    {
        match ($dossier->etape) {
            EtapeDossier::Initialisation => $this->verifierInitialisation($dossier),
            EtapeDossier::Edition    => $this->verifierEdition($dossier),
            EtapeDossier::Revision   => $this->verifierRevisionValidee($dossier),
            EtapeDossier::Signature  => $this->verifierSignature($dossier),
            EtapeDossier::Formalites => $this->verifierFormalites($dossier),
            EtapeDossier::Expedition => $this->verifierExpedition($dossier),
            // Étape terminale : avancer() a déjà refusé plus haut (suivante() est
            // nulle), on n'arrive jamais ici. Listée explicitement pour l'exhaustivité.
            EtapeDossier::Cloture    => null,
        };
    }

    /**
     * Prérequis pour quitter l'Initialisation : le dossier doit être constitué.
     *
     * Ces cinq contrôles vivaient dans verifierEdition(), qui mélangeait « constituer le
     * dossier » et « produire les actes ». Ils gardent l'Initialisation, dont ils sont le
     * métier.
     */
    private function verifierInitialisation(Dossier $dossier): void
    {
        $errors = $this->erreursDeConstitution($dossier);

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Prérequis pour quitter l'Édition : au moins un acte produit.
     *
     * Les contrôles de constitution sont **volontairement rejoués ici**, alors qu'ils
     * appartiennent à l'Initialisation. Raison : les dossiers créés avant le 2026-08-04
     * sont déjà en Édition ou au-delà et n'ont jamais franchi d'Initialisation ; sans ce
     * double contrôle, l'un d'eux pourrait filer en Certification sans accord client ni
     * pièces d'identité. À retirer quand plus aucun dossier antérieur ne sera en cours.
     */
    private function verifierEdition(Dossier $dossier): void
    {
        $errors = $this->erreursDeConstitution($dossier);

        $dossier->loadMissing('documents');
        if ($dossier->documents->where('categorie', '!=', 'accord_client')->isEmpty()) {
            $errors['documents'] = ['Au moins un acte doit avoir été produit avant de passer à la certification.'];
        }
        foreach ($this->actesRequis->blocages($dossier) as ['cle' => $cle, 'texte' => $texte]) {
            $errors[$cle][] = $texte;
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Anomalies **métier** du dossier, à plat, pour le panneau « conditions requises ».
     *
     * Le panneau de la fiche dossier (`getStepBlockers()` dans `Dossiers/Show.jsx`) recalcule en
     * JavaScript les cinq blocages structurels — objet, notaire, certificateur, pièces des
     * personnes, accord client — mais **ne connaissait pas** les règles de
     * {@see ReglesSocieteService} ni de {@see ReglesRepresentationService}. Constaté le
     * 2026-09-28 sur un dossier de clôture de liquidation : le panneau n'annonçait que l'accord,
     * le clerc le déposait, cliquait « Avancer », et découvrait *alors seulement* que la société
     * n'était pas en liquidation. L'inverse exact de la doctrine du dépôt — « un blocage énuméré
     * plutôt qu'un bouton grisé » — et le docbloc de `ReglesSocieteService` affirmait pourtant
     * que ces règles « remontent automatiquement dans le panneau ».
     *
     * **Le serveur calcule, le client affiche** : c'est la sortie que le devbook §9 avait déjà
     * désignée (« à terme, exposer les blocages depuis le serveur supprimerait le troisième »).
     * Les règles ne sont donc jamais réécrites en JavaScript, et une règle ajoutée demain
     * apparaîtra dans le panneau sans une ligne de front.
     *
     * ⚠️ Rend **uniquement** les anomalies métier, pas les cinq blocages structurels : le
     * panneau les calcule déjà, avec leurs ancres et leurs libellés d'action. Les renvoyer ici
     * les afficherait en double.
     *
     * À la **Signature**, une seule anomalie possible : des initiales manquantes, qui empêchent de
     * numéroter les actes (décision #198, {@see NumerotationActes::anomalies()}).
     *
     * ⚠️ Pour le reste, borné aux deux étapes qui appliquent ces règles. `ReglesSocieteService::anomalies()`
     * charge toute la table des questionnaires pour contrôler l'unicité de dénomination : le
     * payer à l'affichage d'un dossier déjà signé serait gratuit.
     *
     * Les deux services sont parcourus **séparément** et non fusionnés par `array_merge` :
     * celui-ci écrase à clé égale, et deux règles homonymes perdraient un message.
     *
     * @return array<int, array{cle: string, texte: string}>
     */
    public function anomaliesMetier(Dossier $dossier): array
    {
        if ($dossier->etape === EtapeDossier::Signature) {
            return array_map(
                fn (string $texte) => ['cle' => 'initiales', 'texte' => $texte],
                $this->numerotation->anomalies($dossier)['initiales'] ?? [],
            );
        }

        // Une vente attend le prix et la libération des lieux (module Vente, lot 5).
        if ($dossier->etape === EtapeDossier::Expedition) {
            return SuiviPrixVente::blocages($dossier);
        }

        if ($dossier->etape === EtapeDossier::Revision) {
            return $this->actesRequis->blocages($dossier);
        }

        if (! in_array($dossier->etape, [EtapeDossier::Initialisation, EtapeDossier::Edition], true)) {
            return [];
        }

        $blocants = [];

        foreach ([$this->reglesSociete->anomalies($dossier), $this->reglesRepresentation->anomalies($dossier)] as $source) {
            foreach ($source as $cle => $messages) {
                foreach ((array) $messages as $message) {
                    // Un message est une chaîne, ou un tableau qui porte en plus sa **sortie**
                    // (`lien`, `action`). L'écran mappe la clé vers un onglet via
                    // `CIBLES_BLOCANTS`, ce qui suffit tant que la correction se fait dans ce
                    // dossier-ci — mais pas quand elle se fait **ailleurs** : le dossier de
                    // clôture d'une liquidation renvoie vers le dossier de dissolution, qui
                    // n'est pas un onglet. Extension additive : une chaîne reste une chaîne.
                    $blocants[] = is_array($message)
                        ? ['cle' => $cle, ...$message]
                        : ['cle' => $cle, 'texte' => $message];
                }
            }
        }

        // Les actes n'existent qu'à partir de l'Édition : ne rien réclamer avant.
        return $dossier->etape === EtapeDossier::Edition
            ? [...$blocants, ...$this->actesRequis->blocages($dossier)]
            : $blocants;
    }

    /**
     * Ce qui manque à la constitution du dossier — partagé par verifierInitialisation()
     * et verifierEdition() pour que les deux ne puissent pas diverger.
     *
     * @return array<string, string[]>
     */
    private function erreursDeConstitution(Dossier $dossier): array
    {
        $dossier->loadMissing('documents', 'parties.pieces.versionActuelle');
        $errors = [];

        if (empty(trim($dossier->objet ?? ''))) {
            $errors['objet'] = ["L'objet du dossier doit être renseigné."];
        }
        if (!$dossier->notaire_id) {
            $errors['notaire'] = ['Un notaire doit être assigné au dossier.'];
        }
        if (!$dossier->reviseur_id) {
            $errors['reviseur'] = ['Un certificateur doit être assigné au dossier.'];
        }

        $piecesManquantes = $dossier->parties->contains(
            fn ($p) => $p->aUnePieceBloquanteManquante()
        );
        if ($piecesManquantes) {
            $errors['pieces'] = ["Toutes les pièces justificatives des personnes au dossier doivent être fournies."];
        }

        // Le libellé **et le caractère bloquant** viennent du dossier : une modification de
        // statuts attend la décision des associés, pas une fiche de recueil signée, et une
        // dissolution ne bloque pas du tout — voir `App\Support\AccordsInitialisation`.
        //
        // L'exigence était uniforme jusqu'au 2026-09-28, et c'est ce qui immobilisait les
        // dossiers de dissolution : seule cette ligne les empêchait de passer en Édition.
        // Message identique à celui de l'écran — un appel direct à l'API doit dire la même
        // chose que l'interface.
        $accordAttendu = $dossier->pieceAccordAttendue();

        if ($accordAttendu['exigence']->bloque()) {
            $accordClient = $dossier->pieceAccord();

            if (!$accordClient?->est_signe_cachete) {
                $errors['accord_client'] = [sprintf('« %s » doit être téléversé ou signé.', $accordAttendu['nom'])];
            } elseif ($dossier->accordCaduc()) {
                // R23 : la signature porte sur un contenu précis ; le questionnaire a changé depuis.
                $errors['accord_client'] = [sprintf(
                    'Le questionnaire a été modifié depuis l\'accord du client (%s) : faites-le signer de nouveau.',
                    $accordClient->signe_cachete_at?->format('d/m/Y à H:i') ?? 'date inconnue',
                )];
            }
        }

        // Règles légales de constitution (capital minimum, associé unique, commissaire aux
        // comptes, capacité juridique) — CR de juillet 2026. Bloquantes au même titre que
        // l'accord client : produire les statuts d'une SA sous-capitalisée expose l'office.
        // Ne renvoie rien hors dossiers de société.
        $errors = array_merge($errors, $this->reglesSociete->anomalies($dossier));

        // Appelé **inconditionnellement**, contrairement aux règles de société : une
        // représentation se déclare sur tout type d'acte — un vendeur ou un bailleur se font
        // représenter aussi couramment qu'un associé. Clés distinctes de celles de
        // ReglesSocieteService : `array_merge` écrase à clé égale, et l'anomalie « associé
        // mineur non représenté » (clé `representation`) ne doit pas disparaître derrière.
        $errors = array_merge($errors, $this->reglesRepresentation->anomalies($dossier));

        return $errors;
    }

    private function verifierSignature(Dossier $dossier): void
    {
        $errors = [];
        if ($manquants = SignaturesVente::manquants($dossier)) {
            $errors['date_signature_client'] = ['Date de signature manquante : ' . implode(', ', $manquants) . '.'];
        } elseif (!$dossier->date_signature_client) {
            $errors['date_signature_client'] = ["La date de signature du client doit être renseignée avant de passer aux formalités."];
        }
        if (!$dossier->date_signature_notaire) {
            $errors['date_signature_notaire'] = ["La date de signature du notaire doit être renseignée avant de passer aux formalités."];
        }

        // Le numéro des actes porte les initiales de qui les a générés : sans elles, on s'arrête ici.
        $errors += $this->numerotation->anomalies($dossier);

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function verifierRevisionValidee(Dossier $dossier): void
    {
        if (!$dossier->revisionValidee()) {
            $statut = $dossier->revision?->statut?->value;
            $msg = match ($statut) {
                'renvoye'    => 'La certification a été renvoyée en correction. Corrigez les points signalés puis soumettez à nouveau.',
                'en_attente' => 'La certification est en attente. Elle doit être évaluée et validée par le certificateur.',
                'en_cours'   => 'La certification est en cours. Elle doit être validée avant de continuer.',
                default      => 'La certification doit être validée avant de passer aux formalités.',
            };
            throw ValidationException::withMessages(['revision' => [$msg]]);
        }
    }

    private function verifierFormalites(Dossier $dossier): void
    {
        $dossier->loadMissing('formalites');

        if ($dossier->formalites->isEmpty()) {
            return;
        }

        // « Terminée » = retour reçu de l'organisme, depuis la suppression du statut
        // `Cloture` (l'étape de clôture par formalité a été retirée). La condition
        // était restée sur `!== 'cloture'` : plus aucune formalité ne pouvant porter
        // ce statut, le passage à l'Expédition était définitivement bloqué. La règle
        // vit maintenant dans StatutFormalite::estTerminee(), dont le `match`
        // exhaustif force à classer tout nouveau statut.
        $enCours = $dossier->formalites->reject(fn ($f) => $f->statut?->estTerminee());

        if ($enCours->isEmpty()) {
            return;
        }

        // Un rejet et une attente de retour bloquent tous deux, mais la première
        // demande une action du formaliste et la seconde ne dépend que de
        // l'organisme : les confondre laisserait l'utilisateur sans savoir quoi faire.
        $aCorriger = $enCours->filter(fn ($f) => $f->statut?->exigeCorrection());
        $enAttente = $enCours->reject(fn ($f) => $f->statut?->exigeCorrection());

        $messages = [];
        if ($aCorriger->isNotEmpty()) {
            $messages[] = 'À corriger et redéposer : ' . $aCorriger->pluck('organisme')->unique()->join(', ') . '.';
        }
        if ($enAttente->isNotEmpty()) {
            $messages[] = 'En attente de retour : ' . $enAttente->pluck('organisme')->unique()->join(', ') . '.';
        }

        throw ValidationException::withMessages([
            'formalites' => [
                'Toutes les formalités doivent avoir reçu leur retour avant de passer à l\'expédition. '
                . implode(' ', $messages),
            ],
        ]);
    }

    /**
     * Clôture : toutes les pièces de l'inventaire doivent avoir été vérifiées.
     *
     * Remplace la règle « tout document configuré obligatoire doit avoir sa version
     * signée/cachetée » (`est_requis` alimenté depuis `ModeleActe.obligatoire_cloture`).
     * Cette configuration déclarait à l'avance ce qui devrait exister, alors que le
     * workflow produit lui-même toutes les pièces — et pouvait la contredire : un modèle
     * coché obligatoire mais jamais généré bloquait la clôture sans recours.
     *
     * Désormais un contrôle humain explicite sur l'inventaire réel : des pièces
     * d'origines hétérogènes (actes, CNI, retours d'organismes, courriers, reçus)
     * qu'aucune règle automatique ne peut déclarer complètes.
     */
    /**
     * Qui reçoit une tâche — et donc un mail — quand le dossier entre dans une étape
     * (retour R22, 2026-11-16 : « notification par mail pour chaque tâche à traiter »).
     *
     * ⚠️ **`match` exhaustif, sans branche par défaut** : une étape ajoutée à `EtapeDossier`
     * fait échouer ce code tant qu'on n'a pas décidé qui elle met au travail. Les notifications
     * vivaient en blocs `if` épars, et deux entrées n'en avaient aucune — l'Édition (le rédacteur
     * découvrait ses actes à relire en ouvrant le dossier) et l'Expédition (ni le formaliste, ni
     * le notaire, ni le comptable n'étaient prévenus). `NotificationsParEtapeTest` parcourt
     * toutes les étapes.
     *
     * Le mail part par `CanauxNotification` à tout destinataire qui a une adresse et ne l'a pas
     * désactivé (mesuré le 2026-11-16 : les 7 comptes actifs le reçoivent).
     *
     * @return list<array{roles: RoleUtilisateur|list<RoleUtilisateur>, notification: \Illuminate\Notifications\Notification, pool?: bool}>
     */
    public function tachesALEntree(Dossier $dossier, EtapeDossier $etape): array
    {
        return match ($etape) {
            // Pas d'entrée par « Avancer » : un dossier naît en Initialisation, et chaque
            // assigné est alors prévenu par DossierController::notifierAssignations().
            EtapeDossier::Initialisation => [],

            EtapeDossier::Edition => [
                ['roles' => RoleUtilisateur::Clerc, 'notification' => new ActesAProduireNotification($dossier)],
            ],

            // Le certificateur seul : l'envoi partait auparavant aux quatre assignés.
            EtapeDossier::Revision => [
                ['roles' => RoleUtilisateur::Reviseur, 'notification' => new RevisionEnAttenteNotification($dossier)],
            ],

            // Le notaire doit signer ; le rédacteur apprend que son dossier a franchi
            // l'étape bloquante. Sans notaire assigné, le repli prévient le pool.
            EtapeDossier::Signature => [
                ['roles' => [RoleUtilisateur::Notaire, RoleUtilisateur::Clerc], 'notification' => new CertificationValideeNotification($dossier)],
                ['roles' => RoleUtilisateur::Notaire, 'notification' => new SignatureClientEnAttenteNotification($dossier)],
            ],

            EtapeDossier::Formalites => [
                ['roles' => RoleUtilisateur::Formaliste, 'notification' => new FormalitesAFaireNotification($dossier)],
            ],

            EtapeDossier::Expedition => [
                ['roles' => [RoleUtilisateur::Formaliste, RoleUtilisateur::Notaire], 'notification' => new ExpeditionAFaireNotification($dossier)],
                // Le comptable n'est assigné à aucun dossier : son pool, et non le repli
                // habituel, qui ajouterait d'office le notaire — déjà prévenu ci-dessus.
                ...($dossier->estSolde() ? [] : [
                    ['roles' => RoleUtilisateur::Comptable, 'notification' => new FactureAEncaisserNotification($dossier), 'pool' => true],
                ]),
            ],

            // Étape terminale, dossier figé : plus aucune tâche.
            EtapeDossier::Cloture => [],
        };
    }

    private function notifierTachesDEntree(Dossier $dossier): void
    {
        foreach ($this->tachesALEntree($dossier, $dossier->etape) as $tache) {
            if ($tache['pool'] ?? false) {
                $destinataires = $this->notifications->pool($tache['roles']);
                // Personne ne porte le rôle : le notaire du dossier reste responsable.
                $this->notifications->envoyer(
                    $destinataires->isNotEmpty() ? $destinataires : array_filter([$dossier->notaire]),
                    $tache['notification'],
                );
                continue;
            }

            $this->notifications->notifierRoles($dossier, $tache['roles'], $tache['notification']);
        }
    }

    private function verifierExpedition(Dossier $dossier): void
    {
        $erreurs = [];
        foreach (SuiviPrixVente::blocages($dossier) as $blocage) {
            $erreurs[$blocage['cle']] = [$blocage['texte']];
        }

        // Une vente s'archive sans attendre la facture de l'étude : `AlertesVente` la signale, et
        // `DossierPolicy::gererFacturation` permet de l'encaisser ensuite.
        // Facture soldée : un dossier clos est un dossier payé. Aucun contrôle n'existait
        // — un dossier avait été clôturé avec 5 195 000 GNF impayés.
        if (! DocumentsVente::concerne($dossier->typeActe?->code) && ! $dossier->estSolde()) {
            // Une proforma ne reçoit aucun paiement (R20) : dire « non soldée » sans dire
            // « émettez-la » laisserait le comptable chercher pourquoi l'encaissement est refusé.
            $proforma = $dossier->factures()->where('statut', \App\Enums\StatutFacture::Proforma)
                ->where('total_chiffres', '>', 0)->exists();

            $erreurs['facturation'] = [sprintf(
                'Facture non soldée : %s GNF restent à encaisser. Un dossier ne peut pas être archivé avec un solde impayé.%s',
                number_format($dossier->soldeRestant(), 0, ',', ' '),
                $proforma ? ' La facture est encore une proforma : émettez-la pour pouvoir l\'encaisser.' : '',
            )];
        }

        if ($erreurs) {
            throw ValidationException::withMessages($erreurs);
        }
    }
}
