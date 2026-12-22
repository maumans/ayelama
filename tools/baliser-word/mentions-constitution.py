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

3. **RCCM et Mo Bis** — « Le ……………… 2026 » : l'année, écrite en dur, devient `${acte.annee}`
   (décision #191) ; elle aurait été fausse dès 2027. Le jour reste en blanc : c'est celui du dépôt.
4. **Statuts SA, article 7** — « Attestation de versement de capital établie le ……… » : la date,
   présente dans les statuts PETROSIM et perdue au balisage, devient `${seance.attestation_versement_le}`.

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
COPIE = {'statuts': 'STATUTS', 'dnsv': 'DNSV', 'rccm': 'RCCM', 'rccm-bis': 'RCCM_BIS'}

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


def annee(corps):
    """« Le ……………… 2026 » → « Le ……………… ${acte.annee} » : le run qui porte l'année."""
    paragraphes = [p for p in corps.iter(w('p')) if texte(p).strip().startswith('Le ') and texte(p).rstrip().endswith(('2026', '${acte.annee}'))]
    assert len(paragraphes) == 1, 'date du RCCM : %d paragraphe(s)' % len(paragraphes)
    if texte(paragraphes[0]).rstrip().endswith('${acte.annee}'):
        return False
    runs = [t for t in paragraphes[0].iter(w('t')) if t.text and t.text.rstrip().endswith('2026')]
    assert len(runs) == 1, 'année du RCCM : %d run(s)' % len(runs)
    t = runs[0]
    t.text = t.text.rstrip()[:-4] + '${acte.annee}' + t.text[len(t.text.rstrip()):]
    t.set('{http://www.w3.org/XML/1998/namespace}space', 'preserve')
    return True


def attestation(corps):
    """Statuts SA : la date de l'attestation de versement du capital."""
    paragraphes = [p for p in corps.iter(w('p')) if 'versement de capital établie le' in texte(p)]
    assert len(paragraphes) == 1, 'attestation : %d paragraphe(s)' % len(paragraphes)
    if '${seance.attestation_versement_le}' in texte(paragraphes[0]):
        return False
    runs = [t for t in paragraphes[0].iter(w('t')) if t.text == '………………………']
    assert len(runs) == 1, 'date de l’attestation : %d run(s)' % len(runs)
    runs[0].text = '${seance.attestation_versement_le}'
    return True


def plusieurs(*operations):
    return lambda corps: any([op(corps) for op in operations])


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
        actes = [('statuts', plusieurs(pages, attestation) if forme == 'sa' else pages), ('dnsv', pages), ('rccm', plusieurs(cases, annee))]
        if forme == 'sa':
            actes.append(('rccm-bis', annee))
        for acte, operation in actes:
            gabarit = os.path.join(RACINE, dossier, '%s-%s.docx' % (acte, forme))
            change = traiter(gabarit, operation)
            # Ne recopier que ce qui diffère : une copie inchangée peut être ouverte dans Word chez
            # l'étude (verrou), et la réécrire pour rien échouerait (2026-12-22).
            copie = os.path.join(RACINE, balises, '%s_%s_balises.docx' % (COPIE[acte], nom))
            if not os.path.exists(copie) or open(copie, 'rb').read() != open(gabarit, 'rb').read():
                shutil.copyfile(gabarit, copie)
            print('%-22s %s' % (os.path.basename(gabarit), 'modifié' if change else 'déjà à jour'))


if __name__ == '__main__':
    sys.exit(main())
