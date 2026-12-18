# Fidélité des gabarits de constitution à la mise en forme des actes de l'étude

Né le 2026-12-10 (décision #174 du devbook, `docs/kit-modeles/09` §10) : la comparution des statuts
SARL sortait entièrement en gras, alors que seul « 1°) Monsieur … DIALLO, » l'est dans l'acte de
l'étude. 816 écarts mesurés sur les 24 gabarits ; aucun outil ne les voyait.

```bash
python -I -X utf8 tools/fidelite/verifier-fidelite.py                        # rapport, 36 gabarits (12 SA : 6 le 2026-12-11, 6 le 2026-12-18)
python -I -X utf8 tools/fidelite/verifier-fidelite.py --seul dnsv-sas --detail dnsv-sas
python -I -X utf8 tools/fidelite/verifier-fidelite.py --seul statuts-sas --gabarit essai.docx   # un essai hors de sa place
python -I -X utf8 tools/fidelite/verifier-fidelite.py --brouillon ecarts.json  # écarts à justifier, au format de ecarts-voulus.json
python -I -X utf8 tools/fidelite/verifier-fidelite.py --empreintes           # enregistre les gabarits acceptés
```

Windows seulement (les `.doc` de l'étude sont convertis par Word, en cache dans `%TEMP%`).

| Fichier | Rôle |
|---|---|
| `docx_forme.py` | lit la mise en forme **effective** d'un `.docx`, caractère par caractère (styles résolus) |
| `verifier-fidelite.py` | aligne gabarit et référence, compare caractères, balises, paragraphes, sections, copie `_BALISES` |
| `ecarts-voulus.json` | les écarts **voulus**, un par un, avec leur motif — sans texte de l'étude (empreinte `reference_sha1`) |
| `empreintes.json` | les gabarits acceptés (empreinte de chaque partie XML) — lu par `FideliteGabaritsSocieteTest` |
| `empreinte.py` | écrit `empreintes.json` |

## Ce qu'il compare

- **Caractère inchangé** : gras, italique, soulignement, police, taille, couleur, exposant/indice,
  majuscules, petites majuscules, barré, masqué, surlignage, trame, espacement.
- **Balise** : la forme de la **majorité** de la valeur qu'elle remplace (« « SAMEN WERK SASU » »
  réduit à `${soc.denomination}` doit être gras comme le nom, pas maigre comme le guillemet), et une
  seule forme sur toute la balise.
- **Paragraphe** : style, alignement, retraits, espacements, interligne, numérotation (format et
  texte du niveau), enchaînements, tabulations, bordures, marque de paragraphe, cellule.
- **Texte changé hors balise** : toute différence, espaces insécables comprises.
- **Sections** (format et marges de page), en-têtes et pieds de page.

Les paragraphes `${bloc}` / `${/bloc}` sont retirés avant l'alignement : `cloneBlock()` les supprime.

## Ce qu'il ne sait pas juger seul

Une phrase **réécrite** (rubrique ADMINISTRATION des insertions SAS/SASU) n'a pas d'homologue
caractère pour caractère : l'alignement compare alors à une phrase voisine. Ces cas sont regardés à
l'œil, puis motivés dans `ecarts-voulus.json`. Une entrée qui ne sert plus fait échouer le rapport.

Une balise dont la valeur, chez l'étude, mêle deux formes (« 3ème » et son exposant sous
`${office.adresse}`) est signalée « valeur à forme mixte » : le document produit perdra l'une des
deux. Ce sont des défauts réels ; leur motif commence par **« À TRANCHER »** et le rapport les
compte à part, pour qu'ils ne se fondent pas dans les écarts voulus. Une balise que le moteur met
lui-même en forme est déclarée dans `MISES_EN_FORME` (`office.adresse` : exposant, depuis #175).

## Les références

`docs/ACTES/<FORME>/` : les dossiers réels de l'étude (KOUMI INVESTMENTS LTD, NEXIUM, SAPHIR 360,
SAMEN WERK, PETROSIM). Données de clients réels : elles ne sont pas versionnées, et c'est pourquoi le test
PHP ne compare que des empreintes.

Deux exceptions (2026-12-18, #186) : l'attestation SA n'a pas de source SA — sa référence est
l'attestation **SAS balisée**, dont elle ne diffère que par la forme ; et `PV CA.doc` ne s'ouvre dans
Word qu'en mode réparation, que `convertir()` tente après l'ouverture ordinaire.
