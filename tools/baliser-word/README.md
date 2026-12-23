# Baliser un acte de l'étude, par Word

Outil né de la session 3 du plan SAS/SASU (`docs/kit-modeles/09`, 2026-12-10). Il applique la
méthode du `docs/kit-modeles/06` §3 — **partir du document de l'étude et remplacer chaque valeur
réelle par sa balise**, sans rien reconstruire — mais de façon **rejouable** : chaque remplacement
est écrit dans une spécification JSON versionnée, relisible et corrigeable en une ligne.

```bash
# Convertir d'abord le .doc en .docx (docs/kit-modeles/05), puis :
tools/baliser-word/baliser.sh "conv/SASU/STATUTS SASU.docx" statuts-sasu.docx tools/baliser-word/specs/sasu/statuts.json
php tools/verifier-balises.php statuts-sasu.docx
```

Windows seulement : Word est piloté par COM (une instance par fichier, macros désactivées).

## Les opérations

| Clé | Effet |
|---|---|
| `r` / `p` | remplace le texte `r` par `p` partout ; `n` : nombre d'occurrences **attendu** ; `premier` : la première seulement ; `dans` : seulement dans le paragraphe qui contient ce texte |
| `paragraphe` / `texte` | remplace tout le texte du paragraphe |
| `supprimer` | supprime le paragraphe ; `et_suivants` : et les *n* suivants (lignes vides comprises, qu'aucune recherche ne désigne) |
| `supprimerApres` + `nombre` | supprime les *n* paragraphes qui suivent celui qui contient le texte (plage qui commence par une ligne vide) |
| `supprimerDepuis` | supprime du paragraphe jusqu'à la fin du document |
| `supprimerLigne` | supprime la ligne de tableau |
| `bloc` + `debut` / `fin` | encadre par `${bloc}` … `${/bloc}`, chacun dans son paragraphe ; `fin_plus` : le bloc s'étend sur les *n* paragraphes qui suivent `fin` |
| `blocJusquALaFin` + `debut` | idem, jusqu'à la fin du document |
| `maigre` | met tout le paragraphe en maigre |
| `gras` | met ce texte seul en gras (le nom d'un comparant, après un `paragraphe`/`texte`) |

Toute opération peut porter `motif` (ignoré par l'outil, lu par les humains) et `brut` : la cible
est le texte exact du document (insécables et apostrophes comprises), `exact.py` n'y touche pas.

## La ligne vide entre deux répétitions

L'étude écrit « 1. associé / ligne vide / 2. associé / ligne vide ». Ne garder que le premier
associé dans le bloc colle les associés générés, suivis de deux lignes vides : la ligne vide qui
sépare deux répétitions **entre dans le bloc** (`fin_plus: 1`), et celle qui suivait la seconde
répétition est supprimée avec elle (`et_suivants`).

## Ce qui le rend sûr

- **Toute cible introuvable fait échouer le balisage**, et un `n` différent aussi : un remplacement
  manqué laisserait une donnée de client dans le gabarit. C'est ainsi qu'est apparue la troisième
  « Maître Ayelama BAH » de la DNSV SASU.
- **Espaces insécables.** Les actes de l'étude en mettent devant « : » et « ; » et dans les
  guillemets ; la recherche Word ne les confond pas avec une espace. `exact.py` relit le texte
  exact du document avant le balisage, et garde l'insécable dans le remplacement.
- **Mise en forme conservée.** Un remplacement n'écrit que les mots qui changent (différence mot à
  mot) : chaque balise prend la mise en forme de la valeur qu'elle remplace. Remplacer la phrase
  d'un coup mettait toute une comparution en gras parce que le nom l'était, ou ôtait le gras d'un
  montant.

## Après le balisage

`php tools/verifier-balises.php`, recherche des données réelles (le test du jeu, par exemple
`ModelesFinauxSasuTest`), **génération** sur données fictives, et lecture du rendu PDF.

## Rebaliser un gabarit dont la mise en forme a dérivé

`proposer-spec.py` tire d'un gabarit existant la spécification qui refait **le même texte** sur le
document de l'étude — c'est ainsi qu'ont été écrites `specs/sarlu/` et `specs/sarl/` le 2026-12-10,
les gabarits SARLU/SARL du 2026-11-20 ayant été balisés par phrases entières (comparutions en gras).

```bash
python -I -X utf8 tools/baliser-word/proposer-spec.py "conv/SARL/STATUTS .docx" statuts-sarl.docx tools/baliser-word/specs/sarl/statuts.json
```

Il rend à l'étude les espaces que le gabarit avait perdues ou ajoutées, et le dit ; tout le reste
reproduit le gabarit au caractère près — relire la spécification avant de la rejouer.

## Prouver la fidélité

`python -I -X utf8 tools/fidelite/verifier-fidelite.py` confronte les 43 gabarits de constitution à
leurs références, caractère par caractère ; `--empreintes` enregistre ceux qu'il accepte, que
`FideliteGabaritsSocieteTest` tient ensuite (décision #174).

## Le bulletin de souscription SA

Les opérations Word ne savent pas dupliquer un bloc : le bulletin se finit par un script, après le
balisage (décision #189).

```bash
tools/baliser-word/baliser.sh "docs/ACTES/SA/BULLETIN DE La société LOURA BUNKER SERVICES.docx" bulletin-sa.docx tools/baliser-word/specs/sa/bulletin.json
python -I -X utf8 tools/baliser-word/bulletin-sa.py bulletin-sa.docx
```

Il ramène le marqueur `${actionnaires_morales}` en tête, pose le saut de page de chaque bulletin, et
ajoute le bulletin d'une personne physique (`${actionnaires_physiques}`), copie du bulletin société
dont seules changent la comparution et « au nom et pour le compte de la société ».

## Les statuts et le bulletin SAU

Même raison, pour la comparution d'un actionnaire unique personne physique (décision #196) :

```bash
python -I -X utf8 tools/baliser-word/finir-sau.py statuts statuts-sau.docx
python -I -X utf8 tools/baliser-word/finir-sau.py bulletin bulletin-sau.docx
python -I -X utf8 tools/baliser-word/finir-sau.py depot-actes depot-actes-sau.docx
```

## ⚠️ Une cible dont le chemin porte des accents

Word refuse d'ouvrir une cible sous « Documents reçus/Modèles finaux … » quand le chemin lui arrive
de `baliser.sh` (« Échec d'ouverture ») — **après** que `baliser.ps1` y a recopié la source : la
cible contient alors l'acte brut de l'étude. Baliser dans un dossier sans accent, puis recopier
(constaté le 2026-12-21).

