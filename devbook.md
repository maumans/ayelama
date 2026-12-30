# Devbook — Ayelema Office Notarial

> Journal de développement vivant. Mis à jour à chaque session. Référence unique pour l'état du projet, les décisions techniques et la roadmap.

---

## Sommaire

1. [Vision produit](#1-vision-produit)
2. [Stack technique](#2-stack-technique)
3. [Architecture & structure](#3-architecture--structure)
4. [Design system](#4-design-system)
5. [État d'avancement](#5-état-davancement)
6. [Modules à développer](#6-modules-à-développer)
7. [Données & modèles](#7-données--modèles)
8. [Décisions techniques](#8-décisions-techniques)
9. [Problèmes connus & solutions](#9-problèmes-connus--solutions)

---

## 1. Vision produit

**Ayelema** est une application web de gestion des actes notariaux pour l'office notarial Ayelema (Guinée). Elle digitalise et fiabilise le cycle de vie complet d'un dossier d'acte.

### Objectifs prioritaires
1. **Piloter** l'ensemble des dossiers en cours (dashboard + file de travail par rôle)
2. **Standardiser le workflow** selon la catégorie d'acte (génération depuis modèles)
3. **Révision obligatoire** ⭐ — grille de contrôle bloquante avant toute signature
4. **Formalités** — suivi des démarches APIP / Impôts / Conservation / CNSS avec délais et taux
5. **Traçabilité** — journal d'activité horodaté sur chaque dossier

### Rôles utilisateurs
| Rôle | Accès & responsabilités |
|------|------------------------|
| **Clerc / Rédacteur** | Ouvre les dossiers, remplit les questionnaires, génère les actes |
| **Réviseur / Responsable** | Valide la grille de contrôle — peut renvoyer en correction |
| **Notaire (Maître)** | Signe les actes après révision validée, supervise, peut aussi créer des dossiers |
| **Formaliste** | Exécute les démarches administratives (dépôts, paiements, retours) |
| **Comptable** | Facturation et encaissements — transversal à tous les dossiers (pas de `comptable_id`) |
| **Administrateur** | Gère utilisateurs, modèles, barèmes, types d'actes |

> ⚠️ **Un utilisateur peut porter plusieurs rôles** depuis le 2026-07-06 : table `role_user` (modèle `UserRole`), colonne `users.role` **supprimée**. Utiliser `$user->hasRole()` / `hasAnyRole()` / `User::withRole()`, jamais `$user->role`.

### Workflow central (7 étapes séquentielles)
```
Initialisation → Édition actes → Certification ⭐ → Signature → Formalités → Expédition → Archivé
```
Chaque étape est bloquante : impossible de passer à la suivante sans valider la précédente.
`EtapeDossier` est la source de vérité (`initialisation`, `edition`, `revision`, `signature`, `formalites`, `expedition`, `cloture`) — son `ordre()` pilote le stepper, `suivante()`/`precedente()` les transitions.

**Ce que porte chaque étape** (les deux premières ont été séparées le 2026-08-04) :

| Étape | Métier | Prérequis pour en sortir |
|---|---|---|
| **Initialisation** | Constituer le dossier : questionnaire, personnes et leurs pièces d'identité, **accord signé du client** | objet, notaire, certificateur, toutes les pièces fournies, accord signé (`verifierInitialisation()`) |
| **Édition actes** | Produire et corriger les actes, générés à l'entrée depuis les `ModeleActe` | au moins un acte produit (`verifierEdition()`) |
| Certification ⭐ | Grille de contrôle bloquante | révision validée |
| Signature | Constater les deux dates de signature | les deux dates renseignées |
| Formalités | Démarches auprès des organismes | tout retour reçu |
| Expédition | Lettres de transmission | inventaire de clôture entièrement vérifié |
| Archivé | — | étape terminale, dossier **figé** ([décision #37](#8-décisions-techniques)). Renommé depuis « Clôturé » le 2026-09-28 pour ne plus entrer en collision avec la « clôture de liquidation » — la valeur en base reste `cloture`. L'onglet du dossier a suivi le 2026-11-17 : « Clôture » devient « Archivage » (`ClotureTab.jsx`, valeur `cloture` conservée pour les liens `?tab=cloture`) |

> ⚠️ **Changement du 2026-07-03** : les étapes séparées « Signature client » et « Signature notaire » ont été supprimées. La migration `2026_07_03_184712_migrate_signature_etapes_to_formalites` bascule tout dossier qui s'y trouvait vers `formalites` (pas de rollback possible — voir [décision #19](#8-décisions-techniques)).

> ⚠️ **Réintroduction du 2026-08-04** : l'étape `Initialisation` **existe à nouveau**, en tête du workflow. Elle avait été supprimée, la création déposant directement en `Édition` — mais `verifierEdition()` y cumulait alors deux métiers, et les actes étaient générés dès la création, donc sur un questionnaire que le client n'avait pas encore validé. Le libellé de l'étape `revision` reste « Certification des actes » côté UI alors que la valeur en base est `revision` (les modèles/tables gardent le nom `Revision`).

---

## 2. Stack technique

| Couche | Technologie | Version |
|--------|-------------|---------|
| Backend | Laravel | ^13.8 |
| Auth | Laravel Breeze | ^2.4 |
| Bridge SPA | Inertia.js | ^2.0 |
| Frontend | React | ^18.2 |
| Build | Vite | ^8.0 (rolldown) |
| CSS | Tailwind CSS | ^3.2 |
| Composants | shadcn/ui (manuel) | — |
| Animations | Framer Motion | ^12.x |
| Icônes | lucide-react | — |
| UI primitifs | Radix UI | — |
| Utilitaires CSS | clsx + tailwind-merge + cva | — |
| API HTTP | Axios | — |
| Génération .docx | phpoffice/phpword | ^1.3 |

### Dépendances installées (npm)
```
framer-motion, lucide-react, clsx, tailwind-merge, class-variance-authority,
@radix-ui/react-{dialog, dropdown-menu, tabs, tooltip, checkbox, progress,
select, separator, avatar, label, slot, popover}, axios
```

### Dépendances installées (composer)
```
phpoffice/phpword — génération / remplissage de fichiers .docx (TemplateProcessor)
```

> ⚠️ **Windows** : Vite 8 (rolldown) nécessite `@rolldown/binding-win32-x64-msvc@1.1.2`
> installé manuellement — déjà fait dans ce projet.

> ⚠️ **Windows** : `php artisan pail` nécessite l'extension `pcntl` absente sur Windows.
> Supprimé du script `composer run dev` — utiliser `composer run dev` directement.

---

## 3. Architecture & structure

```
resources/js/
├── app.jsx                         # Entrée Inertia
├── bootstrap.js                    # Axios global
├── lib/
│   ├── utils.js                    # cn() = clsx + tailwind-merge
│   ├── dates.js                    # (2026-09-09) **le contrat des deux formats** : JJ/MM/AAAA dans
│   │                               #   donnees, ISO dans les colonnes castées. frDateToISO(),
│   │                               #   isoDateToFR() (tolère l horodatage de l API), isoDateSeule()
│   ├── coherenceDates.js           # (2026-09-10) incoherencesTriplet(), incoherencePassee(),
│   │                               #   incoherenceOrdre() — accepte les deux formats, partagé par la
│   │                               #   fiche client et les questionnaires
│   ├── referentielLieux.js        # (2026-09-10) le référentiel des lieux, chargé UNE fois et
│   │                               #   partagé : une promesse au niveau du module. La cascade
│   │                               #   interrogeait le serveur par champ (jusqu'à 18 requêtes par
│   │                               #   formulaire) — c'était la latence ressentie, pas le volume
│   │                               #   (16,5 Ko / 3,1 Ko gzip pour 447 lieux)
│   └── blocantsEtape.js            # (2026-08-12) Ce qui manque pour avancer — énuméré, jamais
│                                   #   résumé en un booléen. blocantsEtape(), blocantsParSection(),
│                                   #   compterParSection(), motifsParChamp(), allerAuBlocant().
│                                   #   Porte aussi la cohérence des dates et le cas « référentiel
│                                   #   vide » (2026-09-10). Employé par Create **et** le modal de Show
│                                   #   ⚠️ passe par groupFieldsBySection : seul le 1er champ d une
│                                   #      section porte `section`, les autres l héritent
├── data/
│   └── questionnaires.js           # Config partagée : QUESTIONNAIRES + TYPE_ACTE_CODE_MAP,
│                                   #   TRIPLETS_GEO (cascade des lieux), PAIRES_DATES et
│                                   #   CONTRAINTES_DATES (2026-09-10), REGIMES/SITUATIONS_MATRIMONIAUX
│                                   #   ⚠️ ces constantes sont déclarées **avant** les schémas qui les
│                                   #      consomment — sinon zone morte temporelle, page blanche
├── Components/                     # (capital C — Windows insensible à la casse)
│   ├── Questionnaire/
│   │   └── ChampQuestionnaire.jsx   # (2026-09-10) **moteur unique** de rendu d un champ, pour les
│   │                               #   TROIS écrans : Dossiers/Create, le modal de Dossiers/Show et
│   │                               #   Intake/Show. Le rendu était recopié 3 fois et 4 comportements
│   │                               #   n avaient été faits que d un côté (checkbox_group, cascade géo,
│   │                               #   readonly, cohérence des dates). classesChamp() pour la mise en
│   │                               #   page ; repeatable et checkbox_group restés **délégués**
│   │                               #   (câblage propre à chaque écran)
│   │                               #   ⚠️ PariteRenduQuestionnaireTest interdit qu un écran redéclare
│   │                               #      un field.type === — c est la règle qui manquait
│   ├── GlobalSearch.jsx            # Palette ⌘K (fetch JSON /search)
│   ├── PasswordRequirements.jsx    # Checklist live (12 car., maj/min, chiffre, spécial) — Register/Reset/Profil/Utilisateurs
│   ├── NotificationDropdown.jsx    # Vraie liste de notifications (remplace l'ancien Tooltip de la cloche)
│   └── ui/                         # Composants shadcn/ui adaptés
│       ├── button.jsx              # Variantes: default, seal, outline, ghost, success, warning, destructive
│       ├── badge.jsx
│       ├── card.jsx
│       ├── avatar.jsx
│       ├── input.jsx
│       ├── label.jsx
│       ├── select.jsx
│       ├── checkbox.jsx
│       ├── dialog.jsx
│       ├── dropdown-menu.jsx
│       ├── tabs.jsx
│       ├── tooltip.jsx
│       ├── progress.jsx
│       ├── separator.jsx
│       └── switch.jsx
├── Layouts/
│   └── AppLayout.jsx               # Layout global (sidebar + topbar, collapse, mobile, NotificationDropdown)
├── hooks/
│   └── useRealtimeNotifications.js # Écoute Echo/Pusher (canal privé App.Models.User.{id}) → badge + notif navigateur
└── Pages/
    ├── Dashboard.jsx               # KPIs réels, file d'attente, alertes, activité, catégories
    ├── Welcome.jsx
    ├── Auth/                       # Login, Register, etc. (Breeze) + VerifyOtp.jsx (challenge 2FA)
    ├── Profile/                    # Profil utilisateur (Breeze) + Partials/TrustedDevicesForm.jsx (appareils de confiance)
    ├── Dossiers/
    │   ├── Index.jsx               # Liste paginée, recherche, filtres étape/catégorie
    │   ├── Show.jsx                # Fiche dossier (stepper + onglets contextuels + dialog Historique + 2 modals édition)
    │   ├── Create.jsx               # Wizard 4 étapes → POST /dossiers (questionnaire sectionné)
    │   └── Revision.jsx            # Grille de contrôle → PUT /dossiers/{ref}/revision
    ├── Revisions/
    │   └── Index.jsx               # File révisions en attente
    ├── Formalites/
    │   └── Index.jsx               # Cartes accordéon par dossier, actions PATCH
    ├── Repertoire/
    │   └── Index.jsx               # Répertoire parties/clients avec filtres
    ├── Modeles/
    │   └── Index.jsx               # CRUD modèles .docx — upload, activer/désactiver, générer
    ├── Courriers/
    │   └── Index.jsx               # CRUD complet — KPIs, répartition par type, recherche, modal ModalCourrier
    └── Parametres/
        ├── Index.jsx               # Dashboard admin
        ├── Utilisateurs.jsx        # CRUD utilisateurs + modal création
        ├── TypesActes.jsx          # Liste types d'actes + toggle actif
        └── Baremes.jsx             # CRUD complet — accordéon par type d'acte, légende organismes, toggle actif
```

```
app/
├── Enums/
│   ├── RoleUtilisateur.php         # clerc, reviseur, notaire, formaliste, administrateur
│   ├── EtapeDossier.php            # 6 étapes (initialisation, edition, revision, formalites, expedition, cloture) + label(), suivante(), precedente(), ordre(), ordered()
│   ├── CategorieActe.php           # societe, vente, hypotheque, bail, donation, succession, procuration, courrier
│   ├── StatutRevision.php          # en_attente, en_cours, valide, renvoye
│   └── StatutFormalite.php         # a_deposer, depose, en_attente, retour_recu, rejete
│                                   #   ⚠️ `cloture` supprimé : `retour_recu` est l'état TERMINAL.
│                                   #   estTerminee() (match exhaustif), exigeCorrection(),
│                                   #   valeursTerminees() — voir décision #35
├── Models/
│   ├── User.php                    # role (cast enum), initiales, actif
│   ├── Dossier.php                 # SoftDeletes, scopes: enCours(), enRevision(), echeanceUrgente()
│   ├── TypeActe.php                # categorie cast CategorieActe::class, grilleActive(), scopeActif()
│   ├── Revision.php                # estValidable(), valider(), renvoyer()
│   ├── RevisionPoint.php           # point_id (string), etat, commentaire
│   ├── RevisionGrille.php          # groupes() → array par groupe
│   ├── Formalite.php               # estUrgente(), estDepassee(), heuresRestantes(), labelOrganisme(), calculerMontant() (mécanisme séparé de Bareme, non unifié) ; pieces() → DocumentFichier polymorphe
│   ├── Questionnaire.php           # donnees (json)
│   ├── DocumentFichier.php         # (ajouté 2026-07-24) polymorphe Dossier|Formalite|Partie|Societe —
│   │                               #   nouvelleVersion(), restaurerVersion(), dossierGouvernant(),
│   │                               #   sujetAutorisation()/estPieceDeRegistre() (2026-08-11) —
│   │                               #   remplace Document + FormalitePiece
│   │                               #   ⚠️ `Societe` est le seul rattachement SANS dossier gouvernant
│   ├── DocumentVersion.php         # (ajouté 2026-07-24) historique des versions d'un DocumentFichier
│   ├── Partie.php                  # initiales (accessor), client_id nullable → Client ; pieces() → DocumentFichier polymorphe
│   │                               #   + (2026-08-03) donnees_prefixe/bloc/index : emplacement dans le questionnaire,
│   │                               #   estProjetable(), scopeProjetables() — voir décision #33
│   ├── JournalActivite.php         # enregistrer() static
│   ├── ModeleActe.php
│   ├── Facture.php
│   ├── LigneFacture.php            # $table = 'lignes_factures' (explicite)
│   ├── DossierBrouillon.php        # (2026-08-03) saisie inachevée de l'assistant (etat json + pièces sur
│   │                               #   le disque privé) — pas un Dossier, voir décision #34
│   ├── Client.php                  # personne physique|morale réutilisable, hasMany(Partie), estPersonnePhysique(), nomComplet()
│   │                               #   Source de vérité de l'identité depuis le 2026-08-03 (décision #33) —
│   │                               #   `donnees` du questionnaire n'en est qu'une projection dérivée
│   ├── Societe.php                 # **Registre réutilisable** depuis le 2026-08-11 — source de vérité de la
│   │                               #   personne morale, symétrique de Client pour les personnes physiques.
│   │                               #   depuisQuestionnaire()/versQuestionnaire() (les 2 sens du mapping soc.*),
│   │                               #   normaliserDenomination() (partagée avec la règle 4), associesConnus(),
│   │                               #   formeEnum()/formeLabel() (délègue à FormeSociete), scopeRecherche()
│   │                               #   + (2026-08-11) piecesConstitutives() (morphMany DocumentFichier),
│   │                               #     PIECES_CONSTITUTIVES, exigePiecesConstitutives() (= dossier_id null),
│   │                               #     piecesConstitutivesChecklist(), gabaritStatutsDocx()
│   │                               #   + (2026-08-12) gerantActuel() : direction['gerant'] puis repli sur
│   │                               #     les parties du dossier d'origine (ROLES_DIRECTION couvre les
│   │                               #     9 formes : gerant/president/pca/dg/administrateur/associe_unique)
│   │                               #   ⚠️ dossier() = dossier de CONSTITUTION ; Dossier::societe() est l'autre sens
│   ├── BienImmobilier.php          # belongsTo(Dossier), champs vente ET champs bail dans la même table, loyerTotalBail()
│   ├── Banque.php                  # belongsTo(Dossier) — bloc hypothèque/crédit
│   ├── Bareme.php                  # belongsTo(TypeActe), scope actif(), calculerMontant(valeurActe) — taux% ou montant_fixe
│   ├── Courrier.php                # reference, dossier(), redacteur()→User, scopes brouillon()/envoye(), typeLabel()
│   ├── Setting.php                 # clé/valeur (PK string 'key'), get/set/setMany/all statiques
│   ├── UserOtpCode.php             # code OTP (hash sha256), attempts, expires_at, consumed_at — table dédiée éphémère
│   └── UserTrustedDevice.php       # appareil de confiance (30j), token_hash, scope actif() — révocable depuis le profil
├── Policies/
│   ├── DossierPolicy.php           # viewAny, view, create, update, reassigner, delete, avancer, reviser,
│   │                               #   genererDocuments, gererPieces (2026-08-11 : Initialisation+Édition,
│   │                               #     dépôt des pièces des personnes — genererDocuments excluait l'étape
│   │                               #     qui les exige), modifierQuestionnaire, enregistrerSignatures,
│   │                               #   gererFormalites, gererFacturation, cloturerDocuments, genererCourriers
│   │                               #   ⚠️ Ordre d'évaluation : gel → étape → rôle → assignation (décision #38)
│   │                               #   estFige() : un dossier clôturé n'accepte plus rien (décision #37)
│   ├── RevisionPolicy.php          # view, update, valider, renvoyer — modèle du bon ordre
│   ├── CourrierPolicy.php          # create, view, update, delete — cloisonne par assignation au dossier
│   ├── ClientPolicy.php            # (2026-08-04) viewAny, view, create, update — création/modification
│   │                               #   réservées aux rôles pouvant ouvrir un dossier : `update` régénère
│   │                               #   les actes de tous les dossiers liés (décision #33)
│   ├── SocietePolicy.php           # (2026-08-11) viewAny, view, create, update — même raisonnement que
│   │                               #   ClientPolicy : restriction par RÔLE et non par dossier (une société est
│   │                               #   liée aux dossiers de plusieurs clercs). Pas de delete
│   └── DemandePolicy.php           # viewAny, view, create, update
├── Services/
│   ├── NotificationService.php     # (2026-08-03) routage unique : destinataires(), pool(), envoyer(), notifierRoles()
│   ├── ClientProjectionService.php # (2026-08-03) projette l'identité des fiches Client dans questionnaires.donnees
│   │                               #   reprojeter(), reprojeterDossiersDuClient(), regenererDocumentsNonVerrouilles()
│   ├── SocieteMutationService.php  # (2026-08-11) applique une modification statutaire à la fiche du registre
│   │                               #   (siège, capital, parts, objet, gérance) — appelé à l'entrée en Expédition,
│   │                               #   quand les retours de formalités RCCM rendent la modification opposable.
│   │                               #   Un JournalActivite par application, détaillant chaque champ modifié
│   ├── CoherenceDonneesService.php  # (2026-09-10) cohérence des dates de questionnaire côté serveur
│   │                               #   — donnees n était validé que dans sa forme (array). Descend dans
│   │                               #   les blocs répétables, lit explicitement d/m/Y (Carbon::parse y est
│   │                               #   proscrit). Miroir de PAIRES_DATES/CONTRAINTES_DATES (JS),
│   │                               #   verrouillé par un test de parité. Ne vaut PAS pour les brouillons
│   ├── DossierStepService.php      # avancer(), reculer(), verifierPrerequis() — adapté aux 6 étapes
│   ├── ActesGeneratorService.php   # genererDocument() — PhpWord TemplateProcessor, moteur générique clé/valeur (gère déjà bien./bq./bail. sans code dédié)
│   ├── FacturationService.php      # genererFacture(), simuler() — génère Facture+LigneFacture depuis les Bareme actifs du type d'acte, deduireAssiette()
│   ├── NombreEnLettres.php         # convertir(float, devise) → majuscules FR (milliers, millions, milliards)
│   └── TwoFactorAuthenticationService.php  # generateAndSend(), verify(), resend(), rememberDevice(), isDeviceTrusted()
├── Console/Commands/
│   ├── ImporterLieux.php           # (2026-09-10) ayelema:lieux-importer — aligne le référentiel sur
│   │                               #   le découpage réel (39 préfectures, 353 communes, Conakry à 13
│   │                               #   depuis la loi L2024/003). Dry-run par défaut ; complète sans
│   │                               #   jamais réécrire un lieu saisi par l'étude.
│   ├── AlignerQuartiersConakry.php # (2026-11-25) ayelema:lieux-conakry — les 13 communes de Conakry
│   │                               #   et leurs 183 quartiers (database/data/quartiers-conakry-2024.json).
│   │                               #   Dry-run par défaut ; n'ajoute que, sauf --desactiver-obsoletes.
│   │                               #   Données : database/data/lieux-guinee.json (versionné, non
│   │                               #   téléchargé à l'exécution) + generer-lieux.py pour le régénérer
│   ├── AlerterEcheances.php        # ayelema:alerter-echeances — hourly, anti-doublon 12h
│   ├── AlerterFormalites.php       # ayelema:alerter-formalites — hourly, même logique anti-doublon
│   ├── NotificationsDiagnostic.php # (2026-08-03) ayelema:notifications-diagnostic [--mail=adresse]
│   │                               #   transport, queue/scheduler, destinataires à risque, test SMTP réel
│   ├── BackfillSocietes.php        # (2026-08-11) ayelema:societes-backfill [--appliquer]
│   │                               #   dry-run par défaut — crée les fiches du registre depuis les
│   │                               #   questionnaires existants ; les doublons de dénomination sont
│   │                               #   signalés, JAMAIS fusionnés
│   └── PurgerBrouillons.php        # (2026-08-03) ayelema:brouillons-purger [--jours=60] [--supprimer]
│                                   #   dry-run par défaut — voir décision #34
├── Http/
│   ├── Controllers/
│   │   ├── DashboardController.php
│   │   ├── DossierController.php   # index, create, store, show, update, destroy, avancer, updateQuestionnaire
│   │   ├── RevisionController.php  # index, show, update, valider, renvoyer
│   │   ├── FormaliteController.php # index, store, update
│   │   ├── ModeleActeController.php# index, store, update, destroy — upload .docx avec storeAs()
│   │   ├── DocumentController.php  # download, preview, versions, restaurerVersion — opère sur DocumentFichier (module GED unifié)
│   │   ├── SearchController.php    # index → JSON {results:[]}
│   │   ├── RepertoireController.php# index, autocomplete → JSON
│   │   ├── CourrierController.php  # index (filtres/stats/recherche), store, update (gère envoye_at), destroy
│   │   ├── ParametresController.php# index, utilisateurs, storeUtilisateur, updateUtilisateur, typesActes, updateTypeActe, baremes, storeBareme, updateBareme, destroyBareme, securite, updateSecurite
│   │   ├── NotificationController.php # index, markAsRead, markAllAsRead — vraie liste (table notifications), pas seulement les compteurs
│   │   ├── ProfileController.php   # edit/update/destroy + revokeTrustedDevice (appareils de confiance)
│   │   └── Auth/
│   │       ├── AuthenticatedSessionController.php  # store() : login différé si otp_enabled + appareil non fiable
│   │       └── TwoFactorChallengeController.php    # create/store/resend — challenge OTP (routes guest, session non authentifiée)
│   ├── Middleware/
│   │   ├── HandleInertiaRequests.php  # partage auth.user.can, notifications (dont unreadNotificationsCount)
│   │   └── RoleMiddleware.php         # alias 'role:' dans bootstrap/app.php
│   └── Requests/
│       ├── StoreDossierRequest.php    # authorize via DossierPolicy::create
│       ├── UpdateDossierRequest.php   # objet, valeur, echeance, notaire_id, reviseur_id, formaliste_id
│       └── Auth/LoginRequest.php      # authenticate() : Auth::validate() (ne connecte pas), retourne le User pour le flux OTP
└── Notifications/
    ├── Concerns/CanauxNotification.php      # (2026-08-03) trait partagé : via() database+broadcast+mail conditionnel
    │                                        #   + toBroadcast() en onConnection('sync') — voir décision #31
    ├── EcheanceDossierNotification.php      # déclenchée par AlerterEcheances (échéance < 72h)
    ├── FormaliteUrgenteNotification.php     # déclenchée par AlerterFormalites (formalité urgente/dépassée)
    ├── RevisionEnAttenteNotification.php    # certificateur seul (plus les 4 ayants droit)
    ├── CertificationValideeNotification.php # (2026-08-03) notaire + rédacteur
    ├── SignatureClientEnAttenteNotification.php # notaire (repli pool Notaire)
    ├── FormalitesAFaireNotification.php     # (2026-08-03) formaliste — entrée en étape Formalités
    ├── DossierRenvoyeNotification.php       # (2026-08-03) rédacteur, avec le motif du renvoi
    ├── DossierAssigneNotification.php       # (2026-08-03) nouvel assigné (certificateur/notaire/formaliste)
    ├── NouvelleDemandeNotification.php      # pool Notaire + auteur du lien d'intake
    ├── DemandeConvertieNotification.php     # auteur de la demande
    └── TwoFactorCodeNotification.php        # mail seul, n'utilise pas le trait (voir décision #28)
```

> ⚠️ **Aucune notification n'est `ShouldQueue`** — `database` et `broadcast` partent en synchrone, `mail` aussi. Voir décisions #28 et #31.
> `SignatureNotaireEnAttenteNotification` a été **supprimée** le 2026-08-03 : elle n'était jamais envoyée (code mort depuis la fusion en une étape `Signature` unique).

```
routes/web.php                      # Toutes les routes Inertia + actions workflow
routes/auth.php                     # Breeze + routes two-factor.challenge/verify/resend (login différé OTP)
routes/channels.php                 # Broadcast::channel('App.Models.User.{id}', ...) — canal privé Pusher
routes/console.php                  # Scheduler hourly : ayelema:alerter-echeances, ayelema:alerter-formalites
database/
├── migrations/                     # 13 migrations (toutes les tables)
└── seeders/
    ├── UserSeeder.php              # 5 utilisateurs (1 par rôle + admin)
    ├── TypeActeSeeder.php          # 19 types d'actes répartis en 8 catégories
    ├── DossierSeeder.php           # 5 dossiers réalistes à différentes étapes
    ├── ModeleActeSeeder.php
    └── BaremeSeeder.php            # Barèmes par défaut (APIP, Impôts, Conservation, CNSS, Notaire…)
dictionnaire_balises.md                            # Référence des variables ${...} des modèles .docx (à recouper avec le dictionnaire ci-dessous, plus large)
Analyse_et_Prompt_Generation_Modeles_Ayelema.md    # (ajouté 2026-07-06) Analyse des 47 modèles Word reçus + dictionnaire de blocs
                                                    # réutilisables (pp./pm./soc./bien./bq./bail./cr./fac.) + plan d'implémentation. Voir §6 ci-dessous.
Documents reçus/                                   # (ajouté 2026-07-06) 64 fichiers modèles réels (.docx/.doc/.xls/.pdf) répartis en 9 sous-dossiers
                                                    # (SARL, SARLU, SAS, SASU, vente avec/sans TF, baux, courriers, questionnaires PDF).
                                                    # ⚠️ Un seul fichier normalisé avec balises ${...} (STATUTS_SARLU_balises.docx) — les 63 autres
                                                    # sont encore bruts (pointillés/MAJUSCULES), non exploitables tels quels par ActesGeneratorService.
```

---

## 4. Design system

### Palette de couleurs (tokens Tailwind)
| Token | Valeur | Usage |
|-------|--------|-------|
| `ink` | `#15263F` | Navigation, en-têtes, bouton primaire |
| `ink-medium` | `#1F3A5F` | Hover sidebar, surfaces secondaires |
| `ink-light` | `#2C4A75` | Variante claire |
| `seal` | `#B0863C` | Accent or — étape active, focus, badge validé |
| `seal-hover` | `#9A7331` | Hover accent |
| `seal-light` | `#F5EDD8` | Fond accent pâle |
| `app-bg` | `#FBFAF7` | Fond application (blanc cassé chaud) |
| `success` | `#15803D` / bg `#F0FDF4` / text `#166534` | Validé, conforme |
| `warning` | `#B45309` / bg `#FFFBEB` / text `#92400E` | Attention, échéance proche |
| `danger` | `#B91C1C` / bg `#FEF2F2` / text `#991B1B` | Rejet, dépassé, non conforme |

### Classes CSS custom (`resources/css/app.css`)
- `.font-ref` — monospace discret pour références dossiers, montants, CNI
- `.table-notarial` — table dense notariale (th/td/hover)
- `.badge-step-active/done/pending` — badges d'étapes workflow

### Typographie
- **Titres** : `font-serif` → Source Serif 4
- **Interface** : `font-sans` → Inter
- **Données** : `font-ref` → Geist Mono

### Tailles de texte custom
`text-display-lg`, `text-display`, `text-heading`, `text-subheading` (définies dans tailwind.config.js)

### Composants clés
- **Button** : variantes `seal`, `warning`, `success`, `destructive`, sizes `sm/lg/xl/icon/icon-sm`
- **Stepper** : workflow 6 étapes — fait (✓ vert) / courant (or) / futur (gris)
- **WorkflowStepper** : composant inline dans `Dossiers/Show.jsx`
- **Animations** : Framer Motion — fade+slide 6-8px, stagger 0.04-0.08s sur les listes

---

## 5. État d'avancement

### ✅ Complété — Infrastructure

- [x] Configuration Tailwind avec design tokens complets
- [x] Variables CSS (`app.css`) + classes custom (`font-ref`, `table-notarial`)
- [x] Polices Google Fonts (Inter + Source Serif 4)
- [x] 15 composants shadcn/ui (button, badge, card, avatar, input, label, select, checkbox, dialog, dropdown-menu, tabs, tooltip, progress, separator, switch)
- [x] `AppLayout` — sidebar collapsible + topbar + mobile overlay + GlobalSearch ⌘K
- [x] `GlobalSearch.jsx` — palette ⌘K, debounce 250ms, navigation clavier ↑↓↵
- [x] Routes `web.php` entièrement câblées

### ✅ Complété — Module 1 : DB & Modèles

- [x] 13 migrations (users, dossiers, types_actes, questionnaires, documents, revision_grilles, revisions, revision_points, formalites, formalite_pieces, parties, journal_activites, modeles_actes)
- [x] 5 Enums PHP (RoleUtilisateur, EtapeDossier, CategorieActe, StatutRevision, StatutFormalite)
- [x] 15 modèles Eloquent avec relations complètes et casts (+ Facture, LigneFacture)
- [x] 3 Seeders (5 utilisateurs, 19 types d'actes, 5 dossiers réalistes)

### ✅ Complété — Module 2 : Rôles & Permissions

- [x] `RoleMiddleware` (alias `role:` dans bootstrap/app.php)
- [x] `DossierPolicy` — 8 méthodes (viewAny, view, create, update, delete, avancer, reviser, gererFormalites)
- [x] `RevisionPolicy` — 4 méthodes (view, update, valider, renvoyer)
- [x] `HandleInertiaRequests` — partage `auth.user.can` + badges notifications
- [x] Navigation sidebar filtrée par rôle (revisions/formalites cachés si pas le bon rôle)

### ✅ Complété — Module 3 : Controllers + CRUD + Workflow

- [x] `DossierController` (index, create, store, show, update, destroy, avancer, **updateQuestionnaire**)
- [x] `RevisionController` (index, show, update, valider, renvoyer)
- [x] `FormaliteController` (index, store, update)
- [x] `DashboardController` (stats, file d'attente, alertes, activité, répartition catégories)
- [x] `DossierStepService` (avancer avec prérequis, reculer)
- [x] `StoreDossierRequest` / `UpdateDossierRequest` (objet, valeur, echéance, notaire_id, reviseur_id, formaliste_id)
- [x] Génération automatique référence format `{PREFIXE}-{ANNÉE}-{XXXX}`
- [x] Création automatique `Revision` quand dossier passe en étape Révision

### ✅ Complété — Module 4 : Génération de documents

- [x] `phpoffice/phpword` installé — `TemplateProcessor` pour remplissage de variables `${...}` dans `.docx`
- [x] `ActesGeneratorService::genererDocument()` — génère un `.docx` depuis un modèle ou un placeholder si modèle absent
- [x] Variables automatiques remplies : `${office.*}`, `${dossier.reference}`, `${dossier.objet}`, `${date_acte_jma}`, `${annee_lettres}`, `${date_acte_lettres}`
- [x] Variables questionnaire remplies automatiquement depuis `donnees` JSON — tous les préfixes `soc.*`, `pp.*`, `ger.*`, etc.
- [x] Auto-génération `*_lettres` depuis `*_chiffres` via `NombreEnLettres::convertir()`
- [x] `NombreEnLettres` service — conversion montants en lettres FR majuscules (jusqu'aux milliards, Francs Guinéens par défaut)
- [x] `datEnLettres()` — date en lettres notariale : "PREMIER JUILLET DEUX MILLE VINGT-SIX" (jour 1 = "PREMIER", pas "UN")
- [x] `ModeleActeController` — CRUD complet, upload `.docx` avec `storeAs()` dans `storage/app/private/modeles/`
- [x] `DocumentController` — téléchargement et prévisualisation avec extension `.docx` correcte
- [x] `Modeles/Index.jsx` — page fonctionnelle (upload, liste, activer/désactiver, générer par dossier)
- [x] `dictionnaire_balises.md` — référence complète de toutes les variables `${...}` utilisables dans les modèles
- [x] Fichier partagé `resources/js/data/questionnaires.js` — `QUESTIONNAIRES` (config champs) + `TYPE_ACTE_CODE_MAP` (code DB → clé questionnaire)

### ✅ Complété — Module 4b : Édition dossier

- [x] `ModalEditDossier` dans `Show.jsx` — modifier objet, valeur, échéance, notaire, réviseur, formaliste
- [x] `ModalEditQuestionnaire` dans `Show.jsx` — modifier tous les champs du questionnaire par sections
- [x] `InformationsTab` — affichage questionnaire groupé par sections avec labels lisibles, valeurs vides masquées
- [x] Route `PATCH /dossiers/{ref}/questionnaire` → `DossierController::updateQuestionnaire()`
- [x] `useEffect` sur `open` pour reset des formulaires modals à l'ouverture
- [x] `reviseurs`, `formalistes`, `notaires` passés en props Inertia sur `DossierController::show()`

### ✅ Complété — Pages connectées aux vraies données

- [x] **Dashboard** — stats réelles (enCours, enRevision, echeancesProches, formalitesUrgentes), file d'attente, alertes urgentes, activité récente, répartition par catégorie
- [x] **Dossiers/Index** — liste paginée (25/page), recherche texte, filtres étape + catégorie, pagination avec `prev_page_url` / `next_page_url`
- [x] **Dossiers/Show** — en-tête dossier, stepper workflow, onglets contextuels (informations, documents, révision, formalités, expédition, facturation) tous avec données réelles ; l'onglet "Parties" a été fusionné dans "Informations" (gestion des personnes désormais inline) et l'ancien onglet "Journal" a été renommé **Historique**, sorti de la barre d'onglets et déplacé dans un dialog dédié (bouton, pas onglet) ; les onglets propres à une étape non encore atteinte sont estompés (`opacity-40`) plutôt que masqués — jamais rendus inaccessibles, juste visuellement désaccentués (voir [décision #29](#8-décisions-techniques)) ; panneau latéral droit, 2 modals d'édition (dossier + questionnaire)
- [x] **Dossiers/Create** — wizard 4 étapes, `findTypeActeId()` pour mapper vers la DB, `router.post('/dossiers', {...})`, champs objet + notaire + réviseur + formaliste, questionnaire affiché par sections (Société / Associé unique / Gérant)
- [x] **Dossiers/Revision** — grille de contrôle, sauvegarde partielle (`PUT`), valider (`POST`), renvoyer avec motif (`POST`), dialog de confirmation, DEFAULT_GROUPES si pas de grille en DB
- [x] **Formalites/Index** — groupé par dossier, `PATCH` pour marquer déposé/retour reçu/toggle pièce
- [x] **Revisions/Index** — file révisions en attente avec liens directs
- [x] **Modeles/Index** — CRUD modèles .docx, upload, activation, génération de documents par dossier
- [x] **Courriers/Index** — placeholder (module futur)
- [x] **Parametres/Baremes** — placeholder (module 6 à venir)
- [x] **Parametres/Index, Utilisateurs, TypesActes** — fonctionnel (admin only)
- [x] **Repertoire/Index** — grille parties, recherche, filtres

### ✅ Complété — Module 7 : Recherche globale ⌘K

- [x] `SearchController` — recherche dossiers + parties, JSON `{results:[]}`
- [x] `GlobalSearch.jsx` — palette React avec AbortController (annule requêtes obsolètes)
- [x] Intégré dans AppLayout, déclenché par bouton topbar ou ⌘K/Ctrl+K

### ✅ Complété — Module 8 : Notifications & Alertes (email + temps réel + push)

- [x] 10 notifications métier (voir l'arborescence §3) — canal `mail` (conditionné à `notifications_email`) + `broadcast` (temps réel) + `database` (historique), via le trait partagé `CanauxNotification`. **Aucune n'est `ShouldQueue`** (voir décisions #28 et #31)
- [x] `AlerterEcheances` + `AlerterFormalites` (Artisan commands, hourly, anti-doublon 12h)
- [x] Planificateur hourly dans `routes/console.php`
- [x] Temps réel via **Pusher** (Channels) — `routes/channels.php` (canal privé `App.Models.User.{id}`), `laravel-echo`/`pusher-js` initialisés dans `resources/js/bootstrap.js`, écoute dans `resources/js/hooks/useRealtimeNotifications.js` (badge instantané + notification navigateur native si permission accordée — voir [décision #27](#8-décisions-techniques) pour les limites de ce mécanisme)
- [x] `NotificationController` (index/markAsRead/markAllAsRead) + `NotificationDropdown.jsx` — vraie liste déroulante avec marquage lu, remplace l'ancien `Tooltip` statique dans `AppLayout.jsx`
- [x] Compteurs urgentes/révision + `unreadNotificationsCount` dans topbar via `HandleInertiaRequests`
- [x] SMTP configuré (Hostinger) et clés Pusher renseignées dans `.env` (non placeholders)

### ✅ Complété — Rendre visibles les conditions bloquantes (2026-08-03)

Signalé en usage réel : « la section Accord client passe inaperçue tout en bas, pourtant elle est nécessaire pour aller à l'étape suivante ». Symptôme du même fond que l'audit ci-dessous : une condition bloquante était appliquée par le serveur sans que l'interface la mette en avant.

- [x] `resources/js/Components/Dossiers/AccordClientCard.jsx` — extrait d'`InformationsTab` (qui portait son état local alors que rien d'autre dans l'onglet ne s'en sert) et placé **en tête de l'onglet Informations**, avant la fiche dossier. En dernière position, l'étape se découvrait en scrollant
- [x] La carte est **autonome** : elle offre les deux actions de la boucle (« Imprimer la fiche » + « Téléverser l'accord signé »), pour ne pas obliger à redescendre jusqu'à la carte Fiche dossier. Les repères de position (« ci-dessus »/« ci-dessous ») ont été retirés du message en conséquence
- [x] **Traitement visuel selon l'état** : en attente → anneau ambré, icône d'alerte et mention « Requis pour passer à la certification » ; reçu → carte discrète. Une action faite n'a plus à occuper l'attention
- [x] Message d'attente réécrit en instruction actionnable (imprimer → faire signer → téléverser) plutôt qu'en constat
- [x] **Les blocages de l'en-tête sont devenus cliquables.** `getStepBlockers()` renvoie désormais `{ texte, tab?, ancre? }` au lieu de chaînes : cliquer « L'accord signé du client n'a pas été téléversé » bascule sur l'onglet Informations et fait défiler jusqu'à la carte. Idem pour les pièces des parties, la certification, les signatures, les documents et courriers obligatoires. Les erreurs serveur (chaînes brutes) sont normalisées au même format pour n'avoir qu'un seul rendu
- [x] Ancres DOM partagées `ANCRE_ACCORD_CLIENT` / `ANCRE_PIECES_PARTIES`, et `?focus=accord` sur le même principe que `?focus=pieces`. ⚠️ **Les deux défilements automatiques ont été retirés le 2026-10-05** (voir décision 77) : les ancres restent, c'est par elles que `allerAuBlocage()` navigue au clic. `?focus=accord` n'avait d'ailleurs **aucun émetteur** — un gestionnaire qui attendait un paramètre que rien ne produisait

### 🔍 Audit — Cohérence des prérequis d'étape (2026-08-03)

Après le correctif de l'étape Formalités, audit demandé sur l'ensemble des étapes. **Trois divergences trouvées, toutes de la même famille** : la règle d'avancement est écrite en **trois endroits** (le serveur qui décide, l'indicateur `peutAvancer` de la liste, et `getStepBlockers()` de la fiche dossier), et rien ne les tenait synchronisés.

- [x] **`peutAvancer` (liste) mentait à l'étape Expédition.** Un `default => true` couvrait `Expedition` et `Cloture` alors que `verifierExpedition()` exige que les documents *et* courriers marqués obligatoires soient signés/cachetés : le bouton « Avancer » était actif, le clic échouait. Le `match` est désormais **exhaustif** (plus de `default`), avec deux `withCount` dédiés (`documents_requis_non_signes`, `courriers_requis_non_signes`)
- [x] **`getStepBlockers()` (fiche) omettait deux prérequis de l'étape Édition** — pièces justificatives des associés/gérants et accord signé du client. La fiche annonçait « 0 condition requise » pendant que le serveur refusait
- [x] **`getStepBlockers()` appliquait l'ancienne règle d'Expédition** (« au moins une lettre de transmission envoyée »), remplacée côté serveur par le mécanisme granulaire `est_requis && !est_signe_cachete`. Elle bloquait donc des dossiers que le serveur acceptait, et laissait passer ceux qu'il refusait
- [x] `DossierStepService::verifierPrerequis()` — `default => null` remplacé par `EtapeDossier::Cloture => null` explicite : une étape ajoutée ne peut plus être franchissable sans contrôle, en silence
- [x] `Dossier::revisionValidee()` comparait `statut?->value === 'valide'` — passe au cas d'enum `StatutRevision::Valide` (même fragilité que le `'cloture'` des formalités)
- [x] Deux commentaires renvoyaient à `DossierStepService::verifierInitialisation()`, méthode supprimée avec l'étape `Initialisation`
- [x] `tests/Feature/AvancementEtapesTest.php` — 9 tests, dont un qui **traverse les 6 étapes** pour garantir qu'aucun `match` ne lève `UnhandledMatchError`, et deux qui vérifient que la liste et le serveur donnent la **même** réponse à l'Expédition (bouton désactivé ⟺ `assertSessionHasErrors`)

**Non retenu** : les autres comparaisons littérales de statut (`Courrier`, `Demande`, `Client`, compteurs de `FormaliteController`) portent sur des colonnes texte sans enum, ou sur des filtres de statistiques — aucune ne conditionne une transition d'étape.

### 🐛 Corrigé — L'étape Formalités était devenue un cul-de-sac (2026-08-03)

Signalé en usage réel : « je ne peux plus passer à l'étape suivante ». Le statut `StatutFormalite::Cloture` avait été supprimé (l'étape de clôture par formalité a été retirée du workflow — recevoir le retour de l'organisme *est* l'aboutissement de la démarche), mais `DossierStepService::verifierFormalites()` testait toujours `$f->statut?->value !== 'cloture'`. Plus aucune formalité ne pouvant porter ce statut, **toutes** étaient considérées comme bloquantes : le passage à l'Expédition était définitivement impossible, y compris sur un dossier entièrement traité — et aucune erreur ne le signalait, la comparaison à une chaîne littérale restant syntaxiquement valide.

Tout le reste de l'application avait bien été migré vers `retour_recu` (contrôleurs, modèle, frontend) : cette ligne était la seule oubliée.

- [x] **La règle vit désormais dans l'enum** : `StatutFormalite::estTerminee()`, écrit en `match` **exhaustif** plutôt qu'en comparaison de chaîne. Ajouter un statut provoque une erreur PHP tant qu'il n'a pas été classé — c'est précisément le filet qui manquait ([décision #35](#8-décisions-techniques))
- [x] `exigeCorrection()` distingue un **rejet** (action attendue du formaliste) d'une **attente de retour** (dépend de l'organisme). Les deux bloquent, mais le message d'erreur le dit maintenant séparément : « À corriger et redéposer : APIP. En attente de retour : Impôts. » — l'ancien message listait les organismes sans indiquer quoi faire
- [x] `StatutFormalite::valeursTerminees()` + scope `Formalite::nonTerminees()` — les comparaisons `'retour_recu'` codées en dur (5 dans le modèle, 2 en contrôleur) passent par la règle centralisée. `Formalite::estTerminee()` délègue à l'enum
- [x] `tests/Feature/AvancementFormalitesTest.php` — 7 tests : le cas devenu impossible (tout en retour reçu → avance), blocage par attente puis par rejet avec messages distincts, les deux causes annoncées ensemble, dossier sans formalité qui avance, exhaustivité de `estTerminee()`, cohérence du scope

### ✅ Complété — Brouillons de création de dossier (2026-08-03)

L'assistant de création est long (wizard 3 étapes, questionnaire de 20 à 40 champs, pièces justificatives) et ne survivait à rien : une interruption, une fermeture d'onglet, une information manquante à aller chercher — et tout était à ressaisir.

- [x] Table **`dossier_brouillons`** (`user_id`, `type_acte_id` nullable, `libelle`, `etat` json) — table dédiée et **pas** un `Dossier` en étape « brouillon » : la référence notariale `{PREFIXE}-{ANNÉE}-{XXXX}` est attribuée à la création, un brouillon abandonné y laisserait un trou définitif dans la numérotation ([décision #34](#8-décisions-techniques))
- [x] `App\Models\DossierBrouillon` — `repertoire()`, `piecesTeleversees()`, `fichierPourPiece()`, `supprimerAvecFichiers()`
- [x] `DossierBrouillonController::store()` (création **et** mise à jour) / `destroy()` — routes `POST /dossiers/brouillons` et `DELETE /dossiers/brouillons/{brouillon}`. `pourUtilisateur()` alimente la prop `brouillons` de l'assistant via `DossierController::create()`
- [x] **Un brouillon n'appartient qu'à son auteur** — même un administrateur reçoit un 403 : il n'y a rien à superviser dans un formulaire à moitié rempli
- [x] **Les pièces déjà sélectionnées sont conservées** (choix utilisateur) — téléversées dès l'enregistrement dans `storage/app/private/brouillons/{id}/`, sur le disque **`local`** et non `public` : une pièce d'identité n'a rien à faire derrière une URL tant qu'elle n'est pas rattachée à un dossier. À la finalisation, `fichierPourPiece()` les rejoue en `UploadedFile` pour passer par le même chemin que n'importe quel téléversement (`DocumentFichier::nouvelleVersion` — nommage, hash, versionnage identiques), puis le brouillon est supprimé avec son répertoire
- [x] `rangerPieces()` nettoie à chaque enregistrement : un fichier remplacé est supprimé, et tout fichier que l'état reçu ne mentionne plus (bouton « Retirer ») disparaît du disque
- [x] **`php artisan ayelema:brouillons-purger [--jours=60] [--supprimer]`** — contrepartie assumée du choix de conserver les fichiers. Dry-run par défaut (inventaire en tableau), même convention que `ayelema:ged-lister-orphelins` : sur des pièces d'identité, la suppression ne doit jamais être le comportement implicite
- [x] **Enregistrement explicite, pas d'auto-save** — bouton « Enregistrer le brouillon » dès qu'un type d'acte est choisi (avant, il n'y a rien qu'un clic ne referait), avec un discret « Brouillon enregistré à 14:32 ». Rien ne part à l'insu de l'utilisateur
- [x] Bandeau de reprise en tête de l'assistant listant les saisies inachevées (libellé, type d'acte, date, nombre de pièces conservées) — affiché **seulement** avant d'avoir commencé, pour ne jamais écraser une saisie en cours. Suppression avec confirmation qui annonce le nombre de pièces perdues
- [x] `resources/js/lib/brouillonDossier.js` — sérialisation **explicite** de l'état (`serialiserEtat`) plutôt qu'un ramassage automatique : un champ ajouté à l'assistant doit l'être sciemment, sinon on persisterait des états techniques (modales ouvertes, indicateur de soumission) qui n'ont aucun sens à la reprise. `etat` transite en JSON encodé, la requête étant un multipart qui transporte aussi les fichiers
- [x] `PieceStagedRow` — nouvel état « conservée au brouillon » (nom du fichier + Remplacer / Retirer, sans aperçu : le fichier est sur le disque privé et l'exposer pour un dossier qui n'existe pas encore serait excessif)
- [x] Reprise robuste : si le type d'acte a été désactivé entre-temps, l'assistant revient à l'étape 0 plutôt que d'ouvrir une étape 2 sans questionnaire
- [x] Le brouillon n'est supprimé qu'**après** succès de la création — un rollback le laisse intact pour que l'utilisateur puisse réessayer sans rien avoir perdu
- [x] `tests/Feature/DossierBrouillonTest.php` — 10 tests : création, mise à jour sans doublon, pièce sur le disque privé, remplacement qui supprime l'ancien fichier, retrait qui nettoie le disque, cloisonnement par auteur (403 pour un admin), suppression avec fichiers, état illisible refusé, purge en dry-run puis effective, et brouillons récents épargnés

### ✅ Complété — La fiche Client devient la source de vérité de l'identité (2026-08-03)

Signalé en usage réel : « la façon dont on sélectionne un client existant pour pré-remplir l'associé ou le gérant est mal faite, pas intuitive ». Diagnostic : sélectionner un client **recopiait** son identité dans les 18 champs texte de la section (`mapClientToPrefixedFields`). Trois conséquences — l'utilisateur créait la fiche en haut puis retrouvait le même formulaire complet en bas ; la copie divergeait dès la première correction (un n° de CNI corrigé sur la fiche ne remontait dans aucun dossier) ; et `RepeatableGroup` reconstruisait un **pseudo-client** depuis les champs de la ligne, faute d'avoir gardé le vrai.

**Écart de champs — l'hypothèse de départ était partiellement fausse.** Extraction de toutes les balises d'identité des modèles Word (`dictionnaire_balises.md`, `Analyse_et_Prompt_Generation_Modeles_Ayelema.md`) puis comparaison à la table `clients` : la fiche couvrait **déjà 100 %** des champs de l'associé unique, du gérant, du vendeur, de l'acquéreur et du débiteur. Un seul manquait : `representant_qualite`. Ce qui apparaissait « en plus » dans les sections est de la donnée **propre à l'acte** (`parts_chiffres`, `fonction` au CA, `qualite` du liquidateur) — la porter sur une fiche client serait une erreur de modélisation, la même personne pouvant détenir 100 parts ici et 5 ailleurs. **Le problème était le flux, pas le schéma.**

- [x] `clients.representant_qualite` — seul champ réellement manquant ([décision #33](#8-décisions-techniques))
- [x] `ClientController::update()` + `PATCH /clients/{client}` — aucune route de modification n'existait, ce qui rendait impossible le « si on veut le modifier, on le modifie de suite ». Règles factorisées avec `store()`
- [x] **`parties.donnees_prefixe` / `donnees_bloc` / `donnees_index`** — rend le lien Partie → questionnaire **auto-descriptif**. Voir l'obstacle et sa solution ci-dessous
- [x] `App\Services\ClientProjectionService` — `reprojeter(Dossier)` écrit l'identité des fiches liées dans `donnees` ; `reprojeterDossiersDuClient(Client)` répercute une correction sur tous les dossiers non clôturés + régénère leurs actes ; `regenererDocumentsNonVerrouilles()` extrait de `updateQuestionnaire()` (la boucle y était déjà, dupliquée)
- [x] **Ne touche jamais** une clé absente de `SUFFIXES_*` : les données propres à l'acte survivent à toute reprojection, y compris dans un bloc répétable (fusion dans l'item, jamais remplacement)
- [x] Déclencheurs : `creerDossier()` (**avant** la génération des documents, pour ne pas générer deux fois), `updateQuestionnaire()` (après resynchronisation des parties), `ClientController::update()`
- [x] Garde-fous : jamais un dossier `Cloture` (sa vérité est celle du jour de la clôture), jamais un document `est_signe_cachete`, et un `JournalActivite` par dossier touché — une modification déclenchée depuis le Répertoire ne doit pas être invisible pour l'équipe qui suit le dossier. Les dossiers réalignés sont aussi renvoyés au frontend et annoncés en toast
- [x] `resources/js/Components/ui/client-role-section.jsx` — la section **désigne** une fiche au lieu de resaisir son identité : sélecteur (puces des clients du dossier + répertoire + création), puis **carte de synthèse** en lecture (nom, pièce, résidence, contact, représentant) avec « Modifier la fiche » / « Changer » / détacher. Les 18 champs d'identité disparaissent de l'écran
- [x] **Échappatoire « Saisir sans fiche client »** — pour un tiers ponctuel qu'on ne verse pas au répertoire ; bascule explicite qui détache la fiche (garder les deux recréerait la double vérité)
- [x] **Fiche incomplète pour l'acte** — un champ d'identité obligatoire absent de la fiche est masqué **et** vide, donc invisiblement bloquant pour « Continuer ». Détecté en cours d'implémentation : la carte affiche désormais « Fiche incomplète — il manque : … » + « Compléter la fiche », plutôt que de laisser saisir la valeur à côté
- [x] `RepeatableGroup.jsx` — chaque ligne = référence client + données propres à l'acte ; l'objet client complet est conservé dans `item.client` (fin du pseudo-client reconstruit)
- [x] `Show.jsx` (ModalEditQuestionnaire) — **même composant** que la création, pour que les deux ne divergent pas ; `attachPartieIds()` réattache aussi l'objet `client` (sans lui, la ligne rouvrait en saisie libre)
- [x] `clientFields.js` — `estChampIdentite()` (règle de masquage partagée), `representant_qualite`, et le suffixe **`ville`** qui manquait au mapping alors que `${bq.ville}` est utilisé par les modèles
- [x] `tests/Feature/ClientProjectionTest.php` — 10 tests : projection scalaire, préfixe qui pilote la destination, **bloc répétable qui ne perd pas `parts_chiffres`**, personne morale, saisie libre préservée, dossier clôturé jamais reprojeté, répercussion multi-dossiers + journal, route `PATCH`, **test de dérive PHP↔JS**, et garde-fou « aucun champ propre à l'acte n'est projetable »
- [x] **Dossiers existants laissés tels quels** — pas de commande de reprise : leurs données en texte libre s'affichent via l'échappatoire, et une `Partie` sans `client_id` n'est jamais projetée

#### L'obstacle architectural, et sa solution

La synchronisation exige de recalculer `donnees` **côté serveur** (modifier une fiche depuis le Répertoire se passe hors du wizard). Or le serveur ne connaît ni le schéma des questionnaires ni la correspondance rôle → préfixe (`associe_unique` → `pp.`, `creancier` → `bq.`) : tout cela vit dans `resources/js/data/questionnaires.js`, en JavaScript.

Dupliquer ce schéma en PHP créait une dérive garantie. **Solution : rendre le lien auto-descriptif.** Le frontend connaît déjà le préfixe quand il construit le payload — il le transmet, et on le persiste sur la `Partie` (`donnees_prefixe`, `donnees_bloc`, `donnees_index`). Le serveur n'a alors plus besoin du schéma : la Partie lui dit exactement où écrire. La seule connaissance PHP restante est la liste finie des **suffixes qui proviennent du client**, verrouillée par un test de dérive qui compare `ClientProjectionService::suffixesProjetes()` aux `set('…')` de `clientFields.js`.

### ✅ Complété — Plafonnement des paiements au total facturé (2026-08-03)

**Règle métier** : la somme des paiements d'une facture ne peut **jamais** dépasser son total. Le comportement précédent autorisait explicitement le trop-perçu (le front n'avertissait qu'au-delà du double du total, avec un bouton « Confirmer malgré tout ») et le backend ne contrôlait rien du tout.

- [x] `Facture::totalPayeEnBase(?int $sauf)` — somme **relue en base**, volontairement distincte de `totalPaye()` qui peut servir une relation déjà chargée (parfait pour l'affichage, inacceptable pour contrôler un invariant)
- [x] `Facture::soldeDisponible(?int $saufPaiementId)` — montant maximum encore encaissable ; le paiement en cours d'édition libère son propre montant (le ramener de 1 000 000 à 800 000 sur une facture soldée doit passer)
- [x] `Facture::peutRecevoirPaiement()` / `estTropPercue()` — exposés dans `versArray()`, le front s'appuie sur la même règle que le serveur
- [x] `FactureController::assertMontantDansSolde()` — contrôle commun à `enregistrerPaiement()` et `updatePaiement()`, avec message chiffré (total facturé / déjà encaissé / maximum encaissable). Refuse aussi tout paiement sur une facture à 0 GNF
- [x] **Contrôle sous verrou de ligne** (`lockForUpdate` sur la facture, dans une transaction) — sans ça, deux encaissements concurrents valident chacun face au même solde et le dépassent à eux deux. Comparaison sur des montants arrondis à 2 décimales : un test strict sur des flottants rejetterait à tort le paiement qui solde exactement la facture
- [x] L'autre moitié de l'invariant **était déjà en place** : le total ne peut pas descendre sous les paiements reçus, car `assertLignesModifiables()` gèle les lignes et `FacturationService::genererFacture()` refuse la régénération dès qu'un paiement existe
- [x] Front `ModalEnregistrerPaiement.jsx` — plafond dur remplaçant l'avertissement mou : bouton désactivé, champ en erreur, message chiffré, raccourci « Solder (montant exact) », et cas distincts facture à 0 / facture soldée. `max` **non** posé sur `NumberField` (il rend un `type="text"`, l'attribut y serait un no-op trompeur) — l'erreur d'état et le bouton désactivé font le travail
- [x] Front `Dossiers/Show.jsx` — bouton « Enregistrer paiement » désactivé quand `peutRecevoirPaiement` est faux, avec un `title` expliquant lequel des deux cas s'applique
- [x] **Données antérieures** : un trop-perçu déjà en base n'est plus un état atteignable, donc c'est une anomalie — affiché en **rouge** (plus en vert « succès ») avec un bandeau explicite dans l'onglet Facturation et un badge « Trop-perçu » dans la liste globale. Volontairement **pas de migration corrective** : ce sont des écritures financières, la correction (modifier ou supprimer un paiement, possible tant qu'aucun reçu n'est émis) reste une décision humaine
- [x] `tests/Feature/PaiementPlafonneTest.php` — 11 tests : dépassement simple, cumul (500 000 valide seul mais refusé en cumul), montant soldant exactement, facture à 0, facture soldée, modification à la hausse/à la baisse, `soldeDisponible()` avec exclusion, libération de solde après suppression, facture déjà en trop-perçu, et non-régression du gel des lignes

### ✅ Complété — Fiabilisation des notifications (2026-08-03)

Signalé en usage réel : « certaines notifications ne passent pas parfois » et « ne vont pas vers les personnes concernées ». **Deux causes distinctes**, et cette section du devbook était elle-même périmée (elle annonçait 5 notifications `ShouldQueue` ; il y en avait 7, aucune queuée).

**A. Livraison — le « parfois »**

- [x] **Le temps réel ne dépend plus d'un worker.** `BroadcastNotificationCreated` est `ShouldBroadcast` (donc queué) : avec `QUEUE_CONNECTION=database` et aucun `queue:work` lancé, **aucun toast ni badge n'arrivait** — la notification était bien en base, visible seulement après rafraîchissement, d'où l'impression d'intermittence. `CanauxNotification::toBroadcast()` renvoie désormais un `BroadcastMessage` en `onConnection('sync')` ([décision #31](#8-décisions-techniques))
- [x] **Le scheduler est lancé en dev.** `composer dev` lançait server + queue + vite, **pas** `schedule:work` : les deux seules notifications planifiées (`ayelema:alerter-echeances`, `ayelema:alerter-formalites`) ne partaient donc **jamais** en local. Ajouté au `concurrently` (`--names=server,queue,scheduler,vite`), et `queue:listen --tries=1` passé à `--tries=3` (un échec Pusher/SMTP transitoire détruisait le job sans retry)
- [x] **Plus de perte à la navigation.** `AppLayout` n'est pas un layout Inertia persistant : il remonte à chaque visite, et `useRealtimeNotifications` appelait `Echo.leave()` au démontage puis re-souscrivait — les notifications émises pendant cette fenêtre étaient perdues (Pusher ne rejoue rien). Le hook ne retire plus que son handler (`stopListening`), la souscription survit à la navigation
- [x] **Une panne SMTP ne casse plus l'action métier.** `DemandeController::convertir()` appelait `notify()` sans `try/catch` après création du dossier → 500 alors que la conversion avait réussi. Tous les envois passent par `NotificationService::envoyer()` (try/catch + `report()` par destinataire), et l'ordre des canaux garantit que `database`/`broadcast` sont déjà passés quand `mail` échoue

**B. Destinataires — les « personnes concernées »**

- [x] `NotificationService` — point de routage unique : `destinataires()` cible le rôle réellement concerné via la colonne d'assignation du dossier, avec **repli sur le pool du rôle** (utilisateurs actifs le portant) + le notaire du dossier si le poste est vacant. `envoyer()` filtre les comptes désactivés, déduplique, et exclut l'acteur déclencheur
- [x] `Dossier::ayantsDroit()` exclut désormais les comptes désactivés (reste le bon périmètre pour les alertes transversales : échéance, formalité urgente)
- [x] Événement → destinataire après correction :

| Événement | Notification | Destinataire | État avant |
|---|---|---|---|
| Assignation (création / réassignation) | `DossierAssigne` | le nouvel assigné, hors acteur | ❌ aucune |
| Édition → Certification | `RevisionEnAttente` | certificateur (repli pool Reviseur) | les **4** assignés |
| Renvoi en correction | `DossierRenvoye` (+ motif) | rédacteur, hors acteur | ❌ aucune |
| Certification → Signature | `CertificationValidee` | notaire + rédacteur | ❌ aucune |
| Certification → Signature | `SignatureClientEnAttente` | notaire (repli pool Notaire) | notaire, **rien si `notaire_id` null** |
| Signature → Formalités | `FormalitesAFaire` | formaliste (repli pool + notaire) | ❌ aucune — trou le plus grave |
| Échéance < 72 h | `EcheanceDossier` | ayants droit actifs, anti-doublon 12 h | idem (mais scheduler absent) |
| Formalité urgente / dépassée | `FormaliteUrgente` | ayants droit actifs, anti-doublon 12 h | idem (mais scheduler absent) |
| Nouvelle demande d'intake | `NouvelleDemande` | pool Notaire + auteur du lien | idem |
| Demande convertie | `DemandeConvertie` | auteur de la demande | idem, sans `try/catch` |

- [x] `SignatureNotaireEnAttenteNotification` **supprimée** — code mort, jamais envoyée depuis la fusion en une étape `Signature` unique
- [x] `php artisan ayelema:notifications-diagnostic [--mail=adresse]` — répond à « pourquoi celle-là n'est pas passée ? » : transport (broadcaster, clés Pusher serveur **et** `VITE_PUSHER_APP_KEY` front, SMTP), jobs en attente/échoués, rappel scheduler, et destinataires à risque (comptes actifs sans email, `notifications_email=false`, **dossiers en cours assignés à un compte désactivé**)
- [x] `tests/Feature/NotificationRoutingTest.php` — 8 tests : ciblage du certificateur seul, repli pool quand `formaliste_id` est nul, exclusion des comptes désactivés, exclusion de l'acteur, canaux selon `notifications_email`/email vide, et `toBroadcast()` bien en `sync`
- [x] `UserFactory` renseigne explicitement `actif` et `notifications_email` — `create()` ne relit pas la ligne, l'instance retournée avait ces attributs à `null`, ce qui faisait diverger les tests du comportement réel
- [x] Front : 4 nouveaux `data.type` ajoutés à `TYPE_META` (`renvoi`, `formalites_a_faire`, `assignation`, `certification_validee`), sinon ils tombaient sur la cloche générique sans libellé

### ✅ Complété — Module Sécurité : politique de mot de passe + 2FA par email (OTP)

- [x] Politique de mot de passe forte centralisée : `Password::defaults()` dans `AppServiceProvider::boot()` (12 car. min., majuscule, minuscule, chiffre, caractère spécial) — fixée en dur, non paramétrable (voir [décision #26](#8-décisions-techniques))
- [x] `PasswordRequirements.jsx` — checklist live intégrée à Register, ResetPassword, Profil (changement mdp), création/édition utilisateur admin
- [x] `ParametresController::storeUtilisateur/updateUtilisateur` corrigés pour utiliser `Password::defaults()` (contournaient auparavant la politique avec un simple `min:8`)
- [x] 2FA OTP par email, durée paramétrable (`Setting` : `otp_enabled`, `otp_duration_minutes`) — connexion différée (`LoginRequest::authenticate()` ne connecte plus directement, voir [décision #23](#8-décisions-techniques))
- [x] `TwoFactorAuthenticationService` — génération/envoi/vérification/renvoi du code (6 chiffres, hash sha256, throttle), gestion des appareils de confiance
- [x] Appareil de confiance (30 jours) — table `user_trusted_devices`, cookie signé, case à cocher sur `VerifyOtp.jsx`, révocation depuis `Profile/Edit.jsx` (`TrustedDevicesForm.jsx`)
- [x] Section "Sécurité" dans `Parametres/Index.jsx` (`TabSecurite`) — toggle `otp_enabled`, durée en minutes, avertissement SMTP

### ✅ Complété — Module 9 : Répertoire clients

- [x] `RepertoireController` (index + autocomplete JSON)
- [x] `Repertoire/Index.jsx`
- [x] Route `/repertoire/autocomplete` pour auto-complétion formulaires

### ✅ Complété — Module 10 : Paramètres & Administration

- [x] `ParametresController` — index, utilisateurs CRUD, types d'actes
- [x] Pages Paramètres/Index, Utilisateurs, TypesActes
- [x] Routes admin protégées par `middleware('role:administrateur')`

### ✅ Complété — Module 6 : Barèmes & facturation automatique

- [x] Table `baremes` (taux % ou montant fixe, par type d'acte, par organisme) + `BaremeSeeder`
- [x] `ParametresController::baremes/storeBareme/updateBareme/destroyBareme` — CRUD complet
- [x] `Parametres/Baremes.jsx` — accordéon par type d'acte, légende organismes (APIP/Impôts/Conservation/CNSS/Notaire/Autre), toggle actif
- [x] `FacturationService::genererFacture()` / `simuler()` — calcule les lignes de facture depuis les barèmes actifs du type d'acte, déduit l'assiette depuis le questionnaire ou `dossier->valeur`
- [x] Tables `factures` / `lignes_factures` + modèles `Facture` / `LigneFacture`
- [x] **Export de la facture au format .docx fidèle au modèle du cabinet** (2026-07-28) — `FactureGeneratorService` remplace l'ancien `FacturePdfService` (dompdf/HTML, abandonné) : rendu depuis `storage/app/private/modeles/facture-notariale.docx` (le fichier fourni par le cabinet, balisé `${fac.*}`/`${ligne.*}`), table des lignes clonée dynamiquement (`TemplateProcessor::cloneRow`), logo d'en-tête **et** filigrane remplacés à la volée par le logo configuré (`Setting::logo_path`, Paramètres > Apparence) — le filigrane délavé est un effet VML (`gain`/`blacklevel`) du modèle, pas un traitement d'image de notre côté, donc n'importe quel logo uploadé en hérite automatiquement. Logo toujours ré-encodé en PNG (GD) avant injection, quel que soit son format source (jpg/png) — les deux emplacements image du docx sont typés `.png` dans `[Content_Types].xml`, un contenu jpg injecté tel quel serait rejeté par Word. Logo SVG non géré (pas de rasterisation) : filigrane/logo du modèle reste alors inchangé. Rendu **à la demande** (jamais persisté en GED) : les lignes restent modifiables tant qu'aucun paiement n'existe, un fichier stocké deviendrait silencieusement obsolète
- [ ] ⚠️ Non unifié : `Formalite::calculerMontant()` reste un mécanisme séparé (base×taux en dur sur la formalité), indépendant des `Bareme` — à terme, harmoniser les deux

### ✅ Complété — Module Courriers

- [x] Table `courriers` (référence auto `COU-{année}-{0000}`, statut brouillon/envoyé)
- [x] `CourrierController` — index (recherche, filtres type/statut, stats), store, update (gère `envoye_at`), destroy
- [x] `Courriers/Index.jsx` — KPIs, répartition par type cliquable, recherche debounced, modal `ModalCourrier`

### ✅ Complété — Données réutilisables (Client / Société / Bien / Banque)

- [x] Tables `clients`, `societes`, `biens_immobiliers`, `banques`, `settings` (migrations 2026-06-29 et 2026-07-03)
- [x] Modèles `Client` (physique|morale), `Societe`, `BienImmobilier` (champs vente **et** bail dans la même table), `Banque`, `Setting` (clé/valeur, config office : nom, couleurs, logo)
- [x] `Partie.client_id` (nullable) → `Client` : les deux modèles coexistent, `Client` n'est pas encore le pivot central
- [ ] ⚠️ Aucun CRUD HTTP dédié pour `biens_immobiliers` et `banques` — pas de controller/route ; alimentation indirecte via questionnaire uniquement, aucun seeder. **Deux exceptions** : `clients` depuis le 2026-08-03 (`ClientController` : `autocomplete`, `store`, `update`) et `societes` depuis le 2026-08-11 (`SocieteController` : `autocomplete`, `show`, `store`, `update`, + `ayelema:societes-backfill`). Ni l'un ni l'autre n'expose de `destroy` — supprimer une fiche référencée par des dossiers casserait leur projection

### ✅ Complété — Module GED unifié (2026-07-24)

Avant cette date, la gestion documentaire était éclatée en 3 sous-systèmes indépendants : `documents` (actes de dossier), `formalite_pieces` (pièces des démarches), et les colonnes `Partie.photo_chemin`/`pieces` (jamais câblées). Chaque régénération d'acte écrasait aussi silencieusement le fichier précédent, laissant des dizaines de fichiers orphelins non nettoyés dans `storage/app/public/dossiers/*` (117 recensés lors de la migration — voir `ayelema:ged-lister-orphelins`).

- [x] Tables `document_fichiers` (polymorphe `documentable_type`/`documentable_id` → `Dossier`, `Formalite`, `Partie`) + `document_versions` (historique complet, jamais écrasé) — remplacent `documents` et `formalite_pieces`, **supprimées** après backfill vérifié
- [x] Modèles `App\Models\DocumentFichier` (`nouvelleVersion()`, `restaurerVersion()`, `supprimerAvecFichiers()`, `dossierGouvernant()`) et `App\Models\DocumentVersion`
- [x] Convention de stockage unifiée : `documents/{reference}/` (actes), `formalites/{reference}/` (pièces), `parties/{reference}/` (pièces/photo de partie) — `ActesGeneratorService` ne pointe plus vers l'ancien `dossiers/{id}/`
- [x] `DocumentController` étendu : `GET /documents/{document}/versions` (JSON historique), `POST /documents/versions/{version}/restaurer` (restauration = nouvelle version, jamais de rollback destructif), `GET /documents/versions/{version}/telecharger`
- [x] `DocumentsTab` (`Dossiers/Show.jsx`) : bouton « Historique » par document, dialog listant toutes les versions avec téléchargement/restauration individuels
- [x] `FormaliteController`/`FormaliteGenerationService` réécrits sur `DocumentFichier` — **shape JSON frontend inchangée** (`label`, `est_fourni`, `aUnFichier`…) pour ne pas casser `PieceGedRow.jsx`/`ModalDepotFormalite`/`ModalRetourFormalite`
- [x] `PartieController::uploaderPhoto/uploaderPiece` — upload photo + pièces justificatives (CNI…) par partie, avec avatar cliquable et liste de pièces inline dans l'onglet Informations
- [x] Colonnes mortes `Partie.photo_chemin`/`Partie.pieces` (JSON) supprimées — `pieces` entrait d'ailleurs en collision avec la nouvelle relation Eloquent `Partie::pieces()` (voir [décision #30](#8-décisions-techniques))
- [x] `php artisan ayelema:ged-lister-orphelins [--supprimer]` — liste (dry-run par défaut) les fichiers hérités de `storage/app/public/dossiers/*` non référencés dans `document_versions`. **117 fichiers orphelins recensés, jamais supprimés automatiquement** — à traiter manuellement via `--supprimer` quand souhaité
- [ ] ⚠️ `ModeleActe` (bibliothèque de modèles) reste **hors** de cette unification — gabarit, pas document de dossier ; sa propre gestion de versions reste un item de backlog séparé (Module 4)
- [x] `GedController` + page `Ged/Index.jsx` (route `/ged`, menu sidebar « GED ») — vue transversale de tous les `DocumentFichier` visibles par l'utilisateur, **groupée par dossier** (accordéon repliable/dépliable, premier groupe ouvert par défaut) plutôt qu'en liste chronologique plate — corrigé sur retour utilisateur (« pas organisé, pas intuitif »), le regroupement par dossier reflète le modèle mental du reste de l'appli. Pagination au niveau dossier (15/page), filtres type/catégorie, aperçu/téléchargement par document. Ajoutée après coup : le plan initial ne couvrait que l'unification par dossier (`DocumentsTab`), sans vue centrale

### 🌍 Francisation de l'interface (2026-08-04)

Signalé sur l'écran de connexion : « The email field is required. » **L'application n'avait aucun dossier `lang/` et tournait en locale `en`** — toutes les erreurs de validation, les messages d'authentification et les e-mails automatiques sortaient en anglais.

- [x] `APP_LOCALE` et `APP_FALLBACK_LOCALE` passés à `fr` dans `.env`, `.env.example` **et** les valeurs par défaut de `config/app.php` (pour qu'un déploiement sans `.env` complet reste français) ; `APP_FAKER_LOCALE=fr_FR`. Le fallback en `fr` évite une interface mi-française mi-anglaise si une clé manque
- [x] **`lang/fr/validation.php`** — traduction complète, avec un tableau **`attributes`** recensant les ~110 champs réellement validés par l'application. C'est lui qui fait la différence entre « Le champ prenom_nom est obligatoire » et « Le champ nom et prénoms est obligatoire ». Tout champ ajouté à un `FormRequest` devrait y être déclaré
- [x] Messages `custom` là où la règle générique se lit mal : `required_if:type,physique` donnait « obligatoire quand type vaut physique », remplacé par « Le nom et les prénoms sont obligatoires pour une personne physique »
- [x] **`lang/fr/auth.php`** — `failed` reste volontairement vague (ni « e-mail inconnu », ni « mot de passe incorrect ») : distinguer les deux permettrait de savoir quelles adresses ont un compte dans l'office. Même prudence sur `passwords.user`
- [x] `lang/fr/passwords.php`, `lang/fr/pagination.php`, et **`lang/fr.json`** pour les clés du gabarit d'e-mail Laravel (`Hello!`, `Regards,`) et des notifications intégrées (réinitialisation de mot de passe, vérification d'adresse)
- [x] **Carbon suit automatiquement la locale** : `diffForHumans()` rend « dans 2 jours » — ce qui francise du même coup `EcheanceDossierNotification`, qui l'utilise dans son message
- [x] **Pages d'erreur** (`resources/views/errors/`) — 403, 404, 419, 429, 500, 503 sur un gabarit commun aux couleurs de l'office. Elles affichaient le libellé HTTP anglais (« Not Found », « Page Expired »). Les explications sont contextualisées : le 403 mentionne qu'un dossier clôturé n'accepte plus de modification, le 419 rappelle l'enregistrement en brouillon
- [x] `tests/Feature/LocalisationTest.php` — 6 tests : locale et fallback, messages de l'écran de connexion, **non-divulgation de l'existence d'un compte**, libellés métier plutôt que noms de colonnes, règles de mot de passe traduites, chargement effectif des fichiers de langue
- [x] Vérifié : le frontend React était déjà entièrement rédigé en français, aucune chaîne à reprendre

### ✨ Statut du dossier plus visible et Clôture en dernière position (2026-08-04)

- [x] **Clôture est désormais le dernier onglet**, après Facturation : c'est la dernière étape du workflow, la facturation étant transversale et n'ayant pas à la suivre
- [x] **Bug corrigé au passage** : le compteur du badge Clôture lisait encore `est_requis && !est_signe_cachete`, colonne vidée lors du passage à l'inventaire dérivé — il affichait donc toujours 0. Il montre maintenant les pièces restant à vérifier (`clotureProgression`), et un ✓ vert quand tout l'inventaire est contrôlé
- [x] **Statut nettement plus apparent** : dans l'en-tête collant, le petit badge pâle devient une étiquette lisible avec pastille de couleur et **position dans le workflow** (« Formalités 4 / 6 »). Ajouté aussi dans la carte d'en-tête du dossier — l'en-tête collant ne s'affiche que pour qui peut faire avancer le dossier, or tout le monde doit savoir où il en est
- [x] **L'aperçu d'un document s'ouvre sous la ligne concernée, partout.** La fiche dossier avait un **panneau d'aperçu unique en pied de page** alimenté par quatre onglets (actes, lettres de transmission, reçus, documents de certification) : on cliquait sur « Aperçu » d'une ligne et le document s'ouvrait très loin en bas, sans qu'on sache plus à quelle ligne il correspondait. Motif factorisé dans `resources/js/Components/documents/ApercuSousLigne.jsx` — un hook `useApercuEnLigne()` (une seule ligne ouverte à la fois) et un panneau animé à placer après la ligne. Dans les tableaux (actes, paiements), l'aperçu occupe sa propre ligne en `colSpan`. Le panneau de pied de page et toute sa machinerie (`previewDoc`, `openPreview`, `previewRef`, deux `useEffect` dont un défilement automatique devenu inutile) sont supprimés. `PieceGedRow` (pièces de formalités), `AccordClientCard` et `ClotureTab` appliquaient déjà ce motif ; la GED transversale garde volontairement sa modale plein écran, c'est une vue de consultation sans ligne de référence à conserver
- [x] **Corrigé : « Tout vérifier » renvoyait sur un autre onglet.** Les actions de l'onglet Clôture utilisaient `preserveState: false`, ce qui fait remonter la page par Inertia — or `activeTab` s'initialise sur l'étape courante du dossier, donc on atterrissait sur Formalités. Passé à `preserveState: true` (les props sont rafraîchies dans les deux cas, seul l'état local diffère) ; le bug affectait aussi la coche d'une pièce isolée. Vérifié qu'aucun autre `preserveState: false` ne subsiste dans la fiche
- [x] **L'onglet actif est désormais porté par l'URL** (`?tab=…`, déjà lue à l'initialisation) : un remontage du composant, quelle qu'en soit la cause, retrouve l'onglet consulté, et un lien vers un onglet précis devient partageable. `replaceState` et non `pushState`, pour ne pas remplir l'historique de navigation
- [x] **Bouton d'avancement explicite** : il n'affichait que le nom de l'étape cible, encadré d'une icône flèche **et** d'un « → » en texte (« → Expédition → ») — rien n'indiquait qu'il faisait avancer le dossier, et la double flèche brouillait la lecture. Une étiquette « Étape suivante » (ou « Dernière étape » avant la clôture) surmonte désormais la destination, l'infobulle dit l'action en clair, et l'état de chargement passe de « En cours… » à « Passage en cours… » avec une icône animée. Le bouton de la liste des dossiers disait déjà « Avancer » avec une infobulle explicite : cohérence conservée

### ⚖️ Intégré — Règles de gestion notariales (2026-08-05)

Source : `Regles_Gestion_Plateforme_Notariale.docx`, CR de réunion de juillet 2026. Onze jeux de règles — contraintes **légales** guinéennes et tarifs officiels, pas des préférences d'interface. Aucune n'était appliquée : `soc.forme` n'était qu'une liste de sept choix sans conséquence.

**Où chaque règle est appliquée** — ce tableau est la référence pour vérifier plus tard qu'aucune n'a été perdue :

| Règle | Appliquée par |
|---|---|
| 1. Capital minimum (SA ≥ 140 M GNF) | `FormeSociete::capitalMinimum()`, montant dans `Setting` (`capital_minimum_sa`) → `ReglesSocieteService::verifierCapitalMinimum()` |
| 2. Formes à associé unique (SASU, SARLU, SAU) | `FormeSociete::admetAssocieUnique()` → `verifierNombreAssocies()`, **dans les deux sens** (une SARL à un seul associé bloque aussi) |
| 3. Capitaux / personnes | `NatureSociete` + `FormeSociete::nature()`, avec le régime de responsabilité |
| 4. Dénomination unique | `verifierDenominationUnique()`, comparaison normalisée sur les questionnaires |
| 4. Nom de famille en MAJUSCULE | `clients.nom_famille` + `prenoms`, balise `${pp.nom_famille}` (capitales) et `${pp.identite_notariale}` |
| 5. Commissaire aux comptes (SA) | `FormeSociete::exigeCommissaireAuxComptes()` → `verifierCommissaireAuxComptes()` |
| 6. PV d'AG si associé personne morale | `Partie::PIECES_REQUISES['associe_morale']['pv_ag']` |
| 7. Mineurs et incapables | `verifierCapaciteJuridique()` + `NatureSociete::exigeMajoritePourEtreAssocie()` |
| 8. Impact Statuts / RCCM | `TypeModificationStatutaire::impacteStatuts()` / `impacteRccm()` — **restitué** dans l'assistant et l'onglet Informations depuis le 2026-08-11 |
| 9. Documents par modification | `TypeModificationStatutaire::documentsRequis()`, et `documentsRequisPour(array)` pour l'union multi-types → **filtre effectivement** la génération (`ActesGeneratorService::typesDocumentsRetenus()`) |
| 10-11. Tarifs DGI et greffe | `ReglesGestionBaremeSeeder` → table `baremes`, **conditionnés** par `condition_modification` + `Bareme::estApplicableA()` depuis le 2026-08-11 (ils s'appliquaient auparavant à tous les types de société) |
| 1 (bis). Capital minimum en **réduction** | `ReglesSocieteService::verifierCapital()` — réduire une SA sous 140 M GNF est refusé ; le garde-fou ne couvrait que la constitution |
| 8 (bis). Modifications mutuellement exclusives | `TypeModificationStatutaire::incompatiblesAvec()` / `conflits()` → grisage à la saisie (`lib/exclusionsChoix.js`), blocage à l'avancement (`verifierIncompatibilites()`), détection de collision au registre (`SocieteMutationService::fusionnerChangements()`) |

**Application bloquante** (décision validée) : `ReglesSocieteService::anomalies()` est branché dans `DossierStepService::erreursDeConstitution()`, au même titre que l'accord client. Les anomalies remontent donc automatiquement dans le panneau des conditions requises et dans `getStepBlockers()`.

- [x] `App\Enums\FormeSociete` — 9 formes, dont **`SCS` et `SAU` qui manquaient** à la liste des sept choix existants. `match` exhaustifs : ajouter une forme sans décider de sa nature ni de ses obligations fait échouer PHP
- [x] **Montants paramétrables, règles structurelles en dur** : le capital minimum vit dans `Setting` (la loi le changera), mais « une SARLU admet un associé unique » est du code — cela ne change pas sans réécrire le droit des sociétés
- [x] `App\Enums\TypeModificationStatutaire` — 6 types, vérifiés un à un contre les tableaux 8 et 9 du document. Le questionnaire `SOC-MOD` remplace son champ texte libre par un choix structuré, plus `modif.valeur_parts_cedees` (assiette du droit de 2 %)
- [x] `ReglesGestionBaremeSeeder`, idempotent et **séparé de `BaremeSeeder`** (données de démonstration) : ces montants ont une source datée. L'ancienne ligne « Dépôt statuts au greffe : 100 000 GNF » est **désactivée** au profit de « Enregistrement au Tribunal de Commerce : 180 000 GNF » (décision validée) — désactivée et non supprimée, pour que les factures qui la référencent gardent une trace lisible
- [x] Séparation `clients.prenom_nom` → `nom_famille` + `prenoms`. **`prenom_nom` survit en accessor ET mutateur** : les 63 modèles Word non normalisés le référencent, et l'intake public l'écrit encore — le mutateur découpe plutôt que de rejeter. `$appends` le remet dans les réponses JSON. Découpe automatique journalisée (4 clients convertis, tous relus)
- [x] Les règles sont **restituées dans l'assistant** au choix du type d'acte (nature, responsabilité, capital minimum, associé unique, commissaire) : elles doivent guider la saisie, pas se découvrir au moment du blocage
- [x] `tests/Feature/ReglesSocieteTest.php` — 25 tests, **un par règle et nommé d'après elle**

**Deux constats qui ont changé la conception**

1. **`soc.forme` n'existe que dans un seul questionnaire de société** — les 10 dossiers réels en sont tous dépourvus. La première version bloquait donc les dix sur « la forme juridique doit être renseignée ». La forme est en réalité **dans le type d'acte** (`SOC-SARLU` → SARLU) : `FormeSociete::depuisCodeTypeActe()` est la source prioritaire, le questionnaire un simple repli. Vérifié : les 10 dossiers réels sont conformes, aucun blocage rétroactif.
2. **Le PV d'assemblée était facultatif de fait** : la pièce s'appelait « Déclaration RCCM **ou** PV de délibération », l'alternative annulant l'obligation de la règle 6. Scindée en deux pièces distinctes.

> ⚠️ **Le gras de la règle 4 n'est pas programmable.** PhpWord `setValue()` hérite du formatage du placeholder : mettre `${pp.nom_famille}` en gras est une consigne de **mise en page des modèles Word**, qu'aucun code ne peut imposer. Seule la mise en capitales est traitée côté données.

> ⚠️ **`SOC-DIS` (dissolution) n'est pas soumis aux règles de constitution** — bloquer une dissolution au motif d'un capital minimum serait absurde. `depuisCodeTypeActe()` retourne `null` pour les types de société qui ne constituent pas une forme précise.

### 🔄 Réintroduit — L'étape Initialisation, avant l'édition des actes (2026-08-04)

Signalé en usage : « lorsque je crée un dossier tu dois m'envoyer à l'étape initialisation pour le dépôt de l'accord et l'ajout des pièces manquantes ». Vérification : **ce n'était pas le comportement**, sur trois points.

1. **Pas d'étape Initialisation** — `creerDossier()` déposait le dossier directement en `Édition`.
2. **L'Édition mélangeait deux métiers** — `verifierEdition()` exigeait d'un bloc : objet, notaire, certificateur, pièces des personnes, accord client **et** au moins un acte. Les cinq premières conditions relèvent de la constitution du dossier.
3. **On n'atterrissait pas sur les informations** — `ETAPE_TAB['edition'] = 'documents'`, donc arrivée sur *Actes & documents*. Un `?focus=pieces` faisait défiler jusqu'aux pièces, mais depuis le mauvais onglet : un pansement sur l'absence d'étape dédiée.

S'ajoutait une incohérence de fond : les actes étaient **générés pendant la création**, donc sur un questionnaire que le client n'avait pas encore validé par son accord signé — à régénérer à la moindre correction.

- [x] `EtapeDossier` — `Initialisation` en tête, `ordre()` décalé (0…6), `label()`/`suivante()`/`precedente()`/`ordered()` mis à jour. **Aucune migration de schéma** : la colonne `dossiers.etape` portait déjà `default('initialisation')` depuis sa migration d'origine, vestige devenu utile
- [x] `DossierStepService` — `verifierInitialisation()` (les cinq contrôles de constitution) et `verifierEdition()` (au moins un acte). Les deux partagent `erreursDeConstitution()` pour ne pas diverger
- [x] **Génération des actes déplacée** à l'entrée en Édition — `ActesGeneratorService::genererActesDepuisModeles()`, extrait de `creerDossier()`. **N'écrase jamais un acte déjà présent** (correspondance par `nom`) : un renvoi en correction repasse par cette étape, et les corrections manuelles doivent survivre
- [x] `creerDossier()` dépose en `Initialisation` ; `store()` redirige vers `?tab=informations` (+ `focus=pieces`), avec un message qui dit quoi faire : « déposez l'accord du client et complétez les pièces pour passer à l'édition des actes »
- [x] `DossierPolicy` — `modifierQuestionnaire()` passe d'`Édition` à **`Initialisation`** (donc aussi `PartieController::store/destroy` et le dépôt de l'accord, déjà câblés dessus) ; `delete()` autorise les deux premières étapes ; `update()` traite le nouveau cas. `genererDocuments()` reste sur Édition + Certification
- [x] **Double contrôle assumé** : `verifierEdition()` rejoue les contrôles de constitution. Les dossiers créés avant ce changement sont déjà en Édition ou au-delà et n'ont jamais franchi d'Initialisation — sans ce garde-fou, l'un d'eux filerait en Certification sans accord client. **Vérifié sur la base réelle** : les 3 dossiers en Édition sans accord sont bien bloqués, avec le détail de ce qui manque. À retirer quand plus aucun dossier antérieur ne sera en cours
- [x] Front — `ETAPE_META.initialisation` + `'initialisation'` en tête de `ETAPE_ORDER` (ce fichier pilote le stepper de la fiche **et** de la liste) ; `ETAPE_TAB.initialisation = 'informations'` ; `getStepBlockers()` partage le cas entre `initialisation` et `edition`, en n'exigeant les actes qu'à partir de l'Édition ; pastille « étape en cours » sur l'onglet Informations
- [x] 4 tests d'avancement (naissance en Initialisation + redirection, blocage sans accord, avancement **et génération des actes à ce moment-là**, non-écrasement d'un acte corrigé) ; 3 tests de restriction réécrits (le questionnaire est désormais refusé en Édition, l'inverse d'avant)
- [x] Vérifié sur la base réelle : 7 étapes dans le stepper, les 15 dossiers existants inchangés et leurs fiches en 200

### 🐛 Corrigé — 500 sur la fiche dossier : statut de formalité orphelin (2026-08-04)

Détecté en testant les pages sur la **base réelle**, après l'audit des restrictions : `GET /dossiers/{ref}` renvoyait un **500** sur 4 dossiers — `ValueError: "cloture" is not a valid backing value for enum App\Enums\StatutFormalite`, levé par le cast Eloquent.

Cause : le cas `Cloture` a été retiré de `StatutFormalite` (l'étape de clôture par formalité ayant été supprimée) **sans migration des lignes existantes**. 14 formalités sur 28 portaient encore cette valeur.

- [x] Migration `migrer_statut_formalite_cloture_vers_retour_recu` — bascule vers `retour_recu`, l'état terminal actuel : une formalité anciennement « clôturée » était bien une démarche achevée. Irréversible (restaurer la valeur recasserait le cast, et rien ne distingue les deux cas)
- [x] Vérifié après passage : plus aucun statut orphelin, et **les fiches des 5 dossiers répondent toutes en 200**

> ⚠️ **Leçon à retenir** : retirer un cas d'enum casté par Eloquent exige *toujours* de migrer les lignes existantes. Le correctif du 2026-08-03 sur `StatutFormalite::estTerminee()` avait rendu le **code** cohérent (`match` exhaustif) mais ne pouvait rien contre des **données** portant la valeur disparue. Aucun test sur base neuve ne pouvait détecter ceci — seul un passage sur la base réelle l'a révélé.

### 🔒 Audit des restrictions d'étape — toutes les étapes (2026-08-04)

Après le correctif de la clôture, audit demandé sur les cinq autres étapes. **Le défaut était systémique** : plusieurs abilities encodaient *qui* peut agir, mais pas *quand*.

| Constat | Correctif |
|---|---|
| 🔴 **`updateQuestionnaire` n'était gardé que par `update`** — donc le questionnaire restait modifiable en Signature, Formalités et Expédition, **et l'action régénère les actes**. Une certification validée pouvait porter sur un contenu réécrit après coup ; seuls les documents déjà `est_signe_cachete` y échappaient | Nouvelle ability **`modifierQuestionnaire`**, Édition seule. Pour corriger après certification : le renvoi en correction, qui existe déjà et laisse une trace |
| 🔴 **`date_signature_client`/`notaire` étaient dans `UpdateDossierRequest`** en `sometimes\|nullable`, sans contrôle d'étape : renseignables dès l'Édition (avant toute certification) et **effaçables** par le formaliste une fois le dossier en Formalités | Sortis de la requête générique. Nouvelle ability **`enregistrerSignatures`** (étape Signature) + action et route dédiées `PATCH /dossiers/{ref}/signatures`, tracées au journal (`type = signature`) |
| 🟠 **Le raccourci `hasRole(Administrateur)` précédait le contrôle d'étape** dans `update`, `delete` et `genererDocuments`, alors qu'il venait après dans `gererFormalites`, `cloturerDocuments` et `genererCourriers` | Ordre uniformisé **là où un contrôle d'étape existe** : un administrateur ne peut plus supprimer un dossier hors Édition ni régénérer un acte à l'étape Signature ([décision #38](#8-décisions-techniques)) |
| 🟠 **`ClientController::store`/`update`/`autocomplete` n'avaient aucune autorisation**, et aucune `ClientPolicy` n'existait — or `update` reprojette le questionnaire et **régénère les actes** de tous les dossiers liés non clôturés ([décision #33](#8-décisions-techniques)) | Nouvelle **`ClientPolicy`** : création/modification réservées aux rôles pouvant ouvrir un dossier (Clerc, Notaire, Administrateur) ; `viewAny` ouvert pour l'autocomplétion. Restriction par **rôle** et non par dossier : un client peut être lié aux dossiers de plusieurs clercs |
| 🟠 **`CourrierController::index` ne filtrait pas par `Dossier::visiblePar()`** et n'appelait aucun `authorize` : tout utilisateur connecté voyait les courriers de tous les dossiers | `authorize('viewAny')` + filtre par assignation, comme `FormaliteController::index` et `GedController::index`. **Les compteurs de tête portent le même filtre** — afficher « 47 courriers » au-dessus d'une liste qui en montre 3 était un bug d'affichage autant qu'une fuite |
| 🟡 **`PartieController::store`/`destroy` passaient par `update`** : on pouvait ajouter ou retirer une partie après que la certification a validé les personnes à l'acte | Passés à `modifierQuestionnaire`, cohérent avec `updateQuestionnaire()` qui gère aussi la liste des parties |

**Point délicat : ne pas uniformiser mécaniquement.** `update` couvre les informations générales (objet, valeur, échéance, assignations), légitimes à **toutes** les étapes ouvertes — son raccourci administrateur reste donc avant le `match`, qui ne porte que sur l'assignation par étape. Seul le gel d'un dossier clôturé s'y applique. Un test de non-régression le verrouille (`test_update_reste_autorise_a_toutes_les_etapes_ouvertes`).

**Nettoyage au passage** : `UpdateDossierRequest` validait `donnees` (le questionnaire), alors que celui-ci vit dans la table `questionnaires` et n'est pas dans `Dossier::$fillable` — ces règles n'écrivaient rien et laissaient croire que cette route pouvait modifier le questionnaire.

**Front** : les boutons « Modifier le questionnaire », « Ajouter une personne », « Retirer cette personne », le dépôt de l'accord client et les actions de signature se règlent sur les nouvelles abilities. Quand l'étape est dépassée, **la raison est affichée** (« Questionnaire modifiable uniquement à l'étape Édition — passez par le renvoi en correction ») plutôt que le bouton silencieusement absent.

**Ce qui était déjà correct et a servi de modèle** : `RevisionPolicy` (étape avant tout, plus des préconditions d'état dans `valider()`/`renvoyer()`), `gererFormalites`, `genererCourriers`, et l'homogénéité de `FormaliteController`/`FactureController`. Vérifié aussi : aucune route ne permet de rouvrir un dossier clôturé.

- [x] `tests/Feature/RestrictionsEtapesTest.php` — 16 tests, un par constat, dont un **garde-fou de structure** : chaque étape de `EtapeDossier` doit être refusée par au moins une ability mutante, sinon une étape ajoutée plus tard autoriserait tout
- [x] `ClientCreationTest` corrigé : il créait un `User` sans aucun rôle, ce que `ClientPolicy` refuse désormais à juste titre

### 🔄 Refondu — La clôture passe de la configuration à l'inventaire (2026-08-04)

**L'approche « documents obligatoires configurés par type d'acte » est abandonnée.** Elle reposait sur une prémisse devenue fausse : `modeles_actes.obligatoire_cloture` (+ son équivalent courriers) déclarait à l'avance, modèle par modèle, ce qui devrait exister à la clôture. Or le workflow **produit lui-même** toutes les pièces du dossier — pièces d'identité à la création, actes à l'édition, accord client, justificatifs de formalités, courriers à l'expédition, reçus de paiement. Cette déclaration dupliquait une vérité déjà connue, et pouvait la contredire : un modèle coché obligatoire mais jamais généré bloquait la clôture sans recours, un modèle décoché laissait passer un acte manquant.

Constat concret : sur `SOC-2026-0009`, l'ancien onglet Clôture affichait **5 éléments** (les seuls documents marqués `est_requis`) alors que le dossier compte **19 pièces** réparties sur 5 rubriques.

**Supprimé**

- [x] Colonnes `obligatoire_cloture` sur `modeles_actes` et `modeles_courriers` (migration `drop_obligatoire_cloture_from_modeles_tables`)
- [x] Page `Paramètres > Clôture` (`Parametres/Cloture.jsx`), `ParametresController::cloture()` + `bulkObligatoireCloture()`, routes `GET /parametres/cloture` et `POST /parametres/cloture/bulk`, onglet et KPI « Docs obligatoires »
- [x] `ModeleActe::synchroniserDocumentsRequis()` et `ModeleCourrier::synchroniserCourriersRequis()` — la synchronisation rétroactive de `est_requis` (ajoutée le 2026-07-28) n'a plus d'objet
- [x] Case « Obligatoire à la clôture » et badge cadenas dans `Modeles/Index.jsx`, règles de validation des deux contrôleurs, et l'alimentation de `est_requis` aux trois sites de création
- [x] Migration `clear_est_requis_on_actes_et_courriers` — ⚠️ `est_requis` est **surchargé** : notion morte sur les actes et courriers, mais **bien vivante** sur les pièces de `Partie` et de `Formalite` où elle signifie « pièce à fournir » (lue par `piecesChecklist()`). La migration filtre sur `documentable_type` ; vérifié en base après passage : 0 sur les actes et courriers, 3/3 et 54/54 préservés sur parties et formalités

**Ajouté**

- [x] `App\Enums\RubriqueCloture` — six rubriques ordonnées (Actes, Accord du client, Pièces des parties, Pièces des formalités, Courriers, Facturation). `pourDocument()` classe par `match` **exhaustif** sur `documentable_type` et non sur `categorie` : la catégorie d'un acte vient de `ModeleActe.type_document`, saisi librement (`dnsv`, `rccm`, `attestation`…), alors que le type de rattachement est un ensemble fermé de trois classes — un quatrième documentable lèvera une erreur tant qu'il n'aura pas été classé
- [x] `App\Services\InventaireClotureService` — assemble l'inventaire depuis **trois modèles de stockage** (`DocumentFichier` polymorphe, `Courrier`, `Recu`, ces deux dernières ayant leur propre table, héritage antérieur au module GED unifié) et normalise tout à une forme unique. `pour()`, `piecesNonVerifiees()`, `estCompletementVerifie()`, `progression()`. **Source unique de l'onglet Clôture et de la GED**, pour qu'ils ne puissent pas diverger sur le rangement
- [x] Table polymorphe **`cloture_verifications`** + modèle `ClotureVerification` — plutôt que deux colonnes réparties sur trois tables : poser des colonnes de clôture sur `recus` serait déplacé, et une quatrième famille de pièces exigerait une migration. Enregistre `verifie_par_id` et `verifie_at` (valeur probatoire), dévérifier = supprimer la ligne
- [x] `ClotureController` — `verifier()` / `retirerVerification()` / `verifierRubrique()` (« Tout vérifier » : sur vingt pièces, cocher une par une est punitif). Autorisé par `DossierPolicy::cloturerDocuments` (Notaire + Formaliste + Admin, étapes Expédition/Clôturé) **et** contrôle que la pièce appartient bien au dossier de l'URL — sans quoi l'accès à un dossier permettrait de cocher les pièces d'un autre. Le type est un mot court (`document`/`courrier`/`recu`), jamais un nom de classe venant du client
- [x] `DossierStepService::verifierExpedition()` — bloque tant qu'une pièce n'est pas vérifiée, message groupé par rubrique
- [x] `resources/js/Components/Dossiers/ClotureTab.jsx` — inventaire par rubrique, bandeau « X/Y pièces vérifiées et classées », case à cocher par pièce avec l'auteur et la date, « Tout vérifier » par rubrique. Les rubriques vides restent affichées (« aucune pièce de formalité » est une information), et une pièce sans fichier figure à l'inventaire — la masquer cacherait précisément ce qui manque
- [x] **GED rangée à l'identique** — `GedController` + `Ged/Index.jsx` : accordéon dossier > rubrique. Effet de bord bénéfique : les courriers et les reçus entrent enfin dans la GED, dont ils étaient absents bien qu'étant des pièces du dossier. Le filtre technique par `categorie` est remplacé par un filtre par rubrique
- [x] `DossierController::index()` — `peutAvancer` pour l'Expédition passe par `estCompletementVerifie()`, calculé seulement pour les dossiers de la page réellement à cette étape (l'inventaire est impossible à obtenir en `withCount`). Évite de rouvrir la divergence serveur/liste corrigée le 2026-08-03
- [x] `getStepBlockers()` (`Dossiers/Show.jsx`) — troisième miroir de la règle, mis à jour : lit `clotureProgression` fourni par le serveur plutôt que de réassembler l'inventaire côté client
- [x] `tests/Feature/ClotureInventaireTest.php` — 14 tests : les six rubriques dans l'ordre, rubriques vides conservées, accord client distinct des actes, catégorie d'acte inconnue toujours classée, pièce sans fichier présente, blocage puis acceptation de la clôture, dossier vide qui se clôture, traçabilité (qui/quand), retrait de vérification, « tout vérifier » limité à sa rubrique, cloisonnement entre dossiers (403), Rédacteur refusé, type de pièce inconnu rejeté
- [x] `AvancementEtapesTest` — les trois tests de l'ancienne règle d'Expédition réécrits sur la nouvelle

**Restrictions de l'étape — audit et corrections**

Audit demandé après la refonte. **Rien ne figeait un dossier clôturé** : les seuls garde-fous existants étaient `ClientProjectionService` (qui saute correctement les dossiers clos) et les scopes `enCours()`.

- [x] **`DossierPolicy::estFige()`** — un dossier `Cloture` n'accepte plus aucune modification de son contenu. Vérifié **avant** le raccourci administrateur de chaque ability, contrairement aux contrôles de rôle : c'est une propriété de l'état du dossier, pas une question de permission. Appliqué à `update`, `delete`, `genererDocuments`, `gererFormalites`, `gererFacturation`. La consultation reste ouverte — figer n'est pas masquer
- [x] **`gererFacturation` n'avait aucun contrôle d'étape** : un comptable pouvait enregistrer un paiement sur un dossier déjà clôturé, anomalie comptable pure
- [x] **`cloturerDocuments` autorisait l'étape `Cloture`** : une fois le dossier clos, on pouvait encore retirer la vérification d'une pièce ou déposer une nouvelle version signée — exactement l'altération silencieuse qu'une clôture doit interdire. Le contrôle a lieu **à l'Expédition**, pas après
- [x] **Le raccourci administrateur précédait le contrôle d'étape dans `cloturerDocuments`** : un administrateur pouvait donc vérifier des pièces sur un dossier encore en Édition. L'ordre est désormais celui de `gererFormalites()` / `genererCourriers()` — l'étape d'abord, le rôle ensuite
- [x] `ClotureTab` annonce « Dossier clôturé — l'inventaire est figé » au lieu de désactiver les cases sans explication
- [x] Vérifié sans faille : `DossierStepService::reculer()` n'est atteignable que depuis le renvoi en correction d'une certification (Révision → Édition) — **aucune route ne permet de sortir un dossier de Clôturé**, c'est volontaire. Et `avancer()` déléguant à `update()`, le gel le refuse désormais explicitement au lieu de compter sur `suivante() === null`
- [x] 5 tests supplémentaires : dossier clos figé, administrateur inclus dans le gel, vérification impossible avant l'Expédition, « Tout vérifier » soumis au gel, et les cinq abilities mutantes refusées sur un dossier clos alors que `view` reste autorisée

**Conservé de l'approche précédente (2026-07-24)**

- [x] `document_fichiers.est_signe_cachete`/`signe_cachete_at`/`signe_cachete_par_id` et `DocumentController::televerserSigne()` — la distinction version brouillon / version finale revenue du circuit papier reste utile, elle est simplement affichée comme un badge dans l'inventaire au lieu de piloter le blocage
- [x] **Verrouillage serveur** : `abort_if($document->est_signe_cachete, 403, ...)` dans `DocumentController::update/regenerer/destroy/restaurerVersion`
- [x] `DossierPolicy::cloturerDocuments()` — inchangée, elle autorise désormais la vérification
- [x] `document_versions.hash_sha256` — empreinte de toutes les versions (valeur probatoire)


### 🏛️ Refondu — Modification de société : registre, multi-modifications, actes conditionnels (2026-08-11)

Source : notes de l'étude sur le déroulé réel d'une modification (§3.2), recoupées avec les
tableaux 8 à 11 du CR de juillet 2026. La création de société était terminée ; la modification
avait été ébauchée quand l'information métier manquait et tenait en **six champs** —
`soc.denomination` en texte libre, `soc.rccm`, un `modif.type` à choix unique,
`modif.valeur_parts_cedees`, une zone de texte et une case à cocher « fiche de modification ».

**Cinq défauts que l'audit du code a révélés, au-delà de ce qui était signalé :**

| Constat | Correctif |
|---|---|
| 🔴 **Aucun modèle d'acte n'existait pour `SOC-MOD`** : un dossier de modification arrivait en Édition sans aucun document à corriger, alors que la procédure en produit jusqu'à cinq | 6 entrées seedées (`acte_cession`, `pv_modification`, `dnsv`, `statuts_maj`, `declaration_rccm`, `page_garde`), inactives en attendant les `.docx` |
| 🔴 **La génération ne savait pas filtrer** : elle prenait tous les modèles du type d'acte, donc un transfert de siège recevait un acte de cession vide et une DNSV sans objet | `ActesGeneratorService::typesDocumentsRetenus()`, **pour `SOC-MOD` seulement**, via les slugs de `documentsRequis()`. Aucune colonne ajoutée : `modeles_actes.type_document` portait déjà ce vocabulaire |
| 🔴 **Le droit de cession de 2 % portait sur 0 GNF** : `deduireAssiette()` cherchait `capital_chiffres`, `prix`… alors que les clés réelles sont **préfixées** (`soc.capital_chiffres`) — aucune assiette n'était donc jamais déduite, pour aucun type d'acte | Clés réelles ajoutées, et `modif.valeur_parts_cedees` testée **en premier** pour un `SOC-MOD` : l'assiette est la valeur des parts, jamais le capital social |
| 🔴 **Les tarifs de modification étaient posés sur tous les types de société** : une constitution SARLU se voyait facturer « Enregistrement des statuts **mis à jour** » et une DNSV | Colonne `baremes.condition_modification` + prédicat partagé `Bareme::estApplicableA()`, consommé par la facturation **et** la génération de formalités. Seeder corrigé, lignes hors périmètre **désactivées et non supprimées** |
| 🟠 **`ReglesSocieteService::modificationStatutaire()` était du code mort** — impact et documents calculés, jamais affichés | Exposé dans l'assistant (encart sous les cases) **et** dans l'onglet Informations |

**Décisions validées** : plusieurs modifications par dossier · table `societes` activée en
registre · les 3 étapes de l'assistant conservées, la structuration se faisant par cartes ·
champ `fiche_modification` supprimé (le questionnaire structuré le remplace).

#### Le registre des sociétés

- [x] **`societes` cesse d'être une table morte.** Elle existait depuis le 2026-06-29 sans
  controller, route ni seeder (§ « Problèmes connus ») : les dénominations ne vivaient que dans
  `questionnaires.donnees`, si bien qu'ouvrir une modification obligeait à retaper la
  dénomination, la forme, le capital et le siège d'une société que l'étude avait constituée
- [x] `dossiers.societe_id` (« ce dossier porte sur cette société ») en `nullOnDelete` —
  supprimer une fiche ne doit jamais emporter un dossier notarial. ⚠️ **Deux relations à ne pas
  confondre** : `Dossier::societe()` (belongsTo, les trois procédures) et
  `Dossier::societeConstituee()` (hasOne via `societes.dossier_id`, la constitution seule)
- [x] `Societe::depuisQuestionnaire()` / `versQuestionnaire()` — les **deux sens** de la
  traduction colonne ↔ clé `soc.*`, en un seul endroit. Rôle exactement symétrique de
  `ClientProjectionService` pour les personnes ([décision #33](#8-décisions-techniques)) :
  la fiche est la source de vérité, `donnees` n'en est qu'une projection. Miroir JavaScript dans
  `resources/js/lib/societeFields.js`, à faire évoluer avec lui — **verrouillé depuis le
  2026-09-30** par `PariteProjectionSocieteTest`, qui lit les deux tables et les compare.
  ⚠️ Cette ligne et le tableau de CLAUDE.md donnaient `resources/js/data/societeFields.js`,
  un chemin qui n'a jamais existé
- [x] `SocieteController` (`autocomplete`, `show`, `store`, `update`) + `SocietePolicy`, calqués
  sur `ClientController`/`ClientPolicy`. **Pas de `destroy`** : supprimer une fiche référencée
  casserait la projection `soc.*` des dossiers, donc leurs actes — une société hors périmètre est
  désactivée (`actif = false`)
- [x] **Différence assumée avec la fiche client** : corriger une fiche société ne reprojette
  **rien**. La projection d'un dossier est figée au rattachement et n'évolue que par une
  modification statutaire — laquelle est l'objet d'un dossier, avec son PV, sa certification et
  ses formalités. Réaligner en silence contournerait ce circuit
- [x] `ayelema:societes-backfill`, **dry-run par défaut** (comme `brouillons-purger`). Vérifié
  sur la base réelle : **11 fiches créées, 12 dossiers rattachés, 0 doublon**, et relance
  idempotente (0 création). Les doublons de dénomination sont **signalés, jamais fusionnés** —
  fusionner deux fiches notariales est une décision de l'étude, pas d'un script
- [x] `SocieteMutationService`, appelé à l'entrée en **Expédition** : nouveau siège, capital,
  parts, objet, gérance portés au registre, avec un `JournalActivite` détaillant chaque champ.
  Le choix du moment se défend — avant les Formalités la modification n'est pas opposable, à la
  Clôture il serait trop tard (un dossier peut rester des semaines en Expédition pendant
  lesquelles la fiche mentirait)
- [x] Une **cession de parts ne modifie pas la fiche** : elle change les associés, pas les
  caractéristiques de la société. Le registre ne tient pas de table des associés — lui en
  inventer une dupliquerait ce que `Partie` porte déjà

#### Plusieurs modifications par dossier

- [x] **`modif.type` (choix unique) → `modif.types` (tableau)**, migration de données
  idempotente. Une même assemblée décide couramment une cession, un nouveau gérant et un
  transfert de siège, constatés par **un seul** procès-verbal : le choix unique obligeait à
  ouvrir un dossier par changement
- [x] Pas de `down()` destructif : `depuisLibelles()` accepte les deux formes, donc un retour
  arrière du code fonctionne sans retour arrière des données. Reconvertir un tableau de trois
  types en champ unique en perdrait deux
- [x] `TypeModificationStatutaire::documentsRequisPour(array)` — **union** et non concaténation,
  triée selon l'ordre de rédaction (`ORDRE_DOCUMENTS`) pour ne pas dépendre de l'ordre des clics
- [x] Nouveau type de champ **`checkbox_group`**, rendu dans `Create.jsx` **et** dans la modale
  d'édition de `Show.jsx` — un type géré d'un seul côté rendrait la valeur non modifiable après
  création. Composant partagé `Components/ui/choix-multiple.jsx`
- [x] `showIf` gagne `includes` / `includesAny`, et traite le **tableau vide comme une absence de
  choix** : `[]` étant truthy en JavaScript, un groupe vidé laissait ses champs dépendants
  affichés et « Suivant » actif

#### Septième type : la diminution de capital

- [x] `TypeModificationStatutaire::CapitalDiminution` — les notes de l'étude sont explicites :
  « Augmentation de capital : une DNSV est établie. **Diminution de capital : aucune DNSV n'est
  requise dans ce cas.** » Cette asymétrie est portée par `exigeDnsv()`, méthode propre plutôt
  que déduite de `documentsRequis()` : elle conditionne aussi le barème DGI et le bloc de champs
- [x] `documentsRequis()` gagne **`declaration_rccm`**, dérivé de `impacteRccm()` : les notes
  comptent le RCCM parmi les actes **édités** d'une cession, pas seulement parmi les formalités
- [x] **Règle 1 appliquée à la modification** : réduire le capital d'une SA sous 140 M GNF est
  refusé. Ce garde-fou n'existait que pour la constitution — on obtenait donc par réduction ce
  qu'elle interdisait. Une réduction totale est refusée avec renvoi vers la dissolution

#### Le questionnaire, de 6 à 73 champs répartis en 15 sections

- [x] **Société concernée** — marqueur `societePicker`, `SocietePicker` + `ModalNouvelleSociete`.
  Les champs `soc.*` sont masqués et remplis par la fiche dès qu'elle est rattachée, comme les
  champs d'identité d'un client lié. Le picker affiche une carte de synthèse **et propose
  d'importer les associés et gérants du dossier de constitution** : pour une cession, le cédant
  est presque toujours un associé déjà fiché, et le proposer garantit que c'est la **même** fiche
  client, non un doublon concurrent
- [x] **Assemblée générale** (`ag.*`) — nature, date, heure, lieu, présidence, quorum, parts
  représentées, **date d'effet** (souvent ≠ date d'AG), résolutions. Aucun de ces champs
  n'existait, alors que le PV est produit dans tous les cas
- [x] Un bloc par type de modification, conditionné par `includes` : cession (cédants,
  cessionnaires, agrément, **répartition après**), siège, augmentation (souscripteurs, banque,
  versement → DNSV), diminution (**sans DNSV**), gérance (sortant/entrant), objet social
- [x] Le **capital après** n'est jamais saisi : il se déduit du capital actuel et du montant de
  l'opération — statuts, PV et DNSV doivent porter le même chiffre
- [x] `FORMES_SOCIETE` exportée : les questionnaires portaient chacun leur copie de **sept**
  formes, où **SCS et SAU** (ajoutées en juillet 2026) n'étaient jamais entrées.
  `Societe::formeLabel()` délègue désormais à `FormeSociete::label()` — son `match` local
  ignorait ces trois formes et les affichait sous leur sigle brut
- [x] Nouveaux rôles et pièces (`Partie`) : `cedant`, `cessionnaire`, `souscripteur`,
  `gerant_entrant`. Le `in_array` en dur devient une table `JEU_PAR_ROLE`. **Pas de pièces** pour
  `gerant_sortant` ni la présidence de séance : ils sont mentionnés à l'acte, ils n'apportent
  rien (un gérant révoqué, a fortiori décédé, ne fournit plus de justificatif).
  `DossierController::store()` dérive « a des pièces à fournir » de la checklist elle-même, au
  lieu d'une liste de rôles recopiée

#### Deux correctifs trouvés en vérifiant sur la base réelle

1. 🐛 **La règle 4 signalait une société en doublon d'elle-même.** `SOC-2026-0010`
   (constitution de MICH SARL) était en conflit de dénomination avec `SOC-2026-0012`, la
   **modification** de cette même société. `verifierDenominationUnique()` ne compare plus que les
   dossiers de **constitution** (`FormeSociete::depuisCodeTypeActe() !== null`) — un dossier de
   modification porte le nom de la société qu'il traite, ce n'est pas un homonyme.
2. 🐛 **Le `with('dossier:id,reference')` de ce même correctif désarmait la règle** : sans
   `type_acte_id` dans la sélection, Eloquent ne résout pas `dossier.typeActe`, la relation
   revient à `null` et le filtre écartait *tous* les dossiers, vrais homonymes compris. Deux
   tests verrouillent les deux sens.

> ⚠️ **Le dictionnaire de balises annonçait une convention qu'aucun code n'appliquait.**
> « Toute date a la variante `_jma` » y figure depuis l'origine, sans qu'aucun `_jma` ne soit
> produit pour les champs du questionnaire : un modèle normalisé selon la documentation laissait
> `${ag.date_jma}` littéral dans l'acte. Désormais dérivée pour tout champ au format JJ/MM/AAAA,
> avec la variante `_lettres`. Un **choix multiple** est aussi écrit comme énumération
> (`${modif.types}`) : la valeur étant un tableau, le moteur la routait vers `remplirBlocRepetable()`,
> qui ignore les items non-tableaux — la balise restait littérale.

- [x] `dictionnaire_balises.md` — section « 10 bis » : `modif.*`, `ag.*`, `gerant_sortant.*`,
  `gerant_entrant.*`, blocs répétables, et le mapping des cinq modèles. **Le piège documenté en
  tête** : `soc.*` porte l'état **avant**, `modif.*` l'état **après** — les statuts mis à jour
  doivent porter l'après
- [x] `tests/Feature/ModificationSocieteTest.php` (39 tests) et `RegistreSocietesTest.php`
  (20 tests), un par règle et nommé d'après elle. Les cas décisifs sont ceux d'**asymétrie** —
  ce qu'une modification produit et ce qu'une autre ne produit pas —, plus deux tests de
  non-régression : les modèles d'un `SOC-SARLU` ne sont pas filtrés, un barème sans condition
  reste applicable partout
- [x] Vérifié sur la base réelle : les **17 fiches dossiers répondent en 200**, le dossier
  `SOC-2026-0012` a bien migré vers `modif.types`, il est rattaché à sa fiche registre, le
  barème DNSV est retenu et le droit de cession écarté, et la génération retiendrait
  `pv_modification / dnsv / statuts_maj / declaration_rccm / page_garde` — **pas** l'acte de
  cession

**Reste à brancher** : les gabarits `.docx` (acte de cession, PV d'AGE, statuts mis à jour, DNSV,
déclaration RCCM, page de garde) ne figurent pas dans `Documents reçus/`, qui n'en contient que
les **deux lettres de transmission** (déjà seedées). Les entrées de modèles existent, inactives,
prêtes à recevoir leur fichier depuis *Modèles d'actes*.

#### 🐛 Correctif du même jour — modifications incompatibles

Signalé en testant l'écran livré : quatre cases cochées ensemble, dont **Augmentation + Diminution
de capital** et **Gérant statutaire + non statutaire**. Rien ne l'empêchait, ni le formulaire ni le
serveur. Deux combinaisons se contredisent, et la première **corrompait silencieusement le registre**.

| Constat | Correctif |
|---|---|
| 🔴 **Augmentation + Diminution écrasaient le capital au registre.** Les deux écrivent `capital_chiffres` ; `SocieteMutationService` fusionnait type par type, donc `CapitalDiminution` — déclaré **après** dans l'enum — l'emportait. **L'ordre de déclaration de l'enum décidait du capital de la société**, sans le moindre avertissement. Le questionnaire produisait de son côté deux « capital après » contradictoires, calculés indépendamment depuis le même capital de départ | `TypeModificationStatutaire::incompatiblesAvec()` |
| 🔴 **Gérant statutaire + non statutaire décrivaient le même changement.** Le questionnaire n'a qu'un seul bloc de gérance (un sortant, un entrant) : les deux cases qualifiaient donc le même fait de deux façons exclusives. `impacteStatuts()` étant une union, des **statuts mis à jour étaient produits** que le cas non statutaire ne justifie pas | idem |
| 🟠 **Décocher une modification ne purgeait pas ses champs.** Cocher *Cession*, saisir 25 000 000 en valeur des parts, décocher : la valeur restait dans `donnees` et `deduireAssiette()` la retenait **en priorité** — la facture portait donc cette assiette sur un dossier sans cession. Le même travers existait ailleurs : les champs `ger.*` d'une SARLU restaient soumis après avoir décoché « le gérant est une personne différente » | `purgerChampsInvisibles()` |

**Trois barrières, pas une** — le formulaire n'est pas le seul chemin vers
`questionnaires.donnees` (`PATCH /dossiers/{ref}/questionnaire`, conversion d'une demande externe,
brouillon antérieur, migration `modif.type → modif.types`) :

1. **Saisie** — `ChoixMultiple` grise l'option exclue, motif en infobulle, et affiche une ligne
   d'avertissement nommant la paire. ⚠️ **Une option déjà cochée n'est jamais grisée** : sans cette
   exception, une sélection déjà en conflit serait un cul-de-sac, chacune désactivant l'autre.
   Logique extraite en fonctions pures dans `resources/js/lib/exclusionsChoix.js` — vérifiable sans
   rendu, le composant n'étant plus qu'un afficheur. La table d'exclusions est **dérivée de la prop
   `typesModification`** : la règle n'est jamais redéclarée en JavaScript. Câblée dans les **deux**
   rendus (assistant *et* modale d'édition) — d'où l'ajout de `typesModification` aux props de
   `DossierController::show()`.
2. **Avancement** — `ReglesSocieteService::verifierIncompatibilites()`, contrôlé **en premier et
   seul** : tant que la sélection se contredit, les contrôles de détail porteraient sur des blocs
   qui n'ont pas à coexister et noieraient le vrai problème.
3. **Registre** — `SocieteMutationService::fusionnerChangements()` **détecte les collisions** au
   lieu de laisser le dernier écraser. Une colonne réclamée avec deux valeurs différentes est
   **écartée** (ni la première, ni la dernière — les deux seraient arbitraires) et le refus est
   journalisé nommément. Les autres colonnes s'appliquent : un conflit sur le capital ne doit pas
   empêcher d'enregistrer le transfert de siège décidé par la même assemblée. Deux types proposant
   la **même** valeur ne sont pas un conflit (les deux changements de gérant écrivent le même bloc
   `direction`).

- [x] **« Répartition du capital après » sort du bloc cession** : elle s'affiche pour les **trois**
  opérations qui changent qui détient quoi — cession, augmentation (parts nouvelles), diminution
  (parts annulées). Et elle est **déplacée après** les blocs de capital : on ne renseigne la
  répartition finale qu'une fois connu de combien le capital varie. Clé inchangée, aucune migration
- [x] `purgerChampsInvisibles()` appliquée **à la soumission uniquement** (création et édition du
  questionnaire), et à `buildPartiesPayload()` — sans quoi une cession décochée créerait encore ses
  cédants et cessionnaires. **Jamais sur un brouillon** : il doit conserver une saisie mise de côté
  pour qu'en recochant la case le clerc retrouve ses valeurs
- [x] **Décision** : pas de type « coup d'accordéon » (réduction puis augmentation immédiate) pour
  l'instant. S'il se présente, ce sera un type dédié portant **un** capital final — pas deux cases
  qui se contredisent
- [x] 15 tests ajoutés, dont un **invariant de symétrie** : si A exclut B, B doit exclure A —
  faute de quoi l'exclusion dépendrait de l'ordre des clics. Plus la non-régression : trois
  modifications compatibles (cession + siège + gérant) restent conformes
- [x] Vérifié sur la base réelle : **aucune nouvelle anomalie** sur les 12 dossiers de société, les
  17 fiches toujours en 200, et le scénario de cul-de-sac contrôlé sur la table d'exclusions réelle

### 🔑 Jeton CSRF manquant, et choix de société posé en clair (2026-08-11)

#### 🔴 « Votre session a expiré » alors qu'elle était valide

Signalé en cliquant « Ajouter au registre ». Cause : **aucune balise `<meta name="csrf-token">`**
dans `app.blade.php`, et `bootstrap.js` ne configurait aucun en-tête de jeton. Les appels axios ne
reposaient donc que sur le cookie `XSRF-TOKEN` posé par Laravel — dès qu'il manquait ou avait expiré
(page laissée ouverte, cookie purgé), la requête partait sans jeton, Laravel répondait **419 avec sa
page HTML** d'erreur, et l'appelant, ne trouvant pas de JSON exploitable, en concluait à une session
expirée. Reproduit : `POST /societes` sans jeton → 419 + HTML.

- [x] Balise `csrf-token` dans le layout, et `X-CSRF-TOKEN` posé en en-tête axios par défaut. Le
  jeton de la balise est stable pour la durée de la page et ne dépend d'aucun cookie
- [x] Concerne **tous** les appels axios de l'application (création de société ou de client depuis
  l'assistant, dépôt d'une pièce constitutive), pas seulement celui qui a révélé le défaut

#### ✨ Du registre ou hors registre — le choix, posé en premier

La modale « Nouvelle société au registre » rendait le choix implicite : il fallait chercher, ne rien
trouver, puis penser à l'ouvrir. Or le clerc sait dès le départ s'il traite une société que l'étude a
constituée ou celle d'un confrère.

- [x] `Components/Societes/ChoixSociete.jsx` — deux options en clair, **dans la page** et non dans
  une fenêtre qui masque la saisie : *Société de notre registre* (sélecteur, informations et dossier
  constitutif repris) ou *Société hors registre* (champs `soc.*` saisis dans le dossier)
- [x] Une fiche rattachée impose son mode et désactive l'autre : proposer « hors registre » alors
  qu'une société est liée n'aurait pas de sens, et le détachement est déjà offert par le sélecteur
- [x] En mode registre **sans fiche choisie**, les champs `soc.*` sont masqués : le sélecteur *est*
  la saisie, et les afficher vides sous lui inviterait à une double saisie dont l'une serait perdue
- [x] `ModalNouvelleSociete` n'est plus montée dans l'assistant
- [x] **Le pendant serveur, qui manquait** : une modification sur une société hors registre crée
  désormais sa fiche. Sans cela, la saisie n'aurait servi qu'une fois et le dossier suivant l'aurait
  redemandée. `dossier_id` reste **nul** — ce dossier ne constitue pas la société — ce qui maintient
  l'exigence de son dossier constitutif. Deux tests verrouillent les deux sens

### 🗺️ Référentiel de lieux et contrôles de cohérence sur les identités (2026-08-12)

`ClientController::regles()` ne vérifiait que des **types** : une pièce pouvait expirer avant d'avoir
été délivrée, une naissance être postérieure à la pièce, un régime matrimonial être renseigné pour un
célibataire. Et le triplet ville/commune/quartier était en saisie libre à **dix endroits**.

**Ce n'était pas théorique** — les valeurs déjà en base : `Forecariah` enregistré comme **commune**
(c'est une préfecture), `Kountia` comme **quartier de Conakry** (il est à Dubréka), `GBESSIA` comme
commune (c'est un quartier de Matoto).

#### 🔴 Le défaut qui rendait tous ces contrôles invisibles

`bootstrap/app.php` réduisait le rendu JSON au seul préfixe `api/*` — qu'**aucune** route du projet
n'utilise :

```php
$exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*'));
```

Ce prédicat **remplace** l'heuristique par défaut de Laravel (`expectsJson()`), il ne s'y ajoute pas.
Toute erreur de validation partait donc en **redirection HTML**, y compris pour les appels XHR :
mesuré, `POST /clients` invalide renvoyait un **302 text/html**. Conséquence — la branche
`status === 422` de **toutes** les modales en axios (nouveau client, nouvelle société, dépôt de
pièce) était du code mort, aucune erreur de champ ne s'est jamais affichée, et le HTML reçu était
même interprété comme une session expirée.

- [x] `expectsJson()` rétabli, `api/*` conservé pour un futur préfixe d'API. `POST /clients`
  invalide renvoie désormais **422 + `errors`**

#### Le référentiel — une table, trois niveaux

- [x] `lieux` **auto-référencée** (`parent_id`, `niveau`, `nom_normalise`, `a_verifier`, `actif`) :
  un seul écran, un seul point d'entrée, un seul composant. La hiérarchie guinéenne est à profondeur
  variable, un quatrième niveau ne coûtera rien
- [x] **Unicité relative au parent** : « Matam » est une commune de Conakry **et** une préfecture —
  une unicité globale l'aurait interdit
- [x] `App\Support\Normalisation::comparable()` — extraite de `Societe::normaliserDenomination()`,
  qui y délègue désormais. Elle **retire les accents** : « Forécariah » et « Forecariah » sont le même
  lieu. La règle 4 en devient légèrement plus stricte, ce qui va dans son sens
- [x] **La valeur stockée reste le nom**, jamais l'identifiant : aucune migration de
  `questionnaires.donnees`, et les balises `${soc.siege_quartier}` fonctionnent inchangées. Un acte
  signé garde le nom qui était le bon ce jour-là
- [x] `LieuSeeder` — **34 villes** (Conakry + 33 préfectures), **38 communes**, **54 quartiers**.
  ⚠️ Les quartiers portent `a_verifier = true` : leur liste n'est ni garantie exhaustive ni garantie
  à jour, et une donnée administrative fausse présentée comme sûre serait pire que du texte libre.
  `firstOrCreate` et non `updateOrCreate` : une relance ne remet pas à « à vérifier » ce que l'étude
  a validé — vérifié
- [x] `ayelema:lieux-rapprocher` — **dry-run par défaut**. Sur la base réelle : 37 valeurs conformes,
  5 écarts nommés, avec **suggestion** pour les fautes de frappe (« Almanya » → Almamya, « Lambagni »
  → Lambanyi). Seuil de ressemblance **relatif à la longueur** : un seuil fixe rapprochait « Kountia »
  de « Koubia », deux lieux sans rapport. `--appliquer` **vide** le champ mal placé plutôt que de
  deviner où reposer la valeur, et ne touche **jamais** aux questionnaires — ils alimentent des actes
  déjà produits

#### La cascade et les autorisations

- [x] `LieuSelect` — un composant **par niveau**, parce que le triplet est déclaré comme trois champs
  distincts à dix endroits : les regrouper aurait imposé de migrer `donnees` et de toucher aux
  balises Word. Changer la ville **réinitialise** commune et quartier, sans quoi on garde une commune
  orpheline — l'incohérence même qu'on supprime
- [x] Un parent manquant **neutralise** le champ au lieu de le remplir : le point d'entrée renvoie
  `[]` plutôt que les 54 quartiers du pays
- [x] Une valeur héritée hors référentiel reste **visible et sélectionnée**, signalée — sinon ouvrir
  une fiche ancienne l'effacerait en silence
- [x] Ajout en un clic (`peuventOuvrir()`, même ensemble que `ClientPolicy`), **jamais** sans
  authentification : l'intake public recevra le référentiel dans ses props. Vérifié par test
- [x] Correction/désactivation réservées à l'**administrateur** : ajouter est un geste de saisie,
  corriger le référentiel est un acte d'administration

#### Les contrôles de cohérence

- [x] Dates : naissance ni future ni avant 1900 · pièce délivrée ni future ni avant la naissance ·
  expiration postérieure à la délivrance
- [x] **Paires indissociables** : un type de pièce sans numéro ne prouve rien, un numéro sans type ne
  se vérifie pas
- [x] `regime_matrimonial` `prohibited_unless` marié — et le champ **disparaît** du formulaire sinon,
  plutôt que d'accepter une saisie que le serveur refuse
- [x] Personne morale : `representant_legal` **requis** — l'acte le nomme, et c'est lui qui signe
- [x] Téléphone guinéen (`6XX XX XX XX`, `+224`/`00224` et séparateurs tolérés)
- [x] **Pièce expirée : avertissement seul** (choix retenu) — `Client::pieceExpiree()` et
  `avertissements()`. L'étude consigne la situation réelle avant de demander un renouvellement ; la
  cohérence des dates entre elles, elle, décrit une saisie impossible et reste bloquante
- [x] Messages réécrits là où Laravel se lit mal (`before:today` interpolait « antérieure au today »)
- [x] **Pays de résidence verrouillé** — `ChampVerrouille` : la valeur vaut « République de Guinée »
  sur la totalité des fiches, et la laisser en saisie libre l'exposait à une modification par
  inadvertance sur une donnée qui figure dans les actes. Verrouillé, **pas supprimé** : un clic
  délibéré le déverrouille, car un client peut résider à l'étranger. Appliqué à la fiche client et
  aux **9 champs `pays`** des questionnaires, via le `readonly` déjà prévu par le moteur
#### 🔴 Le régime matrimonial était du texte libre

Signalé à l'usage. Mesuré en base : **quatre orthographes pour deux régimes** — « Communauté de
biens », « Communaté de bien » (deux fautes), « Séparation », « Séparation de biens ». Les modèles
Word substituant la valeur brute, la faute partait **telle quelle dans les actes authentiques**, et
un client était marié sous « Communaté de bien ».

Ce n'était pas un oubli de conception mais d'application : `situation_matrimoniale` était **déjà**
un `select` à 10 endroits ; seul le régime est resté en `type: 'text'` dans ses 8 déclarations.

- [x] `Client::REGIMES_MATRIMONIAUX` (4 régimes du socle civiliste) et
  `Client::SITUATIONS_MATRIMONIALES` — le serveur fait autorité. ⚠️ Je ne garantis pas que ces
  quatre régimes soient tous praticables en Guinée, ni lequel s'applique à défaut de contrat : la
  liste est à **un seul endroit**, corrigeable en une ligne
- [x] Les **8 déclarations** du régime passent en `select`, et les **10 de la situation** cessent de
  recopier leurs options — même défaut que celui déjà corrigé sur `FORMES_SOCIETE`, dont le
  commentaire disait « les deux formes ajoutées n'y sont jamais entrées ». Le `placeholder`
  « Communauté de biens / Séparation de biens » disparaît : il n'annonçait que deux valeurs sur
  quatre, ce qui explique probablement les saisies observées
- [x] **Trois règles complémentaires** sur le régime, et non redondantes : `required_if` (l'acte le
  nomme), `prohibited_unless` (un régime sans mariage décrit un état impossible) et `Rule::in`
- [x] La duplication PHP/JS est inévitable — les questionnaires sont statiques — mais **gardée** :
  un test compare les deux listes et vérifie qu'aucune déclaration ne recopie plus les options
- [x] **Reprise des 2 fiches clients** (`normaliser_regimes_matrimoniaux_clients`). Nécessaire et
  pas cosmétique : sans elle, `Rule::in` aurait rendu le client #14 **inenregistrable**, même pour
  un changement de téléphone. Les correspondances douteuses ne sont **pas devinées** — journalisées
  et laissées en place
- [x] ⚠️ **Les questionnaires ne sont pas réécrits.** Ils alimentent des actes déjà produits ; le
  `select` affiche une valeur hors liste **sélectionnée et signalée**, jamais effacée en silence —
  même motif que `LieuSelect`. Vérifié : les 4 valeurs des questionnaires sont intactes, et plus
  aucun client n'est hors liste
- [x] `ListesMatrimonialesTest` (7 tests) + 3 dans `ControlesClientTest`. **404 tests, 396 passent**

- [x] ⚠️ **`readonly` n'était honoré que par l'assistant** : ni la modale d'édition du questionnaire
  ni le formulaire public ne le lisaient, si bien qu'un champ verrouillé à la création redevenait
  librement modifiable à la première correction. Les trois rendus le respectent désormais — même
  leçon que `checkbox_group` et le type `lieu`
- [x] `ControlesClientTest` (17 tests) et `LieuxTest` (14 tests) — un test par règle, nommé d'après
  elle. **376 tests, 368 passent**, les 8 échecs préexistants inchangés

#### La cascade, partout où le triplet apparaît

- [x] **`TRIPLETS_GEO`** — les 7 triplets déclarés **une fois** dans `questionnaires.js`, plus
  `roleGeo()` et `patchGeo()`. Aucune des **48 déclarations de champ** n'est touchée : les
  identifiants ne changent pas, donc ni `questionnaires.donnees` ni les balises Word ne bougent.
  Une table explicite était nécessaire — le préfixe varie (`soc.siege_`, `pp.`, `bq.siege_`,
  `modif.siege_nouveau_`, ou rien dans les blocs répétables) et le champ ville n'est pas régulier
  (`siege_ville` ici, `demeurant_ville` là)
- [x] ⚠️ **Ne pas se fier au suffixe** : `bien.livre_foncier_ville` finit par « ville » sans être un
  lieu du référentiel — c'est une mention cadastrale. C'est la raison d'être de la table
- [x] Rendu branché dans les **trois** renderers — `Create.jsx`, la modale d'édition de `Show.jsx`,
  et `Intake/Show.jsx` — comme `checkbox_group` l'avait exigé : un type géré d'un seul côté rendrait
  la valeur non modifiable après la création du dossier
- [x] **Formulaire public** : cascade **hors ligne**, le référentiel voyageant dans les props de
  l'intake. Aucun point d'entrée exposé, et l'ajout d'un lieu n'y est pas offert — vérifié par test
- [x] Fiche **société** : même cascade, et l'ordre d'affichage devient ville → commune → quartier,
  qui est l'ordre de saisie (l'ancien allait à l'envers). Règles de dates et de téléphone alignées
  sur la fiche client — `date_constitution` ni future ni avant 1958
- [x] **`Paramètres > Lieux`** — accordéon ville/commune/quartier, **ajout aux trois niveaux**,
  renommage, activation, et le **filtre « à vérifier »** qui est la liste de travail. Les formulaires
  d'ajout sont repliés par défaut : cet écran sert d'abord à valider les 54 quartiers amorcés,
  l'ajout est le geste secondaire. Ils passent par le **même point d'entrée** que la cascade des
  formulaires, pour que la validation des niveaux n'ait qu'une implémentation
- [x] **Suppression possible — mais seulement d'un lieu non référencé.** La désactivation seule
  laissait le référentiel se remplir de scories sans recours : un lieu ajouté par erreur, mal
  orthographié ou placé au mauvais niveau ne pouvait plus partir. `Lieu::estSupprimable()` refuse
  dans deux cas seulement, et le message distingue lesquels parce que la conduite à tenir diffère :
  **des enfants** (les supprimer d'abord — une cascade silencieuse emporterait les quartiers d'une
  commune) ou **un nom employé** dans une fiche ou un questionnaire, donc possiblement dans un acte
  produit (désactiver plutôt). `nomsEmployes()` balaie une seule fois pour tout l'écran, blocs
  répétables compris — le faire par lieu rebalaierait les questionnaires 126 fois. La corbeille
  n'apparaît que si la suppression est possible ; sinon elle est grisée et l'infobulle dit pourquoi
- [x] **`a_verifier` dépend de qui ajoute** — un clerc créant un lieu en pleine saisie fait un geste
  utile mais non validé, il entre dans la liste de travail ; un administrateur ajoutant depuis
  l'écran du référentiel **est** cette validation, et marquer son propre ajout le lui renverrait à
  lui-même
- [x] Asymétrie des droits : **ajouter** un lieu manquant est un geste de saisie (rôles qui ouvrent
  des dossiers), **corriger** le référentiel est un acte d'administration — renommer « Ratoma »
  changerait la liste proposée à toute l'étude
- [x] `CascadeGeoQuestionnaireTest` (18 tests) : les quartiers d'une commune ne débordent pas sur
  l'autre, un lieu ajouté sert immédiatement, le public ne peut pas écrire, un niveau inconnu est
  refusé, le seeder place bien une préfecture comme **ville** portant sa commune urbaine homonyme

**394 tests, 386 passent** — 49 ajoutés, les 8 échecs préexistants inchangés. Vérifié sur la base :
`/parametres/lieux`, `/parametres`, `/dossiers/create`, `/repertoire`, `/modeles`, les 18 fiches et
le formulaire public d'intake répondent tous en 200.

### 🔤 Le vocabulaire des types de document, servi et non recopié (2026-08-11)

Signalé à l'usage : la colonne **TYPE** de l'onglet Actes affichait `statuts_maj` et
`declaration_rccm` en brut, là où les autres lignes montraient « DNSV ».

Cause : le vocabulaire était **recopié trois fois en JavaScript**, et les trois copies avaient
divergé de la référence PHP — 13 entrées chacune contre 17, les quatre types de la modification
statutaire manquant partout. Le repli `?? doc.categorie` faisait alors ressortir le slug.

> Ajouter les quatre entrées à la main aurait réglé l'affichage du jour **et laissé la cause
> intacte** : la prochaine addition au vocabulaire aurait recréé le même écart, aux trois mêmes
> endroits.

- [x] `HasTypeDocumentLabel` gagne `champTypeDocument()` — **une méthode et non une propriété** : PHP
  refuse qu'une classe redéclare une propriété de trait avec une valeur par défaut différente.
  `DocumentFichier` la surcharge à `categorie`, `ModeleActe` et `ModeleCourrier` gardent
  `type_document`
- [x] Le libellé **voyage avec le document** : `typeDocLabel` dans `documentFichierToArray()` — la
  fonction que traversent tous les documents de la fiche — et dans le payload de Certification
- [x] `TYPE_DOC_LABELS` **supprimée** de `Show.jsx` et `Revision.jsx`. Dans `Modeles/Index.jsx`,
  `TYPES_DOC` est réduite à **l'icône et la couleur** : le libellé est du vocabulaire métier, la
  présentation reste au client. Un slug absent de cette table garde une icône neutre
- [x] Repli sur le **slug** et non sur une chaîne vide : un type non répertorié doit rester lisible —
  c'est ce qui a permis de repérer le défaut

#### 🔴 Deux régressions de l'unification GED, trouvées en remontant la piste

`RevisionController` lisait `$doc->type_document` et `$doc->chemin_fichier` — **deux colonnes qui
n'existent pas** sur `DocumentFichier` depuis le 2026-07-24 (le type est `categorie`, le fichier vit
sur la version courante).

- [x] Le type était donc **vide depuis toujours** sur l'écran de Certification
- [x] Et `has_file` **toujours faux** : vérifié en base sur un acte dont le fichier existe bel et
  bien. L'aperçu et le téléchargement disparaissaient donc de l'écran où le certificateur doit
  précisément lire les actes avant de les valider
- [x] `has_file` lit `versionActuelle`, chargée en `load()` pour éviter une requête par document
- [x] `tests/Feature/VocabulaireTypesDocumentTest.php` — 7 tests, dont un **garde-fou** : les options
  exposées aux écrans doivent couvrir exactement les clés de `TYPES_DOCUMENT`, sinon un type ajouté
  redeviendrait invisible quelque part

> ⚠️ `accord_client` n'est **pas** dans `TYPES_DOCUMENT`, volontairement : cette liste est aussi la
> règle de validation des modèles, et un accord client se téléverse, il ne se génère pas. Vérifié
> qu'il ne fuit nulle part — il est exclu côté serveur des deux listes de documents et rendu par
> `AccordClientCard`, qui porte son propre titre.

### 🏷️ « Modification de société », et non « de statuts » (2026-08-11)

Relevé à l'usage : le type d'acte s'intitulait **« Modification de statuts »** alors qu'il couvre les
sept résolutions — cession de parts, transfert de siège, capital, objet, gérance.

Le libellé n'était pas seulement étroit, il était **faux dans un cas** : le *changement de gérant non
statutaire* ne touche pas les statuts, seul le RCCM enregistre le changement
(`TypeModificationStatutaire::impacteStatuts()` → `false`, règle 8 du CR de juillet 2026). Un clerc
pouvait hésiter à ouvrir ce dossier pour un changement qui ne relève pas des statuts.

- [x] `label` → **« Modification de société »**, cohérent avec « Constitution SARL » et « Dissolution
  de société » : les trois procédures de la catégorie forment une série lisible
- [x] `description` → « Modification d'une société existante — statuts et/ou RCCM (capital, gérance,
  siège, objet, cession de parts) », qui nomme les **deux** registres touchés
- [x] Le **code `SOC-MOD` ne change pas** : il est déjà générique, et c'est lui que référencent les
  dossiers, les rattachements de gabarits, `VariantesTypeActe` et les règles. Renommer un code pour
  un libellé aurait été un risque sans contrepartie
- [x] Appliqué par `TypeActeSeeder`, idempotent (`updateOrCreate` sur le code) : aucune migration.
  Vérifié — les 2 dossiers `SOC-MOD` sont intacts, 30 types en base, aucun libellé codé en dur ailleurs

### 🎯 Rôles et types d'actes confrontés, rôle principal respecté (2026-08-11)

Signalé à l'usage : « RCCM SARLU » portait bien le rôle *Déclaration de modification RCCM*, mais
l'acte n'apparaissait dans aucun dossier de modification. Deux défauts distincts.

#### 🔴 Le rôle principal était ignoré — régression du jour même

`rolePourProcedure()` retenait `$roles[0]` — le **premier rôle enregistré** — dès que la procédure
n'exprimait aucune attente. Or `$retenus === null` couvre **tous les types d'actes sauf `SOC-MOD`** :
constitutions, ventes, baux, hypothèques. C'était donc l'ordre d'insertion en table qui décidait du
type d'un document, et non `type_document`, la déclaration explicite de l'administrateur.

Mesuré : sur une constitution SARLU, « RCCM SARLU » produisait un document typé **`declaration_rccm`**
au lieu de `rccm`, ses rôles se lisant `[declaration_rccm, rccm]`.

- [x] Le **rôle principal tranche** quand rien ne l'impose ; la procédure garde la main quand elle
  attend un rôle précis. Vérifié dans les deux sens : `SOC-SARLU` → `rccm`, `SOC-MOD` →
  `declaration_rccm`
- [x] Test de non-régression avec les rôles déclarés dans l'ordre **inverse** du rôle principal —
  il échoue sans le correctif
- [x] `ayelema:retyper-actes` (dry-run par défaut, `--appliquer`) recale les actes déjà produits avec
  un rôle erroné. Une commande et non une migration : cela touche des dossiers en cours et se lit
  avant de s'appliquer. Ne corrige que si la catégorie actuelle fait partie des rôles du gabarit —
  sinon elle vient d'ailleurs (dépôt manuel), et ce n'est pas à cette commande d'en décider.
  **Résultat sur la base : aucun acte mal typé**, le rôle ayant été ajouté après les générations

#### 🟠 Un rôle qu'aucun type rattaché n'attendait, accepté en silence

Le gabarit n'était rattaché qu'à `SOC-SARLU` et `SOC-SARL`, alors que le rôle coché n'existe que dans
la procédure de **modification**. Configuration contradictoire, sans effet, et sans avertissement.
L'information existait dans *Paramètres > Types d'actes*, mais dans un autre écran que celui où
l'erreur se commet.

- [x] `ActesGeneratorService::rolesAttendusPour(TypeActe)` — union sur toutes les variantes, **`null`
  quand la procédure les accepte tous**. `null` n'est pas « aucun » mais « tous » : une constitution
  ne déclare pas de documents attendus, et scinder la liste là où tout est pertinent serait mentir
- [x] La liste des rôles de la modale se **scinde** : *attendus par vos types d'actes* / *autres
  rôles*. Un rôle coché sans effet affiche « Sans effet : aucun type coché n'attend ce rôle. Attendu
  par *Modification de statuts* », et cliquer sur ce nom **rattache le type**. Jamais bloquant :
  préparer un gabarit avant de le rattacher reste légitime

> ⚠️ **Première version corrigée le jour même** : elle taisait tout avertissement dès qu'un type
> « sans attente déclarée » était coché — donc dès qu'une constitution l'était. C'est exactement le
> cas signalé : le gabarit RCCM rattaché à deux constitutions portait le rôle de modification, et
> rien ne le signalait.
>
> Le critère juste ne confond pas **« accepte tout »** et **« attend »** : depuis le correctif de
> `rolePourProcedure()`, une procédure sans attente déclarée retient toujours le **rôle principal**,
> donc un rôle secondaire n'y sert **jamais**. Un rôle est inerte s'il n'est ni le rôle principal, ni
> attendu par un type rattaché — et ce critère ne dépend pas du découpage de la liste. Deux tests le
> fixent : le rôle seul ne rend pas un gabarit applicable à une autre procédure, et le rattachement
> lui donne effet.

#### L'écart signalé sur le dossier

- [x] `dossier.actesManquants` — actes prévus par la configuration et absents du dossier. Corriger un
  rattachement ne réveille **pas** les dossiers existants, et c'est voulu : une correction ne doit pas
  modifier en silence les dossiers d'autres clercs. Mais l'écart doit se voir
- [x] Comparaison par `nom`, **la même que la génération** utilise pour ne pas écraser un acte déjà
  produit : les deux doivent voir le même ensemble, sinon l'encart annoncerait un acte que le bouton
  ne produirait pas
- [x] Seuls les actes **ayant un gabarit** y figurent : un rôle attendu sans gabarit relève de la
  configuration, pas du dossier, et le bouton ne pourrait rien en faire
- [x] Encart en tête de l'onglet Actes, avec « Produire les actes manquants » — le bouton de
  génération existant, dont la raison est enfin affichée
- [x] 7 tests ajoutés ; vérifié sur la base : 18 fiches et les 3 écrans concernés en 200

### 🧹 Un seul champ « types d'actes », et un récapitulatif qui dit vrai (2026-08-11)

Signalé à l'usage : la modale d'un modèle demandait **deux fois** la même chose — « Type d'acte
d'origine » (liste simple) et « Types d'actes auxquels ce modèle s'applique » (cases). Le second est
né avec le partage de gabarits, le premier a survécu.

Audit de ce que `modeles_actes.type_acte_id` portait encore : `applicablePour()` et
`scopePourTypeActe()` — **ce qui décide de la génération** — ne la lisaient jamais. Son seul
consommateur métier était `TypeActe::modeles()`, qui alimentait la carte « Actes à produire » de
l'assistant, **et l'alimentait faux** : un gabarit partagé n'y figurait pas, un gabarit détaché y
restait, et les variantes étaient ignorées — un dossier de modification annonçait tous les actes
alors que la génération n'en produit que ceux des résolutions cochées.

- [x] **Colonne supprimée** (`drop_type_acte_id_from_modeles_actes`). Garde-fou avant suppression :
  la migration **échoue** si un modèle n'a pas de rattachement correspondant, plutôt que de rendre un
  gabarit inapplicable en silence. ⚠️ Les deux moteurs imposent des ordres opposés — MySQL refuse de
  supprimer l'index composite tant que la clé étrangère s'y appuie, SQLite refuse de supprimer une
  colonne encore référencée. Contrainte → index → colonne est le seul ordre qui satisfasse les deux
- [x] `TypeActe::modeles()` **supprimée** plutôt que réécrite : un `hasMany` ne peut voir ni les
  gabarits partagés, ni `applicable_tous`, ni les variantes
- [x] Clé d'idempotence du seeder ramenée au **`nom` seul** — 68 modèles, 68 noms distincts, vérifié.
  Le rattachement y est désormais créé explicitement, en `firstOrCreate`
- [x] `synchroniserOrigine()` supprimée. Nouvelle règle : `type_acte_ids` est **obligatoire** sauf
  `applicable_tous` — sans `type_acte_id`, plus rien n'imposait qu'un gabarit serve à quelque chose,
  et un modèle rattaché à rien n'aurait été généré nulle part, en silence
- [x] `dupliquer()` recopie **rattachements et rôles** : sans cela, la copie ne dupliquait pas ce qui
  compte et n'aurait rien produit

#### Le récapitulatif annonce désormais ce qui sera produit

- [x] `ActesGeneratorService::actesPrevus(TypeActe, variantes)` **extrait** de `actesAProduire()`, qui
  s'appuie dessus. Toute la logique — rôle attendu × variante × `applicable_tous` — reste écrite **une
  seule fois** : la réécrire en JavaScript pour l'aperçu garantirait la divergence entre l'annonce et
  la production, exactement le défaut corrigé
- [x] Les rôles **attendus sans gabarit** sont retournés marqués, pas omis : c'est toute l'utilité de
  l'aperçu. Les types inconditionnels (page de garde) en sont exclus — ils ne sont produits que si un
  gabarit existe, les signaler serait du bruit
- [x] Point d'entrée `GET /types-actes/{typeActe}/actes-prevus?variantes[]=…`, autorisé par
  `create` sur `Dossier` — cet aperçu ne révèle rien de plus que l'écran suivant
- [x] `Create.jsx` : la liste d'actes affichée au **choix du type d'acte** disparaît (annoncer avant
  de connaître les résolutions est ce qui trompait) ; la carte du récapitulatif interroge le point
  d'entrée avec les variantes cochées et distingue **produit** / **attendu sans gabarit**, avec le
  lien vers la configuration
- [x] Vérifié sur la base : `SOC-MOD` + augmentation → DNSV (gabarit partagé), PV, statuts et RCCM
  signalés sans gabarit ; + cession et siège → l'acte de cession apparaît, **la DNSV disparaît**

#### Un nom partagé, signalé

- [x] Les noms portent leur forme d'origine (« RCCM SARLU »), et le nom est structurant — la
  génération dédoublonne dessus, « Régénérer » retrouve le gabarit par lui. Dès qu'un gabarit sert
  plusieurs procédures, la modale prévient que l'acte produit portera ce nom **partout**, et propose
  un intitulé neutre en un clic. **Suggestion, jamais imposition**

- [x] Vérifié sur la base réelle : 68 modèles et 70 rattachements inchangés, seeder relancé sans
  doublon, une constitution SARLU produit toujours ses **5 actes**, 18 fiches et les 4 écrans
  concernés en 200

### ⚙️ Configurer les actes par procédure, et non par type d'acte (2026-08-11)

Signalé à l'usage : « Aucun modèle actif pour ce type de dossier » alors que deux actes venaient
d'être produits. Derrière ce message, un problème de fond — une catégorie comme l'hypothèque est un
processus unique, la **société** en compte trois (création, modification, dissolution) et la
modification se décline en sept résolutions. Les actes se recoupent partiellement, et rien ne
permettait de le déclarer.

#### 🔴 Le bouton « Générer » était une réimplémentation dérivée du service

`DossierController::genererDocuments()` portait sa **propre copie** de la génération. Elle
interrogeait encore `where('type_acte_id', …)` — donc ignorait les modèles partagés —, n'appliquait
**aucun** filtre par modification décidée et ne connaissait pas les gabarits hérités. Deux chemins
pour le même métier, et toute règle ajoutée aurait été à écrire deux fois.

- [x] L'action **délègue** à `ActesGeneratorService::produireActes()` ; ~40 lignes supprimées
- [x] Le service retourne `crees` **et** `attendus` : les trois cas que le message confondait sont
  enfin distincts — aucun gabarit configuré (défaut de paramétrage, avec renvoi vers la vue
  Processus), tout est déjà présent, ou *n* produits
- [x] **Un test verrouille la fin du doublon** : le bouton et l'avancement d'étape doivent produire
  exactement le même résultat sur le même dossier

#### ⚙️ Rattachement type d'acte **+ variante**, générique

- [x] `App\Contracts\VarianteTypeActe` + `App\Support\VariantesTypeActe` — **le registre**, une seule
  table : `['SOC-MOD' => TypeModificationStatutaire::class]`. C'est là, et là seulement, qu'une future
  catégorie déclinée se déclare ; un type absent n'a pas de variantes et se comporte comme avant
- [x] Le pivot `modele_acte_type_acte` (créé la veille) devient **`modele_acte_rattachements`**, entité
  portant une `variante` nullable — `null` = toutes. Un `hasMany` plutôt qu'un `belongsToMany` : une
  colonne de pivot porteuse de sens se manipule mal en `sync()`, et le rattachement s'affiche et s'édite
- [x] **Pas d'éclatement en sept types d'actes** : contredirait la décision validée (« la variante est
  une donnée du dossier ») et casserait le multi-modifications — une assemblée décidant cession *et*
  transfert de siège doit tenir dans un seul dossier
- [x] `ModeleCourrier` **garde son pivot simple** : une lettre de transmission ne se décline pas par
  résolution. Asymétrie voulue, commentée pour qu'on ne la « corrige » pas

#### 🔤 Un gabarit remplit plusieurs rôles

Le vocabulaire diffère entre procédures pour un même document : les statuts sont `acte_principal` en
création et `statuts_maj` en modification, le RCCM `rccm` puis `declaration_rccm`. Un modèle ne portant
qu'un rôle, partager le gabarit ne suffisait pas — constaté la veille sur le RCCM.

- [x] Table `modele_acte_roles`, backfillée depuis `type_document`, qui **reste** le rôle principal
- [x] Le rôle retenu à la génération est **celui qu'attend la procédure**, pas le rôle principal :
  sans quoi un gabarit de statuts partagé aurait été rejeté par le filtre alors qu'il couvre le besoin

#### 📋 Documents attendus : éditables, mais traçables

Choix retenu : la table est **éditable depuis Paramètres**. Conséquence assumée — une saisie erronée
produirait un dossier incomplet au greffe. Le dispositif rend donc l'erreur visible et réversible :

- [x] Table `documents_attendus`, **seedée depuis l'enum** (`ReglesGestionDocumentsSeeder`, idempotent).
  L'enum reste la **référence datée** du CR de juillet 2026 ; la table en est la configuration effective
- [x] **Repli sur l'enum tant qu'aucune ligne n'existe** — garantie de zéro changement au déploiement,
  vérifiée par un test dédié
- [x] Badge **« modifié par rapport à la référence légale »** dès qu'une variante diverge du seed, et
  bouton **« Réinitialiser »** qui restaure la liste du CR. Chaque modification est journalisée
- [x] **Portée volontairement limitée** : seuls les types qui déclarent des attendus passent par la
  table. Créations, ventes, baux et hypothèques gardent « les modèles actifs du type d'acte » — leur
  inventer une liste reproduirait l'approche abandonnée pour la clôture le 2026-08-04

#### 👁️ La vue « Processus » — Paramètres > Types d'actes

- [x] `Components/Parametres/PanneauProcessus.jsx` : par type d'acte, ses variantes, leurs documents
  attendus, et pour chacun le gabarit qui le remplit ou son absence. Compteur d'incomplets en tête,
  et lien « rattacher » portant **type d'acte + variante + rôle** — l'admin n'a plus à deviner le slug,
  ce qui était le blocage réel
- [x] Modale *Modèles d'actes* : cases de variantes (celles des types cochés seulement) et cases de
  rôles. ⚠️ Composition des rattachements via `transform()` d'Inertia et non `setData()`, asynchrone :
  la valeur serait partie périmée
- [x] Colonne morte **`types_actes.actes_requis`** supprimée — jamais lue, vide sur les 30 types,
  vestige de l'approche abandonnée. La laisser invitait à la recâbler en concurrence de la nouvelle table

- [x] `tests/Feature/ConfigurationActesTest.php` — 22 tests : variantes (couverture, restriction,
  `applicable_tous`), rôles multiples et rôle non déclaré, repli sur l'enum, primauté de la
  configuration, détection d'écart, réinitialisation, variante inconnue refusée, égalité bouton /
  avancement, les trois messages, et trois non-régressions
- [x] Vérifié sur la base réelle : **0 modèle délié** sur 68 après reprise du pivot, la DNSV partagée
  la veille conserve ses 2 rattachements, `/parametres/types-actes`, `/modeles`, `/dossiers/create` et
  `/ged` en 200, **18 fiches en 200**. Suite complète : 318/326, les 8 échecs préexistants inchangés

### 🏭 Produire les actes d'une modification (2026-08-11)

Signalé à l'usage : le panneau annonçait 4 actes attendus sur `SOC-2026-0013`, l'onglet Actes
affichait « Aucun document ». **Quatre causes distinctes**, toutes vérifiées en base.

#### 🔴 Un modèle ne servait qu'à un seul type d'acte

`ModeleActe::where('type_acte_id', …)` : les statuts, la DNSV, l'attestation, la déclaration et le
RCCM chargés pour `SOC-SARLU` — fichiers présents et actifs — étaient **invisibles** depuis un
dossier de modification. L'étude devait recharger les mêmes fichiers sous un autre type puis
maintenir deux copies. **Les courriers savaient déjà faire autrement** depuis le 2026-07-10 :
`modele_courrier_type_acte` + `applicable_tous`.

- [x] Pivot `modele_acte_type_acte` + colonne `applicable_tous`, **calqués sur ceux des courriers** —
  inventer un second mécanisme aurait garanti la divergence. `typesActes()`, `applicablePour()` et
  `scopePourTypeActe()` sont des copies de `ModeleCourrier`
- [x] **Backfill** : une ligne de pivot par modèle depuis son `type_acte_id`. Vérifié — 68 lignes
  pour 68 modèles, **0 mal rattaché** : aucun comportement ne change tant que personne n'ajoute de type
- [x] `type_acte_id` **conservée** comme « type d'origine » (affichage, groupage, seeders), tenue en
  synchronisation avec le premier type coché. C'est le **pivot** qui décide de l'applicabilité —
  documenté aux deux endroits, sinon la double vérité devient un piège
- [x] Écran *Modèles d'actes* : cases à cocher par catégorie + « applicable à tous », comme les
  courriers. Vérifié sur la base : cocher « Modification de statuts » sur la DNSV de la SARLU la rend
  produisible sur `SOC-2026-0013` — **aucun fichier rechargé**

#### 🔴 Charger un modèle de modification était impossible

Les 4 slugs de la modification (`acte_cession`, `pv_modification`, `statuts_maj`,
`declaration_rccm`) avaient été ajoutés au seeder mais **oubliés dans la liste blanche** de
validation. `store()` et `update()` répondaient donc **422** : l'étude ne pouvait pas fournir son
gabarit de procès-verbal.

- [x] La liste était écrite **en dur trois fois** (deux règles + le `match` des libellés) — c'est ce
  qui a laissé passer l'oubli. Extraite en `HasTypeDocumentLabel::TYPES_DOCUMENT`, **seule
  référence**, avec `reglesTypeDocument()` et `typesDocumentOptions()`. Appliqué aussi aux courriers

#### ✨ Les statuts en vigueur de la société comme gabarit

Le dossier de constitution contient les **vrais statuts `.docx`** de la société. Bien meilleur point
de départ qu'un gabarit générique, dont ni les articles ni la numérotation ne correspondraient.

- [x] `Societe::gabaritStatutsEnVigueur()` — trois sources, **du plus récent au plus ancien** :
  pièce `statuts` déposée au registre → `statuts_maj` de la dernière modification **devenue
  effective** → `acte_principal` du dossier de constitution
- [x] La source 2 n'est pas une élégance : après une première modification, les statuts en vigueur
  sont ceux qu'elle a produits. Restreinte aux dossiers en **Expédition ou Clôture** — seuil où
  `SocieteMutationService` considère déjà la modification opposable, donc un dossier abandonné ne
  devient pas la référence des suivants
- [x] `origine` est **journalisée** (« produit depuis les statuts du dossier de constitution
  SOC-2026-0008 ») : le rédacteur doit savoir de quel texte il part
- [x] Vérifié sur la base : « Statuts mis à jour » est produit sur `SOC-2026-0013` **sans qu'aucun
  fichier ne soit ajouté**

#### 🔴 Cul-de-sac à l'Édition, et un panneau qui promettait l'impossible

L'étape exige au moins un acte, n'offrait que « Générer depuis les modèles », et **aucun dépôt manuel
n'existait côté interface** — alors que `DocumentController::store` et sa route étaient là depuis
toujours. Sans modèle actif, le dossier était bloqué sans recours. Même forme que le blocage du dépôt
des pièces corrigé le même jour.

- [x] Bouton **« Déposer un acte »** + modale (nom, catégorie, fichier facultatif) dans l'onglet Actes
- [x] `modificationStatutaire()` expose `documents` avec un booléen **`disponible`** par acte attendu :
  un modèle applicable et actif existe, **ou** un gabarit hérité est disponible. Le panneau marque les
  autres « modèle manquant », avec un lien vers *Modèles d'actes*. Annoncer un document que rien ne
  peut produire est un mensonge d'interface — c'est ce qui rendait la situation incompréhensible

#### 🐛 Corrigé au passage

- [x] **`Array to string conversion` à chaque génération.** Un item de bloc répétable porte la fiche
  client complète sous la clé `client` (déposée par le sélecteur, consommée par
  `buildPartiesPayload`) : la caster en chaîne émettait un avertissement PHP. Une liste de libellés
  est désormais rendue en énumération, un objet est ignoré — ses champs sont déjà projetés un par un
- [x] **`SOC-2026-0013` avait perdu son `societe_id`** — victime du brouillon qui ne conservait pas
  `societeLink` (corrigé la veille). `ayelema:societes-backfill` sait déjà rattacher un dossier de
  modification à une fiche existante par dénomination normalisée : 13 dossiers rattachés, 0 fiche créée
- [x] `tests/Feature/ActesModificationTest.php` — 17 tests : les trois sources de statuts et leur
  ordre de préséance, une modification non effective ignorée, l'origine journalisée, le partage de
  modèles dans les deux sens, `applicable_tous`, les 4 slugs autorisés, un modèle créé sans types
  rattaché à son type d'origine, la disponibilité par acte, le dépôt manuel satisfaisant le prérequis,
  et la non-régression d'une constitution

**Reste à fournir par l'étude** : le gabarit `.docx` du **procès-verbal d'assemblée** (son entrée
existe, inactive) et celui de la **déclaration de modification RCCM** — le formulaire du greffe diffère
de celui d'une constitution, le modèle `rccm` de la SARLU ne peut donc pas être simplement partagé
(slug `declaration_rccm` ≠ `rccm`).

### 🔄 L'Initialisation d'une modification n'est pas celle d'une constitution (2026-08-11)

Signalé à l'usage sur `SOC-2026-0013` : « est-ce normal que tu me demandes l'accord du client et les
pièces des personnes, alors que le client existait déjà ? » — non. L'étape Initialisation a été
conçue pour une **constitution**, et `SOC-MOD` la traversait à l'identique :
`DossierStepService::erreursDeConstitution()` — le nom le dit — n'a jamais regardé le type de dossier.

#### 🔴 Blocage complet : les pièces exigées n'étaient pas téléversables

Le pire défaut, découvert en écrivant les tests. Le dépôt d'une pièce de personne passait par
`genererDocuments`, qui **exclut l'Initialisation** (Édition + Certification seules). Or c'est
précisément l'étape qui **exige ces pièces pour être franchie**. Vérifié sur `SOC-2026-0013` :
`genererDocuments` = **non**, alors que trois pièces y étaient réclamées — et comme l'interface règle
ses boutons sur cette même capacité, **aucun bouton de téléversement ne s'affichait**. Le dossier
demandait des pièces que personne ne pouvait déposer.

- [x] **Nouvelle ability `gererPieces`** — Initialisation **et** Édition. Déposer un justificatif
  n'est pas produire un acte : les deux n'avaient aucune raison d'être confondues. L'Édition reste
  couverte, une pièce pouvant manquer et être ajoutée après un renvoi en correction
- [x] Les 5 actions de `PartieController` et les 4 points d'appui du frontend (avatar, checklist,
  reprise, pièces libres) y passent. **Non-régression verrouillée** : le dépôt reste refusé à partir
  des Formalités — ajouter une pièce après la certification changerait un dossier validé

#### 🔴 Des pièces déjà détenues par l'étude étaient redemandées

`SOC-2026-0013` réclamait CNI, certificat de résidence et 2ᵉ photo à Thierno DIALLO. Le **même
`client_id = 14`** les avait déjà toutes fournies dans `SOC-2026-0011`. Une pièce d'identité est un
attribut de la **personne**, pas du dossier — et la fiche client est justement la source de vérité de
l'identité ([décision #33](#8-décisions-techniques)).

- [x] `Partie::piecesReprenables()` — rapprochement sur **`client_id` exclusivement** : deux
  homonymes ne sont pas la même personne, et une partie sans fiche client ne propose rien. La plus
  **récente** l'emporte, sans quoi on proposerait de reprendre une pièce périmée
- [x] La **date** accompagne chaque proposition (« déjà fournie dans SOC-2026-0011 le 06/08/2026 ») :
  une pièce d'identité a une durée de validité, et reprendre un scan ancien sans le voir serait pire
  que de le redemander
- [x] `Partie::reprendrePiece()` — **copie et non référence**. Un dossier notarial doit être
  physiquement complet : c'est ce que l'inventaire de clôture atteste et ce que l'archive conserve.
  ⚠️ Deux `DocumentFichier` sur le même chemin auraient été un piège — `supprimerAvecFichiers()`
  aurait effacé le fichier sous les pieds de l'autre dossier, et `nouvelleVersion()` accepte
  justement une chaîne, ce qui rendait l'erreur facile. **Un test le verrouille** : supprimer
  l'original laisse la copie lisible
- [x] Version tracée `source = 'reprise'`, aux côtés de `upload`, `genere`, `restauration` et
  `signe_cachete` — l'historique doit dire d'où vient chaque fichier
- [x] `source_id` **vérifié contre `piecesReprenables()`** : sans ce contrôle, la route permettrait
  de copier n'importe quelle pièce de n'importe quel dossier vers le sien
- [x] Front : « Reprendre » sur la ligne, et **« Reprendre les 3 pièces »** en tête de la personne —
  une personne déjà connue de l'étude a rarement une seule pièce à reprendre

#### 🟠 L'accord attendu dépend désormais du type de dossier

« Imprimez la fiche dossier, faites-la signer » n'a pas de sens sur une modification : ce qui engage
l'opération est la **décision des associés**, et le PV que l'étude rédige n'arrive qu'à l'Édition —
trop tard pour garder l'Initialisation.

- [x] `Dossier::pieceAccordAttendue()` → `{ categorie, nom, titre, instructions, imprimable }`.
  Pour `SOC-MOD` : « Décision d'assemblée des associés », **sans** bouton d'impression, avec la
  consigne correspondante
- [x] **La `categorie` reste `accord_client`** dans les deux cas, délibérément : c'est le *créneau
  technique* de « la pièce écrite qui atteste l'accord et conditionne l'Initialisation ». En
  introduire une seconde obligerait à la classer dans `RubriqueCloture::pourDocument()` (elle
  tomberait sinon dans **Actes**, alors qu'elle est fournie et non produite), à l'exclure de l'onglet
  Actes et à doubler le contrôle bloquant. C'est le **nom** du document qui porte le sens
- [x] Consommé par `televerserAccordClient()`, `AccordClientCard`, `getStepBlockers()` **et**
  `erreursDeConstitution()` — un appel direct à l'API doit dire la même chose que l'écran
- [x] Libellés : « chaque associé/gérant » devient la liste des **rôles réellement présents**
  (cédant, cessionnaire, souscripteur, gérant entrant), dérivée des parties du dossier

**Ce qui reste inchangé, et pourquoi** — vérifié, à ne pas « corriger » par symétrie : objet, notaire
et certificateur valent pour tout dossier ; les règles de constitution **ne se déclenchaient déjà
pas** sur `SOC-MOD` (`depuisCodeTypeActe()` retourne `null`) ; `gerant_sortant`, `president_seance` et
`secretaire_seance` n'exigent déjà aucune pièce ; le dossier constitutif d'une société hors registre
reste bloquant.

- [x] `tests/Feature/PiecesReprisesTest.php` — 16 tests, dont le dépôt possible dès l'Initialisation
  (avec la prémisse du bug assertée), la copie qui survit à la suppression de l'original, le refus
  d'un `source_id` étranger, et trois non-régressions (dépôt refusé après certification, constitution
  gardant sa fiche signée, « reprendre tout » n'écrasant pas une pièce déjà scannée ici)
- [x] Vérifié sur la base réelle : les 3 pièces de Thierno DIALLO sont proposées à la reprise,
  `gererPieces` est accordé, l'accord attendu est bien la décision d'assemblée, `SOC-2026-0002`
  (constitution) garde le sien, et les **18 fiches répondent en 200**

### 📎 Dossier constitutif d'une société hors registre (2026-08-11)

Le cas resté ouvert de la refonte `SOC-MOD` : l'étude modifie aussi des sociétés **qu'elle n'a pas
constituées**. Leur fiche est alors créée à la main, et il n'existe **rien** en base — ni dossier
d'origine, ni statuts, ni RCCM. Le dossier de modification partait donc de zéro documentaire, et
« Statuts mis à jour » aurait été produit depuis un gabarit Ayelema générique dont ni les articles
ni la numérotation ne correspondent aux statuts réels de la société.

**Décisions** : les statuts déposés servent de **gabarit** aux statuts mis à jour · statuts et RCCM
**bloquants**, le reste facultatif · dépôt possible **dans l'assistant et dans la fiche dossier** ·
les pièces entrent dans l'**inventaire de clôture**, dans une rubrique dédiée.

#### 🚧 Un bloqueur levé avant tout le reste

`cloture_verifications` portait `unique(verifiable_type, verifiable_id)` — « une pièce n'est
vérifiée qu'une fois ». Prémisse juste tant qu'une pièce n'appartenait qu'à **un** dossier. Les
pièces d'une société sont partagées par **tous** ses dossiers, alors que
`InventaireClotureService::verificationsIndexees()` filtre déjà `where('dossier_id', …)` : la
vérification est donc conçue **par dossier**. Sans correctif, les statuts vérifiés lors de la 1ʳᵉ
modification seraient réapparus non vérifiés à la 2ᵈᵉ, et cocher aurait violé l'index — **clôture
impossible sur une erreur SQL**.

- [x] Migration `corriger_unicite_cloture_verifications` — l'index devient
  `(dossier_id, verifiable_type, verifiable_id)`. C'est le second sens que la colonne `dossier_id`,
  dénormalisée dès l'origine, appelait déjà. Aucune donnée à migrer, la contrainte est plus permissive

#### Les pièces, au registre et non au dossier

- [x] **`Societe` devient le 4ᵉ `documentable`** de `DocumentFichier`, après Dossier, Formalite et
  Partie — et le seul qui **n'appartienne pas à un dossier**. Les statuts d'origine ne sont pas
  produits par le workflow : ils sont le dossier propre de la société, et une seconde modification
  deux ans plus tard doit les retrouver sans les redemander
- [x] `Societe::PIECES_CONSTITUTIVES` — 7 pièces, dont **2 requises** : statuts en vigueur (on ne
  peut pas produire des statuts mis à jour sans les avoir vus) et extrait RCCM (identité légale
  reprise dans tous les actes). Facultatives : NIF, actes modificatifs antérieurs, attestation de
  dépôt du capital, insertion JAL, DNSV d'origine
- [x] **`exigePiecesConstitutives()` est le pivot** : `dossier_id === null`. Une société que l'étude
  a constituée n'a rien à fournir — son dossier d'origine fait foi, et la checklist ne s'affiche pas
  du tout. Vérifié : les **11 fiches issues du backfill en sont toutes dispensées**, aucun dossier
  existant ne se voit réclamer quoi que ce soit
- [x] `SocietePieceController` — calqué sur `PartieController::televerserPieceRequise()`,
  `firstOrCreate` par catégorie compris : re-téléverser crée une **version 2** sans dupliquer la
  ligne. Autorisé sur `update` de la **Societe** et non `genererDocuments` d'un dossier : ces pièces
  relèvent du registre, dont la tenue est réservée aux rôles pouvant ouvrir un dossier — un
  formaliste ne verse pas les statuts d'une société
- [x] `DocumentFichier::sujetAutorisation()` — `dossierGouvernant()` vaut `null` pour ces pièces
  (aucun dossier ne les gouverne), et les 4 méthodes de **lecture** de `DocumentController`
  autorisaient dessus : aperçu et téléchargement auraient échoué sur un `authorize(..., null)`
  illisible. `DossierPolicy::view` et `SocietePolicy::view` existant tous deux, aucune branche n'a
  été nécessaire. Les 5 méthodes **mutantes** refusent explicitement une pièce de registre
  (`estPieceDeRegistre()`) et renvoient vers la société

#### Les statuts déposés deviennent le gabarit

- [x] `ActesGeneratorService::gabaritPour()` — **la décision, en un seul endroit**, consommée par
  `genererActesDepuisModeles()` **et** `regenererDocument()`. Sans ce partage, « Régénérer »
  repartirait du modèle de l'étude et écraserait des statuts reconstruits. Même raison qui avait
  fait extraire `Bareme::estApplicableA()`
- [x] `actesAProduire()` ajoute une **seconde passe** : les types à gabarit héritable sont produits
  même sans modèle actif. Indispensable — le modèle `statuts_maj` est seedé **inactif** faute de
  gabarit fourni à l'étude, donc « Statuts mis à jour » ne serait jamais apparu au dossier alors que
  les statuts déposés permettent parfaitement de le produire
- [x] **Trois garde-fous.** ① `.docx` seulement (`TemplateProcessor` dézippe un OOXML) — le dépôt
  reste ouvert au PDF, c'est souvent ce que le client apporte, mais on retombe alors sur le modèle.
  ② Un fichier **sans balise** produit une **copie fidèle** des statuts d'origine : c'est le
  résultat voulu, bien supérieur à un gabarit dont la numérotation d'articles ne correspond à rien —
  mais le journal le dit, sans quoi le rédacteur croirait les modifications déjà reportées.
  ③ Toute erreur de lecture retombe sur un document vierge plutôt que d'interrompre l'entrée en
  Édition, qui produit aussi tous les autres actes

#### Clôture, règles, interface

- [x] `RubriqueCloture::PiecesSociete` — son `match` sur `documentable_type` est exhaustif et son
  commentaire annonçait « ajouter un quatrième documentable lèvera une erreur ici » : c'est
  exactement ce garde-fou qui s'est déclenché. Rangée **après les pièces des parties** (ce sont, comme
  elles, des pièces *fournies* et non produites), d'où la renumérotation de `ordre()` à 7 rubriques
- [x] **Conséquence assumée** : ces pièces sont à cocher dans **chaque** dossier de la société. La
  vérification étant par dossier, chaque clôture atteste que *ce* dossier a été contrôlé sur *ces*
  pièces — c'est ce que la migration du bloqueur rend possible
- [x] `ReglesSocieteService::verifierPiecesConstitutives()` — ne s'applique qu'aux sociétés externes.
  ⚠️ **Ligne corrigée le 2026-09-30** : elle affirmait une portée « volontairement limitée à
  `SOC-MOD` », en attendant que la dissolution soit reprise. Elle l'a été, et la règle a été
  étendue dans la même passe — `verifierDissolution()` appelle bien
  `verifierPiecesConstitutives()`. La documentation décrivait donc une prudence que le code
  n'observait plus. Comportement **confirmé par l'étude** : pour liquider, il faut les statuts
  (clauses de liquidation, pouvoirs) et l'extrait RCCM (identité à radier)
- [x] `PiecesConstitutivesCard` — **un composant, deux emplacements** (assistant et fiche dossier).
  ⚠️ Téléversement en **axios** et non par visite Inertia : dans l'assistant, une visite rechargerait
  `/dossiers/create` et perdrait toute la saisie. Le rafraîchissement est délégué à l'appelant —
  `router.reload({ only: ['societe'] })` dans la fiche, un rappel de `/societes/{id}` dans
  l'assistant. Aucun mécanisme de *staging* : la fiche société existe déjà en base au moment du
  rattachement, et un dossier abandonné ne laisse pas d'orphelins puisque les fichiers appartiennent
  à la société
- [x] La carte annonce **avant la génération** si les statuts serviront de gabarit (`.docx`) ou non
  (PDF) — le clerc ne doit pas découvrir le repli en ouvrant l'acte produit. Pour une société
  constituée par l'étude, pas de checklist mais un lien vers son dossier d'origine
- [x] `tests/Feature/PiecesConstitutivesSocieteTest.php` — 26 tests, dont la vérification de la
  **même pièce dans deux dossiers** (le bloqueur), le gabarit `.docx` / PDF / absent, l'égalité de
  décision entre génération initiale et régénération, et trois non-régressions : inventaire d'un
  dossier sans société, classement des trois rattachements historiques, société constituée par
  l'étude jamais bloquée
- [x] Vérifié sur la base réelle : **17 fiches en 200**, `/dossiers/create` et `/ged` en 200,
  anomalies des 12 dossiers de société **inchangées**

### 🧭 Assistant de création — trois défauts signalés à l'usage (2026-08-12)

#### 🔴 « Suivant » se grisait sans dire pourquoi

Le défaut le plus coûteux : `canNext()` agrégeait **quatre familles de blocages hétérogènes** en un
seul `&&` — champs requis vides, blocs répétables sous leur minimum, objet de moins de 10 caractères,
notaire non choisi — et n'en restituait aucune. Sur un questionnaire de modification, jusqu'à
**10 sections et une trentaine de champs**, trouver le coupable à l'œil était intenable.

- [x] **`resources/js/lib/blocantsEtape.js`** — `canNext()` (booléen) devient `blocantsEtape()`
  (**tableau** de `{cle, section, label, raison, ancre}`). Même retournement que `getStepBlockers()`
  avait opéré pour le workflow du dossier : l'assistant parle enfin le même langage que le panneau
  « conditions requises » de la fiche
- [x] **Le bouton n'est plus jamais `disabled`** (décision validée) : cliquer avec des manques passe
  les champs fautifs en rouge, déroule la liste et **fait défiler jusqu'au premier**
  (`allerAuBlocant`, focus différé de 350 ms pour ne pas casser l'animation). Cliquer sans manque
  avance. Le bouton devient l'outil qui guide au lieu d'une porte fermée sans écriteau
- [x] Compteur permanent dans la barre — « ⚠ 3 à compléter » / « ✓ Prêt à continuer » — cliquable
  pour dérouler la liste groupée par section, chaque ligne menant au champ concerné
- [x] **Badge par section** dans l'en-tête de chaque carte (`BadgeSection`) : le nombre de manques, ou
  une coche verte. La coche n'apparaît que si la section porte au moins un champ obligatoire — sur une
  section entièrement facultative elle ne voudrait rien dire
- [x] **Rouge après tentative seulement** (`validationTentee`), et effacé **dès la saisie** : un
  formulaire vierge intégralement rouge est une accusation sans faute. Appliqué par variantes
  descendantes (`[&_input]:border-danger`) plutôt qu'en ajoutant une prop aux dix types de champ
- [x] **Deux règles rendues visibles.** L'objet gagne un compteur vivant (« 10 caractères minimum —
  4 saisis ») : le placeholder qui énonçait la règle disparaissait à la première frappe, donc au
  moment précis où elle commençait à compter. Et l'étape 0 (catégorie) produit désormais une ligne
  explicite au lieu de se griser en silence elle aussi
- [x] **Le blocage vraiment invisible, enfin nommé** : un champ requis **masqué** parce qu'une fiche
  liée le porte (`champsAffichables`) restait obligatoire sans être à l'écran — le bouton se grisait
  sans qu'aucun champ visible ne soit en défaut. `estMasque` le détecte, la raison devient « Absent
  de la fiche liée — complétez la fiche, ou détachez-la pour saisir ici », et l'ancre renvoie vers la
  **carte de section** (`ancreSection`) puisque le champ n'existe pas dans le DOM. Le cas valait pour
  les fiches client, il valait désormais aussi pour la fiche société
- [x] ⚠️ `blocantsEtape()` passe par **`groupFieldsBySection`** et ne lit pas `field.section`
  directement : dans `questionnaires.js`, **seul le premier champ d'une section porte `section`**, les
  suivants l'héritent. Lire l'attribut brut aurait rangé la quasi-totalité des champs sous une section
  fantôme, et les badges des cartes — calés sur `group.name` — n'auraient correspondu à rien

#### 🔴 Un champ obligatoire que la fiche ne renseigne pas était impossible à saisir

Découvert en testant le correctif précédent, et plus grave que lui : `champsSocieteAffichables`
masquait **tous** les champs `soc.*` dès qu'une société était rattachée, sans regarder si la fiche
les renseignait. Or `MICH SARL` est au registre **sans numéro RCCM**, champ pourtant obligatoire à
l'acte. Il était donc masqué, obligatoire, et le seul recours affiché — « complétez la fiche, ou
détachez-la » — revenait à perdre tout le préremplissage pour une donnée manquante. Impasse complète.

C'est aussi ce qui expliquait l'incohérence signalée entre les deux parcours : le brouillon perdait
`societeLink` (défaut ci-dessous), donc les champs y réapparaissaient — la seule voie par laquelle le
RCCM était saisissable était… un bug.

- [x] **`ficheRenseigneChamp(societe, fieldId)`** — « porté par la fiche » et « renseigné dans la
  fiche » cessent d'être confondus. Un champ que la fiche ne renseigne pas **reste saisissable**.
  Vérifié sur `MICH SARL` : dénomination, sigle, forme, capital, siège et objet restent masqués ;
  RCCM, NIF et date de constitution redeviennent saisissables
- [x] **`Societe::completerDepuisQuestionnaire()`** — la contrepartie indispensable : la saisie
  complète la fiche au registre. Sans elle, la valeur ne vivrait que dans le questionnaire du
  dossier, le dossier suivant la redemanderait et le registre resterait indéfiniment incomplet
- [x] **Jamais d'écrasement** : une valeur déjà au registre est la vérité de référence. La corriger
  relève d'une modification statutaire — `SocieteMutationService`, à l'entrée en Expédition — pas d'un
  formulaire de création. Journalisé sur le dossier : une fiche de référence qui change sans trace
  n'est pas acceptable, même exigence que pour une fiche client modifiée depuis le Répertoire
- [x] `enregistrerAuRegistreDesSocietes()` ne sort plus dès que `societe_id` est posé : ce cas — une
  modification ou une dissolution — passe désormais par l'enrichissement
- [x] Mention sous les champs concernés : « Absent de la fiche du registre — votre saisie la
  complétera ». Le clerc doit comprendre pourquoi ce champ-là est visible quand les autres ne le sont
  pas, et que sa saisie sert au-delà de ce dossier
- [x] 4 tests : complétion d'une colonne vide, non-écrasement d'une colonne renseignée, valeur vide
  ignorée, et le parcours complet `POST /dossiers` → fiche complétée + journal

#### 🟠 Reprendre un brouillon perdait la société sélectionnée

`serialiserEtat()` est une **liste blanche explicite**, et `societeLink` n'y figurait pas — alors que
l'assistant le transmettait (avec un commentaire expliquant pourquoi il est indispensable) et le
relisait bien au retour. La liste blanche le jetait entre les deux. D'où le symptôme : `formValues`
étant persisté, les champs `soc.*` revenaient remplis, mais le rattachement au registre était perdu,
donc `societe_id` partait vide et le dossier naissait délié.

- [x] `societeLink` ajouté à la liste blanche
- [x] **`verifierCouvertureEtat()`** — garde-fou de développement : compare les clés transmises à
  celles réellement persistées et avertit en console pour toute clé qui serait perdue. La liste
  blanche reste le bon choix (elle évite de persister `submitting`, l'ouverture des modales…), mais
  rien ne signalait l'omission. Avertissement et non erreur : un brouillon incomplet vaut mieux qu'un
  enregistrement refusé. Silencieux en production, où il n'aurait aucun lecteur
- [x] Vérifié sur la base réelle : aller-retour d'un brouillon portant `societeLink` — l'identifiant
  de la société est bien relu

#### 🟠 Le gérant restait à saisir alors que la société était choisie

`soc.gerant_actuel` n'était dans **aucune** des deux tables de projection (`CHAMPS_QUESTIONNAIRE` en
PHP, `CHAMPS` dans `societeFields.js`) : ce qu'on voyait en gris était le *placeholder*. Le nom était
pourtant affiché juste au-dessus, dans « Personnes connues de cette société ».

- [x] **`Societe::gerantActuel()`** — deux sources : `direction['gerant']` (autoritaire, écrite par
  `SocieteMutationService` à chaque changement de gérance porté au registre), puis repli sur les
  parties du dossier de constitution. ⚠️ Le repli n'est pas un raffinement : **`direction` est nulle
  sur les 11 fiches** issues du backfill, qui ne la peuplait pas
- [x] **`ROLES_DIRECTION` couvre les 9 formes**, dont le dirigeant ne porte pas le même titre :
  `gerant` (SARL/SARLU/SNC/SCS), `president` (SAS/SASU), `pca` puis `dg` (SA), `administrateur` (GIE),
  et `associe_unique` **en dernier** — c'est une déduction, pas un rôle déclaré. L'ordre compte : une
  SA doit rendre son PCA, représentant légal, et non son directeur général. Requête propre plutôt que
  passage par `associesConnus()`, qui ne retient que associe/associe_unique/gerant et laissait une
  SAS sans dirigeant (constaté sur la base réelle : `Guinée Tech Innovation SAS`)
- [x] Projeté dans `versQuestionnaire()` **hors** `CHAMPS_QUESTIONNAIRE` (correspondance
  clé↔colonne un-pour-un, or le dirigeant est calculé) — donc la balise `${soc.gerant_actuel}` du PV
  et des statuts mis à jour est enfin alimentée
- [x] Côté front : prérempli **et modifiable**, hors de `CHAMPS` de `societeFields.js` pour ne pas
  être masqué. L'information peut être périmée, ou inconnue pour une société hors registre
- [x] Vérifié sur la base réelle : **11 sociétés sur 11** ont désormais un dirigeant résolu (0 avant)
- [x] 8 tests dans `RegistreSocietesTest` — un par règle : ordre des rôles, associé unique d'une
  SARLU, président d'une SAS, PCA prioritaire sur le DG, `direction` prioritaire sur le dossier
  d'origine, société hors registre à `null`, projection, exposition par l'API

### 🗂️ Listes matrimoniales fermées, déclarées une fois (2026-08-12)

Le **régime matrimonial** était en saisie libre alors que c'est une liste juridique fermée. Mesuré en
base : **quatre orthographes pour deux régimes**, dont « Communaté de bien » (deux fautes) — que les
modèles Word reprenaient **telle quelle dans les actes authentiques**.

Ce n'était pas un oubli de conception mais un oubli d'application : `situation_matrimoniale` était
**déjà** un `select` à dix endroits. Seul le régime était resté en `type: 'text'`, dans ses huit
déclarations. Et les dix déclarations de situation recopiaient chacune leurs options — le défaut déjà
corrigé sur `FORMES_SOCIETE`.

- [x] `Client::REGIMES_MATRIMONIAUX` (4 valeurs du socle civiliste) et `SITUATIONS_MATRIMONIALES`,
  miroirs dans `questionnaires.js` — **8 régimes** passés en `select`, **10 situations**
  dé-dupliquées
- [x] Régime **obligatoire pour une personne mariée** et **interdit sinon** : `required_if` +
  `prohibited_unless` + `Rule::in` — c'est leur conjonction qui décrit un état civil réel
- [x] Migration `normaliser_regimes_matrimoniaux_clients` — les orthographes **sans ambiguïté**
  seulement, le reste journalisé et laissé intact. Nécessaire et pas cosmétique : sans elle, la
  nouvelle règle `Rule::in` rendait la fiche du client #14 **inenregistrable**, même pour un simple
  changement de téléphone
- [x] ⚠️ **Les questionnaires ne sont pas réécrits** — ils alimentent des actes déjà produits. Le
  `select` affiche une valeur hors liste **sélectionnée et signalée**, comme `LieuSelect` le fait
  pour un lieu hors référentiel
- [x] `ListesMatrimonialesTest` — **8 tests**, dont le garde-fou de parité PHP↔JS et l'interdiction
  d'une constante utilisée avant sa déclaration (voir « zone morte temporelle » en §9)

> ⚠️ **Ce qui n'est pas garanti** : que ces quatre régimes soient tous praticables en Guinée, ni
> lequel s'applique à défaut de contrat de mariage. La liste est donc à **un seul endroit**,
> corrigeable en une ligne.

---

### 🗺️ Le référentiel des lieux devient utilisable (2026-08-12 → 2026-09-10)

Le référentiel existait depuis le 2026-08-12 — table `lieux` auto-référençante, cascade
ville → commune → quartier, écran *Paramètres > Lieux* — mais **on ne pouvait qu'y renommer**.
Signalé à l'usage, en trois temps.

#### Ajouter, puis retirer

- [x] **Ajout depuis l'écran du référentiel** aux trois niveaux, par le **même point d'entrée** que
  la cascade des formulaires (`POST /lieux`) : la validation des niveaux et le rattachement au parent
  n'ont ainsi qu'une implémentation
- [x] **Suppression** d'un lieu **non référencé** (`Lieu::estSupprimable()`), avec un refus explicite
  qui distingue ses deux causes — vider un lieu de ses enfants, ou se rabattre sur la désactivation
  quand son nom figure déjà dans une fiche, donc possiblement dans un acte produit
- [x] Le champ **Pays** est verrouillé (`ChampVerrouille`) : il vaut « République de Guinée » sur la
  quasi-totalité des fiches et n'a pas à être modifiable par inadvertance. **Déverrouillable** d'un
  clic délibéré — un client peut résider à l'étranger

#### Valider un lieu, et le dire quand la liste est vide (2026-09-10)

Deux défauts distincts, longtemps confondus par le symptôme (« je ne peux pas passer »).

- [x] **`a_verifier` n'a jamais rien bloqué** — ni côté serveur, ni dans les formulaires. Le vrai
  défaut : **seul un renommage levait le marqueur**, ce qui faisait du renommage le seul chemin de
  validation. L'étude se retrouvait devant **53 quartiers marqués sur 55** sans aucun moyen de les
  confirmer. Le badge est désormais **cliquable** = valider, plus un bouton *Valider N quartiers* par
  parent (`PATCH /parametres/lieux/valider`, borné aux **enfants directs**, jamais récursif). Et
  renommer ne vaut plus validation : corriger une orthographe n'est pas confirmer qu'un lieu existe
- [x] **Le blocage réel était le référentiel vide** : **33 des 39 communes n'ont aucun quartier**
  (seule Conakry est peuplée) alors que le quartier est **obligatoire dans 11 déclarations**. Le champ
  affichait « — Choisir — » devant une liste vide et le blocant répondait « Choisissez une valeur ».
  `LieuSelect` remonte désormais son nombre d'options à `blocantsEtape`, qui distingue *rien à
  choisir* de *rien de choisi*, et le bouton *Ajouter* passe en évidence à ce moment-là
- [x] `LieuxTest` — **20 tests**, dont l'unicité relative au parent, la translittération
  (« Forécariah » = « Forecariah »), le seuil de Levenshtein relatif à la longueur
  (« Kountia » ≠ « Koubia »), et la non-récursivité de la validation en lot

> ⚠️ **Rien n'est amorcé comme donnée** pour les 33 communes vides : les listes de quartiers
> guinéens ne sont pas garanties, le référentiel se peuple par l'usage réel de l'étude.

---

### 📅 Le format des dates : cinq défauts, une seule cause (2026-09-09)

Signalé comme « une pièce annoncée expirée alors qu'elle est valable jusqu'en 2027, et une date de
naissance refusée ». Ce n'était pas un défaut de contrôle mais **une date écrite dans un format et
relue dans un autre**. Deux conventions légitimes coexistent — `JJ/MM/AAAA` dans `donnees` (le modèle
Word la reçoit telle quelle), ISO dans les colonnes castées — et **cinq endroits** ne les
respectaient pas.

Le mécanisme, vérifié bout en bout : PHP lit `JJ/MM/AAAA` comme du **mois/jour américain**.

| Saisie | Ce qui se passait |
|---|---|
| `13/05/1985` | `strtotime` échoue → la règle `date` **refuse une date valide** (l'erreur signalée) |
| `01/04/1985` | enregistré **04/01/1985** — jour et mois inversés, **sans aucune erreur** |

- [x] **Le contrat énoncé une fois**, en tête de `resources/js/lib/dates.js` : quel format va où, et
  pourquoi. `isoDateToFR` tolère désormais l'horodatage complet de l'API — sans quoi une fiche relue
  affichait ses trois champs de date **vides** alors qu'elle portait des valeurs
- [x] **Deux modales alignées** sur les trois qui faisaient déjà le bon geste (`ModalDepotFormalite`,
  retour de formalité, paiement) : l'état porte l'ISO, le champ affiche le français. Le correctif est
  un alignement, pas une invention
- [x] **Défense en profondeur serveur** — `Normalisation::datesEnISO()`, appelé avant validation sur
  le modèle de `normaliserIdentite()`. On **convertit plutôt qu'on refuse** : un import historique
  reste servi, et c'est le silence qui était grave, pas le format
- [x] **Les actes imprimaient `1970-02-05T00:00:00.000000Z`** — défaut invisible jusque-là. La
  projection déposait un horodatage brut dans `donnees`, et `${..._jma}` / `${..._lettres}` n'étaient
  alors **pas dérivées du tout**. Corrigé dans les **deux sens** et pour les **deux entités** :
  `clientFields.js` / `ClientProjectionService`, `societeFields.js` / `Societe::versQuestionnaire()`
  et `depuisQuestionnaire()`
- [x] **Reprise des données** — 3 fiches, 7 dates réinversées, **jour ≤ 12 seulement** (au-delà
  l'inversion était impossible, corriger aurait inventé une date). Témoin `dates_a_confirmer` hors
  `$fillable`, affiché par `avertissements()` avec **les deux lectures**, levé au premier
  enregistrement de la fiche. 6 clés de questionnaire normalisées **de forme, jamais de fond**
- [x] `FormatsDatesTest` — **19 tests**, écrits **au format que l'interface envoie**. C'est
  précisément ce qui manquait : `ControlesClientTest` était en ISO — il éprouvait les règles, jamais
  le format réel — et `ClientProjectionTest` **verrouillait** l'ISO dans `donnees`

---

### 🧩 Un seul moteur de champ de questionnaire (2026-09-10)

Signalé ainsi : « les mêmes règles que le modal ne sont pas sur la page de création ». La mesure a
donné pire — le rendu des champs était **recopié dans trois écrans** (~380 lignes) et **quatre
comportements de suite** n'avaient été implémentés que d'un côté.

| Comportement | Où il manquait |
|---|---|
| `checkbox_group` | absent de deux écrans sur trois |
| cascade géo | assistant de création seul |
| `readonly` | **modifiable dans l'assistant**, verrouillé dans le modal et sur l'intake |
| cohérence des dates | **nulle part**, alors que la fiche client la contrôlait |

Aucun test ne pouvait l'attraper : il n'y avait pas de règle à vérifier, mais trois implémentations
toutes « justes » chez elles.

- [x] **`Components/Questionnaire/ChampQuestionnaire.jsx`** (313 lignes) — moteur unique des trois
  écrans, tiré de `Intake/Show.jsx` qui l'avait déjà presque isolé. `repeatable` et `checkbox_group`
  restent **délégués** (`rendreRepeatable` / `rendreChoixMultiple`) : leur câblage est réellement
  propre à chaque écran, et les uniformiser aurait produit une abstraction mensongère
- [x] **`PAIRES_DATES` / `CONTRAINTES_DATES`** dans `questionnaires.js` et `lib/coherenceDates.js` —
  les contrôles de la fiche client, appliqués aux **25** champs de date des questionnaires, dans les
  trois écrans
- [x] **Le modal d'édition reçoit les blocants énumérés** (`blocantsEtape`), qu'il n'avait pas : on
  y enregistrait un questionnaire incohérent sans le savoir
- [x] **`CoherenceDonneesService`** — le serveur cesse de tout accepter (`donnees` était
  `['required','array']`). Sur la **cohérence entre dates seulement**, pas sur les champs
  obligatoires : leur visibilité dépend des `showIf` du schéma, qui vit en JavaScript (décision #33),
  et l'exiger côté serveur imposerait de dupliquer ce schéma. Descend dans les blocs répétables, lit
  explicitement `d/m/Y`, et **ne s'applique pas aux brouillons** (décision #34)
- [x] **`CLAUDE.md`** — la règle de travail demandée par l'étude : chercher les autres détenteurs
  d'une règle, les **mesurer**, et les traiter dans la même passe. Avec le tableau des points de
  contrôle du dépôt
- [x] `PariteRenduQuestionnaireTest` (**6 tests**) et `CoherenceDonneesTest` (**20 tests**) — le
  premier **crée la règle** qui manquait : aucun écran ne peut redéclarer un `field.type ===`, et
  tout type déclaré dans `questionnaires.js` doit être traité par le moteur (un type inconnu sortait
  en champ texte, silencieusement)

#### Deux défauts trouvés **par** la règle, invisibles autrement

- [x] 🐛 **`gerant_entrant.*` n'avait aucune cascade géo.** Ce bloc est *dérivé* de `GER_FIELDS` par
  substitution de préfixe : ses trois champs géo existaient sans être écrits nulle part, donc absents
  de `TRIPLETS_GEO`. On y saisissait une commune en texte libre pendant que le bloc « gérant » voisin
  proposait le référentiel
- [x] 🐛 **Tout enregistrement du questionnaire renvoyait 500.** `updateQuestionnaire` ne capturait
  pas `$projection` dans sa closure de transaction : `ErrorException`, transaction annulée, **saisie
  perdue**. Exposé par le premier test HTTP écrit sur cette route

---

### 🌍 Le référentiel chargé une fois, et conforme au découpage réel (2026-09-10)

Deux signalements dans la même capture : la cascade **se faisait sentir**, et le référentiel ne
correspondait pas au pays.

#### La latence était une multiplication, pas un volume

`LieuSelect` interrogeait le serveur **par champ et par changement de parent**. Mesuré :

| Constat | Chiffre |
|---|---|
| Champs géographiques du questionnaire de **modification** | **18** |
| Requêtes à l'ouverture de ce questionnaire | **jusqu'à 18**, puis 1 par choix de ville ou de commune |
| Poids du référentiel **entier** après import (447 lieux) | **16,5 Ko** — 3,1 Ko compressé |

Transférer tout le référentiel une fois coûte donc moins que dix-huit allers-retours — et le gain
sera **plus** net en production, où c'est la latence par requête qui domine.

- [x] **`Lieu::referentielComplet()`** — le constructeur vivait déjà dans `IntakeController` (le
  formulaire public reçoit le référentiel dans ses props, faute de point d'entrée exposé) : il est
  extrait sur le modèle et **partagé par ses deux appelants**. Les trois niveaux sont toujours
  présents, même vides — sans ce socle, `groupBy` omet un niveau sans lieu et un appelant lisant
  `$ref['ville']` casse sur un référentiel neuf
- [x] **`GET /lieux/referentiel`** remplace le point d'entrée par niveau (un seul consommateur) :
  cache serveur périmé à chaque écriture **et suppression** d'un lieu, plus un `ETag` — un
  navigateur déjà chaud reçoit un 304 sans corps
- [x] **`resources/js/lib/referentielLieux.js`** — **une promesse au niveau du module** : le premier
  champ monté déclenche l'appel, les dix-sept autres attendent la même. Vérifié : 18 montages
  simultanés → **1 requête**. La cascade se résout ensuite de mémoire, synchronement
- [x] 🐛 **Un lieu ajouté n'apparaissait que dans le champ qui l'avait créé** — les autres champs du
  même formulaire continuaient de servir la liste d'avant. `invaliderReferentiel()` corrige le
  référentiel partagé, plus seulement l'état local

#### Le découpage réel de la Guinée

| Niveau | Avant | Après | Source |
|---|---|---|---|
| « Villes » (préfectures) | 34 | **39** | GeoNames + préfectures créées depuis |
| Communes | 39 | **353** | GeoNames ADM3 + loi L2024/003 |
| Communes de **Conakry** | 6 | **13** | loi L2024/003/CNT du 18 janvier 2024 |
| Quartiers | 55 | 55 (inchangés) | — |

**Le constat qui touchait l'étude directement** : **Lambanyi** ne figurait pas au référentiel, alors
que l'adresse de l'office s'imprime « Commune de Ratoma/**Lambanyi** ». Et Boké n'avait qu'une seule
commune — la sienne — au lieu de dix.

- [x] **`php artisan ayelema:lieux-importer`**, **dry-run par défaut** comme
  `ayelema:brouillons-purger`. Rapproche par `nom_normalise` (« Forécariah » ne double pas
  « Forecariah »), **ne réécrit jamais** un lieu saisi ou corrigé par l'étude, et journalise ce
  qu'il ne sait pas rattacher
- [x] **`database/data/lieux-guinee.json`**, versionné et **non téléchargé à l'exécution** : un
  import doit être reproductible et ne pas dépendre du réseau au déploiement. Le générateur
  (`database/data/generer-lieux.py`) est livré avec, et la procédure figure dans le docblock de la
  commande
- [x] Colonne **`source`** sur `lieux` : `import:2026-09-10` ou `null` (amorçage). Sans elle, un
  ré-import ne saurait plus distinguer ce qu'il a écrit de ce qu'un clerc a corrigé
- [x] Les lieux importés arrivent **validés** (décision de l'étude) : « à vérifier » retrouve son
  sens d'origine — ce que l'étude ajoute à la volée
- [x] 🐛 **Le dry-run a évité trois doublons** : GeoNames nomme trois préfectures
  « Préfecture de Dubréka » quand les autres portent un suffixe anglais (« Boke Prefecture »), et le
  nettoyage ne traitait que les suffixes. C'est exactement la raison d'être du mode simulation

> ⚠️ **Ce qui n'est pas livré, et pourquoi.** Les **4 142 quartiers/districts** du pays. Aucune
> source exploitable ne les couvre : les données administratives officielles (OCHA/HDX COD-AB) ne
> descendent au niveau quartier que **pour Conakry**, GeoNames n'a **aucun** `PPLX` pour la Guinée,
> et ses 57 localités de Conakry sont bruitées et sans rattachement à une commune. En inventer
> aurait mis des noms faux dans des actes authentiques. Le référentiel se peuple par l'usage, et le
> message « aucun quartier au référentiel » posé la veille nomme le recours.

- [x] `ReferentielLieuxTest` (**11 tests**) et `LieuxTest` porté à **40** : contenu et parent par
  nom, invalidation du cache à l'écriture / suppression / désactivation, `ETag` et 304, idempotence
  de l'import, respect d'un lieu de l'étude, provenance, et cohérence du fichier livré (Conakry à 13
  communes dont Lambanyi). Plus un **garde-fou de structure** : `LieuSelect` ne doit plus contenir
  d'appel réseau par niveau — un retour en arrière redonnerait 18 requêtes sans que rien ne le dise

---

### 📱 Tenable sur téléphone, et Conakry remis d'aplomb (2026-09-10, soir)

Trois signalements, trois causes distinctes.

#### Les quartiers étaient restés accrochés à l'ancien découpage

La réforme de 2024 a découpé **Ratoma en Ratoma + Lambanyi + Sonfonia** et **Matoto en Matoto +
Gbessia + Tombolia**, mais les 55 quartiers amorcés pendaient toujours des six communes d'avant.
Résultat mesuré : **« Lambanyi » et « Sonfonia » existaient à la fois comme communes de Conakry et
comme quartiers de Ratoma** — un même nom désignant deux niveaux du même endroit. Idem pour
« Gbessia » et « Tombolia » sous Matoto.

- [x] Le fichier versionné déclare désormais les **quartiers de Conakry** (50, sur 5 communes), et
  l'import connaît le troisième niveau
- [x] **`--corriger`**, geste **distinct de l'import** parce qu'il *modifie* des lignes existantes,
  ce que l'import s'interdit. Le fichier fait autorité pour une ville qui déclare ses quartiers :
  tout quartier absent de la liste de sa commune est un résidu du découpage
- [x] **Retiré s'il n'est employé nulle part, seulement désactivé s'il l'est** — son nom figure
  peut-être déjà dans un acte produit, et le référentiel ne porte aucune clé étrangère vers eux
  (règle de `Lieu::estSupprimable()`). Appliqué : Lambanyi et Sonfonia **retirés**, Gbessia et
  Tombolia **désactivés**
- [x] ⚠️ **Rien n'est déplacé d'une commune à l'autre.** Répartir les quartiers entre les six
  communes issues du découpage exige l'annexe de la loi L2024/003, que je n'ai pas pu obtenir.
  Rattacher au hasard mettrait une fausse adresse dans un acte authentique
- [x] 🔍 **Ce que le dry-run a révélé** : « Dapompa » (sous Tombolia), que je prenais pour la graphie
  fautive de « Dabompa », avait été **saisi par l'étude**. La commande le préserve donc et le
  signale — c'est l'étude qui connaît le terrain, pas un fichier de données

#### `h-screen` n'est pas la hauteur visible d'un téléphone

`100vh` vaut la hauteur de l'écran **barre d'adresse masquée** ; la zone réellement visible est plus
petite, et l'écart varie selon l'appareil — d'où « sur certains écrans ça loge, sur d'autres non ».
Aggravant : la racine portait `overflow-hidden`, si bien que ce qui dépassait n'était **pas
rattrapable par défilement** et passait sous la barre d'état, où il se confondait avec l'heure et la
batterie.

- [x] **`h-dvh`** dans les trois layouts, et `height: 100dvh` sur `html` — corriger les layouts sans
  corriger le socle CSS aurait laissé le défaut entier, `height: 100%` s'y résolvant sur la grande
  fenêtre. Repli `100vh` conservé pour iOS < 15.4
- [x] **Marges d'encoche** (`pt-encoche`, `pb-encoche`, `pl-encoche`) déclarées **une fois** dans
  `app.css`, posées sur la barre supérieure et le menu latéral. Le repli `env(…, 0px)` les rend
  **sans effet sur un écran sans découpe** : aucune régression, et une protection contre les
  navigateurs qui dessinent d'eux-mêmes sous la barre d'état — courant sur Android récent
- [x] `viewport-fit=cover` **délibérément non ajouté** : ce serait demander au navigateur de passer
  sous les zones système, l'inverse du but

#### La page zoomait après la connexion

Sous 16 px, iOS Safari agrandit la page à la mise au point d'un champ **et ne la réduit pas
ensuite** : d'où le tableau de bord agrandi juste après. La primitive `Input` était en `text-sm`,
soit 14 px.

- [x] **Une seule règle** dans `app.css`, sous `@media (max-width: 767px)` : les contrôles de saisie
  passent à 16 px. Un correctif par composant aurait manqué l'essentiel — l'application porte
  **53 contrôles bruts répartis dans 31 fichiers** en plus des primitives, et un contrôle ajouté
  demain en bénéficie sans qu'on y pense
- [x] Cases à cocher et boutons radio exclus : leur taille vient de `h-4 w-4`, pas de la police
- [x] ⚠️ **`maximum-scale=1` écarté** : une ligne, mais elle désactive le **pincement pour zoomer**
  sur toute l'application. Sur un outil où l'on relit des actes et des pièces d'identité, et pour un
  utilisateur presbyte, c'est une régression d'accessibilité réelle (WCAG 1.4.4)

#### Deux défauts adjacents, trouvés en mesurant

- [x] 🐛 **La page GED n'avait aucune hauteur.** Elle employait
  `h-[calc(100vh-theme(spacing.header))]`, or **le token `spacing.header` n'existait pas** :
  Tailwind émettait un avertissement et **ne générait pas la classe**. Son défilement interne n'a
  donc jamais fonctionné. Token déclaré, calcul passé en `dvh`
- [x] **`AuthenticatedLayout.jsx` supprimé** — plus aucune page ne l'importait depuis la
  [décision #4](#8-décisions-techniques). Le laisser, c'était offrir un modèle périmé à la prochaine
  page créée

- [x] `AdaptationMobileTest` (**10 tests**) et `LieuxTest` porté à **47**. Les garde-fous ont été
  **éprouvés en réintroduisant chaque défaut** : `h-screen` dans un layout, 14 px sur les champs,
  `height: 100%` sur `html`, marge d'encoche retirée — les quatre sont détectés. Une classe Tailwind
  non générée et un zoom iOS sont invisibles pour `vite build` comme pour la suite : c'est
  exactement ce que la règle 2 de `CLAUDE.md` demande de rendre bruyant

### 🏙️ Conakry : 13 communes et leurs quartiers, d'après la liste de l'étude (2026-11-25)

L'étude a signalé un référentiel « non conforme et mal respecté », et fourni la répartition des
quartiers entre les **13 communes** de la loi L/2024/003/CNT — l'annexe qui manquait le 2026-09-10.

#### Ce que la mesure a montré

- Les 13 communes existaient, mais **8 n'avaient aucun quartier** (Gbessia, Kagbelen, Kassa,
  Lambanyi, Manéah, Sanoyah, Sonfonia ; Tombolia n'avait que « Dapompa », saisi par l'étude).
- Les **53 quartiers** amorcés pendaient toujours des 5 communes d'avant la réforme : « Nongo »,
  « Kobaya », « Wanindara » sous Ratoma, « Yimbaya », « Dabondy » sous Matoto.
- Références réelles : 21 fiches et 89 questionnaires portent Conakry ; « Almamya » est employé 33
  fois, « Nongo » 5, « Kaporo » 3, « Tanerie » 10. Aucune banque n'a de lieu renseigné.
- ⚠️ **« Manéah » existait aussi sous Dubréka** (import GeoNames, antérieur au rattachement). Or la
  cascade filtre les quartiers par le **nom** de leur commune : ajouter les quartiers de Manéah les
  aurait proposés sous Dubréka · Manéah.
- `Normalisation::comparable()` colle les mots d'un nom à tiret (« Sans-fil » → `sansfil`) mais
  sépare ceux d'un nom à espace (`sans fil`) : rapprocher la liste avec elle aurait créé des doublons.

#### Ce qui est livré

- [x] **`database/data/quartiers-conakry-2024.json`** — 13 communes, 183 quartiers, chacun avec la
  source de sa commune (MATD 2024, INS 2022, Wikipédia). Une source porte sa fiabilité ; une entrée
  peut porter son propre doute, **et son motif** (obligatoire, contrôlé)
- [x] **`php artisan ayelema:lieux-conakry`** — dry-run par défaut, idempotent, transactionnel.
  Rapproche par **`Normalisation::cleLieu()`** (accents, casse, tirets, espaces ignorés ; I–IV lus
  1–4), qui ne remplace pas `comparable()` : celle-ci porte l'unicité et a déjà rempli la base
- [x] **Ne renomme jamais** : la cascade compare le nom à l'identique, renommer « Kagbelen » en
  « Kagbélen » ferait passer chaque fiche en « hors référentiel ». Les 6 écarts sont **rapportés**
- [x] **Ne supprime jamais, ne réactive jamais, ne déplace rien.** `--desactiver-obsoletes` désactive
  les lieux de l'ancien découpage **sauf** s'ils sont employés, saisis par l'étude (`created_by_id`)
  ou validés par elle (amorcés sans source puis `a_verifier` levé). Ceux-là sont rapportés pour
  arbitrage en *Paramètres > Lieux*
- [x] La cascade reçoit enfin **`a_verifier`** : `lieu-select.jsx` affichait « (à vérifier) » depuis
  l'origine, mais `Lieu::referentielComplet()` ne servait pas la clé
- [x] `lieux-guinee.json` ne déclare **plus** les quartiers de Conakry : les y laisser faisait de
  `lieux-importer --corriger` une suppression des 158 quartiers ajoutés. `LieuSeeder` délègue Conakry
  à la commande — il amorçait encore les 5 communes d'avant 2024
- [x] **Local, exécuté** : 158 quartiers créés, 38 retrouvés, 16 lieux désactivés (dont
  Dubréka · Manéah), 11 protégés. Second passage : rien. Toutes les valeurs référencées se résolvent
  comme avant. Cascade vérifiée dans l'assistant de création (Conakry → Gbessia : 26 quartiers ;
  Dubréka n'offre plus Manéah) ; l'intake reçoit les mêmes données par ses props
- [x] `QuartiersConakryTest` (17 tests)

#### Les ambiguïtés de la liste, tranchées

| Cas | Traitement |
|---|---|
| Yattaya Centre (Lambanyi, Sonfonia), Nassouroulaye (Lambanyi, Gbessia) | créés sous les deux, **à vérifier des deux côtés** — rien ne dit laquelle des attributions est fausse |
| Simbaya 1 (Gbessia), Simbaya 2 et École (Matoto) | à vérifier, motif écrit |
| Koloma 1 et 2 sous Gbessia | à vérifier : Koloma est d'ordinaire à Ratoma (Koloma Soloprimo) |
| 11ᵉ quartier de Sanoyah | **non inventé** ; Sogouéta (presse, non confirmé) ajouté à vérifier |
| Ansoumaniah Village, Samatran | ajoutés à vérifier (certaines sources seulement) |
| Districts et secteurs de Kassa | les **secteurs** sont les quartiers ; les districts Kassa et Fotoba ne sont pas créés (le référentiel a trois niveaux) |
| Almamya I/II, Coronthie I/II (INS) | ajoutés à vérifier, à côté d'Almamya et Coronthie, conservés |
| Kassa, Kagbélen, Sanoyah, Manéah | Wikipédia seulement : **tous** leurs quartiers à vérifier |

#### Procédure en production — ⚠️ à lancer seulement avec l'accord de l'utilisateur

1. **Sauvegarder** la table : `mysqldump --single-transaction <base> lieux > lieux-avant-conakry-2024.sql`
   (la commande n'écrit que dans `lieux`).
2. Déployer le code, puis **simuler** : `php artisan ayelema:lieux-conakry --desactiver-obsoletes -v`.
   Lire le rapport avec l'étude : quartiers à créer, orthographes conservées, lieux à désactiver,
   lieux protégés. Les données de production peuvent différer du local (validations, saisies).
3. **Ajouter seulement** : `php artisan ayelema:lieux-conakry --appliquer`.
4. **Facultatif, sur décision de l'étude** au vu du rapport :
   `php artisan ayelema:lieux-conakry --appliquer --desactiver-obsoletes` (désactivation réversible
   depuis *Paramètres > Lieux*).
5. **Contrôler** : relancer la simulation — elle doit annoncer 0 commune et 0 quartier à créer ;
   `php artisan ayelema:lieux-rapprocher` ne doit pas compter plus d'écarts qu'avant ; ouvrir une
   fiche société de Kaloum et vérifier que son quartier reste sélectionné.
6. Retour arrière : réactiver depuis *Paramètres > Lieux*, ou restaurer le dump (les lieux créés
   portent `source LIKE 'conakry-2024:%'`).

#### Laissé de côté, délibérément

- Les lieux **protégés** (Nongo, Kaporo, Tanerie, Coléah, Madina, Sangoyah sous leurs anciennes
  communes ; Bellevue, Hafia, Minière, Dixinn Centre validés par l'étude ; Dapompa) restent
  proposés : c'est à l'étude de reprendre les fiches puis de les désactiver.
- La cascade filtre toujours par **nom** de commune : Tanéné, Koba, Missira… existent sous deux
  préfectures. Sans quartiers, aucun effet aujourd'hui — la commande signale tout homonyme d'une
  commune de Conakry.

---

### ⚙️ Changement de workflow (2026-07-03)

- [x] `EtapeDossier` réduit de 8 à 6 cas : `Signature client` et `Signature notaire` supprimées
- [x] Migration `migrate_signature_etapes_to_formalites` — bascule les dossiers en signature vers `formalites` (irréversible, pas de `down()`)
- [x] `DossierStepService::verifierPrerequis()` adapté aux 6 étapes

---

### 🔲 Reste à faire

#### Retours d'usage de novembre 2026 — suivi dédié
- [ ] **23 retours de l'étude (R01-R23), 10 lots** — suivis dans
  [docs/suivi-retours-2026-11.md](docs/suivi-retours-2026-11.md) : statut, preuve, questions ouvertes.
  Ce fichier est la source de l'avancement ; les décisions structurelles qui en sortent rejoignent
  le §8 à partir de #108. Le lot 3 (R02) tranchera aussi la dette « bornes des dates d'acte » ci-dessous

#### Module 4 — Génération de documents (suite)
- [ ] **Normaliser les 63 modèles `.docx`/`.doc` bruts** dans `Documents reçus/` (pointillés/MAJUSCULES → balises `${...}`) — un seul fichier fait référence (`STATUTS_SARLU_balises.docx`). Voir `Analyse_et_Prompt_Generation_Modeles_Ayelema.md` §A/§E pour la méthode et le dictionnaire de blocs cible
- [ ] Ajouter les blocs `cr.*` (Courrier) et `fac.*` (Facture) dans `resources/js/data/questionnaires.js` — documentés dans l'analyse mais absents du frontend, donc pas de formulaire de saisie pour les 13 courriers de transmission et les factures détaillées
- [ ] Étendre `ActesGeneratorService` avec `cloneRowAndSetValues()` pour les tableaux répétables (lignes de facture, titres fonciers multiples, pièces transmises) — seul `cloneBlock()` simple est utilisé actuellement
- [x] ~~Prévisualisation PDF dans le navigateur~~ — **ligne obsolète, corrigée le 2026-07-24** : l'aperçu `.docx`/`.xlsx` est déjà implémenté côté client (`docx-preview` + `xlsx`, sans conversion serveur) dans `DocumentPreviewModal.jsx`/`DocumentInlinePreview.jsx`. Aucune conversion PDF serveur nécessaire (voir [décision #30](#8-décisions-techniques))
- [ ] Gestion des versions de **modèles** (`ModeleActe` — historique, rollback du gabarit lui-même). À ne pas confondre avec le versionnage des documents d'un dossier, **déjà implémenté** depuis le module GED unifié (§ ci-dessous)
- [ ] Signature électronique intégrée (module futur)

#### Module 5 — Grilles de révision dynamiques
- [ ] Interface admin pour configurer les grilles par type d'acte (table `revision_grilles`) — routes `parametres/grilles` déjà présentes dans `web.php`, à vérifier si l'UI existe
- [ ] La page `Revision.jsx` utilise `DEFAULT_GROUPES` si aucune grille en DB — à terme : grilles personnalisées par type d'acte
- [x] ~~Notification au rédacteur en cas de renvoi en correction~~ — fait le 2026-08-03 (`DossierRenvoyeNotification`, déclenchée depuis `DossierStepService::reculer()`, motif inclus)

#### Module 6 — Barèmes & formalités avancées (suite)
- [ ] Unifier `Formalite::calculerMontant()` et `Bareme::calculerMontant()` (deux mécanismes de calcul de montant coexistent aujourd'hui)
- [ ] Génération des bordereaux de paiement

#### Dette technique nommée (2026-09-10)
- [ ] **Normaliser les 227 imports `@/components/*` en `@/Components/*`** — le dossier réel porte un
  C majuscule. Windows masque l'écart, mais Vite tient deux identités de module pour le même fichier
  (deux invalidations HMR manquées déjà constatées) et **le déploiement Linux échouera**. Touche
  presque tous les fichiers : à faire en une passe dédiée, pas au fil de l'eau
- [ ] **Arbitrer les bornes des dates d'acte laissées libres** — ⚠️ `dissolution.date_assemblee` arbitrée le 2026-11-16 (pas avant la constitution, décision #111) ; restent
  `hypotheque.date_acte`, `modif.date_cession`, `gerant_sortant.date_cessation` ne sont
  volontairement pas contraintes (`CONTRAINTES_DATES` et `CoherenceDonneesService::CONTRAINTES`) :
  une contrainte inventée serait pire qu'absente. Une ligne dans chacune des deux déclarations
  suffira, une fois la règle métier connue
- [ ] **Peupler les quartiers des 33 communes qui n'en ont aucun** — le référentiel se remplit par
  l'usage (bouton *Ajouter* dans la cascade), mais l'étude peut vouloir amorcer les principales
  villes. Aucune liste n'est fiable côté développement : toute donnée amorcée doit rester marquée
  `a_verifier`

#### Fonctionnalités transverses
- [x] ~~Upload pièces jointes (CNI, photos parties)~~ — fait le 2026-07-24 via le module GED unifié (`PartieController::uploaderPhoto/uploaderPiece`)
- [ ] Export PDF d'un dossier
- [ ] CRUD HTTP pour `Banque`, et **décider du sort de `BienImmobilier`** — ⚠️ ligne corrigée le 2026-09-10 : elle affirmait que les deux étaient « alimentés via le questionnaire ». Mesuré, la table `bien_immobiliers` **n'existe pas** : le modèle et ses casts vivent sans migration, rien n'écrit dedans, et les données de bien ne sont que des clés `bien.*` / `bail.*` de `donnees`. Deux voies : lui donner sa table et son écran, ou supprimer le modèle mort. `Client` (2026-08-03) et `Societe` (2026-08-11) sont couverts — reste à ajouter un écran d'édition dans `Repertoire/Index.jsx`, qui n'expose encore que la consultation alors que `ModalNouveauClient` sait modifier une fiche, et à y exposer le **registre des sociétés**, aujourd'hui atteignable seulement depuis l'assistant de dossier
- [ ] Page `Parametres/Apparence` — routes présentes dans `web.php` (`GET/POST /parametres/apparence`, upload logo), à vérifier si l'UI React existe et est branchée à `Setting`

---

## 6. Modules à développer (détail)

### Module 4 — Génération de documents (noyau complété)

Le noyau est opérationnel :
- Modèles Word (`.docx`) uploadés via `ModeleActeController`, stockés dans `storage/app/private/modeles/`
- `ActesGeneratorService::genererDocument()` — `TemplateProcessor` remplace toutes les variables `${...}`
- Variables disponibles documentées dans `dictionnaire_balises.md` (office, dossier, date, questionnaire)
- `NombreEnLettres::convertir()` + `datEnLettres()` — montants et dates en lettres notariales

Reste à implémenter :
- Prévisualisation PDF (LibreOffice headless ou service tiers)
- Versionnage des modèles

### Module 5 — Révision (grille de contrôle dynamique)
- Table `revision_grilles` par type d'acte (configurable admin) — **déjà en DB**
- Interface admin pour créer/éditer les grilles
- La page `Revision.jsx` utilise déjà `grille` si fourni par le serveur, sinon `DEFAULT_GROUPES`
- Verrouillage signature si révision non validée — **déjà implémenté** (`DossierStepService::verifierPrerequis`)

### Module 6 — Formalités avec calculs automatiques
- Taux configurables par type d'acte dans les paramètres
- Calcul automatique des montants (base × taux) — **`calculerMontant()` déjà dans `Formalite`**
- Génération des bordereaux de paiement
- Page `Parametres/Baremes` à implémenter

---

## 7. Données & modèles

### Tables (toutes créées et migrées)

```
users — id, name, email, password, role(enum), initiales(unique, 5), telephone, avatar, actif,
        notifications_email(bool, défaut true), timestamps

dossiers — id, reference(unique), type_acte_id, etape(enum), redacteur_id, reviseur_id,
           notaire_id, formaliste_id, objet, valeur, echeance, notes,
           etape_changed_at, non_abouti_at, non_abouti_motif, non_abouti_precision,
           non_abouti_par_id (décision #199), deleted_at, timestamps

types_actes — id, code, label, categorie(enum), prefixe_reference, delai_jours,
              description, actes_requis(json), fiche_modification_obligatoire,
              actif, ordre, timestamps

questionnaires — id, dossier_id, donnees(json), timestamps

-- table `documents` supprimée le 2026-07-24 (module GED unifié, voir plus bas)

revision_grilles — id, type_acte_id, points(json), version, est_active, timestamps

revisions — id, dossier_id, reviseur_id, statut(enum), commentaire,
            valide_at, renvoye_at, timestamps

revision_points — id, revision_id, point_id(string), etat(string), commentaire, timestamps

-- statut : a_deposer | depose | en_attente | retour_recu | rejete
-- `retour_recu` est l'état TERMINAL (le statut `cloture` a été supprimé) — voir
-- StatutFormalite::estTerminee() et décision #35.
formalites — id, dossier_id, organisme, statut(enum), taux, montant_base,
             montant_calcule, type_impot, retour_attendu, delai_heures,
             depose_at, retour_at, echeance_at, timestamps

-- table `formalite_pieces` supprimée le 2026-07-24 (module GED unifié, voir plus bas)

parties — id, dossier_id, nom, role, type_personne, cni, telephone, adresse, email, client_id,
          donnees_prefixe, donnees_bloc, donnees_index, timestamps
          -- (2026-08-03) les 3 colonnes donnees_* décrivent OÙ projeter l'identité de la
          -- fiche client dans questionnaires.donnees : préfixe pour une section scalaire
          -- ('pp' → pp.prenom_nom…), ou bloc + index pour un item répétable
          -- ('associes'[1]). Renseignées par le frontend, seul détenteur du schéma des
          -- questionnaires (JS) — voir décision #33 et ClientProjectionService.
          -- photo_chemin et pieces(json) supprimées le 2026-07-24 (jamais alimentées,
          -- remplacées par la relation polymorphe Partie::pieces() — voir module GED)

journal_activites — id, dossier_id, user_id, action, type, meta(json), created_at

modeles_actes — id, type_acte_id, nom, chemin_fichier, version, est_actif, updated_by, timestamps

cloture_verifications — id, dossier_id, verifiable_type, verifiable_id (morph :
                        DocumentFichier|Courrier|Recu), verifie_par_id, verifie_at, timestamps
                        -- (2026-08-04) contrôle d'une pièce avant clôture. Table polymorphe
                        -- plutôt que des colonnes sur trois tables — voir décision #36.
                        -- unique(verifiable_type, verifiable_id) : la coche est un état,
                        -- pas un journal. Dévérifier = supprimer la ligne.

notifications — (table standard Laravel notifications)

dossier_brouillons — id, user_id, type_acte_id(nullable), libelle, etat(json), timestamps
                     -- (2026-08-03) saisie inachevée de l'assistant de création. `etat` porte
                     -- l'étape courante, les valeurs du questionnaire, les clients rattachés,
                     -- les assignations et `piecesBrouillon` (chemins des pièces déjà
                     -- téléversées dans storage/app/private/brouillons/{id}/).
                     -- Volontairement PAS un Dossier en étape « brouillon » — voir décision #34.

-- Ajoutées depuis (non documentées avant le 2026-07-06) :

courriers — id, reference, dossier_id, redacteur_id, destinataire, adresse, objet,
            type(enum: transmission/convocation/relance/divers), statut(brouillon/envoye),
            contenu, envoye_at, timestamps

baremes — id, type_acte_id, organisme, libelle, taux, montant_fixe,
          base_calcul(valeur_acte/montant_fixe), description, actif, ordre, timestamps

clients — id, type(physique/morale), civilite, nom_famille, prenoms, ne_a, date_naissance,
          nationalite, piece_type, piece_numero, piece_delivree_le, piece_delivree_a,
          piece_expire_le, dates_a_confirmer(json, nullable), situation_matrimoniale,
          regime_matrimonial, denomination, forme, rccm, representant_legal,
          representant_qualite, demeurant_ville, quartier, commune, pays,
          telephone, email, siege, statut, timestamps
          -- representant_qualite ajoutée le 2026-08-03 : seul champ d identité attendu
          -- par les modèles Word (${bq.representant_qualite}) qui manquait à la fiche.
          -- ⚠️ prenom_nom n est PLUS une colonne (2026-08-05, règle 4 / décision #38) : scindée en
          -- nom_famille + prenoms pour la mise en capitales exigée par les actes. Conservée en
          -- accessor + mutateur + $appends, les 63 modèles Word et l intake l employant encore.
          -- dates_a_confirmer (2026-09-09) : témoin de la reprise des dates jour/mois inversées.
          -- Hors $fillable — aucune requête ne doit l écrire ; lu par avertissements(), levé au
          -- premier enregistrement de la fiche (décision #40).

lieux — id, parent_id(nullable, self), niveau(ville/commune/quartier), nom, nom_normalise(index),
        a_verifier, source(nullable), actif, created_by_id, timestamps
        -- (2026-08-12) Référentiel auto-référençant de la cascade ville → commune → quartier.
        -- Unicité relative au **parent et au niveau** : « Matam » est une commune de Conakry ET
        -- une préfecture. nom_normalise dérivé par Normalisation::comparable() (accents retirés).
        -- ⚠️ AUCUNE clé étrangère depuis les fiches ni les questionnaires : la valeur stockée y
        -- est le **nom**, celui que les actes reprennent. D où la désactivation plutôt que la
        -- suppression pour un lieu déjà employé (Lieu::estSupprimable(), nomsEmployes()).
        -- a_verifier est **informatif, jamais bloquant** (décision #42) : les quartiers amorcés au
        -- seeder ne sont pas garantis exhaustifs.
        -- source (2026-09-10) : provenance d'un lieu — `import:<date>` ou null (amorçage). Sans
        -- elle, un ré-import ne distinguerait plus ce qu'il a écrit de ce qu'un clerc a corrigé.
        -- État mesuré après l'import du 2026-09-10 : **39 villes, 353 communes, 51 quartiers actifs**
        -- (Conakry à 13 communes, loi L2024/003). Les quartiers ne couvrent que Conakry : aucune
        -- source n'expose les 4 142 districts du pays (décision #44).
        -- ⚠️ La répartition des quartiers de Conakry est celle **d'avant** le découpage de 2024 :
        -- les 8 communes créées n'ont pas encore les leurs, faute de l'annexe de la loi. Les noms
        -- devenus des communes ont été retirés du niveau quartier, ou désactivés quand une fiche
        -- les emploie (`ayelema:lieux-importer --corriger`, décision #45).

societes — id, dossier_id(nullable, cascadeOnDelete /* dossier de CONSTITUTION */),
           denomination(index), forme, sigle,
           capital_chiffres, nombre_parts, valeur_nominale_chiffres, siege_quartier,
           siege_commune, siege_ville, email_societe, telephone_societe, objet_social,
           duree, exercice_social, date_acte, rccm_numero(index), nif, jal_journal,
           direction(json), commissaire_titulaire, commissaire_suppleant, timestamps
           -- 2026-08-11, passage en registre réutilisable :
           date_constitution, notaire_origine, derniere_modification_at, actif
           -- Le lien inverse « ce dossier porte sur cette société » est dossiers.societe_id
           -- (nullOnDelete) : renseigné pour une constitution comme pour une modification
           -- ou une dissolution, où la fiche est choisie dans le registre.

baremes — (…) + condition_modification (2026-08-11, nullable)
           -- null = barème inconditionnel (tous les barèmes historiques). Sinon, valeur de
           -- TypeModificationStatutaire : le barème n'est retenu que si le dossier porte ce
           -- type de modification (Bareme::estApplicableA, partagé facturation/formalités).

biens_immobiliers — id, dossier_id(nullable, cascadeOnDelete), parcelle_numero, lot_numero,
                    lieu_de, nature_terrain, usage, superficie_m2, pcp, titre_foncier_numero,
                    tf_date, livre_foncier_ville, tf_volume, tf_folio, tf_annee,
                    limites_ne/so/se/no, origine_propriete, prix_vente_chiffres,
                    -- champs bail dans la même table :
                    type_bail, duree_bail, date_prise_effet, loyer_chiffres,
                    periodicite_loyer, destination_bien, engagement_construction, timestamps

banques — id, dossier_id(nullable, cascadeOnDelete), denomination, forme, quartier, commune,
          ville, montant_credit_chiffres, type_garantie, rang_hypothecaire, timestamps

factures — id, dossier_id, note_numero, note_date, objet, assiette_chiffres,
           total_chiffres, timestamps

lignes_factures — id, facture_id, designation, quantite, montant, timestamps

settings — key(string, PK), value(text, nullable), timestamps
           -- seed par défaut : office_nom, office_sous_titre, couleur_primaire,
           -- couleur_accent, couleur_fond, logo_path
           -- clés Sécurité (ajoutées 2026-07-15) : otp_enabled, otp_duration_minutes

-- Ajoutées le 2026-07-15 (2FA OTP + appareils de confiance) :

user_otp_codes — id, user_id, code_hash, attempts, expires_at, consumed_at,
                 last_sent_at, ip_address, timestamps

user_trusted_devices — id, user_id, token_hash(unique), label, ip_address,
                       last_used_at, expires_at, timestamps

-- Ajoutées le 2026-07-24 (module GED unifié — remplacent documents/formalite_pieces) :

document_fichiers — id, documentable_type, documentable_id (morph : Dossier|Formalite|Partie),
                     nom, categorie, statut, est_requis, est_fourni,
                     version_actuelle_id, edite_par_id, edite_at, created_by_id, timestamps
        numero_etude(unique, « MAB/2026/0001 »), numero_etude_user_id, numero_etude_annee, numero_etude_appose

compteurs_actes — id, user_id, annee, dernier ; unique(user_id, annee) — décision #198

document_versions — id, document_fichier_id, numero, chemin_fichier, nom_original,
                     mime_type, taille_octets, source(upload|genere|restauration),
                     cree_par_id, timestamps
```

### Relations clés
- `Dossier` BelongsTo `User` ×4 (redacteur, reviseur, notaire, formaliste)
- `Dossier` BelongsTo `TypeActe`
- `Dossier` HasMany `Document`, `Formalite`, `Partie`, `JournalActivite`
- `Dossier` HasOne `Revision`, `Questionnaire`
- `Revision` HasMany `RevisionPoint`
- `TypeActe` HasOne `RevisionGrille` (grilleActive = est_active=true)
- `TypeActe` HasMany `Bareme`
- `Formalite` HasMany `FormalitePiece`
- `Partie` BelongsTo `Client` (nullable — coexistence, pas remplacement de `Partie`)
- `Client` HasMany `Partie`
- `Societe`, `BienImmobilier`, `Banque` BelongsTo `Dossier` (nullable, cascadeOnDelete)
- `Dossier` HasMany `Courrier`, `Facture`
- `Facture` HasMany `LigneFacture`
- `Courrier` BelongsTo `Dossier`, BelongsTo `User` (redacteur)
- `User` HasMany `UserOtpCode`, `UserTrustedDevice`

### Scopes importants (`Dossier`)
```php
scopeEnCours()          // whereNotIn('etape', ['cloture'])
scopeEnRevision()       // where('etape', 'revision')
scopeEcheanceUrgente()  // echeance <= now()+72h, non clôturé
```

### Conventions questionnaire
Les clés du champ `donnees` (JSON) sont préfixées par entité :
- `soc.*` — données société (ex. `soc.denomination`, `soc.capital_chiffres`, `soc.siege`)
- `pp.*` — personne physique / associé unique (ex. `pp.nom_complet`, `pp.cni`)
- `ger.*` — gérant (ex. `ger.nom_complet`, `ger.adresse`)
- `modif.*` / `ag.*` / `gerant_sortant.*` / `gerant_entrant.*` — modification de statuts (2026-08-11)

Les clés suffixées `_chiffres` génèrent automatiquement les variantes `_lettres`
(`NombreEnLettres::convertir()`) et `_formate` (séparateurs de milliers).

Une valeur au format **JJ/MM/AAAA** génère `_jma` (identique) et `_lettres` (date en toutes
lettres) — dérivation ajoutée le 2026-08-11 : le dictionnaire de balises annonçait cette
convention depuis l'origine sans qu'aucun code ne la produise.

⚠️ **`donnees` porte les dates en `JJ/MM/AAAA`, les colonnes castées `date` en ISO** — deux formats
légitimes, dont la confusion a produit cinq défauts (voir décision #40). La projection depuis une
fiche client écrivait un horodatage brut : `${pp.date_naissance}` imprimait
`1970-02-05T00:00:00.000000Z` dans l'acte, et ni `_jma` ni `_lettres` n'étaient dérivées, faute de
reconnaître le format. Le contrat est énoncé en tête de `resources/js/lib/dates.js` et rendu
exécutable par `FormatsDatesTest` (aucune valeur de `donnees` ne doit correspondre à un motif ISO).

⚠️ **Les champs masqués par `showIf` sont purgés à la soumission** (`purgerChampsInvisibles()`),
jamais sur un brouillon. Sans cela, décocher une case laissait ses valeurs dans `donnees` : elles
partaient dans les actes et, pour `modif.valeur_parts_cedees`, servaient d'assiette à la facture.

⚠️ **Une valeur en tableau a deux sens**, distingués par son contenu :
- tableau d'**objets** → bloc répétable, cloné par `cloneBlock()` (associés, gérants…) ;
- tableau de **scalaires** → choix multiple (`checkbox_group`, ex. `modif.types`), écrit comme
  énumération séparée par ` · `. Sans cette distinction, la balise restait littérale dans l'acte.

⚠️ Pour une modification de statuts, `soc.*` porte l'état **avant** (projeté depuis la fiche du
registre) et `modif.*` l'état **après**. Les statuts mis à jour doivent porter l'après.

---

## 8. Décisions techniques

| # | Décision | Raison |
|---|----------|--------|
| 1 | shadcn/ui créé manuellement (sans CLI) | Laravel + Inertia ne suit pas la structure Next.js attendue par le CLI |
| 2 | Tailwind v3 (pas v4) | `@tailwindcss/vite` v4 est dans package.json mais non utilisé ; vite.config.js utilise `@vitejs/plugin-react` standard |
| 3 | Vite 8 (rolldown) | Version imposée par le package.json initial. Sur Windows, nécessite `@rolldown/binding-win32-x64-msvc` installé manuellement |
| 4 | `AppLayout` remplace `AuthenticatedLayout` | Design notarial spécifique incompatible avec le layout Breeze générique |
| 5 | Framer Motion pour les animations | Spécifié dans le brief design — transitions sobres et fonctionnelles |
| 6 | `font-ref` pour les données techniques | Classe CSS custom — références dossiers, montants, CNI en mono discret |
| 7 | Route model binding via `{dossier:reference}` | `Route::resource(...)->parameters(['dossiers' => 'dossier:reference'])` — le paramètre s'appelle `dossier`, la clé de binding est `reference`. Les controllers DOIVENT avoir `Dossier $dossier` (pas `string $reference`) |
| 8 | `auth.user.can` (pas `auth.can`) | `HandleInertiaRequests` niche les permissions dans `auth.user.can`. Dans les pages React : `const can = auth?.user?.can ?? {}` |
| 9 | `RevisionPolicy::update` utilise `$revision->dossier` | Quand `$revision` est `new Revision()` sans dossier, la policy retourne false. Contournement : utiliser `DossierPolicy::reviser` dans `RevisionController::show` pour `can.update` |
| 10 | `DEFAULT_GROUPES` dans `Revision.jsx` | Si aucune `RevisionGrille` n'est configurée pour ce type d'acte, la page utilise 3 groupes / 7 points par défaut. Les IDs sont `p1`…`p7` — cohérents avec ce que le contrôleur sauvegarde |
| 11 | pail supprimé du script dev | `php artisan pail` requiert l'extension `pcntl` absente sous Windows. Le script `composer run dev` lance maintenant uniquement : server, queue, vite |
| 12 | `DossierPolicy::create` inclut Notaire | `RoleUtilisateur::peutOuvrir()` n'inclut PAS Notaire, mais la policy oui. `HandleInertiaRequests` utilise `$user->can('create', Dossier::class)` pour être cohérent |
| 13 | `TemplateProcessor` via `DIRECTORY_SEPARATOR` | Sur Windows, PhpWord échoue à écrire si le répertoire de sortie n'existe pas. `mkdir()` natif avec `DIRECTORY_SEPARATOR` résout le problème (pas `Storage::makeDirectory()`) |
| 14 | `Storage::disk('local')->path()` pour les modèles | Les modèles `.docx` sont dans `storage/app/private/` (disque `local`). `public_path()` ou `storage_path('app/public/')` pointent ailleurs — utiliser `Storage::disk('local')->path($chemin)` |
| 15 | `TYPE_ACTE_CODE_MAP` dans `questionnaires.js` | Les codes DB (`SOC-SARL`, `VTE-IMM`…) ne correspondent pas aux clés frontend (`creation_sarl`, `vente_immeuble`…). La map sert de pont sans modifier la DB ni les modèles |
| 16 | `NombreEnLettres::convertir(montant, '')` | Passer une chaîne vide comme devise produit le nombre en lettres sans suffixe, utile pour les dates (années, jours). Passer `'Francs Guinéens'` (défaut) pour les montants |
| 17 | `datEnLettres()` — jour 1 = "PREMIER" | Convention notariale française : le 1er du mois s'écrit "PREMIER", pas "UN". Les autres jours passent par `NombreEnLettres::convertir()` |
| 18 | Champs questionnaire préfixés (`soc.*`, `ger.*`) | Les variables dans les modèles `.docx` utilisent la notation pointée `${soc.denomination}`. Les IDs des champs React DOIVENT correspondre exactement pour que `TemplateProcessor::setValue()` les remplace |
| 19 | Workflow réduit à 6 étapes (suppression Signature client/notaire) | La signature était en pratique gérée dans les formalités plutôt que comme étape séparée bloquante. Migration `migrate_signature_etapes_to_formalites` bascule tout dossier existant vers `formalites`, sans `down()` — **irréversible**, l'état exact (signature client vs notaire) des dossiers migrés n'est pas conservé |
| 20 | `Partie.client_id` nullable plutôt que fusion `Partie`/`Client` | `Client` a été introduit pour permettre la réutilisation d'une personne entre plusieurs dossiers (répertoire), mais sans migration de données existantes ni CRUD dédié. `Partie` reste la source de vérité pour un dossier donné ; `Client` est un enrichissement optionnel, pas un remplacement |
| 21 | Deux mécanismes de calcul de montant non unifiés | `Formalite::calculerMontant()` (base×taux stocké sur la formalité) a précédé `Bareme::calculerMontant()` + `FacturationService` (barèmes paramétrables par type d'acte). Les deux coexistent aujourd'hui — ne pas supposer qu'un changement de barème impacte automatiquement le montant d'une formalité existante |
| 22 | `ActesGeneratorService` reste générique clé/valeur | Plutôt que du code dédié par bloc (`bien.*`, `bq.*`, `bail.*`), le service boucle sur toutes les clés du questionnaire et appelle `setValue()` pour chacune — ça fonctionne déjà pour ces préfixes sans changement de code, mais la dérivation d'adresse auto (`{pfx}.adresse`) ne couvre que `pp/ger/acq/loc/liquidateur`, pas `bien/bq/bail` |
| 23 | Login différé pour l'OTP (`Auth::validate` au lieu de `Auth::attempt`) | `LoginRequest::authenticate()` ne connecte plus l'utilisateur directement — il vérifie les identifiants et retourne le `User`. `AuthenticatedSessionController::store()` décide ensuite d'appeler `Auth::login()` immédiatement ou de rediriger vers le challenge OTP. Avantage : aucune session authentifiée n'existe avant validation complète du code, donc **aucun middleware `EnsureOtpVerified` n'est nécessaire** — le middleware `auth` existant bloque déjà tout accès tant que `Auth::login()` n'a pas été appelé |
| 24 | `user_otp_codes` et `user_trusted_devices` en tables séparées, pas de colonnes sur `users` | Données transactionnelles/éphémères (code OTP) ou multi-valuées (plusieurs appareils par utilisateur, révocation individuelle) — éviter d'alourdir `User` avec des colonnes majoritairement vides |
| 25 | `otp_enabled` est un interrupteur global (`Setting`), pas par utilisateur, désactivé par défaut | Simplicité : pas de préférence par compte à gérer dans cette v1. Défaut `false` volontaire — tant que le SMTP réel n'est pas testé, l'activer bloquerait tous les comptes hors du système (le code partirait dans les logs, jamais reçu) |
| 26 | Politique de mot de passe fixée en dur (`Password::defaults()`), non paramétrable par un admin | Contrairement à `otp_duration_minutes` (paramètre opérationnel sans risque), affaiblir la politique de mot de passe a un impact de sécurité direct et silencieux — un admin ne doit pas pouvoir la réduire par erreur ou intentionnellement via l'UI |
| 27 | Pusher (Channels) choisi pour le "push" plutôt que Web Push standard (VAPID) | Décision utilisateur explicite. **Nuance à ne pas oublier** : ce mécanisme (Echo + `Notification` API déclenchée en JS) ne délivre rien si le navigateur est complètement fermé — seulement tant que l'app est ouverte (onglet actif ou arrière-plan). Un vrai push hors-ligne nécessiterait un Service Worker + VAPID, ou Pusher Beams (produit séparé, payant au-delà d'un seuil) |
| 28 | **Aucune** notification n'implémente `ShouldQueue` — ni `TwoFactorCodeNotification`, ni les notifications métier | ⚠️ **Réécrite le 2026-08-03** : cette ligne affirmait que les 4 notifications métier étaient `ShouldQueue` et que seul l'OTP en était exempté. C'est faux — plus aucune ne l'est. Le raisonnement d'origine tient toujours pour l'OTP (le code doit partir immédiatement, dépendre d'un worker bloquerait la connexion) ; pour les notifications métier, le non-queuage garantit que `database` et `broadcast` partent quoi qu'il arrive. Contrepartie assumée : l'envoi du mail est **synchrone**, donc une latence SMTP ralentit la requête HTTP qui a déclenché l'événement. Acceptable au volume actuel (quelques destinataires par événement) ; à revoir si un événement doit notifier un pool large |
| 38 | **L'ordre d'évaluation d'une ability est : gel → étape → rôle → assignation** — le raccourci administrateur vient *après* le contrôle d'étape, jamais avant | Une ability doit encoder *quand* l'action est légitime autant que *qui* peut la faire. Trois abilities plaçaient `hasRole(Administrateur) return true` avant le contrôle d'étape (`update`, `delete`, `genererDocuments`) et trois après (`gererFormalites`, `cloturerDocuments`, `genererCourriers`) : l'incohérence permettait de régénérer un acte à l'étape Signature — donc après validation de la certification, sur un contenu qu'elle n'a pas vu — ou de supprimer un dossier engagé auprès d'un organisme. L'administrateur garde son passe-droit sur les **rôles** (il n'a pas besoin d'être assigné au dossier), plus sur le **moment**. **Nuance à ne pas perdre** : `update` couvre les informations générales, légitimes à toutes les étapes ouvertes — il n'y a pas d'étape à y contrôler au-delà du gel, et son raccourci admin reste avant le `match`. Uniformiser mécaniquement les six abilities aurait cassé le fonctionnement normal **Corollaire découvert le 2026-08-04 en réintroduisant l'étape Initialisation** : ajouter une étape à `EtapeDossier` fait échouer bruyamment les `match` exhaustifs côté PHP — c'est voulu — mais **passe en silence côté JavaScript**. `ETAPE_ORDER` (stepper de la fiche et de la liste), `ETAPE_TAB` (onglet d'atterrissage) et le `switch` de `getStepBlockers()` n'ont aucun filet : un oubli y donne un stepper amputé et un `indexOf()` à -1, sans erreur. Les traiter fait partie de la manœuvre. |
| 39 | Les **règles légales** (capital minimum, commissaire aux comptes, capacité juridique) sont bloquantes et vivent dans des enums à `match` exhaustif ; leurs **montants** sont paramétrables | Ce sont des contraintes de droit, pas des préférences : produire les statuts d'une SA sous-capitalisée expose l'office. Elles sont donc branchées dans `erreursDeConstitution()` comme l'accord client. La distinction code/paramètre suit la nature de la règle : « une SARLU admet un associé unique » ne change pas sans réécrire le droit des sociétés (code), le seuil de 140 000 000 GNF changera par voie légale (`Setting`). Corollaire découvert à l'implémentation : la forme juridique se déduit du **code du type d'acte** et non du questionnaire — `soc.forme` n'existe que dans un seul des questionnaires de société, et les 10 dossiers réels en sont dépourvus |
| 38 | `clients.prenom_nom` scindé en `nom_famille` + `prenoms`, mais **conservé en accessor et mutateur** | La règle 4 exige le nom de famille en majuscules dans les actes : impossible avec un champ unique, on ne sait pas quelle partie est le nom. La scission était donc inévitable — mais `prenom_nom` est référencé par les 63 modèles Word non normalisés, par l'intake public et par le répertoire. L'accessor le restitue en lecture, le mutateur le découpe en écriture, `$appends` le remet dans les réponses JSON : aucun appelant existant ne casse. La découpe (dernier mot = nom de famille) est faillible sur les noms composés, d'où sa journalisation à la migration |
| 37 | **Un dossier clôturé est figé** — `DossierPolicy::estFige()` refuse toute modification de contenu, et ce contrôle précède le raccourci administrateur | Le gel porte sur l'**état du dossier**, pas sur le rôle : c'est pourquoi il s'évalue avant `hasRole(Administrateur)`, contrairement à tous les autres contrôles de la policy. En notarial, altérer un dossier clôturé — retirer la vérification d'une pièce, déposer une nouvelle version signée, ajouter un paiement, régénérer un acte — n'a aucun usage légitime et ruinerait la valeur probatoire de la clôture. Avant cette décision, rien ne figeait un dossier clos : un administrateur pouvait tout y faire, et `gererFacturation` n'avait même aucun contrôle d'étape. Corollaire assumé : aucune route ne permet de rouvrir un dossier clôturé (`reculer()` n'est atteignable que depuis un renvoi de certification). La consultation reste entièrement ouverte — figer n'est pas masquer |
| 36 | L'inventaire de clôture est **dérivé du workflow**, pas configuré par type d'acte ; la coche de vérification vit dans une table polymorphe `cloture_verifications` | La configuration (`obligatoire_cloture`) déclarait à l'avance ce qui devrait exister à la clôture, alors que chaque étape **produit** ses pièces : c'était une duplication qui pouvait contredire la réalité (modèle coché mais jamais généré → clôture bloquée sans recours ; modèle décoché → acte manquant qui passe). Dériver l'inventaire supprime la double saisie et le risque de divergence. Le classement porte sur `documentable_type` (ensemble fermé) et non sur `categorie` (libre, venant de `ModeleActe.type_document`), pour qu'un `match` exhaustif soit possible. Table polymorphe plutôt que colonnes sur trois tables : l'inventaire traverse `document_fichiers`, `courriers` et `recus`, et poser des colonnes de clôture sur `recus` serait déplacé ; elle enregistre en outre qui a vérifié et quand (valeur probatoire). Ce qui bloque la clôture est un **contrôle humain** — des pièces d'origines hétérogènes qu'aucune règle automatique ne peut déclarer complètes |
| 35 | L'état terminal d'une formalité est défini par un `match` **exhaustif** dans `StatutFormalite::estTerminee()`, jamais par une comparaison de chaîne | La suppression du statut `Cloture` a laissé un `!== 'cloture'` dans `DossierStepService`, transformant l'étape Formalités en cul-de-sac sans qu'aucune erreur ne se déclenche : une comparaison à une chaîne littérale reste valide même quand la valeur n'existe plus nulle part. Un `match` sur les cas de l'enum, sans branche par défaut, échoue au contraire à la compilation dès qu'un cas n'est pas classé. Corollaire : les requêtes SQL passent par `valeursTerminees()` / le scope `nonTerminees()` plutôt que par `where('statut', '!=', …)`. `retour_recu` est terminal ; `rejete` bloque **et** exige une correction, ce que le message d'erreur distingue explicitement |
| 34 | Un brouillon de dossier est une table dédiée (`dossier_brouillons`), pas un `Dossier` en étape « brouillon » ; ses pièces sont stockées sur le disque **privé** et une commande de purge est fournie | La référence notariale est attribuée à la création du `Dossier` : un brouillon abandonné laisserait un trou définitif dans la numérotation, et polluerait la liste des dossiers, le dashboard et les compteurs. Un brouillon n'est pas un dossier — c'est un formulaire en cours de saisie, qui n'appartient qu'à son auteur (403 même pour un administrateur). Conserver les pièces déjà téléversées (choix utilisateur) impose un stockage réel : disque `local` et non `public`, parce que ce sont des pièces d'identité sans dossier de rattachement. Contrepartie assumée et outillée : `ayelema:brouillons-purger`, en dry-run par défaut — le projet traîne déjà 117 orphelins hérités d'avant la GED unifiée, on ne recommence pas. Enregistrement **explicite** plutôt qu'auto-save : pas d'écriture continue, et le bandeau de reprise ne s'affiche jamais par-dessus une saisie en cours |
| 33 | La fiche `Client` est la source de vérité de l'identité ; `questionnaires.donnees` n'en est qu'une **projection dérivée**, et l'emplacement de projection est porté par la `Partie` | Renverse le fonctionnement antérieur, où sélectionner un client **recopiait** son identité dans les champs du questionnaire : l'utilisateur ressaisissait ce qu'il venait d'enregistrer, et la copie divergeait dès la première correction. `donnees` reste néanmoins matérialisé, car `ActesGeneratorService` est un moteur générique clé/valeur et les modèles Word attendent `${pp.prenom_nom}` — le supprimer aurait imposé de réécrire la génération de documents. Le point délicat : le serveur doit projeter quand une fiche est modifiée depuis le Répertoire, mais le schéma des questionnaires vit en JavaScript. Plutôt que de le dupliquer en PHP (dérive garantie), le lien est rendu **auto-descriptif** : le frontend persiste `donnees_prefixe`/`donnees_bloc`/`donnees_index` sur la `Partie`. Seule la liste des suffixes d'identité subsiste en double, verrouillée par un test de dérive. **Ne sont jamais projetés** : les champs propres à l'acte (`parts_chiffres`, `fonction`, `qualite`, `bq.*` de crédit) — la même personne peut détenir 100 parts ici et 5 ailleurs. Un dossier clôturé et un document signé/cacheté ne sont jamais réécrits |
| 32 | Les paiements sont plafonnés au total facturé, et le trop-perçu existant est signalé plutôt que corrigé automatiquement | Renverse la position antérieure (« payer plus que le dû reste normal », qui n'était de toute façon contrôlée nulle part côté serveur). Décision utilisateur explicite du 2026-08-03. Le contrôle est posé **sous verrou de ligne** parce que la validation seule est vulnérable à deux encaissements concurrents. Les données déjà en trop-perçu ne sont **pas** rectifiées par migration : ce sont des écritures financières, seul un humain peut décider quel paiement corriger — l'UI les rend visibles (rouge + bandeau) et bloque tout ajout. Corollaire déjà acquis : le total ne peut pas non plus baisser sous les paiements (lignes gelées + régénération refusée dès le premier paiement) |
| 31 | Canal `broadcast` forcé en `onConnection('sync')` plutôt que de rendre le worker de queue obligatoire | `BroadcastNotificationCreated` implémente `ShouldBroadcast`, donc l'événement est **queué** même quand la notification ne l'est pas. Avec `QUEUE_CONNECTION=database` et aucun `queue:work` lancé, plus aucune notification temps réel n'était émise : la ligne existait bien dans `notifications` (visible après rafraîchissement) mais ni toast ni badge — la cause réelle du « parfois ça ne passe pas ». `CanauxNotification::toBroadcast()` renvoie un `BroadcastMessage` en `onConnection('sync')`, ce que `BroadcastManager::queue()` exécute immédiatement (il lit `$event->connection`). Alternative écartée : imposer un worker permanent en dev — rien ne garantit qu'il tourne, et l'échec est silencieux. Le worker reste nécessaire pour les `Mailable` explicitement `->queue()` (ex. `DemandeLienMail`) |
| 29 | Onglets `Dossiers/Show` jamais masqués, seulement estompés (`opacity-40`) selon l'étape atteinte | Alternative retenue à un show/hide strict : les onglets futurs restent cliquables (consultables) mais visuellement désaccentués via `TAB_STAGE` + `tabPasEncoreAtteint()` — "Informations" et "Facturation" sont exclus de ce mécanisme (toujours pleinement visibles, transversaux). L'ancien onglet "Parties" a été fusionné dans "Informations" (gestion des personnes désormais inline) et "Journal" a été renommé **Historique** puis sorti de la barre d'onglets vers un dialog dédié (le champ backend `dossier.journal` n'a pas été renommé, seul le libellé/l'emplacement UI a changé) |
| 30 | `DocumentFichier` polymorphe unique plutôt que 3 systèmes séparés (`documents`, `formalite_pieces`, `Partie.pieces`) | Les trois évoluaient déjà en parallèle avec des conventions de stockage divergentes et aucun vrai historique de versions (chaque régénération d'acte écrasait le fichier précédent sans le nettoyer ni le référencer — 117 orphelins accumulés dans `storage/app/public/dossiers/*`). Un modèle polymorphe + `document_versions` centralise `nouvelleVersion()`/`restaurerVersion()` une seule fois. Contrepartie assumée : `dossierGouvernant()` sur `DocumentFichier` doit résoudre le Dossier réel (direct, via `Formalite`, ou via `Partie`) pour que les policies (`genererDocuments`, `view`) restent valides quel que soit le documentable. Le JSON exposé au frontend pour les pièces de formalité garde volontairement les noms de champs historiques (`label`, `aUnFichier`…) pour ne pas casser `PieceGedRow.jsx` et les modals de dépôt/retour — seul `DocumentsTab` (nouveauté : historique de versions) expose le nouveau schéma (`categorie`, `est_fourni`…). La colonne `Partie.pieces` (JSON, jamais utilisée) a dû être supprimée dans la même foulée : elle entrait en collision avec la nouvelle relation Eloquent `Partie::pieces()` (un attribut de colonne réel prime sur une méthode de relation du même nom) |
| 40 | Les dates ont **deux formats contractuels** — `JJ/MM/AAAA` dans `questionnaires.donnees`, ISO dans les colonnes castées `date` — et la conversion se fait **avant validation**, en un seul endroit | Les deux formats sont légitimes : le modèle Word reçoit la valeur de `donnees` telle quelle (et n'en dérive `_jma`/`_lettres` que depuis du français), tandis que Carbon et MySQL ne lisent que de l'ISO. Ce qui manquait n'était pas une règle mais son énoncé : cinq endroits la violaient. Deux modales postaient du français vers une colonne castée, où PHP lit du **mois/jour américain** — `13/05/1985` faisait échouer `strtotime` et la règle `date` refusait une date valide (l'erreur signalée par l'étude), tandis que `01/04/1985` devenait le **4 janvier**, enregistré sans la moindre erreur. Trois autres modales faisaient déjà le bon geste : le correctif est un alignement, pas une invention. Symétriquement, la projection écrivait de l'ISO dans `donnees` et le miroir JS y recopiait l'horodatage de l'API, imprimé tel quel dans l'acte authentique. **Pourquoi les tests ne l'ont pas vu** : `ControlesClientTest` était écrit en ISO — il éprouvait les règles, jamais le format que le formulaire envoie ; `ClientProjectionTest` allait plus loin et *verrouillait* l'ISO dans `donnees`. La leçon est portée par `FormatsDatesTest`, qui part du format de l'interface. Conversion plutôt que refus dans `Normalisation::datesEnISO()` : un import historique reste servi, et c'est le **silence** qui était grave, pas le format. Reprise des données : 3 fiches clients (7 dates) réinversées — jour ≤ 12 seulement, au-delà l'inversion était impossible — avec un témoin `dates_a_confirmer` hors `$fillable` qui affiche les **deux lectures** et invite au recontrôle sur la pièce d'identité, car le mécanisme est certain mais une ligne prise isolément reste ambiguë ; il se lève au premier enregistrement de la fiche. Les 6 clés de questionnaire en horodatage sont normalisées **de forme, jamais de fond** — ce qui la distingue de la reprise des régimes matrimoniaux (où l'on aurait corrigé la saisie d'une personne) : on ne répare ici qu'une sérialisation qui rendait l'acte inutilisable |
| 41 | **Un seul moteur de rendu de champ de questionnaire** (`ChampQuestionnaire.jsx`), et un `CLAUDE.md` qui impose de chercher les autres détenteurs d'une règle avant d'implémenter | Le rendu était recopié dans trois écrans — assistant de création, modal « Modifier le questionnaire », formulaire public d'intake — et **quatre comportements de suite** n'ont été implémentés que d'un côté : `checkbox_group` (absent de deux écrans sur trois), la cascade géo (assistant seul), `readonly` (le champ « Pays » restait modifiable dans l'assistant alors qu'il était verrouillé ailleurs), et la cohérence des dates (nulle part, alors que la fiche client la contrôlait). Aucun test ne pouvait l'attraper : il n'y avait pas de règle à vérifier, mais trois implémentations toutes « justes » chez elles. `PariteRenduQuestionnaireTest` crée la règle — il interdit qu'un écran redéclare un `field.type ===`, et vérifie que tout type déclaré dans `questionnaires.js` est traité par le moteur (un type inconnu sortait en champ texte, silencieusement). **Ce qui reste délégué** : `repeatable` et `checkbox_group` portent un câblage propre à chaque écran (pool de clients, pièces en attente, exclusions de modification, aplatissement d'un rôle à l'intake) — ils passent par `rendreRepeatable`/`rendreChoixMultiple` plutôt que par une abstraction qui mentirait sur son contenu. La recherche imposée par la règle a immédiatement trouvé deux défauts de plus, invisibles autrement : `gerant_entrant.*` est un bloc **dérivé** de `GER_FIELDS` par substitution de préfixe, ses trois champs géo n'étaient donc dans aucun triplet et n'avaient aucune cascade ; et `updateQuestionnaire` ne capturait pas `$projection` dans sa closure de transaction, ce qui faisait échouer **tout enregistrement du questionnaire** par une ErrorException — transaction annulée, saisie perdue, 500 à l'écran |
| 42 | Le marqueur `a_verifier` d'un lieu est **informatif**, jamais bloquant ; il se lève par une action dédiée (et en lot par parent), et **plus par un renommage** | L'étude se retrouvait devant 53 quartiers marqués sans aucun moyen de les confirmer : seul un renommage levait le drapeau, ce qui faisait du renommage le seul chemin de validation — un accident, pas une décision. Renommer corrige une orthographe, valider confirme que le lieu existe et qu'il est bien placé. Le lot est borné aux **enfants directs** et jamais récursif : valider une ville ne doit pas confirmer en silence des dizaines de quartiers que personne n'a lus. Le blocage réellement rencontré n'était d'ailleurs pas le marqueur mais le **référentiel vide** — 33 des 39 communes n'ont aucun quartier (seule Conakry est peuplée) alors que le quartier est obligatoire dans 11 déclarations : le champ affichait « — Choisir — » devant une liste vide et le blocant répondait « Choisissez une valeur », sans nommer le seul recours. `LieuSelect` remonte désormais le nombre d'options à `blocantsEtape`, qui distingue « rien à choisir » de « rien de choisi ». Rien n'est amorcé comme donnée : les listes de quartiers guinéens ne sont pas garanties, le référentiel se peuple par l'usage réel |
| 43 | `questionnaires.donnees` est validé côté serveur sur la **cohérence des dates seulement**, pas sur les champs obligatoires | `donnees` était `['required', 'array']` : toute la validation du questionnaire vivait dans le navigateur, et les 25 champs de date n'étaient contrôlés nulle part — un acte authentique pouvait porter une pièce expirant avant d'avoir été délivrée. La distinction est de nature, pas de commodité : la visibilité d'un champ dépend des `showIf` du schéma, qui vit en JavaScript (décision #33), donc l'exiger côté serveur imposerait de dupliquer ce schéma et de le faire diverger ; la cohérence **entre deux dates** ne demande aucune connaissance du schéma. `CoherenceDonneesService` descend dans les blocs répétables (les associés portent leurs champs sans préfixe) et lit explicitement `d/m/Y` — `Carbon::parse` y est proscrit, c'est lui qui a inversé sept dates en base. Ne s'applique **pas aux brouillons** : un brouillon est une saisie en cours (décision #34). Les bornes non arbitrées restent absentes — `bail.date_prise_effet` est légitimement future, et je ne sais pas quelle borne donner à `hypotheque.date_acte` : une contrainte inventée est pire qu'une absente |
| 44 | Le référentiel des lieux part **en une seule réponse** et se filtre côté navigateur ; son contenu vient d'un **import versionné et traçable**, mais **sans les quartiers hors Conakry** | La cascade interrogeait un point d'entrée par niveau **et par champ** : 18 requêtes à l'ouverture d'un questionnaire de modification, puis une par choix de ville ou de commune. C'est cette multiplication que l'étude percevait comme une lenteur — le référentiel entier ne pèse que 16,5 Ko (3,1 Ko compressé) pour 447 lieux, soit moins que dix-huit allers-retours, et l'écart se creuse en production où la latence par requête domine. Le motif n'est pas inventé : le formulaire public d'intake recevait déjà le référentiel complet dans ses props, faute de point d'entrée exposable à un tiers ; `Lieu::referentielComplet()` devient le détenteur unique de cette requête, et une **promesse au niveau du module** (`referentielLieux.js`) fait que le premier champ monté charge pour les dix-sept autres — vérifié à 1 requête pour 18 montages. Corollaire trouvé au passage : un lieu ajouté n'apparaissait que dans le champ qui l'avait créé, les autres servant la liste d'avant. **Côté données**, l'import (`ayelema:lieux-importer`, dry-run par défaut) porte les 39 préfectures et 353 communes réelles, dont les **13 communes de Conakry** de la loi L2024/003/CNT du 18 janvier 2024 — dont **Lambanyi**, celle de l'office, qui manquait alors que l'adresse de l'étude l'imprime. Le fichier de données est **versionné et non téléchargé à l'exécution** (un import doit être reproductible sans réseau), une colonne `source` rend chaque lieu auditable, et l'import **complète sans jamais réécrire** un lieu que l'étude a saisi ou corrigé — c'est elle qui connaît le terrain, pas un dump. Le dry-run a d'ailleurs évité trois doublons de préfecture, GeoNames nommant trois ADM2 « Préfecture de Dubréka » quand les autres portent un suffixe anglais. **Ce qui est délibérément absent : les 4 142 quartiers du pays.** Aucune source exploitable ne les couvre — OCHA/HDX ne descend à ce niveau que pour Conakry, GeoNames n'a aucun `PPLX` pour la Guinée — et un quartier inventé partirait dans un acte authentique. Même doctrine que pour les régimes matrimoniaux : une donnée fausse est pire qu'une donnée absente, et le message « aucun quartier au référentiel » nomme le recours |
| 45 | La hauteur de fenêtre s'exprime en **`dvh`**, les barres portent des **marges d'encoche**, et les contrôles de saisie font **16 px sur petit écran** | Trois défauts d'usage sur téléphone, tous invisibles pour `vite build` et pour la suite de tests. (1) `h-screen` vaut `100vh`, la hauteur de l'écran **barre d'adresse masquée** : la zone réellement visible est plus petite, d'un écart qui varie selon l'appareil et le navigateur — d'où « sur certains écrans ça loge, sur d'autres non ». Avec `overflow-hidden` sur la racine, ce qui dépassait n'était même pas rattrapable par défilement, et le menu passait sous la barre d'état. Corriger les layouts ne suffisait pas : `html { height: 100% }` se résout lui aussi sur la grande fenêtre, le socle CSS devait suivre. (2) L'encoche n'était prise en compte nulle part ; les utilitaires `pt-encoche`/`pb-encoche`/`pl-encoche` sont déclarés **une fois** et leur repli `env(…, 0px)` les rend inoffensifs sur un écran sans découpe — on les pose donc sans condition. `viewport-fit=cover` est **délibérément écarté** : il demanderait au navigateur de passer sous les zones système, l'inverse du but. (3) Sous 16 px, iOS agrandit la page à la mise au point d'un champ et **ne la réduit pas ensuite** — d'où le tableau de bord zoomé après une connexion, le champ e-mail étant en `text-sm`. Une règle CSS unique sous `@media (max-width: 767px)` plutôt qu'un correctif par composant : l'application porte 53 contrôles bruts dans 31 fichiers en plus des primitives. `maximum-scale=1` est écarté — une ligne, mais elle désactive le pincement pour zoomer sur un outil où l'on relit des actes et des pièces d'identité (WCAG 1.4.4). Trouvé en mesurant : `Ged/Index.jsx` employait `theme(spacing.header)` sans que le token existe, donc **Tailwind ne générait pas la classe** et la page n'avait aucune hauteur — une classe non générée est un défaut silencieux, d'où le test qui vérifie désormais le token. `AdaptationMobileTest` verrouille les trois règles, et chaque garde-fou a été éprouvé en réintroduisant le défaut qu'il surveille |
| 46 | Un `DialogContent` **ne se ferme pas** sur une interaction née d'un calque flottant Radix (`Select`, `Popover`, `DropdownMenu`) | Choisir un moyen de paiement fermait le dialogue et perdait la saisie. Cause : le menu d'un `Select` est **portalé** hors du dialogue — dans le DOM il en est frère, pas descendant — si bien que le clic sur une option était pris pour un clic « dehors ». Le défaut n'apparaissait que là où un `Select` **Radix** cohabite avec un dialogue : les modales à `<select>` natif ne l'ont jamais montré, d'où son passage inaperçu ; six écrans étaient concernés, pas seulement celui signalé. La garde vit dans la **primitive**, une fois pour toutes les modales, et elle est juste en elle-même indépendamment des rouages de Radix : **cliquer dans le menu d'un champ du dialogue n'est pas cliquer dehors**. Le voile, la touche Échap et le bouton de fermeture continuent d'agir. ⚠️ **Quatre hypothèses ont été falsifiées par la mesure avant celle-là**, et il faut le savoir pour ne pas les reprendre : `onOpenChange={onClose}` n'est pas fautif (`useControllableState` n'émet `onChange` que si la valeur diffère du prop, donc jamais `true` sur un dialogue contrôlé) ; le `SelectTrigger` ne soumet pas le formulaire (Radix lui pose `type="button"`) ; `react-select` **désactive** bien les événements extérieurs, donc l'imbrication des couches est correcte ; et les deux copies de `react-dismissable-layer` présentes dans le bundle séparent `{toast, tooltip}` de `{dialog, select}`, qui partagent donc leur registre. Les attributs surveillés sont ceux que Radix **émet réellement**, relevés dans les paquets installés — un sélecteur inventé ne filtrerait rien en silence, d'où le test qui vérifie leur existence dans `node_modules` |
| 47 | La note de frais sort en **PDF rendu en mémoire** (dompdf + vue Blade, comme les reçus), et **aucun téléchargement ne passe plus par un `<a download>` nu** | Deux défauts sous un seul symptôme : l'étude recevait un `telecharger.htm` inexploitable. (1) La route s'appelait `telechargerPdf` mais produisait un **`.docx`** — le gabarit Word rendu dans un fichier temporaire, expédié avec `deleteFileAfterSend`. Le nom de la méthode mentait sur ce qu'elle faisait, et aucun PDF n'a jamais été produit pour une facture. (2) Le bouton était un lien nu portant `download` : quand la réponse n'était pas le fichier attendu — erreur serveur, redirection parce que la session avait expiré — le navigateur l'enregistrait **quand même**, sous le nom du dernier segment d'URL. Un échec déguisé en succès, sans le moindre message. Le rendu réutilise le procédé de `RecuPdfService`, déjà en production : dompdf était **déjà une dépendance**. Écartée : la conversion du `.docx` en PDF, fidèle au pixel mais exigeant LibreOffice sur le serveur — dépendance système lourde, lente, panne de plus, et que le devbook signalait déjà comme non résolue. La mise en page suit **Facture_MAB_SARLU_v2 (1).docx**, l'exemplaire fourni par l'étude, relevé paragraphe par paragraphe et en-tête compris : papier à lettre, titre, numéro « … / MAB / 26 », date, n° de compte, objet suivi de sa parenthèse récapitulative, tableau dont chaque désignation porte sa précision sur une seconde ligne (les désignations la portent en base : « Insertion JAL (Journal Annonces Légales) », convention que `detailPrestations()` exploitait déjà), les deux lignes à montant variable « Timbres fiscaux » et « Rôles » marquées d'un tiret, total, arrêté en toutes lettres, courtoisie, signature. Palette reprise du document : #1A3A6B, #1A1A1A, #666666, trame #F5F5F5. ⚠️ Les pictogrammes du papier à lettre Word ne sont pas repris — dompdf n'embarque que DejaVu Sans, qui ne les contient pas, et ils sortiraient en carrés vides ; le PDF du reçu les emploie encore, même défaut à traiter. **Aucun téléchargement Word n'est offert** : un seul format, celui attendu — `FactureGeneratorService::genererDocument()` devient dormant et son docblock le dit. **Rendu en mémoire, jamais persisté** : décision reprise du contrôleur d'origine (le projet traîne 117 orphelins hors GED), et c'est ce qui supprime le fichier temporaire d'où venait la fragilité. Enfin `lib/telechargement.js` vérifie le type reçu et **le dit** ; les **7 autres liens nus** de l'application — documents, versions, courriers, GED — sont passés par lui dans la même manœuvre, au titre de la règle 1 de `CLAUDE.md` |
| 48 | La règle « rôle (+ type de personne) → pièces requises » est **servie en données par le serveur** (`Partie::reglesPiecesRequises()`) et seulement *lue* côté JavaScript (`resources/js/lib/piecesRequises.js`, qui ne contient aucun nom de rôle ni de jeu) | Elle était recopiée à **quatre** endroits — `RepeatableGroup.jsx`, `Create.jsx`, `Show.jsx`, plus la normalisation physique/morale de `partiesPayload.js` — et les quatre avaient divergé : 3 rôles couverts sur 7, une liste blanche de sept rôles sans aucun jeu déclaré côté PHP, et `show()` qui ne passait même pas la prop. Une pièce jamais demandée ne produit pas d'erreur : elle produit un dossier bloqué à l'étape suivante, sans motif lisible. `PiecesRequisesParRoleTest` interdit désormais la recopie plutôt que d'en vérifier l'exactitude, et exige que **tout** `clientRole` du schéma soit classé côté serveur — dans `JEU_PAR_ROLE` ou dans `ROLES_SANS_PIECES`, jamais dans aucun des deux |
| 49 | `donnees_prefixe`, `donnees_bloc` et `donnees_index` sont **validés** dans `StoreDossierRequest::partiesRules()` | Ils étaient émis par le frontend et `$fillable` sur le modèle, mais absents des règles — donc écartés par `validated()`, sur lequel travaillent `store()` **et** `updateQuestionnaire()`. Mesuré le 2026-09-24 : les trois colonnes étaient `NULL` sur les 36 parties de la base de développement, `estProjetable()` toujours faux, et **tout `ClientProjectionService` dormant depuis le 2026-08-03** — la décision #33 sans aucun effet. `ClientProjectionTest` passait au vert parce qu'il construit ses `Partie` directement en base, sans passer par HTTP. `LocalisationPartiesTest` couvre désormais le chemin réel |
| 50 | La **représentation d'une partie à l'acte** (procuration, tutelle, représentant légal) est portée par le **représenté** : colonnes `represente_par_partie_id` + `representation_*` sur sa ligne, le représentant étant une `Partie` de rôle `mandataire` **sans aucune localisation** dans le questionnaire | Cardinalité : un même mandataire porte couramment les pouvoirs de plusieurs mandants du même acte. Sur le représentant, la clé étrangère aurait imposé une ligne `parties` par mandant pour le même homme — trois jeux de pièces, trois fois la même CNI en GED, et un `piecesReprenables()` se proposant à lui-même. Et le titre (date, forme, autorité) est propre à chaque mandat : une ligne, un mandat. Le représentant n'occupant aucun emplacement, sa projection ne **peut pas** écraser celle du représenté : elle va dans un sous-espace dérivé (`pp.repr_*`, ou `repr_*` à plat dans un item de bloc). La **procuration est une pièce du représenté** (c'est son mandat), la **CNI une pièce du mandataire**. Corrélation par `cle_locale` et résolution en seconde passe — le mandataire n'a pas d'id quand le mandant est créé — et un seul chemin de résolution, création comme édition. Suppression par **accessibilité dans le graphe** : est supprimé tout mandataire que plus aucune partie ne désigne, règle idempotente et insensible à l'ordre du payload |
| 51 | La **mention de comparution** (`${pp.comparution}`, `${associes.comparution}`) est composée par `MentionComparutionService` et écrite **dans la projection**, jamais dans `ActesGeneratorService` | `TemplateProcessor` n'a aucun conditionnel : un modèle Word ne peut pas choisir entre « A ce, présent » et « ici représenté par… ». La variabilité doit donc être absorbée dans la valeur. Et elle doit l'être **dans `donnees`** : `reprojeterDossiersDuClient()` ne régénère les actes que si `donnees` a changé — une mention dérivée au moment de la génération laisserait l'acte avec l'ancienne identité du mandataire, sans qu'aucun mécanisme ne le signale. La fiche de recueil, qui lit `donnees`, doit par ailleurs porter la mention : c'est le document que le client signe. ⚠️ Exception assumée à « la projection complète, elle n'efface pas » : le sous-espace `repr_*` **est** effacé quand la représentation est retirée, sinon un mandataire révoqué resterait imprimé. Critère général — la projection peut effacer exactement ce qu'elle seule écrit |
| 52 | Les initiales dérivées d'un nom se prennent avec **`mb_substr`**, jamais par `$mot[0]` | Indexer une chaîne PHP rend un **octet**. La première lettre d'un prénom accentué — Éric, Élodie, Étienne, Ébrima — en occupe deux : les initiales n'étaient donc plus de l'UTF-8 valide, `json_encode()` renvoyait `false`, et **toute réponse les contenant partait en 500** — la fiche dossier pour une partie, la liste des brouillons pour un utilisateur — sans que le message nomme le nom en cause. Trouvé le 2026-09-24 en remontant la piste d'un test qui échouait **au hasard**, selon les noms que Faker tirait en locale `fr_FR` ; trois passages sur quatre étaient verts. Zéro cas en base à cette date : le défaut était latent, et l'aurait été jusqu'au premier client prénommé Émile. Corrigé sur `User` et `Partie` — les deux seuls porteurs — et verrouillé par `InitialesAccentueesTest`. La leçon dépasse les initiales : **un test intermittent est un défaut, pas un aléa** |
| 53 | La **règle 7** (associé mineur) exige désormais une représentation **légale déclarée au dossier**, et non plus deux mots dans `clients.representant_legal` / `representant_qualite` | La tolérance s'obtenait en tapant un nom et une qualité dans deux champs de texte libre conçus pour les personnes morales et détournés faute de mieux : aucune personne réelle derrière, aucune pièce, rien dans l'acte produit — une case à cocher déguisée. Elle exige maintenant un tuteur désigné, avec sa fiche, sa CNI et sa mention de comparution. **Mesuré avant bascule** (2026-09-25) : zéro fiche physique portant `representant_legal`, zéro associé mineur, zéro dossier impacté — la précaution prévue au plan (compter et prévenir l'étude) s'est révélée sans objet. `clients.representant_legal` **reste**, avec son sens d'origine et lui seul : 63 modèles Word en dépendent. Une procuration ne couvre pas la minorité — seul le motif `legale` lève l'obstacle |
| 54 | Le **formulaire client public n'expose jamais** la représentation | Trois raisons, dont deux structurelles : `Intake/Show.jsx` rend les champs du rôle **sans évaluer `showIf`** et exige tous les `required` — le bloc y apparaîtrait déployé et ses champs conditionnellement obligatoires seraient exigés sans condition, empêchant tout client non représenté d'envoyer sa demande ; qualifier un mandat est un acte juridique qui n'appartient pas au client (même parti que `modif.types`) ; et l'intake ne produit qu'une `Partie` sans téléversement, donc un représentant sans fiche ni procuration n'apporterait rien. Exclusion **par construction** dans `getPublicIntakeFields()` et non par omission dans le schéma, qui est partagé avec les écrans internes : une édition ultérieure le réexposerait en silence. `IntakePublicRepresentationTest` l'affirme |
| 55 | Un **représentant est rendu à l'intérieur de la carte** de la personne qu'il représente, et `balises-resolvables.txt` déclare le sous-espace `repr_*` **et** `comparution` | À plat, les représentants apparaissaient en cartes sœurs badgées « mandataire », comme des parties de plus à l'acte — ce qu'ils ne sont pas. ⚠️ Un représentant dont le lien n'a pas résolu reste rendu **au premier niveau** : une personne qui disparaît en silence d'un dossier notarial est le pire résultat possible, mieux vaut une carte orpheline que `ReglesRepresentationService` signale par ailleurs comme un blocage. Côté balises, la projection re-préfixe **toute** l'identité d'une fiche (`repr_nom`, `repr_adresse`, `repr_identite_notariale`…) là où le questionnaire n'en déclare qu'une vingtaine en saisie : se fier aux seuls champs du schéma aurait laissé la moitié des balises hors de la liste, et `verifier-balises.php` aurait refusé un modèle qui les emploie — l'étude en aurait conclu qu'elles n'existent pas. `BalisesRepresentationTest` confronte le fichier à `ClientProjectionService::suffixesRepresentation()` |
| 56 | L'état « en liquidation » est un **statut de la fiche société** ({@see StatutSociete}), jamais une étape de dossier, et la colonne `societes.actif` est supprimée | Une liquidation dure des mois ou des années : pendant ce temps le dossier de dissolution est clos depuis longtemps et celui de clôture n'est pas ouvert. L'état appartient donc à la personne morale, pas au dossier qui l'a fait changer d'état — en faire une huitième étape aurait immobilisé un dossier pendant trois ans. **Quatre cas et non trois** : le délai de radiation se mesure depuis la clôture, et juridiquement la personne morale survit à la clôture jusqu'à la radiation ; en faire un état dérivé, c'est un état réel qu'aucun `match` n'obligerait à traiter. `actif` est supprimée parce qu'elle prétendait exactement cela sans jamais l'avoir fait — **mesuré : 14 fiches sur 14 à `true`, aucun écrivain, un seul lecteur** — et parce que son intention (« une société dissoute ne doit plus être proposée ») est désormais **contredite** par la conception : la clôture doit précisément désigner une société dissoute. L'autocomplétion ne filtre donc plus rien et affiche un **badge de statut** : le dépôt préfère un blocage énuméré à un bouton grisé, et une fiche absente d'une liste n'explique rien. Le défaut par modèle (`$attributes`) double celui de la colonne : sans lui, `Societe::create()` laissait `statut` à `null` en mémoire et l'autocomplétion rendait une 500 |
| 57 | `SOC-DIS` se décline en **deux variantes** (`dissolution`, `cloture_liquidation`) traitées en **deux dossiers**, et le contrat `VarianteTypeActe` gagne `clesQuestionnaire()`, `depuisDonnees()` et `documentsReference()` | Deux assemblées séparées de mois ou d'années, deux prestations facturées séparément : deux dossiers. Mais une seule procédure — en faire deux types d'acte aurait doublé nomenclature, questionnaire et grille tarifaire pour une distinction que la variante porte déjà. L'élargissement du contrat a supprimé une duplication **mesurée** : `donnees['modif.types'] ?? donnees['modif.type']` était recopié dans **cinq** lecteurs (ActesGeneratorService, DossierController, Bareme, ReglesSocieteService, SocieteMutationService), dont deux portaient en plus un `!== 'SOC-MOD'` codé en dur — déclarer une seconde catégorie déclinée demandait de retrouver sept endroits, dont aucun n'échouait si on en oubliait un. Un **seul** questionnaire avec un champ de phase, et non deux clés : deux clés auraient rendu `TYPE_ACTE_CODE_MAP` dépendante de la variante, donc obligé à toucher les trois moteurs de rendu — le défaut même que `ChampQuestionnaire.jsx` a été créé pour fermer |
| 58 | `VarianteDissolution::documentsReference()` rend **`null`**, et **aucun barème de dissolution n'est créé** | `null` ne dit pas « aucun document » mais « aucune règle écrite ne dit lesquels » — l'application retombe alors sur les gabarits rattachés, comportement déjà retenu pour les créations, ventes et baux. Le compte rendu de juillet 2026 est la seule référence versée au projet et il ne contient **zéro** occurrence de dissolution, liquidation ou radiation. Fabriquer une liste la ferait afficher comme faisant foi par l'écran Processus, et `divergeDeLaReference()` la défendrait ensuite contre les corrections de l'étude. Même raisonnement pour les tarifs : SOC-DIS héritait de **sept** barèmes de constitution (mesuré), dont une « Immatriculation RCCM » et une « Obtention NIF » facturées sur une société qu'on radie ; ils sont désactivés sans rien en remplacement. Conséquence assumée et **visible** — facture presque vide, aucune formalité automatique : faux-par-omission se corrige en quelques lignes de seeder, faux-par-invention se découvre sur une facture. ⚠️ Inscrire SOC-DIS au registre des variantes a **créé** un défaut qu'il a fallu corriger dans la même passe : `processus()` rendait `'complet' => true` sur une procédure vide, `collect([])->every()` valant `true` — un silence remplacé par un mensonge |
| 59 | Les **délais de liquidation alertent, ils ne bloquent jamais** ({@see JalonLiquidation}), et les effets d'un dossier sur la fiche société passent par un **registre** (`EffetsFicheSociete`) plutôt qu'un `match` | Mandat du liquidateur, clôture sous trois ans, radiation sous un mois : ces trois chiffres circulent et **ne viennent d'aucune source citable**. Ils sont donc des paramètres (`Setting::get()`), chacun portant `aVerifier()` et une `source()` que l'alerte répète en toutes lettres — une alerte fondée sur une hypothèse qui ne le dirait pas ferait agir l'étude sur une contrainte qui n'existe peut-être pas. Un test affirme que **tous** les jalons sont `aVerifier()` : il échouera le jour où l'étude en validera un, et c'est le rappel voulu. Côté effets, un `match` sur `typeActe->code` porte sur une chaîne de base et exigerait une branche par défaut ; le registre laisse chaque effet porter sa propre condition. **Retour arrière asymétrique**, assumé : le cycle de vie revert (l'état d'avant se déduit de la phase), la modification statutaire non (il faudrait la reconstituer depuis le questionnaire, or une correction portée au registre entre-temps serait écrasée sans trace) — elle journalise un avertissement à la place. ⚠️ La garde d'idempotence doit porter sur **l'étape du dossier**, pas sur le seul état de la fiche : une première version comparait `statut === statutApres()`, ce qui exemptait aussi une société dissoute par *un autre* dossier et désarmait « on ne dissout pas deux fois » en silence — deux tests l'ont attrapé |
| 60 | La **pièce d'accord de l'Initialisation** porte un **niveau d'exigence** par type d'acte ({@see ExigenceAccord} : bloquante / attendue / sans objet), déclaré en code ({@see AccordsInitialisation}) et surchargeable depuis Paramètres ; et les **règles métier remontent au panneau** « conditions requises » | L'exigence était uniforme pour les 24 types : tous devaient téléverser une pièce signée. `Dossier::pieceAccordAttendue()` savait déjà en changer le **nom** selon le type — c'est elle qui portait « Décision d'assemblée des associés » pour `SOC-MOD` — mais jamais son caractère obligatoire, si bien qu'un dossier de dissolution réclamait une fiche de recueil imprimée par l'étude et **restait bloqué dessus** : mesuré, c'était son **seul** obstacle. Le blocage datait du 2026-08-14, et **13 des 20 dossiers** ayant dépassé l'Initialisation n'ont aucune pièce d'accord — tous antérieurs. **Registre à repli et non `match` exhaustif** : les types d'acte sont des *données*, créées depuis Paramètres et dans les tests, et un `match` sans `default` exploserait au premier type ouvert ; le repli vaut comportement historique, ce qui rend la passe sûre pour les 22 types qu'elle ne nomme pas. **Trois niveaux et non deux** : `Attendue` est le registre qui manquait — montrer sans imposer —, seul moyen d'exposer une exigence que l'étude n'a pas arbitrée sans ni l'inventer ni la taire. La **conséquence est composée par le niveau**, jamais écrite dans le libellé : les deux textes historiques finissaient par « Le dossier ne pourra pas passer en certification sans elle », phrase qui devenait fausse au premier basculement. Côté panneau, `getStepBlockers()` ignorait `ReglesSocieteService::anomalies()` — dont le docbloc affirmait pourtant le contraire — si bien qu'un clerc déposait l'accord, cliquait « Avancer », et découvrait *alors seulement* l'incohérence ; le serveur les expose désormais (`anomaliesMetier()`), le JS les rend, et une règle ajoutée demain apparaîtra sans une ligne de front. ⚠️ Durcir une exigence **bloque rétroactivement** les dossiers en cours (`verifierEdition()` rejoue les contrôles de constitution) : l'écran affiche leur nombre avant enregistrement |
| 61 | Les **deux actes réels de l'étude** (dossier L'OR D'AFRIQUE, décembre 2023) sont la source de la phase 1 : gabarits balisés, et **cinq corrections de conception** qu'aucune supposition n'aurait trouvées | Le liquidateur y est **une personne morale** — « le Cabinet TEDSOM SARLU, représenté par Monsieur … » — alors que le bloc de saisie, dérivé du gérant, ne décrivait qu'une personne physique : l'acte était **improduisible**. Son mandat dure **trois mois fixés par l'assemblée**, ce qui invalidait non la valeur mais le **principe** du paramètre global de 36 mois : une durée décidée acte par acte est une donnée de dossier, pas un seuil d'étude — `JalonLiquidation::cleDonneesDelai()` la lit désormais, le paramètre ne servant que de repli, et une échéance tirée de l'acte perd le marqueur « à vérifier ». Le requérant comparaît « non présent, mais représenté par … en vertu d'une procuration » : c'est `${pp.comparution}`, et **aucune partie n'était déclarée** pour le porter. Il existe un **siège de liquidation** distinct du siège social. Enfin les deux actes se contredisaient entre eux — « (EN LIQUIDATION) » contre « (EN COURS DE LIQUIDATION) », « Immeuble FiBank » contre « Immeuble VISTA BANK » pour le **même office** — d'où `${soc.mention_liquidation}` dérivée du statut, et `${office.adresse}`. ⚠️ Leur **calcul d'article 5 est faux de vingt jours** (constitution 24/08/2021, durée « réduite à deux ans quatre mois » expirant « le 04/12/2023 », alors que 24/08/2021 + 2 ans 4 mois = 24/12/2023) : `${dissolution.duree_reduite}` le calcule, et un calcul ne se trompe pas de vingt jours dans un acte authentique. `personneBimodale()` sert les deux emplacements plutôt que de redéclarer dix-sept mentions d'identité une quatrième fois ; il n'inscrit **pas** le rôle dans `ROLES_ADMETTANT_PERSONNE_MORALE`, qui ne gouverne que le jeu de pièces — le liquidateur reste sans pièces. ⚠️ L'insertion est **reconstruite et non convertie** (binaire OLE2, illisible par PhpWord, aucun convertisseur disponible) : sa mise en page est approchée et l'étude doit la relire |
| 62 | Les **données délivrées par une autorité sont captées au retour de la formalité** ({@see DonneeAuRetour}), déclarées par barème et portées **aussitôt** à la fiche société | Le versant fichier fonctionnait — 27 formalités sur 29 portaient leurs pièces — mais la **donnée se perdait** : **12 numéros RCCM ou NIF sur 14** n'atteignaient jamais le registre, et 5 des 6 sociétés dont le dossier avait dépassé les formalités n'avaient ni l'un ni l'autre. Le piège était **structurel** : les 7 questionnaires de constitution ne demandent ni `soc.rccm` ni `soc.nif` — à juste titre, le numéro n'existe pas encore — mais `modification` et `dissolution` les exigent. Le seul moment où l'application pouvait l'apprendre n'était pas capté ; le seul moment où elle le réclamait était le dossier suivant. **Écriture dès le retour et non à l'Expédition** : un numéro délivré par une autorité est un **fait**, vrai à son arrivée, là où une modification statutaire attend l'Expédition parce qu'elle doit devenir *opposable* — les deux moments diffèrent parce que les deux natures diffèrent. **Trois branches et non deux** : vide → écrire, identique → ne rien faire (ce qui rend un double enregistrement inoffensif), **différent → ne pas écraser mais signaler**. La troisième est celle qui compte : « ne jamais écraser » seul rendrait une faute de frappe définitive. ⚠️ **Les balises `${retour.*}` sont vides dans un acte déjà produit**, et c'est structurel — les actes sortent à l'Édition, la formalité revient deux étapes plus tard ; le service **signale** les actes à régénérer et ne les régénère pas, `regenererDocument()` écrasant une correction manuelle. La consommation, elle, était **déjà câblée** : `ficheRenseigneChamp()` masque `soc.rccm` dès que la fiche le porte, donc le dossier suivant cesse de le demander sans une ligne de front. Aucun format de RCCM n'est validé — trois formes coexistent (`GN.TCC.2021.B09995`, `GN-CON-2020-B-XXXX`, `TR45645`) |
| 63 | Le **retour rejeté est rétabli** avec son motif, et le contrôle des pièces ne s'y applique pas | Retiré le 2026-08-14 avec la capture de `reference_document_recu`, il avait rendu `StatutFormalite::Rejete` **inatteignable** — alors que `DossierStepService::verifierFormalites()` gardait son message « À corriger et redéposer » et que le docblock de `retour()` décrivait toujours « résultat positif ou rejeté ». Une branche morte décrite comme vivante dans deux endroits. ⚠️ Le contrôle « toutes les pièces fournies » est **explicitement écarté** sur un rejet : un rejet n'apporte pas les pièces attendues — c'est sa définition — et le contrôle inconditionnel de la version précédente l'aurait rendu inenregistrable. Un motif est en revanche obligatoire : sans lui, « à corriger » ne dit pas quoi corriger |
| 64 | Une **remise de ligne de facture** est stockée sous la forme où elle a été **exprimée** (`remise_type` + `remise_valeur`), jamais sous son résultat ; et le droit de remiser est **figé sur la ligne**, copié du barème à la génération | Deux façons de dire la même chose — « 450 000 GNF » ou « 10 % » — mais elles ne réagissent pas pareil à un tarif qui change : un pourcentage suit le nouveau montant, un montant reste ce qu'il est. Stocker le montant calculé perdrait cette distinction à la première régénération, et `FacturationService::genererFacture()` **supprime et recrée** toute la facture. Les remises y survivent, relevées par `bareme_id` — la seule chose stable entre l'ancienne facture et la nouvelle ; sans cela une décision commerciale disparaissait en silence. Le **droit** de remiser est copié sur la ligne et non relu du barème : une facture émise garde la règle du jour où elle a été établie, et une ligne ajoutée à la main — qui n'a aucun barème dont hériter — reste remisable. ⚠️ **Toutes les lignes ne se remisent pas** : mesuré, sur les 90 barèmes actifs, **16** seulement sont d'organisme « Notaire » — les **74** autres sont des débours. Remiser un débours n'entame pas une marge, cela fait perdre de l'argent réel — l'étude verse 180 000 GNF au greffe quoi qu'il arrive. Le défaut est donc « non remisable », ouvert par migration sur les seuls honoraires. Le montant de la remise n'est **pas** stocké, il se calcule : une seule source de vérité. Et `Facture::recalculerTotal()` quitte le SQL pour PHP — reproduire en expression SQL un plafonnement conditionnel aurait dupliqué le calcul qui décide de ce que le client doit |
| 65 | Une colonne de la fiche société n'obtient une **clé `soc.*`** que si un **gabarit la consomme** ; sinon elle reste une donnée de registre | Le réflexe était de projeter tout ce que la fiche porte. Mesuré sur les 37 modèles `.docx` du dépôt, c'était faux dans les deux sens. **Aucun** gabarit ne cite `${soc.nif}`, `${soc.jal_journal}`, `${soc.exercice_social}`, `${soc.notaire_origine}`, `${soc.date_acte}` ni les commissaires — les brancher aurait ajouté cinq champs à remplir pour rien. À l'inverse, `dissolution.docx` réclame `${soc.duree}`, `${soc.duree_lettres}` et `${soc.date_constitution}` **deux fois**, dans la phrase qui porte la décision (« la durée … initialement fixée à … à dater du … est réduite à … ») : les trois sortaient **vides**, faute d'être déclarées au questionnaire de dissolution. Le gabarit est donc l'arbitre, pas l'intuition. ⚠️ `tools/verifier-balises.php` ne pouvait pas l'attraper : il valide qu'une balise est connue **globalement**, et `soc.duree` l'était — par le questionnaire de *modification*, que ce gabarit n'utilise jamais. La bonne question n'est pas « cette balise existe-t-elle ? » mais « **ce** questionnaire la fournit-il ? », d'où `BalisesSocieteDissolutionTest`. Deux clés suffisaient : elles étaient déjà dans les deux tables de correspondance, donc préremplies et masquées sans une ligne de mapping |
| 66 | Le registre **rattache d'office** une personne à son rôle quand il n'en connaît **qu'une seule** pour ce rôle, et le **dit à l'écran** | Le chemin existait en entier — `societes.dossier_id` → les `parties` du dossier constitutif → `associesConnus()` → `personnesConnues` → les puces du sélecteur — et s'arrêtait au vivier : désigner l'associé unique d'une SARLU demandait **trois clics dans deux endroits** pour une information que la base porte (mesuré : `associe_unique` sur 12 des 14 fiches). Le commentaire qui justifiait ce demi-chemin — « un associé d'origine peut avoir déjà cédé toutes ses parts » — reste entièrement valable, mais **seulement dans le cas ambigu** : il ne dit rien du cas où le registre ne connaît qu'une personne. Au-delà d'un candidat, rien n'est décidé. ⚠️ Le rattachement **s'annonce** (« Rattaché depuis le registre — vérifiez qu'elle intervient toujours à ce titre »), parce que la liste des associés n'est **jamais** mise à jour après une cession : `SocieteMutationService` ne porte que le gérant, et `modif.repartition_apres` reste dans les `donnees` du dossier de modification. Un préremplissage muet serait le réalignement silencieux que le dépôt refuse ailleurs. Portée réelle : le président de SAS et le PCA/DG de SA ne sont pas des `Partie` mais des champs plats, donc invisibles du registre. **Complété le 2026-09-30** : la décision est sortie du composant React vers `rolesARattacherDoffice()` (lib/partiesPayload.js) — une règle qui choisit à la place du clerc doit être vérifiable sans rendre de React, d'où le contrôle E et ses **quatre abstentions** (candidat multiple, rôle déjà pourvu, candidat sans fiche, rôle porté par un bloc répétable). La dernière est préventive : `applyClientToSection()` déduit son préfixe de `fields[0].id`, donc un répétable lui ferait écrire `associes.nom` à côté du vrai tableau — sans effet aujourd'hui, silencieux demain |
| 67 | Une donnée captée au retour **comble** les questionnaires déjà ouverts, elle ne les corrige jamais | La décision « corriger une fiche société ne reprojette rien » (registre, 2026-08-11) reste entière : réaligner en silence contournerait le circuit du PV, de la certification et des formalités. Mais elle répondait à une *correction*, pas à un *trou* : la projection d'un dossier est figée au rattachement, si bien qu'un dossier de modification ouvert la veille du retour APIP continuait de réclamer un RCCM que le registre venait d'apprendre. Une clé **vide** ne porte aucune vérité concurrente — la combler n'arbitre rien. Ce sont les trois branches de la décision 62 appliquées dans l'autre sens : vide → écrire, identique → rien, **différent → laisser**. Un dossier clôturé n'est jamais touché : son questionnaire est l'instantané d'actes archivés. Effet de bord heureux — `Societe::versQuestionnaire()`, **sans aucun appelant de production** depuis sa création et vivante par ses seuls tests, en obtient un : en écrire une seconde aurait créé la divergence que le miroir existe pour éviter |
| 68 | Le **numéro RCCM ne s'écrit à la fiche que depuis le dossier qui a immatriculé** — critère porté par la donnée (`societes.dossier_id`), non par une liste de codes | Mesuré le 2026-09-30 : les barèmes « Immatriculation RCCM » et « Obtention NIF » existaient **aussi** sur `SOC-MOD` et `SOC-DIS` — la migration qui a semé `donnees_au_retour` les a servis par libellé — et y déclaraient `rccm_numero` / `rccm_date`. Tous inactifs, donc aucun dégât : la mine était armée, pas déclenchée. Le jour où l'étude en activait un, le numéro rendu pour une **modification** entrait dans `societes.rccm_numero` d'une fiche encore vide, c'est-à-dire l'écrasement d'identité que `DeclarationModificativeNumero` existe pour éviter en n'ayant, elle, **aucune** destination. Deux gestes : une migration nettoie les 4 barèmes, un garde-fou empêche la rechute. ⚠️ Le critère est `societes.dossier_id === $formalite->dossier_id` et non un `match` sur des codes : **les types d'acte sont des données**, créables en exécution, et une liste aurait refusé en silence la capture d'une forme ajoutée plus tard. `nif` n'est pas couvert — rien dans les mesures ne dit que l'administration fiscale ne peut pas en attribuer un après coup, et une contrainte inventée est pire qu'une contrainte absente |
| 69 | Un suffixe déclaré dans `SUFFIXES_IDENTITE` — donc **masqué** dès qu'une fiche est rattachée — doit être **produit** par `mapClientToPrefixedFields()` ; l'outil `verifier-sections-questionnaire.mjs` l'impose | `type_personne` était posé par `ClientProjectionService` (le serveur) mais **pas** par la projection du formulaire. ⚠️ **Phrase corrigée le 2026-09-30** : elle créditait aussi `buildPartieFields()`, ce qui est faux — cette fonction ne rend que `nom`, `cni`, `telephone`, `adresse`, `email`. L'erreur masquait un second trou, décrit à la décision 71. Le champ « Nature » disparaissait donc de l'écran **et restait vide** : la carte affichait « Fiche incomplète pour cet acte — il manque : Nature » sur une fiche entièrement remplie, **sans offrir de quoi la compléter** puisque le champ n'était plus visible. Le dossier enregistré, lui, était correct — seul l'écran mentait, ce qui est la pire forme du défaut : rien à corriger dans les données, et un blocage qu'aucune action ne lève. ⚠️ **Le défaut est resté invisible parce qu'un autre le couvrait** : `{prefixe}.type_personne` était rangé dans la carte précédente (décision 66 bis / `personneBimodale`), hors du périmètre de `champsIdentiteManquants()`, qui ne parcourt que `group.fields`. Remettre le champ dans sa carte a **découvert** le trou, il ne l'a pas créé — deux défauts qui s'annulaient. Mesuré à cette occasion : sur les 37 suffixes d'identité, trois n'étaient projetés pour **aucun** des deux types (`type_personne`, `cni`, `domicile`) ; seul `type_personne` est `required` dans une section liée à un rôle, donc seul il bloquait — les deux autres auraient attendu qu'un questionnaire les déclare. Le contrôle B de l'outil vérifie les 109 champs concernés |
| 70 | Le champ **« Nature »** se justifie par **ce qu'il commande** — des champs conditionnels ou un jeu de pièces — et par rien d'autre ; à défaut il reste **facultatif** | Inventorié à la demande de l'étude, qui le trouvait absurde sur une dissolution : **8 occurrences**, trois verdicts. Il commande 9 à 12 champs dans six d'entre elles (associés, cédants, cessionnaires, souscripteurs, et les deux blocs de dissolution) — l'y retirer rendrait une société insaisissable. Il ne commande **rien** dans deux : actionnaires de SA et membres de GIE, où aucun `showIf` ne le consulte, où le rôle n'est pas dans `ROLES_ADMETTANT_PERSONNE_MORALE`, et où **aucun des 37 gabarits ne cite la balise** — pourtant `required: true`. Rendu facultatif plutôt que supprimé : l'information est réelle et sa balise documentée, mais elle cesse de bloquer. Le critère rejoint celui de la décision 65 — c'est l'usage aval qui justifie une saisie, jamais la symétrie. ⚠️ Mesuré au passage : **4 des 6 clés `*.type_personne` scalaires en base étaient vides**, sur un champ obligatoire. Un champ qu'on saute est un champ dont personne n'a besoin |
| 71 | La **nature d'une partie part au serveur depuis les deux branches** du payload, et la **fiche liée prime sur la saisie** | `buildPartiesPayload()` a deux branches — sections scalaires et blocs répétables — et elles avaient divergé sans bruit : la seconde envoyait `type_personne`, la première l'oubliait. Mesuré : **39 parties sur 41 à NULL**, dont les 12 `associe_unique`. Le défaut était muet parce que le serveur a un **repli** — `Partie::piecesRequisesPour()` traite une valeur absente comme « physique ». L'écran affichait donc le jeu de pièces d'une société (il lit `formValues`, où la valeur existe), le serveur en exigeait un autre, et les deux se croyaient d'accord. ⚠️ **Un test PHP ne l'aurait pas vu** : il poste ce que le frontend est censé envoyer. Le garde-fou exécute donc la vraie fonction — contrôle C de `tools/verifier-sections-questionnaire.mjs`, borné aux 12 sections qui **déclarent** une nature (un gérant ou un bailleur n'en déclarent pas, et leur repli est légitime) |
| 72 | Le **formulaire public évalue les `showIf`**, mais seulement ceux qui portent sur **un autre champ du même rôle** | `Intake/Show.jsx` rendait les champs bruts : les branches « personne physique » et « personne morale » s'affichaient **ensemble** — nom de jeune fille à côté du numéro RCCM — et des champs conditionnellement obligatoires étaient exigés **sans condition**. Le dépôt le savait : le commentaire de `getPublicIntakeFields()` l'invoquait pour exclure toute la représentation du formulaire public. Il contournait au lieu de corriger, alors que CLAUDE.md désigne ces trois écrans comme **un même point de contrôle**. ⚠️ Évaluer *toutes* les conditions aurait vidé le formulaire : les blocs de dissolution dépendent de `dissolution.phase`, qui n'est pas `publicIntake` — qualifier la phase est une décision de l'étude, comme `modif.types`. D'où `conditionsInternes()` : la visibilité d'un champ de rôle ne peut dépendre que d'un champ **du même rôle**, parce que l'étude a déjà tranché le reste en créant la demande. Ce qui vient d'ailleurs est une décision prise, pas une question à poser. La raison n°1 du commentaire tombe ; les deux autres — juridique, et l'intake n'accepte aucun téléversement — tiennent seules |
| 73 | Une **SARLU ou SASU détenue par une société** est saisissable, et l'état civil y est **conditionné sans être relâché** | Exact inverse de la décision 70 : `ROLES_ADMETTANT_PERSONNE_MORALE` admet `associe_unique`, le serveur savait donc exiger les pièces d'un associé société — mais `PP_ASSOCIE_UNIQUE` n'avait ni champ « Nature » ni civilité « Société », et réclamait lieu de naissance, date de naissance et quatre champs de pièce d'identité. Le montage, courant, était **impossible à saisir**. Même impasse sur les associés de SNC, réglée en passant par `schemaPersonne()`, l'utilitaire déjà employé par les trois schémas de cession. ⚠️ `personneBimodale()` fait passer **tout** l'état civil en facultatif : c'est juste pour une dissolution, faux pour une constitution, où l'étude a besoin de l'état civil complet. D'où l'extraction de `rendreBimodal()`, que `personneBimodale()` appelle avec cette politique explicite, et que `PP_ASSOCIE_UNIQUE` appelle **sans** : les huit `required` sont conservés, simplement conditionnés. ⚠️⚠️ Et la condition doit être **tolérante** (`equals: 'Personne morale', not: true`) : les **12 dossiers SARLU/SASU** du registre n'ont pas la clé, puisque le champ vient d'être créé — une condition stricte y ferait disparaître tout l'état civil déjà saisi. Les blocs répétables gardent la forme stricte, mesuré : leurs 8 items portent tous la valeur |
| 74 | Rattacher une fiche client projette sur le **schéma complet du rôle** (`champsDuRole()`), jamais sur le groupe **rendu** | `applyClientToSection()` passait `group.fields`, c'est-à-dire le groupe déjà filtré par `getVisibleFields()`. Dans un bloc bimodal, l'état civil est conditionné à `type_personne` : tant que la nature est inconnue, ces champs sont invisibles, donc absents de la liste. **Or c'est le rattachement lui-même qui pose la nature** — les huit champs apparaissaient juste après, vides, et masqués puisque ce sont des champs d'identité. Mesuré sur la dissolution : **10 clés projetées au lieu de 17**. Dégât limité — `ClientProjectionService` reprojette côté serveur depuis `client_id` — mais l'état du formulaire mentait, et un brouillon enregistré là perdait huit mentions. ⚠️ Le défaut est né d'une **circularité** qu'aucun des trois contrôles existants ne pouvait voir : ils raisonnent sur le schéma, pas sur l'ordre des opérations. D'où un contrôle sur la **source** (D), qui refuse une liste d'ids filtrée à l'appel — c'est une ligne qu'on relit sans la voir. `RepeatableGroup.applyClient()` n'a jamais eu le défaut : il passe `fields`, le schéma de l'item |
| 75 | Un blocage peut porter sa **propre sortie** (`lien`, `action`) quand la correction se fait dans **un autre dossier** | Signalé en usage réel le 2026-09-30 : le dossier de clôture de liquidation d'AFG SARLU affichait « La société est active au registre […] Ouvrez d'abord un dossier en phase *Dissolution anticipée*, ou corrigez le statut de la fiche s'il est erroné » — alors que **le dossier de dissolution existait**, à l'étape Formalités. Le blocage était juste (on ne clôture pas une liquidation qui n'est pas ouverte), mais son conseil envoyait créer un **doublon**, et sa seconde moitié invitait à écrire au registre un état que l'acte n'avait pas encore produit — c'est-à-dire à contourner exactement le circuit que la règle protège. ⚠️ **Le message le plus nuisible n'est pas celui qui manque, c'est celui qui donne un conseil faux** : il a l'autorité de l'application. Le blocage nomme désormais le dossier qui porte la phase, dit à quelle étape il se trouve, et **y mène**. `CIBLES_BLOCANTS` mappe une clé vers un onglet, ce qui suffit tant que la correction est dans ce dossier-ci ; elle ne pouvait pas exprimer « va dans l'autre dossier ». Extension **additive** du contrat de `anomaliesMetier()` — un message reste une chaîne, ou devient un tableau qui porte sa sortie — pour ne pas toucher les quarante autres règles. Côté écran, `lien` prime sur `tab`, et l'anomalie prime sur la carte statique : c'est le serveur qui sait que la sortie est ailleurs |
| 76 | La section qui **désigne la société** est rendue juste sous le type d'acte, avant les clients du dossier — et le rendu d'une section est **une seule fonction** appelée à deux endroits | Demandé par l'étude, et l'argument est plus fort que l'ergonomie : **ce choix remplit la moitié du formulaire qui suit**. Il préremplit les `soc.*`, rattache les personnes connues à leur rôle (décision 66), fait apparaître le dossier constitutif et détermine les pièces exigées. Le placer après « clients du dossier », l'objet et les intervenants revenait à faire saisir un questionnaire de dissolution avant de savoir de quelle société il parle. ⚠️ **Découpage, pas duplication** : le rendu d'une section porte trois mécanismes — le compteur « à compléter » du badge, les ancres de défilement vers lesquelles les blocages renvoient, et le marquage des champs en défaut. Deux copies auraient divergé au premier changement, comme les trois moteurs de rendu de questionnaire l'ont déjà fait. D'où `rendreGroupe()`, extrait du `.map()` et appelé sur deux sous-listes. Effet secondaire : le découpage était recalculé **trois fois par rendu**, il ne l'est plus qu'une. ⚠️ Incident de réalisation à retenir : la première extraction a posé la fonction **dans un autre composant** du même fichier — `vite build` est passé sans un mot, et la page serait morte sur un `ReferenceError` au premier affichage. Troisième erreur de portée de la journée que la construction laisse passer |
| 77 | Un écran ne **déplace pas** le lecteur à son ouverture : il lui montre d'abord où il est | Signalé en usage réel le 2026-10-05 — « pourquoi ça scrolle automatiquement jusqu'au fond ». À la création d'un dossier, `?focus=pieces` faisait défiler jusqu'à la checklist des pièces. L'intention était bonne (ne pas laisser découvrir les pièces en scrollant), le résultat non : la page s'ouvrait sur son **milieu**, en sautant le panneau « Conditions requises » — qui énumère **tout** ce qui bloque, pièces comprises, avec un bouton qui y mène — et la carte de l'accord client. Or le message de création dit « déposez l'accord du client **et** complétez les pièces » : on atterrissait sur la seconde moitié de la consigne sans avoir vu la première. **Mesuré : 20 dossiers sur 27** déclenchaient le saut, donc c'était le comportement normal et non un cas limite. La bannière reste — c'est l'invitation qui servait, pas le déplacement forcé. ⚠️ Le jumeau `?focus=accord` est parti avec, et il était **mort** : rien dans le dépôt ne produisait cette URL. Les deux `scrollIntoView` restants sont **déclenchés par l'utilisateur** — un clic sur un blocage, ou une validation refusée — et c'est la différence qui compte |
| 78 | L'écran **Anniversaires** retient ce qui a été souhaité, et son filtrage quitte SQL pour PHP | Demandé par l'étude : la liste disait qui souhaiter, jamais qui l'avait été — deux personnes pouvaient souhaiter au même client, et un oubli ne se voyait pas. Une table `souhaits_anniversaire`, **une ligne par client et par occurrence**. ⚠️ **L'année est celle de l'anniversaire fêté, pas celle du geste** : souhaiter le 31 décembre pour un anniversaire du 2 janvier coche l'année suivante, et confondre les deux ferait réapparaître le client deux jours plus tard, déjà souhaité. ⚠️ **La marque est déclarative** — l'application n'envoie rien, par choix de l'étude : un souhait d'anniversaire envoyé par une machine se voit. Les actions rapides (copier, message pré-rempli, WhatsApp) préparent le geste, elles ne l'accomplissent pas. ⚠️ Le filtrage passe de `whereRaw(DATE_FORMAT(…))` à PHP : cette fonction est **propre à MySQL**, et c'était le seul endroit de l'application à l'employer. Vérifié : sous SQLite, qui porte les tests, elle rend « no such function ». L'écran était donc **le seul sans aucun test, et le seul qui n'en pouvait pas avoir** — les deux faits n'en faisaient qu'un. Coût mesuré et non supposé : la comparaison porte sur les clients physiques **datés** (4 sur 6) ; à un autre ordre de grandeur, la réponse sera une colonne calculée indexée, pas un `whereRaw` qui exclut la moitié des environnements |
| 79 | Le **registre des sociétés** rend ses lacunes cliquables, et ses colonnes suivent les données plutôt que le schéma | ⚠️ **Une alerte qui compte sans mener nulle part se contemple.** L'en-tête annonçait « 5 immatriculées sans RCCM » en texte simple : aucun moyen de voir lesquelles, donc de les corriger — le travers exact du blocage de clôture (décision 75). Quatre lacunes sont désormais des filtres, et une lacune à zéro n'est pas rendue : elle mènerait à une liste vide. ⚠️ Rendre « sans RCCM » filtrable imposait de **traduire en SQL** un prédicat évalué en PHP : la liste est paginée, et filtrer après pagination fausse les pages. D'où `Societe::scopeManqueRccm()`, miroir requêtable de `immatriculeeSansRccm()`, dont `RegistreSocietesFiltresTest` vérifie l'accord **fiche par fiche** — deux erreurs qui se compensent donneraient le même total. Les étapes « au-delà des formalités » se **dérivent de l'enum** et ne sont pas recopiées. Effet secondaire : la statistique de l'en-tête, qui chargeait tout le registre et ses dossiers à chaque affichage, redevient un `count()`. ⚠️ **Les colonnes suivent les données** : « Liquidateur » et « Prochaine échéance » étaient vides sur **14 fiches sur 15** pendant que siège, capital et contacts — renseignés 15 fois sur 15 — n'apparaissaient pas. Elles ne se rendent que si la page a de quoi les remplir ; les lier au filtre aurait caché l'unique société en liquidation dans la vue par défaut. ⚠️ **Pas de bouton « Modifier » au registre**, et c'est une correction du 2026-10-05 : une première version en avait ajouté un, l'étude l'a fait retirer. Une modification de société est **l'objet d'un dossier** — elle n'est portée au registre qu'à l'Expédition, par `SocieteMutationService`, après le PV, la certification et les formalités. Un formulaire d'édition au registre aurait contourné tout le circuit, et la fiche aurait pu dire autre chose que les actes. `ModalNouvelleSociete` **redevient donc un composant mort**, et `PATCH /societes/{societe}` une route sans appelant — à assumer, faute de quoi la correction serait annulée par la prochaine passe de nettoyage |
| 80 | La **composition d'une société** — associés et gérants — vit dans des tables datées, et non plus dans les parties du dossier de constitution | Addendum v1.2 § 4.1, lot 1. Le registre savait tout d'une société **sauf qui la détient** : `associesConnus()` relisait les `parties` du dossier de constitution, donc rendait les associés d'origine pour toujours, et `SocieteMutationService::changementsPour(CapitalCession)` rendait **un tableau vide** — une cession de parts ne portait strictement rien au registre, ce que le commentaire assumait (« le registre ne tient pas de table des associés »). ⚠️ **Une ligne par passage, pas une par personne** : `date_sortie` nulle signifie « actuel », un associé qui revient a deux lignes. C'est ce qui permet de répondre à « qui détenait quoi en mars 2027 ». L'application **ferme avant d'ouvrir** et laisse intacte une ligne inchangée — sans quoi rejouer un avancement hacherait l'historique de détention. ⚠️ Écart assumé à la spec : `client_id` est **nullable**, parce que des parties existent sans fiche client et que ce sont justement elles que la reprise doit lire ; `parties` fait déjà ce choix |
| 81 | L'**historique d'une société** est une table immuable à instantanés, distincte du journal d'activité | Trois choses empêchaient `journal_activites` d'en tenir lieu, toutes vérifiées : il est indexé par **dossier** sans `societe_id` ; il ne porte que les **champs modifiés**, jamais l'état complet — donc aucune réponse à « quel était le capital en mars 2027 » ; et il est en `cascadeOnDelete`. ⚠️ **Nuance mesurée en écrivant le test** : `Dossier` utilise la suppression **logique**, donc un effacement ordinaire n'emporte rien — seule une suppression définitive le fait. Un historique dont la survie dépend de la façon dont on efface un dossier n'en est pas un, mais l'affirmation initiale était trop forte et a été corrigée. ⚠️ **L'immuabilité lève une exception, elle ne rend pas `false`** : un `save()` qui rend `false` se perd dans un `if` que personne n'écrit. Portée réelle énoncée dans le modèle : elle couvre Eloquent, pas le constructeur de requêtes — un garde-fou contre l'erreur, pas contre l'intention |
| 82 | Un **seul calcul d'état**, courant et projeté, pour l'écran, les gabarits et le registre | `EtatSocieteService` rend l'état d'une société et sait le projeter après une liste d'opérations **sans rien écrire**. Trois consommateurs, un calcul : la répartition projetée de l'écran (§ 6.2), les balises `{projete.*}`, et l'application. Les séparer aurait laissé l'acte dire une chose et le registre en enregistrer une autre — la famille de défauts que le dépôt a déjà payée trois fois sur les moteurs de rendu. ⚠️ **La cession se projette par soldes ou par paires** : la spec décrit un tableau `cessions[]` liant un cédant à un cessionnaire, tandis que les questionnaires existants portent deux listes déconnectées `modif.cedants` / `modif.cessionnaires`. `EtatSocieteService` traite prioritairement les paires explicites et conserve le repli par soldes pour assurer la rétrocompatibilité complète (décision #82) |
| 83 | L'interface `OperationDeSociete` **unifie les 11 opérations du cycle de vie** des sociétés de l'Addendum v1.2 entre modifications statutaires et dissolution | Les onze opérations du Tableau 9 de la spec vivent dans deux enums préexistants (`TypeModificationStatutaire` et `VarianteDissolution`). L'interface `OperationDeSociete` déclare ce qu'elles ont en commun : `codeOperation()`, `assemblee()`, `impacteStatuts()`, `impacteRccm()`, `publicationJal()`, `exclusive()`, `regleValidee()`. ⚠️ **Séparé de `VarianteTypeActe`, et pas ajouté dedans** : une vente ou un bail peuvent avoir des déclinaisons, mais n'auront jamais d'assemblée générale ni de formalités RCCM ou publication JAL. Charger l'interface générale de notions sociétaires aurait forcé les autres types d'actes à répondre à des questions hors de leur domaine |
| 84 | Le **catalogue d'opérations sur les sociétés** (`operations_societe` & `OperationSociete`) dissocie la règle compilée de la configuration modifiable sans redéploiement | Addendum v1.2 § 5 et principe directeur Tableau 2 (test T13 de la spec : « toute règle métier doit être paramétrable »). Le code a besoin d'enums typés avec `match` exhaustifs pour détecter immédiatement toute omission à l'exécution ; l'étude a besoin d'ajuster les règles (ex. questions Q1 et Q2 sur le passage au RCCM des décisions de gestion ou nomination gérant non statutaire) sans attendre un redéploiement de code. Les deux sont réconciliés : le seeder `ReglesGestionOperationsSeeder` dépose une copie initiale en base, et `OperationSociete::divergeDeLaReference()` / `differencesAvecLaReference()` détecte et audite tout écart par rapport à la référence légale compilée |
| 85 | Le **mode de traitement** est une question du questionnaire, posée en tête de la carte « société », et non une colonne de `dossiers` | Addendum v1.2 § 5.2, validé par la ligne 10 du tableau du 2026-10-28 : « Le client apporte un PV et des statuts sous seing privé. L'étude vérifie leur conformité et rédige un acte de dépôt au rang des minutes. Ainsi, l'étude ne rédige pas de statuts mis à jour sous la forme authentique. » Deux dossiers portant la même opération ne produisent donc pas les mêmes actes. ⚠️ **Posé au questionnaire plutôt qu'en colonne** : les trois moteurs de rendu le reçoivent sans machinerie nouvelle, et `Questionnaire::modeTraitement()` est le **seul** point de lecture côté serveur — le dépôt a déjà payé cinq défauts pour une conversion de date traitée à un endroit sur cinq. ⚠️ **Il porte `section` et `societePicker`**, puisque `groupFieldsBySection()` ouvre la carte au premier champ qui déclare une section ; les laisser sur `soc.denomination` l'aurait relégué dans la carte précédente. ⚠️ **Enregistré avant d'être consommé** : le gabarit `ACTE_DEPOT` et les pièces `PV_CLIENT` / `STATUTS_CLIENT` attendent le lot 5, faute de modèles numérisés. La `note` du champ le dit — un choix sans effet qui ne l'annonce pas ment. ⚠️ `champsSocieteAffichables()` a dû cesser de renvoyer `[]` tant qu'aucune fiche n'est rattachée : la carte ne contient plus que des champs `soc.*`, et le masquage escamotait son seul champ obligatoire |
| 86 | Le catalogue d'opérations se vérifie **dans les deux sens**, et c'est ce qui a révélé deux désalignements muets | Le premier test ne regardait que les opérations **actives**, et seulement du catalogue vers l'enum. Deux lignes y vivaient sans bruit : `RED_CAPITAL` portait un code que `CapitalDiminution->codeOperation()` ne rend pas (`DIM_CAPITAL`), et la dissolution portait la variante `dissolution_anticipee` quand l'enum vaut `dissolution`. Dans les deux cas `referenceEnum()` rendait `null`, donc `divergeDeLaReference()` rendait `false` : **une divergence cachée derrière le détecteur de divergences**. Le sens manquant — chaque cas d'enum a sa ligne, chaque ligne active a son cas — l'a vue. ⚠️ **La diminution de capital redevient active** : le § 5 de l'addendum la range « hors périmètre V1 », mais la ligne 2 du tableau de validation dit « Augmentation **ou réduction** de capital », et le dépôt la pratique depuis l'origine (bloc de questionnaire, case cochable, ligne de barème). Un catalogue qui dit « non proposée » d'une opération que le formulaire propose est pire qu'un catalogue absent |
| 87 | L'écran d'administration du catalogue est un **onglet de Paramètres > Types d'actes**, et chaque ligne dit si sa règle a été relue | Test T13 de la spec. Même motif que `documents_attendus` : l'enum porte la règle sourcée, la base une copie réglable, l'écran montre **les deux** — un réglage qu'on ne peut pas comparer à sa valeur d'origine se corrige une fois, puis se perd. ⚠️ **Deux marqueurs qu'on ne confond pas** : « règle déduite » dit que l'étude ne l'a jamais relue, « écart à la référence » dit qu'elle l'a corrigée — le premier est une incertitude, le second un choix. ⚠️ **Une ligne sans référence au code ne propose pas de bouton** : il n'y a pas de valeur d'origine à restaurer, et un bouton inerte serait pire qu'aucun. Le même refus est rendu côté serveur, parce qu'une route ne se protège pas par une absence d'affichage. ⚠️ **Pas imbriqué sous `/types-actes/{typeActe}`** : une opération appartient à un **code** de type d'acte (`SOC-MOD`), pas à une ligne de `types_actes` |
| 88 | Une société **externe** se dérive de `dossier_id`, et naît avec sa ligne d'état initial | Addendum v1.2 § 3 et cas T5, validé par la ligne 11 du tableau du 2026-10-28 : « Il suffit juste qu'une copie des statuts et RCCM de la société à modifier » — exactement les deux pièces marquées `requis` dans `Societe::PIECES_CONSTITUTIVES`. ⚠️ **Pas de colonne `origine`**, contre la spec : `dossier_id` répond déjà à la question et ne peut pas la contredire, là où une colonne séparée aurait pu dire « ÉTUDE » sur une fiche sans dossier. Mesuré : les 15 fiches du registre portent toutes leur dossier constitutif, aucune n'aurait servi à départager deux sources. Une seconde vérité qu'on n'écrit pas est une divergence qu'on n'aura pas. ⚠️ **La ligne « état initial » est écrite par un seul appelé** : `SocieteMutationService::poserEtatInitial()`, partagé par `ayelema:backfill-associes` et la création depuis l'assistant. Une timeline qui commence différemment selon la porte d'entrée n'est pas une timeline |
| 89 | Le **tableau de validation signé du 2026-10-28** tranche cinq règles que l'addendum marquait « à confirmer » — et en laisse trois ouvertes, qui le disent | `docs/Addvalis_Tableau_Validation_Modif_Dissol_Liquid_OK (1).docx`, signé par Maître Ayelama Bah. Tranché : la **nomination d'un gérant non statutaire** publie au JAL (ligne 5, cochée **et annotée pour l'ajouter** — question Q1 de l'addendum) ; la **décision de gestion** ne touche ni les statuts ni le RCCM (ligne 6, « Toutes décisions qui n'entraînent pas la modification des statuts doivent être prises en AGO » — question Q2) ; la **clôture de liquidation** ne publie pas au JAL (ligne 17, qui énumère ses quatre étapes sans en citer aucune, là où la ligne 15 la cite pour la dissolution) ; **aucun capital minimum SARL** (F1) ; les **minutes restent à l'étude** et ce sont les expéditions qui partent au client (ligne 18, corrigée : notre lecture était l'inverse). ⚠️ **Trois lignes sont restées sans croix** — augmentation/réduction de capital (2), cession de parts (3), changement de forme juridique (7). Le silence n'est pas un accord quand quatorze autres lignes en portent une : les règles correspondantes restent celles du dépôt, signalées « non relues » à l'écran d'administration plutôt que promues validées. La ligne 7 s'est tout de même **précisée** : un rapport du commissaire aux comptes est exigé (art. 374 AUSCGIE), que `documentsRequis()` ne produit pas encore. ⚠️ Deux règles nouvelles à porter : une société **prorogée au moins un an avant son terme** n'est pas dissoute à échéance (ligne 16), ce que l'alerte de terme ignore ; et au-delà de trois ans de liquidation, « le ministère public ou tout intéressé peut saisir la juridiction compétente » (F2) — le `a_verifier` de l'échéance a enfin sa réponse |
| 90 | Les **notes de frais de l'étude** deviennent la référence des barèmes, et tout montant qu'aucune ne donne se signale | Les classeurs `FACTURE *.xls` du dossier « Documents reçus » sont les notes que l'étude envoie réellement : elles font foi davantage qu'une estimation. Confrontées à la base, elles l'ont contredite cinq fois — honoraires de constitution **8 500 000** en SAS et SASU contre 4 500 000 appliqués aux sept formes ; frais APIP et RCCM **390 000** en SARL et SARLU contre 490 000 partout ; timbres et rôles facturés **à la page** (2 000 et 5 000 GNF, relevés sur une note réelle de 76 pages) contre un forfait de 50 000 qui n'apparaît sur aucune note ; **aucun** enregistrement APIP sur une note de vente, que la base facturait 150 000 GNF ; **aucune** mutation à la Conservation sur la note « sans titre foncier », faute de titre à muter. ⚠️ **Trois traitements, et la distinction est la règle** : un montant que la note donne est posé et sourcé ; un montant qu'aucune note ne donne **et qu'aucune ne contredit** reste facturable mais porte `a_confirmer` — visible à l'écran Barèmes *et* sur la ligne de note de frais, parce que c'est là que la question se pose ; un montant qu'une note **contredit** est désactivé, jamais supprimé, une facture émise le référençant. ⚠️ `source` est une **colonne**, pas une mention dans `description` : la description est un texte libre que l'écran laisse réécrire, et une convention d'écriture y disparaît à la première correction. Mesure après coup : 96 tarifs actifs, dont **47 à confirmer**. ⚠️ **Divergence laissée visible** : l'addendum § 7.3 annonce 5 500 000 GNF pour une création de SARL, la note de l'étude porte 4 500 000. Deux documents du même client se contredisent ; la note l'emporte — c'est elle qui part au client et son total est cohérent — mais la ligne est marquée |
| 91 | Les gabarits de société sont **remis en face de la forme et de la variante** qu'ils servent | Mesuré en interrogeant `ActesGeneratorService::actesPrevus()` type par type — aucun de ces défauts n'était visible autrement. ⚠️ **`SOC-MOD` portait deux gabarits SARLU, actifs** : `RCCM SARLU` y servait de `declaration_rccm` sur toutes les variantes et `DNSV SARLU` de `dnsv` sur une augmentation de capital, si bien qu'une modification de SA ou de SNC sortait des actes de SARLU. Un gabarit recyclé faute d'équivalent : mieux vaut l'acte manquant, visible, que le mauvais acte. ⚠️ **La dissolution avait deux jeux concurrents** — le jeu semé, rattaché à la variante `dissolution` et plus richement balisé (32 et 21 balises), était **inactif** ; un jeu téléversé à la main, deux `acte_principal` rattachés à **toutes** les variantes, était actif. Une clôture de liquidation produisait donc un PV de dissolution et son insertion, et une dissolution produisait deux actes principaux. ⚠️ **Le repli de nommage ignorait la variante** : faute de gabarit pour la phase courante, `actesPrevus()` reprenait le nom du premier gabarit du même rôle — une clôture s'annonçait « Acte de dissolution et liquidation ». Le repli est supprimé : sans gabarit pour cette variante, c'est le libellé générique du rôle qui s'affiche, qui ne dit pas grand-chose mais ne dit rien de faux. ⚠️ **Le seeder, lui, était propre** : les trois désordres venaient de téléversements faits dans l'application. Un déploiement neuf ne les recrée pas — d'où une migration, et non une correction de semis |
| 92 | La **dissolution a enfin une référence écrite**, et c'est le tableau signé qui la lui donne | `VarianteDissolution::documentsReference()` rendait `null`, délibérément : le compte rendu de juillet 2026 ne mentionnait ni dissolution, ni liquidation, ni radiation, et fabriquer une liste imposée l'aurait fait afficher comme faisant foi puis défendre par `divergeDeLaReference()` contre les corrections de l'étude. Le tableau de validation signé le 2026-10-28 décrit les deux procédures acte par acte : la source existe désormais. Ligne 15 → PV de dissolution, insertion au JAL, déclaration RCCM. Ligne 17 → PV de clôture, déclaration de radiation, **et aucune publication**. ⚠️ **L'absence de publication à la clôture est une réponse, pas un oubli** : la ligne 5 a été annotée à la main pour *ajouter* la publication là où elle manquait, et la 17 ne l'a pas été — une relectrice qui ajoute la mention où elle manque et ne l'ajoute pas ailleurs répond deux fois. Trois tests antérieurs affirmaient l'inverse et avaient raison de le faire : ils sont réécrits, pas supprimés, et leur raison d'être est conservée en commentaire |
| 93 | Les **organismes de formalité** vivent dans un enum, et le journal d'annonces légales en devient un | La liste existait en **cinq exemplaires** sans aucun test : la validation de `FormaliteController`, `Formalite::labelOrganisme()`, `ParametresController::ORGANISMES`, `ORGANISME_META` et les onglets de `Formalites/Index.jsx`. ⚠️ **Elles divergeaient déjà** : `Autre` existait côté barème — c'est sous ce nom que l'insertion au JAL était posée — mais ni la validation, ni les onglets, ni les libellés ne le connaissaient. Une formalité « autre » était **refusée à la moindre correction manuelle et invisible dans l'écran Formalités** : elle existait en base, personne ne la voyait. Le défaut s'est révélé en cherchant où poser la publication. ⚠️ Le repli `Str::slug()` de `Bareme::organismeFormalite()` est supprimé : il fabriquait des organismes qu'aucune autre couche ne connaissait. Un libellé hors liste retombe sur `autre`, cas **déclaré**, validé et affiché. ⚠️ Deux écritures subsistent — `Greffe` côté barème, `greffe` côté formalité — par héritage et non par choix : renommer toucherait des barèmes cités par des factures émises. Une seule source les déclare désormais toutes deux |
| 94 | Une modification et une dissolution **ouvrent enfin leurs démarches**, au greffe et jamais à l'APIP | Mesuré : `SOC-MOD` avait 5 barèmes actifs et **0** générant une formalité, `SOC-DIS` **0 barème actif**. Aucune des deux procédures n'ouvrait la moindre démarche, et le déplacement de l'application au registre vers « le retour de la formalité RCCM » (addendum § 6.4) les aurait gelées pour toujours — il n'y avait pas de formalité pour revenir. Les neuf formalités `SOC-MOD` existantes étaient de surcroît des démarches **APIP**, ce que la ligne 12 du tableau signé exclut : « L'étude traite directement avec le greffe du tribunal de commerce. L'APIP n'intervient pas dans les modifications. » Posé d'après le tableau : modification → impôts, JAL, greffe ; dissolution → impôts, JAL, puis greffe qui délivre le RCCM ; clôture → greffe seul. ⚠️ **Aucun montant inventé** : les lignes existantes gardent le leur, les nouvelles portent zéro et `a_confirmer` — la ligne 14 dit qu'une modification n'a « pas de forfait », une proforma est établie au cas par cas. ⚠️ **Le RCCM d'une modification ne capte aucune donnée au retour** : il atteste la mise à jour, il ne change pas le numéro ; y semer `rccm_numero` le réécrirait à chaque modification (décision 68) |
| 95 | `Bareme::estApplicableA()` résout sa condition **par le type d'acte**, et non plus par un seul enum | Le prédicat appelait `TypeModificationStatutaire::tryFrom()` en dur. Une condition portant sur une variante de **dissolution** était donc jugée illisible et le barème écarté — sans message, puisque le sens de `condition_modification` est de restreindre et qu'en cas de doute la restriction l'emporte. Conséquence : un tarif ou une démarche propre à la dissolution **ne pouvait pas exister**, et rien ne disait pourquoi. Il passe par `VariantesTypeActe::resoudre()`, qui interroge l'enum du type d'acte du dossier — la résolution qu'employait déjà `DocumentAttendu::reference()`. Les deux posaient la même question, une seule savait la poser |
| 96 | **Dix balises mortes sortaient dans les actes**, et rien ne les regardait | Le générateur laisse intacte une balise qu'il ne sait pas remplir — c'est voulu pour un gabarit hérité des statuts d'un confrère, qui n'a aucune raison de porter nos `${...}`. Mais sur **nos** gabarits, la même tolérance faisait sortir `${date_acte_lettres_sans_annee}` au milieu d'un acte authentique. Mesuré le 2026-11-02 : dix balises dans quatre gabarits en service, dont les **statuts de SARLU** — la forme de douze des quinze sociétés du registre. Trois causes : un **nom inventé** pour une balise qui existait déjà (`date_acte_lettres` rend précisément « jour et mois sans l'année ») ; un **champ que le questionnaire ne collectait pas** (les contrats de bail de l'étude citent le lieu et la date de naissance du locataire, absents du rôle alors que son *représentant* les portait) ; un **champ que la fiche n'a pas**. ⚠️ **Le défaut ne se voyait pas parce que rien ne regardait** : `balises-resolvables.txt` existait, le générateur existait, aucun test ne les confrontait. `BalisesGabaritsActifsTest` scanne désormais **tout `.docx` du magasin de modèles**, pas seulement les actifs — un fichier déposé s'active d'un clic, le contrôler au premier usage serait le découvrir trop tard. Les trois manques restants sont **énumérés** avec leur raison, et un second test refuse qu'un manque périmé reste dans la liste. ⚠️ Le test **s'ignore** plutôt que de passer à vide quand `storage/app/private` est absent : les gabarits ne sont pas versionnés, et un test vert sur zéro fichier ferait croire à une vérification |
| 97 | Les `.doc` de l'étude **sont convertibles** — le convertisseur manquant était Word | `ModeleActeSeeder` portait depuis septembre 2026 : « la source est un binaire OLE2 que PhpWord ne sait pas ouvrir, et **aucun convertisseur n'était disponible** », d'où une insertion de dissolution *reconstruite* à la main, de mise en page approchée. Word est installé sur le poste : une automatisation COM réenregistre chaque `.doc` en `.docx` fidèlement. Les quinze actes manquants des formes SARL, SAS et SASU sont convertis et déposés dans `storage/app/private/modeles/_a_baliser/`. ⚠️ **Une instance de Word par fichier** : Word s'interrompt sur certains `.doc` anciens et emporte le serveur COM — une seule instance s'arrêtait au deuxième des quinze. ⚠️ `SaveAs2($cible, 12)` et non `SaveAs([ref]…)`, que l'appel COM tardif de PowerShell refuse. ⚠️ **Mesure qui corrige une crainte** : ces statuts sont des **formulaires vierges** (« NOM DE LA SOCIETE », « PRENOM ET NOM »), pas des dossiers réels — le risque d'émettre l'acte d'autrui n'existe que pour le jeu SA, tiré du dossier DEVKI MINING. Le balisage restant n'est mécanique que pour les marque-places nommés : les **deux associés écrits en dur**, repris à la comparution, aux apports et à la répartition, doivent devenir des blocs répétables, et la phrase qui les introduit demande une relecture de l'étude pour valoir à tout nombre d'associés |
| 98 | Le **lien à la fiche client d'un associé** survit aux opérations, et l'appariement cesse de se faire par chaîne de caractères | Deux défauts qui se renforçaient. ⚠️ `EtatSocieteService::repartition()` forçait `client_id` à `null` : après **une seule** opération, le registre ne savait plus quelle fiche désignait quel associé. Et `SocieteMutationService::appliquerRepartition()` appariait par `keyBy('nom')`, en comparaison stricte — le questionnaire enregistrant ce que le clerc a tapé, « MAMADOU  CAMARA » au lieu de « Mamadou CAMARA » faisait **sortir** l'associé réel et **entrer** un homonyme avec ses parts. La somme restait juste, la fiche semblait correcte, et rien ne le signalait. La clé est désormais la **fiche** quand elle existe, et le nom normalisé (casse, espaces) sinon — un entrant n'ayant pas encore de fiche au registre, c'est le seul cas où le nom reste nécessaire. Les deux tests ont été prouvés en réintroduisant chaque défaut |
| 99 | La **composition de la société** arrive enfin au formulaire | `GET /societes/{id}` ne renvoyait que `personnesConnues` — noms, rôles, fiches, **sans les parts**. Le clerc retapait donc une répartition que le registre connaissait, puis recalculait les pourcentages de tête. `EtatSocieteService::courant()` rend exactement ce que l'écran demande, et son docblock nommait déjà « le tableau *Nouvelle répartition* de l'écran » comme premier consommateur : il n'avait jamais été branché. C'est la condition de tout le préremplissage |
| 100 | Les valeurs **déduites** d'un questionnaire de société sortent de `Create.jsx` et deviennent un module partagé | ⚠️ Les deux `useEffect` qui calculent le capital après augmentation ou diminution **n'existaient que dans l'assistant de création**. Un dossier corrigé depuis la modale d'édition de `Dossiers/Show.jsx` gardait donc un capital « après » périmé — et les statuts mis à jour, le procès-verbal et la DNSV pouvaient porter trois chiffres différents sans que rien ne l'indique. C'est exactement la famille de défauts que `CLAUDE.md` nomme en premier, et elle était déjà installée. `resources/js/lib/calculsSociete.js` est pur, sans React, chargeable hors navigateur ; `CHAMPS_SOURCES_CAPITAL` évite de recopier la liste des dépendances dans chaque moteur, et surtout d'en oublier une. ⚠️ Le formulaire public ne rend aucun de ces champs (`publicIntake` absent) : l'y câbler aurait ajouté un import mort |
| 101 | Un champ d'écart **montre la valeur qu'il remplace**, et une cible inexistante échoue bruyamment | Addendum § 6.2 : « la valeur actuelle, en lecture seule, **à côté** de la nouvelle valeur à saisir ». Rien ne le faisait — et une note du questionnaire renvoyait le clerc à une autre carte pour connaître l'objet social actuel, ce qui nommait le défaut. Déclaré par `compareA: 'soc.denomination'` et lu dans `ChampQuestionnaire`, donc acquis aux trois moteurs par construction. ⚠️ **Le garde-fou compte plus que la fonctionnalité** : `ChampQuestionnaire` lit `valeurs[field.compareA]`, si bien qu'une clé mal écrite n'affiche rien et ne signale rien — l'écran est juste un peu moins utile, et personne ne le remarque. Le contrôle F de `verifier-sections-questionnaire.mjs` vérifie que chaque cible existe ; prouvé en y glissant une faute de frappe |
| 102 | `readonly` est enfin honoré **dans un bloc répétable** | `ChampQuestionnaire` le respecte pour les champs scalaires ; le rendu de `RepeatableGroup` ne le lisait pas. Un champ calculé y restait donc librement éditable, et une saisie à la main écrasait le calcul en silence. C'est ce qui empêchait de calculer le pourcentage de la répartition — on ne pose pas un champ dérivé dans un conteneur qui laisse l'écraser. Le champ porte désormais la mention « calculé » |
| 103 | Le **locataire** d'un bail déclare son lieu et sa date de naissance | Les contrats de bail fournis par l'étude citent `${loc.ne_a}` et `${loc.date_naissance}` ; le rôle ne les collectait pas, alors que son **représentant**, lui, les portait. Les deux balises ressortaient donc littéralement dans l'acte. Facultatifs, comme ailleurs : un locataire peut être une société, qui ne naît nulle part |
| 104 | La **répartition du capital** se reprend du registre au rattachement de la société — et s'abstient dès que la carte porte quelque chose | `modif.repartition_apres` partait d'une carte vierge : il fallait retaper chaque associé au clavier, puis recalculer les pourcentages de tête, alors que `societe_associes` porte les noms, les parts et les fiches. ⚠️ **Ce n'est pas `rolesARattacherDoffice()`, et ce ne pouvait pas l'être** : celui-ci rattache *une fiche à une carte* et s'interdit explicitement les blocs répétables parce qu'il déduit un préfixe de `fields[0].id`. Ici on n'associe rien — on **écrit des lignes** dans `formValues[bloc]`, ce qu'un répétable rend directement. Deux gestes distincts, deux fonctions ; les confondre aurait produit des clés bâtardes du genre `associes.nom`. ⚠️ La règle « un seul candidat, sinon rien » ne s'applique pas non plus : il n'y a aucune ambiguïté à lever, les associés du registre **sont** la répartition de départ. ⚠️ **Jamais sur une carte déjà remplie** — une aide qui écrase du travail coûte plus cher que son absence ; `repartitionEstVierge()` tient compte du fait qu'`initRepeatableFields()` crée des lignes vides au démarrage. La reprise **se voit** (« depuis le registre »), parce que la composition n'est mise à jour qu'au retour de la formalité RCCM et peut donc être périmée. Contrôle G de `verifier-sections-questionnaire.mjs` : une action, trois abstentions, prouvé en faisant écraser une carte saisie |
| 105 | Un champ prérempli **cesse d'être une zone de texte libre**, et trois traitements se distinguent selon la nature de la valeur | Né d'une capture de la carte « Répartition du capital après » : l'associé repris du registre s'affichait dans un simple `<input type="text">`. ⚠️ **Le nom d'un associé n'est pas un libellé, c'est une clé** — c'est par lui que `appliquerRepartition()` retrouve qui perd ses parts. La normalisation de la décision 98 couvre la casse et les espaces, pas une faute de frappe : « Maurice MANSARE » pour « Maurice Mansaré » faisait toujours sortir l'associé réel et entrer un fantôme avec ses parts. Il devient une **liste** (`optionsDe: 'personnesDuDossier'`), alimentée par les associés du registre et par les cessionnaires, souscripteurs et cédants déjà déclarés, le registre l'emportant sur le dossier au dédoublonnage. ⚠️ **Avec un échappement explicite** : un entrant ne figure dans aucune liste, « Saisir un autre nom » rouvre le texte — même idiome que `toggleSaisieLibre`, au grain du champ. ⚠️ **Le pourcentage cesse d'être saisissable** : c'est un quotient, pas une donnée, et le laisser libre permettait à l'acte d'annoncer 60 % quand les parts en disaient 55. Son dénominateur est le nombre de parts **projeté** — prendre le nombre actuel ferait des totaux hors de 100 % dès qu'une augmentation crée des parts. ⚠️ **`pourcentagesRepartition()` rend le tableau d'origine quand rien ne change** : l'effet écrit dans le tableau qu'il lit, et sans l'égalité par référence il boucle. ⚠️ Seul `parts_chiffres` reste modifiable — c'est ce que l'opération change — mais `__depuisRegistre: true` devient `__registre: {nb_parts, pourcentage}` : la ligne affiche « depuis le registre » tant que rien ne bouge, « modifié — 100 au registre » ensuite. La même information sert au clerc et à la relecture. Contrôle H : une source d'options inconnue rendrait un sélecteur **vide**, sans que rien ne dise pourquoi |
| 106 | Le nom d'un **gérant** est une clé lui aussi — trois comparaisons strictes corrigées, et le champ passe en liste | Né de la même relecture d'écran que la décision 105 : « Gérant / dirigeant actuel » s'affichait en texte libre. ⚠️ **Son exclusion des champs masqués était délibérée et documentée** (`estChampSociete()`) : le dirigeant était *calculé* — json `direction`, parties du dossier d'origine — et pouvait être périmé ou inconnu. La première raison a vieilli : depuis le lot 1, `societe_gerants` tient les mandats. La seconde reste vraie, d'où une **liste avec échappement** plutôt qu'un verrou. ⚠️ **Trois comparaisons strictes sur le nom d'un gérant**, toutes muettes : `appliquerGerance()` cherchait le sortant **en SQL** (`where('nom', …)`) — mal orthographié, le mandat n'était **pas** clôturé et le nouveau gérant s'ajoutait quand même, laissant deux gérants en fonction, deux lignes parfaitement valides ; la même méthode comparait ensuite la liste des en-fonction en strict, et **dupliquait** un gérant déjà nommé sous une orthographe voisine ; `gerantsProjetes()` filtrait le sortant de la même façon, si bien que l'acte lui-même annonçait deux gérants. Les trois passent par `Normalisation::comparable()`. ⚠️ **Ce détenteur plutôt qu'une normalisation maison** : c'est celui de la dénomination de société et du référentiel de lieux, et il retire **aussi les accents** — « Aissatou » et « Aïssatou » sont la même personne tapée deux fois. La décision 98 ne traitait que la casse et les espaces, donc pas le cas le plus fréquent ; elle est alignée. ⚠️ **Une liste vide retombe en saisie libre** : `soc.gerant_actuel` est aussi rendu par le formulaire public, où aucune société n'est rattachée — un `<select>` sans option y aurait été un champ visible et impossible à remplir |
| 107 | L'écran **Barèmes** filtre côté client, et le serveur sert tous les types d'actes | Le filtre de catégorie était appliqué en SQL (`?categorie=`) : la modale « Nouveau barème », qui reçoit la même liste, ne proposait plus que les types de cette catégorie — un barème commun à plusieurs catégories ne pouvait plus être créé en une fois. Les barèmes tiennent en une page ; tous les filtres (recherche, catégorie, organisme, statut, mode de calcul, formalité, à confirmer, types vides) se font donc à l'écran, `?categorie=` restant lu pour les liens existants. Chaque carte de type d'acte porte son propre bouton « Ajouter », qui ouvre la même modale avec ce type **pré-coché** — les autres restent cochables. ⚠️ Radix Select v2 **lève une erreur** sur un `SelectItem` de valeur vide : l'ancien « Toutes catégories » (`value=""`) en était un ; les filtres passent par la sentinelle `__tous__` |
| 108 | Un champ de questionnaire peut déclarer un **`defaut`**, lu **à la création seulement** | Retour R04 (2026-11-16) : « Quorum atteint » coché par défaut. `initRepeatableFields()` (`Dossiers/Create.jsx`) pose `defaut` au choix du type d'acte ; le modal « Modifier le questionnaire » et le formulaire public **ne le lisent pas** — ils ouvrent un instantané, et y poser le défaut cocherait une case que la personne avait laissée vide. Un brouillon repris garde ses propres valeurs. Premier usage : `ag.quorum_atteint` |
| 109 | Les droits sur **un document** se décident par document (`DocumentFichierPolicy`), et la **régénération manuelle disparaît** au profit du dépôt d'une version corrigée | Retours R07, R10 et R19 (2026-11-16). L'écran déduisait « Supprimer » d'un `can.genererDocuments` global au dossier : à l'Initialisation, une pièce de partie l'affichait et le serveur répondait 403. « Régénérer » repartait du modèle et **écrasait une correction faite à la main**. Désormais : `supprimer`/`restaurer` suivent la famille du document (pièce de partie → `gererPieces`, formalité → `gererFormalites`, acte → `genererDocuments`) ; `corriger` est ouvert au rédacteur (créateur), au certificateur et à l'administrateur en Édition et Certification, et **périme** le point de certification (`RevisionPoint::perimerPour()`, partagé avec la régénération automatique, qui demeure après modification du questionnaire). Un courrier ne se génère qu'une fois. Verrouillé par `DocumentDroitsTest` |
| 110 | Les pièces d'une personne à la création : la règle servie inclut le **motif de représentation**, les pièces du **représentant** sont proposées, et celles d'un **client existant** sont reprises d'office par le serveur | Retours R06 et R08 (2026-11-16). Trois causes à « parfois ça passe pas » : `reglesPiecesRequises()` ne servait pas le motif (la procuration d'un représenté n'était jamais demandée) ; aucun écran ne proposait les pièces du représentant que le payload lisait ; retirer une ligne de bloc décalait les personnes mais pas leurs pièces (clés `{ligne}:{catégorie}`), si bien qu'une CNI passait à la personne suivante. La tenue des clés vit dans `lib/piecesStagees.js`, partagé par l'assistant et la modale ; la parité de composition JS↔serveur est rejouée sur tout rôle × nature × motif (`PiecesRequisesParRoleTest`). La reprise se fait **côté serveur** (`reprendrePiecesConnues()`) — aucun id de pièce ne vient du navigateur, un fichier choisi l'emporte, la procuration n'est jamais reprise — et l'écran l'annonce avec sa date |
| 111 | L'assemblée d'un PV : heure typée, dates bornées par la constitution, parts plafonnées, nature de la décision **déduite et préremplie** | Retours R02, R03, R05 (2026-11-16), mesurés avant d'être arbitrés : six graphies d'heure libre ; une assemblée **future** légitime (SOC-2026-0027) — d'où la borne « pas avant la constitution » et non « pas dans le futur » ; des parts toujours comptées en parts ; 6 PV de SARLU sur 6 en AGE/AGO. Type `time` dans le moteur partagé, anciennes heures **lues** et non réécrites (`Heure` PHP / `heures.js`), balises `_lettres`/`_formate` ; `PLAFONDS` déclaré des deux côtés ; `TypeAssemblee::reglesNatureDecision()` servi, `natureDecision.js` sans libellé en dur ; préremplissage à la création seulement, sans écraser un choix (`valeurAPreremplir`). La parité des contraintes de dates compare désormais la borne, pas seulement le champ |
| 112 | Une date de signature n'est ni future ni antérieure à la création du dossier — **et rien de plus** | Retour R09 (2026-11-16). Mesuré sur 12 dossiers signés avant d'arbitrer : le notaire signe parfois la veille du client (2 cas), et des signatures précèdent l'entrée en étape Signature (2 cas, saisie tardive) ; l'étude a écarté ces deux règles. Bornes détenues par `Dossier::bornesDateSignature()`, lues par la validation et servies à l'écran (`min`/`max` + message), `SignatureDatesTest` |
| 113 | Les nombres des **documents** s'écrivent avec un point de milliers (« 10.000.000 »), par un seul helper ; les écrans gardent leur format | Retours R13 et R16, arbitrés le 2026-11-16. Trois écritures coexistaient — espace fine dans `_formate`, espace ordinaire dans la facture, le reçu et la fiche, **rien** sur les balises brutes `${soc.capital_chiffres}` (17 occurrences) et `${soc.nombre_parts}` (12). `App\Support\FormatNombre` : `milliers()` et `doitFormater()` (suffixe `_chiffres` + liste fermée de 9 clés, lue par dernier segment pour servir aussi les blocs). Une valeur déjà pointée est relue sans perte. Au passage, le `_lettres` de bloc cesse d'ajouter « Francs Guinéens » à un nombre de parts |
| 114 | La mise en forme exigée d'une balise s'applique **à la génération** (`GabaritWord`), pas dans les fichiers `.docx` | Retour R15 (2026-11-16). Mesuré : sur 11 gabarits actifs de constitution, la dénomination était en gras dans 6, à moitié dans 1, en maigre dans 2 ; aucun en majuscules. Corriger fichier par fichier aurait laissé le défaut revenir à chaque gabarit déposé ou hérité. `GabaritWord::mettreEnGras()` découpe le run qui porte la balise et **clone ses propriétés** en n'y ajoutant que `<w:b/>` — `setComplexValue()` perdait police et taille. Limité aux dossiers de constitution (`FormeSociete::depuisCodeTypeActe()`), avec la dénomination en majuscules dans l'acte seulement |
| 115 | Une facture naît **proforma**, sans numéro ; le numéro `NNN/MAB/AA` n'est attribué qu'à l'**émission**, d'après la plus haute séquence de l'année | Retour R20 (2026-11-16). Chaque dossier consommait un numéro dès sa création. `StatutFacture`, `Facture::emettre()` sous verrou et index unique sur `note_numero`. ⚠️ Avec la proforma, l'ordre d'émission diffère de l'ordre de création : lire « la dernière ligne par id » redonnait un numéro déjà attribué — on lit désormais la séquence maximale. Pas de paiement sur une proforma (provisoire, Q5) ; régénérer une facture émise est refusé. En-tête modifiable (date, expéditeur en texte libre, R11) ; PDF resserré pour tenir sur une page (R21 : 21/24 factures réelles débordaient, 24/24 tiennent) |
| 116 | Les tâches à l'entrée d'une étape sont déclarées dans **un seul `match` exhaustif** (`DossierStepService::tachesALEntree()`) | Retour R22 (2026-11-16). Les notifications vivaient en blocs `if` épars, et deux entrées n'en avaient aucune : l'Édition (rédacteur) et l'Expédition (formaliste, notaire, et comptable tant que la facture n'est pas soldée). Pas de branche par défaut : une étape ajoutée à `EtapeDossier` casse le code tant que sa tâche n'est pas décidée ; Initialisation et Archivé sont vides **avec leur motif**. Le comptable, sans colonne d'assignation, est joint par son pool et non par le repli (qui doublait le notaire). `NotificationsParEtapeTest` parcourt toutes les étapes |
| 117 | L'accord du client porte sur **un contenu précis** : une empreinte du questionnaire est relevée à la signature (écran ou papier), et toute modification ultérieure le rend caduc | Retour R23, arbitré le 2026-11-16 : signature sur l'écran de l'étude par le client principal, papier toujours possible, nouvelle signature exigée si le questionnaire change. `EmpreinteQuestionnaire` (SHA-256 canonique) ; `Dossier::accordCaduc()` / `accordAcquis()` deviennent le seul détenteur de la règle, que `DossierStepService` et `DossierController::constitutionComplete` recopiaient. La fiche de recueil signée est produite par le serveur (signature, date, signataire, empreinte imprimés) et rangée comme l'accord papier. Un accord antérieur sans empreinte reste valable |
| 118 | L'**historique des versions** d'un document n'est plus exposé : ni consultation, ni téléchargement, ni restauration | Demande de l'étude du 2026-11-17, après la décision 109. Restaurer une version antérieure, c'était régénérer par un autre chemin — exactement ce que R10 a retiré —, et la liste des versions n'avait pas d'autre usage à l'écran. Retirés : la modale et son bouton, les routes `documents.versions*`, les méthodes du contrôleur, la capacité `restaurer` de `DocumentFichierPolicy`, `DocumentFichier::restaurerVersion()`, les drapeaux `url_versions` et `peut_restaurer`. **Conservé** : la table `document_versions`, que chaque dépôt alimente — c'est la traçabilité, pas une fonction d'écran. `DocumentDroitsTest` échoue si une route revient |
| 119 | Des statuts hérités qui ne sont qu'une **génération brute** sont **reproduits**, non recopiés | Capture du 2026-11-17 : les statuts mis à jour de SOC-2026-0027 montraient des dates `1970-02-05T00:00:00.000000Z` et un capital « (15000000) », copiés des statuts de constitution générés le 6 août — avant la correction des dates et la décision 113. Copier un fichier produit par l'application, c'est figer les défauts du générateur du jour où il a tourné. `Societe::gabaritStatutsEnVigueur()` distingue donc la version `source = genere` : au point 3 (constitution), elle est signalée `reproduire` et `ActesGeneratorService::reproduireActe()` la refait depuis le même modèle, le même questionnaire, la même référence et **la même date d'acte**, dans un fichier temporaire ; au point 2, un `statuts_maj` jamais retouché est sauté, n'étant que la copie de sa source. Un fichier déposé par le clerc reste copié tel quel. Les actes déjà produits ne sont pas réécrits (53 sans séparateur, 13 avec dates ISO, mesurés le 2026-11-17) |
| 120 | Un courrier ne se marque **envoyé** qu'avec sa **date de transmission** et la **personne qui transmet** | Demande de l'étude du 2026-11-17 : un clic sur « Marquer envoyé » suffisait, daté du clic, sans personne nommée. Trois chemins menaient à l'envoi — les deux listes de l'onglet Expédition, l'écran Courriers, et le **dépôt de la version signée**, qui marquait aussi « envoyé » à la date du dépôt. Tous passent désormais par `POST /courriers/{id}/envoyer` (date et transmetteur requis) et une modale partagée, `ModalEnvoiCourrier`. La date est bornée par `Courrier::bornesDateEnvoi()` — ni future, ni antérieure à la création du courrier —, servie à l'écran et appliquée par la validation, comme les dates de signature (décision 112). Le transmetteur est un **texte libre** prérempli par l'utilisateur connecté : ce peut être un coursier. `PATCH /courriers/{id}` n'accepte plus `envoye` ; le retour en brouillon efface date et transmetteur. Le dépôt signé **ne vaut plus envoi** : la lettre est signée avant de partir. Les 22 courriers déjà envoyés gardent `transmis_par` NULL. `EnvoiCourrierTest` (7 tests) |
| 121 | L'**objet** et la **valeur** d'un dossier sont figés après l'Édition (`DossierPolicy::modifierObjet`, refus `prohibited` dans `UpdateDossierRequest`) ; échéance, urgence, notes et assignations restent modifiables jusqu'à l'archivage, et le bouton devient « Suivi ». Le répertoire et la note de frais reprennent l'objet : le réécrire après signature faisait dire au registre autre chose que l'acte. Au passage : `dossierToArray()` servait le notaire **sans `id`** — la modale partait de « Aucun » et Enregistrer désassignait le notaire ; les listes d'assignation incluent désormais l'assigné même hors liste | 2026-11-18 |
| 122 | Un clic qui **referme une liste déroulante** ne ferme jamais le dialogue qui la contient (`dialog.jsx`, `pointerDownsSousCalque`). Tant qu'une liste Radix est ouverte, le contenu du dialogue ne reçoit plus les clics : un clic « à côté » tombe sur le voile, et le dialogue — qui diffère ce clic jusqu'au `click` — se fermait. Cause trouvée en production par un enregistreur d'événements sur le geste réel de l'utilisateur ; la garde de septembre ne couvrait que les clics **dans** la liste. Un second clic sur le voile ferme comme avant | 2026-11-18 |
| 123 | **« Valeur (GNF) » n'est plus saisie** : l'assiette d'un dossier se déduit de son questionnaire (`FacturationService::assiette`, rendue publique), pour la facture, les **formalités**, la fiche et la liste. `valeur` est `prohibited` à la création comme à la modification, et ne reste qu'en repli pour les 7 dossiers anciens qui la portent. Mesuré : la création ne la renseignait plus, la modale affichait « 0 », et 11 barèmes actifs génèrent une formalité **au pourcentage de `dossier.valeur`** — un dossier récent aurait reçu ses droits d'enregistrement sans montant. Retirés avec elle : le tri « Par valeur » et la statistique `montantTotal`, qui sommaient la colonne abandonnée. L'échéance reste : alertes, tableau de bord et filtre « en retard » s'en servent | 2026-11-18 |
| 124 | **Une seule fenêtre de création de compte** (`Components/Parametres/ModalUtilisateur.jsx`), partagée par l'onglet Utilisateurs de `Parametres/Index` et la page `Parametres/Utilisateurs`. Elle vérifie le mot de passe **avant l'envoi** (`motDePasseConforme()`, miroir de `Password::defaults()` : 12 caractères, casse mixte, chiffre, symbole) et affiche sous chaque champ les refus du serveur. Signalé « je n'arrive pas à ajouter un utilisateur » : un mot de passe de 8 caractères était refusé, et **aucune des deux copies n'avait d'`onError`** — le clic sur « Créer » semblait ne rien faire. Les copies avaient déjà divergé : les exigences n'étaient affichées que dans l'une. `CreationUtilisateurTest` tient le miroir JS d'accord avec la règle du serveur | 2026-11-19 |
| 125 | Les gabarits **SARLU et SARL** sont rebalisés sur les **modèles finaux** de l'étude (`docs/ACTES/`, dossiers réels KOUMI et NEXIUM), et ce que l'acte écrit sans que personne le saisisse devient une **variante dérivée** (`App\Support\VariantesRedaction`) : civilité longue (`civilite_longue`), accords (`ne`, `accord`, `lequel`, `il`), date rédigée (`_texte`, « quinze Février mille neuf cent quatre-vingt ») et courte (`_court`, `date_acte_court`), nombre de parts et année du 1er exercice en lettres, objet social en bloc d'une puce par activité (`soc.activites`) ou en ligne (`soc.objet_social_ligne`), décompte des souscripteurs (`soc.souscripteurs`), rang et numérotation cumulée des parts d'un bloc (`numero`, `parts_debut`, `parts_fin`, `apport_chiffres`). Les modèles finaux, confrontés aux gabarits, sortaient « M. … Né à … le QUINZE FÉVRIER » là où l'étude écrit « Monsieur … Née à … le quinze Février ». ⚠️ **Une civilité inconnue ne donne aucun accord** (11 questionnaires de société sur 28 sans civilité) : la balise reste vide et l'historique le dit — le masculin par défaut était une supposition écrite en dur. Le **nom de famille** n'est jamais découpé de `prenom_nom` (MANQUES_CONNUS) : seule une fiche liée le fournit. Trois défauts du moteur trouvés en générant pour de vrai : `cloneBlock()` ne traite que la **dernière** occurrence d'un bloc (les statuts SARL listent les associés trois fois — boucle) ; les dates d'un bloc n'avaient **ni `_jma` ni `_lettres`** alors que le vérificateur les validait ; et une liste sans marqueur dans une **ligne de tableau** (dirigeants du RCCM) passe désormais par `cloneRow()`. Le siège s'écrit en capitales dans une constitution, comme la dénomination (R15). 14 gabarits versionnés dans `Documents reçus/Modèles finaux 2026-11/`, installés par migration ; `ModelesFinauxSocieteTest` génère les 14 actes et refuse toute donnée des deux clients réels. Analyse : `docs/kit-modeles/06` | 2026-11-20 |
| 126 | L'application devient le **registre unique** des factures et **reprend à 326/MAB/26** (`Facture::REPRISE_REGISTRE`, une entrée par année concernée) : l'étude numérotait ses notes dans des classeurs Excel, dont la dernière connue est la 325 (KOUMI, 19/11/2026). Les 25 factures numérotées 001 à 025 par l'application étaient des **essais** (confirmé par l'étude) : renommées `TEST-NNN/MAB/26`, hors séquence — le motif `^(\d+)/` de `genererNumero()` ne les compte pas — avec une ligne au journal de chaque dossier. Écarté : les renuméroter 326 à 350, ce qui aurait consommé des numéros du registre réel. Pas de migration : le renommage visait les données d'essai de cette base, et rejoué en production il aurait renommé de vraies factures. `FactureProformaTest` couvre la reprise et l'exclusion des essais | 2026-11-20 |
| 127 | « **Enregistrement fiscal acte** » (70 000) et « **Enregistrement au Tribunal de Commerce (RCCM)** » (180 000) sont retirés des **sept constitutions** de société, à la demande de l'étude : ses notes réelles (KOUMI 325, NEXIUM 324) ne les portent pas, et la plateforme facturait donc 250 000 GNF de trop. Désactivés, jamais supprimés (14 factures et 14 formalités SARLU les citent). La migration n'applique **que** ce retrait — relancer `ReglesGestionHonorairesSeeder` réinitialiserait toute la grille et effacerait les réglages faits à l'écran ; le seeder en porte la version pour une installation neuve (`CONTREDITS`). Découvert au passage : la formalité du 70 000 **doublait** celle des droits d'enregistrement (mêmes pièces, même `type_impot`). ⚠️ `SOC-MOD` n'est pas touché : son 180 000 génère la formalité de greffe d'une modification | 2026-11-20 |
| 128 | **Banque de règlement et nombre de pages, portés par la facture.** (1) Table `comptes_bancaires` (8 comptes de l'étude, liste du 2026-11-20 ; ACCESS BANK et BSIC `a_verifier`, un chiffre douteux sur la liste manuscrite), gérée dans Paramètres → Comptes bancaires (désactivation, jamais suppression). On choisit la **banque** dans l'en-tête de la facture ; le numéro suit et s'imprime « 011406700100 ORABANK GUINEE SA ». La facture garde une **copie** (`banque`, `compte_numero`) en plus du lien : corriger un numéro ne réécrit pas une facture remise. (2) `factures.nb_pages` + `baremes.par_page` : timbres (× 2 000) et rôles (× 5 000) = pages des **statuts et de la DNSV, sans pages de garde** — une donnée, deux lignes. **L'émission est refusée** tant que ce nombre manque. ⚠️ Défaut trouvé au passage : `FacturationService::genererFacture()` supprime et recrée la facture, et effaçait donc l'expéditeur et les quantités tapées à la main ; banque, pages et expéditeur sont désormais repris. `BanqueEtPagesFactureTest` (6 tests) | 2026-11-20 |
| 129 | Trois décisions de l'étude sur ses notes de frais. (1) **Débours** sur les **sept constitutions**, selon le capital : colonne `baremes.tranches` (`Bareme::montantParTranche()`), grille déclarée **une fois** dans `ReglesGestionHonorairesSeeder::GRILLE_DEBOURS` et posée par `poserDebours()`, que la migration réutilise. ⚠️ Seuls deux points sont connus (10 M → 500 000, 100 M → 1 000 000) : la coupure à 100 M est une lecture, la ligne porte `a_confirmer`. Non remisable, sans formalité. (2) **Libellés des notes** : « Honoraires Forfaitaires », « Insertion dans un Journal d'Annonces Légales », « Timbres fiscaux », « Rôles » — renommés en base **et** dans les seeders, qui retrouvent les barèmes par libellé (un renommage en base seul aurait été défait au prochain semis, ou recréé en double). Aucune facture touchée : ses lignes gardent leur désignation. (3) « Enregistrement au Tribunal de Commerce » retiré aussi des **modifications** — ⚠️ il y ouvrait la démarche de greffe, qui ne s'ouvre plus d'office (accepté par l'étude). `DeboursEtLibellesBaremesTest` (5 tests) | 2026-11-23 |
| 130 | ⚠️ **Remplacée par la décision #180 (2026-12-17) : l'étude n'avait pas demandé de facture séparée.** Les **droits d'enregistrement** font l'objet d'une **facture complémentaire** établie au **retour des Impôts** (décision de l'étude). Ils ne sont connus qu'à ce retour, quand la principale est déjà émise, donc figée. Le montant se saisit comme une donnée au retour (`DonneeAuRetour::MontantDroits`, type `montant`, déclarée sur les 7 barèmes « Droits d'enregistrement des Statuts et de la DNSV » avec `quittance_numero`, que la base ne portait pas). Un retour qui en porte un établit une proforma `NatureFacture::Complementaire`, rattachée à la principale (`facture_origine_id`), à la formalité (`formalite_id`, **unique** : un retour réenregistré met à jour la même proforma, jamais une seconde), même banque, ligne non remisable ; le comptable l'émet, elle prend le numéro suivant. Émise, elle ne se réécrit plus : un montant différent est **signalé**, pas appliqué. ⚠️ Trois endroits supposaient **une seule facture par dossier** : `genererFacture()` supprimait toutes les factures (désormais `principales()` seulement), l'encaissement visait « la dernière » — qui serait devenue la complémentaire (désormais `facture_id`, la principale par défaut), et l'onglet Facturation n'affichait que la dernière (désormais toutes, principale d'abord). Les blocages d'étape et `Dossier::soldeRestant()` additionnaient déjà toutes les factures. `FactureComplementaireTest` (7 tests) | 2026-11-23 |
| 131 | **Comptabilité des dossiers seulement** — l'étude ne demande **pas** de comptabilité générale (SYSCOHADA) : ni journaux, ni grand livre, ni exercice. Ce qui est livré répond à « que doit ce client, qu'a-t-il versé, qu'a-t-on reversé aux organismes, que détient-on ou avance-t-on pour lui ». (1) **Honoraire ou débours** : `NatureLigne`, portée par le barème (déduite de l'organisme si absente, `Bareme::booted`) **et copiée sur la ligne** ; obligatoire pour une ligne manuelle, dont elle décide la remise — elles étaient toutes remisables alors que les 26 mesurées étaient des débours. (2) **Versements aux organismes** : table `decaissements` ; le montant payé au **dépôt** d'une formalité en crée un (mis à jour au redépôt, jamais doublé), les autres se saisissent dans l'onglet Facturation ; `formalites.montant_paye` en devient la **somme**, tenue par le modèle — ses lecteurs n'ont pas changé. Les 41 montants existants (11 100 000 GNF) repris, marqués `reprise` (moyen jamais demandé). (3) `MoyenPaiement`, liste fermée servie aux écrans par `HandleInertiaRequests` (aucun miroir JS). (4) `SituationFinanciere::pour()` — **un seul calcul** pour la fiche et la vue d'ensemble `/comptabilite` (filtres, export CSV pour Excel) ; factures **émises** seulement. Mesuré après reprise : 26 dossiers, 7 en avance (8 525 000 GNF, les 7 relevés le 2026-11-20). ⚠️ `Bareme::booted` ne pose la nature que si la colonne existe : la migration du débours enregistre des barèmes avant elle. `ComptabiliteDossiersTest` (11 tests) | 2026-11-23 |
| 132 | **Les quartiers de Conakry ont leur propre fichier et leur propre commande** (`quartiers-conakry-2024.json`, `ayelema:lieux-conakry`), d'après la liste fournie par l'étude le 2026-11-25 : 13 communes, 183 quartiers. L'opération doit tourner en production sur des données paramétrées, d'où ses quatre interdits : **ni suppression, ni renommage, ni réactivation, ni déplacement**. Elle ajoute, et retrouve l'existant par `Normalisation::cleLieu()` — une clé de rapprochement distincte de `comparable()`, qui porte l'unicité et colle « Sans-fil » mais sépare « Sans Fil ». Ne pas renommer est une contrainte, pas une prudence : la cascade compare le nom à l'identique, et un renommage ferait passer chaque fiche en « hors référentiel ». La désactivation de l'ancien découpage est **une option distincte** (`--desactiver-obsoletes`) qui épargne tout lieu employé, saisi ou validé par l'étude. Chaque quartier porte la fiabilité de sa source (MATD, INS validés ; Wikipédia à vérifier) ou un doute propre **motivé** ; et la cascade reçoit désormais `a_verifier`, que `lieu-select.jsx` savait afficher mais qui n'était pas servi. Corollaires : `lieux-guinee.json` ne déclare plus ces quartiers (sinon `lieux-importer --corriger` aurait supprimé les nouveaux), `LieuSeeder` délègue Conakry à la commande, et Dubréka · Manéah — homonyme d'avant le rattachement — est désactivée, la cascade filtrant les quartiers par nom de commune. Procédure de production : section « Conakry : 13 communes » de §5 |
| 133 | **La personne se désigne dans le rôle ; la carte « Clients du dossier » est retirée** (retour d'usage de l'étude, 2026-11-26, option B retenue). La carte tenait une **seconde** liste de personnes à côté des rôles : on y ajoutait un client, puis on le retrouvait en puce sans libellé dix cartes plus bas, sans savoir s'il tenait déjà un rôle. Mesuré : un client ajouté là sans être désigné était **abandonné à la soumission** alors que le récapitulatif l'annonçait « réutilisé » ; sa « qualité libre » (témoin, accompagnateur) créait une partie sans emplacement dans `donnees`, donc vue par **aucun acte ni aucune checklist** — **0** en base. Retirés : la carte, l'état `dossierClients`, la qualité libre, et son pendant sur la fiche dossier (modal « Ajouter une personne », `PartieController::store` et sa route). `parties.*.role` devient une **liste fermée** (`Partie::rolesConnus()` = jeux de pièces ∪ rôles sans pièces). Ce qui la remplace : `personnesDesignees()` (lib/partiesPayload.js) **dérive** des rôles la liste « Déjà dans ce dossier », avec la place de chacun, dans Create **et** le modal de Show ; `ClientPicker` n'ouvre le répertoire qu'à partir de deux caractères et montre « Créer une fiche » en permanence. Deux défauts corrigés au passage : (1) « Modifier la fiche » depuis une section ne reprojetait pas `formValues` (Create et Show) — « Fiche incomplète » survivait à « Compléter la fiche » ; `reappliquerFiche()` atteint les quatre emplacements d'une personne ; (2) SARLU/SASU, gérant = associé unique : la carte Gérant proposait des pièces **jetées** à la soumission. Le modal de fiche ne demande **aucun rôle** (une fiche se crée sans, choix de l'étude) mais **signale** sans bloquer ce que la section d'origine reprendra (`manquantsPourFiche()`, qui simule le rattachement avec les fonctions de projection plutôt qu'avec un troisième miroir). Contrôles I et J de `tools/verifier-sections-questionnaire.mjs`, `RolesPartiesTest`. Brouillon antérieur : ses `dossierClients` restent proposés, leur qualité est abandonnée (0 brouillon en base) | 2026-11-26 |
| 134 | **La case qui déplie une section de rôle est rendue hors de la carte** (défaut antérieur, corrigé le 2026-11-26). `ClientRoleSection` ne rend ses enfants qu'une fois une fiche rattachée. « Le gérant est une personne différente de l'associé unique » (`ger.est_different`) vit dans cette section : cochée, elle la dépliait — puis disparaissait avec elle tant qu'aucune personne n'était désignée. On ne pouvait plus la décocher sans d'abord créer la partie qu'on voulait justement annuler. `champsDepliantLaSection()` (lib/partiesPayload.js) reconnaît ces cases — critère étroit : *tous* les autres champs du groupe dépendent d'elle, ce qui exclut « se fait représenter », qui n'ouvre que les champs `repr_*` — et `Dossiers/Create.jsx` les rend **au-dessus** de la carte. Le modal de `Show.jsx` les rendait déjà à plat (pas de défaut) mais y proposait une fiche à rattacher pour une section encore repliée, qui ne produit aucune partie : il applique désormais la même condition que l'assistant (`group.fields.length > 1`). Contrôle **K** de `tools/verifier-sections-questionnaire.mjs` : il ne se fie pas à la lecture des `showIf`, il **mesure** le repli avec `getVisibleFields()` et compare — une case dépliant sa section par un `includes` ou un `all` que l'analyse ne saurait pas lire ferait échouer l'outil, pas l'écran | 2026-11-26 |
| 135 | **Le client du dossier est une donnée du dossier, pas une partie à l'acte** (demande de l'étude, 2026-11-26). Aucune notion de client principal n'existait en base : `Dossier::partiePrincipale()` la **devinait** en parcourant les rôles par priorité (associé unique, associé, gérant, acheteur…). Juste tant que le donneur d'ordre est partie à l'acte — faux dès qu'il n'y tient aucun rôle, cas que le retrait de la « qualité libre » (#133) avait laissé sans aucun endroit où le dire. Le dossier portait alors le nom d'un autre partout où `clientPrincipalLabel()` est lu : reçu de paiement, liste des certifications, balises des factures et des formalités, signataire proposé de l'accord. Retenu : une colonne `dossiers.client_principal_id` (nullable, `nullOnDelete`) plutôt qu'un rôle « donneur d'ordre » de plus — le donneur d'ordre ne comparaît pas, n'a pas de pièces et n'a pas de balise ; en faire une `Partie` l'aurait fait entrer dans le périmètre de l'acte et aurait demandé une section sur les 16 questionnaires. `clientPrincipalLabel()` lit la colonne **d'abord**, l'heuristique **ensuite** : vide, le comportement est celui d'avant, donc aucun dossier existant ne change de nom et il n'y a eu ni reprise ni devinette (les 53 parties en base tiennent toutes un rôle d'acte). Saisi dans la carte « Dossier » de l'assistant et corrigeable à toute étape depuis « Modifier le dossier » — même objet figé, puisque aucun acte n'en dépend. Proposé aux rôles sous l'étiquette « Client du dossier » (`personnesDesignees()` accepte désormais `{client, role}` en `extras`) : le plus souvent, le donneur d'ordre est aussi une partie. `ClientPrincipalDossierTest` tient les deux contrats, dont celui qui a déjà coûté deux fois — un champ absent des règles est écarté en silence par `validated()` (voir `donnees_prefixe`, `type_personne`) | 2026-11-26 |
| 136 | **« Modifier la fiche » partout où l'on désigne une fiche** (2026-11-26). `ClientPicker` montrait la fiche rattachée sans aucun moyen de la corriger : seule la carte de rôle (`ClientRoleSection`) avait ce geste. Une fiche créée à la volée et incomplète obligeait donc à quitter l'écran pour le Répertoire, puis à revenir. Le bouton est désormais **optionnel** sur `ClientPicker` (`onEditClient`), passé par les trois écrans qui désignent une fiche hors carte de rôle : le client du dossier à la création (où la correction passe par `ficheCorrigee()`, donc atteint aussi les rôles où la même personne est désignée), le modal « Modifier le dossier », et le client identifié d'une demande. ⚠️ **Piège de mise en page mesuré** : `DialogContent` est une **grille**, et sa colonne se dimensionne sur le contenu le plus large. Le bouton posé en ligne à droite du nom portait le formulaire de « Modifier le dossier » de 393 à 468 px dans une boîte de 448 — le modal débordait, titre et libellés coupés à gauche, sans la moindre erreur. Le bouton est donc sur sa **propre ligne** sous le nom. Dans ce modal, « Créer une fiche » reste absent (une fiche se crée depuis le Répertoire ou à la création du dossier), mais la modale de fiche y est rendue **à côté** du `Dialog`, montage déjà employé par le modal du questionnaire | 2026-11-26 |
| 137 | **Enregistrer le questionnaire détruisait les personnes des sections scalaires, avec leurs pièces** (signalé par l'étude le 2026-11-27, corrigé le jour même). `updateQuestionnaire()` resynchronise les `Partie` rôle par rôle et apparie sur `partie_id` : un item qui n'en porte pas est **créé**, puis toute Partie du rôle non référencée est supprimée par `supprimerAvecPieces()` — qui emporte ses `DocumentFichier`, leurs versions et les fichiers sur le disque. Or `buildPartiesPayload()` n'émettait `partie_id` que pour les **blocs répétables** : l'associé unique, le gérant, le commissaire, le vendeur… étaient donc détruits et recréés à **chaque** enregistrement. Rien ne le disait — les personnes réapparaissaient identiques, seules les pièces manquaient, et le contrôle de complétude ne reparle qu'en Initialisation et en Édition (`erreursDeConstitution`). D'où le symptôme rapporté : un dossier complet passe en certification, revient en correction, le questionnaire est modifié, et l'écran réclame des pièces déjà fournies. Même mécanisme pour le **mandataire** d'une section scalaire, que `synchroniserRepresentants()` recréait puis que le ramasse-miettes du graphe supprimait — avec sa procuration. Corrigé en passant les `Partie` existantes à `buildPartiesPayload()` (6ᵉ argument, vide à la création), qui émet `partie_id` pour la section **et** son représentant. Second défaut de la même famille corrigé dans la foulée : `reprendrePiecesConnues()`, la reprise d'office des pièces qu'une fiche a déjà fournies ailleurs, n'était appelée qu'à la **création** du dossier ; une personne désignée après coup repartait d'une liste vide. Elle l'est désormais aussi à l'enregistrement du questionnaire — sûr à rejouer, seules les catégories encore absentes sont reprises. Garde-fous : contrôle **L** de `tools/verifier-sections-questionnaire.mjs`, qui **construit le payload** des 12 questionnaires et vérifie que chacune des 64 personnes de section scalaire emporte son `partie_id` (il attrape bien la régression : 32 sections signalées sur une mutation d'essai), et `QuestionnairePreserveLesPartiesTest` pour le contrat serveur | 2026-11-27 |
| 138 | **La représentation était inatteignable dans un bloc répétable, et le refus illisible** (signalé par l'étude le 2026-11-27 — « The parties.2.representation_motif field is required when parties.2.represente_par_cle is present » au moment de créer une constitution de SARL). Trois défauts emboîtés, trouvés l'un après l'autre. **(a)** `RepeatableGroup` — le troisième moteur de rendu, celui des lignes — n'avait **aucune branche `checkbox`** : les six `est_represente` des blocs répétables (SARL, SAS, SNC, et les cédants, cessionnaires et souscripteurs d'une modification) tombaient sur le repli `<Input type="text">`. Le champ avait l'air normal, mais sa valeur devenait une **chaîne** : `showIf: { equals: true }` échouait, « À quel titre » et l'identité du mandataire ne s'affichaient donc jamais — tandis que `{item.est_represente && …}`, qui lit la véracité JavaScript, ouvrait bien la fiche du représentant. Une fiche rattachée là suffisait à faire partir `represente_par_cle` sans son motif : le serveur refusait un formulaire que **rien à l'écran ne permettait de corriger**. **(b)** `blocantsEtape()` ne regardait d'un bloc répétable que le **nombre** de lignes : les 72 champs `required` déclarés à l'intérieur des 13 blocs des 12 questionnaires ne bloquaient rien. Seul `representation_motif` parlait, et seulement parce que `StoreDossierRequest` porte un `required_with` dessus ; les 62 autres partaient à NULL en silence. **(c)** Le refus revenait dans la langue de Laravel, avec un index de tableau et un nom de colonne pour toute explication. Corrections : la branche `checkbox` dans `RepeatableGroup` (aucune donnée à reprendre — au 2026-11-27 aucune ligne en base ne porte `est_represente`, la représentation dans un bloc n'avait jamais pu aboutir) ; l'énumération des champs obligatoires des lignes dans `blocantsEtape`, avec une ancre DOM `bloc.index.champ` posée sur chaque champ de ligne — les lignes étaient le seul endroit du questionnaire où « Aller → » n'avait rien à viser — et le motif affiché sous le champ, à la même porte que les champs scalaires (`validationTentee`) ; et `StoreDossierRequest::partiesMessages()`, partagé comme `partiesRules()` l'est entre ses trois appelants. Garde-fous : contrôles **M** (une ligne vide doit produire un blocant, et la saisie exacte de l'étude doit faire apparaître « À quel titre » — 17 violations sur une mutation d'essai) et **N** (aucun type de champ de ligne ne tombe sur le repli texte, les branches étant **lues** dans le composant — 6 violations quand on retire `checkbox`) de `tools/verifier-sections-questionnaire.mjs`, plus `MessageRepresentationLisibleTest`, qui vérifie aussi que chaque appel à `partiesRules()` porte les messages | 2026-11-27 |
| 139 | **La forme des actes se mesure sur les documents de l'étude, et les formats de valeurs se déclarent à un seul endroit** (deuxième passe sur `docs/ACTES/`, 2026-11-30 — relevé complet au `docs/kit-modeles/07`). Les 14 gabarits SARLU/SARL balisés le 2026-11-20 sont **structurellement fidèles** aux fichiers de l'étude : diff paragraphe par paragraphe des 14 contre leurs références (marges, police et corps de chaque run, alignement, retrait, numérotation) — **aucun** écart de forme, et aucune balise non résolue dans les 7 actes régénérés sur un dossier réel. Les écarts restants étaient tous des **formats de valeurs**, et chacun venait d'une règle écrite à un seul endroit ou à aucun : (1) `${pp.prenom_nom}` sortait « Michel Oliano » là où l'étude écrit « Michel OLIANO » — nom de famille en capitales, 10 occurrences relevées sur les deux dossiers finaux, aucun contre-exemple ; posé en `VariantesRedaction::nomNotarial()` et appliqué dans l'acte seul, comme la mise en capitales de la dénomination (R15), le questionnaire restant un instantané. ⚠️ **Aucun découpage** : la composition n'a lieu que si `prenoms` **et** `nom_famille` sont connus, l'ordre des noms variant en Guinée. (2) `cent` et `quatre-vingt` prenaient le pluriel devant `mille` — « UN MILLION CINQ CENTS MILLE » à l'article 7 de chaque statuts, six valeurs nominales de parts en base concernées ; la règle a trois positions (fin de nombre : `s` ; devant `mille`, invariable : pas de `s` ; devant `millions`, un nom : `s`), et `NombreEnLettresTest` donne un exemple à chacune pour qu'on ne puisse pas en « corriger » une en cassant l'autre. (3) Le **millésime** est invariable, et cette règle ne vivait qu'à un des **six** endroits qui écrivent une année en lettres : une naissance en 1980 sortait « mille neuf cent quatre-vingt » dans la comparution et « MILLE NEUF CENT QUATRE-VINGTS » dans la variante `_lettres` du même acte — `NombreEnLettres::millesime()` les sert désormais toutes. (4) `office.adresse` écrivait « 3ᵉ étage » quand l'étude écrit « 3ème Etage » (4 occurrences, aucune en exposant). Ce qu'on **ne tranche pas** : le trait d'union de l'année de l'acte (l'étude écrit 2027 de deux façons dans le même corpus) et l'accord du participe sur une CNI (aucun exemple fourni) — signalés plutôt qu'inventés | 2026-11-30 |
| 140 | **Une succursale n'est pas une forme de société** (ouverture du type `SOC-SUC` d'après le `QUESTIONNAIRE SUCCURSALE` de l'étude, 2026-11-30 — relevé complet au `docs/kit-modeles/08`). Pas de capital, pas d'associés, pas de statuts : c'est l'établissement en Guinée d'une personne morale étrangère. Aucun cas n'est ajouté à `FormeSociete`, et `depuisCodeTypeActe('SOC-SUC')` rend `null` comme pour `SOC-MOD` et `SOC-DIS`. Ce n'est pas du vocabulaire : `BaremeSeeder` filtre la grille tarifaire des constitutions **sur ce prédicat exact**, et une entrée dans l'enum aurait fait hériter à la succursale le capital minimum, la règle d'associé unique, l'obligation de commissaire aux comptes et quatre lignes de barème. Trois décisions suivent. (1) **`soc.*` désigne la succursale, `mere.*` la société mère** : c'est la succursale que l'étude immatricule et suit, donc tout l'outillage existant la sert sans rien apprendre (capitales, triplet géographique, registre, `soc.activites`) ; `mere.*` est le seul préfixe nouveau et ne sert qu'au formulaire RCCM, dont la première section décrit la mère et la case « ADRESSE DE L'ETABLISSEMENT CREE » la succursale. (2) **Le représentant légal garde le préfixe `ger.`** sous un libellé qui dit « représentant légal » — le formulaire RCCM range ses coordonnées sous « Gérants, Administrateurs ou associés ayant le pouvoir d'engager la personne morale », la déclaration sur l'honneur ne parle que de la personne, et son jeu de pièces est exactement celui que l'étude exige ; un préfixe de plus aurait obligé chaque miroir à l'apprendre pour la même personne. (3) **Aucun jeu de pièces n'a été créé** : `societe_mere` prend `associe_morale`, dont les quatre entrées (Statuts / Déclaration RCCM / PV / pièce du représentant) coïncident une à une avec la colonne de l'étude. ⚠️ **Deux gabarits sur cinq seulement** — la déclaration sur l'honneur (copie conforme de celle de la SARLU, son corps ne parlant que de la personne) et le RCCM (le même imprimé officiel, dont le titre prévoit déjà « - OU D'OUVERTURE D'UNE SUCCURSALE D'UNE PERSONNE MORALE ETRANGERE »). L'**acte principal**, la **page de garde** et l'**insertion au JAL** manquent : l'étude n'a fourni aucun acte de succursale, et choisir les rubriques d'une insertion ou rédiger un acte de dépôt, c'est écrire du droit guinéen. Même refus de deviner sur le **tarif** : l'étude annonce 5 500 000 GNF « + débours à déterminer » sans ventilation, d'où une ligne unique `a_confirmer`, dont le libellé évite « Honoraires Forfaitaires » — ce libellé-là est dans `GRILLE_CONSTITUTION`, que `desactiverGrilleConstitutionHorsPerimetre()` aurait éteinte dans la même exécution, sans un mot. `SuccursaleTest` tient les quatre contrats, dont l'absence de forme sociale | 2026-11-30 |
| 141 | **L'ordre des lignes d'une note de frais se règle, et il est porté par la ligne** (demande de l'étude, 2026-11-30). Trois défauts se cachaient derrière une seule demande. (1) `baremes.ordre` existait, triait déjà l'écran « Barèmes & Taux » et était même accepté en **mise à jour** — mais aucun écran ne l'offrait et la **création** l'oubliait : tout barème ajouté naissait à `ordre = 0`, donc **avant** ceux des seeders, en tête de la note. L'ordre n'était réglable par personne. (2) Les **lignes de facture n'avaient aucun ordre** : elles sortaient dans l'ordre de leur `id`, si bien qu'une ligne ajoutée à la main — la route existe depuis l'origine — tombait forcément en dernier, après les honoraires, et qu'une note créée gardait l'ordre des barèmes *du jour de sa création* sans aucun moyen de la réorganiser avant émission. (3) Les `ordre` en base ne sont ni contigus ni uniques (les seeders les posent par paquets : 1, 2, 3… puis 10, 11…), si bien qu'un simple **échange de deux rangs faisait sauter deux places d'un clic** — constaté à l'écran sur « Honoraires Forfaitaires », passé de la 3ᵉ à la 1ʳᵉ place. Retenu : une colonne `ordre` sur `lignes_factures`, reprise dans l'ordre d'affichage existant pour que rien ne bouge ; le rang **porté par la ligne et non relu du barème**, parce qu'une note est un document émis — réordonner un barème ne doit pas réécrire une note déjà établie, même raison qui fait qu'un questionnaire ne se réécrit pas ; le tri posé sur la **relation** `Facture::lignes()` plutôt que chez ses quatre lecteurs (génération .docx, PDF, écran, totaux), qui auraient divergé ; un `creating` sur `LigneFacture` qui pose le rang, parce qu'un quatrième point de création finirait par l'oublier et que des lignes à 0 se classeraient toutes en tête ; et un **déplacement qui renumérote la liste de 1 à n** au lieu d'échanger deux rangs, partagé par les barèmes et les lignes (`ParametresController::reordonner()`), ce qui fait disparaître les ex æquo pour de bon. Le client n'envoie **qu'une direction**, jamais une liste réordonnée : une page périmée en produirait une fausse, et ces lignes partent au client. Sous un filtre, les flèches de l'écran Barèmes sont **désactivées en le disant** — la liste affichée n'est pas la liste réelle, et un déplacement y sauterait des lignes invisibles. Vérifié dans le navigateur sur les deux écrans, puis sur la note générée : un clic déplace d'exactement une place, et le `.docx` suit. `OrdreDesLignesTest` tient les huit contrats, dont celui qui dit qu'un rang posé à la main reste accepté mais ne tient pas la séquence | 2026-11-30 |
| 142 | **Une saisie en cours ne se perd plus, et rien n'est jamais restauré tout seul** (demande de l'étude, 2026-11-30). Le questionnaire se saisit à **trois** endroits — `Dossiers/Create`, le modal de `Dossiers/Show`, `Intake/Show` — et deux n'avaient rien : fermer l'onglet coûtait la saisie. Le troisième avait un vrai brouillon serveur (état complet et pièces, repris par tout clerc, purgé à 60 jours), mais **manuel** : il fallait y penser. Le plus exposé était le formulaire **public** — jusqu'à 88 champs, aucun compte, un lien ouvert sur un téléphone, et un client qui ne recommence pas : il appelle l'étude. Retenu : le **déclencheur** (anti-rebond, « première observation sans écrire », suspension quand l'écran est inactif) déclaré une seule fois dans `lib/enregistrementAutomatique.js` et employé par les trois — CLAUDE.md désigne ces écrans comme un même point de contrôle, et trois divergences de suite y sont nées d'une règle posée sur un seul. Chaque écran n'apporte que **où** il range : le brouillon serveur existant pour la création (rendu automatique, en mode silencieux — un toast toutes les trois secondes serait insupportable, et un échec d'enregistrement automatique ne dit rien puisqu'il retentera, là où le clic, lui, répond toujours), le stockage **local** pour les deux autres. Local et non serveur pour l'intake : un lien public authentifié par son seul jeton ne doit pas créer d'enregistrements à chaque frappe ; la contrepartie — le brouillon ne suit pas d'un appareil à l'autre — est assumée. ⚠️ **Rien n'est appliqué d'office** : un bandeau propose la reprise, avec sa date, et l'utilisateur choisit. Un questionnaire est l'instantané qui alimente des actes déjà produits : réappliquer en silence une saisie plus ancienne y écraserait des corrections. Deux défauts trouvés **à l'écran**, pas en test, et corrigés dans le hook plutôt que dans les écrans : (1) un modal n'est pas démonté quand on le ferme (`Dialog` le garde avec `open={false}`), si bien que lire le brouillon au seul montage ne reproposait jamais rien à la réouverture — il est relu sur le front montant d'`actif` ; (2) pire, l'enregistrement automatique **écrasait le brouillon qu'il venait de proposer**, les valeurs du serveur s'écrivant par-dessus dans la seconde suivante, et « Reprendre » ne ramenait plus que ce qui était déjà à l'écran — l'écriture est donc **suspendue tant qu'une reprise attend une réponse**, `reprendre()` et `oublier()` la relançant. ⚠️ Aucun garde-fou automatique : ce dépôt n'a pas de lanceur de tests JS, et les invariants utiles demandent un rendu React. Les trois écrans ont été vérifiés dans le navigateur, scénario complet — saisir, fermer, rouvrir, reprendre | 2026-11-30 |
| 143 | **« Aucun acte ne sera produit » était faux, et le répertoire ne s'ouvrait plus sans deviner un nom** (signalés par l'étude le 2026-12-02). (1) Le récapitulatif de création annonçait qu'aucun acte ne serait produit pour une constitution de SARL. Cause : `modif.types` **survit dans `formValues`** quand on regarde « Modification » puis qu'on revient à « Création » ; l'assistant l'envoyait alors à `/types-actes/{t}/actes-prevus`, qui valide les variantes contre celles du type — liste **vide** pour une constitution — et répond 422. Le `catch` traduisait toute erreur en `[]`, rendu « Aucun acte ne sera produit pour cette procédure » : une affirmation fausse sur le dossier, dans la carte même qui sert à la vérifier. Deux corrections : les variantes ne sont envoyées que si le **questionnaire du type choisi déclare `modif.types`** (lu dans le schéma, pas sur le code du type, pour qu'un second type à variantes n'ait rien à réapprendre), et un échec rend désormais un état `'erreur'` distinct de la liste vide — on ne dit plus « aucun acte » quand on ne sait pas. ⚠️ Au passage, une fausse piste corrigée : `step` est **0-based** (0 Catégorie, 1 Détails, 2 Récapitulatif), le calcul se fait donc bien à l'entrée du récapitulatif et le garde `step !== 2` était juste. (2) Le sélecteur de clients n'ouvrait sa liste qu'à partir de deux caractères — décision prise contre l'ouverture de **tout** le répertoire au focus, mais qui interdisait de le parcourir sans connaître déjà un nom. Le point d'entrée `clients/autocomplete` servait pourtant **déjà** les vingt fiches les plus récentes pour une recherche vide, son commentaire le dit mot pour mot : les deux côtés se contredisaient depuis l'origine, le serveur offrant ce que le client refusait de demander. Le picker interroge désormais à vide dès le focus (sans anti-rebond, la liste doit être là tout de suite) et affine à partir de deux caractères ; l'en-tête « Fiches les plus récentes — tapez pour chercher » évite de croire le répertoire vide quand la fiche cherchée n'est pas dans les vingt premières | 2026-12-02 |
| 144 | **Se protéger d'une perte est privé ; confier le travail à l'étude est une décision** (demande de l'étude, 2026-12-02 — correction de la décision #142, prise quatre jours plus tôt). L'enregistrement automatique posé sur l'assistant de création écrivait un **brouillon serveur**, c'est-à-dire un objet *partagé* : visible de toute l'étude et repris par n'importe quel clerc. En faire le produit d'un automatisme remplissait la liste de saisies abandonnées que personne n'avait décidé d'y mettre — un brouillon naissait dès la première frappe suivant le choix du type. Corrigé en déplaçant le filet de sécurité côté **local**, comme pour le formulaire public et le modal du questionnaire : la saisie est conservée dans le navigateur, un bandeau propose de la reprendre au retour (jamais appliquée d'office, avec sa date), et « Enregistrer le brouillon » redevient le geste délibéré qu'il était. ⚠️ **L'étude proposait de demander avant de quitter la page ; écarté, et voici pourquoi** : `beforeunload` n'autorise aucun bouton à nous — le navigateur impose son propre « Quitter le site ? » —, il ne se déclenche pas sur un onglet qui plante, un portable qui s'éteint ou une session expirée (les cas qui font réellement perdre le travail), et il ajoute une friction sur le cas courant, où l'on quitte parce qu'on a fini. Le meilleur dialogue est celui dont on n'a pas besoin. Contrepartie assumée : un brouillon local ne suit ni d'un poste à l'autre, ni d'un clerc à l'autre — c'est exactement la ligne de partage, et elle se paie là. Le brouillon local réemploie `serialiserEtat()`, la **même** liste blanche que le brouillon serveur, pour qu'une clé ajoutée à l'assistant soit couverte par les deux et que `verifierCouvertureEtat()` les garde honnêtes tous les deux. Deux défauts trouvés **à l'écran** pendant ce travail : `clientsImportes` n'était persisté par aucun des deux (la liste blanche portait encore `dossierClients`, la forme d'avant le 2026-11-26) — les personnes importées se perdaient à la reprise, exactement comme `societeLink` autrefois ; et dans le hook, `actif` gardait aussi la **lecture** initiale alors qu'il ne doit gouverner que l'écriture, si bien que le bandeau de reprise de l'assistant ne s'affichait jamais — `actif` y vaut `!!typeActe`, donc faux au montage : la saisie était bien conservée, mais rien ne la proposait | 2026-12-02 |
| 145 | **Les carrés vides au milieu des actes venaient de l'aperçu, pas des actes** (signalé par l'étude le 2026-12-02, qui demandait de les retirer des documents). Les statuts et la DNSV affichaient, sous l'en-tête et autour du titre, une ligne de carrés vides et de tirets — « ces parties n'existent pas sur les modèles que je t'ai fournis ». Mesuré avant d'agir, et la demande reposait sur une erreur : ce sont les **frises décoratives en Wingdings** de l'étude elle-même (le caractère `U+F09D` répété, 36 runs par séparateur), présentes dans `STATUTS.doc` et `DNSV.docx` tels qu'ils ont été remis. Le fichier généré a été comparé caractère par caractère à la référence : **identique**, deux séparateurs, rien de plus. Ce qui diffère n'est pas le document mais le **renderer** : `docx-preview` s'exécute dans un navigateur, où Wingdings n'existe pas, et rend ces caractères par le glyphe « manquant ». Le `.docx` téléchargé, lui, est juste — ouvert dans Word, la frise s'affiche. Retirer les séparateurs aurait donc **éloigné** les actes des modèles de l'étude, au nom d'un défaut qui n'était pas dans les actes : c'est exactement ce que la règle « mesurer, pas supposer » existe pour éviter, et la mesure a renversé la demande. Corrigé dans l'aperçu seul : `masquerDingbats()` passe sur le rendu et masque les runs en Wingdings/Webdings — `visibility: hidden` et non `display: none`, pour conserver la hauteur de ligne et donc la mise en page. Restreint aux deux polices purement décoratives : `Symbol` porte du contenu réel (lettres grecques, opérateurs) et n'est pas touché. Vérifié dans l'aperçu de l'application : 72 runs Wingdings, 72 masqués, et le séparateur ne montre plus rien. ⚠️ Si l'étude veut malgré tout retirer les frises de ses actes, c'est une décision sur **ses modèles**, à prendre pour elle-même — elle porterait sur les 14 gabarits | 2026-12-02 |
| 146 | **La virgule ne sépare pas les activités, et l'écran le montre maintenant** (signalé par l'étude le 2026-12-02). L'objet social devient une liste à puces dans les actes ; le découpage se fait sur les sauts de ligne et le point-virgule. Mais le placeholder disait « Commerce général, import-export… », suggérant exactement l'écriture qui **ne** découpe pas : mesuré, les **28 objets en base** sont écrits avec des virgules et sortent donc en une seule puce. L'étude l'a constaté et a dû découvrir seule qu'il fallait un « ; ». ⚠️ **La virgule n'a pas été ajoutée aux séparateurs**, et c'est le point : l'objet de référence de l'étude contient « La location, l'achat et la vente d'immeuble » — une activité, trois virgules. En faire un séparateur produirait trois articles faux. La règle n'est donc pas changée, elle est rendue **visible** : le champ est déclaré une seule fois (`champObjetSocial()`, employé par les neuf questionnaires qui le portent), sa note dit la règle et son contre-exemple, et un **aperçu en direct** sous le champ montre les puces telles qu'elles paraîtront dans l'acte. Montrer plutôt qu'expliquer — c'est la seule façon de voir qu'une virgule ne sépare pas. L'aperçu réemploie un découpage JS (`lib/objetSocial.js`) **miroir** de `VariantesRedaction::activites()` : la duplication est inévitable (l'aperçu suit la frappe, il ne peut pas interroger le serveur à chaque caractère) et `ParitesObjetSocialTest` la verrouille, car un aperçu qui ment est pire que pas d'aperçu | 2026-12-02 |
| 147 | **Une fiche ouverte depuis un dossier arrivait vide, et l'enregistrer l'aurait effacée** (signalé par l'étude le 2026-12-02 : « j'avais ouvert la fiche d'un client qui avait été sélectionné pour être associé, les champs n'étaient pas remplis »). La projection des parties de `Dossiers/Show` n'envoyait que **neuf** champs — ceux qui servent à afficher une identité dans une liste. Or la même page ouvre la modale « Modifier la fiche » sur cet objet, et `champsFiche()` remplit avec les valeurs **vides** d'`EMPTY_CLIENT` tout ce qu'elle ne reçoit pas : mesuré, **17 des 26 champs** manquaient. Ce n'était pas qu'un affichage. La modale poste `form` en entier et toutes les règles de `ClientController::regles()` sont `nullable` : enregistrer aurait effacé en base la date et le lieu de naissance, le domicile, la situation matrimoniale et l'e-mail — sans un mot. Seul `nom_famille`, porté par un `required_if`, aurait protesté, en 422 ; c'est ce 422 qui a rendu le défaut visible au lieu de le laisser détruire des fiches. Corrigé en déclarant la fiche **à un seul endroit** : `Client::pourFiche()`, dérivée de `$fillable` moins `Client::HORS_FICHE`, pour qu'une colonne ajoutée demain soit projetée sans qu'on y pense. `ParitesFicheClientTest` verrouille la correspondance dans les deux sens | 2026-12-02 |
| 148 | **Un blocant qui ne mène nulle part est pire qu'un bouton grisé** (signalé par l'étude le 2026-12-02 : « quand je clique dessus, ça ne va pas »). La modale « Modifier le questionnaire » énumérait ses manques, mais chaque ligne appelait `allerAuBlocant()` sur une ancre préfixée `qedit-`, et la modale ne posait ce préfixe que sur ses **champs** — jamais sur ses **cartes de section**. Or c'est précisément vers la carte qu'on renvoie quand le champ est masqué parce qu'une fiche liée le porte. `getElementById` ne trouvait rien et la fonction **renonçait en silence** : le geste existait, il ne faisait rien. Deux causes, une seule racine — la modale avait recopié à la main une liste que l'assistant de création rend avec `BlocantsPanel`, et les deux avaient divergé sur le seul cas où le geste compte : le panneau partagé sait ouvrir la **fiche** du rôle concerné (`roleClient`), la copie ne savait que défiler. Corrigé en supprimant la copie : la modale emploie le même panneau, avec `idPrefix` et `repliable: false` (dans une modale, rien ne se replie, donc on défile tout de suite). Les cartes portent désormais leur ancre, vérifié à l'écran — cinq sections, cinq identifiants, halo d'arrivée compris | 2026-12-02 |
| 149 | **Le panneau d'étape nomme les pièces, et compte comme le serveur** (signalé par l'étude le 2026-12-02, sur une procuration apparue après la création du dossier). Deux défauts distincts. Le premier : « Pièces justificatives manquantes pour : Michel Oliano » n'apprend pas *laquelle*, et sur une pièce qui n'a jamais été demandée à la saisie — la procuration d'un dossier antérieur au bloc de représentation — le clerc ne peut pas deviner d'où elle sort ; les pièces sont maintenant **nommées**, personne par personne. Le second, mesuré en lisant les deux côtés : `getStepBlockers()` comptait les pièces **à confirmer**, que `Partie::aUnePieceBloquanteManquante()` ignore et que `DossierStepService` ne pose donc jamais — le panneau annonçait un blocage là où « Avancer » serait passé, l'inverse exact du service rendu. Le JS ne réécrit aucune règle : `a_confirmer` est **servi** par `piecesChecklist()`, il ne fait que le lire, comme `lib/piecesRequises.js`. ⚠️ Mesuré aussi, et c'est ce qui a évité une correction inutile : la chaîne de **saisie** est déjà juste — `est_represente` cochée et son motif choisi, la procuration est demandée dès la création, aux deux moteurs (section scalaire et bloc répétable). Le dossier de l'étude date du 2026-09-24, avant ce bloc : sa représentation vit sur la `Partie` sans que `donnees` la porte. C'est un héritage, pas une règle fautive — d'où un **signalement** plutôt qu'une réécriture. `PiecesRequisesParRoleTest` verrouille les deux moitiés : que la clé reste servie, et que l'écran la lise | 2026-12-02 |
| 150 | **L'aperçu en ligne garde sa place dans la liste, et s'agrandit sur demande** (signalé par l'étude le 2026-12-02 : « la vue n'est pas assez grande, j'arrive pas à voir les documents »). Le panneau s'ouvre **sous la ligne** du document — c'est ce qui dit de quel document il s'agit sur une liste de vingt, et c'est pour cela qu'il tient dans la colonne. Mais 70 % de la hauteur dans une colonne étroite ne suffit pas à relire un acte. Le plein écran existait déjà (`DocumentPreviewModal`, employé par les courriers) : il manquait le geste pour y passer. Le bouton est posé **dans `DocumentInlinePreview`**, pas dans les écrans appelants — les six points d'appel en héritent sans une ligne de plus et ne peuvent pas diverger. Rendu par **portail** sur `document.body` : le panneau vit dans un conteneur `overflow-hidden` animé, où une superposition `fixed` serait rognée dès qu'un ancêtre porte une transformation. Échap réduit d'abord le plein écran et laisse l'aperçu en ligne ouvert : fermer les deux d'un coup ferait disparaître ce qu'on voulait seulement réduire. Vérifié à l'écran sur les statuts de SOC-2026-0028 | 2026-12-02 |
| 151 | **Changer de titulaire laissait le numéro de pièce d'identité du précédent** (trouvé le 2026-12-02 en cherchant à éprouver le blocant masqué de la décision #148, à la demande de l'étude). Les projections d'identité ignorent les valeurs vides — c'est voulu : attacher une fiche à une identité déjà tapée ne doit pas perdre la frappe. Mais au **remplacement**, ce silence conserve les valeurs du précédent. Reproduit à l'écran : un associé unique rattaché à une fiche neuve ne portant qu'un nom, et l'acte aurait écrit « ZZTEST, né à Kissidougou le 22/10/1985, CNI GN0012345 » — lieu, date de naissance et **numéro de pièce** d'une autre personne, sous un nom différent. Rien ne pouvait le signaler : le champ est masqué dès qu'une fiche est liée, donc invisible, et les deux garde-fous existants ne se déclenchent que sur une valeur **vide** — ici elle ne l'était pas, seulement fausse. C'est précisément ce qui rendait le blocant masqué inatteignable : la vérification demandée a trouvé la raison de l'échec de la vérification. Corrigé par une option `remplacement` sur les deux mappeurs, transmise par les **six** gestes de rattachement (section, représentant, ligne répétable, et leurs miroirs dans les deux écrans) : la nouvelle fiche gouverne alors entièrement ses suffixes, son silence compris. ⚠️ **La reprojection n'est pas concernée, et ne doit pas l'être** : `reappliquerFiche()` et `ClientProjectionService` reprojettent la *même* personne après correction de sa fiche — y vider effacerait en masse des données saisies de longue date, sur tous les dossiers liés, au premier enregistrement d'une fiche. `RemplacementFicheIdentiteTest` verrouille les deux moitiés : le remplacement vide, la reprojection non. Vérifié à l'écran après correction : neuf blocants « Absent de la fiche liée — à compléter sur la fiche du client », chacun ouvrant la bonne fiche | 2026-12-02 |
| 152 | **La valeur nominale est un quotient, et le formulaire public en faisait un champ mort** (recensement demandé par l'étude le 2026-12-02 : « ce qu'on connaît à l'avance doit être rempli »). Le calcul `capital ÷ nombre de titres` vivait **en dur dans l'assistant de création**, avec un `ref` qui pistait le dernier champ touché pour décider du sens du calcul. Trois conséquences, mesurées : le champ est `readonly` dans les **six** questionnaires de création et restait **librement saisissable en modification** — trois valeurs libres pour une seule relation, donc un acte qui peut se contredire ; la modale d'édition ne le recalculait **jamais** ; et surtout, dans le **formulaire public**, il est à la fois `readonly`, `publicIntake` et `required` dans deux questionnaires — le client voyait une case grisée, vide, marquée obligatoire, qu'il ne pouvait ni remplir ni faire remplir. Troisième moteur de rendu, troisième oubli. Corrigé en sortant le calcul dans `calculsSociete.js` (`valeurNominaleCalculee`), appliqué par les **trois** écrans, et en verrouillant le champ en modification. Le sens unique suffit : le champ étant `readonly` partout dans le questionnaire, la branche « l'utilisateur a modifié la valeur nominale » ne pouvait plus se déclencher — elle est retirée plutôt que recopiée. La valeur nominale reste saisissable là où elle se décide, sur la **fiche société**. ⚠️ **Mesure qui reste ouverte** : 2 des 18 sociétés du registre se contredisent (Guiges : 50 000 000 ÷ 40 parts, mais 500 000 stockés). La fiche société laisse ses trois champs libres, sans contrôle — le désaccord est **dans le registre**, et c'est là qu'il faut le dire | 2026-12-02 |
| 153 | **Les parts détenues étaient saisies alors que le registre les connaît toutes** (signalé par l'étude le 2026-12-02 sur la copie d'écran d'un bloc d'associés). Mesuré : les **18 sociétés** du registre portent leur nombre de parts, et les **19 associés** le leur — 19 sur 19. « Parts détenues avant cession » était pourtant retapé sur chaque cédant. Ce n'était pas qu'une commodité perdue : `ReglesSocieteService` porte déjà la règle « un cédant ne peut céder plus de parts qu'il n'en détient », mais elle est **inerte** par construction — son commentaire dit qu'on ne compare que si `parts_detenues` existe, « pour ne pas bloquer sur une supposition ». Pré-remplir la valeur qu'on détient **réveille une protection écrite mais dormante**, déjà couverte par `ModificationSocieteTest`. La lecture du registre est déclarée **une fois** (`valeursDuRegistrePour`, appariement par `client_id` puis par nom) et fournie par les deux écrans ; `RepeatableGroup` ne retient que les clés que son bloc déclare et n'apprend ni le nom du champ ni son sens — même doctrine que `lib/piecesRequises.js`. Une valeur déjà saisie n'est écrasée qu'au **remplacement** de la personne, comme l'identité (décision #151). ⚠️ **Ce n'est pas un défaut au sens de la décision #108** : le clerc vient de rattacher quelqu'un, c'est son geste qui produit la valeur — on ne pose rien en ouvrant un instantané | 2026-12-02 |
| 154 | **Deux « branchements manquants » qui n'en étaient pas** (recensement du 2026-12-02). Le recensement classait `defaut`/`defautDepuis` et la reprise de la répartition depuis le registre parmi les défauts « sans arbitrage », au motif qu'ils n'existent que dans l'assistant de création. Lecture faite, les deux sont **délibérés** : la décision #108 interdit de poser une valeur par défaut en ouvrant un **instantané** — « cocher d'office une case que la personne avait laissée vide, et l'acte changerait sans que personne l'ait décidé » —, et la modale de modification ne peut de toute façon pas rattacher de société, geste auquel la reprise de répartition est attachée. Le recensement a été **corrigé** plutôt que suivi. C'est le pendant de la règle « mesurer, pas supposer » : un recensement qui se trompe fait défaire des décisions prises, ce qui est pire que l'absence de recensement | 2026-12-02 |
| 155 | **Verrouiller la valeur nominale aurait masqué un désaccord au lieu de le dire** (suite directe de la décision #152, le 2026-12-02). En mesurant avant de verrouiller, on a trouvé que **2 des 18 sociétés** du registre se contredisent : « Guiges » porte 50 000 000 de capital, 40 parts et 500 000 de valeur nominale — le quotient vaut 1 250 000 ; « AlTech », 75 000 000 pour 110 parts, soit 681 818,18, qui ne tombe pas juste. Or depuis #152 le questionnaire **recalcule** la valeur nominale et ne la laisse plus saisir, et la page de fiche affichait déjà le quotient recalculé par `EtatSocieteService` : la colonne stockée pouvait donc contredire son propre capital **sans que rien ne le dise nulle part**. Corrigé par un **constat**, pas une correction : `desaccordValeurNominale()` (même module, même division) distingue deux désaccords de nature différente — `quotient`, la division tombe juste mais la fiche porte autre chose, et le calcul propose lequel des trois reprendre ; `indivisible`, la division ne tombe pas juste et aucune valeur nominale entière ne peut satisfaire les deux autres, donc c'est le capital ou le nombre de parts qu'il faut revoir. ⚠️ **Rien n'est corrigé d'office** : une fiche est une référence que l'étude tient à jour, décider lequel des trois chiffres fait foi lui appartient, et l'écrire en silence réécrirait des fiches existantes (même doctrine que #151). Rien n'est bloqué non plus — une fiche doit pouvoir enregistrer la situation réelle, fût-elle bancale, comme une pièce d'identité expirée. ⚠️ **Mesure qui a déplacé la correction** : `ModalNouvelleSociete`, la modale d'édition de fiche, n'est **rendue nulle part** — les sociétés naissent de leurs dossiers de constitution. Le constat y est posé pour le jour où elle sera branchée, mais il vit surtout sur `Pages/Societes/Fiche.jsx`, la seule page que l'étude ouvre réellement. Vérifié à l'écran sur les deux sociétés fautives et sur une troisième, cohérente, qui n'affiche rien | 2026-12-02 |
| 156 | **Les sommes d'un bloc répétable doivent tomber juste** (famille D du recensement, demandée par l'étude le 2026-12-03). C'est le cas de la copie d'écran d'origine : deux associés à 100 parts chacun pour un capital divisé en 100 parts, et **rien ne le disait**. Le mécanisme existait pourtant — `PLAFONDS`, posé le 2026-11-16, déclaré en PHP et recopié en JS, verrouillé par un test de parité — et ne servait qu'**une seule fois**. Quatre sommes le rejoignent (`SOMMES`) : les parts des associés et les actions des actionnaires totalisent celles de la société, les souscriptions totalisent les parts nouvelles, et les parts acquises égalent les parts cédées — d'où un `total` qui désigne soit un champ, soit **un autre bloc**. Le message porte les deux nombres (« 200 au lieu de 100 ») : dire que ça ne tombe pas juste sans dire de combien oblige à tout recompter à la main. ⚠️ **Rendu bloquant après mesure, pas avant** : un refus rétroactif enferme l'étude hors de ses propres dossiers. Sur les questionnaires existants, la répartition tombe juste 2 fois sur 2, la cession et les actions n'ont aucun cas, et les souscriptions portent **2 écarts sur 3** — dont un seul dossier encore modifiable, et son écart est une vraie erreur de calcul (50 parts souscrites pour 100 créées). Les deux appelants du service sont des enregistrements délibérés ; la reprojection d'une fiche n'y passe pas et ne peut donc pas échouer sur un dossier tiers. ⚠️ **Une saisie en cours n'est pas une erreur** : la somme ne se compare que si les deux termes existent, et zéro ne vaut pas « rien n'est réparti ». ⚠️ **Défaut trouvé en posant le blocant** : un bloc répétable est rendu par `rendreRepeatable` et ne portait **aucun `id`**. L'ancre du blocant ne désignait donc rien et `allerAuBlocant()` renonçait en silence — le même défaut que la décision #148, à un autre endroit. L'identifiant est posé par **`ChampQuestionnaire`**, et non par les deux écrans : un `field.type ===` dans un écran est précisément ce que `PariteRenduQuestionnaireTest` interdit, et il a refusé la première version — le garde-fou a servi le jour même où il pouvait servir. Vérifié à l'écran : le blocant s'affiche, nomme ses deux nombres, et « Aller » défile jusqu'au bloc avec son halo. La fonction `blocantsDates()` est renommée `blocantsCoherence()` : elle ne portait déjà plus que des dates depuis les plafonds | 2026-12-03 |
| 157 | **Le nombre de parts d'une opération est proposé au pair, et le prix réellement pratiqué devient visible** (famille C du recensement, 2026-12-03). « Nombre de parts nouvelles » et « parts annulées » étaient saisis librement **à côté des deux chiffres qui les déterminent** — le montant de l'opération et la valeur nominale — et rien ne confrontait les trois : ils partaient tels quels dans le procès-verbal, les statuts mis à jour et la DNSV. ⚠️ **Proposé, pas verrouillé, et la mesure explique pourquoi.** Une émission au-dessus du pair (prime d'émission) est légitime ; verrouiller le quotient la rendrait impossible à saisir. Mesuré sur les cinq augmentations du registre : **3 ne tombent pas au pair**, dont une à un prix **inférieur** à la valeur nominale (5 000 000 pour 100 parts de 300 000), ce qu'aucune prime n'explique. La donnée ne dit donc pas si l'étude pratique la prime ou si ces dossiers sont fautifs, et « une contrainte inventée est pire qu'une contrainte absente ». D'où deux gestes complémentaires : `propositionsDeParts()` propose le calcul au pair — **à la création seulement** (décision #108), jamais par-dessus une valeur posée, et **jamais quand la division ne tombe pas juste**, un nombre de parts étant entier — et `PrixUnitaire` affiche sous le champ le prix unitaire réel : « au pair : 300 000 GNF la part », « 600 000 GNF la part, soit 2 fois la valeur nominale (prime d'émission) », ou, en ton d'alerte, « 200 000 GNF la part, en dessous de la valeur nominale — une part ne s'émet pas sous sa valeur nominale ». Les trois états vérifiés à l'écran. La troisième valeur de la famille, `montant_souscrit`, n'est pas calculée ligne à ligne mais **contrôlée en somme** (5e entrée de `SOMMES`) : les montants souscrits totalisent le montant de l'augmentation — 1 écart sur 3 mesuré, dans un dossier déjà en Formalités dont le questionnaire n'est plus modifiable | 2026-12-03 |
| 158 | **Trois orthographes pour deux banques, et une mainlevée qui n'existe pas** (familles B2 et E1 du recensement, mesurées le 2026-12-03). Les trois dossiers qui nomment une banque de dépôt en portent **trois orthographes** — « Ecobank », « Ecobank SA », « Ecobank Guinée SA » — et cela part tel quel dans la DNSV ; même défaut que les quatre orthographes pour deux régimes matrimoniaux. Corrigé par une **`datalist`** (`BANQUES`, déclarée une fois, servie aux trois champs qui nomment une banque) et **non** par une fiche rattachée : le recensement proposait un `clientRole`, mais le modèle `Banque` compte **zéro enregistrement** et le répertoire **aucune personne morale** — faire de la banque une fiche supposerait un registre qui n'existe pas, et poser un `clientRole` sur ce champ ferait basculer toute la section « Augmentation de capital » en section de client, ce qu'elle n'est pas. Une liste ouverte normalise l'orthographe courante sans interdire une banque absente. ⚠️ **E1 n'a pas été construit, et c'est la mesure qui l'a décidé** : reprendre les 15 champs d'une hypothèque pour sa mainlevée supposait un volume qui n'existe pas — **0 dossier HYP-MAI** au registre, pour 1 HYP-CON. Bâtir un geste pour un cas qui ne s'est jamais produit, c'est inventer un besoin ; à reprendre le jour où l'étude en reçoit | 2026-12-03 |
| 159 | **Les deux sociétés incohérentes du registre, corrigées — et ce que la mesure a déplacé** (arbitré par l'étude le 2026-12-03, à la suite de la décision #155). Le constat posé sur la fiche désignait deux sociétés dont capital, parts et valeur nominale se contredisaient. ⚠️ **La mesure a changé la nature de la tâche** : ces chiffres ne sont pas une faute de frappe au registre, ils viennent d'**actes déjà produits et déposés** — statuts, DNSV et RCCM de SOC-2026-0004 (Formalités) pour Guiges, décision d'assemblée et statuts mis à jour de SOC-2026-0023 (Expédition) pour AlTech. Corriger le registre sans le dire le mettrait en désaccord avec des documents délivrés : la question a donc été posée à l'étude plutôt que tranchée. Ses réponses : pour **Guiges**, le capital (50 000 000) et la valeur nominale (500 000) font foi — 40 parts était le chiffre faux, il en faut **100** ; pour **AlTech**, l'augmentation de 25 000 000 avait **sous-compté les parts émises** — 50 parts nouvelles et non 10, d'où **150** au lieu de 110. Les deux associés détenant la totalité des parts, leur ligne a suivi. Résultat : **0 société incohérente sur 18**, et les parts réparties égales aux parts statutaires. ⚠️ **Seule la fiche a été touchée** : les questionnaires sont des instantanés qui alimentent des actes déjà produits, ils ne se réécrivent pas — vérifié, aucun acte ni questionnaire n'a bougé. La correction est tracée dans le journal **immuable** de la société (`operations: ['correction_registre']`, avec état avant et après), comme la radiation le fait déjà sans dossier rattaché. ⚠️ **Ce qui reste à l'étude** : les actes déposés portent toujours les anciens chiffres — un acte rectificatif relève d'elle, pas du registre. Et une lecture utile pour la décision #157 : en tranchant qu'une augmentation à cinq fois le pair était une **erreur de comptage** et non une prime d'émission, l'étude a donné un indice — pas une règle générale, elle n'a statué que sur ce cas | 2026-12-03 |
| 160 | **Une ligne dont le montant n'est pas encore connu reste sur la note** (signalé par l'étude le 2026-12-08, sur SOC-2026-0005). La formalité « Droits d'enregistrement des Statuts et de la DNSV » s'affichait avec ses trois pièces et sa quittance, mais la ligne avait **entièrement disparu** de la note de frais. La cause : une garde de `FacturationService` écartait toute ligne calculée à zéro, et ce barème ne porte aucun tarif — ce qui est voulu, les Impôts liquident le montant, connu au seul retour, qui établit alors une note complémentaire (décision du 2026-11-23). La ligne reste désormais, à zéro : le client voit que le poste existe et qu'il sera facturé à part. ⚠️ **La mention « montant à confirmer » n'a pas été réemployée**, et c'est le point : elle dit que *l'étude* n'a pas de tarif pour cette ligne, une incertitude de l'étude ; ici le montant est parfaitement déterminé, simplement pas encore connu. Les écrire pareil aurait menti au client sur la nature de l'incertitude. La règle se lit sur une déclaration qui existait déjà (`donnees_au_retour` contient `montant_droits`) et vit à un seul endroit, `Bareme::montantConnuAuRetour()`. ⚠️ **Second silence, trouvé en chemin** : enregistrer un retour **sans** montant rendait une chaîne vide, donc aucun message — le clerc ne pouvait pas savoir si la complémentaire avait été établie. Il le dit maintenant | 2026-12-08 |
| 161 | **Recalculer une note, et ce que la reconstruction ne doit pas emporter** (demandé par l'étude le 2026-12-08, à la suite de la décision #160). La note n'était établie qu'à la **création** du dossier : un barème corrigé ensuite ne pouvait plus l'atteindre, et la ligne qui venait d'être rétablie ne pouvait revenir sur une note existante que par une ressaisie à la main. Un bouton « Recalculer » la reconstruit depuis les barèmes. ⚠️ **Le geste est destructeur par construction** — `genererFacture()` supprime la principale et la refait — et c'est ce qui a fait trouver un défaut latent : les **remises** et l'**en-tête** étaient déjà repris, mais les lignes **saisies à la main** n'ont aucun barème pour les recréer et disparaissaient. Sans conséquence tant que rien n'offrait de régénérer ; le bouton le met à portée de clic, et c'est lui qui rend la perte possible. Elles sont donc relevées avant la suppression et replacées après, pour la même raison que les remises : quelqu'un les a voulues. ⚠️ **Ce que le geste refuse**, et le service le disait déjà : une note **émise** (elle porte un numéro légal, la refaire trouerait le registre) et une note **payée**. Le bouton n'est offert que sur une proforma ; le refus pour paiement, lui, remonte en message — on dit pourquoi, on ne ferme pas la porte sans écriteau. Les notes complémentaires ne sont pas touchées : elles naissent d'un retour de formalité, pas des barèmes. ⚠️ À ne pas confondre avec le retrait de la **régénération d'actes** (2026-11-16, retour R10) : là, régénérer écrasait une correction faite à la main et rien ne la reprenait. Ici la reconstruction les conserve toutes, et c'est ce qui rend le geste admissible. Vérifié à l'écran : ligne manuelle conservée, total inchangé, et la ligne des droits enfin présente | 2026-12-08 |
| 162 | **Les timbres et les rôles se comptent à la page, et la page se compte sur un PDF** (demandé par l'étude le 2026-12-08 : « le 52, c'est le nombre de pages du statut plus la DNSV »). La quantité était tapée à la main dans l'en-tête de la note. Le dépôt savait déjà que le compte manquait : le générateur pose `${acte.nb_pages}` et le laisse **vide**, avec le commentaire « ne peut être déterminé qu'après génération ». ⚠️ **Mesure qui a décidé de la méthode** : le nombre de pages ne se lit **pas** dans le `.docx`. PhpWord recopie `docProps/app.xml` du gabarit sans le recalculer — l'acte rempli de SOC-2026-0005 annonçait 8 pages, 3 118 mots et 17 152 caractères, soit les chiffres **exacts de son modèle, au caractère près** ; d'autres actes portaient 9 pages et 1 029 mots, ceux d'une version antérieure du gabarit. Lire cette propriété aurait donné un nombre constant et faux, qui aurait eu l'air juste — pire que pas de nombre. On convertit donc en PDF, où la pagination est arrêtée, et on compte avec `FPDI`, **déjà au projet** : vérifié sur un acte réel, 8 pages selon le traitement de texte, 8 selon le comptage. Le total est porté sur la note à l'entrée en Édition, juste après la génération des actes, par `definirPages()` qui recalcule déjà les lignes à la page ; le champ reste **modifiable** et le journal dit d'où vient le nombre, acte par acte. ⚠️ **Trois refus délibérés**, parce qu'un chiffre faux d'allure crédible est pire que pas de chiffre : sans convertisseur, **aucun** nombre (la saisie à la main reste) ; si un seul acte ne se compte pas, rien n'est proposé plutôt qu'un total amputé ; une note émise ou payée n'est jamais touchée. ⚠️ **Ce qui reste à confirmer par l'étude** : la liste des actes timbrés (`CATEGORIES_TIMBREES`, marquée `a_verifier`). Elle tient ce que l'étude a dit pour une **constitution**, plus — par analogie et sans confirmation — les statuts mis à jour et le procès-verbal d'une modification, pour qu'une modification ne compte pas zéro page. ⚠️ **Et la conversion elle-même n'est pas vérifiée ici** : LibreOffice est absent de la machine de développement, le comptage a été éprouvé via un PDF produit autrement. La commande est configurable (`CONVERTISSEUR_PDF`) | 2026-12-08 |
| 163 | **Une insertion au JORG rangée comme un statut** (trouvé en construisant la décision #162, le 2026-12-08). Un document recopie à sa génération le `type_document` de son gabarit. Celui de l'insertion au JORG est passé de `acte_principal` à `insertion` le 2026-12-02, mais les documents déjà produits gardent l'ancienne valeur — rien ne les relit. Sans conséquence jusqu'au comptage des pages timbrées, qui sélectionne les actes par leur catégorie : il aurait compté l'insertion parmi les statuts, soit **trois actes au lieu de deux** sur SOC-2026-0005, le dossier même que l'étude regardait. Migration idempotente, **à portée étroite** : 4 documents mesurés, et aucun autre réalignement général — `document_fichiers` ne porte pas de `modele_acte_id`, l'appariement ne peut se faire que par le nom, et reclasser à l'aveugle des documents dont personne n'a constaté le défaut serait pire que le défaut | 2026-12-08 |
| 164 | **Les statuts ont enfin un type à eux** (demandé par l'étude le 2026-12-08 : « on a DNSV, on a RCCM, mais il n'y a pas de type document statut »). Ils étaient rangés sous `acte_principal`, qui couvre aussi un acte de vente, un bail, une procuration et un procès-verbal de dissolution : **on ne pouvait pas désigner « le statut » sans désigner tout le reste**. C'est ce qui rendait inapplicable la règle que l'étude avait donnée pour les timbres et les rôles — « compter le nombre de pages du statut et le nombre de pages de la DNSV, faire la somme », puis multiplier par 3 000 ou 5 000 selon la ligne. Le type `statuts` rejoint donc le vocabulaire, **déclaré une seule fois** (`HasTypeDocumentLabel::TYPES_DOCUMENT`) d'où découlent la règle de validation et la liste déroulante ; `statuts_maj` lui répond pour la modification. Le comptage s'appuie désormais sur `statuts + statuts_maj + dnsv`, et non plus sur une analogie marquée `a_verifier`. ⚠️ **Vérifié avant de déplacer quoi que ce soit** : hors `SOC-MOD`, aucune procédure n'impose de rôle attendu — `rolePourProcedure()` retient le rôle principal du gabarit. Changer `type_document` ne pouvait donc pas empêcher la génération des statuts. Mesuré aussi : les **6** gabarits concernés sont ceux dont le nom commence par « Statuts » ; les autres `acte_principal` sont des PV, des procurations et des ventes, et ne bougent pas. ⚠️ **Trois endroits portent ce vocabulaire** et la migration les tient ensemble : `modeles_actes.type_document`, `modele_acte_roles` et `document_fichiers.categorie` — un document recopie la catégorie de son gabarit à la génération, et rien ne la relit ensuite. 15 documents rangés ; les 3 qui restent en `acte_principal` sont un bail et deux PV. ⚠️ **`Societe` cherche désormais ses statuts constitutifs sous `statuts` *ou* `acte_principal`** : une société constituée avant ce jour doit continuer à les retrouver, même si la migration n'a pas tourné. ⚠️ À noter, sans que ce soit une collision : `statuts` existait déjà comme **pièce déposée** (`Societe::PIECES_CONSTITUTIVES`), pour les sociétés qu'un autre office a constituées. Les deux ne se mélangent pas — l'une est portée par la société, l'autre par le dossier — et désignent bien la même chose | 2026-12-08 |
| 165 | **La frise n'est pas un défaut du document : c'est le navigateur qui ne sait pas la lire** (signalé par l'étude le 2026-12-09, copies d'écran à l'appui — « sur la première image c'est les motifs que je veux », et sur l'aperçu, des carrés vides). Mesuré dans le gabarit des statuts : **146 runs en Wingdings**, un seul caractère — `U+F09D` répété **76 fois**. Wingdings n'existe pas dans un navigateur, et la police est propriétaire : elle ne se redistribue pas, donc aucun webfont ne la rendra. ⚠️ **Le masquage posé en novembre répondait à la mauvaise question** : on avait compris que l'étude voulait faire disparaître ces carrés, alors qu'elle voulait **voir sa frise** — c'est son papier à en-tête. L'aperçu sert donc désormais l'acte **converti en PDF**, par le convertisseur déjà installé pour compter les pages (décision #162) : il rend le document tel que le traitement de texte le rend — frise, polices, sauts de page. ⚠️ **Aucune URL de plus à tenir d'accord** : un document est sérialisé à **quatre** endroits (`DossierController`, `CourrierController`, `RevisionController`, `InventaireClotureService`) et un drapeau de plus y aurait divergé au premier ajout, comme l'ont fait les trois moteurs de rendu du questionnaire. C'est la route d'aperçu **existante** qui décide, et l'écran lit le `Content-Type` de la réponse pour choisir sa visionneuse. ⚠️ **Le repli est total** : sans convertisseur, la réponse reste le `.docx`, docx-preview reprend la main et le masquage des dingbats redevient utile — une frise en carrés vaut mieux qu'un écran vide. ⚠️ **La conversion ne vit plus qu'à un endroit** (`ConvertisseurPdf`, extrait de `CompteurPagesActes`) : deux copies auraient divergé sur le profil jetable `-env:UserInstallation`, sans lequel LibreOffice échoue sous l'utilisateur du serveur web — une panne invisible depuis un terminal, où tout marche. Et le comptage, qui convertit **déjà** l'acte à l'entrée en Édition, dépose son PDF au cache d'aperçu au lieu de le jeter : la première ouverture est immédiate, pour une conversion déjà payée. Cache indexé par **version** — une version ne change plus une fois produite, donc rien à invalider | 2026-12-09 |
| 166 | **Chaque forme a son insertion, et l'écran Modèles ne défait plus ce qu'il ne touche pas** (session 0 du plan SAS/SASU, `docs/kit-modeles/09`, 2026-12-10). Le 2026-12-02, depuis l'écran Modèles, l'insertion SARL avait été renommée « Insertion au JORG », son fichier remplacé par `INSERTION_SARLU_balises.docx` — le balisage **de juillet** — et rattachée à huit procédures : toute SAS, SASU, SA, SNC ou GIE recevait une insertion écrivant « FORME : … Unipersonnelle « S.A.R.L.U » » et « GERANCE : Monsieur … gérant », et une dissolution en recevait deux. L'étude a choisi **une insertion par forme** : la ligne générique redevient « Insertion au JORG SARL », « Insertion au JORG SARLU » est recréée, les deux insertions déjà produites (SOC-2026-0005, SOC-2026-0029) prennent le nom de leur gabarit — leur contenu n'est pas touché — et SAS, SASU, SA, SNC, GIE n'ont **plus** d'insertion jusqu'à la leur : mieux vaut l'acte manquant que le mauvais (migration `rendre_son_insertion_a_chaque_forme`, **bruyante** sur fichier absent, là où celle du 2026-11-20 sautait en silence). Les **pages de garde de constitution** supprimées le même jour l'ont été **volontairement** (confirmé le 2026-12-10) : retirées du seeder, qui les aurait recréées au prochain semis. Trois défauts de l'écran trouvés en remontant la séance : (1) **l'interrupteur Actif/Inactif détachait le gabarit de toutes ses procédures** — `update()` réécrivait les rattachements même absents de la requête, donc à vide ; même garde `null` que `ModeleCourrierController`, qui l'avait déjà ; (2) remplacer le fichier d'un gabarit **supprimait un fichier partagé** par un duplicata (« Dupliquer » recopie le chemin) ; (3) rien n'empêchait de rattacher un gabarit de SARLU à une SAS — `ModeleActe::rattachementsEtrangers()` le refuse désormais, en lisant le **nom et le fichier** (le nom « Insertion au JORG » ne désignait plus aucune forme, le fichier si), et `NormalisationActesSocieteTest` applique la même règle au seeder au lieu d'en tenir une copie. Désactiver reste toujours permis. ⚠️ **Laissés en l'état, signalés** : le courrier « Transmission certificat authentique société » écrit lui aussi « Unipersonnelle » en dur pour huit procédures (il faut une balise de forme dérivée, session 2) ; « Procès-verbal de l'assemblée » (#75), actif mais rattaché à rien depuis le 2026-12-02, sur le fichier du dossier réel DEVKI MINING — détachement peut-être voulu, à confirmer. L'ancien fichier `insertion-sarlu-balises.docx`, orphelin, est archivé dans `modeles-archives/2026-12-10/` — `BalisesGabaritsActifsTest`, qui le signalait, repasse. `ModelesParFormeTest`, 9 tests. **Suite complète : 10 échecs, tous antérieurs** (rejoués à l'identique sur `HEAD` : mots de passe, inscription, brouillon, clôture, étapes, notifications, facture) | 2026-12-10 |
| 167 | **La facture remise au client ne porte que des chiffres** (2026-12-10). L'écran marque deux choses sur une ligne dont le montant est nul : « montant à confirmer » (aucune note de frais de l'étude ne donne ce tarif) et « montant connu au retour — facturé à part » (les Impôts le liquident). Ces pastilles disent à l'étude **où elle en est dans son propre travail** : elles restent à l'écran. Un montant non encore liquidé s'imprime donc « 0 », et le complément part sur une note complémentaire. La décision est contre-intuitive — voyant « 0 » sur une ligne de droits d'enregistrement, on aura un jour la bonne intention d'expliquer ce zéro au client — aussi `PariteRenduFactureTest` l'applique-t-il plutôt que de la commenter. Dans la même passe, le gabarit a cessé de remplacer tout montant unitaire nul par « à déterminer » : il confondait un tarif que personne n'a donné avec un zéro que l'étude a **saisi** (`montant_fixe = 0.00` sur les droits d'enregistrement des statuts), et il était le seul des trois rendus à le faire — l'écran et le .docx impriment le nombre. L'étude en avait conclu que sa facture n'était pas à jour. | 2026-12-10 |
| 168 | **Un représentant se désigne, il ne se tape pas** (2026-12-10). Le sous-espace `repr_*` porte seize champs d'identité du mandataire. Ils s'affichaient en saisie libre tant qu'aucune fiche n'était désignée : l'étude les remplissait à la main, choisissait ensuite la fiche dans le sélecteur placé juste en dessous, et **tout ce qui venait d'être tapé était écrasé** par la projection. Le CLAUDE.md portait déjà la règle — « le sous-espace `repr_*` doit rester masqué en saisie, sinon il est tapé puis écrasé » — mais le code ne masquait qu'une fois la fiche liée, c'est-à-dire après le mal. La condition était par ailleurs **écrite quatre fois à l'identique** (`Create.jsx`, modale de `Show.jsx`, `RepeatableGroup`, `blocantsEtape`) : elle vit désormais dans `identiteMasquee()`, seule, et les quatre l'appellent. Restent saisissables les champs du **titre** — forme et date de la procuration, autorité, qualité, décision — qui ne décrivent pas une personne. Deux effets de bord traités dans la même passe : le blocant disait « Absent de la fiche liée » pour un mandataire qu'aucune fiche ne désignait, et renvoyait vers la fiche du **représenté**. Contrôle O de `tools/verifier-sections-questionnaire.mjs` : 9 blocs, 384 champs d'identité masqués, titres préservés — vérifié en exécutant la vraie fonction sur le vrai schéma, dans les deux formes (ligne de bloc et section scalaire) et pour les trois motifs. | 2026-12-10 |
| 169 | **Un sélecteur a deux chemins, et une règle doit couvrir les deux** (2026-12-10). Une personne pouvait être désignée comme son propre mandataire : le filtre `personnesPouvantRepresenter()` ne portait que sur les raccourcis « Déjà dans ce dossier », tandis que la **recherche au répertoire** — le second chemin du même sélecteur — proposait tout le monde. Les trois écrans appelaient pourtant ce filtre consciencieusement : la règle était juste, posée au mauvais endroit. L'exclusion vit désormais dans `ClientPicker`, où les deux chemins se rejoignent, sous forme de **liste d'interdits avec leur raison** — les fiches concernées sont montrées et désactivées plutôt que masquées, une fiche cherchée qui n'apparaît pas ressemblant à une panne du répertoire. La demi-règle est **supprimée** et non laissée à côté : qui l'appellerait croirait le cas traité. Côté serveur, `StoreDossierRequest` refusait déjà l'auto-représentation, mais **par clé locale** : le mandataire étant une partie à part entière, deux clés distinctes pouvaient pointer la même fiche, et l'acte sortait avec « M. X, représenté par M. X ». La comparaison porte maintenant aussi sur `client_id` (jamais sur le nom : deux homonymes existent). Dans la même passe, **détacher une fiche rend ses pièces** : la remplacer les purgeait, la détacher les laissait cochées et rattachées à personne — quatre chemins de détachement, tous corrigés (ligne de bloc, son représentant, et la section scalaire dans chacun des deux écrans). `DesignationEtDetachementTest` et `RepresentationPayloadTest` tiennent les deux. | 2026-12-10 |
| 170 | **Un modèle d'acte absent se dit** (2026-12-10). Quand le fichier d'un modèle manquait sur le disque, le générateur produisait un document de remplacement **sans aucune trace** : nommé comme l'acte, rangé avec les actes, et ne contenant qu'une ligne en italique suivie des valeurs du questionnaire. Rien ne distinguait un acte d'un faux acte avant de l'ouvrir. L'asymétrie trahissait l'oubli — le repli voisin, « gabarit illisible », journalise depuis toujours : deux causes différentes, une seule conséquence, et c'est la conséquence que l'étude subit. Mesuré avant correction : **30 des 67 modèles** enregistrés n'avaient pas leur fichier sur le disque de l'installation de développement ; générer une SA y produisait six documents de remplacement en silence. On journalise plutôt qu'on ne lève : l'entrée en Édition produit **tous** les actes du dossier, et interrompre la série priverait l'étude des autres — même raison que pour le repli voisin. La trace nomme le modèle attendu et dit quoi faire. `ModeleIntrouvableBruyantTest` tient la **paire**, par l'effet et non par la source : le journal est ce que l'étude consulte. Un troisième cas y est tenu aussi — une génération normale ne journalise rien, sans quoi le bruit cesserait d'être un signal. | 2026-12-10 |
| 169 | **Les dirigeants d'une SAS / SASU : un bloc, une fonction par ligne** (session 1 du plan `docs/kit-modeles/09`, choix de l'étude le 2026-12-10). Le président d'une SAS était une série de champs plats (`soc.president_nom`, `_ne_a`, `_adresse`, `_piece_numero`) — ni quartier ni commune séparés, ni dates de pièce, ni fiche liable — et le Directeur Général un simple texte (`soc.dg_nom`) ; en SASU, une case dévoilait quatre de ces champs. Or les actes de l'étude (SAPHIR 360, SAMEN WERK) nomment Président **et** Directeur Général avec l'état civil complet, une déclaration sur l'honneur et une ligne de RCCM chacun. Désormais un bloc répétable **`dirigeants`** (`clientRole: 'dirigeant'`) : `fonction` (Président, Directeur Général, Directeur Général Adjoint — `FONCTIONS_DIRIGEANT`, miroir de `Partie::FONCTIONS_DIRIGEANT`), l'identité complète du gérant, et `mandat_annees` (vide = « jusqu'à décision contraire »). Un bloc unique plutôt que deux sections : il colle au RCCM et aux déclarations, et le DGA y est simplement facultatif. **Un et un seul Président** : le minimum est une obligation de saisie, déclarée sur le bloc (`exige`, SAS seulement) et vérifiée par `blocantsEtape` ; le plafond est compté aussi au serveur (`EFFECTIFS`, miroir JS/PHP verrouillé comme `SOMMES`). **SASU** : sans ligne « Président », l'associé unique préside — le libellé du bloc le dit, et `ActesGeneratorService::dirigeantsDerives()` compose sa ligne depuis la section `pp` (hors mandataire). Le même code **lit l'ancien format** sans le réécrire (instantané) — l'adresse d'un seul tenant n'est pas découpée en quartier et commune, ce serait deviner. Le rôle `dirigeant` produit les pièces du gérant (le questionnaire SAS de l'étude réclame les mêmes « pour les dirigeants ») ; la fiche société retient la ligne **Président** comme dirigeant (`Societe::presidentParmi()`), jamais un DG, et une SASU sans Président saisi retombe sur son associé unique ; le rôle compte parmi les clients principaux d'un dossier. SAS et SASU disent **actions** : libellés seuls (`enActions()`), les clés `soc.nombre_parts` / `parts_chiffres` restent. Trouvé en mesurant : la **fiche de recueil** générique, que le client signe pour une SAS, écartait tout bloc répétable — ni associés ni, avec ce changement, président : elle rend désormais une rubrique par ligne. Données de démonstration (SOC-2026-0003, issu du seeder) passées au bloc. ⚠️ **Non traité** : un Président **personne morale** (admis par les statuts, aucune rédaction fournie), et les sous-blocs Président / DG que les statuts liront — session 2. `DirigeantsSasTest`, 12 tests ; `verifier-sections-questionnaire` : 14 contrôles verts, 15 blocs. **Suite complète : 1 038 tests, 11 échecs — les mêmes, nom pour nom, que sur `HEAD` (981d27f)** | 2026-12-10 |
| 170 | **Ce que les statuts d'une SAS lisent dans le bloc des dirigeants, et un bloc vide qui disparaît enfin** (session 2 du plan `docs/kit-modeles/09`, 2026-12-10). Le bloc `dirigeants` (#169) est saisi d'un tenant ; les statuts nomment le Président et le Directeur Général dans deux articles. `VariantesRedaction::dirigeantsParFonction()` en dérive trois blocs — `president`, `directeurs_generaux`, `directeurs_generaux_adjoints` — rangés par fonction et renumérotés (« 1°) » se compte dans l'article). Chaque ligne de dirigeant gagne `fonction_accordee` (« Présidente » pour une femme, comme l'insertion et le RCCM de SAPHIR 360 ; ⚠️ **seul le Président s'accorde** — aucun acte fourni n'écrit « Directrice Générale », et une civilité inconnue ne donne aucun accord) et `mandat_texte` (« pour une durée de cinq (05) ans », « jusqu'à décision contraire des associés », « jusqu'à la décision contraire de l'associé unique » — les trois rédactions relevées). Les actions se numérotent avec le point de milliers (« de 2.501 à 5.000 ») : la numérotation sortait « 2501 », jamais vu jusque-là parce qu'aucune SARL ne dépassait mille parts. `soc.forme_libelle` (`FormeSociete::libelleLong()`, `match` exhaustif) écrit la forme en toutes lettres d'après le type d'acte, ou `soc.forme` en modification — et le courrier « Transmission certificat authentique société », qui écrivait « Unipersonnelle » en dur pour huit procédures, l'emploie désormais (migration `rendre_sa_forme_au_courrier_de_transmission`, original archivé, **refus** si le texte était découpé par Word plutôt qu'une correction à moitié). **Deux défauts du moteur trouvés en chemin** : (1) un **bloc vide** n'était pas retiré — marqueurs et balises sortaient en clair, contrairement à ce qu'affirmait le kit (`05`) ; il disparaît désormais (zéro copie, pas `deleteBlock()` dont le motif gourmand peut emporter ce qui précède) — c'est ce qui permet de taire l'article DG d'une SAS qui n'en a pas ; (2) `cloneRow()` de PhpWord cherche la ligne de tableau **en arrière** sans vérifier qu'elle contient la balise : une balise de paragraphe placée après un tableau dupliquait ou supprimait une ligne étrangère. `GabaritWord::estDansUneLigneDeTableau()` garde les deux branches. ⚠️ **Laissés, signalés** : la comparution d'un associé **personne morale** (SAARE SMART : forme, capital, siège, registre, licence, représentant) n'est pas composée — ni le questionnaire ni la fiche ne portent capital et immatriculation détaillée, et une rédaction partielle serait inventée ; question à l'étude en session 4. Le courrier de transmission s'adresse à `${pp.*}`, l'associé unique : pour une SARL ou une SAS, destinataire et salutation sortent vides — à trancher par l'étude. Nombre de pages des actes : pointillés maintenus, il n'est connu qu'après production. `DirigeantsSasTest` porté à 18 tests, dont un sur un vrai fichier Word. **Suite complète : 1 045 tests, les 11 mêmes échecs que sur `HEAD`** | 2026-12-10 |
| 171 | **Les six actes SASU balisés sur un dossier réel, par un outil qui se rejoue** (session 3 du plan `docs/kit-modeles/09`, 2026-12-10). Statuts, attestation de dépôt, déclaration sur l'honneur, DNSV, insertion et RCCM, balisés sur le dossier final SAMEN WERK de l'étude (`docs/ACTES/SASU`), versionnés dans `Documents reçus/Modèles finaux 2026-12/SASU/` et copiés dans `docs/ACTES/SASU_BALISES/` (rangement de `SARLU_BALISES`). Pas de page de garde (#166). Conventions reprises des 14 gabarits SARLU/SARL finaux, et les balises de #169/#170 : `${president}` et `${directeurs_generaux}` pour les articles 13-1 et 13-2 des statuts (l'article DG se tait sans DG), `${dirigeants}` pour une déclaration par dirigeant et une ligne de RCCM par dirigeant, « ADMINISTRATION : … est nommé(e) Président(e) Statutaire … » dans l'insertion. **Corrigés plutôt que recopiés** : « UNIPERSONELLE », « chacune, chacune », « par une personne morale » (l'associé unique de la DNSV est une personne physique → `${soc.souscripteurs}`), « Régistre », « exeption », « trente un », et dans l'insertion un siège (Coléah/Matam) et un président (Mohamed DIALLO) qui contredisaient statuts et RCCM, la rubrique « GERANCE » d'une SASU et « Immeuble FiBank ». **Laissés, signalés à l'étude** : l'article 11 (cessions « libres » puis « également soumis à agrément », « les associés doivent ») et « est seule compétente » — rédaction juridique. L'outil `tools/baliser-word/` (spécifications JSON versionnées, moteur Word par COM) rend le balisage **rejouable et relisible** ; trois pièges trouvés en route y sont tenus : une cible manquée fait échouer (une troisième « Maître Ayelama BAH » dans la DNSV), les **espaces insécables** de l'étude devant « : » et « ; » sont relues puis conservées, et seuls les mots qui changent sont remplacés — remplacer une phrase entière mettait toute une comparution en gras parce que le nom l'était. Contrôles : 168 balises toutes résolvables ; aucune donnée de SAMEN WERK dans le corps, les en-têtes, les pieds ni les métadonnées (celles-ci nomment le personnel de l'étude, comme pour SARLU/SARL) ; `ModelesFinauxSasuTest` génère les six actes (associée unique Présidente + DG, puis sans DG) ; rendu PDF relu — 12 pages de statuts, 2 de déclarations, 1 de RCCM, comme l'original. ⚠️ **Pas encore installés** : la SASU sert toujours l'attestation et la DNSV de juillet jusqu'à la session 5. Suite complète : 1 048 tests, les 11 mêmes échecs antérieurs | 2026-12-10 |
| 172 | **Les six actes SAS balisés sur SAPHIR 360** (session 4 du plan `docs/kit-modeles/09`, 2026-12-10). Statuts, attestation de dépôt, déclaration sur l'honneur, DNSV, insertion et RCCM, balisés par `tools/baliser-word/` (`specs/sas/*.json`) sur le dossier réel SAPHIR 360 — base retenue plutôt que SAARE SMART, dont les clauses sont négociées (droits de vote dérogatoires, préemption prioritaire d'un associé, inaliénabilité de dix ans des minoritaires) : l'étude les reprend à la main en Édition. Versionnés dans `Documents reçus/Modèles finaux 2026-12/SAS/`, copiés dans `docs/ACTES/SAS_BALISES/`. Plusieurs associés : comparution, apports et répartition numérotée des actions sont **trois** blocs `associes` (le moteur les clone tous, #125). Le Président et le DG sont nommés dans les articles 15-1 et 15-2 (`${president}`, `${directeurs_generaux}`), et « la présidente est investie » devient `${president.le} ${president.fonction_accordee} est investi${president.accord}` — d'où la variante **`le`** (« le » / « la »), ajoutée aux accords de toute personne. **Corrigés** : « la somme CINQUANTE » sans « de » (article 7, attestation), « Dix Mille (10.000) de Francs Guinéens Francs Guinéens » (DNSV), « deux mille cinq cent » (rendu par `NombreEnLettres`), un reste de copier-coller dans l'objet du RCCM (« Ingénierie de Projet & Développement : »), le numéro RCCM de l'insertion (« G……… ») aligné sur la SARL, et l'adresse de l'office (« Commune de Lambanyi » dans l'insertion, « Ratoma » partout ailleurs). **Laissés, signalés à l'étude** : article 8, un commissaire aux apports désigné « à la demande du président du conseil d'administration » (organe de SA) ; article 14, « la cessation de ses fonctions de gérant » (organe de SARL) ; l'inaliénabilité de « Trois (03) ans » écrite en dur (clause propre à chaque dossier — à saisir si l'étude le veut) ; le Président personne morale et l'associé personne morale (#170). Insertion : même tournure que la SASU (« ADMINISTRATION : … est nommé(e) … Statutaire de ladite société, [durée] »), une ligne par dirigeant, plutôt que l'en-tête unique de l'original — cohérence des deux formes. Contrôles : 160 balises résolvables ; aucune donnée de SAPHIR 360 ni de SAARE SMART (« BAH » toléré seulement dans le nom de la notaire) ; `ModelesFinauxSasTest` génère les six actes pour deux associés, une Présidente et un DG, puis un Président seul ; rendu PDF relu (16 pages de statuts pour un objet social plus court que l'original de 17, insertion sur 2 pages comme l'original). ⚠️ **Pas encore installés** (session 5). Suite complète : 1 057 tests, les échecs antérieurs seulement ; un échec isolé de `ModelesFinauxSasuTest` au premier passage, pendant qu'une autre session modifiait le dépôt, n'a pas pu être reproduit (seul ou dans la suite) | 2026-12-10 |
| 173 | **SAS et SASU produisent leurs six actes** (session 5, fin du plan `docs/kit-modeles/09`, 2026-12-10). Migration `importer_modeles_finaux_sas_sasu` : les douze gabarits balisés en sessions 3 et 4 (#171, #172) sont copiés de `Documents reçus/Modèles finaux 2026-12/` vers `modeles/societe/`, en version 2.0, actifs, rattachés à leur seule forme ; les insertions SAS et SASU, supprimées le 2026-12-02, sont recréées. Les fichiers de juillet qu'ils remplacent portent le même nom : ils sont **archivés** dans `modeles-archives/2026-12-10/` avant d'être écrasés. Migration **bruyante** sur source manquante ; sans effet sur une base neuve, reconnue à l'absence des types d'acte et non à l'absence de modèles — trois migrations antérieures en créent déjà sur une base vide, et le premier critère aurait fait tourner l'installation en test. Le seeder sème les mêmes fichiers sur une installation neuve. Mesuré après installation : SARLU, SARL, SAS et SASU annoncent chacune **six actes avec gabarit**, et aucun gabarit ne sert une autre forme. Rendu des six actes SAS pour SOC-2026-0003 (dossier de démonstration, saisi à l'ancien format) : aucune balise en clair, 95 champs manquants consignés au journal — ses associés n'ont ni civilité ni adresse détaillée ; ses actes existants ne sont pas touchés (dossier en Certification, et la génération n'écrase jamais un acte présent). `InstallationModelesSasSasuTest` : six rôles annoncés par forme, fichier présent pour chacun, par le seeder comme par la migration (archivage et idempotence compris). ⚠️ **Reste ouvert** — six questions à l'étude, au plan 09 (§8 ter et §8 quinquies) : comparution d'un associé personne morale, destinataire du courrier de transmission, « Directrice Générale », articles 8 et 14 des statuts SAS, durée d'inaliénabilité ; et la SA, dont l'étude n'a fourni aucun acte. Suite complète : 1 060 tests, les échecs antérieurs, plus un échec isolé de `PiecesConstitutivesSocieteTest` (travail d'une autre session, commité pendant le passage) qui passe seul et avec les tests des gabarits | 2026-12-10 |
| 174 | **Les gabarits de constitution sont fidèles à la mise en forme des actes de l'étude — et un vérificateur le prouve** (2026-12-10). L'étude a trouvé la comparution des statuts SARL entièrement en gras, alors que seul « 1°) Monsieur … DIALLO, » l'est dans son acte. **Mesuré** par un vérificateur écrit pour l'occasion, `tools/fidelite/verifier-fidelite.py` : il aligne chaque gabarit sur le document de l'étude dont il est tiré (différence par mots, puis par caractères), et compare à chaque caractère inchangé la mise en forme **effective** (styles résolus : gras, italique, soulignement, police, taille, couleur, exposant, majuscules…), à chaque balise celle de la valeur qu'elle remplace, à chaque paragraphe son alignement, ses retraits, espacements, numérotation et style. **816 écarts sur les 24 gabarits** : ~700 de gras dans les douze SARLU/SARL du 2026-11-20 — leur balisage remplaçait des phrases entières, chaque phrase prenant la forme de son premier caractère — et, dans les SAS/SASU (`tools/baliser-word/`), la dénomination de l'attestation sans son gras. Le vérificateur a trouvé en plus deux défauts que personne n'avait vus : **les associés sortaient collés** (l'étude met une ligne vide entre deux associés ; le bloc ne gardait que le premier, et les deux lignes vides après lui) dans les statuts SARL et SAS et la DNSV SAS, et des **espaces insécables perdues** devant « ; » et « : ». **Correction** : les 24 gabarits sont rebalisés depuis les documents de l'étude par `tools/baliser-word/`, avec le **même texte balisé** — les douze SARLU/SARL par des spécifications tirées de l'ancien gabarit (`proposer-spec.py`, `specs/sarlu|sarl/`), qui ne réécrivent que les mots qui changent ; la ligne vide qui sépare deux répétitions entre dans le bloc (`fin_plus`). Résultat : **zéro écart non justifié** ; 170 écarts de texte ou d'alignement sont voulus et motivés un à un dans `tools/fidelite/ecarts-voulus.json` (variantes d'accord, pointillés, répétitions ramenées à une ligne, réécritures des sessions 3-4 du plan 09), et **13 sont des défauts réels du document produit, marqués « À TRANCHER »** et affichés à part : l'exposant de « 3ème » perdu sous `${office.adresse}` (constante du moteur rendue en texte brut, 11 gabarits) et le gras partiel de « pour une durée de **cinq (05) ans** » perdu sous `${….mandat_texte}` (statuts SAS, 2) — le gabarit seul ne peut pas les corriger. Les statuts SARL générés avec les données de l'acte de l'étude tombent **page pour page** sur l'original (9 pages, mêmes coupures). **Garde-fou** : les références portent des données de clients réels et ne sont pas versionnées ; `FideliteGabaritsSocieteTest` vérifie donc que chaque gabarit est exactement celui jugé fidèle (empreinte de chaque partie XML, `tools/fidelite/empreintes.json`, sans texte), que les copies `docs/ACTES/<FORME>_BALISES/` sont les mêmes fichiers, et que le seeder les installe en 2.1. Retoucher un gabarit le fait échouer jusqu'à ce que `verifier-fidelite.py --empreintes` l'ait de nouveau accepté — ce qu'il refuse tant qu'un écart reste. Installé par la migration `2026_12_10_150000_installer_les_gabarits_de_constitution_fideles` (version 2.1, anciens fichiers dans `modeles-archives/2026-12-10-fidelite/`, bruyante, sans effet sur une base neuve). **Signalé, non traité** (texte, pas mise en forme) : en génération, les montants en lettres sortent en capitales là où l'étude écrit « Cinquante Millions », « cinquante » ; « d'Un Million » devient « de UN MILLION » ; le dernier associé d'une liste finit par « ; » au lieu de « . ». Voir `docs/kit-modeles/09` §10. | 2026-12-10 |
| 175 | **« 3ème » de l'adresse de l'office reprend son exposant** (2026-12-10). L'étude écrit « Nongo, 3ème Etage, Immeuble VISTA BANK » avec « ème » **en exposant** — 12 occurrences sur 12 dans ses actes finaux (SARLU, SARL, SAS, SASU), mesuré par `tools/fidelite/`. Le relevé du 2026-11-30 (`docs/kit-modeles/07`) disait « aucune en exposant » : il lisait le texte, pas la forme, et `setValue('office.adresse', …)` rendait « 3ème » à plat dans **onze** gabarits de constitution — défaut que le gabarit seul ne pouvait corriger, la balise étant une constante du moteur. `GabaritWord::remplacerAvecExposants()` remplace la balise par des **clones de son run** (police, taille, gras du gabarit conservés), seul « ème » recevant `<w:vertAlign w:val="superscript"/>` à sa place dans l'ordre du schéma — même principe que `mettreEnGras()` (#114) ; une occurrence dans un run composite garde le texte sans exposant. Tenu par `FideliteGabaritsSocieteTest::test_l_adresse_de_l_office_garde_son_exposant`, **sur l'acte produit** ; le vérificateur de fidélité déclare la balise dans `MISES_EN_FORME` et n'admet que cette différence. Commentaires et docs fausses corrigés (moteur, `07`, `01`, `dictionnaire_balises.md`). Reste « À TRANCHER » : `${….mandat_texte}` (statuts SAS), dont l'étude ne met en gras que « cinq (05) ans » — corrigé depuis, #176. | 2026-12-10 |
| 176 | **La durée du mandat d'un dirigeant se met en gras comme dans les statuts SAS de l'étude** (2026-12-10). L'étude écrit « pour une durée de **cinq (05) ans** : » dans ses statuts SAS, la durée seule en gras — mais la même valeur en maigre dans son insertion SAS et ses actes SASU (mesuré sur les six occurrences de `docs/ACTES/`). Le gras dépend donc de **l'acte**, pas de la valeur : le moteur ne peut pas le décider. `VariantesRedaction::mandat()` rend désormais deux morceaux, `${….mandat_debut}` (« pour une durée de » / « pour une durée d’ » / « jusqu’à décision contraire… ») et `${….mandat_duree}` (« cinq (05) ans » / « un (01) an » / vide), dont `mandat_texte` reste la concaténation pour les autres actes ; les statuts SAS portent `${….mandat_debut}${….mandat_duree}`, la seconde en gras (spécification `specs/sas/statuts.json`, version 2.2, migration `2026_12_10_160000_installer_les_statuts_sas_a_duree_en_gras`). **Défaut trouvé au rendu, corrigé pour toute balise** : Word supprime l'espace qui borde un `<w:t>` sans `xml:space="preserve"` — « pour une durée de » collait à la durée (« durée decinq »). `GabaritWord` pose désormais `preserve` sur tout texte qui porte une balise : une valeur garde ses espaces de bord. Le vérificateur de fidélité répartit une valeur entre des balises accolées selon ses morceaux de forme. Tenu par `FideliteGabaritsSocieteTest::test_les_statuts_sas_mettent_la_duree_du_mandat_en_gras` sur l'acte produit (Président cinq ans, DG un an : gras, maigre, espace). Plus aucun écart « À TRANCHER ». | 2026-12-10 |
| 177 | **Le questionnaire SA décrit ce que les actes de l'étude nomment, et le moteur en tire la DNS** (sessions 1 et 2 du plan `docs/kit-modeles/10`, 2026-12-11). Mesuré sur PETROSIM (`docs/ACTES/SA/`) : actionnaires réduits à nom/type/actions, administrateurs sans état civil, PCA et DG à plat, ni requérant, ni banque, ni montant versé par souscripteur. 0 dossier SOC-SA en base : refonte **sans repli de lecture**. **Questionnaire** : `actionnaires` garde sa clé et prend le schéma bimodal des associés (représentation comprise) + sigle, capital, RCCM et sa date, qualité du représentant, et `libere_chiffres` ; `administrateurs` = fonction (`FONCTIONS_ADMINISTRATEUR`, PCA exigé, un seul) + identité du gérant, rôle `dirigeant` ; `dirigeants` = DG (exigé) / DGA, rôle **`directeur_general`** — un rôle ne désigne qu'une carte (demandes, formulaire public), nouveau contrôle P de `verifier-sections-questionnaire.mjs` ; section `requerant.*` (dérivée de `GER_FIELDS`, rôle `requerant`, jeu `mandataire`) — **a_verifier**, question 6 : saisi, jamais dérivé du DG ; case `soc.siege_chez_office` (ne change que la rédaction, l'adresse reste saisie pour le registre) ; `soc.banque_depot`. `soc.pca_*`, `soc.dg_*` supprimés. **Pièces** (questionnaire SA de l'étude) : `actionnaire` quitte `ROLES_SANS_PIECES` pour les jeux de l'associé (physique / morale) ; administrateurs et DG prennent le jeu du gérant ; `administrateur` (GIE) inchangé. **Contrôles** JS/PHP : somme des versements = capital libéré (`SOMMES`), libéré ≤ capital (`PLAFONDS`), libéré ≥ ¼ (nouveau `PLANCHERS` — art. 9 des statuts PETROSIM, pas inventé ; le quart **par souscripteur** n'est pas contrôlé), un seul PCA (`EFFECTIFS`). `Societe::gerantActuel()` lit la fonction dans **le bloc de la partie** et retient le PCA ; un dossier SA se nomme par son actionnaire. **Moteur** : `VariantesRedaction::organesSa()` — `actionnaires_morales` puis `actionnaires_physiques` (numérotation continue, sociétés d'abord), `pca`, `organes` (PCA puis DG/DGA, tableau du RCCM Mo) ; `soc.capital_libere_pourcentage(_lettres)` (« cinquante-quatre virgule vingt », « 54,20 »), `soc.capital_a_liberer_chiffres` (absent si tout est libéré), `soc.nombre_souscripteurs(_lettres)`, `soc.siege_texte` (« PROVISOIREMENT A L’ETUDE NOTARIALE… », « ème » en exposant, sans préposition — à trancher au balisage) ; par actionnaire `libere_pourcentage(_lettres)` (deux décimales) et `pourcentage_capital` (« 14,5 ») ; `fonction_accordee` « Présidente du Conseil d'Administration », `fonction_sigle` PCA / DG / DGA ; pas de durée de mandat « des associés » en SA. Corrigé en passant : les `_formate` de bloc (`associes.apport_formate`…), annoncés résolvables, n'étaient jamais remplis. Non tranché : SA à Administrateur Général et à PDG (question 5), administrateur personne morale (question 10). `QuestionnaireSaTest`, `VariantesRedactionTest` (acte SA de bout en bout). |
| 178 | **Les six actes principaux SA balisés sur PETROSIM — et `cloneBlock()` qui échouait en silence sur un long acte** (session 3 du plan `docs/kit-modeles/10`, 2026-12-11). Statuts, DNS, liste notariée des souscripteurs, insertion, RCCM Mo et Mo Bis, par `tools/baliser-word/specs/sa/*.json` sur les conversions Word des actes de l'étude ; gabarits dans `Documents reçus/Modèles finaux 2026-12/SA/` et `docs/ACTES/SA_BALISES/`. **Moteur** : le siège sous trois formes, chacune attestée — `soc.siege_texte` (« ADRESSE DU SIEGE »), `soc.siege_en_tete` (« FIXE PROVISOIREMENT… » / « NONGO, COMMUNE DE … »), `soc.siege_fixe` (« fixé PROVISOIREMENT… » / « fixé à … ») — « BP :2668 » comme ces actes l'écrivent ; `soc.liberation_texte` (« partiellement… » / « à concurrence de la totalité… », DNSV SAS) ; bloc `liberation_surplus` d'une ligne ou vide, qui retire le paragraphe du surplus ; `pca.*` / `dg.*` **à plat** (l'insertion les nomme dans une phrase) à la place du sous-bloc `pca` de #177 ; par actionnaire `sigle_mention`, `souscrit_chiffres`, `designation_capitales` ; `fonction_capitales` et `fonction_sigle_parentheses` (Mo Bis) ; champ facultatif `soc.date_ag_constitutive` (DNS) — **a_verifier**, question 1. **Défaut corrigé** : `TemplateProcessor::cloneBlock()` ouvre son expression sur un `.*` gourmand ; sur les statuts SA (31 pages) il dépassait `pcre.backtrack_limit`, le bloc n'était pas cloné et `effacerMacrosResiduelles()` vidait ses balises — « °) La société , , au capital de GNF , … », sans une ligne au journal. `GabaritWord::cloneBlock()` relève la limite le temps de l'appel et **lève une exception** sur toute erreur PCRE. Écarts voulus avec l'acte de l'étude : siège de la DNS ramené à la rédaction des statuts ; « en qualité du Président » / « Monsieur Monsieur » / « rélatif » / « ADMINIDTRATION » / « ayeama » corrigés ; date de la DNS dans l'insertion = date de l'acte (« vingt-six Mars » contre un acte du dix) ; date de l'attestation bancaire et immatriculation en pointillés ; comparution d'un actionnaire personne physique reprise des statuts SAS (aucun acte SA n'en montre). Gardé tel quel et signalé : « L'actionnaire unique a nommé » les commissaires (question 3), « cessions de parts » (question 4), « LESQUELLES … entre elles » au féminin, « Le ……………2026 » en dur au RCCM (comme le RCCM SAS). `ModelesFinauxSaTest` : données réelles absentes des deux copies, génération complète (deux sociétés et une personne, libération partielle, siège chez l'office), puis libération totale et siège saisi. **Non installés** : session 5. |
| 179 | **Une constitution de SA produit ses six actes principaux, prouvés fidèles** (session 5 du plan `docs/kit-modeles/10` pour les actes principaux, 2026-12-11). Avant : aucun acte (« Statuts de SA », « DNSV SA », « RCCM SA » inactifs sans fichier, insertion jamais créée). Migration bruyante et idempotente `2026_12_11_100000_installer_les_actes_principaux_sa` (appliquée à la base de développement), seeder aligné : statuts, DNSV, **Liste des souscripteurs SA**, insertion, RCCM et **RCCM Mo Bis SA**, rattachés à SOC-SA seule ; noms existants gardés ; attestation et déclaration SA laissées inactives (question 7). Nouveau type de document `liste_souscripteurs` (D9) — **non timbré** : `CompteurPagesActes` ne compte que statuts + DNSV, comme l'étude l'a dit ; le Mo Bis garde le type `rccm` (deux documents RCCM au dossier). **Preuve** : pagination Word identique à l'original (statuts 32/32, DNS 3/3), rendus regardés ; `tools/fidelite/` étendu à la SA (une forme n'a que les actes qu'elle nomme) — **0 écart non justifié sur 30 gabarits**, 108 écarts SA justifiés un par un dans `ecarts-voulus.json`, `empreintes.json` à 30 entrées (les 24 précédentes inchangées), `FideliteGabaritsSocieteTest` étendu. Corrigé en chemin : `soc.de_valeur_nominale_lettres` (« actions d’UN MILLION », l'élision que les gabarits SAS perdaient aussi — « de ${…_lettres} », à reprendre au prochain rebalisage SAS) ; mention du sigle après la virgule pour rester maigre ; comparution de la personne physique en maigre, nom en gras (opérations `maigre` / `gras` de `tools/baliser-word/`) ; l'opération `bloc` donnait au marqueur de fin la forme du paragraphe **suivant** et au suivant celle du bloc — un titre vide devenait « Normal » : le marqueur se crée désormais en coupant le dernier paragraphe du bloc. `InstallationModelesSaTest`. Restent : session 4 (actes secondaires, questions 1, 6, 9), « Le ……2026 » en dur au RCCM. |
| 180 | **Les droits d'enregistrement se comportent comme toute ligne de la note** (demandé par l'étude le 2026-12-17 : « je n'ai jamais demandé de facturer quoi que ce soit à part »). Revient sur la décision #130. Le 2026-11-20, à la question F3 (`docs/ANALYSE-NOTES-DE-FRAIS-2026-11.md`), l'étude avait répondu que ces droits sont **connus au retour des Impôts, 0 par défaut** ; la **facture complémentaire** du 2026-11-23 était une lecture de cette réponse, consignée ensuite comme « décision de l'étude », et la note affichait « montant connu au retour — facturé à part ». Désormais : le prix du barème reste celui des Paramètres (0 pour ces droits) et s'affiche par défaut, sans mention ; le montant saisi au retour de la formalité **remplace** celui de la ligne sur la note du dossier (`FacturationService::appliquerMontantDuRetour`), qu'elle soit proforma ou émise — même règle que la modification d'une ligne à la main : tant qu'**aucun paiement** n'y est enregistré. Sous un paiement, rien ne bouge et le retour le dit, au journal compris. Un recalcul de la proforma reprend le montant du retour (`montantDuRetour()`), sans quoi il retomberait à 0. Plus aucune facture complémentaire n'est établie : mesuré le 2026-12-17, **aucune** n'avait jamais été créée, rien à défaire ; l'énumération et l'affichage restent pour la colonne `nature`. `FactureComplementaireTest` remplacé par `DroitsEnregistrementAuRetourTest` (6 tests) ; `LigneDroitsEnregistrementTest` interdit le retour de la mention. ⚠️ **À trancher** : trois dossiers (SOC-2026-0021, -0026, -0028) ont déjà leur retour des Impôts, sans montant saisi ; SOC-2026-0021 a un paiement — un montant saisi plus tard n'y passera pas | 2026-12-17 |
| 181 | **Le débours est une valeur par défaut, modifiable comme toute ligne** (demandé par l'étude le 2026-12-17 : « retire les complications qui ont été ajoutées »). Revient sur le débours de la décision #129 : depuis le 2026-11-23, il suivait une **grille par tranche de capital** (moins de 100 M → 500 000, dès 100 M → 1 000 000), lecture des deux seules notes fournies, et la note l'affichait « montant à confirmer ». Désormais `montant_fixe` = **500 000** (`ReglesGestionHonorairesSeeder::DEBOURS_PAR_DEFAUT` — le montant de KOUMI, et celui de la plupart des capitaux en base), sans grille ni mention ; il se change dans Paramètres → Barèmes & Taux et sur chaque note. Toujours non remisable : un débours est reversé. Retirés : `Bareme::montantParTranche()`, l'affichage de la grille à l'écran Barèmes, `GRILLE_DEBOURS`. La colonne `tranches` reste, vide (`2026_11_23_100000` s'y réfère en arrière). Migration `debours_valeur_par_defaut` : ne touche que les débours encore sur la grille — 7 sur 7 mesurés — et aucune note déjà établie (une proforma le reprend au prochain recalcul, une note émise garde ce qui a été facturé). ⚠️ **Traité ensuite** : la même mention « montant à confirmer » restait sur 38 autres barèmes actifs — retirée par la décision #182 — (SA, SNC, GIE, ventes, baux, hypothèques, modification), posée le 2026-10-30 parce qu'aucune note de frais ne donnait leur montant | 2026-12-17 |
| 182 | **Plus aucun montant « à confirmer »** (demandé par l'étude le 2026-12-17 : « oui, partout »). Depuis le 2026-10-30, tout tarif dont aucune note de frais de l'étude ne donnait le montant était marqué `a_confirmer` : « montant à confirmer » sur la ligne de la note, « Montant non confirmé par l'étude », un compteur et un filtre à l'écran Barèmes. **38 barèmes actifs** au moment du retrait (honoraires et insertion des SA, SNC et GIE, ventes, baux, hypothèques, modification, succursale, formalités de dissolution) — et non 30, chiffre annoncé à l'étude sur une liste tronquée. Comme les droits d'enregistrement (#180) et le débours (#181), un montant de barème est désormais **la valeur par défaut**, modifiable sur la note. Retirés : la mention de la note (`montantAConfirmer`), la mention, le compteur et le filtre de l'écran Barèmes, le marquage par les seeders (`marquerLeReste()` ne pose plus que la provenance). Gardée : la **provenance** (`source`), lisible à l'écran Barèmes, sans avertissement. Migration `retirer_montant_a_confirmer` ; la colonne reste, vide de sens. La facture imprimée n'en portait déjà aucune (#167). `LigneDroitsEnregistrementTest::test_aucune_mention_sur_la_ligne_de_note` interdit leur retour | 2026-12-17 |
| 183 | **Un comptage de pages impossible se dit, et se retente au recalcul** (signalé par l'étude le 2026-12-17 sur SOC-2026-0030 : « pourquoi timbres fiscaux et rôles à 0 ? »). La quantité de ces deux lignes est le nombre de pages des statuts et de la DNSV, compté en convertissant les actes en PDF par **LibreOffice** (#162) — **absent du poste de l'étude** : `LIBREOFFICE_BIN=libreoffice` désigne un programme introuvable (`php artisan actes:verifier-conversion` : « ne répond pas »). Deux défauts : (1) l'échec était **muet** — rien à l'historique, et l'en-tête disait « Nombre de pages à indiquer » sans raison ; (2) le comptage n'avait lieu **qu'à l'entrée en Édition** : installer LibreOffice ensuite, ou retoucher un acte, ne changeait plus rien. Désormais `CompteurPagesActes::reporterSurLaNote()` — extrait de `DossierStepService`, partagé avec **« Recalculer la note »** — compte, porte le nombre sur une proforma sans paiement, et **dit** chaque issue : échec consigné au journal et affiché sous l'en-tête de la note (`pagesRaison`, gardée en cache tant qu'aucun nombre n'est saisi), comptage sans ligne « à la page » signalé, réussite détaillée par acte. La note parle **en clair** (« LibreOffice n'est pas installé sur ce poste », ou « la conversion d'un acte a échoué » si LibreOffice répond) ; le diagnostic technique (`actes:verifier-conversion`, `LIBREOFFICE_BIN`) va à l'historique seulement — la première formulation, affichée sous l'en-tête, a été jugée illisible par l'étude le jour même. `CompteurPagesActes::convertisseurRepond()` est la règle unique, lue aussi par la commande de diagnostic. La note parle **en clair** (« LibreOffice n'est pas installé sur ce poste », ou « la conversion d'un acte a échoué » si LibreOffice répond) ; le diagnostic technique (, ) va à l'historique seulement — première formulation jugée illisible par l'étude le jour même.  est la règle unique, lue aussi par la commande de diagnostic. Rien n'est dit quand il n'y a encore ni statuts ni DNSV. ⚠️ **Reste à l'étude** : installer LibreOffice sur le poste et sur le serveur, puis renseigner `LIBREOFFICE_BIN` (chemin de `soffice.com` sous Windows — **et non `soffice.exe`**, voir #184) ; d'ici là, le nombre se saisit dans l'en-tête de la note. `PagesNonCompteesTest` (4 tests) | 2026-12-17 |
| 184 | **Un seul profil LibreOffice, partagé sous un verrou, et refait s'il casse** (2026-12-17, après la note de SOC-2026-0030 restée « pages non comptées » alors que LibreOffice était installé). Chaque conversion créait un profil neuf, effacé ensuite ; mesuré sur le poste de l'étude, pour statuts + DNSV : **15 s** avec un profil déjà initialisé, contre près du double dès qu'un profil est à créer — et l'ancien schéma en créait un **par acte**. Le profil vit désormais à `actes.conversion_pdf.profil` (`LIBREOFFICE_PROFIL`, défaut `storage/app/libreoffice/profil`), protégé par un `flock` (deux comptages simultanés : le second attend, les deux trouvent 12 pages) ; un échec sur un profil existant l'efface et retente une fois — éprouvé en corrompant `user/`, au prix d'un `timeout` entier, LibreOffice attendant au lieu de sortir. Trois défauts trouvés en chemin, tous **invisibles depuis `actes:verifier-conversion`** : (1) `file://C:/…` faisait de `C:` un nom d'hôte — d'où `file:///` ; (2) sous le serveur web, Symfony Process ne transmettait que les variables de `getenv()` présentes dans `$_SERVER`, soit celles du `.env`, sans `SystemRoot` ni `TEMP` : LibreOffice tournait 40 s et sortait en code 1, muet — d'où `setEnv(getenv())`, dans `processus()`, seul point de lancement ; (3) `soffice.exe`, lanceur graphique, reste bloqué sur `--version` faute de console : utiliser `soffice.com`. Le journal donne maintenant code de sortie et sorties de LibreOffice — le message tronqué à 300 caractères ne contenait que la ligne de commande. ⚠️ Sous Windows, un chemin de profil **court** : le profil contient des chemins relatifs de 169 caractères | 2026-12-17 |
| 185 | **Les actes secondaires de la SA ont leur type de document** (demandé par l'étude le 2026-12-18, D9 du plan `docs/kit-modeles/10`). Quatre types ajoutés à `HasTypeDocumentLabel::TYPES_DOCUMENT`, seule référence : `bulletin` (Bulletin de souscription), `feuille_presence` (Feuille de présence, AG comme CA), `pv_constitutif` (PV d'assemblée générale constitutive) et `pv_ca` (PV du conseil d'administration) — pour les six gabarits balisés le même jour dans `docs/ACTES/SA_BALISES/` (l'attestation garde `attestation`). **Pas** `pv_modification` : il sert les modifications statutaires (`TypeModificationStatutaire::documentsRequis()`), un PV de constitution s'y serait compté. **Non timbrés** : `CompteurPagesActes` ne compte que les types qu'il nomme (statuts, statuts mis à jour, DNSV). Icônes ajoutées dans `Modeles/Index.jsx`, `liste_souscripteurs` compris, qui retombait sur l'icône neutre. Restent : installer les modèles (seeder, migration, rattachement SOC-SA) et le défaut du moteur qui vide les balises racine dans le bulletin répété. |
| 186 | **Une constitution de SA produit douze actes, et un bloc qui couvre tout le document garde ses balises racine** (demandé par l'étude le 2026-12-18, session 4 du plan `docs/kit-modeles/10`). **Moteur** : un bloc cloné voit toutes ses balises renommées `#n` (`indexClonedVariables`), marqueurs de blocs internes compris. Le bulletin met le document entier dans `${actionnaires_morales}` (un bulletin par société souscriptrice) : les balises racine remplies après lui dans l'ordre de `donnees` — `soc.nombre_actions_lettres`, `soc.de_valeur_nominale_lettres`, dérivées par `VariantesRedaction::racine()` et fusionnées après les sous-blocs d'`organesSa()` — sortaient **vides**, et le bloc `soc.activites` qu'il contient n'était plus cloné (« - ; »), sans aucun signal. `remplirQuestionnaire()` remplit désormais **toutes** les balises racine d'abord, puis les blocs par `remplirBlocs()`, **du plus étroit au plus large** (`GabaritWord::etendueDuBloc()` ; ligne de tableau d'abord, ordre de `donnees` à étendue égale). Vérifié sans régression : 87 tests de gabarits et de génération verts ; la suite complète n'a que dix échecs, sans rapport (mots de passe, accès, étapes, nom de la facture — travail en cours ailleurs) ; les deux qui passent par le générateur (`ClotureInventaireTest`, `RestrictionsEtapesTest`) échouent à l'identique sans le correctif. **Installation** : migration bruyante et idempotente `2026_12_18_100000_installer_les_actes_secondaires_sa` (appliquée en développement), seeder aligné : bulletin de souscription, attestation de dépôt du capital (le marque-place #31 activé, nom gardé), feuilles de présence de l'AG constitutive et du CA, PV de l'AG constitutive et du CA, rattachés à SOC-SA seule, types de #185, non timbrés. Gabarits dans `Documents reçus/Modèles finaux 2026-12/SA/` et `docs/ACTES/SA_BALISES/` (copies identiques), spécifications `tools/baliser-word/specs/sa/`. `ModelesFinauxSaTest` génère les douze et vérifie le bulletin répété ; `InstallationModelesSaTest` couvre la nouvelle migration. ⚠️ **Restent** : l'attestation est celle de la SAS (« libération **totale** ») — fausse pour une SA libérée en partie, installée à la demande de l'étude, question 7 ouverte ; pas de bulletin pour un actionnaire personne physique (aucun modèle) ; les données des PV que le questionnaire ne saisit pas (dates et heures des séances, bureau, durée des mandats…) sortent en blancs « …… ». **Fidélité** (même jour) : `tools/fidelite/` couvre les six — **0 écart non justifié sur 36 gabarits**, 82 écarts SA justifiés un par un (blancs, ligne personne physique tirée de la feuille du CA, valeurs à forme mêlée), `empreintes.json` à 36 entrées, `FideliteGabaritsSocieteTest` étendu ; la référence de l'attestation SA est l'attestation SAS balisée ; `convertir()` retente en mode réparation (`OpenAndRepair`), seul moyen d'ouvrir `PV CA.doc`. |
| 187 | **Les migrations de constitution reprennent les modèles que l'étude utilise déjà** (déploiement en production du 2026-12-21). La base de production n'est pas celle de développement : l'étude y a créé ses modèles depuis l'écran Modèles, sous ses noms et fichiers (« STATUT SARLU » sur `statuts-sarlu-balises.docx`). `installer_les_gabarits_de_constitution_fideles`, qui cherche par fichier, a échoué — à bon droit ; `importer_modeles_finaux_sas_sasu`, déjà passée et qui cherche par **nom**, avait créé « Statuts SAS », « Attestation de dépôt du capital SAS », « Statuts SASU » et « Attestation de dépôt du capital SASU » à côté de ceux de l'étude : une SAS produisait deux statuts et deux attestations, une SASU trois statuts. Nouvelle migration `2026_12_10_140000_reconcilier_les_modeles_de_constitution`, placée avant celle qui échouait : pour chaque forme et chaque gabarit attendu, parmi les modèles **actifs** du type d'acte qui jouent ce rôle, le **plus ancien** — celui de l'étude, dont les actes produits portent le nom, que `regenererDocument()` cherche — reçoit le gabarit ; les autres sont **désactivés**, jamais supprimés ; les fichiers de l'étude ne sont pas touchés (le modèle change de chemin) ; la liste des souscripteurs SA, créée avant son type, se reconnaît à son fichier, le Mo Bis à « bis ». Les deux migrations SA cherchent désormais le modèle **par fichier** avant le nom. `ReconciliationModelesProductionTest` rejoue les cinq migrations restantes sur la base de production mesurée : un modèle par acte et par forme (douze pour la SA), noms de l'étude gardés, cinq doublons désactivés, aucun fichier de l'étude écrasé. Sans effet là où chaque rôle n'a qu'un modèle actif. |
| 188 | **Un document ne passe pas d'un propriétaire disparu à celui qui reçoit son numéro** (constaté en production le 2026-12-21). `document_fichiers` désigne son propriétaire par `documentable_type` / `documentable_id`, sans clé étrangère. Des dossiers retirés de la base hors de l'application (l'application, elle, met à la corbeille) ont laissé **99 documents** ; la numérotation repartie de bas, la SA SOC-2026-0011 (dossier n° 12) affichait « RCCM SARLU » et « Statuts mis à jour » de l'ancienne modification SOC-2026-0007, et SOC-2026-0010 l'accord signé de SOC-2026-0006. Les parties, formalités et sociétés y étaient exposées de même — le passeport d'un client sur la partie d'un autre. **Garde** : `NHeritePasDeDocuments`, sur les quatre propriétaires (`DocumentsOrphelins::PROPRIETAIRES`) — un propriétaire qui naît détache les documents qui portent déjà son type et son numéro, au journal. **Réparation** : `php artisan documents:orphelins` liste (document plus ancien que son propriétaire, ou propriétaire disparu — la corbeille compte comme présente), `--detacher` détache ; rapporte aussi, sans y toucher, les lignes des tables à `dossier_id` dont le dossier a disparu. **Détacher n'est pas supprimer** : `documentable_id` passe à 0, l'origine reste dans `detache_de` (« App\Models\Dossier#12 ») avec `detache_le` ; la ligne, ses versions et son fichier demeurent. `DocumentsOrphelinsTest`. |
| 189 | **Le bulletin de souscription SA sert aussi les personnes physiques** (validé par l'étude le 2026-12-21). Le bulletin ne se répétait que pour les sociétés souscriptrices (`${actionnaires_morales}`) — l'étude n'avait fourni que des bulletins de sociétés (PETROSIM). En production, SOC-2026-0012, deux actionnaires personnes physiques : bulletin **vide**, 0 caractère. Le gabarit (v2.1) ajoute à la suite un bloc `${actionnaires_physiques}` : le même bulletin, seules changent la comparution — rédaction de l'étude pour une personne dans ses déclarations sur l'honneur SAS (« Je soussigné${accord} Nom, demeurant à …, né${accord} à …, de nationalité …, titulaire du … numéro … ») — et « je déclare souscrire au nom et pour le compte de la société X à » devenu « je déclare souscrire à ». Rejouable : `tools/baliser-word/bulletin-sa.py`, après `baliser.sh`, ramène aussi le marqueur société en tête et pose le saut de page de chaque bulletin (fait à la main jusque-là). `tools/fidelite/` retire ce bloc dérivé avant l'alignement (`BLOCS_DERIVES`) : copié du bloc société, il s'appariait au hasard avec l'original (139 faux écarts) ; 0 écart non justifié sur 36. Migration `2026_12_21_110000_installer_le_bulletin_des_personnes_physiques` (archive l'ancien). Rendu Word : 2 pages par bulletin, 6 pour deux sociétés et une personne, 4 pour deux personnes. `ModelesFinauxSaTest`. Un bulletin déjà produit ne change pas : le supprimer, puis « Produire les actes manquants ». |
| 190 | **Retours de l'étude sur ses premiers actes SA, appliqués aux cinq formes** (2026-12-21). **Pages** : « DONT ACTE EN MINUTE SUR ………… (……) PAGES » était en dur dans les dix gabarits de statuts et de DNSV ; les pointillés deviennent `${acte.nb_pages_lettres}` / `${acte.nb_pages}`. Le nombre ne se connaît qu'après génération : `ActesGeneratorService::avecNombreDePages()` compte un premier jet (`CompteurPagesActes::pagesDuFichier()`), puis remplit le gabarit une seconde fois avec le nombre — « SUR TRENTE-DEUX (32) PAGES », mesuré réellement sur les statuts SA (32, comme PETROSIM). Le compte est retenu par empreinte : la note de frais ne refait pas la conversion. Sans convertisseur, les pointillés restent. Coupé dans la suite de tests (`LIBREOFFICE_PAGES_A_LA_GENERATION=false`, 20 à 48 s par acte). **Cases du RCCM** : « Déclaration de constitution de personne morale », « Origine : Création », « Demande d'immatriculation » cochées d'office — décochées dans les actes de l'étude elle-même ; Word écrit `<w:checked w:val="0"/>` pour une case décochée. Le RCCM SARLU n'a plus de cases Word à deux de ces endroits (conversion ancienne) : « ☒ ». **Requérant** (question 6 du plan 10, tranchée) : laissé vide, c'est le Directeur Général — champ par champ, une saisie partielle n'est pas écrasée ; la DNSV sortait « A LA REQUETE DE : , demeurant à … ». Gabarits retouchés par `tools/baliser-word/mentions-constitution.py`, installés par `2026_12_21_120000_installer_les_pages_et_les_cases_des_constitutions` (versions +0.1). Vérifié : les deux commissaires sortent au RCCM quand ils sont saisis. `MentionsConstitutionTest`. Restent à préciser avec l'étude : « RCCM BIS : les fonctions » et « RCCM : dirigeant, revoir info ». |
| 191 | **Les PV et les actes SA écrivent ce qui se dérive, et une carte recueille le reste** (relevé des pointillés du 2026-12-21, à la demande de l'étude). Le questionnaire SA de l'étude ne demande **rien** des séances : ses PV PETROSIM étaient complétés à la main, d'où les pointillés du balisage. **Dérivé** (`VariantesRedaction::seancesSa()`, préfixe `seance.`) : « L'an deux mille vingt-six, Le 20 Février » depuis `soc.date_ag_constitutive` ; le **président de séance** de l'AG — et l'auteur de la convocation — par la règle que le PV écrit lui-même (« représentant légal de l'actionnaire ayant le plus grand nombre de souscriptions », art. 407 ; « Actionnaire majoritaire » au-delà de la moitié du capital seulement) ; le second exercice des commissaires ; le nombre d'administrateurs (feuille du CA) ; le DG pour les pouvoirs du CA ; l'année du RCCM et du Mo Bis (`${acte.annee}`, « 2026 » était en dur). **Saisi**, carte facultative « Assemblée constitutive et premier Conseil » (`SEANCES_SA_FIELDS`) : heures d'ouverture et de clôture de l'AG, deux scrutateurs, secrétaire, durée du mandat des premiers administrateurs (« deux (02) ans », fin de mandat = premier exercice + durée − 1), date de l'attestation de versement de la banque (statuts, art. 7 — présente chez PETROSIM, perdue au balisage), date, heure, convocateur, président et secrétaire du CA. **À défaut, les pointillés** de même longueur : un acte à compléter à la main, jamais un blanc. Laissés en blanc, voulu : date et signature du bulletin (le souscripteur), numéro et date RCCM de l'insertion (connus après immatriculation). Mo Bis : « ADMINISTRATEUR – DIRECTEUR GÉNÉRAL » pour un administrateur qui est aussi DG (fiche rattachée, ou nom). Gabarits : specs `pv-ag`, `pv-ca`, `feuille-presence-ca` rebalisées, `mentions-constitution.py` (année, attestation) ; tous installés par `2026_12_21_120000_…` (étendue, jamais passée). `ModelesFinauxSaTest` : avec et sans la carte. Reste, accord non résolu : « La présidente constate » du PV de CA, écrit pour la présidente de PETROSIM. |
| 192 | **Le RCCM Mo SA suit le nouveau modèle de l'étude** (fichier remplacé par l'étude le 2026-12-22). Trois changements de texte : la date de début d'activité laissée en blanc (« Le ………… 2026 »), l'adresse des dirigeants rédigée « Quartier, Commune de …, Ville (République de Guinée) » au lieu de « Quartier, C/…, Ville (Rép. Guinée) », des lignes vides déplacées ; les trois cases d'une constitution sont cochées dans son propre fichier (#190 confirmée). Spécification `specs/sa/rccm.json` adaptée et gabarit rebalisé depuis la nouvelle source, puis `mentions-constitution.py` (année). La date : saisie, elle s'écrit ; sinon la forme de l'étude avec l'année du jour (`soc.date_debut_activite_rccm`). Rendu Word : une page, comme le modèle. Fidélité : 0 écart non justifié — 21 bordures de cellules réécrites (fichier WPS réenregistré par Word) justifiées ; corrigé en chemin, `--brouillon` tronquait à 160 caractères le texte d'un paragraphe, qui ne se justifiait alors jamais. `mentions-constitution.py` ne recopie plus une copie inchangée (une copie ouverte dans Word la faisait échouer). Migration `2026_12_22_100000_installer_le_nouveau_rccm_sa_de_l_etude` (v2.2). Les RCCM des autres formes ne changent pas : l'étude n'a remplacé que celui de la SA. |
| 193 | **La SAU a son type d'acte, et son mode d'administration est une variante du dossier** (choix de l'utilisateur, 2026-12-22, plan `docs/kit-modeles/11`). `SOC-SAU` plutôt qu'une option de `SOC-SA` : une forme, un type, comme SARLU et SASU. Les documents remis viennent de trois sociétés et de **deux circuits** — Conseil d'Administration (TEMSG) et Administrateur Général (AMCO) : `VarianteSau`, lue dans `soc.mode_administration`, décide des actes produits. Un modèle rattaché sans variante sert les deux. Ce que l'étude n'a pas remis est un marque-place **inactif**, annoncé « sans modèle » : aucune rédaction inventée. Barème : celui de la SA de la base, aux montants de la note n° 288/24 (`2026_12_22_110000`). L'actionnaire unique est le bloc `actionnaires` de la SA, borné à une ligne |
| 194 | **L'Administrateur Général est un rôle à part** (`administrateur_general`, fonctions `Partie::FONCTIONS_ADMINISTRATEUR_GENERAL`, miroir JS tenu par `QuestionnaireSauTest`). Ni un Directeur Général ni un administrateur : il cumule la présidence et la direction sans conseil. Mêmes pièces qu'un dirigeant. Un seul Administrateur Général par dossier (`EFFECTIFS`), l'adjoint éventuel dans le même bloc |
| 195 | **Une règle de rédaction nommée pour la SAU, et des pointillés à la place de tout blanc** (`App\Support\RedactionSau`). Elle ne remplace pas `VariantesRedaction` : elle ajoute ce que ces actes écrivent et que la SA ne disait pas — domicile à l'étranger (`adresse_etrangere`, saisie sur la ligne, pas sur la fiche), profession, registre d'un pays tiers, sigle facultatif, dates et pages des trois actes déposés, l'Administrateur Général à plat, et `comparant.*` (le représentant de la société, ou la personne elle-même). Une donnée absente s'écrit « ………………… », balises résiduelles comprises, pour `SOC-SAU` seulement : les autres formes gardent leur comportement. ⚠️ Le requérant **ne** se déduit **pas** du Directeur Général comme en SA (#190) : l'étude y met un porteur de pièces, il se saisit |
| 196 | **Sept actes SAU balisés, chacun depuis son propre document, et prouvés fidèles** (2026-12-22). Statuts (Administrateur Général) ; DNSV, acte de dépôt, bulletin, RCCM et Mo Bis (Conseil) ; attestation (les deux). Spécifications `tools/baliser-word/specs/sau/`, puis `finir-sau.py` pour la comparution d'une **personne physique** (statuts, bulletin), corrigée comme #189. `INSERTION .doc` n'est **pas** balisée : c'est celle d'une SA à deux actionnaires. Fidélité : 0 écart non justifié sur 43 gabarits, 81 écarts motivés, dont le **surlignage jaune** des documents remis, ôté : il serait sorti dans les actes. Coquilles de l'étude laissées et signalées. Installation `2026_12_22_120000` : par **fichier**, puis par nom, puis par **rôle** dans le type SAU (#187), jamais un modèle partagé avec une autre forme. ⚠️ Deux pièges : la migration qui ouvre un type s'exécute aussi sur une base neuve, donc l'installation doit reconnaître celle-ci à l'absence de `SOC-SA` — sinon elle écrivait dans le vrai stockage pendant les tests ; et sur ce poste `Word.Application` est servi par **WPS Office**, qui renumérote les styles et réordonne les tabulations à l'enregistrement |
| 197 | **Le vérificateur de fidélité pouvait taire un passage manquant** (trouvé le 2026-12-23 par un plantage sur le bulletin SAU). `glisser()` lisait à l'envers les étiquettes de `difflib` : « delete » est ce que le gabarit a **en trop**, « insert » ce qui lui **manque**. Le glissement ne comparait donc plus les mots, et un retrait pouvait sortir du rapport. Corrigé et rejoué sur les 43 gabarits : huit écarts jamais montrés, tous bénins (répétitions devenues des blocs, « chacune, chacune », « numéro N° »), motivés. Aucun gabarit installé n'est à changer. ⚠️ Le brouillon d'écarts porte le texte de l'étude (`_reference`) : à ôter avant de l'inscrire dans `ecarts-voulus.json`, qui est versionné |
| 198 | **Un numéro de l'étude sur chaque acte : `MAB/2026/0001`** (demande de l'étude, arbitrée le 2026-12-23). Les initiales de qui a **généré** l'acte (auteur de la première version, à défaut le rédacteur du dossier), l'année, son rang ; compteur par personne et par **année** ; le mois de la première demande est retiré ; les dossiers déjà aux Formalités ou au-delà ne sont pas repris. **S'ajoute** à `reference_acte` sans la remplacer : celle-ci situe l'acte dans son dossier, et aucun gabarit d'acte ne l'imprimait (mesuré sur 92 modèles). **Attribué puis apposé à l'entrée aux Formalités** (`NumerotationActes`, appelé par `avancer()`), l'attribution avant le changement d'étape. Compteur dans `compteurs_actes`, verrouillé, une transaction par acte : `max()+1` aurait rendu le numéro d'un acte supprimé et donné deux fois le même à deux passages simultanés. **Écrit dans le fichier, pas dans le modèle** : régénérer effacerait une correction à la main. `NumeroSurActe` insère un cadre Word placé par rapport à la page, hors du flux ; un signet le retrouve. `DocumentFichier::nouvelleVersion()` tient l'accord entre fichier et numéro par toutes les portes : régénération, correction redéposée, statuts mis à jour tirés du fichier d'un autre dossier (qui en auraient gardé le numéro). La version numérotée garde la `source` de la précédente, sans quoi `Societe::estGenerationBrute()` la croirait retouchée. **PDF, scan ou acte signé : numéroté, jamais modifié** ; le journal et l'onglet Actes disent « à porter à la main ». Ce qui n'est pas un acte : `NumerotationActes::CATEGORIES_NON_ACTES`, à un seul endroit (⚠️ la page de garde y est, à confirmer avec l'étude). **Initiales** : `users.initiales` devient unique, 2 à 5 caractères, obligatoire à la saisie — elle était déduite des deux premières lettres du nom, coupée à 3 lettres par la fenêtre (« MATC » ne se saisissait pas) et acceptait 5 lettres pour une colonne de 4. Absentes, elles **bloquent** la sortie de Signature en nommant la personne ; des initiales déjà imprimées ne passent pas à quelqu'un d'autre. **Décompte** : colonne « Actes » de Paramètres > Utilisateurs, un `count()` et non le dernier numéro (un acte supprimé laisse un trou) |
| 199 | **« Ce dossier n'a pas abouti »** (demande de l'étude, 2026-12-23) : un dossier pouvait avancer, ou être supprimé avant la certification ; une vente tombée en Signature restait « en cours » à vie. **Un état à part, pas une étape** (`dossiers.non_abouti_at`, motif, précision, auteur) : `etape` continue de dire où il s'est arrêté, donc où il reprend si le client revient — `rouvrir()`. Motif obligatoire (`MotifNonAbouti`, liste **proposée par l'application**, à ajuster avec l'étude ; servie à l'écran, sans miroir JS). **Qui** : le notaire du dossier ou l'administrateur, comme pour `delete`. **Jusqu'aux Formalités comprises** : à l'Expédition l'acte est enregistré et la fiche société a déjà repris ses effets. **Un seul prédicat par question** : `Dossier::estFige()` (clôturé ou non abouti) pour les policies, `enCours()` pour les listes et alertes, `aboutissables()` quand les clôturés comptent ; les comparaisons `etape != 'cloture'` recopiées dans les contrôleurs et commandes y sont ramenées. **La facturation reste ouverte**, contrairement à une clôture, qui exige un dossier soldé : une facture émise reste due ; une proforma, elle, sort des impayés (`Facture::aEncaisserOuEncaissees()`). La liste des dossiers les écarte, le filtre « Non aboutis », la recherche et le lien depuis une société les retrouvent. Rien n'est supprimé ; un numéro d'acte déjà attribué reste pris (#198). **Aucune notification** à l'équipe : le journal seul le dit |
| 200 | **Aucun acte n'emporte ce que son gabarit cache** (2026-12-23) : les modèles de l'étude descendent de fichiers d'autres études ; 31 `.docx` du magasin portaient des variables de document (`w:docVars`, jusqu'à 131 par fichier) avec noms, téléphones et e-mails de tiers, et presque tous un auteur dans `docProps/`. Invisible dans Word, mais recopié dans les actes (31 des 3173 fichiers produits de la base locale, **laissés tels quels** : ce sont des actes). `tools/nettoyer-donnees-cachees.py` a nettoyé le magasin et les sources balisées (texte et mise en page inchangés, octet pour octet) ; `GabaritWord` retire le tout à la génération, pour les gabarits à venir et ceux de la production, que Git ne remplace pas. `DonneesCacheesGabaritTest` tient les deux. |
| 201 | **La SAU avec Administrateur Général a son bulletin, sa DNSV et son RCCM, tirés de ceux du Conseil** (demande de l'utilisateur, 2026-12-24 : son premier dossier de production, dans ce mode, n'avait que deux actes). L'étude n'a remis que les statuts dans ce mode (AMCO) ; les autres documents viennent d'une SAU avec Conseil (TEMSG). Seules les mentions du mode changent, et `ModelesFinauxSauTest` tient cette égalité — d'où leur absence de `empreintes.json`, qui compare à un original. DNSV : « il a été établi **les statuts** », formule de l'étude pour SARL, SARLU, SAS et SASU, et non « le dépôt des statuts » : dans ce mode ils sont notariés. Le **requérant** est désormais demandé dans les deux modes. ⚠️ **À relire par Maître Bah**. Migration `2026_12_24_100000` : un modèle actif posé par l'étude l'emporte. Il manque toujours l'insertion : celle remise est d'une SA à deux actionnaires |
| 202 | **La succursale (`SOC-SUC`) a les cinq actes de l'étude, accordés à la forme de la société mère** (dossier et notes remis le 2026-12-24). PV, acte de dépôt, page de garde, RCCM et insertion, balisés sur `docs/ACTES/SUCCURSALE/` par `tools/baliser-word/baliser_xml.py` (dans le XML, sans Word). **Accords** : SAU → actionnaire unique / décisions ; SA → actionnaires / résolutions ; SARLU et SASU → associé unique / décisions ; SARL et SAS → associés / résolutions. `App\Support\RedactionSuccursale` les pose ; la **forme** décide, jamais le nombre de lignes, et une forme étrangère fait demander « un seul / plusieurs ». **PV** : pièce de la société mère si le client l'apporte, acte du dossier si l'étude le rédige — variante `VarianteSuccursale` (`pv.origine`), et `Partie::piecesSelonQuestionnaire()` retire alors `pv_ag` des pièces exigées, côté serveur comme à l'écran. **RCCM** : DENOMINATION est la succursale (l'ancien gabarit y mettait la mère), deux adresses, n° RCCM du siège obligatoire au questionnaire, « Représentant Légal » ; les trois cases que l'étude surlignait en rouge sont cochées. **Requérant** du dépôt : le représentant légal. **Déclaration sur l'honneur** retirée (choix de l'utilisateur), détachée et non seulement désactivée. **Tarif** (choix de l'utilisateur) : 5 500 000 d'honoraires **plus** 200 000, 350 000, 250 000 et les pages ; libellés distincts de `GRILLE_CONSTITUTION`, qui les éteindrait. Coquilles du dossier corrigées dans les gabarits (siège malien suivi de « République de Guinée », « Monsieur Monsieur »…). ⚠️ **À relire par Maître Bah** : l'article 10 cité par le PV est conservé pour toutes les formes, et aucune règle de quorum ou de majorité n'est écrite pour une société à plusieurs associés. Migration `2026_12_24_160000`. Trouvé en chemin : la **miniature** d'aperçu d'un `.docx` (`docProps/thumbnail.*`) montre l'acte d'origine ; `GabaritWord` et `nettoyer-donnees-cachees.py` la retirent désormais. |
| 203 | **Chaque acte dit ce qu'il laisse vide, à côté de lui** (demande de l'utilisateur, 2026-12-24 : une DNSV en pointillés sans rien pour l'expliquer). `document_versions.champs_vides` retient les balises vides **de ce fichier-là** ; une version corrigée dans Word n'en porte plus. `App\Support\ChampsVides` compte aussi les **chaînes vides** et les pointillés composés, que l'historique ne voyait pas, et écarte ce qui est vide par nature (sigle, accord masculin, nombre de pages, retours de formalité). Les libellés viennent du questionnaire (`resources/js/lib/champsVides.js`), jamais d'une seconde liste. Avertissement, **pas blocage**. Mesure du même jour sur tous les modèles actifs, questionnaire plein puis minimal : le bailleur d'un bail n'avait ni lieu ni date de naissance ; pays, NOM et PRÉNOMS restaient vides sans fiche client (`VariantesRedaction::completerIdentite()`, qui ne sépare un nom que s'il est tapé en capitales). **Restent à trancher par l'étude** : société associée d'une SARL ou SAS décrite comme une personne ; « représenté par » pour un liquidateur personne physique ; DNSV de création employée pour une augmentation de capital. |
| 204 | **Une carte qui attend une société ne propose plus une personne** (signalé par l'utilisateur, 2026-12-24, sur « Société mère »). Le sélecteur ne savait pas qui il cherchait : texte, recherche et « Créer une fiche » étaient ceux d'une personne partout. `natureAttendue()` le déduit du schéma — `societe` (société mère, banques), `les_deux`, `personne` — et filtre la recherche côté serveur (`/clients/autocomplete?type=morale`). `Partie::ROLES_SOCIETE` refuse la fiche d'une personne pour ces rôles. `personne` n'interdit rien : ce serait inventer une contrainte. Dans la même passe : le pays d'une société mère n'est plus présumé guinéen, et un téléphone étranger (`+223…`) est accepté — il était tronqué à neuf chiffres puis refusé. Contrôle Q de `verifier-sections-questionnaire.mjs`, `NatureFicheDesigneeTest` |
| 205 | **Un acte vierge ne passe plus pour un acte** (module Vente, lot 1, 2026-12-29). Le document de repli porte `document_versions.source = 'vierge'` : il est nommé à l'écran après la génération, signalé sur l'acte, et bloque la certification au même titre qu'un fichier absent (`Revision::actesSansFichier()`). `JournalActivite::enregistrer()` n'interrompt plus jamais l'action qu'il raconte. | Une phrase de journal trop longue rendait la génération en erreur 500, et un modèle sans fichier donnait un document vierge que rien n'empêchait de certifier. |
| 206 | **Seul le certificateur désigné certifie**, y compris face au notaire et à l'administrateur (`RevisionPolicy`, `DossierPolicy::reviser`). Il est exigé dès la création, comme le client de l'étude pour une vente (`StoreDossierRequest`, `DemandeController::convertir`, `blocantsEtape.js`). | Demande de l'étude. S'il est absent, on en désigne un autre sur le dossier : la trace dit alors qui a certifié. |
| 207 | **L'échéance d'une démarche part de la dernière signature**, pas de sa création. Nulle tant qu'il manque une signature ; recalculée si une date est corrigée ; intacte une fois la démarche déposée (`FormaliteGenerationService::fixerEcheances()`). | Le délai courait avant que l'acte existe. Les échéances déjà posées ne sont pas réécrites par une migration : elles se corrigent à la saisie des signatures. |
| 208 | **Le serveur lit les libellés du formulaire dans un fichier généré** : `resources/data/libelles-questionnaires.json`, produit par `tools/generer-libelles-questionnaires.mjs`. À relancer après toute modification de `questionnaires.js` ; `LibellesQuestionnairesTest` refuse un fichier périmé. | La fiche signée par le client affichait « PP » et « Prix vente chiffres ». Une liste recopiée en PHP aurait divergé. |
| 209 | **Une vente a quatre variantes, lues sur deux réponses** (`VarianteVente`, `VTE-SAN` et `VTE-MEU`) : nature du vendeur et de l'acquéreur, d'où `depuisQuestionnaire()` au contrat des variantes. Sans réponse, la partie est une personne : les ventes antérieures ne changent pas. `VTE-IMM` reste sans variante tant que l'étude n'a pas validé les versions « société » (`Documents reçus/Modèles vente 2026-12-28/a-valider/`), que rien n'installe. | L'étude a fourni quatre rédactions du même acte : une société ne se présente pas comme une personne. |
| 210 | **Les documents d'une vente se choisissent dossier par dossier** (`DocumentsVente`) : présélection tirée des réponses, et seul l'**écart** est enregistré (`dossiers.documents_choisis`). La génération, l'encart des actes manquants et l'aperçu de création passent par le même filtre. Le bordereau naît à l'entrée en Formalités ; une quittance à la demande, à toute étape, une par versement (`modele_acte_id` la relie à son modèle, son nom portant un rang). | Un modèle actif sortait dans toutes les ventes : l'étude laissait donc inactifs sa procuration, son préavis et ses quittances. |
| 211 | **L'installation des modèles de vente n'active ni ne désactive rien de ce qui est déjà chargé** (`ModelesVenteSeeder`, partagé migration/semis). Elle précise seulement le type des modèles avec titre foncier reconnus à leur nom ; un nouveau modèle n'est actif que si aucun autre ne sert ce document. `down()` rend les anciens types, `up()` rallume ce que `down()` a éteint. | Le site porte déjà les dix modèles avec titre foncier, sous des noms inconnus d'ici : les réinstaller les aurait doublés. |
| 212 | **Une partie à une vente a un seul schéma** (`partieVente()`, `questionnaires.js`), pour la section principale comme pour les lignes `co_vendeurs` / `co_acquereurs`, sous des rôles à elles (`co_vendeur`, `co_acheteur`). `requisSi` rend un champ obligatoire selon une réponse et se résout dans `getVisibleFields()` : une société doit être représentée, une personne non. | Quatre cartes et trois ventes auraient divergé. Un rôle ne désigne qu'une carte (contrôle P) : les personnes ajoutées ne pouvaient pas reprendre `vendeur`. Résolu au rendu seul, le caractère obligatoire aurait échappé à `blocantsEtape`. |
| 213 | **Les pièces du bien vendu sont celles du vendeur**, ajoutées à son jeu selon le type d'acte (`Partie::PIECES_PAR_TYPE_ACTE`, servi au JS sous `parTypeActe`). Celles que l'étude demande sans les exiger sont dans `PIECES_FACULTATIVES` : listées, signalées sur le dossier, jamais bloquantes. | Dépôt, brouillon, reprise et blocage existaient déjà par personne ; un second circuit pour le bien les aurait tous doublés. |
| 214 | **Seules les ventes ouvertes depuis le lot 3 exigent ces pièces** (`dossiers.pieces_vente_exigees`, faux par défaut, posé à la création). Le titre d'un représentant reste dû partout. | Une vente en cours aurait été arrêtée par des pièces que personne ne lui avait demandées. Un drapeau, et non une date de mise en ligne à écrire dans le code. |
| 215 | **Une réponse que le texte de l'acte ne sait pas raconter avertit, sans bloquer** (`DocumentsVente::avertissements()`) : bien hérité ou donné, plusieurs vendeurs ou acquéreurs, cas de faveur autre que celui de la clause, acompte sans titre foncier. La somme de l'échéancier, elle, est refusée si elle diffère du prix (`SOMMES`, JS et PHP). | Les modèles sont intouchables et rien ne s'invente : l'étude doit savoir quoi relire. Un échéancier faux est une erreur de calcul, pas un choix. |
| 216 | **Les ventes accordent leurs mots hors du modèle** (`App\Support\RedactionVente`, lot 4) : « Fils / Fille de », « dénommé(e)(s) », « titulaire du passeport … délivré », « A ce, présente », régime rédigé. Les modèles ne portent que des balises ; la mise en forme est comparée au modèle par `VenteLot4Test` (corps, styles, entêtes, pieds). | Le format vient des originaux de l'étude. Un accord écrit dans le code reste corrigeable à un seul endroit pour tous les modèles. |
| 217 | **Plusieurs vendeurs ou acquéreurs : la présentation du premier est recopiée** dans l'acte produit (`GabaritWord::repeterComparution()`), avec les verbes au pluriel. « LE VENDEUR » et « L'ACQUEREUR » restent au singulier : ce sont des termes définis pour l'ensemble. Une personne et une société du même côté ne se recopient pas : un avertissement le dit. | Les modèles n'en présentent qu'un de chaque côté, et chaque nature a son propre paragraphe : recopier celui d'une personne pour une société écrirait du faux. |
| 218 | **La date d'un acte de vente est celle de l'acte** : dernière signature, sinon `vente.date_acte`, sinon des pointillés pour le jour ; la procuration a la sienne (`pp.repr_titre_date`). Les quittances restent en pointillés jusqu'au lot 5, qui date les versements. | Le moteur écrivait la date de génération, donc un jour où rien n'a été signé. Les autres types d'actes ne changent pas. |
| 219 | **La clause de faveur (art. 534) et « ET LEURS ACCESSOIRES » se retirent, ne se réécrivent pas.** Passage introuvable dans un modèle retouché : le journal du dossier demande de relire l'acte. | À 5 %, ou pour un autre motif de faveur, la clause serait fausse ; le texte des autres motifs appartient à l'étude. Un retrait manqué en silence laisserait une déclaration fiscale inexacte. |
| 220 | **Les champs manquants sont annoncés avant la génération** (`ActesGeneratorService::champsManquants()`, `ChampsManquantsVente.jsx`) : le serveur remplit les modèles en mémoire et rend ce qui resterait en pointillés. Un avertissement, pas un blocage. | Une seconde liste de champs obligatoires aurait divergé des modèles ; un test vérifie que l'annonce et l'acte produit disent la même chose. |
| 221 | **Le prix de vente se suit à part** (module Vente, lot 5). Table `versements_prix`, onglet « Prix de vente », calcul unique dans `SuiviPrixVente`. Une quittance peut constater un versement : elle prend son montant, sa date et son chèque, et se refait quand il est corrigé, sauf si elle est signée ou reprise à la main. | L'argent va au vendeur : ni un paiement de facture, ni un décaissement. Mêlé à eux, il fausserait la comptabilité du dossier. |
| 222 | **Une date par signataire pour les trois ventes** : `parties.date_signature`, `SignaturesVente`. `dossiers.date_signature_client` reste la date du dernier, vide tant qu'il en manque un. Le mandataire signe pour ceux qu'il représente. | Échéances, date de l'acte et liste des dossiers lisent déjà cette colonne : elles n'ont pas changé. Un dossier signé avant garde sa date commune. |
| 223 | **Bordereau, registre des dépôts et libération des lieux sont sur le dossier**, pas dans le questionnaire. | Une réponse ajoutée après la signature rendrait caduc l'accord signé du client. |
| 224 | **Une vente s'archive sans facture soldée**, mais attend le prix versé (`VTE-IMM`, `VTE-SAN`) et la libération des lieux. Rien n'est exigé des ventes d'avant le module (`pieces_vente_exigees`), ni du prix des meubles. La facturation d'une vente archivée reste ouverte jusqu'à son solde. Les autres actes gardent leur règle. | Demande du cahier des charges. Fermer la facturation à l'archivage aurait rendu la facture impossible à encaisser. |
| 225 | **Rappels des ventes** : `AlertesVente`, même liste à l'écran et dans `ayelema:alerter-ventes` (quotidienne, un rappel par semaine au plus). Délais dans Paramètres > Ventes. La mutation foncière est désactivée pour `VTE-FDS` et `VTE-VEH`. | Les 30 jours viennent du cahier des charges ; les 7 jours d'avance sont un choix par défaut, à régler par l'étude. |
| 226 | **La facture d'une vente est le fichier Excel de l'étude, rempli** (module Vente, lot 6). `FactureVenteService` retouche le XML de la feuille (`resources/factures/`), puis LibreOffice en fait le PDF, dans un profil français à part. Chaque frais copie la rangée du modèle ; une ligne ajoutée copie « Frais de virement ». Sans LibreOffice, le PDF garde l'ancienne présentation et l'écran le dit ; l'Excel reste disponible. | Demande du cahier des charges : présentation identique. Sans bibliothèque nouvelle, qui aurait réécrit les styles. Le profil français fixe l'écriture « 57 500 000 », qui dépendait sinon de la langue du serveur. |
| 227 | **Le choix fait dans « Fiscalité » commande les droits d'enregistrement** : `baremes.taux_reduit`, lu par `Bareme::tauxPour()` pour la facture **et** la démarche. 5 % au tarif normal, 2 % en cas de faveur (article 534). Une proforma qui ne suit plus le questionnaire est signalée, pas refaite. | Le site appliquait 2 % partout. Refaire la note d'office effacerait ce que l'étude y a réglé. |
| 228 | **Les barèmes des trois ventes portent une `cle`** et sont posés par `GrilleVente`, qui ne reprend jamais un barème déjà posé. Les seeders ne touchent plus ces ventes. Les factures existantes ne changent pas. | Une clé survit au changement de libellé, et dit quelle rangée du modèle utiliser. |
| 229 | **Mutation foncière d'un immeuble titré : ligne facultative** (`baremes.facultatif`), ajoutée d'un clic ; la démarche reste ouverte d'office. Plus-value : ligne éteinte, calcul indicatif à l'écran, jamais enregistré. | Points de la section 11 du cahier des charges, à confirmer par l'étude. |
| 230 | **Rouvrir un questionnaire rend la fiche du représentant** (défaut corrigé au lot 3 du module Vente, valable pour tous les actes) : `initialClientLinks()` et `attachPartieIds()` (`partiesPayload.js`) la retrouvent par `representation.representant_id`. | La fenêtre rouvrait une personne représentée sans son représentant : l'enregistrement suivant le détachait, vidait son identité dans l'acte et, pour une ligne de bloc, perdait ses pièces. Une identité déjà effacée ne revient pas seule : désigner à nouveau la fiche. |
| 231 | **Les cases à cocher se relisent en booléens** (défaut corrigé au lot 3, valable pour tous les actes) : `LibellesQuestionnaires::avecCases()`, à la **lecture** de `donnees`, sans réécrire la base. | Un envoi avec fichier (`FormData`) enregistre « 1 » ou « 0 ». « 1 » échouait à `showIf: { equals: true }`, donc le champ dépendant disparaissait, puis sa valeur ; « 0 », vrai en JavaScript, recochait une case décochée. |
| 232 | **Un représentant peut se saisir sans fiche** : « Saisir sans fiche client » ouvre ses champs, et le serveur garde ce qui est tapé (`ClientProjectionService::identiteDuRepresentant()`). Nuance la décision #168. | Le bouton existait et n'ouvrait rien ; et l'enregistrement effaçait `repr_*` pour ne rendre que nom, adresse et numéro de pièce. L'acte sortait en pointillés pour des données pourtant saisies. |
| 233 | **La vente avec titre foncier a ses quatre variantes**, comme les deux autres (complète #209). Vingt-six modèles, dont les pointillés fixes sont devenus des champs ; le contrat répète une ligne par acompte (`versements_suivants`). Les anciens modèles sont éteints par migration, jamais supprimés. | Ils ne prévoyaient que des personnes et un seul acompte, et sept étaient inactifs. Une donnée absente reste en pointillés **et** dans les champs vides. |
| 234 | **La note d'une vente d'immeuble ne porte plus « Timbres fiscaux & rôles » ni l'APIP**, et les timbres et rôles d'une vente se comptent sur l'**acte**, sans la page de garde. Sans titre foncier, la mutation est proposée, jamais comptée d'office (à confirmer par l'étude). | La grille du lot 6 s'ajoutait à l'ancienne, restée active sur le site : doublon facturé. `CompteurPagesActes` ne connaissait que les statuts et la DNSV. |
| 235 | **Une origine de propriété autre qu'un achat est surlignée dans l'acte** (`GabaritWord::surligner()`), en plus de l'avertissement à l'écran. | L'étude n'a pas encore fourni la rédaction ; un avertissement d'écran ne suit pas un acte imprimé. |
| 236 | **Les phrases figées des modèles de vente se corrigent au remplissage** (`RedactionVente::retouchesContrat()`, `retouchesQuittance()`, `retouchesProcesVerbal()`), pas dans les fichiers : origine des fonds, délai de libération selon qui part, pourcentages et « actions » du procès-verbal. Une phrase que le modèle ne porte plus est laissée telle quelle. | Les modèles sont déjà installés sur le site et peuvent y avoir été retouchés : les remplacer aurait demandé une migration et écrasé ces retouches. |
| 237 | **Une quittance sans titre foncier n'atteste que le versement enregistré**, jamais le prix. Sans versement : pointillés signalés ; un seul en attente : c'est le sien ; plusieurs : on demande lequel. La quittance avec titre foncier garde le montant prévu à l'échéancier, avec date et chèque en pointillés. | Elle attestait 1.150.000.000 GNF « pour solde » alors qu'un acompte était seulement prévu. |
| 238 | **Un acte requis absent se dit et bloque la certification** (`ActesRequisService`) pour SOC-MOD, SOC-SAU et SOC-SUC, avec sa raison et un dépôt à la main. La dissolution est signalée sans bloquer. | Les modèles jamais fournis par l'étude n'apparaissaient nulle part : une SAU avec conseil se certifiait sans statuts ni procès-verbaux. |
| 239 | **Les statuts mis à jour portent les nouvelles valeurs quand elles sont des balises** (siège, dénomination, sigle, objet) ; les autres articles (capital, cession, dirigeant) sont énumérés et bloquent jusqu'à confirmation (`StatutsMisAJour`). | Aucun texte juridique inventé, mais plus de copie inchangée présentée comme mise à jour. |
| 240 | **Les phrases figées des modèles de société se corrigent au remplissage** (`RetouchesSociete`) : montant libéré de l'attestation, sigle, accords du conseil et du requérant, insertion de la SA. Même parti que la décision 236. | Les fichiers de l'étude et leur mise en forme restent intacts. |
| 241 | **Un champ vide n'est signalé que si son passage est encore dans l'acte** (`GabaritWord::encorePresentes()`). | Le bulletin d'une société réclamait le domicile de l'actionnaire personne, dont le paragraphe avait été retiré. |
| 242 | **L'acte de dépôt compte dans les timbres et les rôles, et un tarif à la page peut s'appliquer à tous les types d'acte** (Paramètres → Barèmes). Des tarifs différents sont signalés ; l'application ne choisit pas. | Une succursale n'a que son acte de dépôt : ses timbres restaient à 0. Le timbre valait 2 000 ici et 3 000 là. |
| 243 | **Un enregistrement après expiration de la session répond 401 sans rediriger** (`bootstrap/app.php`) ; la page reste en place et une fenêtre propose de se reconnecter dans un autre onglet (`lib/sessionExpiree.js`). | Le 302 vers `/login` gardait la méthode : `PATCH /login`, page 405. En POST, l'écran de connexion remplaçait la saisie. |
| 244 | **Sans modèle, aucun document n'est produit** (`CheminModele`, `DocumentFichier::attendSonModele()`) : l'acte reste sans fichier, « Modèle à téléverser », et aucune lettre n'est créée. | Le document de remplacement écrivait les réponses brutes du questionnaire, téléphone compris, dans un courrier. |
| 245 | **La certification suit le certificateur du dossier tant qu'elle est ouverte, puis garde la personne qui a validé** (`Revision::suivreLeDossier()`, `valider()`). | L'onglet nommait l'ancien certificateur après un changement. Les certifications déjà validées ne sont pas réécrites. |
| 246 | **Un dossier de test porte ses propres séries** (`dossiers.est_test`, « TEST/… ») pour la référence, les actes, les factures et les courriers. Une fois numéroté, il ne redevient pas réel. | Un essai avait consommé six numéros d'actes réels. |
| 247 | **Le mode de paiement d'une quittance est un réglage de l'étude, par moyen** (`TextesQuittance`, Paramètres > Ventes) ; sans texte, des pointillés. La comparution du mandataire vient du contrat. | Le modèle affirmait un chèque de l'office pour un virement. |
| 248 | **Une démarche distingue les pièces du dépôt et celles du retour** (`baremes.pieces_au_depot`, `document_fichiers.au_depot`). Une pièce de dépôt manquante ne bloque pas. | Le titre foncier original était réclamé au retour, à la place du titre mis à jour. |
| 249 | **Un acte déposé à la main n'est jamais refait d'office**, quel que soit le dossier (`DocumentFichier::deposeALaMain()`, garde dans `regenererDocument()`). Si le questionnaire change, la confirmation et le point de certification tombent, et l'acte est « à vérifier ». Les réponses au moment du dépôt sont gardées en empreintes (`document_versions.empreinte_donnees`, `EmpreinteDonnees`). | SOC-2026-0021 : des statuts corrigés (v5) remplacés par l'ancien texte (v6) au premier enregistrement. L'application ne sait pas lire un acte de l'étude : elle signale toute réponse changée, et la nomme, plutôt que d'en taire une. |
| 250 | **Une version antérieure se récupère, en copie** : elle devient une nouvelle version, rien n'est effacé. Le retrait du 2026-11-17 est levé. | La régénération l'aurait défaite ; ce n'est plus le cas (249). Un texte de l'application rappelé (`genere_restaure`) est protégé, mais ne vaut pas correction : ses articles ne peuvent pas être confirmés. |
| 251 | **Un modèle sans fichier Word ne s'active pas**, et une modification étrangère à la forme est refusée à l'enregistrement (`TypeModificationStatutaire::etrangersA()`), pour toutes les formes. Déjà portée par un ancien dossier, elle passe mais elle est signalée et arrête le dossier. | Une SA avait enregistré un « Changement de gérant statutaire » sans un mot. |
| 252 | **La proforma suit le questionnaire et les actes** (`FacturationService::suivreLeQuestionnaire()`, `CompteurPagesActes::suivreLActe()`), tant qu'elle n'est ni émise ni payée. Retouchée, non refaite : montants corrigés, lignes ajoutées et nombre de pages saisi à la main restent. | Les pages n'étaient comptées qu'à l'entrée en Édition : un acte de dépôt ajouté ensuite laissait timbres et rôles à 0. |
| 253 | **Une vente par des héritiers est une troisième nature de vendeur** (`pp.type_personne` = « Héritiers (succession) », VTE-IMM et VTE-SAN). `App\Support\SuccessionVente` lit la succession ; chaque héritier est une partie `heritier`, l'administrateur est l'un d'eux et signe seul. Un héritier désigne sa branche et son représentant **par leur nom** : tout nom perdu ou en double est nommé à l'écran et refusé à la certification. | Le nom est ce que l'étude lit ; un identifiant caché aurait rendu l'erreur invisible. |
| 254 | **Un mineur sans représentant, ou dont le représentant n'a pas justifié ses pouvoirs, arrête la certification** ; seul le notaire du dossier lève ce blocage, avec un motif, pour les mineurs présents ce jour-là (`dossiers.mineurs_autorises`). L'année seule est jugée au 31 décembre, un âge inconnu est signalé de même. ⚠️ La règle guinéenne sur la vente du bien d'un mineur n'est **pas** écrite : elle attend Maître Bah. | `ControlesSuccession`. Une règle inventée serait pire qu'absente. |
| 255 | **Les quatorze modèles « vendeurs héritiers » existent sans fichier et restent actifs** : l'acte s'affiche « Modèle à téléverser ». Un modèle qui décrit le vendeur ne sert jamais de repli (`ModeleActe::applicablePour()`). Passer un dossier d'un vendeur à des héritiers retire l'ancien texte du contrat, gardé dans l'historique. | Un contrat au nom d'un seul vendeur, produit pour treize héritiers, se verrait trop tard. |
| 256 | **Un bloc peut en contenir un autre** (`${branches}` et `${branches.membres}`), sur un seul niveau : le premier clonage suffixe `#1`, le second `#1#2`. Tout ce qui ôte un rang doit ôter les deux (`GabaritWord`, `ChampsVides`). Les rangs courent des héritiers directs aux branches, puis aux acquéreurs. | `ActesGeneratorService::remplirBlocRepetable()`. |
| 257 | **Une naissance connue par l'année s'écrit « en … », pour toutes les ventes ; une date de pièce absente retire son morceau de phrase, pour les seules ventes par des héritiers** (`RedactionSuccession::accordsIdentite()`). | Les ventes ordinaires gardent leurs pointillés : l'étude a demandé qu'elles ne changent pas. `VenteOrdinaireInchangeeTest` compare leurs actes à une empreinte prise avant. |
| 258 | **Une pièce commune se demande à une seule ligne d'un bloc** (`Partie::PIECES_PAR_LIGNE`, servi en `parLigne`) : jugement, procès-verbal fourni et pièces du bien à l'administrateur, jugement de branche à son premier membre. Déposée, elle reste chez qui la porte. | Sinon treize héritiers doivent treize titres fonciers, et changer d'administrateur redemande tout. |

---

## 9. Problèmes connus & solutions

### ✅ Résolus

| Problème | Solution |
|----------|----------|
| `npm install` échoue — conflit peer deps | `npm install --legacy-peer-deps` |
| `vite build` échoue — rolldown binding manquant | `npm install --legacy-peer-deps "@rolldown/binding-win32-x64-msvc@1.1.2"` |
| `./bootstrap` introuvable au build | Créer `resources/js/bootstrap.js` |
| `composer run dev` crashe à cause de pail (pcntl manquant Windows) | Supprimé `php artisan pail --timeout=0` du script `dev` dans `composer.json` |
| 404 sur `/dossiers/{ref}` et `/dossiers/{ref}/revision` | `show(string $reference)` ne correspond pas au paramètre de route `dossier` — corrigé en `show(Dossier $dossier)` |
| 404 sur `/dossiers/nouveau` | URL incorrecte — la route est `/dossiers/create`. Corrigé dans AppLayout, Dashboard, Dossiers/Index |
| 404 sur `/revisions`, `/modeles`, `/courriers`, `/parametres/baremes` | Pages React manquantes — créées |
| `authorize()` undefined sur Controller | `DossierController` n'héritait pas du trait `AuthorizesRequests`. Ajouté `use \Illuminate\Foundation\Auth\Access\AuthorizesRequests` |
| `groupBy('categorie')` → TypeError sur enum comme clé | `TypeActe.categorie` casté en enum → `groupBy(fn($t) => $t->categorie->value)` |
| `StoreDossierRequest::authorize()` excluait Notaire | `peutOuvrir()` → remplacé par `$this->user()?->can('create', Dossier::class)` |
| `can.update` toujours false sur grille de révision (nouveau dossier) | `new Revision()` sans dossier → policy retourne false. Corrigé : `can('reviser', $dossier)` via `DossierPolicy::reviser` |
| `creerDossier` false pour Notaire dans la sidebar | `peutOuvrir()` excluait Notaire → `HandleInertiaRequests` utilise désormais `$user->can('create', Dossier::class)` |
| Sauvegarde grille partielle → 422 | `etat` validé comme `required` mais les points non évalués ont `null` → changé en `nullable` + `continue` si null |
| Toutes les pages affichaient des données factices | Réécriture complète de 6 pages pour utiliser `usePage().props` |
| Boutons d'action sans handler (Create, Revision, Formalites) | Ajout de `router.post/put/patch` dans les composants |
| PhpWord `RuntimeException: Failed to create` sur Windows | `mkdir()` natif PHP avec `DIRECTORY_SEPARATOR` au lieu de `Storage::makeDirectory()` — PhpWord requiert un chemin absolu avec séparateurs natifs |
| `SQLSTATE: Table 'lignes_factures' doesn't exist` | `LigneFacture` model utilisait la convention `ligne_factures` — ajouté `protected $table = 'lignes_factures'` explicitement |
| Téléchargement `.docx` renvoie un fichier `.htm` | Double préfixe `public/public/` dans le chemin — corrigé en utilisant `storage_path('app/public/' . $doc->chemin)` |
| Téléchargement sans extension de fichier | `response()->download()` avec paramètre `$filename` explicite incluant `.docx` |
| `TemplateProcessor` "File not found" | Modèle cherché dans `public/` au lieu de `storage/app/private/` — corrigé avec `Storage::disk('local')->path($storagePath)` |
| Variables `${soc.denomination}` non remplacées | Champs questionnaire utilisaient des IDs courts (`denomination`) sans préfixe (`soc.denomination`) — mis à jour dans `questionnaires.js` |
| `${date_acte_lettres}` non remplacée dans les modèles | Variable non générée dans `ActesGeneratorService` — ajout de `datEnLettres()` private method + appel dans `remplirInfosDossier()` |
| **Toute date française à jour > 12 refusée, et jour ≤ 12 inversé en silence** (2026-09-09) | Deux modales postaient `JJ/MM/AAAA` vers des colonnes castées `date`, où PHP lit du **mois/jour américain** : `strtotime('13/05/1985')` échoue (la règle `date` refusait donc une date valide), et `01/04/1985` devenait le **4 janvier**, enregistré sans la moindre erreur. 7 dates de 3 fiches réinversées par migration, avec témoin `dates_a_confirmer` affichant les deux lectures. Voir décision #40 |
| **Un acte imprimait `1970-02-05T00:00:00.000000Z`** (2026-09-09) | La projection déposait l'horodatage de l'API dans `donnees`, où la convention est `JJ/MM/AAAA` — et les variantes `_jma` / `_lettres` n'étaient alors **pas dérivées du tout**, faute de reconnaître le format. Corrigé dans les deux sens et pour les deux entités (client et société). `FormatsDatesTest` interdit désormais toute date ISO dans `donnees` |
| **Une fiche client relue affichait ses trois dates vides** (2026-09-09) | `isoDateToFR` exigeait exactement `AAAA-MM-JJ` et rendait une chaîne vide sur l'horodatage que Laravel sérialise pour une colonne castée. La valeur était bien en base, invisible à l'écran |
| **Page blanche : constante utilisée avant sa déclaration** (2026-09-09) | `SITUATIONS_MATRIMONIALES` était déclarée **sous** les littéraux de schéma qui la consomment — or ils s'évaluent à l'initialisation du module : zone morte temporelle, « Cannot access before initialization ». ⚠️ **`vite build` ne l'attrape pas** (erreur d'exécution, pas de compilation) : un test de `ListesMatrimonialesTest` scanne désormais le fichier |
| **Tout enregistrement du questionnaire renvoyait 500** (2026-09-10) | `DossierController::updateQuestionnaire` ne capturait pas `$projection` dans sa closure `DB::transaction` : `ErrorException`, transaction annulée, **saisie perdue**. Aucun test HTTP ne couvrait cette route — le premier écrit l'a exposé immédiatement |
| **`gerant_entrant.*` sans cascade géo** (2026-09-10) | Bloc **dérivé** de `GER_FIELDS` par substitution de préfixe : ses champs géo existaient sans être écrits nulle part, donc absents de `TRIPLETS_GEO`. On y saisissait une commune en texte libre à côté d'un bloc qui proposait le référentiel. Une dérivation n'inscrit pas ses champs d'elle-même |
| **504 sur toutes les dépendances Vite** (2026-09-09) | `node_modules/.vite` supprimé **pendant** que le serveur de développement tournait : il ne recrée son cache qu'au démarrage, donc tout répond « Outdated Optimize Dep » jusqu'au redémarrage, et aucun rechargement de page n'y remédie. Consigné dans `CLAUDE.md` |
| Sections Société/Associé/Gérant absentes dans Create.jsx | Boucle `.map((field) =>` sans gestion du prop `section` — corrigé avec `React.Fragment` + détection `field.section` par comparaison d'index |

### ⚠️ À surveiller

| Sujet | Détail |
|-------|--------|
| **La règle d'avancement d'étape est écrite en 3 endroits** | `DossierStepService::verifierPrerequis()` (l'autorité), `DossierController::index()` → `peutAvancer` (bouton de la liste) et `getStepBlockers()` dans `Dossiers/Show.jsx` (fiche). Les deux `match` PHP sont exhaustifs et lèveront une erreur si une étape est ajoutée ; **`getStepBlockers()` est en JavaScript et n'a aucun filet** — c'est le point faible restant. Modifier un prérequis exige de toucher les trois. `AvancementEtapesTest` couvre les deux premiers ; à terme, exposer les blocages depuis le serveur supprimerait le troisième. **Partiellement fait le 2026-09-28** : les règles métier (`ReglesSocieteService`, `ReglesRepresentationService`) sont désormais calculées par le serveur et rendues telles quelles par le JS (`DossierStepService::anomaliesMetier()` → prop `blocantsMetier` → `CIBLES_BLOCANTS`), donc **plus jamais réécrites en JavaScript**. Les cinq blocages structurels (objet, notaire, certificateur, pièces, accord) restent recalculés côté client : ils portent des ancres et des libellés d'action, et les migrer élargissait la passe sans nécessité |
| **Retirer un cas d'enum casté exige une migration de données** | Le cas `StatutFormalite::Cloture` a été retiré sans migrer les lignes : 14 formalités ont gardé la valeur `cloture`, et le cast Eloquent levait un `ValueError` → **500 sur la fiche dossier**. Corrigé le 2026-08-04. Avant de retirer un cas de `StatutFormalite`, `EtapeDossier`, `StatutRevision` ou `RoleUtilisateur`, vérifier `SELECT DISTINCT <colonne>` en base et prévoir la bascule. Un `match` exhaustif protège le code, pas les données déjà écrites |
| **Les restrictions d'étape sont aussi réparties sur 3 couches** | La `DossierPolicy` (qui peut agir, et quand), les `FormRequest` (quels champs sont acceptés) et les contrôleurs (quelle ability est invoquée). Un champ retiré d'une requête sans que la policy suive — ou l'inverse — laisse un trou : c'est précisément ce qui s'était produit avec les dates de signature, acceptées par `UpdateDossierRequest` alors qu'aucune ability n'en contrôlait le moment. `RestrictionsEtapesTest` teste les trois couches ensemble (ability **et** appel HTTP réel), ce qui est le seul moyen fiable de détecter la désynchronisation |
| `DEFAULT_GROUPES` dans Revision | 3 groupes statiques utilisés si pas de `RevisionGrille` en DB pour le type d'acte. Normal pour l'instant |
| Pages Auth (Login/Register) | Utilisent encore `GuestLayout` de Breeze — design non unifié, fonctionnel |
| `recharts` installé | Non encore utilisé — prévu pour graphiques dashboard (module futur) |
| Importation `@/components/*` vs `@/Components/*` | **227 imports en minuscules** face au dossier réel `Components/`. Windows étant insensible à la casse les deux fonctionnent, mais Vite tient alors **deux identités de module** pour le même fichier — ce qui a déjà provoqué deux invalidations HMR manquées (export `DialogBody` introuvable, régime matrimonial rendu depuis l'ancien module). **Sur Linux, le déploiement échouera.** Chantier non entrepris : normaliser 227 imports touche presque tous les fichiers. Les fichiers créés ou refondus depuis le 2026-09-10 emploient `@/Components/*` |
| Aperçu PDF d'un `.docx` non implémenté | ⚠️ **Ligne précisée le 2026-09-10** : elle laissait croire qu'aucun PDF n'était produit. Deux documents **sont** rendus en PDF par dompdf — le reçu de paiement (`RecuPdfService`), la fiche de recueil (`FicheRecueilPdfService`) et depuis ce jour la note de frais (`FacturePdfService`). Ce qui manque est la **conversion d'un `.docx` en PDF** (actes générés depuis les gabarits Word), qui exigerait LibreOffice headless ou un service tiers. L'aperçu `.docx` dans le navigateur, lui, fonctionne côté client depuis le 2026-07-24 (`docx-preview`) |
| 63 modèles `.docx`/`.doc` bruts dans `Documents reçus/` | Non normalisés (pointillés/MAJUSCULES) — inutilisables tels quels par `ActesGeneratorService`. Un seul fichier de référence normalisé (`STATUTS_SARLU_balises.docx`). Voir `Analyse_et_Prompt_Generation_Modeles_Ayelema.md` |
| Blocs `cr.*` / `fac.*` absents de `questionnaires.js` | Documentés dans l'analyse mais pas de formulaire frontend — les courriers de transmission et factures détaillées ne peuvent pas encore être générés depuis un questionnaire dédié |
| `BienImmobilier` n'a **aucune table**, `Banque` en a une mais sans CRUD | ⚠️ **Ligne corrigée le 2026-09-10** : elle affirmait que les deux tables existaient. `bien_immobiliers` est **absente de la base** — le modèle et ses casts (`tf_date`, `date_prise_effet`) existent sans migration, et rien n'écrit dedans : les données de bien vivent uniquement dans `questionnaires.donnees` (`bien.*`, `bail.*`), consommées directement par `ActesGeneratorService`. `banques` existe mais n'est alimentée qu'en creux par le questionnaire. **`Client` (2026-08-03) et `Societe` (2026-08-11) sont sortis de cette liste** |
| Une fiche société ne se corrige nulle part hors d'un dossier | L'écran du registre existe (`/societes`) et permet de consulter, filtrer et constater une radiation — mais pas de **corriger**. C'est voulu : une modification statutaire est l'objet d'un dossier (décision 79). ⚠️ **Conséquence assumée, et gênante** : l'avertissement « immatriculée — RCCM absent du registre » n'a **aucune sortie**. Les 5 fiches concernées attendent soit le retour d'une formalité ({@see DonneeAuRetour}), soit leur prochain dossier. Une saisie étroite limitée aux **identifiants délivrés par une autorité** — RCCM, NIF, date d'immatriculation, qui ne sont pas des décisions statutaires — reste à arbitrer |
| Pas de compteur « anniversaires du jour » dans la barre latérale | Écarté sciemment : les trois badges existants (certifications, formalités, factures) sont de simples `count()` SQL, alors qu'un anniversaire se reconnaît à son jour-mois — donc par un parcours PHP des clients datés, **à chaque page de l'application**. Invisible sur 4 clients, piégeux sur un répertoire qui grandit. Le jour où l'étude le voudra, il viendra avec la colonne calculée indexée qui le rend gratuit |
| La liste des associés n'est jamais mise à jour après une cession | `Societe::associesConnus()` interroge les `parties` du dossier de **constitution** ; `SocieteMutationService` ne porte que le gérant au registre, et `modif.repartition_apres` reste dans les `donnees` du dossier de modification. Le rattachement d'office (décision 66) propose donc l'associé **d'origine** sur une société qui a cédé ses parts — d'où la mention « vérifiez qu'elle intervient toujours à ce titre » affichée à côté. Fermer vraiment la boucle demanderait de porter la répartition au registre, donc de décider où vit la composition du capital |
| Président de SAS et PCA/DG de SA ne sont pas des `Partie` | Ce sont des champs plats (`soc.president_nom`, `soc.pca_*`), sans `clientRole` : ils n'ont pas de fiche client, n'apparaissent pas dans « Personnes connues de cette société » et ne peuvent pas être rattachés d'office. `Societe::ROLES_DIRECTION` les cite pourtant pour calculer le dirigeant — il ne les trouve que via les rares dossiers où quelqu'un les a saisis comme partie. Les rendre liables demanderait de leur donner un `clientRole`, donc de revoir les questionnaires SAS/SASU/SA |
| `societes.direction` n'est écrite par presque rien | **Mesuré le 2026-09-30 : nulle sur 14 fiches sur 14.** Seuls `SocieteMutationService` (gérant) et `SocieteCycleVieService` (liquidateur) y écrivent, et aucun dossier n'est encore passé par là. `gerantActuel()` contourne déjà par repli sur le dossier d'origine, `liquidateurActuel()` **non** et rend `null`. Sixième colonne de la famille « écrite nulle part » — à alimenter par un backfill ou à déclarer morte |
| Les deux champs ajoutés au questionnaire de dissolution portent `publicIntake: true` | `soc.duree` et `soc.date_constitution` suivent les sept champs `soc.*` voisins, tous exposés au formulaire client. Demander à un client la date d'immatriculation d'une société que l'étude a immatriculée n'a pas de sens — mais l'incohérence porterait sur le **bloc entier**, `soc.rccm` compris (déjà signalé). À trancher d'un coup, pas champ par champ |
| Les 6 modèles d'actes de `SOC-MOD` sont inactifs | Les gabarits `.docx` (acte de cession, PV d'AGE, statuts mis à jour, DNSV, déclaration RCCM, page de garde) ne figurent pas dans `Documents reçus/` — seules les 2 lettres de transmission existent. Les entrées sont seedées `est_actif = false`, prêtes à recevoir leur fichier depuis *Modèles d'actes*. **Exception depuis le 2026-08-11** : `statuts_maj` est produit malgré son modèle inactif dès que la société a déposé ses statuts en `.docx` (gabarit hérité) |
| Les pièces de société sont à cocher dans chaque dossier | Conséquence assumée du choix de les inventorier : la vérification de clôture est par dossier, donc les mêmes statuts se recochent à chaque modification de la société. Correct sur le fond (chaque clôture atteste que *ce* dossier a été contrôlé) mais répétitif — à revoir si l'étude enchaîne beaucoup de modifications sur une même société |
| ~~`SOC-DIS` n'exige pas de dossier constitutif~~ — **résolu le 2026-09-30** | L'entrée était périmée : `verifierDissolution()` appelle `verifierPiecesConstitutives()` depuis la reprise de la dissolution, et l'étude a confirmé que c'est le comportement voulu. Une société entrée « hors registre » reste donc bloquée tant que ses statuts et son extrait RCCM ne sont pas versés — en modification **comme** en dissolution |
| Migration `migrate_signature_etapes_to_formalites` irréversible | Pas de `down()` — si des dossiers étaient en étape signature avant le 2026-07-03, leur état précis (client vs notaire) est perdu, ils sont tous en `formalites` maintenant |
| Routes `parametres/apparence` et `parametres/grilles` présentes dans `web.php` | Non vérifié si les pages React correspondantes existent et sont branchées (`Setting` pour apparence, UI d'édition de grille de révision) — à confirmer avant de s'y fier |
| ~~Worker de queue requis en production (2FA/notifications)~~ | ⚠️ **Ligne périmée, corrigée le 2026-08-03** : aucune notification n'est `ShouldQueue`, elles partent toutes en synchrone (mail inclus), et le temps réel ne dépend plus du worker depuis la décision #31. Ce qui manquait réellement, c'était le **scheduler** (ligne suivante) |
| **Scheduler requis** pour les alertes d'échéance et de formalité | `ayelema:alerter-echeances` / `ayelema:alerter-formalites` sont la **seule** source de ces notifications. En dev : `schedule:work` est désormais dans `composer dev`. **En production : un cron `* * * * * php artisan schedule:run` est indispensable** — sans lui, aucune alerte d'échéance ne part jamais, silencieusement. À vérifier avec `php artisan ayelema:notifications-diagnostic` |
| Worker de queue toujours utile en production | Plus pour les notifications, mais pour les `Mailable` explicitement `->queue()` (`DemandeLienMail`). Un `queue:work` sous supervisor reste recommandé ; sa présence se vérifie via le compteur « Jobs en attente » du diagnostic |
| Envoi de mail synchrone | Une latence ou un timeout SMTP ralentit la requête HTTP qui déclenche l'événement (l'action métier aboutit quand même, l'erreur est capturée par `NotificationService::envoyer()`). À revoir si un événement doit notifier un pool large — voir décision #28 |
| `otp_enabled` désactivé par défaut | Ne pas l'activer dans `Parametres > Sécurité` sans avoir testé un envoi SMTP réel au préalable (`Mail::raw` via tinker) — sinon tous les comptes se retrouvent bloqués hors du système au prochain login |
| Push "temps réel" via Pusher ≠ push hors-ligne | Le mécanisme actuel (Echo + `Notification` API) ne fonctionne que navigateur ouvert (onglet actif ou arrière-plan) — pas de notification si le navigateur est complètement fermé. Voir décision #27 si un vrai push hors-ligne devient nécessaire |
| Pas de "renouvellement forcé" du mot de passe | `Password::defaults()` ne s'applique qu'aux nouveaux mots de passe saisis (inscription, reset, changement) — les mots de passe déjà en base avant cette politique ne sont ni vérifiés ni forcés à la mise à jour |
| 117 fichiers orphelins dans `storage/app/public/dossiers/*` (hérités d'avant le module GED) | Recensés par `php artisan ayelema:ged-lister-orphelins` le 2026-07-24, **jamais supprimés automatiquement** — à traiter manuellement avec `--supprimer` une fois la bascule GED validée en conditions réelles |

---

*Dernière mise à jour : 10/09/2026 (nuit) — **Tenable sur téléphone, et Conakry remis d'aplomb.** Trois signalements. (1) Les quartiers étaient restés accrochés à l'ancien découpage : la réforme de 2024 a scindé Ratoma en Ratoma + Lambanyi + Sonfonia et Matoto en Matoto + Gbessia + Tombolia, si bien que **« Lambanyi » et « Sonfonia » existaient à la fois comme communes de Conakry et comme quartiers de Ratoma** — un même nom pour deux niveaux du même endroit. Le fichier versionné déclare désormais les 50 quartiers de Conakry, et `--corriger` réconcilie : **retiré si le nom n'est employé nulle part, seulement désactivé s'il l'est** (il figure peut-être déjà dans un acte, et le référentiel ne porte aucune clé étrangère vers eux). ⚠️ **Rien n'est déplacé d'une commune à l'autre** : répartir les quartiers entre les six communes issues du découpage exige l'annexe de la loi L2024/003, et rattacher au hasard mettrait une fausse adresse dans un acte authentique. Le dry-run a par ailleurs révélé que « Dapompa », que je prenais pour une faute de frappe, avait été **saisi par l'étude** : la commande le préserve et le signale. (2) `h-screen` vaut `100vh`, la hauteur de l'écran barre d'adresse masquée — plus grande que la zone visible, d'un écart variable selon l'appareil, d'où « sur certains écrans ça loge, sur d'autres non ». Avec `overflow-hidden` sur la racine, ce qui dépassait n'était pas rattrapable par défilement et passait sous la barre d'état. Passage en **`dvh`**, socle CSS compris — `html { height: 100% }` se résolvait lui aussi sur la grande fenêtre — et **marges d'encoche** déclarées une fois, inoffensives sur un écran sans découpe grâce au repli `env(…, 0px)`. (3) Sous 16 px, iOS agrandit la page à la mise au point d'un champ **et ne la réduit pas ensuite** : d'où le tableau de bord zoomé après connexion. Une règle CSS unique porte les contrôles à 16 px sur petit écran — un correctif par composant aurait manqué les 53 contrôles bruts répartis dans 31 fichiers. `maximum-scale=1` est écarté : il désactiverait le pincement pour zoomer sur un outil où l'on relit des actes. Trouvé en mesurant : **la page GED n'avait aucune hauteur**, `theme(spacing.header)` étant employé sans que le token existe — Tailwind ne générait pas la classe, en silence. Décision #45, 17 tests, chaque garde-fou éprouvé en réintroduisant le défaut qu'il surveille. **Suite complète : 493 tests, 485 passent** — les 8 échecs restants sont antérieurs et documentés en §9.*

*Mise à jour précédente : 10/09/2026 (après-midi) — **Le référentiel des lieux : chargé une fois, et conforme au découpage réel de la Guinée.** Deux signalements dans la même capture. (1) La cascade se faisait sentir : `LieuSelect` interrogeait le serveur **par champ et par changement de parent**, soit jusqu'à **18 requêtes** à l'ouverture d'un questionnaire de modification. C'était une multiplication, pas un volume — le référentiel entier ne pèse que **16,5 Ko** (3,1 Ko compressé) pour 447 lieux. Il part désormais en une seule réponse, mise en cache avec un `ETag`, et une **promesse au niveau du module** fait que le premier champ monté charge pour les dix-sept autres — vérifié à 1 requête pour 18 montages. Le motif n'est pas inventé : le formulaire public d'intake recevait déjà le référentiel dans ses props, faute de point d'entrée exposable à un tiers. Corollaire trouvé au passage : un lieu ajouté n'apparaissait que dans le champ qui l'avait créé, les autres servant la liste d'avant. (2) Le référentiel était en retard d'une réforme : **39 préfectures et 353 communes** remplacent 34 et 39, dont les **13 communes de Conakry** de la loi L2024/003/CNT du 18 janvier 2024 — **Lambanyi**, la commune de l'office, ne figurait pas au référentiel alors que l'adresse de l'étude l'imprime, et Boké n'avait qu'une commune au lieu de dix. L'import (`ayelema:lieux-importer`, dry-run par défaut) travaille sur un fichier **versionné et non téléchargé à l'exécution**, trace la provenance de chaque lieu (colonne `source`), et **complète sans jamais réécrire** ce que l'étude a saisi ou corrigé. Le dry-run a évité trois doublons de préfecture, GeoNames nommant trois ADM2 « Préfecture de Dubréka » quand les autres portent un suffixe anglais. ⚠️ **Les 4 142 quartiers du pays ne sont pas livrés** : aucune source exploitable ne les couvre — OCHA/HDX ne descend à ce niveau que pour Conakry, GeoNames n'a aucun `PPLX` pour la Guinée — et un quartier inventé partirait dans un acte authentique. Même doctrine que pour les régimes matrimoniaux. Décision #44, 51 tests entre `ReferentielLieuxTest` et `LieuxTest`. **Suite complète : 476 tests, 468 passent** — les 8 échecs restants sont antérieurs et documentés en §9.*

*Mise à jour précédente : 10/09/2026 — **Un seul moteur de champ de questionnaire, et une règle de travail pour ne plus le refaire.** Le rendu des champs était recopié dans trois écrans (assistant de création, modal « Modifier le questionnaire », intake public) et **quatre comportements de suite** n'avaient été implémentés que d'un côté : `checkbox_group`, la cascade géo, `readonly` (le champ « Pays » restait modifiable dans l'assistant alors qu'il était verrouillé ailleurs), puis la cohérence des dates — absente partout. Aucun test ne pouvait l'attraper : il n'y avait pas de règle à vérifier, mais trois implémentations toutes « justes » chez elles. `ChampQuestionnaire.jsx` devient le détenteur unique (313 lignes contre ~380 triplées), `PariteRenduQuestionnaireTest` **crée la règle** manquante — aucun écran ne peut redéclarer un `field.type ===`, et tout type déclaré doit être traité par le moteur — et `CLAUDE.md` porte la consigne demandée par l'étude : chercher les autres détenteurs d'une règle, les **mesurer**, et les traiter dans la même passe. Cette recherche a immédiatement rapporté deux défauts invisibles autrement : `gerant_entrant.*`, bloc dérivé de `GER_FIELDS` par substitution de préfixe, n'était dans aucun triplet géo et n'avait donc **aucune cascade** ; et `updateQuestionnaire` ne capturait pas `$projection` dans sa closure de transaction, ce qui faisait échouer **tout enregistrement du questionnaire** — transaction annulée, saisie perdue, 500 à l'écran. Le serveur cesse par ailleurs de tout accepter (`CoherenceDonneesService`), sur la cohérence entre dates **seulement** : la visibilité d'un champ dépend des `showIf` du schéma, qui vit en JavaScript, et l'exiger côté serveur imposerait de dupliquer ce schéma. Décisions #41 à #43, 26 tests. Précédemment (09/09) — **le format des dates : cinq défauts, une seule cause.** Signalé comme « une pièce annoncée expirée alors qu'elle est valable jusqu'en 2027 ». PHP lit `JJ/MM/AAAA` comme du mois/jour américain : `13/05/1985` faisait échouer `strtotime` et la règle `date` **refusait une date valide**, tandis que `01/04/1985` devenait le 4 janvier, enregistré sans erreur. Trois défauts adjacents, non signalés et plus graves : les actes imprimaient `1970-02-05T00:00:00.000000Z` (la projection déposait l'horodatage de l'API dans `donnees`, et les variantes `_jma`/`_lettres` n'étaient alors pas produites), une fiche relue affichait ses trois dates **vides**, et une constante déclarée sous son usage rendait la page blanche — que `vite build` ne signale pas. Le contrat des deux formats est désormais énoncé en tête de `lib/dates.js` et **exécutable** : `FormatsDatesTest` interdit toute date ISO dans `donnees`. Reprise mesurée : 3 fiches, 7 dates réinversées (jour ≤ 12 seulement — au-delà l'inversion était impossible), témoin `dates_a_confirmer` donnant les **deux lectures** et levé au premier enregistrement. Décision #40, 19 tests écrits au format que l'interface envoie réellement — ce qui manquait aux tests existants, écrits en ISO. Précédemment (12/08) — **référentiel des lieux et listes matrimoniales fermées.** Le régime matrimonial était en saisie libre : quatre orthographes pour deux régimes, dont « Communaté de bien » que les modèles Word reprenaient dans les actes. La cascade ville → commune → quartier remplace la saisie libre à dix endroits (table `lieux` auto-référençante, unicité relative au parent). Complété le 10/09 par ce qui manquait à l'usage : **valider** un lieu est devenu un geste à part entière — seul un renommage levait `a_verifier`, laissant l'étude devant 53 quartiers marqués sans recours — et surtout le vrai blocage a été nommé : **33 des 39 communes n'ont aucun quartier** alors que le quartier est obligatoire dans 11 déclarations, ce que le champ et le blocant disent désormais explicitement au lieu de proposer une liste vide. Décision #42, 28 tests. **Suite complète : 456 tests, 448 passent** — les 8 échecs restants sont antérieurs et documentés en §9.*

*Mise à jour précédente : 05/08/2026 — **Intégration des règles de gestion notariales** (`Regles_Gestion_Plateforme_Notariale.docx`, CR juillet 2026). Onze jeux de règles légales et tarifaires, dont aucune n'était appliquée : `soc.forme` n'était qu'une liste de sept choix sans conséquence. Capital minimum, formes unipersonnelles, classification capitaux/personnes, unicité de dénomination, commissaire aux comptes, PV d'assemblée, capacité juridique des mineurs, impact et documents des modifications statutaires, tarifs DGI et greffe — toutes appliquées, les six premières de façon **bloquante** (décision #39). Deux constats ont changé la conception : la forme juridique se déduit du **code du type d'acte** et non du questionnaire (les 10 dossiers réels n'ont pas de `soc.forme` — ma première version les bloquait tous), et le PV d'assemblée était **facultatif de fait**, la pièce s'appelant « Déclaration RCCM *ou* PV ». `clients.prenom_nom` scindé en nom de famille et prénoms pour la mise en capitales exigée, avec accessor et mutateur de compatibilité (décision #38). 25 tests, un par règle. Précédemment — **réintroduction de l'étape Initialisation.** La création déposait le dossier directement en Édition, où `verifierEdition()` cumulait « constituer le dossier » (objet, intervenants, pièces des personnes, accord signé du client) et « produire les actes » — et les actes étaient générés dès la création, donc sur un questionnaire que le client n'avait pas validé. Le workflow compte désormais **7 étapes** : on atterrit sur l'onglet Informations d'un dossier en Initialisation, et les actes sont produits au passage en Édition, sans jamais écraser un acte corrigé à la main. Le questionnaire, les parties et l'accord ne se modifient plus qu'en Initialisation. Double contrôle conservé à la sortie d'Édition pour les 3 dossiers antérieurs qui y sont déjà — vérifiés bloquants sur la base réelle. 4 tests ajoutés, 3 réécrits. Précédemment — **francisation de l'interface** : l'application n'avait aucun dossier `lang/` et tournait en locale `en` — l'écran de connexion affichait « The email field is required. » Paquet `lang/fr` complet (validation avec les ~110 libellés métier des champs, auth, mots de passe, pagination, `fr.json` pour les e-mails), locale et fallback en `fr` jusque dans les défauts de `config/app.php`, et pages d'erreur 403/404/419/429/500/503 traduites et contextualisées. Carbon suit la locale, ce qui francise les alertes d'échéance. 6 tests, dont la non-divulgation de l'existence d'un compte. Et **statut du dossier plus visible** : étiquette avec pastille et position dans le workflow (« Formalités 4 / 6 »), présente aussi dans la carte d'en-tête ; **Clôture passe en dernier onglet** après Facturation, et son badge — qui lisait encore `est_requis`, colonne vidée par la refonte, et affichait donc toujours 0 — compte désormais les pièces restant à vérifier. Précédemment — **correctif d'un 500 en production** : 14 formalités portaient encore `statut = 'cloture'`, valeur retirée de `StatutFormalite` sans migration de données — le cast Eloquent levait un `ValueError` et la fiche de 4 dossiers était inaccessible. Détecté en testant les pages sur la base réelle, pas par les tests (base neuve). Et **audit des restrictions d'étape, toutes étapes.** Le défaut était systémique : plusieurs abilities encodaient *qui* peut agir mais pas *quand*. Le plus grave : `updateQuestionnaire` n'était gardé que par `update`, donc le questionnaire restait modifiable jusqu'à l'Expédition **et l'action régénère les actes** — une certification validée pouvait porter sur un contenu réécrit après coup. Deux abilities nouvelles (`modifierQuestionnaire`, Édition seule ; `enregistrerSignatures`, étape Signature seule, avec action et route dédiées après extraction des dates de `UpdateDossierRequest` où elles étaient effaçables à toute étape). Ordre d'évaluation uniformisé — gel → étape → rôle (décision #38) — sans uniformiser mécaniquement : `update` reste légitime à toutes les étapes ouvertes. Trois manques adjacents comblés : `ClientPolicy` (aucune autorisation n'existait sur des actions qui régénèrent les actes de tous les dossiers liés), cloisonnement de la liste des courriers et de ses compteurs, parties non modifiables après certification. 16 tests, dont un garde-fou de structure vérifiant que chaque étape est refusée par au moins une ability. Précédemment — **la clôture passe de la configuration à l'inventaire.** L'approche « documents obligatoires déclarés par type d'acte » (`obligatoire_cloture`, page `Paramètres > Clôture`) est **abandonnée** : elle dupliquait une vérité que le workflow produit déjà, et pouvait la contredire. L'onglet Clôture affiche désormais l'**inventaire complet** du dossier — toutes les pièces de toutes les étapes, rangées en six rubriques canoniques dérivées de leur origine — que le notaire ou le formaliste vérifie pièce par pièce avant de clôturer (table polymorphe `cloture_verifications`, décision #36). Sur `SOC-2026-0009`, l'ancien écran montrait 5 éléments là où le dossier compte 19 pièces. La GED adopte le même rangement (dossier > rubrique), ce qui y fait entrer courriers et reçus, jusqu'ici absents. Point délicat traité : `est_requis` est une colonne surchargée — notion morte sur les actes et courriers, vivante sur les pièces de parties et de formalités où elle signifie « pièce à fournir » ; la migration de nettoyage filtre sur `documentable_type`. 19 nouveaux tests, 3 tests d'avancement réécrits. **Audit des restrictions de l'étape** dans la même passe : rien ne figeait un dossier clôturé — un administrateur pouvait le modifier, régénérer ses actes ou le supprimer, un comptable y enregistrer un paiement (`gererFacturation` n'avait aucun contrôle d'étape), et l'inventaire d'un dossier clos restait décochable. `DossierPolicy::estFige()` (décision #37) refuse désormais toute modification de contenu, **avant** le raccourci administrateur, puisqu'il s'agit de l'état du dossier et non d'une permission. Précédemment — **visibilité des conditions bloquantes** : la carte « Accord client », prérequis obligatoire pour quitter l'Édition, était reléguée en bas de l'onglet Informations ; extraite en composant dédié (`AccordClientCard`), placée **en tête** de l'onglet, rendue autonome (imprimer la fiche + téléverser l'accord depuis la carte) et signalée comme bloquante quand elle est en attente. Les blocages listés dans l'en-tête sont désormais **cliquables** et mènent à la section où agir. Précédemment — **audit des prérequis d'étape** : 3 divergences trouvées entre le serveur et les deux miroirs frontend (bouton « Avancer » actif à tort en Expédition, deux prérequis d'Édition omis sur la fiche, ancienne règle d'Expédition restée en place). Les `match` PHP sont désormais exhaustifs, `revisionValidee()` compare un cas d'enum, 9 tests verrouillent la cohérence. Le point faible restant est documenté : la règle vit en 3 endroits, dont un en JavaScript sans filet. Précédemment — **correctif : l'étape Formalités était un cul-de-sac.** La suppression du statut `Cloture` par formalité avait laissé un `!== 'cloture'` dans `DossierStepService` : aucune formalité ne pouvant plus porter ce statut, le passage à l'Expédition était définitivement bloqué, silencieusement. L'état terminal est désormais défini par un `match` exhaustif dans `StatutFormalite::estTerminee()` (décision #35) — un nouveau statut ne peut plus passer inaperçu — et le message d'erreur distingue un rejet à corriger d'une attente de retour. 7 tests. Et **brouillons de création de dossier** : l'assistant peut être enregistré en cours de saisie (table dédiée `dossier_brouillons`, et non un `Dossier` en étape brouillon qui consommerait une référence notariale — décision #34). Les pièces déjà téléversées sont conservées sur le disque privé et rattachées aux parties à la finalisation ; contrepartie outillée par `ayelema:brouillons-purger` en dry-run. Enregistrement explicite, bandeau de reprise, cloisonnement par auteur. 10 tests. Et **la fiche Client devient la source de vérité de l'identité** : les sections de rôle (associé unique, gérant, vendeur…) ne resaisissent plus 18 champs, elles **désignent** une fiche ; `donnees` devient une projection dérivée, recalculée côté serveur par `ClientProjectionService` grâce à un lien auto-descriptif porté par la `Partie` (`donnees_prefixe`/`donnees_bloc`/`donnees_index`) — ce qui évite de dupliquer en PHP le schéma des questionnaires, qui vit en JS. Corriger une fiche réaligne les dossiers non clôturés et régénère leurs actes non signés, avec trace au journal. Un seul champ manquait réellement à la fiche (`representant_qualite`) : l'écart était dans le flux, pas dans le schéma. Décision #33, 10 tests dont un test de dérive PHP↔JS. Et **plafonnement des paiements** : la somme des paiements d'une facture ne peut plus dépasser son total (contrôle serveur sous verrou de ligne, plafond dur dans le modal, trop-perçu antérieur signalé en anomalie sans migration corrective — décision #32, 11 tests). Et **fiabilisation des notifications** : deux causes distinctes traitées. (1) Livraison — le canal `broadcast` était queué alors qu'aucune notification ne l'est (`onConnection('sync')`, décision #31), le scheduler n'était jamais lancé en dev (donc zéro alerte d'échéance), le hook Echo perdait les événements à chaque navigation Inertia, et un `notify()` non protégé pouvait renvoyer un 500 après une action réussie. (2) Destinataires — `NotificationService` remplace l'usage systématique de `ayantsDroit()` par un ciblage par rôle avec repli sur le pool ; 4 événements sans aucune notification sont couverts (assignation, renvoi en correction, certification validée, **passage aux formalités** — le formaliste n'était averti par rien). Ajout de `ayelema:notifications-diagnostic` et de 8 tests de routage. Corrections de fond du devbook lui-même : workflow réel (plus d'`Initialisation`, étape `Signature` unique réintroduite), rôles multiples via `role_user`, décision #28 réécrite (aucune notification n'est `ShouldQueue`), ligne « worker de queue requis » périmée.*

*Mise à jour précédente : 24/07/2026 — Module GED unifié : `documents`/`formalite_pieces`/`Partie.photo_chemin`+`pieces` remplacés par un modèle polymorphe unique (`DocumentFichier`/`DocumentVersion`) avec vrai historique de versions (restauration non destructive), upload photo/pièces de partie ajouté, convention de stockage unifiée, ancien tables supprimées après backfill vérifié. Correction d'une ligne obsolète du backlog (prévisualisation PDF déjà faite côté client). Voir décisions #30 et section « Module GED unifié » (§5).*
