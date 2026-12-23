import React, { useState } from 'react';
import { router } from '@inertiajs/react';
import { Ban } from 'lucide-react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

/**
 * Déclarer qu'un dossier n'a pas abouti (décision #199). Les motifs viennent du serveur
 * (`MotifNonAbouti::options()`) : cet écran n'en recopie aucun.
 */
export function ModalNonAbouti({ open, onClose, dossier, motifs }) {
    const [motif, setMotif] = useState('');
    const [precision, setPrecision] = useState('');
    const [erreurs, setErreurs] = useState({});
    const [envoi, setEnvoi] = useState(false);

    const fermer = () => {
        if (envoi) return;
        setMotif(''); setPrecision(''); setErreurs({});
        onClose();
    };

    const valider = () => {
        setEnvoi(true);
        router.post(`/dossiers/${dossier.reference}/non-abouti`, { motif, precision }, {
            preserveScroll: true,
            onError: setErreurs,
            onSuccess: () => { setMotif(''); setPrecision(''); setErreurs({}); onClose(); },
            onFinish: () => setEnvoi(false),
        });
    };

    const demarchesEngagees = dossier.etape?.value === 'formalites';
    const erreur = erreurs.motif || erreurs.precision || erreurs.etape;

    return (
        <Dialog open={open} onOpenChange={(o) => !o && fermer()}>
            <DialogContent className="max-w-md">
                <DialogHeader>
                    <DialogTitle>Ce dossier n'a pas abouti</DialogTitle>
                    <DialogDescription>
                        Il quitte les dossiers en cours et ne se modifie plus. Rien n'est supprimé, la
                        facturation reste ouverte, et vous pourrez le rouvrir.
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    {demarchesEngagees && (
                        <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800">
                            Ce dossier est aux Formalités : des démarches ont pu être déposées auprès des
                            organismes. Les arrêter reste à faire hors de l'application.
                        </p>
                    )}

                    <fieldset className="space-y-1.5">
                        <legend className="mb-1.5 text-sm font-medium text-slate-700">Pourquoi ?</legend>
                        {(motifs ?? []).map((m) => (
                            <label
                                key={m.valeur}
                                className={cn(
                                    'flex cursor-pointer items-center gap-2.5 rounded-md border px-3 py-2 text-sm transition-colors',
                                    motif === m.valeur ? 'border-seal bg-seal/5 text-ink' : 'border-slate-200 text-slate-600 hover:border-slate-300',
                                )}
                            >
                                <input
                                    type="radio" name="motif" value={m.valeur}
                                    checked={motif === m.valeur}
                                    onChange={() => { setMotif(m.valeur); setErreurs({}); }}
                                    className="h-4 w-4 border-slate-300 text-seal"
                                />
                                {m.label}
                            </label>
                        ))}
                    </fieldset>

                    <div className="space-y-1.5">
                        <Label htmlFor="non-abouti-precision">
                            Précision{motif === 'autre' ? '' : ' (facultatif)'}
                        </Label>
                        <textarea
                            id="non-abouti-precision" rows={3} maxLength={1000}
                            value={precision} onChange={(e) => setPrecision(e.target.value)}
                            className="w-full rounded-md border border-slate-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-seal/30"
                        />
                    </div>

                    {erreur && <p className="text-xs text-danger" role="alert">{erreur}</p>}
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={fermer} disabled={envoi}>Annuler</Button>
                    <Button
                        variant="destructive" className="gap-1.5" onClick={valider}
                        disabled={envoi || !motif || (motif === 'autre' && !precision.trim())}
                    >
                        <Ban className="h-4 w-4" />
                        {envoi ? 'Enregistrement…' : 'Déclarer non abouti'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
