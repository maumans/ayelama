import sys, json, re, docx
from docx.document import Document as D
def textes(d):
    out=[p.text for p in d.paragraphs]
    def cells(tables):
        for t in tables:
            for row in t.rows:
                for c in row.cells:
                    out.extend(p.text for p in c.paragraphs); cells(c.tables)
    cells(d.tables)
    for s in d.sections:
        for hf in (s.header, s.footer): out.extend(p.text for p in hf.paragraphs)
    return '\n'.join(out)
src, spec = sys.argv[1], sys.argv[2]
t = textes(docx.Document(src))
ops = json.load(open(spec, encoding='utf-8'))
def motif(s):
    m=''
    for ch in s:
        if ch == ' ': m += '[ \u00a0\u202f]'
        elif ch in "'’": m += "['’]"
        else: m += re.escape(ch)
    return m
manque=[]
for o in ops:
    # `brut` : spécification tirée du texte exact du document (proposer-spec.py) — insécables et
    # apostrophes y sont déjà ceux de l'étude ; les « corriger » ici les fausserait.
    if o.get('brut'): continue
    for k in ('r','dans','supprimer','supprimerApres','paragraphe','debut','fin','supprimerLigne'):
        v=o.get(k)
        if not v or v.startswith('${'): continue
        mm=re.search(motif(v), t)
        if mm:
            o[k]=mm.group(0)
            # Le document met une espace insécable devant « : » et « ; » et dans les guillemets :
            # le texte de remplacement la garde, sinon Word peut couper la ligne avant le signe.
            if ' ' in mm.group(0):
                for cle in ('p','texte'):
                    if o.get(cle):
                        o[cle]=o[cle].replace(' :',' :').replace(' ;',' ;').replace('« ','« ').replace(' »',' »')
        elif k!='r' or o.get('n',1)!=0: manque.append(f'{k}: {v}')
# Segments : la différence mot à mot entre la cible et son remplacement. Le moteur Word ne
# remplace que ces morceaux, du dernier au premier — chaque balise prend la mise en forme exacte
# de la valeur qu'elle remplace (un nom en gras au milieu d'une phrase ordinaire reste seul en gras).
import difflib
def jetons(x): return re.findall(r'\$\{[^}]*\}|\w+|\W', x)
for o in ops:
    if o.get('r') and 'p' in o:
        a_, b_ = jetons(o['r']), jetons(o['p'])
        segs=[]; pos=[0]
        for t in a_: pos.append(pos[-1]+len(t))
        for tag,i1,i2,j1,j2 in difflib.SequenceMatcher(None,a_,b_,autojunk=False).get_opcodes():
            if tag!='equal': segs.append([pos[i1], pos[i2]-pos[i1], ''.join(b_[j1:j2])])
        assert ''.join(a_)==o['r']
        o['segments']=segs
json.dump(ops, open(spec.replace('.json','.exact.json'),'w',encoding='utf-8'), ensure_ascii=False)
print('\n'.join('INTROUVABLE '+m for m in manque) or 'toutes les cibles trouvées')
