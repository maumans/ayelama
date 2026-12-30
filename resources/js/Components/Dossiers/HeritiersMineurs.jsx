import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { isoDateToFR } from '@/lib/dates';

/**
 * Les héritiers mineurs d'une vente : l'avertissement reste affiché, même quand tout est fourni. Le
 * notaire du dossier peut passer outre un blocage en écrivant pourquoi (`ControlesSuccession`).
 */
export function HeritiersMineurs({ reference, suivi }) {
    const [ouvert, setOuvert] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm({ motif: '' });
    if (!suivi) return null;

    const lever = (e) => {
        e.preventDefault();
        post(`/dossiers/${reference}/heritiers-mineurs/autoriser`, {
            preserveScroll: true,
            onSuccess: () => { setOuvert(false); reset(); },
        });
    };

    return (
        <section aria-label="Héritiers mineurs" className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-900">
            <p className="flex items-start gap-2 font-medium">
                <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                {suivi.avertissement}
            </p>
            <ul className="mt-1.5 space-y-0.5 pl-6">
                {suivi.mineurs.map((m) => (
                    <li key={m.nom}>
                        <span className="font-medium">{m.nom}</span>
                        {m.age !== null && ` (${m.age} an${m.age > 1 ? 's' : ''})`}
                        {m.manque ? ` : ${m.manque}` : ' : représentant et pièce fournis'}
                        {m.manque && m.leve && ' — blocage levé par le notaire'}
                    </li>
                ))}
            </ul>

            {suivi.decision && (
                <p className="mt-2 flex items-start gap-2 border-t border-amber-200 pt-2">
                    <CheckCircle2 className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    <span>
                        Blocage levé par {suivi.decision.par} le {isoDateToFR(suivi.decision.le)} pour {suivi.decision.noms.join(', ')}. Motif : {suivi.decision.motif}
                    </span>
                </p>
            )}

            {suivi.a_lever && !suivi.peut_lever && (
                <p className="mt-2 pl-6">Seul le notaire du dossier peut lever ce blocage.</p>
            )}
            {suivi.a_lever && suivi.peut_lever && !ouvert && (
                <Button type="button" variant="outline" size="sm" className="ml-6 mt-2" onClick={() => setOuvert(true)}>
                    Lever le blocage
                </Button>
            )}
            {suivi.a_lever && suivi.peut_lever && ouvert && (
                <form onSubmit={lever} className="mt-2 space-y-2 pl-6">
                    <Label htmlFor="motif-mineur" className="text-xs">Motif de votre décision (conservé au journal)</Label>
                    <textarea
                        id="motif-mineur"
                        rows={2}
                        value={data.motif}
                        onChange={(e) => setData('motif', e.target.value)}
                        className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 focus:outline-none focus:ring-2 focus:ring-seal"
                    />
                    {errors.motif && <p className="text-danger-text">{errors.motif}</p>}
                    <div className="flex gap-2">
                        <Button type="submit" size="sm" disabled={processing || data.motif.trim() === ''}>Lever le blocage</Button>
                        <Button type="button" size="sm" variant="outline" onClick={() => setOuvert(false)}>Annuler</Button>
                    </div>
                </form>
            )}
        </section>
    );
}
