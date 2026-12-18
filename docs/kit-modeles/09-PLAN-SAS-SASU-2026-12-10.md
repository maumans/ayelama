# 09 — Gabarits SAS et SASU : analyse et plan d'implémentation (2026-12-10)

Analyse avant toute modification. Sources : `docs/ACTES/` tel que réorganisé le 2026-12-10
(sous-dossiers `SARL/`, `SARLU/`, `SAS/`, `SASU/`, `SARLU_BALISES/`), les `.doc` convertis par Word
(COM, lecture seule, macros désactivées — procédé du `05`), la base de développement, et le moteur.

---

## 1. Ce que contient vraiment `docs/ACTES/` — mesuré

| Dossier | Contenu | Statut au regard du projet |
|---|---|---|
| `SARLU/` | KOUMI INVESTMENTS LTD — **octets identiques** aux fichiers racine du commit `2029274` | déjà balisé le 2026-11-20 (`Documents reçus/Modèles finaux 2026-11/SARLU/`, décision #125) |
| `SARL/` | NEXIUM — identique au commit (seul `RCCM 1.doc` renommé `RCCM.doc`) | déjà balisé le 2026-11-20 |
| `SARLU_BALISES/` | 6 `.docx` + 1 `.xlsx` datés **de juin-juillet 2026** — octets identiques à `Documents reçus/SARLU/*_balises.docx` | ⚠️ **jeu périmé** : balisé sur les anciens formulaires à pointillés, remplacé le 2026-11-20 (voir A1) |
| `SAS/` | **Deux dossiers réels mêlés** : SAPHIR 360 (statuts `(1)`, DNSV `(1)`, attestation, page de garde, déclarations, insertion, RCCM) et SAARE SMART (`STATUTS.doc`, `DNSV.docx`) | **nouveau** — aucun fichier commun avec `Documents reçus/SAS/` (juillet) |
| `SASU/` | SAMEN WERK, complet (7 actes + facture) | **nouveau** |
| racine | questionnaires SA et SUCCURSALE — inchangés depuis le commit | SA : **aucun acte fourni** ; Succursale : 2 gabarits déjà en service |

⚠️ Ce sont des **données de clients réels** (identités, passeports, cartes d'identité). Aucune ne doit
survivre dans un gabarit : le contrôle final les cherche dans le corps, les en-têtes, les pieds de
page et les métadonnées, comme `ModelesFinauxSocieteTest` le fait déjà pour KOUMI et NEXIUM.

**Conclusion de périmètre** : le travail neuf porte sur **SAS (6 actes) et SASU (6 actes)** — la page de garde n'est pas générée (décision de l'étude, §8). SARL est
déjà fait ; SA n'a pas de source ; Succursale est couverte.

---

## 2. Anomalies de l'application (trouvées en mesurant)

| # | Gravité | Constat | Conséquence |
|---|---|---|---|
| **A1** | ✅ S0 — pages de garde : suppression **voulue** ; insertion SARLU recréée | Les gabarits « Page de garde SARLU », « Page de garde SARL », « Insertion au JORG SARLU », « Insertion au JORG SARL » **n'ont aucune ligne `modeles_actes`** en base, alors que leurs fichiers sont sur disque (`modeles/societe/page-garde-sarl(u).docx`, `insertion-sarl(u).docx`) et que `ModeleActeSeeder` les déclare. La migration `2026_11_20_100000` fait `if (! $modele) continue;` : **4 des 14 gabarits finaux ont été sautés en silence** | une SARLU/SARL n'a **jamais** de page de garde générée ; son insertion vient de A2 |
| **A2** | ✅ S0 | Le gabarit générique #13 « Insertion au JORG » (**actif**) pointe vers `modeles/insertion-sarlu-balises.docx` — le balisage **de juillet** — et est rattaché à **8 types** : SARLU, SARL, SA, SAS, SASU, SNC, GIE, DIS. Il écrit en dur « FORME : Société à Responsabilité Limitée Unipersonnelle « S.A.R.L.U » » et « GERANCE : Monsieur ${ger.prenom_nom}, est nommé gérant » | toute insertion de SAS, SASU, SA, SNC, GIE **se déclare SARLU** avec un gérant vide. 4 documents « Insertion » en GED à relire (ids 230, 255, 333, 356), dont peut-être celui de SOC-2026-0003 (SAS) |
| **A3** | 🟠 | Attestation et DNSV SAS/SASU (#17, #19, #24, #26) **actifs en v1.0**, balisés sur les anciens formulaires : `soc.capital_formate`, `soc.objet_social` en un bloc, `associes.date_naissance` brute, `pp.civilite` (« M. »), aucune variante de 2026-11-20 | rendu « M. … né le 1985-03-15 » là où l'étude écrit « Monsieur … Né à … le quinze Mars … » |
| **A4** | 🟠 | Statuts, déclaration, RCCM SAS/SASU : lignes présentes, **inactives, sans fichier**. Pas de ligne « Page de garde » ni « Insertion » propre à SAS/SASU | un dossier SAS arrive en Édition avec 2 actes sur 7 |
| **A5** | ✅ S1 | Le questionnaire SAS/SASU ne sait **pas décrire les dirigeants** que les actes nomment : le président est une série de champs plats (`soc.president_nom`, `_ne_a`, `_adresse`, `_piece_numero`) — ni quartier/commune séparés, ni dates de pièce, ni `nom_famille`/`prenoms` (RCCM), ni fiche client liée. Le **Directeur Général** n'est qu'un texte (`soc.dg_nom`). En SASU, le président différent n'a ni date ni lieu de naissance | les statuts (art. Président **et** DG avec état civil complet), les **deux** déclarations sur l'honneur (une par dirigeant), le RCCM (une ligne par dirigeant avec fonction) et l'insertion (« Président… et Directeur Général… ») sont **impossibles à remplir** |
| **A6** | ✅ S1 | SAS et SASU héritent de `SOC_BASE` : libellés « Nombre de **parts sociales** », « Valeur nominale d'une **part** », et `ASSOCIE_SCHEMA` « Nombre de **parts** » | les actes de l'étude parlent d'**actions** ; la clé peut rester (`soc.nombre_parts`, instantané), le libellé doit suivre la forme |
| **A7** | ✅ S1 | `Societe::ROLES…` (l. 761) connaît `president` et `dg`, la base a déjà une partie `president` (SOC-2026-0003), mais `Partie::JEU_PAR_ROLE` / `piecesRequises.js` ne lui associent aucune pièce, alors que le questionnaire de l'étude exige des dirigeants « pièce d'identité, certificat de résidence, deux photos » | aucune pièce réclamée aux dirigeants |

---

## 3. Anomalies des documents de l'étude (à ne pas recopier)

| Où | Écart | Traitement proposé |
|---|---|---|
| DNSV SASU | « souscrites … par **une personne morale** » alors que l'associé unique est une personne physique | `${soc.souscripteurs}` (décompte dérivé, déjà en service) |
| DNSV SASU | « chacune, **chacune** » | corrigé |
| DNSV SAS `(1)` | « Dix Mille (10.000) **de** Francs Guinéens **Francs Guinéens** » | corrigé |
| Statuts SAS | « deux mille cinq **cent** (2.500) » | rendu par `NombreEnLettres` (« cinq cents ») |
| Statuts SAS | « Dix Mille (10.000) **de** Francs » ; « sur la somme CINQUANTE » sans « de » | corrigé |
| Page de garde, DNSV, statuts SASU | « UNIPERS**ON**ELLE » | « UNIPERSONNELLE » |
| Insertion SASU | siège « Coléah, Commune de Matam » ≠ statuts/DNSV/RCCM « Nongo, Lambanyi » ; « Mohamed DIALLO » Président ≠ El Hadji Abou SY (statuts, RCCM) ; rubrique « **GERANCE** » pour une SASU ; « Immeuble **FiBank** » ; « Par **exeption** » ; « trente un » | une seule source par donnée ; rubrique **DIRECTION** ; `${office.adresse}` |
| Insertion SAS | « Nongo, Immeuble Vista Bank, …, Commune de **Lambanyi** » ≠ DNSV « Commune de **Ratoma** » ; DNSV SAARE SMART dit aussi Lambanyi | `${office.adresse}` — **à faire confirmer** à l'étude : la commune de l'office varie dans ses propres actes |
| Attestation SASU | « SAMEN WERK **SASU** » alors que la dénomination est « SAMEN WERK » | `${soc.denomination}` seul — à confirmer (l'étude accole parfois la forme : « SAPHIR 360-SAS », « SAARE SMART SAS ») |
| Statuts SAARE SMART | deux « ARTICLE 13 » consécutifs (cession puis décès) | numérotation de SAPHIR 360 |
| Statuts SAS | « à la demande du **président du conseil d'administration** » (organe de SA) | 🟡 **signalé à l'étude**, non corrigé — rédaction juridique |
| Statuts SASU | art. 11 : cessions « libres » puis « **également** soumis à agrément » et « **les associés** doivent … acquérir » (repris de la SAS) ; « est **seule** compétente » | 🟡 **signalé à l'étude**, non corrigé |

---

## 4. Ce que les actes SAS/SASU exigent du moteur

| # | Ce que l'acte écrit | Aujourd'hui | Proposition |
|---|---|---|---|
| N1 | Président **et** Directeur Général nommés avec état civil complet ; « est nommé**e** Présidente » | A5 | bloc répétable **`dirigeants`** (fonction : Président / Directeur Général / DGA) sur le schéma d'identité complet, rôle client, fiche liable — mêmes six gestes de rattachement que les gérants |
| N2 | Statuts : article Président puis article DG, séparés | un bloc unique | sous-blocs **dérivés** `president` et `directeurs_generaux` (filtrés par fonction), sans nouvelle saisie |
| N3 | RCCM : une ligne par dirigeant avec FONCTION « Président » / « Présidente » / « Directeur Général » | `cloneRow` existe (gérants) | `dirigeants.fonction_accordee` dérivée de la civilité |
| N4 | Une déclaration sur l'honneur **par dirigeant** | idem gérants SARL | bloc `dirigeants` |
| N5 | SASU : président = associé unique par défaut | `deriverPersonnesParDefaut()` copie 3 champs plats | étendre la dérivation au bloc (toutes les clés d'identité), garder la case « différent » |
| N6 | Mandat « pour une durée de cinq (05) ans » / « jusqu'à décision contraire des associés » | aucun champ | `dirigeants.mandat_duree` (facultatif) + variante rédigée |
| N7 | Associé **personne morale** (SAARE SMART : dénomination, forme, capital, siège, immatriculation, « Représentée par … ») | `${associes.comparution}` existe, jamais branché (`06` §8) | brancher, avec l'exemple réel comme référence de rédaction |
| N8 | « par trois (03) personnes physiques **et une (01) personne morale** » | ✅ `VariantesRedaction::souscripteurs()` compte déjà physiques et morales, `associes` comme `pp` | rien à faire — vérifié le 2026-12-10 |
| N9 | « numérotées de **2.501** à 5.000 » (séparateur de milliers) | `parts_debut`/`parts_fin` | vérifier le format (`FormatNombre`) |
| N10 | « DONT ACTE EN MINUTE SUR DOUZE (12) PAGES » | pointillés (`06` §5) | vérifier si le comptage des pages du 2026-12-08 (`CompteurPagesActes`) permet désormais de le remplir — sinon pointillés |

Toute variante est **dérivée**, déclarée dans le moteur **et** dans `tools/generer-balises-resolvables.mjs`.

---

## 5. Décisions à prendre (avant la session indiquée)

| # | Question | Recommandation | Avant |
|---|---|---|---|
| D1 | `docs/ACTES/SARLU_BALISES/` est périmé : le remplacer par les 7 gabarits finaux du 2026-11-20, et créer `SARL_BALISES/` de même ? | **Oui** — et faire de `docs/ACTES/<FORME>_BALISES/` la source unique lue par les migrations, plutôt que deux copies | S0 |
| D2 | Base des statuts SAS : SAPHIR 360 (clauses standard) ou SAARE SMART (droits de vote dérogatoires, préemption prioritaire, inaliénabilité 10 ans des minoritaires) ? | **SAPHIR 360** ; les clauses négociées restent à la main de l'étude en Édition. Comparution personne morale reprise de SAARE SMART | S4 |
| D3 | Durée d'inaliénabilité (« Trois (03) ans ») : texte fixe ou champ ? | champ facultatif, 3 ans par défaut **marqué `a_verifier`** | S4 |
| D4 ✅ bloc unique | Dirigeants : bloc unique `dirigeants` avec fonction, ou deux sections Président / DG ? | **bloc unique** (N1) : colle au RCCM, aux déclarations, au DGA facultatif | S1 |
| D5 ✅ lu en repli | Le `SOC-2026-0003` (SAS, en Certification) porte `soc.president_*` à plat | **ne pas réécrire** l'instantané ; le moteur lit l'ancien format en repli, journalisé | S1 |
| D6 ✅ jeu du gérant | Pièces exigées d'un dirigeant (questionnaire de l'étude : pièce, certificat de résidence, 2 photos, situation matrimoniale) | les déclarer dans `Partie::JEU_PAR_ROLE` | S1 |

---

## 6. Plan par sessions

Chaque session se termine par : tests verts, module chargé et **inspecté** (Règle 2), devbook mis à
jour, aucun commit sans accord.

### Session 0 — Remettre d'aplomb SARLU/SARL ✅ (voir §8)

Prévu ainsi, puis revu à la mesure : les 4 lignes « manquantes » n'avaient pas été sautées par une
migration, elles avaient été **supprimées depuis l'écran Modèles** le 2026-12-02. D'où une question
à l'étude plutôt qu'une recréation d'office, et un test sur l'écran (`ModelesParFormeTest`) plutôt
qu'un test du seeder — celui-ci en avait déjà un, que la séance du 2026-12-02 contournait.

### Session 1 — Les dirigeants de SAS/SASU ✅ (voir §8 bis)

Touche, d'après le tableau des points de contrôle du `CLAUDE.md` : `questionnaires.js` (bloc
`dirigeants`, libellés « actions » — A6), `RepeatableGroup.jsx`, `ChampQuestionnaire.jsx`,
`Intake/Show.jsx`, `clientFields.js` ↔ `ClientProjectionService.php`, les **six gestes** de
rattachement, `buildPartiesPayload()` (deux branches), `StoreDossierRequest::partiesRules()`,
`Partie::JEU_PAR_ROLE` ↔ `piecesRequises.js` (A7, D6), `MentionComparutionService`,
`Societe::versQuestionnaire()`/`depuisQuestionnaire()` (colonne `direction`) et
`PariteProjectionSocieteTest`, `blocantsEtape()` pour les champs obligatoires du bloc.
Contrôles : `node tools/verifier-sections-questionnaire.mjs` (B, C, D, M, N), parité, tests de rôle.

### Session 2 — Le moteur ✅ (voir §8 ter)

N2 à N9 dans `VariantesRedaction` / `ActesGeneratorService` ; une balise de **forme rédigée** dérivée du type d'acte (« Société à Responsabilité Limitée Unipersonnelle »…), pour le courrier « Transmission certificat authentique société » qui l'écrit en dur pour huit procédures (§8) ; repli de lecture D5 ;
`generer-balises-resolvables.mjs` régénéré ; `VariantesRedactionTest` étendu (féminin, personne
morale, DGA absent, SASU président = associé unique).

### Session 3 — Baliser les 6 actes SASU (SAMEN WERK) ✅ (voir §8 quater)

Méthode du `06` §3 : partir du `.docx` converti, remplacer chaque valeur réelle par sa balise au
Rechercher/Remplacer de Word, sans reconstruction. Appliquer le §3 ci-dessus. Livrer dans
`docs/ACTES/SASU_BALISES/` (nommage `STATUTS_SASU_balises.docx`…) et la copie versionnée.

### Session 4 — Baliser les 6 actes SAS (SAPHIR 360) ✅ (voir §8 quinquies)

Même méthode ; D2, D3 tranchées. Livrer dans `docs/ACTES/SAS_BALISES/`.

### Session 5 — Installation et preuve ✅ (voir §8 sexies)

Migration `importer_modeles_finaux_sas_sasu` (bruyante, cf. S0), seeder aligné, insertion
générique détachée de SAS/SASU, `ModelesFinauxSocieteTest` étendu aux **12 actes** SAS/SASU avec la liste
des données réelles des trois nouveaux dossiers, `BalisesGabaritsActifsTest`, rendu PDF relu
(statuts SAS, RCCM à deux dirigeants), génération réelle sur `SOC-2026-0003`, décision au devbook,
§ « Réalisé » ajouté à ce document.

### Hors périmètre, à proposer ensuite

- Notes de frais SAS/SASU (`FACTURE.xls`) face aux barèmes — honoraires annoncés 7 500 000 GNF
  au questionnaire SAS.
- SA : demander à l'étude un dossier final, comme pour les autres formes.
- Courrier de transmission DOUSSOU (`06` §7).

---

## 8. Réalisé — session 0 (2026-12-10)

Décision #166 du devbook.

- **Insertions** : une par forme, choix de l'étude. « Insertion au JORG » (#13) redevient
  « Insertion au JORG SARL », « Insertion au JORG SARLU » est recréée ; SAS, SASU, SA, SNC, GIE et
  la dissolution ne reçoivent plus l'insertion SARLU de juillet. Les deux insertions déjà produites
  (SOC-2026-0005, SOC-2026-0029) portent le nom de leur gabarit — contenu inchangé, à régénérer si
  l'étude le souhaite. Migration `2026_12_10_100000_rendre_son_insertion_a_chaque_forme`.
- **Pages de garde de constitution** : suppression du 2026-12-02 **voulue** ; retirées du seeder.
  Les SAS/SASU n'en auront pas non plus.
- **Écran Modèles** : l'interrupteur Actif/Inactif ne détache plus le gabarit ; remplacer un fichier
  partagé par un duplicata ne le supprime plus ; un gabarit désignant une forme (nom **ou** fichier)
  ne peut plus servir la constitution d'une autre. `ModelesParFormeTest`.
- **`docs/ACTES/SARL_BALISES/`** créé (copie des 6 gabarits finaux SARL).
- **`docs/ACTES/SARLU_BALISES/`** remplacé par les 6 gabarits finaux SARLU (empreintes identiques à
  `Documents reçus/Modèles finaux 2026-11/SARLU/`). Le jeu de juillet reste dans `Documents reçus/SARLU/`.
  `FACTURE_SARLU_modele.xlsx` n'est pas touché : la note de frais a son propre générateur.

Signalés, non traités :
- le courrier « Transmission certificat authentique société » écrit « Unipersonnelle » en dur pour
  huit procédures (session 2) ;
- « Procès-verbal de l'assemblée » (#75), actif sans rattachement depuis le 2026-12-02, sur le fichier
  du dossier réel DEVKI MINING — à confirmer par l'étude.

## 8 bis. Réalisé — session 1 (2026-12-10)

Décision #169 du devbook.

- Bloc **`dirigeants`** dans `creation_sas` (au moins une ligne, Président exigé) et `creation_sasu`
  (facultatif : sans ligne Président, l'associé unique préside). Fonction, identité complète du
  gérant, durée du mandat en années. Les champs plats `soc.president_*`, `soc.dg_nom` et la case
  `soc.president_est_different` quittent ces deux questionnaires.
- Un seul Président : `exige` (saisie) + `EFFECTIFS` (serveur, miroir JS/PHP).
- Rôle `dirigeant` : pièces du gérant, client principal, dirigeant de la fiche société = la ligne
  Président.
- Générateur : `dirigeantsDerives()` — Président SASU depuis l'associé unique, ancien format lu en
  repli. Les balises `dirigeants.*` sont résolvables (`balises-resolvables.txt` régénéré).
- Libellés « actions » en SAS/SASU, clés inchangées.
- Fiche de recueil générique : les blocs répétables y figurent enfin.

Pour la session 2, il reste à dériver du bloc ce que les statuts lisent séparément : le Président,
les Directeurs Généraux, les DGA, l'accord de la fonction (« Présidente »), la durée du mandat
rédigée, et la balise de forme rédigée du courrier.

## 8 ter. Réalisé — session 2 (2026-12-10)

Décision #170 du devbook.

Balises désormais disponibles pour baliser les actes SAS / SASU :

| Balise | Rend |
|---|---|
| `${president}` … `${/president}` | la ligne Président (bloc vide → paragraphe retiré) |
| `${directeurs_generaux}` … / `${directeurs_generaux_adjoints}` … | les DG, les DGA — retirés s'il n'y en a pas |
| `${….fonction_accordee}` | Président / **Présidente** / Directeur Général… |
| `${….mandat_texte}` | « pour une durée de cinq (05) ans » / « jusqu’à décision contraire des associés » / « jusqu’à la décision contraire de l’associé unique » |
| `${….mandat_debut}` + `${….mandat_duree}` | les deux morceaux de `mandat_texte` — « pour une durée de » + « cinq (05) ans » ; sans durée, tout dans `mandat_debut` et `mandat_duree` vide. Pour mettre la durée seule en gras, comme les statuts SAS de l'étude (#176) |
| `${dirigeants.*}` (ligne de tableau) | une ligne de RCCM par dirigeant |
| `${associes.parts_debut}` / `parts_fin` | « 2.501 » / « 5.000 » |
| `${soc.forme_libelle}` | « Société par Actions Simplifiée Unipersonnelle »… |

Toutes les variantes de personne (`civilite_longue`, `ne`, `accord`, `date_naissance_texte`…)
valent aussi dans les trois sous-blocs. Le courrier de transmission écrit la forme réelle.

### Questions à l'étude avant la session 4

1. **Associé personne morale** (SAARE SMART) : la comparution cite forme, capital, siège, registre
   et numéro d'immatriculation, licence, représentant. Le questionnaire ne saisit ni le capital ni
   l'immatriculation détaillée. Faut-il les ajouter au bloc des associés, ou l'étude rédige-t-elle
   cette comparution à la main en Édition ?
2. **Courrier de transmission** : il s'adresse à l'associé unique (`${pp.*}`). Pour une SARL ou une
   SAS, à qui l'adresser — gérant, président, chaque associé ?
3. **« Directrice Générale »** pour une femme DG : l'étude l'écrit-elle ainsi ?

## 8 quater. Réalisé — session 3 (2026-12-10)

Décision #171 du devbook.

- Six gabarits SASU dans `Documents reçus/Modèles finaux 2026-12/SASU/` et `docs/ACTES/SASU_BALISES/`.
- Balisage rejouable : `tools/baliser-word/` + `specs/sasu/*.json` (voir son README).
- `ModelesFinauxSasuTest` : données réelles absentes, génération complète, article DG qui se tait.
- Rendu PDF identique en pagination à l'original de l'étude.
- **Non installés** : l'installation (migration, seeder, rattachements) est la session 5.

Pour la session 4 (SAS), la même méthode : écrire `specs/sas/*.json` sur SAPHIR 360. Les
questions §8 ter (personne morale, destinataire du courrier, « Directrice Générale ») restent
ouvertes ; seule la première bloque une partie des statuts SAS.

## 8 quinquies. Réalisé — session 4 (2026-12-10)

Décision #172 du devbook.

- Six gabarits SAS dans `Documents reçus/Modèles finaux 2026-12/SAS/` et `docs/ACTES/SAS_BALISES/`,
  balisés sur SAPHIR 360 par `tools/baliser-word/specs/sas/*.json`.
- D2 tranchée : base SAPHIR 360 ; les clauses négociées de SAARE SMART restent à l'étude.
- D3 : l'inaliénabilité « Trois (03) ans » reste écrite en dur, comme dans l'acte de l'étude.
- Variante `le` (« le » / « la ») ajoutée pour « la Présidente est investie ».
- `ModelesFinauxSasTest` : deux associés, Présidente + DG, puis Président seul.
- **Non installés** : session 5.

Questions ajoutées pour l'étude (statuts SAS) :

4. Article 8 : « à la demande du **président du conseil d'administration** » — organe de SA.
5. Article 14 : « la cessation de ses fonctions de **gérant** » — organe de SARL.
6. Inaliénabilité de trois ans : clause fixe, ou à saisir dossier par dossier ?

## 8 sexies. Réalisé — session 5 (2026-12-10) — fin du plan

Décision #173 du devbook.

| Forme | Actes produits | Source |
|---|---|---|
| SARLU | 6 | `Documents reçus/Modèles finaux 2026-11/SARLU`, `docs/ACTES/SARLU_BALISES` |
| SARL | 6 | `Documents reçus/Modèles finaux 2026-11/SARL`, `docs/ACTES/SARL_BALISES` |
| SAS | 6 | `Documents reçus/Modèles finaux 2026-12/SAS`, `docs/ACTES/SAS_BALISES` |
| SASU | 6 | `Documents reçus/Modèles finaux 2026-12/SASU`, `docs/ACTES/SASU_BALISES` |

Pages de garde de constitution : non générées, par décision de l'étude (§8).

**Reste à faire, hors de ce plan** : répondre aux six questions (§8 ter, §8 quinquies), puis
revoir les gabarits concernés avec `tools/baliser-word/` ; obtenir de l'étude un dossier SA final
pour l'outiller de la même façon.

## 9. Fichiers de travail

Conversions `.doc` → `.docx` et extractions texte faites hors dépôt (répertoire temporaire de
session), à refaire au début de S3/S4 avec le script du `05` — une instance de Word par fichier.

## 10. Fidélité de mise en forme des 24 gabarits (2026-12-10, après le plan)

Décision #174 du devbook.

L'étude a constaté que la comparution des statuts SARL sortait entièrement en gras, alors que seul
« 1°) Monsieur … DIALLO, » l'est dans son acte. Ce sont des actes notariés : la mise en forme fait
partie de l'acte, aucun écart n'est toléré.

### Mesurer

`tools/fidelite/verifier-fidelite.py` aligne chaque gabarit sur le document de l'étude dont il est
tiré et compare, caractère par caractère, la mise en forme **effective** (styles résolus), chaque
balise à la valeur qu'elle remplace, chaque paragraphe à son homologue, les sections, et la copie
`docs/ACTES/<FORME>_BALISES/`. Les `.doc` de l'étude sont convertis par Word dans un cache hors dépôt.

```bash
python -I -X utf8 tools/fidelite/verifier-fidelite.py                        # rapport chiffré, 24 gabarits
python -I -X utf8 tools/fidelite/verifier-fidelite.py --seul statuts-sarl --detail statuts-sarl
python -I -X utf8 tools/fidelite/verifier-fidelite.py --empreintes           # après un rebalisage accepté
```

| | Avant | Après |
|---|---|---|
| Écarts non justifiés (24 gabarits) | **816** — ~700 de gras dans les SARLU/SARL, dénomination sans gras (attestations SAS/SASU), associés collés (statuts SARL et SAS, DNSV SAS), insécables perdues | **0** |
| Écarts voulus, motivés dans `tools/fidelite/ecarts-voulus.json` | — | 170 |
| Défauts du document produit, marqués « À TRANCHER » (le gabarit seul n'y peut rien) | — | 13, puis 2 (exposant de l'adresse, #175), puis **0** (durée du mandat, #176) |

### Corriger

Les 24 gabarits sont rebalisés depuis les documents de l'étude par `tools/baliser-word/`, **avec le
même texte balisé** : mêmes balises (décomptes identiques à ceux du §8 du `06`), mêmes corrections.

- **SARLU / SARL** : `tools/baliser-word/proposer-spec.py` tire de l'ancien gabarit une spécification
  (`specs/sarlu/`, `specs/sarl/`) qui le refait sur le document de l'étude, mot à mot.
- **SAS / SASU** : les spécifications des sessions 3 et 4, corrigées sur deux points — la balise
  `${soc.denomination}` de l'attestation prend le gras du nom ; la ligne vide qui sépare deux
  associés entre dans le bloc.
- Le texte ne change qu'en trois endroits, tous pour revenir à l'étude : les espaces insécables
  devant « ; » et « : », « SIEGE SOCIAL: » de l'insertion SARLU, et les lignes vides des blocs.

Les statuts SARL générés avec les données de l'acte de l'étude tombent **page pour page** sur
l'original (9 pages, mêmes coupures) ; rendus PDF des quatre statuts regardés à côté des originaux.

### Garder

`FideliteGabaritsSocieteTest` : chaque gabarit est exactement celui jugé fidèle (empreinte des
parties XML, `tools/fidelite/empreintes.json`, sans texte — les références portent des données de
clients réels et restent hors dépôt), les copies `_BALISES` sont les mêmes fichiers, le seeder les
installe en 2.1. Migration `2026_12_10_150000_installer_les_gabarits_de_constitution_fideles`.

### Signalé, non corrigé — à confirmer par l'étude

| Où | Écart de **texte** avec l'acte de l'étude | Origine |
|---|---|---|
| ~~11 gabarits (`${office.adresse}`)~~ | ~~« 3ème » sort sans exposant~~ — ✅ **corrigé** le 2026-12-10 : `GabaritWord::remplacerAvecExposants()` (#175) | moteur |
| ~~Statuts SAS (`${….mandat_texte}`)~~ | ~~« pour une durée de **cinq (05) ans** » sort d'une seule forme~~ — ✅ **corrigé** le 2026-12-10 : `mandat_debut` + `mandat_duree`, la durée en gras dans le gabarit (#176) | moteur + gabarit |
| Génération, tous actes | montants en lettres en capitales (« CINQUANTE MILLIONS ») là où l'étude écrit « Cinquante Millions », « cinquante (50) » | moteur (`VariantesRedaction`) |
| Statuts, DNSV, insertion SARL | « d’Un Million » → « de ${soc.valeur_nominale_lettres} » : sort « de UN MILLION » pour 1 000 000 | balisage du 2026-11-20 |
| Listes d'associés | le dernier finit par « ; » (l'étude : « . ») | répétition par bloc |
| Statuts et DNSV SAS | la dernière ligne vide après les associés reprend la mise en forme de celle qui les sépare (hauteur d'une ligne vide) | répétition par bloc, inévitable |
| Insertions SAS / SASU | rubrique ADMINISTRATION répétée par dirigeant, « Il a les pouvoirs » répété ; en SASU, siège social passé en capitales | sessions 3-4 |
| Attestations SAS / SASU | guillemets ôtés : « SAPHIR 360-SAS » → `${soc.denomination} - SAS` | session 4 |
| Attestation SARLU, statuts SAS | « de » retiré devant FRANCS GUINEENS | balisages précédents |
