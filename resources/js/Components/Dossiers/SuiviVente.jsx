import { useEffect, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, FilePlus, Pencil, Plus, Trash2 } from 'lucide-react';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NumberField } from '@/components/ui/number-field';
import { DateField } from '@/components/ui/date-field';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { isoDateToFR, frDateToISO } from '@/lib/dates';
import { notifyValidationError } from '@/lib/toast';

/**
 * Le suivi d'une vente (module Vente, lot 5) : prix payé au vendeur, libération des lieux, dépôt à la
 * Conservation foncière, rappels. Le serveur calcule tout (`SuiviPrixVente`, `AlertesVente`).
 */

const fmtGNF = (n) => Number(n || 0).toLocaleString('fr-FR');
const aujourdhui = () => new Date().toLocaleDateString('fr-CA'); // AAAA-MM-JJ, à l'heure locale
const SELECT = 'w-full text-sm rounded-lg border border-slate-200 px-3 py-2 bg-white focus:outline-none focus:ring-2 focus:ring-seal';

export function AlertesVente({ alertes }) {
    if (!alertes?.length) return null;

    return (
        <ul className="space-y-1.5" aria-label="Rappels de la vente">
            {alertes.map((a) => (
                <li key={a.cle} className="flex items-start gap-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                    <AlertTriangle className="h-3.5 w-3.5 shrink-0 mt-0.5" />
                    {a.texte}
                </li>
            ))}
        </ul>
    );
}

function Montant({ label, valeur }) {
    return (
        <div className="rounded-lg border border-slate-200 bg-white px-3 py-2.5">
            <div className="text-[10px] uppercase tracking-wide text-slate-500">{label}</div>
            <div className="font-ref text-base font-semibold tabular-nums text-ink">
                {valeur === null ? '—' : `${fmtGNF(valeur)} GNF`}
            </div>
        </div>
    );
}

function ModalVersementPrix({ open, onClose, reference, suivi, versement }) {
    const moyens = usePage().props.referentiels?.moyensPaiement ?? [];
    const [form, setForm] = useState({});
    const [envoi, setEnvoi] = useState(false);
    // Le refus se lit dans la fenêtre, à côté du champ : un message fugace en bas d'écran se rate.
    const [erreurs, setErreurs] = useState({});

    useEffect(() => {
        if (!open) return;
        setErreurs({});
        // Le prochain versement prévu au questionnaire : l'étude confirme plus souvent qu'elle ne saisit.
        const prevu = suivi.echeancier.find((e) => !e.couvert);
        setForm(versement ? {
            nature: versement.nature,
            montant: String(versement.montant),
            date_versement: versement.date_iso ?? '',
            moyen: versement.moyen ?? '',
            cheque_numero: versement.cheque_numero ?? '',
            banque: versement.banque ?? '',
            beneficiaire: versement.beneficiaire ?? '',
            notes: versement.notes ?? '',
        } : {
            nature: prevu?.nature ?? suivi.natures[0],
            montant: String(Math.min(prevu?.montant ?? suivi.reste ?? 0, suivi.reste ?? Infinity) || ''),
            date_versement: aujourdhui(),
            moyen: '', cheque_numero: '', banque: '',
            beneficiaire: suivi.beneficiaire ?? '',
            notes: '',
        });
    }, [open, versement?.id]);

    const poser = (cle) => (v) => {
        setForm((f) => ({ ...f, [cle]: v }));
        setErreurs((e) => ({ ...e, [cle]: undefined }));
    };
    const saisir = (cle) => (e) => poser(cle)(e.target.value);

    const enregistrer = (e) => {
        e.preventDefault();
        setEnvoi(true);
        const donnees = { ...form, moyen: form.moyen || null };
        const options = { preserveScroll: true, onSuccess: onClose, onError: setErreurs, onFinish: () => setEnvoi(false) };
        versement
            ? router.patch(`/versements-prix/${versement.id}`, donnees, options)
            : router.post(`/dossiers/${reference}/versements-prix`, donnees, options);
    };

    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-w-md">
                <DialogHeader>
                    <DialogTitle>{versement ? 'Corriger le versement' : 'Enregistrer un versement du prix'}</DialogTitle>
                </DialogHeader>
                <form onSubmit={enregistrer} className="space-y-3">
                    {Object.values(erreurs).some(Boolean) && (
                        <div role="alert" className="flex items-start gap-2 rounded-lg border border-red-200 bg-danger-bg px-3 py-2 text-sm text-danger-text">
                            <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                            <div>
                                <p className="font-medium">Versement non enregistré</p>
                                {Object.values(erreurs).filter(Boolean).map((e) => <p key={e}>{e}</p>)}
                            </div>
                        </div>
                    )}
                    <div className="grid grid-cols-2 gap-3">
                        <div className="space-y-1.5">
                            <Label htmlFor="vp-nature">Nature</Label>
                            <select id="vp-nature" value={form.nature ?? ''} onChange={saisir('nature')} className={SELECT}>
                                {suivi.natures.map((n) => <option key={n}>{n}</option>)}
                            </select>
                        </div>
                        <div className="space-y-1.5">
                            <Label>Montant (GNF)</Label>
                            <NumberField value={form.montant ?? ''} onValueChange={poser('montant')} placeholder="0"
                                aria-invalid={!!erreurs.montant} className={erreurs.montant ? 'border-danger' : undefined} />
                        </div>
                        <div className="space-y-1.5">
                            <Label>Date du versement</Label>
                            <DateField value={isoDateToFR(form.date_versement ?? '')} max={aujourdhui()}
                                onValueChange={(v) => poser('date_versement')(frDateToISO(v))} />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="vp-moyen">Moyen de paiement</Label>
                            <select id="vp-moyen" value={form.moyen ?? ''} onChange={saisir('moyen')} className={SELECT}>
                                <option value="">Non précisé</option>
                                {moyens.map((m) => <option key={m.valeur} value={m.valeur}>{m.label}</option>)}
                            </select>
                        </div>
                        {form.moyen === 'cheque' && (
                            <div className="space-y-1.5">
                                <Label htmlFor="vp-cheque">Numéro du chèque</Label>
                                <Input id="vp-cheque" value={form.cheque_numero} onChange={saisir('cheque_numero')} maxLength={60} />
                            </div>
                        )}
                        <div className="space-y-1.5">
                            <Label htmlFor="vp-banque">Banque</Label>
                            <Input id="vp-banque" value={form.banque ?? ''} onChange={saisir('banque')} maxLength={100} />
                        </div>
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="vp-beneficiaire">Bénéficiaire</Label>
                        <Input id="vp-beneficiaire" value={form.beneficiaire ?? ''} onChange={saisir('beneficiaire')} maxLength={255} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="vp-notes">Notes</Label>
                        <Input id="vp-notes" value={form.notes ?? ''} onChange={saisir('notes')} maxLength={1000} />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose} disabled={envoi}>Annuler</Button>
                        <Button type="submit" variant="seal" disabled={envoi || !(Number(form.montant) > 0) || !form.date_versement}>
                            {envoi ? 'Enregistrement…' : 'Enregistrer'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function LiberationCard({ dossier, liberation, peutGerer }) {
    const [date, setDate] = useState(liberation.constatee ?? '');
    const [envoi, setEnvoi] = useState(false);
    useEffect(() => setDate(liberation.constatee ?? ''), [liberation.constatee]);
    if (!liberation.attendue) return null;

    const enregistrer = () => {
        setEnvoi(true);
        router.patch(`/dossiers/${dossier.reference}/liberation`, { liberation_constatee_le: date || null }, {
            preserveScroll: true, preserveState: true, onError: notifyValidationError, onFinish: () => setEnvoi(false),
        });
    };

    return (
        <Card>
            <CardHeader className="pb-3 border-b border-slate-100">
                <CardTitle>Libération des lieux</CardTitle>
                <p className="text-xs text-slate-500 mt-1">
                    Le bien était occupé.{liberation.prevue && ` Libération prévue le ${isoDateToFR(liberation.prevue)}.`}
                </p>
            </CardHeader>
            <CardContent className="pt-4">
                {peutGerer ? (
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="space-y-1.5">
                            <Label>Lieux libérés le</Label>
                            <DateField value={isoDateToFR(date)} max={aujourdhui()} onValueChange={(v) => setDate(frDateToISO(v))} />
                        </div>
                        <Button size="sm" variant="outline" disabled={envoi || date === (liberation.constatee ?? '')} onClick={enregistrer}>
                            Enregistrer
                        </Button>
                    </div>
                ) : (
                    <p className="text-sm text-slate-600">
                        {liberation.constatee ? `Lieux libérés le ${isoDateToFR(liberation.constatee)}.` : 'Pas encore constatée.'}
                    </p>
                )}
            </CardContent>
        </Card>
    );
}

export function PrixVenteTab({ dossier, can }) {
    const suivi = dossier.suiviPrix;
    const peutGerer = !!can?.gererPrixVente;
    const [edition, setEdition] = useState(null); // null fermé · {} ajout · versement
    const [aSupprimer, setASupprimer] = useState(null);
    const [envoi, setEnvoi] = useState(false);

    const produire = (versement, modele) => {
        setEnvoi(true);
        router.post(`/dossiers/${dossier.reference}/quittances`, { modele_acte_id: modele.id, versement_id: versement.id }, {
            preserveScroll: true, preserveState: true, onError: notifyValidationError, onFinish: () => setEnvoi(false),
        });
    };

    return (
        <div className="space-y-5">
            <Card>
                <CardHeader className="pb-3 border-b border-slate-100 flex flex-row items-center justify-between gap-3">
                    <div>
                        <CardTitle>Prix de vente</CardTitle>
                        <p className="text-xs text-slate-500 mt-1">
                            Ce que l'acquéreur paie au vendeur. Sans lien avec la facture de l'étude.
                            {!suivi.obligatoire && " Suivi facultatif : il n'empêche pas d'archiver."}
                        </p>
                    </div>
                    {peutGerer && suivi.reste !== 0 && (
                        <Button size="sm" variant="outline" className="h-8 gap-1 shrink-0" onClick={() => setEdition({})}>
                            <Plus className="h-3.5 w-3.5" /> Ajouter un versement
                        </Button>
                    )}
                </CardHeader>
                <CardContent className="pt-4 space-y-4">
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                        <Montant label="Prix de vente" valeur={suivi.prix} />
                        <Montant label="Versé" valeur={suivi.verse} />
                        <Montant label="Reste à verser" valeur={suivi.reste} />
                    </div>

                    {suivi.echeancier.length > 0 && (
                        <div>
                            <p className="text-xs font-medium text-slate-600">Prévu au questionnaire</p>
                            <ul className="mt-1.5 space-y-1 text-xs text-slate-600">
                                {suivi.echeancier.map((e, i) => (
                                    <li key={i} className="flex items-center gap-1.5">
                                        <CheckCircle2 className={`h-3.5 w-3.5 shrink-0 ${e.couvert ? 'text-green-600' : 'text-slate-300'}`} />
                                        {[e.nature, `${fmtGNF(e.montant)} GNF`, e.date && `avant le ${isoDateToFR(e.date)}`, e.condition, e.couvert ? 'versé' : 'à verser'].filter(Boolean).join(' · ')}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {suivi.versements.length === 0 ? (
                        <p className="text-sm text-slate-500">Aucun versement enregistré.</p>
                    ) : (
                        <ul className="divide-y divide-slate-100 border-t border-slate-100">
                            {suivi.versements.map((v) => (
                                <li key={v.id} className="py-3">
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="min-w-0">
                                            <div className="text-sm text-slate-800">
                                                {v.nature} · <span className="font-ref tabular-nums">{fmtGNF(v.montant)} GNF</span> · {v.date}
                                            </div>
                                            <div className="text-xs text-slate-500">
                                                {[v.moyenLabel, v.cheque_numero && `n° ${v.cheque_numero}`, v.banque, v.beneficiaire && `à ${v.beneficiaire}`, v.notes].filter(Boolean).join(' · ')}
                                            </div>
                                        </div>
                                        {peutGerer && (
                                            <div className="shrink-0 whitespace-nowrap">
                                                <button type="button" className="p-1 text-slate-400 hover:text-seal" aria-label="Corriger le versement"
                                                    onClick={() => setEdition(v)}><Pencil className="h-3.5 w-3.5" /></button>
                                                <button type="button" className="p-1 text-slate-400 hover:text-danger" aria-label="Supprimer le versement"
                                                    onClick={() => setASupprimer(v)}><Trash2 className="h-3.5 w-3.5" /></button>
                                            </div>
                                        )}
                                    </div>
                                    {v.quittance ? (
                                        <p className="mt-1 flex items-center gap-1.5 text-xs text-slate-500">
                                            <CheckCircle2 className="h-3.5 w-3.5 shrink-0 text-green-600" /> {v.quittance}
                                        </p>
                                    ) : can?.produireQuittance && v.modeles.map((m) => (
                                        <Button key={m.id} size="sm" variant="outline" disabled={envoi} onClick={() => produire(v, m)}
                                            className="mt-2 mr-2 h-auto min-h-8 gap-1 whitespace-normal py-1 text-left">
                                            <FilePlus className="h-3.5 w-3.5 shrink-0" /> {m.nom}
                                        </Button>
                                    ))}
                                    {v.avertissement && (
                                        <p className="mt-1.5 flex items-start gap-1.5 text-xs text-warning-text">
                                            <AlertTriangle className="mt-0.5 h-3 w-3 shrink-0" /> {v.avertissement}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </CardContent>
            </Card>

            <LiberationCard dossier={dossier} liberation={suivi.liberation} peutGerer={peutGerer} />

            <ModalVersementPrix
                open={edition !== null}
                onClose={() => setEdition(null)}
                reference={dossier.reference}
                suivi={suivi}
                versement={edition?.id ? edition : null}
            />
            <ConfirmDialog
                open={!!aSupprimer}
                onClose={() => setASupprimer(null)}
                title="Supprimer ce versement ?"
                description={aSupprimer ? `${aSupprimer.nature} de ${fmtGNF(aSupprimer.montant)} GNF du ${aSupprimer.date}. La suppression est inscrite au journal du dossier.` : ''}
                confirmLabel="Supprimer"
                onConfirm={() => router.delete(`/versements-prix/${aSupprimer.id}`, { preserveScroll: true, onError: notifyValidationError })}
            />
        </div>
    );
}

/** Numéros reçus au dépôt : ils s'écrivent sur le bordereau analytique. */
export function DepotFoncierCard({ dossier, peutGerer }) {
    const depot = dossier.depotFoncier;
    const initial = () => ({
        bordereau_numero: depot?.bordereau_numero ?? '',
        registre_numero: depot?.registre_numero ?? '',
        registre_date: depot?.registre_date ?? '',
    });
    const [form, setForm] = useState(initial);
    const [envoi, setEnvoi] = useState(false);
    useEffect(() => setForm(initial()), [depot?.bordereau_numero, depot?.registre_numero, depot?.registre_date]);
    if (!depot) return null;

    const saisir = (cle) => (e) => setForm((f) => ({ ...f, [cle]: e.target.value }));
    const enregistrer = (e) => {
        e.preventDefault();
        setEnvoi(true);
        router.patch(`/dossiers/${dossier.reference}/depot-foncier`, { ...form, registre_date: form.registre_date || null }, {
            preserveScroll: true, preserveState: true, onError: notifyValidationError, onFinish: () => setEnvoi(false),
        });
    };

    return (
        <Card id="depot-foncier">
            <CardHeader className="pb-3 border-b border-slate-100">
                <CardTitle>Dépôt à la Conservation foncière</CardTitle>
                <p className="text-xs text-slate-500 mt-1">Ces numéros sont repris sur le bordereau analytique.</p>
            </CardHeader>
            <CardContent className="pt-4">
                <form onSubmit={enregistrer} className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div className="space-y-1.5">
                        <Label htmlFor="df-bordereau">Numéro du bordereau</Label>
                        <Input id="df-bordereau" value={form.bordereau_numero} onChange={saisir('bordereau_numero')} maxLength={60} disabled={!peutGerer} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="df-registre">Numéro au registre des dépôts</Label>
                        <Input id="df-registre" value={form.registre_numero} onChange={saisir('registre_numero')} maxLength={60} disabled={!peutGerer} />
                    </div>
                    <div className="space-y-1.5">
                        <Label>Date du registre</Label>
                        <DateField value={isoDateToFR(form.registre_date)} max={aujourdhui()} disabled={!peutGerer}
                            onValueChange={(v) => setForm((f) => ({ ...f, registre_date: frDateToISO(v) }))} />
                    </div>
                    {peutGerer && (
                        <div className="sm:col-span-3 flex justify-end">
                            <Button type="submit" size="sm" variant="outline" disabled={envoi || JSON.stringify(form) === JSON.stringify(initial())}>
                                {envoi ? 'Enregistrement…' : 'Enregistrer'}
                            </Button>
                        </div>
                    )}
                </form>
            </CardContent>
        </Card>
    );
}
