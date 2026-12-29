# Mission : terminer le module Vente de l'application Ayelama

Tu travailles dans le dépôt de l'application de gestion d'une étude notariale en Guinée (Laravel, Inertia, React, MySQL). Objectif : rendre complètes trois ventes, du questionnaire à l'archivage et à la facture.

| Type | Vente | État sur le site |
|---|---|---|
| `VTE-IMM` | immeuble **avec** titre foncier | existe, incomplet |
| `VTE-SAN` | immeuble **sans** titre foncier | existe, presque vide |
| `VTE-MEU` | **biens meubles** (outils, matériel, mobilier) | n'existe pas, à créer |

Le véhicule (`VTE-VEH`) et le fonds de commerce (`VTE-FDS`) sont hors périmètre : aucun modèle reçu.

Ce document remplace les trois prompts précédents. Les constats viennent d'essais faits sur le site les 23 et 28 décembre 2026, sans accès au code. Vérifie chacun dans le code avant de corriger. Si le code dit autre chose, signale-le.

## 1. Règles de travail

1. Explore d'abord le code sans rien modifier : types d'actes, questionnaires, parties, modèles et variantes, génération, étapes, formalités, barèmes, facturation, droits, tests. Lis `CLAUDE.md` s'il existe.
2. Présente ensuite un plan par lot : fichiers touchés, migrations, risques, écarts avec ce document. **Attends mon accord avant de coder.**
3. Travaille sur une branche dédiée, un commit par sujet. Arrête-toi à la fin de chaque lot avec un résumé et les résultats des tests.
4. Travaille en local avec des données fictives. Ne touche pas à la production, ne déploie rien et ne lance aucune commande destructive (`migrate:fresh`, `db:wipe`) sur une base que tu n'as pas créée.
5. Les migrations sont réversibles et gardent les données. Les anciens dossiers s'ouvrent et génèrent leurs actes comme avant.
6. Réutilise l'existant : parties multiples, personne morale, bloc « Se fait représenter à l'acte » (`repr_*`), variantes de modèles, blocs répétés, calcul des dates et des montants en lettres. Ne casse pas les autres types d'actes.
7. **Le format des modèles est intouchable.** Gras, soulignés, polices, entêtes, pieds de page, marges et ornements viennent des originaux de l'étude. Le code ne remplace que les balises. Il ne reconstruit jamais un paragraphe et n'écrit aucun acte en dur.
8. N'invente ni règle juridique, ni clause, ni taux. Aucun taux, montant ou délai n'est écrit en dur : tout se règle dans les paramètres. Pour les points de la section 11, applique la valeur par défaut et liste-les dans ton résumé.
9. Interface en français.

## 2. Fichiers fournis

Copie le dossier `modeles` de l'archive dans `docs/modeles-vente/` :

- `1 avec titre foncier/` : dix modèles Word (contrat, bordereau analytique, page de garde, procuration, quittance d'acompte, quittance de solde, préavis, notification au locataire, engagement de libérer les lieux, procès-verbal).
- `2 sans titre foncier/` : contrat, quittance et page de garde en quatre variantes, `Facture - vente sans titre foncier.xlsx`, et `Exemple rempli - facture (fictif).xlsx`.
- `3 biens meubles/` : contrat et page de garde en quatre variantes, `Facture - vente.xlsx`, et `Exemple rempli - vente immeuble (fictif).xlsx`.

Les quatre variantes dépendent du vendeur et de l'acheteur : personne ou société. « Vendeur personne, acheteur société » (ou « entreprise ») est l'acte original de l'étude. Les autres reprennent ses paragraphes et sa mise en forme.

## 3. Lot 1 : corriger les anomalies

- **Génération en erreur 500.** Quand beaucoup de champs sont vides, l'insertion dans `journal_activites` échoue (`SQLSTATE[22001]`, colonne `action` trop courte). Garde un message court dans `action`, mets la liste complète dans `meta`, et une erreur de journal ne doit jamais bloquer la génération. Ne remplace pas un acte illisible par un document vierge sans le dire à l'utilisateur.
- **Page d'erreur détaillée en production.** Le site a affiché la requête SQL et le nom de la base. Vérifie que `APP_DEBUG=false` est prévu en production et indique-moi le réglage à faire.
- **Dates.** Une date enregistrée en `aaaa-mm-jj` donne une date en lettres vide, sans avertissement. Accepte `jj/mm/aaaa` et `aaaa-mm-jj`.
- **Aperçu des actes.** Une fonction de `DocumentPreviewModal` met `visibility: hidden` sur tout texte en Wingdings ou Webdings : les ornements disparaissent à l'écran, alors que le fichier Word est correct. Affiche-les avec des caractères Unicode équivalents, même taille et même couleur. Ne modifie pas le fichier Word.
- **Certification sans fichier.** Exige un fichier pour chaque acte, côté serveur.
- **Droit de certifier.** L'administrateur peut valider à la place du certificateur désigné. Réserve cette action au certificateur, côté serveur.
- **Certificateur.** Il est facultatif à la création, mais exigé pour quitter « Initialisation ». Demande-le dès la création.
- **Fiche du dossier.** L'identité de l'acquéreur et presque tout le bien sont rangés sous « Vendeur ». Corrige le regroupement.
- **Fiche imprimée.** Elle affiche des libellés techniques (« PP », « Lieu de », « Prix vente chiffres ») et une seule signature. Reprends les libellés du formulaire, écris le prix avec séparateurs et devise, et prévois les signatures du vendeur et de l'acquéreur.
- **Client du dossier.** L'acquéreur est pris par défaut. Demande qui est le client de l'étude.
- **Formalités.** Les échéances partent de la création du dossier. Fais-les partir de la dernière signature de l'acte.

## 4. Lot 2 : types d'actes et modèles

- Crée `VTE-MEU`, « Vente de biens meubles », dans la catégorie Vente, avec les sept étapes actuelles.
- Pour `VTE-SAN` et `VTE-MEU`, déclare quatre variantes (`personne_personne`, `personne_societe`, `societe_personne`, `societe_societe`), choisies d'après `pp.type_personne` et `acq.type_personne`.
- `VTE-IMM` : les dix modèles sont déjà sur le site. Contrat, bordereau et page de garde sont actifs, les sept autres inactifs. Leur texte ne prévoit que des personnes : pour une société, réutilise les paragraphes de société du contrat sans titre foncier, puis fais valider le résultat.
- `VTE-SAN` : le site contient un ancien modèle inactif, `modeles/vente/vente-sans-titre.docx`. Ne le supprime pas et ne le remplace pas sans mon accord.

**Choix des documents.** Aujourd'hui, un modèle actif est généré dans toutes les ventes du type. Permets de choisir les documents dossier par dossier, avec cette présélection :

| Document | Présélectionné quand |
|---|---|
| contrat, page de garde | toujours |
| bordereau analytique (`VTE-IMM`) | à l'étape Formalités |
| procuration | une partie est représentée et l'étude rédige l'acte |
| procès-verbal | une partie est une société |
| préavis | le locataire part |
| notification au locataire | le bail continue |
| engagement de libérer les lieux | le vendeur libère les lieux |
| quittances | jamais : à la demande, une par versement, à tout moment |

La page de garde sans titre foncier contient deux pages utiles : la vente, puis la quittance.

## 5. Lot 3 : formulaire

### Parties (`pp.` vendeur, `acq.` acheteur), pour les trois ventes

Plusieurs vendeurs et plusieurs acheteurs, avec un bouton « Ajouter une personne » et la part de chacun. Chaque partie est une personne ou une société, et les deux peuvent être du même côté.

- **Personne** : `civilite`, `prenom_nom`, `pere_nom`, `mere_nom`, `ne_a`, `date_naissance`, `nationalite`, `situation_matrimoniale`, `regime_matrimonial`, `demeurant_ville`, `pays`, `quartier`, `commune`, `circonscription` (« Préfecture de Kindia » ou « Commune de Ratoma, Conakry »), `piece_type`, `piece_numero`, `piece_delivree_le`, `piece_delivree_a`, `piece_autorite`, `piece_expire_le`, téléphone et email.
- **Société** : `denomination` (sans article, le texte écrit « LA SOCIETE » ou « L'ENTREPRISE »), `sigle`, `forme` en toutes lettres (« Société Anonyme », « Entreprise Individuelle »), `capital_chiffres`, `siege_ville`, `siege_pays`, `siege_quartier`, `siege_commune`, `siege_adresse` (immeuble, avenue, BP), `rccm`, `rccm_date`.
- **Représentant de la société** : clés `repr_*` existantes, avec état civil, adresse, pièce d'identité complète et `repr_qualite`. Le texte écrit « par son » avant la fonction : prévois « sa » pour « Directrice Générale » ou « Gérante ».
- **Procès-verbal de la société** : date, heure, opération, associés présents et leurs parts.
- **Mandataire** du vendeur ou de l'acheteur : identité complète et pièce, personne représentée, date et notaire de la procuration, pouvoir d'encaisser (oui ou non), fichier.

### Immeuble, avec ou sans titre foncier

- Communs : `bien.parcelle_numero`, `bien.lot`, `bien.superficie`, `bien.nature_terrain` (« un terrain urbain bâti, comportant des constructions »), `bien.usage` (ajoute « Habitation »), `bien.prefecture`, `bien.ville` (bureau foncier et plan, par défaut la préfecture), quartier et commune séparés, bâti ou non bâti.
- **Avec titre foncier** : `bien.pcp`, `bien.titre_foncier_numero`, sa date, son volume, son folio, `bien.livre_foncier_ville`, dernier bordereau.
- **Sans titre foncier** :

| Clé | Contenu |
|---|---|
| `bien.lieu_de` (existe, « Situé à ») | nom du lotissement : renomme le libellé « Lotissement » |
| `bien.autorisation_occuper` (existe) | acte d'acquisition du vendeur : « attestation de vente sous seing-privé établi et visé par le Chef de quartier » |
| `bien.autorisation_date` | date de cet acte |
| `bien.plan_auteur`, `bien.plan_date` | « chargé du cadastre » par défaut ; date du plan de masse |

- **Origine de propriété** : `bien.ancien_proprietaire_civilite` (« Monsieur » ou « Madame » en toutes lettres), `bien.ancien_proprietaire_nom`, nature et date de l'acte, dépôt chez le notaire, bordereau d'origine. Le texte ne convient qu'à un vendeur qui a **acheté** le bien : pour un héritage ou une donation, affiche un avertissement, car l'étude doit fournir le texte.
- **Occupation** : « Bien occupé ? », nom et adresse de l'occupant, et trois cas (le locataire part, le bail continue, le vendeur libère les lieux). Début, durée et fin du préavis, loyers d'avance, date limite de libération, copie du bail.
- **Fiscalité** : tarif normal ou l'un des trois cas de faveur de l'article 534 du CGI : bâtiment à démolir pour reconstruire, terrain destiné à des maisons exclusivement d'habitation, achat par une entreprise industrielle pour son exploitation.

### Biens meubles

| Clé | Contenu | Exemple |
|---|---|---|
| `articles[]` | liste répétable : `quantite_lettres`, `quantite` (deux chiffres), `designation` | UNE / 01 / SCIE CIRCULAIRE |
| `bien.nature` | nature, au pluriel, sans article | outils de menuiserie |
| `bien.nom_pluriel` | liste au choix, toujours masculin pluriel : outils, matériels, meubles, équipements | outils |
| `bien.intitule` | titre de la page de garde, après « VENTE DE » | matériel de menuiserie |
| `bien.origine_propriete` | suite de « appartiennent à … pour » | les avoir achetés lui-même |

Propose `quantite_lettres` à partir de la quantité, mais laisse-la modifier : « UN » ou « UNE » dépend du bien. Ajoute une case « et leurs accessoires », cochée par défaut : décochée, la ligne « ET LEURS ACCESSOIRES. » disparaît de l'acte.

### Prix, pour les trois ventes

`bien.prix_vente_chiffres`, `acq.origine_fonds` (« fonds propres » par défaut) et échéancier : acompte, solde, date limite, condition du solde. La somme des versements doit être égale au prix.

### Pièces demandées dès l'ouverture

- Obligatoires : pièce d'identité de chaque personne, représentant et mandataire, RCCM de chaque société, titre foncier (`VTE-IMM`), acte d'acquisition et plan de masse (`VTE-SAN`).
- En alerte seulement : acte d'achat du vendeur, permis de construire et certificat de conformité, quitus SEG, Orange et EDG, rapport d'expertise, quittance foncière, bail, justificatif d'achat des meubles.

## 6. Lot 4 : balises

Le format est `${pp.prenom_nom}`.

**Vérifiées sur le site, ne pas renommer :**

- `annee_lettres` (DEUX MILLE VINGT-SIX), `date_acte_lettres` (VINGT-HUIT DÉCEMBRE), `acte.nb_pages`, `acte.nb_pages_lettres`, `dossier.reference`.
- Les champs saisis de `pp.`, `acq.` et `bien.`, y compris `repr_*`.
- Les calculs `civilite_longue` (Monsieur), `ne` (Né ou Née), `lequel`, `capital_lettres`, `rccm_date_court` (27 Février 2026), toutes les dates en `_texte` (quinze Mars mille neuf cent…), `bien.prix_vente_lettres`, `bien.prix_vente_chiffres`.
- Le bloc `${articles}` … `${/articles}` : le paragraphe intérieur est répété pour chaque bien, avec sa puce et son gras.

Vérifie que `date_acte_lettres` est la date de l'acte et non celle de la génération. Tant que la date n'est pas fixée, laisse des pointillés pour le jour, comme dans les originaux.

**À alimenter, elles sortent vides aujourd'hui** (`pp.` et `acq.`, et leur équivalent `repr_` quand il figure dans un modèle) :

| Balise | Résultat attendu |
|---|---|
| `fils` | Fils / Fille |
| `denomme` | dénommé / dénommée |
| `domicilie` | domicilié / domiciliée |
| `comparution` | A ce, présent / présente / représenté(e) |
| `piece_type_du` | du passeport / de la carte d'identité CEDEAO |
| `piece_delivre` | délivré / délivrée, accordé avec la pièce |
| `repr_civilite_longue`, `repr_ne` | Monsieur / Madame, Né / Née |
| `regime_phrase` | « Marié sous le régime de la séparation des biens, ainsi déclaré », ou « Célibataire, ainsi déclaré », accordé |
| `bien.usage_de` | d’habitation / de commerce |
| `bien.prix_elision` | « d’ » devant UN, sinon « de » suivi d'une espace |
| `bien.articles_phrase` | la liste en une phrase : « Une scie circulaire, une raboteuse … et leurs accessoires », sans point final |

**Modèles avec titre foncier.** Certaines informations y sont encore des pointillés écrits en dur : date, volume et folio du titre, autorité de la pièce, origine de propriété, versements, numéros du bordereau et du registre, préavis, procuration, procès-verbal. Ajoute les balises correspondantes, avec les clés du lot 3, sans toucher au texte ni au format. Corrige aussi deux défauts constatés : un régime matrimonial vide donne « Célibataire, , ainsi déclaré », et « LEQUEL », « déclaré », « dénommé » restent au masculin pour une vendeuse. Produis une nouvelle version de ces modèles, je la validerai avant chargement.

**Règles générales**

- **Champs vides.** Une balise sans valeur laisse un blanc dans l'acte. Écris des pointillés et affiche la liste des champs manquants avant la génération.
- **Parties multiples.** Blocs répétés pour les vendeurs et les acheteurs, avec les accords au pluriel et au féminin.
- **Exposants.** Dans `siege_adresse`, mets « ème », « er » et « ère » en exposant après un chiffre, comme l'original (« 7ème Avenue »).

**Clause de faveur (article 534).** Les contrats d'immeuble contiennent une clause à 2 %. Celle du contrat sans titre foncier vise un bien à démolir pour reconstruire. À 5 %, retire son titre et ses paragraphes. Pour un autre motif de faveur, demande le texte à l'étude.

## 7. Lot 5 : étapes, formalités et suivi du prix

- Garde les sept étapes : Initialisation, Édition actes, Certification des actes, Signature, Formalités, Expédition, Archivé.
- Pas d'autorisation de paiement dans la vente.
- Suis le **prix de vente** séparément de la **facture de l'étude** : versements, mode, numéro de chèque, banque, bénéficiaire, reste à verser. Ce suivi n'entre pas dans les paiements de la facture.
- Une date de signature par signataire. À l'étape Formalités : numéro du bordereau, numéro et date du registre des dépôts.
- L'archivage attend le solde versé et, si le bien était occupé, la libération des lieux.
- Alertes : enregistrement sous 30 jours après l'acte, pièce d'identité expirée, fin de préavis proche, solde à verser.
- `VTE-MEU` : retire la Conservation foncière et l'APIP des formalités et de la proforma. Le véhicule et le fonds de commerce n'ont pas non plus de mutation foncière.

## 8. Lot 6 : facture

La facturation n'est pas une étape : elle reste accessible à tout moment et ne bloque aucun passage. Une simple alerte signale une provision non reçue avant la signature.

Le site produit un PDF proforma. Aligne-le **exactement** sur les fichiers Excel de l'étude : titre, lignes soulignées, tableau, cadre du notaire, formule finale.

- `VTE-SAN` : `Facture - vente sans titre foncier.xlsx`, avec ses huit lignes.
- `VTE-MEU` et `VTE-IMM` : `Facture - vente.xlsx`, où la ligne `${lignes.*}` est répétée pour chaque frais.

**Lignes proposées par défaut, réglables dans les paramètres et modifiables dans chaque dossier**

| Ligne | Immeuble | Biens meubles |
|---|---|---|
| Honoraires | 5 % du prix | 5 % du prix |
| Droits d'enregistrement | 5 % du prix, ou 2 % en cas de faveur (article 534) | 100.000 (à confirmer) |
| Frais de virement | 500.000 | aucun |
| Frais d'enquête | 2.500.000 | aucun |
| Timbres fiscaux | quantité x 2.000 | quantité x 2.000 |
| Frais acte de consentement | 1.000.000 | aucun |
| Rôles | quantité x 5.000 | quantité x 5.000 |
| Débours | 2.000.000 | aucun |

- Aujourd'hui, le site applique 2 % d'enregistrement dans tous les cas. Le choix fait dans « Fiscalité » doit commander ce taux.
- Une ligne se calcule de trois façons : un taux sur le prix (affiché dans la désignation, « = 5% »), une quantité multipliée par un prix unitaire, ou un montant fixe. L'utilisateur peut ajouter, retirer et renommer une ligne. Une ligne ajoutée copie la mise en forme de « Frais de virement ».
- Écris les montants comme des nombres, pour garder le format des cellules. Le total est la somme des lignes.
- En-tête : numéro (pointillés tant qu'il n'est pas attribué), année sur deux chiffres, compte, banque, objet, vendeur, acheteur, date, prix de vente. Pied : `total_chiffres`, `total_lettres_ligne1` et `total_lettres_ligne2` (total en lettres, coupé entre deux mots).

## 9. Tests attendus

Écris des tests automatisés, uniquement avec des personnes et des biens inventés :

1. chaque type de vente, dans les quatre combinaisons personne et société, avec un homme et une femme ;
2. deux vendeurs et un acheteur société avec représentant ;
3. un vendeur représenté par un mandataire ;
4. un bien occupé, pour chacun des trois cas : le bon document est présélectionné ;
5. les droits d'enregistrement à 5 % et à 2 %, dans la facture et dans le contrat ;
6. une vente de meubles avec un bien, puis avec dix biens ;
7. **format** : hors texte des balises et blocs répétés, le XML de mise en forme (`document.xml`, styles, entête, pied de page) du document généré est identique à celui du modèle ;
8. une génération avec presque tous les champs vides : pas d'erreur 500, aucune balise `${…}` restante, des pointillés et non des blancs ;
9. un refus de certification sans fichier, ou par une autre personne que le certificateur ;
10. un échéancier dont la somme diffère du prix : refusé ;
11. l'ouverture et la génération d'un dossier créé avant les migrations ;
12. un autre type d'acte, par exemple la constitution de SARL : aucun changement.

## 10. Ordre de livraison

Lots 1, 2, 3, 4, 5, puis 6. Après chaque lot : résumé, tests, points en attente, puis arrêt jusqu'à mon accord.

## 11. À confirmer par l'étude

Ne corrige aucun de ces textes dans les modèles sans l'accord de l'étude.

| Point | En attendant |
|---|---|
| Honoraires d'immeuble : 5 % sur le site et dans une facture, 2 % dans une autre note de frais | 5 %, modifiable |
| Frais de virement : 500.000 ou 1.000.000 | 500.000, modifiable |
| Timbres : 2.000 ou 3.000 l'unité | 2.000, modifiable |
| Frais de mutation à la conservation foncière (2 %), présents dans une autre facture d'immeuble | ligne facultative, non cochée |
| Formalité et frais APIP pour un immeuble | garde-les, avec un réglage pour les retirer |
| Enregistrement des biens meubles : montant fixe ou pourcentage | 100.000, modifiable |
| Plus-value de 15 %, calculée par le site sur le prix, ligne désactivée | laisse-la désactivée, prévois un calcul indicatif sur la plus-value |
| Sans titre foncier : la plus-value est à la charge du vendeur dans une clause, de l'acquéreur dans une autre | texte inchangé |
| Sans titre foncier : bien « destiné à être démoli », mais vendu bâti « à usage d'habitation » | texte inchangé |
| Sans titre foncier : autorisation de versement annexée, alors que l'étude dit ne plus en avoir besoin | texte inchangé |
| Quittance sans titre foncier : parle du « solde », mais porte sur le prix entier | texte inchangé |
| Biens meubles : l'article 10 met les formalités à la charge de l'acquéreur, les articles 17 et 18 mettent les frais à la charge du vendeur | texte inchangé |
| Biens meubles : numérotation de l'article 10 à l'article 13, et « 3 » isolé à l'article 14 | texte inchangé |
| Coquilles sans titre foncier : « en toute propriété Monsieur » (il manque « à »), « ce qui est acceptée par lui », « démolis », « En autre », « En fin » | texte inchangé |

**Commence maintenant par l'exploration, puis donne-moi le plan. Ne code rien avant mon accord.**
