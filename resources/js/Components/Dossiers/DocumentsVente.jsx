import { useState } from 'react';
import { router } from '@inertiajs/react';
import { AlertTriangle, FilePlus } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { notifyValidationError } from '@/lib/toast';

const ETATS = {
    present: 'Au dossier',
    a_produire: 'À produire',
    inactif: 'Modèle inactif',
    sans_modele: 'Aucun modèle',
};

/**
 * Les documents d'une vente, choisis dossier par dossier (module Vente, lot 2).
 *
 * Le serveur décide de tout — présélection, règle affichée, documents ouverts à cette étape
 * (`App\Support\DocumentsVente`). Cet écran ne porte aucune règle.
 */
export default function DocumentsVente({ dossier, reference, can }) {
    const [envoi, setEnvoi] = useState(false);
    const vente = dossier.documentsVente;
    if (!vente) return null;

    const envoyer = (methode, url, donnees) => {
        setEnvoi(true);
        router[methode](url, donnees, {
            preserveScroll: true,
            preserveState: true,
            onError: notifyValidationError,
            onFinish: () => setEnvoi(false),
        });
    };

    return (
        <div className="mx-5 mt-1 mb-4 rounded-lg border border-slate-200 p-4">
            <p className="text-sm font-medium text-slate-700">Documents de cette vente</p>
            <p className="mt-0.5 text-xs text-slate-500">
                Présélectionnés d'après le questionnaire. Décocher un document ne supprime pas celui qui est déjà au dossier.
            </p>

            {vente.avertissements.map((texte) => (
                <p key={texte} className="mt-2 flex items-start gap-1.5 text-xs text-warning-text">
                    <AlertTriangle className="mt-0.5 h-3 w-3 shrink-0" /> {texte}
                </p>
            ))}

            <ul className="mt-3 divide-y divide-slate-100">
                {vente.documents.map((d) => (
                    <li key={d.type}>
                        <label className="flex cursor-pointer items-center gap-3 py-1.5 text-sm">
                            <input
                                type="checkbox"
                                checked={d.coche}
                                disabled={envoi || !d.modifiable}
                                onChange={(e) => envoyer('patch', `/dossiers/${reference}/documents-choisis`, { type: d.type, coche: e.target.checked })}
                                className="h-4 w-4 shrink-0 rounded border-slate-300"
                            />
                            <span className="min-w-0 flex-1">
                                <span className="text-slate-800">{d.label}</span>
                                <span className="block text-xs text-slate-400">
                                    {d.regle}
                                    {d.coche !== d.preselectionne && ' · choix de l\'étude'}
                                </span>
                            </span>
                            {(d.coche || d.etat === 'present') && (
                                <span className={`shrink-0 text-xs ${d.etat === 'inactif' || d.etat === 'sans_modele' ? 'text-warning-text' : 'text-slate-500'}`}>
                                    {ETATS[d.etat]}
                                </span>
                            )}
                        </label>
                    </li>
                ))}
            </ul>

            {can?.produireQuittance && vente.quittances.length > 0 && (
                <div className="mt-3 border-t border-slate-100 pt-3">
                    <p className="text-xs text-slate-500">Quittances : une par versement, à tout moment.</p>
                    <div className="mt-2 flex flex-wrap gap-2">
                        {vente.quittances.map((q) => (
                            <Button
                                key={q.id}
                                size="sm"
                                variant="outline"
                                className="h-auto min-h-8 gap-1 whitespace-normal py-1 text-left"
                                disabled={envoi}
                                onClick={() => envoyer('post', `/dossiers/${reference}/quittances`, { modele_acte_id: q.id })}
                            >
                                <FilePlus className="h-3.5 w-3.5 shrink-0" />
                                {q.nom}
                            </Button>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}
