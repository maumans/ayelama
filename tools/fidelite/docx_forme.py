"""Lecture de la mise en forme EFFECTIVE d'un .docx, caractère par caractère.

Sert `verifier-fidelite.py` (gabarit balisé confronté au document de l'étude dont il est tiré).
⚠️ Miroir assumé : `tests/Feature/FideliteGabaritsSocieteTest.php` recalcule la même empreinte en
PHP. Le test compare son calcul à celui écrit ici dans `empreintes.json` : un écart entre les deux
lectures le fait échouer d'emblée, il ne peut pas passer en silence.

Ce qui est lu — et pourquoi pas plus :
- caractère : gras, italique, soulignement, police, taille, couleur, exposant/indice, majuscules,
  petites majuscules, barré, masqué, surlignage, trame, espacement et position. Résolu sur la chaîne
  réelle de Word : valeurs par défaut du document → style de paragraphe (et ses `basedOn`) → style
  de caractère → mise en forme directe.
- paragraphe : style, alignement, retraits, espacements, interligne, numérotation (résolue en format
  et texte de niveau, pas en numéro d'instance, qui change d'un enregistrement à l'autre),
  enchaînements, tabulations, bordures, et la mise en forme de la marque de paragraphe (elle fixe
  la hauteur d'un paragraphe vide), plus la cellule de tableau qui le porte.
- Les variantes `mc:Fallback` (copies de compatibilité des zones de texte) sont ignorées : elles
  doubleraient le texte.
"""
import re
import zipfile
from lxml import etree

W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main'
R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'
MC = 'http://schemas.openxmlformats.org/markup-compatibility/2006'
w = lambda t: '{%s}%s' % (W, t)
FAUX = {'0', 'false', 'off', 'none'}

# Propriétés à bascule : présence sans valeur = vrai.
BASCULES = ('b', 'i', 'caps', 'smallCaps', 'strike', 'dstrike', 'vanish', 'outline', 'shadow', 'emboss', 'imprint')


def _val(el, attr='val'):
    return el.get(w(attr)) if el is not None else None


def rpr_dict(rpr):
    """Propriétés de caractère déclarées (et seulement elles) par un <w:rPr>."""
    d = {}
    if rpr is None:
        return d
    for k in BASCULES:
        el = rpr.find(w(k))
        if el is not None:
            d[k] = (_val(el) or 'true') not in FAUX
    el = rpr.find(w('u'))
    if el is not None:
        d['u'] = _val(el) or 'single'
    el = rpr.find(w('rFonts'))
    if el is not None:
        for a, k in (('ascii', 'font'), ('hAnsi', 'fontH'), ('asciiTheme', 'fontT'), ('hAnsiTheme', 'fontHT')):
            if el.get(w(a)) is not None:
                d[k] = el.get(w(a))
    for k in ('sz', 'color', 'vertAlign', 'highlight', 'spacing', 'position', 'w', 'kern'):
        el = rpr.find(w(k))
        if el is not None:
            d[k] = _val(el)
    el = rpr.find(w('shd'))
    if el is not None:
        d['shd'] = '%s/%s' % (el.get(w('fill')), el.get(w('val')))
    return d


def _attrs(el):
    return {etree.QName(k).localname: v for k, v in el.attrib.items()} if el is not None else {}


def ppr_dict(ppr):
    d = {}
    if ppr is None:
        return d
    el = ppr.find(w('jc'))
    if el is not None:
        d['jc'] = _val(el)
    for nom in ('ind', 'spacing'):
        el = ppr.find(w(nom))
        if el is not None:
            for k, v in _attrs(el).items():
                k = {'start': 'left', 'end': 'right', 'startChars': 'leftChars', 'endChars': 'rightChars'}.get(k, k)
                d['%s.%s' % (nom, k)] = v
    for k in ('keepNext', 'keepLines', 'pageBreakBefore', 'widowControl', 'contextualSpacing', 'suppressAutoHyphens', 'bidi'):
        el = ppr.find(w(k))
        if el is not None:
            d[k] = (_val(el) or 'true') not in FAUX
    el = ppr.find(w('numPr'))
    if el is not None:
        ilvl, num = el.find(w('ilvl')), el.find(w('numId'))
        d['numPr'] = (_val(num) if num is not None else None, _val(ilvl) if ilvl is not None else '0')
    el = ppr.find(w('tabs'))
    if el is not None:
        # « num » (tabulation de liste, héritée du .doc) : Word l'écrit « left » au premier
        # enregistrement, sans rien changer au rendu.
        d['tabs'] = ' '.join('%s:%s:%s' % ({'num': 'left'}.get(t.get(w('val')), t.get(w('val'))), t.get(w('pos')), t.get(w('leader')) or '')
                             for t in el.findall(w('tab')))
    el = ppr.find(w('pBdr'))
    if el is not None:
        d['pBdr'] = ' '.join('%s=%s/%s' % (etree.QName(b).localname, b.get(w('val')), b.get(w('sz'))) for b in el)
    el = ppr.find(w('shd'))
    if el is not None:
        d['shd'] = '%s/%s' % (el.get(w('fill')), el.get(w('val')))
    el = ppr.find(w('outlineLvl'))
    if el is not None:
        d['outlineLvl'] = _val(el)
    return d


class Styles:
    def __init__(self, z):
        self.rdef, self.pdef, self.styles = {}, {}, {}
        self.defaut_p, self.defaut_c = None, None
        if 'word/styles.xml' not in z.namelist():
            return
        x = etree.fromstring(z.read('word/styles.xml'))
        dd = x.find(w('docDefaults'))
        if dd is not None:
            self.rdef = rpr_dict(dd.find('%s/%s' % (w('rPrDefault'), w('rPr'))))
            self.pdef = ppr_dict(dd.find('%s/%s' % (w('pPrDefault'), w('pPr'))))
        for s in x.findall(w('style')):
            sid = s.get(w('styleId'))
            b = s.find(w('basedOn'))
            self.styles[sid] = {
                'type': s.get(w('type')),
                'basedOn': _val(b) if b is not None else None,
                'r': rpr_dict(s.find(w('rPr'))),
                'p': ppr_dict(s.find(w('pPr'))),
                'nom': _val(s.find(w('name'))) or sid,
            }
            if s.get(w('default')) in ('1', 'true'):
                if s.get(w('type')) == 'paragraph':
                    self.defaut_p = sid
                elif s.get(w('type')) == 'character':
                    self.defaut_c = sid

    def chaine(self, sid, cle):
        """Propriétés d'un style, `basedOn` compris (l'ancêtre d'abord)."""
        vus, pile = set(), []
        while sid and sid in self.styles and sid not in vus:
            vus.add(sid)
            pile.append(self.styles[sid][cle])
            sid = self.styles[sid]['basedOn']
        d = {}
        for x in reversed(pile):
            d.update(x)
        return d

    def nom(self, sid):
        return self.styles.get(sid, {}).get('nom', sid)


class Numerotation:
    """numId → description stable du niveau (format, texte, retraits), indépendante des numéros."""

    def __init__(self, z):
        self.niveaux = {}
        if 'word/numbering.xml' not in z.namelist():
            return
        x = etree.fromstring(z.read('word/numbering.xml'))
        abstraits = {}
        for a in x.findall(w('abstractNum')):
            nv = {}
            for l in a.findall(w('lvl')):
                f, t = l.find(w('numFmt')), l.find(w('lvlText'))
                rp = rpr_dict(l.find(w('rPr')))
                nv[l.get(w('ilvl'))] = '%s|%s|%s|%s' % (_val(f), _val(t), sorted(ppr_dict(l.find(w('pPr'))).items()), sorted(rp.items()))
            abstraits[a.get(w('abstractNumId'))] = nv
        for n in x.findall(w('num')):
            a = n.find(w('abstractNumId'))
            self.niveaux[n.get(w('numId'))] = abstraits.get(_val(a), {})

    def decrire(self, numpr):
        num, ilvl = numpr
        if num in (None, '0'):
            return None
        return self.niveaux.get(num, {}).get(ilvl or '0', '?')


class Car:
    """Un caractère du flux, avec sa mise en forme effective."""
    __slots__ = ('c', 'f', 'par')

    def __init__(self, c, f, par=None):
        self.c, self.f, self.par = c, f, par


def _runs(p):
    """Les <w:r> d'un paragraphe, en descendant dans les conteneurs en ligne mais pas dans les
    paragraphes imbriqués (zones de texte), qui forment leurs propres paragraphes."""
    for el in p:
        tag = etree.QName(el).localname if isinstance(el.tag, str) else ''
        if tag == 'r':
            yield el
        elif tag in ('hyperlink', 'ins', 'smartTag', 'fldSimple', 'customXml', 'sdt', 'sdtContent', 'moveTo'):
            yield from _runs(el)
        elif tag == 'AlternateContent':
            ch = el.find('{%s}Choice' % MC)
            if ch is not None:
                yield from _runs(ch)


def _paragraphes(racine):
    for p in racine.iter(w('p')):
        # Les copies de repli (mc:Fallback) doublent le texte des zones de texte.
        if any(etree.QName(a).localname == 'Fallback' for a in p.iterancestors()):
            continue
        yield p


class Document:
    def __init__(self, chemin):
        self.chemin = chemin
        z = zipfile.ZipFile(chemin)
        self.styles = Styles(z)
        self.num = Numerotation(z)
        self.parties = {}  # nom → liste de Car
        doc = etree.fromstring(z.read('word/document.xml'))
        rels = {}
        relfile = 'word/_rels/document.xml.rels'
        if relfile in z.namelist():
            for r in etree.fromstring(z.read(relfile)):
                rels[r.get('Id')] = r.get('Target')
        corps = doc.find(w('body'))
        self.parties['corps'] = self._flux(corps)
        # En-têtes et pieds, rattachés à leur section et à leur type (default / first / even).
        self.sections = []
        for i, sp in enumerate(corps.iter(w('sectPr'))):
            self.sections.append(self._section(sp))
            for ref in list(sp.findall(w('headerReference'))) + list(sp.findall(w('footerReference'))):
                cible = rels.get(ref.get('{%s}id' % R))
                if not cible:
                    continue
                nom = 's%d.%s.%s' % (i + 1, etree.QName(ref).localname.replace('Reference', ''), ref.get(w('type')))
                self.parties[nom] = self._flux(etree.fromstring(z.read('word/' + cible.lstrip('/').replace('word/', ''))))

    def _section(self, sp):
        d = {}
        for k in ('pgSz', 'pgMar', 'cols', 'docGrid'):
            el = sp.find(w(k))
            if el is not None:
                d.update({'%s.%s' % (k, a): v for a, v in _attrs(el).items()})
        d['titlePg'] = sp.find(w('titlePg')) is not None
        el = sp.find(w('type'))
        d['type'] = _val(el) if el is not None else 'nextPage'
        return d

    def forme_paragraphe(self, p):
        ppr = p.find(w('pPr'))
        st = ppr.find(w('pStyle')) if ppr is not None else None
        sid = _val(st) if st is not None else self.styles.defaut_p
        d = dict(self.styles.pdef)
        d.update(self.styles.chaine(sid, 'p'))
        d.update(ppr_dict(ppr))
        d['style'] = self.styles.nom(sid)
        if 'numPr' in d:
            d['numPr'] = self.num.decrire(d['numPr'])
            if d['numPr'] is None:
                del d['numPr']
        # Marque de paragraphe : sa taille fait la hauteur d'une ligne vide.
        marque = dict(self.styles.rdef)
        marque.update(self.styles.chaine(sid, 'r'))
        marque.update(rpr_dict(ppr.find(w('rPr')) if ppr is not None else None))
        d['marque'] = tuple(sorted((k, v) for k, v in marque.items() if k in ('sz', 'font', 'b', 'vanish')))
        # La cellule de tableau qui porte le paragraphe.
        tc = next((a for a in p.iterancestors() if a.tag == w('tc')), None)
        if tc is not None:
            tcpr = tc.find(w('tcPr'))
            cel = []
            if tcpr is not None:
                for el in tcpr:
                    if etree.QName(el).localname in ('tcW', 'gridSpan', 'vMerge', 'shd', 'vAlign', 'tcBorders'):
                        cel.append('%s=%s' % (etree.QName(el).localname, etree.tostring(el, method='c14n').decode()[-120:] if etree.QName(el).localname == 'tcBorders' else sorted(_attrs(el).items())))
            d['cellule'] = ' '.join(cel)
        return d

    def _flux(self, racine):
        out = []
        for p in _paragraphes(racine):
            fp = self.forme_paragraphe(p)
            ppr = p.find(w('pPr'))
            st = ppr.find(w('pStyle')) if ppr is not None else None
            sid = _val(st) if st is not None else self.styles.defaut_p
            base = dict(self.styles.rdef)
            base.update(self.styles.chaine(sid, 'r'))
            champ = 0  # 0 hors champ, 1 code du champ (ignoré), 2 résultat affiché
            for r in _runs(p):
                rpr = r.find(w('rPr'))
                f = dict(base)
                rs = rpr.find(w('rStyle')) if rpr is not None else None
                cs = _val(rs) if rs is not None else self.styles.defaut_c
                if cs:
                    f.update(self.styles.chaine(cs, 'r'))
                f.update(rpr_dict(rpr))
                fz = tuple(sorted(f.items()))
                for el in r:
                    t = etree.QName(el).localname
                    if t == 'fldChar':
                        typ = el.get(w('fldCharType'))
                        champ = {'begin': 1, 'separate': 2, 'end': 0}.get(typ, champ)
                    elif champ == 1:
                        continue
                    elif t == 't':
                        out.extend(Car(c, fz) for c in (el.text or ''))
                    elif t == 'tab':
                        out.append(Car('\t', fz))
                    elif t in ('br', 'cr'):
                        out.append(Car('\x0b' if el.get(w('type')) not in ('page',) else '\x0c', fz))
                    elif t == 'noBreakHyphen':
                        out.append(Car('‑', fz))
                    elif t == 'sym':
                        out.append(Car(chr(int(el.get(w('char')), 16)) if el.get(w('char')) else '?', fz))
            out.append(Car('\n', None, tuple(sorted((k, str(v)) for k, v in fp.items()))))
        return out


def texte(flux):
    return ''.join(c.c for c in flux)
