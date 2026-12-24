"""Balise un .docx sans Word : remplace chaque valeur par sa balise, dans la mise en forme de la valeur.

    python -I -X utf8 tools/baliser-word/baliser_xml.py <source.docx> <cible.docx> <spec.json>

Né pour la succursale (2026-12-24). Même principe que `baliser.sh` — partir de l'acte de l'étude, ne
rien reconstruire — mais directement dans le XML : ni COM, ni chemin sans accent. Seuls les mots qui
changent sont touchés, et une balise prend la forme du premier caractère qu'elle remplace.

La spécification est une liste d'opérations, chacune sur **un** paragraphe désigné par son début :
  {"p": "SIÈGE SOCIAL", "n": 1, "r": [["ancien", "nouveau"], …]}   n-ième paragraphe qui commence ainsi
  {"p": "…", "supprimer": true}
  {"p": "…", "jusqua": "…", "bloc": "nom"}                         encadre de ${nom} … ${/nom}
  {"cases": [1, 4]}                                                 coche ces cases Word (n° d'ordre)
  {"p": "…", "copie_apres": "…", "r": […]}                          copie retouchée, posée après un autre
Une cible introuvable arrête tout : une valeur oubliée serait une donnée de client dans le modèle.
"""
import copy
import difflib
import json
import re
import sys
import zipfile
from lxml import etree

W = '{http://schemas.openxmlformats.org/wordprocessingml/2006/main}'
norme = lambda s: s.replace('\u00a0', ' ').replace('\u202f', ' ').replace("'", '’')
jetons = lambda s: re.findall(r'\$\{[^}]*\}|\w+|\W', s)


def caracteres(p):
    """[caractère, élément w:t] — une tabulation compte pour un caractère, sans élément à écrire."""
    out = []
    for e in p.iter(W + 't', W + 'tab'):
        if e.tag == W + 't':
            out += [[c, e] for c in (e.text or '')]
        elif e.getparent().tag == W + 'r':
            out.append(['\t', None])
    return out


texte = lambda p: ''.join(c for c, _ in caracteres(p))


def remplacer(p, ancien, nouveau):
    cars = caracteres(p)
    plat = norme(''.join(c for c, _ in cars))
    if plat.count(norme(ancien)) != 1:
        sys.exit('INTROUVABLE ou ambigu (%d) : « %s » dans « %s »' % (plat.count(norme(ancien)), ancien, plat[:120]))
    debut = plat.index(norme(ancien))
    a, b = jetons(plat[debut:debut + len(ancien)]), jetons(nouveau)
    pos = [debut]
    for t in a:
        pos.append(pos[-1] + len(t))
    ops = difflib.SequenceMatcher(None, a, [norme(t) for t in b], autojunk=False).get_opcodes()
    for tag, i1, i2, j1, j2 in reversed(ops):
        if tag == 'equal':
            continue
        neuf = ''.join(b[j1:j2])
        if i1 == i2:                                   # insertion : la forme du caractère d'avant
            ref = next(e for _, e in reversed(cars[:pos[i1]]) if e is not None) if pos[i1] else cars[0][1]
        else:
            ref = next(e for _, e in cars[pos[i1]:pos[i2]] if e is not None)
        cars[pos[i1]:pos[i2]] = [[neuf, ref]] if neuf else []
    for e in p.iter(W + 't'):
        e.text = ''.join(c for c, x in cars if x is e)
        e.set('{http://www.w3.org/XML/1998/namespace}space', 'preserve')


def marqueur(modele, contenu):
    p = etree.Element(W + 'p')
    ppr = modele.find(W + 'pPr')
    if ppr is not None:
        p.append(copy.deepcopy(ppr))
    etree.SubElement(etree.SubElement(p, W + 'r'), W + 't').text = contenu
    return p


def baliser(source, cible, spec):
    z = zipfile.ZipFile(source)
    racine = etree.fromstring(z.read('word/document.xml'))
    tous = list(racine.iter(W + 'p'))
    origine = [norme(texte(p)).strip() for p in tous]

    def trouver(debut, n=1):
        t = [p for p, o in zip(tous, origine) if o.startswith(norme(debut))]
        if len(t) < n:
            sys.exit('PARAGRAPHE introuvable : « %s » (n° %d)' % (debut, n))
        return t[n - 1]

    for op in spec:
        if 'cases' in op:
            for n in op['cases']:
                coche = list(racine.iter(W + 'checkBox'))[n - 1].find(W + 'checked')
                coche.attrib.pop(W + 'val', None)       # sans valeur : cochée
            continue
        p = trouver(op['p'], op.get('n', 1))
        if 'copie_apres' in op:
            p2 = copy.deepcopy(p)
            trouver(op['copie_apres'], op.get('n_apres', 1)).addnext(p2)
            for a, b in op['r']:
                remplacer(p2, a, b)
            if 'bloc' in op:
                p2.addprevious(marqueur(p2, '${%s}' % op['bloc']))
                p2.addnext(marqueur(p2, '${/%s}' % op['bloc']))
            continue
        for a, b in op.get('r', []):
            remplacer(p, a, b)
        if 'bloc' in op:
            fin = trouver(op['jusqua'], op.get('n', 1)) if 'jusqua' in op else p
            p.addprevious(marqueur(p, '${%s}' % op['bloc']))
            fin.addnext(marqueur(fin, '${/%s}' % op['bloc']))
        if op.get('supprimer'):
            p.getparent().remove(p)

    # Le surligneur est une note de travail de l'étude (« à compléter », « à cocher ») : jamais dans un acte.
    for h in list(racine.iter(W + 'highlight')):
        h.getparent().remove(h)

    with zipfile.ZipFile(cible, 'w', zipfile.ZIP_DEFLATED) as s:
        for i in z.infolist():
            s.writestr(i, etree.tostring(racine, xml_declaration=True, encoding='UTF-8', standalone=True)
                       if i.filename == 'word/document.xml' else z.read(i.filename))


if __name__ == '__main__':
    baliser(sys.argv[1], sys.argv[2], json.load(open(sys.argv[3], encoding='utf-8')))
