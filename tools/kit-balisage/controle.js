// Contrôle d'un .docx balisé, SANS l'application : ce fichier est copié tel quel dans
// `docs/kit-balisage/VERIFICATEUR.html`, et exécuté par Node dans `essai-controle.mjs`.
// Il ne parle donc ni au serveur, ni au disque.
//
// Il va plus loin que tools/verifier-balises.php, qui valide une balise dès qu'UN questionnaire la
// connaît : ici, elle doit l'être pour le type d'acte choisi, et les blocs doivent être utilisables
// par `cloneBlock()` / `cloneRow()` (marqueur seul dans son paragraphe, une seule ligne de tableau).

async function lireDocx(tampon) {
    const v = new DataView(tampon), o = new Uint8Array(tampon);
    if (o[0] === 0xD0 && o[1] === 0xCF) throw new Error("C'est un ancien fichier .doc. Ouvrez-le dans Word, puis « Enregistrer sous » → Document Word (.docx).");
    let fin = o.length - 22;
    while (fin >= 0 && v.getUint32(fin, true) !== 0x06054b50) fin--;
    if (fin < 0) throw new Error("Ce fichier n'est pas un document Word .docx lisible.");
    const n = v.getUint16(fin + 10, true); let p = v.getUint32(fin + 16, true);
    const parties = [];
    for (let i = 0; i < n; i++) {
        const methode = v.getUint16(p + 10, true), taille = v.getUint32(p + 20, true);
        const ln = v.getUint16(p + 28, true), le = v.getUint16(p + 30, true), lc = v.getUint16(p + 32, true), local = v.getUint32(p + 42, true);
        const nom = new TextDecoder().decode(o.subarray(p + 46, p + 46 + ln));
        if (/^word\/(document|header\d*|footer\d*|footnotes|comments)\.xml$/.test(nom)) {
            const debut = local + 30 + v.getUint16(local + 26, true) + v.getUint16(local + 28, true);
            const brut = o.subarray(debut, debut + taille);
            const xml = methode === 0 ? new TextDecoder().decode(brut)
                : await new Response(new Blob([brut]).stream().pipeThrough(new DecompressionStream('deflate-raw'))).text();
            parties.push({ nom, xml });
        }
        p += 46 + ln + le + lc;
    }
    if (!parties.some(x => x.nom === 'word/document.xml')) throw new Error("Ce fichier n'est pas un document Word .docx lisible.");
    return parties;
}

const decoder = (t) => t.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&apos;/g, "'")
    .replace(/&#x([0-9a-f]+);/gi, (_, h) => String.fromCodePoint(parseInt(h, 16))).replace(/&#(\d+);/g, (_, d) => String.fromCodePoint(+d)).replace(/&amp;/g, '&');

/** Les paragraphes d'une partie, avec leur ligne de tableau. Un paragraphe peut en contenir un autre (zone de texte). */
function paragraphes(xml) {
    const sortie = [], pile = [], lignes = []; let rang = 0, dansT = false, ignore = 0;
    for (const m of xml.matchAll(/<(\/?)([\w:]+)([^>]*?)(\/?)>|([^<]+)/g)) {
        const [, ferme, nom, , seul, texte] = m;
        if (nom === 'mc:Fallback') { if (!seul) ignore += ferme ? -1 : 1; continue; }
        if (ignore) continue;
        if (texte !== undefined) { if (dansT && pile.length) pile[pile.length - 1].texte += decoder(texte); continue; }
        if (nom === 'w:tr' && !seul) { ferme ? lignes.pop() : lignes.push(++rang); }
        else if (nom === 'w:p') { if (ferme) pile.pop(); else { const p = { texte: '', ligne: lignes[lignes.length - 1] ?? null }; sortie.push(p); if (!seul) pile.push(p); } }
        else if (nom === 'w:t') dansT = !ferme && !seul;
        else if ((nom === 'w:tab' || nom === 'w:br') && pile.length) pile[pile.length - 1].texte += ' ';
    }
    return sortie;
}

function distance(a, b) {
    let l = Array.from({ length: b.length + 1 }, (_, i) => i);
    for (let i = 1; i <= a.length; i++) { const c = [i]; for (let j = 1; j <= b.length; j++) c[j] = Math.min(c[j - 1] + 1, l[j] + 1, l[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1)); l = c; }
    return l[b.length];
}

/** `dico` : { communes: [{b,l,ex,niveau,note,bloc}], types: [{titre, balises}] } */
function controler(parties, titre, dico) {
    const type = dico.types.find(t => t.titre === titre);
    const connues = new Map([...dico.communes, ...type.balises].map(x => [x.b, x]));
    const blocs = new Set(type.balises.filter(x => x.bloc && x.bloc === x.b).map(x => x.b));
    const erreurs = [], relire = [], vues = new Map(), dejaVu = new Set(), manques = [];
    const court = (t) => { const s = t.replace(/\s+/g, ' ').trim(); return s.length > 110 ? s.slice(0, 107) + '…' : s; };
    const poser = (liste, message, ou = '') => { const c = message + ou; if (!dejaVu.has(c)) { dejaVu.add(c); liste.push({ message, ou }); } };

    const suggestion = (b) => {
        const ailleurs = dico.types.filter(t => t.balises.some(x => x.b === b)).map(t => t.titre);
        if (ailleurs.length) return `Elle existe pour : ${ailleurs.join(', ')} — pas pour « ${titre} », où elle resterait vide.`;
        const fin = b.split('.').pop();
        const proches = [...connues.keys()].map(k => [distance(b, k) - (k.split('.').pop() === fin ? 2 : 0), k]).sort((x, y) => x[0] - y[0]).slice(0, 3).filter(x => x[0] <= Math.max(3, b.length / 3)).map(x => '${' + x[1] + '}');
        return proches.length ? `Vouliez-vous dire ${proches.join(' ou ')} ?` : 'Aucune balise proche : cherchez-la dans le dictionnaire.';
    };

    const avecMarqueur = new Set(), lignesParBloc = new Map();
    for (const { nom, xml } of parties) {
        if (nom === 'word/comments.xml') { if (/<w:comment\b/.test(xml)) poser(erreurs, 'Le document contient des commentaires Word. Supprimez-les (onglet Révision).'); continue; }
        if (/<w:(ins|del|moveFrom|moveTo)\b/.test(xml)) poser(erreurs, 'Le suivi des modifications contient des révisions. Révision → Accepter toutes les modifications, puis arrêtez le suivi.');
        if (/MERGEFIELD/.test(xml)) poser(relire, 'Le document contient des champs de publipostage Word (MERGEFIELD). Remplacez-les par du texte ou des balises.');
        const corps = nom === 'word/document.xml', ouverts = [];
        for (const p of paragraphes(xml)) {
            const t = p.texte; if (!t.trim()) continue;
            const ou = court(t);
            for (const m of t.matchAll(/\[\[(.*?)\]\]/g)) manques.push({ message: m[1].trim(), ou });
            const balises = [...t.matchAll(/\$\{([^{}$]*)\}/g)].map(m => m[1]);
            const reste = t.replace(/\$\{[^{}$]*\}/g, '\u0001');
            if (/\$\s*\{|[{}]/.test(reste)) poser(erreurs, 'Balise mal fermée ou mal ouverte : il faut exactement ${nom.de.la.balise}, sur un seul paragraphe.', ou);
            for (const brute of balises) {
                const b = brute.replace(/^\//, ''), ferme = brute.startsWith('/');
                if (b !== b.trim() || /\s/.test(b)) { poser(erreurs, `« \${${brute}} » contient une espace. Écrivez-la sans espace.`, ou); continue; }
                const def = connues.get(b);
                if (!def) { poser(erreurs, `\${${brute}} n'existe pas ici. ${suggestion(b)}`, ou); continue; }
                if (!ferme) vues.set(b, (vues.get(b) ?? 0) + 1);
                if (def.niveau === 'À éviter') poser(relire, `\${${b}} est à éviter. ${def.note}`, ou);
                if (blocs.has(b)) {
                    avecMarqueur.add(b);
                    if (!corps) poser(erreurs, `La liste \${${b}} est dans un en-tête ou un pied de page : elle ne peut pas s'y répéter.`, ou);
                    if (t.trim() !== `\${${brute}}`) poser(erreurs, `\${${brute}} doit être SEULE dans son paragraphe.`, ou);
                    if (!ferme) { if (ouverts.includes(b)) poser(erreurs, `\${${b}} est ouverte deux fois sans avoir été fermée par \${/${b}}.`, ou); ouverts.push(b); }
                    else if (ouverts[ouverts.length - 1] === b) ouverts.pop();
                    else if (ouverts.includes(b)) { poser(erreurs, `\${/${b}} ferme avant \${/${ouverts[ouverts.length - 1]}} : les listes se croisent.`, ou); ouverts.splice(ouverts.indexOf(b), 1); }
                    else poser(erreurs, `\${/${b}} ferme une liste qui n'a pas été ouverte.`, ou);
                } else if (ferme) poser(erreurs, `\${${brute}} : seule une liste se ferme avec « / ».`, ou);
                else if (def.bloc && !ouverts.includes(def.bloc)) {
                    if (p.ligne === null) poser(erreurs, `\${${b}} appartient à la liste « ${def.bloc} » : elle doit être entre \${${def.bloc}} et \${/${def.bloc}}, ou dans une ligne de tableau.`, ou);
                    else { if (!lignesParBloc.has(def.bloc)) lignesParBloc.set(def.bloc, new Map()); lignesParBloc.get(def.bloc).set(nom + p.ligne, ou); }
                }
            }
            // Ce qui ressemble à une donnée réelle restée dans le texte.
            const propre = t.replace(/\$\{[^}]*\}|\[\[.*?\]\]/g, '\u0001');
            const voir = (re, quoi) => { const m = propre.match(re); if (m) poser(relire, `${quoi} : « ${m[0].trim().replace(/\u0001/g, '${…}')} »`, ou); };
            voir(/[\w.+-]+@[\w-]+\.\w+/, 'Adresse e-mail écrite en dur');
            voir(/(?:\+?224[ .]?)?\b6\d{2}([ .]?\d{2}){3}\b/, 'Téléphone écrit en dur');
            voir(/\b[A-Z]{1,3}\d{5,}\b/, 'Numéro de pièce possible');
            voir(/\b[A-Z]{2}[./-][A-Z]{3}[./-]\d{4}[./-][A-Z][./-]?\d{3,}\S*/, 'Numéro RCCM possible');
            voir(/\b\d{1,3}([. \u00A0\u202F]\d{3}){1,}\b/, 'Montant écrit en dur');
            voir(/\b\d{2}\/\d{2}\/\d{4}\b|\b(?:\d{1,2}|1er) (?:janvier|février|mars|avril|mai|juin|juillet|août|septembre|octobre|novembre|décembre) (?:19|20)\d{2}\b/i, 'Date écrite en dur');
            voir(/(?<![.\w])(?:Monsieur|Madame|Mademoiselle|M\.|Mme|Mlle)\s+(?!L[ea]s?\b|Le\b)[A-ZÉÈ][\wÀ-ÿ'-]+/, 'Nom de personne possible');
            voir(/\b(?:Monsieur|Madame|Mademoiselle)\s+\u0001/, 'Civilité écrite en dur devant une balise (employez …civilite_longue)');
            voir(/…{2,}|\.{5,}|_{4,}/, 'Pointillés restants');
        }
        for (const b of ouverts) poser(erreurs, `La liste \${${b}} n'est jamais fermée : il manque \${/${b}}.`);
    }
    for (const [bloc, l] of lignesParBloc) {
        const ou = [...l.values()][0];
        if (avecMarqueur.has(bloc)) poser(erreurs, `La liste « ${bloc} » est employée à la fois avec \${${bloc}} … \${/${bloc}} et dans une ligne de tableau hors de ces marqueurs. Cette ligne resterait vide.`, ou);
        else if (l.size > 1) poser(erreurs, `La liste « ${bloc} » est employée dans ${l.size} lignes de tableau : une seule se répète, les autres resteraient vides.`, ou);
    }
    if (!vues.size) poser(erreurs, "Aucune balise trouvée dans ce document.");
    return { erreurs, relire, manques, balises: [...vues].map(([b, n]) => ({ b, n, l: connues.get(b).l })) };
}
if (typeof module !== 'undefined') module.exports = { lireDocx, controler, paragraphes };
