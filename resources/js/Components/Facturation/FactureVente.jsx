import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { NumberField } from '@/components/ui/number-field';
import { notifyValidationError } from '@/lib/toast';

/** La facture d'une vente (module Vente, lot 6) : données servies par `FacturationVente::pourEcran()`. */

const fmtGNF = (n) => Math.round(Number(n || 0)).toLocaleString('fr-FR');

/** Les lignes que la grille propose sans les compter d'office. */
export function LignesFacultatives({ factureId, lignes }) {
    const [envoi, setEnvoi] = useState(false);
    if (!lignes?.length) return null;

    return (
        <div className="flex flex-wrap items-center gap-2 text-xs text-slate-500">
            Lignes facultatives :
            {lignes.map((l) => (
                <Button
                    key={l.id}
                    variant="outline"
                    size="sm"
                    className="h-7 gap-1 text-xs"
                    disabled={envoi}
                    onClick={() => router.post(`/factures/${factureId}/facultatives/${l.id}`, {}, {
                        preserveScroll: true,
                        onStart: () => setEnvoi(true),
                        onFinish: () => setEnvoi(false),
                        onError: notifyValidationError,
                    })}
                >
                    <Plus className="h-3 w-3" /> {l.libelle}{l.taux ? ` (${l.taux.toLocaleString('fr-FR')} %)` : ''}
                </Button>
            ))}
        </div>
    );
}

/** Rien n'est enregistré ni facturé : le prix d'achat n'est demandé que pour ce calcul. */
export function PlusValueIndicative({ donnees }) {
    const [achat, setAchat] = useState('');
    if (!donnees?.prix) return null;

    const plusValue = Math.max(0, donnees.prix - (parseFloat(achat) || 0));

    return (
        <Card>
            <CardHeader className="pb-3 border-b border-slate-100">
                <CardTitle className="text-base">Taxe sur la plus-value : calcul indicatif</CardTitle>
                <p className="text-xs text-slate-500 mt-0.5">
                    Ni enregistré ni facturé. Taux de {donnees.taux.toLocaleString('fr-FR')} %, réglable dans Paramètres → Barèmes.
                </p>
            </CardHeader>
            <CardContent className="pt-4 flex flex-wrap items-end gap-6 text-sm">
                <div className="space-y-1.5 w-56">
                    <Label htmlFor="pv-achat">Prix d'achat par le vendeur (GNF)</Label>
                    <NumberField id="pv-achat" value={achat} onValueChange={setAchat} placeholder="0" />
                </div>
                {achat !== '' && (
                    <p className="text-slate-600">
                        Plus-value : <strong>{fmtGNF(plusValue)} GNF</strong> · Taxe indicative :{' '}
                        <strong>{fmtGNF(plusValue * donnees.taux / 100)} GNF</strong>
                    </p>
                )}
            </CardContent>
        </Card>
    );
}
