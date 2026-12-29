// Les ornements Wingdings des actes, dans l'aperçu — et seulement dans l'aperçu.
//
// Les actes de l'étude séparent leur en-tête du titre par une frise en Wingdings (le caractère F09D,
// répété). La police n'existe pas partout où l'on ouvre l'application : sans elle, le navigateur
// montre une ligne de carrés vides. On a d'abord masqué ces caractères (2026-12-02) ; l'étude veut
// les voir (2026-12-29). On écrit donc à la place le caractère Unicode de même dessin. Taille et
// couleur viennent de l'élément, qu'on ne touche pas. Le .docx et le PDF ne sont pas modifiés.

const POLICES = /wingdings|webdings/i;

// Des polices qui portent les « Ornamental Dingbats » : Windows, puis Linux et Android.
const POLICE_ORNEMENTS = '"Segoe UI Symbol", "Noto Sans Symbols 2", "Noto Sans Symbols2", "Symbola", sans-serif';

/**
 * Wingdings → Unicode, par code sur un octet. Relevé des modèles le 2026-12-29 : 0x9D (la frise) et
 * 0x20 seulement. Le reste couvre les puces et cases courantes d'un acte déposé à la main.
 */
export const WINGDINGS = {
    0x20: ' ',
    0x6c: '●', 0x6e: '■', 0x6f: '□', 0x71: '❑', 0x76: '❖',
    0x96: '\u{1F662}', 0x97: '\u{1F660}', 0x98: '\u{1F661}', 0x99: '\u{1F663}',
    0x9a: '\u{1F65E}', 0x9b: '\u{1F65C}', 0x9c: '\u{1F65D}', 0x9d: '\u{1F65F}',
    0x9e: '·', 0x9f: '•', 0xa7: '▪', 0xa8: '◻', 0xd8: '➢',
    0xfb: '✖', 0xfc: '✔', 0xfd: '☒', 0xfe: '☑',
};

const premierePolice = (famille) => famille.split(',')[0] ?? '';

/**
 * Traduit un texte composé dans `famille`. Rend `null` si aucun caractère n'est un ornement.
 *
 * Un symbole Word s'écrit F0xx. Un caractère ordinaire n'est un ornement que si Wingdings est la
 * **première** police : `docx-preview` ajoute à la liste la police est-asiatique, et des tirets en
 * Arial la portent (« Arial, Wingdings »). Les masquer effaçait du vrai texte.
 *
 * `inconnu` : un caractère sans équivalent déclaré. L'appelant le masque, plutôt que de montrer un
 * dessin faux.
 */
export function traduireOrnements(texte, famille) {
    if (!POLICES.test(famille)) return null;
    const enTete = POLICES.test(premierePolice(famille));
    const table = /webdings/i.test(famille) && !/wingdings/i.test(famille) ? {} : WINGDINGS;
    let change = false;
    let inconnu = false;

    const traduit = [...texte].map((c) => {
        const code = c.codePointAt(0);
        const symbole = code >= 0xf020 && code <= 0xf0ff;
        if (!symbole && !(enTete && code > 0x20 && code <= 0xff)) return c;
        change = true;
        const equivalent = table[code & 0xff];
        if (equivalent === undefined) inconnu = true;
        return equivalent ?? c;
    }).join('');

    return change ? { texte: traduit, inconnu } : null;
}

/**
 * Les puces de liste (✔, ➢, ❖ des statuts et des insertions) ne sont pas du texte : `docx-preview`
 * les écrit dans une feuille de style, en `content` d'un `::before`.
 */
function afficherPuces(racine) {
    for (const feuille of racine.querySelectorAll('style')) {
        for (const regle of feuille.sheet?.cssRules ?? []) {
            const contenu = regle.style?.content;
            // Guillemets et « \\9 » du CSS ne sont pas des ornements : seuls les symboles F0xx le sont.
            if (!contenu || !/[\uf020-\uf0ff]/.test(contenu)) continue;
            const resultat = traduireOrnements(contenu, `Arial, ${regle.style.fontFamily}`);
            if (!resultat || resultat.inconnu) continue;
            regle.style.content = resultat.texte;
            regle.style.fontFamily = POLICE_ORNEMENTS;
            regle.style.lineHeight = '1';
        }
    }
}

/** Applique `traduireOrnements()` à tout ce qui est rendu sous `racine` : textes et puces. */
export function afficherOrnements(racine) {
    if (!racine) return;
    afficherPuces(racine);

    const parcours = document.createTreeWalker(racine, NodeFilter.SHOW_TEXT);
    const textes = [];
    while (parcours.nextNode()) textes.push(parcours.currentNode);

    for (const noeud of textes) {
        const el = noeud.parentElement;
        if (!el || el.tagName === 'STYLE') continue;
        const resultat = traduireOrnements(noeud.data, el.style.fontFamily || window.getComputedStyle(el).fontFamily || '');
        if (!resultat) continue;

        if (resultat.inconnu) {
            el.style.visibility = 'hidden';
            console.warn('Ornement sans équivalent dans l’aperçu :', noeud.data);
            continue;
        }
        noeud.data = resultat.texte;
        el.style.fontFamily = POLICE_ORNEMENTS;
        // Ces polices réservent plus de hauteur que Wingdings : sans cela, la ligne grandit de 5 px.
        el.style.lineHeight = '1';
    }
}
