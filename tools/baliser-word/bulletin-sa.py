"""Finit le gabarit du bulletin de souscription SA après le balisage Word (décisions #186, #189).

    tools/baliser-word/baliser.sh "docs/ACTES/SA/BULLETIN DE La société LOURA BUNKER SERVICES.docx" bulletin-sa.docx tools/baliser-word/specs/sa/bulletin.json
    python -I -X utf8 tools/baliser-word/bulletin-sa.py bulletin-sa.docx

`baliser.sh` produit le bulletin d'une **société** souscriptrice, document entier dans le bloc
`${actionnaires_morales}`. Ce script fait ce que les opérations Word ne savent pas faire :

1. Ramène le marqueur `${actionnaires_morales}` en tête du document — les trois lignes vides qui
   précèdent le titre appartiennent à chaque bulletin — et pose un « saut de page avant » sur la
   première d'entre elles : chaque bulletin commence sur sa page. Le moteur ôte ce saut du tout
   premier paragraphe produit (`GabaritWord::oterSautDePageInitial()`), sans quoi l'aperçu
   affichait une page blanche (2026-12-21).
2. Ajoute à la suite le bulletin d'une **personne physique**, bloc `${actionnaires_physiques}` : le
   même document, où seuls changent la comparution et « au nom et pour le compte de la société… ».
   L'étude n'a fourni que des bulletins de sociétés (PETROSIM) ; la comparution reprend sa rédaction
   d'une personne dans les déclarations sur l'honneur SAS (« Je soussignée, …, demeurant à …, née à
   … »), validée par l'étude le 2026-12-21 (#189). Un dossier aux seuls actionnaires personnes
   physiques produisait un bulletin vide.
"""
import copy
import re
import shutil
import sys
import zipfile

from lxml import etree

W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main'
w = lambda t: '{%s}%s' % (W, t)

PM, PP = 'actionnaires_morales', 'actionnaires_physiques'

COMPARUTION_PP = (
    ', demeurant à ${pp.demeurant_ville}, quartier ${pp.quartier}, commune de ${pp.commune}, ${pp.pays}, '
    'né${pp.accord} à ${pp.ne_a}, le ${pp.date_naissance_texte}, de nationalité ${pp.nationalite}, '
    'titulaire du ${pp.piece_type} numéro ${pp.cni}, délivré le ${pp.piece_delivree_le_texte} à '
    '${pp.piece_delivree_a} et expirant le ${pp.piece_expire_le_texte}.'
).replace('${pp.', '${' + PP + '.')


def texte(el):
    return ''.join(t.text or '' for t in el.iter(w('t')))


def runs(p):
    return [r for r in p.iter(w('r')) if r.find(w('t')) is not None]


def poser(run, valeur):
    t = run.find(w('t'))
    t.text = valeur
    t.set('{http://www.w3.org/XML/1998/namespace}space', 'preserve')


def marqueur(corps, nom):
    trouves = [p for p in corps if p.tag == w('p') and texte(p) == '${%s}' % nom]
    assert len(trouves) == 1, 'marqueur ${%s} : %d trouvé(s)' % (nom, len(trouves))
    return trouves[0]


def saut_de_page_avant(p):
    ppr = p.find(w('pPr'))
    if ppr is None:
        ppr = etree.Element(w('pPr'))
        p.insert(0, ppr)
    if ppr.find(w('pageBreakBefore')) is not None:
        return
    # Ordre du schéma : pStyle, keepNext, keepLines, puis pageBreakBefore.
    rang = max([i + 1 for i, c in enumerate(ppr) if c.tag in (w('pStyle'), w('keepNext'), w('keepLines'))] + [0])
    ppr.insert(rang, etree.Element(w('pageBreakBefore')))


def bulletin_de_societe_en_tete(corps):
    debut = marqueur(corps, PM)
    premier = next(c for c in corps if c.tag == w('p'))
    if premier is not debut:
        assert texte(premier) == '', 'le document doit commencer par une ligne vide'
        corps.remove(debut)
        corps.insert(list(corps).index(premier), debut)
    saut_de_page_avant(debut.getnext())


def bulletin_de_personne(corps):
    debut, fin = marqueur(corps, PM), marqueur(corps, '/' + PM)
    elements = list(corps)
    bloc = [copy.deepcopy(e) for e in elements[elements.index(debut):elements.index(fin) + 1]]

    for e in bloc:
        for t in e.iter(w('t')):
            if t.text:
                t.text = t.text.replace('${%s' % PM, '${%s' % PP).replace('${/%s}' % PM, '${/%s}' % PP)

    comparution = [p for p in bloc if p.tag == w('p') and texte(p).startswith('Je soussigné ')]
    assert len(comparution) == 1, 'comparution introuvable'
    r = runs(comparution[0])
    assert texte(r[0]) == 'Je soussigné ' and texte(r[1]) == '${%s.representant_legal}' % PP, [texte(x) for x in r[:3]]
    # « Je soussigné » + accord, maigre ; le nom en gras, comme le représentant de la société ; le
    # reste en maigre, comme la comparution de la société.
    poser(r[0], 'Je soussigné${%s.accord} ' % PP)
    poser(r[1], '${%s.nom}' % PP)
    maigre = r[5]
    assert texte(maigre) == 'de la société ', texte(maigre)
    poser(maigre, COMPARUTION_PP)
    for x in r[2:5] + r[6:]:
        x.getparent().remove(x)
    # le texte suivant le nom doit suivre le nom dans le paragraphe
    assert texte(comparution[0]).startswith('Je soussigné${%s.accord} ${%s.nom}, demeurant' % (PP, PP)), texte(comparution[0])

    souscription = [p for p in bloc if p.tag == w('p') and 'pour le compte de' in texte(p)]
    assert len(souscription) == 1, 'souscription introuvable'
    r = runs(souscription[0])
    i = next(k for k, x in enumerate(r) if 'au nom et pour le compte de' in texte(x))
    assert texte(r[i + 1]) == 'la société ' and texte(r[i + 2]) == '${%s.nom}' % PP and texte(r[i + 3]) == ' à ', [texte(x) for x in r[i:i + 4]]
    poser(r[i], texte(r[i]).replace('au nom et pour le compte de ', ''))
    for x in r[i + 1:i + 3]:
        x.getparent().remove(x)
    poser(r[i + 3], 'à ')
    assert 'je déclare souscrire\xa0à ${%s.actions_lettres}' % PP in texte(souscription[0]), texte(souscription[0])

    for k, e in enumerate(bloc):
        corps.insert(list(corps).index(fin) + 1 + k, e)


def main(chemin):
    tmp = chemin + '.tmp'
    with zipfile.ZipFile(chemin) as z:
        racine = etree.fromstring(z.read('word/document.xml'))
        corps = racine.find(w('body'))
        if not any(p.tag == w('p') and texte(p) == '${%s}' % PP for p in corps):
            bulletin_de_societe_en_tete(corps)
            bulletin_de_personne(corps)
        with zipfile.ZipFile(tmp, 'w', zipfile.ZIP_DEFLATED) as out:
            for item in z.infolist():
                data = z.read(item.filename)
                if item.filename == 'word/document.xml':
                    data = etree.tostring(racine, xml_declaration=True, encoding='UTF-8', standalone=True)
                out.writestr(item, data)
    shutil.move(tmp, chemin)
    print('OK', chemin)


if __name__ == '__main__':
    main(sys.argv[1])
