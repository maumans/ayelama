// Passe le contrôle du kit sur les gabarits EN SERVICE : ils sont justes, il ne doit rien refuser.
//   node tools/kit-balisage/essai-controle.mjs <dico.json> <Type> <fichier.docx> [<Type> <fichier>…] [--detail]
import fs from 'node:fs';
const module_ = { exports: {} };
new Function('module', fs.readFileSync(new URL('./controle.js', import.meta.url), 'utf8'))(module_);
const { lireDocx, controler } = module_.exports;
const detail = process.argv.includes('--detail');
const [dico, ...reste] = process.argv.slice(2).filter(a => a !== '--detail');
const d = JSON.parse(fs.readFileSync(dico, 'utf8'));
let refus = 0;
for (let i = 0; i < reste.length; i += 2) {
    const o = fs.readFileSync(reste[i + 1]);
    const r = controler(await lireDocx(o.buffer.slice(o.byteOffset, o.byteOffset + o.length)), reste[i], d);
    refus += r.erreurs.length;
    console.log(`${r.erreurs.length ? 'REFUS' : 'ok   '} ${reste[i]} · ${reste[i + 1].split(/[\\/]/).pop()} · ${r.balises.length} balises · ${r.relire.length} à relire · ${r.manques.length} manques`);
    for (const e of r.erreurs) console.log('   ✗', e.message, '|', e.ou);
    if (detail) for (const e of r.relire) console.log('   ?', e.message, '|', e.ou);
}
process.exitCode = refus ? 1 : 0;
