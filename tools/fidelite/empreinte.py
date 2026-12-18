"""Empreintes des gabarits vérifiés fidèles — lues par `tests/Feature/FideliteGabaritsSocieteTest.php`.

Les références de l'étude (données de clients réels) ne sont pas versionnées : le test ne peut donc
pas refaire la comparaison. Il vérifie que chaque gabarit est **exactement** celui que
`verifier-fidelite.py` a jugé fidèle — l'empreinte de chacune de ses parties XML, sans le texte.
Un gabarit retouché (rebalisage, réenregistrement par Word ou WPS…) fait échouer le test tant que
le vérificateur n'a pas été relancé avec `--empreintes`, ce qu'il refuse s'il reste un écart.

`docProps/` est exclu : Word y réécrit dates et compteurs sans toucher au document.
"""
import hashlib
import json
import os
import zipfile
from datetime import date

RACINE = os.path.normpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..'))


def parties(chemin):
    with zipfile.ZipFile(chemin) as z:
        return {n: hashlib.sha256(z.read(n)).hexdigest()
                for n in sorted(z.namelist()) if not n.startswith('docProps/') and not n.endswith('/')}


def ecrire(sortie, documents, chemins):
    data = {
        '_lisez-moi': "Empreintes des 24 gabarits de constitution jugés fidèles aux actes de l'étude par "
                      "tools/fidelite/verifier-fidelite.py. Ne pas modifier à la main : relancer "
                      "« python -I -X utf8 tools/fidelite/verifier-fidelite.py --empreintes ».",
        '_verifie_le': date.today().isoformat(),
        'gabarits': {},
    }
    for cle in sorted(chemins):
        rel = os.path.relpath(chemins[cle], RACINE).replace(os.sep, '/')
        data['gabarits'][cle] = {'fichier': rel, 'parties': parties(chemins[cle])}
    with open(sortie, 'w', encoding='utf-8') as fh:
        json.dump(data, fh, ensure_ascii=False, indent=1)
        fh.write('\n')
