import { useState, useMemo, useEffect, useRef } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import { motion, AnimatePresence } from 'framer-motion';
import AppLayout from '@/Layouts/AppLayout';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumberField } from '@/components/ui/number-field';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import ModalUtilisateur from '@/Components/Parametres/ModalUtilisateur';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Card, CardContent } from '@/components/ui/card';
import { cn } from '@/lib/utils';
import {
    AlertTriangle, Check, CheckCircle, CheckCircle2, ChevronDown, ChevronUp,
    ClipboardCheck, ExternalLink, FileText, Lock, Palette, Pencil, Percent, Plus,
    Scale, Search, Settings, Shield, ShieldCheck, Trash2, Upload, UserCog, Users, X, XCircle, MapPin,
    Landmark, Clock,
} from 'lucide-react';
import { notifyValidationError } from '@/lib/toast';
import { ROLE_META } from '@/data/roles';
import { RoleBadgeList } from '@/components/ui/role-badge';

/* ═══════════════════════════════════════════════════════════
   Metadata
═══════════════════════════════════════════════════════════ */

const CAT_BAR = {
    immobilier: 'bg-blue-500',
    societe:    'bg-emerald-500',
    famille:    'bg-pink-500',
    succession: 'bg-purple-500',
    commercial: 'bg-amber-500',
    autre:      'bg-slate-400',
};

const CAT_BADGE = {
    immobilier: 'bg-blue-50 text-blue-700 border-blue-200',
    societe:    'bg-emerald-50 text-emerald-700 border-emerald-200',
    famille:    'bg-pink-50 text-pink-700 border-pink-200',
    succession: 'bg-purple-50 text-purple-700 border-purple-200',
    commercial: 'bg-amber-50 text-amber-700 border-amber-200',
    autre:      'bg-slate-100 text-slate-600 border-slate-200',
};

const TABS = [
    { id: 'utilisateurs', label: 'Utilisateurs',       icon: Users         },
    { id: 'types-actes',  label: "Types d'actes",      icon: FileText      },
    { id: 'assignations', label: 'Assignations',       icon: UserCog       },
    { id: 'banques',      label: 'Comptes bancaires',  icon: Landmark      },
    { id: 'ventes',       label: 'Ventes',             icon: Clock         },
    { id: 'apparence',    label: 'Apparence',          icon: Palette       },
    { id: 'securite',     label: 'Sécurité',           icon: ShieldCheck   },
];

// Commune aux onglets et aux deux liens (Barèmes, Lieux) : `shrink-0` et `whitespace-nowrap`
// empêchent un libellé de se replier quand la rangée manque de place — c'est elle qui défile.
const ONGLET_CLASSE = 'flex shrink-0 items-center gap-2 whitespace-nowrap px-5 py-3.5 text-sm font-medium transition-colors';

const CAT_BADGE_ALL = {
    societe:         'bg-emerald-50 text-emerald-700 border-emerald-200',
    vente:           'bg-blue-50 text-blue-700 border-blue-200',
    hypotheque:      'bg-cyan-50 text-cyan-700 border-cyan-200',
    bail:            'bg-orange-50 text-orange-700 border-orange-200',
    donation:        'bg-pink-50 text-pink-700 border-pink-200',
    succession:      'bg-purple-50 text-purple-700 border-purple-200',
    mariage:         'bg-rose-50 text-rose-700 border-rose-200',
    testament:       'bg-violet-50 text-violet-700 border-violet-200',
    procuration:     'bg-sky-50 text-sky-700 border-sky-200',
    courrier:        'bg-slate-100 text-slate-600 border-slate-200',
    prise_en_charge: 'bg-teal-50 text-teal-700 border-teal-200',
};

/* ═══════════════════════════════════════════════════════════
   Shared helpers
═══════════════════════════════════════════════════════════ */

function HealthBar({ label, value, max, barColor }) {
    const pct = max > 0 ? Math.round((value / max) * 100) : 0;
    const textCls = pct === 100 ? 'text-green-600' : pct >= 60 ? 'text-amber-600' : 'text-red-500';
    return (
        <div className="flex items-center gap-3">
            <div className="flex-1 min-w-0">
                <div className="flex items-center justify-between mb-1.5">
                    <span className="text-xs text-slate-600">{label}</span>
                    <span className={`text-xs font-medium tabular-nums ${textCls}`}>{value}/{max}</span>
                </div>
                <div className="h-1.5 bg-slate-100 rounded-full overflow-hidden">
                    <motion.div className={`h-full rounded-full ${barColor}`}
                        initial={{ width: 0 }} animate={{ width: `${pct}%` }}
                        transition={{ duration: 0.7, ease: 'easeOut' }} />
                </div>
            </div>
            <span className={`text-xs font-semibold w-9 text-right tabular-nums ${textCls}`}>{pct}%</span>
        </div>
    );
}

/* ═══════════════════════════════════════════════════════════
   Tab: Utilisateurs
═══════════════════════════════════════════════════════════ */

function TabUtilisateurs({ utilisateurs = [], roles = [] }) {
    const [modal, setModal]     = useState({ open: false, user: null });
    const [search, setSearch]   = useState('');
    const [filterRole, setRole] = useState('');
    const [filterActif, setActif] = useState('');

    const toggleActif = (u) => router.patch(`/parametres/utilisateurs/${u.id}`, { actif: !u.actif }, { preserveState: true });

    const rolesPresents = useMemo(() => {
        const seen = new Set(utilisateurs.flatMap(u => u.roles ?? []));
        return roles.filter(r => seen.has(r.value));
    }, [utilisateurs, roles]);

    const filtered = useMemo(() => {
        const q = search.toLowerCase();
        return utilisateurs.filter(u => {
            if (q && !u.name?.toLowerCase().includes(q) && !u.email?.toLowerCase().includes(q)) return false;
            if (filterRole && !u.roles?.includes(filterRole)) return false;
            if (filterActif === 'actif' && !u.actif) return false;
            if (filterActif === 'inactif' && u.actif) return false;
            return true;
        });
    }, [utilisateurs, search, filterRole, filterActif]);

    const actifCount   = utilisateurs.filter(u => u.actif).length;
    const inactifCount = utilisateurs.length - actifCount;

    return (
        <div className="space-y-4">
            {/* Toolbar */}
            <div className="flex flex-wrap items-center gap-2">
                <div className="relative">
                    <Search className="absolute left-2.5 top-1/2 -translate-y-1/2 h-3.5 w-3.5 text-slate-400 pointer-events-none" />
                    <Input placeholder="Rechercher…" value={search} onChange={e => setSearch(e.target.value)}
                        className="pl-8 h-8 text-sm w-52" />
                </div>
                <div className="flex gap-1.5">
                    {['', ...rolesPresents.map(r => r.value)].map(rv => {
                        const m = rv ? (ROLE_META[rv] ?? { label: rv, cls: 'bg-slate-100 text-slate-600 border-slate-200' }) : null;
                        const active = filterRole === rv;
                        return (
                            <button key={rv || '__all'} onClick={() => setRole(rv)}
                                className={`text-[11px] px-2.5 py-1 rounded-full border transition-all ${active
                                    ? (rv ? m.cls + ' font-semibold' : 'bg-ink text-white border-ink')
                                    : 'bg-white text-slate-500 border-slate-200 hover:border-slate-300'}`}>
                                {rv ? (ROLE_META[rv]?.label ?? rv) : 'Tous'}
                            </button>
                        );
                    })}
                </div>
                <div className="flex gap-1.5 ml-auto">
                    {[{ v: '', label: 'Tous' }, { v: 'actif', label: `Actifs (${actifCount})` }, { v: 'inactif', label: `Inactifs (${inactifCount})` }].map(({ v, label }) => (
                        <button key={v} onClick={() => setActif(v)}
                            className={`text-[11px] px-2.5 py-1 rounded-full border transition-all ${filterActif === v
                                ? 'bg-ink text-white border-ink'
                                : 'bg-white text-slate-500 border-slate-200 hover:border-slate-300'}`}>
                            {label}
                        </button>
                    ))}
                </div>
                <Button size="sm" className="h-8" onClick={() => setModal({ open: true, user: null })}>
                    <Plus className="h-4 w-4" /> Nouvel utilisateur
                </Button>
            </div>

            {/* Table */}
            <div className="bg-white border border-slate-200 rounded-xl overflow-x-auto shadow-sm">
                <table className="table-notarial w-full">
                    <thead>
                        <tr>
                            <th>Utilisateur</th>
                            <th>Email</th>
                            <th>Rôle</th>
                            <th title="Actes numérotés à l'entrée aux Formalités">Actes {new Date().getFullYear()}</th>
                            <th>Téléphone</th>
                            <th>Créé le</th>
                            <th>Statut</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        {filtered.length === 0 && (
                            <tr><td colSpan={8} className="text-center text-slate-400 text-sm py-8 italic">Aucun utilisateur trouvé.</td></tr>
                        )}
                        {filtered.map(u => {
                            return (
                                <tr key={u.id} className={!u.actif ? 'opacity-60' : ''}>
                                    <td>
                                        <div className="flex items-center gap-2">
                                            <Avatar className="h-7 w-7 shrink-0">
                                                <AvatarFallback className="text-[10px] bg-ink text-white">{u.initiales || u.name?.[0]}</AvatarFallback>
                                            </Avatar>
                                            <div>
                                                <span className="font-medium text-sm">{u.name}</span>
                                                {u.initiales
                                                    ? <span className="block font-mono text-[11px] text-slate-400">{u.initiales}</span>
                                                    : <Badge variant="warning" className="whitespace-nowrap">Initiales à renseigner</Badge>}
                                            </div>
                                        </div>
                                    </td>
                                    <td className="text-slate-500 text-sm">{u.email}</td>
                                    <td>
                                        <RoleBadgeList roles={u.roles} />
                                    </td>
                                    <td className="font-mono text-xs" title={`${u.actes_total} au total`}>{u.actes_annee}</td>
                                    <td className="text-slate-500 font-mono text-xs">{u.telephone || '—'}</td>
                                    <td className="text-slate-400 text-xs">{u.created_at || '—'}</td>
                                    <td>
                                        {u.actif
                                            ? <span className="flex items-center gap-1 text-green-600 text-xs"><CheckCircle className="h-3.5 w-3.5" /> Actif</span>
                                            : <span className="flex items-center gap-1 text-red-500 text-xs"><XCircle className="h-3.5 w-3.5" /> Inactif</span>
                                        }
                                    </td>
                                    <td>
                                        <div className="flex items-center gap-1">
                                            <Button variant="ghost" size="icon-sm" onClick={() => setModal({ open: true, user: u })} title="Modifier">
                                                <Pencil className="h-3.5 w-3.5 text-slate-400" />
                                            </Button>
                                            <Button variant="ghost" size="icon-sm" onClick={() => toggleActif(u)} title={u.actif ? 'Désactiver' : 'Activer'}>
                                                {u.actif ? <XCircle className="h-3.5 w-3.5 text-slate-400" /> : <CheckCircle className="h-3.5 w-3.5 text-slate-400" />}
                                            </Button>
                                        </div>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            <ModalUtilisateur open={modal.open} onClose={() => setModal({ open: false, user: null })}
                utilisateur={modal.user} roles={roles} />
        </div>
    );
}

/* ═══════════════════════════════════════════════════════════
   Tab: Types d'actes
═══════════════════════════════════════════════════════════ */

const CATEGORIES_LISTE = [
    { value: 'societe',         label: 'Société' },
    { value: 'vente',           label: 'Ventes' },
    { value: 'hypotheque',      label: "Contrat d'hypothèque" },
    { value: 'bail',            label: 'Bail' },
    { value: 'donation',        label: 'Donation' },
    { value: 'succession',      label: 'Succession' },
    { value: 'mariage',         label: 'Contrat de mariage' },
    { value: 'testament',       label: 'Testament' },
    { value: 'procuration',     label: 'Procuration' },
    { value: 'courrier',        label: 'Courrier' },
    { value: 'prise_en_charge', label: 'Prise en charge' },
];

const EMPTY_TYPE_FORM = { label: '', code: '', categorie: '', delai_jours: '30', description: '' };

function ModalTypeActe({ open, onClose }) {
    const [form, setForm] = useState(EMPTY_TYPE_FORM);
    const [errors, setErrors] = useState({});

    const f = (k) => (e) => setForm(p => ({ ...p, [k]: typeof e === 'string' ? e : e.target.value }));

    const autoCode = (label, cat) => {
        if (!label || !cat) return '';
        const prefixes = { societe: 'SOC', vente: 'VTE', hypotheque: 'HYP', bail: 'BAI', donation: 'DON', succession: 'SUC', mariage: 'MAR', testament: 'TES', procuration: 'PRO', courrier: 'COU', prise_en_charge: 'PEC' };
        const pfx = prefixes[cat] ?? cat.slice(0, 3).toUpperCase();
        const abbr = label.replace(/[aeiouàâéèêëîïôùûüç\s\-]/gi, '').toUpperCase().slice(0, 3);
        return `${pfx}-${abbr}`;
    };

    const handleLabelChange = (e) => {
        const l = e.target.value;
        setForm(p => ({ ...p, label: l, code: autoCode(l, p.categorie) }));
    };

    const handleCatChange = (v) => {
        setForm(p => ({ ...p, categorie: v, code: autoCode(p.label, v) }));
    };

    const submit = (e) => {
        e.preventDefault();
        setErrors({});
        router.post('/parametres/types-actes', {
            ...form,
            delai_jours: parseInt(form.delai_jours, 10),
        }, {
            onSuccess: () => { onClose(); setForm(EMPTY_TYPE_FORM); },
            onError: setErrors,
        });
    };

    return (
        <Dialog open={open} onOpenChange={onClose}>
            <DialogContent className="max-w-md">
                <DialogHeader>
                    <DialogTitle className="font-serif text-ink">Nouveau type d'acte</DialogTitle>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    <div className="space-y-1.5">
                        <Label>Libellé</Label>
                        <Input value={form.label} onChange={handleLabelChange} required placeholder="ex : Constitution GIE" />
                        {errors.label && <p className="text-xs text-red-600">{errors.label}</p>}
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <div className="space-y-1.5">
                            <Label>Catégorie</Label>
                            <Select value={form.categorie} onValueChange={handleCatChange}>
                                <SelectTrigger><SelectValue placeholder="Choisir…" /></SelectTrigger>
                                <SelectContent>
                                    {CATEGORIES_LISTE.map(c => <SelectItem key={c.value} value={c.value}>{c.label}</SelectItem>)}
                                </SelectContent>
                            </Select>
                            {errors.categorie && <p className="text-xs text-red-600">{errors.categorie}</p>}
                        </div>
                        <div className="space-y-1.5">
                            <Label>Code <span className="text-slate-400 text-[10px]">(auto-généré)</span></Label>
                            <Input value={form.code}
                                onChange={e => setForm(p => ({ ...p, code: e.target.value.toUpperCase() }))}
                                required placeholder="SOC-GIE" className="font-mono uppercase" />
                            {errors.code && <p className="text-xs text-red-600">{errors.code}</p>}
                        </div>
                    </div>
                    <div className="space-y-1.5">
                        <Label>Délai de traitement (jours)</Label>
                        <NumberField value={form.delai_jours} onValueChange={val => setForm(p => ({ ...p, delai_jours: val }))} required />
                    </div>
                    <div className="space-y-1.5">
                        <Label>Description <span className="text-slate-400">(optionnel)</span></Label>
                        <Input value={form.description} onChange={f('description')} placeholder="Brève description de l'acte" />
                    </div>
                    <div className="flex justify-end gap-2 pt-2">
                        <Button type="button" variant="outline" onClick={onClose}>Annuler</Button>
                        <Button type="submit">Créer le type</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function InlineDelaiEdit({ typeActe }) {
    const [editing, setEditing] = useState(false);
    const [val, setVal]         = useState(String(typeActe.delai_jours ?? ''));

    const save = () => {
        const parsed = parseInt(val, 10);
        if (!isNaN(parsed) && parsed > 0 && parsed !== typeActe.delai_jours)
            router.patch(`/parametres/types-actes/${typeActe.id}`, { delai_jours: parsed }, { preserveState: true });
        setEditing(false);
    };
    const cancel = () => { setVal(String(typeActe.delai_jours ?? '')); setEditing(false); };

    if (editing) return (
        <div className="flex items-center gap-1">
            <NumberField value={val} onValueChange={setVal}
                onKeyDown={e => { if (e.key === 'Enter') save(); if (e.key === 'Escape') cancel(); }}
                className="h-6 w-16 text-xs text-center px-1" autoFocus />
            <button onClick={save}   className="text-green-600 hover:text-green-700"><Check className="h-3.5 w-3.5" /></button>
            <button onClick={cancel} className="text-red-400 hover:text-red-500"><X className="h-3.5 w-3.5" /></button>
        </div>
    );
    return (
        <button onClick={() => setEditing(true)}
            className="flex items-center gap-1 text-sm text-slate-600 group/d hover:text-seal" title="Cliquer pour modifier">
            {typeActe.delai_jours ?? '—'}
            <Pencil className="h-3 w-3 text-slate-300 group-hover/d:text-seal opacity-0 group-hover/d:opacity-100 transition-opacity" />
        </button>
    );
}

function TabTypesActes({ typesActes = [] }) {
    const [search, setSearch] = useState('');
    const [newOpen, setNewOpen] = useState(false);
    const toggleActif = (t) => router.patch(`/parametres/types-actes/${t.id}`, { actif: !t.actif }, { preserveState: true });

    const filtered = useMemo(() => {
        const q = search.toLowerCase();
        if (!q) return typesActes;
        return typesActes.filter(t =>
            t.label?.toLowerCase().includes(q) || t.code?.toLowerCase().includes(q) || t.categorieLabel?.toLowerCase().includes(q)
        );
    }, [typesActes, search]);

    const grouped = useMemo(() => {
        const map = new Map();
        for (const t of filtered) {
            const key = t.categorie ?? 'autre';
            if (!map.has(key)) map.set(key, { label: t.categorieLabel ?? t.categorie ?? 'Autre', items: [] });
            map.get(key).items.push(t);
        }
        return [...map.entries()].map(([cat, { label, items }]) => ({ cat, label, items }));
    }, [filtered]);

    const totalActifs = typesActes.filter(t => t.actif).length;

    return (
        <div className="space-y-4">
            <div className="flex items-center gap-3">
                <p className="text-xs text-slate-500 mr-auto">
                    {typesActes.length} type{typesActes.length > 1 ? 's' : ''} configuré{typesActes.length > 1 ? 's' : ''}
                    <span className="ml-1 text-green-600">· {totalActifs} actif{totalActifs > 1 ? 's' : ''}</span>
                </p>
                <div className="relative">
                    <Search className="absolute left-2.5 top-1/2 -translate-y-1/2 h-3.5 w-3.5 text-slate-400 pointer-events-none" />
                    <Input placeholder="Rechercher…" value={search} onChange={e => setSearch(e.target.value)}
                        className="pl-8 h-8 text-sm w-56" />
                </div>
                <Button size="sm" className="h-8" onClick={() => setNewOpen(true)}>
                    <Plus className="h-4 w-4" /> Nouveau type
                </Button>
            </div>

            <AnimatePresence mode="popLayout">
                {grouped.length === 0 && (
                    <div className="text-center text-slate-400 italic text-sm py-12">Aucun type d'acte trouvé.</div>
                )}
                {grouped.map(({ cat, label, items }) => {
                    const actifs = items.filter(t => t.actif).length;
                    return (
                        <motion.div key={cat}
                            initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }}
                            exit={{ opacity: 0, y: -4 }} transition={{ duration: 0.2 }}>
                            <div className="flex items-center gap-2 mb-2 px-1">
                                <div className={`h-3 w-1 rounded-full ${CAT_BAR[cat] ?? CAT_BAR.autre}`} />
                                <span className="text-xs font-semibold text-slate-600 uppercase tracking-wider">{label}</span>
                                <span className={`text-[10px] px-1.5 py-0.5 rounded-full border ${CAT_BADGE[cat] ?? CAT_BADGE.autre}`}>
                                    {actifs}/{items.length} actifs
                                </span>
                            </div>
                            <div className="bg-white border border-slate-200 rounded-xl overflow-hidden shadow-sm mb-4">
                                <table className="table-notarial w-full">
                                    <thead>
                                        <tr>
                                            <th>Code</th>
                                            <th>Libellé</th>
                                            <th className="text-center">Délai (j)</th>
                                            <th className="hidden md:table-cell">Description</th>
                                            <th className="text-center">Actif</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {items.map(t => (
                                            <tr key={t.id} className={!t.actif ? 'opacity-50' : ''}>
                                                <td className="font-mono text-seal text-xs">{t.code}</td>
                                                <td><span className="font-medium text-sm">{t.label}</span></td>
                                                <td className="text-center"><InlineDelaiEdit typeActe={t} /></td>
                                                <td className="hidden md:table-cell text-slate-500 text-xs max-w-xs truncate">
                                                    {t.description || <span className="italic text-slate-300">—</span>}
                                                </td>
                                                <td className="text-center">
                                                    <Switch checked={t.actif} onCheckedChange={() => toggleActif(t)} />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </motion.div>
                    );
                })}
            </AnimatePresence>
            <ModalTypeActe open={newOpen} onClose={() => setNewOpen(false)} />
        </div>
    );
}

/* ═══════════════════════════════════════════════════════════
   Tab: Apparence
═══════════════════════════════════════════════════════════ */

function ColorPicker({ label, description, value, onChange }) {
    const inputRef = useRef(null);
    return (
        <div className="flex items-center justify-between gap-4 py-3 border-b border-slate-100 last:border-b-0">
            <div className="min-w-0">
                <div className="text-sm font-medium text-slate-700">{label}</div>
                {description && <div className="text-xs text-slate-400 mt-0.5">{description}</div>}
            </div>
            <div className="flex items-center gap-2 shrink-0">
                <div
                    className="h-8 w-8 rounded-md border border-slate-300 cursor-pointer shadow-sm transition-transform hover:scale-110"
                    style={{ backgroundColor: value }}
                    onClick={() => inputRef.current?.click()}
                    title="Cliquer pour changer"
                />
                <code className="text-xs font-mono text-slate-500 bg-slate-50 px-2 py-0.5 rounded border border-slate-200 w-20 text-center">
                    {value}
                </code>
                <input
                    ref={inputRef}
                    type="color"
                    value={value}
                    onChange={e => onChange(e.target.value)}
                    className="sr-only"
                />
            </div>
        </div>
    );
}

function TabApparence({ apparence = {} }) {
    const [form, setForm] = useState({
        office_nom:        apparence.office_nom        || 'Maître Ayelama Bah',
        office_sous_titre: apparence.office_sous_titre || 'Notaire',
        couleur_primaire:  apparence.couleur_primaire  || '#0F2D60',
        couleur_accent:    apparence.couleur_accent    || '#E8A520',
        couleur_fond:      apparence.couleur_fond      || '#F5F5F3',
    });
    const [logoPreview, setLogoPreview] = useState(apparence.logo_url || null);
    const [logoFile, setLogoFile]       = useState(null);
    const [saving, setSaving]           = useState(false);
    const [saved, setSaved]             = useState(false);
    const fileRef = useRef(null);

    const f = k => v => setForm(p => ({ ...p, [k]: v }));

    const handleLogoChange = (e) => {
        const file = e.target.files?.[0];
        if (!file) return;
        setLogoFile(file);
        setLogoPreview(URL.createObjectURL(file));
    };

    const uploadLogo = () => {
        if (!logoFile) return;
        const data = new FormData();
        data.append('logo', logoFile);
        router.post('/parametres/apparence/logo', data, {
            forceFormData: true,
            onSuccess: () => { setLogoFile(null); },
        });
    };

    const deleteLogo = () => {
        router.delete('/parametres/apparence/logo', {
            onSuccess: () => { setLogoPreview(null); setLogoFile(null); },
        });
    };

    const saveSettings = (e) => {
        e.preventDefault();
        setSaving(true);
        router.post('/parametres/apparence', form, {
            onSuccess: () => { setSaved(true); setTimeout(() => setSaved(false), 2500); },
            onFinish: () => setSaving(false),
        });
    };

    // Upload logo séparément si un fichier est prêt
    useEffect(() => {
        if (logoFile) uploadLogo();
    }, [logoFile]);

    const previewPrimary = form.couleur_primaire;
    const previewAccent  = form.couleur_accent;
    const previewFond    = form.couleur_fond;

    return (
        <form onSubmit={saveSettings} className="space-y-6">
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">

                {/* Colonne gauche — paramètres */}
                <div className="space-y-5">

                    {/* Logo */}
                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
                        <h3 className="text-sm font-semibold text-ink mb-4 flex items-center gap-2">
                            <Upload className="h-4 w-4 text-seal" />
                            Logo de l'office
                        </h3>
                        <div className="flex items-center gap-4">
                            <div className="h-16 w-16 rounded-xl border-2 border-dashed border-slate-200 flex items-center justify-center bg-slate-50 overflow-hidden shrink-0">
                                {logoPreview
                                    ? <img src={logoPreview} alt="Logo" className="h-full w-full object-contain p-1" />
                                    : <span className="text-slate-300 text-xs text-center leading-tight">Aucun logo</span>
                                }
                            </div>
                            <div className="flex flex-col gap-2 min-w-0">
                                <Button type="button" variant="outline" size="sm" className="h-8"
                                    onClick={() => fileRef.current?.click()}>
                                    <Upload className="h-3.5 w-3.5" />
                                    {logoPreview ? 'Changer le logo' : 'Choisir un logo'}
                                </Button>
                                {logoPreview && (
                                    <Button type="button" variant="ghost" size="sm" className="h-8 text-red-500 hover:text-red-600 hover:bg-red-50"
                                        onClick={deleteLogo}>
                                        <Trash2 className="h-3.5 w-3.5" /> Supprimer
                                    </Button>
                                )}
                                <p className="text-[10px] text-slate-400">PNG, JPG ou SVG · max 2 Mo</p>
                                <input ref={fileRef} type="file" accept="image/png,image/jpeg,image/svg+xml"
                                    className="sr-only" onChange={handleLogoChange} />
                            </div>
                        </div>
                    </div>

                    {/* Identité */}
                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
                        <h3 className="text-sm font-semibold text-ink mb-4">Identité de l'office</h3>
                        <div className="space-y-3">
                            <div className="space-y-1.5">
                                <Label>Nom de l'office</Label>
                                <Input value={form.office_nom}
                                    onChange={e => f('office_nom')(e.target.value)}
                                    placeholder="Maître Ayelama Bah" />
                            </div>
                            <div className="space-y-1.5">
                                <Label>Sous-titre <span className="text-slate-400 text-[10px]">(affiché sous le nom)</span></Label>
                                <Input value={form.office_sous_titre}
                                    onChange={e => f('office_sous_titre')(e.target.value)}
                                    placeholder="Notaire" />
                            </div>
                        </div>
                    </div>

                    {/* Couleurs */}
                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
                        <h3 className="text-sm font-semibold text-ink mb-1">Palette de couleurs</h3>
                        <p className="text-xs text-slate-400 mb-4">Les changements s'appliquent immédiatement à toute l'interface.</p>
                        <div>
                            <ColorPicker
                                label="Couleur principale"
                                description="Sidebar, boutons principaux, titres"
                                value={previewPrimary}
                                onChange={f('couleur_primaire')}
                            />
                            <ColorPicker
                                label="Couleur d'accent"
                                description="Or notarial — icônes actives, badges, boutons d'action"
                                value={previewAccent}
                                onChange={f('couleur_accent')}
                            />
                            <ColorPicker
                                label="Fond de l'application"
                                description="Arrière-plan général de l'interface"
                                value={previewFond}
                                onChange={f('couleur_fond')}
                            />
                        </div>
                        <div className="mt-4 pt-3 border-t border-slate-100">
                            <button
                                type="button"
                                onClick={() => setForm(p => ({ ...p, couleur_primaire: '#0F2D60', couleur_accent: '#E8A520', couleur_fond: '#F5F5F3' }))}
                                className="text-xs text-slate-400 hover:text-slate-600 transition-colors"
                            >
                                Réinitialiser aux couleurs par défaut
                            </button>
                        </div>
                    </div>
                </div>

                {/* Colonne droite — aperçu */}
                <div className="space-y-4">
                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
                        <h3 className="text-sm font-semibold text-slate-700 mb-4">Aperçu</h3>

                        {/* Mini sidebar preview */}
                        <div className="rounded-lg overflow-hidden border border-slate-200 shadow-sm">
                            {/* Sidebar */}
                            <div className="flex" style={{ height: 160 }}>
                                <div className="w-32 flex flex-col" style={{ backgroundColor: previewPrimary }}>
                                    {/* Logo area */}
                                    <div className="flex items-center gap-2 px-2 py-2 border-b" style={{ borderColor: 'rgba(255,255,255,0.1)' }}>
                                        <div className="h-6 w-6 rounded flex items-center justify-center overflow-hidden shrink-0"
                                             style={{ backgroundColor: 'rgba(255,255,255,0.15)' }}>
                                            {logoPreview
                                                ? <img src={logoPreview} alt="" className="h-full w-full object-contain" />
                                                : <div className="w-3 h-3 rounded-sm" style={{ backgroundColor: previewAccent }} />
                                            }
                                        </div>
                                        <div>
                                            <div className="text-white text-[8px] font-semibold leading-tight truncate" style={{ maxWidth: 72 }}>
                                                {form.office_nom.split(' ').slice(-2).join(' ')}
                                            </div>
                                            <div className="text-[6px] font-medium tracking-wider truncate" style={{ color: previewAccent, maxWidth: 72 }}>
                                                {form.office_sous_titre.toUpperCase()}
                                            </div>
                                        </div>
                                    </div>
                                    {/* Nav items */}
                                    {['Tableau de bord', 'Dossiers', 'Certifications', 'Formalités'].map((item, i) => (
                                        <div key={item} className="flex items-center gap-1.5 px-2 py-1 mx-1 my-0.5 rounded text-[7px]"
                                             style={{
                                                 backgroundColor: i === 0 ? 'rgba(255,255,255,0.15)' : 'transparent',
                                                 color: i === 0 ? '#fff' : 'rgba(255,255,255,0.6)'
                                             }}>
                                            <div className="h-2 w-2 rounded-sm shrink-0"
                                                 style={{ backgroundColor: i === 0 ? previewAccent : 'rgba(255,255,255,0.3)' }} />
                                            {item}
                                        </div>
                                    ))}
                                </div>

                                {/* Main area */}
                                <div className="flex-1 flex flex-col" style={{ backgroundColor: previewFond }}>
                                    {/* Topbar */}
                                    <div className="h-8 bg-white border-b border-slate-200 flex items-center gap-2 px-3">
                                        <div className="flex-1 h-3 bg-slate-100 rounded-full" />
                                        <div className="h-5 px-2 rounded text-[7px] font-medium text-white flex items-center"
                                             style={{ backgroundColor: previewAccent }}>
                                            + Dossier
                                        </div>
                                    </div>
                                    {/* Content */}
                                    <div className="flex-1 p-3 space-y-2">
                                        <div className="h-3 rounded" style={{ backgroundColor: previewPrimary, opacity: 0.08, width: '60%' }} />
                                        <div className="grid grid-cols-2 gap-1.5">
                                            {[previewPrimary, previewAccent, '#10B981', '#6366F1'].map((c, i) => (
                                                <div key={i} className="h-8 rounded-md bg-white border border-slate-200 flex items-center gap-1 px-1.5">
                                                    <div className="h-3 w-3 rounded shrink-0" style={{ backgroundColor: c, opacity: 0.9 }} />
                                                    <div className="h-1.5 bg-slate-100 rounded flex-1" />
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <p className="text-[10px] text-slate-400 text-center mt-3">Aperçu en temps réel</p>
                    </div>

                    {/* Palettes prédéfinies */}
                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
                        <h3 className="text-sm font-semibold text-slate-700 mb-3">Palettes prédéfinies</h3>
                        <div className="grid grid-cols-2 gap-2">
                            {[
                                { label: 'Notarial Guinée',  primary: '#0F2D60', accent: '#E8A520', fond: '#F5F5F3' },
                                { label: 'Bordeaux Royal',   primary: '#6B1A1A', accent: '#C9A84C', fond: '#FAFAF8' },
                                { label: 'Vert Forêt',       primary: '#1B4332', accent: '#D4A017', fond: '#F4F7F4' },
                                { label: 'Marine Classique', primary: '#1E3A5F', accent: '#C0934E', fond: '#F6F6F4' },
                            ].map(palette => (
                                <button
                                    key={palette.label}
                                    type="button"
                                    onClick={() => setForm(p => ({ ...p, ...palette }))}
                                    className="flex items-center gap-2 p-2 rounded-lg border border-slate-200 hover:border-slate-300 hover:bg-slate-50 transition-all text-left"
                                >
                                    <div className="flex gap-0.5 shrink-0">
                                        {[palette.primary, palette.accent, palette.fond].map((c, i) => (
                                            <div key={i} className="h-4 w-4 rounded-sm border border-black/10" style={{ backgroundColor: c }} />
                                        ))}
                                    </div>
                                    <span className="text-[10px] text-slate-600 font-medium truncate">{palette.label}</span>
                                </button>
                            ))}
                        </div>
                    </div>
                </div>
            </div>

            {/* Barre de sauvegarde */}
            <div className="sticky bottom-0 bg-white/95 backdrop-blur border-t border-slate-200 -mx-5 px-5 py-3 flex items-center justify-between gap-3 rounded-b-xl">
                <p className="text-xs text-slate-400">Les couleurs s'appliquent immédiatement — cliquez sur Enregistrer pour les conserver.</p>
                <Button type="submit" variant="seal" disabled={saving} className="shrink-0">
                    {saved ? <><Check className="h-4 w-4" /> Enregistré</> : saving ? 'Enregistrement…' : 'Enregistrer'}
                </Button>
            </div>
        </form>
    );
}

/* ═══════════════════════════════════════════════════════════
   Tab: Assignations par défaut (notaire/réviseur/formaliste)
═══════════════════════════════════════════════════════════ */

function TabAssignations({ defauts = {}, utilisateurs = [] }) {
    const utilisateursParRole = (role) => utilisateurs.filter(u => (u.roles ?? []).includes(role));
    const notaires = utilisateursParRole('notaire');
    const reviseurs = utilisateursParRole('reviseur');
    const formalistes = utilisateursParRole('formaliste');

    const [form, setForm] = useState({
        default_notaire_id: defauts.notaire_id ? String(defauts.notaire_id) : '',
        default_reviseur_id: defauts.reviseur_id ? String(defauts.reviseur_id) : '',
        default_formaliste_id: defauts.formaliste_id ? String(defauts.formaliste_id) : '',
    });
    const [saving, setSaving] = useState(false);
    const [saved, setSaved]   = useState(false);

    const save = (e) => {
        e.preventDefault();
        setSaving(true);
        router.post('/parametres/defauts', {
            default_notaire_id: form.default_notaire_id || null,
            default_reviseur_id: form.default_reviseur_id || null,
            default_formaliste_id: form.default_formaliste_id || null,
        }, {
            onSuccess: () => { setSaved(true); setTimeout(() => setSaved(false), 2500); },
            onFinish: () => setSaving(false),
        });
    };

    const champSelect = (label, cle, options) => (
        <div className="space-y-1.5">
            <Label>{label}</Label>
            <select
                value={form[cle]}
                onChange={e => setForm(p => ({ ...p, [cle]: e.target.value }))}
                className="w-full text-sm rounded-lg border border-slate-200 px-3 py-2 bg-white focus:outline-none focus:ring-2 focus:ring-seal"
            >
                <option value="">Aucun par défaut</option>
                {options.map(u => (
                    <option key={u.id} value={u.id}>{u.name}{u.initiales ? ` (${u.initiales})` : ''}</option>
                ))}
            </select>
            {options.length === 0 && (
                <p className="text-xs text-amber-600">Aucun utilisateur actif avec ce rôle pour l'instant.</p>
            )}
        </div>
    );

    return (
        <form onSubmit={save} className="space-y-5 max-w-lg">
            <div className="bg-blue-50 border border-blue-200 rounded-lg p-3 flex items-start gap-2">
                <UserCog className="h-4 w-4 text-blue-600 shrink-0 mt-0.5" />
                <p className="text-xs text-blue-800">
                    Ces personnes seront pré-sélectionnées automatiquement à la création d'un nouveau dossier
                    (ou à la conversion d'une demande client) — modifiable au cas par cas avant validation.
                </p>
            </div>

            <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-4">
                {champSelect('Notaire en charge par défaut', 'default_notaire_id', notaires)}
                {champSelect('Certificateur par défaut', 'default_reviseur_id', reviseurs)}
                {champSelect('Formaliste par défaut', 'default_formaliste_id', formalistes)}
            </div>

            <div className="flex items-center gap-3">
                <Button type="submit" variant="seal" disabled={saving}>
                    {saved ? <><Check className="h-4 w-4" /> Enregistré</> : saving ? 'Enregistrement…' : 'Enregistrer'}
                </Button>
            </div>
        </form>
    );
}

/**
 * Les comptes bancaires de l'étude (2026-11-20). Sur la facture, on choisit la banque et son numéro
 * s'imprime : « N° de compte : 011406700100 ORABANK GUINEE SA ».
 *
 * Pas de suppression : une facture remise cite le compte. On le désactive — il disparaît du choix
 * sans toucher les factures qui l'ont imprimé, et qui en gardent une copie.
 */
function ModalCompteBancaire({ open, onClose, compte }) {
    const vide = { banque: '', numero: '', actif: true, a_verifier: false };
    const [form, setForm] = useState(vide);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (open) setForm(compte ? { banque: compte.banque, numero: compte.numero, actif: compte.actif, a_verifier: compte.a_verifier } : vide);
    }, [open, compte?.id]);

    const enregistrer = (e) => {
        e.preventDefault();
        setSaving(true);
        const options = { preserveScroll: true, onError: notifyValidationError, onSuccess: onClose, onFinish: () => setSaving(false) };
        compte
            ? router.patch(`/parametres/comptes-bancaires/${compte.id}`, form, options)
            : router.post('/parametres/comptes-bancaires', form, options);
    };

    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-w-md">
                <DialogHeader>
                    <DialogTitle>{compte ? `Modifier — ${compte.banque}` : 'Ajouter un compte bancaire'}</DialogTitle>
                </DialogHeader>
                <form onSubmit={enregistrer} className="space-y-4">
                    <div className="space-y-1.5">
                        <Label htmlFor="cb-banque">Banque</Label>
                        <Input id="cb-banque" value={form.banque} maxLength={100} placeholder="ORABANK GUINEE SA"
                            onChange={(e) => setForm((p) => ({ ...p, banque: e.target.value }))} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="cb-numero">Numéro de compte</Label>
                        <Input id="cb-numero" value={form.numero} maxLength={60} inputMode="numeric" className="font-ref"
                            placeholder="011406700100"
                            onChange={(e) => setForm((p) => ({ ...p, numero: e.target.value }))} />
                        <p className="text-xs text-slate-500">Chiffres uniquement ; les espaces sont retirés. Imprimé tel quel sur la facture.</p>
                    </div>
                    <label className="flex items-center justify-between gap-3 text-sm">
                        <span>Numéro à vérifier</span>
                        <Switch checked={form.a_verifier} onCheckedChange={(v) => setForm((p) => ({ ...p, a_verifier: v }))} />
                    </label>
                    <label className="flex items-center justify-between gap-3 text-sm">
                        <span>Proposé sur les factures</span>
                        <Switch checked={form.actif} onCheckedChange={(v) => setForm((p) => ({ ...p, actif: v }))} />
                    </label>
                    {compte?.nbFactures > 0 && (
                        <p className="text-xs text-slate-500 bg-slate-50 rounded-lg p-2.5">
                            {compte.nbFactures} facture(s) citent ce compte. Elles gardent le numéro qu'elles ont
                            imprimé : une correction ne vaut que pour les factures à venir.
                        </p>
                    )}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose} disabled={saving}>Annuler</Button>
                        <Button type="submit" variant="seal" disabled={saving || !form.banque.trim() || !form.numero.trim()}>
                            {saving ? 'Enregistrement…' : 'Enregistrer'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function TabComptesBancaires({ comptes = [] }) {
    const [edition, setEdition] = useState(null); // null = fermé, {} = ajout, compte = modification
    const aVerifier = comptes.filter((c) => c.a_verifier && c.actif).length;

    return (
        <div className="space-y-4">
            <div className="flex items-start justify-between gap-4">
                <p className="text-xs text-slate-500 max-w-xl">
                    Sur chaque facture, on choisit la banque de règlement ; son numéro de compte s'imprime dans
                    l'en-tête. Un compte désactivé n'est plus proposé, sans changer les factures déjà remises.
                </p>
                <Button size="sm" variant="seal" onClick={() => setEdition({})}>
                    <Plus className="h-4 w-4" /> Ajouter
                </Button>
            </div>

            {aVerifier > 0 && (
                <div className="bg-amber-50 border border-amber-200 rounded-lg p-3 flex items-start gap-2">
                    <AlertTriangle className="h-4 w-4 text-amber-600 shrink-0 mt-0.5" />
                    <p className="text-xs text-amber-800">
                        {aVerifier} numéro(s) à vérifier : relevés sur une liste manuscrite, un chiffre y reste
                        douteux. Contrôlez-les sur un relevé d'identité bancaire avant de les imprimer.
                    </p>
                </div>
            )}

            <div className="rounded-xl border border-slate-200 divide-y divide-slate-100">
                {comptes.length === 0 && <p className="p-4 text-sm text-slate-500">Aucun compte bancaire.</p>}
                {comptes.map((c) => (
                    <div key={c.id} className={cn('flex items-center justify-between gap-3 px-4 py-3', !c.actif && 'opacity-50')}>
                        <div className="min-w-0">
                            <div className="text-sm font-medium text-ink flex items-center gap-2">
                                {c.banque}
                                {c.a_verifier && (
                                    <span className="text-[10px] font-semibold uppercase tracking-wide text-amber-700 bg-amber-50 border border-amber-200 rounded px-1.5 py-0.5">
                                        à vérifier
                                    </span>
                                )}
                                {!c.actif && <span className="text-[10px] text-slate-500">désactivé</span>}
                            </div>
                            <div className="font-ref text-xs text-slate-600">{c.numero}</div>
                        </div>
                        <div className="flex items-center gap-3 shrink-0">
                            {c.nbFactures > 0 && <span className="text-xs text-slate-400">{c.nbFactures} facture(s)</span>}
                            <Button size="sm" variant="ghost" onClick={() => setEdition(c)} aria-label={`Modifier ${c.banque}`}>
                                <Pencil className="h-4 w-4" />
                            </Button>
                        </div>
                    </div>
                ))}
            </div>

            <ModalCompteBancaire
                open={edition !== null}
                onClose={() => setEdition(null)}
                compte={edition?.id ? edition : null}
            />
        </div>
    );
}

function TabSecurite({ securite = {} }) {
    const [form, setForm] = useState({
        otp_enabled: securite.otp_enabled ?? false,
        otp_duration_minutes: securite.otp_duration_minutes ?? 10,
    });
    const [saving, setSaving] = useState(false);
    const [saved, setSaved]   = useState(false);

    const save = (e) => {
        e.preventDefault();
        setSaving(true);
        router.post('/parametres/securite', form, {
            onSuccess: () => { setSaved(true); setTimeout(() => setSaved(false), 2500); },
            onFinish: () => setSaving(false),
        });
    };

    return (
        <form onSubmit={save} className="space-y-5 max-w-lg">
            <div className="bg-amber-50 border border-amber-200 rounded-lg p-3 flex items-start gap-2">
                <AlertTriangle className="h-4 w-4 text-amber-600 shrink-0 mt-0.5" />
                <p className="text-xs text-amber-800">
                    Vérifiez qu'un envoi de test par email fonctionne (configuration SMTP) avant d'activer
                    la double authentification, sinon les utilisateurs risquent d'être bloqués hors du système.
                </p>
            </div>

            <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-4">
                <div className="flex items-center justify-between gap-4">
                    <div>
                        <h3 className="text-sm font-semibold text-ink">Double authentification par email</h3>
                        <p className="text-xs text-slate-500 mt-0.5">
                            Demande un code de vérification envoyé par email à chaque connexion (sauf appareils de confiance).
                        </p>
                    </div>
                    <Switch
                        checked={form.otp_enabled}
                        onCheckedChange={(checked) => setForm(p => ({ ...p, otp_enabled: checked === true }))}
                    />
                </div>

                <div className="space-y-1.5">
                    <Label>Durée de validité du code (minutes)</Label>
                    <Input
                        type="number"
                        min={1}
                        max={60}
                        value={form.otp_duration_minutes}
                        onChange={(e) => setForm(p => ({ ...p, otp_duration_minutes: e.target.value }))}
                        className="w-32"
                    />
                </div>
            </div>

            <div className="flex items-center gap-3">
                <Button type="submit" variant="seal" disabled={saving}>
                    {saved ? <><Check className="h-4 w-4" /> Enregistré</> : saving ? 'Enregistrement…' : 'Enregistrer'}
                </Button>
            </div>
        </form>
    );
}

/** Délais des rappels d'une vente — App\Support\AlertesVente. */
function TabVentes({ ventes }) {
    const [form, setForm] = useState(ventes);
    const [saving, setSaving] = useState(false);
    const moyens = usePage().props.referentiels?.moyensPaiement ?? [];

    const save = (e) => {
        e.preventDefault();
        setSaving(true);
        router.post('/parametres/ventes', form, { preserveScroll: true, onError: notifyValidationError, onFinish: () => setSaving(false) });
    };
    const champ = (cle, label, min, max) => (
        <div className="space-y-1.5">
            <Label htmlFor={cle}>{label}</Label>
            <Input id={cle} type="number" min={min} max={max} value={form[cle] ?? ''} className="w-32"
                onChange={(e) => setForm(p => ({ ...p, [cle]: e.target.value }))} />
        </div>
    );

    return (
        <form onSubmit={save} className="space-y-5 max-w-lg">
            <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-4">
                <div>
                    <h3 className="text-sm font-semibold text-ink">Rappels des ventes</h3>
                    <p className="text-xs text-slate-500 mt-0.5">Ces rappels ne bloquent jamais un dossier.</p>
                </div>
                {champ('vente_enregistrement_jours', "Délai d'enregistrement de l'acte aux impôts (jours après la signature)", 1, 365)}
                {champ('vente_alerte_avant_jours', "Prévenir combien de jours avant une échéance", 0, 90)}
            </div>
            <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-4">
                <div>
                    <h3 className="text-sm font-semibold text-ink">Moyen de paiement dans les quittances</h3>
                    <p className="text-xs text-slate-500 mt-0.5">
                        Texte de l'étude, écrit après le montant reçu. Vous pouvez y mettre [numéro], [banque] et [bénéficiaire] :
                        ils sont remplis d'après le versement. Pour le chèque, sans texte ici, la quittance garde celui du modèle.
                        Pour les autres, elle laisse des pointillés.
                    </p>
                </div>
                {moyens.map(m => {
                    const cle = `vente_quittance_${m.valeur}`;
                    return (
                        <div key={cle} className="space-y-1.5">
                            <Label htmlFor={cle}>{m.label}</Label>
                            <Input id={cle} value={form[cle] ?? ''} maxLength={1000} placeholder="par …"
                                onChange={(e) => setForm(p => ({ ...p, [cle]: e.target.value }))} />
                        </div>
                    );
                })}
            </div>
            <Button type="submit" variant="seal" disabled={saving}>{saving ? 'Enregistrement…' : 'Enregistrer'}</Button>
        </form>
    );
}

/* ═══════════════════════════════════════════════════════════
   Page principale
═══════════════════════════════════════════════════════════ */

export default function ParametresIndex({
    stats = {}, parRole = [], parCategorie = [],
    utilisateurs = [], roles = [],
    typesActes = [],
    apparence = {},
    securite = {},
    defauts = {},
    comptesBancaires = [],
    ventes = {},
}) {
    const [activeTab, setActiveTab] = useState('utilisateurs');

    const totalUsers  = stats.utilisateurs       ?? 0;
    const actifUsers  = stats.utilisateursActifs ?? 0;
    const totalTypes  = stats.typesActes         ?? 0;
    const actifTypes  = stats.typesActifs        ?? 0;
    const baremes     = stats.baremes            ?? 0;
    const typesAvecB  = stats.typesAvecBaremes   ?? 0;

    const pctBaremes  = totalTypes > 0 ? Math.round((typesAvecB / totalTypes) * 100) : 0;
    const pctTypes    = totalTypes > 0 ? Math.round((actifTypes / totalTypes) * 100) : 0;
    const pctUsers    = totalUsers > 0 ? Math.round((actifUsers / totalUsers) * 100) : 0;
    const healthScore = Math.round((pctBaremes + pctTypes + pctUsers) / 3);

    const scoreColor = healthScore === 100 ? 'bg-green-50 text-green-700 border-green-200'
        : healthScore >= 60 ? 'bg-amber-50 text-amber-700 border-amber-200'
        : 'bg-red-50 text-red-700 border-red-200';

    return (
        <AppLayout breadcrumbs={[{ label: 'Paramètres' }]}>
            <Head title="Paramètres — Ayelema" />
            <div className="p-6 max-w-5xl mx-auto space-y-6">

                {/* En-tête */}
                <div className="flex items-start justify-between gap-4">
                    <div>
                        <h1 className="font-serif text-display text-ink flex items-center gap-2">
                            <Settings className="h-5 w-5 text-seal shrink-0" />
                            Paramètres &amp; Administration
                        </h1>
                        <p className="text-sm text-slate-500 mt-1 ml-7">Configuration de l'office notarial</p>
                    </div>
                    <div className={`px-3 py-1.5 rounded-full text-xs font-semibold border shrink-0 ${scoreColor}`}>
                        Configuration : {healthScore}%
                    </div>
                </div>

                {/* KPIs */}
                <div className="grid grid-cols-2 sm:grid-cols-5 gap-3">
                    {[
                        { label: 'Utilisateurs actifs', value: `${actifUsers}/${totalUsers}`, sub: 'comptes',      cls: 'text-ink' },
                        { label: 'Types actifs',         value: `${actifTypes}/${totalTypes}`, sub: "d'actes",     cls: 'text-seal' },
                        { label: 'Barèmes configurés',   value: baremes,                       sub: 'au total',    cls: baremes === 0 ? 'text-red-500' : 'text-green-600' },
                        { label: 'Types sans barème',    value: totalTypes - typesAvecB,       sub: 'à couvrir',   cls: (totalTypes - typesAvecB) > 0 ? 'text-amber-600' : 'text-green-600' },
                    ].map(({ label, value, sub, cls }) => (
                        <div key={label} className="bg-white rounded-xl border border-slate-200 p-3.5 shadow-sm">
                            <div className="text-[10px] text-slate-500 mb-1 uppercase tracking-wide">{label}</div>
                            <div className={`text-2xl font-semibold tabular-nums ${cls}`}>{value}</div>
                            <div className="text-[10px] text-slate-400 mt-0.5">{sub}</div>
                        </div>
                    ))}
                </div>

                {/* Santé */}
                <div className="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">
                    <div className="flex items-center gap-2 mb-4">
                        <Shield className="h-4 w-4 text-seal" />
                        <h3 className="text-sm font-semibold text-ink">Santé de la configuration</h3>
                    </div>
                    <div className="space-y-3.5">
                        <HealthBar label="Couverture des barèmes fiscaux" value={typesAvecB}  max={totalTypes} barColor="bg-seal" />
                        <HealthBar label="Types d'actes actifs"           value={actifTypes}  max={totalTypes} barColor="bg-emerald-500" />
                        <HealthBar label="Utilisateurs actifs"            value={actifUsers}  max={totalUsers} barColor="bg-blue-500" />
                    </div>
                </div>

                {/* Onglets */}
                <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                    {/* Tab bar — défile horizontalement plutôt que de comprimer : à huit onglets
                        (depuis l'ajout de « Comptes bancaires »), la rangée dépassait la carte,
                        les libellés passaient sur deux lignes et « Lieux » était coupé par
                        l'`overflow-hidden` de la carte, sans rien qui le signale. */}
                    <div className="border-b border-slate-200 flex overflow-x-auto">
                        {TABS.map(({ id, label, icon: Icon }) => {
                            const active = activeTab === id;
                            return (
                                <button
                                    key={id}
                                    onClick={() => setActiveTab(id)}
                                    className={cn(
                                        ONGLET_CLASSE, 'relative',
                                        active
                                            ? 'text-seal'
                                            : 'text-slate-500 hover:text-slate-700 hover:bg-slate-50'
                                    )}
                                >
                                    <Icon className="h-4 w-4" />
                                    {label}
                                    {active && (
                                        <motion.div
                                            layoutId="tab-indicator"
                                            className="absolute bottom-0 left-0 right-0 h-0.5 bg-seal"
                                        />
                                    )}
                                </button>
                            );
                        })}
                        <button
                            onClick={() => router.visit('/parametres/baremes')}
                            className={cn(ONGLET_CLASSE, 'text-slate-500 hover:text-slate-700 hover:bg-slate-50')}
                        >
                            <Scale className="h-4 w-4" />
                            Barèmes & Taux
                            <ExternalLink className="h-3 w-3 opacity-50" />
                        </button>
                        {/* Référentiel des lieux (2026-08-12) : les quartiers amorcés
                            automatiquement portent « à vérifier » et attendent la validation de
                            l'étude — cet écran est leur liste de travail. */}
                        <button
                            onClick={() => router.visit('/parametres/lieux')}
                            className={cn(ONGLET_CLASSE, 'text-slate-500 hover:text-slate-700 hover:bg-slate-50')}
                        >
                            <MapPin className="h-4 w-4" />
                            Lieux
                            <ExternalLink className="h-3 w-3 opacity-50" />
                        </button>
                        {/* L'onglet « Clôture » a été retiré le 2026-08-04 : l'inventaire de
                            clôture est dérivé du workflow, il n'y a plus rien à configurer
                            par type d'acte. Le contrôle se fait dans l'onglet Archivage du
                            dossier lui-même. */}
                    </div>

                    {/* Tab content */}
                    <div className="p-5">
                        <AnimatePresence mode="wait">
                            <motion.div
                                key={activeTab}
                                initial={{ opacity: 0, y: 4 }}
                                animate={{ opacity: 1, y: 0 }}
                                exit={{ opacity: 0, y: -4 }}
                                transition={{ duration: 0.15 }}
                            >
                                {activeTab === 'utilisateurs' && (
                                    <TabUtilisateurs utilisateurs={utilisateurs} roles={roles} />
                                )}
                                {activeTab === 'types-actes' && (
                                    <TabTypesActes typesActes={typesActes} />
                                )}
                                {activeTab === 'assignations' && (
                                    <TabAssignations defauts={defauts} utilisateurs={utilisateurs} />
                                )}
                                {activeTab === 'banques' && (
                                    <TabComptesBancaires comptes={comptesBancaires} />
                                )}
                                {activeTab === 'ventes' && (
                                    <TabVentes ventes={ventes} />
                                )}
                                {activeTab === 'apparence' && (
                                    <TabApparence apparence={apparence} />
                                )}
                                {activeTab === 'securite' && (
                                    <TabSecurite securite={securite} />
                                )}
                            </motion.div>
                        </AnimatePresence>
                    </div>
                </div>

            </div>
        </AppLayout>
    );
}
