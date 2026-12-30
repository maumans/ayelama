import { useEffect, useState } from 'react';
import axios from 'axios';
import ChampsVides from '@/Components/ChampsVides';

/**
 * Ce que les actes d'une vente laisseraient en pointillés, **avant** de les générer (lot 4).
 *
 * Le serveur remplit les modèles sans rien enregistrer : la liste est celle des actes eux-mêmes.
 * Un avertissement, pas un blocage. Relue à chaque retour du dossier, donc après une correction.
 */
export default function ChampsManquantsVente({ dossier, reference, onCompleter, onDepot, className = '' }) {
    const [actes, setActes] = useState([]);
    const [echec, setEchec] = useState(false);
    const vente = Boolean(dossier.documentsVente);

    useEffect(() => {
        if (!vente) return undefined;
        const arret = new AbortController();
        axios.get(`/dossiers/${reference}/champs-manquants`, { signal: arret.signal })
            .then(({ data }) => { setActes(data.actes); setEchec(false); })
            .catch((erreur) => { if (!axios.isCancel(erreur)) setEchec(true); });

        return () => arret.abort();
    }, [dossier, reference, vente]);

    const incomplets = actes.filter((a) => a.champs.length > 0);
    if (!vente || (!echec && incomplets.length === 0)) return null;

    return (
        <div className={`rounded-lg border border-amber-200 p-3 ${className}`}>
            <p className="text-xs font-semibold text-warning-text">À compléter avant de générer les actes</p>
            {echec ? (
                <p className="mt-1 text-xs text-slate-500">La liste des champs manquants n'a pas pu être chargée. Rechargez la page.</p>
            ) : (
                <>
                    <p className="mt-0.5 text-xs text-slate-500">Un champ vide s'écrit en pointillés dans l'acte.</p>
                    <ul className="mt-2 space-y-1.5">
                        {incomplets.map((a) => (
                            <li key={a.nom} className="flex flex-wrap items-center gap-2 text-xs text-slate-700">
                                <span>{a.nom}</span>
                                <ChampsVides champs={a.champs} typeActeCode={dossier.typeActe?.code} onCompleter={onCompleter} onDepot={onDepot} />
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </div>
    );
}
