"""Assemble docs/kit-balisage/ : vérificateur, dictionnaire Excel, guide Word et exemples.

    node tools/kit-balisage/dictionnaire.mjs dico.json
    python tools/kit-balisage/assembler.py dico.json

Le kit sort de l'étude : aucun acte réel n'y entre. Les exemples sont des gabarits déjà balisés,
dont les propriétés Word (auteur, société…) sont vidées, et un exercice entièrement fictif.
"""
import json, os, re, sys, zipfile
from docx import Document
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Cm, Pt, RGBColor
from openpyxl import Workbook
from openpyxl.styles import Alignment, Font, PatternFill
from openpyxl.worksheet.datavalidation import DataValidation

ICI = os.path.dirname(os.path.abspath(__file__))
RACINE = os.path.abspath(os.path.join(ICI, '..', '..'))
KIT = os.path.join(RACINE, 'docs', 'kit-balisage')
os.makedirs(os.path.join(KIT, 'exemples'), exist_ok=True)
D = json.load(open(sys.argv[1], encoding='utf8'))
DATE = '/'.join(reversed(D['genere'].split('-')))

# ── 1. Vérificateur ──────────────────────────────────────────────────────────────────────────
lire = lambda n: open(os.path.join(ICI, n), encoding='utf8').read()
donnees = json.dumps(D, ensure_ascii=False, separators=(',', ':')).replace('</', '<\\/')
page = lire('verificateur.modele.html').replace('__DATE__', DATE).replace('__CONTROLE__', lire('controle.js')).replace('__DICO__', donnees)
open(os.path.join(KIT, '2-VERIFICATEUR.html'), 'w', encoding='utf8', newline='\n').write(page)

# ── 2. Dictionnaire Excel ────────────────────────────────────────────────────────────────────
wb = Workbook()
TETE, SECT = PatternFill('solid', fgColor='1F4E79'), PatternFill('solid', fgColor='E3EBF3')
def entete(ws, titres, largeurs, ligne=1):
    for i, (t, l) in enumerate(zip(titres, largeurs), 1):
        c = ws.cell(ligne, i, t); c.font = Font(bold=True, color='FFFFFF'); c.fill = TETE; c.alignment = Alignment(vertical='center', wrap_text=True)
        ws.column_dimensions[c.column_letter].width = l
    ws.freeze_panes = f'A{ligne + 1}'

ws = wb.active; ws.title = 'Lisez-moi'; ws.column_dimensions['A'].width = 34; ws.column_dimensions['B'].width = 100
for a, b in [
    ('Dictionnaire des balises', f'Version du {DATE}'), ('', ''),
    ('Comment chercher', "Ouvrez l'onglet du type d'acte que vous balisez (SARL, SA, Vente…), puis Ctrl+F sur l'information voulue."),
    ('Une règle', "N'employez que les balises de cet onglet. Une balise prise dans un autre onglet peut rester vide dans l'acte."),
    ('Colonne « Balise »', 'À copier telle quelle dans Word, avec ${ et }.'),
    ('Colonne « Usage »', 'Courant : à employer. Rare : cas particulier, lire la remarque. À éviter : ne donne pas un texte utilisable.'),
    ('Sections « Liste : … »', "Informations répétées pour chaque personne. Voir le chapitre 4 du guide."),
    ('Onglet « Suivi »', "À remplir et à rendre avec les documents : ce qui est fait, ce qui manque, vos questions."), ('', ''),
    ('Préfixe', 'De qui ou de quoi il s\'agit'),
    ('soc.', "La société (ou la succursale)"), ('mere.', 'La société mère (succursale)'),
    ('pp.', "SARLU et SASU : l'associé unique. Vente : le vendeur. Bail : le bailleur. Autres actes : voir l'onglet."),
    ('ger.', 'SARLU : le gérant. Succursale : le représentant légal.'), ('associes.', 'SARL, SAS, SNC : chaque associé'), ('gerants.', 'SARL, SNC : chaque gérant'),
    ('dirigeants.', 'SAS, SASU, SA, SAU : président, directeurs généraux'), ('actionnaires.', 'SA, SAU : chaque actionnaire'),
    ('administrateurs.', 'SA, SAU, GIE : chaque administrateur'), ('pca. / dg.', 'SA, SAU : le président du conseil et le directeur général, dans une phrase'),
    ('acq. / loc.', "Vente : l'acquéreur. Bail : le locataire."), ('bien. / bail.', 'Le bien et les conditions du bail'),
    ('modif. / ag.', "Modification de société : ce qui change, et l'assemblée"), ('office.', "L'étude notariale"), ('retour.', 'Ce que les administrations délivrent après la signature'),
]:
    ws.append([a, b])
for r in ws.iter_rows():
    r[0].font = Font(bold=True); r[1].alignment = Alignment(wrap_text=True, vertical='top'); r[0].alignment = Alignment(vertical='top')
ws['A1'].font = Font(bold=True, size=16)

for t in D['types']:
    ws = wb.create_sheet(t['titre'][:31])
    entete(ws, ['Information', 'Balise à copier', "Exemple de ce qui s'écrira", 'Usage', 'Remarque', 'Section'], [50, 48, 52, 11, 58, 34])
    groupes = {}
    for x in D['communes'] + t['balises']: groupes.setdefault(x['section'], []).append(x)
    # Le propre du type d'abord, l'étude et la date ensuite, le retour des formalités à la fin.
    ordre = sorted(groupes, key=lambda s: (2 if 'formalités' in s else 1 if 'tous les actes' in s else 0))
    for s in ordre:
        ws.append([s] + [''] * 4 + [s])
        for c in ws[ws.max_row]: c.fill = SECT; c.font = Font(bold=True)
        for x in sorted(groupes[s], key=lambda x: {'Courant': 0, 'Rare': 1, 'À éviter': 2}[x['niveau']]):
            ws.append([x['l'], '${' + x['b'] + '}', x['ex'], x['niveau'], x['note'], s])
            r = ws[ws.max_row]; r[1].font = Font(name='Consolas', color='1F4E79')
            for c in r: c.alignment = Alignment(wrap_text=True, vertical='top'); c.data_type = 's'
            if x['niveau'] != 'Courant':
                for c in (r[0], r[2], r[3], r[4]): c.font = Font(color='6B7680')
    ws.auto_filter.ref = f'A1:F{ws.max_row}'

ws = wb.create_sheet('Suivi')
entete(ws, ['Document reçu', "Type d'acte", 'Document rendu', 'État', 'Passage du document', "Ce qui manque ou question pour l'étude", "Réponse de l'étude"], [34, 24, 34, 16, 50, 55, 45])
v = DataValidation(type='list', formula1='"À faire,En cours,Contrôlé,Question"', allow_blank=True); ws.add_data_validation(v); v.add('D2:D300')
wb.move_sheet('Suivi', -(len(wb.sheetnames) - 2))
wb.save(os.path.join(KIT, '3-DICTIONNAIRE-DES-BALISES.xlsx'))

# ── 3. Exercice fictif, avant / après ────────────────────────────────────────────────────────
def style(doc):
    s = doc.styles['Normal']; s.font.name = 'Calibri'; s.font.size = Pt(11); s.paragraph_format.space_after = Pt(6)
    for x in doc.sections: x.left_margin = x.right_margin = Cm(2.3); x.top_margin = x.bottom_margin = Cm(2)
def par(doc, texte, gras=False, centre=False):
    p = doc.add_paragraph(); p.add_run(texte).bold = gras
    if centre: p.alignment = WD_ALIGN_PARAGRAPH.CENTER
    return p
def exercice(nom, lignes, tableau):
    doc = Document(); style(doc)
    for l in lignes:
        if l == 'TABLEAU':
            tb = doc.add_table(rows=0, cols=3); tb.style = 'Table Grid'
            for r in tableau:
                for c, t in zip(tb.add_row().cells, r): c.text = t
            doc.add_paragraph()
        else: par(doc, l.lstrip('#'), l.startswith('#'), l.startswith('#'))
    doc.core_properties.author = ''; doc.core_properties.comments = ''
    doc.save(os.path.join(KIT, 'exemples', nom))
exercice('EXERCICE-1-avant.docx', [
    '#SOCIÉTÉ EXEMPLE', '#SOCIÉTÉ À RESPONSABILITÉ LIMITÉE', '#SIÈGE SOCIAL : NONGO, COMMUNE DE RATOMA',
    "L'AN DEUX MILLE VINGT-SIX ;", 'LE QUINZE MARS ;',
    'Maître Ayelama BAH, Notaire soussignée, titulaire de la charge n°21, avec résidence à Ratoma,', 'A LA REQUÊTE DE :',
    '1°) Monsieur Ibrahima FICTIF, demeurant à Conakry, quartier Nongo, Commune de Ratoma ;', 'Né à Kindia, le quinze Mars mille neuf cent quatre-vingt-dix ;',
    '2°) Madame Aïssatou MODÈLE, demeurant à Conakry, quartier Almamya, Commune de Kaloum ;', 'Née à Labé, le deux Avril mille neuf cent quatre-vingt-douze ;',
    'Le capital social est fixé à la somme de CINQUANTE MILLIONS (50.000.000) DE FRANCS GUINÉENS, divisé en CENT (100) parts sociales.',
    'La société a pour objet :', "- L'import et l'export ;", '- Le commerce général ;', 'Gérance :', 'TABLEAU',
    "Conformément à l'article 13 de l'Acte Uniforme OHADA, les parties déclarent avoir pris connaissance des présentes."],
    [['Nom', 'Prénoms', 'Né(e) le'], ['FICTIF', 'Ibrahima', '15 Mars 1990'], ['MODÈLE', 'Aïssatou', '02 Avril 1992']])
exercice('EXERCICE-2-apres.docx', [
    '#${soc.denomination}', '#SOCIÉTÉ À RESPONSABILITÉ LIMITÉE', '#SIÈGE SOCIAL : ${soc.siege_quartier}, COMMUNE DE ${soc.siege_commune}',
    "L'AN ${annee_lettres} ;", 'LE ${date_acte_lettres} ;',
    '${office.notaire}, ${office.titre} soussignée, titulaire de la charge ${office.charge}, avec résidence à ${office.residence},', 'A LA REQUÊTE DE :',
    '${associes}',
    '${associes.numero}°) ${associes.civilite_longue} ${associes.nom}, demeurant à ${associes.demeurant_ville}, quartier ${associes.quartier}, Commune de ${associes.commune} ;',
    '${associes.ne} à ${associes.ne_a}, le ${associes.date_naissance_texte} ;', '${/associes}',
    'Le capital social est fixé à la somme de ${soc.capital_lettres} (${soc.capital_chiffres}) DE FRANCS GUINÉENS, divisé en ${soc.nombre_parts_lettres} (${soc.nombre_parts}) parts sociales.',
    'La société a pour objet :', '${soc.activites}', '- ${soc.activites.libelle} ;', '${/soc.activites}', 'Gérance :', 'TABLEAU',
    "Conformément à l'article 13 de l'Acte Uniforme OHADA, les parties déclarent avoir pris connaissance des présentes."],
    [['Nom', 'Prénoms', 'Né(e) le'], ['${gerants.nom_famille}', '${gerants.prenoms}', '${gerants.date_naissance_court}']])

# ── 4. Gabarits en service, propriétés vidées ────────────────────────────────────────────────
MODELES = [('SARL', 'ATTESTATION'), ('SARL', 'STATUTS'), ('SARL', 'RCCM'), ('SARL', 'INSERTION'), ('SAS', 'STATUTS'), ('SA', 'DNSV'), ('SA', 'PV_AG'), ('SAU', 'DEPOT_ACTES')]
for forme, acte in MODELES:
    src = zipfile.ZipFile(os.path.join(RACINE, 'docs', 'ACTES', f'{forme}_BALISES', f'{acte}_{forme}_balises.docx'))
    with zipfile.ZipFile(os.path.join(KIT, 'exemples', f'MODELE-{forme}-{acte.replace("_", "-")}.docx'), 'w', zipfile.ZIP_DEFLATED) as z:
        for i in src.infolist():
            o = src.read(i)
            if i.filename in ('docProps/core.xml', 'docProps/app.xml', 'docProps/custom.xml'):
                t = o.decode('utf8')
                t = re.sub(r'(<(dc:\w+|cp:(?:lastModifiedBy|keywords|category|contentStatus)|Company|Manager|Template|HyperlinkBase)(?: [^>]*)?>)[^<]*(</)', r'\1\3', t)
                t = re.sub(r'(<vt:(?:lpwstr|lpstr|bstr)>)[^<]*(</)', r'\1\2', t)
                o = t.encode('utf8')
            # Variables cachées de Word : elles portaient les noms, téléphones et e-mails d'études
            # tierces dont les modèles descendent (trouvé le 2026-12-23), invisibles à l'écran.
            if i.filename == 'word/settings.xml':
                o = re.sub(rb'<w:docVars>.*?</w:docVars>', b'', o, flags=re.S)
            assert b'<w:docVar ' not in o and b'<w:ins ' not in o and b'<w:del ' not in o, (i.filename, 'données cachées')
            z.writestr(i, o)

# ── 5. Guide ─────────────────────────────────────────────────────────────────────────────────
doc = Document(); style(doc)
BLEU = RGBColor(0x1F, 0x4E, 0x79)
for n, t in (('Heading 1', 15), ('Heading 2', 12), ('Title', 24)):
    s = doc.styles[n]; s.font.name = 'Calibri'; s.font.size = Pt(t); s.font.color.rgb = BLEU
    rf = s.element.get_or_add_rPr().get_or_add_rFonts()
    for a in ('asciiTheme', 'hAnsiTheme', 'eastAsiaTheme', 'cstheme'):
        if rf.get(qn('w:' + a)) is not None: del rf.attrib[qn('w:' + a)]
def riche(p, texte):
    for m in re.split(r'(\*\*.+?\*\*|`.+?`)', texte):
        if m.startswith('**'): p.add_run(m[2:-2]).bold = True
        elif m.startswith('`'):
            r = p.add_run(m[1:-1]); r.font.name = 'Consolas'; r.font.size = Pt(10); r.font.color.rgb = BLEU; r._r.get_or_add_rPr().append(OxmlElement('w:noProof'))
        elif m: p.add_run(m)
    return p
P = lambda t: riche(doc.add_paragraph(), t)
B = lambda *l: [riche(doc.add_paragraph(style='List Bullet'), t) for t in l]
N = lambda *l: [riche(doc.add_paragraph(), f'**{i}.** {t}') for i, t in enumerate(l, 1)]
H = lambda t: doc.add_heading(t, 1)
def T(tete, lignes, largeurs):
    tb = doc.add_table(rows=1, cols=len(tete)); tb.style = 'Table Grid'; tb.autofit = False
    for c, t in zip(tb.rows[0].cells, tete):
        c.paragraphs[0].add_run(t).bold = True; f = OxmlElement('w:shd'); f.set(qn('w:val'), 'clear'); f.set(qn('w:fill'), 'E3EBF3'); c._tc.get_or_add_tcPr().append(f)
    h = OxmlElement('w:tblHeader'); tb.rows[0]._tr.get_or_add_trPr().append(h)
    for l in lignes:
        r = tb.add_row(); r._tr.get_or_add_trPr().append(OxmlElement('w:cantSplit'))
        for c, t in zip(r.cells, l): riche(c.paragraphs[0], t)
    for r in tb.rows:
        for c, w in zip(r.cells, largeurs): c.width = Cm(w); c.paragraphs[0].paragraph_format.space_after = Pt(2)
    doc.add_paragraph().paragraph_format.space_after = Pt(2)

doc.add_heading('Baliser les actes : le guide', 0)
P(f"Version du {DATE}. Aucune connaissance de l'application n'est nécessaire : Word, ce guide, le dictionnaire et le vérificateur suffisent.")
H('1. Le principe')
P("L'étude rédige ses actes à partir de modèles Word. Baliser un modèle, c'est remplacer chaque information qui change d'un dossier à l'autre par une **balise**. L'application remplira ensuite les balises toute seule.")
T(['Dans le document reçu', 'Dans le modèle que vous rendez'], [
    ['La société KALOUM NÉGOCE, au capital de 50.000.000 de francs guinéens', 'La société `${soc.denomination}`, au capital de `${soc.capital_chiffres}` de francs guinéens']], [8.2, 8.2])
P("**Attention :** une balise fausse ne provoque aucun message d'erreur. Elle laisse un trou dans un acte authentique. C'est pourquoi on n'invente jamais une balise : on la copie du dictionnaire, puis on contrôle le document.")
P('Le kit contient :')
B('**1-GUIDE-DE-BALISAGE.docx** : ce guide.', "**2-VERIFICATEUR.html** : s'ouvre d'un double-clic dans Chrome ou Edge, même sans internet. Il cherche les balises et contrôle vos documents.",
  "**3-DICTIONNAIRE-DES-BALISES.xlsx** : toutes les balises, un onglet par type d'acte, plus la feuille **Suivi** à rendre.", "**exemples** : un exercice avant / après, et huit modèles déjà en service à l'étude.")
H('2. La méthode, document par document')
N("Travaillez sur une **copie**. Si le fichier est un ancien `.doc`, ouvrez-le dans Word puis Enregistrer sous → Document Word (`.docx`).",
  "Identifiez le **type d'acte** (SARL, SA, Vente avec titre foncier…). Il décide des balises permises. En cas de doute, demandez avant de commencer.",
  'Lisez tout le document et surlignez **ce qui change** : noms, dates, montants, adresses, numéros, pointillés à remplir.',
  "Pour chaque passage, cherchez la balise dans le vérificateur (type d'acte choisi en haut), cliquez pour la copier et collez-la **à la place** du texte, avec « Conserver uniquement le texte » pour garder la mise en forme du document.",
  'Traitez les **listes** de personnes (chapitre 4).', 'Pour une information sans balise, suivez le chapitre 6. **Ne laissez jamais la donnée réelle.**',
  "Relisez pour chasser les restes de l'ancien dossier, y compris en-têtes, pieds de page, tableaux et signatures.",
  "Déposez le fichier dans le **vérificateur**, corrigez jusqu'à zéro erreur, puis relisez la partie « À relire ».", 'Remplissez la feuille **Suivi** et livrez (chapitre 8).')
P("Commencez par l'exercice : balisez vous-même `EXERCICE-1-avant.docx` (type d'acte : SARL), puis comparez avec `EXERCICE-2-apres.docx`.")
H('3. Choisir la bonne balise')
P("Écriture exacte : `${` puis le nom, puis `}`. Pas d'espace, pas de majuscule, pas d'accent.")
T(['Vous voyez dans le document', 'Vous mettez', 'À savoir'], [
    ['CINQUANTE MILLIONS (50.000.000) de francs guinéens', '`${soc.capital_lettres}` (`${soc.capital_chiffres}`) de francs guinéens', "La devise reste écrite dans le document. Les points de milliers s'ajoutent seuls."],
    ["L'AN DEUX MILLE VINGT-SIX, LE QUINZE MARS", "L'AN `${annee_lettres}`, LE `${date_acte_lettres}`", "`date_acte_lettres` ne contient pas l'année."],
    ['né le quinze Mars mille neuf cent quatre-vingt-dix', 'né le `${pp.date_naissance_texte}`', "Toute date existe en plusieurs formes : `_texte`, `_court` (15 Mars 1990), `_jma` (15/03/1990), `_lettres` (en capitales)."],
    ['Monsieur Ibrahima FICTIF', '`${pp.civilite_longue}` `${pp.prenom_nom}`', "N'écrivez pas « Monsieur » devant : la personne suivante sera peut-être une femme."],
    ['Né à Kindia ; soussigné ; Lequel', '`${pp.ne}` à `${pp.ne_a}` ; soussigné`${pp.accord}` ; `${pp.lequel}`', "Les accords suivent la civilité. `accord` se colle au mot, sans espace."],
    ['Maître Ayelama BAH, Notaire, charge n°21', '`${office.notaire}`, `${office.titre}`, charge `${office.charge}`', "L'étude se balise aussi, même si le texte est juste."],
    ['DONT ACTE SUR TRENTE (30) PAGES', 'DONT ACTE SUR `${acte.nb_pages_lettres}` (`${acte.nb_pages}`) PAGES', "L'application compte les pages."],
], [5.2, 6, 5.2])
P("La balise prend la **mise en forme du texte remplacé** : gras, taille, police, centrage. Ne changez rien d'autre à la mise en page.")
P('**Pièges fréquents**')
B("Le même renseignement change de nom selon l'acte. Le gérant est `${ger.prenom_nom}` en SARLU et `${gerants.prenom_nom}` en SARL. Regardez toujours l'onglet du bon type.",
  "Pour un associé ou un actionnaire, le nom est `.nom` et le numéro de pièce `.cni`. Pour un gérant, un dirigeant ou un administrateur : `.prenom_nom` et `.piece_numero`.",
  "Une variante n'existe pas forcément : `_lettres`, `_court`… ne s'ajoutent que si le dictionnaire les montre.")
H('4. Les listes : associés, gérants, activités…')
P("Le nombre de personnes change d'un dossier à l'autre. On garde donc **une seule** personne, et l'application la répète.")
doc.add_heading('Dans des paragraphes', 2)
P("Encadrez le passage par une balise de début et une balise de fin, **chacune seule dans son paragraphe** :")
for l in ['${associes}', '${associes.numero}°) ${associes.civilite_longue} ${associes.nom}, demeurant à ${associes.demeurant_ville} ;', '${/associes}']:
    p = P('`' + l + '`'); p.paragraph_format.left_indent = Cm(1); p.paragraph_format.space_after = Pt(1); p.paragraph_format.keep_with_next = True
p.paragraph_format.keep_with_next = False
B('Supprimez les autres personnes (2°, 3°…) du document reçu.', "La ligne vide qui sépare deux personnes va **à l'intérieur** de la liste.", "Entre les deux marqueurs, les champs s'écrivent toujours `${associes.champ}`.",
  'La même liste peut revenir plusieurs fois dans le document (comparution, apports, signatures) : remettez les marqueurs à chaque fois.', "L'objet social est aussi une liste : `${soc.activites}`, avec `${soc.activites.libelle}`.")
doc.add_heading('Dans un tableau', 2)
P("Pas de marqueurs. Gardez **une seule ligne** et mettez-y les balises : la ligne se répète toute seule. Voir la gérance dans l'exercice, et `MODELE-SARL-RCCM.docx`.")
P("Une même liste ne peut se répéter que dans **une seule ligne de tableau** par document. S'il en faut deux, signalez-le dans la feuille Suivi.")
doc.add_heading("Une phrase qui n'existe que dans certains cas", 2)
P("Il n'y a pas de « si… alors » dans Word. Quelques listes filtrées en tiennent lieu et disparaissent quand elles sont vides : `directeurs_generaux`, `actionnaires_morales`, `actionnaires_physiques`, `liberation_surplus`… Voir `MODELE-SAS-STATUTS.docx` et `MODELE-SA-DNSV.docx`. Si aucune ne convient, posez la question.")
H('5. Ce qui ne se balise pas')
B("Le texte juridique, les numéros d'articles, les dates des lois et les seuils légaux.", "La forme sociale, quand le modèle ne sert qu'à elle (« Société à Responsabilité Limitée » dans un modèle de SARL).",
  "Le **numéro d'étude** en haut de la première page : l'application l'imprime elle-même.", "Ce qui se remplit à la main ou après la signature : date de signature, visa du greffe, numéro RCCM d'une insertion. Laissez les pointillés.")
P("Ne corrigez pas la rédaction de l'étude. Une faute, une contradiction ou une phrase qui ne marche plus au pluriel se signalent dans la feuille Suivi.")
H("6. Quand aucune balise n'existe")
P("Remplacez la donnée réelle par une mention entre doubles crochets, puis reportez-la dans la feuille Suivi :")
P('`[[Numéro du contrat de domiciliation]]`').paragraph_format.left_indent = Cm(1)
P("L'étude décidera d'ajouter l'information à l'application ou de laisser un blanc. N'inventez pas de balise, et n'utilisez pas une balise voisine « qui ressemble ».")
H('7. Les pièges de Word')
B('**Suivi des modifications** : acceptez tout, désactivez-le, supprimez les commentaires.', "**Correction automatique** : Word peut mettre une majuscule ou une espace dans une balise. En cas de doute, effacez-la et recollez-la.",
  "**Rechercher / Remplacer** fait gagner du temps, mais vérifiez chaque remplacement : un même nom peut être associé ici et gérant là.", "**Cases à cocher et formulaires (RCCM)** : gardez l'imprimé tel quel, ne remplacez que le contenu des cases.",
  "**En-têtes, pieds de page et zones de texte** se balisent aussi, mais une liste ne peut pas s'y répéter.")
H('8. Avant de livrer')
B('☐ Le vérificateur affiche « aucune erreur », avec le **bon type d’acte** choisi.', "☐ J'ai lu chaque ligne « À relire ».", "☐ Il ne reste aucun nom, numéro de pièce, téléphone, adresse ou montant de l'ancien dossier.",
  '☐ La mise en page est identique au document reçu.', '☐ La feuille Suivi est remplie : passages `[[…]]`, doutes, incohérences.')
P("Nommez les fichiers `ACTE_FORME_balises.docx`, par exemple `INSERTION_SAU_balises.docx`. Rendez ensemble les documents balisés et le fichier Excel avec la feuille Suivi. Un document par modèle, et livrez le premier seul : il servira à caler la suite.")
H('9. Confidentialité')
P("Les documents reçus peuvent venir de vrais dossiers : noms, passeports, montants. Ils sont couverts par le secret professionnel de l'étude. Ne les transmettez à personne, ne les déposez sur aucun site ni assistant en ligne, et supprimez-les à la fin de la mission. Le vérificateur du kit travaille uniquement sur votre ordinateur.")
doc.core_properties.author = 'Étude notariale'; doc.core_properties.title = 'Baliser les actes : le guide'; doc.core_properties.comments = ''
doc.save(os.path.join(KIT, '1-GUIDE-DE-BALISAGE.docx'))
print('Kit assemblé dans', os.path.relpath(KIT, RACINE))
