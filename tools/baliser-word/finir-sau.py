"""Finit trois gabarits SAU après le balisage Word (décision #196) : la comparution d'un actionnaire
unique **personne physique**.

    tools/baliser-word/baliser.sh STATUTS.docx statuts-sau.docx tools/baliser-word/specs/sau/statuts.json
    python -I -X utf8 tools/baliser-word/finir-sau.py statuts statuts-sau.docx
    python -I -X utf8 tools/baliser-word/finir-sau.py bulletin bulletin-sau.docx
    python -I -X utf8 tools/baliser-word/finir-sau.py depot-actes depot-actes-sau.docx

L'actionnaire est unique : un seul des deux blocs `${actionnaires_morales}` / `${actionnaires_physiques}`
sort. Seul le passage qui change est donc doublé, pas le document entier comme au bulletin SA.

- **Statuts** : « La Société …, / Représentée par Monsieur …, demeurant … » devient, pour une
  personne, « Monsieur …, demeurant … ; ». Sa naissance et sa pièce suivent, communes aux deux.
- **Bulletin** : la comparution est celle du bulletin « personne physique » de l'étude, au mot près.
  Ce document garde pourtant « Pour la personnes morale » et « au nom de ma mandate », faux pour
  quelqu'un qui souscrit pour lui-même : ôtés, comme l'étude l'a validé pour la SA (#189).
  ⚠️ À confirmer pour la SAU — question 4 du plan `docs/kit-modeles/11`.
- **Bulletin et acte de dépôt** : le surlignage jaune des documents remis est ôté.
"""
import copy
import shutil
import sys
import zipfile

from lxml import etree

W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main'
w = lambda t: '{%s}%s' % (W, t)
PM, PP = 'actionnaires_morales', 'actionnaires_physiques'

DOMICILE = '${comparant.designation}, ${comparant.domicile_comparution} ;'
NAISSANCE = '${comparant.ne} à ${comparant.ne_a}, le ${comparant.date_naissance_texte} ;'
PIECE = ('De nationalité ${comparant.nationalite}, titulaire du ${comparant.piece_type} numéro ${comparant.piece_numero}, '
         'délivré le ${comparant.piece_delivree_le_texte} à ${comparant.piece_delivree_a} et expirant le '
         '${comparant.piece_expire_le_texte} ;')


def texte(el):
    return ''.join(t.text or '' for t in el.iter(w('t')))


def un(elements, debut):
    trouves = [e for e in elements if e.tag == w('p') and texte(e).startswith(debut)]
    assert len(trouves) == 1, '« %s » : %d paragraphe(s)' % (debut, len(trouves))
    return trouves[0]


def ecrire(p, valeur):
    """Tout le texte du paragraphe, dans la mise en forme de son texte courant (le run le plus long)."""
    runs = [r for r in p.iter(w('r')) if r.find(w('t')) is not None]
    garde = max(runs, key=lambda r: len(texte(r)))
    for r in runs:
        if r is not garde:
            r.getparent().remove(r)
    ts = garde.findall(w('t'))
    ts[0].text = valeur
    ts[0].set('{http://www.w3.org/XML/1998/namespace}space', 'preserve')
    for t in ts[1:]:
        garde.remove(t)


def remplacer(p, ancien, nouveau):
    """Remplace dans le paragraphe, à travers ses runs ; le texte neuf va dans le premier touché."""
    ts = [t for t in p.iter(w('t'))]
    plein = ''.join(t.text or '' for t in ts)
    assert plein.count(ancien) == 1, '« %s » : %d fois dans %r' % (ancien, plein.count(ancien), plein)
    debut, fin, pos, pose = plein.index(ancien), plein.index(ancien) + len(ancien), 0, False
    for t in ts:
        s = t.text or ''
        a, b = max(debut - pos, 0), min(fin - pos, len(s))
        if a < b:
            t.text = s[:a] + ('' if pose else nouveau) + s[b:]
            t.set('{http://www.w3.org/XML/1998/namespace}space', 'preserve')
            pose = True
        pos += len(s)


def marqueur(modele, valeur):
    p = copy.deepcopy(modele)
    ecrire(p, valeur)
    return p


def statuts(corps):
    fin = un(corps, '${/%s}' % PM)
    comparution = copy.deepcopy(un(corps, 'Représentée par ${comparant.designation}'))
    ecrire(comparution, DOMICILE)
    suite = [marqueur(fin, '${%s}' % PP), comparution, marqueur(fin, '${/%s}' % PP)]
    for k, e in enumerate(suite):
        corps.insert(list(corps).index(fin) + 1 + k, e)

    # Le réenregistrement écrit `after=0` aux signatures, que l'étude laisse au défaut du document (200).
    fins = list(corps.iter(w('p')))  # la signature est dans un tableau
    for p in fins[fins.index([e for e in fins if texte(e) == 'L’Actionnaire Unique'][-1]):]:
        if p.find('.//' + w('contextualSpacing')) is not None:
            p.find(w('pPr')).find(w('spacing')).set(w('after'), '200')


def bulletin(corps):
    elements = list(corps)
    titre = un(corps, 'Pour la personnes morale')
    dernier = un(corps, 'Je déclare formellement ici')
    passage = elements[elements.index(titre):elements.index(dernier) + 1]
    copie = [copy.deepcopy(e) for e in passage]

    comparution = un(copie, 'Je soussigné')
    i = copie.index(comparution)
    naissance, piece = copy.deepcopy(comparution), copy.deepcopy(comparution)
    ecrire(comparution, 'Je soussigné${comparant.accord} ' + DOMICILE)
    ecrire(naissance, NAISSANCE)
    ecrire(piece, PIECE)
    copie[i + 1:i + 1] = [naissance, piece]
    remplacer(un(copie, 'Après avoir pris connaissance'), 'souscrire au nom de ma mandate à', 'souscrire à')
    remplacer(un(copie, "A l'appui de ma souscription"), 'des actions souscrites au nom de ma mandate', 'des actions souscrites')
    remplacer(un(copie, 'Je déclare formellement ici'),
              'a été demandée par ma mandate, sans qu’elle ait été touchée par une publicité',
              'a été demandée par moi-même, sans que j’aie été touché${comparant.accord} par une publicité')
    copie.remove(un(copie, 'Pour la personnes morale'))

    modele = un(corps, '${/soc.activites}')
    corps.insert(list(corps).index(titre), marqueur(modele, '${%s}' % PM))
    suite = [marqueur(modele, '${/%s}' % PM), marqueur(modele, '${%s}' % PP), *copie, marqueur(modele, '${/%s}' % PP)]
    for k, e in enumerate(suite):
        corps.insert(list(corps).index(dernier) + 1 + k, e)


def sans_surlignage(corps):
    """Le jaune que l'étude pose sur un passage à revoir : une marque de travail, pas de l'acte."""
    for h in list(corps.iter(w('highlight'))):
        h.getparent().remove(h)


def main(acte, chemin):
    tmp = chemin + '.tmp'
    with zipfile.ZipFile(chemin) as z:
        racine = etree.fromstring(z.read('word/document.xml'))
        corps = racine.find(w('body'))
        if acte != 'depot-actes' and not any(p.tag == w('p') and texte(p) == '${%s}' % PP for p in corps):
            {'statuts': statuts, 'bulletin': bulletin}[acte](corps)
        if acte in ('bulletin', 'depot-actes'):
            sans_surlignage(corps)
        with zipfile.ZipFile(tmp, 'w', zipfile.ZIP_DEFLATED) as out:
            for item in z.infolist():
                data = z.read(item.filename)
                if item.filename == 'word/document.xml':
                    data = etree.tostring(racine, xml_declaration=True, encoding='UTF-8', standalone=True)
                out.writestr(item, data)
    shutil.move(tmp, chemin)
    print('OK', chemin)


if __name__ == '__main__':
    main(*sys.argv[1:3])
