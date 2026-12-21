"""Deux mentions des actes de constitution, posées sur les gabarits déjà balisés (décision #190).

    python -I -X utf8 tools/baliser-word/mentions-constitution.py

Retours de l'étude du 2026-12-21 sur les actes SA, appliqués aux cinq formes (règle 1 du dépôt) :

1. **Statuts et DNSV** — « DONT ACTE EN MINUTE SUR ………… (……) PAGES » : les pointillés deviennent
   `${acte.nb_pages_lettres}` et `${acte.nb_pages}`, que le moteur remplit du nombre de pages compté
   après une première génération (`ActesGeneratorService::avecNombreDePages()`), ou de pointillés si
   le comptage est impossible. Chaque pointillé est un run à lui seul : la balise prend sa forme.
2. **RCCM (formulaire Mo)** — trois cases à cocher Word cochées d'office, celles d'une constitution :
   « DECLARATION ☐ DE CONSTITUTION DE PERSONNE MORALE », « Origine : ☐ Création » et « … constitue
   ☐ DEMANDE D'IMMATRICULATION AU R.C.C.M. ». L'étude les laissait décochées dans ses propres actes,
   et les cochait à la main.

Agit sur `Documents reçus/Modèles finaux 2026-1x/<FORME>/` et recopie dans `docs/ACTES/<FORME>_BALISES/`.
Idempotent.
"""
import os
import shutil
import sys
import zipfile

from lxml import etree

W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main'
w = lambda t: '{%s}%s' % (W, t)
RACINE = os.path.normpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..'))

FORMES = {
    'sarlu': ('Documents reçus/Modèles finaux 2026-11/SARLU', 'docs/ACTES/SARLU_BALISES', 'SARLU'),
    'sarl': ('Documents reçus/Modèles finaux 2026-11/SARL', 'docs/ACTES/SARL_BALISES', 'SARL'),
    'sas': ('Documents reçus/Modèles finaux 2026-12/SAS', 'docs/ACTES/SAS_BALISES', 'SAS'),
    'sasu': ('Documents reçus/Modèles finaux 2026-12/SASU', 'docs/ACTES/SASU_BALISES', 'SASU'),
    'sa': ('Documents reçus/Modèles finaux 2026-12/SA', 'docs/ACTES/SA_BALISES', 'SA'),
}
COPIE = {'statuts': 'STATUTS', 'dnsv': 'DNSV', 'rccm': 'RCCM'}

CASES = ['DE CONSTITUTION DE PERSONNE MORALE', 'Création', "DEMANDE D’IMMATRICULATION"]


def texte(el):
    return ''.join(t.text or '' for t in el.iter(w('t')))


def pages(corps):
    paragraphes = [p for p in corps.iter(w('p')) if 'DONT ACTE EN MINUTE' in texte(p) and 'PAGES' in texte(p)]
    assert len(paragraphes) == 1, 'mention des pages : %d paragraphe(s)' % len(paragraphes)
    p = paragraphes[0]
    if '${acte.nb_pages' in texte(p):
        return False
    remplaces = 0
    for t in p.iter(w('t')):
        if t.text == '…………':
            t.text = '${acte.nb_pages_lettres}'
            remplaces += 1
        elif t.text == '……':
            t.text = '${acte.nb_pages}'
            remplaces += 1
    assert remplaces == 2, 'pointillés des pages : %d run(s) au lieu de 2 — %r' % (remplaces, texte(p))
    return True


# Le RCCM SARLU a perdu deux de ses cases dans une conversion ancienne : il n'en reste que des
# espaces demi-cadratin (U+2002) entre le libellé et son voisin. Faute de case Word, le caractère
# « ☒ » les remplace, dans la même mise en forme.
CASE_COCHEE = '\u2612'


def cases(corps):
    change = False
    for libelle in CASES:
        paragraphes = [p for p in corps.iter(w('p')) if libelle in texte(p)]
        assert len(paragraphes) == 1, 'case « %s » : %d paragraphe(s)' % (libelle, len(paragraphes))
        p = paragraphes[0]
        boites = list(p.iter(w('checkBox')))
        if boites:
            # Word écrit `<w:checked w:val="0"/>` pour une case décochée : la valeur compte.
            coche = boites[0].find(w('checked'))
            if coche is None:
                etree.SubElement(boites[0], w('checked'))
                change = True
            elif coche.get(w('val')) in ('0', 'false', 'off'):
                del coche.attrib[w('val')]
                change = True
            continue
        if CASE_COCHEE in texte(p):
            continue
        espaces = [t for t in p.iter(w('t')) if t.text and t.text.strip('\u2002') == '' and '\u2002' in t.text]
        assert len(espaces) == 1, 'case « %s » : ni case Word ni emplacement (%r)' % (libelle, texte(p))
        espaces[0].text = CASE_COCHEE
        change = True
    return change


def traiter(chemin, operation):
    with zipfile.ZipFile(chemin) as z:
        racine = etree.fromstring(z.read('word/document.xml'))
        if not operation(racine.find(w('body'))):
            return False
        tmp = chemin + '.tmp'
        with zipfile.ZipFile(tmp, 'w', zipfile.ZIP_DEFLATED) as out:
            for item in z.infolist():
                data = z.read(item.filename)
                if item.filename == 'word/document.xml':
                    data = etree.tostring(racine, xml_declaration=True, encoding='UTF-8', standalone=True)
                out.writestr(item, data)
    shutil.move(tmp, chemin)
    return True


def main():
    for forme, (dossier, balises, nom) in FORMES.items():
        for acte, operation in (('statuts', pages), ('dnsv', pages), ('rccm', cases)):
            gabarit = os.path.join(RACINE, dossier, '%s-%s.docx' % (acte, forme))
            change = traiter(gabarit, operation)
            shutil.copyfile(gabarit, os.path.join(RACINE, balises, '%s_%s_balises.docx' % (COPIE[acte], nom)))
            print('%-22s %s' % (os.path.basename(gabarit), 'modifié' if change else 'déjà à jour'))


if __name__ == '__main__':
    sys.exit(main())
