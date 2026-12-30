# Consignes de travail — Ayelema

Application d'étude notariale (Laravel 13 · Inertia · React 18 · Vite 8). Le devbook
([devbook.md](devbook.md)) porte l'état d'avancement et les décisions techniques numérotées.

---

## Règle 1 — Analyser en profondeur avant d'agir

**Toute demande porte sur un élément qui en touche d'autres.** Avant d'implémenter, chercher les
autres endroits où la même règle devrait valoir, les **mesurer**, et les traiter dans la même passe —
ou dire explicitement pourquoi non.

Cette règle n'est pas une précaution générale : elle vient de défauts réels, répétés.

> Trois divergences de suite sont nées de son oubli — `checkbox_group`, la cascade géo, puis
> `readonly` — chacune implémentée sur **un seul** des trois moteurs de rendu de questionnaire. Et
> le format des dates a produit cinq défauts distincts parce que la conversion avait été traitée à
> un endroit sur cinq.

### Les points de contrôle de ce dépôt

Quand une demande touche l'un de ces mécanismes, **les autres membres du groupe sont dans le
périmètre**, sans qu'il faille le demander :

| Si vous touchez… | Vérifiez aussi |
|---|---|
| un champ de questionnaire (type, contrôle, affichage) | `ChampQuestionnaire.jsx`, utilisé par `Dossiers/Create`, le modal de `Dossiers/Show` et `Intake/Show` — mais il **délègue** `repeatable` et `checkbox_group` : voir la ligne suivante |
| le **rendu d'un champ de ligne** d'un bloc répétable | `RepeatableGroup.jsx` porte sa **propre** chaîne de `f.type === …`, que `ChampQuestionnaire` n'alimente pas : un type ajouté là ne s'y rend pas. Il n'avait aucune branche `checkbox`, et les six `est_represente` des blocs tombaient sur le repli `<Input type="text">` — valeur en chaîne, `showIf: { equals: true }` en échec, champ dépendant jamais affiché, et un refus serveur incorrigible à l'écran. Lancer `node tools/verifier-sections-questionnaire.mjs`, contrôle N |
| un champ **obligatoire** à l'intérieur d'un bloc répétable | `blocantsEtape()` ne vérifiait que le **nombre** de lignes : les 72 champs `required` des 13 blocs ne bloquaient rien, et seul celui que `StoreDossierRequest` couvre d'un `required_with` revenait — en 422. Même outil, contrôle M |
| l'identité projetée dans `donnees` | `clientFields.js` **et** `ClientProjectionService.php` — miroirs assumés |
| la fiche société projetée dans `donnees` | `resources/js/lib/societeFields.js` **et** `Societe::versQuestionnaire()` / `depuisQuestionnaire()` / `completerDepuisQuestionnaire()` — **les deux sens** ; `PariteProjectionSocieteTest` verrouille la correspondance |
| une liste fermée (formes, régimes, situations) | la constante PHP **et** son miroir dans `questionnaires.js`, plus le test de parité |
| une conversion de format | **le sens inverse** existe presque toujours |
| une règle de validation de fiche | la même cohérence côté questionnaire, et réciproquement |
| les **pièces exigées d'un rôle** | `Partie::JEU_PAR_ROLE` / `ROLES_SANS_PIECES` / `PIECES_REQUISES` **et** `resources/js/lib/piecesRequises.js` — le JS ne doit porter aucun nom de rôle ni de jeu ; `PiecesRequisesParRoleTest` le vérifie |
| un champ de `parties` envoyé par le frontend | `StoreDossierRequest::partiesRules()` — non validé = **écarté par `validated()`**, donc jamais persisté, en silence |
| la **représentation** d'une partie (procuration, tutelle, représentant légal) | `Partie` (colonnes + jeux de pièces), `MotifRepresentation`, `ClientProjectionService::valeursRepresentation()` **et** `MentionComparutionService` — le sous-espace `repr_*` doit rester masqué en saisie, sinon il est tapé puis écrasé. ⚠️ **Masqué tant que « Saisir sans fiche client » n'est pas choisi**, et non « dès qu'une fiche est liée » : l'étude tapait les seize champs d'identité du mandataire, désignait ensuite sa fiche dans le sélecteur de la section, et tout était écrasé (2026-12-10). La règle vit à **un seul endroit**, `identiteMasquee()` dans `clientFields.js` — elle était écrite quatre fois, dans `Create.jsx`, la modale de `Show.jsx`, `RepeatableGroup` et `blocantsEtape`. Ce qui reste saisissable est le **titre** (forme et date de la procuration, autorité, qualité, décision), qui ne décrit pas une personne. ⚠️ Saisi sans fiche (2026-12-29), le serveur **garde** l'identité tapée : `identiteDuRepresentant()` complète la fiche par la saisie, au lieu d'effacer `repr_*` et de ne rendre que le nom. Le sous-espace existe dans les deux formes — ligne de bloc (`repr_ne_a`) **et** section scalaire (`pp.repr_ne_a`, `ger.repr_*`). Lancer `node tools/verifier-sections-questionnaire.mjs`, contrôle O |
| une carte où l'on **désigne une fiche** | société, personne, ou les deux : `natureAttendue()` (`partiesPayload.js`) le déduit du schéma, et **tout** sélecteur doit le transmettre (`nature=`) — `Create`, modale de `Show`, `RepeatableGroup`, `Demandes/Show`. La carte « Société mère » ne proposait que des personnes (2026-12-24). Miroir : `Partie::ROLES_SOCIETE`. Même outil, contrôle Q |
| un `match` exhaustif d'enum PHP | son équivalent JS, qui n'a **aucun** filet (`ETAPE_ORDER`, `ETAPE_TAB`, `getStepBlockers`) |
| l'ordre des champs d'une **section** de questionnaire | `groupFieldsBySection()` ouvre une carte au **premier** champ portant `section` : un champ déclaré avant lui tombe dans la carte précédente, sans erreur. Et un spread (`...GER_FIELDS[0]`) peut réintroduire un `section` hérité. Lancer `node tools/verifier-sections-questionnaire.mjs` |
| un suffixe de `SUFFIXES_IDENTITE` (`clientFields.js`) | il est **masqué** dès qu'une fiche est liée : `mapClientToPrefixedFields()` doit donc le **produire**, sinon le champ est masqué *et* vide et la carte réclame une donnée qu'on ne peut plus saisir. Trois projections à tenir d'accord — le formulaire (`mapClientToPrefixedFields`), le payload (`buildPartieFields`) et le serveur (`ClientProjectionService`). Même outil, contrôle B |
| le **rattachement** d'une fiche à un rôle | six gestes, pas un : section et représentant dans `Dossiers/Create` **et** `Dossiers/Show`, plus la ligne et son représentant dans `RepeatableGroup`. Les mappeurs ignorent les valeurs vides, ce qui est juste au premier rattachement et **faux au remplacement** : le lieu de naissance et le numéro de pièce du titulaire précédent restaient, masqués par la fiche donc invisibles. D'où l'option `remplacement` — à transmettre aux six. La **reprojection** (`reappliquerFiche`, `ClientProjectionService`) ne remplace personne et ne doit jamais vider ; `RemplacementFicheIdentiteTest` tient les deux bouts |
| un **modèle de vente** remplacé | l'ancien est **éteint**, jamais supprimé ni écrasé (`ModelesVenteSeeder::remplacerAvecTitre()`, migration réversible) ; un dossier d'avant garde son document sous l'ancien nom — `DocumentsVente::dejaAuDossier()` évite le double, `ActesGeneratorService::modeleRemplace()` permet de le refaire. La grille de facturation ne se corrige qu'à un endroit, `GrilleVente` : poser une ligne neuve à côté d'une ancienne restée active a fait payer deux fois les timbres (2026-12-29) |
| la **vente par des héritiers** | `SuccessionVente` (PHP) **et** `resources/js/lib/successionVente.js` (nature, liens, branches, anomalies). Une balise ajoutée à `RedactionSuccession` se déclare aussi dans `tools/generer-balises-resolvables.mjs` et `champsVides.js`. Une pièce commune à tous passe par `Partie::PIECES_PAR_LIGNE`, rejouée par `piecesRequises.js` (`VenteHeritiersPiecesTest`). Même outil, contrôle T |
| une **phrase figée** d'un modèle de société ou de vente | `RetouchesSociete` / `RedactionVente`, jamais le `.docx`. Le motif vise le texte du modèle, balises comprises : l'essayer sur **chaque** forme (les espaces insécables varient). Une modification reproduit les statuts avec le type `statuts` d'origine (`reproduireActe()`), sinon les accords se perdent |
| le **vocabulaire** d'une forme (actionnaire, associé, gérant…) | `VocabulaireSociete` (PHP) **et** `resources/js/lib/vocabulaireSociete.js` ; la parité est tenue par `ModificationSaSauSuccursaleTest` |
| un champ que le formulaire permet de **déclarer** sur une partie | `buildPartiesPayload()` a **deux branches** — sections scalaires et blocs répétables — et elles divergent en silence : `type_personne` n'était envoyé que par la seconde, d'où **39 parties sur 41** à NULL. Le serveur a des replis qui rendent l'oubli muet. Même outil, contrôle C |
| un `showIf` sur un champ de rôle | les **trois** moteurs doivent l'évaluer, `Intake/Show.jsx` compris. ⚠️ Le formulaire public ne peut évaluer que les conditions portant sur **un champ du même rôle** (`conditionsInternes()`) : le reste désigne des champs que le client ne voit pas, et que l'étude a déjà tranchés |
| la **projection d'une fiche** sur une section | elle part de `champsDuRole()` — le schéma **complet** — et jamais du groupe rendu : dans un bloc bimodal, les champs que le rattachement fait apparaître ne sont pas encore visibles au moment où il a lieu. Même outil, contrôle D |
| ce qui est **capté au retour d'une formalité** | `DonneeAuRetour::colonne()`, `EnregistrementRetourFormalite` **et** le `donnees_au_retour` semé sur les barèmes — semer par libellé a déjà servi les copies de `SOC-MOD` / `SOC-DIS`, qui ne délivrent pas ces données |
| la **réouverture** d'un questionnaire enregistré | l'aller-retour doit être sans perte : rouvrir puis enregistrer sans rien changer ne doit rien effacer. Le représentant se rattache dans `initialClientLinks()` (sections) **et** `attachPartieIds()` (lignes de bloc), tous deux dans `partiesPayload.js`. Les cases passent par `LibellesQuestionnaires::avecCases()` : la base peut porter « 1 » et « 0 », que `showIf: { equals: true }` lit mal. Toute nouvelle lecture de `donnees` qui teste une case doit y passer. Même outil, contrôle S (représentant seulement) |

### Mesurer, pas supposer

Avant de concevoir, interroger la base réelle (`php artisan tinker`) : combien de lignes sont
concernées, sous quelle forme. Plusieurs décisions de ce projet ont changé après mesure — 33 des 39
communes sans quartier, quatre orthographes pour deux régimes, sept dates au jour et au mois
inversés.

### Distinguer référence vivante et instantané

Une **fiche** (client, société, lieu) est une référence que l'étude tient à jour : elle se corrige et
se normalise. Un **questionnaire** est un instantané qui alimente des actes déjà produits : il ne se
réécrit pas — sauf défaut de sérialisation, où la forme change sans que la valeur bouge.

### Ce qu'on ne devine pas

Le droit guinéen, les listes de quartiers, les régimes praticables. Une donnée non garantie est
marquée `a_verifier` et déclarée **à un seul endroit**, corrigeable en une ligne. Une contrainte
inventée est pire qu'une contrainte absente.

---

## Règle 2 — Rendre les défauts bruyants

Un défaut silencieux coûte plus que son équivalent visible. Préférer systématiquement :

- un `match` exhaustif sans branche par défaut, qui échoue à l'ajout d'un cas d'enum ;
- un **test de parité** quand une duplication est inévitable (PHP/JS) ;
- un garde-fou exécutable plutôt qu'une convention en commentaire — `FormatsDatesTest` interdit une
  date ISO dans `donnees`, `ListesMatrimonialesTest` interdit une constante utilisée avant sa
  déclaration ;
- un blocage **énuméré** plutôt qu'un bouton grisé (`blocantsEtape.js`).

⚠️ **Ce que la construction ne rattrape pas** : `vite build` ignore les erreurs de portée et de zone
morte temporelle. Une constante déclarée sous son usage passe la construction et rend une page
blanche. Après un changement JS structurel, charger réellement le module.

Elle ne voit pas non plus une **structure de données valide mais fausse**. Un champ rangé dans la
mauvaise carte de questionnaire est un objet parfaitement correct : la construction passe, la page
s'affiche, et le select « Nature » du requérant apparaît sous « Décision de dissolution » pendant
deux semaines sans que rien ne le signale. Charger le module et **inspecter le résultat**, pas
seulement constater qu'il se charge — c'est ainsi qu'une seconde variante du même défaut a été
trouvée dans la minute qui a suivi la correction de la première.

---

## Règle 3 — Écrire le pourquoi, pas le quoi

Les commentaires de ce dépôt disent ce qui a été essayé, ce qui a cassé, et ce qui est délibérément
laissé de côté. Les conserver et les **corriger quand ils deviennent faux** : deux commentaires
affirmaient que `donnees` portait des dates ISO, ce qui a propagé le défaut plutôt que de l'arrêter.

Toute décision structurelle rejoint le tableau des décisions de [devbook.md](devbook.md).

---

## Contraintes d'environnement

- **Windows** : pas de `pcntl` (donc pas de `php artisan pail`) ; `@rolldown/binding-win32-x64-msvc`
  installé à la main.
- **Casse des chemins** : le dossier est `resources/js/Components`, mais 245 imports écrivent `@/components/ui/…`.
  Windows les confond, Vite non : après une modification de `Components/ui/`, la page peut continuer à
  recevoir l'**ancienne** version depuis le chemin en minuscules. Redémarrer le serveur de développement
  avant de conclure qu'une correction de `ui/` ne marche pas (constaté le 2026-11-18 sur `dialog.jsx`).
- **Ne jamais supprimer `node_modules/.vite` pendant que le serveur de développement tourne** — il ne
  recrée son cache qu'au démarrage, et tout casse en 504 jusqu'au redémarrage.
- **MySQL en développement, SQLite en test** : une migration doit satisfaire les deux, dont l'ordre
  des contraintes diffère.
- `git stash` est **proscrit** : l'arbre de travail porte en permanence du travail non commité.
- Les dates : `JJ/MM/AAAA` dans `donnees`, ISO dans les colonnes castées — le contrat est en tête de
  [resources/js/lib/dates.js](resources/js/lib/dates.js).
