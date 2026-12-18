# 07 — Relevé de forme des documents de l'étude (`docs/ACTES/`), 2026-11-30

Deuxième passe sur les documents remis par l'étude. La première (2026-11-20, `06`) a balisé les
**14 gabarits SARLU et SARL** sur ces fichiers. Cette passe-ci **mesure la forme** document par
document, puis **confronte la sortie réelle du moteur** à la référence, point par point.

Méthode : les `.doc` et `.docx` convertis en `.docx` par Word (COM, lecture seule), puis
`word/document.xml`, `word/styles.xml` et `word/settings.xml` lus directement — marges, police et
corps de chaque run, alignement, retrait et numérotation de chaque paragraphe. Le `.xls` lu par
Excel (COM) : marges de la feuille, police et format de nombre de chaque cellule. **Rien n'est
déduit du contenu des gabarits** : la référence est le fichier de l'étude.

---

## 1. Mise en page, par document

Tous les actes sont en **A4 portrait** (21,00 × 29,70 cm). Les marges, elles, diffèrent d'un
document à l'autre — elles ne sont donc **pas** une constante de l'étude, et chaque gabarit garde
les siennes.

| Document (SARLU / racine) | Marges H/B/G/D (cm) | Police du corps |
|---|---|---|
| `STATUTS.doc` | 3,00 / 2,00 / 3,00 / 1,50 | Century Gothic 11 pt |
| `PAGE DE GARDE.doc` | 2,50 / 2,50 / 4,00 / 3,00 | Century Gothic (titres seuls) |
| `ATTESTATION DE DEPOT.docx` | 2,50 / 2,50 / 2,50 / 2,50 | Century Gothic |
| `DECLARATION SUR L'HONNEUR.doc` | 2,50 / 2,50 / 3,25 / 2,00 | Century Gothic 12 pt |
| `DNSV.docx` | 3,00 / 2,00 / 3,00 / 1,50 | Century Gothic 11 pt |
| `RCCM.doc` | **1,00 / 1,00 / 1,00 / 1,00** | Arial / Verdana (formulaire administratif) |
| `INSERTIONGLOBAL ….doc` | 3,00 / 2,00 / 3,00 / 1,50 | **Verdana** 10 pt |
| `SARL/STATUTS .doc` | 3,00 / 2,00 / 3,00 / 1,50 | Century Gothic 11 pt |
| `SARL/PAGE DE GARDE.doc` | 2,50 / 2,50 / 3,50 / 2,50 | Century Gothic |
| `SARL/INSERTION.doc` | 2,50 / 2,50 / 4,00 / 2,00 | **Verdana** |
| `SARL/RCCM 1.doc` | **1,00 / 1,00 / 1,00 / 1,00** | Arial / Verdana |
| `FACTURE.xls` | 1,38 / 0,77 / 0,74 / 0,53 *(97,9 / 54,7 / 52,6 / 37,4 pt)* | **Arial Narrow** |

⚠️ La police par défaut du document est **Times New Roman** dans la plupart des fichiers : tout
le texte visible porte sa police **en propre** (Century Gothic, Verdana, Arial Narrow). Un run
ajouté sans police explicite retombe donc en Times New Roman et **se voit**.

## 2. Structure d'un acte (statuts, DNSV)

| Élément | Forme relevée |
|---|---|
| En-tête de page de garde | Dénomination **24 pt gras centré**, puis forme sociale / capital / siège / ville en **14 pt gras centré** |
| Séparateur | un paragraphe **Wingdings** (20 pt, puis 8 pt), centré, au-dessus et au-dessous du titre |
| Titre de l'acte | `STATUTS` **18 pt** gras centré (22 pt sur la page de garde ; 16 pt pour `DECLARATION NOTARIEE DE SOUSCRIPTION ET DE VERSEMENT`) |
| Corps | Century Gothic **11 pt**, retrait de première ligne **1,00 cm** (1,25 cm pour les comparutions), **sans** justification forcée |
| Titre d'article | `ARTICLE n - INTITULÉ`, **gras souligné centré**, 11 pt |
| Numérotation des articles | continue, de 1 à 25 (SARLU). Le séparateur oscille entre `-` et `–` **dans la référence elle-même** — conservé tel quel |
| Listes (objet social, formalités) | numérotation Word, une entrée par ligne, terminées par ` ;` sauf la dernière par ` .` |
| Clôture | `DONT ACTE EN MINUTE SUR HUIT (08) PAGES`, **aligné à droite**, gras souligné |
| Signatures | `L'Associé Unique` / `Le Notaire` / `Maître Ayelama BAH`, centrés, gras souligné |

## 3. Écriture des valeurs — la partie qui engage le moteur

C'est le relevé qui compte : ces règles ne sont **pas** dans les gabarits, elles sont produites
par le code. Chacune est déclarée **à un seul endroit** (colonne de droite).

| Donnée | Forme de l'étude (relevée) | Produit par |
|---|---|---|
| **Nom d'une personne physique** | « Monsieur Ousman **JALLOH** », « Monsieur Thierno Diafar **DIALLO** » — prénoms en casse de saisie, **nom de famille en capitales**. 10 occurrences, aucun contre-exemple | `VariantesRedaction::nomNotarial()` |
| **Civilité** | en toutes lettres : « Monsieur », « Madame » — jamais « M. » | `VariantesRedaction` (`civilite_longue`) |
| **Dénomination, siège** | **capitales** partout (en-tête, article 4, DNSV, insertion, RCCM) | `ActesGeneratorService::remplirQuestionnaire()` |
| **Montant** | lettres **en capitales**, puis chiffres entre parenthèses, puis la devise : `DIX MILLIONS (10.000.000) FRANCS GUINEENS` | `NombreEnLettres` + `FormatNombre` |
| **Séparateur de milliers** | le **point** : `10.000.000`. ⚠️ `FACTURE.xls` emploie l'**espace** dans sa colonne Montant (`4 500 000`) mais le **point** dans le montant écrit en toutes lettres (`(6.004.000) FRANCS GUINEENS`). Le point partout est l'arbitrage de l'étude du 2026-11-16 (R13/R16) | `FormatNombre::milliers()` |
| **`GNF`** | écrit `FRANCS GUINEENS` **en capitales, après** le montant, dans les actes ; `GNF` seulement dans la note de frais | les gabarits |
| **Quantité en lettres** | minuscules + chiffres : « quatre-vingt-dix-neuf (99) années », « deux (02) des conditions » | `NombreEnLettres` |
| **Pluriel de `cent` / `quatre-vingt`** | `s` **en fin de nombre** (« deux cents »), **pas** devant `mille` (« cinq cent mille »), **oui** devant `millions` (« deux cents millions ») | `NombreEnLettres` — §5 |
| **Date de l'acte** | `L'AN DEUX MILLE VINGT SIX ;` / `LE DIX-NEUF NOVEMBRE ;` — **capitales**, deux lignes, chacune close par ` ;` | `annee_lettres` + `date_acte_lettres` |
| **Date d'état civil / de pièce** | « le **quinze Février mille neuf cent quatre-vingt** » — jour en lettres minuscules, mois **Capitale initiale**, année en lettres minuscules et **invariable** ; le 1er se dit « premier » | `VariantesRedaction::dateRedigee()` |
| **Date courte** (RCCM, en-têtes) | « 19 Novembre 2026 » — jour sur 2 chiffres, mois en toutes lettres capitale initiale | `VariantesRedaction::dateCourte()` |
| **Millésime** | invariable : « mille neuf cent quatre-vingt », jamais « quatre-vingts » | `NombreEnLettres::millesime()` — §5 |
| **Adresse de l'office** | « Nongo, **3ème Etage**, Immeuble VISTA BANK » — ⚠️ « aucune en exposant » était **faux** : ce relevé lisait le texte, pas la forme. Mesuré le 2026-12-10 (`tools/fidelite/`) : 12 occurrences sur 12, « ème » en exposant ; le moteur le rend ainsi depuis (`GabaritWord::remplacerAvecExposants()`, décision #175) | `ActesGeneratorService::remplirConstantesOffice()` |

### Ce qu'on ne déduit pas du document

- **`L'AN DEUX MILLE VINGT SIX`** : les 4 occurrences de l'année de l'acte s'écrivent **sans
  trait d'union** entre `VINGT` et `SIX`, alors que les mêmes dizaines en portent un partout
  ailleurs (« deux mille vingt-cinq », « deux mille vingt-quatre »). L'étude écrit par ailleurs
  2027 de **deux façons** dans le même corpus (« Deux Mille vingt-sept » et « Deux Mille vingt
  Sept »). Rien ne permet de trancher entre une règle et une habitude de frappe : le moteur
  écrit `DEUX MILLE VINGT-SIX` (orthographe courante) et **le point est signalé à l'étude**.
- **Accord du participe sur la pièce** : « titulaire **du passeport** … **délivré** ». Pour une
  CNI, l'étude n'a fourni aucun exemple ; `piece_type` étant un texte libre, le genre n'est pas
  devinable. Le moteur écrit « titulaire du CNI … délivré » — à faire confirmer.
- **Nombre de pages** (`DONT ACTE EN MINUTE SUR HUIT (08) PAGES`) : la pagination n'existe
  qu'après production. Les gabarits laissent des pointillés, l'étude les complète.

## 4. Correspondance document de référence ↔ modèle

| Document de référence | Modèle | État |
|---|---|---|
| `STATUTS.doc` (KOUMI, SARLU) | Statuts SARLU | ✅ actif, balisé sur ce fichier |
| `PAGE DE GARDE.doc` | Page de garde SARLU | ✅ actif |
| `ATTESTATION DE DEPÔT DU CAPITAL.docx` | Attestation de dépôt du capital SARL | ✅ actif *(ce fichier de la racine est celui de NEXIUM SARL, doublon du sous-dossier — voir `06` §1)* |
| `ATTESTATION DE DEPOT.docx` | Attestation de dépôt du capital SARLU | ✅ actif |
| `DECLARATION SUR L'HONNEUR.doc` | Déclaration sur l'honneur SARLU | ✅ actif |
| `DNSV.docx` | DNSV SARLU | ✅ actif |
| `RCCM.doc` | RCCM SARLU | ✅ actif |
| `INSERTIONGLOBAL KOUMI….doc` | Insertion au JORG SARLU | ✅ actif |
| `SARL/` (7 fichiers, NEXIUM) | Statuts / Page de garde / Attestation / Déclaration / DNSV / Insertion / RCCM **de SARL** | ✅ actifs |
| `SARL/DOUSSOU AGRO INDUSTRIES SARLU .docx` | *courrier de transmission* | ❌ **aucun modèle** — correspond au modèle de courrier n° 2, non rebalisé |
| `FACTURE.xls` (×2) | Note de frais (`FactureGeneratorService`, `modeles/facture-notariale.docx`) | ⚠️ modèle distinct, **non confronté** à ce `.xls` dans cette passe |
| `QUESTIONNAIRE SA / SARL / SAS / SUCCURSALE …doc` | — | ❌ ce sont des **questionnaires de saisie**, pas des actes : hors du périmètre |

### Formes sociales sans aucun gabarit fourni par l'étude

Aucun document de référence n'existe pour elles ; les modèles sont **inactifs et sans fichier** :

- **SA** : statuts, page de garde, attestation, déclaration sur l'honneur, DNSV, insertion, RCCM
- **SAS / SASU** : statuts, page de garde, insertion, RCCM, déclaration sur l'honneur *(attestation et DNSV SAS/SASU sont actifs, hérités d'un balisage antérieur et **non confrontés** à un document final)*
- **SNC, GIE** : l'ensemble

Les fichiers bruts de SARL/SAS/SASU attendent dans `storage/app/private/modeles/_a_baliser/`.

## 5. Écarts corrigés dans cette passe (2026-11-30)

Mesurés sur le dossier réel `SOC-2026-0028`, les 7 actes SARLU générés et relus.

| # | Ce que le moteur écrivait | Ce que l'étude écrit | Correction |
|---|---|---|---|
| 1 | `Monsieur Michel Oliano` | `Monsieur Michel OLIANO` | `VariantesRedaction::nomNotarial()`, appliqué dans `remplirQuestionnaire()` et `remplirBlocRepetable()`. **Jamais de découpage** : la composition n'a lieu que si `prenoms` **et** `nom_famille` sont connus (5 questionnaires sur 33, plus toute fiche client liée) ; sinon la saisie sort telle quelle |
| 2 | `UN MILLION CINQ CENTS MILLE (1.500.000)` | `… CINQ CENT MILLE …` | `NombreEnLettres` : `cent` / `quatre-vingt` perdent le `s` devant `mille` (invariable) et le gardent devant `millions`. **6 valeurs nominales de parts en base** le déclenchaient — c'est l'article 7 de chaque statuts |
| 3 | `Nongo, 3ᵉ étage, Immeuble VISTA BANK` | `Nongo, 3ème Etage, …` (« ème » en exposant — rétabli le 2026-12-10, #175) | constante `office.adresse` |
| 4 | `MILLE NEUF CENT QUATRE-VINGTS` dans `_lettres`, `… QUATRE-VINGT` dans `_texte` — **dans le même acte** | invariable partout | `NombreEnLettres::millesime()`, désormais employé aux **six** endroits qui écrivaient une année en lettres (ils étaient cinq à l'ignorer) |

Garde-fous : `tests/Unit/NombreEnLettresTest.php` (les trois positions du pluriel + le millésime,
avec l'assertion qui **oppose** `millesime()` et `convertir()`) et deux cas ajoutés à
`VariantesRedactionTest` (dont celui qui interdit le découpage).

## 6. Vérification

Les 7 actes SARLU régénérés sur `SOC-2026-0028` et relus paragraphe par paragraphe :

- marges, polices, corps, alignements, retraits et numérotation **identiques** à la référence
  (diff structurel des 14 gabarits contre les 14 fichiers de l'étude : **aucun** écart de forme) ;
- **aucune balise non résolue** dans les 7 documents ;
- les 4 écarts du §5 corrigés, **sans effet collatéral** (diff avant/après : seules les lignes
  visées changent ; le RCCM, qui écrit `NOM` et `PRÉNOM` en cases séparées, est inchangé).

Suite complète : **954 tests, 943 passent**. Les 10 échecs et 1 erreur sont ceux d'avant cette
passe et sans rapport (mots de passe, inscription, pièces non vérifiées, nom de fichier de
facture, fabrique de notifications).

## 7. Ce qui reste ouvert

| Point | Pourquoi |
|---|---|
| Trait d'union de l'année de l'acte | §3 — l'étude est incohérente avec elle-même, à trancher par elle |
| « titulaire **du** CNI … **délivré** » | §3 — aucun exemple fourni pour une CNI |
| Nombre de pages de la minute | pointillés, comme décidé au `06` §5 |
| N° et date RCCM de l'insertion, date de signature du RCCM | pointillés, idem |
| Note de frais vs `FACTURE.xls` | le modèle existe et sert ; sa confrontation au `.xls` relève de la facturation, pas des actes |
| Courrier DOUSSOU | modèle de courrier n° 2, à rebaliser |
| SA, SAS, SASU, SNC, GIE | l'étude n'a fourni aucun document final ; rien à aligner tant qu'il n'y en a pas |
