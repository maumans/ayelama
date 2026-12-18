"""Propose une spécification de balisage qui refait, sur le document de l'étude, le TEXTE d'un
gabarit existant — pour rebaliser un gabarit dont la mise en forme a dérivé.

    python -I -X utf8 tools/baliser-word/proposer-spec.py <référence.docx> <gabarit.docx> <spec.json>

Né le 2026-12-10 (décision du devbook « fidélité des gabarits ») : les 12 gabarits SARLU/SARL du
2026-11-20 avaient été balisés par remplacement de phrases entières, chaque phrase prenant la forme
de son premier caractère. Leur texte, lui, était validé. Cet outil en tire les opérations de
`baliser.ps1`, que l'on relit, puis que l'on rejoue sur la référence : seule la mise en forme change.

Ce que l'outil décide seul, et qu'il annonce :
- une espace que le gabarit avait perdue ou ajoutée (insécable devant « : » et « ; », espace en fin
  de paragraphe, « SOCIAL: » devenu « SOCIAL : ») revient à la forme de l'étude — ce n'était pas une
  correction mais un effet du balisage ;
- les paragraphes `${bloc}` / `${/bloc}` deviennent des opérations `bloc`.
Tout le reste (mots, ponctuation, balises) reproduit le gabarit au caractère près.

⚠️ La spécification contient des fragments du document de l'étude (les cibles des remplacements) :
c'est le cas de toutes les spécifications de `specs/`, versionnées depuis la session 3 du plan 09.
"""
import difflib
import json
import re
import sys
import os

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'fidelite'))
from docx_forme import Document, texte  # noqa: E402

MARQUEUR = re.compile(r'\$\{/?([A-Za-z_][\w.]*)\}')
JETON = re.compile(r'\$\{[^}]*\}|\w+|\W')
LIMITE = 240  # Word refuse une recherche de plus de 255 caractères


def paragraphes(flux):
    return texte(flux).split('\n')[:-1]


def structure(tpl):
    """Paragraphes du gabarit sans marqueurs, et les blocs (nom, premier, dernier index)."""
    seuls = {t for t in tpl if MARQUEUR.fullmatch(t)}
    paras, blocs, ouverts = [], [], []
    for t in tpl:
        m = MARQUEUR.fullmatch(t)
        if m and ('${%s}' % m.group(1)) in seuls and ('${/%s}' % m.group(1)) in seuls:
            if t.startswith('${/'):
                nom, debut = ouverts.pop()
                blocs.append((nom, debut, len(paras) - 1))
            else:
                ouverts.append((m.group(1), len(paras)))
            continue
        paras.append(t)
    return paras, sorted(blocs, key=lambda b: b[1])


def sim(a, b):
    if not a and not b:
        return 1.0
    return difflib.SequenceMatcher(None, JETON.findall(a), JETON.findall(b), autojunk=False).ratio()


def apparier(R, T):
    """Liste de (indices réf, indices gabarit) : 1↔1, 1↔n (paragraphe scindé), 1↔0 (supprimé)."""
    paires = []
    sm = difflib.SequenceMatcher(None, R, T, autojunk=False)
    for tag, i1, i2, j1, j2 in sm.get_opcodes():
        if tag == 'equal':
            paires += [([i], [j]) for i, j in zip(range(i1, i2), range(j1, j2))]
            continue
        # Programmation dynamique : apparier dans l'ordre, au mieux de la ressemblance.
        r, t = list(range(i1, i2)), list(range(j1, j2))
        n, m = len(r), len(t)
        INF = float('-inf')
        best = [[INF] * (m + 1) for _ in range(n + 1)]
        choix = [[None] * (m + 1) for _ in range(n + 1)]
        best[0][0] = 0
        for a in range(n + 1):
            for b in range(m + 1):
                if best[a][b] == INF:
                    continue
                if a < n and best[a][b] > best[a + 1][b]:  # paragraphe de l'étude retiré
                    best[a + 1][b] = best[a][b]; choix[a + 1][b] = ('del', 1, 0)
                for k in (1, 2, 3):  # un paragraphe de l'étude ↔ k du gabarit
                    if a < n and b + k <= m:
                        tt = '\r'.join(T[x] for x in t[b:b + k])
                        s = sim(R[r[a]], tt)
                        if s < 0.3:
                            # Paragraphe entièrement balisé (« KOUMI … » → « ${soc.denomination} ») :
                            # rien de commun, mais c'est bien son homologue.
                            if k == 1 and R[r[a]].strip() and '${' in tt and not MARQUEUR.sub('', tt).strip(' .,;:'):
                                s = 0.25
                            else:
                                continue
                        v = best[a][b] + s * (1 + 0.01 * (k == 1))
                        if v > best[a + 1][b + k]:
                            best[a + 1][b + k] = v; choix[a + 1][b + k] = ('pair', 1, k)
        if best[n][m] == INF:
            raise SystemExit('Paragraphes du gabarit sans homologue : %r' % [T[x] for x in t])
        a, b, res = n, m, []
        while a or b:
            op, da, db = choix[a][b]
            res.append(([r[a - 1]], [t[x] for x in range(b - db, b)] if op == 'pair' else []))
            a, b = a - da, b - db
        paires += reversed(res)
    return paires


def espaces_de_l_etude(rt, tt, journal):
    """Rend au texte du gabarit les espaces de l'étude là où seul un blanc diffère."""
    a, b = JETON.findall(rt), JETON.findall(tt)
    out = []
    for tag, i1, i2, j1, j2 in difflib.SequenceMatcher(None, a, b, autojunk=False).get_opcodes():
        ra, tb = ''.join(a[i1:i2]), ''.join(b[j1:j2])
        if tag != 'equal' and ra.replace('\r', '').strip() == '' and tb.replace('\r', '').strip() == '' and '\r' not in tb:
            if ra != tb:
                journal.append('espace rendue à l\'étude : %r → %r dans « %s »' % (tb, ra, rt[:70]))
            out.append(ra)
        elif tag == 'replace':
            # « Ratoma⍽; » → « ${x} ; » : l'espace qui borde la balise reste celle de l'étude.
            ga, gb = a[i1:i2], b[j1:j2]
            for k in (0, -1):
                if len(ga) > 1 and len(gb) > 1 and ga[k].isspace() and gb[k].isspace() and ga[k] != gb[k] and '\r' not in gb[k]:
                    journal.append('espace rendue à l\'étude : %r → %r dans « %s »' % (gb[k], ga[k], rt[:70]))
                    gb = list(gb); gb[k] = ga[k]
            out.append(''.join(gb))
        else:
            out.append(tb)
    return ''.join(out)


def derniere_fenetre(cur, cible):
    """Le dernier changement de `cur` vers `cible`, en (r, p) cherchables par Word : le travail se
    fait de droite à gauche, si bien qu'un paragraphe scindé (`\\r`) ne l'est qu'en dernier."""
    a, b = JETON.findall(cur), JETON.findall(cible)
    ops = [o for o in difflib.SequenceMatcher(None, a, b, autojunk=False).get_opcodes() if o[0] != 'equal']
    pos = [0]
    for x in a:
        pos.append(pos[-1] + len(x))
    groupe = [ops[-1]]
    for o in reversed(ops[:-1]):
        if pos[groupe[0][1]] - pos[o[2]] < 60 and pos[groupe[-1][2]] - pos[o[1]] < 150:
            groupe.insert(0, o)
        else:
            break
    i1, i2 = groupe[0][1], groupe[-1][2]
    j1, j2 = groupe[0][3], groupe[-1][4]
    c = 0
    while True:
        d, f = max(0, i1 - c), min(len(a), i2 + c)
        r = ''.join(a[d:f])
        p = ''.join(a[d:i1]) + ''.join(b[j1:j2]) + ''.join(a[i2:f])
        # Unique dans le paragraphe, non vide, et absent de son remplacement (sinon Word boucle).
        if r.strip() and cur.count(r) == 1 and r not in p and len(r.strip()) >= 3:
            break
        if d == 0 and f == len(a):
            break
        c += 1
    if len(r) > LIMITE or '\r' in r:
        raise SystemExit('Changement impossible à chercher dans Word : %r' % r[:80])
    return r, p


def choisir_dans(paras, idx, partie):
    """Un texte dont la première occurrence dans le document tombe dans le paragraphe `idx`."""
    doc = '\n'.join(x.replace('\r', '\n') for x in paras)
    debut = sum(len(x) + 1 for x in paras[:idx])
    fin = debut + len(partie)
    candidats = [partie[:n] for n in range(20, min(len(partie), LIMITE) + 1, 10)] + [partie[:LIMITE]]
    candidats += [partie[k:k + n] for n in (60, 120, LIMITE) for k in range(0, max(1, len(partie) - n), 15)]
    for c in candidats:
        if not c.strip():
            continue
        q = doc.find(c)
        if debut <= q and q + len(c) <= fin:
            return c
    raise SystemExit('Paragraphe impossible à désigner : « %s »' % partie[:80])


def unique_prefixe(texte_doc, para, avant=0):
    """Le plus court début de `para` (≥ 25 car.) dont la première occurrence, à partir de `avant`,
    est bien ce paragraphe."""
    for n in list(range(25, min(len(para), LIMITE) + 1, 5)) + [min(len(para), LIMITE)]:
        pref = para[:n]
        pos = texte_doc.find(pref, avant)
        if pos >= 0 and texte_doc[pos - 1:pos] in ('', '\n') and texte_doc.find('\n' + para + '\n', pos - 1) == pos - 1:
            return pref
        if pos >= 0 and texte_doc[max(0, pos - 1):pos] in ('', '\n') and texte_doc[pos:pos + len(para) + 1] == para + '\n':
            return pref
    raise SystemExit('Aucun début unique pour « %s »' % para[:80])


def main():
    ref, tpl, sortie = sys.argv[1:4]
    R = paragraphes(Document(ref).parties['corps'])
    T0 = paragraphes(Document(tpl).parties['corps'])
    T, blocs = structure(T0)
    journal = []
    paires = apparier(R, T)
    # Séparateur des répétitions. L'étude écrit « 1. associé / ligne vide / 2. associé / ligne
    # vide » ; le balisage du 2026-11-20 gardait le seul premier associé dans le bloc et les deux
    # lignes vides après lui — deux associés sortaient collés, suivis de deux lignes vides. La
    # ligne vide qui suit la répétition entre dans le bloc, et celle qui terminait la seconde
    # répétition disparaît avec elle.
    t2r = {x: ir[0] for ir, it in paires for x in it}
    gardes_r = {ir[0] for ir, it in paires if it}
    etendre = {}
    for nom, d, f in blocs:
        a, b = t2r[d], t2r[f]
        s, n = b + 1, b - a + 1
        apres = s + 1 + n
        if (s < len(R) and not R[s].strip() and s in gardes_r and t2r.get(f + 1) == s
                and all(k < len(R) and k not in gardes_r for k in range(s + 1, s + 1 + n))
                and apres < len(R) and not R[apres].strip() and apres in gardes_r):
            etendre[(nom, d, f)] = 1
            paires = [([apres], []) if ir[0] == apres else (ir, it) for ir, it in paires]
            journal.append('bloc %s : la ligne vide qui sépare les répétitions entre dans le bloc' % nom)
    suppressions, remplacements = [], []
    # Suppressions : par plages contiguës, ancrées sur un paragraphe non vide.
    plage = []
    for ir, it in paires + [([None], [0])]:
        if not it and ir[0] is not None:
            plage.append(ir[0]); continue
        if plage:
            texte_doc = '\n'.join(R) + '\n'
            premier = next((k for k in plage if R[k].strip()), None)
            if premier is None or premier != plage[0]:
                # Commence par un vide : ancre sur le paragraphe précédent.
                ancre = plage[0] - 1
                suppressions.append({'supprimerApres': unique_prefixe(texte_doc, R[ancre]), 'nombre': len(plage)})
            else:
                suppressions.append({'supprimer': unique_prefixe(texte_doc, R[plage[0]]), 'et_suivants': len(plage) - 1}
                                    if len(plage) > 1 else {'supprimer': unique_prefixe(texte_doc, R[plage[0]])})
            plage = []
    # Rejouer comme le fera Word : suppressions, puis chaque paragraphe changé, fenêtre par fenêtre.
    gardes = [k for k in range(len(R)) if any(ir[0] == k and it for ir, it in paires)]
    paras = [R[k] for k in gardes]
    voulu = []  # le texte que la spécification doit produire, paragraphe par paragraphe
    cibles, ajuste = {}, {}  # ajuste : texte final de chaque paragraphe du gabarit
    for ir, it in paires:
        if not it:
            continue
        rt = R[ir[0]]
        tt = '\r'.join(T[x] for x in it)
        if rt != tt:
            tt = espaces_de_l_etude(rt, tt, journal)
        voulu.append(tt.replace('\r', '\n'))
        ajuste.update(zip(it, tt.split('\r')))
        if rt != tt:
            if not rt.strip():
                raise SystemExit('Paragraphe vide de l\'étude devenu « %s » : à traiter à la main' % tt[:80])
            cibles[gardes.index(ir[0])] = tt
    for idx in sorted(cibles):
        tt = cibles[idx]
        while paras[idx] != tt:
            cur = paras[idx]
            r, p = derniere_fenetre(cur, tt)
            partie = cur.split('\r')[0]
            doc = '\n'.join(x.replace('\r', '\n') for x in paras)
            debut = sum(len(x) + 1 for x in paras[:idx])
            q = doc.find(r)
            o = {'r': r, 'p': p}
            if doc.count(r) == 1 and debut <= q < debut + len(partie):
                o['n'] = 1
            else:
                o['dans'] = choisir_dans(paras, idx, partie)
                o['n'] = 1
            remplacements.append(o)
            nouveau = cur.replace(r, p, 1)
            if nouveau == cur:
                raise SystemExit('Remplacement sans effet : %r' % r)
            paras[idx] = nouveau
    doc = '\n'.join(x.replace('\r', '\n') for x in paras)
    ops = suppressions + remplacements
    final = doc + '\n'
    for nom, d, f in blocs:
        deb = unique_prefixe(final, ajuste[d])
        pos = final.find(deb)
        fin = unique_prefixe(final, ajuste[f], pos)
        o = {'bloc': nom, 'debut': deb, 'fin': fin}
        if (nom, d, f) in etendre:
            o['fin_plus'] = etendre[(nom, d, f)]  # la ligne vide qui suit `fin`
        ops.append(o)
    for o in ops:
        o['brut'] = True
    with open(sortie, 'w', encoding='utf-8') as fh:
        fh.write('[\n' + ',\n'.join(' ' + json.dumps(o, ensure_ascii=False) for o in ops) + '\n]\n')
    attendu = '\n'.join(voulu)
    if doc != attendu:
        for l in difflib.unified_diff(attendu.split('\n'), doc.split('\n'), lineterm='', n=0):
            print('  ', l[:200])
        raise SystemExit('Le texte simulé ne reproduit pas le gabarit (hors espaces rendues).')
    print('\n'.join(journal))
    print('%d opération(s) → %s' % (len(ops), sortie))


if __name__ == '__main__':
    main()
