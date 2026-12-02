import { forwardRef, useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { motion } from 'framer-motion';
import { FileText, Download, X, Maximize2 } from 'lucide-react';
import DocumentPreviewModal, { PreviewBody } from '@/Components/documents/DocumentPreviewModal';

// Panneau d'aperçu affiché directement dans la page (sous la liste de documents
// concernée), plutôt qu'en overlay plein écran — voir DocumentPreviewModal.jsx
// pour la logique de rendu par type de fichier (PDF/DOCX/Excel), partagée via
// le composant PreviewBody.
const DocumentInlinePreview = forwardRef(function DocumentInlinePreview(
    { doc, onClose, previewUrl: previewUrlProp, downloadUrl: downloadUrlProp },
    ref
) {
    const previewUrl  = previewUrlProp  ?? `/documents/${doc?.id}/preview`;
    const downloadUrl = downloadUrlProp ?? `/documents/${doc?.id}/download`;

    /*
     * Aperçu agrandi, par-dessus la page entière.
     *
     * Le panneau en ligne tient dans la colonne de la liste : c'est ce qui lui permet de rester
     * **sous la ligne** du document qu'il montre (voir ApercuSousLigne). Mais 70 % de la hauteur
     * dans une colonne étroite ne suffit pas à relire un acte — l'étude l'a signalé le
     * 2026-12-02. Le plein écran existait déjà (DocumentPreviewModal, utilisé par les courriers) :
     * il manquait seulement le geste pour y passer.
     *
     * Porté **ici** et non dans les six écrans appelants : ApercuSousLigne, la carte d'accord
     * client, l'onglet Clôture, les pièces de formalité et les deux listes de la fiche dossier
     * en héritent sans une ligne de plus — et ne peuvent pas diverger.
     */
    const [plein, setPlein] = useState(false);

    useEffect(() => {
        // Échap referme d'abord le plein écran, qui a son propre gestionnaire : fermer les deux
        // d'un coup ferait disparaître l'aperçu alors qu'on voulait seulement le réduire.
        const handler = (e) => { if (e.key === 'Escape' && !plein) onClose(); };
        document.addEventListener('keydown', handler);
        return () => document.removeEventListener('keydown', handler);
    }, [onClose, plein]);

    return (
        <motion.div
            ref={ref}
            initial={{ opacity: 0, y: -8 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0, y: -8 }}
            transition={{ duration: 0.2 }}
            className="rounded-xl border border-slate-200 bg-white shadow-sm overflow-hidden"
        >
            {/* Barre supérieure */}
            <div className="flex items-center justify-between px-4 py-2.5 bg-slate-50 border-b border-slate-200">
                <div className="flex items-center gap-2.5 min-w-0">
                    <FileText className="h-4 w-4 text-slate-400 shrink-0" />
                    <span className="text-sm font-medium text-slate-800 truncate">{doc?.nom}</span>
                    {doc?.version && <span className="text-xs text-slate-400 shrink-0">v{doc.version}</span>}
                </div>
                <div className="flex items-center gap-2 shrink-0">
                    <button
                        type="button"
                        onClick={() => setPlein(true)}
                        title="Ouvrir en plein écran"
                        className="flex items-center gap-1.5 text-xs text-slate-500 hover:text-ink border border-slate-200 rounded-md px-2 py-1 transition-colors hover:bg-white"
                    >
                        <Maximize2 className="h-3.5 w-3.5" />
                        Plein écran
                    </button>
                    <a
                        href={downloadUrl}
                        download
                        className="flex items-center gap-1.5 text-xs text-slate-500 hover:text-ink border border-slate-200 rounded-md px-2 py-1 transition-colors hover:bg-white"
                    >
                        <Download className="h-3.5 w-3.5" />
                        Télécharger
                    </a>
                    <button
                        onClick={onClose}
                        title="Fermer l'aperçu"
                        className="h-7 w-7 flex items-center justify-center rounded-md text-slate-400 hover:text-slate-700 hover:bg-white transition-colors"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>
            </div>

            {/* Zone d'aperçu */}
            <div className="h-[70vh] bg-slate-100">
                <PreviewBody doc={doc} previewUrl={previewUrl} downloadUrl={downloadUrl} />
            </div>

            {/* Par portail : le panneau vit dans un conteneur `overflow-hidden` animé, et une
                superposition `fixed` y serait rognée dès qu'un ancêtre porte une transformation. */}
            {plein && createPortal(
                <DocumentPreviewModal
                    doc={doc}
                    previewUrl={previewUrl}
                    downloadUrl={downloadUrl}
                    onClose={() => setPlein(false)}
                />,
                document.body,
            )}
        </motion.div>
    );
});

export default DocumentInlinePreview;
