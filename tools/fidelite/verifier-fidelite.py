"""Confronte chaque gabarit de constitution balisé au document de l'étude dont il est tiré.

    python -I -X utf8 tools/fidelite/verifier-fidelite.py                  # rapport chiffré, 36 gabarits
    python -I -X utf8 tools/fidelite/verifier-fidelite.py --detail statuts-sarl
    python -I -X utf8 tools/fidelite/verifier-fidelite.py --empreintes     # réécrit empreintes.json (refusé s'il reste un écart)

Pourquoi (2026-12-10) : l'étude a trouvé dans les statuts SARL une comparution entièrement en gras,
alors que seul « 1°) Monsieur … DIALLO, » l'est dans son acte. Ce sont des actes notariés : la
mise en forme fait partie du texte. Le balisage du 2026-11-20 remplaçait des phrases entières, et
chaque phrase prenait la forme de son premier caractère — rien ne le voyait.

Méthode : les deux textes sont alignés (différence par mots, puis par caractères dans chaque
passage différent). À chaque caractère inchangé, la mise en forme effective doit être la même des
deux côtés ; chaque balise doit avoir celle de la valeur qu'elle remplace ; chaque paragraphe,
celle de son homologue. Le texte changé hors balise est un écart, sauf s'il figure dans
`ecarts-voulus.json` avec son motif. Les paragraphes `${bloc}` / `${/bloc}` sont retirés avant
l'alignement : `cloneBlock()` les supprime à la génération.

Les références sont les .doc/.docx de `docs/ACTES/<FORME>/` (données de clients réels — elles ne
quittent pas le poste). Les .doc sont convertis par Word (COM, lecture seule, macros désactivées,
une instance par fichier — `docs/kit-modeles/05`) dans un cache hors dépôt.
"""
import difflib
import hashlib
import json
import os
import re
import subprocess
import sys
import tempfile
from collections import Counter, defaultdict

ICI = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, ICI)
from docx_forme import Document, texte  # noqa: E402

RACINE = os.path.normpath(os.path.join(ICI, '..', '..'))
CACHE = os.path.join(tempfile.gettempdir(), 'ayelema-fidelite')

# forme → (dossier des gabarits, dossier des références, copie _BALISES)
FORMES = {
    'SARLU': ('Documents reçus/Modèles finaux 2026-11/SARLU', 'docs/ACTES/SARLU', 'docs/ACTES/SARLU_BALISES'),
    'SARL': ('Documents reçus/Modèles finaux 2026-11/SARL', 'docs/ACTES/SARL', 'docs/ACTES/SARL_BALISES'),
    'SAS': ('Documents reçus/Modèles finaux 2026-12/SAS', 'docs/ACTES/SAS', 'docs/ACTES/SAS_BALISES'),
    'SASU': ('Documents reçus/Modèles finaux 2026-12/SASU', 'docs/ACTES/SASU', 'docs/ACTES/SASU_BALISES'),
    'SA': ('Documents reçus/Modèles finaux 2026-12/SA', 'docs/ACTES/SA', 'docs/ACTES/SA_BALISES'),
    # Statuts : une autre société que les autres actes, et l'autre mode d'administration (plan 11).
    'SAU': ('Documents reçus/Modèles finaux 2026-12/SAU', 'docs/ACTES/SAU', 'docs/ACTES/SAU_BALISES'),
}
# acte → référence par forme. Une forme n'a que les actes qu'elle nomme : la SA (2026-12-11) n'a pas
# de déclaration (question 7 du plan 10), mais une liste des souscripteurs, un Mo Bis et, depuis le
# 2026-12-18 (#186), ses actes secondaires. Son attestation n'a pas de source SA : elle est l'attestation
# SAS balisée, forme seule changée — sa référence est donc ce gabarit-là.
REFERENCES = {
    'statuts': {'SARLU': 'STATUTS.doc', 'SARL': 'STATUTS .doc', 'SAS': 'STATUTS (1).doc', 'SASU': 'STATUTS SASU.doc',
                'SA': 'STATUTS (1).doc', 'SAU': 'STATUTS .docx'},
    'attestation-capital': {'SARLU': 'ATTESTATION DE DEPÔT DU CAPITAL.docx', 'SARL': 'ATTESTATION DE DEPÔT DU CAPITAL.docx',
                            'SAS': 'ATTESTATION DE DEPOT.docx', 'SASU': 'ATTESTATION DE DEPOT.docx',
                            'SA': '../SAS_BALISES/ATTESTATION_SAS_balises.docx', 'SAU': 'ATTESTATION DE DEPOT.docx'},
    'declaration-honneur': {'SARLU': "DECLARATION SUR L'HONNEUR.doc", 'SARL': "DECLARATION SUR L'HONNEUR.doc",
                            'SAS': "DECLARATION SUR L'HONNEUR -.doc", 'SASU': "DECLARATION SUR L'HONNEUR.doc"},
    'dnsv': {'SARLU': 'DNSV.docx', 'SARL': 'DNSV.docx', 'SAS': 'DNSV (1).docx', 'SASU': 'DNSV.docx', 'SA': 'DNS.doc', 'SAU': 'DNSV.docx'},
    'liste-souscripteurs': {'SA': 'LISTE DES SOUSCRIPTEURS -NOTARIEE.doc'},
    'insertion': {'SARLU': 'INSERTIONGLOBAL KOUMI INVESTMENTS LTD.doc', 'SARL': 'INSERTION.doc',
                  'SAS': 'INSERTION.doc', 'SASU': 'INSERTION SAMEN WERK SASU.doc', 'SA': 'INSERTION PETROSIM.doc'},
    'rccm': {'SARLU': 'RCCM.doc', 'SARL': 'RCCM.doc', 'SAS': 'RCCM.doc', 'SASU': 'RCCM.doc', 'SA': 'RCCM MO.docx', 'SAU': 'RCCM.doc'},
    'rccm-bis': {'SA': 'RCCM MO BIS.doc', 'SAU': 'RCCM MO BIS.doc'},
    'depot-actes': {'SAU': 'DEPOT PV & STATUTS.docx'},
    # Actes secondaires SA (2026-12-18, #186). Trois bulletins à l'étude, même texte : celui de LBS,
    # le seul dont la souscriptrice a un sigle.
    'bulletin': {'SA': 'BULLETIN DE La société LOURA BUNKER SERVICES.docx', 'SAU': 'BULLETIN DE SOUSCRIPTION PERSONNE MORALE.docx'},
    'feuille-presence-ag': {'SA': 'FEUILLE DE PRESENCE AG CONSTITUTIVE.docx'},
    'feuille-presence-ca': {'SA': 'FEUILLE DE PRESENCE CA.docx'},
    'pv-ag': {'SA': 'PV AG Constitutive.docx'},
    'pv-ca': {'SA': 'PV CA.doc'},
}
COPIE = {'statuts': 'STATUTS', 'attestation-capital': 'ATTESTATION', 'declaration-honneur': 'DECLARATION',
         'dnsv': 'DNSV', 'insertion': 'INSERTION', 'rccm': 'RCCM',
         'liste-souscripteurs': 'LISTE_SOUSCRIPTEURS', 'rccm-bis': 'RCCM_BIS',
         'bulletin': 'BULLETIN', 'feuille-presence-ag': 'FEUILLE_PRESENCE_AG', 'feuille-presence-ca': 'FEUILLE_PRESENCE_CA',
         'pv-ag': 'PV_AG', 'pv-ca': 'PV_CA', 'depot-actes': 'DEPOT_ACTES'}

BALISE = re.compile(r'\$\{[^}]*\}')
JETON = re.compile(r'\$\{[^}]*\}|\w+|\s|.', re.S)
SENTINELLE = ''
# Balises que le moteur rend lui-même en plusieurs formes, et lesquelles. `office.adresse` :
# « 3ème » avec « ème » en exposant (`GabaritWord::remplacerAvecExposants()`, 2026-12-10), tenu par
# `FideliteGabaritsSocieteTest::test_l_adresse_de_l_office_garde_son_exposant` sur l'acte produit.
MISES_EN_FORME = {'office.adresse': {'vertAlign'}}
EMPREINTES = os.path.join(ICI, 'empreintes.json')
VOULUS = os.path.join(ICI, 'ecarts-voulus.json')


def gabarits():
    for forme, (dg, dr, dc) in FORMES.items():
        for acte, refs in REFERENCES.items():
            if forme not in refs:
                continue
            nom = '%s-%s.docx' % (acte, forme.lower())
            yield {
                'cle': nom[:-5], 'forme': forme, 'acte': acte,
                'gabarit': os.path.join(RACINE, dg, nom),
                'reference': os.path.join(RACINE, dr, refs[forme]),
                'copie': os.path.join(RACINE, dc, '%s_%s_balises.docx' % (COPIE[acte], forme)),
            }


def convertir(source):
    """.doc → .docx par Word, en cache (clé : empreinte du fichier source)."""
    if source.lower().endswith('.docx'):
        return source
    os.makedirs(CACHE, exist_ok=True)
    h = hashlib.sha1(open(source, 'rb').read()).hexdigest()[:16]
    cible = os.path.join(CACHE, h + '.docx')
    if os.path.exists(cible):
        return cible
    # Second essai en mode réparation (`OpenAndRepair`) : `PV CA.doc` de la SA (2026-12-18) n'ouvre
    # qu'ainsi — « Échec d'ouverture » sinon, à chaque instance. Le premier essai reste l'ouverture
    # ordinaire : la réparation pourrait retoucher un document que Word lit très bien.
    ps = r'''
$word = New-Object -ComObject Word.Application
try {
  $word.Visible = $false; $word.DisplayAlerts = 0; $word.AutomationSecurity = 3
  try { $doc = $word.Documents.Open($env:FID_SRC, $false, $true) }
  catch { $doc = $word.Documents.Open($env:FID_SRC, $false, $true, $false, '', '', $true, '', '', 0, 0, $false, $true) }
  $doc.SaveAs2($env:FID_OUT, 12); $doc.Close($false)
} finally { try { $word.Quit() } catch {} }
'''
    # Word refuse les chemins aux séparateurs mêlés : normaliser.
    env = dict(os.environ, FID_SRC=os.path.normpath(source), FID_OUT=os.path.normpath(cible))
    # Word tombe parfois sur un .doc ancien (0x800706BE) : une nouvelle instance réussit.
    for _ in range(3):
        r = subprocess.run(['powershell', '-NoProfile', '-Command', ps], env=env, capture_output=True)
        if os.path.exists(cible):
            break
    if not os.path.exists(cible):
        raise SystemExit('Conversion impossible : %s -- %s' % (source, r.stderr.decode('cp850', 'replace')))
    return cible


# Blocs **dérivés** d'un autre bloc du même gabarit, sans homologue chez l'étude : retirés avant
# l'alignement. Le bulletin SA répète le bulletin d'une société pour une personne physique (#189) ;
# chez l'étude, seuls des bulletins de sociétés. Comparé, ce bloc s'apparie au hasard avec
# l'original (139 faux écarts de forme). Sa fidélité tient à sa construction :
# `tools/baliser-word/bulletin-sa.py` le copie du bloc société et vérifie chaque changement.
# SAU (#196) : le même bloc, posé par `finir-sau.py`.
BLOCS_DERIVES = {'bulletin-sa': ['actionnaires_physiques'], 'bulletin-sau': ['actionnaires_physiques'],
                 'statuts-sau': ['actionnaires_physiques']}


def retirer_bloc(flux, nom):
    """Ôte les paragraphes de `${nom}` à `${/nom}` inclus. Absent : échec, jamais en silence."""
    paras, para = [], []
    for c in flux:
        para.append(c)
        if c.c == '\n':
            paras.append(para); para = []
    if para:
        paras.append(para)
    txt = [''.join(x.c for x in p if x.c != '\n') for p in paras]
    if txt.count('${%s}' % nom) != 1 or txt.count('${/%s}' % nom) != 1:
        raise SystemExit('Bloc dérivé ${%s} introuvable ou répété : BLOCS_DERIVES est à revoir.' % nom)
    i, j = txt.index('${%s}' % nom), txt.index('${/%s}' % nom)
    return [c for p in paras[:i] + paras[j + 1:] for c in p]


def retirer_marqueurs(flux):
    """Ôte les paragraphes qui ne portent qu'un marqueur de bloc `${x}` … `${/x}` (cloneBlock les
    supprime à la génération : leur mise en forme ne sort jamais)."""
    paras, para = [], []
    for c in flux:
        para.append(c)
        if c.c == '\n':
            paras.append(para); para = []
    if para:
        paras.append(para)
    txt = [''.join(x.c for x in p if x.c != '\n') for p in paras]
    seuls = set(t for t in txt if re.fullmatch(r'\$\{/?[A-Za-z_][\w.]*\}', t))
    marqueurs = set()
    for t in seuls:
        nom = t[2:-1].lstrip('/')
        if '${%s}' % nom in seuls and '${/%s}' % nom in seuls:
            marqueurs.add(t)
    out, n = [], 0
    for p, t in zip(paras, txt):
        if t in marqueurs:
            n += 1
        else:
            out.extend(p)
    return out, n


def jetons(flux):
    t = texte(flux)
    res, pos = [], 0
    for m in JETON.finditer(t):
        res.append((m.group(0), m.start(), m.end()))
    return res


def diff_forme(fa, fb):
    """Propriétés qui diffèrent entre deux mises en forme (tuples triés)."""
    a, b = dict(fa or ()), dict(fb or ())
    return sorted(k for k in set(a) | set(b) if a.get(k) != b.get(k))


def sha(s):
    return hashlib.sha1(s.encode('utf-8')).hexdigest()[:12]


def montrer(s):
    return s.replace('\n', '¶').replace('\t', '→').replace('\xa0', '⍽').replace('\x0b', '↵').replace(SENTINELLE, '◆')


class Rapport:
    def __init__(self, cle, voulus):
        self.cle = cle
        self.forme = []      # (partie, position gabarit, propriétés, contexte)
        self.para = []
        self.texte = []      # dict
        self.sections = []
        self.voulus = voulus
        self.balises = 0
        self.marqueurs = 0

    def ecart_texte(self, partie, cat, g, r, ctx, rctx=''):
        e = {'partie': partie, 'cat': cat, 'gabarit': g, 'reference_sha1': sha(r), 'reference': r, 'contexte': ctx, 'contexte_ref': rctx}
        e['motif'] = justifier(self.cle, self.voulus, e, ('gabarit', 'reference_sha1'))
        self.texte.append(e)


def glisser(ops, a, b, tpl, ref):
    """Un passage retiré (ou ajouté) qui se répète peut être placé à plusieurs endroits sans
    changer le texte : « chacune, chacune, » réduit à « chacune, » retire-t-il le premier ou le
    second ? L'alignement choisit au hasard ; on retient la position qui contredit le moins la mise
    en forme — sinon le « chacune » gras gardé est comparé au « chacune » maigre retiré.

    ⚠️ Au sens de `difflib` : « delete » = en trop dans le gabarit, « insert » = manquant au gabarit.
    Les deux étaient inversés jusqu'au 2026-12-23 : le glissement ne vérifiait plus rien, et un
    passage manquant pouvait disparaître du rapport."""
    ops = [list(o) for o in ops]

    def cout(i1, i2, j1, j2):
        n = 0
        for x, y in zip(range(i1, i2), range(j1, j2)):
            for p, q in zip(range(a[x][1], a[x][2]), range(b[y][1], b[y][2])):
                n += (tpl[p].f != ref[q].f) if tpl[p].c != '\n' else (tpl[p].par != ref[q].par)
        return n

    for k in range(1, len(ops) - 1):
        tag, i1, i2, j1, j2 = ops[k]
        av, ap = ops[k - 1], ops[k + 1]
        if av[0] != 'equal' or ap[0] != 'equal' or tag not in ('delete', 'insert'):
            continue
        t, d, f = (a, i1, i2) if tag == 'delete' else (b, j1, j2)
        possibles = [0]
        s = 0  # vers la droite : le jeton qui sort à gauche doit égaler celui qui entre à droite
        while s < ap[2] - ap[1] and f + s < len(t) and t[d + s][0] == t[f + s][0]:
            s += 1; possibles.append(s)
        s = 0  # vers la gauche
        while -s < av[2] - av[1] and d + s - 1 >= 0 and t[d + s - 1][0] == t[f + s - 1][0]:
            s -= 1; possibles.append(s)
        if len(possibles) < 2:
            continue
        evals = []
        for s in possibles:
            ea = (av[1], av[2] + s, av[3], av[4] + s)
            eb = (ap[1] + s, ap[2], ap[3] + s, ap[4])
            evals.append((cout(*ea) + cout(*eb), abs(s), s, ea, eb))
        _, _, s, ea, eb = min(evals)
        if s:
            ops[k - 1] = ['equal', *ea]
            ops[k + 1] = ['equal', *eb]
            ops[k] = ['delete', i1 + s, i2 + s, ea[3], ea[3]] if tag == 'delete' else ['insert', ea[1], ea[1], j1 + s, j2 + s]
    return [tuple(o) for o in ops]


def comparer_partie(rap, partie, tpl, ref):
    if partie == 'corps':
        for nom in BLOCS_DERIVES.get(rap.cle, []):
            tpl = retirer_bloc(tpl, nom)
    tpl, nm = retirer_marqueurs(tpl)
    rap.marqueurs += nm
    ttpl, tref = texte(tpl), texte(ref)
    a, b = jetons(tpl), jetons(ref)
    # Une marque de paragraphe ne s'aligne que sur une marque du même style : sinon, quand l'étude
    # écrit « associé / ligne vide de liste / associé / ligne vide », la ligne vide gardée pouvait
    # s'apparier à la mauvaise et signaler un faux écart.
    def cle(flux, j):
        if j[0] != '\n':
            return j[0]
        return '\n' + dict(flux[j[1]].par).get('style', '')
    sm = difflib.SequenceMatcher(None, [cle(tpl, x) for x in a], [cle(ref, x) for x in b], autojunk=False)

    def contexte(pos):
        d = ttpl.rfind('\n', 0, pos) + 1
        f = ttpl.find('\n', pos)
        return montrer(ttpl[d:f if f >= 0 else None])

    def pointe(pos):
        """Le caractère fautif, entre ⟦ ⟧, dans son voisinage."""
        d = max(ttpl.rfind('\n', 0, pos) + 1, pos - 50)
        f = ttpl.find('\n', pos)
        f = min(f if f >= 0 else len(ttpl), pos + 50)
        return montrer(ttpl[d:pos]) + '⟦' + montrer(ttpl[pos]) + '⟧' + montrer(ttpl[pos + 1:f])

    def contexte_ref(pos):
        d = tref.rfind('\n', 0, pos) + 1
        f = tref.find('\n', pos)
        return montrer(tref[d:f if f >= 0 else None])

    def comparer_car(i, j):
        ct, cr = tpl[i], ref[j]
        if ct.c == '\n':
            k = diff_forme(ct.par, cr.par)
            if k:
                rap.para.append((partie, i, k, contexte(i), dict(ct.par), dict(cr.par)))
        else:
            k = diff_forme(ct.f, cr.f)
            if k:
                rap.forme.append((partie, i, k, pointe(i), dict(ct.f), dict(cr.f)))

    for tag, i1, i2, j1, j2 in glisser(sm.get_opcodes(), a, b, tpl, ref):
        ti1 = a[i1][1] if i1 < len(a) else len(tpl)
        ti2 = a[i2 - 1][2] if i2 > i1 else ti1
        rj1 = b[j1][1] if j1 < len(b) else len(ref)
        rj2 = b[j2 - 1][2] if j2 > j1 else rj1
        if tag == 'equal':
            for k in range(ti2 - ti1):
                comparer_car(ti1 + k, rj1 + k)
            continue
        # Passage différent : les balises deviennent une sentinelle, puis alignement par caractère.
        seg, carte = '', []  # carte : index dans seg → (début, fin) dans tpl
        pos = ti1
        for m in BALISE.finditer(ttpl, ti1, ti2):
            for k in range(pos, m.start()):
                seg += ttpl[k]; carte.append((k, k + 1))
            seg += SENTINELLE; carte.append((m.start(), m.end()))
            pos = m.end()
        for k in range(pos, ti2):
            seg += ttpl[k]; carte.append((k, k + 1))
        segr = tref[rj1:rj2]
        sm2 = difflib.SequenceMatcher(None, seg, segr, autojunk=False)
        for t2, x1, x2, y1, y2 in sm2.get_opcodes():
            if t2 == 'equal':
                for k in range(x2 - x1):
                    comparer_car(carte[x1 + k][0], rj1 + y1 + k)
                continue
            morceau = seg[x1:x2]
            valeur = segr[y1:y2]
            refs = [ref[rj1 + y1 + k] for k in range(y2 - y1)]
            if morceau and set(morceau) <= {SENTINELLE} and '\n' in valeur and '\n' not in morceau:
                # Une balise vit dans un paragraphe : quand le passage retiré qui la suit (le second
                # associé) s'agrège à sa valeur, seule la part du même paragraphe la décrit.
                lignes = valeur.split('\n')
                garde = 0 if lignes[0].strip() else len(valeur) - len(lignes[-1])
                n = len(lignes[0]) if lignes[0].strip() else len(lignes[-1])
                refs = refs[garde:garde + n]
            gtxt = ''.join(ttpl[carte[k][0]:carte[k][1]] for k in range(x1, x2))
            ctx = contexte(carte[x1][0]) if x2 > x1 else contexte(ti1 if ti1 < len(ttpl) else max(0, len(ttpl) - 1))
            # Paragraphes : appariés dans l'ordre.
            nt = [carte[k][0] for k in range(x1, x2) if seg[k] == '\n']
            nr = [rj1 + y1 + k for k in range(y2 - y1) if segr[y1 + k] == '\n']
            for p, q in zip(nt, nr):
                comparer_car(p, q)
            # Forme attendue : celle de la valeur remplacée (caractères visibles d'abord).
            formes_ref = [c.f for c in refs if c.c not in '\n' and not c.c.isspace()] or [c.f for c in refs if c.c != '\n']
            if not formes_ref:
                # Rien de remplacé : la forme du caractère de référence qui précède.
                k = rj1 + y1 - 1
                while k >= 0 and ref[k].c == '\n':
                    k -= 1
                formes_ref = [ref[k].f] if k >= 0 else []
            seules_balises = morceau and set(morceau) <= {SENTINELLE} and valeur.strip() != ''
            # Balises accolées (`${x.mandat_debut}${x.mandat_duree}`) face à une valeur en autant de
            # morceaux de forme (« pour une durée de » maigre, « cinq (05) ans » gras) : chaque
            # balise répond de son morceau, dans l'ordre. Sinon la majorité de l'ensemble
            # condamnerait la balise grasse — c'est précisément elle que l'étude met en gras.
            par_balise = []
            if seules_balises and len(morceau) > 1:
                for c in refs:
                    if c.c.isspace() or c.c == '\n':
                        continue
                    if not par_balise or par_balise[-1] != c.f:
                        par_balise.append(c.f)
                if len(par_balise) != len(morceau):
                    par_balise = []
            rang = -1
            for k in range(x1, x2):
                d, f = carte[k]
                if seg[k] == '\n':
                    continue
                if seg[k] == SENTINELLE and par_balise:
                    rang += 1
                    rap.balises += 1
                    if tpl[d].f != par_balise[rang] or any(tpl[x].f != tpl[d].f for x in range(d, f)):
                        rap.forme.append((partie, d, diff_forme(tpl[d].f, par_balise[rang]) or ['balise hétérogène'],
                                          pointe(d), dict(tpl[d].f), dict(par_balise[rang])))
                    continue
                if seg[k] == SENTINELLE:
                    rap.balises += 1
                    fb = tpl[d].f
                    if any(tpl[x].f != fb for x in range(d, f)):
                        rap.forme.append((partie, d, ['balise hétérogène'], pointe(d), {}, {}))
                    # Une valeur que l'étude écrit en deux formes (« 3ème » et son exposant) sort
                    # d'une seule : la balise rend un texte brut. Écart réel du document produit,
                    # que la seule majorité laisserait passer — sauf pour une balise que le moteur
                    # met lui-même en forme (MISES_EN_FORME), et pour ces seules propriétés.
                    vis = set(c.f for c in refs if not c.c.isspace() and c.c != '\n')
                    if seules_balises and len(vis) > 1 and set(morceau) == {SENTINELLE} and len(morceau) == 1:
                        perdues = sorted(set().union(*(diff_forme(fb, x) for x in vis)))
                        if not set(perdues) <= MISES_EN_FORME.get(ttpl[d + 2:f - 1], set()):
                            rap.forme.append((partie, d, ['valeur à forme mixte : ' + ', '.join(perdues)], pointe(d),
                                              {}, {}))
                # Une balise prend la forme de la MAJORITÉ de sa valeur : « « SAMEN WERK SASU » »
                # réduit à « ${soc.denomination} » doit être gras comme le nom, pas maigre comme
                # le guillemet. Un mot ajouté n'a qu'à reprendre l'une des formes qu'il côtoie.
                majoritaire = Counter(formes_ref).most_common(1)[0][0] if formes_ref else None
                if formes_ref and (tpl[d].f != majoritaire if seg[k] == SENTINELLE else tpl[d].f not in formes_ref):
                    # Une espace n'a pas d'œil : on ne lui demande que ce qui se voit (soulignement, taille).
                    if tpl[d].c.isspace():
                        attendu = Counter(formes_ref).most_common(1)[0][0]
                        k2 = [p for p in diff_forme(tpl[d].f, attendu) if p in ('u', 'sz', 'strike', 'shd', 'highlight')]
                        if not k2:
                            continue
                    attendu = Counter(formes_ref).most_common(1)[0][0]
                    rap.forme.append((partie, d, diff_forme(tpl[d].f, attendu), pointe(d), dict(tpl[d].f), dict(attendu)))
            if seules_balises:
                continue
            if not morceau.strip(SENTINELLE) and not valeur:
                cat = 'balise ajoutée'
            elif not morceau:
                cat = 'suppression'
            elif SENTINELLE in morceau:
                cat = 'balise et texte'
            elif not morceau.strip() and not valeur.strip():
                cat = 'espace'
            else:
                cat = 'texte'
            rap.ecart_texte(partie, cat, gtxt, valeur, ctx, contexte_ref(min(rj1 + y1, max(0, len(tref) - 1))))


def normaliser_section(d):
    """Valeurs par défaut que Word écrit ou omet selon l'enregistrement : sans effet sur la page."""
    d = dict(d)
    for k, defaut in (('cols.num', '1'), ('docGrid.charSpace', '0'), ('cols.space', '720')):
        if d.get(k) == defaut:
            del d[k]
    # `pgSz/@code` : code du bac d'imprimante, que Word ôte en réenregistrant certains .docx de
    # l'étude (attestations SAS et SASU). La page est fixée par la largeur et la hauteur, comparées.
    d.pop('pgSz.code', None)
    return d


def verifier(g, voulus):
    rap = Rapport(g['cle'], voulus)
    if not os.path.exists(g['gabarit']):
        raise SystemExit('Gabarit absent : %s' % g['gabarit'])
    if not os.path.exists(g['reference']):
        raise SystemExit('Référence absente : %s' % g['reference'])
    dt = Document(g['gabarit'])
    dr = Document(convertir(g['reference']))
    for nom in sorted(set(dt.parties) | set(dr.parties)):
        if nom not in dt.parties or nom not in dr.parties:
            rap.sections.append('partie %s : %s' % (nom, 'absente du gabarit' if nom not in dt.parties else 'absente de la référence'))
            continue
        comparer_partie(rap, nom, dt.parties[nom], dr.parties[nom])
    if len(dt.sections) != len(dr.sections):
        rap.sections.append('sections : %d au lieu de %d' % (len(dt.sections), len(dr.sections)))
    for i, (st, sr) in enumerate(zip(dt.sections, dr.sections)):
        k = diff_forme(tuple(sorted(normaliser_section(st).items())), tuple(sorted(normaliser_section(sr).items())))
        if k:
            rap.sections.append('section %d : %s' % (i + 1, ', '.join('%s %s≠%s' % (x, st.get(x), sr.get(x)) for x in k)))
    # La copie de docs/ACTES/<FORME>_BALISES doit être le même fichier, octet pour octet.
    if not os.path.exists(g['copie']):
        rap.sections.append('copie _BALISES absente')
    elif open(g['copie'], 'rb').read() != open(g['gabarit'], 'rb').read():
        rap.sections.append('copie _BALISES différente du gabarit')
    return rap, dt


def regrouper(forme):
    """Caractères fautifs contigus, aux mêmes propriétés : un seul écart (début, longueur)."""
    out = []
    for (partie, pos, k, ctx, ft, fr) in sorted(forme, key=lambda x: (x[0], x[1])):
        if out and out[-1]['partie'] == partie and out[-1]['fin'] == pos and out[-1]['proprietes'] == sorted(k):
            out[-1]['fin'] = pos + 1
            continue
        out.append({'partie': partie, 'debut': pos, 'fin': pos + 1, 'proprietes': sorted(k), 'forme': ctx,
                    'gabarit_vaut': {x: ft.get(x) for x in k}, 'reference_vaut': {x: fr.get(x) for x in k}})
    return out


def justifier(cle, voulus, e, champs):
    """Chaque écart consomme sa propre entrée : cinq « ${pp.accord} » ajoutés en demandent cinq."""
    candidats = [v for v in voulus if v.get('fichier') == cle and v.get('motif') and all(v.get(c) == e.get(c) for c in champs)]
    libres = [v for v in candidats if not v.get('_vu')]
    if not libres:
        return None
    libres[0]['_vu'] = True
    return libres[0]['motif']


def main():
    args = sys.argv[1:]
    detail = args[args.index('--detail') + 1] if '--detail' in args else None
    seul = args[args.index('--seul') + 1] if '--seul' in args else None
    brouillon = args[args.index('--brouillon') + 1] if '--brouillon' in args else None
    voulus = json.load(open(VOULUS, encoding='utf-8')) if os.path.exists(VOULUS) else []
    total_non_justifie = copies = 0
    lignes, resultats, a_justifier = [], {}, []
    for g in gabarits():
        if seul and seul != g['cle']:
            continue
        if '--gabarit' in args:  # essayer un gabarit hors de son dossier (avec --seul)
            g = dict(g, gabarit=args[args.index('--gabarit') + 1], copie=args[args.index('--gabarit') + 1])
        rap, dt = verifier(g, voulus)
        resultats[g['cle']] = (rap, dt, g)
        formes = regrouper(rap.forme)
        for e in formes:
            e['longueur'] = e['fin'] - e['debut']
            e['motif'] = justifier(g['cle'], voulus, e, ('forme', 'longueur', 'proprietes'))
        paras = [{'partie': p, 'position': pos, 'proprietes': sorted(k), 'paragraphe': ctx,
                  'gabarit_vaut': {x: ft.get(x) for x in k}, 'reference_vaut': {x: fr.get(x) for x in k}}
                 for (p, pos, k, ctx, ft, fr) in rap.para]
        for e in paras:
            e['motif'] = justifier(g['cle'], voulus, e, ('paragraphe', 'position', 'proprietes'))
        nj_t = [e for e in rap.texte if not e['motif']]
        nj_f = [e for e in formes if not e['motif']]
        nj_p = [e for e in paras if not e['motif']]
        nb = len(nj_f) + len(nj_p) + len(rap.sections) + len(nj_t)
        total_non_justifie += nb
        # La copie de docs/ACTES/<FORME>_BALISES est un contrôle à part (le test PHP le tient aussi) :
        # une copie encore ouverte chez l'étude ne doit pas empêcher d'enregistrer les empreintes.
        copies += sum(1 for s_ in rap.sections if s_.startswith('copie '))
        for e in nj_t:
            a_justifier.append({'fichier': g['cle'], 'type': 'texte', 'cat': e['cat'], 'gabarit': e['gabarit'],
                                'reference_sha1': e['reference_sha1'], 'contexte': e['contexte'][:160], 'motif': '',
                                '_reference': e['reference'][:160]})
        for e in nj_f:
            a_justifier.append({'fichier': g['cle'], 'type': 'forme', 'forme': e['forme'], 'longueur': e['longueur'],
                                'proprietes': e['proprietes'], 'gabarit_vaut': e['gabarit_vaut'],
                                'reference_vaut': e['reference_vaut'], 'motif': ''})
        for e in nj_p:
            # Le texte **entier** : la justification se compare au paragraphe entier — tronqué à 160
            # caractères, un long paragraphe ne se justifiait jamais (RCCM SA, 2026-12-22).
            a_justifier.append({'fichier': g['cle'], 'type': 'paragraphe', 'paragraphe': e['paragraphe'] or '',
                                'position': e['position'], 'proprietes': e['proprietes'], 'gabarit_vaut': e['gabarit_vaut'],
                                'reference_vaut': e['reference_vaut'], 'motif': ''})
        lignes.append('%-26s forme %3d (%d voulus) | paragraphes %2d (%d voulus) | texte %3d (%d voulus) | sections %d | balises %3d' % (
            g['cle'], len(nj_f), len(formes) - len(nj_f), len(nj_p), len(paras) - len(nj_p),
            len(nj_t), len(rap.texte) - len(nj_t), len(rap.sections), rap.balises))
        if detail and detail == g['cle']:
            print('=== %s' % g['cle'])
            for s in rap.sections:
                print('  SECTION', s)
            for e in formes:
                print('  CAR  %s [%s@%d+%d] %s :: %s' % ('OK ' + e['motif'] if e['motif'] else '!!', e['partie'], e['debut'], e['longueur'],
                      ', '.join('%s %s≠%s' % (x, e['gabarit_vaut'][x], e['reference_vaut'][x]) for x in e['proprietes']), e['forme']))
            for e in paras:
                print('  PAR  %s [%s@%d] %s :: %s' % ('OK ' + e['motif'] if e['motif'] else '!!', e['partie'], e['position'],
                      ', '.join('%s %s≠%s' % (x, e['gabarit_vaut'][x], e['reference_vaut'][x]) for x in e['proprietes']), e['paragraphe'][:160]))
            for e in rap.texte:
                print('  TXT  %-16s %s «%s» ← «%s» [%s] :: %s' % (e['cat'], 'OK ' + e['motif'] if e['motif'] else '!!', montrer(e['gabarit']),
                                                              montrer(e['reference'])[:120], e['reference_sha1'], e['contexte'][:200]))
                print('       réf. :: %s' % e['contexte_ref'][:200])
    print('\n'.join(lignes))
    if not seul:
        for v in voulus:
            if not v.get('_vu'):
                print('ÉCART VOULU SANS OBJET (à retirer de ecarts-voulus.json) : %s' % json.dumps(v, ensure_ascii=False)[:200])
                total_non_justifie += 1
    # « À TRANCHER » : défaut réel du document produit, que le gabarit seul ne peut pas corriger et
    # qui attend une décision. Compté à part pour ne jamais se fondre dans les écarts voulus.
    a_trancher = Counter(v['motif'][:150] for v in voulus if v.get('_vu') and v.get('motif', '').startswith('À TRANCHER'))
    for m, n in a_trancher.items():
        print('À TRANCHER (%d) : %s' % (n, m))
    print('TOTAL écarts non justifiés : %d' % total_non_justifie)
    if brouillon:
        with open(brouillon, 'w', encoding='utf-8') as fh:
            json.dump(a_justifier, fh, ensure_ascii=False, indent=1)
        print('%d écart(s) à justifier → %s' % (len(a_justifier), brouillon))
    if '--empreintes' in args:
        if total_non_justifie - copies or seul:
            raise SystemExit('Empreintes refusées : il reste des écarts (ou --seul).')
        from empreinte import ecrire
        ecrire(EMPREINTES, {k: v[1] for k, v in resultats.items()}, {k: v[2]['gabarit'] for k, v in resultats.items()})
        print('empreintes.json réécrit')
    sys.exit(1 if total_non_justifie else 0)


if __name__ == '__main__':
    main()
