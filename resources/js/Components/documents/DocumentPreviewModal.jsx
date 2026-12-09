import { useEffect, useRef, useState } from 'react';
import { FileText, Download, X, Loader2 } from 'lucide-react';
import { cn } from '@/lib/utils';

const PDF_EXTS   = ['pdf'];
const DOCX_EXTS  = ['docx'];
const EXCEL_EXTS = ['xlsx', 'xls'];
const IMAGE_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

function getExt(chemin) {
    if (!chemin) return '';
    return chemin.split('.').pop()?.toLowerCase() ?? '';
}

function classifyPreview(chemin) {
    const ext = getExt(chemin);
    if (PDF_EXTS.includes(ext))   return 'pdf';
    if (DOCX_EXTS.includes(ext))  return 'docx';
    if (EXCEL_EXTS.includes(ext)) return 'excel';
    if (IMAGE_EXTS.includes(ext)) return 'image';
    return 'unsupported';
}

function LoadingState() {
    return (
        <div className="flex flex-col items-center justify-center h-full gap-3 text-white">
            <Loader2 className="h-8 w-8 animate-spin text-slate-400" />
            <p className="text-sm text-slate-300">Chargement de l'aperçu…</p>
        </div>
    );
}

function UnavailableState({ downloadUrl, message }) {
    return (
        <div className="flex flex-col items-center justify-center h-full gap-4 text-white">
            <FileText className="h-16 w-16 text-slate-500" />
            <p className="text-sm text-slate-300 text-center max-w-sm px-4">
                {message ?? "L'aperçu n'est pas disponible pour ce format."}
            </p>
            <a
                href={downloadUrl}
                download
                className="flex items-center gap-2 text-sm bg-seal text-white px-4 py-2 rounded-md hover:bg-seal/90 transition-colors"
            >
                <Download className="h-4 w-4" />
                Télécharger le fichier
            </a>
        </div>
    );
}

/**
 * Neutralise les **dingbats** dans l'aperçu — et seulement dans l'aperçu.
 *
 * Les actes de l'étude séparent leur en-tête du titre par une frise en **Wingdings** (le
 * caractère ``, répété) : elle est dans `STATUTS.doc` et `DNSV.docx` tels que l'étude les
 * a remis, et les gabarits la reproduisent à l'identique — vérifié caractère par caractère le
 * 2026-12-02.
 *
 * Mais Wingdings n'existe pas dans un navigateur. `docx-preview` rend alors ces caractères par
 * le glyphe « manquant » : une ligne de **carrés vides et de tirets**, qui a tout l'air d'un
 * défaut du document. L'étude l'a signalée comme telle, en demandant de la retirer de ses actes
 * — alors que le fichier téléchargé, lui, est juste : ouvert dans Word, la frise s'affiche.
 *
 * **Depuis le 2026-12-09 ce masquage n'est qu'un dernier recours** : le serveur sert
 * normalement l'acte converti en PDF, où la frise s'affiche. Masquer la rendait invisible,
 * alors que l'étude veut la **voir** — c'est son papier à en-tête. Ce qui suit ne s'applique
 * donc plus qu'aux serveurs sans convertisseur.
 *
 * On masque alors les runs concernés **à l'écran uniquement**. `visibility: hidden` et non
 * `display: none` : la hauteur de la ligne est conservée, l'aperçu garde la mise en page du
 * document. Le `.docx` téléchargé et le PDF ne sont pas touchés.
 *
 * Restreint à Wingdings et Webdings, purement décoratifs. `Symbol`, lui, porte du contenu réel
 * (lettres grecques, opérateurs) et n'est pas masqué.
 */
const POLICES_DECORATIVES = /wingdings|webdings/i;

function masquerDingbats(racine) {
    if (!racine) return;

    for (const el of racine.querySelectorAll('*')) {
        const police = el.style?.fontFamily || window.getComputedStyle(el).fontFamily || '';
        if (POLICES_DECORATIVES.test(police)) {
            el.style.visibility = 'hidden';
        }
    }
}

function DocxPreview({ downloadUrl, previewUrl, nom }) {
    const containerRef = useRef(null);
    const [status, setStatus] = useState('loading'); // loading | ready | error
    const [pdfUrl, setPdfUrl] = useState(null);

    useEffect(() => {
        let cancelled = false;
        setStatus('loading');

        (async () => {
            try {
                const [{ renderAsync }, res] = await Promise.all([
                    import('docx-preview'),
                    fetch(previewUrl, { credentials: 'same-origin' }),
                ]);
                if (!res.ok) throw new Error(`HTTP ${res.status}`);

                /*
                 * ⚠️ **Le serveur décide, l'écran s'adapte.**
                 *
                 * Un acte bureautique arrive converti en PDF quand le serveur sait le faire :
                 * c'est le seul moyen d'afficher la frise des statuts et de la DNSV, en
                 * Wingdings, qu'aucun navigateur ne sait dessiner. On le reconnaît au type de
                 * la réponse — aucun drapeau à tenir d'accord entre les quatre endroits où un
                 * document est sérialisé.
                 *
                 * Sans convertisseur, la réponse reste le `.docx` et la suite s'exécute comme
                 * avant : le repli est automatique, jamais un écran vide.
                 */
                if ((res.headers.get('content-type') || '').includes('application/pdf')) {
                    const blob = await res.blob();
                    if (cancelled) return;
                    setPdfUrl(URL.createObjectURL(blob));
                    setStatus('ready');

                    return;
                }

                const buffer = await res.arrayBuffer();
                if (cancelled || !containerRef.current) return;
                containerRef.current.innerHTML = '';
                await renderAsync(buffer, containerRef.current, undefined, {
                    inWrapper: true,
                    ignoreWidth: false,
                    breakPages: true,
                });
                masquerDingbats(containerRef.current);
                if (!cancelled) setStatus('ready');
            } catch (err) {
                console.error('Aperçu DOCX impossible :', err);
                if (!cancelled) setStatus('error');
            }
        })();

        return () => { cancelled = true; };
    }, [previewUrl]);

    // L'URL d'un blob vit jusqu'à ce qu'on la révoque : sans ceci, ouvrir dix aperçus retient
    // dix PDF en mémoire pour toute la durée de la page.
    useEffect(() => () => { if (pdfUrl) URL.revokeObjectURL(pdfUrl); }, [pdfUrl]);

    if (status === 'error') {
        return <UnavailableState downloadUrl={downloadUrl} message="Impossible d'afficher l'aperçu (fichier corrompu ou invalide)." />;
    }

    if (pdfUrl) {
        return <iframe src={pdfUrl} className="w-full h-full border-0" title={nom} />;
    }

    return (
        <div className="h-full overflow-auto bg-slate-100">
            {status === 'loading' && <LoadingState />}
            <div ref={containerRef} className={cn('mx-auto py-4', status !== 'ready' && 'hidden')} />
        </div>
    );
}

function ExcelPreview({ downloadUrl, previewUrl }) {
    const [status, setStatus] = useState('loading');
    const [sheets, setSheets] = useState([]);
    const [activeSheet, setActiveSheet] = useState(0);

    useEffect(() => {
        let cancelled = false;
        setStatus('loading');
        setSheets([]);
        setActiveSheet(0);

        (async () => {
            try {
                const [XLSX, res] = await Promise.all([
                    import('xlsx'),
                    fetch(previewUrl, { credentials: 'same-origin' }),
                ]);
                if (!res.ok) throw new Error(`HTTP ${res.status}`);
                const buffer = await res.arrayBuffer();
                if (cancelled) return;
                const workbook = XLSX.read(buffer, { type: 'array' });
                const parsed = workbook.SheetNames.map((name) => ({
                    name,
                    rows: XLSX.utils.sheet_to_json(workbook.Sheets[name], {
                        header: 1, defval: '', blankrows: false,
                    }).slice(0, 2000),
                }));
                if (cancelled) return;
                if (parsed.length === 0) throw new Error('Classeur vide');
                setSheets(parsed);
                setStatus('ready');
            } catch (err) {
                console.error('Aperçu Excel impossible :', err);
                if (!cancelled) setStatus('error');
            }
        })();

        return () => { cancelled = true; };
    }, [previewUrl]);

    if (status === 'loading') return <LoadingState />;
    if (status === 'error') {
        return <UnavailableState downloadUrl={downloadUrl} message="Impossible d'afficher l'aperçu (fichier corrompu ou invalide)." />;
    }

    const sheet = sheets[activeSheet];

    return (
        <div className="h-full flex flex-col bg-white">
            {sheets.length > 1 && (
                <div className="flex gap-1 px-3 pt-2 border-b border-slate-200 overflow-x-auto shrink-0">
                    {sheets.map((s, i) => (
                        <button
                            key={s.name}
                            type="button"
                            onClick={() => setActiveSheet(i)}
                            className={cn(
                                'px-3 py-1.5 text-xs font-medium rounded-t-md border-b-2 shrink-0',
                                i === activeSheet
                                    ? 'border-seal text-seal'
                                    : 'border-transparent text-slate-500 hover:text-slate-700'
                            )}
                        >
                            {s.name}
                        </button>
                    ))}
                </div>
            )}
            <div className="flex-1 overflow-auto p-3">
                <table className="text-xs border-collapse">
                    <tbody>
                        {sheet.rows.map((row, r) => (
                            <tr key={r}>
                                {row.map((cell, c) => (
                                    <td key={c} className="border border-slate-200 px-2 py-1 whitespace-nowrap">
                                        {cell === null || cell === undefined ? '' : String(cell)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

// Zone d'aperçu réutilisable (dispatch par type de fichier) — partagée entre le
// modal plein écran ci-dessous et le panneau inline (DocumentInlinePreview.jsx),
// pour ne jamais dupliquer la logique d'import dynamique docx-preview/xlsx.
export function PreviewBody({ doc, previewUrl, downloadUrl }) {
    const kind = classifyPreview(doc?.chemin_fichier);
    return (
        <>
            {kind === 'pdf' && (
                <iframe src={previewUrl} className="w-full h-full border-0" title={doc?.nom} />
            )}
            {kind === 'image' && (
                <div className="flex items-center justify-center w-full h-full bg-slate-900/50 p-4">
                    <img src={previewUrl} alt={doc?.nom} className="max-w-full max-h-full object-contain rounded shadow-lg" />
                </div>
            )}
            {kind === 'docx' && <DocxPreview key={doc.id} downloadUrl={downloadUrl} previewUrl={previewUrl} nom={doc?.nom} />}
            {kind === 'excel' && <ExcelPreview key={doc.id} downloadUrl={downloadUrl} previewUrl={previewUrl} />}
            {kind === 'unsupported' && <UnavailableState downloadUrl={downloadUrl} />}
        </>
    );
}

export default function DocumentPreviewModal({ doc, onClose, previewUrl: previewUrlProp, downloadUrl: downloadUrlProp }) {
    const previewUrl  = previewUrlProp  ?? `/documents/${doc?.id}/preview`;
    const downloadUrl = downloadUrlProp ?? `/documents/${doc?.id}/download`;

    useEffect(() => {
        const handler = (e) => { if (e.key === 'Escape') onClose(); };
        document.addEventListener('keydown', handler);
        return () => document.removeEventListener('keydown', handler);
    }, [onClose]);

    return (
        <div className="fixed inset-0 z-50 flex flex-col bg-black/70 backdrop-blur-sm" onClick={onClose}>
            {/* Barre supérieure */}
            <div
                className="flex items-center justify-between px-4 py-2 bg-ink text-white shrink-0"
                onClick={e => e.stopPropagation()}
            >
                <div className="flex items-center gap-3 min-w-0">
                    <FileText className="h-4 w-4 text-slate-300 shrink-0" />
                    <span className="text-sm font-medium truncate">{doc?.nom}</span>
                    {doc?.version && <span className="text-xs text-slate-400 shrink-0">v{doc.version}</span>}
                </div>
                <div className="flex items-center gap-2 shrink-0">
                    <a
                        href={downloadUrl}
                        download
                        className="flex items-center gap-1.5 text-xs text-slate-300 hover:text-white border border-slate-600 rounded px-2 py-1 transition-colors"
                        onClick={e => e.stopPropagation()}
                    >
                        <Download className="h-3.5 w-3.5" />
                        Télécharger
                    </a>
                    <button
                        onClick={onClose}
                        className="h-7 w-7 flex items-center justify-center rounded hover:bg-white/10 transition-colors"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>
            </div>

            {/* Zone d'aperçu */}
            <div className="flex-1 min-h-0 overflow-hidden" onClick={e => e.stopPropagation()}>
                <PreviewBody doc={doc} previewUrl={previewUrl} downloadUrl={downloadUrl} />
            </div>
        </div>
    );
}
