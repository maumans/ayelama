# Dictionnaire des balises — Office Notarial Ayelama BAH

> Guide pratique pour normaliser les modèles `.docx`.  
> **Règle** : remplacer chaque marqueur original (pointillés, MAJUSCULES, instructions) par la balise `${nom_balise}` correspondante.  
> **Convention de nommage** : `bloc.champ` en `snake_case` minuscule.  
> Tout montant a deux variantes : `_chiffres` (saisi) et `_lettres` (généré automatiquement).  
> Toute date a la variante `_jma` (JJ/MM/AAAA) et parfois `_lettres` (en toutes lettres).

---

## Sommaire des blocs

| Bloc | Préfixe balise | Usage principal |
|------|---------------|-----------------|
| [Office (constantes)](#1-bloc-office--constantes-de-loffice) | `office.` | En-tête de tous les actes |
| [Dossier](#2-bloc-dossier) | `dossier.` | Référence, date de l'acte |
| [Personne physique](#3-bloc-personne-physique) | `pp.` | Associé unique, gérant (SARLU/SASU), vendeur |
| [Acquéreur](#acquéreur) | `acq.` | Vente — distinct du vendeur `pp.*` |
| [Locataire](#locataire) | `loc.` | Bail — distinct du bailleur `pp.*` |
| [Personne morale](#4-bloc-personne-morale) | `pm.` | Associé société, représentant |
| [Société](#5-bloc-société) | `soc.` | Statuts, DNSV, Page de garde, RCCM, JAL |
| [Blocs répétables](#blocs-répétables-associés-gérants-administrateurs) | `associes`, `gerants`, `administrateurs`, `actionnaires`, `membres` | Listes de personnes |
| [Bien immobilier](#6-bloc-bien-immobilier) | `bien.` | Contrat de vente, bail à construction |
| [Banque / Hypothèque](#7-bloc-banque--hypothèque) | `bq.` | Hypothèque, courriers banque |
| [Bail](#8-bloc-bail) | `bail.` | Contrat de bail habitation, pro, à construction |
| [Courrier](#9-bloc-courrier) | `cr.` | Les 13 courriers de transmission |
| [Facture](#10-bloc-facture) | `fac.` | Notes de frais, bordereaux |
| [Dissolution et liquidation](#dissolution-et-liquidation) | `dissolution.` + `liquidateur.` + `cloture.` | Dissolution anticipée, puis clôture de la liquidation — **deux dossiers** |
| [Modification de statuts](#10-bis-blocs-modification-de-statuts) | `modif.` + `ag.` + `gerant_sortant.` / `gerant_entrant.` | Acte de cession, PV d'AGE, statuts mis à jour, DNSV, déclaration RCCM |

---

## 1. Bloc OFFICE — Constantes de l'Office

> Ces valeurs sont **stockées en configuration**, **jamais saisies** dans un formulaire.  
> Le service les injecte automatiquement dans tous les documents.

| Balise | Valeur fixe | Marqueurs à remplacer dans le .docx |
|--------|------------|--------------------------------------|
| `${office.notaire}` | `Maître Ayelama BAH` | `MAITRE AYELAMA BAH`, `Maître …………` |
| `${office.titre}` | `Notaire` | `Notaire` (déjà correct en général) |
| `${office.charge}` | `n°21` | `n°…`, `N° DE CHARGE` |
| `${office.residence}` | `Ratoma` | `COMMUNE DE RÉSIDENCE`, `Ratoma` |
| `${office.adresse}` | `Nongo, 3ème Etage, Immeuble VISTA BANK` (« ème » en exposant) | `ADRESSE DE L'OFFICE`, `Nongo……` |
| `${office.bp}` | `BP 2668/2868` | `BP …………` |
| `${office.commune}` | `Commune de Ratoma/Lambanyi` | `COMMUNE DE RATOMA`, `……………` |
| `${office.telephones}` | `622 49 69 44 / 664 20 96 07 / 655 61 38 38` | `Tél : …………`, `TEL :` |
| `${office.email}` | `ayelama.bah@notaire-guinee.com` | `email@…`, `EMAIL :` |

---

## 2. Bloc DOSSIER

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${dossier.reference}` | Référence automatique du dossier (ex : `VTE-2026-0012`) | Texte | `N° DE DOSSIER`, `Réf. …………` |
| `${date_acte_jma}` | Date de signature de l'acte (JJ/MM/AAAA) | Date | `J/M/A`, `(JOUR/MOIS/AN)`, `LE …………`, `……/……/………` |
| `${annee_lettres}` | Année en lettres majuscules | Texte auto | `DEUX MILLE VINGT…`, `(ANNÉE EN LETTRES)` |
| `${date_acte_lettres}` | Jour + mois en lettres, sans l'année (`TRENTE JUIN`) — à utiliser quand l'année est déjà affichée juste au-dessus via `${annee_lettres}` | Texte auto | `LE (DATE SANS ANNÉE)`, `LE (DATE EN LETTRES)` |
| `${date_acte_lettres_complete}` | Date complète en lettres (`LE TRENTE JUIN DEUX MILLE VINGT-SIX`) | Texte auto | `LE (DATE COMPLÈTE)` |

---

## 3. Bloc PERSONNE PHYSIQUE

> Utilisé pour : associé, gérant, vendeur, acquéreur, bailleur, preneur, emprunteur, déclarant.  
> Dans les statuts et DNSV, les personnes sont en **liste répétable** : `${bloc_associe}…${/bloc_associe}`.  
> Préfixe par défaut : `pp.` — en liste : `pp_1.`, `pp_2.` ou via bloc clonable.

### 3.1 État civil

| Balise | Description | Type / Valeurs | Marqueurs à remplacer |
|--------|------------|----------------|-----------------------|
| `${pp.civilite}` | M. ou Mme | Énumération : `M. / Mme` | `M./Mme`, `CIVILITE`, `……` avant le nom |
| `${pp.prenom_nom}` | Prénom(s) et Nom de famille | Texte | `PRENOM ET NOM`, `NOM ET PRENOM(S)`, `……………………` |
| `${pp.ne_a}` | Lieu de naissance (ville) | Texte | `NÉ(E) À …………`, `LIEU DE NAISSANCE` |
| `${pp.date_naissance}` | Date de naissance (JJ/MM/AAAA) | Date | `LE …………`, `DATE DE NAISSANCE : …………` |
| `${pp.nationalite}` | Nationalité | Texte (déf. `Guinéenne`) | `DE NATIONALITÉ …………`, `NATIONALITÉ` |
| `${pp.situation_matrimoniale}` | Célibataire / Marié(e) / Divorcé(e) / Veuf(ve) | Énumération | `SITUATION MATRIMONIALE`, `…………` |
| `${pp.regime_matrimonial}` | Séparation de biens / Communauté | Texte (vente uniquement) | `RÉGIME MATRIMONIAL`, `(À PRÉCISER)` |

### 3.2 Adresse

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${pp.demeurant_ville}` | Ville de résidence | Texte | `VILLE`, `DEMEURANT À …………` |
| `${pp.quartier}` | Quartier | Texte | `QUARTIER`, `QUARTIER : …………` |
| `${pp.commune}` | Commune | Texte | `COMMUNE`, `COMMUNE DE …………` |
| `${pp.pays}` | Pays | Texte (déf. `République de Guinée`) | `PAYS`, `EN RÉPUBLIQUE DE …………` |

### 3.3 Pièce d'identité

| Balise | Description | Type / Valeurs | Marqueurs à remplacer |
|--------|------------|----------------|-----------------------|
| `${pp.piece_type}` | Type de document | Énumération : `Passeport / CNI CEDEAO` | `PASSEPORT/CNI`, `PIÈCE D'IDENTITÉ`, `…………` |
| `${pp.piece_numero}` | Numéro de la pièce | Texte | `N° …………`, `NUMÉRO …………` |
| `${pp.piece_delivree_le}` | Date de délivrance (JJ/MM/AAAA) | Date | `DÉLIVRÉE LE …………`, `DATE DE DÉLIVRANCE` |
| `${pp.piece_delivree_a}` | Lieu de délivrance | Texte | `À …………`, `PAR …………` |
| `${pp.piece_expire_le}` | Date d'expiration (JJ/MM/AAAA) | Date | `VALABLE JUSQU'AU …………`, `EXPIRE LE …………` |

### 3.4 Contact

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${pp.telephone}` | Numéro de téléphone | Texte | `TEL : …………`, `TÉLÉPHONE …………` |
| `${pp.email}` | Adresse email | Texte | `EMAIL : …………`, `@` |

### 3.5 Pièces jointes attendues (non injectées dans l'acte — pour la checklist)

- `cni` — Copie CNI / Passeport
- `certificat_residence` — Certificat de résidence
- `photos` — 2 photos d'identité
- `casier_judiciaire` — Casier judiciaire (dirigeants uniquement)

---

## Acquéreur

> Utilisé dans les contrats de **vente** uniquement, distinct du vendeur (`pp.*`).

| Balise | Description | Marqueurs à remplacer |
|--------|------------|----------------------|
| `${acq.civilite}` | M. / Mme | `M./Mme` (côté acquéreur) |
| `${acq.prenom_nom}` | Nom complet de l'acquéreur | `NOM DE L'ACQUÉREUR`, `AU PROFIT DE …………` |
| `${acq.nationalite}` | Nationalité | `DE NATIONALITÉ …………` |
| `${acq.adresse}` | Adresse complète | `DEMEURANT À …………` |
| `${acq.piece_type}` | Type de pièce d'identité | `CNI CEDEAO / Passeport` |
| `${acq.piece_numero}` | Numéro de pièce | `N° …………` |
| `${acq.telephone}` | Téléphone | `TEL …………` |
| `${acq.email}` | Email | `EMAIL …………` |

---

## Locataire

> Utilisé dans les **baux** uniquement, distinct du bailleur (`pp.*`).

| Balise | Description | Marqueurs à remplacer |
|--------|------------|----------------------|
| `${loc.civilite}` | M. / Mme | `M./Mme` (côté locataire) |
| `${loc.prenom_nom}` | Nom complet du locataire | `LE PRENEUR …………`, `LOCATAIRE …………` |
| `${loc.nationalite}` | Nationalité | `DE NATIONALITÉ …………` |
| `${loc.adresse}` | Adresse complète | `DEMEURANT À …………` |
| `${loc.piece_type}` | Type de pièce d'identité | `CNI CEDEAO / Passeport` |
| `${loc.piece_numero}` | Numéro de pièce | `N° …………` |
| `${loc.telephone}` | Téléphone | `TEL …………` |
| `${loc.email}` | Email | `EMAIL …………` |

---

## Blocs répétables — Associés, Gérants, Administrateurs

> **Syntaxe PhpWord** : le bloc dans le `.docx` est délimité par `${associes}` … `${/associes}`.  
> PhpWord clone le bloc N fois (`cloneBlock`). Les variables internes sont indexées : `${associes#1.nom}`, `${associes#2.nom}`, etc.  
> **Nommage en base** : les données sont stockées en JSON sous `donnees.associes = [{nom:'...', parts_chiffres:'100'}, ...]`.

### Bloc `associes` — Associés (SARL, SAS, SA, SNC, GIE)

| Balise | Description | Type |
|--------|------------|------|
| `${associes#N.nom}` | Nom / dénomination de l'associé | Texte |
| `${associes#N.type_personne}` | Personne physique / Personne morale | Énumération |
| `${associes#N.parts_chiffres}` | Nombre de parts / actions | Entier |
| `${associes#N.parts_lettres}` | Nombre de parts en lettres | **Auto** |
| `${associes#N.nationalite}` | Nationalité / Pays | Texte |
| `${associes#N.adresse}` | Adresse | Texte |
| `${associes#N.cni}` | N° pièce d'identité / RCCM | Texte |

### Bloc `actionnaires` — Actionnaires SA

| Balise | Description | Type |
|--------|------------|------|
| `${actionnaires#N.nom}` | Nom / dénomination | Texte |
| `${actionnaires#N.type_personne}` | PP / PM (obligatoire depuis le 2026-12-11) | Énumération |
| `${actionnaires#N.actions_chiffres}` | Nombre d'actions | Entier |
| `${actionnaires#N.actions_lettres}` | Nombre d'actions en lettres | **Auto** |
| `${actionnaires#N.libere_chiffres}` / `_lettres` / `_formate` | Montant versé par ce souscripteur | Montant |
| `${actionnaires#N.libere_pourcentage}` / `_lettres` | « 43,66 » / « quarante-trois virgule soixante-six » — versé ÷ souscrit | **Auto** |
| `${actionnaires#N.pourcentage_capital}` | « 71 », « 14,5 » — part du capital | **Auto** |
| `${actionnaires#N.sigle}`, `.forme`, `.capital_chiffres`, `.rccm`, `.rccm_date` (`_texte`…) | Personne morale | Texte / date |
| `${actionnaires#N.representant_legal}`, `.representant_qualite` | Représentant de la personne morale | Texte |
| … | Toute l'identité d'un associé (état civil, pièce, `repr_*`) | |

Sous-blocs **dérivés** (2026-12-11) : `${actionnaires_morales}` puis `${actionnaires_physiques}`, mêmes
balises, numérotation `numero` continue (les sociétés d'abord).

### Bloc `gerants` — Gérants (SARL multi-gérants)

| Balise | Description | Type |
|--------|------------|------|
| `${gerants#N.civilite}` | M. / Mme | Énumération |
| `${gerants#N.prenom_nom}` | Nom et prénoms | Texte |
| `${gerants#N.ne_a}` | Lieu de naissance | Texte |
| `${gerants#N.date_naissance}` | Date de naissance | Date |
| `${gerants#N.nationalite}` | Nationalité | Texte |
| `${gerants#N.adresse}` | Adresse | Texte |
| `${gerants#N.piece_numero}` | N° pièce d'identité | Texte |

### Bloc `administrateurs` — Conseil d'Administration SA / Administrateurs GIE

| Balise | Description | Type |
|--------|------------|------|
| `${administrateurs#N.fonction}` | SA : « Président du Conseil d'Administration » / « Administrateur » ; GIE : texte libre | Texte |
| `${administrateurs#N.fonction_accordee}` | SA : « Présidente du Conseil d'Administration » pour une femme | **Auto** |
| `${administrateurs#N.fonction_sigle}` | SA : « PCA » | **Auto** |
| `${administrateurs#N.prenom_nom}` | Nom et prénoms | Texte |
| SA : identité complète du gérant | civilité, état civil, adresse, pièce | |
| GIE : `${administrateurs#N.adresse}` | Adresse | Texte |

SA (2026-12-11) : la direction générale est le bloc `${dirigeants}` (DG, DGA — `fonction_sigle` « DG »,
« DGA »), décliné en `${directeurs_generaux}` / `${directeurs_generaux_adjoints}` ; `${pca.*}` et `${dg.*}` à plat ;
`${organes}` le PCA puis la direction générale (tableau des dirigeants du RCCM Mo).

### Bloc `membres` — Membres GIE

| Balise | Description | Type |
|--------|------------|------|
| `${membres#N.nom}` | Nom / dénomination | Texte |
| `${membres#N.type_personne}` | PP / PM | Énumération |
| `${membres#N.apport_chiffres}` | Apport en GNF | Montant |
| `${membres#N.apport_lettres}` | Apport en lettres | **Auto** |
| `${membres#N.adresse}` | Adresse | Texte |

---

## Dissolution et liquidation

Une dissolution-liquidation se traite en **deux dossiers**, distingués par
`${dissolution.phase}` : l'assemblée qui dissout et nomme le liquidateur, puis — des mois ou
des années plus tard — celle qui approuve les comptes et donne quitus. Les balises de la
phase 2 sont vides dans un dossier de phase 1, et réciproquement.

⚠️ **Changement du 2026-09-28** : `${liquidateur.nom}` est remplacé par
`${liquidateur.prenom_nom}`, et le bloc liquidateur porte désormais l'état civil et la pièce
d'identité complets — c'est lui qui représente la société pendant toute la liquidation et qui
signe les actes. `${liquidateur.adresse}` reste disponible, recomposée depuis le quartier, la
commune et la ville. Aucun modèle en service n'était concerné : les deux gabarits de
dissolution étaient des marque-places sans fichier.

### Phase 1 — Dissolution anticipée

| Balise | Description | Marqueurs à remplacer |
|--------|------------|----------------------|
| `${soc.rccm}` | Numéro RCCM de la société dissoute | `RCCM N° …………` |
| `${dissolution.phase}` | Dissolution anticipée / Clôture de la liquidation | — |
| `${dissolution.date_assemblee}` | Date de l'assemblée de dissolution | `EN DATE DU …………` |
| `${dissolution.raison}` | Raison / motif de dissolution | `POUR LES MOTIFS SUIVANTS : …………` |
| `${dissolution.type}` | Amiable / Judiciaire | `(TYPE DE DISSOLUTION)` |

### Phase 1 — Associé unique requérant

Le procès-verbal comparaît « A LA REQUETE DE : Monsieur …, agissant en qualité de gérant », puis
« **A ce, non présent, mais représenté par** Monsieur …, en vertu des pouvoirs qui lui ont été
conférés … aux termes d'une procuration ». D'où le préfixe `pp.*`, qui porte déjà toute
l'identité, le sous-espace `pp.repr_*` du mandataire, et surtout :

| Balise | Description |
|--------|------------|
| `${pp.civilite}` / `${pp.prenom_nom}` | Identité, ou dénomination si l'associé est une société |
| `${pp.qualite}` | Qualité à l'acte (« gérant de la Société ») |
| `${pp.comparution}` | **Phrase entière** de comparution — « A ce, présent » ou « ici représenté par … en vertu d'une procuration du … ». Composée par le moteur : un modèle Word n'a pas de conditionnel |
| `${pp.repr_*}` | Le mandataire, si l'associé est représenté |

### Phase 1 — Liquidateur

Bloc complet d'identité, dérivé de celui du gérant : toutes les balises `${ger.*}` existent en
`${liquidateur.*}` (état civil, résidence, pièce d'identité). Les principales :

| Balise | Description | Marqueurs à remplacer |
|--------|------------|----------------------|
| `${liquidateur.civilite}` | M. / Mme / Mlle | — |
| `${liquidateur.prenom_nom}` | Nom et prénoms du liquidateur | `LIQUIDATEUR : …………` |
| `${liquidateur.qualite}` | Qualité (associé, tiers désigné) | `EN SA QUALITÉ DE …………` |
| `${liquidateur.adresse}` | Adresse recomposée (quartier, commune, ville) | `DEMEURANT …………` |
| `${liquidateur.piece_type}` / `${liquidateur.piece_numero}` | Pièce d'identité | `TITULAIRE DE LA CNI N° …………` |
| `${liquidateur.pouvoirs}` | Pouvoirs conférés par l'assemblée | `AVEC LES POUVOIRS SUIVANTS : …………` |
| `${liquidateur.type_personne}` | Personne physique ou morale | — |
| `${liquidateur.forme}` / `${liquidateur.rccm}` | Si le liquidateur est un cabinet | `LE CABINET ………… SARLU` |
| `${liquidateur.representant_legal}` | « Le Cabinet … **représenté par** Monsieur … » | `REPRESENTE PAR …………` |
| `${liquidateur.duree_mandat_chiffres}` | Durée du mandat, en mois | `POUR UNE DUREE DE ………… MOIS` |
| `${liquidateur.duree_mandat_lettres}` | La même, en toutes lettres (dérivée) | `trois (03) mois` |
| `${liquidateur.remuneration}` | Rémunération décidée | `SA REMUNERATION SERA …………` |

⚠️ **Le liquidateur peut être une société** — c'est le cas de l'acte de référence. Les balises
`forme`, `rccm` et `representant_legal` ne se remplissent que si la fiche liée est une personne
morale ; `${liquidateur.prenom_nom}` porte alors la dénomination.

### Phase 1 — Siège de la liquidation et mentions dérivées

| Balise | Description |
|--------|------------|
| `${dissolution.date_effet}` | Date d'effet de la dissolution (à défaut, celle de l'assemblée) |
| `${dissolution.siege_ville}` / `_commune` / `_quartier` | **Siège de la liquidation**, distinct du siège social |
| `${dissolution.rccm_modificatif}` | N° de déclaration modificative — vide jusqu'au retour du greffe |
| `${soc.mention_liquidation}` | « (EN LIQUIDATION) », « (RADIÉE) »… **dérivée du statut de la fiche** |
| `${soc.duree_lettres}` | Durée statutaire initiale en toutes lettres — « quatre-vingt-dix-neuf » |
| `${dissolution.duree_reduite}` | Durée écoulée, **calculée** — « deux ans, trois mois et onze jours » |
| `${dissolution.date_expiration}` | Date à laquelle la durée réduite expire |

⚠️ Les quatre dernières sont **dérivées à la génération**, jamais saisies. `duree_reduite` se
calcule depuis `soc.date_constitution` et la date d'effet : l'acte de référence de l'étude s'y
trompait de vingt jours, et un calcul ne s'y trompe pas.

### Phase 2 — Clôture de la liquidation

| Balise | Description | Marqueurs à remplacer |
|--------|------------|----------------------|
| `${cloture.date_assemblee}` | Date de l'assemblée de clôture | `EN DATE DU …………` |
| `${cloture.quitus}` | Quitus donné au liquidateur (Oui / Non) | — |
| `${cloture.boni_chiffres}` | Boni de liquidation en chiffres | `SOIT ………… GNF` |
| `${cloture.boni_lettres}` | Boni en toutes lettres (dérivé) | `SOIT LA SOMME DE …………` |
| `${cloture.boni_formate}` | Boni avec séparateurs de milliers (dérivé) | `………… GNF` |
| `${cloture.observations}` | Observations de l'assemblée | — |

---

## 4. Bloc PERSONNE MORALE

> Utilisé pour un **associé qui est lui-même une société** (pas le gérant).

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${pm.denomination}` | Dénomination sociale | Texte | `NOM DE LA SOCIÉTÉ ASSOCIÉE`, `…………` |
| `${pm.forme}` | Forme juridique | Texte | `SARL / SAS / SA…` |
| `${pm.rccm}` | Numéro RCCM | Texte | `RCCM N° …………` |
| `${pm.representant_legal}` | Nom du représentant légal | Texte | `REPRÉSENTÉ PAR …………` |
| `${pm.siege}` | Siège social (adresse) | Texte | `DONT LE SIÈGE EST À …………` |

---

## 5. Bloc SOCIÉTÉ

> Cœur des statuts SARL, SARLU, SAS, SASU, SA, GIE.

### 5.1 Identification

| Balise | Description | Type / Valeurs | Marqueurs à remplacer |
|--------|------------|----------------|-----------------------|
| `${soc.denomination}` | Dénomination sociale de la société | Texte | `NOM DE LA SOCIÉTÉ`, `DÉNOMINATION SOCIALE`, `………………………` |
| `${soc.forme}` | Forme juridique | Énumération : `SARL / SARLU / SAS / SASU / SA / GIE` | `FORME JURIDIQUE`, `(SARL)`, `………` |
| `${soc.sigle}` | Sigle (optionnel) | Texte | `SIGLE : …………` (laisser vide si absent) |

### 5.2 Capital

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${soc.capital_chiffres}` | Montant du capital social en GNF | Montant (entier) | `MONTANT DU CAPITAL EN CHIFFRE`, `……………… GNF` |
| `${soc.capital_lettres}` | Capital en lettres majuscules | **Auto** depuis `capital_chiffres` | `MONTANT DU CAPITAL EN LETTRE`, `(CAPITAL EN TOUTES LETTRES)` |
| `${soc.capital_libere_chiffres}` | Capital libéré à la constitution (SA — min. ¼) | Montant | `CAPITAL LIBÉRÉ EN CHIFFRE`, `… GNF LIBÉRÉS` |
| `${soc.capital_libere_lettres}` | Capital libéré en lettres | **Auto** | `CAPITAL LIBÉRÉ EN LETTRE` |
| `${soc.nombre_parts}` | Nombre de parts sociales (SARL/SARLU/SNC/GIE) | Entier | `NOMBRE DE PARTS`, `………` |
| `${soc.nombre_actions}` | Nombre d'actions (SA/SAS/SASU) | Entier | `NOMBRE D'ACTIONS`, `………` |
| `${soc.valeur_nominale_chiffres}` | Valeur nominale d'une part/action en GNF | Montant | `VALEUR NOMINALE EN CHIFFRE`, `………… GNF PAR PART/ACTION` |
| `${soc.valeur_nominale_lettres}` | Valeur nominale en lettres | **Auto** | `VALEUR NOMINALE EN LETTRE` |

### 5.3 Siège social

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${soc.siege_quartier}` | Quartier du siège | Texte | `QUARTIER`, `………………` |
| `${soc.siege_commune}` | Commune du siège | Texte | `COMMUNE`, `COMMUNE DE ………` |
| `${soc.siege_ville}` | Ville du siège | Texte | `VILLE`, `À …………` |
| `${soc.email_societe}` | Email de la société | Texte | `EMAIL SOCIÉTÉ`, `@………` |
| `${soc.telephone_societe}` | Téléphone de la société | Texte | `TEL SOCIÉTÉ`, `………………` |

### 5.4 Objet et durée

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${soc.objet_social}` | Objet social (liste des secteurs d'activité) | Texte long | `OBJET SOCIAL`, `(DÉCRIRE L'ACTIVITÉ)`, `………………………………` |
| `${soc.duree}` | Durée de la société en années | Entier (déf. `99`) | `DURÉE : … ANS`, `QUATRE-VINGT-DIX-NEUF (99) ANS` |
| ~~`${soc.exercice_social}`~~ | ⚠️ **Non résolvable** — la colonne `societes.exercice_social` existe et porte un défaut, mais aucune clé `soc.exercice_social` n'est projetée et **aucun des 37 gabarits ne cite cette balise** (mesuré le 2026-09-30). L'employer laisserait un trou dans l'acte. Donnée de registre, pas de questionnaire | — | — |

### 5.5 Direction (variable selon la forme)

#### SARL / SARLU — Gérant(s)

| Balise | Description | Marqueurs |
|--------|------------|-----------|
| `${soc.gerant_1}` | Nom complet du 1er gérant | `NOM DU GÉRANT`, `GÉRANT : …………` |
| `${soc.gerant_2}` | Nom du 2e gérant (si cogérance) | `2ème GÉRANT : …………` |

#### SAS / SASU — Président + DG

| Balise | Description | Marqueurs |
|--------|------------|-----------|
| `${soc.president_nom}` | Nom du Président | `PRÉSIDENT : …………` |
| `${soc.president_civilite}` | Civilité | `M./Mme` (Président) |
| `${soc.president_ne_a}` | Lieu de naissance | `NÉ(E) À …………` |
| `${soc.president_date_naissance}` | Date de naissance | `LE …………` |
| `${soc.president_nationalite}` | Nationalité | `DE NATIONALITÉ …………` |
| `${soc.president_adresse}` | Adresse | `DEMEURANT …………` |
| `${soc.president_piece_numero}` | N° pièce d'identité | `N° …………` |
| `${soc.dg_nom}` | Nom du Directeur Général (optionnel) | `DIRECTEUR GÉNÉRAL : …………` |
| `${soc.dg_civilite}` | Civilité DG | `M./Mme` (DG) |

#### SA — PCA + Conseil d'Administration + DG

Les champs plats `soc.pca_*` et `soc.dg_*` ont quitté le questionnaire SA le 2026-12-11 (0 dossier SA en
base) : le PCA est une ligne du bloc `administrateurs`, le DG une ligne du bloc `dirigeants`.

| Balise | Description | Marqueurs |
|--------|------------|-----------|
| `${pca.*}`, `${dg.*}` | Le PCA et le DG **à plat** (2026-12-11) : identité complète, `fonction_accordee`, `fonction_sigle` | `NOMME …………  EN QUALITÉ DE …` |
| Bloc `${directeurs_generaux}…` | Le DG | `DIRECTEUR GÉNÉRAL : …………` |
| Bloc `${administrateurs}…${/administrateurs}` | Liste des administrateurs (3-12) | Voir section **Blocs répétables** |
| `${requerant.*}` | Requérant de la DNS et du dépôt des PV (identité d'un gérant, `qualite`) | `A LA REQUETE DE …………` |
| `${soc.siege_texte}`, `${soc.siege_en_tete}` (« FIXE PROVISOIREMENT… »), `${soc.siege_fixe}` (« fixé à … ») | « PROVISOIREMENT A L’ETUDE NOTARIALE… » (case `soc.siege_chez_office`) ou « QUARTIER, COMMUNE DE …, VILLE, REPUBLIQUE DE GUINEE » | `SIÈGE SOCIAL : …………` |
| `${soc.banque_depot}` | Banque dépositaire | `DANS LES LIVRES DE …………` |
| `${soc.capital_libere_pourcentage}` / `_lettres` | « 54,20 » / « cinquante-quatre virgule vingt » | `… POURCENT (…%)` |
| `${soc.capital_a_liberer_chiffres}` / `_lettres` / `_formate` | Surplus à libérer (absent si tout est libéré) | `LE SURPLUS SOIT …………` |
| `${soc.nombre_souscripteurs}` / `_lettres` | « 03 » / « trois » — un bulletin par actionnaire | `… BULLETINS DE SOUSCRIPTION` |

#### GIE — Administrateurs

| Balise | Marqueurs |
|--------|-----------|
| Bloc `${administrateurs}…${/administrateurs}` | Voir section **Blocs répétables** |

### 5.6 Commissaires aux comptes (optionnel)

| Balise | Description | Marqueurs |
|--------|------------|-----------|
| `${cac_titulaire.prenom_nom}` | Nom du cabinet ou de l'expert titulaire | `COMMISSAIRE AUX COMPTES TITULAIRE`, `…………` |
| `${cac_titulaire.agrement}` | N° d'agrément à l'ordre | `N° D'AGRÉMENT`, `…………` |
| `${cac_titulaire.adresse}` | Adresse complète du titulaire | `ADRESSE DU COMMISSAIRE`, `…………` |
| `${cac_suppleant.prenom_nom}` | Nom du cabinet ou expert suppléant | `COMMISSAIRE SUPPLÉANT`, `…………` |
| `${cac_suppleant.agrement}` | N° d'agrément du suppléant | `N° D'AGRÉMENT SUPPLÉANT` |
| `${cac_suppleant.adresse}` | Adresse complète du suppléant | `ADRESSE DU SUPPLÉANT` |

> ⚠️ **SAS** : obligatoire si >50 % du capital détenu par des sociétés.  
> ⚠️ **SA** : capital minimum 140 000 000 GNF, libération minimale ¼ à la constitution.

### 5.7 Associés — Bloc répétable

> Utilise `${bloc_associe}…${/bloc_associe}` (cloneBlock PhpWord).  
> Chaque entrée contient les champs du **Bloc Personne physique** ou **Bloc Personne morale** + les champs de répartition ci-dessous.

| Balise | Description | Marqueurs |
|--------|------------|-----------|
| `${associe.prenom_nom}` | Nom de l'associé | `NOM DE L'ASSOCIÉ …………` |
| `${associe.nombre_parts}` | Nombre de parts apportées | `… PARTS SOCIALES` |
| `${associe.nombre_parts_lettres}` | Idem en lettres | `(… EN LETTRES) PARTS` |
| `${associe.montant_apport_chiffres}` | Montant de l'apport en GNF | `… GNF` |
| `${associe.montant_apport_lettres}` | Idem en lettres | **Auto** |
| `${associe.pourcentage}` | Pourcentage du capital | `(… %)` |

### 5.8 Immatriculation et publication

| Balise | Description | Marqueurs |
|--------|------------|-----------|
| `${soc.rccm_numero}` | Numéro RCCM obtenu | `RCCM N° …………` |
| `${soc.nif}` | Numéro d'Identification Fiscale | `NIF …………` |
| ~~`${soc.jal_journal}`~~ | ⚠️ **Non résolvable** — `societes.jal_journal` est bien **écrite** au retour de la formalité JAL ({@see DonneeAuRetour::JalJournal}), mais n'est projetée nulle part et **aucun gabarit ne la cite** (mesuré le 2026-09-30) : l'insertion est ce qu'on *envoie* au journal, elle ne peut pas en porter le nom. Donnée de registre | — |

---

## 6. Bloc BIEN IMMOBILIER

> Utilisé dans : Contrat de vente, Page de garde, Tableau de bordereau, Bail à construction.

### 6.1 Identification de la parcelle

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${bien.parcelle_numero}` | Numéro de parcelle | Texte | `PARCELLE N° …………`, `N° DE PARCELLE` |
| `${bien.lot_numero}` | Numéro de lot | Texte | `LOT N° …………` |
| `${bien.lieu_de}` | Lieu-dit / localisation | Texte | `LIEU-DIT …………`, `SIS À …………` |
| `${bien.nature_terrain}` | Nature du terrain | Énumération : `urbain bâti / non bâti` | `NATURE DU TERRAIN`, `(BÂTI/NON BÂTI)` |
| `${bien.usage}` | Usage | Énumération : `habitation / commercial / mixte` | `USAGE …………` |
| `${bien.superficie_m2}` | Superficie en m² | Décimal | `SUPERFICIE : … m²`, `D'UNE CONTENANCE DE …………` |
| `${bien.pcp}` | Plan de codification parcellaire | Texte | `PCP …………` |

### 6.2 Titre foncier

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${bien.titre_foncier_numero}` | Numéro du titre foncier | Texte | `TF N° …………`, `TITRE FONCIER N°` |
| `${bien.tf_date_jma}` | Date d'établissement du TF (JJ/MM/AAAA) | Date | `EN DATE DU …………` |
| `${bien.livre_foncier_ville}` | Ville du livre foncier | Texte | `DU LIVRE FONCIER DE …………` |
| `${bien.tf_volume}` | Volume du livre foncier | Texte | `VOLUME …………` |
| `${bien.tf_folio}` | Folio | Texte | `FOLIO …………` |
| `${bien.tf_annee}` | Année du TF | Texte | `ANNÉE …………` |

> ℹ️ Pour la **vente sans titre foncier**, les balises `bien.tf_*` sont absentes du modèle — utiliser le modèle variante.

### 6.3 Limites (bail à construction obligatoire, vente optionnel)

| Balise | Description | Marqueurs |
|--------|------------|-----------|
| `${bien.limites_ne}` | Limite Nord-Est | `NORD-EST : …………`, `AU NORD-EST …………` |
| `${bien.limites_so}` | Limite Sud-Ouest | `SUD-OUEST : …………` |
| `${bien.limites_se}` | Limite Sud-Est | `SUD-EST : …………` |
| `${bien.limites_no}` | Limite Nord-Ouest | `NORD-OUEST : …………` |

### 6.4 Origine de propriété et prix

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${bien.origine_propriete}` | Comment le vendeur a acquis le bien | Texte long | `(DÉCRIRE L'ORIGINE)`, `PROVENANT DE …………` |
| `${bien.prix_vente_chiffres}` | Prix de vente en GNF | Montant | `PRIX DE VENTE EN CHIFFRE`, `… GNF` |
| `${bien.prix_vente_lettres}` | Prix en lettres majuscules | **Auto** | `PRIX DE VENTE EN LETTRE`, `(EN TOUTES LETTRES) FRANCS GUINÉENS` |

---

## 7. Bloc BANQUE / HYPOTHÈQUE

> Utilisé dans : contrat d'hypothèque, mainlevée, courriers banque.  
> Débiteur / Emprunteur = `pp.*` (voir section 3).

### 7.1 Identification de la banque

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${bq.denomination}` | Dénomination de la banque | Texte | `NOM DE LA BANQUE`, `BANQUE : …………` |
| `${bq.forme}` | Forme juridique | Texte | `SA / SAS…` |
| `${bq.siege_quartier}` | Quartier du siège | Texte | `QUARTIER …………` |
| `${bq.siege_commune}` | Commune du siège | Texte | `COMMUNE …………` |
| `${bq.siege_ville}` | Ville | Texte | `VILLE …………` |
| `${bq.representant_nom}` | Nom du représentant légal | Texte | `REPRÉSENTÉ PAR …………`, `DIRECTEUR GÉNÉRAL` |
| `${bq.representant_qualite}` | Qualité du représentant | Texte | `EN SA QUALITÉ DE …………`, `FONDÉ DE POUVOIR` |

### 7.2 Crédit et garantie

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${bq.montant_credit_chiffres}` | Montant du crédit accordé (GNF) | Montant | `MONTANT DU CRÉDIT EN CHIFFRE`, `… GNF` |
| `${bq.montant_credit_lettres}` | Montant en lettres | **Auto** | `MONTANT DU CRÉDIT EN LETTRE` |
| `${bq.taux_interet}` | Taux d'intérêt annuel (%) | Décimal | `TAUX D'INTÉRÊT : … %` |
| `${bq.duree_credit_chiffres}` | Durée du crédit (mois) | Entier | `DURÉE : … MOIS` |
| `${bq.duree_credit_lettres}` | Durée en lettres | **Auto** | `(DURÉE EN LETTRES) MOIS` |
| `${bq.type_garantie}` | Type de garantie hypothécaire | Texte | `AFFECTATION HYPOTHÉCAIRE`, `(Type de garantie)` |
| `${bq.rang_hypothecaire}` | Rang de l'hypothèque | Texte | `1ER RANG`, `(RANG À PRÉCISER)` |

> ℹ️ Le bien hypothéqué réutilise le **Bloc Bien immobilier** (`${bien.titre_foncier_numero}`, `${bien.superficie}`, etc.).

### 7.3 Mainlevée — Hypothèque originale

> Utilisé uniquement dans l'acte de **mainlevée**. Fait référence à l'acte d'hypothèque initial.

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${hypotheque.reference_acte}` | Référence de l'acte d'hypothèque original | Texte | `ACTE N° …………`, `REF : HYP-…………` |
| `${hypotheque.date_acte}` | Date de l'acte original (JJ/MM/AAAA) | Date | `EN DATE DU …………`, `REÇU LE …………` |
| `${hypotheque.notaire_acte}` | Notaire instrumentaire de l'hypothèque originale | Texte | `PAR MAÎTRE …………` |
| `${hypotheque.montant_chiffres}` | Montant garanti à l'origine (GNF) | Montant | `POUR SÛRETÉ DE … GNF` |
| `${hypotheque.montant_lettres}` | Montant en lettres | **Auto** | `(MONTANT EN LETTRES)` |
| `${hypotheque.rang}` | Rang de l'hypothèque à radier | Texte | `DU … RANG`, `1ER RANG` |

---

## 8. Bloc BAIL

> Utilisé dans : Contrat de bail d'habitation, Bail commercial, Bail à construction.  
> Bailleur = `pp.*` / Locataire ou Preneur = `loc.*` (voir sections dédiées ci-dessus).

### 8.1 Conditions communes

| Balise | Description | Type / Valeurs | Marqueurs à remplacer |
|--------|------------|----------------|-----------------------|
| `${bail.date_prise_effet}` | Date de prise d'effet (JJ/MM/AAAA) | Date | `À COMPTER DU …………`, `DATE D'ENTRÉE EN JOUISSANCE` |
| `${bail.duree_chiffres}` | Durée du bail (en années) | Entier | `DURÉE : … ANS`, `POUR UNE DURÉE DE …………` |
| `${bail.duree_lettres}` | Durée en lettres majuscules | **Auto** | `(DURÉE EN LETTRES) ANS` |
| `${bail.loyer_chiffres}` | Loyer mensuel ou redevance annuelle (GNF) | Montant | `LOYER : … GNF`, `LOYER EN CHIFFRE` |
| `${bail.loyer_lettres}` | Loyer en lettres | **Auto** | `LOYER EN LETTRE` |
| `${bail.periodicite}` | Périodicité du paiement | Énumération : `Mensuel / Trimestriel / Semestriel / Annuel` | `PAR MOIS`, `PAR TRIMESTRE`, `(PÉRIODICITÉ)` |
| `${bail.destination}` | Usage convenu du bien loué | Texte | `DESTINÉ À …………`, `USAGE : …………` |

### 8.2 Habitation & Commercial

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${bail.caution_chiffres}` | Dépôt de garantie / caution (GNF) | Montant | `CAUTION : … GNF`, `DÉPÔT DE GARANTIE …………` |
| `${bail.caution_lettres}` | Caution en lettres | **Auto** | `(CAUTION EN LETTRES)` |
| `${bail.avance_loyer}` | Nombre de mois d'avance | Entier | `… MOIS D'AVANCE`, `AVANCE SUR LOYER` |

### 8.3 Bail commercial uniquement

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${bail.droit_entree_chiffres}` | Droit d'entrée / Pas-de-porte (GNF) | Montant | `DROIT D'ENTRÉE : … GNF`, `PAS-DE-PORTE` |
| `${bail.droit_entree_lettres}` | Droit d'entrée en lettres | **Auto** | `(DROIT D'ENTRÉE EN LETTRES)` |
| `${bail.clause_renouvellement}` | Clause de renouvellement | Texte | `TACITE RECONDUCTION`, `(CLAUSE DE RENOUVELLEMENT)` |

### 8.4 Bail à construction uniquement

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${bail.engagement_construction}` | Description et délai des constructions prévues | Texte long | `(DÉCRIRE LA CONSTRUCTION PRÉVUE)`, `BÂTIMENT R+…` |
| `${bail.valeur_constructions_chiffres}` | Valeur estimée des constructions (GNF) | Montant | `VALEUR DES CONSTRUCTIONS : … GNF` |
| `${bail.valeur_constructions_lettres}` | Valeur en lettres | **Auto** | `(VALEUR EN LETTRES)` |

---

## 9. Bloc COURRIER

> Utilisé dans les 13 courriers de transmission/réquisition/accusé.

### 9.1 En-tête du courrier

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${cr.lieu}` | Lieu d'émission | Texte | `Conakry`, `LIEU D'ÉMISSION`, `…………` |
| `${cr.date_jma}` | Date du courrier (JJ/MM/AAAA) | Date | `LE …………`, `J/M/A` |
| `${cr.nref}` | Numéro de référence du courrier | Texte | `Notre Réf. : AB/N/CD/N°…/année`, `NREF : …………` |

### 9.2 Destinataire

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${cr.destinataire_civilite}` | M. / Mme / Monsieur / Madame | Texte | `M./Mme`, `MONSIEUR`, `MADAME` |
| `${cr.destinataire_nom}` | Nom du destinataire | Texte | `NOM DU DESTINATAIRE`, `…………` |
| `${cr.destinataire_fonction}` | Fonction | Texte | `Directeur Général`, `Conservateur Foncier`, `(FONCTION)` |
| `${cr.destinataire_organisation}` | Organisation / Institution | Texte | `NOM DE L'INSTITUTION`, `…………` |
| `${cr.destinataire_adresse}` | Adresse (quartier/commune/ville) | Texte | `ADRESSE DU DESTINATAIRE`, `…………` |

### 9.3 Corps du courrier

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${cr.objet}` | Objet du courrier | Texte | `OBJET : …………` |
| `${cr.dossier_intitule}` | Intitulé du dossier concerné | Texte | `DOSSIER : …………`, `RE : …………` |

### 9.4 Pièces transmises — Bloc répétable

> Utilise `${bloc_piece}…${/bloc_piece}` (cloneBlock).

| Balise | Description | Marqueurs |
|--------|------------|-----------|
| `${piece.label}` | Libellé de la pièce transmise | `- …………` (liste à puces) |
| `${piece.nombre}` | Nombre d'exemplaires | `(… EXEMPLAIRE(S))` |

### 9.5 Titres fonciers multiples (réquisition) — Bloc répétable

> Utilise `${bloc_tf}…${/bloc_tf}`.

| Balise | Description | Marqueurs |
|--------|------------|-----------|
| `${tf.numero}` | Numéro du TF | `TF N° …………` |
| `${tf.livre}` | Ville du livre foncier | `DU LIVRE DE …………` |

---

## 10. Bloc FACTURE / NOTE DE FRAIS

### 10.1 En-tête de la note

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${fac.note_numero}` | Numéro de la note (format `001/MAB/26`) | Texte | `N° …/MAB/…`, `NUMÉRO DE NOTE` |
| `${fac.note_date_jma}` | Date de la note (JJ/MM/AAAA) | Date | `DATE : …………`, `LE …………` |
| `${fac.compte_numero}` | Numéro de compte bancaire de l'office | Texte | `COMPTE N° …………` |
| `${fac.objet}` | Objet de la facture | Texte | `OBJET : …………`, `POUR : …………` |

### 10.2 Assiette

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${fac.assiette_chiffres}` | Valeur de base du calcul (prix vente / loyers / capital) | Montant | `PRIX DE VENTE`, `MONTANT DE BASE`, `… GNF` |
| `${fac.assiette_lettres}` | Assiette en lettres | **Auto** | `(ASSIETTE EN LETTRES)` |

### 10.3 Lignes — Bloc répétable

> Utilise `${bloc_ligne}…${/bloc_ligne}` (cloneRowAndSetValues dans un tableau Word).

| Balise | Description | Marqueurs |
|--------|------------|-----------|
| `${ligne.designation}` | Désignation de la ligne | `DÉSIGNATION`, `………………………` |
| `${ligne.quantite}` | Quantité | `QTE`, `1` |
| `${ligne.montant}` | **Total de la ligne** en GNF (quantité × montant unitaire, **remise déduite**) — pas le prix unitaire | `MONTANT`, `… GNF` |

### 10.4 Total

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${fac.total_chiffres}` | Total TTC en GNF, **remises comprises** — somme des `${ligne.montant}` | Montant (calculé) | `TOTAL : … GNF`, `MONTANT TOTAL EN CHIFFRE` |
| `${fac.total_lettres}` | Total en lettres majuscules | **Auto** | `MONTANT TOTAL EN LETTRE`, `(TOTAL EN TOUTES LETTRES) FRANCS GUINÉENS` |

---

## 10 bis. Blocs MODIFICATION DE STATUTS

> Ajoutés le 11/08/2026 avec la refonte du dossier de modification (`SOC-MOD`).
> Ces balises alimentent l'**acte de cession de parts**, le **procès-verbal d'assemblée**, les
> **statuts mis à jour**, la **DNSV** et la **déclaration de modification RCCM**.
>
> ⚠️ **Le bloc `soc.*` porte l'état AVANT modification** (dénomination, forme, capital, siège,
> objet actuels), projeté depuis la fiche du registre. L'état **APRÈS** est dans les balises
> `modif.*` ci-dessous. Les statuts mis à jour doivent porter les valeurs *après* — c'est la
> confusion la plus facile à commettre en normalisant un modèle.

### 10 bis.1 Assemblée générale (procès-verbal — tous les cas)

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${ag.type}` | Nature de la décision | Liste : AGE / AGO / Décision de l'associé unique | `ASSEMBLEE GENERALE …………` |
| `${ag.date_jma}` | Date de l'assemblée | Date | `LE …/…/…`, `DATE DE L'ASSEMBLEE` |
| `${ag.date_lettres}` | Date en toutes lettres | **Auto** | `LE … (EN TOUTES LETTRES)` |
| `${ag.heure}` | Heure d'ouverture | Texte | `A …… HEURES` |
| `${ag.lieu}` | Lieu de réunion | Texte | `AU SIEGE SOCIAL SIS ……` |
| `${ag.president_seance}` | Président de séance | Texte | `PRESIDENT DE SEANCE` |
| `${ag.secretaire_seance}` | Secrétaire de séance | Texte | `SECRETAIRE DE SEANCE` |
| `${ag.parts_representees}` | Parts présentes ou représentées | Nombre | `…… PARTS SOCIALES REPRESENTEES` |
| `${ag.date_effet_jma}` | Date d'effet de la modification | Date | `A COMPTER DU …/…/…` |
| `${ag.resolutions}` | Texte des résolutions | Texte long | `PREMIERE RESOLUTION : ……` |

### 10 bis.2 Cession de parts sociales

| Balise | Description | Type | Marqueurs à remplacer |
|--------|------------|------|-----------------------|
| `${modif.valeur_parts_cedees_chiffres}` | Valeur totale des parts cédées (GNF) | Montant | `PRIX DE CESSION EN CHIFFRE` |
| `${modif.valeur_parts_cedees_lettres}` | Idem en lettres | **Auto** | `PRIX DE CESSION EN LETTRE` |
| `${modif.date_cession_jma}` | Date de la cession | Date | `CEDE CE JOUR …/…/…` |
| `${modif.agrement_associes}` | Agrément des associés obtenu | Oui/Non | `AGREMENT DES ASSOCIES` |
| `${bloc_modif_cedants}` … `${/bloc_modif_cedants}` | **Bloc répétable** — un cédant par itération | Répétable | Encadrer la clause de cession |
| `${cedant.nom}`, `${cedant.parts_detenues}`, `${cedant.parts_cedees}`, `${cedant.prix_cession_chiffres}` | Champs d'un cédant | — | dans le bloc répétable |
| `${bloc_modif_cessionnaires}` … `${/bloc_modif_cessionnaires}` | **Bloc répétable** — un cessionnaire par itération | Répétable | — |
| `${cessionnaire.nom}`, `${cessionnaire.parts_acquises}`, `${cessionnaire.prix_paye_chiffres}` | Champs d'un cessionnaire | — | dans le bloc répétable |
| `${bloc_modif_repartition_apres}` … `${/bloc_modif_repartition_apres}` | **Bloc répétable** — capital après cession | Répétable | Tableau de répartition des statuts mis à jour |
| `${repartition.associe}`, `${repartition.parts_chiffres}`, `${repartition.pourcentage}` | Une ligne de répartition | — | dans le bloc répétable |

### 10 bis.3 Transfert du siège social

| Balise | Description | Type |
|--------|------------|------|
| `${modif.siege_nouveau_quartier}` | Nouveau quartier | Texte |
| `${modif.siege_nouveau_commune}` | Nouvelle commune | Texte |
| `${modif.siege_nouveau_ville}` | Nouvelle ville | Texte |
| `${modif.siege_justificatif}` | Titre d'occupation | Liste : Bail / Titre foncier / Attestation de domiciliation |

> L'ancien siège se lit dans `${soc.siege_quartier}`, `${soc.siege_commune}`, `${soc.siege_ville}`.

### 10 bis.4 Augmentation de capital (alimente la DNSV)

| Balise | Description | Type |
|--------|------------|------|
| `${modif.augmentation_montant_chiffres}` | Montant de l'augmentation (GNF) | Montant |
| `${modif.augmentation_montant_lettres}` | Idem en lettres | **Auto** |
| `${modif.augmentation_capital_apres_chiffres}` | Capital après augmentation | Montant (**calculé**) |
| `${modif.augmentation_capital_apres_lettres}` | Idem en lettres | **Auto** |
| `${modif.augmentation_modalite}` | Modalité | Liste : Apports en numéraire / en nature / Incorporation de réserves |
| `${modif.augmentation_parts_nouvelles}` | Nombre de parts nouvelles | Nombre |
| `${modif.augmentation_banque}` | Banque de dépôt des fonds | Texte |
| `${modif.augmentation_date_versement_jma}` | Date du versement | Date |
| `${bloc_modif_souscripteurs}` … `${/bloc_modif_souscripteurs}` | **Bloc répétable** — souscripteurs | Répétable |
| `${souscripteur.nom}`, `${souscripteur.parts_souscrites}`, `${souscripteur.montant_souscrit_chiffres}` | Champs d'un souscripteur | — |

### 10 bis.5 Diminution de capital

| Balise | Description | Type |
|--------|------------|------|
| `${modif.diminution_montant_chiffres}` | Montant de la réduction (GNF) | Montant |
| `${modif.diminution_capital_apres_chiffres}` | Capital après réduction | Montant (**calculé**) |
| `${modif.diminution_motif}` | Motif | Liste : Résorption de pertes / Remboursement aux associés |
| `${modif.diminution_parts_annulees}` | Parts annulées | Nombre |

> ⚠️ **Aucune DNSV** dans ce cas : rien n'est souscrit ni versé. Ne pas réutiliser le gabarit
> d'augmentation en y inversant le signe.

### 10 bis.6 Changement de gérant (statutaire et non statutaire)

| Balise | Description | Type |
|--------|------------|------|
| `${gerant_sortant.prenom_nom}` | Gérant sortant | Texte |
| `${gerant_sortant.motif}` | Motif de la cessation | Liste : Démission / Révocation / Décès / Fin de mandat |
| `${gerant_sortant.date_cessation_jma}` | Date de cessation | Date |
| `${gerant_entrant.*}` | Gérant entrant — **tous les champs du bloc `pp.`** (civilité, nom, état civil, pièce d'identité, résidence) | voir §3 |
| `${gerant_entrant.duree_mandat}` | Durée du mandat | Texte |
| `${gerant_entrant.pouvoirs}` | Pouvoirs conférés | Texte long |

> Les deux types de changement partagent ces balises : seul l'impact statutaire diffère, et il
> est décidé par `TypeModificationStatutaire::impacteStatuts()`, pas par le modèle. Un gérant
> **non statutaire** ne donne lieu qu'à un PV et à une déclaration RCCM — pas de statuts.

### 10 bis.7 Objet social

| Balise | Description | Type |
|--------|------------|------|
| `${modif.objet_operation}` | Nature du changement | Liste : Ajout / Retrait / Remplacement complet |
| `${modif.objet_nouveau}` | Nouvel objet social, tel qu'il figurera aux statuts | Texte long |

> L'objet actuel est dans `${soc.objet_social}`.

### 10 bis.8 Commun

| Balise | Description | Type |
|--------|------------|------|
| `${modif.types}` | Modifications décidées, séparées par ` · ` | Texte (**auto**, depuis les cases cochées) |
| `${objet_modification}` | Précisions complémentaires | Texte long |

---

## 11. Récapitulatif — Champs auto-générés (jamais saisis)

Ces champs sont **calculés automatiquement** par `ActesGeneratorService` + `NombreEnLettres` :

| Balise auto | Source |
|-------------|--------|
| `${soc.capital_lettres}` | `soc.capital_chiffres` |
| `${soc.valeur_nominale_lettres}` | `soc.valeur_nominale_chiffres` |
| `${associe.montant_apport_lettres}` | `associe.montant_apport_chiffres` |
| `${bien.prix_vente_lettres}` | `bien.prix_vente_chiffres` |
| `${bq.montant_credit_lettres}` | `bq.montant_credit_chiffres` |
| `${bail.loyer_lettres}` | `bail.loyer_chiffres` |
| `${bail.loyer_total_chiffres}` | `bail.loyer_chiffres × periodicite × duree` |
| `${bail.loyer_total_lettres}` | `bail.loyer_total_chiffres` |
| `${bail.duree_lettres}` | `bail.duree` |
| `${fac.total_chiffres}` | Somme des `ligne.montant` |
| `${fac.total_lettres}` | `fac.total_chiffres` |
| `${fac.assiette_lettres}` | `fac.assiette_chiffres` |
| `${date_acte_lettres}` | `date_acte_jma` |
| `${annee_lettres}` | Année extraite de `date_acte_jma` |

---

## 12. Mapping rapide modèle → blocs à insérer

| Modèle | Blocs requis |
|--------|-------------|
| Statuts SARL/SARLU | Office · Dossier · Société · associes[] · direction |
| Statuts SAS/SASU | Office · Dossier · Société · associes[] · president/DG/DGA |
| DNSV | Office · Dossier · Société · associes[] (parts + apports) |
| Page de garde société | Office · Société (denomination, forme, capital, siège) |
| Attestation de dépôt | Office · Dossier · Société (denomination, capital) |
| Déclaration sur l'honneur | Office · Dossier · Personne physique (gérant) |
| RCCM (formulaire) | Société (siège, forme, capital, durée, activités) + direction |
| Insertion JAL | Société complète + RCCM + tribunal |
| Contrat de vente (avec TF) | Office · Dossier · pp (vendeur) · pp (acquéreur) · Bien (avec TF) |
| Contrat de vente (sans TF) | Office · Dossier · pp (vendeur) · pp (acquéreur) · Bien (sans TF) |
| Page de garde vente | Office · Bien (TF) · pp (vendeur + acquéreur) |
| Tableau de bordereau | Office · Bien · pp (vendeur + acquéreur) · fac (prix, taux) |
| Contrat de bail habitation/pro | Office · Dossier · pp (bailleur) · pp (preneur) · Bien · Bail |
| Bail à construction | Office · Dossier · pp (bailleur) · pp (preneur) · Bien (+ limites) · Bail |
| Facture (toutes) | Office · Dossier · fac (assiette, lignes[], total) |
| Courrier transmission | Office · Courrier · (Société ou Bien ou Banque selon l'objet) |
| Acte de cession de parts | Office · Dossier · Société (état avant) · `modif.*` cession · blocs cédants/cessionnaires |
| PV d'assemblée (modification) | Office · Dossier · Société (état avant) · `ag.*` · le ou les blocs `modif.*` des résolutions décidées |
| Statuts mis à jour | Office · Société (état avant) · `modif.*` **état après** · répartition après cession |
| Statuts mis à jour — **société hors registre** | ⚠️ Le gabarit n'est **pas** un modèle de l'étude : ce sont les **statuts déposés** de la société (voir ci-dessous) |
| DNSV augmentation de capital | Office · Société · `modif.augmentation_*` · bloc souscripteurs |
| Déclaration modification RCCM | Office · Société · `ag.date_jma` · `modif.types` · le changement concerné |

---

## 11 bis. Procès-verbal d'assemblée — balises attendues

> Ajouté le 11/08/2026. Le gabarit `pv_modification` reste à fournir par l'étude ; son entrée existe
> déjà dans *Modèles d'actes* (inactive). Voici ce qu'il peut porter.

Le procès-verbal est produit dans **toutes** les modifications de statuts, quelle que soit la
résolution décidée.

| Balise | Contenu |
|---|---|
| `${ag.type}` | AGE / AGO / Décision de l'associé unique |
| `${ag.date}` · `${ag.heure}` · `${ag.lieu}` | Tenue de l'assemblée |
| `${ag.president_seance}` · `${ag.secretaire_seance}` | Bureau de séance |
| `${ag.parts_representees}` | Parts présentes ou représentées (quorum) |
| `${ag.date_effet}` | Date d'effet de la modification, souvent ≠ date d'AG |
| `${ag.resolutions}` | Complément libre saisi par le clerc |
| `${modif.*}` | Le détail de la résolution — voir §10 bis selon le type décidé |
| `${soc.*}` | État **avant** modification, projeté depuis la fiche du registre |

Les balises d'office (`${office.*}`) et de dossier (`${dossier.*}`) sont disponibles comme partout
ailleurs. Un champ sans valeur n'est pas bloquant : le passage reste vide et l'historique du dossier
en garde la trace.

## 12 bis. Gabarit hérité — société non constituée par l'étude

> Ajouté le 11/08/2026.

Quand la société modifiée **n'a pas été constituée par l'étude**, son dossier constitutif est versé
au registre (statuts en vigueur, RCCM…). Les **statuts déposés** servent alors de gabarit au document
« Statuts mis à jour », **à la place** du modèle de l'étude.

Conséquences pour la normalisation :

- **Ne normalisez pas** les statuts d'un confrère. Ils ne portent évidemment pas nos `${...}`, et
  c'est très bien : le document produit est une **copie fidèle** des statuts d'origine, à reprendre
  article par article. C'est bien supérieur à un gabarit Ayelema dont la numérotation d'articles ne
  correspondrait à rien. Le journal du dossier signale ce cas (« aucune balise détectée »).
- Si vous **choisissez** d'y insérer des balises avant dépôt, elles sont substituées normalement —
  toutes celles des §1 à 10 bis sont disponibles.
- **Seul un `.docx` peut servir de gabarit** : PhpWord dézippe l'OOXML. Un PDF reste une pièce
  parfaitement valable au dossier, mais on retombe alors sur le modèle de l'étude. La carte
  « Dossier constitutif » l'annonce avant la génération.

> **Le cas symétrique, pour une société que l'étude A constituée** (ajouté le 11/08/2026) : les
> statuts mis à jour repartent des **statuts en vigueur** de la société, cherchés dans cet ordre —
> pièce déposée au registre, puis statuts mis à jour de la dernière modification **devenue effective**
> (Expédition ou Clôture), puis statuts du dossier de constitution. Là encore, aucun gabarit à
> normaliser : c'est le texte réel de cette société qui sert de base, et l'historique du dossier
> indique lequel a été retenu.

## 12 ter. Bloc REPRÉSENTATION — quand une partie ne comparaît pas elle-même

> Ajouté le 25/09/2026.

Le **représenté reste la partie à l'acte** : c'est lui l'associé, c'est lui qui souscrit. Le
représentant comparaît « ès qualités ». Les balises ci-dessous décrivent donc un **mode de
comparution** de la personne, et vivent dans **son** espace de nommage.

### La balise à poser dans tous les cas

| Balise | Contenu |
|---|---|
| `${pp.comparution}` | La phrase entière, rédigée par le serveur |

Elle vaut pour **toute** personne, représentée ou non — c'est tout l'intérêt : `TemplateProcessor`
n'a aucun conditionnel, un modèle ne peut donc pas choisir entre deux formulations. Elle rend :

- `A ce, présent` quand la personne comparaît elle-même (accordé au féminin si la civilité l'indique) ;
- `ici représenté par Monsieur Mamadou BAH, demeurant à Almamya, Kaloum, Conakry, titulaire de la
  CNI CEDEAO n° GN0987654, en vertu d'une procuration sous seing privé en date du DOUZE MARS DEUX
  MILLE VINGT-SIX, laquelle demeurera annexée aux présentes après mention.`

Rédaction type dans le modèle :

```
${pp.civilite} ${pp.prenom_nom}, né(e) le ${pp.date_naissance} à ${pp.ne_a},
de nationalité ${pp.nationalite}, demeurant à ${pp.adresse}, titulaire de la
${pp.piece_type} n° ${pp.piece_numero}, ${pp.comparution}
```

### Le sous-espace du représentant, pour composer autrement

`${pp.comparution}` est une **commodité**. Un modèle qui veut sa propre mise en forme dispose de
l'identité complète du représentant, préfixée `repr_` :

| Balise | Contenu |
|---|---|
| `${pp.repr_civilite}` · `${pp.repr_prenom_nom}` · `${pp.repr_nom}` | Identité |
| `${pp.repr_ne_a}` · `${pp.repr_date_naissance}` · `${pp.repr_nationalite}` | État civil |
| `${pp.repr_adresse}` · `${pp.repr_quartier}` · `${pp.repr_commune}` · `${pp.repr_demeurant_ville}` | Domicile |
| `${pp.repr_piece_type}` · `${pp.repr_piece_numero}` · `${pp.repr_piece_delivree_le}` · `${pp.repr_piece_expire_le}` | Pièce d'identité |
| `${pp.repr_motif}` | « Procuration », « Représentation légale (tutelle, curatelle) », « Représentant légal d'une personne morale » |
| `${pp.repr_qualite}` | « Tuteur », « Curateur », « Directeur Général »… — vide pour une procuration |
| `${pp.repr_titre_forme}` | « Sous seing privé », « Notariée », « Sous seing privé, signature légalisée », « Consulaire » |
| `${pp.repr_titre_date}` | Date du titre, en JJ/MM/AAAA |
| `${pp.repr_titre_autorite}` | Notaire, autorité de légalisation, poste consulaire |
| `${pp.repr_titre_reference}` | N° de répertoire ou de jugement |

Toutes les variantes automatiques s'appliquent : `${pp.repr_titre_date_lettres}` rend
« DOUZE MARS DEUX MILLE VINGT-SIX », `${pp.repr_date_naissance_jma}` la date en chiffres.

### Dans un bloc répétable

Mêmes balises, **à plat et sans point**, à l'intérieur du bloc :

```
${associes}
Monsieur ${associes.nom}, …, ${associes.comparution}
${/associes}
```

soit `${associes.comparution}`, `${associes.repr_prenom_nom}`, `${associes.repr_titre_date}`…

### Ce qu'il ne faut pas confondre

⚠️ `${pp.representant_legal}` et `${bq.representant_nom}` **existent déjà** et désignent autre
chose : le représentant **statutaire** inscrit sur la fiche d'une personne morale, un attribut de
la fiche. Le sous-espace `repr_*` désigne la personne qui **comparaît à cet acte-ci**. Les deux
peuvent coexister sur la même partie, et ne disent pas la même chose.

⚠️ Quand une représentation **organique** est déclarée, la projection écrase
`${…representant_legal}` / `${…representant_nom}` / `${…representant_qualite}` avec l'identité du
représentant réellement désigné : les modèles non normalisés qui les emploient impriment donc la
donnée autoritaire sans être touchés.

---

## 13. Procédure de normalisation d'un modèle

1. **Ouvrir** le `.docx` dans Word
2. **`Ctrl+H`** (Rechercher/Remplacer) — activer "Utiliser les caractères génériques" si nécessaire
3. **Remplacer** chaque marqueur par la balise correspondante :
   - `PRENOM ET NOM` → `${pp.prenom_nom}`
   - `J/M/A` → `${date_acte_jma}`
   - `MONTANT DU CAPITAL EN CHIFFRE` → `${soc.capital_chiffres}`
   - `MONTANT DU CAPITAL EN LETTRE` → `${soc.capital_lettres}`
   - etc.
4. **Pour les listes répétées** (associés, lignes de facture) : encadrer le bloc par `${bloc_associe}` … `${/bloc_associe}`
5. **Sauvegarder** en `.docx` (format Word 2007-365)
6. **Uploader** via `Paramètres → Modèles d'actes` dans l'interface Ayelema
7. **Tester** en créant un dossier du type correspondant → les balises doivent être remplacées automatiquement

---

*Mise à jour du 01/07/2026 — Ajout blocs répétables (`associes`, `gerants`, `administrateurs`, `actionnaires`, `membres`), préfixes `acq.*`, `loc.*`, champs SA (`capital_libere`, `nombre_actions`, PCA/DG), dissolution/liquidateur.*

*Dernière mise à jour : 11/08/2026 — Ajout des blocs de **modification de statuts** (`modif.*`, `ag.*`, `gerant_sortant.*`, `gerant_entrant.*`) et de leurs cinq modèles, plus le **gabarit hérité** (§12 bis) pour les sociétés que l'étude n'a pas constituées. Total blocs : 19.*
