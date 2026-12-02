# Ce que le formulaire fait saisir alors qu'il le sait déjà

Recensement mesuré du 2026-12-02, demandé par l'étude après avoir vu « Nombre de parts » saisi à
la main sur chaque associé.

**Périmètre mesuré** : les 17 questionnaires, **1 047 champs** (blocs répétables aplatis), croisés
avec ce que la fiche société, la fiche client, le registre des associés et les calculs existants
savent produire. Base réelle interrogée, pas supposée.

> **Ce document ne décide de rien.** Chaque ligne porte ce qu'on sait, ce qu'on en déduit, et ce
> qui reste à trancher par l'étude. Une contrainte inventée est pire qu'une contrainte absente.

---

## Mesures qui fondent tout le reste

| Mesure | Valeur |
|---|---|
| Sociétés au registre | 18 |
| Sociétés dont le **nombre de parts** est connu | **18 / 18** |
| Sociétés portant des associés | 15 |
| Associés au registre | 19 |
| Associés dont le **nombre de parts** est connu | **19 / 19** |
| Registre des **biens immobiliers** | modèle présent, **table inexistante** — aucun registre en service |
| Registre des **banques** | table présente, **0 enregistrement** |

Autrement dit : dans une modification de société, les parts détenues par chaque associé sont
**toujours** connues. Et elles sont pourtant saisies à la main.

---

## A — Le mécanisme existe déjà, mais n'est branché qu'à un endroit

Ce ne sont pas des fonctionnalités à écrire : ce sont des branchements manquants. C'est la
divergence habituelle des trois moteurs de rendu (voir `CLAUDE.md`, règle 1).

| # | Ce qui existe | Où c'est branché | Où ça manque |
|---|---|---|---|
| A1 | `defaut` et `defautDepuis` (valeur initiale d'un champ, éventuellement tirée d'un autre) | `Dossiers/Create` **seulement** | la modale « Modifier le questionnaire », le formulaire public |
| A2 | `lignesDeRepartitionDepuisRegistre()` — la répartition pré-remplie depuis le registre, avec la mention « depuis le registre » et « modifié — 100 au registre » | `Dossiers/Create` **seulement** | la modale de modification |
| A3 | `readonly` sur `soc.valeur_nominale_chiffres` (= capital ÷ nombre de parts) | les **6** questionnaires de création | **absent de `modification`** — même champ, même formule, saisissable là et pas ailleurs |

**Conséquence concrète d'A1** : `ag.quorum_atteint` est déclaré `defaut: true` et
`ag.parts_representees` porte `defautDepuis: soc.nombre_parts`. Ouvrir le questionnaire d'un
dossier existant n'applique ni l'un ni l'autre.

**À trancher** : rien. Ce sont des défauts, pas des choix.

---

## B — Connu au registre, pourtant saisi

| # | Champ | Ce qu'on sait déjà | Proposition |
|---|---|---|---|
| B1 | `modif.cedants.parts_detenues` — « Parts détenues avant cession » | le registre les connaît pour **19 associés sur 19** | pré-remplir depuis le registre dès que le cédant est rattaché, **modifiable**, avec la mention de provenance déjà employée par la répartition |
| B2 | `modif.augmentation_banque` — « Banque de dépôt des fonds » | texte libre, alors que `bq.denomination` porte déjà `clientRole: 'creancier'` et se rattache à une fiche | même traitement, pour que la banque soit une fiche et non une orthographe |

**B1 mérite une mention particulière.** Le serveur porte déjà la règle « un cédant ne peut céder
plus de parts qu'il n'en détient » (`ReglesSocieteService`). Elle est **inerte** : le commentaire
dit « `parts_detenues` est facultatif : on ne compare que si l'information existe, pour ne pas
bloquer sur une supposition ». Pré-remplir la valeur qu'on détient déjà **active une protection
écrite mais dormante**.

**À trancher** : rien sur B1 — la valeur vient du registre, elle reste modifiable, et c'est déjà
ainsi que la répartition se comporte.

---

## C — Calculable, pourtant saisi

| # | Champ | Formule | Réserve |
|---|---|---|---|
| C1 | `modif.augmentation_parts_nouvelles` | montant de l'augmentation ÷ valeur nominale | une **prime d'émission** rend le quotient faux |
| C2 | `modif.diminution_parts_annulees` | montant de la réduction ÷ valeur nominale | idem, en sens inverse |
| C3 | `modif.souscripteurs.montant_souscrit` | parts souscrites × valeur nominale | idem |

Les trois sont aujourd'hui **saisis librement à côté des deux chiffres qui les déterminent** :
rien ne confronte les trois valeurs, et elles partent telles quelles dans le procès-verbal, les
statuts mis à jour et la DNSV.

**À trancher par l'étude — c'est une question de droit et d'usage, pas de code :**

- **Proposer** (pré-remplir, laisser corriger, signaler l'écart) ? C'est la voie prudente : elle
  couvre le cas courant sans interdire la prime d'émission.
- **Verrouiller** (comme `valeur_nominale` et `capital_apres`) ? Plus sûr, mais rend la prime
  d'émission impossible à saisir.

Je ne tranche pas : je ne sais pas si l'étude pratique la prime d'émission.

---

## D — Somme contrôlable, aujourd'hui non contrôlée

Il ne s'agit pas de pré-remplir — une répartition se décide — mais de **dire quand ça ne tombe
pas juste**. Le mécanisme existe (`PLAFONDS`, côté PHP **et** JS, miroirs verrouillés par
`CoherenceDonneesTest`) et ne sert aujourd'hui qu'**une seule fois**.

| # | Somme | Doit valoir |
|---|---|---|
| D1 | Σ `associes.parts_chiffres` (SARL, SAS, SNC) | `soc.nombre_parts` |
| D2 | Σ `actionnaires.actions_chiffres` (SA) | `soc.nombre_actions` |
| D3 | Σ `souscripteurs.parts_souscrites` | `modif.augmentation_parts_nouvelles` |
| D4 | Σ `cessionnaires.parts_acquises` | Σ `cedants.parts_cedees` |

C'est le cas de la copie d'écran : deux associés, « 100 » proposé sur chacun, et un capital
divisé en 100 parts. Rien ne le signale.

**À trancher** : bloquant ou simple signalement ? Le dépôt préfère « un blocage énuméré plutôt
qu'un bouton grisé » (règle 2), mais une somme fausse n'est pas toujours une erreur de saisie —
elle peut être une saisie en cours.

---

## E — Retapé d'un dossier à l'autre

| # | Cas | Ce qui est retapé |
|---|---|---|
| E1 | **Mainlevée d'hypothèque** (`HYP-MAI`) | 15 champs que le dossier d'hypothèque (`HYP-CON`) de l'étude détient déjà : le débiteur (`pp.*`), la banque (`bq.*`), la référence et la date de l'acte, le notaire instrumentaire, le montant garanti, le numéro de titre foncier, le rang |

Une mainlevée porte **toujours** sur une hypothèque antérieure. Quand celle-ci a été reçue par
l'étude, tout est au dossier.

**À trancher** : proposer « Reprendre depuis le dossier d'hypothèque » (choix d'un dossier
`HYP-CON` du même débiteur) est un geste nouveau, pas un simple pré-remplissage. À arbitrer sur
le volume réel de mainlevées.

---

## F — Ce qu'on ne peut pas automatiser, et pourquoi

Ces lignes sont là pour qu'on ne les redemande pas dans six mois.

| Champ | Pourquoi non |
|---|---|
| `bien.superficie`, `bien.titre_foncier_numero`, situation du bien | le modèle `BienImmobilier` existe **sans table** : il n'y a pas de registre des biens. En créer un est une décision de projet, pas une correction de formulaire |
| `modif.valeur_parts_cedees` | un prix de cession est **négocié**, il n'a pas à valoir la valeur nominale |
| `soc.capital_libere_chiffres` | la fraction libérée relève du droit guinéen et du choix des associés |
| `ag.parts_representees` | déjà `defautDepuis: soc.nombre_parts`, et c'est bien une **proposition** : le quorum est un fait d'assemblée |
| prix de vente, loyers, taux d'intérêt, durées de bail | négociés entre les parties |
| `pp.pays`, `ger.pays`, … | **déjà** `readonly` (République de Guinée) dans les 17 questionnaires |

---

## Ordre proposé

1. **A1, A2, A3** — branchements manquants, aucun arbitrage. Gain immédiat et sans risque.
2. **B1** — pré-remplir les parts détenues ; active en prime une règle serveur dormante.
3. **D1–D4** — contrôles de somme, une fois tranché « bloquant ou signalé ».
4. **C1–C3** — une fois tranchée la question de la prime d'émission.
5. **B2, E1** — gestes nouveaux, à arbitrer sur le volume réel.
