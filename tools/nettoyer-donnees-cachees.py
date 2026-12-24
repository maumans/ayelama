"""Retire d'un gabarit Word ce qu'il cache : variables de document et propriétés (auteur, titre…).

    python tools/nettoyer-donnees-cachees.py <fichier.docx> [autre.docx …]

Les modèles de l'étude descendent de fichiers d'autres études : leurs variables cachées
(`w:docVars`) portaient les noms, téléphones et e-mails de tiers, et passaient dans chaque acte
(trouvé le 2026-12-23). `App\\Support\\GabaritWord` les retire aussi à la génération ; cet outil
nettoie les fichiers eux-mêmes. Depuis le 2026-12-24, il retire aussi la **miniature** d'aperçu
(`docProps/thumbnail.*`) : une image de l'acte d'origine, où le nom du client reste lisible. Le texte, la mise en page et les balises ne sont pas touchés :
seuls `word/settings.xml` et `docProps/` changent.
"""
import os, re, sys, zipfile

PROPRIETES = re.compile(rb'(<(dc:(?:creator|title|subject|description)|cp:(?:lastModifiedBy|keywords|category|contentStatus)|Company|Manager|HyperlinkBase|Template)(?: [^>]*)?>)[^<]*(</)')


def nettoyer(nom, octets):
    if nom == 'word/settings.xml':
        return re.sub(rb'<w:docVars>.*?</w:docVars>|<w:docVars/>', b'', octets, flags=re.S)
    if nom == '_rels/.rels':
        return re.sub(rb'<Relationship [^>]*thumbnail[^>]*/>', b'', octets)
    if nom in ('docProps/core.xml', 'docProps/app.xml'):
        return PROPRIETES.sub(rb'\1\3', octets)
    return octets


verrouilles = []
for chemin in sys.argv[1:]:
    with zipfile.ZipFile(chemin) as z:
        parties = [(i, z.read(i)) for i in z.infolist()]
        if any(b'DOCVARIABLE' in o for i, o in parties if i.filename.endswith('.xml')):
            sys.exit(f'{chemin} affiche une variable de document : à traiter à la main.')
    propres = [(i, nettoyer(i.filename, o)) for i, o in parties if not i.filename.startswith('docProps/thumbnail')]
    if propres == parties:
        continue
    with zipfile.ZipFile(chemin + '.tmp', 'w', zipfile.ZIP_DEFLATED) as z:
        for i, o in propres:
            z.writestr(i, o)
    try:
        os.replace(chemin + '.tmp', chemin)
    except PermissionError:
        os.remove(chemin + '.tmp')
        verrouilles.append(chemin)
        continue
    print('nettoyé', chemin.encode('ascii', 'replace').decode())

if verrouilles:
    sys.exit('Ouverts dans Word, donc NON nettoyés : ' + ', '.join(verrouilles).encode('ascii', 'replace').decode())
